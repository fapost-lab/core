<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Forms;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Policies\FormPolicy;
use App\Domains\Staff\Enums\Permission;
use App\Domains\Staff\Enums\RoleEnum;
use App\Domains\Staff\Models\User;
use Database\Seeders\TenantAclSeeder;
use Illuminate\Support\Facades\Gate;
use Tests\Feature\FeatureTestCase;

/**
 * {@see FormPolicy}: ManageForms, plus access to the form's assistant for a concrete form.
 */
final class FormPolicyTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    /**
     * @var list<string>
     */
    private const array RECORD_ABILITIES = ['view', 'update', 'delete'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TenantAclSeeder::class);
    }

    public function test_user_without_permission_is_denied_everything(): void
    {
        $form = $this->form();
        $user = User::factory()->create();
        $user->assistants()->attach($form->assistant);

        $this->assertFalse(Gate::forUser($user)->allows('viewAny', Form::class));
        $this->assertFalse(Gate::forUser($user)->allows('create', Form::class));

        foreach (self::RECORD_ABILITIES as $ability) {
            $this->assertFalse(Gate::forUser($user)->allows($ability, $form), $ability);
        }
    }

    public function test_user_with_permission_but_not_assigned_is_denied_record_abilities(): void
    {
        $form = $this->form();
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::ManageForms->value);
        $user->assistants()->attach(Assistant::factory()->create(['tenant_id' => self::TENANT_ID]));

        $this->assertTrue(Gate::forUser($user)->allows('viewAny', Form::class));
        $this->assertTrue(Gate::forUser($user)->allows('create', Form::class));

        foreach (self::RECORD_ABILITIES as $ability) {
            $this->assertFalse(Gate::forUser($user)->allows($ability, $form), $ability);
        }
    }

    public function test_user_with_permission_and_assignment_is_allowed(): void
    {
        $form = $this->form();
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::ManageForms->value);
        $user->assistants()->attach($form->assistant);

        foreach (self::RECORD_ABILITIES as $ability) {
            $this->assertTrue(Gate::forUser($user)->allows($ability, $form), $ability);
        }
    }

    public function test_the_content_manager_role_holds_the_permission(): void
    {
        $form    = $this->form();
        $manager = User::factory()->create();
        $manager->assignRole(RoleEnum::ContentManager->value);
        $manager->assistants()->attach($form->assistant);

        $this->assertTrue(Gate::forUser($manager)->allows('update', $form));
    }

    public function test_admin_is_allowed_without_assignment(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(RoleEnum::Admin->value);

        $this->assertTrue(Gate::forUser($admin)->allows('delete', $this->form()));
    }

    private function form(): Form
    {
        $assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);

        return Form::query()->forceCreate([
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => $assistant->getKey(),
            'name'         => 'Signup',
            'schema'       => ['fields' => [['id' => 'a', 'type' => 'text', 'label' => 'A']]],
        ]);
    }
}
