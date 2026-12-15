<?php

namespace Tests\Feature\Migrations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EnableBadsellerProviderTest extends TestCase
{
    use RefreshDatabase;

    private function services(): array
    {
        return json_decode((string) DB::table('settings')->where('group', 'app')->where('name', 'integrated_services')->value('payload'), true);
    }

    private function store(mixed $services): void
    {
        DB::table('settings')->where('group', 'app')->where('name', 'integrated_services')->update(['payload' => json_encode($services)]);
    }

    private function migration(): object
    {
        return require database_path('settings/2026_12_14_100000_enable_badseller_provider.php');
    }

    /**
     * Once the user saves an integration, the setting is a JSON object, and the settings
     * repository gives it to the migration as an object.
     */
    public function test_saved_integrations_are_kept_and_the_provider_is_turned_on(): void
    {
        $this->store(['ai' => ['enabled' => true, 'provider' => 'gemini'], 'scraper_providers' => ['scrapingant' => ['enabled' => false]]]);

        $this->migration()->up();

        $services = $this->services();
        $this->assertTrue($services['scraper_providers']['badseller']['enabled']);
        $this->assertFalse($services['scraper_providers']['scrapingant']['enabled']);
        $this->assertSame('gemini', $services['ai']['provider']);
    }

    public function test_a_provider_the_user_turned_off_stays_off(): void
    {
        $this->store(['scraper_providers' => ['badseller' => ['enabled' => false]]]);

        $this->migration()->up();

        $this->assertFalse($this->services()['scraper_providers']['badseller']['enabled']);
    }

    public function test_an_empty_setting_works_and_can_be_undone(): void
    {
        $this->store([]);

        $this->migration()->up();
        $this->assertTrue($this->services()['scraper_providers']['badseller']['enabled']);

        $this->migration()->down();
        $this->assertArrayNotHasKey('badseller', $this->services()['scraper_providers']);
    }
}
