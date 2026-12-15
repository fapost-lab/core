<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Flow;

use App\Domains\Flow\Handlers\InputNodeHandler;
use App\Domains\Flow\Handlers\SendMessageNodeHandler;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Input and Send message nodes speak the staff member's language. A missing key is not an error anywhere: the
 * builder shows the key itself, so it is caught here.
 */
final class MessageNodeTranslationsTest extends TestCase
{
    private const array COMPONENTS = [
        'components/editor/FlowNodeCard.vue',
        'components/editor/FlowSendMessageCard.vue',
        'components/editor/config/StatePathPicker.vue',
        'components/editor/config/VariablePicker.vue',
        'components/editor/config/overrides/InputConfig.vue',
        'components/editor/config/overrides/KeyboardLayoutModal.vue',
        'components/editor/config/overrides/KeyboardListEditor.vue',
        'components/editor/config/overrides/QuickAddButtonsModal.vue',
        'components/editor/config/overrides/SendMessageConfig.vue',
        'components/editor/variables/GroupSelect.vue',
        'components/editor/variables/NameSelect.vue',
        'components/editor/variables/StorageRadio.vue',
        'components/editor/variables/VariableStorageEditor.vue',
        'components/media/MediaPicker.vue',
    ];

    /**
     * @return array<string, array{class-string, string}>
     */
    public static function handlerProvider(): array
    {
        return [
            'input'        => [InputNodeHandler::class, 'expected_type'],
            'send_message' => [SendMessageNodeHandler::class, 'content_type'],
        ];
    }

    public function test_every_key_the_components_use_exists_in_every_language(): void
    {
        foreach (self::COMPONENTS as $component) {
            $source = File::get(resource_path('js/builder/' . $component));
            preg_match_all("/'((?:nodes|node_card|keyboard_editor|variable_editor|pickers)\.[a-z_.]+)'/", $source, $matches);
            $this->assertNotEmpty($matches[1], $component);

            foreach (array_unique($matches[1]) as $key) {
                foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
                    $this->assertIsString(trans('builder.' . $key, [], $locale));
                    $this->assertTrue(trans()->hasForLocale('builder.' . $key, $locale), "{$component}: {$key} ({$locale})");
                }
            }
        }
    }

    #[DataProvider('handlerProvider')]
    public function test_the_schema_is_translated(string $handlerClass, string $optionsField): void
    {
        $handler = $this->app->make($handlerClass);

        $this->app->setLocale('en');
        $english = [$handler->label(), ...$this->labels($handler->configSchema())];

        foreach (['ru', 'uk'] as $locale) {
            $this->app->setLocale($locale);
            $schema     = $handler->configSchema();
            $translated = [$handler->label(), ...$this->labels($schema)];

            $this->assertCount(count($english), $translated);
            foreach ($translated as $index => $label) {
                $this->assertStringNotContainsString('builder.', $label);
                if ('ID' !== $label) {
                    $this->assertNotSame($english[$index], $label);
                }
            }

            foreach ($schema[$optionsField]['options'] as $value => $label) {
                $this->assertIsString($value);
                $this->assertStringNotContainsString('builder.', $label);
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $schema
     *
     * @return list<string>
     */
    private function labels(array $schema): array
    {
        $labels = [];
        array_walk_recursive($schema, static function (mixed $value, int|string $key) use (&$labels): void {
            if ('label' === $key && is_string($value)) {
                $labels[] = $value;
            }
        });

        return $labels;
    }
}
