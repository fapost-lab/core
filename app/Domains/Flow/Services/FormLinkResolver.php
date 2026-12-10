<?php

declare(strict_types=1);

namespace App\Domains\Flow\Services;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Channels\Models\Channel;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Contracts\FlowSessionRepositoryInterface;
use App\Domains\Flow\DTOs\FormLinkContext;
use App\Domains\Flow\DTOs\FormLinkSnapshot;
use App\Domains\Flow\DTOs\FormSubmitter;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Enums\FormSubmissionStatus;
use App\Domains\Flow\Handlers\FormNodeHandler;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Forms\DTOs\FormLinkBinding;
use App\Domains\Forms\DTOs\FormLinkClaims;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Enums\FormLinkCheck;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Forms\Services\FormLinkTokenService;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use SensitiveParameter;

/**
 * Reads a form link back to the session that sent it, for the two paths that take a link: opening the form
 * ({@see FormDisplayService}) and submitting it ({@see FormSubmissionService}). Both run these checks in the same
 * order. The one difference is a link that was already used: opening it is refused 409 closed
 * ({@see FormDisplayService} checks `isUsed`), while submitting it again is answered as an accepted repeat
 * ({@see FormSubmissionService}).
 *
 * It writes nothing and takes no lock. {@see resolve()} is the part that needs only the token and the person opening
 * it; {@see snapshot()} is the part that reads the marker of the context's session, as fresh as the caller left
 * it (the submission path re-reads it under the lock). Neither trusts the token as its own proof: the
 * binding the token is verified against is built from the session and its marker.
 */
final readonly class FormLinkResolver
{
    public function __construct(
        private FormLinkTokenService $tokens,
        private TenantContextInterface $tenants,
        private FlowSessionRepositoryInterface $sessions,
        private FormRepository $forms,
    ) {
    }

    /**
     * The session, contact and assistant a link names, once the link is good and, for a Telegram link, the person who
     * opened it is the contact; otherwise why it is refused.
     *
     * @param  FormSubmitter|null  $submitter  who opens it, as a messenger vouched for it; required for a Telegram link
     */
    public function resolve(
        #[SensitiveParameter]
        string $token,
        FormLinkAudience $audience,
        ?FormSubmitter $submitter,
    ): FormLinkContext|FormSubmissionStatus {
        $inspection = $this->tokens->inspect($token, $audience);
        $claims     = $inspection->claims;

        $tenantId = $this->tenants->get()->getId();

        if (null === $claims || ! hash_equals($tenantId, $claims->binding->tenantId)) {
            return FormSubmissionStatus::NotFound;
        }

        if (FormLinkCheck::Expired === $inspection->check) {
            return FormSubmissionStatus::Expired;
        }

        if (! $inspection->isValid()) {
            return FormSubmissionStatus::NotFound;
        }

        $context = $this->contextOf($claims);

        if (null === $context) {
            return FormSubmissionStatus::NotFound;
        }

        if (FormLinkAudience::Telegram === $audience && ! $this->isTheContact($submitter, $context->contact, $context->session)) {
            return FormSubmissionStatus::Forbidden;
        }

        return $context;
    }

    /**
     * The session, contact and assistant an expired link of this tenant names, so its refusal can be in the contact's
     * language; null when the link is not expired, not this tenant's, or names no session of it. It only reads: the
     * link stays refused as expired and nobody is vouched for.
     */
    public function expiredContext(
        #[SensitiveParameter]
        string $token,
        FormLinkAudience $audience,
    ): ?FormLinkContext {
        $inspection = $this->tokens->inspect($token, $audience);
        $claims     = $inspection->claims;

        if (FormLinkCheck::Expired !== $inspection->check || null === $claims
            || ! hash_equals($this->tenants->get()->getId(), $claims->binding->tenantId)) {
            return null;
        }

        return $this->contextOf($claims);
    }

    /**
     * The form version the session's marker recorded for this link, with the binding the token was verified against;
     * otherwise why it is refused: the session no longer waits at the form for this link (or the link was answered),
     * the link names another form than the one asked for, the token does not match what the session sent, or the
     * version is gone.
     *
     * @param  string|null  $formId  the form the client says it shows; null when it names none
     */
    public function snapshot(
        FormLinkContext $context,
        #[SensitiveParameter]
        string $token,
        FormLinkAudience $audience,
        ?string $formId,
    ): FormLinkSnapshot|FormSubmissionStatus {
        $session = $context->session;
        $nodeId  = $context->claims->binding->nodeId;
        $marker  = data_get($session->state ?? [], FormNodeHandler::markerKey($nodeId));

        if (FlowSessionStatus::WaitingInput !== $session->status
            || $nodeId !== $session->current_node_id
            || ! is_array($marker)
            || ! is_string($marker['form_id'] ?? null)
            || ! is_int($marker['form_version'] ?? null)
            || $audience->value !== ($marker['audience'] ?? null)
            || array_key_exists('submission', $marker)) {
            return FormSubmissionStatus::Closed;
        }

        if (null !== $formId && mb_strtolower($formId) !== mb_strtolower($marker['form_id'])) {
            return FormSubmissionStatus::NotFound;
        }

        $expected = new FormLinkBinding((string) $session->tenant_id, (string) $session->getKey(), $nodeId, $marker['form_version']);
        $check    = $this->tokens->verify($token, $audience, $expected)->check;

        if (FormLinkCheck::Valid !== $check) {
            return FormLinkCheck::Expired === $check ? FormSubmissionStatus::Expired : FormSubmissionStatus::NotFound;
        }

        $version = $this->forms->findVersion($marker['form_id'], (string) $session->assistant_id, $marker['form_version']);

        return null === $version ? FormSubmissionStatus::Closed : new FormLinkSnapshot($version, $expected);
    }

    private function contextOf(FormLinkClaims $claims): ?FormLinkContext
    {
        $session = $this->sessions->findById($claims->binding->sessionId);

        if (null === $session || $this->tenants->get()->getId() !== (string) $session->tenant_id || null === $session->contact_id) {
            return null;
        }

        $contact   = Contact::query()->find($session->contact_id);
        $assistant = Assistant::query()->find($session->assistant_id);

        if (! $contact instanceof Contact || ! $assistant instanceof Assistant) {
            return null;
        }

        return new FormLinkContext($claims, $session, $contact, $assistant);
    }

    /**
     * Whether the person a messenger vouched for is the session's contact: the channel that signed the launch data
     * belongs to the session's assistant and is of the contact's platform, and the person's id there is the contact's.
     */
    private function isTheContact(?FormSubmitter $submitter, Contact $contact, FlowSession $session): bool
    {
        if (null === $submitter || '' === $submitter->externalUserId) {
            return false;
        }

        $channel = Channel::query()->whereKey($submitter->channelId)->first(['assistant_id', 'type']);

        return $channel instanceof Channel
            && (string) $channel->assistant_id === (string) $session->assistant_id
            && $channel->getType() === $contact->platform
            && hash_equals((string) $contact->external_id, $submitter->externalUserId);
    }
}
