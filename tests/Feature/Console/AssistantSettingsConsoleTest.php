<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Audit\Models\ActivityEntry;
use App\Domains\Flow\Commands\CommandActionTypeRegistry;
use App\Domains\Flow\Contracts\SolutionAvailabilityInterface;
use App\Domains\Flow\Enums\FlowKind;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Staff\Enums\Permission;
use App\Domains\Staff\Enums\RoleEnum;
use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Settings\TenantSettings;
use Database\Seeders\TenantAclSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Concerns\SetsRecordLimits;
use Tests\Feature\FeatureTestCase;
use Tests\Fixtures\Solution\Commands\FeedbackThankCommandType;
use Tests\Support\ComparesJsonColumns;

/**
 * The assistant's settings on the Inertia console: the form and what it offers, saving it in the canonical shape the
 * Filament page stored, its validation (including the domain's command rules), the locked default language, and a
 * flow created from inside the form for the default flow or for a command.
 */
final class AssistantSettingsConsoleTest extends FeatureTestCase
{
    use ComparesJsonColumns;
    use SetsRecordLimits;

    private const string OTHER_TENANT_ID = '00000000-0000-0000-0000-0000000000ff';

    private Assistant $assistant;

    private ?SolutionAvailabilityInterface $availability = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TenantAclSeeder::class);
        TenantSettings::fake(['content_base_language' => 'en', 'available_languages' => ['en', 'ru']]);
        $this->assistant = Assistant::factory()->create(['default_language' => 'en', 'available_countries' => []]);
    }

    public function test_the_form_shows_the_stored_settings_and_the_options(): void
    {
        $active   = $this->flow('Welcome');
        $inactive = $this->flow('Old one', ['is_active' => false]);
        $this->flow('Unused and off', ['is_active' => false]);
        $this->flow('Elsewhere', assistant: Assistant::factory()->create());
        $this->flow('Foreign', ['tenant_id' => self::OTHER_TENANT_ID], Assistant::factory()->create(['tenant_id' => self::OTHER_TENANT_ID]));

        $this->assistant->update([
            'available_countries' => ['UA', 'PL'],
            'default_flow_id'     => $active->flow_id,
            'fallback_message'    => ['en' => 'Sorry', 'de' => 'Entschuldigung'],
            'busy_message'        => null,
            'commands'            => [
                ['command' => '/stop', 'type' => 'terminate_session', 'response' => 'Bye'],
                ['command' => '/old', 'type' => 'start_flow', 'flow_id' => $inactive->flow_id],
                ['command' => '/gone', 'type' => 'start_flow', 'flow_id' => (string) Str::uuid()],
            ],
            'settings' => ['tone' => 'formal', 'retries' => 3],
        ]);

        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Console/Settings/Edit')
                // English, the tenant's languages, then a language a stored text still has.
                ->where('languages', ['en', 'ru', 'de'])
                ->where('settings.defaultLanguage', 'en')
                ->where('settings.availableCountries', ['UA', 'PL'])
                ->where('settings.defaultFlowId', $active->flow_id)
                ->where('settings.defaultFlowMissing', false)
                ->where('settings.fallbackMessage', [
                    ['locale' => 'en', 'text' => 'Sorry'],
                    ['locale' => 'ru', 'text' => ''],
                    ['locale' => 'de', 'text' => 'Entschuldigung'],
                ])
                ->where('settings.busyMessage.0', ['locale' => 'en', 'text' => ''])
                // The command without its slash; a legacy plain text goes to the first language.
                ->where('settings.commands.0.command', 'stop')
                ->where('settings.commands.0.response.0', ['locale' => 'en', 'text' => 'Bye'])
                ->where('settings.commands.1.flowId', $inactive->flow_id)
                ->where('settings.commands.1.flowMissing', false)
                ->where('settings.commands.2.flowId', null)
                ->where('settings.commands.2.flowMissing', true)
                ->where('settings.settings', [['key' => 'tone', 'value' => 'formal'], ['key' => 'retries', 'value' => '3']])
                // Active flows and the switched-off one a command points at, by name; nothing of other assistants.
                ->where('options.flows', [
                    ['value' => $inactive->flow_id, 'label' => 'Old one', 'active' => false],
                    ['value' => $active->flow_id, 'label' => 'Welcome', 'active' => true],
                ])
                ->where('options.commandTypes.1', [
                    'value' => 'start_flow',
                    'label' => 'Start flow',
                    'help'  => 'Ends the current dialog and starts the selected flow.',
                ])
                ->where('languageLocked', true)
                ->where('can.createFlow', true)
                ->where('urls', [
                    'submit'    => "/assistant/{$this->assistant->getKey()}/settings",
                    'storeFlow' => "/assistant/{$this->assistant->getKey()}/settings/flows",
                ])
                ->etc());
    }

    public function test_a_deleted_default_flow_is_shown_as_none_and_flagged(): void
    {
        $this->assistant->update(['default_flow_id' => (string) Str::uuid()]);

        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('settings.defaultFlowId', null)
                ->where('settings.defaultFlowMissing', true)
                ->where('languageLocked', false)
                ->etc());
    }

    public function test_the_settings_are_saved_in_their_canonical_shape(): void
    {
        $flow = $this->flow('Support');
        $from = $this->url('?tab=commands');

        $this->actingAs($this->admin())
            ->from($from)
            ->put($this->url(), $this->payload([
                'default_language'    => 'ru',
                'available_countries' => ['UA', 'DE'],
                'default_flow_id'     => null,
                'fallback_message'    => ['en' => 'Sorry', 'ru' => '  '],
                'busy_message'        => ['en' => null, 'ru' => null],
                'commands'            => [
                    ['command' => ' stop ', 'type' => 'terminate_session', 'response' => ['en' => 'Bye', 'ru' => ''], 'flow_id' => $flow->flow_id],
                    ['command' => '/go', 'type' => 'start_flow', 'flow_id' => $flow->flow_id, 'text' => ['en' => 'ignored']],
                    ['command' => 'help', 'type' => 'send_message', 'text' => ['ru' => 'Помощь'], 'response' => ['en' => 'ignored']],
                    ['command' => 'quiet', 'type' => 'terminate_session', 'response' => ['en' => '']],
                ],
                'settings' => [['key' => 'tone', 'value' => 'formal'], ['key' => 'empty', 'value' => null]],
            ]))
            ->assertRedirect($from)
            ->assertInertiaFlash('success', 'Settings saved');

        $assistant = $this->assistant->fresh();

        $this->assertNotNull($assistant);
        // The assistant has a flow, so its language stays.
        $this->assertSame('en', $assistant->default_language);
        $this->assertSame(['UA', 'DE'], $assistant->available_countries);
        $this->assertNull($assistant->default_flow_id);
        $this->assertSame(['en' => 'Sorry'], $assistant->fallback_message);
        $this->assertNull($assistant->busy_message);
        $this->assertSame($this->canonical([
            ['command' => '/stop', 'type' => 'terminate_session', 'response' => ['en' => 'Bye']],
            ['command' => '/go', 'type' => 'start_flow', 'flow_id' => $flow->flow_id],
            ['command' => '/help', 'type' => 'send_message', 'text' => ['ru' => 'Помощь']],
            ['command' => '/quiet', 'type' => 'terminate_session'],
        ]), $this->canonical($assistant->commands));
        $this->assertEqualsCanonicalizing(['tone' => 'formal', 'empty' => ''], $assistant->settings);
    }

    public function test_untouched_advanced_settings_keep_their_stored_type(): void
    {
        $stored = ['retries' => 3, 'enabled' => true, 'limits' => ['x' => 1], 'none' => null, 'tone' => 'formal'];
        $this->assistant->update(['settings' => $stored]);

        // Rows sent back as the form showed them: non-strings as JSON, null as empty (which reaches the server as null).
        $shown = [
            ['key' => 'retries', 'value' => '3'],
            ['key' => 'enabled', 'value' => 'true'],
            ['key' => 'limits', 'value' => '{"x":1}'],
            ['key' => 'none', 'value' => ''],
            ['key' => 'tone', 'value' => 'formal'],
        ];

        $this->actingAs($this->admin())
            ->put($this->url(), $this->payload(['settings' => $shown]))
            ->assertSessionHasNoErrors();

        $this->assertSame($stored, $this->assistant->fresh()?->settings);

        $shown[0]['value'] = '5';
        $this->put($this->url(), $this->payload(['settings' => $shown]))->assertSessionHasNoErrors();

        $this->assertSame(['retries' => '5', 'enabled' => true, 'limits' => ['x' => 1], 'none' => null, 'tone' => 'formal'], $this->assistant->fresh()?->settings);
    }

    public function test_an_empty_advanced_settings_row_is_dropped(): void
    {
        $this->actingAs($this->admin())
            ->put($this->url(), $this->payload(['settings' => [['key' => 'tone', 'value' => 'formal'], ['key' => '', 'value' => ''], ['key' => null, 'value' => null]]]))
            ->assertSessionHasNoErrors();

        $this->assertSame(['tone' => 'formal'], $this->assistant->fresh()?->settings);

        // A value without a key is still an error.
        $this->put($this->url(), $this->payload(['settings' => [['key' => '', 'value' => 'orphan']]]))->assertSessionHasErrors('settings.0.key');
    }

    public function test_a_command_of_unknown_type_asks_for_one(): void
    {
        $this->assistant->update(['commands' => [['command' => '/legacy', 'type' => 'launch_rocket']]]);

        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertInertia(fn (AssertableInertia $page) => $page->where('settings.commands.0.type', '')->etc());

        $this->put($this->url(), $this->payload(['commands' => [['command' => 'legacy', 'type' => '']]]))->assertSessionHasErrors('commands.0.type');
    }

    public function test_a_solution_command_is_shown_read_only_and_survives_a_save_unchanged(): void
    {
        $stored = [['command' => '/thanks', 'type' => 'feedback.thank', 'config' => ['note' => 'x']]];
        $this->assistant->update(['commands' => $stored]);

        // No Solution registers the type in this test, so it is shown as not installed.
        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('settings.commands.0.command', 'thanks')
                ->where('settings.commands.0.extension.type', 'feedback.thank')
                ->where('settings.commands.0.extension.installed', false)
                ->where('settings.commands.0.config', ['note' => 'x'])
                ->etc());

        $this->put($this->url(), $this->payload(['commands' => [['command' => 'thanks', 'type' => 'feedback.thank', 'config' => ['note' => 'x']]]]))
            ->assertSessionHasNoErrors();

        $this->assertEquals($stored, $this->assistant->fresh()?->commands);
    }

    public function test_the_stored_config_of_a_solution_command_survives_the_form_round_trip_untouched(): void
    {
        $stored = [['command' => '/thanks', 'type' => 'feedback.thank', 'config' => ['note' => '', 'pad' => ' x ']]];
        $this->assistant->update(['commands' => $stored]);
        $row = ['command' => 'thanks', 'type' => 'feedback.thank', 'config' => ['note' => '', 'pad' => ' x ']];

        // Nobody registers the type: the entry is kept as stored.
        $this->actingAs($this->admin())->put($this->url(), $this->payload(['commands' => [$row]]))->assertSessionHasNoErrors();
        $this->assertEquals($stored, $this->assistant->fresh()?->commands);
    }

    public function test_the_stored_config_of_a_registered_solution_command_survives_the_form_round_trip_untouched(): void
    {
        $this->app->make(CommandActionTypeRegistry::class)->register(FeedbackThankCommandType::class, 'feedback');
        $this->availability(true);
        $config = ['text' => 'Hi', 'note' => '', 'pad' => ' x '];
        $stored = [['command' => '/thanks', 'type' => 'feedback.thank', 'config' => $config]];
        $this->assistant->update(['commands' => $stored]);

        $this->actingAs($this->admin())
            ->put($this->url(), $this->payload(['commands' => [['command' => 'thanks', 'type' => 'feedback.thank', 'config' => $config]]]))
            ->assertSessionHasNoErrors();

        $this->assertEquals($stored, $this->assistant->fresh()?->commands);
    }

    public function test_a_registered_solution_type_is_offered_with_its_config_form_and_its_command_is_editable(): void
    {
        $this->app->make(CommandActionTypeRegistry::class)->register(FeedbackThankCommandType::class, 'feedback');
        $this->availability(true);
        $longText = str_repeat('a', FeedbackThankCommandType::LONG_TEXT + 1);
        $this->assistant->update(['commands' => [['command' => '/thanks', 'type' => 'feedback.thank', 'config' => ['text' => $longText]]]]);

        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('options.commandTypes.3', [
                    'value'     => 'feedback.thank',
                    'label'     => 'Thank the contact',
                    'help'      => '',
                    'schema'    => ['text' => ['type' => 'string', 'label' => 'Reply']],
                    'available' => true,
                ])
                ->where('settings.commands.0.type', 'feedback.thank')
                ->where('settings.commands.0.config', ['text' => $longText])
                ->where('settings.commands.0.extension', null)
                // A warning of the type's own validation is shown; it does not refuse the save.
                ->where('settings.commands.0.warnings', [['field' => 'text', 'message' => 'A long reply may be cut by the channel.']])
                ->etc());

        $this->availability(false);
        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->where('options.commandTypes.3.available', false)->etc());
    }

    public function test_an_edited_config_of_a_registered_solution_command_is_saved_as_sent(): void
    {
        $this->app->make(CommandActionTypeRegistry::class)->register(FeedbackThankCommandType::class, 'feedback');
        $this->availability(true);
        $this->assistant->update(['commands' => [['command' => '/thanks', 'type' => 'feedback.thank', 'config' => ['text' => 'Hi', 'note' => 'kept']]]]);

        $this->actingAs($this->admin())
            ->put($this->url(), $this->payload(['commands' => [
                ['command' => 'thanks', 'type' => 'feedback.thank', 'config' => ['text' => '  Thank you  ', 'note' => 'kept']],
                ['command' => 'new', 'type' => 'feedback.thank', 'config' => ['text' => 'Welcome']],
            ]]))
            ->assertSessionHasNoErrors();

        $this->assertEquals([
            ['command' => '/thanks', 'type' => 'feedback.thank', 'config' => ['text' => 'Thank you', 'note' => 'kept']],
            ['command' => '/new', 'type' => 'feedback.thank', 'config' => ['text' => 'Welcome']],
        ], $this->assistant->fresh()?->commands);
    }

    public function test_the_fields_of_an_edited_config_that_came_back_unchanged_keep_their_stored_values(): void
    {
        $this->app->make(CommandActionTypeRegistry::class)->register(FeedbackThankCommandType::class, 'feedback');
        $this->availability(true);
        $this->assistant->update(['commands' => [['command' => '/thanks', 'type' => 'feedback.thank', 'config' => ['text' => 'Hi', 'meta' => ['suffix' => ' ', 'pad' => ' x ']]]]]);

        // Only the text is edited; the field the form shows as stored comes back as the middleware leaves it.
        $this->actingAs($this->admin())
            ->put($this->url(), $this->payload(['commands' => [['command' => 'thanks', 'type' => 'feedback.thank', 'config' => ['text' => 'Thank you', 'meta' => ['suffix' => ' ', 'pad' => ' x ']]]]]))
            ->assertSessionHasNoErrors();

        $this->assertEquals(
            [['command' => '/thanks', 'type' => 'feedback.thank', 'config' => ['text' => 'Thank you', 'meta' => ['suffix' => ' ', 'pad' => ' x ']]]],
            $this->assistant->fresh()?->commands,
        );
    }

    public function test_a_config_its_type_refuses_is_reported_under_its_field_at_the_forms_row(): void
    {
        $this->app->make(CommandActionTypeRegistry::class)->register(FeedbackThankCommandType::class, 'feedback');
        $this->availability(true);
        // A stored entry of an unknown, undotted type passes the field rules and is dropped when normalized: the
        // refused config still belongs to the form's second row.
        $this->assistant->update(['commands' => [['command' => '/legacy', 'type' => 'legacy'], ['command' => '/thanks', 'type' => 'feedback.thank', 'config' => ['text' => 'Hi']]]]);

        $this->actingAs($this->admin())
            ->put($this->url(), $this->payload(['commands' => [
                ['command' => 'legacy', 'type' => 'legacy'],
                ['command' => 'thanks', 'type' => 'feedback.thank', 'config' => ['text' => '']],
            ]]))
            ->assertSessionHasErrors(['commands.1.config.text' => 'The reply text is required.'])
            ->assertSessionDoesntHaveErrors('commands');
    }

    public function test_an_untouched_registered_solution_command_its_type_now_refuses_is_kept(): void
    {
        $this->app->make(CommandActionTypeRegistry::class)->register(FeedbackThankCommandType::class, 'feedback');
        $this->availability(true);
        // Saved before the type asked for a text: an entry nobody touched never blocks saving the rest.
        $stored = [['command' => '/thanks', 'type' => 'feedback.thank', 'config' => ['note' => ' x ']]];
        $this->assistant->update(['commands' => $stored]);

        $this->actingAs($this->admin())
            ->put($this->url(), $this->payload(['commands' => [['command' => 'thanks', 'type' => 'feedback.thank', 'config' => ['note' => ' x ']]]]))
            ->assertSessionHasNoErrors();

        $this->assertEquals($stored, $this->assistant->fresh()?->commands);
    }

    public function test_the_save_says_which_commands_wait_for_an_inactive_solution_and_is_plain_otherwise(): void
    {
        $this->app->make(CommandActionTypeRegistry::class)->register(FeedbackThankCommandType::class, 'feedback');
        $this->assistant->update(['commands' => [['command' => '/thanks', 'type' => 'feedback.thank', 'config' => ['text' => 'Hi']]]]);
        $payload = $this->payload(['commands' => [['command' => 'thanks', 'type' => 'feedback.thank', 'config' => ['text' => 'Hi']]]]);

        $this->availability(false);
        $this->actingAs($this->admin())->put($this->url(), $payload)
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('success', trans('console.settings.saved_solution_inactive', ['commands' => '/thanks']));

        $this->availability(true);
        $this->actingAs($this->admin())->put($this->url(), $payload)
            ->assertInertiaFlash('success', trans('console.settings.saved'));
    }

    public function test_the_default_language_is_kept_once_the_assistant_has_flows(): void
    {
        $this->flow('Existing');

        $this->actingAs($this->admin())
            ->put($this->url(), $this->payload(['default_language' => 'ru']))
            ->assertSessionHasNoErrors();

        $this->assertSame('en', $this->assistant->fresh()?->default_language);

        // Locked, it is not even validated: a disabled field may send nothing.
        $this->put($this->url(), $this->payload(['default_language' => null]))->assertSessionHasNoErrors();
    }

    public function test_the_fields_are_validated(): void
    {
        $foreign      = $this->flow('Elsewhere', assistant: Assistant::factory()->create());
        $otherTenant  = $this->flow('Foreign', ['tenant_id' => self::OTHER_TENANT_ID], Assistant::factory()->create(['tenant_id' => self::OTHER_TENANT_ID]));
        $startCommand = static fn (?string $flowId): array => [['command' => 'go', 'type' => 'start_flow', 'flow_id' => $flowId]];

        $this->actingAs($this->admin());

        $this->put($this->url(), $this->payload(['default_language' => null]))->assertSessionHasErrors('default_language');
        $this->put($this->url(), $this->payload(['default_language' => 'xx']))->assertSessionHasErrors('default_language');
        $this->put($this->url(), $this->payload(['available_countries' => ['ZZ']]))->assertSessionHasErrors('available_countries.0');
        $this->put($this->url(), $this->payload(['default_flow_id' => (string) Str::uuid()]))->assertSessionHasErrors('default_flow_id');
        $this->put($this->url(), $this->payload(['default_flow_id' => $foreign->flow_id]))->assertSessionHasErrors('default_flow_id');
        $this->put($this->url(), $this->payload(['default_flow_id' => $otherTenant->flow_id]))->assertSessionHasErrors('default_flow_id');
        $this->put($this->url(), $this->payload(['fallback_message' => ['xx' => 'Hello']]))->assertSessionHasErrors('fallback_message.xx');
        $this->put($this->url(), $this->payload(['commands' => [['command' => str_repeat('a', 65), 'type' => 'terminate_session']]]))->assertSessionHasErrors('commands.0.command');
        $this->put($this->url(), $this->payload(['commands' => [['command' => '', 'type' => 'terminate_session']]]))->assertSessionHasErrors('commands.0.command');
        $this->put($this->url(), $this->payload(['commands' => [['command' => 'x', 'type' => 'launch']]]))->assertSessionHasErrors('commands.0.type');
        $this->put($this->url(), $this->payload(['commands' => $startCommand(null)]))->assertSessionHasErrors('commands.0.flow_id');
        $this->put($this->url(), $this->payload(['commands' => $startCommand($foreign->flow_id)]))->assertSessionHasErrors('commands.0.flow_id');
        $this->put($this->url(), $this->payload(['settings' => [['key' => 'a', 'value' => '1'], ['key' => 'a', 'value' => '2']]]))->assertSessionHasErrors('settings.1.key');

        $this->assertSame([], $this->assistant->fresh()?->commands ?? []);
    }

    public function test_a_template_is_not_offered_and_not_accepted_as_a_flow_to_start(): void
    {
        $flow     = $this->flow('Welcome');
        $template = $this->flow('Shared part', ['kind' => FlowKind::Template]);

        $this->actingAs($this->admin());

        $this->get($this->url())
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('options.flows', [['value' => $flow->flow_id, 'label' => 'Welcome', 'active' => true]])
                ->etc());

        $this->put($this->url(), $this->payload(['default_flow_id' => $template->flow_id]))->assertSessionHasErrors('default_flow_id');
        $this->put($this->url(), $this->payload(['commands' => [['command' => 'go', 'type' => 'start_flow', 'flow_id' => $template->flow_id]]]))
            ->assertSessionHasErrors('commands.0.flow_id');

        $this->assertNull($this->assistant->fresh()?->default_flow_id);
        $this->assertSame([], $this->assistant->fresh()?->commands ?? []);
    }

    public function test_the_commands_must_pass_the_domain_rules(): void
    {
        $this->actingAs($this->admin());

        $this->put($this->url(), $this->payload(['commands' => [
            ['command' => 'stop', 'type' => 'terminate_session'],
            ['command' => '/stop', 'type' => 'send_message', 'text' => ['en' => 'x']],
        ]]))->assertSessionHasErrors(['commands' => "Commands are invalid: Duplicate command '/stop' (also in commands[0])."]);

        $this->put($this->url(), $this->payload(['commands' => [['command' => 'two words', 'type' => 'terminate_session']]]))
            ->assertSessionHasErrors('commands');

        // A built-in may change its reply, not its action.
        $this->put($this->url(), $this->payload(['commands' => [['command' => 'reset', 'type' => 'send_message', 'text' => ['en' => 'x']]]]))
            ->assertSessionHasErrors('commands');

        $this->assertSame([], $this->assistant->fresh()?->commands ?? []);
    }

    public function test_saving_the_settings_is_one_audit_entry_that_names_texts_and_never_stores_them(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $payload = $this->payload([
            'default_language'    => 'ru',
            'available_countries' => ['UA'],
            'fallback_message'    => ['en' => 'Audit-SECRET-TEXT-1'],
            'commands'            => [['command' => 'help', 'type' => 'send_message', 'text' => ['en' => 'Audit-SECRET-TEXT-2']]],
            'settings'            => [['key' => 'tone', 'value' => 'Audit-SECRET-VALUE-3']],
        ]);

        $this->put($this->url(), $payload)->assertRedirect();
        // Saved again as it is: nothing changed, nothing recorded.
        $this->put($this->url(), $payload)->assertRedirect();

        $entry = ActivityEntry::query()->sole();

        $this->assertSame('assistant.settings_updated', $entry->description);
        $this->assertSame('assistants', $entry->log_name);
        $this->assertSame((string) $this->assistant->getKey(), $entry->subject_id);
        $this->assertSame((string) $this->assistant->getKey(), $entry->assistant_id);
        $this->assertSame((string) $admin->getKey(), $entry->causer_id);
        $this->assertSameJson(
            [
                'attributes' => ['default_language' => 'ru', 'available_countries' => ['UA']],
                'old'        => ['default_language' => 'en', 'available_countries' => []],
                'changed'    => ['fallback_message', 'commands', 'settings'],
            ],
            $entry->attribute_changes?->toArray(),
        );

        $raw = (string) json_encode(ActivityEntry::query()->get()->map->getAttributes());
        foreach (['Audit-SECRET-TEXT-1', 'Audit-SECRET-TEXT-2', 'Audit-SECRET-VALUE-3', 'tone'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
    }

    public function test_a_save_with_a_new_flow_is_one_settings_entry_and_a_refused_one_leaves_none(): void
    {
        $this->actingAs($this->admin())
            ->post($this->url('/flows'), $this->payload(['fallback_message' => ['en' => 'Sorry'], 'new_flow_name' => 'Welcome', 'new_flow_target' => 'default']), ['X-Inertia' => 'true']);

        $this->assertSame(['assistant.settings_updated'], ActivityEntry::query()->pluck('description')->all());
    }

    public function test_a_new_flow_becomes_the_default_flow_and_the_form_is_saved_with_it(): void
    {
        $response = $this->actingAs($this->admin())
            ->post($this->url('/flows'), $this->payload([
                'default_language' => 'ru',
                'fallback_message' => ['en' => 'Sorry'],
                'new_flow_name'    => 'Welcome',
                'new_flow_target'  => 'default',
            ]), ['X-Inertia' => 'true']);

        $flow = FlowDraft::query()->where('name', 'Welcome')->sole();

        $response->assertStatus(409)->assertHeader('X-Inertia-Location', "/builder/flows/{$flow->flow_id}");

        $assistant = $this->assistant->fresh();

        $this->assertSame((string) $this->assistant->getKey(), $flow->assistant_id);
        $this->assertTrue($flow->is_public);
        $this->assertSame($flow->flow_id, $assistant?->default_flow_id);
        $this->assertSame(['en' => 'Sorry'], $assistant?->fallback_message);
        // The language was checked before the flow existed, as when saving.
        $this->assertSame('ru', $assistant?->default_language);
    }

    public function test_a_new_flow_is_the_flow_of_the_command_it_was_made_for(): void
    {
        $this->actingAs($this->admin())
            ->post($this->url('/flows'), $this->payload([
                'commands' => [
                    ['command' => 'stop', 'type' => 'terminate_session'],
                    ['command' => 'go', 'type' => 'start_flow', 'flow_id' => null],
                ],
                'new_flow_name'   => 'Onboarding',
                'new_flow_target' => 'command',
                'command_index'   => 1,
            ]), ['X-Inertia' => 'true'])
            ->assertStatus(409);

        $flow = FlowDraft::query()->where('name', 'Onboarding')->sole();

        $this->assertSame($this->canonical([
            ['command' => '/stop', 'type' => 'terminate_session'],
            ['command' => '/go', 'type' => 'start_flow', 'flow_id' => $flow->flow_id],
        ]), $this->canonical($this->assistant->fresh()?->commands));
        $this->assertNull($this->assistant->fresh()?->default_flow_id);
    }

    public function test_a_new_flow_needs_a_name_and_a_command_that_starts_a_flow(): void
    {
        $this->actingAs($this->admin());

        $this->post($this->url('/flows'), $this->payload(['new_flow_name' => '', 'new_flow_target' => 'default']))->assertSessionHasErrors('new_flow_name');
        $this->post($this->url('/flows'), $this->payload(['new_flow_name' => 'X', 'new_flow_target' => 'other']))->assertSessionHasErrors('new_flow_target');
        $this->post($this->url('/flows'), $this->payload(['new_flow_name' => 'X', 'new_flow_target' => 'command']))->assertSessionHasErrors('command_index');
        $this->post($this->url('/flows'), $this->payload([
            'commands'        => [['command' => 'stop', 'type' => 'terminate_session']],
            'new_flow_name'   => 'X',
            'new_flow_target' => 'command',
            'command_index'   => 0,
        ]))->assertSessionHasErrors('command_index');
        // Another command that starts a flow still needs its own.
        $this->post($this->url('/flows'), $this->payload([
            'commands'        => [['command' => 'a', 'type' => 'start_flow'], ['command' => 'b', 'type' => 'start_flow']],
            'new_flow_name'   => 'X',
            'new_flow_target' => 'command',
            'command_index'   => 1,
        ]))->assertSessionHasErrors('commands.0.flow_id')->assertSessionDoesntHaveErrors('commands.1.flow_id');

        $this->assertSame(0, FlowDraft::query()->count());
    }

    public function test_at_the_flow_limit_nothing_is_written_and_the_refusal_is_a_toast(): void
    {
        $this->limitRecords('flows', 0);
        $from = $this->url();

        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.createFlow', false)->where('limit.reached', true)->etc());

        $this->from($from)
            ->post($this->url('/flows'), $this->payload([
                'fallback_message' => ['en' => 'Changed'],
                'new_flow_name'    => 'Late',
                'new_flow_target'  => 'default',
            ]))
            ->assertRedirect($from)
            ->assertInertiaFlash('error', 'Flow limit reached. Flows limit reached: 0 of 0.');

        $this->assertSame(0, FlowDraft::query()->count());
        $this->assertNull($this->assistant->fresh()?->fallback_message);
    }

    public function test_the_screen_needs_the_settings_permission(): void
    {
        $this->actingAs($this->userWith([Permission::ManageFlowDefinitions]));

        $this->get($this->url())->assertForbidden();
        $this->put($this->url(), $this->payload())->assertForbidden();
        $this->post($this->url('/flows'), $this->payload(['new_flow_name' => 'X', 'new_flow_target' => 'default']))->assertForbidden();
    }

    public function test_creating_a_flow_also_needs_the_flow_permission(): void
    {
        $this->actingAs($this->userWith([Permission::ManageAssistantSettings]));

        $this->get($this->url())->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('can.createFlow', false)->etc());
        $this->put($this->url(), $this->payload())->assertSessionHasNoErrors()->assertRedirect();
        $this->post($this->url('/flows'), $this->payload(['new_flow_name' => 'X', 'new_flow_target' => 'default']))->assertForbidden();

        $this->assertSame(0, FlowDraft::query()->count());
    }

    public function test_an_assistant_the_user_is_not_assigned_to_is_not_found(): void
    {
        $other = Assistant::factory()->create();

        $this->actingAs($this->userWith([Permission::ManageAssistantSettings]))
            ->get($this->panelUrl("/assistant/{$other->getKey()}/settings"))
            ->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $overrides
     *
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'default_language'    => 'en',
            'available_countries' => [],
            'default_flow_id'     => null,
            'fallback_message'    => [],
            'busy_message'        => [],
            'commands'            => [],
            'settings'            => [],
            ...$overrides,
        ];
    }

    private function availability(bool $available): void
    {
        if (null === $this->availability) {
            $this->availability = new class () implements SolutionAvailabilityInterface {
                public bool $available = true;

                public function isDegraded(string $solutionId): bool
                {

                    return false;

                }


                public function isAvailable(?string $solutionId): bool
                {
                    return $this->available;
                }

                public function isReady(string $solutionId): bool
                {
                    return true;
                }
            };
            $this->app->instance(SolutionAvailabilityInterface::class, $this->availability);
        }

        $this->availability->available = $available;
    }

    /**
     * Sorts keys at every level: `jsonb` stores an object's keys in its own order, the list order stays.
     */
    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(fn (mixed $item): mixed => $this->canonical($item), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function url(string $suffix = ''): string
    {
        return $this->panelUrl("/assistant/{$this->assistant->getKey()}/settings{$suffix}");
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function flow(string $name, array $attributes = [], ?Assistant $assistant = null): FlowDraft
    {
        return FlowDraft::factory()->create([
            'assistant_id' => ($assistant ?? $this->assistant)->getKey(),
            'name'         => $name,
            'is_active'    => true,
            ...$attributes,
        ]);
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::Admin->value);

        return $user;
    }

    /**
     * @param  list<Permission>  $permissions
     */
    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();
        // Opening an assistant's console needs ManageAssistants; the screen asks for its own permissions on top.
        $user->givePermissionTo([Permission::ManageAssistants->value, ...array_map(static fn (Permission $permission): string => $permission->value, $permissions)]);
        $user->assistants()->attach($this->assistant);

        return $user;
    }
}
