<?php

use App\Enums\HomeLinkType;
use App\Enums\HomeSectionType;
use App\Models\HomeSection;
use App\Services\PromoSliderService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('converts a single promo banner into the first promo slider slide', function (): void {
    $section = HomeSection::query()->create([
        'type' => HomeSectionType::Banner,
        'title' => 'Weekend offers',
        'subtitle' => 'Save on your shop essentials',
        'sort_order' => 10,
        'is_active' => true,
    ]);

    $section->banner()->create([
        'image' => 'marketing/home/banners/weekend-offers.jpg',
        'title' => 'Weekend offers',
        'link_type' => HomeLinkType::Url,
        'link_value' => 'https://example.test/offers',
        'is_active' => true,
    ]);

    $converted = app(PromoSliderService::class)->convertBanner($section);

    expect($converted->type)->toBe(HomeSectionType::PromoSlider)
        ->and($converted->slider)->not->toBeNull()
        ->and($converted->slider->autoplay)->toBeTrue()
        ->and($converted->slider->interval_ms)->toBe(4000)
        ->and($converted->slider->slides)->toHaveCount(1);

    $slide = $converted->slider->slides->first();

    expect($slide->image)->toBe('marketing/home/banners/weekend-offers.jpg')
        ->and($slide->title)->toBe('Weekend offers')
        ->and($slide->subtitle)->toBe('Save on your shop essentials')
        ->and($slide->link_type)->toBe(HomeLinkType::Url)
        ->and($slide->link_value)->toBe('https://example.test/offers')
        ->and($slide->is_active)->toBeTrue();

    $this->getJson('/api/v1/home')
        ->assertOk()
        ->assertJsonFragment([
            'type' => HomeSectionType::PromoSlider->value,
            'title' => 'Weekend offers',
            'image' => 'marketing/home/banners/weekend-offers.jpg',
        ]);
});
