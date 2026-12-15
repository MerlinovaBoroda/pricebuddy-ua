<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a price came from. Null is a price that PriceBuddy checked itself.
     */
    public function up(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            $table->string('source', 20)->nullable()->after('price_adjustments');
        });
    }

    public function down(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
