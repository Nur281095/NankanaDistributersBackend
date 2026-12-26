<?php

namespace App\Enums;

enum CustomerArea: string
{
    case GuruBazar = 'guru-bazar';
    case RailwayRoad = 'railway-road';
    case ShahkotRoad = 'shahkot-road';
    case ManawalaRoad = 'manawala-road';
    case MangtawalaRoad = 'mangtawala-road';
    case Buchaki = 'buchaki';
    case HousingColony = 'housing-colony';
    case ShadbaghColony = 'shadbagh-colony';
    case GhosiaColony = 'ghosia-colony';
    case PuranaNankana = 'purana-nankana';
    case MainBazar = 'main-bazar';
    case Warbuton = 'warbuton';
    case MandiBuchyana = 'mandi-buchyana';

    public function label(): string
    {
        return match ($this) {
            self::GuruBazar => 'Guru Bazar',
            self::RailwayRoad => 'Railway Road',
            self::ShahkotRoad => 'Shahkot Road',
            self::ManawalaRoad => 'Manawala Road',
            self::MangtawalaRoad => 'Mangtawala Road',
            self::Buchaki => 'Buchaki',
            self::HousingColony => 'Housing Colony',
            self::ShadbaghColony => 'Shadbagh Colony',
            self::GhosiaColony => 'Ghosia Colony',
            self::PuranaNankana => 'Purana Nankana',
            self::MainBazar => 'Main Bazar',
            self::Warbuton => 'Warbuton',
            self::MandiBuchyana => 'Mandi Buchyana',
        };
    }
}
