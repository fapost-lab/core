<?php

declare(strict_types=1);

namespace App\Domains\Onboarding\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Which setup steps an administrator accepted for the whole tenant with the checklist's "Accept all".
 *
 * A group of its own, apart from {@see OnboardingSettings}, for the reason {@see OnboardingAnnouncementSettings} gives:
 * spatie saves every property of a class, so a second writer of the wizard's state could save a stale `state` over a
 * restart. Written only by {@see \App\Domains\Onboarding\Services\OnboardingChecklistAcceptance} and cleared when the
 * wizard starts. Built fresh for every read and write, like the wizard's state.
 *
 * No default, for the reason {@see OnboardingSettings} gives: a tenant the settings migrations have not reached must
 * fail on load, not read as "nothing accepted yet".
 */
final class OnboardingChecklistSettings extends Settings
{
    /**
     * Keys of the steps that were registered when an administrator accepted the checklist. Only an optional step among
     * them stops keeping the checklist open.
     *
     * @var list<string>
     */
    public array $accepted_steps;

    public static function group(): string
    {
        return 'onboarding_checklist';
    }
}
