<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->decimal('original_unit_price', 10, 2)->nullable();
            $table->decimal('unit_savings', 10, 2)->nullable();
            $table->unsignedBigInteger('offer_id_snapshot')->nullable();
            $table->string('offer_title_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn(['original_unit_price', 'unit_savings', 'offer_id_snapshot', 'offer_title_snapshot']);
        });
    }
};
