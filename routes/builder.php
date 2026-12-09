<?php

declare(strict_types=1);

use App\Http\Controllers\Builder\AssistantOptionsController;
use App\Http\Controllers\Builder\BuilderFlowController;
use App\Http\Controllers\Builder\BuilderFormController;
use App\Http\Controllers\Builder\BuilderPreferenceController;
use App\Http\Controllers\Builder\CallTestController;
use App\Http\Controllers\Builder\ContactTagsController;
use App\Http\Controllers\Builder\CredentialOptionsController;
use App\Http\Controllers\Builder\NodeTypesController;
use App\Http\Controllers\Builder\SegmentOptionsController;
use App\Http\Controllers\Builder\StaffOptionsController;
use App\Http\Controllers\Builder\TriggerStateController;
use App\Http\Controllers\Builder\TriggerTypesController;
use App\Http\Controllers\Builder\WebhookEndpointController;
use App\Http\Middleware\EnsureTenantOnboarded;
use App\Http\Middleware\RefuseWritesWhenTenantStopped;
use App\Http\Middleware\SetBuilderRootView;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'tenant', 'verified', EnsureTenantOnboarded::class, RefuseWritesWhenTenantStopped::class, SetBuilderRootView::class])->prefix('builder')->group(function (): void {
    Route::get('/flows/{flow}', [BuilderFlowController::class, 'show'])->name('builder.flows.show');
    Route::put('/flows/{flow}/draft', [BuilderFlowController::class, 'saveDraft']);
    // Validation has no side effects, so a stopped tenant may still run it.
    Route::post('/flows/{flow}/validate', [BuilderFlowController::class, 'validate'])
        ->withoutMiddleware(RefuseWritesWhenTenantStopped::class);
    Route::post('/flows/{flow}/publish', [BuilderFlowController::class, 'publish']);
    Route::post('/flows/{flow}/triggers/{trigger}/webhook', [WebhookEndpointController::class, 'store'])
        ->whereUuid('trigger');
    Route::post('/flows/{flow}/triggers/{trigger}/webhook/secret', [WebhookEndpointController::class, 'secret'])
        ->whereUuid('trigger');
    Route::post('/flows/{flow}/triggers/{trigger}/resume', [TriggerStateController::class, 'resume'])
        ->whereUuid('trigger');
    // The schema editor of a form: the builder's second page, built from the kit. A save carries the version it loaded.
    Route::get('/forms/{form}', [BuilderFormController::class, 'show'])->name('builder.forms.show');
    Route::put('/forms/{form}', [BuilderFormController::class, 'update'])->name('builder.forms.update');
    // The answers a form collected, as a CSV download: needs the form's permission and viewing contacts.
    Route::get('/forms/{form}/answers.csv', [BuilderFormController::class, 'answers'])->name('builder.forms.answers');
    Route::get('/node-types', [NodeTypesController::class, 'index']);
    Route::get('/trigger-types', [TriggerTypesController::class, 'index']);
    Route::get('/tags', [ContactTagsController::class, 'index']);
    Route::get('/segments', [SegmentOptionsController::class, 'index']);
    Route::get('/staff', [StaffOptionsController::class, 'index']);
    Route::get('/credentials', [CredentialOptionsController::class, 'index']);
    Route::get('/assistants', [AssistantOptionsController::class, 'index']);
    Route::post('/call/test', CallTestController::class);
    Route::put('/preferences', [BuilderPreferenceController::class, 'update'])->name('builder.preferences.update');
});
