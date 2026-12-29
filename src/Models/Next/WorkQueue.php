<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class WorkQueue extends Record
{
    protected $table = 'appraisal_work_queues';

    protected $attributes = ['active' => false];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    protected static function booted(): void
    {
        self::saving(function (self $queue): void {
            Validator::make($queue->attributesToArray(), [
                'code' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_.-]*\z/'],
                'name' => ['required', 'string', 'max:200'],
            ])->validate();
            if ($queue->active && $queue->followup_user_id === null) {
                throw ValidationException::withMessages(['followup_user_id' => 'An active queue must have a follow-up owner.']);
            }
        });
    }

    public function followupUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'followup_user_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(WorkflowStep::class, 'default_queue_id');
    }

    public function instances(): HasMany
    {
        return $this->hasMany(StepInstance::class, 'queue_id');
    }
}
