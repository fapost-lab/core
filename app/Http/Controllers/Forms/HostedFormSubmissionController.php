<?php

declare(strict_types=1);

namespace App\Http\Controllers\Forms;

use App\Domains\Flow\Exceptions\SessionLockTimeoutException;
use App\Domains\Flow\Services\FormSubmissionService;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Http\Controllers\Controller;
use App\Http\Requests\SubmitFormRequest;
use Illuminate\Http\JsonResponse;

/**
 * `POST f/submit` — a submission from the hosted form page, whose single-use link token is its only credential.
 */
final class HostedFormSubmissionController extends Controller
{
    public function __invoke(SubmitFormRequest $request, FormSubmissionService $submissions): JsonResponse
    {
        try {
            return FormSubmissionResponse::from(
                $submissions->submit($request->token(), FormLinkAudience::Hosted, $request->answers()),
            );
        } catch (SessionLockTimeoutException) {
            return FormSubmissionResponse::busy();
        }
    }
}
