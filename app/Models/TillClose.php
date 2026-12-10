<?php

namespace App\Models;

use App\Models\Concerns\PostedRecord;
use Illuminate\Database\Eloquent\Model;

class TillClose extends Model
{
    use PostedRecord;

    public $timestamps = false;
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'counted_amount_minor' => 'integer', 'expected_amount_minor' => 'integer', 'variance_minor' => 'integer',
            'counted_zwg_minor' => 'integer', 'expected_zwg_minor' => 'integer', 'variance_zwg_minor' => 'integer',
            'combined_base_variance_minor' => 'integer', 'exchange_rate_snapshot' => 'array',
        ];
    }
}
