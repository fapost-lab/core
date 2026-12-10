<?php

declare(strict_types=1);

namespace App\Http\Controllers\Console;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Forms\Exceptions\FormInUseException;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Services\FormAuthoringService;
use App\Domains\Grouping\Services\ContentGroupService;
use App\Http\Controllers\Controller;
use App\Http\DataTable\DataTable;
use App\Http\Requests\Console\MoveFormToGroupRequest;
use App\Http\Requests\Console\StoreFormRequest;
use App\Http\Requests\FormContentLanguages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * An assistant's forms on the Inertia console: the list with its group filter and grouping, creating one by name, filing
 * one in a group, deleting one.
 *
 * A form's fields are edited in the builder's schema editor (`builder.forms.show`), a separate Inertia app: the list
 * links there with a plain link, and creating a form ends there with a full page load, as creating a flow does.
 */
final class FormController extends Controller
{
    public function __construct(
        private readonly FormAuthoringService $forms,
        private readonly ContentGroupService $groups,
        private readonly CurrentAssistantInterface $assistant,
    ) {
    }

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Form::class);

        $table = new DataTable(
            sortable: ['name', 'version', 'updated_at', 'group_name'],
            searchable: ['name'],
            defaultSort: 'name',
            filters: [
                'group' => fn (Builder $query, string $value): bool => $this->forms->filterByGroup($query, $value),
            ],
            groups: [
                'group' => fn (Builder $query) => $this->forms->orderByGroup($query),
            ],
        );

        $probe = $this->forms->abilityProbe();

        return Inertia::render('Console/Forms/Index', [
            'table' => $table->respond(
                $request,
                $this->forms->query(),
                function (Form $form): array {
                    $key    = (string) $form->getKey();
                    $fields = $form->schema['fields'] ?? [];

                    return [
                        'id'          => $key,
                        'name'        => $form->name,
                        'fieldsCount' => is_array($fields) ? count($fields) : 0,
                        'version'     => $form->version,
                        'updatedAt'   => $form->updated_at?->toIso8601String(),
                        // `group_name` is null when the group is gone, and such a form has no group.
                        'groupId'   => null === $form->getAttribute('group_name') ? null : $form->content_group_id,
                        'groupName' => $form->getAttribute('group_name'),
                        'editUrl'   => $this->editorUrl($form),
                        'groupUrl'  => $this->url('group', ['record' => $key]),
                        'deleteUrl' => $this->url('destroy', ['record' => $key]),
                    ];
                },
            ),
            // Offered to anyone who manages forms: filing a form needs no right over the groups themselves.
            'groups' => $this->groups->options(),
            'can'    => [
                'create' => Gate::allows('create', Form::class),
                'update' => Gate::allows('update', $probe),
                'delete' => Gate::allows('delete', $probe),
            ],
            'urls' => [
                'index' => $this->url('index'),
                'store' => $this->url('store'),
            ],
        ]);
    }

    /**
     * Creates the form with one text field and opens it in the builder. The field's label is content, so it is written
     * in the content base language, not in the staff member's own.
     */
    public function store(StoreFormRequest $request, FormContentLanguages $languages): HttpResponse
    {
        $form = $this->forms->create(
            $request->formName(),
            FormAuthoringService::starterSchema($languages->base(), (string) __('forms.default_field_label', [], $languages->base())),
            $request->groupId(),
        );

        return Inertia::location($this->editorUrl($form));
    }

    /*
     * Route parameters reach an action by position, not by name, so `$assistantKey` (the assistant in the URL, already
     * resolved by the console stack) has to be declared ahead of `$record`.
     */
    public function updateGroup(MoveFormToGroupRequest $request, string $assistantKey, string $record): RedirectResponse
    {
        $this->forms->moveToGroup($this->forms->findForAssistant($record), $request->groupId());

        Inertia::flash('success', trans('console.content_groups.moved'));

        return redirect()->back(fallback: $this->url('index'));
    }

    public function destroy(string $assistantKey, string $record): RedirectResponse
    {
        $form = $this->forms->findForAssistant($record);

        Gate::authorize('delete', $form);

        try {
            $this->forms->delete($form);
        } catch (FormInUseException $exception) {
            Inertia::flash('error', trans('console.forms.delete_blocked', [
                'flows'    => $exception->usage->flows,
                'sessions' => $exception->usage->sessions,
            ]));

            return redirect()->back(fallback: $this->url('index'));
        }

        Inertia::flash('success', trans('console.forms.deleted'));

        return redirect()->back(fallback: $this->url('index'));
    }

    private function editorUrl(Form $form): string
    {
        return route('builder.forms.show', ['form' => (string) $form->getKey()], false);
    }

    /**
     * A relative URL of one of this screen's routes, inside the current assistant's console.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function url(string $action, array $parameters = []): string
    {
        return route('console.forms.' . $action, ['assistant' => (string) $this->assistant->get()->getKey(), ...$parameters], false);
    }
}
