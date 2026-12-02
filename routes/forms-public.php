<?php

declare(strict_types=1);

use App\Http\Controllers\Forms\HostedFormSubmissionController;
use App\Http\Middleware\ExpectJsonResponse;
use App\Http\Middleware\RefuseWritesWhenTenantStopped;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Hosted form submissions
|--------------------------------------------------------------------------
| Registered WITHOUT the web group on purpose: the hosted form page relies on no session or cookie, so the request
| starts none and carries no CSRF; the single-use link token in the body is its only credential
| (FormSubmissionService). The tenant comes from the host (`tenant`). The token travels in the body, not the path, so
| the submission's URL never carries it. Every answer is JSON, a refusal of the
| framework's included (ExpectJsonResponse).
*/

Route::middleware([ExpectJsonResponse::class, 'tenant', 'throttle:30,1', RefuseWritesWhenTenantStopped::class])
    ->post('f/submit', HostedFormSubmissionController::class)
    ->name('forms.hosted.submit');
