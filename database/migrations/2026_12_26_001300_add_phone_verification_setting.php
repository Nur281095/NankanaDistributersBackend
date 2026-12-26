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
            ['key' => 'phone_verification_required'],
            ['value' => '0', 'type' => SettingType::Boolean],
        );

        app(SettingsService::class)->clearCache();
    }

    public function down(): void
    {
        Setting::query()->where('key', 'phone_verification_required')->delete();

        app(SettingsService::class)->clearCache();
    }
};
