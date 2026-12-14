<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('urls', function (Blueprint $table) {
            // When another site that gives this price last recorded a change.
            $table->timestamp('source_updated_at')->nullable();
            // A very low price from another site, until a second check confirms it.
            $table->decimal('held_price', 12, 2)->nullable();
            $table->timestamp('held_price_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('urls', function (Blueprint $table) {
            $table->dropColumn(['source_updated_at', 'held_price', 'held_price_at']);
        });
    }
};
