<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listing_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->text('url');
            $table->string('url_normalized', 255);
            $table->text('title');
            $table->decimal('price', 12, 2)->nullable();
            $table->char('currency', 3)->nullable();
            $table->string('status', 16)->index();
            $table->string('reason', 32)->nullable();
            $table->timestamps();

            $table->unique(['product_id', 'url_normalized']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_suggestions');
    }
};
