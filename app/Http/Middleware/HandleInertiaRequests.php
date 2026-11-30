<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Onboarding\Services\OnboardingChecklist;
use App\Domains\Onboarding\Services\OnboardingLateSteps;
use App\Domains\Onboarding\Services\OnboardingState;
use App\Domains\Staff\Enums\Permission;
use App\Domains\Staff\Live\StaffNotificationsChannel;
use App\Domains\Staff\Models\User;
use App\Domains\Staff\Services\StaffNotificationInbox;
use App\Domains\Staff\Support\SupportAccessSession;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Services\CurrentAccessState;
use App\Http\Shell\ApplicationRail;
use App\Http\Shell\ApplicationRegistry;
use App\Http\Shell\AssistantSwitcher;
use App\Http\Shell\NavigationBuilder;
use App\Http\Shell\ShellApplication;
use App\Http\Shell\SolutionExtensions;
use App\Http\Shell\SolutionUiMapInterface;
use App\Http\Shell\WorkspaceDeletionPresenter;
use App\Infrastructure\Broadcasting\BroadcasterStatus;
use App\Infrastructure\Onboarding\LateStepAnnouncer;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Inertia\Middleware;

final class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * The applications of this request's user, once worked out ({@see self::applicationList()}).
     *
     * @var list<ShellApplication>|null
     */
    private ?array $applicationList = null;

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        $version = parent::version($request);
        // The tenant's Solution bundles: activating, deactivating or updating one reloads the console on the next visit.
        $solutions = app(SolutionUiMapInterface::class)->versionSuffix();

        return '' === $solutions ? $version : $version . $solutions;
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $shared = [
            ...parent::share($request),
            'csrf_token' => csrf_token(),
            'locale'     => app()->getLocale(),
            // Page translations by namespace, never whole files of other pages.
            'translations' => [
                'builder' => trans('builder'),
                'auth'    => trans('auth'),
            ],
            'accessState' => $this->accessState(),
            // Everything below is a closure: this middleware runs in the `web` group, before the route middleware that
            // resolves the tenant's assistant, and on a page without a tenant nobody can be asked for.
            'auth' => [
                'user'        => fn (): ?array => $this->user($request),
                'permissions' => fn (): array => $this->permissions($request),
            ],
            'flash' => fn (): array => [
                'success' => $request->hasSession() ? $request->session()->get('success') : null,
                'error'   => $request->hasSession() ? $request->session()->get('error') : null,
            ],
            'broadcaster'   => fn (): array => $this->broadcaster($request),
            'supportAccess' => fn (): ?array => $this->supportAccess($request),
        ];

        if (! $this->isConsoleRequest($request)) {
            return $shared;
        }

        // The shell's own props; the builder and the other `web` pages never carry them.
        $shared['translations']['console'] = trans('console');
        $shared['shell']                   = fn (): array => $this->shell();
        $shared['navigation']              = fn (): ?array => $this->navigation($request);
        $shared['assistants']              = fn (): ?array => $this->assistants($request);
        $shared['applications']            = fn (): ?array => $this->applications($request);
        // What the Solutions served to the tenant add to Core's screens (extension-contract).
        $shared['extensions']    = fn (): ?array => $request->user() instanceof User ? app(SolutionExtensions::class)->props($request->user(), $request) : null;
        $shared['notifications'] = fn (): ?array => $this->notifications($request);
        // The banner of a scheduled workspace deletion, for the tenant's admins; one indexed landlord query a page.
        $shared['workspaceDeletionBanner'] = fn (): ?array => $request->user() instanceof User ? app(WorkspaceDeletionPresenter::class)->banner($request->user()) : null;
        $shared['onboarding']              = fn (): ?array => $this->onboarding($request);
        // Closures, so a partial reload (`only`) never asks the steps anything.
        $shared['onboardingChecklist'] = fn (): ?array => $this->onboardingChecklist($request);
        $shared['onboardingLateSteps'] = fn (): ?array => $this->onboardingLateSteps($request);

        return $shared;
    }

    /**
     * Whether the route runs in the console's `admin` or `console` stack (both end in {@see SetConsoleRootView}).
     */
    private function isConsoleRequest(Request $request): bool
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return false;
        }

        return in_array(SetConsoleRootView::class, app('router')->gatherRouteMiddleware($route), true);
    }

    /**
     * Fixed endpoints and choices of the shell, and the installation name and release its footer shows.
     *
     * @return array{localeUrl: string, logoutUrl: string, supportLeaveUrl: string, locales: list<string>, appName: string, version: string}
     */
    private function shell(): array
    {
        return [
            'localeUrl'       => route('console.locale.update', [], false),
            'logoutUrl'       => route('console.auth.logout', [], false),
            'supportLeaveUrl' => route('support.leave', [], false),
            'locales'         => SetLocale::SUPPORTED_LOCALES,
            // The installation's own name, the holder of the copyright in the footer.
            'appName' => (string) config('app.name', 'FaPost'),
            // The release this installation runs, from the image (`dev` in a checkout).
            'version' => (string) config('app.version', 'dev'),
        ];
    }

    /**
     * The notification bell: one count of the user's unread notifications (an indexed query on the notifiable), and
     * where the bell reads the list, polls the count and marks everything read. The list itself loads when it opens.
     * `live` is the user's own channel while a broadcaster delivers and a tenant is in context; without it the bell polls.
     *
     * @return array{unread: int, indexUrl: string, countUrl: string, readAllUrl: string, live: array{channel: string, event: string}|null}|null
     */
    private function notifications(Request $request): ?array
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return null;
        }

        return [
            'unread'     => app(StaffNotificationInbox::class)->unreadCount($user),
            'indexUrl'   => route('console.notifications.index', [], false),
            'countUrl'   => route('console.notifications.count', [], false),
            'readAllUrl' => route('console.notifications.read-all', [], false),
            'live'       => $this->notificationsChannel($user),
        ];
    }

    /**
     * @return array{channel: string, event: string}|null
     */
    private function notificationsChannel(User $user): ?array
    {
        $tenants = app(TenantContextInterface::class);

        if (! app(BroadcasterStatus::class)->enabled() || ! $tenants->isResolved()) {
            return null;
        }

        return [
            'channel' => StaffNotificationsChannel::name($tenants->get()->getId(), (string) $user->getKey()),
            'event'   => StaffNotificationsChannel::EVENT,
        ];
    }

    /**
     * The side menu: an assistant's screens under `assistant/{assistant}`, otherwise the tenant-wide ones.
     *
     * @return array{mode: string, groups: list<array{label: string|null, items: list<array<string, mixed>>}>, searchUrl: string}|null
     */
    private function navigation(Request $request): ?array
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return null;
        }

        $builder    = app(NavigationBuilder::class);
        $assistants = app(CurrentAssistantInterface::class);
        $solution   = $this->solutionOf($request);

        // A Solution's page shows its application's menu.
        if (null !== $solution) {
            $application = $this->solutionApplication($request, $user, $solution);
            $parameters  = $assistants->isResolved() ? ['assistant' => (string) $assistants->get()->getKey()] : [];

            return [
                'mode'      => $assistants->isResolved() ? 'console' : 'admin',
                'groups'    => null === $application ? [] : app(ApplicationRegistry::class)->menu($user, $application),
                'searchUrl' => route('console.admin.search', $parameters, false),
            ];
        }

        // The search palette (applications, their pages, then records) took over from Filament's global search, which only
        // the admin panel had; every user has applications to find.
        $searchUrl = route('console.admin.search', [], false);

        if ($assistants->isResolved()) {
            $assistant = $assistants->get();

            // The tab's own assistant, so the Console's pages it finds are this assistant's even when another tab
            // worked in another one since.
            return [
                'mode'      => 'console',
                'groups'    => $builder->console($user, $assistant),
                'searchUrl' => route('console.admin.search', ['assistant' => (string) $assistant->getKey()], false),
            ];
        }

        return ['mode' => 'admin', 'groups' => $builder->admin($user), 'searchUrl' => $searchUrl];
    }

    /**
     * The application rail: the applications the user may open, the pinned ones in the user's order and the current one.
     * On an assistant's screen the assistant is remembered in the session, so the Console opens on it again from the
     * Admin panel.
     *
     * @return array<string, mixed>|null
     */
    private function applications(Request $request): ?array
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return null;
        }

        $assistants = app(CurrentAssistantInterface::class);

        return app(ApplicationRail::class)->props(
            $user,
            $this->applicationList($request, $user),
            $this->solutionOf($request) ?? ($assistants->isResolved() ? ApplicationRegistry::CONSOLE : ApplicationRegistry::ADMIN),
        );
    }

    /**
     * The applications the user may open, worked out once per request: the rail and, on a Solution's page, the menu
     * both need them. On an assistant's screen the assistant is remembered in the session first.
     *
     * @return list<ShellApplication>
     */
    private function applicationList(Request $request, User $user): array
    {
        if (null !== $this->applicationList) {
            return $this->applicationList;
        }

        $assistants = app(CurrentAssistantInterface::class);
        $current    = $assistants->isResolved() ? $assistants->get() : null;
        $session    = $request->hasSession() ? $request->session() : null;

        if (null !== $current) {
            $session?->put(ApplicationRegistry::LAST_ASSISTANT, (string) $current->getKey());
        }

        $last = $session?->get(ApplicationRegistry::LAST_ASSISTANT);

        return $this->applicationList = app(ApplicationRegistry::class)->for($user, $current, [is_string($last) ? $last : null]);
    }

    /**
     * The Solution whose route answers the request: Core names every Solution route `solutions.<id>.*`.
     */
    private function solutionOf(Request $request): ?string
    {
        return EnsureSolutionActive::solutionOf($request);
    }

    /**
     * The application of the Solution the request is in, as the rail offers it to the user.
     */
    private function solutionApplication(Request $request, User $user, string $solution): ?ShellApplication
    {
        foreach ($this->applicationList($request, $user) as $application) {
            if ($application->key === $solution) {
                return $application;
            }
        }

        return null;
    }

    /**
     * The assistant switcher; only the assistant screens have one.
     *
     * @return array<string, mixed>|null
     */
    private function assistants(Request $request): ?array
    {
        $user       = $request->user();
        $assistants = app(CurrentAssistantInterface::class);

        if (! $user instanceof User || ! $assistants->isResolved()) {
            return null;
        }

        return app(AssistantSwitcher::class)->for($user, $assistants->get());
    }

    /**
     * @return array{id: string, name: string, email: string, isAdmin: bool}|null
     */
    private function user(Request $request): ?array
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return null;
        }

        return [
            'id'      => (string) $user->getKey(),
            'name'    => (string) $user->name,
            'email'   => (string) $user->email,
            'isAdmin' => $user->isAdmin(),
        ];
    }

    /**
     * Permission values the user holds, to show or hide controls. The server still authorizes every action.
     *
     * @return list<string>
     */
    private function permissions(Request $request): array
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return [];
        }

        return $user->getAllPermissions()->pluck('name')->values()->all();
    }

    /**
     * What the browser needs to decide whether live updates are possible, and how to reach the websocket server when
     * they are. `null` is Laravel's "no broadcasting". A guest gets no endpoint: there is no channel it may join, so the
     * sign-in page never opens a socket (signing in is a full page load, which brings the endpoint).
     *
     * @return array{enabled: bool, name: string, client: array<string, mixed>|null}
     */
    private function broadcaster(Request $request): array
    {
        $status = app(BroadcasterStatus::class);

        return [
            'enabled' => $status->enabled(),
            'name'    => $status->name(),
            'client'  => null === $request->user() ? null : $status->client(),
        ];
    }

    /**
     * The operator behind a support session, for its banner. Only the platform support user has one.
     *
     * @return array{operatorName: string, operatorEmail: string, expiresAt: string}|null
     */
    private function supportAccess(Request $request): ?array
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->isPlatformSupport() || ! $request->hasSession()) {
            return null;
        }

        $current = (new SupportAccessSession($request->session()))->current();

        if (null === $current) {
            return null;
        }

        return [
            'operatorName'  => $current['operator_name'],
            'operatorEmail' => $current['operator_email'],
            'expiresAt'     => $current['expires_at'],
        ];
    }

    /**
     * Whether the tenant is still in the setup wizard, for the support banner. Only a platform support session gets it:
     * the staff of a pending tenant are held in the wizard and need no banner. The wizard's own pages send an
     * `onboarding` prop of their own (the steps), which replaces this one for the page.
     *
     * @return array{pending: true}|null
     */
    private function onboarding(Request $request): ?array
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->isPlatformSupport()) {
            return null;
        }

        return app(OnboardingState::class)->isPending() ? ['pending' => true] : null;
    }

    /**
     * The setup checklist of a tenant that went through the wizard, for a user who may do its steps: every step with
     * its state and link, how many are left, where to hide it and where to accept it for the tenant. `null` when there is nothing to show (see
     * {@see OnboardingChecklist::for()}); never for the platform support user.
     *
     * @return array{items: list<array{key: string, required: bool, complete: bool, accepted: bool, url: string}>, remaining: int, hideUrl: string, acceptUrl: string}|null
     */
    private function onboardingChecklist(Request $request): ?array
    {
        $user = $request->user();

        if (! $user instanceof User || $user->isPlatformSupport()) {
            return null;
        }

        $view = app(OnboardingChecklist::class)->for(
            $user->can(Permission::ManageSettings->value),
            $user->onboarding_checklist_hidden,
        );

        if (null === $view) {
            return null;
        }

        return [
            'items'     => $view->items,
            'remaining' => $view->remaining(),
            'hideUrl'   => route('console.admin.onboarding.checklist.hide', [], false),
            'acceptUrl' => route('console.admin.onboarding.checklist.accept', [], false),
        ];
    }

    /**
     * The required steps that appeared after the tenant finished onboarding and are still open, for the banner. Every
     * staff user sees it, the platform support user too (the tenant's state, not a personal one); `canAct` tells whether
     * the user may do the step. A full page load by a person of the tenant also announces a new late step in the bell.
     *
     * @return array{steps: list<array{key: string, url: string}>, canAct: bool}|null
     */
    private function onboardingLateSteps(Request $request): ?array
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return null;
        }

        $steps = app(OnboardingLateSteps::class)->open();

        if ([] === $steps) {
            return null;
        }

        if (! $user->isPlatformSupport()) {
            app(LateStepAnnouncer::class)->announce($steps);
        }

        return ['steps' => $steps, 'canAct' => $user->can(Permission::ManageSettings->value)];
    }

    /**
     * The tenant's access mode and notice for the builder and the UI kit.
     *
     * @return array{mode: string, notice: array{title: string, message: string|null, actionLabel: string|null, actionUrl: string|null}|null}
     */
    private function accessState(): array
    {
        $state  = app(CurrentAccessState::class)->get();
        $notice = $state->notice;

        return [
            'mode'   => $state->mode->value,
            'notice' => null === $notice ? null : [
                'title'       => $notice->title,
                'message'     => $notice->message,
                'actionLabel' => $notice->actionLabel,
                'actionUrl'   => $notice->actionUrl,
            ],
        ];
    }
}
