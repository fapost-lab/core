<?php

declare(strict_types=1);

namespace App\Domains\Flow\Services;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Flow\Contracts\LanguageResolverInterface;
use App\Domains\Flow\DTOs\FormDisplayOutcome;
use App\Domains\Flow\DTOs\FormLinkSnapshot;
use App\Domains\Flow\DTOs\FormSubmitter;
use App\Domains\Flow\Enums\FormSubmissionStatus;
use App\Domains\Flow\Translations\FormTextTranslator;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Services\FormLinkTokenService;
use App\Domains\Forms\Services\FormTextLocalizer;
use App\Domains\Forms\Validation\FormFieldType;
use App\Domains\Forms\Validation\FormSchemaRules;
use App\Domains\Forms\Validation\FormUploadLimits;
use App\Domains\Forms\Validation\InvalidFormSchemaException;
use SensitiveParameter;

/**
 * Opens a form link: gives the contact the form their session was sent, in their language (spec
 * `forms-data-collection`).
 *
 * The form is the version the session's marker recorded when the node sent the link, never the form's current one,
 * so a contact fills in what they were asked and the submission is checked against the same schema. The checks are
 * {@see FormLinkResolver}'s, in the submission path's order. Opening writes nothing — no lock, no use mark, no change
 * of the session — so a link may be opened any number of times until it is answered; one already answered, or a
 * session that moved on, is refused as closed.
 *
 * Each file field of the form goes out with the MIME types the server will take for it ({@see FormUploadLimits}), so the
 * file picker's hint is the server's own list and never a copy of it.
 */
final readonly class FormDisplayService
{
    public function __construct(
        private FormLinkResolver $resolver,
        private FormLinkTokenService $tokens,
        private CurrentAssistantInterface $currentAssistant,
        private LanguageResolverInterface $languages,
        private FormTextTranslator $texts,
        private FormTextLocalizer $localizer,
        private FormUploadLimits $limits,
    ) {
    }

    /**
     * @param  string|null  $formId  the form the client says it shows (the Mini App's route); null when it names none
     * @param  FormSubmitter|null  $submitter  who opens it, as a messenger vouched for it; required for a Telegram link
     */
    public function open(
        #[SensitiveParameter]
        string $token,
        FormLinkAudience $audience,
        ?string $formId = null,
        ?FormSubmitter $submitter = null,
    ): FormDisplayOutcome {
        $context = $this->resolver->resolve($token, $audience, $submitter);

        if (FormSubmissionStatus::Expired === $context) {
            return $this->expired($token, $audience);
        }

        if ($context instanceof FormSubmissionStatus) {
            return FormDisplayOutcome::refused($context);
        }

        // The assistant's own overrides of the texts need it.
        $this->currentAssistant->set($context->assistant);

        $language = $this->languages->resolve($context->contact, $context->session);

        if ($this->tokens->isUsed($context->claims)) {
            return FormDisplayOutcome::refused(FormSubmissionStatus::Closed, $language);
        }

        $snapshot = $this->resolver->snapshot($context, $token, $audience, $formId);

        if ($snapshot instanceof FormSubmissionStatus) {
            return FormDisplayOutcome::refused($snapshot, $language);
        }

        return $this->shown($snapshot, $language);
    }

    /**
     * An expired link is refused as always, in the language of the contact it names when it names one of this tenant.
     */
    private function expired(
        #[SensitiveParameter]
        string $token,
        FormLinkAudience $audience,
    ): FormDisplayOutcome {
        $context = $this->resolver->expiredContext($token, $audience);

        if (null === $context) {
            return FormDisplayOutcome::refused(FormSubmissionStatus::Expired);
        }

        $this->currentAssistant->set($context->assistant);

        return FormDisplayOutcome::refused(FormSubmissionStatus::Expired, $this->languages->resolve($context->contact, $context->session));
    }

    private function shown(FormLinkSnapshot $snapshot, string $language): FormDisplayOutcome
    {
        $localized = $this->localizer->localize($snapshot->version->schema, $this->texts->forLanguage($language));
        $fields    = is_array($localized['fields'] ?? null) ? array_values($localized['fields']) : [];

        return FormDisplayOutcome::shown((string) $snapshot->version->form_id, $language, $fields, $this->acceptedMimeTypes($snapshot->version->schema));
    }

    /**
     * @param  array<array-key, mixed>  $schema
     *
     * @return array<string, list<string>>
     */
    private function acceptedMimeTypes(array $schema): array
    {
        try {
            $fields = FormSchemaRules::fromSchema($schema)->fields;
        } catch (InvalidFormSchemaException) {
            return [];
        }

        $accept = [];

        foreach ($fields as $field) {
            if (FormFieldType::File === $field->type) {
                $accept[$field->id] = $this->limits->acceptedMimeTypes($field->validation);
            }
        }

        return $accept;
    }
}
