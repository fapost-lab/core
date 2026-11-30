<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domains\Flow\Services\TenantSettingsEditor;
use App\Domains\Tenancy\Settings\TenantSettings;

/**
 * The content languages a form's texts are written in: the tenant's base language first, then its other available
 * languages ({@see TenantSettingsEditor::withBase()}, as every screen offering the tenant's languages reads them).
 * The schema editor writes the base language; the other ones are translations.
 */
final readonly class FormContentLanguages
{
    public function __construct(private TenantSettings $settings)
    {
    }

    public function base(): string
    {
        return $this->settings->content_base_language;
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        $languages = TenantSettingsEditor::withBase($this->base(), $this->settings->available_languages);

        return [$this->base(), ...array_values(array_filter($languages, fn (string $code): bool => $code !== $this->base()))];
    }
}
