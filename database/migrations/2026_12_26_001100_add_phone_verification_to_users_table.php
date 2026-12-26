<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('phone_verified_at')->nullable();
            $table->enum('phone_verified_method', ['whatsapp', 'admin', 'existing'])->nullable();
        });

        DB::table('users')->update([
            'phone_verified_at' => now(),
            'phone_verified_method' => 'existing',
        ]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['phone_verified_at', 'phone_verified_method']);
        });
    }
};
