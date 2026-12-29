<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Cheft\Appraisal\Models\Media;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

final class CaseFile extends Model
{
    use SoftDeletes;

    protected $table = 'appraisal_cases';

    protected $guarded = ['id'];

    protected $attributes = ['lock_version' => 0];

    protected function casts(): array
    {
        return ['submitted_at' => 'datetime', 'lock_version' => 'integer'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CategoryRecord::class)->withTrashed();
    }

    public function media(): HasMany
    {
        return $this->hasMany(Media::class, 'case_id')->orderBy('position')->orderBy('id');
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class, 'artwork_id');
    }

    public function mainRun(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'main_run_id');
    }

    public function currentSubmission(): BelongsTo
    {
        return $this->belongsTo(ApplicantSubmission::class, 'current_submission_id');
    }

    public function applicantForm(): BelongsTo
    {
        return $this->belongsTo(Form::class, 'applicant_form_id')->withTrashed();
    }

    public function expertForm(): BelongsTo
    {
        return $this->belongsTo(Form::class, 'expert_form_id')->withTrashed();
    }

    public function currentCertificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class, 'current_certificate_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(WorkflowRun::class, 'case_id');
    }

    public function charges(): HasMany
    {
        return $this->hasMany(Charge::class, 'case_id');
    }

    public function missions(): HasMany
    {
        return $this->hasMany(ReviewMission::class, 'case_id');
    }

    public function reportVersions(): HasMany
    {
        return $this->hasMany(ReportVersion::class, 'case_id');
    }

    public function contractVersions(): HasMany
    {
        return $this->hasMany(ContractVersion::class, 'case_id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(CaseEvent::class, 'case_id')->orderBy('sequence_no');
    }
}
