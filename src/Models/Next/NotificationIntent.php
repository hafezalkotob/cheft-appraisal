<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\SmsLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class NotificationIntent extends Record
{
    protected $table = 'appraisal_notification_intents';

    protected $hidden = ['recipient_snapshot', 'template_values'];

    protected function casts(): array
    {
        return ['rule_version' => 'integer', 'recipient_snapshot' => 'encrypted:array', 'template_values' => 'encrypted:array', 'available_at' => 'immutable_datetime'];
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'case_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'run_id');
    }

    public function stepInstance(): BelongsTo
    {
        return $this->belongsTo(StepInstance::class, 'step_instance_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(CaseEvent::class, 'event_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id')->withTrashed();
    }

    public function smsLog(): BelongsTo
    {
        return $this->belongsTo(SmsLog::class, 'sms_log_id');
    }
}
