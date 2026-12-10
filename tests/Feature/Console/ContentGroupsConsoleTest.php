<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Audit\Models\ActivityEntry;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Forms\Models\Form;
use App\Domains\Grouping\Models\ContentGroup;
use App\Domains\Staff\Enums\Permission;
use App\Domains\Staff\Enums\RoleEnum;
use App\Domains\Staff\Models\User;
use Database\Seeders\TenantAclSeeder;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\FeatureTestCase;
use Tests\Support\ComparesJsonColumns;

/**
 * Content groups on the Inertia console: the list scoped to the assistant, create, change, inline create from a flow's
 * form, and delete with the guard for a group that still holds flows or templates.
 */
final class ContentGroupsConsoleTest extends FeatureTestCase
{
    use ComparesJsonColumns;

    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private const string OTHER_TENANT_ID = '00000000-0000-0000-0000-0000000000ff';

    private Assistant $assistant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TenantAclSeeder::class);
        $this->assistant = Assistant::factory()->create();
    }

    public function test_the_list_shows_the_groups_of_the_assistant_with_flow_and_template_counts(): void
    {
        $alpha = $this->group('Alpha');
        $this->group('Beta');
        $this->group('Elsewhere', assistant: Assistant::factory()->create());
        $this->group('Foreign', tenantId: self::OTHER_TENANT_ID, assistant: Assistant::factory()->create(['tenant_id' => self::OTHER_TENANT_ID]));

        FlowDraft::factory()->count(2)->create(['assistant_id' => $this->assistant->getKey(), 'content_group_id' => $alpha->getKey()]);
        FlowDraft::factory()->template()->create(['assistant_id' => $this->assistant->getKey(), 'content_group_id' => $alpha->getKey()]);

        $this->actingAs($this->admin())
            ->get($this->listUrl())
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Console/ContentGroups/Index')
                ->where('table.meta.total', 2)
                ->where('table.state', ['search' => '', 'sort' => 'name', 'perPage' => 25])
                ->where('table.rows.0.id', (string) $alpha->getKey())
                ->where('table.rows.0.name', 'Alpha')
                ->where('table.rows.0.flowsCount', 2)
                ->where('table.rows.0.templatesCount', 1)
                ->where('table.rows.0.editUrl', "/assistant/{$this->assistant->getKey()}/content-groups/{$alpha->getKey()}/edit")
                ->where('table.rows.0.deleteUrl', "/assistant/{$this->assistant->getKey()}/content-groups/{$alpha->getKey()}")
                ->where('table.rows.1.name', 'Beta')
                ->where('table.rows.1.flowsCount', 0)
                ->where('table.rows.1.templatesCount', 0)
                ->where('can', ['create' => true, 'update' => true, 'delete' => true])
                ->where('urls.destroyMany', "/assistant/{$this->assistant->getKey()}/content-groups")
                ->etc());
    }

    public function test_the_list_counts_forms_and_links_each_count_to_its_filtered_list(): void
    {
        $group = $this->group('Alpha');
        $empty = $this->group('Beta');
        FlowDraft::factory()->create(['assistant_id' => $this->assistant->getKey(), 'content_group_id' => $group->getKey()]);
        FlowDraft::factory()->template()->create(['assistant_id' => $this->assistant->getKey(), 'content_group_id' => $group->getKey()]);
        $this->form('Signup', $group);
        $this->form('Survey', $group);

        $base = "/assistant/{$this->assistant->getKey()}";
        $id   = rawurlencode('filter[group]') . '=' . $group->getKey();

        $this->actingAs($this->admin())
            ->get($this->listUrl())
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('table.rows.0.formsCount', 2)
                ->where('table.rows.0.flowsUrl', "{$base}/flows?{$id}")
                ->where('table.rows.0.templatesUrl', "{$base}/flow-templates?{$id}")
                ->where('table.rows.0.formsUrl', "{$base}/forms?{$id}")
                ->where('table.rows.1.name', 'Beta')
                ->where('table.rows.1.formsCount', 0)
                ->where('table.rows.1.flowsUrl', null)
                ->where('table.rows.1.templatesUrl', null)
                ->where('table.rows.1.formsUrl', null)
                ->etc());

        $this->assertModelExists($empty);
    }

    public function test_a_count_is_not_a_link_to_a_list_the_user_may_not_open(): void
    {
        $group = $this->group('Alpha');
        FlowDraft::factory()->create(['assistant_id' => $this->assistant->getKey(), 'content_group_id' => $group->getKey()]);
        $this->form('Signup', $group);

        $this->actingAs($this->userWith(Permission::ManageContentGroups))
            ->get($this->listUrl())
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('table.rows.0.flowsCount', 1)
                ->where('table.rows.0.flowsUrl', null)
                ->where('table.rows.0.formsCount', 1)
                ->where('table.rows.0.formsUrl', null)
                ->etc());
    }

    public function test_the_generated_forms_link_opens_only_that_groups_forms(): void
    {
        $group = $this->group('Alpha');
        $this->form('In alpha', $group);
        $this->form('Loose');
        $admin = $this->admin();

        $url = $this->actingAs($admin)->get($this->listUrl())->viewData('page')['props']['table']['rows'][0]['formsUrl'];

        $this->get($this->panelUrl($url))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Console/Forms/Index')
                ->where('table.meta.total', 1)
                ->where('table.rows.0.name', 'In alpha')
                ->etc());
    }

    public function test_the_edit_page_tells_what_the_group_holds(): void
    {
        $group = $this->group('Alpha');
        FlowDraft::factory()->count(2)->create(['assistant_id' => $this->assistant->getKey(), 'content_group_id' => $group->getKey()]);
        $this->form('Signup', $group);

        $base = "/assistant/{$this->assistant->getKey()}";
        $id   = rawurlencode('filter[group]') . '=' . $group->getKey();

        $this->actingAs($this->admin())
            ->get($this->listUrl("/{$group->getKey()}/edit"))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('contents', [
                    'flows'        => 2,
                    'templates'    => 0,
                    'forms'        => 1,
                    'flowsUrl'     => "{$base}/flows?{$id}",
                    'templatesUrl' => null,
                    'formsUrl'     => "{$base}/forms?{$id}",
                ])
                ->etc());
    }

    public function test_a_group_holding_only_a_form_is_not_deleted(): void
    {
        $group = $this->group('Forms only');
        $this->form('Signup', $group);

        $this->actingAs($this->admin())
            ->delete($this->listUrl("/{$group->getKey()}"))
            ->assertInertiaFlash('error', trans('console.content_groups.delete_blocked'));

        $this->assertModelExists($group);
    }

    public function test_the_list_searches_by_name(): void
    {
        $this->group('Sales');
        $this->group('Support');

        $this->actingAs($this->admin())
            ->get($this->listUrl('?search=sal'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('table.meta.total', 1)->where('table.rows.0.name', 'Sales')->etc());
    }

    public function test_a_group_is_created_for_the_assistant_and_the_user_is_sent_back_to_the_list(): void
    {
        $this->actingAs($this->admin())
            ->post($this->listUrl(), ['name' => 'Onboarding'])
            ->assertRedirect($this->listUrl())
            ->assertInertiaFlash('success');

        $this->assertDatabaseHas('content_groups', [
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => $this->assistant->getKey(),
            'name'         => 'Onboarding',
        ]);
    }

    public function test_the_create_screen_opens(): void
    {
        $this->actingAs($this->admin())
            ->get($this->listUrl('/create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Console/ContentGroups/Create')
                ->where('urls.submit', "/assistant/{$this->assistant->getKey()}/content-groups")
                ->etc());
    }

    public function test_creating_validates_the_name(): void
    {
        $this->actingAs($this->admin());

        $this->post($this->listUrl(), ['name' => ''])->assertSessionHasErrors('name');
        $this->post($this->listUrl(), ['name' => str_repeat('a', 256)])->assertSessionHasErrors('name');

        $this->assertSame(0, ContentGroup::query()->count());
    }

    public function test_a_group_is_created_from_a_flows_form_and_its_id_comes_back_as_flash_data(): void
    {
        $from = $this->panelUrl("/assistant/{$this->assistant->getKey()}/flows/create");

        $response = $this->actingAs($this->admin())
            ->from($from)
            ->post($this->listUrl('/inline'), ['name' => 'Inline'])
            ->assertRedirect($from)
            ->assertInertiaFlash('success');

        $group = ContentGroup::query()->where('name', 'Inline')->sole();

        $this->assertSame((string) $this->assistant->getKey(), $group->assistant_id);
        $response->assertInertiaFlash('groupId', (string) $group->getKey());
    }

    public function test_a_group_is_changed(): void
    {
        $group = $this->group('Old');

        $this->actingAs($this->admin());

        $this->get($this->listUrl("/{$group->getKey()}/edit"))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Console/ContentGroups/Edit')
                ->where('group', ['id' => (string) $group->getKey(), 'name' => 'Old'])
                ->where('urls.submit', "/assistant/{$this->assistant->getKey()}/content-groups/{$group->getKey()}")
                ->etc());

        $this->put($this->listUrl("/{$group->getKey()}"), ['name' => 'New'])
            ->assertRedirect($this->listUrl())
            ->assertInertiaFlash('success');

        $this->assertDatabaseHas('content_groups', ['id' => $group->getKey(), 'name' => 'New']);
    }

    public function test_every_group_write_is_in_the_audit_log(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->post($this->listUrl(), ['name' => 'Alpha'])->assertRedirect();
        $group = ContentGroup::query()->sole();
        $this->put($this->listUrl("/{$group->getKey()}"), ['name' => 'Beta'])->assertRedirect();
        $this->put($this->listUrl("/{$group->getKey()}"), ['name' => 'Beta'])->assertRedirect();
        $this->delete($this->listUrl("/{$group->getKey()}"))->assertRedirect();

        $entries = ActivityEntry::query()->orderBy('id')->get();

        $this->assertSame(['flow_group.created', 'flow_group.updated', 'flow_group.deleted'], $entries->pluck('description')->all());
        $this->assertTrue($entries->every(fn (ActivityEntry $entry): bool => 'flows' === $entry->log_name
            && (string) $group->getKey() === $entry->subject_id
            && (string) $this->assistant->getKey() === $entry->assistant_id
            && (string) $admin->getKey() === $entry->causer_id));
        $this->assertSameJson(['attributes' => ['name' => 'Alpha']], $entries[0]->attribute_changes?->toArray());
        $this->assertSameJson(['attributes' => ['name' => 'Beta'], 'old' => ['name' => 'Alpha']], $entries[1]->attribute_changes?->toArray());
        $this->assertSame('Beta', $entries[2]->subject_label);
    }

    public function test_an_empty_group_is_deleted(): void
    {
        $group = $this->group('Doomed');
        $keep  = $this->group('Kept');

        $this->actingAs($this->admin())
            ->delete($this->listUrl("/{$group->getKey()}"))
            ->assertRedirect($this->listUrl())
            ->assertInertiaFlash('success');

        $this->assertModelMissing($group);
        $this->assertModelExists($keep);
    }

    public function test_a_group_holding_only_a_template_is_not_deleted(): void
    {
        $group    = $this->group('Templates only');
        $template = FlowDraft::factory()->template()->create(['assistant_id' => $this->assistant->getKey(), 'content_group_id' => $group->getKey()]);

        $this->actingAs($this->admin())
            ->delete($this->listUrl("/{$group->getKey()}"))
            ->assertInertiaFlash('error');

        $this->assertModelExists($group);
        $this->assertModelExists($template);
    }

    public function test_a_group_with_flows_is_not_deleted_and_the_user_is_told_why(): void
    {
        $group = $this->group('Busy');
        $flow  = FlowDraft::factory()->create(['assistant_id' => $this->assistant->getKey(), 'content_group_id' => $group->getKey()]);
        $url   = $this->listUrl('?sort=-name');

        $this->actingAs($this->admin())
            ->from($url)
            ->delete($this->listUrl("/{$group->getKey()}"))
            ->assertRedirect($url)
            ->assertInertiaFlash('error');

        $this->assertModelExists($group);
        $this->assertModelExists($flow);
    }

    public function test_many_groups_are_deleted_one_by_one_and_the_ones_with_flows_are_skipped(): void
    {
        $empty   = $this->group('Empty');
        $busy    = $this->group('Busy');
        $foreign = $this->group('Elsewhere', assistant: Assistant::factory()->create());
        FlowDraft::factory()->create(['assistant_id' => $this->assistant->getKey(), 'content_group_id' => $busy->getKey()]);

        $this->actingAs($this->admin())
            ->delete($this->listUrl(), ['ids' => [$empty->getKey(), $busy->getKey(), $foreign->getKey()]])
            ->assertRedirect($this->listUrl())
            ->assertInertiaFlash('success', 'Groups deleted: 1. Skipped because they still hold flows, templates or forms: 1.');

        $this->assertModelMissing($empty);
        $this->assertModelExists($busy);
        $this->assertModelExists($foreign);
    }

    public function test_deleting_only_groups_with_flows_is_an_error(): void
    {
        $busy = $this->group('Busy');
        FlowDraft::factory()->create(['assistant_id' => $this->assistant->getKey(), 'content_group_id' => $busy->getKey()]);

        $this->actingAs($this->admin())
            ->delete($this->listUrl(), ['ids' => [$busy->getKey()]])
            ->assertInertiaFlash('error');

        $this->assertModelExists($busy);
    }

    public function test_deleting_many_validates_the_ids(): void
    {
        $this->actingAs($this->admin());

        $this->delete($this->listUrl(), [])->assertSessionHasErrors('ids');
        $this->delete($this->listUrl(), ['ids' => ['not-an-id']])->assertSessionHasErrors('ids.0');
        $this->delete($this->listUrl(), ['ids' => array_fill(0, 101, '00000000-0000-0000-0000-000000000002')])->assertSessionHasErrors('ids');
    }

    public function test_a_group_of_another_assistant_or_tenant_is_not_found(): void
    {
        $other   = $this->group('Other assistant', assistant: Assistant::factory()->create());
        $foreign = $this->group('Foreign', tenantId: self::OTHER_TENANT_ID, assistant: Assistant::factory()->create(['tenant_id' => self::OTHER_TENANT_ID]));

        $this->actingAs($this->admin());

        foreach ([$other, $foreign] as $group) {
            $this->get($this->listUrl("/{$group->getKey()}/edit"))->assertNotFound();
            $this->put($this->listUrl("/{$group->getKey()}"), ['name' => 'Hijacked'])->assertNotFound();
            $this->delete($this->listUrl("/{$group->getKey()}"))->assertNotFound();
        }

        $this->get($this->listUrl('/not-an-id/edit'))->assertNotFound();
        $this->assertDatabaseMissing('content_groups', ['name' => 'Hijacked']);
    }

    public function test_a_user_without_the_group_permission_is_refused_everywhere(): void
    {
        $group = $this->group('Hidden');

        $this->actingAs($this->userWith(Permission::ManageFlowDefinitions));

        $this->get($this->listUrl())->assertForbidden();
        $this->get($this->listUrl('/create'))->assertForbidden();
        $this->post($this->listUrl(), ['name' => 'New'])->assertForbidden();
        $this->post($this->listUrl('/inline'), ['name' => 'New'])->assertForbidden();
        $this->get($this->listUrl("/{$group->getKey()}/edit"))->assertForbidden();
        $this->put($this->listUrl("/{$group->getKey()}"), ['name' => 'Changed'])->assertForbidden();
        $this->delete($this->listUrl("/{$group->getKey()}"))->assertForbidden();
        $this->delete($this->listUrl(), ['ids' => [$group->getKey()]])->assertForbidden();

        $this->assertDatabaseHas('content_groups', ['id' => $group->getKey(), 'name' => 'Hidden']);
    }

    public function test_a_manager_of_groups_may_write(): void
    {
        $this->actingAs($this->userWith(Permission::ManageContentGroups))
            ->get($this->listUrl())
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can', ['create' => true, 'update' => true, 'delete' => true])
                ->etc());
    }

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $this->get($this->listUrl())->assertRedirect(route('console.auth.login'));
    }

    private function listUrl(string $suffix = ''): string
    {
        return $this->panelUrl("/assistant/{$this->assistant->getKey()}/content-groups{$suffix}");
    }

    private function group(string $name, string $tenantId = self::TENANT_ID, ?Assistant $assistant = null): ContentGroup
    {
        return ContentGroup::query()->create([
            'tenant_id'    => $tenantId,
            'assistant_id' => ($assistant ?? $this->assistant)->getKey(),
            'name'         => $name,
        ]);
    }

    private function form(string $name, ?ContentGroup $group = null): Form
    {
        return Form::query()->forceCreate([
            'tenant_id'        => self::TENANT_ID,
            'assistant_id'     => $this->assistant->getKey(),
            'name'             => $name,
            'content_group_id' => $group?->getKey(),
            'schema'           => ['fields' => []],
        ]);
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
        // Opening an assistant's console needs ManageAssistants; the flow permission is what the screen asks on top.
        $user->givePermissionTo([Permission::ManageAssistants->value, $permission->value]);
        $user->assistants()->attach($this->assistant);

        return $user;
    }
}
