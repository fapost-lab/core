<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Forms;

use App\Domains\Forms\Enums\FormFileTypeGroup;
use App\Domains\Forms\Validation\FormField;
use App\Domains\Forms\Validation\FormFieldConstraint;
use App\Domains\Forms\Validation\FormFieldType;
use App\Domains\Forms\Validation\FormSchemaRules;
use App\Domains\Forms\Validation\InvalidFormSchemaException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The schema editor checks a schema on the client before the server does; the server is the authority. Both sides run
 * `tests/Fixtures/forms/schema-cases.json`, so a rule added on one side alone, or a field type without a renderer,
 * turns that side's test red (the client's is `resources/js/shared/forms/schema.test.ts`).
 */
final class FormSchemaCasesTest extends TestCase
{
    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function validCases(): iterable
    {
        foreach (self::fixture()['valid'] as $case) {
            yield $case['name'] => [$case['schema']];
        }
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, array{code: string, field: int|null, attribute: string|null}}>
     */
    public static function invalidCases(): iterable
    {
        foreach (self::fixture()['invalid'] as $case) {
            yield $case['name'] => [$case['schema'], $case['error']];
        }
    }
    public function test_the_field_type_registry_matches_the_fixture(): void
    {
        $this->assertSame(
            self::fixture()['fieldTypes'],
            array_map(static fn (FormFieldType $type): array => [
                'type'           => $type->value,
                'inputType'      => $type->inputType(),
                'hasOptions'     => $type->hasOptions(),
                'hasPlaceholder' => $type->hasPlaceholder(),
                'constraints'    => array_map(
                    static fn (FormFieldConstraint $constraint): array => ['name' => $constraint->value, 'kind' => $constraint->kind()->value],
                    $type->constraints(),
                ),
            ], FormFieldType::cases()),
        );
    }

    public function test_the_file_type_groups_match_the_fixture(): void
    {
        $this->assertSame(
            self::fixture()['fileTypeGroups'],
            array_map(static fn (FormFileTypeGroup $group): string => $group->value, FormFileTypeGroup::cases()),
        );
    }

    public function test_the_field_id_pattern_matches_the_fixture(): void
    {
        $this->assertSame('/' . self::fixture()['idPattern'] . '/', FormField::ID_PATTERN);
    }

    /**
     * @param  array<array-key, mixed>  $schema
     */
    #[DataProvider('validCases')]
    public function test_a_valid_schema_is_accepted(array $schema): void
    {
        $this->assertCount(count($schema['fields']), FormSchemaRules::fromSchema($schema)->fields);
    }

    /**
     * @param  array<array-key, mixed>                                      $schema
     * @param  array{code: string, field: int|null, attribute: string|null} $error
     */
    #[DataProvider('invalidCases')]
    public function test_an_invalid_schema_is_refused_with_its_code_and_place(array $schema, array $error): void
    {
        try {
            FormSchemaRules::fromSchema($schema);
        } catch (InvalidFormSchemaException $exception) {
            $this->assertSame($error['code'], $exception->error->value);
            $this->assertSame($error['field'], $exception->fieldIndex);
            $this->assertSame($error['attribute'], $exception->attribute);
            $this->assertStringStartsWith('Invalid form schema: ', $exception->getMessage());

            return;
        }

        $this->fail('The schema was accepted.');
    }

    public function test_a_constraint_a_type_does_not_read_is_dropped(): void
    {
        $field = FormField::fromSchema(['id' => 'a', 'type' => 'email', 'label' => 'A', 'validation' => ['min_length' => 'x']]);

        $this->assertSame([], $field->validation);
    }

    public function test_a_localized_label_names_the_field_by_its_first_language_in_code_order(): void
    {
        $this->assertSame('Имя', FormField::labelText(['ru' => 'Имя', 'uk' => '', 'en' => '']));
        $this->assertSame('Name', FormField::labelText(['uk' => 'Імʼя', 'en' => 'Name']));
        $this->assertSame('Name', FormField::labelText('Name'));
        $this->assertNull(FormField::labelText(['en' => ' ']));
        $this->assertSame('a', FormField::fromSchema(['id' => 'a', 'type' => 'text', 'label' => ['en' => '']])->label);
    }

    /**
     * @return array{idPattern: string, fieldTypes: list<array<string, mixed>>, valid: list<array{name: string, schema: array<array-key, mixed>}>, invalid: list<array{name: string, schema: array<array-key, mixed>, error: array{code: string, field: int|null, attribute: string|null}}>}
     */
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../../../Fixtures/forms/schema-cases.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
