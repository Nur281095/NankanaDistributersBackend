<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryZone extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['geometry' => 'array', 'draft_geometry' => 'array', 'reviewed_at' => 'datetime', 'geometry_version' => 'integer', 'draft_version' => 'integer'];
    }
}
