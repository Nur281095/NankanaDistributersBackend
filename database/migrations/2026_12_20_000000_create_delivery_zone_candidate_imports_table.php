<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OPTIONAL and additive. Keeps the source, licence and limitations of each
 * candidate import beside the zone, because delivery_zones has no column for
 * them. It changes nothing in delivery_zones. The importer works without it.
 *
 * Assumes delivery_zones.id is an unsigned big integer; change foreignId() if not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zone_candidate_imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_zone_id')->constrained('delivery_zones')->cascadeOnDelete();
            $table->string('zone_code');
            $table->string('dataset_version');
            $table->char('geometry_sha256', 64);
            $table->string('review_state');
            $table->json('sources');
            $table->json('limitations');
            $table->string('attribution');
            $table->timestamp('imported_at');

            $table->index(['delivery_zone_id', 'imported_at'], 'candidate_imports_zone_time_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_zone_candidate_imports');
    }
};
