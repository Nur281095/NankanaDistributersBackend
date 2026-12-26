<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rewards', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('image')->nullable();
            $table->unsignedInteger('points');
            $table->decimal('cost_price', 10, 2)->default(0);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('reward_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            // No foreign key: history keeps the order id after the order is deleted.
            $table->unsignedBigInteger('order_id')->index();
            $table->foreignId('reward_id')->nullable()->constrained()->nullOnDelete();
            // The product whose stock the gift took, even if the reward is changed later.
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('type', 20);
            $table->unsignedInteger('points');
            $table->string('reward_name')->nullable();
            $table->string('status', 20);
            $table->timestamps();
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedInteger('points_redeemed')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('points_redeemed');
        });

        Schema::dropIfExists('reward_redemptions');
        Schema::dropIfExists('rewards');
    }
};
