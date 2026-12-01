<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Forms;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Assistant\Models\Assistant;
use App\Domains\Audit\Models\ActivityEntry;
use App\Domains\Forms\Exceptions\StaleFormVersionException;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Models\FormVersion;
use App\Domains\Forms\Services\FormAuthoringService;
use App\Domains\Forms\Validation\FormSchemaError;
use App\Domains\Forms\Validation\InvalidFormSchemaException;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Feature\FeatureTestCase;

/**
 * The schema editor's writes: every schema is checked before it becomes a version, a save against a version that is
 * no longer current writes nothing, an unchanged schema adds no version, and each write is in the audit log.
 */
final class FormAuthoringServiceTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private FormAuthoringService $forms;

    private Assistant $assistant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());
        $this->assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);
        $this->app->make(CurrentAssistantInterface::class)->set($this->assistant);
        $this->forms = $this->app->make(FormAuthoringService::class);
    }

    public function test_creating_writes_version_one_and_records_it(): void
    {
        $form = $this->forms->create('Signup', $this->schema('Name'));

        $this->assertSame(1, $form->version);
        $this->assertSame((string) $this->assistant->getKey(), $form->assistant_id);
        $this->assertSame(1, FormVersion::query()->where('form_id', $form->getKey())->count());
        $this->assertSame(1, ActivityEntry::query()->where('description', 'form.created')->count());
    }

    public function test_a_schema_the_server_cannot_check_is_never_written(): void
    {
        try {
            $this->forms->create('Broken', ['fields' => [['id' => 'a', 'type' => 'select', 'label' => ['en' => 'A']]]]);
            $this->fail('The schema was accepted.');
        } catch (InvalidFormSchemaException $exception) {
            $this->assertSame(FormSchemaError::OptionsMissing, $exception->error);
        }

        $this->assertSame(0, Form::query()->count());

        $form = $this->forms->create('Signup', $this->schema('Name'));

        $this->expectException(InvalidFormSchemaException::class);

        try {
            $this->forms->save($form, 'Signup', ['fields' => []], 1);
        } finally {
            $this->assertSame(1, $form->fresh()?->version);
        }
    }

    public function test_a_changed_schema_raises_the_version_and_adds_its_snapshot(): void
    {
        $form = $this->forms->create('Signup', $this->schema('Name'));

        $this->forms->save($form, 'Signup', $this->schema('Full name'), 1);

        $this->assertSame(2, $form->version);
        $this->assertSame(2, $form->fresh()?->version);
        $this->assertEquals($this->schema('Full name'), FormVersion::query()->where('form_id', $form->getKey())->where('version', 2)->sole()->schema);
        $this->assertSame(1, ActivityEntry::query()->where('description', 'form.updated')->count());
    }

    public function test_renaming_with_the_same_schema_adds_no_version(): void
    {
        $form = $this->forms->create('Signup', $this->schema('Name'));

        // The same schema with its keys in another order, as a `jsonb` column gives them back.
        $reordered = ['fields' => [['label' => ['en' => 'Name'], 'type' => 'text', 'id' => 'f_name', 'required' => false]]];

        $this->forms->save($form->fresh() ?? $form, 'Registration', $reordered, 1);

        $fresh = $form->fresh();
        $this->assertSame('Registration', $fresh?->name);
        $this->assertSame(1, $fresh?->version);
        $this->assertSame(1, FormVersion::query()->where('form_id', $form->getKey())->count());
    }

    public function test_saving_nothing_new_records_nothing(): void
    {
        $form = $this->forms->create('Signup', $this->schema('Name'));

        $this->forms->save($form, 'Signup', $this->schema('Name'), 1);

        $this->assertSame(0, ActivityEntry::query()->where('description', 'form.updated')->count());
    }

    public function test_a_stale_save_writes_neither_the_name_nor_the_schema(): void
    {
        $form  = $this->forms->create('Signup', $this->schema('Name'));
        $stale = Form::query()->findOrFail($form->getKey());

        $this->forms->save($form, 'Signup', $this->schema('Full name'), 1);

        try {
            $this->forms->save($stale, 'Renamed', $this->schema('Other'), 1);
            $this->fail('The stale save was accepted.');
        } catch (StaleFormVersionException $exception) {
            $this->assertSame(1, $exception->expectedVersion);
            $this->assertSame(2, $exception->currentVersion);
        }

        $fresh = $form->fresh();
        $this->assertSame('Signup', $fresh?->name);
        $this->assertSame(2, $fresh?->version);
        $this->assertEquals($this->schema('Full name'), $fresh?->schema);
    }

    public function test_a_form_of_another_assistant_is_not_found(): void
    {
        $other = Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);
        $form  = Form::query()->forceCreate([
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => $other->getKey(),
            'name'         => 'Theirs',
            'schema'       => $this->schema('Name'),
        ]);

        $this->expectException(ModelNotFoundException::class);

        $this->forms->findForAssistant((string) $form->getKey());
    }

    public function test_a_malformed_id_is_not_found(): void
    {
        $this->expectException(ModelNotFoundException::class);

        $this->forms->findForAssistant('not-an-id');
    }

    public function test_deleting_removes_the_form_with_its_snapshots(): void
    {
        $form = $this->forms->create('Signup', $this->schema('Name'));
        $this->forms->save($form, 'Signup', $this->schema('Full name'), 1);

        $this->forms->delete($this->forms->findForAssistant((string) $form->getKey()));

        $this->assertSame(0, Form::query()->count());
        $this->assertSame(0, FormVersion::query()->count());
        $this->assertSame(1, ActivityEntry::query()->where('description', 'form.deleted')->count());
    }

    /**
     * @return array{fields: list<array<string, mixed>>}
     */
    private function schema(string $label): array
    {
        return ['fields' => [['id' => 'f_name', 'type' => 'text', 'label' => ['en' => $label], 'required' => false]]];
    }
}
