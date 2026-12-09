<?php

declare(strict_types=1);

namespace App\Http\Controllers\Forms;

use App\Domains\Flow\DTOs\FormSubmissionOutcome;
use App\Domains\Flow\Enums\FormSubmissionStatus;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The HTTP answer to a form submission, the same for the Mini App and the hosted page.
 *
 * `200` accepted (also for a repeat), `422` with the messages per field, `404` for a link that is not this session's
 * (nothing more is said), `410` expired, `409` the session no longer waits for the form, `403` someone other than the
 * contact, `503` with `Retry-After` while the session is busy — sending the same submission again is safe.
 */
final class FormSubmissionResponse
{
    public const int RETRY_AFTER_SECONDS = 2;

    public static function from(FormSubmissionOutcome $outcome): JsonResponse
    {
        return match ($outcome->status) {
            FormSubmissionStatus::Accepted => new JsonResponse([
                'status'        => $outcome->status->value,
                'submission_id' => $outcome->submissionId,
            ]),
            FormSubmissionStatus::Invalid => new JsonResponse([
                'status' => $outcome->status->value,
                'errors' => $outcome->errors,
            ], Response::HTTP_UNPROCESSABLE_ENTITY),
            default => self::refused($outcome->status),
        };
    }

    /**
     * The answer to a status that refuses the request, for the paths that answer no submission (opening a form).
     */
    public static function refused(FormSubmissionStatus $status): JsonResponse
    {
        return match ($status) {
            FormSubmissionStatus::NotFound  => self::status($status, Response::HTTP_NOT_FOUND),
            FormSubmissionStatus::Expired   => self::status($status, Response::HTTP_GONE),
            FormSubmissionStatus::Closed    => self::status($status, Response::HTTP_CONFLICT),
            FormSubmissionStatus::Forbidden => self::status($status, Response::HTTP_FORBIDDEN),
            FormSubmissionStatus::Busy      => self::busy(),
            FormSubmissionStatus::Invalid   => self::status($status, Response::HTTP_UNPROCESSABLE_ENTITY),
            FormSubmissionStatus::Accepted  => self::status($status, Response::HTTP_OK),
        };
    }

    public static function busy(): JsonResponse
    {
        return new JsonResponse(
            ['status' => FormSubmissionStatus::Busy->value],
            Response::HTTP_SERVICE_UNAVAILABLE,
            ['Retry-After' => (string) self::RETRY_AFTER_SECONDS],
        );
    }

    private static function status(FormSubmissionStatus $status, int $code): JsonResponse
    {
        return new JsonResponse(['status' => $status->value], $code);
    }
}
