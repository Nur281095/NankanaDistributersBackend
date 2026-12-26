<?php

use App\Enums\SettingType;
use App\Models\Setting;
use App\Services\SettingsService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    private const SETTINGS = [
        'points_enabled' => ['0', SettingType::Boolean],
        'points_rupees_per_point' => ['100', SettingType::Integer],
        'points_redeem_value' => ['1', SettingType::Integer],
        'points_min_redeem' => ['100', SettingType::Integer],
        'points_first_order_bonus' => ['50', SettingType::Integer],
        'points_bonus_min_order' => ['1000', SettingType::Integer],
    ];

    public function up(): void
    {
        foreach (self::SETTINGS as $key => [$value, $type]) {
            Setting::query()->firstOrCreate(['key' => $key], ['value' => $value, 'type' => $type]);
        }

        app(SettingsService::class)->clearCache();
    }

    public function down(): void
    {
        Setting::query()->whereIn('key', array_keys(self::SETTINGS))->delete();

        app(SettingsService::class)->clearCache();
    }
};
