<?php

declare(strict_types=1);

namespace App\Domains\Flow\Services;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Assistant\Models\Assistant;
use App\Domains\Channels\Models\Channel;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Concurrency\LockScope;
use App\Domains\Flow\Contracts\FlowExecutionGuardInterface;
use App\Domains\Flow\Contracts\FlowSessionRepositoryInterface;
use App\Domains\Flow\Contracts\FormSubmissionContinuationSchedulerInterface;
use App\Domains\Flow\Contracts\LanguageResolverInterface;
use App\Domains\Flow\DTOs\FormSubmissionOutcome;
use App\Domains\Flow\DTOs\FormSubmitter;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Enums\FormSubmissionStatus;
use App\Domains\Flow\Exceptions\OptimisticLockConflictException;
use App\Domains\Flow\Handlers\FormNodeHandler;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Orchestration\FormSubmissionResumer;
use App\Domains\Flow\Translations\FormTextTranslator;
use App\Domains\Forms\DTOs\FormLinkBinding;
use App\Domains\Forms\DTOs\FormLinkClaims;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Enums\FormLinkCheck;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Forms\Services\FormLinkTokenService;
use App\Domains\Forms\Validation\FormAnswerValidator;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use Illuminate\Database\ConnectionResolverInterface;
use SensitiveParameter;

/**
 * Accepts a contact's form submission for the session that sent the form, and hands the session on to its
 * continuation — the submission path of the `form` node (spec `forms-data-collection`).
 *
 * The token is all the request names. {@see FormLinkTokenService::inspect()} reads which session it was issued for;
 * the expected binding is then built from that session (the current tenant, the session, its current node and the
 * form version its marker recorded) and the token verified against it, so the token is never its own proof.
 *
 * Everything that decides happens under the session's lock ({@see LockScope::ofSession()}, the one inbound messages
 * take): the session must still wait at the form's node for this link; the answers are checked against the version
 * the link was sent under, in the session's language, before anything is written, so an invalid submission burns no
 * link. Then one short transaction marks the token used (the submission id is the token's own id) and writes
 * `system.form.{node}.submission` = {id, answers}; the run itself goes on in a job queued after the commit
 * ({@see FormSubmissionResumer}). A repeat of an accepted submission is answered as accepted and moves nothing: a
 * recorded submission the run has not taken yet gets its continuation queued again, one already taken gets nothing.
 */
final readonly class FormSubmissionService
{
    public function __construct(
        private FormLinkTokenService $tokens,
        private TenantContextInterface $tenants,
        private FlowSessionRepositoryInterface $sessions,
        private FlowExecutionGuardInterface $guard,
        private CurrentAssistantInterface $currentAssistant,
        private LanguageResolverInterface $languages,
        private FormRepository $forms,
        private FormAnswerValidator $validator,
        private FormTextTranslator $texts,
        private FormSubmissionContinuationSchedulerInterface $continuation,
        private ConnectionResolverInterface $db,
    ) {
    }

    /**
     * @param  array<array-key, mixed>  $answers  the answers by field id, as the client sent them
     * @param  string|null  $formId  the form the client says it shows (the Mini App's route); null when it names none
     * @param  FormSubmitter|null  $submitter  who submits, as a messenger vouched for it; required for a Telegram link
     *
     * @throws \App\Domains\Flow\Exceptions\SessionLockTimeoutException when the session's lock stays busy
     */
    public function submit(
        #[SensitiveParameter]
        string $token,
        FormLinkAudience $audience,
        array $answers,
        ?string $formId = null,
        ?FormSubmitter $submitter = null,
    ): FormSubmissionOutcome {
        $inspection = $this->tokens->inspect($token, $audience);
        $claims     = $inspection->claims;

        if (FormLinkCheck::Expired === $inspection->check) {
            return FormSubmissionOutcome::refused(FormSubmissionStatus::Expired);
        }

        $tenantId = $this->tenants->get()->getId();

        if (! $inspection->isValid() || null === $claims || ! hash_equals($tenantId, $claims->binding->tenantId)) {
            return FormSubmissionOutcome::refused(FormSubmissionStatus::NotFound);
        }

        $session = $this->sessions->findById($claims->binding->sessionId);

        if (null === $session || $tenantId !== (string) $session->tenant_id || null === $session->contact_id) {
            return FormSubmissionOutcome::refused(FormSubmissionStatus::NotFound);
        }

        $contact   = Contact::query()->find($session->contact_id);
        $assistant = Assistant::query()->find($session->assistant_id);

        if (! $contact instanceof Contact || ! $assistant instanceof Assistant) {
            return FormSubmissionOutcome::refused(FormSubmissionStatus::NotFound);
        }

        if (FormLinkAudience::Telegram === $audience && ! $this->isTheContact($submitter, $contact, $session)) {
            return FormSubmissionOutcome::refused(FormSubmissionStatus::Forbidden);
        }

        // The assistant's own overrides of the validation texts, and of what the run sends next, need it.
        $this->currentAssistant->set($assistant);

        return $this->guard->runInScope(
            LockScope::ofSession($session),
            fn (): FormSubmissionOutcome => $this->record($session, $contact, $claims, $token, $audience, $answers, $formId),
        );
    }

    /**
     * The part under the session's lock: the session re-read, the repeat answered, the answers checked and recorded.
     *
     * @param  array<array-key, mixed>  $answers
     */
    private function record(
        FlowSession $session,
        Contact $contact,
        FormLinkClaims $claims,
        #[SensitiveParameter]
        string $token,
        FormLinkAudience $audience,
        array $answers,
        ?string $formId,
    ): FormSubmissionOutcome {
        $session->refresh();

        $nodeId       = $claims->binding->nodeId;
        $submissionId = $claims->tokenId;
        $tenantId     = (string) $session->tenant_id;

        if (FormSubmissionResumer::holds($session, $nodeId, $submissionId)) {
            // Recorded before, not taken yet: the continuation may have been lost, so it is queued again.
            $this->continuation->schedule($tenantId, (string) $session->getKey(), $nodeId, $submissionId);

            return FormSubmissionOutcome::accepted($submissionId);
        }

        if ($this->tokens->isUsed($claims)) {
            return FormSubmissionOutcome::accepted($submissionId);
        }

        $marker = data_get($session->state ?? [], FormNodeHandler::markerKey($nodeId));

        if (FlowSessionStatus::WaitingInput !== $session->status
            || $nodeId !== $session->current_node_id
            || ! is_array($marker)
            || ! is_string($marker['form_id'] ?? null)
            || ! is_int($marker['form_version'] ?? null)
            || $audience->value !== ($marker['audience'] ?? null)
            || array_key_exists('submission', $marker)) {
            return FormSubmissionOutcome::refused(FormSubmissionStatus::Closed);
        }

        if (null !== $formId && mb_strtolower($formId) !== mb_strtolower($marker['form_id'])) {
            return FormSubmissionOutcome::refused(FormSubmissionStatus::NotFound);
        }

        $expected = new FormLinkBinding($tenantId, (string) $session->getKey(), $nodeId, $marker['form_version']);
        $check    = $this->tokens->verify($token, $audience, $expected)->check;

        if (FormLinkCheck::Valid !== $check) {
            return FormSubmissionOutcome::refused(FormLinkCheck::Expired === $check ? FormSubmissionStatus::Expired : FormSubmissionStatus::NotFound);
        }

        $version = $this->forms->findVersion($marker['form_id'], (string) $session->assistant_id, $marker['form_version']);

        if (null === $version) {
            return FormSubmissionOutcome::refused(FormSubmissionStatus::Closed);
        }

        $result = $this->validator->validate(
            $version,
            $answers,
            $this->texts->forLanguage($this->languages->resolve($contact, $session)),
        );

        if (! $result->passes()) {
            return FormSubmissionOutcome::invalid($result->errors());
        }

        try {
            return $this->db->connection()->transaction(function () use ($session, $token, $expected, $audience, $nodeId, $submissionId, $tenantId, $result): FormSubmissionOutcome {
                $use = $this->tokens->consume($token, $expected, $audience);

                if (FormLinkCheck::Used === $use) {
                    return FormSubmissionOutcome::accepted($submissionId);
                }

                if (FormLinkCheck::Valid !== $use) {
                    return FormSubmissionOutcome::refused(FormLinkCheck::Expired === $use ? FormSubmissionStatus::Expired : FormSubmissionStatus::NotFound);
                }

                $state = $session->state ?? [];
                data_set($state, FormNodeHandler::markerKey($nodeId) . '.submission', [
                    'id'      => $submissionId,
                    'answers' => $result->answers(),
                ]);

                $session->saveWithOptimisticLock(['state' => $state]);

                $this->continuation->schedule($tenantId, (string) $session->getKey(), $nodeId, $submissionId);

                return FormSubmissionOutcome::accepted($submissionId);
            });
        } catch (OptimisticLockConflictException) {
            // Another worker wrote the session in between: the rollback took the token's mark back with it.
            return FormSubmissionOutcome::refused(FormSubmissionStatus::Busy);
        }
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
