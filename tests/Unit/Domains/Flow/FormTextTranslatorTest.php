<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Flow;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Flow\Contracts\AssistantTranslationRepositoryInterface;
use App\Domains\Flow\Contracts\ContentTranslatorInterface;
use App\Domains\Flow\Contracts\SystemTranslationCatalogInterface;
use App\Domains\Flow\Contracts\TenantTranslationRepositoryInterface;
use App\Domains\Flow\Translations\FormTextTranslator;
use App\Domains\Forms\Models\FormVersion;
use App\Domains\Forms\Validation\FormAnswerValidator;
use App\Domains\Forms\Validation\FormValidationMessage;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Settings\TenantSettings;
use App\Domains\Tenancy\ValueObjects\RuntimeTenant;
use App\Infrastructure\Flow\CachedContentTranslator;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Mockery;
use ReflectionClass;
use Tests\TestCase;

/**
 * The runtime's side of the Forms text port: an author's text picked for the contact's language as the renderer picks
 * it, and the check's messages read through the content translator chain under `forms.validation.*`.
 */
final class FormTextTranslatorTest extends TestCase
{
    public function test_every_validation_message_has_a_default_in_each_platform_language(): void
    {
        $catalog = $this->app->make(SystemTranslationCatalogInterface::class);

        foreach (FormValidationMessage::cases() as $message) {
            $entry = $catalog->find($message->value);

            $this->assertNotNull($entry, $message->value);
            $this->assertSame('forms', $entry->group);

            foreach (['en', 'ru', 'uk'] as $language) {
                $this->assertStringContainsString(':attribute', (string)$entry->default($language), "{$message->value} {$language}");
                $this->assertNotSame('', $entry->getDescription($language));
            }
        }
    }

    public function test_a_text_is_the_contacts_language_then_the_base_then_the_first_by_code(): void
    {
        $texts = $this->translator(base: 'uk')->forLanguage('ru');

        $this->assertSame('Имя', $texts->text(['en' => 'Name', 'ru' => 'Имя', 'uk' => 'Ім\'я']));
        $this->assertSame('Ім\'я', $texts->text(['en' => 'Name', 'ru' => ' ', 'uk' => 'Ім\'я']));
        $this->assertSame('Name', $texts->text(['pl' => 'Imię', 'en' => 'Name']));
        $this->assertSame('Plain', $texts->text('Plain'));
        $this->assertSame('', $texts->text(['ru' => '']));
        $this->assertSame('', $texts->text(null));
    }

    public function test_a_message_comes_through_the_content_translator_in_the_contacts_language(): void
    {
        $texts = $this->translator(
            base: 'en',
            translations: ['ru' => [FormValidationMessage::Required->value => 'Нужно заполнить «:attribute»']],
        )->forLanguage('ru');

        $this->assertSame('Нужно заполнить «:attribute»', $texts->message(FormValidationMessage::Required));
    }

    public function test_a_tenant_override_beats_the_catalog_default_through_the_real_chain(): void
    {
        $settings                        = (new ReflectionClass(TenantSettings::class))->newInstanceWithoutConstructor();
        $settings->content_base_language = 'en';

        $tenantTranslations = Mockery::mock(TenantTranslationRepositoryInterface::class);
        $tenantTranslations->shouldReceive('getAllForLanguage')->with('tenant-1', 'ru')
            ->andReturn([FormValidationMessage::Required->value => 'Без «:attribute» никак']);
        $tenantTranslations->shouldReceive('getAllForLanguage')->with('tenant-1', 'en')->andReturn([]);

        $tenantContext = Mockery::mock(TenantContextInterface::class);
        $tenantContext->shouldReceive('get')->andReturn(new RuntimeTenant(id: 'tenant-1', schemaName: 'tenant_1'));
        $assistantContext = Mockery::mock(CurrentAssistantInterface::class);
        $assistantContext->shouldReceive('isResolved')->andReturn(false);

        $chain = new CachedContentTranslator(
            $tenantTranslations,
            Mockery::mock(AssistantTranslationRepositoryInterface::class),
            $settings,
            new CacheRepository(new ArrayStore()),
            $tenantContext,
            $assistantContext,
            $this->app->make(SystemTranslationCatalogInterface::class),
        );

        $texts = (new FormTextTranslator($chain, $settings))->forLanguage('ru');

        $this->assertSame('Без «:attribute» никак', $texts->message(FormValidationMessage::Required));
        $this->assertSame('Отметьте «:attribute».', $texts->message(FormValidationMessage::Accepted));
    }

    public function test_a_check_in_russian_gives_only_russian_messages_with_russian_labels(): void
    {
        $fields = [
            ['id' => 'name', 'type' => 'text', 'required' => true, 'label' => ['en' => 'Name', 'ru' => 'Имя']],
            ['id' => 'code', 'type' => 'text', 'label' => ['en' => 'Code', 'ru' => 'Код'], 'validation' => ['min_length' => 4]],
            ['id' => 'age', 'type' => 'number', 'label' => ['en' => 'Age', 'ru' => 'Возраст'], 'validation' => ['integer_only' => true, 'max' => 99]],
            ['id' => 'mail', 'type' => 'email', 'label' => ['ru' => 'Почта']],
            ['id' => 'tel', 'type' => 'phone', 'label' => ['ru' => 'Телефон']],
            ['id' => 'born', 'type' => 'date', 'label' => ['ru' => 'Дата рождения']],
            ['id' => 'team', 'type' => 'select', 'label' => ['ru' => 'Отдел'], 'options' => [['value' => 'o_hr', 'label' => ['ru' => 'Кадры']]]],
            ['id' => 'terms', 'type' => 'checkbox', 'required' => true, 'label' => ['ru' => 'Согласие']],
        ];

        $result = $this->app->make(FormAnswerValidator::class)->validate(
            new FormVersion(['version' => 1, 'schema' => ['fields' => $fields]]),
            ['code' => 'ab', 'age' => '120', 'mail' => 'x@', 'tel' => '+1 23', 'born' => '30.02.2026', 'team' => 'Кадры'],
            $this->translator(base: 'en')->forLanguage('ru'),
        );

        $this->assertSame([
            'name'  => ['Заполните поле «Имя».'],
            'code'  => ['Поле «Код» слишком короткое: минимальная длина — 4.'],
            'age'   => ['Значение поля «Возраст» должно быть не больше 99.'],
            'mail'  => ['В поле «Почта» должен быть корректный адрес электронной почты.'],
            'tel'   => ['В поле «Телефон» должен быть корректный номер телефона.'],
            'born'  => ['В поле «Дата рождения» должна быть корректная дата.'],
            'team'  => ['Выберите один из вариантов в поле «Отдел».'],
            'terms' => ['Отметьте «Согласие».'],
        ], $result->errors());
    }

    /**
     * A translator whose overrides are `$translations` and whose fallback is the real catalog's default.
     *
     * @param  array<string, array<string, string>>  $translations  language => key => text
     */
    private function translator(string $base, array $translations = []): FormTextTranslator
    {
        $catalog = $this->app->make(SystemTranslationCatalogInterface::class);

        $settings                        = (new ReflectionClass(TenantSettings::class))->newInstanceWithoutConstructor();
        $settings->content_base_language = $base;

        $translator = new readonly class ($catalog, $translations) implements ContentTranslatorInterface {
            /**
             * @param  array<string, array<string, string>>  $translations
             */
            public function __construct(private SystemTranslationCatalogInterface $catalog, private array $translations)
            {
            }

            public function translate(string $key, string $language): string
            {
                return $this->translations[$language][$key] ?? $this->catalog->find($key)?->default($language) ?? $key;
            }

            public function resolveField(array|string $content, string $language): string
            {
                return is_string($content) ? $content : '';
            }

            public function invalidate(string $tenantId, string $language): void
            {
            }

            public function invalidateAssistant(string $assistantId, string $language): void
            {
            }
        };

        return new FormTextTranslator($translator, $settings);
    }
}
