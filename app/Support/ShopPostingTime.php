<?php
namespace App\Support;

use App\Models\ShopSetting;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class ShopPostingTime
{
    public static function fromLocal(string $local, ShopSetting $settings): CarbonImmutable
    {
        if (!$settings->currency || !$settings->timezone) {
            throw ValidationException::withMessages(['local_time' => 'Configure Shop Settings before making this entry.']);
        }
        $when = CarbonImmutable::createFromFormat('!Y-m-d H:i', $local, $settings->timezone);
        if ($when->format('Y-m-d H:i') !== $local || $when->isFuture()) {
            throw ValidationException::withMessages(['local_time' => 'Enter a valid shop-local time that is not in the future.']);
        }

        return $when;
    }
}
