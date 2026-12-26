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
            $table->timestamp('offer_notifications_opted_in_at')->nullable();
        });

        Schema::table('offers', function (Blueprint $table): void {
            $table->timestamp('announcement_started_at')->nullable();
            $table->unsignedBigInteger('announcement_cursor')->default(0);
            $table->timestamp('announced_at')->nullable();
        });

        Schema::table('app_notifications', function (Blueprint $table): void {
            $table->foreignId('announced_offer_id')->nullable()->constrained('offers')->nullOnDelete();
            $table->unique(['announced_offer_id', 'user_id'], 'offer_announcement_customer_unique');
        });

        // Rollout starts with new activations, including previously scheduled offers.
        $today = now('Asia/Karachi')->toDateString();
        DB::table('offers')->whereNull('deleted_at')->where('status', 'active')
            ->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)
            ->update(['announced_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('app_notifications', function (Blueprint $table): void {
            $table->dropForeign(['announced_offer_id']);
            $table->dropUnique('offer_announcement_customer_unique');
            $table->dropColumn('announced_offer_id');
        });

        Schema::table('offers', function (Blueprint $table): void {
            $table->dropColumn(['announcement_started_at', 'announcement_cursor', 'announced_at']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('offer_notifications_opted_in_at');
        });
    }
};
