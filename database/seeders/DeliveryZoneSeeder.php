<?php

namespace Database\Seeders;

use App\Enums\SettingType;
use App\Models\DeliveryZone;
use App\Models\Setting;
use Illuminate\Database\Seeder;

class DeliveryZoneSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['nankana-city', 'Nankana Sahib City', null],
            ['shahkot-road', 'Shahkot Road', '5 Chak'],
            ['manawala-road', 'Manawala Road', 'Manawala'],
            ['mangtawala-road', 'Mangtawala Road', 'Mangtanwala'],
            ['buchaki', 'Buchaki', 'Buchaki'],
            ['warbuton', 'Warbuton', 'Warbuton'],
            ['mandi-buchyana', 'Mandi Buchyana', 'Mandi Buchyana'],
        ] as [$code, $name, $endpoint]) {
            DeliveryZone::query()->firstOrCreate(['code' => $code], ['name' => $name, 'endpoint_label' => $endpoint]);
        }
        Setting::query()->firstOrCreate(['key' => 'delivery_coverage_mode'], ['value' => 'disabled', 'type' => SettingType::String]);
        Setting::query()->firstOrCreate(['key' => 'delivery_coverage_ready'], ['value' => '0', 'type' => SettingType::Boolean]);
    }
}
