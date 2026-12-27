<?php

use App\Enums\SettingType;
use App\Models\Setting;
use App\Services\SettingsService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Setting::query()->firstOrCreate(
            ['key' => 'points_signup_bonus'],
            ['value' => '50', 'type' => SettingType::Integer],
        );

        app(SettingsService::class)->clearCache();
    }

    public function down(): void
    {
        Setting::query()->where('key', 'points_signup_bonus')->delete();

        app(SettingsService::class)->clearCache();
    }
};
