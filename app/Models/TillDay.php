<?php
namespace App\Models;

use App\Enums\PostingCurrency;
use App\Models\Concerns\PostedRecord;
use App\Support\NativeTill;
use Brick\Math\BigInteger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TillDay extends Model
{
    use PostedRecord;

    public $timestamps = false;
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['opening_amount_minor' => 'integer', 'opening_zwg_minor' => 'integer'];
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
        return $this->expectedFor(PostingCurrency::USD);
    }

    public function tracksZwg(): bool
    {
        return $this->opening_zwg_minor !== null || $this->movements()->where('currency', PostingCurrency::ZWG->value)->exists();
    }

    public function expectedFor(PostingCurrency $currency): int
    {
        $opening = $currency === PostingCurrency::USD ? $this->opening_amount_minor : ($this->opening_zwg_minor ?? 0);
        $sum = $this->movements()->where('currency', $currency->value)->select(['amount_delta_minor', 'native_amount_delta_minor'])->toBase()
            ->cursor()->reduce(fn (BigInteger $total, object $row) => $total->plus(
                $currency === PostingCurrency::USD ? $row->amount_delta_minor : ($row->native_amount_delta_minor ?? throw new \LogicException('A ZiG cash entry must have a native amount.')),
            ), BigInteger::of($opening));

        return NativeTill::checkAmount($sum, 'counted_amount_minor');
    }
}
