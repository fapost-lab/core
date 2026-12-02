<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Flow\Handlers\FormNodeHandler;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Models\FormVersion;
use App\Domains\Staff\Enums\Permission;
use App\Domains\Staff\Enums\RoleEnum;
use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Settings\TenantSettings;
use Database\Seeders\TenantAclSeeder;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\FeatureTestCase;

/**
 * An assistant's forms on the Inertia console: the list, creating one (which opens the builder's editor) and deleting
 * one, and who may do which.
 */
final class FormsConsoleTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private Assistant $assistant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TenantAclSeeder::class);
        $this->assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);
    }

    public function test_the_list_shows_the_assistants_forms_only(): void
    {
        $form = $this->form('Signup', $this->assistant);
        $this->form('Theirs', Assistant::factory()->create(['tenant_id' => self::TENANT_ID]));

        $this->actingAs($this->admin())
            ->get($this->listUrl())
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Console/Forms/Index')
                ->has('table.rows', 1)
                ->where('table.rows.0.name', 'Signup')
                ->where('table.rows.0.fieldsCount', 1)
                ->where('table.rows.0.version', 1)
                ->where('table.rows.0.editUrl', '/builder/forms/' . $form->getKey())
                ->where('can.create', true)
                ->where('can.delete', true));
    }

    public function test_the_menu_offers_forms_only_with_the_permission(): void
    {
        $with = $this->userWith(Permission::ManageForms);
        $with->givePermissionTo(Permission::ManageFlowDefinitions->value);

        $without = $this->userWith(Permission::ManageFlowDefinitions);

        $this->actingAs($with)->get($this->listUrl())->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('navigation', fn ($groups): bool => str_contains(json_encode($groups) ?: '', 'console.forms.index')));

        $this->actingAs($without)->get($this->listUrl())->assertForbidden();
    }

    public function test_creating_a_form_starts_it_with_one_field_and_opens_the_editor(): void
    {
        $response = $this->actingAs($this->admin())
            ->post($this->listUrl(), ['name' => '  Signup  '], ['X-Inertia' => 'true']);

        $form = Form::query()->sole();

        $response->assertStatus(409)->assertHeader('X-Inertia-Location', '/builder/forms/' . $form->getKey());
        $this->assertSame('Signup', $form->name);
        $this->assertSame(1, $form->version);
        $this->assertSame((string) $this->assistant->getKey(), $form->assistant_id);
        $this->assertCount(1, $form->schema['fields']);
        $this->assertMatchesRegularExpression('/^f_[a-z0-9]{8}$/', $form->schema['fields'][0]['id']);
        $this->assertSame('text', $form->schema['fields'][0]['type']);
        $this->assertSame(1, FormVersion::query()->where('form_id', $form->getKey())->count());
    }

    public function test_the_first_field_is_labelled_in_the_content_base_language_not_the_staff_one(): void
    {
        $settings                        = app(TenantSettings::class);
        $settings->content_base_language = 'uk';
        $settings->available_languages   = ['uk', 'en'];
        $settings->save();

        $admin         = $this->admin();
        $admin->locale = 'ru';
        $admin->save();

        $this->actingAs($admin)
            ->withSession(['locale' => 'ru'])
            ->post($this->listUrl(), ['name' => 'Signup'], ['X-Inertia' => 'true']);

        $this->assertSame(['uk' => __('forms.default_field_label', [], 'uk')], Form::query()->sole()->schema['fields'][0]['label']);
        $this->assertNotSame(__('forms.default_field_label', [], 'uk'), __('forms.default_field_label', [], 'ru'));
    }

    public function test_a_form_needs_a_name(): void
    {
        $this->actingAs($this->admin())
            ->post($this->listUrl(), ['name' => ''])
            ->assertSessionHasErrors('name');

        $this->assertSame(0, Form::query()->count());
    }

    public function test_without_the_permission_nothing_is_listed_created_or_deleted(): void
    {
        $form = $this->form('Signup', $this->assistant);
        $user = $this->userWith(Permission::ManageFlowDefinitions);

        $this->actingAs($user)->get($this->listUrl())->assertForbidden();
        $this->actingAs($user)->post($this->listUrl(), ['name' => 'X'])->assertForbidden();
        $this->actingAs($user)->delete($this->listUrl('/' . $form->getKey()))->assertForbidden();

        $this->assertSame(1, Form::query()->count());
    }

    public function test_deleting_removes_the_form_and_its_versions(): void
    {
        $form = $this->form('Signup', $this->assistant);

        $this->actingAs($this->admin())
            ->from($this->listUrl())
            ->delete($this->listUrl('/' . $form->getKey()))
            ->assertRedirect($this->listUrl());

        $this->assertSame(0, Form::query()->count());
        $this->assertSame(0, FormVersion::query()->count());
    }

    public function test_a_form_a_flow_sends_is_kept_and_the_console_says_why(): void
    {
        $form = $this->form('Signup', $this->assistant);
        FlowDraft::factory()->create([
            'assistant_id' => $this->assistant->getKey(),
            'nodes'        => [['id' => 'form-1', 'type' => FormNodeHandler::TYPE, 'config' => [FormNodeHandler::CONFIG_FORM_ID => (string) $form->getKey()]]],
        ]);

        $this->actingAs($this->admin())
            ->from($this->listUrl())
            ->delete($this->listUrl('/' . $form->getKey()))
            ->assertRedirect($this->listUrl())
            ->assertInertiaFlash('error', trans('console.forms.delete_blocked', ['flows' => 1, 'sessions' => 0]));

        $this->assertSame(1, Form::query()->count());
    }

    public function test_a_form_of_another_assistant_or_a_malformed_id_is_not_found(): void
    {
        $theirs = $this->form('Theirs', Assistant::factory()->create(['tenant_id' => self::TENANT_ID]));

        $this->actingAs($this->admin())->delete($this->listUrl('/' . $theirs->getKey()))->assertNotFound();
        $this->actingAs($this->admin())->delete($this->listUrl('/not-an-id'))->assertNotFound();

        $this->assertSame(1, Form::query()->count());
    }

    private function form(string $name, Assistant $assistant): Form
    {
        $form = Form::query()->forceCreate([
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => $assistant->getKey(),
            'name'         => $name,
            'schema'       => ['fields' => [['id' => 'f_a', 'type' => 'text', 'label' => ['en' => 'A']]]],
        ]);

        FormVersion::query()->create(['tenant_id' => self::TENANT_ID, 'form_id' => $form->getKey(), 'version' => 1, 'schema' => $form->schema]);

        return $form;
    }

    private function listUrl(string $suffix = ''): string
    {
        return $this->panelUrl("/assistant/{$this->assistant->getKey()}/forms{$suffix}");
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::Admin->value);

        return $user;
    }

    private function userWith(Permission $permission): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo($permission->value);
        $user->assistants()->attach($this->assistant);

        return $user;
    }
}
