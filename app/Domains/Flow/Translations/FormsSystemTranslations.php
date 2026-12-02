<?php

declare(strict_types=1);

namespace App\Domains\Flow\Translations;

use App\Domains\Flow\Contracts\SystemTranslationCatalogInterface;
use App\Domains\Forms\Validation\FormValidationMessage;

/**
 * The catalog seeds of what the server's check of a form tells a contact (`forms.validation.*`): one entry per
 * {@see FormValidationMessage}, so a message the check can give always has a default in en, ru and uk, and a tenant or
 * an assistant overrides it on the Translations screen. `:attribute` is the field's label in the contact's language;
 * `:min` and `:max` are the limit the author set. The catalog has no plural forms, so no default counts a noun after a
 * limit ("1 characters").
 */
final class FormsSystemTranslations
{
    public static function seed(SystemTranslationCatalogInterface $catalog): void
    {
        foreach (FormValidationMessage::cases() as $message) {
            [$description, $defaults] = self::texts($message);

            $catalog->register(new SystemTranslationEntry(
                key: $message->value,
                group: 'forms',
                description: $description,
                defaults: $defaults,
            ));
        }
    }

    /**
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private static function texts(FormValidationMessage $message): array
    {
        return match ($message) {
            FormValidationMessage::Required => [
                [
                    'en' => 'Form check: a required field was left empty.',
                    'ru' => 'Проверка формы: обязательное поле не заполнено.',
                    'uk' => 'Перевірка форми: обов\'язкове поле не заповнено.',
                ],
                [
                    'en' => 'Please fill in ":attribute".',
                    'ru' => 'Заполните поле «:attribute».',
                    'uk' => 'Заповніть поле «:attribute».',
                ],
            ],
            FormValidationMessage::Accepted => [
                [
                    'en' => 'Form check: a required checkbox was not ticked.',
                    'ru' => 'Проверка формы: обязательная галочка не отмечена.',
                    'uk' => 'Перевірка форми: обов\'язкову позначку не встановлено.',
                ],
                [
                    'en' => 'Please tick ":attribute".',
                    'ru' => 'Отметьте «:attribute».',
                    'uk' => 'Позначте «:attribute».',
                ],
            ],
            FormValidationMessage::Invalid => [
                [
                    'en' => 'Form check: an answer is not of the kind the field takes.',
                    'ru' => 'Проверка формы: ответ не того вида, который принимает поле.',
                    'uk' => 'Перевірка форми: відповідь не того виду, який приймає поле.',
                ],
                [
                    'en' => 'The value of ":attribute" is not valid.',
                    'ru' => 'Недопустимое значение в поле «:attribute».',
                    'uk' => 'Неприпустиме значення в полі «:attribute».',
                ],
            ],
            FormValidationMessage::TextMinLength => [
                [
                    'en' => 'Form check: a text is shorter than its minimum. Use :min for the number of characters.',
                    'ru' => 'Проверка формы: текст короче минимума. Используйте :min для числа символов.',
                    'uk' => 'Перевірка форми: текст коротший за мінімум. Використовуйте :min для кількості символів.',
                ],
                [
                    'en' => '":attribute" is too short: the minimum length is :min.',
                    'ru' => 'Поле «:attribute» слишком короткое: минимальная длина — :min.',
                    'uk' => 'Поле «:attribute» закоротке: мінімальна довжина — :min.',
                ],
            ],
            FormValidationMessage::TextMaxLength => [
                [
                    'en' => 'Form check: a text is longer than its maximum. Use :max for the number of characters.',
                    'ru' => 'Проверка формы: текст длиннее максимума. Используйте :max для числа символов.',
                    'uk' => 'Перевірка форми: текст довший за максимум. Використовуйте :max для кількості символів.',
                ],
                [
                    'en' => '":attribute" is too long: the maximum length is :max.',
                    'ru' => 'Поле «:attribute» слишком длинное: максимальная длина — :max.',
                    'uk' => 'Поле «:attribute» задовге: максимальна довжина — :max.',
                ],
            ],
            FormValidationMessage::Pattern => [
                [
                    'en' => 'Form check: a text does not match the format the field requires.',
                    'ru' => 'Проверка формы: текст не соответствует формату поля.',
                    'uk' => 'Перевірка форми: текст не відповідає формату поля.',
                ],
                [
                    'en' => 'The format of ":attribute" is not valid.',
                    'ru' => 'Неверный формат поля «:attribute».',
                    'uk' => 'Неправильний формат поля «:attribute».',
                ],
            ],
            FormValidationMessage::Number => [
                [
                    'en' => 'Form check: an answer to a number field is not a number.',
                    'ru' => 'Проверка формы: ответ в числовом поле — не число.',
                    'uk' => 'Перевірка форми: відповідь у числовому полі — не число.',
                ],
                [
                    'en' => '":attribute" must be a number.',
                    'ru' => 'В поле «:attribute» должно быть число.',
                    'uk' => 'У полі «:attribute» має бути число.',
                ],
            ],
            FormValidationMessage::Integer => [
                [
                    'en' => 'Form check: a number field that takes whole numbers got a fraction.',
                    'ru' => 'Проверка формы: в поле для целых чисел введена дробь.',
                    'uk' => 'Перевірка форми: у поле для цілих чисел введено дріб.',
                ],
                [
                    'en' => '":attribute" must be a whole number.',
                    'ru' => 'В поле «:attribute» должно быть целое число.',
                    'uk' => 'У полі «:attribute» має бути ціле число.',
                ],
            ],
            FormValidationMessage::NumberMin => [
                [
                    'en' => 'Form check: a number is below its minimum. Use :min for the minimum.',
                    'ru' => 'Проверка формы: число меньше минимума. Используйте :min для минимума.',
                    'uk' => 'Перевірка форми: число менше за мінімум. Використовуйте :min для мінімуму.',
                ],
                [
                    'en' => '":attribute" must be at least :min.',
                    'ru' => 'Значение поля «:attribute» должно быть не меньше :min.',
                    'uk' => 'Значення поля «:attribute» має бути не менше :min.',
                ],
            ],
            FormValidationMessage::NumberMax => [
                [
                    'en' => 'Form check: a number is above its maximum. Use :max for the maximum.',
                    'ru' => 'Проверка формы: число больше максимума. Используйте :max для максимума.',
                    'uk' => 'Перевірка форми: число більше за максимум. Використовуйте :max для максимуму.',
                ],
                [
                    'en' => '":attribute" must be at most :max.',
                    'ru' => 'Значение поля «:attribute» должно быть не больше :max.',
                    'uk' => 'Значення поля «:attribute» має бути не більше :max.',
                ],
            ],
            FormValidationMessage::Email => [
                [
                    'en' => 'Form check: an answer to an email field is not an email address.',
                    'ru' => 'Проверка формы: ответ в поле email — не адрес электронной почты.',
                    'uk' => 'Перевірка форми: відповідь у полі email — не адреса електронної пошти.',
                ],
                [
                    'en' => '":attribute" must be a valid email address.',
                    'ru' => 'В поле «:attribute» должен быть корректный адрес электронной почты.',
                    'uk' => 'У полі «:attribute» має бути коректна адреса електронної пошти.',
                ],
            ],
            FormValidationMessage::Phone => [
                [
                    'en' => 'Form check: an answer to a phone field is not a phone number.',
                    'ru' => 'Проверка формы: ответ в поле телефона — не номер телефона.',
                    'uk' => 'Перевірка форми: відповідь у полі телефону — не номер телефону.',
                ],
                [
                    'en' => '":attribute" must be a valid phone number.',
                    'ru' => 'В поле «:attribute» должен быть корректный номер телефона.',
                    'uk' => 'У полі «:attribute» має бути коректний номер телефону.',
                ],
            ],
            FormValidationMessage::Date => [
                [
                    'en' => 'Form check: an answer to a date field is not a date.',
                    'ru' => 'Проверка формы: ответ в поле даты — не дата.',
                    'uk' => 'Перевірка форми: відповідь у полі дати — не дата.',
                ],
                [
                    'en' => '":attribute" must be a valid date.',
                    'ru' => 'В поле «:attribute» должна быть корректная дата.',
                    'uk' => 'У полі «:attribute» має бути коректна дата.',
                ],
            ],
            FormValidationMessage::Option => [
                [
                    'en' => 'Form check: an answer to a choice is not one of its options.',
                    'ru' => 'Проверка формы: ответ на выбор не входит в его варианты.',
                    'uk' => 'Перевірка форми: відповідь на вибір не входить до його варіантів.',
                ],
                [
                    'en' => 'Please choose one of the options for ":attribute".',
                    'ru' => 'Выберите один из вариантов в поле «:attribute».',
                    'uk' => 'Виберіть один із варіантів у полі «:attribute».',
                ],
            ],
        };
    }
}
