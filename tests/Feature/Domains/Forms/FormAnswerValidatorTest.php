<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Forms;

use App\Domains\Forms\Contracts\FormTextsInterface;
use App\Domains\Forms\Models\FormVersion;
use App\Domains\Forms\Validation\FormAnswerValidationResult;
use App\Domains\Forms\Validation\FormAnswerValidator;
use App\Domains\Forms\Validation\FormText;
use App\Domains\Forms\Validation\FormValidationMessage;
use App\Domains\Forms\Validation\InvalidFormSchemaException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The server-side check of a submission against a form version's schema: per type, required and optional, the
 * normalized answers, the errors by field id in the contact's language, and the schemas it refuses to check against.
 *
 * The contact's texts come from a stand-in {@see FormTextsInterface}: a message is its key, so a test sees which message the
 * check chose and that none is the framework's own.
 */
final class FormAnswerValidatorTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>, 1: mixed, 2: mixed}>
     */
    public static function acceptedAnswers(): array
    {
        return [
            'text is trimmed'               => [['type' => 'text'], '  Ada Lovelace ', 'Ada Lovelace'],
            'text within its limits'        => [['type' => 'text', 'validation' => ['min_length' => 2, 'max_length' => 5]], 'abcde', 'abcde'],
            'text matching its pattern'     => [['type' => 'text', 'validation' => ['pattern' => '/^[A-Z]{3}$/']], 'ABC', 'ABC'],
            'number as a float'             => [['type' => 'number'], '3.5', 3.5],
            'number given as a JSON int'    => [['type' => 'number'], 42, 42.0],
            'integer_only as an int'        => [['type' => 'number', 'validation' => ['integer_only' => true, 'min' => 1, 'max' => 10]], '7', 7],
            'email'                         => [['type' => 'email'], 'ada@example.com', 'ada@example.com'],
            'international phone to E.164'  => [['type' => 'phone'], '+44 20 7946 0958', '+442079460958'],
            'national phone with country'   => [['type' => 'phone', 'validation' => ['country' => 'GB']], '020 7946 0958', '+442079460958'],
            'date'                          => [['type' => 'date'], '2026-02-28', '2026-02-28'],
            'select string option'          => [['type' => 'select', 'options' => ['HR', 'Engineering']], 'HR', 'HR'],
            'select value of an object'     => [['type' => 'select', 'options' => [['value' => 'eng', 'label' => 'Engineering, R&D']]], 'eng', 'eng'],
            'select value with a comma'     => [['type' => 'select', 'options' => ['a,b', 'c']], 'a,b', 'a,b'],
            'select next to a backslash'    => [['type' => 'select', 'options' => ['a\\', 'b']], 'b', 'b'],
            'select value with a backslash' => [['type' => 'select', 'options' => ['a\\', 'b']], 'a\\', 'a\\'],
            'ticked checkbox'               => [['type' => 'checkbox'], true, true],
            'checkbox ticked as "1"'        => [['type' => 'checkbox'], '1', true],
            'unticked optional checkbox'    => [['type' => 'checkbox'], false, false],
            'file handles'                  => [['type' => 'file'], ['9d4f1b6e-3c5a-4e7b-8f21-0a1b2c3d4e5f', '0b7d6a58-1c4e-4f39-9a2b-5e8c7d6f1a30'], ['9d4f1b6e-3c5a-4e7b-8f21-0a1b2c3d4e5f', '0b7d6a58-1c4e-4f39-9a2b-5e8c7d6f1a30']],
            'file within its own limit'     => [['type' => 'file', 'validation' => ['max_files' => 1]], ['9d4f1b6e-3c5a-4e7b-8f21-0a1b2c3d4e5f'], ['9d4f1b6e-3c5a-4e7b-8f21-0a1b2c3d4e5f']],
            'optional file left empty'      => [['type' => 'file'], [], null],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: mixed, 2: FormValidationMessage}>
     */
    public static function rejectedAnswers(): array
    {
        return [
            'text as an array'                => [['type' => 'text'], ['Ada'], FormValidationMessage::Invalid],
            'text too short'                  => [['type' => 'text', 'validation' => ['min_length' => 3]], 'ab', FormValidationMessage::TextMinLength],
            'text too long'                   => [['type' => 'text', 'validation' => ['max_length' => 3]], 'abcd', FormValidationMessage::TextMaxLength],
            'text against its pattern'        => [['type' => 'text', 'validation' => ['pattern' => '/^[A-Z]{3}$/']], 'abc', FormValidationMessage::Pattern],
            'number that is not one'          => [['type' => 'number'], 'twelve', FormValidationMessage::Number],
            'number as a boolean'             => [['type' => 'number', 'validation' => ['integer_only' => true]], true, FormValidationMessage::Number],
            'fraction for integer_only'       => [['type' => 'number', 'validation' => ['integer_only' => true]], '3.5', FormValidationMessage::Integer],
            'number below its min'            => [['type' => 'number', 'validation' => ['min' => 18]], '17', FormValidationMessage::NumberMin],
            'number above its max'            => [['type' => 'number', 'validation' => ['max' => 99]], 100, FormValidationMessage::NumberMax],
            'number too large to be finite'   => [['type' => 'number'], '1e999', FormValidationMessage::Number],
            'negative infinite number'        => [['type' => 'number'], '-1e999', FormValidationMessage::Number],
            'email that is not one'           => [['type' => 'email'], 'ada@', FormValidationMessage::Email],
            'email as an array'               => [['type' => 'email'], ['ada@example.com'], FormValidationMessage::Invalid],
            'phone that is not one'           => [['type' => 'phone'], '+1 23', FormValidationMessage::Phone],
            'national phone with no region'   => [['type' => 'phone'], '020 7946 0958', FormValidationMessage::Phone],
            'phone of another country'        => [['type' => 'phone', 'validation' => ['country' => 'DE']], '+44 20 7946 0958', FormValidationMessage::Phone],
            'date in another format'          => [['type' => 'date'], '28.02.2026', FormValidationMessage::Date],
            'date that does not exist'        => [['type' => 'date'], '2026-02-30', FormValidationMessage::Date],
            'select value not offered'        => [['type' => 'select', 'options' => ['HR']], 'Sales', FormValidationMessage::Option],
            'select label for an object'      => [['type' => 'select', 'options' => [['value' => 'eng', 'label' => 'Engineering']]], 'Engineering', FormValidationMessage::Option],
            'select as a number'              => [['type' => 'select', 'options' => ['1']], 1, FormValidationMessage::Invalid],
            'checkbox as text'                => [['type' => 'checkbox'], 'maybe', FormValidationMessage::Invalid],
            'file as text'                    => [['type' => 'file'], 'report.pdf', FormValidationMessage::Invalid],
            'file that is not a handle'       => [['type' => 'file'], ['report.pdf'], FormValidationMessage::Invalid],
            'file with a repeated handle'     => [['type' => 'file'], ['9d4f1b6e-3c5a-4e7b-8f21-0a1b2c3d4e5f', '9d4f1b6e-3c5a-4e7b-8f21-0a1b2c3d4e5f'], FormValidationMessage::Invalid],
            'file with a handle in two cases' => [['type' => 'file'], ['9d4f1b6e-3c5a-4e7b-8f21-0a1b2c3d4e5f', '9D4F1B6E-3C5A-4E7B-8F21-0A1B2C3D4E5F'], FormValidationMessage::Invalid],
            'file handles keyed by name'      => [['type' => 'file'], ['a' => '9d4f1b6e-3c5a-4e7b-8f21-0a1b2c3d4e5f'], FormValidationMessage::Invalid],
            'file over the field limit'       => [['type' => 'file', 'validation' => ['max_files' => 1]], ['9d4f1b6e-3c5a-4e7b-8f21-0a1b2c3d4e5f', '0b7d6a58-1c4e-4f39-9a2b-5e8c7d6f1a30'], FormValidationMessage::FileTooMany],
            'file over the platform limit'    => [['type' => 'file', 'validation' => ['max_files' => 50]], array_map(static fn (int $n): string => sprintf('9d4f1b6e-3c5a-4e7b-8f21-%012d', $n), range(1, 6)), FormValidationMessage::FileTooMany],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function requiredFieldsLeftEmpty(): array
    {
        return [
            'text missing'        => ['text', null],
            'text blank'          => ['text', '   '],
            'number empty'        => ['number', ''],
            'email missing'       => ['email', null],
            'phone empty'         => ['phone', ''],
            'date missing'        => ['date', null],
            'select empty'        => ['select', ''],
            'checkbox not ticked' => ['checkbox', false],
            'checkbox missing'    => ['checkbox', null],
            'file missing'        => ['file', null],
            'file empty'          => ['file', []],
        ];
    }

    /**
     * @return array<string, array{0: array<array-key, mixed>}>
     */
    public static function invalidSchemas(): array
    {
        return [
            'no fields'                 => [[]],
            'empty field list'          => [['fields' => []]],
            'id of digits only'         => [['fields' => [['id' => '123', 'type' => 'text']]]],
            'negative integer id'       => [['fields' => [['id' => '-1', 'type' => 'text']]]],
            'required not a boolean'    => [['fields' => [['id' => 'f', 'type' => 'text', 'required' => 'true']]]],
            'fields not a list'         => [['fields' => ['a' => ['id' => 'a', 'type' => 'text']]]],
            'field not an object'       => [['fields' => ['text']]],
            'field without an id'       => [['fields' => [['type' => 'text']]]],
            'id with a dot'             => [['fields' => [['id' => 'name.first', 'type' => 'text']]]],
            'id with a wildcard'        => [['fields' => [['id' => '*', 'type' => 'text']]]],
            'unknown type'              => [['fields' => [['id' => 'f', 'type' => 'location']]]],
            'repeated id'               => [['fields' => [['id' => 'f', 'type' => 'text'], ['id' => 'f', 'type' => 'email']]]],
            'select without options'    => [['fields' => [['id' => 'f', 'type' => 'select']]]],
            'select option no value'    => [['fields' => [['id' => 'f', 'type' => 'select', 'options' => [['label' => 'A']]]]]],
            'pattern that is not one'   => [['fields' => [['id' => 'f', 'type' => 'text', 'validation' => ['pattern' => '[a-z']]]]],
            'file type group unknown'   => [['fields' => [['id' => 'f', 'type' => 'file', 'validation' => ['accept' => ['archives']]]]]],
            'file type groups as text'  => [['fields' => [['id' => 'f', 'type' => 'file', 'validation' => ['accept' => 'images']]]]],
            'file max_files negative'   => [['fields' => [['id' => 'f', 'type' => 'file', 'validation' => ['max_files' => -1]]]]],
            'max_length not an integer' => [['fields' => [['id' => 'f', 'type' => 'text', 'validation' => ['max_length' => '10']]]]],
            'min not a number'          => [['fields' => [['id' => 'f', 'type' => 'number', 'validation' => ['min' => 'one']]]]],
            'country not a region'      => [['fields' => [['id' => 'f', 'type' => 'phone', 'validation' => ['country' => 'gb']]]]],
            'validation not an object'  => [['fields' => [['id' => 'f', 'type' => 'text', 'validation' => 'required']]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $field
     */
    #[DataProvider('acceptedAnswers')]
    public function test_a_valid_answer_passes_and_is_normalized(array $field, mixed $answer, mixed $normalized): void
    {
        $result = $this->validate([['id' => 'f', ...$field]], ['f' => $answer]);

        $this->assertTrue($result->passes(), json_encode($result->errors(), JSON_THROW_ON_ERROR));
        $this->assertSame(['f' => $normalized], $result->answers());
        $this->assertSame([], $result->errors());
    }

    /**
     * @param  array<string, mixed>  $field
     */
    #[DataProvider('rejectedAnswers')]
    public function test_an_invalid_answer_fails_with_the_contacts_message_under_its_field_id(
        array $field,
        mixed $answer,
        FormValidationMessage $message,
    ): void {
        $result = $this->validate([['id' => 'f', 'label' => 'Field', ...$field]], ['f' => $answer]);

        $this->assertFalse($result->passes());
        $this->assertSame(['f'], array_keys($result->errors()));
        $this->assertCount(1, $result->errors()['f']);
        $this->assertStringStartsWith($message->value . '|Field|', $result->errors()['f'][0]);
        $this->assertSame([], $result->answers());
    }

    #[DataProvider('requiredFieldsLeftEmpty')]
    public function test_a_required_field_left_empty_fails(string $type, mixed $answer): void
    {
        $field = ['id' => 'f', 'type' => $type, 'required' => true, 'options' => ['A']];

        $result = $this->validate([$field], null === $answer ? [] : ['f' => $answer]);

        $this->assertFalse($result->passes());
        $expected = 'checkbox' === $type ? FormValidationMessage::Accepted : FormValidationMessage::Required;
        $this->assertStringStartsWith($expected->value . '|', $result->errors()['f'][0]);
    }

    public function test_a_limit_fills_in_its_value_and_each_type_reads_its_own(): void
    {
        $result = $this->validate([
            ['id' => 'name', 'type' => 'text', 'label' => 'Name', 'validation' => ['min_length' => 3]],
            ['id' => 'age', 'type' => 'number', 'label' => 'Age', 'validation' => ['max' => 99]],
        ], ['name' => 'ab', 'age' => '120']);

        $this->assertSame([
            'name' => ['forms.validation.text_min_length|Name|3|:max'],
            'age'  => ['forms.validation.number_max|Age|:min|99'],
        ], $result->errors());
    }

    public function test_each_message_is_read_once_per_check_however_many_fields_ask_for_it(): void
    {
        $reads = new class () implements FormTextsInterface {
            /** @var array<string, int> */
            public array $reads = [];

            public function text(string|array|null $text): string
            {
                return FormText::in($text, 'en', 'en');
            }

            public function message(FormValidationMessage $message): string
            {
                $this->reads[$message->value] = ($this->reads[$message->value] ?? 0) + 1;

                return $message->value;
            }
        };

        $fields = array_map(static fn (int $n): array => ['id' => "f{$n}", 'type' => 'text', 'required' => true], range(1, 5));

        $this->validator()->validate($this->version(['fields' => $fields]), [], $reads);

        $this->assertNotEmpty($reads->reads);
        $this->assertSame([1], array_values(array_unique($reads->reads)));
    }

    public function test_a_field_is_named_by_its_label_in_the_contacts_language(): void
    {
        $fields = [
            ['id' => 'name', 'type' => 'text', 'required' => true, 'label' => ['en' => 'Name', 'ru' => 'Имя']],
            ['id' => 'city', 'type' => 'text', 'required' => true, 'label' => ['ru' => '  ', 'en' => 'City']],
            ['id' => 'team', 'type' => 'select', 'label' => ['ru' => 'Отдел'], 'options' => [['value' => 'o_hr', 'label' => ['ru' => 'Кадры']]]],
        ];

        $result = $this->validator()->validate(
            $this->version(['fields' => $fields]),
            ['team' => 'Кадры'],
            $this->texts('ru'),
        );

        $this->assertSame('forms.validation.required|Имя|:min|:max', $result->errors()['name'][0]);
        $this->assertSame('forms.validation.required|City|:min|:max', $result->errors()['city'][0]);
        // The answer is the option's value, never its label in any language.
        $this->assertSame('forms.validation.option|Отдел|:min|:max', $result->errors()['team'][0]);

        $passed = $this->validator()->validate($this->version(['fields' => $fields]), ['name' => 'Ада', 'city' => 'Москва', 'team' => 'o_hr'], $this->texts('ru'));

        $this->assertTrue($passed->passes());
        $this->assertSame('o_hr', $passed->answers()['team']);
    }

    public function test_optional_fields_left_empty_come_back_as_null_or_false(): void
    {
        $result = $this->validate([
            ['id' => 'name', 'type' => 'text'],
            ['id' => 'age', 'type' => 'number'],
            ['id' => 'email', 'type' => 'email'],
            ['id' => 'phone', 'type' => 'phone'],
            ['id' => 'born', 'type' => 'date'],
            ['id' => 'team', 'type' => 'select', 'options' => ['HR']],
            ['id' => 'news', 'type' => 'checkbox'],
            ['id' => 'cv', 'type' => 'file'],
        ], ['name' => '', 'email' => '  ']);

        $this->assertTrue($result->passes());
        $this->assertSame([
            'name'  => null,
            'age'   => null,
            'email' => null,
            'phone' => null,
            'born'  => null,
            'team'  => null,
            'news'  => false,
            'cv'    => null,
        ], $result->answers());
    }

    public function test_keys_the_schema_does_not_have_are_dropped(): void
    {
        $result = $this->validate(
            [['id' => 'name', 'type' => 'text', 'required' => true]],
            ['name' => 'Ada', 'is_admin' => true, 'name.first' => 'x', 0 => 'y'],
        );

        $this->assertTrue($result->passes());
        $this->assertSame(['name' => 'Ada'], $result->answers());
    }

    public function test_errors_name_the_field_by_its_label_and_cover_every_failed_field(): void
    {
        $result = $this->validate([
            ['id' => 'f1', 'type' => 'text', 'label' => 'Full name', 'required' => true],
            ['id' => 'f2', 'type' => 'email', 'label' => 'Work email'],
            ['id' => 'f3', 'type' => 'text', 'label' => 'Nickname'],
        ], ['f2' => 'not-an-email', 'f3' => 'ok']);

        $this->assertSame(['f1', 'f2'], array_keys($result->errors()));
        $this->assertCount(1, $result->errors()['f2']);
        $this->assertSame('forms.validation.required|Full name|:min|:max', $result->errors()['f1'][0]);
        $this->assertSame('forms.validation.email|Work email|:min|:max', $result->errors()['f2'][0]);
    }

    public function test_the_tma_renderer_schema_is_checked_as_is(): void
    {
        $fields = [
            ['id' => 'f1', 'type' => 'text', 'label' => 'Full name', 'required' => true, 'placeholder' => 'Enter your name'],
            ['id' => 'f2', 'type' => 'select', 'label' => 'Department', 'required' => true, 'options' => ['HR', 'Engineering', 'Sales']],
            ['id' => 'f3', 'type' => 'checkbox', 'label' => 'I agree to the terms', 'required' => true],
        ];

        $result = $this->validate($fields, ['f1' => 'Ada', 'f2' => 'Sales', 'f3' => true]);

        $this->assertTrue($result->passes());
        $this->assertSame(['f1' => 'Ada', 'f2' => 'Sales', 'f3' => true], $result->answers());
    }

    /**
     * @param  array<array-key, mixed>  $schema
     */
    #[DataProvider('invalidSchemas')]
    public function test_a_schema_it_cannot_check_is_refused(array $schema): void
    {
        $this->expectException(InvalidFormSchemaException::class);

        $this->validator()->validate($this->version($schema), [], $this->texts('en'));
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  array<array-key, mixed>     $answers
     */
    private function validate(array $fields, array $answers): FormAnswerValidationResult
    {
        return $this->validator()->validate($this->version(['fields' => $fields]), $answers, $this->texts('en'));
    }

    /**
     * A contact's texts in `$language` (base `en`) whose every message is its key followed by what it fills in.
     */
    private function texts(string $language): FormTextsInterface
    {
        return new readonly class ($language) implements FormTextsInterface {
            public function __construct(private string $language)
            {
            }

            public function text(string|array|null $text): string
            {
                return FormText::in($text, $this->language, 'en');
            }

            public function message(FormValidationMessage $message): string
            {
                return $message->value . '|:attribute|:min|:max';
            }
        };
    }

    /**
     * A snapshot built in memory: the validator reads only its schema.
     *
     * @param  array<array-key, mixed>  $schema
     */
    private function version(array $schema): FormVersion
    {
        return new FormVersion(['version' => 1, 'schema' => $schema]);
    }

    private function validator(): FormAnswerValidator
    {
        return $this->app->make(FormAnswerValidator::class);
    }
}
