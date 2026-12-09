<?php

declare(strict_types=1);

namespace App\Domains\Flow\Handlers;

use App\Domains\Channels\Contracts\ChannelRegistryInterface;
use App\Domains\Flow\Contracts\ContactDeliveryChannelInterface;
use App\Domains\Flow\Contracts\ContentTranslatorInterface;
use App\Domains\Flow\Contracts\MessageSenderInterface;
use App\Domains\Flow\Contracts\VariableResolverInterface;
use App\Domains\Flow\Contracts\VariableSchemaRegistryInterface;
use App\Domains\Flow\Enums\SendMessageContentType;
use App\Domains\Flow\Handlers\Support\TemplateRenderer;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\State\SystemStateKeys;
use App\Domains\Flow\State\Variables\Variable;
use App\Domains\Flow\State\Variables\VariableStorage;
use App\Domains\Flow\State\Variables\VariableType;
use App\Domains\Forms\DTOs\FormLinkBinding;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Forms\Services\FormLinkTokenService;
use App\Domains\Forms\Services\FormLinkUrls;
use App\Domains\Forms\Validation\FormField;
use Carbon\CarbonImmutable;
use Fapost\Foundation\DTO\NodeExecutionContext;
use Fapost\Foundation\DTO\NodeExecutionResult;
use Fapost\Foundation\DTO\NodeExecutionStatus;
use Fapost\Foundation\Flow\Contracts\DeclaresContextRequirementInterface;
use Fapost\Foundation\Flow\Contracts\NodeConfigValidatorInterface;
use Fapost\Foundation\Flow\DTO\NodeConfigIssue;
use Fapost\Foundation\Flow\Enums\KeyboardMode;
use Fapost\Foundation\Flow\Enums\NodeContextRequirement;
use Fapost\Foundation\Flow\Handlers\AbstractVersionedHandler;
use Fapost\Foundation\Messaging\ChannelCapability;
use Fapost\Foundation\Quota\Exceptions\VolumeLimitReachedException;
use Fapost\Support\Builder\Schema\Fields\NumberField;
use Fapost\Support\Builder\Schema\Fields\ObjectField;
use Fapost\Support\Builder\Schema\Fields\SelectField;
use Fapost\Support\Builder\Schema\Fields\TextareaField;
use Fapost\Support\Builder\Schema\Fields\TextField;
use Fapost\Support\Builder\Schema\Schema;
use Fapost\Support\Builder\Schema\Section;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * `form` node — sends the run's contact a form to fill in on one screen and waits for the answers, or for the link to
 * expire.
 *
 * The first visit issues a signed link token bound to (tenant, session, node, form version) for the form's current
 * version, sends it, and parks the session `waiting_input` with the snapshot in `system.form.{nodeId}`
 * (`form_id`, `form_version`, `audience`, `expires_at`; never the token). A channel that opens web apps from a button
 * (Telegram) gets the Mini App behind one; every other channel gets a plain link to the hosted page.
 *
 * Later visits: an accepted submission — written into the marker as `submission` (`id`, `answers`) by the submission
 * path before it runs the node — is saved to the `save_to` variable (type `json`, session storage) and leaves by
 * `submitted`. Without one, a message from the contact after the link expired leaves by `timeout`; before that the node
 * keeps waiting and sends nothing again. A contact who stays silent is moved on by the timeout sweeper.
 *
 * `contact_mapping` — optional: an object `{"<form field id>": "contact.<key>" | "contact.<group>.<key>"}` naming the
 * profile field each answer is copied to. Absent or empty means no mapping. Every version stores and validates it; only
 * the versions that override {@see applyContactMapping()} write it to the contact (`form@2`; `form@1` never does, so a
 * flow published before that keeps behaving as it did). The builder's own panel renders it, so it has no default and no
 * schema section.
 *
 * The versions differ in that one hook and in {@see refusesContactTarget()}; everything else lives here, so a fix to
 * sending or to the submission applies to all of them.
 */
abstract class AbstractFormNodeHandler extends AbstractVersionedHandler implements DeclaresContextRequirementInterface, NodeConfigValidatorInterface
{
    final public const string TYPE = 'form';

    final public const string CONFIG_FORM_ID = 'form_id';

    final public const string CONFIG_CONTACT_MAPPING = 'contact_mapping';

    final public const string SUBMITTED = 'submitted';

    final public const string TIMEOUT = 'timeout';

    final public const string ERROR = 'error';

    final public const int MIN_TTL_SECONDS = 60;

    final public const int MAX_TTL_SECONDS = FormLinkTokenService::MAX_TTL_SECONDS;

    final public const int DEFAULT_TTL_SECONDS = FormLinkTokenService::DEFAULT_TTL_SECONDS;

    /**
     * The profile field a mapped answer is written to: `contact.<key>` or `contact.<group>.<key>`.
     */
    protected const string CONTACT_TARGET_PATTERN = '/^contact\.[A-Za-z0-9_]+(\.[A-Za-z0-9_]+)?$/';

    public function __construct(
        private readonly FormRepository $forms,
        private readonly FormLinkTokenService $tokens,
        private readonly FormLinkUrls $urls,
        private readonly ContactDeliveryChannelInterface $deliveryChannel,
        private readonly ChannelRegistryInterface $channels,
        private readonly MessageSenderInterface $sender,
        private readonly ContentTranslatorInterface $translator,
        private readonly TemplateRenderer $templates,
        private readonly VariableResolverInterface $variables,
        protected readonly LoggerInterface $logger,
        protected readonly VariableSchemaRegistryInterface $schemas,
    ) {
    }

    public static function markerKey(string $nodeId): string
    {
        return SystemStateKeys::FORM_PREFIX . ".{$nodeId}";
    }

    public function category(): string
    {
        return 'Conversation';
    }

    /**
     * The form goes to the run's contact, so a run without one cannot send it.
     */
    public function contextRequirement(): NodeContextRequirement
    {
        return NodeContextRequirement::Contact;
    }

    /**
     * @return array<string, mixed>
     */
    public function configSchema(): array
    {
        return Schema::make()
            ->required([self::CONFIG_FORM_ID, 'text', 'button_label', 'ttl_seconds'])
            ->defaultConfig([
                self::CONFIG_FORM_ID => '',
                'text'               => (string) __('builder.nodes.form.defaults.text'),
                'button_label'       => (string) __('builder.nodes.form.defaults.button_label'),
                'ttl_seconds'        => self::DEFAULT_TTL_SECONDS,
            ])
            ->section(
                Section::make('form', (string) __('builder.nodes.form.section_form'))
                    ->icon('clipboard-document-list')
                    ->fields([
                        TextField::make(self::CONFIG_FORM_ID)
                            ->label((string) __('builder.nodes.form.form_id'))
                            ->help((string) __('builder.nodes.form.form_id_help'))
                            ->required(),
                    ]),
            )
            ->section(
                Section::make('message', (string) __('builder.nodes.form.section_message'))
                    ->icon('chat-bubble-left-right')
                    ->fields([
                        TextareaField::make('text')
                            ->label((string) __('builder.nodes.form.text'))
                            ->help((string) __('builder.nodes.form.text_help'))
                            ->required(),
                        TextField::make('button_label')
                            ->label((string) __('builder.nodes.form.button_label'))
                            ->required(),
                    ]),
            )
            ->section(
                Section::make('wait', (string) __('builder.nodes.form.section_wait'))
                    ->icon('clock')
                    ->fields([
                        NumberField::make('ttl_seconds')
                            ->label((string) __('builder.nodes.form.ttl_seconds'))
                            ->help((string) __('builder.nodes.form.ttl_seconds_help'))
                            ->default(self::DEFAULT_TTL_SECONDS)
                            ->min(self::MIN_TTL_SECONDS)
                            ->max(self::MAX_TTL_SECONDS),
                    ]),
            )
            ->section(
                Section::make('answers', (string) __('builder.nodes.form.section_answers'))
                    ->icon('arrow-down-tray')
                    ->fields([
                        ObjectField::make('save_to')
                            ->label((string) __('builder.nodes.form.save_to'))
                            ->help((string) __('builder.nodes.form.save_to_help'))
                            ->fields([
                                TextField::make('name')->label('Name')->required(),
                                SelectField::make('storage')->label('Storage')->options([VariableStorage::Session->value])->default(VariableStorage::Session->value),
                                TextField::make('group')->label('Group'),
                            ]),
                    ]),
            )
            ->toArray();
    }

    /**
     * A form id, a message, a button label, a lifetime within bounds and, when set, a session variable to save to.
     *
     * @param  array<string, mixed>  $node
     *
     * @return list<NodeConfigIssue>
     */
    public function validate(array $node): array
    {
        $config = is_array($node['config'] ?? null) ? $node['config'] : [];
        $issues = [];
        $formId = $config[self::CONFIG_FORM_ID] ?? null;

        if (! is_string($formId) || '' === mb_trim($formId)) {
            $issues[] = NodeConfigIssue::error('form_required', 'Pick the form to send.', self::CONFIG_FORM_ID);
        } elseif (! Str::isUuid(mb_trim($formId))) {
            $issues[] = NodeConfigIssue::error('form_id_invalid', 'The form id is not a form id.', self::CONFIG_FORM_ID);
        }

        if (! $this->hasText($config['text'] ?? null)) {
            $issues[] = NodeConfigIssue::error('text_required', 'The message has no text.', 'text');
        }

        if (! $this->hasText($config['button_label'] ?? null)) {
            $issues[] = NodeConfigIssue::error('button_label_required', 'The button has no label.', 'button_label');
        }

        $ttl = $config['ttl_seconds'] ?? null;

        if (! is_numeric($ttl) || (int) $ttl < self::MIN_TTL_SECONDS || (int) $ttl > self::MAX_TTL_SECONDS) {
            $issues[] = NodeConfigIssue::error(
                'ttl_out_of_range',
                'The link must live from ' . self::MIN_TTL_SECONDS . ' seconds to 30 days.',
                'ttl_seconds',
                ['min' => self::MIN_TTL_SECONDS, 'max' => self::MAX_TTL_SECONDS],
            );
        }

        $saveTo = $config['save_to'] ?? null;

        if (is_array($saveTo) && [] !== $saveTo) {
            try {
                $variable = Variable::tryFromArray($saveTo);
            } catch (InvalidArgumentException $exception) {
                $issues[] = NodeConfigIssue::error('save_to_invalid', $exception->getMessage(), 'save_to');
                $variable = null;
            }

            if ($variable instanceof Variable && VariableStorage::Session !== $variable->storage) {
                $issues[] = NodeConfigIssue::error('save_to_session_only', 'Form answers are saved to a session variable.', 'save_to.storage');
            }

            if ($variable instanceof Variable && null !== $variable->type && VariableType::Json !== $variable->type) {
                $issues[] = NodeConfigIssue::error('save_to_type_json', 'Form answers are saved to a variable of type json.', 'save_to.type');
            }
        }

        return [...$issues, ...$this->contactMappingIssues($config[self::CONFIG_CONTACT_MAPPING] ?? null)];
    }

    public function execute(array $nodeConfig, array $state, NodeExecutionContext $context): NodeExecutionResult
    {
        $config = is_array($nodeConfig['config'] ?? null) ? $nodeConfig['config'] : [];
        $marker = data_get($state, self::markerKey($context->nodeId));

        if (! is_array($marker) || ! is_string($marker['form_id'] ?? null)) {
            return $this->send($config, $state, $context);
        }

        $submission = $marker['submission'] ?? null;

        if (is_array($submission) && is_array($submission['answers'] ?? null)) {
            return $this->submitted($submission, $marker, $config, $context);
        }

        $expiresAt = is_string($marker['expires_at'] ?? null) ? CarbonImmutable::make($marker['expires_at']) : null;

        if (null === $expiresAt || $expiresAt->lessThanOrEqualTo(CarbonImmutable::now())) {
            return NodeExecutionResult::executed(
                sourceHandle: self::TIMEOUT,
                stateChanges: [self::markerKey($context->nodeId) => null],
                metadata: ['form_id' => $marker['form_id'], 'timed_out_at' => CarbonImmutable::now()->toIso8601String()],
            );
        }

        // Still open: the contact wrote instead of filling the form in. Nothing is sent again.
        return NodeExecutionResult::waiting();
    }

    /**
     * Copies the answers to the contact's profile as `contact_mapping` names. The base version applies nothing and
     * returns null, which keeps `contact_fields` out of the result.
     *
     * @param  array<string, mixed>     $config
     * @param  array<array-key, mixed>  $answers  the answers by form field id
     *
     * @return int|null  how many profile fields were written; null when this version does not apply the mapping
     */
    protected function applyContactMapping(array $config, array $answers, NodeExecutionContext $context): ?int
    {
        return null;
    }

    /**
     * Whether a well-formed `contact.*` target may not be mapped to. The base version refuses none.
     */
    protected function refusesContactTarget(string $target): bool
    {
        return false;
    }

    /**
     * The mapping, when set, must be an object from form field ids to profile field paths.
     *
     * @return list<NodeConfigIssue>
     */
    private function contactMappingIssues(mixed $mapping): array
    {
        if (null === $mapping || [] === $mapping) {
            return [];
        }

        if (! is_array($mapping) || array_is_list($mapping)) {
            return [NodeConfigIssue::error(
                'contact_mapping_invalid',
                'The profile field mapping must be an object from form field ids to profile fields.',
                self::CONFIG_CONTACT_MAPPING,
            )];
        }

        $issues = [];

        foreach ($mapping as $fieldId => $target) {
            $fieldId = (string) $fieldId;

            if (1 !== preg_match(FormField::ID_PATTERN, $fieldId) || ! is_string($target) || 1 !== preg_match(self::CONTACT_TARGET_PATTERN, $target)) {
                $issues[] = NodeConfigIssue::error(
                    'contact_mapping_target_invalid',
                    "The profile field for form field '{$fieldId}' is not valid: use name or group.name.",
                    self::CONFIG_CONTACT_MAPPING . ".{$fieldId}",
                    ['field' => $fieldId],
                );
            } elseif ($this->refusesContactTarget($target)) {
                $issues[] = NodeConfigIssue::error(
                    'contact_mapping_target_reserved',
                    "The profile field '{$target}' cannot be filled from a form: it is set by the platform.",
                    self::CONFIG_CONTACT_MAPPING . ".{$fieldId}",
                    ['field' => $fieldId, 'target' => $target],
                );
            }
        }

        return $issues;
    }

    /**
     * The first visit: issue the link, send it, wait.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $state
     */
    private function send(array $config, array $state, NodeExecutionContext $context): NodeExecutionResult
    {
        if (null === $context->contactId) {
            return $this->error('contact_required', 'the run has no contact to send the form to.');
        }

        $assistantId = FlowSession::query()->whereKey($context->sessionId)->value('assistant_id');

        if (! is_string($assistantId) || '' === $assistantId) {
            return $this->error('send_failure', 'the run has no assistant to send the form through.');
        }

        $formId = is_string($config[self::CONFIG_FORM_ID] ?? null) ? mb_strtolower(mb_trim($config[self::CONFIG_FORM_ID])) : '';
        $form   = '' === $formId ? null : $this->forms->findForAssistant($formId, $assistantId);

        if (null === $form) {
            return $this->error('form_not_found', "the form '{$formId}' is not a form of this assistant.");
        }

        $channelType = $this->deliveryChannel->typeFor($context->contactId, $assistantId);

        if (null === $channelType) {
            return $this->error('send_failure', 'the contact has no active channel of this assistant.');
        }

        $miniApp  = $this->opensMiniApp($channelType);
        $audience = $miniApp ? FormLinkAudience::Telegram : FormLinkAudience::Hosted;

        try {
            $link = $this->tokens->issue(
                new FormLinkBinding($context->tenantId, $context->sessionId, $context->nodeId, $form->version),
                $audience,
                $this->ttlSeconds($config),
            );
        } catch (RuntimeException $exception) {
            // No usable application key: the link cannot be signed, so nothing is sent.
            return $this->error('link_failure', $exception->getMessage());
        }

        $text  = $this->text($config['text'] ?? null, $state, $context) ?? '';
        $label = $this->text($config['button_label'] ?? null, $state, $context) ?? '';

        $payload = $miniApp
            ? $this->miniAppPayload($text, $label, $this->urls->miniApp((string) $form->getKey(), $link->token), $context->sessionId)
            : [
                'content_type' => SendMessageContentType::Text->value,
                'text'         => mb_trim($text . "\n\n" . $this->urls->hosted($link->token)),
            ];

        $payload['node_id']         = $context->nodeId;
        $payload['idempotency_key'] = $context->idempotencyKey;

        try {
            $messageId = $this->sender->send(
                tenantId: $context->tenantId,
                contactId: $context->contactId,
                sessionId: $context->sessionId,
                payload: $payload,
            );
        } catch (VolumeLimitReachedException $exception) {
            return $this->error('limit_reached', $exception->getMessage());
        } catch (Throwable $exception) {
            $this->logger->warning('flow.form.send_failed', [
                'tenant_id'  => $context->tenantId,
                'session_id' => $context->sessionId,
                'node_id'    => $context->nodeId,
                'form_id'    => (string) $form->getKey(),
                'exception'  => $exception->getMessage(),
            ]);

            return $this->error('send_failure', $exception->getMessage());
        }

        $sent = data_get($state, SystemStateKeys::SENT_MESSAGES, []);
        $sent = is_array($sent) ? $sent : [];

        $sent[$context->nodeId] = $messageId;

        return NodeExecutionResult::waiting(
            stateChanges: [
                SystemStateKeys::SENT_MESSAGES    => $sent,
                self::markerKey($context->nodeId) => [
                    'form_id'      => (string) $form->getKey(),
                    'form_version' => $form->version,
                    'audience'     => $audience->value,
                    'expires_at'   => $link->expiresAt->toIso8601String(),
                ],
            ],
            metadata: [
                'form_id'      => (string) $form->getKey(),
                'form_version' => $form->version,
                'audience'     => $audience->value,
                'channel'      => $channelType,
                'expires_at'   => $link->expiresAt->toIso8601String(),
            ],
        );
    }

    /**
     * The accepted submission: the answers go to `save_to`, the node leaves by `submitted`.
     *
     * @param  array<array-key, mixed>  $submission
     * @param  array<array-key, mixed>  $marker
     * @param  array<string, mixed>     $config
     */
    private function submitted(array $submission, array $marker, array $config, NodeExecutionContext $context): NodeExecutionResult
    {
        /** @var array<array-key, mixed> $answers */
        $answers      = $submission['answers'];
        $stateChanges = [];
        $variable     = $this->saveTo($config);

        if ($variable instanceof Variable) {
            $stateChanges[$this->variables->resolveTargetPath($variable)] = $answers;
        }

        $metadata = [
            'form_id'       => $marker['form_id'],
            'form_version'  => $marker['form_version'] ?? null,
            'submission_id' => is_string($submission['id'] ?? null) ? $submission['id'] : null,
            'answers'       => count($answers),
        ];

        $contactFields = $this->applyContactMapping($config, $answers, $context);

        if (null !== $contactFields) {
            $metadata['contact_fields'] = $contactFields;
        }

        return NodeExecutionResult::executed(
            sourceHandle: self::SUBMITTED,
            stateChanges: $stateChanges + [self::markerKey($context->nodeId) => null],
            metadata: $metadata,
        );
    }

    /**
     * Whether the contact gets the Mini App behind a button, which the Telegram audience needs: initData backs that
     * token, so a Mini App link opened any other way could not be submitted. It takes a channel that declares
     * {@see ChannelCapability::WebAppButtons} and an `https` address, the only kind a web-app button opens; otherwise
     * the contact gets the hosted link.
     */
    private function opensMiniApp(string $channelType): bool
    {
        return $this->channels->capabilities($channelType)->supports(ChannelCapability::WebAppButtons)
            && $this->urls->isSecure();
    }

    /**
     * The message with one inline button that opens the Mini App.
     *
     * @return array<string, mixed>
     */
    private function miniAppPayload(string $text, string $label, string $url, string $sessionId): array
    {
        return [
            'content_type'  => SendMessageContentType::TextWithKeyboard->value,
            'text'          => $text,
            'keyboard_mode' => KeyboardMode::Inline->value,
            'session_id'    => $sessionId,
            'buttons'       => [[
                'id'          => self::TYPE,
                'label'       => '' !== $label ? $label : $url,
                'row'         => 0,
                'order'       => 0,
                'web_app_url' => $url,
            ]],
        ];
    }

    /**
     * The session variable the answers go to; null when none is set or it is not a session variable.
     *
     * @param  array<string, mixed>  $config
     */
    private function saveTo(array $config): ?Variable
    {
        $raw = $config['save_to'] ?? null;

        if (! is_array($raw)) {
            return null;
        }

        try {
            $variable = Variable::tryFromArray($raw);
        } catch (InvalidArgumentException) {
            return null;
        }

        if (! $variable instanceof Variable || VariableStorage::Session !== $variable->storage) {
            return null;
        }

        return new Variable(
            name: $variable->name,
            storage: $variable->storage,
            group: $variable->group,
            type: VariableType::Json,
            properties: $variable->properties,
        );
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function ttlSeconds(array $config): int
    {
        $seconds = $config['ttl_seconds'] ?? null;

        return is_numeric($seconds)
            ? min(self::MAX_TTL_SECONDS, max(self::MIN_TTL_SECONDS, (int) $seconds))
            : self::DEFAULT_TTL_SECONDS;
    }

    /**
     * A text for the contact in the run's language, with the flow's variables filled in; null when empty.
     *
     * @param  array<string, mixed>  $state
     */
    private function text(mixed $field, array $state, NodeExecutionContext $context): ?string
    {
        if (! is_string($field) && ! is_array($field)) {
            return null;
        }

        $resolved = $this->translator->resolveField($field, $context->resolvedLanguage);
        $rendered = $this->templates->render($resolved, $context, $state);

        return is_string($rendered) && '' !== mb_trim($rendered) ? $rendered : null;
    }

    private function hasText(mixed $value): bool
    {
        if (is_string($value)) {
            return '' !== mb_trim($value);
        }

        if (is_array($value)) {
            foreach ($value as $translation) {
                if (is_string($translation) && '' !== mb_trim($translation)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $stateChanges
     */
    private function error(string $type, string $message, array $stateChanges = []): NodeExecutionResult
    {
        return new NodeExecutionResult(
            status: NodeExecutionStatus::Executed,
            sourceHandle: self::ERROR,
            stateChanges: $stateChanges,
            metadata: ['error' => $message, 'error_type' => $type],
            errorMessage: "{$type}: {$message}",
        );
    }
}
