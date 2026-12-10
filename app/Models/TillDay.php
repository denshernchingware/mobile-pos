<?php
namespace App\Models;

use App\Models\Concerns\PostedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TillDay extends Model
{
    use PostedRecord;

    public $timestamps = false;
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['opening_amount_minor' => 'integer'];
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    public function close(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(TillClose::class);
    }

    public function expectedMinor(): int
    {
        return $this->opening_amount_minor + (int) $this->movements()->sum('amount_delta_minor');
    }
}
