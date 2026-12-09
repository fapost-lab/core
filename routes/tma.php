<?php

declare(strict_types=1);

use App\Http\Controllers\Tma\TmaFormController;
use App\Http\Middleware\ExpectJsonResponse;
use App\Http\Middleware\RefuseWritesWhenTenantStopped;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

Route::prefix('tma/api')
    ->middleware([ExpectJsonResponse::class, 'tenant', 'tma.auth', RefuseWritesWhenTenantStopped::class])
    ->withoutMiddleware([PreventRequestForgery::class])
    ->group(function (): void {
        // Throttled like the hosted page: every open reads the session, and the answer carries the page's texts. Its own limiter key,
        // so opens do not use up the submit counter.
        Route::get('/forms/{formId}', [TmaFormController::class, 'show'])->middleware('throttle:60,1,forms-open');
        // Throttled: every repeat of a submission the run has not taken yet queues its continuation again.
        Route::post('/forms/{formId}/submit', [TmaFormController::class, 'submit'])->middleware('throttle:30,1');
        // A file for a file field, before the submission: per link and per address (`forms-upload`), the link's byte budget besides.
        Route::post('/forms/{formId}/upload', [TmaFormController::class, 'upload'])->middleware('throttle:forms-upload');
    });

Route::get('/tma/{any?}', fn () => view('tma'))->where('any', '.*');
