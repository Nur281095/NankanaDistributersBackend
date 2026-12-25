<?php

use App\Enums\SettingType;
use App\Models\Setting;
use App\Services\SettingsService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SETTINGS = [
        'customer_min_order_amount',
        'customer_delivery_charges',
        'customer_cod_max_amount',
    ];

    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('account_type', 20)->nullable()->default('shop');
            $table->decimal('delivery_latitude', 10, 7)->nullable();
            $table->decimal('delivery_longitude', 10, 7)->nullable();
        });

        foreach (self::SETTINGS as $key) {
            Setting::query()->firstOrCreate(
                ['key' => $key],
                ['value' => '0', 'type' => SettingType::Integer],
            );
        }

        app(SettingsService::class)->clearCache();
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['account_type', 'delivery_latitude', 'delivery_longitude']);
        });

        Setting::query()->whereIn('key', self::SETTINGS)->delete();

        app(SettingsService::class)->clearCache();
    }
};
