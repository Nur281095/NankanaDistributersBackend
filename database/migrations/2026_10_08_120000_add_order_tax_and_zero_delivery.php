<?php

use App\Enums\SettingType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->decimal('tax_percent', 5, 2)->default(0)->after('discount_amount');
            $table->decimal('tax_amount', 10, 2)->default(0)->after('tax_percent');
        });

        DB::table('settings')->updateOrInsert(
            ['key' => 'tax_percent'],
            [
                'value' => '0.50',
                'type' => SettingType::String->value,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        DB::table('settings')
            ->where('key', 'delivery_charges')
            ->update([
                'value' => '0',
                'updated_at' => now(),
            ]);

        Cache::forget('app.public_settings');
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['tax_percent', 'tax_amount']);
        });

        DB::table('settings')->where('key', 'tax_percent')->delete();

        DB::table('settings')
            ->where('key', 'delivery_charges')
            ->update([
                'value' => '150',
                'updated_at' => now(),
            ]);

        Cache::forget('app.public_settings');
    }
};
