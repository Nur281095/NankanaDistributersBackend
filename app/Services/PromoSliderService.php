<?php

namespace App\Services;

use App\Enums\HomeSectionType;
use App\Models\HomeSection;
use Illuminate\Support\Facades\DB;
use LogicException;

class PromoSliderService
{
    /**
     * Convert a legacy one-image banner into a promo slider. The existing
     * banner record is deliberately retained so it continues to own the
     * uploaded media path; the newly-created slide reuses that same image.
     */
    public function convertBanner(HomeSection $section): HomeSection
    {
        if ($section->type !== HomeSectionType::Banner) {
            throw new LogicException('Only a single promo banner can be converted to a promo slider.');
        }

        return DB::transaction(function () use ($section): HomeSection {
            $section->loadMissing('banner');
            $banner = $section->banner;

            if ($banner === null || blank($banner->image)) {
                throw new LogicException('This banner has no image to convert into a promo slide.');
            }

            $section->update(['type' => HomeSectionType::PromoSlider]);

            $slider = $section->slider()->firstOrCreate([], [
                'autoplay' => true,
                'interval_ms' => 4000,
            ]);

            $slider->slides()->create([
                'image' => $banner->image,
                'title' => $banner->title,
                'subtitle' => $section->subtitle,
                'link_type' => $banner->link_type,
                'link_value' => $banner->link_value,
                'sort_order' => 0,
                'is_active' => $banner->is_active,
            ]);

            $section->refresh();

            return $section->load(['slider.slides']);
        });
    }
}
