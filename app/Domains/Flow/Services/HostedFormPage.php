<?php

declare(strict_types=1);

namespace App\Domains\Flow\Services;

use App\Domains\Flow\DTOs\FormDisplayOutcome;
use App\Domains\Flow\DTOs\HostedFormPageData;
use App\Domains\Flow\Enums\FormSubmissionStatus;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Enums\FormPageText;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Assembles the hosted form page for a link a contact opened outside Telegram (spec `forms-data-collection`): the form
 * of {@see FormDisplayService}, or the page that says why the link shows none.
 *
 * Every text of the page is a system translation ({@see FormPageText}) read by {@see FormPageTexts} in the contact's language;
 * a link that names no session of this tenant has no contact, so its page speaks the tenant's content base language. Opening writes
 * nothing: the page is safe for a messenger to fetch as a link preview.
 */
final readonly class HostedFormPage
{
    public function __construct(
        private FormDisplayService $display,
        private FormPageTexts $pageTexts,
    ) {
    }

    public function open(
        #[SensitiveParameter]
        string $token,
    ): HostedFormPageData {
        $outcome = $this->display->open($token, FormLinkAudience::Hosted);

        return $this->assemble($outcome);
    }

    /**
     * The page of a link that cannot be one of ours (too long to be read, say), without asking the form path.
     */
    public function notFound(): HostedFormPageData
    {
        return $this->assemble(FormDisplayOutcome::refused(FormSubmissionStatus::NotFound));
    }

    /**
     * The page of a throttled opening: no link was read, so it speaks the tenant's content base language.
     */
    public function throttled(): HostedFormPageData
    {
        $language = $this->pageTexts->language(null);
        $texts    = $this->pageTexts->forLanguage($language, [FormPageText::Title, FormPageText::Throttled]);

        return new HostedFormPageData(
            Response::HTTP_TOO_MANY_REQUESTS,
            $language,
            $texts,
            heading: $texts[FormPageText::Title->slot()],
            body: $texts[FormPageText::Throttled->slot()],
        );
    }

    private function assemble(FormDisplayOutcome $outcome): HostedFormPageData
    {
        $language = $this->pageTexts->language($outcome->language);

        if (null === $outcome->refusal) {
            return new HostedFormPageData(
                Response::HTTP_OK,
                $language,
                $this->pageTexts->forLanguage($language),
                $outcome->formId,
                $outcome->fields,
                $outcome->accept,
            );
        }

        [$status, $title, $body] = match ($outcome->refusal) {
            FormSubmissionStatus::Expired => [Response::HTTP_GONE, FormPageText::ExpiredTitle, FormPageText::ExpiredBody],
            FormSubmissionStatus::Closed  => [Response::HTTP_CONFLICT, FormPageText::ClosedTitle, FormPageText::ClosedBody],
            // Not found, and what a hosted link cannot meet (the others are the Mini App's or a submission's): the page says nothing more.
            default => [Response::HTTP_NOT_FOUND, FormPageText::NotFoundTitle, FormPageText::NotFoundBody],
        };

        $texts = $this->pageTexts->forLanguage($language, [FormPageText::Title, $title, $body]);

        return new HostedFormPageData($status, $language, $texts, heading: $texts[$title->slot()], body: $texts[$body->slot()]);
    }
}
