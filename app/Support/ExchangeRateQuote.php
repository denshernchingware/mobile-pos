<?php

namespace App\Support;

use App\Enums\PostingCurrency;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

final readonly class ExchangeRateQuote
{
    public const ROUNDING = 'HALF_UP';

    public function __construct(
        public PostingCurrency $currency,
        public string $quotePerBase,
        public ?int $exchangeRateId,
        public ?string $effectiveDate,
        public ?int $version,
    ) {}

    // Convert each total once; positive and negative ties round away from zero.
    public function toBaseMinor(int $amountMinor): int
    {
        $amount = BigDecimal::of($amountMinor)->withPointMovedLeft($this->currency->minorUnitScale())
            ->withPointMovedRight(PostingCurrency::BASE->minorUnitScale())
            ->dividedBy($this->quotePerBase, 0, RoundingMode::HalfUp);

        return $this->checkedMinor($amount);
    }

    public function fromBaseMinor(int $amountMinor): int
    {
        $amount = BigDecimal::of($amountMinor)->withPointMovedLeft(PostingCurrency::BASE->minorUnitScale())
            ->multipliedBy($this->quotePerBase)->withPointMovedRight($this->currency->minorUnitScale())
            ->toScale(0, RoundingMode::HalfUp);

        return $this->checkedMinor($amount);
    }

    public function snapshot(): array
    {
        return [
            'currency' => $this->currency->value, 'base_currency' => PostingCurrency::BASE->value,
            'exchange_rate_id' => $this->exchangeRateId, 'quote_per_base' => $this->quotePerBase,
            'effective_date' => $this->effectiveDate, 'version' => $this->version, 'rounding' => self::ROUNDING,
        ];
    }

    private function checkedMinor(BigDecimal $amount): int
    {
        if ($amount->isLessThan(PHP_INT_MIN) || $amount->isGreaterThan(PHP_INT_MAX)) {
            throw ValidationException::withMessages(['amount_minor' => 'Converted amount exceeds the supported range.']);
        }

        return $amount->toInt();
    }
}
