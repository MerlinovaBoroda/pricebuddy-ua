<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * The provider is free and needs no key, so the Rozetka store works without a setup step.
 *
 * The settings repository decodes a saved JSON object as an object, not an array, so
 * the value is turned into an array first. A fresh install stores an empty array.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->update('app.integrated_services', function (mixed $services): array {
            $services = self::toArray($services);

            if (data_get($services, 'scraper_providers.badseller.enabled') === null) {
                data_set($services, 'scraper_providers.badseller.enabled', true);
            }

            return $services;
        });
    }

    public function down(): void
    {
        $this->migrator->update('app.integrated_services', function (mixed $services): array {
            $services = self::toArray($services);
            unset($services['scraper_providers']['badseller']);

            return $services;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function toArray(mixed $value): array
    {
        return (array) json_decode((string) json_encode($value ?? []), true);
    }
};
