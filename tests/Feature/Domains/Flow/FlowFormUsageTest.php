<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Flow;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Assistant\Models\Assistant;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Handlers\FormNodeHandler;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Forms\Exceptions\FormInUseException;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Services\FormAuthoringService;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\FeatureTestCase;

/**
 * Deleting a form is refused while a flow sends it or a live session may still wait for it
 * ({@see \App\Domains\Flow\Services\FlowFormUsage} behind {@see FormAuthoringService::delete()}).
 */
final class FlowFormUsageTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private FormAuthoringService $forms;

    private Assistant $assistant;

    private Form $form;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());
        $this->assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);
        $this->app->make(CurrentAssistantInterface::class)->set($this->assistant);
        $this->forms = $this->app->make(FormAuthoringService::class);
        $this->form  = $this->forms->create('Signup', ['fields' => [['id' => 'f_name', 'type' => 'text', 'label' => ['en' => 'Name']]]]);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function draftKinds(): iterable
    {
        yield 'a flow' => [false];
        yield 'a template' => [true];
    }

    public function test_a_form_nothing_references_is_deleted(): void
    {
        FlowDraft::factory()->create(['assistant_id' => $this->assistant->getKey(), 'nodes' => [$this->sendMessageMentioningTheForm()]]);

        $this->forms->delete($this->form);

        $this->assertSame(0, Form::query()->count());
    }

    #[DataProvider('draftKinds')]
    public function test_a_draft_that_sends_the_form_holds_the_delete_back(bool $template): void
    {
        $factory = FlowDraft::factory();
        ($template ? $factory->template() : $factory)->create([
            'assistant_id' => $this->assistant->getKey(),
            'nodes'        => [$this->formNode(mb_strtoupper((string) $this->form->getKey()))],
        ]);

        $exception = $this->refused();

        $this->assertSame(1, $exception->usage->flows);
        $this->assertSame(0, $exception->usage->sessions);
    }

    public function test_an_active_published_version_holds_the_delete_back_after_its_draft_dropped_the_node(): void
    {
        $draft = FlowDraft::factory()->create(['assistant_id' => $this->assistant->getKey(), 'nodes' => []]);
        $this->definition($draft->flow_id, active: true);

        $this->assertSame(1, $this->refused()->usage->flows);
    }

    public function test_a_live_session_on_an_old_version_holds_the_delete_back_and_a_finished_one_does_not(): void
    {
        $definition = $this->definition((string) Str::uuid(), active: false);
        $session    = $this->flowSession($definition, FlowSessionStatus::WaitingInput);

        $exception = $this->refused();

        $this->assertSame(0, $exception->usage->flows);
        $this->assertSame(1, $exception->usage->sessions);

        $session->update(['status' => FlowSessionStatus::Completed]);

        $this->forms->delete($this->form);

        $this->assertSame(0, Form::query()->count());
    }

    public function test_the_console_says_why_the_form_stays(): void
    {
        FlowDraft::factory()->create(['assistant_id' => $this->assistant->getKey(), 'nodes' => [$this->formNode((string) $this->form->getKey())]]);

        $this->assertSame(1, Form::query()->count());

        $this->expectException(FormInUseException::class);
        $this->expectExceptionMessage('used by 1 flow(s) and 0 live session(s)');

        $this->forms->delete($this->form);
    }

    private function refused(): FormInUseException
    {
        try {
            $this->forms->delete($this->form);
        } catch (FormInUseException $exception) {
            $this->assertSame(1, Form::query()->count());
            $this->assertSame((string) $this->form->getKey(), $exception->formId);

            return $exception;
        }

        $this->fail('The form in use was deleted.');
    }

    private function definition(string $flowId, bool $active): FlowDefinition
    {
        return FlowDefinition::query()->create([
            'tenant_id' => self::TENANT_ID,
            'flow_id'   => $flowId,
            'version'   => 1,
            'name'      => 'Signup flow',
            'nodes'     => [$this->formNode((string) $this->form->getKey())],
            'edges'     => [],
            'is_active' => $active,
        ]);
    }

    private function flowSession(FlowDefinition $definition, FlowSessionStatus $status): FlowSession
    {
        return FlowSession::query()->create([
            'tenant_id'          => self::TENANT_ID,
            'assistant_id'       => $this->assistant->getKey(),
            'contact_id'         => Contact::factory()->forTenant(self::TENANT_ID)->create()->getKey(),
            'flow_definition_id' => $definition->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => 'form-1',
            'state'              => [],
            'status'             => $status,
            'version'            => 0,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formNode(string $formId): array
    {
        return ['id' => 'form-1', 'type' => FormNodeHandler::TYPE, 'version' => 1, 'config' => [FormNodeHandler::CONFIG_FORM_ID => $formId]];
    }

    /**
     * A node of another type whose text happens to quote the form id: not a use.
     *
     * @return array<string, mixed>
     */
    private function sendMessageMentioningTheForm(): array
    {
        return ['id' => 'msg-1', 'type' => 'send_message', 'version' => 1, 'config' => ['text' => 'Form ' . $this->form->getKey()]];
    }
}
