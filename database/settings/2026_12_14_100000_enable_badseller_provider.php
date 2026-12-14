<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * The provider is free and needs no key, so the Rozetka store works without a setup step.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->update('app.integrated_services', function (?array $services): array {
            $services ??= [];

            if (data_get($services, 'scraper_providers.badseller.enabled') === null) {
                data_set($services, 'scraper_providers.badseller.enabled', true);
            }

            return $services;
        });
    }

    public function down(): void
    {
        $this->migrator->update('app.integrated_services', function (?array $services): array {
            $services ??= [];
            unset($services['scraper_providers']['badseller']);

            return $services;
        });
    }
};
