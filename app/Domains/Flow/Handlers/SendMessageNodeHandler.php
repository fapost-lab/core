<?php

declare(strict_types=1);

namespace App\Domains\Flow\Handlers;

use App\Domains\Flow\Contracts\AudienceBroadcasterInterface;
use App\Domains\Flow\Contracts\ContentTranslatorInterface;
use App\Domains\Flow\Contracts\InlineKeyboardEditorInterface;
use App\Domains\Flow\Contracts\MessageSenderInterface;
use App\Domains\Flow\Contracts\NamesOwnRecipientInterface;
use App\Domains\Flow\Contracts\PersistentButtonRegistryInterface;
use App\Domains\Flow\Contracts\SendMessageTimeoutSchedulerInterface;
use App\Domains\Flow\Contracts\VariableResolverInterface;
use App\Domains\Flow\Enums\SendMessageContentType;
use App\Domains\Flow\Exceptions\InvalidNodeConfigException;
use App\Domains\Flow\Handlers\Support\AudienceMessage;
use App\Domains\Flow\Handlers\Support\TemplateRenderer;
use App\Domains\Flow\State\SystemStateKeys;
use App\Domains\Flow\State\Variables\Variable;
use App\Domains\Flow\State\Variables\VariableStorage;
use App\Domains\Flow\Support\AddresseeResolver;
use App\Domains\Flow\Support\CallbackDataCodec;
use BackedEnum;
use Carbon\Carbon;
use Fapost\Foundation\DTO\NodeExecutionContext;
use Fapost\Foundation\DTO\NodeExecutionResult;
use Fapost\Foundation\DTO\NodeExecutionStatus;
use Fapost\Foundation\Flow\Contracts\ContactWriterInterface;
use Fapost\Foundation\Flow\Contracts\NodeConfigValidatorInterface;
use Fapost\Foundation\Flow\DTO\NodeConfigIssue;
use Fapost\Foundation\Flow\Enums\KeyboardMode;
use Fapost\Foundation\Flow\Enums\StateNamespace;
use Fapost\Foundation\Flow\Handlers\AbstractVersionedHandler;
use Fapost\Foundation\Quota\Exceptions\VolumeLimitReachedException;
use Fapost\Support\Builder\Schema\Fields\ArrayField;
use Fapost\Support\Builder\Schema\Fields\NumberField;
use Fapost\Support\Builder\Schema\Fields\ObjectArrayField;
use Fapost\Support\Builder\Schema\Fields\ObjectField;
use Fapost\Support\Builder\Schema\Fields\SelectField;
use Fapost\Support\Builder\Schema\Fields\StatePickerField;
use Fapost\Support\Builder\Schema\Fields\TextareaField;
use Fapost\Support\Builder\Schema\Fields\TextField;
use Fapost\Support\Builder\Schema\Fields\ToggleField;
use Fapost\Support\Builder\Schema\Schema;
use Fapost\Support\Builder\Schema\Section;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Sends a message to the contact of the run, or to the contact or audience its `addressee` names.
 *
 * An addressee (`{kind: "contact", contact: "<expression>"}`) lets a flow whose trigger gives no contact message a
 * person: the expression is rendered with the flow's engine and must give a contact id, or the node takes `error`
 * with `addressee_unresolved` and sends nothing. A node with an addressee never waits for an answer — no keyboard,
 * timeout or saved answer — since the answer would reach the addressee's own session, not this run.
 *
 * An audience addressee (`{kind: "tags", tags: [...]}` or `{kind: "segment", segment_id: "..."}`) is handled by
 * {@see AudienceMessage}: it starts a broadcast of the flow's assistant through {@see AudienceBroadcasterInterface}
 * and goes on without waiting for it: the text, every language of it rendered at the node, is frozen into the
 * broadcast, and Broadcasting picks each recipient's language.
 * The node execution's key makes a retried step get the same broadcast back; a node whose previous broadcast still runs,
 * an audience that is gone and a message without base-language text take `error` (`broadcast_running`,
 * `audience_missing`, `message_empty`). The broadcast's completion event is one level deeper than this run, so flows
 * that broadcast on each other's broadcasts stop at the chain limit.
 */
final class SendMessageNodeHandler extends AbstractVersionedHandler implements NamesOwnRecipientInterface, NodeConfigValidatorInterface
{
    final public const string TYPE = 'send_message';

    private const string EXTERNAL_MESSAGE_ID_META = 'external_message_id';
    private const string NO_RESPONSE_HANDLE       = 'no_response';

    public function __construct(
        private readonly MessageSenderInterface $sender,
        private readonly ContentTranslatorInterface $translator,
        private readonly TemplateRenderer $templates,
        private readonly InlineKeyboardEditorInterface $keyboardEditor,
        private readonly PersistentButtonRegistryInterface $persistentButtonRegistry,
        private readonly VariableResolverInterface $variableResolver,
        private readonly SendMessageTimeoutSchedulerInterface $timeoutScheduler,
        private readonly LoggerInterface $logger,
        private readonly AudienceMessage $audience,
        private readonly AddresseeResolver $addressees,
    ) {
    }

    public function version(): int
    {
        return 1;
    }

    public function label(): string
    {
        return (string) __('builder.nodes.send_message.type_label');
    }

    public function category(): string
    {
        return 'Conversation';
    }

    /**
     * @return array<string, mixed>
     */
    public function configSchema(): array
    {
        return Schema::make()
            ->required(['content_type'])
            ->defaultConfig([
                'content_type' => SendMessageContentType::Text->value,
                'text'         => '',
            ])
            ->section(
                Section::make('content', (string) __('builder.nodes.send_message.section_content'))
                    ->icon('chat-bubble-left-right')
                    ->fields([
                        SelectField::make('content_type')
                            ->label((string) __('builder.nodes.send_message.content_type'))
                            ->required()
                            ->options(self::optionLabels(SendMessageContentType::cases(), 'content_types'))
                            ->default(SendMessageContentType::Text),
                        TextareaField::make('text')
                            ->label((string) __('builder.nodes.send_message.text'))
                            ->default(''),
                        TextField::make('media_file_id')
                            ->label((string) __('builder.nodes.send_message.file'))
                            ->visibleWhen([
                                [
                                    'field' => 'content_type',
                                    'op'    => 'in',
                                    'value' => [
                                        SendMessageContentType::Image,
                                        SendMessageContentType::Document,
                                        SendMessageContentType::Video,
                                        SendMessageContentType::Voice,
                                    ],
                                ],
                            ]),
                        TextareaField::make('caption')
                            ->label((string) __('builder.nodes.send_message.caption'))
                            ->visibleWhen([
                                [
                                    'field' => 'content_type',
                                    'op'    => 'in',
                                    'value' => [
                                        SendMessageContentType::Image,
                                        SendMessageContentType::Document,
                                        SendMessageContentType::Video,
                                    ],
                                ],
                            ]),
                    ]),
            )
            ->section(
                Section::make('keyboard', (string) __('builder.nodes.send_message.section_keyboard'))
                    ->icon('rectangle-group')
                    ->fields([
                        SelectField::make('keyboard_mode')
                            ->label((string) __('builder.nodes.send_message.keyboard_mode'))
                            ->options(self::optionLabels(KeyboardMode::cases(), 'keyboard_modes'))
                            ->default(KeyboardMode::Inline)
                            ->visibleWhen(['content_type' => SendMessageContentType::TextWithKeyboard]),
                        ObjectArrayField::make('buttons')
                            ->label((string) __('builder.nodes.send_message.buttons'))
                            ->itemLabel('{label}')
                            ->itemFields([
                                TextField::make('id')->label((string) __('builder.nodes.send_message.button_id'))->required(),
                                TextareaField::make('label')->label((string) __('builder.nodes.send_message.button_label'))->required(),
                                TextareaField::make('value')->label((string) __('builder.nodes.send_message.button_value')),
                            ])
                            ->visibleWhen(['content_type' => SendMessageContentType::TextWithKeyboard]),
                        ObjectField::make('dynamic_buttons')
                            ->label((string) __('builder.nodes.send_message.dynamic_buttons'))
                            ->fields([
                                StatePickerField::make('source')
                                    ->label((string) __('builder.nodes.send_message.dynamic_source'))
                                    ->required()
                                    ->namespaces([StateNamespace::Flow, StateNamespace::Contact])
                                    ->placeholder('flow.items'),
                                NumberField::make('max_per_row')
                                    ->label((string) __('builder.nodes.send_message.dynamic_per_row'))
                                    ->default(2)
                                    ->min(1)
                                    ->max(8),
                            ])
                            ->visibleWhen(['content_type' => SendMessageContentType::TextWithKeyboard]),
                    ]),
            )
            ->section(
                Section::make('addressee', (string) __('builder.nodes.send_message.addressee_title'))
                    ->icon('user')
                    ->collapsed()
                    ->fields([
                        ObjectField::make('addressee')
                            ->label((string) __('builder.nodes.send_message.addressee_title'))
                            ->help((string) __('builder.nodes.send_message.addressee_hint'))
                            ->fields([
                                SelectField::make('kind')
                                    ->label((string) __('builder.nodes.send_message.section_type'))
                                    ->options(AddresseeResolver::KINDS)
                                    ->default(AddresseeResolver::KIND_CONTACT),
                                TextField::make('contact')
                                    ->label((string) __('builder.nodes.send_message.addressee_label'))
                                    ->placeholder('{{flow.contact_id}}')
                                    ->visibleWhen(['kind' => AddresseeResolver::KIND_CONTACT]),
                                ArrayField::make('tags')
                                    ->label((string) __('builder.nodes.send_message.addressee_kind_tags'))
                                    ->visibleWhen(['kind' => AddresseeResolver::KIND_TAGS]),
                                TextField::make('segment_id')
                                    ->label((string) __('builder.nodes.send_message.addressee_segment_label'))
                                    ->visibleWhen(['kind' => AddresseeResolver::KIND_SEGMENT]),
                            ]),
                        TextField::make('broadcast_name')
                            ->label((string) __('builder.nodes.send_message.broadcast_name_label')),
                        StatePickerField::make('save_broadcast_to')
                            ->label((string) __('builder.nodes.send_message.save_broadcast_to_label'))
                            ->namespaces([StateNamespace::Flow])
                            ->placeholder('flow.broadcast'),
                    ]),
            )
            ->section(
                Section::make('response', (string) __('builder.nodes.send_message.section_response'))
                    ->icon('arrow-down-tray')
                    ->collapsed()
                    ->fields([
                        StatePickerField::make('save_to')
                            ->label((string) __('builder.nodes.send_message.save_to'))
                            ->placeholder('flow.button_answer'),
                        ObjectField::make('save_to_variable')
                            ->label((string) __('builder.nodes.send_message.save_answer'))
                            ->fields([
                                TextField::make('name')->label((string) __('builder.variable_editor.name'))->required(),
                                SelectField::make('type')
                                    ->label((string) __('builder.variable_editor.type'))
                                    ->options(['text', 'number', 'confirm'])
                                    ->default('text'),
                                SelectField::make('storage')
                                    ->label((string) __('builder.variable_editor.save_to'))
                                    ->options(['session', 'contact'])
                                    ->default('session'),
                                TextField::make('group')->label((string) __('builder.variable_editor.group')),
                            ]),
                        NumberField::make('timeout_seconds')
                            ->label((string) __('builder.nodes.send_message.timeout'))
                            ->min(1),
                        ToggleField::make('remove_keyboard_after_press')
                            ->label((string) __('builder.nodes.send_message.remove_keyboard'))
                            ->default(true),
                    ]),
            )
            ->toArray();
    }

    public function namesRecipient(array $config): bool
    {
        return in_array(AddresseeResolver::parse($config)['kind'], AddresseeResolver::KINDS, true);
    }

    /**
     * An addressee must be of a known kind and must not wait for an answer; an audience must exist, and its message is
     * text that reads nothing of a contact.
     *
     * @param  array<string, mixed>  $node
     *
     * @return list<NodeConfigIssue>
     */
    public function validate(array $node): array
    {
        $config    = is_array($node['config'] ?? null) ? $node['config'] : [];
        $addressee = AddresseeResolver::parse($config);

        if (null === $addressee['kind']) {
            return [];
        }

        if (! in_array($addressee['kind'], AddresseeResolver::KINDS, true)) {
            return [NodeConfigIssue::error(
                'addressee_kind_unknown',
                "The addressee kind '{$addressee['kind']}' is not supported; use 'contact', 'tags' or 'segment'.",
                'addressee.kind',
                ['kind' => (string) $addressee['kind']],
            )];
        }

        $issues   = AddresseeResolver::isAudience($addressee['kind']) ? $this->audience->issues($config, $addressee) : [];
        $answered = self::answerFields($config);

        if (AddresseeResolver::isAudience($addressee['kind'])) {
            // A keyboard is reported once, as not text.
            $answered = array_values(array_diff($answered, ['content_type']));
        }

        foreach ($answered as $field) {
            $issues[] = NodeConfigIssue::error(
                'addressee_cannot_wait',
                "A message to an addressee cannot wait for an answer: remove '{$field}' or the addressee.",
                $field,
                ['field' => $field],
            );
        }

        return $issues;
    }

    public function execute(array $nodeConfig, array $state, NodeExecutionContext $context): NodeExecutionResult
    {
        $rawConfig = is_array($nodeConfig['config'] ?? null) ? $nodeConfig['config'] : [];
        $addressee = AddresseeResolver::parse($rawConfig);

        // Before the "already sent" check: a broadcast's replay guard is the node execution's key, not a state marker,
        // so every pass of a loop is its own request and a retried step gets its broadcast back.
        if (AddresseeResolver::isAudience($addressee['kind'])) {
            return $this->audience->send($rawConfig, $addressee, $state, $context);
        }

        $sentIds          = data_get($state, SystemStateKeys::SENT_MESSAGES, []);
        $nodeId           = $context->nodeId;
        $config           = is_array($nodeConfig['config'] ?? null) ? $nodeConfig['config'] : [];
        $normalized       = $this->normalizeConfig($config);
        $isInlineKeyboard = SendMessageContentType::TextWithKeyboard === $normalized['content_type']
                            && KeyboardMode::Inline === $normalized['keyboard_mode'];
        $hasDynamic = null !== $normalized['dynamic_buttons'];

        $alreadySent = is_array($sentIds) && array_key_exists($nodeId, $sentIds);

        if ($isInlineKeyboard && $alreadySent && null !== $context->incoming) {
            if ($hasDynamic) {
                // Reload generated buttons persisted at send time.
                $normalized['buttons'] = data_get(
                    $state,
                    SystemStateKeys::SEND_MESSAGE_DYNAMIC_BUTTONS . ".{$nodeId}",
                    [],
                );
            }

            return $this->resumeInlineKeyboard($normalized, $state, $context);
        }

        if ($alreadySent) {
            return $isInlineKeyboard
                ? NodeExecutionResult::waiting()
                : NodeExecutionResult::executed();
        }

        // Generate dynamic buttons from state collection before building the payload.
        if ($hasDynamic) {
            $normalized['buttons'] = $this->generateDynamicButtons(
                $normalized['dynamic_buttons'],
                $state,
                $context,
            );
        }

        $recipientId = $context->contactId;

        if (null !== $addressee['kind']) {
            $recipientId = $this->addressees->resolve($addressee, $context, $state);

            if (null === $recipientId) {
                return new NodeExecutionResult(
                    status: NodeExecutionStatus::Executed,
                    sourceHandle: 'error',
                    metadata: ['error' => 'The addressee gave no contact id.', 'error_type' => 'addressee_unresolved'],
                    errorMessage: 'addressee_unresolved: the addressee gave no contact id.',
                );
            }
        }

        $payload = $this->resolveMultilingualPayload($normalized, $context, $state);

        try {
            $externalMessageId = $this->sender->send(
                tenantId: $context->tenantId,
                contactId: $recipientId,
                sessionId: $context->sessionId,
                payload: $payload,
            );
        } catch (VolumeLimitReachedException $exception) {
            return new NodeExecutionResult(
                status: NodeExecutionStatus::Executed,
                sourceHandle: 'error',
                metadata: ['error' => $exception->getMessage(), 'error_type' => 'limit_reached'],
                errorMessage: 'limit_reached: ' . $exception->getMessage(),
            );
        } catch (Throwable $exception) {
            $this->logger->warning('flow.send_message_failed', [
                'tenant_id'  => $context->tenantId,
                'session_id' => $context->sessionId,
                'node_id'    => $nodeId,
                'exception'  => $exception,
            ]);

            return new NodeExecutionResult(
                status: NodeExecutionStatus::Executed,
                sourceHandle: 'error',
                metadata: ['error' => $exception->getMessage(), 'error_type' => 'send_failure'],
                errorMessage: 'send_failure: ' . $exception->getMessage(),
            );
        }

        if (! is_array($sentIds)) {
            $sentIds = [];
        }

        $sentIds[$nodeId] = $externalMessageId;

        $stateChanges = [
            SystemStateKeys::SENT_MESSAGES => $sentIds,
        ];

        if ($isInlineKeyboard) {
            if ($hasDynamic) {
                // Persist generated buttons so resume can match them without re-reading state collection.
                $stateChanges[SystemStateKeys::SEND_MESSAGE_DYNAMIC_BUTTONS . ".{$nodeId}"] = $normalized['buttons'];
            }

            if (null !== $normalized['timeout_seconds']) {
                $timeoutAt = now()->addSeconds(
                    $normalized['timeout_seconds']
                );
                $stateChanges[SystemStateKeys::SEND_MESSAGE_TIMEOUT_PREFIX
                              . ".{$nodeId}.at"] = $timeoutAt->toIso8601String();

                $this->timeoutScheduler->schedule(
                    tenantId: $context->tenantId,
                    sessionId: $context->sessionId,
                    nodeId: $nodeId,
                    platform: $context->platform,
                    timeoutAt: $timeoutAt,
                );
            }

            // Register persistent button entries so the orchestrator can re-enter this branch
            // when remove_keyboard_after_press=false and the button is pressed after session ends.
            if (! $normalized['remove_keyboard_after_press'] && is_string($externalMessageId)) {
                $this->registerPersistentButtons($normalized, $state, $context, $externalMessageId);
            }

            return NodeExecutionResult::waiting(
                stateChanges: $stateChanges,
                metadata: [self::EXTERNAL_MESSAGE_ID_META => $externalMessageId],
            );
        }

        return NodeExecutionResult::executed(
            stateChanges: $stateChanges,
            metadata: [self::EXTERNAL_MESSAGE_ID_META => $externalMessageId],
        );
    }

    /**
     * Dropdown options: value → label in the language of the admin UI.
     *
     * @param  list<BackedEnum>  $cases
     *
     * @return array<string, string>
     */
    private static function optionLabels(array $cases, string $key): array
    {
        $options = [];
        foreach ($cases as $case) {
            $options[(string) $case->value] = (string) __("builder.nodes.send_message.{$key}.{$case->value}");
        }

        return $options;
    }

    /**
     * The config fields that make the node wait for, or save, an answer.
     *
     * @param  array<array-key, mixed>  $config
     *
     * @return list<string>
     */
    private static function answerFields(array $config): array
    {
        $fields = [];

        if (SendMessageContentType::TextWithKeyboard->value === ($config['content_type'] ?? null)) {
            $fields[] = 'content_type';
        }

        if (is_numeric($config['timeout_seconds'] ?? null)) {
            $fields[] = 'timeout_seconds';
        }

        if (is_string($config['save_to'] ?? null) && '' !== $config['save_to']) {
            $fields[] = 'save_to';
        }

        $variable = $config['save_to_variable'] ?? null;

        if (is_array($variable) && is_string($variable['name'] ?? null) && '' !== $variable['name']) {
            $fields[] = 'save_to_variable';
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $config
     *
     * @return array{
     *   content_type: SendMessageContentType,
     *   text?: array<string, mixed>|string|null,
     *   keyboard_mode: KeyboardMode|null,
     *   buttons: list<array<string, mixed>>,
     *   dynamic_buttons: array{source: string, max_per_row: int, save_item_to: array<string,mixed>|null}|null,
     *   media_file_id: string|null,
     *   caption?: array<string, mixed>|string|null,
     *   timeout_seconds: int|null,
     *   save_to: string|null,
     *   save_to_variable: array<string, mixed>|null,
     *   remove_keyboard_after_press: bool
     * }
     */
    private function normalizeConfig(array $config): array
    {
        $rawContentType = $config['content_type'] ?? null;
        $contentType    = is_string($rawContentType)
            ? SendMessageContentType::tryFrom($rawContentType)
            : null;

        if (! $contentType instanceof SendMessageContentType) {
            throw new InvalidNodeConfigException('send_message node requires a supported content_type.');
        }

        $keyboardMode = null;
        if (SendMessageContentType::TextWithKeyboard === $contentType) {
            $rawKeyboardMode = $config['keyboard_mode'] ?? null;
            $keyboardMode    = is_string($rawKeyboardMode)
                ? KeyboardMode::tryFrom($rawKeyboardMode)
                : null;

            if (! $keyboardMode instanceof KeyboardMode) {
                throw new InvalidNodeConfigException('send_message text_with_keyboard requires keyboard_mode.');
            }
        }

        $buttons = is_array($config['buttons'] ?? null) ? array_values($config['buttons']) : [];

        $dynamicButtons = null;
        if (is_array($config['dynamic_buttons'] ?? null)) {
            $source = $config['dynamic_buttons']['source'] ?? null;
            if (! is_string($source) || '' === $source) {
                throw new InvalidNodeConfigException('send_message dynamic_buttons requires a non-empty source path.');
            }
            $dynamicButtons = [
                'source'      => $source,
                'max_per_row' => is_int($config['dynamic_buttons']['max_per_row'] ?? null)
                    ? max(1, $config['dynamic_buttons']['max_per_row'])
                    : 2,
                'save_item_to' => is_array($config['dynamic_buttons']['save_item_to'] ?? null)
                    ? $config['dynamic_buttons']['save_item_to']
                    : null,
            ];
        }

        if (SendMessageContentType::TextWithKeyboard === $contentType && [] === $buttons && null === $dynamicButtons) {
            throw new InvalidNodeConfigException('send_message text_with_keyboard requires at least one button or dynamic_buttons.');
        }

        if (
            in_array($contentType, [SendMessageContentType::Text, SendMessageContentType::TextWithKeyboard], true)
            && ! array_key_exists('text', $config)
        ) {
            throw new InvalidNodeConfigException('send_message text content requires text.');
        }

        // Legacy fields from pre-media-library nodes.
        // Try to recover media_file_id from the URL path (/media/files/{uuid}) before stripping.
        if (array_key_exists('media_url', $config) || array_key_exists('media_path', $config)) {
            $legacyUrl = is_string($config['media_url'] ?? null) ? $config['media_url'] : '';
            if (
                '' !== $legacyUrl
                && ! isset($config['media_file_id'])
                && preg_match('/\/media\/files\/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i', $legacyUrl, $match)
            ) {
                $config['media_file_id'] = $match[1];
            }

            unset($config['media_url'], $config['media_path']);
        }

        if ($contentType->requiresMediaUrl() && ! is_string($config['media_file_id'] ?? null)) {
            throw new InvalidNodeConfigException("send_message {$contentType->value} requires media_file_id.");
        }

        foreach ($buttons as $index => $button) {
            if (! is_array($button) || ! Uuid::isValid((string)($button['id'] ?? ''))) {
                throw new InvalidNodeConfigException('send_message buttons must contain stable UUID ids.');
            }

            // A button's own payload is the sender's seam for `ask_person`; an author's config never sets it, so every
            // send_message button keeps the session-and-button payload its press is routed by.
            unset($buttons[$index]['callback_payload']);
        }

        $saveTo = is_string($config['save_to'] ?? null) && '' !== $config['save_to']
            ? $config['save_to']
            : null;

        $saveToVariable = is_array($config['save_to_variable'] ?? null)
            ? $config['save_to_variable']
            : null;

        if (null !== AddresseeResolver::parse($config)['kind'] && [] !== self::answerFields($config)) {
            throw new InvalidNodeConfigException('send_message: an addressee cannot wait for an answer');
        }

        return [
            'content_type'    => $contentType,
            'text'            => $config['text'] ?? null,
            'keyboard_mode'   => $keyboardMode,
            'buttons'         => $buttons,
            'dynamic_buttons' => $dynamicButtons,
            'media_file_id'   => is_string(
                $config['media_file_id'] ?? null
            ) ? $config['media_file_id'] : null,
            'caption'         => $config['caption'] ?? null,
            'timeout_seconds' => is_numeric(
                $config['timeout_seconds'] ?? null
            ) ? (int)$config['timeout_seconds'] : null,
            'save_to'                     => $saveTo,
            'save_to_variable'            => $saveToVariable,
            'remove_keyboard_after_press' => true === ($config['remove_keyboard_after_press'] ?? true),
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $state
     */
    private function resumeInlineKeyboard(
        array $config,
        array $state,
        NodeExecutionContext $context
    ): NodeExecutionResult {
        $responsePath   = SystemStateKeys::SEND_MESSAGE_RESPONSE_PREFIX . ".{$context->nodeId}";
        $storedHandle   = data_get($state, "{$responsePath}.handle");
        $storedUpdateId = data_get($state, "{$responsePath}.update_id");

        if (is_string($storedHandle) && $storedUpdateId === $context->incoming?->updateId) {
            return NodeExecutionResult::executed(sourceHandle: $storedHandle);
        }

        if (true === ($context->incoming?->payload['send_message_timeout'] ?? false)) {
            if ($config['remove_keyboard_after_press']) {
                $this->removeKeyboardIfSent($state, $context);
            }

            return NodeExecutionResult::executed(
                sourceHandle: self::NO_RESPONSE_HANDLE,
                stateChanges: [
                    "{$responsePath}.handle"    => self::NO_RESPONSE_HANDLE,
                    "{$responsePath}.update_id" => (string)$context->incoming?->updateId,
                ],
            );
        }

        $callbackPayload = CallbackDataCodec::decode($context->incoming?->text);

        if (($callbackPayload['session_id'] ?? null) !== $context->sessionId) {
            $this->sendWaitingHint($config, $state, $context);

            return NodeExecutionResult::waiting();
        }

        $buttonId = $callbackPayload['button_id'] ?? null;
        if (! is_string($buttonId) || '' === $buttonId) {
            return NodeExecutionResult::waiting();
        }

        foreach ($config['buttons'] as $button) {
            if (($button['id'] ?? null) !== $buttonId) {
                continue;
            }

            // Dynamic keyboards always route through the `default` edge; static keyboards
            // use the stable button UUID as the handle so each button maps to its own edge.
            $handle = null !== ($config['dynamic_buttons'] ?? null)
                ? 'default'
                : (string)$button['id'];

            if ($config['remove_keyboard_after_press']) {
                $this->removeKeyboardIfSent($state, $context);
            }

            $stateChanges = [
                "{$responsePath}.handle"    => $handle,
                "{$responsePath}.update_id" => (string)$context->incoming?->updateId,
            ];

            $dynamicConfig = $config['dynamic_buttons'] ?? null;

            if (null !== $dynamicConfig) {
                // Dynamic keyboard: save the full item object to the configured target.
                $saveItemTo = $dynamicConfig['save_item_to'] ?? null;

                if (is_array($saveItemTo)) {
                    $variable = Variable::tryFromArray($saveItemTo);

                    if ($variable instanceof Variable) {
                        $path = $this->variableResolver->resolveTargetPath($variable);
                        $item = $button['item'] ?? [];

                        if (VariableStorage::Contact === $variable->storage) {
                            $writer = $context->contactWriter;

                            if ($writer instanceof ContactWriterInterface) {
                                $writer->write($path, $item);
                            }
                        } else {
                            $stateChanges[$path] = $item;
                        }
                    }
                }
            } else {
                // Static keyboard: save the scalar button value to the configured target.
                $variable = $this->resolveSaveTarget($config);
                $value    = (string)($button['value'] ?? '');

                if ($variable instanceof Variable) {
                    $path = $this->variableResolver->resolveTargetPath($variable);

                    if (VariableStorage::Contact === $variable->storage) {
                        $writer = $context->contactWriter;

                        if ($writer instanceof ContactWriterInterface) {
                            $writer->write($path, $value);
                        }
                    } else {
                        $stateChanges[$path] = $value;
                    }
                }
            }

            return NodeExecutionResult::executed(
                sourceHandle: $handle,
                stateChanges: $stateChanges,
            );
        }

        return NodeExecutionResult::waiting();
    }

    /**
     * Resolve the configured "save button value" target to a {@see Variable}.
     *
     * New {@code save_to_variable} payload (UI shape) wins over legacy
     * {@code save_to} string; absent values yield {@code null}.
     *
     * @param  array<string, mixed>  $config
     */
    private function resolveSaveTarget(array $config): ?Variable
    {
        if (is_array($config['save_to_variable'] ?? null)) {
            return Variable::tryFromArray($config['save_to_variable']);
        }

        $saveTo = $config['save_to'] ?? null;

        if (! is_string($saveTo) || '' === $saveTo) {
            return null;
        }

        return $this->variableResolver->fromLegacyPath($saveTo);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function removeKeyboardIfSent(array $state, NodeExecutionContext $context): void
    {
        $sentIds           = data_get($state, SystemStateKeys::SENT_MESSAGES, []);
        $externalMessageId = is_array($sentIds) ? ($sentIds[$context->nodeId] ?? null) : null;

        if (! is_string($externalMessageId) || '' === $externalMessageId) {
            return;
        }

        $this->keyboardEditor->removeKeyboard(
            tenantId: $context->tenantId,
            contactId: $context->contactId,
            sessionId: $context->sessionId,
            externalMessageId: $externalMessageId,
        );
    }

    /**
     * Sends a best-effort hint message when the user types text while the bot is waiting for a button press.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $state
     */
    private function sendWaitingHint(array $config, array $state, NodeExecutionContext $context): void
    {
        $timeoutAtStr = data_get($state, SystemStateKeys::SEND_MESSAGE_TIMEOUT_PREFIX . ".{$context->nodeId}.at");
        $lang         = $context->resolvedLanguage;

        if (is_string($timeoutAtStr)) {
            $remaining = (int)now()->diffInSeconds(Carbon::parse($timeoutAtStr), false);
            $hint      = $remaining > 0
                ? str_replace(':seconds', (string)$remaining, $this->translator->translate('errors.waiting_for_button_timed', $lang))
                : $this->translator->translate('errors.waiting_for_button', $lang);
        } else {
            $hint = $this->translator->translate('errors.waiting_for_button', $lang);
        }

        // A key of its own, stable across a retry of the step: the hint never shares one with the prompt.
        try {
            $this->sender->send(
                tenantId: $context->tenantId,
                contactId: $context->contactId,
                sessionId: $context->sessionId,
                payload: [
                    'content_type'    => SendMessageContentType::Text->value,
                    'text'            => $hint,
                    'buttons'         => [],
                    'media_file_id'   => null,
                    'keyboard_mode'   => null,
                    'session_id'      => $context->sessionId,
                    'node_id'         => $context->nodeId,
                    'idempotency_key' => 'hint:' . $context->idempotencyKey,
                ],
            );
        } catch (Throwable) {
            // Best-effort — never block the flow on a hint message failure.
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $templateContext
     *
     * @return array<string, mixed>
     */
    private function resolveMultilingualPayload(
        array $config,
        NodeExecutionContext $context,
        array $templateContext
    ): array {
        if (isset($config['text']) && (is_array($config['text']) || is_string($config['text']))) {
            $resolved       = $this->translator->resolveField($config['text'], $context->resolvedLanguage);
            $config['text'] = is_string($resolved) ? $this->templates->render($resolved, $context, $templateContext) : $resolved;
        }

        if (isset($config['caption']) && (is_array($config['caption']) || is_string($config['caption']))) {
            $resolved          = $this->translator->resolveField($config['caption'], $context->resolvedLanguage);
            $config['caption'] = is_string($resolved) ? $this->templates->render(
                $resolved,
                $context,
                $templateContext
            ) : $resolved;
        }

        $buttons = $config['buttons'] ?? null;

        if (is_array($buttons)) {
            foreach ($buttons as $index => $button) {
                if (! is_array($button)) {
                    continue;
                }

                // A web-app button is the `form` node's, which signs its link; an author's button never opens one.
                unset($buttons[$index]['web_app_url']);

                if (! array_key_exists('label', $button)) {
                    continue;
                }

                if (is_array($button['label']) || is_string($button['label'])) {
                    $resolved = $this->translator->resolveField(
                        $button['label'],
                        $context->resolvedLanguage
                    );
                    $buttons[$index]['label'] = is_string($resolved) ? $this->templates->render(
                        $resolved,
                        $context,
                        $templateContext
                    ) : $resolved;
                }
            }

            $config['buttons'] = $buttons;
        }

        $config['content_type']    = $config['content_type']->value;
        $config['keyboard_mode']   = $config['keyboard_mode']?->value;
        $config['session_id']      = $context->sessionId;
        $config['node_id']         = $context->nodeId;
        $config['idempotency_key'] = $context->idempotencyKey;

        return $config;
    }

    /**
     * Generates inline keyboard buttons at runtime from a state collection. Items must
     * follow the {@see DynamicKeyboardItem} contract — each must have a non-empty `label`
     * string field. Items missing `label` are silently skipped. The full item object is
     * stored alongside the button so it can be saved on press via {@code save_item_to}.
     * Button IDs are derived deterministically from (nodeId, index) so they survive job
     * retries without regeneration.
     *
     * @param  array{source: string, max_per_row: int, save_item_to: array<string,mixed>|null}  $dynamicConfig
     * @param  array<string, mixed>  $state
     *
     * @return list<array<string, mixed>>
     */
    private function generateDynamicButtons(
        array $dynamicConfig,
        array $state,
        NodeExecutionContext $context,
    ): array {
        $source    = $dynamicConfig['source'];
        $maxPerRow = $dynamicConfig['max_per_row'];

        $collection = data_get($state, $source);

        if (! is_array($collection) || [] === $collection) {
            return [];
        }

        $buttons     = [];
        $buttonIndex = 0;

        foreach (array_values($collection) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $label = is_string($item['label'] ?? null) ? $item['label'] : '';

            if ('' === $label) {
                continue;
            }

            // Stable deterministic ID: consistent across job retries for the same (node, position).
            $id = Uuid::uuid5(Uuid::NAMESPACE_OID, "{$context->nodeId}:{$buttonIndex}")->toString();

            $buttons[] = [
                'id'    => $id,
                'label' => $label,
                'row'   => (int)floor($buttonIndex / $maxPerRow),
                'item'  => $item,
            ];

            $buttonIndex++;
        }

        return $buttons;
    }

    /**
     * Registers each button in the keyboard as a persistent entry so the orchestrator
     * can route a future press even after this session ends.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $state
     */
    private function registerPersistentButtons(
        array $config,
        array $state,
        NodeExecutionContext $context,
        string $externalMessageId,
    ): void {
        $flowDefinitionId = data_get($state, StateNamespace::System->value . '.flow_definition_id');

        if (! is_string($flowDefinitionId) || '' === $flowDefinitionId) {
            return;
        }

        $buttonIds = array_column($config['buttons'], 'id');

        try {
            $this->persistentButtonRegistry->register(
                tenantId: $context->tenantId,
                contactId: $context->contactId,
                externalMessageId: $externalMessageId,
                originalSessionId: $context->sessionId,
                flowDefinitionId: $flowDefinitionId,
                nodeId: $context->nodeId,
                buttonIds: $buttonIds,
            );
        } catch (Throwable) {
            // Best-effort — never block flow execution on registry failure.
        }
    }
}
