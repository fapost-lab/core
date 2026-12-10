<?php

declare(strict_types=1);

namespace App\Domains\Forms\Repositories;

use App\Domains\Forms\Exceptions\StaleFormVersionException;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Models\FormVersion;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The current tenant's forms and the snapshots of their schema versions. Every read and write is bounded by the
 * tenant {@see TenantContextInterface::get()} names; a form and its snapshots are found only through the assistant
 * that owns the form.
 *
 * A form's version and its snapshot are written together: creating a form writes version 1 and its snapshot, and
 * every schema change raises the version under a row lock and adds the new snapshot in the same transaction, so the
 * snapshot of the current version always exists and no two changes take the same number.
 */
final readonly class FormRepository
{
    /**
     * @param  ConnectionResolverInterface  $db  asked for the default connection at the moment of writing, never
     *                                           captured: a tenant switch after construction moves the connection
     *                                           the models write through
     */
    public function __construct(
        private TenantContextInterface $tenants,
        private ConnectionResolverInterface $db,
    ) {
    }

    /**
     * Whether two schemas are the same, compared strictly with the keys of every object sorted: a `jsonb` column gives
     * keys back in its own order, and a loose comparison would take `null` for `false`.
     *
     * @param  array<array-key, mixed>  $left
     * @param  array<array-key, mixed>  $right
     */
    public static function sameSchema(array $left, array $right): bool
    {
        return self::canonical($left) === self::canonical($right);
    }

    /**
     * @param  array<array-key, mixed>  $schema
     */
    public function create(string $assistantId, string $name, array $schema, ?string $groupId = null): Form
    {
        $tenantId = $this->tenantId();

        return $this->db->connection()->transaction(function () use ($tenantId, $assistantId, $name, $schema, $groupId): Form {
            $form = Form::query()->forceCreate([
                'tenant_id'        => $tenantId,
                'assistant_id'     => $assistantId,
                'name'             => $name,
                'content_group_id' => $groupId,
                'schema'           => $schema,
                'version'          => 1,
            ]);

            $this->snapshot($form);

            return $form;
        });
    }

    /**
     * A form of the current tenant whatever its assistant, with that assistant loaded: the builder opens a form by its
     * id alone and asks the policy about the form's own assistant.
     */
    public function findInTenant(string $formId): ?Form
    {
        if (!Str::isUuid($formId)) {
            return null;
        }

        return Form::query()
            ->with('assistant')
            ->where('tenant_id', $this->tenantId())
            ->whereKey($formId)
            ->first();
    }

    public function findForAssistant(string $formId, string $assistantId): ?Form
    {
        if (!Str::isUuid($formId)) {
            return null;
        }

        return Form::query()
            ->where('tenant_id', $this->tenantId())
            ->where('assistant_id', $assistantId)
            ->whereKey($formId)
            ->first();
    }

    /**
     * Which of the given ids are forms of the assistant in the current tenant, in one query: their ids, lowercased. A
     * form of another assistant or tenant, a missing one and an id that is not a UUID are left out alike, so the caller
     * cannot tell another assistant's form from no form at all.
     *
     * @param  list<string>  $formIds
     *
     * @return list<string>
     */
    public function idsForAssistant(array $formIds, string $assistantId): array
    {
        $ids = array_values(array_unique(array_map(
            static fn (string $id): string => mb_strtolower($id),
            array_filter($formIds, static fn (string $id): bool => Str::isUuid($id)),
        )));

        if ([] === $ids) {
            return [];
        }

        return Form::query()
            ->where('tenant_id', $this->tenantId())
            ->where('assistant_id', $assistantId)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->map(static fn (mixed $id): string => mb_strtolower((string) $id))
            ->values()
            ->all();
    }

    /**
     * The forms of an assistant in the current tenant, as a query a list screen narrows and pages.
     *
     * @return Builder<Form>
     */
    public function queryForAssistant(string $assistantId): Builder
    {
        return Form::query()
            ->where('forms.tenant_id', $this->tenantId())
            ->where('forms.assistant_id', $assistantId);
    }

    /**
     * @return Collection<int, Form>
     */
    public function listForAssistant(string $assistantId): Collection
    {
        return Form::query()
            ->where('tenant_id', $this->tenantId())
            ->where('assistant_id', $assistantId)
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * Replaces the form's schema with a new version: the row is read again under a lock, its version raised by one
     * and the new version's snapshot written, all in one transaction. The given model is refreshed with the result.
     *
     * @param  array<array-key, mixed>  $schema
     */
    public function updateSchema(Form $form, array $schema): Form
    {
        $tenantId = $this->tenantId();

        $updated = $this->db->connection()->transaction(function () use ($tenantId, $form, $schema): Form {
            $locked = Form::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($form->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $locked->forceFill([
                'schema'  => $schema,
                'version' => $locked->version + 1,
            ])->save();

            $this->snapshot($locked);

            return $locked;
        });

        $form->setRawAttributes($updated->getAttributes(), true);

        return $form;
    }

    /**
     * Saves what the schema editor sends, in one transaction: the row is read again under a lock and its version
     * compared with the one the editor loaded first, so a stale save writes nothing — neither the name nor the schema.
     * The name is then written as given; the schema raises the version and adds its snapshot only when it differs from
     * the current one ({@see self::sameSchema()}), so saving an unchanged form adds no version. The given model is
     * refreshed with the result.
     *
     * @param  array<array-key, mixed>  $schema
     *
     * @throws StaleFormVersionException when the form is no longer at `$expectedVersion`
     */
    public function save(Form $form, string $name, array $schema, int $expectedVersion): Form
    {
        $tenantId = $this->tenantId();

        $saved = $this->db->connection()->transaction(function () use ($tenantId, $form, $name, $schema, $expectedVersion): Form {
            $locked = Form::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($form->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->version !== $expectedVersion) {
                throw new StaleFormVersionException($expectedVersion, $locked->version);
            }

            $locked->name = $name;

            $changed = !self::sameSchema($locked->schema, $schema);

            if ($changed) {
                $locked->forceFill([
                    'schema'  => $schema,
                    'version' => $locked->version + 1,
                ]);
            }

            $locked->save();

            if ($changed) {
                $this->snapshot($locked);
            }

            return $locked;
        });

        $form->setRawAttributes($saved->getAttributes(), true);

        return $form;
    }

    /**
     * Files the form in a group, or takes it out of one (`null`). Only `content_group_id` is written: a group is not
     * part of the schema, so the version stays, no snapshot is made, and `updated_at` is left alone, because the list's
     * "Updated" column describes the form's content. That is why this is a query-builder update without timestamps.
     * The given model is brought in line with the row.
     */
    public function moveToGroup(Form $form, ?string $groupId): Form
    {
        Form::query()
            ->where('tenant_id', $this->tenantId())
            ->whereKey($form->getKey())
            ->toBase()
            ->update(['content_group_id' => $groupId]);

        $form->setAttribute('content_group_id', $groupId);
        $form->syncOriginalAttribute('content_group_id');

        return $form;
    }

    /**
     * Deletes the form; its snapshots go with it (foreign key `cascadeOnDelete`).
     */
    public function delete(Form $form): void
    {
        Form::query()
            ->where('tenant_id', $this->tenantId())
            ->whereKey($form->getKey())
            ->delete();
    }

    /**
     * The schema snapshot of one version of a form the assistant owns in the current tenant; null when there is none.
     */
    public function findVersion(string $formId, string $assistantId, int $version): ?FormVersion
    {
        if (!Str::isUuid($formId)) {
            return null;
        }

        $tenantId = $this->tenantId();

        return FormVersion::query()
            ->where('tenant_id', $tenantId)
            ->where('form_id', $formId)
            ->where('version', $version)
            ->whereHas('form', function (Builder $form) use ($tenantId, $assistantId): void {
                $form->where('tenant_id', $tenantId)->where('assistant_id', $assistantId);
            })
            ->first();
    }

    /**
     * Every snapshot of a form, newest version first, read within the current tenant and only if the form belongs to
     * the assistant the given form record names.
     *
     * @return Collection<int, FormVersion>
     */
    public function versionsOf(Form $form): Collection
    {
        $tenantId = $this->tenantId();

        return FormVersion::query()
            ->where('tenant_id', $tenantId)
            ->where('form_id', $form->getKey())
            ->whereHas('form', function (Builder $owner) use ($tenantId, $form): void {
                $owner->where('tenant_id', $tenantId)->where('assistant_id', $form->assistant_id);
            })
            ->orderByDesc('version')
            ->get();
    }

    /**
     * @param  array<array-key, mixed>  $value
     *
     * @return array<array-key, mixed>
     */
    private static function canonical(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonical($item);
            }
        }

        return $value;
    }

    private function snapshot(Form $form): void
    {
        FormVersion::query()->create([
            'tenant_id' => $form->tenant_id,
            'form_id'   => $form->getKey(),
            'version'   => $form->version,
            'schema'    => $form->schema,
        ]);
    }

    private function tenantId(): string
    {
        return $this->tenants->get()->getId();
    }
}
