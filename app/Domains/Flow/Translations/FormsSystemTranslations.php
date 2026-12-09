<?php

declare(strict_types=1);

namespace App\Domains\Flow\Translations;

use App\Domains\Flow\Contracts\SystemTranslationCatalogInterface;
use App\Domains\Forms\Enums\FormPageText;
use App\Domains\Forms\Validation\FormValidationMessage;

/**
 * The catalog seeds of what the server's check of a form tells a contact (`forms.validation.*`): one entry per
 * {@see FormValidationMessage}, so a message the check can give always has a default in en, ru and uk, and a tenant or
 * an assistant overrides it on the Translations screen. `:attribute` is the field's label in the contact's language;
 * `:min` and `:max` are the limit the author set. The catalog has no plural forms, so no default counts a noun after a
 * limit ("1 characters").
 *
 * The form page's own texts (`forms.page.*`, {@see FormPageText}) are seeded the same way.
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

        foreach (FormPageText::cases() as $text) {
            [$description, $defaults] = self::pageTexts($text);

            $catalog->register(new SystemTranslationEntry(
                key: $text->value,
                group: 'forms',
                description: $description,
                defaults: $defaults,
            ));
        }
    }

    /**
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private static function pageTexts(FormPageText $text): array
    {
        return match ($text) {
            FormPageText::Title => [
                [
                    'en' => 'Form page (hosted and Telegram Mini App): the browser tab title and the form\'s name for screen readers.',
                    'ru' => 'Страница формы (по ссылке и в Mini App Telegram): заголовок вкладки браузера и название формы для экранных чтецов.',
                    'uk' => 'Сторінка форми (за посиланням і в Mini App Telegram): заголовок вкладки браузера і назва форми для екранних зчитувачів.',
                ],
                ['en' => 'Form', 'ru' => 'Форма', 'uk' => 'Форма'],
            ],
            FormPageText::Submit => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: the button that sends the answers.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: кнопка отправки ответов.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: кнопка надсилання відповідей.',
                ],
                ['en' => 'Send', 'ru' => 'Отправить', 'uk' => 'Надіслати'],
            ],
            FormPageText::Sending => [
                [
                    'en' => 'Hosted form page: the button label while the answers are being sent.',
                    'ru' => 'Страница формы по ссылке: надпись на кнопке, пока ответы отправляются.',
                    'uk' => 'Сторінка форми за посиланням: напис на кнопці, поки відповіді надсилаються.',
                ],
                ['en' => 'Sending…', 'ru' => 'Отправляем…', 'uk' => 'Надсилаємо…'],
            ],
            FormPageText::SelectPlaceholder => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: the hint in a choice before an option is picked.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: подсказка в списке выбора, пока вариант не выбран.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: підказка у списку вибору, поки варіант не вибрано.',
                ],
                ['en' => 'Choose…', 'ru' => 'Выберите…', 'uk' => 'Виберіть…'],
            ],
            FormPageText::RequiredMissing => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: shown when the contact tries to send with a required field empty.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: показывается, если контакт пытается отправить форму с пустым обязательным полем.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: показується, якщо контакт намагається надіслати форму з порожнім обов\'язковим полем.',
                ],
                [
                    'en' => 'Fill in all required fields to send the form.',
                    'ru' => 'Заполните все обязательные поля, чтобы отправить форму.',
                    'uk' => 'Заповніть усі обов\'язкові поля, щоб надіслати форму.',
                ],
            ],
            FormPageText::FixAnswers => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: the heading above the list of answers the server did not accept.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: заголовок над списком ответов, которые сервер не принял.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: заголовок над списком відповідей, яких сервер не прийняв.',
                ],
                [
                    'en' => 'Some answers need fixing:',
                    'ru' => 'Некоторые ответы нужно исправить:',
                    'uk' => 'Деякі відповіді потрібно виправити:',
                ],
            ],
            FormPageText::Busy => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: shown when the answers could not be taken just now and sending again is safe.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: показывается, когда ответы не удалось принять прямо сейчас и повторная отправка безопасна.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: показується, коли відповіді не вдалося прийняти просто зараз і повторне надсилання безпечне.',
                ],
                [
                    'en' => 'We could not send your answers just now. Please try again.',
                    'ru' => 'Не удалось отправить ваши ответы прямо сейчас. Попробуйте ещё раз.',
                    'uk' => 'Не вдалося надіслати ваші відповіді просто зараз. Спробуйте ще раз.',
                ],
            ],
            FormPageText::Error => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: shown when sending failed for a reason the page cannot name.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: показывается, когда отправка не удалась по причине, которую страница не может назвать.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: показується, коли надсилання не вдалося з причини, яку сторінка не може назвати.',
                ],
                [
                    'en' => 'Something went wrong. Please try again.',
                    'ru' => 'Что-то пошло не так. Попробуйте ещё раз.',
                    'uk' => 'Щось пішло не так. Спробуйте ще раз.',
                ],
            ],
            FormPageText::Throttled => [
                [
                    'en' => 'Hosted form page: shown when the link is opened too often.',
                    'ru' => 'Страница формы по ссылке: показывается, когда ссылку открывают слишком часто.',
                    'uk' => 'Сторінка форми за посиланням: показується, коли посилання відкривають надто часто.',
                ],
                [
                    'en' => 'Too many attempts. Please try again in a minute.',
                    'ru' => 'Слишком много попыток. Попробуйте через минуту.',
                    'uk' => 'Забагато спроб. Спробуйте за хвилину.',
                ],
            ],
            FormPageText::SubmittedTitle => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: the title once the answers were sent.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: заголовок после отправки ответов.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: заголовок після надсилання відповідей.',
                ],
                ['en' => 'Thank you!', 'ru' => 'Спасибо!', 'uk' => 'Дякуємо!'],
            ],
            FormPageText::SubmittedBody => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: the text once the answers were sent.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: текст после отправки ответов.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: текст після надсилання відповідей.',
                ],
                [
                    'en' => 'Your answers were sent. You can close this page and go back to the chat.',
                    'ru' => 'Ваши ответы отправлены. Можно закрыть эту страницу и вернуться в чат.',
                    'uk' => 'Ваші відповіді надіслано. Можна закрити цю сторінку й повернутися до чату.',
                ],
            ],
            FormPageText::ClosedTitle => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: the title for a form that no longer takes answers.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: заголовок для формы, которая больше не принимает ответы.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: заголовок для форми, яка більше не приймає відповіді.',
                ],
                ['en' => 'This form is closed', 'ru' => 'Эта форма закрыта', 'uk' => 'Ця форма закрита'],
            ],
            FormPageText::ClosedBody => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: the text for a form that no longer takes answers; a contact who has just sent it and reloads reads it too.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: текст для формы, которая больше не принимает ответы; его прочтёт и контакт, который только что отправил форму и обновил страницу.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: текст для форми, яка більше не приймає відповіді; його прочитає й контакт, який щойно надіслав форму та оновив сторінку.',
                ],
                [
                    'en' => 'It has already been answered or no longer waits for answers.',
                    'ru' => 'На неё уже ответили, или она больше не ждёт ответов.',
                    'uk' => 'На неї вже відповіли, або вона більше не чекає на відповіді.',
                ],
            ],
            FormPageText::ExpiredTitle => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: the title for a link whose lifetime is over.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: заголовок для ссылки, срок которой истёк.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: заголовок для посилання, термін якого минув.',
                ],
                ['en' => 'This link has expired', 'ru' => 'Срок действия ссылки истёк', 'uk' => 'Термін дії посилання минув'],
            ],
            FormPageText::ExpiredBody => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: the text for a link whose lifetime is over.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: текст для ссылки, срок которой истёк.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: текст для посилання, термін якого минув.',
                ],
                [
                    'en' => 'Ask for a new link in the chat.',
                    'ru' => 'Запросите новую ссылку в чате.',
                    'uk' => 'Попросіть нове посилання в чаті.',
                ],
            ],
            FormPageText::NotFoundTitle => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: the title for a link that is not a form of this tenant.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: заголовок для ссылки, которая не ведёт ни к какой форме этого клиента.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: заголовок для посилання, яке не веде до жодної форми цього клієнта.',
                ],
                ['en' => 'This link does not work', 'ru' => 'Эта ссылка не работает', 'uk' => 'Це посилання не працює'],
            ],
            FormPageText::NotFoundBody => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: the text for a link that is not a form of this tenant.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: текст для ссылки, которая не ведёт ни к какой форме этого клиента.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: текст для посилання, яке не веде до жодної форми цього клієнта.',
                ],
                [
                    'en' => 'Check that you opened the whole link from the message.',
                    'ru' => 'Проверьте, что вы открыли ссылку из сообщения целиком.',
                    'uk' => 'Перевірте, що ви відкрили посилання з повідомлення повністю.',
                ],
            ],
            FormPageText::ForbiddenTitle => [
                [
                    'en' => 'Mini App form page: the title when the form was sent to another person than the one who opened it.',
                    'ru' => 'Форма в Mini App: заголовок, когда форма отправлена не тому человеку, который её открыл.',
                    'uk' => 'Форма в Mini App: заголовок, коли форму надіслано не тій людині, яка її відкрила.',
                ],
                ['en' => 'This form is not for you', 'ru' => 'Эта форма не для вас', 'uk' => 'Ця форма не для вас'],
            ],
            FormPageText::ForbiddenBody => [
                [
                    'en' => 'Mini App form page: the text when the form was sent to another person than the one who opened it.',
                    'ru' => 'Форма в Mini App: текст, когда форма отправлена не тому человеку, который её открыл.',
                    'uk' => 'Форма в Mini App: текст, коли форму надіслано не тій людині, яка її відкрила.',
                ],
                [
                    'en' => 'This form was sent to someone else.',
                    'ru' => 'Эта форма была отправлена другому человеку.',
                    'uk' => 'Цю форму було надіслано іншій людині.',
                ],
            ],
            FormPageText::IncompleteTitle => [
                [
                    'en' => 'Mini App form page: the title when the opened link carries no token.',
                    'ru' => 'Форма в Mini App: заголовок, когда в открытой ссылке нет токена.',
                    'uk' => 'Форма в Mini App: заголовок, коли у відкритому посиланні немає токена.',
                ],
                ['en' => 'This link is incomplete', 'ru' => 'Ссылка неполная', 'uk' => 'Посилання неповне'],
            ],
            FormPageText::IncompleteBody => [
                [
                    'en' => 'Mini App form page: the text when the opened link carries no token.',
                    'ru' => 'Форма в Mini App: текст, когда в открытой ссылке нет токена.',
                    'uk' => 'Форма в Mini App: текст, коли у відкритому посиланні немає токена.',
                ],
                [
                    'en' => 'Open the form from the message again.',
                    'ru' => 'Откройте форму из сообщения ещё раз.',
                    'uk' => 'Відкрийте форму з повідомлення ще раз.',
                ],
            ],
            FormPageText::UploadChoose => [
                [
                    'en' => 'Form page, shown on the hosted page and in the Telegram Mini App: the button that opens the file picker of a file field.',
                    'ru' => 'Форма, показывается на странице по ссылке и в Mini App Telegram: кнопка, открывающая выбор файла в поле для файлов.',
                    'uk' => 'Форма, показується на сторінці за посиланням і в Mini App Telegram: кнопка, що відкриває вибір файлу в полі для файлів.',
                ],
                ['en' => 'Choose a file', 'ru' => 'Выберите файл', 'uk' => 'Виберіть файл'],
            ],
            FormPageText::UploadRemove => [
                [
                    'en' => 'Form page: the button that removes a file from a file field before the form is sent.',
                    'ru' => 'Форма: кнопка, убирающая файл из поля для файлов до отправки формы.',
                    'uk' => 'Форма: кнопка, що прибирає файл із поля для файлів до надсилання форми.',
                ],
                ['en' => 'Remove', 'ru' => 'Убрать', 'uk' => 'Прибрати'],
            ],
            FormPageText::UploadInProgress => [
                [
                    'en' => 'Form page: said when the contact sends the form while a file is still uploading.',
                    'ru' => 'Форма: сообщение, если контакт отправляет форму, пока файл ещё загружается.',
                    'uk' => 'Форма: повідомлення, якщо контакт надсилає форму, поки файл ще завантажується.',
                ],
                ['en' => 'Wait for the files to finish uploading.', 'ru' => 'Дождитесь окончания загрузки файлов.', 'uk' => 'Дочекайтеся завершення завантаження файлів.'],
            ],
            FormPageText::UploadFailed => [
                [
                    'en' => 'Form page: said under a file field when a file could not be uploaded and the server gave no reason.',
                    'ru' => 'Форма: сообщение под полем для файлов, когда файл не удалось загрузить и сервер не назвал причину.',
                    'uk' => 'Форма: повідомлення під полем для файлів, коли файл не вдалося завантажити і сервер не назвав причину.',
                ],
                ['en' => 'The file could not be uploaded. Try again.', 'ru' => 'Не удалось загрузить файл. Попробуйте ещё раз.', 'uk' => 'Не вдалося завантажити файл. Спробуйте ще раз.'],
            ],
            FormPageText::UploadTooLarge => [
                [
                    'en' => 'Form page: said under a file field when the chosen file is larger than the field allows.',
                    'ru' => 'Форма: сообщение под полем для файлов, когда выбранный файл больше разрешённого.',
                    'uk' => 'Форма: повідомлення під полем для файлів, коли вибраний файл більший за дозволений.',
                ],
                ['en' => 'This file is too large.', 'ru' => 'Файл слишком большой.', 'uk' => 'Файл завеликий.'],
            ],
            FormPageText::UploadTooMany => [
                [
                    'en' => 'Form page: said under a file field when the contact picks more files than the field allows.',
                    'ru' => 'Форма: сообщение под полем для файлов, когда выбрано больше файлов, чем разрешено.',
                    'uk' => 'Форма: повідомлення під полем для файлів, коли вибрано більше файлів, ніж дозволено.',
                ],
                ['en' => 'You cannot add more files.', 'ru' => 'Больше файлов добавить нельзя.', 'uk' => 'Більше файлів додати не можна.'],
            ],
        };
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
            FormValidationMessage::FileType => [
                [
                    'en' => 'Form check: an uploaded file is not of a type the field accepts (judged by its content, not its name).',
                    'ru' => 'Проверка формы: загруженный файл не того типа, который принимает поле (тип определяется по содержимому, а не по имени).',
                    'uk' => 'Перевірка форми: завантажений файл не того типу, який приймає поле (тип визначається за вмістом, а не за назвою).',
                ],
                [
                    'en' => 'This file type is not accepted for ":attribute".',
                    'ru' => 'Файл этого типа не принимается в поле «:attribute».',
                    'uk' => 'Файл цього типу не приймається в полі «:attribute».',
                ],
            ],
            FormValidationMessage::FileTooLarge => [
                [
                    'en' => 'Form check: an uploaded file is larger than the field allows, or the files sent with one link add up to more than the platform allows.',
                    'ru' => 'Проверка формы: загруженный файл больше, чем разрешает поле, или файлы по одной ссылке в сумме превысили допустимое.',
                    'uk' => 'Перевірка форми: завантажений файл більший, ніж дозволяє поле, або файли за одним посиланням разом перевищили допустиме.',
                ],
                [
                    'en' => 'The file for ":attribute" is too large.',
                    'ru' => 'Файл для поля «:attribute» слишком большой.',
                    'uk' => 'Файл для поля «:attribute» занадто великий.',
                ],
            ],
            FormValidationMessage::FileTooMany => [
                [
                    'en' => 'Form check: more files are attached to a field than it allows (:max).',
                    'ru' => 'Проверка формы: к полю приложено больше файлов, чем оно разрешает (:max).',
                    'uk' => 'Перевірка форми: до поля додано більше файлів, ніж воно дозволяє (:max).',
                ],
                [
                    'en' => 'Too many files for ":attribute": at most :max.',
                    'ru' => 'Слишком много файлов в поле «:attribute»: не больше :max.',
                    'uk' => 'Забагато файлів у полі «:attribute»: не більше :max.',
                ],
            ],
            FormValidationMessage::FileNotFound => [
                [
                    'en' => 'Form check: an answer names an upload that is not this link\'s, was already used, or has expired.',
                    'ru' => 'Проверка формы: ответ ссылается на загрузку, которая не принадлежит этой ссылке, уже использована или истекла.',
                    'uk' => 'Перевірка форми: відповідь посилається на завантаження, яке не належить цьому посиланню, уже використане або прострочене.',
                ],
                [
                    'en' => 'A file for ":attribute" was not found or has expired. Please attach it again.',
                    'ru' => 'Файл для поля «:attribute» не найден или истёк. Прикрепите его ещё раз.',
                    'uk' => 'Файл для поля «:attribute» не знайдено або він прострочений. Прикріпіть його ще раз.',
                ],
            ],
        };
    }
}
