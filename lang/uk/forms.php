<?php

declare(strict_types=1);

/*
| What staff read about a form's schema (App\Domains\Forms): the field types and their limits as the schema editor
| names them, and the messages of a schema the server refuses, by FormSchemaError code. Admin UI language, never
| content: what a contact reads in a form is the form's own text.
*/
return [
    // The label of the one field a new form starts with, written in the content base language; staff rename it.
    'default_field_label' => 'Питання 1',
    'fields'              => [
        'name' => 'Назва',
    ],
    'stale' => 'Форму вже зберіг хтось інший, зараз її версія :version. Перезавантажте, щоб побачити зміни, — збереження зараз їх перезапише.',
    'types' => [
        'text'     => 'Текст',
        'number'   => 'Число',
        'email'    => 'Ел. пошта',
        'phone'    => 'Телефон',
        'date'     => 'Дата',
        'select'   => 'Вибір зі списку',
        'checkbox' => 'Прапорець',
        'file'     => 'Файл',
    ],
    'constraints' => [
        'min_length'   => 'Мінімальна довжина',
        'max_length'   => 'Максимальна довжина',
        'pattern'      => 'Шаблон (PCRE, з роздільниками)',
        'min'          => 'Мінімум',
        'max'          => 'Максимум',
        'integer_only' => 'Лише цілі числа',
        'country'      => 'Країна за замовчуванням (ISO-код)',
        'max_files'    => 'Максимум файлів',
        'max_size_mb'  => 'Максимальний розмір файлу (МБ)',
        'accept'       => 'Допустимі типи файлів',
    ],
    'file_type_groups' => [
        'images'    => 'Зображення',
        'documents' => 'Документи',
        'audio'     => 'Аудіо',
        'video'     => 'Відео',
    ],
    'schema_errors' => [
        'fields_missing'         => 'Додайте хоча б одне поле.',
        'field_not_object'       => 'Поле не вдається прочитати.',
        'id_invalid'             => 'Поле має недопустимий ключ.',
        'id_duplicate'           => 'Два поля мають один ключ.',
        'type_unknown'           => 'Невідомий тип поля.',
        'required_not_bool'      => '«Обов\'язкове» має бути увімкнено або вимкнено.',
        'validation_not_object'  => 'Обмеження поля не вдається прочитати.',
        'constraint_invalid'     => 'Обмеження має недопустиме значення.',
        'options_missing'        => 'Додайте хоча б один варіант.',
        'option_value_missing'   => 'Варіант не має значення.',
        'option_value_duplicate' => 'Два варіанти мають одне значення.',
    ],
    'text_errors' => [
        'not_localized' => 'Текст потрібно вказати за мовами.',
        'too_long'      => 'Не більше :max символів.',
        'base_required' => 'Заповніть текст базовою мовою (:language).',
    ],
];
