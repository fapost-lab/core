<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tma;

use App\Domains\Channels\Telegram\MiniApp\TelegramMiniAppIdentity;
use App\Domains\Flow\DTOs\FormSubmitter;
use App\Domains\Flow\Exceptions\SessionLockTimeoutException;
use App\Domains\Flow\Services\FormSubmissionService;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Forms\FormSubmissionResponse;
use App\Http\Requests\SubmitFormRequest;
use Illuminate\Http\JsonResponse;

/**
 * The Telegram Mini App's form endpoints, behind `tma.auth` (initData verified against one of the tenant's bots).
 *
 * `show` is still a stub with a hardcoded form: loading the real schema is a later item of spec
 * `forms-data-collection`. `submit` is the real submission path ({@see FormSubmissionService}): the person the
 * initData names must be the session's contact on a channel of the session's assistant.
 */
final class TmaFormController extends Controller
{
    public function show(string $formId): JsonResponse
    {
        return response()->json([
            'form_id' => $formId,
            'title'   => 'Employee survey',
            'fields'  => [
                [
                    'id'          => 'f1',
                    'type'        => 'text',
                    'label'       => 'Full name',
                    'required'    => true,
                    'placeholder' => 'Enter your name',
                ],
                [
                    'id'       => 'f2',
                    'type'     => 'select',
                    'label'    => 'Department',
                    'required' => true,
                    'options'  => ['HR', 'Engineering', 'Sales'],
                ],
                [
                    'id'       => 'f3',
                    'type'     => 'checkbox',
                    'label'    => 'I agree to the terms',
                    'required' => true,
                ],
            ],
        ]);
    }

    public function submit(SubmitFormRequest $request, FormSubmissionService $submissions, string $formId): JsonResponse
    {
        $identity  = $request->attributes->get(TelegramMiniAppIdentity::REQUEST_ATTRIBUTE);
        $submitter = $identity instanceof TelegramMiniAppIdentity && null !== $identity->initData->userId
            ? new FormSubmitter($identity->channelId, (string) $identity->initData->userId)
            : null;

        try {
            return FormSubmissionResponse::from($submissions->submit(
                $request->token(),
                FormLinkAudience::Telegram,
                $request->answers(),
                $formId,
                $submitter,
            ));
        } catch (SessionLockTimeoutException) {
            return FormSubmissionResponse::busy();
        }
    }
}
