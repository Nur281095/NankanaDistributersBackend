<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('is_on_sale')->default(false)->after('sale_price');
            $table->boolean('is_new_arrival')->default(false)->after('is_featured');
            $table->index(['status', 'is_on_sale']);
            $table->index(['status', 'is_new_arrival']);
        });

        DB::table('products')
            ->whereNotNull('sale_price')
            ->whereColumn('sale_price', '<', 'regular_price')
            ->update(['is_on_sale' => true]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex(['status', 'is_on_sale']);
            $table->dropIndex(['status', 'is_new_arrival']);
            $table->dropColumn(['is_on_sale', 'is_new_arrival']);
        });
    }
};
