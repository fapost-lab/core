<?php

declare(strict_types=1);

namespace App\Http\Controllers\Forms;

use App\Domains\Flow\Services\FormUploadService;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Http\Controllers\Controller;
use App\Http\Requests\UploadFormFileRequest;
use Illuminate\Http\JsonResponse;

/**
 * `POST f/upload` — a file for a file field of the hosted form page, whose single-use link token is its only
 * credential. The answer carries the handle the submission names.
 */
final class HostedFormUploadController extends Controller
{
    public function __invoke(UploadFormFileRequest $request, FormUploadService $uploads): JsonResponse
    {
        return FormUploadResponse::from(
            $uploads->receive($request->token(), FormLinkAudience::Hosted, $request->field(), $request->uploadedFile()),
        );
    }
}
