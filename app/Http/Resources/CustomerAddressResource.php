<?php

namespace App\Http\Resources;

use App\Models\CustomerAddress;
use App\Services\DeliveryCoverageService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CustomerAddress */
class CustomerAddressResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'location' => [
                'latitude' => $this->latitude,
                'longitude' => $this->longitude,
                'gps_accuracy_m' => $this->gps_accuracy_m,
                'captured_at' => $this->location_captured_at,
                'saved_at' => $this->location_saved_at,
                'landmark' => $this->landmark,
                'location_revision' => $this->location_revision,
                'coverage' => app(DeliveryCoverageService::class)->forAddress($this->resource),
            ],
            'id' => $this->id,
            'label' => $this->label,
            'name' => $this->name,
            'phone' => $this->phone,
            'address' => $this->address,
            'city' => $this->city,
            'area' => $this->area,
            'is_default' => $this->is_default,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
