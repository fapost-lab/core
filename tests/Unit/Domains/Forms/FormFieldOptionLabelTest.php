<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Forms;

use App\Domains\Forms\Contracts\FormTextsInterface;
use App\Domains\Forms\Validation\FormField;
use App\Domains\Forms\Validation\FormText;
use App\Domains\Forms\Validation\FormValidationMessage;
use PHPUnit\Framework\TestCase;

final class FormFieldOptionLabelTest extends TestCase
{
    public function test_an_option_with_a_plain_string_label_reads_as_that_label(): void
    {
        $this->assertSame('Operations', $this->field()->optionLabel('o_op', $this->texts('en')));
    }

    public function test_a_localized_option_reads_in_the_contacts_language(): void
    {
        $this->assertSame('Кадры', $this->field()->optionLabel('o_hr', $this->texts('ru')));
        $this->assertSame('HR', $this->field()->optionLabel('o_hr', $this->texts('en')));
    }

    public function test_a_value_that_is_not_an_option_has_no_label(): void
    {
        $this->assertNull($this->field()->optionLabel('o_missing', $this->texts('en')));
    }

    public function test_an_option_without_a_text_of_its_own_has_no_label(): void
    {
        $field = $this->field();

        $this->assertNull($field->optionLabel('Sales', $this->texts('en')));
        $this->assertNull($field->optionLabel('o_bare', $this->texts('en')));
        $this->assertNull($field->optionLabel('o_qa', $this->texts('ru')));
    }
    private function field(): FormField
    {
        return FormField::fromSchema([
            'id'      => 'f_team',
            'type'    => 'select',
            'label'   => 'Team',
            'options' => [
                'Sales',
                ['value' => 'o_op', 'label' => 'Operations'],
                ['value' => 'o_hr', 'label' => ['en' => 'HR', 'ru' => 'Кадры']],
                ['value' => 'o_qa', 'label' => ['ru' => ' ']],
                ['value' => 'o_bare'],
            ],
        ]);
    }

    private function texts(string $language): FormTextsInterface
    {
        return new class ($language) implements FormTextsInterface {
            public function __construct(private readonly string $language)
            {
            }

            public function text(string|array|null $text): string
            {
                return FormText::in($text, $this->language, null);
            }

            public function message(FormValidationMessage $message): string
            {
                return $message->value;
            }
        };
    }
}
