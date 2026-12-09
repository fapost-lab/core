<?php

declare(strict_types=1);

namespace App\Http\Controllers\Forms;

use App\Domains\Flow\DTOs\FormUploadOutcome;
use App\Domains\Flow\Enums\FormSubmissionStatus;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The HTTP answer to a file upload, the same for the Mini App and the hosted page.
 *
 * `201` with `{handle, name, size, mime}` for a stored file; `422` with `{status: "invalid", errors}` for a file the
 * field refuses (`errors.file`) or a field that is not a file field of the form (`errors.field`); a link that is
 * refused is answered as {@see FormSubmissionResponse::refused()} answers it.
 */
final class FormUploadResponse
{
    public static function from(FormUploadOutcome $outcome): JsonResponse
    {
        if (FormSubmissionStatus::Accepted === $outcome->status) {
            return new JsonResponse([
                'handle' => $outcome->handle,
                'name'   => $outcome->name,
                'size'   => $outcome->size,
                'mime'   => $outcome->mime,
            ], Response::HTTP_CREATED);
        }

        if (FormSubmissionStatus::Invalid === $outcome->status) {
            return new JsonResponse([
                'status' => $outcome->status->value,
                'errors' => $outcome->errors,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return FormSubmissionResponse::refused($outcome->status);
    }
}
