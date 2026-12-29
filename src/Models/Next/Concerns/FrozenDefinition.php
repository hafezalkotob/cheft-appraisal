<?php

namespace Cheft\Appraisal\Models\Next\Concerns;

use LogicException;

trait FrozenDefinition
{
    protected static function bootFrozenDefinition(): void
    {
        static::saving(function ($model): void {
            $persisted = $model->persistedDefinition();
            if (($model->definitionIsFrozen() || $persisted?->definitionIsFrozen()) && (! $model->exists || $model->isDirty())) {
                throw new LogicException('Published definitions are immutable; create a new version.');
            }
        });
        static::deleting(function ($model): void {
            if ($model->definitionIsFrozen() || $model->persistedDefinition()?->definitionIsFrozen()) {
                throw new LogicException('Published definitions cannot be deleted.');
            }
        });
    }

    protected function persistedDefinition(): ?self
    {
        if (! $this->exists) {
            return null;
        }

        // Hydration only: do not refresh or save the caller and its dirty values.
        // A service lock is still needed to serialize publication with this write.
        return $this->newQueryWithoutScopes()->useWritePdo()
            ->whereKey($this->getRawOriginal($this->getKeyName()) ?? $this->getKey())->first();
    }

    abstract protected function definitionIsFrozen(): bool;
}
