<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Forms;

use App\Domains\Forms\Contracts\FormTextsInterface;
use App\Domains\Forms\Services\FormTextLocalizer;
use App\Domains\Forms\Validation\FormText;
use App\Domains\Forms\Validation\FormValidationMessage;
use PHPUnit\Framework\TestCase;

/**
 * A schema as a contact sees it: every author's text in their language, option values and everything else as stored.
 */
final class FormTextLocalizerTest extends TestCase
{
    public function test_texts_are_given_in_the_contacts_language_and_values_are_kept(): void
    {
        $schema = ['fields' => [
            [
                'id'          => 'f_name',
                'type'        => 'text',
                'label'       => ['en' => 'Name', 'ru' => 'Имя'],
                'placeholder' => ['en' => 'Your name', 'ru' => ''],
                'required'    => true,
                'validation'  => ['max_length' => 40],
            ],
            [
                'id'      => 'f_team',
                'type'    => 'select',
                'label'   => 'Team',
                'options' => [
                    ['value' => 'o_hr', 'label' => ['en' => 'HR', 'ru' => 'Кадры']],
                    ['value' => 'o_qa', 'label' => ['ru' => ' ']],
                    'Sales',
                ],
            ],
            ['id' => 'f_ok', 'type' => 'checkbox', 'label' => ['ru' => 'Согласен']],
        ]];

        $this->assertSame(['fields' => [
            [
                'id'          => 'f_name',
                'type'        => 'text',
                'label'       => 'Имя',
                'placeholder' => 'Your name',
                'required'    => true,
                'validation'  => ['max_length' => 40],
            ],
            [
                'id'      => 'f_team',
                'type'    => 'select',
                'label'   => 'Team',
                'options' => [
                    ['value' => 'o_hr', 'label' => 'Кадры'],
                    ['value' => 'o_qa', 'label' => 'o_qa'],
                    'Sales',
                ],
            ],
            ['id' => 'f_ok', 'type' => 'checkbox', 'label' => 'Согласен'],
        ]], (new FormTextLocalizer())->localize($schema, $this->texts('ru')));
    }

    public function test_a_schema_without_a_field_list_is_returned_as_it_is(): void
    {
        $this->assertSame(['title' => 'x'], (new FormTextLocalizer())->localize(['title' => 'x'], $this->texts('ru')));
    }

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
                return $message->value;
            }
        };
    }
}
