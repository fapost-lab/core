<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tma;

use App\Domains\Channels\Telegram\MiniApp\TelegramMiniAppIdentity;
use App\Domains\Flow\DTOs\FormSubmitter;
use App\Domains\Flow\Exceptions\SessionLockTimeoutException;
use App\Domains\Flow\Services\FormDisplayService;
use App\Domains\Flow\Services\FormSubmissionService;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Forms\FormSubmissionResponse;
use App\Http\Requests\SubmitFormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Telegram Mini App's form endpoints, behind `tma.auth` (initData verified against one of the tenant's bots).
 *
 * `show` opens the link's form ({@see FormDisplayService}): the schema of the version the session was sent, in the
 * contact's language, without the form's internal name. `submit` is the submission path
 * ({@see FormSubmissionService}). In both, the person the initData names must be the session's contact on a channel
 * of the session's assistant, and the link's token is the one the node sent.
 */
final class TmaFormController extends Controller
{
    public function show(Request $request, FormDisplayService $display, string $formId): JsonResponse
    {
        $token = $request->validate([
            'token' => ['required', 'string', 'max:' . SubmitFormRequest::MAX_TOKEN_LENGTH],
        ])['token'];

        $outcome = $display->open($token, FormLinkAudience::Telegram, $formId, $this->submitter($request));

        if (null !== $outcome->refusal) {
            return FormSubmissionResponse::refused($outcome->refusal);
        }

        return response()->json([
            'id'       => $outcome->formId,
            'language' => $outcome->language,
            'fields'   => $outcome->fields,
        ]);
    }

    public function submit(SubmitFormRequest $request, FormSubmissionService $submissions, string $formId): JsonResponse
    {
        try {
            return FormSubmissionResponse::from($submissions->submit(
                $request->token(),
                FormLinkAudience::Telegram,
                $request->answers(),
                $formId,
                $this->submitter($request),
            ));
        } catch (SessionLockTimeoutException) {
            return FormSubmissionResponse::busy();
        }
    }

    /**
     * Who the Mini App's launch data says is opening it; null when it names no person.
     */
    private function submitter(Request $request): ?FormSubmitter
    {
        $identity = $request->attributes->get(TelegramMiniAppIdentity::REQUEST_ATTRIBUTE);

        return $identity instanceof TelegramMiniAppIdentity && null !== $identity->initData->userId
            ? new FormSubmitter($identity->channelId, (string) $identity->initData->userId)
            : null;
    }
}
