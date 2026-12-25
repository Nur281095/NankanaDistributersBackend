<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryCoverageRequest extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'superseded_at' => 'datetime'];
    }
}
