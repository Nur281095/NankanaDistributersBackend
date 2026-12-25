<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('endpoint_label')->nullable();
            $table->text('description')->nullable();
            $table->json('geometry')->nullable();
            $table->string('status')->default('draft')->index();
            $table->unsignedInteger('priority')->default(100);
            $table->unsignedInteger('geometry_version')->default(0);
            $table->foreignId('reviewed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('customer_addresses', function (Blueprint $table) {
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->decimal('gps_accuracy_m', 8, 2)->nullable();
            $table->timestamp('location_captured_at')->nullable();
            $table->timestamp('location_saved_at')->nullable();
            $table->unsignedInteger('location_revision')->default(0);
            $table->string('landmark')->nullable();
        });

        Schema::create('delivery_coverage_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_address_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('location_revision');
            $table->decimal('latitude', 9, 6);
            $table->decimal('longitude', 9, 6);
            $table->decimal('gps_accuracy_m', 8, 2)->nullable();
            $table->timestamp('location_captured_at')->nullable();
            $table->timestamp('location_saved_at')->nullable();
            $table->string('shop_name');
            $table->string('contact_name');
            $table->string('phone', 20);
            $table->string('address', 500);
            $table->string('city', 100)->nullable();
            $table->string('area', 100)->nullable();
            $table->string('landmark')->nullable();
            $table->string('customer_note', 500)->nullable();
            $table->string('coverage_reason');
            $table->string('status')->default('pending');
            $table->foreignId('reviewed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->foreignId('superseded_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('superseded_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['customer_address_id', 'location_revision'], 'coverage_address_revision_unique');
            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_coverage_requests');
        Schema::table('customer_addresses', function (Blueprint $table) {
            $table->dropColumn(['latitude', 'longitude', 'gps_accuracy_m', 'location_captured_at', 'location_saved_at', 'location_revision', 'landmark']);
        });
        Schema::dropIfExists('delivery_zones');
    }
};
