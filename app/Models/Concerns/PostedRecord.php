<?php

namespace App\Models\Concerns;

trait PostedRecord
{
    protected static function bootPostedRecord(): void
    {
        static::updating(fn () => throw new \LogicException('Posted records are immutable.'));
        static::deleting(fn () => throw new \LogicException('Posted records are immutable.'));
    }
}
