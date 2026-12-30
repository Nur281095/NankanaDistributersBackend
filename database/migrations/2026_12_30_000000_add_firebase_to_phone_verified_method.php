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
            $table->enum('phone_verified_method', ['whatsapp', 'admin', 'existing', 'firebase'])->nullable()->change();
        });
    }

    public function down(): void
    {
        // The users stay verified; only the method is forgotten.
        DB::table('users')->where('phone_verified_method', 'firebase')->update(['phone_verified_method' => null]);

        Schema::table('users', function (Blueprint $table): void {
            $table->enum('phone_verified_method', ['whatsapp', 'admin', 'existing'])->nullable()->change();
        });
    }
};
