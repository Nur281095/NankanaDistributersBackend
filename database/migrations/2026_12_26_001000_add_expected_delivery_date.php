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
        // No backfill: orders placed before this stay null.
        Schema::table('orders', function (Blueprint $table): void {
            $table->date('expected_delivery_date')->nullable();
        });

        Setting::query()->firstOrCreate(
            ['key' => 'delivery_cutoff_time'],
            ['value' => '16:00', 'type' => SettingType::String],
        );

        app(SettingsService::class)->clearCache();
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('expected_delivery_date');
        });

        Setting::query()->where('key', 'delivery_cutoff_time')->delete();

        app(SettingsService::class)->clearCache();
    }
};
