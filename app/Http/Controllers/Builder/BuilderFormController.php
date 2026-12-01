<?php

declare(strict_types=1);

namespace App\Http\Controllers\Builder;

use App\Domains\Forms\Exceptions\StaleFormVersionException;
use App\Domains\Forms\Services\FormAuthoringService;
use App\Domains\Forms\Validation\FormField;
use App\Domains\Forms\Validation\FormFieldConstraint;
use App\Domains\Forms\Validation\FormFieldType;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RefuseWritesWhenTenantStopped;
use App\Http\Requests\FormContentLanguages;
use App\Http\Requests\SaveFormRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The schema editor of one form: the builder app's second page, built from the kit (`FormBuilder/FormEditor`).
 *
 * The controller orchestrates: it authorizes through the form's policy and hands the write to
 * {@see FormAuthoringService}. What a field of each type offers — its constraints and their kinds, options,
 * placeholder — comes from {@see FormFieldType} as the `fieldTypes` prop, so the editor holds no literal of a type. A
 * save stays on the editor with the version just written.
 */
final class BuilderFormController extends Controller
{
    public function __construct(
        private readonly FormAuthoringService $forms,
        private readonly FormContentLanguages $languages,
    ) {
    }

    public function show(string $form, RefuseWritesWhenTenantStopped $writeGuard, Request $request): Response
    {
        $record = $this->forms->findInTenant($form);

        Gate::authorize('update', $record);

        $base = $this->languages->base();

        return Inertia::render('FormBuilder/FormEditor', [
            'form' => [
                'id'      => (string) $record->getKey(),
                'name'    => $record->name,
                'version' => $record->version,
                'schema'  => ['fields' => array_values((array) ($record->schema['fields'] ?? []))],
            ],
            'fieldTypes' => array_map(
                static fn (FormFieldType $type): array => [
                    'type'           => $type->value,
                    'label'          => (string) __('forms.types.' . $type->value),
                    'inputType'      => $type->inputType(),
                    'hasOptions'     => $type->hasOptions(),
                    'hasPlaceholder' => $type->hasPlaceholder(),
                    'constraints'    => array_map(
                        static fn (FormFieldConstraint $constraint): array => [
                            'name'  => $constraint->value,
                            'kind'  => $constraint->kind()->value,
                            'label' => (string) __('forms.constraints.' . $constraint->value),
                        ],
                        $type->constraints(),
                    ),
                ],
                FormFieldType::cases(),
            ),
            'rules' => [
                // The pattern without PHP's delimiters, for a JavaScript RegExp.
                'idPattern'     => mb_substr(FormField::ID_PATTERN, 1, -1),
                'maxFields'     => SaveFormRequest::MAX_FIELDS,
                'maxOptions'    => SaveFormRequest::MAX_OPTIONS,
                'maxTextLength' => SaveFormRequest::MAX_TEXT_LENGTH,
            ],
            // The texts of the server's own schema errors, by code, so the editor's check reads the same as a refusal.
            'schemaErrors' => (array) __('forms.schema_errors'),
            'languages'    => array_map(
                static fn (string $code): array => ['code' => $code, 'isBase' => $code === $base],
                $this->languages->all(),
            ),
            'readOnly' => $writeGuard->refusesWritesFor($request->user()),
            'urls'     => [
                'save' => route('builder.forms.update', ['form' => (string) $record->getKey()], false),
                'back' => route('console.forms.index', ['assistant' => $record->assistant_id], false),
            ],
        ]);
    }

    /**
     * Saves against the version the editor loaded; a stale save is refused under `version` and writes nothing, so the
     * editor keeps the person's work.
     *
     * @throws ValidationException
     */
    public function update(SaveFormRequest $request, string $form): RedirectResponse
    {
        $record = $this->forms->findInTenant($form);

        try {
            $this->forms->save($record, $request->formName(), $request->formSchema(), $request->expectedVersion());
        } catch (StaleFormVersionException $exception) {
            throw ValidationException::withMessages([
                'version' => (string) __('forms.stale', ['version' => $exception->currentVersion]),
            ]);
        }

        Inertia::flash('success', (string) __('builder.forms.saved', ['version' => $record->version]));

        return redirect()->to(route('builder.forms.show', ['form' => (string) $record->getKey()], false));
    }
}
