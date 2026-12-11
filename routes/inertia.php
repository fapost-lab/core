<?php

declare(strict_types=1);

use App\Domains\Tenancy\Support\TenantHost;
use App\Http\Controllers\Admin\ActivityLogController as AdminActivityLogController;
use App\Http\Controllers\Admin\ApiTokenController as AdminApiTokenController;
use App\Http\Controllers\Admin\AssistantChannelController as AdminAssistantChannelController;
use App\Http\Controllers\Admin\AssistantController as AdminAssistantController;
use App\Http\Controllers\Admin\CredentialController as AdminCredentialController;
use App\Http\Controllers\Admin\CredentialOAuthController as AdminCredentialOAuthController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\DataExportController as AdminDataExportController;
use App\Http\Controllers\Admin\HealthController as AdminHealthController;
use App\Http\Controllers\Admin\MediaController as AdminMediaController;
use App\Http\Controllers\Admin\MediaFolderController as AdminMediaFolderController;
use App\Http\Controllers\Admin\NodeUsageController as AdminNodeUsageController;
use App\Http\Controllers\Admin\OnboardingAssistantController as AdminOnboardingAssistantController;
use App\Http\Controllers\Admin\OnboardingChannelController as AdminOnboardingChannelController;
use App\Http\Controllers\Admin\OnboardingChecklistController as AdminOnboardingChecklistController;
use App\Http\Controllers\Admin\OnboardingController as AdminOnboardingController;
use App\Http\Controllers\Admin\OnboardingLanguagesController as AdminOnboardingLanguagesController;
use App\Http\Controllers\Admin\OnboardingTeamController as AdminOnboardingTeamController;
use App\Http\Controllers\Admin\PlatformSettingsController as AdminPlatformSettingsController;
use App\Http\Controllers\Admin\RoleController as AdminRoleController;
use App\Http\Controllers\Admin\SearchController as AdminSearchController;
use App\Http\Controllers\Admin\SolutionController as AdminSolutionController;
use App\Http\Controllers\Admin\SupportAccessController as AdminSupportAccessController;
use App\Http\Controllers\Admin\TenantSettingsController as AdminTenantSettingsController;
use App\Http\Controllers\Admin\TranslationController as AdminTranslationController;
use App\Http\Controllers\Admin\UsageController as AdminUsageController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Admin\WorkspaceDeletionController as AdminWorkspaceDeletionController;
use App\Http\Controllers\Console\ApplicationRailController;
use App\Http\Controllers\Console\AssistantHomeController;
use App\Http\Controllers\Console\AssistantSettingsController;
use App\Http\Controllers\Console\Auth\ForgotPasswordController;
use App\Http\Controllers\Console\Auth\LoginController;
use App\Http\Controllers\Console\Auth\LogoutController;
use App\Http\Controllers\Console\Auth\ResetPasswordController;
use App\Http\Controllers\Console\BroadcastController;
use App\Http\Controllers\Console\BroadcastReportController;
use App\Http\Controllers\Console\ChannelController;
use App\Http\Controllers\Console\ContactController;
use App\Http\Controllers\Console\ContactGroupController;
use App\Http\Controllers\Console\ContactSegmentController;
use App\Http\Controllers\Console\ContentGroupController;
use App\Http\Controllers\Console\ConversationController;
use App\Http\Controllers\Console\DashboardController;
use App\Http\Controllers\Console\FlowController;
use App\Http\Controllers\Console\FlowLogController;
use App\Http\Controllers\Console\FlowSessionController;
use App\Http\Controllers\Console\FlowTemplateController;
use App\Http\Controllers\Console\FormController;
use App\Http\Controllers\Console\LocaleController;
use App\Http\Controllers\Console\NotificationController;
use App\Http\Controllers\Console\TranslationController;
use App\Http\Middleware\ForgetInvalidAuthenticatedSession;
use App\Http\Middleware\RefuseWritesWhenTenantStopped;
use App\Http\Middleware\SetConsoleRootView;
use App\Http\Middleware\TakeOAuthCallbackQuery;
use App\Http\Shell\SolutionRoutes;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| The Inertia console
|--------------------------------------------------------------------------
|
| Always loaded by bootstrap/app.php. The admin screens live under `admin/*`, an
| assistant's under `assistant/{assistant}/*`, on the panel domain of the tenant.
|
| Every route is named `console.*`: the admin screens `console.admin.<resource>.<action>`, an assistant's
| `console.<resource>.<action>`, reads `index|create|show|edit`, writes their own verbs. The URIs are those of the
| Filament panels this console replaced, so bookmarks keep working. `{assistant}` is the assistant's key, `{record}`
| the screen's record. `ConsoleRouteInterceptionTest` pins which action answers each name.
|
| Stacks (defined in bootstrap/app.php):
|  - `admin`   : web + tenant + session checks + account checks, for tenant-wide screens (`admin/*`);
|  - `console` : `admin` + ResolveCurrentAssistant, for `assistant/{assistant}/*`;
|  - `solution`, `solution.assistant` : the two above for the routes of Solutions, registered at the end.
| Every new action authorizes (see ConsoleAuthorizationTest).
*/

Route::domain(TenantHost::panelDomain())->group(function (): void {
    // Sign-in is for visitors who are not signed in yet, so it takes the tenant and the session, not `auth`.
    Route::middleware(['web', 'tenant', ForgetInvalidAuthenticatedSession::class, SetConsoleRootView::class])->group(function (): void {
        Route::get('admin/login', [LoginController::class, 'show'])->name('console.auth.login');
        Route::post('admin/login', [LoginController::class, 'store'])->name('console.auth.login.attempt');

        // Password reset is for visitors who are not signed in either; the route throttles are the hard backstop, the
        // service's own per-client limit answers first with a readable message. Each has a counter of its own (the key prefix).
        Route::get('admin/forgot-password', [ForgotPasswordController::class, 'show'])->name('console.auth.password.request');
        Route::post('admin/forgot-password', [ForgotPasswordController::class, 'store'])->middleware('throttle:20,1,password-reset-request')->name('console.auth.password.email');
        Route::get('admin/reset-password/{token}', [ResetPasswordController::class, 'show'])->middleware('throttle:30,1,password-reset-page')->name('console.auth.password.reset');
        Route::post('admin/reset-password', [ResetPasswordController::class, 'store'])->middleware('throttle:20,1,password-reset')->name('console.auth.password.update');

        Route::get('assistant/login', [LoginController::class, 'assistant'])->name('console.auth.assistant-login');
        Route::post('console/logout', LogoutController::class)->name('console.auth.logout');
    });

    // Tenant-wide screens and the interface language, behind the `admin` stack.
    Route::middleware('admin')->group(function (): void {
        Route::post('console/locale', LocaleController::class)->name('console.locale.update');

        // App switcher: the user's own rail (which applications are pinned, in what order), in both panels.
        Route::put('console/applications/rail', ApplicationRailController::class)->name('console.applications.rail.update');

        // The notification bell: the user's own in-app notifications, in both panels. The count is polled; every route is throttled.
        Route::get('console/notifications', [NotificationController::class, 'index'])->middleware('throttle:60,1')->name('console.notifications.index');
        Route::get('console/notifications/count', [NotificationController::class, 'count'])->middleware('throttle:60,1')->name('console.notifications.count');
        Route::post('console/notifications/read', [NotificationController::class, 'readAll'])->middleware('throttle:60,1')->name('console.notifications.read-all');
        Route::post('console/notifications/{notification}/read', [NotificationController::class, 'read'])->middleware('throttle:60,1')->name('console.notifications.read');

        // Translations: the tenant's overrides of the system catalog, one layer. `{key}` is a catalog key (dots included).
        Route::get('admin/translations', [AdminTranslationController::class, 'index'])->name('console.admin.translations.index');
        Route::put('admin/translations/{key}', [AdminTranslationController::class, 'update'])->name('console.admin.translations.update');
        Route::delete('admin/translations/{key}', [AdminTranslationController::class, 'reset'])->name('console.admin.translations.reset');

        // Staff users: an invitation instead of a password; the activation state is sent, not toggled, so a repeated request changes nothing.
        Route::get('admin/users', [AdminUserController::class, 'index'])->name('console.admin.users.index');
        Route::get('admin/users/create', [AdminUserController::class, 'create'])->name('console.admin.users.create');
        Route::get('admin/users/{record}/edit', [AdminUserController::class, 'edit'])->name('console.admin.users.edit');
        Route::post('admin/users', [AdminUserController::class, 'store'])->name('console.admin.users.store');
        Route::delete('admin/users', [AdminUserController::class, 'destroyMany'])->name('console.admin.users.destroy-many');
        Route::put('admin/users/{record}', [AdminUserController::class, 'update'])->name('console.admin.users.update');
        Route::patch('admin/users/{record}/active', [AdminUserController::class, 'updateActivity'])->name('console.admin.users.activity');
        Route::post('admin/users/{record}/resend-activation', [AdminUserController::class, 'resendActivation'])->name('console.admin.users.resend-activation');
        Route::delete('admin/users/{record}', [AdminUserController::class, 'destroy'])->name('console.admin.users.destroy');

        // Staff roles: permissions chosen from the catalogue; a system role keeps its name and is never deleted.
        Route::get('admin/roles', [AdminRoleController::class, 'index'])->name('console.admin.roles.index');
        Route::get('admin/roles/create', [AdminRoleController::class, 'create'])->name('console.admin.roles.create');
        Route::get('admin/roles/{record}/edit', [AdminRoleController::class, 'edit'])->name('console.admin.roles.edit');
        Route::post('admin/roles', [AdminRoleController::class, 'store'])->name('console.admin.roles.store');
        Route::delete('admin/roles', [AdminRoleController::class, 'destroyMany'])->name('console.admin.roles.destroy-many');
        Route::put('admin/roles/{record}', [AdminRoleController::class, 'update'])->name('console.admin.roles.update');
        Route::delete('admin/roles/{record}', [AdminRoleController::class, 'destroy'])->name('console.admin.roles.destroy');
        // Assistants: the tenant's assistants with their channels. `{record}` is the assistant; a channel is created on
        // the assistant's console, as it was, and changed here on the console's channel form.
        Route::get('admin/assistants', [AdminAssistantController::class, 'index'])->name('console.admin.assistants.index');
        Route::get('admin/assistants/create', [AdminAssistantController::class, 'create'])->name('console.admin.assistants.create');
        Route::get('admin/assistants/{record}', [AdminAssistantController::class, 'show'])->name('console.admin.assistants.show');
        Route::get('admin/assistants/{record}/edit', [AdminAssistantController::class, 'edit'])->name('console.admin.assistants.edit');
        Route::post('admin/assistants', [AdminAssistantController::class, 'store'])->name('console.admin.assistants.store');
        Route::put('admin/assistants/{record}', [AdminAssistantController::class, 'update'])->name('console.admin.assistants.update');
        Route::delete('admin/assistants/{record}', [AdminAssistantController::class, 'destroy'])->name('console.admin.assistants.destroy');
        Route::get('admin/assistants/{record}/channels/{channel}/edit', [AdminAssistantChannelController::class, 'edit'])->name('console.admin.assistants.channels.edit');
        Route::put('admin/assistants/{record}/channels/{channel}', [AdminAssistantChannelController::class, 'update'])->name('console.admin.assistants.channels.update');
        Route::post('admin/assistants/{record}/channels/{channel}/rotate-webhook', [AdminAssistantChannelController::class, 'rotateWebhook'])->name('console.admin.assistants.channels.rotate-webhook');
        Route::post('admin/assistants/{record}/channels/{channel}/register-webhook', [AdminAssistantChannelController::class, 'registerWebhook'])->name('console.admin.assistants.channels.register-webhook');
        Route::delete('admin/assistants/{record}/channels/{channel}', [AdminAssistantChannelController::class, 'destroy'])->name('console.admin.assistants.channels.destroy');

        // Dashboard and search: the admin home with the tenant's figures, and the shell's search palette (JSON, asked as
        // the user types, so throttled). Filament's global search had no route; the palette's is the console's own.
        Route::get('admin', AdminDashboardController::class)->name('console.admin.dashboard');
        Route::get('admin/search', AdminSearchController::class)->middleware('throttle:60,1')->name('console.admin.search');

        // The media library: files of the open folder (`filter[folder]`), the trash, folders; bytes only through signed `media.files.raw`.
        Route::get('admin/media', [AdminMediaController::class, 'index'])->name('console.admin.media.index');
        Route::post('admin/media', [AdminMediaController::class, 'upload'])->name('console.admin.media.upload');
        Route::put('admin/media/move', [AdminMediaController::class, 'move'])->name('console.admin.media.move');
        Route::delete('admin/media', [AdminMediaController::class, 'destroyMany'])->name('console.admin.media.destroy-many');
        Route::post('admin/media/folders', [AdminMediaFolderController::class, 'store'])->name('console.admin.media.folders.store');
        Route::put('admin/media/folders/{folder}', [AdminMediaFolderController::class, 'update'])->name('console.admin.media.folders.update');
        Route::delete('admin/media/folders/{folder}', [AdminMediaFolderController::class, 'destroy'])->name('console.admin.media.folders.destroy');
        Route::get('admin/media/{record}', [AdminMediaController::class, 'show'])->name('console.admin.media.show');
        Route::patch('admin/media/{record}', [AdminMediaController::class, 'update'])->name('console.admin.media.update');
        Route::delete('admin/media/{record}', [AdminMediaController::class, 'destroy'])->name('console.admin.media.destroy');
        Route::post('admin/media/{record}/restore', [AdminMediaController::class, 'restore'])->name('console.admin.media.restore');
        Route::delete('admin/media/{record}/force', [AdminMediaController::class, 'forceDestroy'])->name('console.admin.media.force');
        // Tenant settings: languages with the base-language lock, runtime limits, broadcast pacing; one form saved whole.
        Route::get('admin/tenant-settings', [AdminTenantSettingsController::class, 'edit'])->name('console.admin.tenant-settings.edit');
        Route::put('admin/tenant-settings', [AdminTenantSettingsController::class, 'update'])->name('console.admin.tenant-settings.update');
        // Delete the workspace: an admin asks, the removal starts 24 hours later, any admin may cancel before. Open to a
        // stopped tenant too (its admins may delete what it can no longer use): the policy and the administrator role decide.
        Route::post('admin/tenant-settings/delete', [AdminWorkspaceDeletionController::class, 'store'])->withoutMiddleware(RefuseWritesWhenTenantStopped::class)->name('console.admin.tenant-settings.delete');
        Route::post('admin/tenant-settings/delete/cancel', [AdminWorkspaceDeletionController::class, 'cancel'])->withoutMiddleware(RefuseWritesWhenTenantStopped::class)->name('console.admin.tenant-settings.delete.cancel');
        // Data export: an admin asks for an archive of the workspace's data, watches it build and downloads it; the file
        // lives a week. Asking and deleting the file are open to a stopped tenant too (its admins may take their data out).
        Route::get('admin/data-export', [AdminDataExportController::class, 'index'])->name('console.admin.data-export.index');
        Route::post('admin/data-export', [AdminDataExportController::class, 'store'])->middleware('throttle:6,60')->withoutMiddleware(RefuseWritesWhenTenantStopped::class)->name('console.admin.data-export.store');
        Route::get('admin/data-export/{export}/download', [AdminDataExportController::class, 'download'])->middleware('throttle:30,1')->name('console.admin.data-export.download');
        Route::delete('admin/data-export/{export}', [AdminDataExportController::class, 'destroy'])->middleware('throttle:30,1')->withoutMiddleware(RefuseWritesWhenTenantStopped::class)->name('console.admin.data-export.destroy');
        // Platform settings: the deployment-wide values of a single-tenant install; the controller answers 404 in host mode.
        Route::get('admin/platform-settings', [AdminPlatformSettingsController::class, 'edit'])->name('console.admin.platform-settings.edit');
        Route::put('admin/platform-settings', [AdminPlatformSettingsController::class, 'update'])->name('console.admin.platform-settings.update');
        // Support access log: read only, and never a Filament screen, so the name is the console's own.
        Route::get('admin/support-access', [AdminSupportAccessController::class, 'index'])->name('console.admin.support-access.index');
        // Credentials: saved secrets a flow's call node uses to authorize an HTTP request; a new screen, so its own URI.
        Route::get('admin/credentials', [AdminCredentialController::class, 'index'])->name('console.admin.credentials.index');
        Route::get('admin/credentials/create', [AdminCredentialController::class, 'create'])->name('console.admin.credentials.create');
        // The OAuth2 consent callback: one URL per tenant host, registered at the provider; declared before `{record}` routes.
        Route::get('admin/credentials/oauth/callback', [AdminCredentialOAuthController::class, 'callback'])->middleware(TakeOAuthCallbackQuery::class)->name('console.admin.credentials.oauth.callback');
        Route::get('admin/credentials/{record}/edit', [AdminCredentialController::class, 'edit'])->name('console.admin.credentials.edit');
        Route::post('admin/credentials', [AdminCredentialController::class, 'store'])->name('console.admin.credentials.store');
        Route::put('admin/credentials/{record}', [AdminCredentialController::class, 'update'])->name('console.admin.credentials.update');
        Route::delete('admin/credentials/{record}', [AdminCredentialController::class, 'destroy'])->name('console.admin.credentials.destroy');
        Route::post('admin/credentials/{record}/oauth/connect', [AdminCredentialOAuthController::class, 'connect'])->name('console.admin.credentials.oauth.connect');
        Route::delete('admin/credentials/{record}/oauth', [AdminCredentialOAuthController::class, 'disconnect'])->name('console.admin.credentials.oauth.disconnect');

        // API tokens: integrations of the workspace, issued, rotated and revoked here; a new screen, so its own URI.
        Route::get('admin/api-tokens', [AdminApiTokenController::class, 'index'])->name('console.admin.api-tokens.index');
        Route::post('admin/api-tokens', [AdminApiTokenController::class, 'store'])->name('console.admin.api-tokens.store');
        Route::post('admin/api-tokens/{record}/rotate', [AdminApiTokenController::class, 'rotate'])->name('console.admin.api-tokens.rotate');
        Route::delete('admin/api-tokens/{record}', [AdminApiTokenController::class, 'destroy'])->name('console.admin.api-tokens.destroy');
        // Activity log: who changed what in the console and the builder, read only; a new screen, so its own URI.
        Route::get('admin/activity', [AdminActivityLogController::class, 'index'])->name('console.admin.activity.index');
        // Node usage: which node types and actions the flows use and how often they ran (`flow:node-usage` for the tenant); a new screen, so its own URI.
        Route::get('admin/node-usage', [AdminNodeUsageController::class, 'index'])->name('console.admin.node-usage.index');

        // Health: Reverb and the gateway as the health service reports them (the whole installation in `single` mode, the tenant's own slice in `host`); the page polls `report`.
        Route::get('admin/health', [AdminHealthController::class, 'index'])->name('console.admin.health.index');

        // Usage and limits: what the tenant uses against each limit, read only; a new screen, so its own URI.
        Route::get('admin/usage', [AdminUsageController::class, 'index'])->name('console.admin.usage.index');

        // Solutions: the installed ones and whether this tenant has each on; turning one on or off is the tenant's own write.
        Route::get('admin/solutions', [AdminSolutionController::class, 'index'])->name('console.admin.solutions.index');
        Route::post('admin/solutions/{solution}/activate', [AdminSolutionController::class, 'activate'])->where('solution', '[a-z][a-z0-9_]{1,31}')->name('console.admin.solutions.activate');
        Route::post('admin/solutions/{solution}/deactivate', [AdminSolutionController::class, 'deactivate'])->where('solution', '[a-z][a-z0-9_]{1,31}')->name('console.admin.solutions.deactivate');
        Route::post('admin/solutions/{solution}/connect', [AdminSolutionController::class, 'connect'])->where('solution', '[a-z][a-z0-9_]{1,31}')->name('console.admin.solutions.connect');

        // The first-run setup wizard. A tenant that is still in it is held here by EnsureTenantOnboarded; the step pages
        // are the wizard's own, so the gate lets them through. `show` sends the person to the step that is open.
        Route::get('admin/onboarding', [AdminOnboardingController::class, 'show'])->name('console.admin.onboarding.show');
        Route::get('admin/onboarding/languages', [AdminOnboardingLanguagesController::class, 'edit'])->name('console.admin.onboarding.languages.edit');
        Route::put('admin/onboarding/languages', [AdminOnboardingLanguagesController::class, 'update'])->name('console.admin.onboarding.languages.update');
        Route::get('admin/onboarding/assistant', [AdminOnboardingAssistantController::class, 'create'])->name('console.admin.onboarding.assistant.create');
        Route::post('admin/onboarding/assistant', [AdminOnboardingAssistantController::class, 'store'])->name('console.admin.onboarding.assistant.store');
        // The optional steps run after the wizard closes (and work for a tenant that never was in it); `continue` skips on to the next.
        Route::get('admin/onboarding/continue/{step}', [AdminOnboardingController::class, 'continue'])->where('step', '[a-z][a-z0-9_]{1,63}')->name('console.admin.onboarding.continue');
        Route::get('admin/onboarding/channel', [AdminOnboardingChannelController::class, 'create'])->name('console.admin.onboarding.channel.create');
        Route::post('admin/onboarding/channel', [AdminOnboardingChannelController::class, 'store'])->name('console.admin.onboarding.channel.store');
        Route::get('admin/onboarding/team', [AdminOnboardingTeamController::class, 'create'])->name('console.admin.onboarding.team.create');
        Route::post('admin/onboarding/team', [AdminOnboardingTeamController::class, 'store'])->name('console.admin.onboarding.team.store');
        Route::post('admin/onboarding/checklist/hide', [AdminOnboardingChecklistController::class, 'hide'])->name('console.admin.onboarding.checklist.hide');
        Route::post('admin/onboarding/checklist/accept', [AdminOnboardingChecklistController::class, 'accept'])->name('console.admin.onboarding.checklist.accept');

        // `assistant` is no screen but may be bookmarked: it sends on to an assistant the user may open.
        Route::get('assistant', [AssistantHomeController::class, 'index'])->name('console.entry');
    });

    // An assistant's screens: `{assistant}` is the assistant's key, resolved by the `console` stack.
    Route::middleware('console')->group(function (): void {
        // The assistant's own address sends on to its dashboard, as Filament's panel home did.
        Route::get('assistant/{assistant}', [AssistantHomeController::class, 'show'])->name('console.home');
        Route::get('assistant/{assistant}/dashboard', DashboardController::class)->name('console.dashboard');

        // Channels: the assistant's transport endpoints; rotation is its own write.
        Route::get('assistant/{assistant}/channels', [ChannelController::class, 'index'])->name('console.channels.index');
        Route::get('assistant/{assistant}/channels/create', [ChannelController::class, 'create'])->name('console.channels.create');
        Route::get('assistant/{assistant}/channels/{record}/edit', [ChannelController::class, 'edit'])->name('console.channels.edit');
        Route::post('assistant/{assistant}/channels', [ChannelController::class, 'store'])->name('console.channels.store');
        Route::put('assistant/{assistant}/channels/{record}', [ChannelController::class, 'update'])->name('console.channels.update');
        Route::post('assistant/{assistant}/channels/{record}/rotate-webhook', [ChannelController::class, 'rotateWebhook'])->name('console.channels.rotate-webhook');
        Route::post('assistant/{assistant}/channels/{record}/register-webhook', [ChannelController::class, 'registerWebhook'])->name('console.channels.register-webhook');
        Route::delete('assistant/{assistant}/channels/{record}', [ChannelController::class, 'destroy'])->name('console.channels.destroy');

        // Contacts: tenant-level records shown under the assistant whose channels they wrote to; read-only except tags, group membership and deletion.
        Route::get('assistant/{assistant}/contacts', [ContactController::class, 'index'])->name('console.contacts.index');
        Route::get('assistant/{assistant}/contacts/{record}', [ContactController::class, 'show'])->name('console.contacts.show');
        // The whole set is sent, so a repeated request changes nothing.
        Route::put('assistant/{assistant}/contacts/{record}/tags', [ContactController::class, 'updateTags'])->name('console.contacts.tags');
        Route::put('assistant/{assistant}/contacts/{record}/groups', [ContactController::class, 'updateGroups'])->name('console.contacts.groups');
        Route::delete('assistant/{assistant}/contacts/{record}', [ContactController::class, 'destroy'])->name('console.contacts.destroy');

        // Contact groups: tenant-level, listed under the assistant's menu like Filament's resource was.
        Route::get('assistant/{assistant}/contact-groups', [ContactGroupController::class, 'index'])->name('console.contact-groups.index');
        Route::get('assistant/{assistant}/contact-groups/create', [ContactGroupController::class, 'create'])->name('console.contact-groups.create');
        Route::get('assistant/{assistant}/contact-groups/{record}/edit', [ContactGroupController::class, 'edit'])->name('console.contact-groups.edit');
        Route::post('assistant/{assistant}/contact-groups', [ContactGroupController::class, 'store'])->name('console.contact-groups.store');
        Route::delete('assistant/{assistant}/contact-groups', [ContactGroupController::class, 'destroyMany'])->name('console.contact-groups.destroy-many');
        Route::put('assistant/{assistant}/contact-groups/{record}', [ContactGroupController::class, 'update'])->name('console.contact-groups.update');
        Route::delete('assistant/{assistant}/contact-groups/{record}', [ContactGroupController::class, 'destroy'])->name('console.contact-groups.destroy');

        // Contact segments: tenant-level saved rules, listed under the assistant's menu like Filament's resource was.
        Route::get('assistant/{assistant}/contact-segments', [ContactSegmentController::class, 'index'])->name('console.contact-segments.index');
        Route::get('assistant/{assistant}/contact-segments/create', [ContactSegmentController::class, 'create'])->name('console.contact-segments.create');
        Route::get('assistant/{assistant}/contact-segments/{record}/edit', [ContactSegmentController::class, 'edit'])->name('console.contact-segments.edit');
        Route::post('assistant/{assistant}/contact-segments', [ContactSegmentController::class, 'store'])->name('console.contact-segments.store');
        Route::put('assistant/{assistant}/contact-segments/{record}', [ContactSegmentController::class, 'update'])->name('console.contact-segments.update');
        Route::delete('assistant/{assistant}/contact-segments/{record}', [ContactSegmentController::class, 'destroy'])->name('console.contact-segments.destroy');
        // A recount writes the size snapshot, so it is a POST.
        Route::post('assistant/{assistant}/contact-segments/{record}/count', [ContactSegmentController::class, 'refreshCount'])->name('console.contact-segments.count');

        // Content groups, flows and templates: all belong to the assistant in the URL. Creating a flow ends in the builder.
        Route::get('assistant/{assistant}/content-groups', [ContentGroupController::class, 'index'])->name('console.content-groups.index');
        Route::get('assistant/{assistant}/content-groups/create', [ContentGroupController::class, 'create'])->name('console.content-groups.create');
        Route::get('assistant/{assistant}/content-groups/{record}/edit', [ContentGroupController::class, 'edit'])->name('console.content-groups.edit');
        Route::post('assistant/{assistant}/content-groups', [ContentGroupController::class, 'store'])->name('console.content-groups.store');
        // A group made from the form of a flow, without leaving it.
        Route::post('assistant/{assistant}/content-groups/inline', [ContentGroupController::class, 'storeInline'])->name('console.content-groups.store-inline');
        Route::delete('assistant/{assistant}/content-groups', [ContentGroupController::class, 'destroyMany'])->name('console.content-groups.destroy-many');
        Route::put('assistant/{assistant}/content-groups/{record}', [ContentGroupController::class, 'update'])->name('console.content-groups.update');
        Route::delete('assistant/{assistant}/content-groups/{record}', [ContentGroupController::class, 'destroy'])->name('console.content-groups.destroy');

        Route::get('assistant/{assistant}/flows', [FlowController::class, 'index'])->name('console.flows.index');
        Route::get('assistant/{assistant}/flows/create', [FlowController::class, 'create'])->name('console.flows.create');
        Route::get('assistant/{assistant}/flows/{record}/edit', [FlowController::class, 'edit'])->name('console.flows.edit');
        Route::post('assistant/{assistant}/flows', [FlowController::class, 'store'])->name('console.flows.store');
        Route::delete('assistant/{assistant}/flows', [FlowController::class, 'destroyMany'])->name('console.flows.destroy-many');
        Route::put('assistant/{assistant}/flows/{record}', [FlowController::class, 'update'])->name('console.flows.update');
        // The state is sent (`active`), not toggled, so a repeated request changes nothing.
        Route::patch('assistant/{assistant}/flows/{record}/active', [FlowController::class, 'updateActivity'])->name('console.flows.activity');
        Route::delete('assistant/{assistant}/flows/{record}', [FlowController::class, 'destroy'])->name('console.flows.destroy');

        // Flow templates: drafts of kind `template`, listed beside the flows. Creating one ends in the builder; deleting
        // is refused while a flow still places it.
        Route::get('assistant/{assistant}/flow-templates', [FlowTemplateController::class, 'index'])->name('console.flow-templates.index');
        Route::get('assistant/{assistant}/flow-templates/create', [FlowTemplateController::class, 'create'])->name('console.flow-templates.create');
        Route::post('assistant/{assistant}/flow-templates', [FlowTemplateController::class, 'store'])->name('console.flow-templates.store');
        Route::patch('assistant/{assistant}/flow-templates/{record}/group', [FlowTemplateController::class, 'updateGroup'])->name('console.flow-templates.group');
        Route::delete('assistant/{assistant}/flow-templates', [FlowTemplateController::class, 'destroyMany'])->name('console.flow-templates.destroy-many');
        Route::delete('assistant/{assistant}/flow-templates/{record}', [FlowTemplateController::class, 'destroy'])->name('console.flow-templates.destroy');

        // Forms an assistant's flows send. Their fields are edited in the builder (`builder.forms.show`): creating one ends there.
        Route::get('assistant/{assistant}/forms', [FormController::class, 'index'])->name('console.forms.index');
        Route::post('assistant/{assistant}/forms', [FormController::class, 'store'])->name('console.forms.store');
        Route::patch('assistant/{assistant}/forms/{record}/group', [FormController::class, 'updateGroup'])->name('console.forms.group');
        Route::delete('assistant/{assistant}/forms/{record}', [FormController::class, 'destroy'])->name('console.forms.destroy');

        // Broadcasts reach real people. `send` carries the revision the person confirmed and starts a draft at most once;
        // `cancel` and `delete` are conditional on the status; `reach` is a read, throttled because each call counts in the database.
        Route::get('assistant/{assistant}/broadcasts', [BroadcastController::class, 'index'])->name('console.broadcasts.index');
        Route::get('assistant/{assistant}/broadcasts/create', [BroadcastController::class, 'create'])->name('console.broadcasts.create');
        Route::get('assistant/{assistant}/broadcasts/reach', [BroadcastController::class, 'reach'])->middleware('throttle:30,1')->name('console.broadcasts.reach');
        Route::get('assistant/{assistant}/broadcasts/{record}/edit', [BroadcastController::class, 'edit'])->name('console.broadcasts.edit');
        // The report of one broadcast: its outcomes and its recipients. Registered after `create` and `reach`, which it would match.
        Route::get('assistant/{assistant}/broadcasts/{record}', [BroadcastReportController::class, 'show'])->name('console.broadcasts.show');
        Route::post('assistant/{assistant}/broadcasts', [BroadcastController::class, 'store'])->name('console.broadcasts.store');
        Route::put('assistant/{assistant}/broadcasts/{record}', [BroadcastController::class, 'update'])->name('console.broadcasts.update');
        Route::post('assistant/{assistant}/broadcasts/{record}/send', [BroadcastController::class, 'send'])->name('console.broadcasts.send');
        Route::post('assistant/{assistant}/broadcasts/{record}/cancel', [BroadcastController::class, 'cancel'])->name('console.broadcasts.cancel');
        Route::delete('assistant/{assistant}/broadcasts/{record}', [BroadcastController::class, 'destroy'])->name('console.broadcasts.destroy');

        // Conversations: the inbox reaches real people. `reply` carries the id of the operator's submission and sends it at
        // most once; a thread is handled by one operator, so takeover, finish, transfer and seize are conditional writes.
        Route::get('assistant/{assistant}/conversations', [ConversationController::class, 'index'])->name('console.conversations.index');
        Route::get('assistant/{assistant}/conversations/{record}', [ConversationController::class, 'show'])->name('console.conversations.show');
        Route::post('assistant/{assistant}/conversations/{record}/reply', [ConversationController::class, 'reply'])->middleware('throttle:30,1')->name('console.conversations.reply');
        Route::post('assistant/{assistant}/conversations/{record}/takeover', [ConversationController::class, 'takeOver'])->name('console.conversations.takeover');
        Route::post('assistant/{assistant}/conversations/{record}/finish', [ConversationController::class, 'finish'])->name('console.conversations.finish');
        Route::post('assistant/{assistant}/conversations/{record}/transfer', [ConversationController::class, 'transfer'])->name('console.conversations.transfer');
        Route::post('assistant/{assistant}/conversations/{record}/seize', [ConversationController::class, 'seize'])->name('console.conversations.seize');

        // Flow sessions and the flow log: read-only but for a run's re-run, kept current live or by polling. Every log read is bounded in time.
        Route::get('assistant/{assistant}/flow-sessions', [FlowSessionController::class, 'index'])->name('console.flow-sessions.index');
        Route::get('assistant/{assistant}/flow-sessions/{record}', [FlowSessionController::class, 'show'])->name('console.flow-sessions.show');
        Route::get('assistant/{assistant}/flow-sessions/{record}/graph', [FlowSessionController::class, 'graph'])->name('console.flow-sessions.graph');
        Route::get('assistant/{assistant}/flow-sessions/{record}/graph/visits', [FlowSessionController::class, 'visits'])->middleware('throttle:120,1')->name('console.flow-sessions.visits');
        // One node visit's data (input, output, error message) for a holder of ViewRunPayloads: one trace row a request,
        // throttled on a counter of its own (the key prefix), apart from the visits list and the run's other actions.
        Route::get('assistant/{assistant}/flow-sessions/{record}/graph/visits/{entry}', [FlowSessionController::class, 'payload'])->middleware('throttle:60,1,flow-run-payload')->name('console.flow-sessions.payload');
        // Re-running a failed automation run from the start sends its calls and messages again: throttled, and a
        // repeated request before the new run exists starts it once (its fire key is the same).
        Route::post('assistant/{assistant}/flow-sessions/{record}/rerun', [FlowSessionController::class, 'rerun'])->middleware('throttle:10,1')->name('console.flow-sessions.rerun');
        Route::get('assistant/{assistant}/flow-logs', [FlowLogController::class, 'index'])->name('console.flow-logs.index');
        Route::get('assistant/{assistant}/flow-logs/{record}', [FlowLogController::class, 'show'])->name('console.flow-logs.show');
        // Assistant settings: one form saved as a whole. A flow made from inside it is saved with the form and opens in the builder.
        Route::get('assistant/{assistant}/settings', [AssistantSettingsController::class, 'edit'])->name('console.settings.edit');
        Route::put('assistant/{assistant}/settings', [AssistantSettingsController::class, 'update'])->name('console.settings.update');
        Route::post('assistant/{assistant}/settings/flows', [AssistantSettingsController::class, 'storeFlow'])->name('console.settings.store-flow');
        // Translations: the assistant's own overrides of the system catalog, over the tenant's (shown as inherited).
        Route::get('assistant/{assistant}/translations', [TranslationController::class, 'index'])->name('console.translations.index');
        Route::put('assistant/{assistant}/translations/{key}', [TranslationController::class, 'update'])->name('console.translations.update');
        Route::delete('assistant/{assistant}/translations/{key}', [TranslationController::class, 'reset'])->name('console.translations.reset');
    });
});

// Solutions (extension-contract): the routes they declared, under `apps/<id>/` and `assistant/{assistant}/apps/<id>/`,
// named `solutions.<id>.*`, behind the `solution` stacks. The registrar sets the panel domain itself.
app(SolutionRoutes::class)->register();
