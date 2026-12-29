<?php

namespace Cheft\Appraisal\Models\Next;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class WorkflowDefinition extends Record
{
    protected $table = 'appraisal_workflows';

    protected static function booted(): void
    {
        self::saving(function (self $workflow): void {
            Validator::make($workflow->attributesToArray(), [
                'code' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_.-]*\z/'],
                'name' => ['required', 'string', 'max:200'],
            ])->validate();
            if ($workflow->exists && $workflow->isDirty('code') && $workflow->versions()->exists()) {
                throw ValidationException::withMessages(['code' => 'The identity of a versioned workflow cannot change.']);
            }
            if ($workflow->active_version_id !== null) {
                $version = $workflow->activeVersion()->first();
                if (! $version || (int) $version->workflow_id !== (int) $workflow->id || $version->state !== 'published' || $version->published_at === null) {
                    throw ValidationException::withMessages(['active_version_id' => 'The active version must be a published version of this workflow.']);
                }
            }
        });
    }

    public function versions(): HasMany
    {
        return $this->hasMany(WorkflowVersion::class, 'workflow_id')->orderBy('version_no');
    }

    public function activeVersion(): BelongsTo
    {
        return $this->belongsTo(WorkflowVersion::class, 'active_version_id');
    }
}
