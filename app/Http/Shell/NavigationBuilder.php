<?php

declare(strict_types=1);

namespace App\Http\Shell;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Audit\Models\ActivityEntry;
use App\Domains\Broadcasting\Models\Broadcast;
use App\Domains\Channels\Models\Channel;
use App\Domains\Contact\Models\Contact;
use App\Domains\Contact\Models\ContactGroup;
use App\Domains\Contact\Models\ContactSegment;
use App\Domains\Conversation\Models\Conversation;
use App\Domains\Conversation\Services\ConversationInbox;
use App\Domains\Credentials\Models\Credential;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Flow\Models\FlowLog;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Forms\Models\Form;
use App\Domains\Grouping\Models\ContentGroup;
use App\Domains\Staff\Enums\Permission;
use App\Domains\Staff\Models\Role;
use App\Domains\Staff\Models\SupportAccessEntry;
use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Support\TenancyResolutionMode;
use Closure;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * The shell's side menu for the Inertia console, with the groups, order, labels and visibility of the Filament
 * navigation it replaced: a model's `viewAny` policy or the permission the Filament page asked for, so a user sees an
 * item exactly when Filament showed it. Administrators pass every check through `Gate::before`.
 *
 * Each item names its full `console.*` route; an item whose route does not exist is left out. `external` (a plain link, a full page load) is false for
 * every Core item; it stays for an item that leads off the console.
 *
 * An item may carry a second count beside its badge, `attention`, with the words a screen reader says for it: the
 * conversations item shows how many threads wait for an operator next to how many are unread.
 *
 * @phpstan-type Item array{key: string, label: string, href: string, icon: string, external: bool, badge: string|null, attention?: array{count: string, label: string}|null}
 * @phpstan-type Group array{label: string|null, items: list<Item>}
 */
final readonly class NavigationBuilder
{
    public function __construct(
        private ConversationInbox $inbox,
    ) {
    }

    /**
     * The menu of an assistant's screens (`assistant/{assistant}/*`). Without badges it asks no counts: the search
     * palette lists the pages of an application it is not in, and a count there would be a query nobody sees.
     *
     * @return list<Group>
     */
    public function console(User $user, Assistant $assistant, bool $badges = true): array
    {
        $overview   = __('assistant.navigation.groups.overview');
        $channels   = __('assistant.navigation.groups.channels');
        $flow       = __('assistant.navigation.groups.flow');
        $operations = __('assistant.navigation.groups.operations');
        $settings   = __('assistant.navigation.groups.settings');

        $entries = [
            $this->entry($overview, 'console.dashboard', __('console.navigation.dashboard'), 'layout-grid', -100, Gate::forUser($user)->allows('view', $assistant)),
            $this->entry($channels, 'console.channels.index', __('staff.channels.plural_label'), 'signal', 10, $this->canViewAny($user, Channel::class)),
            $this->entry($flow, 'console.content-groups.index', __('console.content_groups.navigation'), 'folder-open', 35, $this->canViewAny($user, ContentGroup::class)),
            $this->entry($flow, 'console.flows.index', __('assistant.flows.plural_label'), 'arrow-left-right', 40, $this->canViewAny($user, FlowDraft::class)),
            $this->entry($flow, 'console.flow-templates.index', __('console.flow_templates.navigation'), 'layout-template', 45, $this->canViewAny($user, FlowDraft::class)),
            $this->entry($flow, 'console.forms.index', __('console.forms.navigation'), 'clipboard-list', 55, $this->canViewAny($user, Form::class)),
            $this->entry($operations, 'console.flow-sessions.index', __('assistant.flow_sessions.plural_label'), 'list', 60, $this->canViewAny($user, FlowSession::class)),
            $this->entry($operations, 'console.flow-logs.index', __('assistant.flow_logs.plural_label'), 'file-text', 70, $this->canViewAny($user, FlowLog::class)),
            $this->entry($operations, 'console.contacts.index', __('contact.plural_label'), 'circle-user', 70, $this->canViewAny($user, Contact::class)),
            $this->entry($operations, 'console.contact-groups.index', __('contact_group.plural_label'), 'users-round', 72, $this->canViewAny($user, ContactGroup::class)),
            $this->entry(
                $operations,
                'console.conversations.index',
                __('conversation.plural_label'),
                'messages-square',
                75,
                $this->canViewAny($user, Conversation::class),
                $badges ? fn (): ?string => $this->unreadConversations($assistant) : null,
                $badges ? fn (): ?array => $this->waitingConversations($assistant) : null,
            ),
            $this->entry($operations, 'console.contact-segments.index', __('segment.plural_label'), 'funnel', 78, $this->canViewAny($user, ContactSegment::class)),
            $this->entry($operations, 'console.broadcasts.index', __('broadcast.plural_label'), 'megaphone', 80, $this->canViewAny($user, Broadcast::class)),
            $this->entry($settings, 'console.settings.edit', __('assistant.pages.settings.title'), 'settings', 50, $user->can(Permission::ManageAssistantSettings->value)),
            $this->entry($settings, 'console.translations.index', __('staff.tenant_translations.navigation'), 'languages', 70, $user->can(Permission::ManageTranslations->value)),
        ];

        return $this->groups($entries, ['assistant' => $assistant->getKey()]);
    }

    /**
     * The route name of the first screen of an assistant's console this user may open, in menu order (the dashboard
     * for who may manage the assistant), or null when none is theirs. The console is entered by assignment and every
     * screen asks its own permission, so the menu, not one fixed page, decides where a user lands.
     */
    public function entryRoute(User $user, Assistant $assistant): ?string
    {
        foreach ($this->console($user, $assistant, false) as $group) {
            foreach ($group['items'] as $item) {
                return $item['key'];
            }
        }

        return null;
    }

    /**
     * The menu of the tenant-wide screens (`admin/*`).
     *
     * The support access log is listed only while support access is switched on (`tenancy.support_access.enabled`): an
     * installation without an operator package, a self-hosted one among them, has no platform operator who could enter,
     * so the entry would only lead to an empty table. The screen itself stays reachable by its address.
     *
     * @return list<Group>
     */
    public function admin(User $user): array
    {
        $staff  = __('staff.navigation.group');
        $media  = __('media.navigation_group');
        $system = __('console.navigation.system');

        $entries = [
            $this->entry(null, 'console.admin.dashboard', __('console.navigation.dashboard'), 'home', -100, true),
            $this->entry(__('staff.assistants.label'), 'console.admin.assistants.index', __('staff.assistants.plural_label'), 'rocket', 0, $this->canViewAny($user, Assistant::class)),
            $this->entry($staff, 'console.admin.users.index', __('staff.users.plural_label'), 'users', 0, $this->canViewAny($user, User::class)),
            $this->entry($staff, 'console.admin.roles.index', __('staff.roles.plural_label'), 'shield-check', 0, $this->canViewAny($user, Role::class)),
            $this->entry($staff, 'console.admin.support-access.index', __('console.support_access.title'), 'life-buoy', 10, true === config('tenancy.support_access.enabled') && $this->canViewAny($user, SupportAccessEntry::class)),
            $this->entry(
                $media,
                'console.admin.media.index',
                __('media.plural_model_label'),
                'image',
                0,
                $user->can(Permission::ViewMedia->value) || $user->can(Permission::ManageMedia->value),
            ),
            $this->entry($media, 'console.admin.translations.index', __('staff.tenant_translations.navigation'), 'languages', 60, $user->can(Permission::ManageTranslations->value)),
            $this->entry($system, 'console.admin.activity.index', __('console.activity_log.title'), 'file-text', 90, $this->canViewAny($user, ActivityEntry::class)),
            $this->entry($system, 'console.admin.node-usage.index', __('console.node_usage.navigation'), 'blocks', 85, $this->canViewAny($user, FlowDraft::class)),
            $this->entry($system, 'console.admin.tenant-settings.edit', __('staff.tenant_settings.navigation'), 'sliders-horizontal', 100, $user->can(Permission::ManageSettings->value)),
            $this->entry(
                $system,
                'console.admin.health.index',
                __('console.health.navigation'),
                'heart-pulse',
                80,
                $user->can(Permission::ViewSystem->value),
            ),
            $this->entry($system, 'console.admin.usage.index', __('console.usage.navigation'), 'gauge', 90, $user->can(Permission::ManageSettings->value)),
            $this->entry($system, 'console.admin.credentials.index', __('console.credentials.navigation'), 'key-round', 96, $this->canViewAny($user, Credential::class)),
            $this->entry($system, 'console.admin.api-tokens.index', __('console.api_tokens.navigation'), 'key-square', 97, Gate::forUser($user)->allows(Permission::ManageApiTokens->value)),
            $this->entry($system, 'console.admin.data-export.index', __('console.data_export.navigation'), 'download', 98, $user->isAdmin() && ! $user->isPlatformSupport()),
            $this->entry($system, 'console.admin.solutions.index', __('console.solutions.navigation'), 'puzzle', 95, $user->can(Permission::ManageSettings->value)),
            $this->entry(
                $system,
                'console.admin.platform-settings.edit',
                __('console.platform_settings.navigation'),
                'settings',
                110,
                TenancyResolutionMode::Single === TenancyResolutionMode::fromConfig() && $user->isAdmin() && ! $user->isPlatformSupport(),
            ),
        ];

        return $this->groups($entries, []);
    }

    /**
     * @param  (Closure(): (string|null))|null                                    $badge
     * @param  (Closure(): (array{count: string, label: string}|null))|null       $attention
     *
     * @return array{group: string|null, route: string, label: string, icon: string, sort: int, visible: bool, badge: (Closure(): (string|null))|null, attention: (Closure(): (array{count: string, label: string}|null))|null}
     */
    private function entry(?string $group, string $route, string $label, string $icon, int $sort, bool $visible, ?Closure $badge = null, ?Closure $attention = null): array
    {
        return ['group' => $group, 'route' => $route, 'label' => $label, 'icon' => $icon, 'sort' => $sort, 'visible' => $visible, 'badge' => $badge, 'attention' => $attention];
    }

    /**
     * Keeps what the user may see, orders items by their sort within a group (declaration order breaks ties) and
     * keeps groups in the order they are first declared, the group-less one first as Filament showed it.
     *
     * @param  list<array{group: string|null, route: string, label: string, icon: string, sort: int, visible: bool, badge: (Closure(): (string|null))|null, attention: (Closure(): (array{count: string, label: string}|null))|null}>  $entries
     * @param  array<string, mixed>  $parameters
     *
     * @return list<Group>
     */
    private function groups(array $entries, array $parameters): array
    {
        $visible = array_values(array_filter(
            $entries,
            fn (array $entry): bool => $entry['visible'] && Route::has($entry['route']),
        ));

        /** @var array<string, list<array{sort: int, item: Item}>> $sorted */
        $sorted = [];
        $labels = [];

        foreach ($visible as $entry) {
            $name = $entry['route'];
            $key  = $entry['group'] ?? '';

            $labels[$key]   = $entry['group'];
            $sorted[$key][] = [
                'sort' => $entry['sort'],
                'item' => [
                    'key'       => $name,
                    'label'     => $entry['label'],
                    'href'      => route($name, $parameters, false),
                    'icon'      => $entry['icon'],
                    'external'  => false,
                    'badge'     => null === $entry['badge'] ? null : ($entry['badge'])(),
                    'attention' => null === $entry['attention'] ? null : ($entry['attention'])(),
                ],
            ];
        }

        $result = [];

        foreach ($sorted as $key => $rows) {
            usort($rows, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

            $result[] = ['label' => $labels[$key], 'items' => array_map(static fn (array $row): array => $row['item'], $rows)];
        }

        usort($result, static fn (array $a, array $b): int => (null === $a['label'] ? 0 : 1) <=> (null === $b['label'] ? 0 : 1));

        return $result;
    }

    /**
     * @param  class-string  $model
     */
    private function canViewAny(User $user, string $model): bool
    {
        return Gate::forUser($user)->allows('viewAny', $model);
    }

    /**
     * Threads with unread messages for the assistant, counted by the inbox over the query its list uses.
     */
    private function unreadConversations(Assistant $assistant): ?string
    {
        $count = $this->inbox->unreadCount($assistant);

        return $count > 0 ? (string) $count : null;
    }

    /**
     * Threads waiting for an operator, counted by the inbox over the query its list uses.
     *
     * @return array{count: string, label: string}|null
     */
    private function waitingConversations(Assistant $assistant): ?array
    {
        $count = $this->inbox->queuedCount($assistant);

        return $count > 0
            ? ['count' => (string) $count, 'label' => trans_choice('conversation.navigation.waiting', $count, ['count' => $count])]
            : null;
    }
}
