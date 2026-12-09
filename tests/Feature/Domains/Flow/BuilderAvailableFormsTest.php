<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Flow;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Flow\Services\LoadBuilderFlowService;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Staff\Enums\Permission;
use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use Database\Seeders\TenantAclSeeder;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\FeatureTestCase;

/**
 * The builder payload carries the draft assistant's forms, with the fields of their current schema, for the `form`
 * node's picker and profile field mapping.
 */
final class BuilderAvailableFormsTest extends FeatureTestCase
{
    private Assistant $assistant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());
        $this->assistant = Assistant::factory()->create();
    }

    public function test_the_payload_carries_only_the_draft_assistants_forms_ordered_by_name(): void
    {
        $forms = $this->app->make(FormRepository::class);
        $other = Assistant::factory()->create(['tenant_id' => $this->assistant->tenant_id]);

        $forms->create((string) $this->assistant->getKey(), 'Zeta', ['fields' => [['id' => 'z', 'type' => 'text', 'label' => 'Z']]]);
        $signup = $forms->create((string) $this->assistant->getKey(), 'Alpha', ['fields' => [
            ['id' => 'f_name', 'type' => 'text', 'label' => ['en' => 'Name', 'uk' => "Ім'я"]],
            ['id' => 'f_age', 'type' => 'number', 'label' => 'Age'],
            'not-an-object',
            ['type' => 'text', 'label' => 'No id'],
            ['id' => 7, 'type' => 'text', 'label' => 'Numeric id'],
        ]]);
        $forms->create((string) $other->getKey(), 'Foreign', ['fields' => []]);

        $available = $this->app->make(LoadBuilderFlowService::class)->execute($this->draft()->flow_id)->availableForms;

        $this->assertSame(['Alpha', 'Zeta'], array_column($available, 'name'));
        $this->assertSame((string) $signup->getKey(), $available[0]['id']);
        $this->assertSame(1, $available[0]['version']);
        $this->assertSame([
            ['id' => 'f_name', 'type' => 'text', 'label' => ['en' => 'Name', 'uk' => "Ім'я"]],
            ['id' => 'f_age', 'type' => 'number', 'label' => 'Age'],
        ], $available[0]['fields']);
    }

    public function test_a_template_draft_is_offered_the_forms_too(): void
    {
        $this->app->make(FormRepository::class)->create((string) $this->assistant->getKey(), 'Signup', ['fields' => []]);

        $template = FlowDraft::factory()->template()->create([
            'tenant_id'    => $this->assistant->tenant_id,
            'assistant_id' => $this->assistant->getKey(),
        ]);

        $this->assertSame(['Signup'], array_column(
            $this->app->make(LoadBuilderFlowService::class)->execute($template->flow_id)->availableForms,
            'name',
        ));
    }

    public function test_a_form_with_a_schema_that_does_not_parse_lists_no_fields_and_the_builder_still_opens(): void
    {
        $forms = $this->app->make(FormRepository::class);
        $good  = $forms->create((string) $this->assistant->getKey(), 'Good', ['fields' => [['id' => 'a', 'type' => 'text', 'label' => 'A']]]);
        $bad   = $forms->create((string) $this->assistant->getKey(), 'Bad', ['fields' => 'broken']);
        Form::query()->whereKey($bad->getKey())->toBase()->update(['schema' => '"just a string"']);

        $draft = $this->draft();
        $user  = $this->staffUser();

        $this->actingAs($user)
            ->get("/builder/flows/{$draft->flow_id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->where('flow.availableForms.0.id', (string) $bad->getKey())
                ->where('flow.availableForms.0.fields', [])
                ->where('flow.availableForms.1.id', (string) $good->getKey())
                ->where('flow.availableForms.1.fields.0.id', 'a')
                ->etc());
    }

    private function draft(): FlowDraft
    {
        return FlowDraft::factory()->create([
            'tenant_id'    => $this->assistant->tenant_id,
            'assistant_id' => $this->assistant->getKey(),
        ]);
    }

    private function staffUser(): User
    {
        $this->seed(TenantAclSeeder::class);

        $user = User::factory()->createOne();
        $user->givePermissionTo(Permission::ManageFlowDefinitions->value, Permission::PublishFlow->value);
        $user->assistants()->attach((string) $this->assistant->getKey());

        return $user;
    }
}
