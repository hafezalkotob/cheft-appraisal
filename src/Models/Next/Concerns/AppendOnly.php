<?php

namespace Cheft\Appraisal\Models\Next\Concerns;

use LogicException;

trait AppendOnly
{
    protected static function bootAppendOnly(): void
    {
        static::updating(function ($model): void {
            if ($model->isDirty()) {
                throw new LogicException('Recorded evidence is immutable; record a new operation instead.');
            }
        });
        static::deleting(fn () => throw new LogicException('Recorded evidence cannot be deleted.'));
    }
}
