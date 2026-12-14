<?php

use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! DB::table('settings')->where('group', 'app')->where('name', 'find_in_other_stores')->exists()) {
            $this->migrator->add('app.find_in_other_stores', false);
        }
    }

    public function down(): void
    {
        if (DB::table('settings')->where('group', 'app')->where('name', 'find_in_other_stores')->exists()) {
            $this->migrator->delete('app.find_in_other_stores');
        }
    }
};
