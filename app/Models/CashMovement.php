<?php
namespace App\Models;

use App\Models\Concerns\PostedRecord;
use Illuminate\Database\Eloquent\Model;

class CashMovement extends Model
{
    use PostedRecord;

    public $timestamps = false;
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount_delta_minor' => 'integer', 'native_amount_delta_minor' => 'integer', 'exchange_rate_snapshot' => 'array'];
    }
}
