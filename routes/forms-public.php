<?php

declare(strict_types=1);

use App\Http\Controllers\Forms\HostedFormPageController;
use App\Http\Controllers\Forms\HostedFormSubmissionController;
use App\Http\Controllers\Forms\HostedFormUploadController;
use App\Http\Middleware\ExpectJsonResponse;
use App\Http\Middleware\MarkHostedFormPageResponse;
use App\Http\Middleware\RefuseWritesWhenTenantStopped;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Hosted form page and its submissions
|--------------------------------------------------------------------------
| Registered WITHOUT the web group on purpose: the hosted form page relies on no session or cookie, so the request
| starts none and carries no CSRF; the single-use link token is its only credential (FormSubmissionService). The tenant
| comes from the host (`tenant`).
|
| `GET f/{token}` is the page the link opens: HTML, and it writes nothing, so a messenger may fetch it as a preview. The
| page is the only place the token is in the URL; the submission carries it in the body, so its URL never does. Every
| answer of the submission is JSON, a refusal of the framework's included (ExpectJsonResponse).
*/

// Its own limiter key: opening is cheap and repeated (reloads, a carrier's shared address), and must not use up the submit counter.
Route::middleware(['tenant', MarkHostedFormPageResponse::class, 'throttle:60,1,forms-open'])
    ->get('f/{token}', HostedFormPageController::class)
    ->name('forms.hosted.show');

Route::middleware([ExpectJsonResponse::class, 'tenant', 'throttle:30,1', RefuseWritesWhenTenantStopped::class])
    ->post('f/submit', HostedFormSubmissionController::class)
    ->name('forms.hosted.submit');

// A file for a file field, before the submission: the token is in the body here too. Limited per link and per address (`forms-upload`).
Route::middleware([ExpectJsonResponse::class, 'tenant', 'throttle:forms-upload', RefuseWritesWhenTenantStopped::class])
    ->post('f/upload', HostedFormUploadController::class)
    ->name('forms.hosted.upload');
