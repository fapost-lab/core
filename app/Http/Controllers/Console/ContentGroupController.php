<?php

declare(strict_types=1);

namespace App\Http\Controllers\Console;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Flow\Grouping\FlowGroupMembers;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Forms\Grouping\FormGroupMembers;
use App\Domains\Forms\Models\Form;
use App\Domains\Grouping\DTOs\GroupMemberCounts;
use App\Domains\Grouping\Exceptions\ContentGroupNotEmptyException;
use App\Domains\Grouping\Models\ContentGroup;
use App\Domains\Grouping\Services\ContentGroupService;
use App\Domains\Grouping\Services\GroupMembers;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Http\Controllers\Controller;
use App\Http\DataTable\DataTable;
use App\Http\Requests\Console\ContentGroupRequest;
use App\Http\Requests\Console\DestroyContentGroupsRequest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Groups of flows, templates and forms on the Inertia console. A group belongs to the assistant in the URL, which
 * {@see ContentGroupService} bounds every read and write by.
 *
 * Deleting a group that still holds records is refused by the service; this controller turns the refusal into an error
 * toast and keeps the user where they were. The counters of what a group holds come from {@see GroupMembers}, one
 * query per member source for the page.
 */
final class ContentGroupController extends Controller
{
    public function __construct(
        private readonly ContentGroupService $groups,
        private readonly CurrentAssistantInterface $assistant,
        private readonly GroupMembers $members,
        private readonly TenantContextInterface $tenants,
    ) {
    }

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ContentGroup::class);

        $table = new DataTable(sortable: ['name'], searchable: ['name'], defaultSort: 'name');

        /** @var array<string, GroupMemberCounts> $counts */
        $counts = [];

        return Inertia::render('Console/ContentGroups/Index', [
            'table' => $table->respond(
                $request,
                $this->groups->query(),
                function (ContentGroup $group) use (&$counts): array {
                    $held = $counts[(string) $group->getKey()] ?? new GroupMemberCounts();

                    return [
                        'id'             => (string) $group->getKey(),
                        'name'           => $group->name,
                        'flowsCount'     => $held->of(FlowGroupMembers::FLOWS),
                        'templatesCount' => $held->of(FlowGroupMembers::TEMPLATES),
                        'formsCount'     => $held->of(FormGroupMembers::FORMS),
                        ...$this->contentLinks((string) $group->getKey(), $held),
                        'editUrl'   => $this->url('edit', ['record' => $group->getKey()]),
                        'deleteUrl' => $this->url('destroy', ['record' => $group->getKey()]),
                    ];
                },
                function (Collection $page) use (&$counts): void {
                    $counts = $this->members->countFor(
                        $this->tenants->get()->getId(),
                        $page->map(static fn (ContentGroup $group): string => (string) $group->getKey())->all(),
                    );
                },
            ),
            'can' => [
                'create' => Gate::allows('create', ContentGroup::class),
                'update' => Gate::allows('update', new ContentGroup()),
                'delete' => Gate::allows('deleteAny', ContentGroup::class),
            ],
            'urls' => [
                'index'       => $this->url('index'),
                'create'      => $this->url('create'),
                'destroyMany' => $this->url('destroy-many'),
            ],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', ContentGroup::class);

        return Inertia::render('Console/ContentGroups/Create', [
            'urls' => ['index' => $this->url('index'), 'submit' => $this->url('store')],
        ]);
    }

    public function store(ContentGroupRequest $request): RedirectResponse
    {
        $this->groups->create(['name' => (string) $request->validated('name')]);

        return $this->backToIndex(trans('console.content_groups.created'));
    }

    /**
     * Creates a group from a screen's form, without leaving it: the user is sent back to the form's page, and the new
     * group's id rides along as flash data so the form can select it.
     */
    public function storeInline(ContentGroupRequest $request): RedirectResponse
    {
        $group = $this->groups->create(['name' => (string) $request->validated('name')]);

        Inertia::flash(['success' => trans('console.content_groups.created'), 'groupId' => (string) $group->getKey()]);

        return redirect()->back(fallback: $this->url('index'));
    }

    /*
     * Route parameters reach an action by position, not by name, so `$assistantKey` (the assistant in the URL, already
     * resolved by the console stack) has to be declared ahead of `$record`.
     */
    public function edit(string $assistantKey, string $record): Response
    {
        $group = $this->groups->findForAssistant($record);

        Gate::authorize('update', $group);

        return Inertia::render('Console/ContentGroups/Edit', [
            'group'    => ['id' => (string) $group->getKey(), 'name' => $group->name],
            'contents' => $this->contents($group),
            'urls'     => ['index' => $this->url('index'), 'submit' => $this->url('update', ['record' => $group->getKey()])],
        ]);
    }

    public function update(ContentGroupRequest $request, string $assistantKey, string $record): RedirectResponse
    {
        $this->groups->update($this->groups->findForAssistant($record), ['name' => (string) $request->validated('name')]);

        return $this->backToIndex(trans('console.content_groups.updated'));
    }

    public function destroy(string $assistantKey, string $record): RedirectResponse
    {
        $group = $this->groups->findForAssistant($record);

        Gate::authorize('delete', $group);

        try {
            $this->groups->delete($group);
        } catch (ContentGroupNotEmptyException) {
            return $this->backToList(trans('console.content_groups.delete_blocked'), 'error');
        }

        return $this->backToList(trans('console.content_groups.deleted'));
    }

    public function destroyMany(DestroyContentGroupsRequest $request): RedirectResponse
    {
        $result = $this->groups->deleteMany($request->ids());

        if (0 === $result['deleted'] && $result['blocked'] > 0) {
            return $this->backToList(trans('console.content_groups.delete_blocked'), 'error');
        }

        if ($result['blocked'] > 0) {
            return $this->backToList(trans('console.content_groups.delete_many_blocked', $result));
        }

        return $this->backToList(trans('console.content_groups.deleted_many', ['count' => $result['deleted']]));
    }

    /**
     * What one group holds, with where to look at it, for the edit page.
     *
     * @return array{flows: int, templates: int, forms: int, flowsUrl: string|null, templatesUrl: string|null, formsUrl: string|null}
     */
    private function contents(ContentGroup $group): array
    {
        $groupId = (string) $group->getKey();
        $held    = $this->members->countFor($this->tenants->get()->getId(), [$groupId])[$groupId] ?? new GroupMemberCounts();

        return [
            'flows'     => $held->of(FlowGroupMembers::FLOWS),
            'templates' => $held->of(FlowGroupMembers::TEMPLATES),
            'forms'     => $held->of(FormGroupMembers::FORMS),
            ...$this->contentLinks($groupId, $held),
        ];
    }

    /**
     * The lists that show what a group holds, already filtered to the group. A link is null when the group holds
     * nothing of that kind or the user may not list them, so the page never offers a list that would refuse.
     *
     * @return array{flowsUrl: string|null, templatesUrl: string|null, formsUrl: string|null}
     */
    private function contentLinks(string $groupId, GroupMemberCounts $held): array
    {
        $canListFlows = Gate::allows('viewAny', FlowDraft::class);
        $canListForms = Gate::allows('viewAny', Form::class);

        return [
            'flowsUrl'     => $canListFlows && $held->of(FlowGroupMembers::FLOWS) > 0 ? $this->filteredList('console.flows.index', $groupId) : null,
            'templatesUrl' => $canListFlows && $held->of(FlowGroupMembers::TEMPLATES) > 0 ? $this->filteredList('console.flow-templates.index', $groupId) : null,
            'formsUrl'     => $canListForms && $held->of(FormGroupMembers::FORMS) > 0 ? $this->filteredList('console.forms.index', $groupId) : null,
        ];
    }

    /**
     * A member list opened on one group: the list's `filter[group]`.
     */
    private function filteredList(string $route, string $groupId): string
    {
        return route($route, ['assistant' => (string) $this->assistant->get()->getKey(), 'filter' => ['group' => $groupId]], false);
    }

    /**
     * After a form: the list, as it opens by default. The message is Inertia flash data, so it reaches the toast once
     * and is not kept in the browser's history.
     */
    private function backToIndex(string $message): RedirectResponse
    {
        Inertia::flash('success', $message);

        return redirect()->to($this->url('index'));
    }

    /**
     * After a delete from the list: the list the user was on, with its search, sort and page (the referer), or the
     * default list when there is none.
     *
     * @param  'success'|'error'  $kind
     */
    private function backToList(string $message, string $kind = 'success'): RedirectResponse
    {
        Inertia::flash($kind, $message);

        return redirect()->back(fallback: $this->url('index'));
    }

    /**
     * A relative URL of one of this screen's routes, inside the current assistant's console.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function url(string $action, array $parameters = []): string
    {
        return route('console.content-groups.' . $action, ['assistant' => (string) $this->assistant->get()->getKey(), ...$parameters], false);
    }
}
