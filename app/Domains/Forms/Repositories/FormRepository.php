<?php

declare(strict_types=1);

namespace App\Domains\Forms\Repositories;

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
     * @param  array<array-key, mixed>  $schema
     */
    public function create(string $assistantId, string $name, array $schema): Form
    {
        $tenantId = $this->tenantId();

        return $this->db->connection()->transaction(function () use ($tenantId, $assistantId, $name, $schema): Form {
            $form = Form::query()->forceCreate([
                'tenant_id'    => $tenantId,
                'assistant_id' => $assistantId,
                'name'         => $name,
                'schema'       => $schema,
                'version'      => 1,
            ]);

            $this->snapshot($form);

            return $form;
        });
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
