<?php

use App\Enums\HomeSectionType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Keep the first carousel as the tall top slider. Later carousels become
     * the shorter bottom slider so the app can size them independently.
     */
    public function up(): void
    {
        $sliderIds = DB::table('home_sections')
            ->where('type', HomeSectionType::Slider->value)
            ->whereNull('deleted_at')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('id');

        if ($sliderIds->count() < 2) {
            return;
        }

        DB::table('home_sections')
            ->whereIn('id', $sliderIds->slice(1)->all())
            ->update(['type' => HomeSectionType::PromoSlider->value]);
    }

    public function down(): void
    {
        DB::table('home_sections')
            ->where('type', HomeSectionType::PromoSlider->value)
            ->update(['type' => HomeSectionType::Slider->value]);
    }
};
