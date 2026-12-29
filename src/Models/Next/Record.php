<?php

namespace Cheft\Appraisal\Models\Next;

use Cheft\Appraisal\Persistence\DocumentVocabulary;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

abstract class Record extends Model
{
    protected $guarded = ['id'];

    protected static function boot(): void
    {
        parent::boot();
        static::saving(function (self $model): void {
            foreach (DocumentVocabulary::COLUMNS[$model->getTable()] ?? [] as $column => $allowed) {
                $model->requireValue($column, $allowed);
            }
            $model->validateRecord();
        });
    }

    protected function validateRecord(): void {}

    protected function requireValue(string $attribute, array $allowed): void
    {
        if (! in_array($this->getAttribute($attribute), $allowed, true)) {
            throw new InvalidArgumentException('Invalid '.$attribute.' for '.static::class);
        }
    }
}
