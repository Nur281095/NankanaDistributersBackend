<?php

namespace App\Http\Resources;

use App\Models\PointTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PointTransaction */
class LoyaltyHistoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'type' => $this->type->value,
            'points' => $this->points,
            'note' => $this->note,
            // Null when there is no order, or it was deleted; the note still names it.
            'order_number' => $this->order?->order_number,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
