<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class () extends SettingsMigration {
    /**
     * No tenant has accepted its setup checklist yet: every open step keeps showing until an administrator accepts it.
     *
     * @throws Spatie\LaravelSettings\Exceptions\SettingAlreadyExists
     */
    public function up(): void
    {
        $this->migrator->add('onboarding_checklist.accepted_steps', []);
    }
};
