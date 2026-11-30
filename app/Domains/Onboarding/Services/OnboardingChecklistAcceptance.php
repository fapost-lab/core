<?php

declare(strict_types=1);

namespace App\Domains\Onboarding\Services;

use App\Domains\Onboarding\Settings\OnboardingChecklistSettings;

/**
 * Reads and writes which setup steps the tenant accepted through the checklist's "Accept all". Touches only its own
 * settings group, never the wizard's state. Every call builds a fresh settings instance, so it always answers for the
 * tenant of the moment.
 */
final readonly class OnboardingChecklistAcceptance
{
    /**
     * @return list<string>
     */
    public function accepted(): array
    {
        return array_values((new OnboardingChecklistSettings())->accepted_steps);
    }

    /**
     * @param  list<string>  $keys
     */
    public function accept(array $keys): void
    {
        $settings = new OnboardingChecklistSettings();

        $settings->accepted_steps = array_values(array_unique([...array_values($settings->accepted_steps), ...$keys]));
        $settings->save();
    }

    public function forget(): void
    {
        $settings                 = new OnboardingChecklistSettings();
        $settings->accepted_steps = [];
        $settings->save();
    }
}
