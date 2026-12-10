<?php

declare(strict_types=1);

namespace App\Domains\Flow\Services;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Flow\Contracts\LanguageResolverInterface;
use App\Domains\Flow\DTOs\FormSubmitter;
use App\Domains\Flow\DTOs\FormUploadOutcome;
use App\Domains\Flow\Enums\FormSubmissionStatus;
use App\Domains\Flow\Translations\FormTextTranslator;
use App\Domains\Forms\Contracts\FormTextsInterface;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Repositories\FormUploadRepository;
use App\Domains\Forms\Services\FormFileEraser;
use App\Domains\Forms\Services\FormLinkTokenService;
use App\Domains\Forms\Validation\FormField;
use App\Domains\Forms\Validation\FormFieldType;
use App\Domains\Forms\Validation\FormSchemaRules;
use App\Domains\Forms\Validation\FormUploadLimits;
use App\Domains\Forms\Validation\FormValidationMessage;
use App\Domains\Media\Contracts\MediaIngestorInterface;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Exceptions\StorageLimitReachedException;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use SensitiveParameter;
use Throwable;

/**
 * Takes one file a contact attaches to a form's file field, before the submission, and answers with the handle the
 * submission will name (spec `forms-data-collection`, task `forms-file-field`).
 *
 * The path is the submission's own up to the lock: {@see FormLinkResolver} reads the link back to its session (for a
 * Telegram link, the person the initData names must be the session's contact), the link must be unused and its
 * session still wait at the form's node under the version the link was sent for, and the field must be a file field of
 * that version. Nothing is written before the token is verified. The session is not locked: an upload changes nothing
 * of it, and a submission that lands in between only leaves an unclaimed file the prune takes.
 *
 * Then the limits, all from the platform's configuration narrowed by the field ({@see FormUploadLimits}): the file's
 * size, its type from its content (the client's name and header are not read), and the bytes the link has uploaded in
 * all. The file goes through the media ingest as a `form` file and one `form_uploads` row anchors it.
 */
final readonly class FormUploadService
{
    public function __construct(
        private FormLinkTokenService $tokens,
        private CurrentAssistantInterface $currentAssistant,
        private LanguageResolverInterface $languages,
        private FormLinkResolver $resolver,
        private FormTextTranslator $texts,
        private FormUploadRepository $uploads,
        private MediaIngestorInterface $ingestor,
        private FormFileEraser $eraser,
        private FormUploadLimits $limits,
    ) {
    }

    /**
     * @param  string  $fieldId  the form field the file is for
     * @param  string|null  $formId  the form the client says it shows (the Mini App's route); null when it names none
     * @param  FormSubmitter|null  $submitter  who uploads, as a messenger vouched for it; required for a Telegram link
     */
    public function receive(
        #[SensitiveParameter]
        string $token,
        FormLinkAudience $audience,
        string $fieldId,
        UploadedFile $file,
        ?string $formId = null,
        ?FormSubmitter $submitter = null,
    ): FormUploadOutcome {
        $context = $this->resolver->resolve($token, $audience, $submitter);

        if ($context instanceof FormSubmissionStatus) {
            return FormUploadOutcome::refused($context);
        }

        if ($this->tokens->isUsed($context->claims)) {
            return FormUploadOutcome::refused(FormSubmissionStatus::Closed);
        }

        $snapshot = $this->resolver->snapshot($context, $token, $audience, $formId);

        if ($snapshot instanceof FormSubmissionStatus) {
            return FormUploadOutcome::refused($snapshot);
        }

        // The assistant's own overrides of the validation texts need it, as on the submission path.
        $this->currentAssistant->set($context->assistant);

        $texts = $this->texts->forLanguage($this->languages->resolve($context->contact, $context->session));
        $field = $this->fileField($snapshot->version->schema, $fieldId);

        if (null === $field) {
            return FormUploadOutcome::invalid(['field' => [$this->message($texts, FormValidationMessage::Invalid, $fieldId)]]);
        }

        $refusal = $this->refusal($field, $file, $context->claims->tokenId, $texts);

        if (null !== $refusal) {
            return FormUploadOutcome::invalid(['file' => [$refusal]]);
        }

        /*
         * The point where a malware scan belongs: the file passed every limit and nothing of it is stored yet. The
         * platform scans nothing today; a scanner is a separate task that refuses here with a FileType-like message.
         */
        try {
            $mediaFile = $this->ingestor->ingestUpload($file, MediaSource::Form);
        } catch (StorageLimitReachedException) {
            return FormUploadOutcome::invalid(['file' => [$this->message($texts, FormValidationMessage::FileTooLarge, $field->attribute($texts))]]);
        }

        $size = (int) ($mediaFile->blob->size ?? $file->getSize());
        $mime = (string) ($mediaFile->blob->mime_type ?? $file->getMimeType());

        try {
            $upload = $this->uploads->create(
                (string) $context->session->tenant_id,
                $context->claims->tokenId,
                (string) $snapshot->version->form_id,
                (string) $context->session->contact_id,
                $field->id,
                (string) $mediaFile->getKey(),
                $size,
                // An hour past the link's expiry, as the use-marks are kept: a clock that lags must not prune a file a
                // still-valid link may claim.
                $context->claims->expiresAt->addHour(),
                CarbonImmutable::now(),
            );
        } catch (Throwable $exception) {
            // No row anchors the file: it must not stay.
            $this->eraser->deleteByMediaIds((string) $context->session->tenant_id, [(string) $mediaFile->getKey()]);

            throw $exception;
        }

        /*
         * The budget was read before the file was stored, so uploads of one link that ran side by side each passed it.
         * Read again with this row in: when the link is over, this upload goes (row and file). A race may refuse both
         * of two uploads that would not both fit; it never lets the link keep more than its budget.
         */
        if ($this->uploads->bytesOfToken($context->claims->tokenId) > $this->limits->budgetBytes()) {
            $this->uploads->deleteUnclaimed([(string) $upload->getKey()]);
            $this->eraser->deleteByMediaIds((string) $context->session->tenant_id, [(string) $mediaFile->getKey()]);

            return FormUploadOutcome::invalid(['file' => [$this->message($texts, FormValidationMessage::FileTooLarge, $field->attribute($texts))]]);
        }

        return FormUploadOutcome::stored((string) $upload->getKey(), $mediaFile->name, $size, $mime);
    }

    /**
     * The message that refuses the file for this field, or null when it passes: too large for the field, a type the
     * field does not accept (from the content), or more than the link may upload in all.
     */
    private function refusal(FormField $field, UploadedFile $file, string $tokenId, FormTextsInterface $texts): ?string
    {
        $limits    = $this->limits;
        $attribute = $field->attribute($texts);
        $size      = $file->getSize();

        if (! $file->isValid() || false === $size || $size < 1 || $size > $limits->maxFileBytes($field->validation)) {
            return $this->message($texts, FormValidationMessage::FileTooLarge, $attribute);
        }

        if (! in_array($file->getMimeType(), $limits->acceptedMimeTypes($field->validation), true)) {
            return $this->message($texts, FormValidationMessage::FileType, $attribute);
        }

        if ($this->uploads->bytesOfToken($tokenId) + $size > $limits->budgetBytes()) {
            return $this->message($texts, FormValidationMessage::FileTooLarge, $attribute);
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $schema
     */
    private function fileField(array $schema, string $fieldId): ?FormField
    {
        foreach (FormSchemaRules::fromSchema($schema)->fields as $field) {
            if ($field->id === $fieldId) {
                return FormFieldType::File === $field->type ? $field : null;
            }
        }

        return null;
    }

    private function message(FormTextsInterface $texts, FormValidationMessage $message, string $attribute): string
    {
        return str_replace(':attribute', $attribute, $texts->message($message));
    }
}
