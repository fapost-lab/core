<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tma;

use App\Domains\Channels\Telegram\MiniApp\TelegramMiniAppIdentity;
use App\Domains\Flow\DTOs\FormSubmitter;
use App\Domains\Flow\Exceptions\SessionLockTimeoutException;
use App\Domains\Flow\Services\FormDisplayService;
use App\Domains\Flow\Services\FormPageTexts;
use App\Domains\Flow\Services\FormSubmissionService;
use App\Domains\Flow\Services\FormUploadService;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Forms\FormSubmissionResponse;
use App\Http\Controllers\Forms\FormUploadResponse;
use App\Http\Requests\SubmitFormRequest;
use App\Http\Requests\UploadFormFileRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The Telegram Mini App's form endpoints, behind `tma.auth` (initData verified against one of the tenant's bots).
 *
 * `show` opens the link's form ({@see FormDisplayService}): the schema of the version the session was sent, in the
 * contact's language, without the form's internal name. Every answer of it, a refusal and a missing token included,
 * carries `language` and `texts`, the screen's own words ({@see FormPageTexts}). `submit` is the submission path
 * ({@see FormSubmissionService}) and `upload` takes the files its file fields name first. In both, the person the initData names must be the session's contact on a channel
 * of the session's assistant, and the link's token is the one the node sent.
 */
final class TmaFormController extends Controller
{
    public function show(Request $request, FormDisplayService $display, FormPageTexts $pageTexts, string $formId): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'token' => ['required', 'string', 'max:' . SubmitFormRequest::MAX_TOKEN_LENGTH],
        ]);

        if ($validator->fails()) {
            // No token, so no session and no contact: the page speaks the tenant's language and says the link is incomplete.
            return $this->withTexts(
                new JsonResponse(['message' => $validator->errors()->first(), 'errors' => $validator->errors()->toArray()], 422),
                $pageTexts,
                null,
            );
        }

        $outcome = $display->open((string) $validator->validated()['token'], FormLinkAudience::Telegram, $formId, $this->submitter($request));

        if (null !== $outcome->refusal) {
            return $this->withTexts(FormSubmissionResponse::refused($outcome->refusal), $pageTexts, $outcome->language);
        }

        return $this->withTexts(response()->json([
            'id'       => $outcome->formId,
            'language' => $outcome->language,
            'fields'   => $outcome->fields,
            'accept'   => (object) $outcome->accept,
        ]), $pageTexts, $outcome->language);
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
     * A file for one of the form's file fields, before the submission that names its handle
     * ({@see FormUploadService}); the same checks of the person and the link as `submit`.
     */
    public function upload(UploadFormFileRequest $request, FormUploadService $uploads, string $formId): JsonResponse
    {
        return FormUploadResponse::from($uploads->receive(
            $request->token(),
            FormLinkAudience::Telegram,
            $request->field(),
            $request->uploadedFile(),
            $formId,
            $this->submitter($request),
        ));
    }

    /**
     * The answer with the page's texts in the contact's language (the tenant's content base language when the link names
     * no contact) and that language, on a refusal as on a form; the Mini App's only words of its own are for the answers
     * that never reach this controller (a refused initData, a throttle).
     */
    private function withTexts(JsonResponse $response, FormPageTexts $pageTexts, ?string $contactLanguage): JsonResponse
    {
        $language = $pageTexts->language($contactLanguage);

        return $response->setData([
            ...$response->getData(true),
            'language' => $language,
            'texts'    => $pageTexts->forLanguage($language),
        ]);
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
