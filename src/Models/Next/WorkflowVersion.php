<?php

namespace Cheft\Appraisal\Models\Next;

use Cheft\Appraisal\Models\Next\Concerns\FrozenDefinition;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class WorkflowVersion extends Record
{
    use FrozenDefinition;

    protected $table = 'appraisal_workflow_versions';

    protected $attributes = ['state' => 'draft'];

    protected function casts(): array
    {
        return ['version_no' => 'integer', 'policy_snapshot' => 'array', 'published_at' => 'datetime'];
    }

    protected function definitionIsFrozen(): bool
    {
        return $this->getRawOriginal('state') === 'published' || $this->getRawOriginal('published_at') !== null;
    }

    protected static function booted(): void
    {
        self::saving(function (self $version): void {
            Validator::make($version->attributesToArray(), [
                'version_no' => ['required', 'integer', 'min:1'],
                'state' => ['required', Rule::in(['draft', 'published'])],
                'runtime_contract' => ['required', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]*\z/'],
                'policy_snapshot' => ['nullable', 'array'],
                'published_at' => ['required_if:state,published', 'nullable', 'date'],
            ])->validate();
            if ($version->state === 'draft' && $version->published_at !== null) {
                throw ValidationException::withMessages(['published_at' => 'A draft cannot have a publication timestamp.']);
            }
        });
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(WorkflowDefinition::class, 'workflow_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(WorkflowStep::class);
    }

    public function transitions(): HasMany
    {
        return $this->hasMany(WorkflowTransition::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(WorkflowRun::class);
    }
}
