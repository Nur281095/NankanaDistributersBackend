<?php

use App\Enums\SettingType;
use App\Models\Setting;
use App\Services\SettingsService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->decimal('customer_price', 10, 2)->nullable();
            $table->decimal('customer_sale_price', 10, 2)->nullable();
        });

        Schema::table('offers', function (Blueprint $table): void {
            $table->string('audience', 20)->default('both');
        });

        // 0 = no markup: products without a customer price stay hidden from customers.
        Setting::query()->firstOrCreate(
            ['key' => 'customer_markup_percent'],
            ['value' => '0', 'type' => SettingType::String],
        );

        app(SettingsService::class)->clearCache();
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['customer_price', 'customer_sale_price']);
        });

        Schema::table('offers', function (Blueprint $table): void {
            $table->dropColumn('audience');
        });

        Setting::query()->where('key', 'customer_markup_percent')->delete();

        app(SettingsService::class)->clearCache();
    }
};
