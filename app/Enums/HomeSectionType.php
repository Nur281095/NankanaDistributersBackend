<?php

namespace App\Enums;

enum HomeSectionType: string
{
    case ProductCollection = 'product_collection';
    case Slider = 'slider';
    case PromoSlider = 'promo_slider';
    case Banner = 'banner';
}
