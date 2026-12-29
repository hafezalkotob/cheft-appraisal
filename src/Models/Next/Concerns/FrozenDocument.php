<?php

namespace Cheft\Appraisal\Models\Next\Concerns;

use LogicException;

trait FrozenDocument
{
    protected static function bootFrozenDocument(): void
    {
        static::updating(function ($model): void {
            $persisted = $model->persistedDocument();
            $frozen = $model->documentIsFrozen() || $persisted?->documentIsFrozen();
            if ($frozen && array_diff(array_keys($model->getDirty()), ($persisted ?? $model)->mutableAfterFreeze())) {
                throw new LogicException('Final document content is immutable; create a new version.');
            }
        });
        static::deleting(function ($model): void {
            if ($model->documentIsFrozen() || $model->persistedDocument()?->documentIsFrozen()) {
                throw new LogicException('Final documents cannot be deleted.');
            }
        });
    }

    protected function persistedDocument(): ?self
    {
        if (! $this->exists) {
            return null;
        }

        // Hydration does not invoke saving/updating hooks or replace dirty data.
        // The finalization service must still lock against concurrent writes.
        return $this->newQueryWithoutScopes()->useWritePdo()
            ->whereKey($this->getRawOriginal($this->getKeyName()) ?? $this->getKey())->first();
    }

    protected function documentIsFrozen(): bool
    {
        return in_array($this->getRawOriginal($this->immutableStateColumn()), $this->immutableStates(), true);
    }

    protected function immutableStateColumn(): string
    {
        return 'state';
    }

    protected function mutableAfterFreeze(): array
    {
        return ['updated_at'];
    }

    abstract protected function immutableStates(): array;
}
