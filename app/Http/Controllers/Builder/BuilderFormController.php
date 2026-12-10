<?php

declare(strict_types=1);

namespace App\Http\Controllers\Builder;

use App\Domains\Forms\Exceptions\StaleFormVersionException;
use App\Domains\Forms\Services\FormAnswersExporter;
use App\Domains\Forms\Services\FormAuthoringService;
use App\Domains\Forms\Validation\FormField;
use App\Domains\Forms\Validation\FormFieldConstraint;
use App\Domains\Forms\Validation\FormFieldType;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RefuseWritesWhenTenantStopped;
use App\Http\Requests\FormContentLanguages;
use App\Http\Requests\SaveFormRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
        private readonly FormAnswersExporter $exporter,
        private readonly TenantContextInterface $tenants,
        private readonly TenantSwitcher $switcher,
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
            // The labels of the file type groups a `type_groups` constraint names, by group, in the order they are offered.
            'typeGroups' => (array) __('forms.file_type_groups'),
            'languages'  => array_map(
                static fn (string $code): array => ['code' => $code, 'isBase' => $code === $base],
                $this->languages->all(),
            ),
            'readOnly' => $writeGuard->refusesWritesFor($request->user()),
            'can'      => ['exportAnswers' => Gate::allows('exportAnswers', $record)],
            'urls'     => [
                'save'    => route('builder.forms.update', ['form' => (string) $record->getKey()], false),
                'answers' => route('builder.forms.answers', ['form' => (string) $record->getKey()], false),
                'back'    => route('console.forms.index', ['assistant' => $record->assistant_id], false),
            ],
        ]);
    }

    /**
     * The answers of the form as a CSV download, streamed. Every text is read here, in the operator's language, before
     * the stream starts: the callback runs after the middleware has returned, and re-enters the tenant itself.
     */
    public function answers(string $form): StreamedResponse
    {
        $record = $this->forms->findInTenant($form);

        abort_if(null === $record, 404);

        Gate::authorize('exportAnswers', $record);

        $texts = [
            'submitted_at' => (string) __('builder.forms.answers_export.submitted_at'),
            'contact_id'   => (string) __('builder.forms.answers_export.contact_id'),
            'contact_name' => (string) __('builder.forms.answers_export.contact_name'),
            'form_version' => (string) __('builder.forms.answers_export.form_version'),
            'yes'          => (string) __('builder.forms.answers_export.yes'),
            'no'           => (string) __('builder.forms.answers_export.no'),
        ];
        $base = $this->languages->base();

        $tenant = $this->tenants->get();

        return response()->streamDownload(function () use ($record, $base, $texts, $tenant): void {
            $out = fopen('php://output', 'wb');

            if (false === $out) {
                return;
            }

            // The request's tenant context is gone by the time the body is sent: enter the tenant again.
            $this->switcher->runForTenant($tenant, function () use ($out, $record, $base, $texts): void {
                $this->exporter->write($out, $record, $base, $texts);
            });
            fclose($out);
        }, $this->exporter->filename($record, Carbon::now()->toDateString()), [
            'Content-Type'  => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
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
