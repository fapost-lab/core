<?php

declare(strict_types=1);

namespace App\Domains\Forms\Services;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Audit\Contracts\AuditTrailInterface;
use App\Domains\Audit\DTOs\AuditChanges;
use App\Domains\Audit\DTOs\AuditRecord;
use App\Domains\Audit\Enums\AuditAction;
use App\Domains\Forms\Contracts\FormUsageInterface;
use App\Domains\Forms\Exceptions\FormInUseException;
use App\Domains\Forms\Exceptions\StaleFormVersionException;
use App\Domains\Forms\Jobs\DeleteFormFilesJob;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Forms\Repositories\FormUploadRepository;
use App\Domains\Forms\Validation\FormFieldType;
use App\Domains\Forms\Validation\FormSchemaRules;
use App\Domains\Forms\Validation\InvalidFormSchemaException;
use App\Domains\Grouping\Models\ContentGroup;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * The forms of an assistant as the console and the builder's schema editor write them: create, save, delete, each recorded in
 * the audit log (the name as a value, the schema as a marker).
 *
 * Every schema is checked by {@see FormSchemaRules} before it is written, whoever calls: a schema the server could not
 * check answers against never becomes a version. Versions and snapshots are {@see FormRepository}'s.
 */
final readonly class FormAuthoringService
{
    /**
     * @param  ConnectionResolverInterface  $db  asked for the default connection at the moment of writing, never
     *                                           captured: a tenant switch after construction moves it
     */
    public function __construct(
        private FormRepository $forms,
        private CurrentAssistantInterface $assistant,
        private AuditTrailInterface $audit,
        private ConnectionResolverInterface $db,
        private FormUsageInterface $usage,
        private FormUploadRepository $uploads,
    ) {
    }

    /**
     * The schema a new form starts with: one optional text field, its label in the base language. A form needs a field
     * to be a valid schema, and the editor opens on it.
     *
     * @return array{fields: list<array<string, mixed>>}
     */
    public static function starterSchema(string $baseLanguage, string $label): array
    {
        return ['fields' => [[
            'id'       => self::newFieldId(),
            'type'     => FormFieldType::Text->value,
            'label'    => [$baseLanguage => $label],
            'required' => false,
        ]]];
    }

    /**
     * A field id as the editor makes them: `f_` and eight lowercase letters or digits. Never shown and never edited:
     * answers are keyed by it across versions.
     */
    public static function newFieldId(): string
    {
        return 'f_' . mb_strtolower(Str::random(8));
    }

    /**
     * The forms of the current assistant for the list, with the group's name (`group_name`, to sort by; null when the
     * form has no group or the group is gone).
     *
     * @return Builder<Form>
     */
    public function query(): Builder
    {
        return $this->forms->queryForAssistant($this->assistantId())->addSelect([
            'group_name' => ContentGroup::query()
                ->select('name')
                ->whereColumn('content_groups.id', 'forms.content_group_id'),
        ]);
    }

    /**
     * Keeps the forms of one group. Anything that is not a group id is no filter at all.
     *
     * @param  Builder<Form>  $query
     *
     * @return bool whether the filter was applied
     */
    public function filterByGroup(Builder $query, string $groupId): bool
    {
        if (!Str::isUuid($groupId)) {
            return false;
        }

        $query->where('forms.content_group_id', $groupId);

        return true;
    }

    /**
     * Gathers the forms of a group next to each other, groups by name, forms without a group (or whose group is gone)
     * last. The list's own sort orders the forms inside a group.
     *
     * @param  Builder<Form>  $query
     */
    public function orderByGroup(Builder $query): void
    {
        // A form whose group is gone (the column has no foreign key) counts as having none. An explicit CASE: where
        // NULLs sort differs between Postgres and SQLite.
        $exists = 'EXISTS (SELECT 1 FROM content_groups WHERE content_groups.id = forms.content_group_id)';

        $query->orderByRaw("CASE WHEN {$exists} THEN 0 ELSE 1 END")
            ->orderBy('group_name')
            ->orderByRaw("CASE WHEN {$exists} THEN forms.content_group_id END");
    }

    /**
     * @throws ModelNotFoundException when the id is not a form of the current assistant
     */
    public function findForAssistant(string $id): Form
    {
        $form = Str::isUuid($id) ? $this->forms->findForAssistant($id, $this->assistantId()) : null;

        if (null === $form) {
            throw (new ModelNotFoundException())->setModel(Form::class, [$id]);
        }

        return $form->setRelation('assistant', $this->assistant->get());
    }

    /**
     * A form of the current tenant, whichever assistant owns it, with that assistant loaded for the policy: the builder
     * opens a form by its id alone, with no assistant in the URL.
     *
     * @throws ModelNotFoundException when the id is not a form of the current tenant
     */
    public function findInTenant(string $id): Form
    {
        return $this->forms->findInTenant($id) ?? throw (new ModelNotFoundException())->setModel(Form::class, [$id]);
    }

    /**
     * An unsaved form of the current assistant, to ask the policy about abilities that need a record when only the
     * screen's own answer is wanted. The policy looks at the record's assistant, so it is set.
     */
    public function abilityProbe(): Form
    {
        return new Form()->setRelation('assistant', $this->assistant->get());
    }

    /**
     * @param  array<array-key, mixed>  $schema
     *
     * @throws InvalidFormSchemaException
     */
    public function create(string $name, array $schema, ?string $groupId = null): Form
    {
        FormSchemaRules::fromSchema($schema);

        return $this->db->connection()->transaction(function () use ($name, $schema, $groupId): Form {
            $form = $this->forms->create($this->assistantId(), $name, $schema, $groupId);

            $this->record(
                AuditAction::FormCreated,
                $form,
                AuditChanges::created([
                    'name'             => $form->name,
                    'content_group_id' => $form->content_group_id,
                    'version'          => $form->version,
                ])->merge(AuditChanges::markers(['schema'])),
            );

            return $form;
        });
    }

    /**
     * @param  array<array-key, mixed>  $schema
     *
     * @throws InvalidFormSchemaException
     * @throws StaleFormVersionException when someone saved the form after `$expectedVersion` was loaded
     */
    public function save(Form $form, string $name, array $schema, int $expectedVersion): Form
    {
        FormSchemaRules::fromSchema($schema);

        return $this->db->connection()->transaction(function () use ($form, $name, $schema, $expectedVersion): Form {
            $before = ['name' => $form->name, 'version' => $form->version];

            $this->forms->save($form, $name, $schema, $expectedVersion);

            $after   = ['name' => $form->name, 'version' => $form->version];
            $changes = AuditChanges::between($before, $after, ['name', 'version']);

            if ($after['version'] !== $before['version']) {
                $changes = $changes->merge(AuditChanges::markers(['schema']));
            }

            if (!$changes->isEmpty()) {
                $this->record(AuditAction::FormUpdated, $form, $changes);
            }

            return $form;
        });
    }

    /**
     * Files the form in a group or takes it out of one (`null`). Not a change of the form's content: no new version
     * and no snapshot ({@see FormRepository::moveToGroup()}); the audit log records it as an update of the form.
     */
    public function moveToGroup(Form $form, ?string $groupId): Form
    {
        return $this->db->connection()->transaction(function () use ($form, $groupId): Form {
            $before = ['content_group_id' => $form->content_group_id];

            $this->forms->moveToGroup($form, $groupId);

            $changes = AuditChanges::between($before, ['content_group_id' => $form->content_group_id], ['content_group_id']);

            if (!$changes->isEmpty()) {
                $this->record(AuditAction::FormUpdated, $form, $changes);
            }

            return $form;
        });
    }

    /**
     * Deletes the form and its snapshots, unless a flow sends it or a live session waits for it. The files contacts
     * uploaded for its file fields go with it: their rows are removed with the form, so the transaction collects the
     * media files first and a job deletes them once it has committed.
     *
     * @throws FormInUseException
     */
    public function delete(Form $form): void
    {
        $mediaFileIds = $this->db->connection()->transaction(function () use ($form): array {
            $usage = $this->usage->usageOf($form);

            if ($usage->isUsed()) {
                throw new FormInUseException((string) $form->getKey(), $usage);
            }

            $mediaFileIds = $this->uploads->mediaFileIdsOfForm((string) $form->getKey());

            $this->forms->delete($form);

            $this->record(AuditAction::FormDeleted, $form);

            return $mediaFileIds;
        });

        if ([] !== $mediaFileIds) {
            DeleteFormFilesJob::dispatch((string) $form->tenant_id, $mediaFileIds);
        }
    }

    private function record(AuditAction $action, Form $form, ?AuditChanges $changes = null): void
    {
        $this->audit->record(new AuditRecord(
            action: $action,
            subject: $form,
            subjectLabel: $form->name,
            assistantId: $form->assistant_id,
            changes: $changes,
        ));
    }

    private function assistantId(): string
    {
        return (string) $this->assistant->get()->getKey();
    }
}
