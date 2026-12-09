<?php

declare(strict_types=1);

namespace App\Domains\Flow\Services;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Flow\Concurrency\LockScope;
use App\Domains\Flow\Contracts\FlowExecutionGuardInterface;
use App\Domains\Flow\Contracts\FormSubmissionContinuationSchedulerInterface;
use App\Domains\Flow\Contracts\LanguageResolverInterface;
use App\Domains\Flow\DTOs\FormLinkContext;
use App\Domains\Flow\DTOs\FormSubmissionOutcome;
use App\Domains\Flow\DTOs\FormSubmitter;
use App\Domains\Flow\Enums\FormSubmissionStatus;
use App\Domains\Flow\Exceptions\FormUploadClaimException;
use App\Domains\Flow\Exceptions\OptimisticLockConflictException;
use App\Domains\Flow\Handlers\FormNodeHandler;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Orchestration\FormSubmissionResumer;
use App\Domains\Flow\Translations\FormTextTranslator;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Enums\FormLinkCheck;
use App\Domains\Forms\Repositories\FormSubmissionRepository;
use App\Domains\Forms\Services\FormLinkTokenService;
use App\Domains\Forms\Validation\FormAnswerValidator;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use SensitiveParameter;

/**
 * Accepts a contact's form submission for the session that sent the form, and hands the session on to its
 * continuation — the submission path of the `form` node (spec `forms-data-collection`).
 *
 * The token is all the request names. {@see FormLinkResolver} reads which session it was issued for ({@see FormLinkTokenService::inspect()});
 * the expected binding is then built from that session (the current tenant, the session, its current node and the
 * form version its marker recorded) and the token verified against it, so the token is never its own proof.
 *
 * Everything that decides happens under the session's lock ({@see LockScope::ofSession()}, the one inbound messages
 * take): the session must still wait at the form's node for this link; the answers are checked against the version
 * the link was sent under, in the session's language, before anything is written, so an invalid submission burns no
 * link. Then one short transaction marks the token used (the submission id is the token's own id), stores the answers
 * as a `form_submissions` row for the operator's export ({@see FormSubmissionRepository}), and writes
 * `system.form.{node}.submission` = {id, answers}; the run itself goes on in a job queued after the commit
 * ({@see FormSubmissionResumer}) and, on the same commit, one entry in the conversation transcript
 * ({@see FormSubmissionTranscript}). A repeat of an accepted submission is answered as accepted and moves nothing: a
 * recorded submission the run has not taken yet gets its continuation queued again, one already taken gets nothing.
 */
final readonly class FormSubmissionService
{
    public function __construct(
        private FormLinkTokenService $tokens,
        private FlowExecutionGuardInterface $guard,
        private CurrentAssistantInterface $currentAssistant,
        private LanguageResolverInterface $languages,
        private FormLinkResolver $resolver,
        private FormAnswerValidator $validator,
        private FormTextTranslator $texts,
        private FormSubmissionContinuationSchedulerInterface $continuation,
        private FormSubmissionTranscript $transcript,
        private FormSubmissionRepository $submissions,
        private FormUploadClaimer $claimer,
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
        $context = $this->resolver->resolve($token, $audience, $submitter);

        if ($context instanceof FormSubmissionStatus) {
            return FormSubmissionOutcome::refused($context);
        }

        // The assistant's own overrides of the validation texts, and of what the run sends next, need it.
        $this->currentAssistant->set($context->assistant);

        return $this->guard->runInScope(
            LockScope::ofSession($context->session),
            fn (): FormSubmissionOutcome => $this->record($context->session, $context, $token, $audience, $answers, $formId, $submitter),
        );
    }

    /**
     * The part under the session's lock: the session re-read, the repeat answered, the answers checked and recorded.
     *
     * @param  array<array-key, mixed>  $answers
     */
    private function record(
        FlowSession $session,
        FormLinkContext $context,
        #[SensitiveParameter]
        string $token,
        FormLinkAudience $audience,
        array $answers,
        ?string $formId,
        ?FormSubmitter $submitter,
    ): FormSubmissionOutcome {
        $session->refresh();

        $claims       = $context->claims;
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

        $snapshot = $this->resolver->snapshot($context, $token, $audience, $formId);

        if ($snapshot instanceof FormSubmissionStatus) {
            return FormSubmissionOutcome::refused($snapshot);
        }

        $expected = $snapshot->expected;
        $version  = $snapshot->version;

        $texts  = $this->texts->forLanguage($this->languages->resolve($context->contact, $session));
        $result = $this->validator->validate($version, $answers, $texts);

        if (! $result->passes()) {
            return FormSubmissionOutcome::invalid($result->errors());
        }

        // A file answer lists handles: each must be an unclaimed upload of this link for this field. Checked before
        // anything is written, so a wrong handle is a 422 on its field and burns no link.
        $uploadProblems = $this->claimer->problems($submissionId, $version, $result->answers(), $texts);

        if ([] !== $uploadProblems) {
            return FormSubmissionOutcome::invalid($uploadProblems);
        }

        try {
            return $this->db->connection()->transaction(function () use ($session, $token, $expected, $audience, $nodeId, $submissionId, $tenantId, $result, $version, $submitter, $texts): FormSubmissionOutcome {
                $use = $this->tokens->consume($token, $expected, $audience);

                if (FormLinkCheck::Used === $use) {
                    return FormSubmissionOutcome::accepted($submissionId);
                }

                if (FormLinkCheck::Valid !== $use) {
                    return FormSubmissionOutcome::refused(FormLinkCheck::Expired === $use ? FormSubmissionStatus::Expired : FormSubmissionStatus::NotFound);
                }

                // Handles to descriptors before anything is stored: the state, the submission row and the transcript hold files.
                // The rows are read FOR UPDATE here, so a handle claimed or deleted since the check above is found out now;
                // the exception rolls the token's mark back with the rest.
                $answers = $this->claimer->claim($submissionId, $version, $result->answers(), $texts, CarbonImmutable::now());

                $state = $session->state ?? [];
                data_set($state, FormNodeHandler::markerKey($nodeId) . '.submission', [
                    'id'      => $submissionId,
                    'answers' => $answers,
                ]);

                $session->saveWithOptimisticLock(['state' => $state]);

                // In the transaction, so a lost optimistic lock takes the row back with the token's mark.
                $this->submissions->record(
                    $tenantId,
                    $submissionId,
                    (string) $version->form_id,
                    (int) $version->version,
                    (string) $session->contact_id,
                    $answers,
                    CarbonImmutable::now(),
                );

                // Registered ahead of the continuation, so the entry is queued before anything the run says next. A
                // rollback drops it with the rest, and a repeat never reaches this branch: one entry per submission.
                $this->db->connection()->afterCommit(
                    fn () => $this->transcript->record($session, $version, $nodeId, $submissionId, $answers, $submitter, $texts),
                );

                $this->continuation->schedule($tenantId, (string) $session->getKey(), $nodeId, $submissionId);

                return FormSubmissionOutcome::accepted($submissionId);
            });
        } catch (FormUploadClaimException $exception) {
            // An upload was claimed or removed between the check and the transaction; the rollback took the mark back.
            return FormSubmissionOutcome::invalid($exception->errors);
        } catch (OptimisticLockConflictException) {
            // Another worker wrote the session in between: the rollback took the token's mark back with it.
            return FormSubmissionOutcome::refused(FormSubmissionStatus::Busy);
        }
    }
}
