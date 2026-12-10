<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Flow;

use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Contracts\VariableSchemaRegistryInterface;
use App\Domains\Flow\Handlers\AbstractFormNodeHandler;
use App\Domains\Flow\Handlers\FormNodeHandler;
use App\Domains\Flow\Handlers\FormV2NodeHandler;
use App\Domains\Flow\History\NoOpHistoryWriter;
use App\Domains\Flow\Registry\NodeHandlerRegistry;
use App\Domains\Flow\State\Variables\VariableType;
use App\Domains\Flow\State\Writers\ContactWriter;
use Fapost\Foundation\DTO\NodeExecutionContext;
use Fapost\Foundation\DTO\NodeExecutionResult;
use Fapost\Foundation\Flow\Contracts\ContactWriterInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Tests\Feature\FeatureTestCase;

/**
 * Covers `form@2`: the answers named in `contact_mapping` are written to the contact when the submission is taken, and
 * `form@1` still is not. The sending half is the same code as `form@1` and is covered by {@see FormNodeHandlerTest}.
 */
final class FormV2NodeHandlerTest extends FeatureTestCase
{
    private const string NODE_ID = 'form-1';

    private Contact $contact;

    /** @var list<array{string, array<string, mixed>}> */
    private array $logged = [];

    /** @var array<string, VariableType> */
    private array $declared = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->contact = Contact::factory()->forTenant((string) Str::uuid())->create(['attributes' => []]);
    }

    public function test_it_is_registered_next_to_version_one_under_the_same_type(): void
    {
        $registry = $this->app->make(NodeHandlerRegistry::class);

        $this->assertTrue($registry->has(AbstractFormNodeHandler::TYPE, 1));
        $this->assertTrue($registry->has(AbstractFormNodeHandler::TYPE, 2));
        $this->assertInstanceOf(FormV2NodeHandler::class, $registry->resolve(AbstractFormNodeHandler::TYPE, 2));
    }

    public function test_the_mapped_answers_are_written_to_the_contact_and_the_node_leaves_by_submitted(): void
    {
        $result = $this->submit(
            ['f_email' => 'contact.email', 'f_city' => 'contact.address.city', 'f_age' => 'contact.age', 'f_news' => 'contact.news'],
            ['f_email' => 'ann@example.test', 'f_city' => 'Riga', 'f_age' => 31, 'f_news' => false, 'f_other' => 'not mapped'],
        );

        $this->assertSame(FormNodeHandler::SUBMITTED, $result->sourceHandle);
        $this->assertSame(4, $result->metadata['contact_fields']);
        $this->assertNull($result->stateChanges[FormNodeHandler::markerKey(self::NODE_ID)]);
        $this->assertAttributes(['email' => 'ann@example.test', 'address' => ['city' => 'Riga'], 'age' => 31, 'news' => false]);
        $this->assertNotContains('ann@example.test', $result->metadata);
    }

    public function test_form_version_one_stores_the_mapping_but_never_applies_it(): void
    {
        $result = $this->submit(['f_email' => 'contact.email'], ['f_email' => 'ann@example.test'], version: 1);

        $this->assertSame(FormNodeHandler::SUBMITTED, $result->sourceHandle);
        $this->assertArrayNotHasKey('contact_fields', $result->metadata);
        $this->assertAttributes([]);
    }

    public function test_an_unwritable_target_is_logged_without_the_answer_and_the_other_fields_are_still_written(): void
    {
        $this->contact->update(['attributes' => ['plain' => 'leaf']]);

        $result = $this->submit(
            ['f_id' => 'contact.id', 'f_meta' => 'contact.meta.username', 'f_group' => 'contact.plain.sub', 'f_deep' => 'contact.a.b.c', 'f_email' => 'contact.email'],
            ['f_id' => 'secret-id', 'f_meta' => 'secret-meta', 'f_group' => 'secret-group', 'f_deep' => 'secret-deep', 'f_email' => 'ann@example.test'],
        );

        $this->assertSame(FormNodeHandler::SUBMITTED, $result->sourceHandle);
        $this->assertSame(1, $result->metadata['contact_fields']);
        $this->assertAttributes(['plain' => 'leaf', 'email' => 'ann@example.test']);
        $this->assertSame(['f_id', 'f_meta', 'f_group', 'f_deep'], array_map(static fn (array $entry): string => $entry[1]['field'], $this->logged));
        $this->assertSame('flow.form.contact_mapping_skipped', $this->logged[0][0]);
        $this->assertArrayNotHasKey('value', $this->logged[0][1]);
        $this->assertStringNotContainsString('secret', json_encode($this->logged, JSON_THROW_ON_ERROR));
    }

    public function test_the_columns_a_contact_must_not_set_for_itself_are_flagged_and_not_written(): void
    {
        $handler = $this->handler(2);
        $config  = [
            'form_id'      => (string) Str::uuid(),
            'text'         => 'Fill in',
            'button_label' => 'Open',
            'ttl_seconds'  => 3600,
        ];

        $issues = $handler->validate(['config' => $config + ['contact_mapping' => ['f_a' => 'contact.is_authenticated', 'f_l' => 'contact.language', 'f_e' => 'contact.email']]]);

        $this->assertSame(['contact_mapping_target_reserved', 'contact_mapping_target_reserved'], array_map(static fn ($issue): string => $issue->code, $issues));
        $this->assertSame(['field' => 'f_a', 'target' => 'contact.is_authenticated'], $issues[0]->params);

        // Version 1 never writes the mapping, so it has nothing to refuse and keeps validating what it validated.
        $this->assertSame([], $this->handler(1)->validate(['config' => $config + ['contact_mapping' => ['f_a' => 'contact.is_authenticated']]]));

        $this->submit(['f_a' => 'contact.is_authenticated', 'f_l' => 'contact.language'], ['f_a' => true, 'f_l' => 'xx']);

        $fresh = $this->contact->refresh();
        $this->assertFalse($fresh->is_authenticated);
        $this->assertNotSame('xx', $fresh->language);
        $this->assertCount(2, $this->logged);
    }

    public function test_an_empty_answer_leaves_the_profile_alone(): void
    {
        $this->contact->update(['attributes' => ['email' => 'old@example.test', 'city' => 'Riga', 'tags' => ['a']]]);

        $result = $this->submit(
            ['f_email' => 'contact.email', 'f_city' => 'contact.city', 'f_tags' => 'contact.tags', 'f_missing' => 'contact.missing', 'f_file' => 'contact.photo'],
            ['f_email' => '   ', 'f_city' => null, 'f_tags' => [], 'f_file' => ['id' => 'media-1', 'name' => 'a.png']],
        );

        $this->assertSame(0, $result->metadata['contact_fields']);
        $this->assertAttributes(['email' => 'old@example.test', 'city' => 'Riga', 'tags' => ['a']]);
    }

    public function test_a_list_is_appended_element_by_element_to_an_array_variable_and_stored_whole_to_any_other(): void
    {
        $this->declared['contact::interests'] = VariableType::Array;

        $result = $this->submit(
            ['f_interests' => 'contact.interests', 'f_colors' => 'contact.colors'],
            ['f_interests' => ['music', 'chess'], 'f_colors' => ['red', 'blue']],
        );

        $this->assertSame(2, $result->metadata['contact_fields']);
        $this->assertAttributes(['interests' => ['music', 'chess'], 'colors' => ['red', 'blue']]);
    }

    /**
     * A retried `submitted` step runs on the same state, as its state changes never committed: a replace-write repeats
     * harmlessly, and an append to an array variable repeats its elements, as an `input` node's does — accepted.
     */
    public function test_a_retried_submission_rewrites_a_scalar_and_repeats_an_array_append(): void
    {
        $this->declared['contact::interests'] = VariableType::Array;
        $mapping                              = ['f_email' => 'contact.email', 'f_interests' => 'contact.interests'];
        $answers                              = ['f_email' => 'ann@example.test', 'f_interests' => ['music', 'chess']];

        $first = $this->submit($mapping, $answers);
        $this->contact->refresh();
        $second = $this->submit($mapping, $answers);

        foreach ([$first, $second] as $result) {
            $this->assertSame(FormNodeHandler::SUBMITTED, $result->sourceHandle);
            $this->assertSame(2, $result->metadata['contact_fields']);
        }

        $this->assertAttributes(['email' => 'ann@example.test', 'interests' => ['music', 'chess', 'music', 'chess']]);
    }

    public function test_a_file_answer_mapped_to_a_scalar_target_is_skipped_and_never_written(): void
    {
        $this->assertAFileAnswerIsSkipped('contact.photo');
    }

    public function test_a_file_answer_mapped_to_an_array_variable_is_skipped_and_never_written(): void
    {
        $this->declared['contact::photos'] = VariableType::Array;

        $this->assertAFileAnswerIsSkipped('contact.photos');
    }

    public function test_a_run_without_a_writer_still_leaves_by_submitted(): void
    {
        $result = $this->submit(['f_email' => 'contact.email'], ['f_email' => 'ann@example.test'], withWriter: false);

        $this->assertSame(FormNodeHandler::SUBMITTED, $result->sourceHandle);
        $this->assertSame(0, $result->metadata['contact_fields']);
        $this->assertAttributes([]);
        $this->assertCount(1, $this->logged);
    }

    private function assertAFileAnswerIsSkipped(string $target): void
    {
        $writer = $this->createMock(ContactWriterInterface::class);
        $writer->expects($this->never())->method('write');

        $answer = [[
            'media_file_id' => (string) Str::uuid(),
            'name'          => 'secret-photo.png',
            'kind'          => 'image',
            'mime_type'     => 'image/png',
            'size'          => 1234,
        ]];

        $result = $this->submit(['f_photo' => $target], ['f_photo' => $answer], writer: $writer);

        $this->assertSame(FormNodeHandler::SUBMITTED, $result->sourceHandle);
        $this->assertSame(0, $result->metadata['contact_fields']);
        $this->assertCount(1, $this->logged);
        $this->assertSame('flow.form.contact_mapping_skipped', $this->logged[0][0]);
        $this->assertSame('file_answer', $this->logged[0][1]['reason']);
        $this->assertSame('f_photo', $this->logged[0][1]['field']);
        $this->assertStringNotContainsString('secret-photo', json_encode($this->logged, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, string>  $mapping
     * @param  array<string, mixed>   $answers
     */
    private function submit(array $mapping, array $answers, int $version = 2, bool $withWriter = true, ?ContactWriterInterface $writer = null): NodeExecutionResult
    {
        $state = ['system' => ['form' => [self::NODE_ID => [
            'form_id'      => (string) Str::uuid(),
            'form_version' => 1,
            'audience'     => 'hosted',
            'expires_at'   => now()->addHour()->toIso8601String(),
            'submission'   => ['id' => 'sub-1', 'answers' => $answers],
        ]]]];

        $registry = $this->createStub(VariableSchemaRegistryInterface::class);
        $registry->method('get')->willReturnCallback(fn (string $storage, ?string $group, string $name): ?VariableType => $this->declared["{$storage}:{$group}:{$name}"] ?? null);
        $registry->method('getProperties')->willReturn([]);

        $writer ??= $withWriter ? new ContactWriter(
            contact: $this->contact,
            sessionId: 'session-1',
            nodeId: self::NODE_ID,
            connection: app(ConnectionInterface::class),
            historyWriter: new NoOpHistoryWriter(),
            schemaRegistryResolver: static fn (): VariableSchemaRegistryInterface => $registry,
        ) : null;

        return $this->handler($version, $registry)->execute(
            [
                'id'     => self::NODE_ID,
                'type'   => FormNodeHandler::TYPE,
                'config' => ['form_id' => (string) Str::uuid(), 'contact_mapping' => $mapping],
            ],
            $state,
            new NodeExecutionContext(
                tenantId: (string) $this->contact->tenant_id,
                contactId: (string) $this->contact->getKey(),
                sessionId: 'session-1',
                nodeId: self::NODE_ID,
                idempotencyKey: 'idem-1',
                platform: 'telegram',
                contactWriter: $writer,
            ),
        );
    }

    private function handler(int $version, ?VariableSchemaRegistryInterface $schemas = null): AbstractFormNodeHandler
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message, array $context = []): void {
            $this->logged[] = [$message, $context];
        });

        $parameters = ['logger' => $logger];

        if (null !== $schemas) {
            $parameters['schemas'] = $schemas;
        }

        return $this->app->make(2 === $version ? FormV2NodeHandler::class : FormNodeHandler::class, $parameters);
    }

    /**
     * The contact's attributes, compared without their key order: a jsonb column (PostgreSQL) does not keep it.
     *
     * @param  array<string, mixed>  $expected
     */
    private function assertAttributes(array $expected): void
    {
        $actual = $this->contact->refresh()->attributes;
        $actual = is_array($actual) ? $actual : [];
        ksort($expected);
        ksort($actual);

        $this->assertSame($expected, $actual);
    }
}
