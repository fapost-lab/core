<?php

declare(strict_types=1);

/*
| What staff read about a form's schema (App\Domains\Forms): the field types and their limits as the schema editor
| names them, and the messages of a schema the server refuses, by FormSchemaError code. Admin UI language, never
| content: what a contact reads in a form is the form's own text.
*/
return [
    // The label of the one field a new form starts with, written in the content base language; staff rename it.
    'default_field_label' => 'Вопрос 1',
    'fields'              => [
        'name' => 'Название',
    ],
    'stale' => 'Форму уже сохранил кто-то другой, сейчас у неё версия :version. Перезагрузите, чтобы увидеть изменения, — сохранение сейчас их перезапишет.',
    'types' => [
        'text'     => 'Текст',
        'number'   => 'Число',
        'email'    => 'Эл. почта',
        'phone'    => 'Телефон',
        'date'     => 'Дата',
        'select'   => 'Выбор из списка',
        'checkbox' => 'Флажок',
        'file'     => 'Файл',
    ],
    'constraints' => [
        'min_length'   => 'Минимальная длина',
        'max_length'   => 'Максимальная длина',
        'pattern'      => 'Шаблон (PCRE, с разделителями)',
        'min'          => 'Минимум',
        'max'          => 'Максимум',
        'integer_only' => 'Только целые числа',
        'country'      => 'Страна по умолчанию (ISO-код)',
        'max_files'    => 'Максимум файлов',
        'max_size_mb'  => 'Максимальный размер файла (МБ)',
        'accept'       => 'Допустимые типы файлов',
    ],
    'file_type_groups' => [
        'images'    => 'Изображения',
        'documents' => 'Документы',
        'audio'     => 'Аудио',
        'video'     => 'Видео',
    ],
    'schema_errors' => [
        'fields_missing'         => 'Добавьте хотя бы одно поле.',
        'field_not_object'       => 'Поле не удаётся прочитать.',
        'id_invalid'             => 'У поля недопустимый ключ.',
        'id_duplicate'           => 'У двух полей один ключ.',
        'type_unknown'           => 'Неизвестный тип поля.',
        'required_not_bool'      => '«Обязательное» должно быть включено или выключено.',
        'validation_not_object'  => 'Ограничения поля не удаётся прочитать.',
        'constraint_invalid'     => 'У ограничения недопустимое значение.',
        'options_missing'        => 'Добавьте хотя бы один вариант.',
        'option_value_missing'   => 'У варианта нет значения.',
        'option_value_duplicate' => 'У двух вариантов одно значение.',
    ],
    'text_errors' => [
        'not_localized' => 'Текст нужно указать по языкам.',
        'too_long'      => 'Не больше :max символов.',
        'base_required' => 'Заполните текст на базовом языке (:language).',
    ],
];
