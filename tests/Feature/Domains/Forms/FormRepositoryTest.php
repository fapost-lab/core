<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Forms;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Models\FormVersion;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Support\Str;
use LogicException;
use Tests\Feature\FeatureTestCase;

/**
 * A form's current schema and the immutable snapshots of its versions, scoped to the tenant and to the owning assistant.
 */
final class FormRepositoryTest extends FeatureTestCase
{
    private const string TENANT_ID       = '00000000-0000-0000-0000-000000000001';
    private const string OTHER_TENANT_ID = '00000000-0000-0000-0000-000000000002';

    private FormRepository $forms;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());
        $this->forms = $this->app->make(FormRepository::class);
    }

    public function test_a_new_form_starts_at_version_one_with_its_snapshot(): void
    {
        $assistantId = (string) $this->assistant()->getKey();

        $form = $this->forms->create($assistantId, 'Signup', ['fields' => [['name' => 'email']]]);

        $fresh = $form->fresh();
        $this->assertSame(self::TENANT_ID, $fresh->tenant_id);
        $this->assertSame(1, $fresh->version);
        $this->assertEquals(['fields' => [['name' => 'email']]], $fresh->schema);

        $snapshot = $this->forms->findVersion((string) $form->getKey(), $assistantId, 1);
        $this->assertNotNull($snapshot);
        $this->assertEquals(['fields' => [['name' => 'email']]], $snapshot->schema);
    }

    public function test_changing_the_schema_raises_the_version_and_keeps_the_old_snapshot(): void
    {
        $assistantId = (string) $this->assistant()->getKey();
        $form        = $this->forms->create($assistantId, 'Signup', ['fields' => [['name' => 'email']]]);

        $returned = $this->forms->updateSchema($form, ['fields' => [['name' => 'email'], ['name' => 'phone']]]);

        $this->assertSame($form, $returned);
        $this->assertSame(2, $form->version);
        $this->assertSame(2, $form->fresh()->version);
        $this->assertEquals(['fields' => [['name' => 'email'], ['name' => 'phone']]], $form->fresh()->schema);

        $this->assertEquals(['fields' => [['name' => 'email']]], $this->forms->findVersion((string) $form->getKey(), $assistantId, 1)?->schema);
        $this->assertEquals(
            ['fields' => [['name' => 'email'], ['name' => 'phone']]],
            $this->forms->findVersion((string) $form->getKey(), $assistantId, 2)?->schema,
        );
        $this->assertNull($this->forms->findVersion((string) $form->getKey(), $assistantId, 3));
    }

    public function test_moving_to_a_group_keeps_the_version_the_snapshots_and_the_update_time(): void
    {
        $assistantId = (string) $this->assistant()->getKey();
        $groupId     = (string) Str::ulid();
        $form        = $this->forms->create($assistantId, 'Signup', ['fields' => [['name' => 'email']]]);
        $form->forceFill(['updated_at' => '2026-01-02 03:04:05'])->saveQuietly();
        $updatedAt = $form->fresh()->updated_at?->toIso8601String();

        $returned = $this->forms->moveToGroup($form, $groupId);

        $this->assertSame($form, $returned);
        $this->assertSame($groupId, $form->content_group_id);
        $this->assertFalse($form->isDirty());

        $fresh = $form->fresh();
        $this->assertSame($groupId, $fresh->content_group_id);
        $this->assertSame(1, $fresh->version);
        $this->assertSame($updatedAt, $fresh->updated_at?->toIso8601String());
        $this->assertSame(1, FormVersion::query()->where('form_id', $form->getKey())->count());

        $this->forms->moveToGroup($form, null);
        $this->assertNull($form->fresh()->content_group_id);
    }

    public function test_a_group_is_set_on_creation_and_survives_saving_the_schema(): void
    {
        $assistantId = (string) $this->assistant()->getKey();
        $groupId     = (string) Str::ulid();
        $form        = $this->forms->create($assistantId, 'Signup', ['fields' => [['name' => 'email']]], $groupId);

        $this->assertSame($groupId, $form->fresh()->content_group_id);

        $this->forms->save($form, 'Signup 2', ['fields' => [['name' => 'email'], ['name' => 'phone']]], 1);

        $fresh = $form->fresh();
        $this->assertSame(2, $fresh->version);
        $this->assertSame($groupId, $fresh->content_group_id);
    }

    public function test_a_stale_model_still_gets_the_next_version(): void
    {
        $assistantId = (string) $this->assistant()->getKey();
        $form        = $this->forms->create($assistantId, 'Signup', ['v' => 1]);
        $stale       = Form::query()->findOrFail($form->getKey());

        $this->forms->updateSchema($form, ['v' => 2]);
        $this->forms->updateSchema($stale, ['v' => 3]);

        $this->assertSame(3, $stale->version);
        $this->assertSame(3, FormVersion::query()->where('form_id', $form->getKey())->max('version'));
        $this->assertEquals(['v' => 2], $this->forms->findVersion((string) $form->getKey(), $assistantId, 2)?->schema);
    }

    public function test_a_form_is_found_only_through_its_own_assistant(): void
    {
        $owner = $this->assistant();
        $other = $this->assistant();
        $form  = $this->forms->create((string) $owner->getKey(), 'Signup', []);

        $this->assertTrue($form->is($this->forms->findForAssistant((string) $form->getKey(), (string) $owner->getKey())));
        $this->assertNull($this->forms->findForAssistant((string) $form->getKey(), (string) $other->getKey()));
        $this->assertNull($this->forms->findForAssistant('not-a-ulid', (string) $owner->getKey()));
        $this->assertNotNull($this->forms->findVersion((string) $form->getKey(), (string) $owner->getKey(), 1));
        $this->assertNull($this->forms->findVersion((string) $form->getKey(), (string) $other->getKey(), 1));
    }

    public function test_schema_and_version_change_only_through_the_repository(): void
    {
        $form = $this->forms->create((string) $this->assistant()->getKey(), 'Signup', ['v' => 1]);

        $form->fill(['name' => 'Renamed', 'schema' => ['v' => 9], 'version' => 9])->save();

        $fresh = $form->fresh();
        $this->assertSame('Renamed', $fresh->name);
        $this->assertSame(1, $fresh->version);
        $this->assertEquals(['v' => 1], $fresh->schema);
    }

    public function test_a_snapshot_cannot_be_updated(): void
    {
        $form     = $this->forms->create((string) $this->assistant()->getKey(), 'Signup', ['v' => 1]);
        $snapshot = FormVersion::query()->where('form_id', $form->getKey())->firstOrFail();

        try {
            $snapshot->forceFill(['schema' => ['v' => 9]])->save();
            $this->fail('A snapshot was updated.');
        } catch (LogicException) {
        }

        $this->assertEquals(['v' => 1], $snapshot->fresh()?->schema);
    }

    public function test_another_tenants_forms_are_not_read(): void
    {
        $assistant = $this->assistant();
        $foreign   = Form::query()->forceCreate([
            'tenant_id'    => self::OTHER_TENANT_ID,
            'assistant_id' => $assistant->getKey(),
            'name'         => 'Foreign',
            'schema'       => [],
        ]);
        FormVersion::query()->create([
            'tenant_id' => self::OTHER_TENANT_ID,
            'form_id'   => $foreign->getKey(),
            'version'   => 1,
            'schema'    => [],
        ]);

        $this->assertNull($this->forms->findForAssistant((string) $foreign->getKey(), (string) $assistant->getKey()));
        $this->assertCount(0, $this->forms->listForAssistant((string) $assistant->getKey()));
        $this->assertNull($this->forms->findVersion((string) $foreign->getKey(), (string) $assistant->getKey(), 1));
    }

    public function test_the_ids_of_an_assistants_forms_are_picked_out_lowercased_within_the_tenant(): void
    {
        $first  = $this->assistant();
        $second = $this->assistant();
        $mine   = $this->forms->create((string) $first->getKey(), 'Mine', ['fields' => []]);
        $theirs = $this->forms->create((string) $second->getKey(), 'Theirs', ['fields' => []]);
        $other  = Form::query()->forceCreate([
            'tenant_id'    => self::OTHER_TENANT_ID,
            'assistant_id' => $first->getKey(),
            'name'         => 'Foreign tenant',
            'schema'       => [],
        ]);

        $this->assertSame([(string) $mine->getKey()], $this->forms->idsForAssistant([
            mb_strtoupper((string) $mine->getKey()),
            (string) $theirs->getKey(),
            (string) $other->getKey(),
            (string) Str::uuid(),
            'not-a-uuid',
        ], (string) $first->getKey()));
        $this->assertSame([], $this->forms->idsForAssistant([], (string) $first->getKey()));
        $this->assertSame([], $this->forms->idsForAssistant(['not-a-uuid'], (string) $first->getKey()));
    }

    public function test_an_assistants_forms_are_listed_by_name(): void
    {
        $assistant = $this->assistant();
        $zeta      = $this->forms->create((string) $assistant->getKey(), 'Zeta', []);
        $alpha     = $this->forms->create((string) $assistant->getKey(), 'Alpha', []);
        $this->forms->create((string) $this->assistant()->getKey(), 'Elsewhere', []);

        $this->assertSame(
            [$alpha->getKey(), $zeta->getKey()],
            $this->forms->listForAssistant((string) $assistant->getKey())->modelKeys(),
        );
    }

    public function test_deleting_the_assistant_deletes_its_forms_and_their_snapshots(): void
    {
        $assistant = $this->assistant();
        $form      = $this->forms->create((string) $assistant->getKey(), 'Signup', []);
        $this->forms->updateSchema($form, ['v' => 2]);

        $assistant->delete();

        $this->assertNull(Form::query()->find($form->getKey()));
        $this->assertSame(0, FormVersion::query()->where('form_id', $form->getKey())->count());
    }

    public function test_a_forms_versions_are_listed_newest_first_and_not_across_tenants(): void
    {
        $assistant = $this->assistant();
        $form      = $this->forms->create((string) $assistant->getKey(), 'Signup', ['fields' => [['name' => 'a']]]);
        $this->forms->updateSchema($form, ['fields' => [['name' => 'b']]]);

        $this->assertSame([2, 1], $this->forms->versionsOf($form)->pluck('version')->all());

        $foreign = Form::query()->forceCreate([
            'tenant_id'    => self::OTHER_TENANT_ID,
            'assistant_id' => $assistant->getKey(),
            'name'         => 'Foreign',
            'schema'       => [],
        ]);
        FormVersion::query()->create(['tenant_id' => self::OTHER_TENANT_ID, 'form_id' => $foreign->getKey(), 'version' => 1, 'schema' => []]);

        $this->assertCount(0, $this->forms->versionsOf($foreign));
    }

    private function assistant(): Assistant
    {
        return Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);
    }
}
