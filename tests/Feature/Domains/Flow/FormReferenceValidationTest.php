<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Flow;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Assistant\Models\Assistant;
use App\Domains\Flow\Exceptions\FlowValidationException;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Flow\Models\FlowTrigger;
use App\Domains\Flow\Services\PublishFlowService;
use App\Domains\Flow\Services\ValidateFlowService;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Support\Str;
use Tests\Feature\FeatureTestCase;

/**
 * A `form` node must name a form of the flow's assistant: publish is refused, with the error on the node's `form_id`,
 * for a form that no longer exists or belongs to another assistant, and the two read alike. The shape of the id is the
 * node's own check.
 */
final class FormReferenceValidationTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private Assistant $assistant;

    private Assistant $other;

    private FormRepository $forms;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());
        $this->assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID, 'default_language' => 'en']);
        $this->other     = Assistant::factory()->create(['tenant_id' => self::TENANT_ID, 'default_language' => 'en']);
        $this->app->make(CurrentAssistantInterface::class)->set($this->assistant);
        $this->forms = $this->app->make(FormRepository::class);
    }

    public function test_a_form_that_does_not_exist_is_unknown(): void
    {
        $codes = $this->codes($this->formNode((string) Str::uuid()), flowId: $this->draft()->flow_id);

        $this->assertContains('form_unknown@nodes.form.config.form_id', $codes);
    }

    public function test_a_form_of_another_assistant_reads_as_unknown_to_the_flow(): void
    {
        $foreign = $this->forms->create((string) $this->other->getKey(), 'Foreign', ['fields' => []]);

        $codes = $this->codes($this->formNode((string) $foreign->getKey()), flowId: $this->draft()->flow_id);

        $this->assertContains('form_unknown@nodes.form.config.form_id', $codes);
    }

    public function test_a_foreign_forms_file_field_is_not_revealed_through_a_contact_mapping(): void
    {
        $foreign = $this->forms->create((string) $this->other->getKey(), 'Foreign', ['fields' => [
            ['id' => 'f_cv', 'type' => 'file', 'label' => ['en' => 'CV']],
        ]]);
        $node                              = $this->formNode((string) $foreign->getKey());
        $node['config']['contact_mapping'] = ['f_cv' => 'contact.cv'];

        $codes = $this->codes($node, flowId: $this->draft()->flow_id);

        $this->assertContains('form_unknown@nodes.form.config.form_id', $codes);
        $this->assertSame([], array_values(array_filter($codes, static fn (string $code): bool => str_starts_with($code, 'contact_mapping_file_field'))));
    }

    public function test_the_given_assistant_decides_without_a_flow(): void
    {
        $foreign = $this->forms->create((string) $this->other->getKey(), 'Foreign', ['fields' => []]);

        $codes = $this->codes($this->formNode((string) $foreign->getKey()), assistantId: (string) $this->assistant->getKey());

        $this->assertContains('form_unknown@nodes.form.config.form_id', $codes);
    }

    public function test_a_form_of_the_assistant_passes_whatever_the_case_of_its_id(): void
    {
        $own = $this->forms->create((string) $this->assistant->getKey(), 'Own', ['fields' => []]);

        foreach ([(string) $own->getKey(), mb_strtoupper((string) $own->getKey())] as $formId) {
            $codes = $this->codes($this->formNode($formId), flowId: $this->draft()->flow_id);

            $this->assertNotContains('form_unknown@nodes.form.config.form_id', $codes);
        }
    }

    public function test_without_an_assistant_no_form_is_checked(): void
    {
        $foreign = $this->forms->create((string) $this->other->getKey(), 'Foreign', ['fields' => []]);

        $this->assertSame([], $this->formCodes($this->codes($this->formNode((string) $foreign->getKey()))));
        $this->assertSame([], $this->formCodes($this->codes($this->formNode((string) Str::uuid()))));
    }

    public function test_an_empty_form_id_is_left_to_the_node_check(): void
    {
        $codes = $this->codes($this->formNode(''), flowId: $this->draft()->flow_id);

        $this->assertSame([], $this->formCodes($codes));
        $this->assertContains('form_required@nodes.form.config.form_id', $codes);
    }

    public function test_publishing_a_flow_that_sends_a_foreign_form_is_refused_and_its_own_form_is_published(): void
    {
        $foreign = $this->forms->create((string) $this->other->getKey(), 'Foreign', ['fields' => []]);
        $own     = $this->forms->create((string) $this->assistant->getKey(), 'Own', ['fields' => []]);

        $refused = $this->flow((string) $foreign->getKey(), 'foreign');

        try {
            $this->app->make(PublishFlowService::class)->execute($refused->flow_id);
            $this->fail('A flow that sends a form of another assistant was published.');
        } catch (FlowValidationException $exception) {
            $this->assertContains(
                'form_unknown@nodes.form.config.form_id',
                array_map(static fn ($error): string => "{$error->code}@{$error->path}", $exception->errors),
            );
        }

        $published = $this->app->make(PublishFlowService::class)->execute($this->flow((string) $own->getKey(), 'own')->flow_id);

        $this->assertSame(1, $published->version);
    }

    public function test_publishing_a_template_that_sends_a_foreign_form_is_refused(): void
    {
        $foreign  = $this->forms->create((string) $this->other->getKey(), 'Foreign', ['fields' => []]);
        $template = FlowDraft::factory()->template()->create([
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => $this->assistant->getKey(),
            'nodes'        => [
                $this->formNode((string) $foreign->getKey()),
                ['id' => 'done', 'type' => 'template_output', 'version' => 1, 'config' => ['name' => 'done', 'label' => 'Done']],
            ],
            'edges' => [['id' => 'e1', 'from' => 'form', 'to' => 'done', 'handle' => 'submitted']],
        ]);

        try {
            $this->app->make(PublishFlowService::class)->execute($template->flow_id);
            $this->fail('A template that sends a form of another assistant was published.');
        } catch (FlowValidationException $exception) {
            $this->assertContains(
                'form_unknown@nodes.form.config.form_id',
                array_map(static fn ($error): string => "{$error->code}@{$error->path}", $exception->errors),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $node
     *
     * @return list<string>
     */
    private function codes(array $node, ?string $flowId = null, ?string $assistantId = null): array
    {
        $result = $this->app->make(ValidateFlowService::class)->execute(
            nodes: [$node['id'] => $node],
            triggers: [['type' => 'message', 'is_active' => true, 'priority' => 100, 'config' => ['keywords' => ['hi']]]],
            flowId: $flowId,
            assistantId: $assistantId,
        );

        return array_map(static fn ($error): string => "{$error->code}@{$error->path}", $result->errors);
    }

    /**
     * @param  list<string>  $codes
     *
     * @return list<string>
     */
    private function formCodes(array $codes): array
    {
        return array_values(array_filter(
            $codes,
            static fn (string $code): bool => str_starts_with($code, 'form_unknown'),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function formNode(string $formId): array
    {
        return ['id' => 'form', 'type' => 'form', 'version' => 1, 'config' => [
            'form_id'      => $formId,
            'text'         => 'Please fill in the form.',
            'button_label' => 'Open',
            'ttl_seconds'  => 3600,
        ]];
    }

    private function draft(): FlowDraft
    {
        return FlowDraft::factory()->create([
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => $this->assistant->getKey(),
            'nodes'        => [],
            'edges'        => [],
        ]);
    }

    private function flow(string $formId, string $keyword): FlowDraft
    {
        $draft = FlowDraft::factory()->create([
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => $this->assistant->getKey(),
            'nodes'        => [
                $this->formNode($formId),
                ['id' => 'end', 'type' => 'end', 'version' => 1, 'config' => ['status' => 'success']],
            ],
            'edges' => [['id' => 'e1', 'from' => 'form', 'to' => 'end', 'handle' => 'submitted']],
        ]);

        FlowTrigger::query()->create([
            'tenant_id'    => $draft->tenant_id,
            'assistant_id' => $draft->assistant_id,
            'flow_id'      => $draft->flow_id,
            'type'         => 'message',
            'is_active'    => true,
            'priority'     => 100,
            'config'       => ['keywords' => [$keyword]],
        ]);

        return $draft;
    }
}
