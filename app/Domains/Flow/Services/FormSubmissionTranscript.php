<?php

declare(strict_types=1);

namespace App\Domains\Flow\Services;

use App\Domains\Channels\Models\Channel;
use App\Domains\Conversation\Capture\ConversationCaptureFactory;
use App\Domains\Conversation\Contracts\ConversationLoggerInterface;
use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Flow\DTOs\FormSubmitter;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Forms\Contracts\FormTextsInterface;
use App\Domains\Forms\Models\FormVersion;
use App\Domains\Forms\Validation\FormFieldType;
use App\Domains\Forms\Validation\FormSchemaRules;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Writes an accepted form submission into the conversation transcript as one system entry, so an operator reading the
 * thread sees that the contact filled the form in and with what, not only the link that was sent.
 *
 * It lives on the submission path ({@see FormSubmissionService}) rather than in the `form` node: the entry records a
 * fact — the submission was accepted — that holds for every node version and even when the continuation is lost. The
 * labels and option texts are read from the immutable form version the contact answered, in the contact's own
 * language (the one their answers were checked in), so they stay right after the form is edited or deleted. The entry is keyed by the submission id, so the store drops a second write of the same
 * submission. A thread has no entry when the contact has no active channel on the assistant: the transcript is per
 * channel, and there is none to put it in. Nothing here may fail an accepted submission, so a schema that cannot be
 * read is logged and skipped.
 */
final readonly class FormSubmissionTranscript
{
    public function __construct(
        private ConversationLoggerInterface $logger,
        private ConversationCaptureFactory $capture,
        private LoggerInterface $log = new NullLogger(),
    ) {
    }

    /**
     * @param  array<string, mixed>  $answers  the normalized answers by field id, as the session's marker holds them
     */
    public function record(
        FlowSession $session,
        FormVersion $version,
        string $nodeId,
        string $submissionId,
        array $answers,
        ?FormSubmitter $submitter,
        FormTextsInterface $texts,
    ): void {
        try {
            $entry = $this->entry($session, $version, $nodeId, $submissionId, $answers, $submitter, $texts);
        } catch (Throwable $exception) {
            $this->log->warning('The form submission could not be written to the transcript.', [
                'session_id'    => (string) $session->getKey(),
                'submission_id' => $submissionId,
                'exception'     => $exception::class,
                'message'       => $exception->getMessage(),
            ]);

            return;
        }

        if ($entry instanceof MessageLogEntry) {
            $this->logger->log($entry);
        }
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function entry(
        FlowSession $session,
        FormVersion $version,
        string $nodeId,
        string $submissionId,
        array $answers,
        ?FormSubmitter $submitter,
        FormTextsInterface $texts,
    ): ?MessageLogEntry {
        $contactId   = (string) $session->contact_id;
        $assistantId = (string) $session->assistant_id;
        $channel     = $this->channel($contactId, $assistantId, $submitter);

        if (null === $channel) {
            return null;
        }

        $name = (string) $version->form->name;

        return $this->capture->forFormSubmission(
            tenantId: (string) $session->tenant_id,
            assistantId: $assistantId,
            contactId: $contactId,
            channelId: $channel['id'],
            platform: $channel['type'],
            formName: $name,
            payload: [
                'form'          => ['id' => (string) $version->form_id, 'name' => $name, 'version' => $version->version],
                'submission_id' => $submissionId,
                'fields'        => $this->fields($version, $answers, $texts),
            ],
            flowSessionId: (string) $session->getKey(),
            nodeId: $nodeId,
            submissionId: $submissionId,
            media: $this->files($version, $answers),
        );
    }

    /**
     * The channel the entry belongs to: the one a messenger vouched for, else the one a flow message to the contact
     * would go out through ({@see ContactDeliveryChannel}).
     *
     * @return array{id: string, type: string}|null
     */
    private function channel(string $contactId, string $assistantId, ?FormSubmitter $submitter): ?array
    {
        if ($submitter instanceof FormSubmitter) {
            $id   = $submitter->channelId;
            $type = Channel::query()->whereKey($id)->value('type');
        } else {
            $row  = ContactDeliveryChannel::query($contactId, $assistantId)->first(['channels.id as channel_id', 'channels.type as channel_type']);
            $id   = $row?->getAttribute('channel_id');
            $type = $row?->getAttribute('channel_type');
        }

        if (! is_string($id) || '' === $id || ! is_string($type) || '' === $type) {
            return null;
        }

        return ['id' => $id, 'type' => $type];
    }

    /**
     * The answers in the schema's order, each with its label, and a select's value as its option's text when the
     * option has one.
     *
     * @param  array<string, mixed>  $answers
     *
     * @return list<array{id: string, type: string, label: string, value: mixed}>
     */
    private function fields(FormVersion $version, array $answers, FormTextsInterface $texts): array
    {
        $raw    = array_values($version->schema['fields'] ?? []);
        $fields = [];

        foreach (FormSchemaRules::fromSchema($version->schema)->fields as $index => $field) {
            $value = $answers[$field->id] ?? null;

            if (FormFieldType::Select === $field->type && is_string($value)) {
                $value = $this->optionLabel($raw[$index] ?? null, $value, $texts);
            }

            if (FormFieldType::File === $field->type) {
                $value = $this->fileValue($value);
            }

            $fields[] = ['id' => $field->id, 'type' => $field->type->value, 'label' => $field->attribute($texts), 'value' => $value];
        }

        return $fields;
    }

    /**
     * A file answer as the entry shows it: the id, name and size of each file, never a link (a signed URL expires, and
     * one stored here would outlive the viewer's access).
     *
     * @return list<array{media_file_id: string, name: string, size: int}>
     */
    private function fileValue(mixed $value): array
    {
        $files = [];

        foreach (is_array($value) ? $value : [] as $descriptor) {
            if (is_array($descriptor) && is_string($descriptor['media_file_id'] ?? null)) {
                $files[] = [
                    'media_file_id' => $descriptor['media_file_id'],
                    'name'          => is_string($descriptor['name'] ?? null) ? $descriptor['name'] : '',
                    'size'          => is_int($descriptor['size'] ?? null) ? $descriptor['size'] : 0,
                ];
            }
        }

        return $files;
    }

    /**
     * The same files as the entry's media descriptors, the shape the thread's attachments and the message eraser read.
     *
     * @param  array<string, mixed>  $answers
     *
     * @return list<array<string, mixed>>
     */
    private function files(FormVersion $version, array $answers): array
    {
        $media = [];

        foreach (FormSchemaRules::fromSchema($version->schema)->fields as $field) {
            if (FormFieldType::File !== $field->type) {
                continue;
            }

            foreach (is_array($answers[$field->id] ?? null) ? $answers[$field->id] : [] as $descriptor) {
                if (! is_array($descriptor) || ! is_string($descriptor['media_file_id'] ?? null)) {
                    continue;
                }

                $media[] = [
                    'media_file_id' => $descriptor['media_file_id'],
                    'kind'          => is_string($descriptor['kind'] ?? null) ? $descriptor['kind'] : 'document',
                    'mime'          => is_string($descriptor['mime_type'] ?? null) ? $descriptor['mime_type'] : null,
                    'file_name'     => is_string($descriptor['name'] ?? null) ? $descriptor['name'] : null,
                    'size'          => is_int($descriptor['size'] ?? null) ? $descriptor['size'] : null,
                    'status'        => 'ready',
                ];
            }
        }

        return $media;
    }

    private function optionLabel(mixed $field, string $value, FormTextsInterface $texts): string
    {
        $options = is_array($field) && is_array($field['options'] ?? null) ? $field['options'] : [];

        foreach ($options as $option) {
            if (is_array($option) && ($option['value'] ?? null) === $value) {
                $text = $texts->text($option['label'] ?? null);

                return '' === mb_trim($text) ? $value : $text;
            }
        }

        return $value;
    }
}
