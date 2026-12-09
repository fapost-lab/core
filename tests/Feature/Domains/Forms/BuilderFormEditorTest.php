<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Forms;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Models\FormVersion;
use App\Domains\Staff\Enums\Permission;
use App\Domains\Staff\Enums\RoleEnum;
use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Settings\TenantSettings;
use Database\Seeders\TenantAclSeeder;
use Illuminate\Support\Facades\Vite;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\FeatureTestCase;

/**
 * The builder's schema editor of a form: what it is built from, what a save stores (a new version only for a changed
 * schema, never against a stale version, never a schema the server cannot check), and who may open it. Also that the
 * editor takes the kit's stylesheet while the flow builder keeps its own.
 */
final class BuilderFormEditorTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private Assistant $assistant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TenantAclSeeder::class);

        $settings                        = app(TenantSettings::class);
        $settings->content_base_language = 'en';
        $settings->available_languages   = ['en', 'ru'];
        $settings->save();

        $this->assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidFields(): array
    {
        return [
            'repeated id'               => [['id' => 'f_a', 'type' => 'text', 'label' => ['en' => 'B']], 'schema.fields.1.id'],
            'unknown type'              => [['id' => 'f_b', 'type' => 'location', 'label' => ['en' => 'B']], 'schema.fields.1.type'],
            'select without options'    => [['id' => 'f_b', 'type' => 'select', 'label' => ['en' => 'B']], 'schema.fields.1.options'],
            'repeated option value'     => [['id' => 'f_b', 'type' => 'select', 'label' => ['en' => 'B'], 'options' => [['value' => 'o', 'label' => ['en' => 'X']], ['value' => 'o', 'label' => ['en' => 'Y']]]], 'schema.fields.1.options.1.value'],
            'invalid constraint'        => [['id' => 'f_b', 'type' => 'number', 'label' => ['en' => 'B'], 'validation' => ['min' => 'five']], 'schema.fields.1.validation.min'],
            'invalid pattern'           => [['id' => 'f_b', 'type' => 'text', 'label' => ['en' => 'B'], 'validation' => ['pattern' => '/[a-/']], 'schema.fields.1.validation.pattern'],
            'no base language label'    => [['id' => 'f_b', 'type' => 'text', 'label' => ['ru' => 'Б']], 'schema.fields.1.label'],
            'plain string label'        => [['id' => 'f_b', 'type' => 'text', 'label' => 'B'], 'schema.fields.1.label'],
            'option without base label' => [['id' => 'f_b', 'type' => 'select', 'label' => ['en' => 'B'], 'options' => [['value' => 'o', 'label' => ['ru' => 'Х']]]], 'schema.fields.1.options.0.label'],
        ];
    }

    public function test_the_editor_is_built_from_the_field_type_registry_and_the_tenant_languages(): void
    {
        $form = $this->form();

        $this->actingAs($this->admin())
            ->get("/builder/forms/{$form->getKey()}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('FormBuilder/FormEditor', false)
                ->where('form.version', 1)
                ->where('form.name', 'Signup')
                ->has('fieldTypes', 8)
                ->where('fieldTypes.0.type', 'text')
                ->where('fieldTypes.0.constraints.0', ['name' => 'min_length', 'kind' => 'count', 'label' => __('forms.constraints.min_length')])
                ->where('rules.idPattern', '^(?!-?[0-9]+$)[A-Za-z0-9_-]+$')
                ->where('languages', [['code' => 'en', 'isBase' => true], ['code' => 'ru', 'isBase' => false]])
                ->where('urls.save', "/builder/forms/{$form->getKey()}")
                ->where('urls.back', "/assistant/{$this->assistant->getKey()}/forms"));
    }

    public function test_the_editor_takes_the_kit_stylesheet_and_the_flow_builder_keeps_its_own(): void
    {
        // A hot file makes @vite print each entry it is given, without a build.
        $hot = tempnam(sys_get_temp_dir(), 'vite-hot');
        file_put_contents((string) $hot, 'http://vite.test');
        $this->withVite();
        Vite::useHotFile((string) $hot);

        $form = $this->form();
        $html = $this->actingAs($this->admin())->get("/builder/forms/{$form->getKey()}")->assertOk()->getContent();

        $this->assertStringContainsString('resources/css/ui.css', (string) $html);
        $this->assertStringNotContainsString('resources/css/builder.css', (string) $html);

        $view = view('builder', ['page' => ['component' => 'FlowBuilder/FlowEditor', 'props' => [], 'url' => '/', 'version' => '']])->render();

        $this->assertStringContainsString('resources/css/builder.css', $view);
        $this->assertStringNotContainsString('resources/css/ui.css', $view);

        @unlink((string) $hot);
    }

    public function test_a_changed_schema_is_saved_as_a_new_version_with_only_known_keys(): void
    {
        $form   = $this->form();
        $schema = ['fields' => [
            ['id'             => 'f_a', 'type' => 'text', 'label' => ['en' => ' Name ', 'ru' => 'Имя'], 'required' => true, 'editorOnly' => 'x',
                'placeholder' => ['en' => ''], 'validation' => ['max_length' => 40, 'min' => 3, 'pattern' => null]],
            ['id'         => 'f_b', 'type' => 'select', 'label' => ['en' => 'Plan'], 'placeholder' => ['en' => 'Pick'],
                'options' => [['value' => 'o_1', 'label' => ['en' => 'Basic', 'ru' => 'Базовый']], ['value' => 'o_2', 'label' => ['en' => 'Pro']]]],
            ['id' => 'f_c', 'type' => 'checkbox', 'label' => ['en' => 'Agree'], 'placeholder' => ['en' => 'never shown'], 'options' => [['value' => 'x', 'label' => ['en' => 'x']]]],
        ]];

        $this->actingAs($this->admin())
            ->put("/builder/forms/{$form->getKey()}", ['name' => 'Signup v2', 'version' => 1, 'schema' => $schema])
            ->assertSessionHasNoErrors()
            ->assertRedirect("/builder/forms/{$form->getKey()}");

        $fresh = $form->fresh();
        $this->assertSame(2, $fresh?->version);
        $this->assertSame('Signup v2', $fresh?->name);
        $this->assertEquals(['fields' => [
            ['id' => 'f_a', 'type' => 'text', 'label' => ['en' => 'Name', 'ru' => 'Имя'], 'required' => true, 'validation' => ['max_length' => 40]],
            ['id'         => 'f_b', 'type' => 'select', 'label' => ['en' => 'Plan'], 'required' => false, 'placeholder' => ['en' => 'Pick'],
                'options' => [['value' => 'o_1', 'label' => ['en' => 'Basic', 'ru' => 'Базовый']], ['value' => 'o_2', 'label' => ['en' => 'Pro']]]],
            ['id' => 'f_c', 'type' => 'checkbox', 'label' => ['en' => 'Agree'], 'required' => false],
        ]], $fresh?->schema);
        $this->assertSame(2, FormVersion::query()->where('form_id', $form->getKey())->count());
    }

    public function test_a_form_stored_with_plain_strings_is_saved_as_the_editor_normalizes_it_and_again_after_a_rename(): void
    {
        $form = $this->form();
        $form->forceFill(['schema' => ['fields' => [
            ['id' => 'f_a', 'type' => 'select', 'label' => 'Plan', 'options' => ['basic', ['value' => 'pro', 'label' => 'Pro']]],
        ]]])->save();

        // What the editor sends for it: the base language's text for every plain string, the option as {value, label}.
        $normalized = ['fields' => [
            ['id'         => 'f_a', 'type' => 'select', 'label' => ['en' => 'Plan'], 'required' => false,
                'options' => [['value' => 'basic', 'label' => ['en' => 'basic']], ['value' => 'pro', 'label' => ['en' => 'Pro']]]],
        ]];

        $this->actingAs($this->admin())
            ->put("/builder/forms/{$form->getKey()}", ['name' => 'Signup', 'version' => 1, 'schema' => $normalized])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, $form->fresh()?->version);
        $this->assertEquals($normalized, $form->fresh()?->schema);

        $this->actingAs($this->admin())
            ->put("/builder/forms/{$form->getKey()}", ['name' => 'Renamed', 'version' => 2, 'schema' => $normalized])
            ->assertSessionHasNoErrors();

        $this->assertSame('Renamed', $form->fresh()?->name);
        $this->assertSame(2, $form->fresh()?->version);
    }

    public function test_two_saves_in_a_row_each_against_the_version_just_written(): void
    {
        $form = $this->form();

        $this->actingAs($this->admin())
            ->put("/builder/forms/{$form->getKey()}", ['name' => 'Signup', 'version' => 1, 'schema' => $this->schema('B')])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin())
            ->put("/builder/forms/{$form->getKey()}", ['name' => 'Signup', 'version' => 2, 'schema' => $this->schema('C')])
            ->assertSessionHasNoErrors();

        $this->assertSame(3, $form->fresh()?->version);
    }

    public function test_a_stale_save_is_refused_under_version_and_writes_nothing(): void
    {
        $form = $this->form();

        $this->actingAs($this->admin())
            ->put("/builder/forms/{$form->getKey()}", ['name' => 'Renamed', 'version' => 2, 'schema' => $this->schema('B')])
            ->assertSessionHasErrors('version');

        $this->assertSame('Signup', $form->fresh()?->name);
        $this->assertSame(1, $form->fresh()?->version);
    }

    /**
     * @param  array<string, mixed>  $field
     */
    #[DataProvider('invalidFields')]
    public function test_a_schema_the_server_cannot_check_is_refused_under_its_field(array $field, string $errorKey): void
    {
        $form = $this->form();

        $this->actingAs($this->admin())
            ->put("/builder/forms/{$form->getKey()}", ['name' => 'Signup', 'version' => 1, 'schema' => ['fields' => [
                ['id' => 'f_a', 'type' => 'text', 'label' => ['en' => 'A']],
                $field,
            ]]])
            ->assertSessionHasErrors($errorKey);

        $this->assertSame(1, $form->fresh()?->version);
    }

    public function test_a_translation_into_a_language_the_tenant_removed_is_dropped_not_refused(): void
    {
        $form = $this->form();

        $this->actingAs($this->admin())
            ->put("/builder/forms/{$form->getKey()}", ['name' => 'Signup', 'version' => 1, 'schema' => ['fields' => [
                ['id'         => 'f_a', 'type' => 'select', 'label' => ['en' => 'A', 'de' => 'A'], 'placeholder' => ['de' => 'Wählen'],
                    'options' => [['value' => 'o_1', 'label' => ['en' => 'One', 'de' => 'Eins']]]],
            ]]])
            ->assertSessionHasNoErrors();

        $this->assertEquals(['fields' => [
            ['id' => 'f_a', 'type' => 'select', 'label' => ['en' => 'A'], 'required' => false, 'options' => [['value' => 'o_1', 'label' => ['en' => 'One']]]],
        ]], $form->fresh()?->schema);
    }

    public function test_an_empty_field_list_is_refused(): void
    {
        $form = $this->form();

        $this->actingAs($this->admin())
            ->put("/builder/forms/{$form->getKey()}", ['name' => 'Signup', 'version' => 1, 'schema' => ['fields' => []]])
            ->assertSessionHasErrors('schema.fields');
    }

    public function test_a_form_of_another_tenant_is_not_found(): void
    {
        $otherTenant = '00000000-0000-0000-0000-0000000000ff';
        $foreign     = Form::query()->forceCreate([
            'tenant_id'    => $otherTenant,
            'assistant_id' => Assistant::factory()->create(['tenant_id' => $otherTenant])->getKey(),
            'name'         => 'Foreign',
            'schema'       => $this->schema('A'),
        ]);

        $this->actingAs($this->admin())->get("/builder/forms/{$foreign->getKey()}")->assertNotFound();
        $this->actingAs($this->admin())
            ->put("/builder/forms/{$foreign->getKey()}", ['name' => 'X', 'version' => 1, 'schema' => $this->schema('B')])
            ->assertNotFound();

        $this->assertSame('Foreign', $foreign->fresh()?->name);
    }

    public function test_who_may_open_and_save_the_editor(): void
    {
        $form = $this->form();

        $unassigned = User::factory()->create();
        $unassigned->givePermissionTo(Permission::ManageForms->value);

        $withoutPermission = User::factory()->create();
        $withoutPermission->givePermissionTo(Permission::ManageFlowDefinitions->value);
        $withoutPermission->assistants()->attach($this->assistant);

        $allowed = User::factory()->create();
        $allowed->givePermissionTo(Permission::ManageForms->value);
        $allowed->assistants()->attach($this->assistant);

        foreach ([$unassigned, $withoutPermission] as $user) {
            $this->actingAs($user)->get("/builder/forms/{$form->getKey()}")->assertForbidden();
            $this->actingAs($user)
                ->put("/builder/forms/{$form->getKey()}", ['name' => 'X', 'version' => 1, 'schema' => $this->schema('B')])
                ->assertForbidden();
        }

        $this->actingAs($allowed)->get("/builder/forms/{$form->getKey()}")->assertOk();
        $this->actingAs($allowed)->get('/builder/forms/not-an-id')->assertNotFound();
        $this->actingAs($allowed)->get('/builder/forms/00000000-0000-0000-0000-0000000000aa')->assertNotFound();

        $this->assertSame(1, $form->fresh()?->version);
    }

    private function form(): Form
    {
        $form = Form::query()->forceCreate([
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => $this->assistant->getKey(),
            'name'         => 'Signup',
            'schema'       => $this->schema('A'),
        ]);

        FormVersion::query()->create(['tenant_id' => self::TENANT_ID, 'form_id' => $form->getKey(), 'version' => 1, 'schema' => $form->schema]);

        return $form;
    }

    /**
     * @return array{fields: list<array<string, mixed>>}
     */
    private function schema(string $label): array
    {
        return ['fields' => [['id' => 'f_a', 'type' => 'text', 'label' => ['en' => $label], 'required' => false]]];
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::Admin->value);

        return $user;
    }
}
