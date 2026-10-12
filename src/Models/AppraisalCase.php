<?php

namespace Cheft\Appraisal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AppraisalCase extends Model
{
    use SoftDeletes;
    protected $table = 'appraisal_cases';
    protected $guarded = ['id'];
    public function getRouteKeyName(): string { return 'tracking'; }
    protected function casts(): array { return ['declared' => 'array', 'review' => 'array', 'submitted_at' => 'datetime', 'finalized_at' => 'datetime', 'first_assigned_at' => 'datetime',]; }
    public function applicant() { return $this->belongsTo(Applicant::class); }
    public function expert() { return $this->belongsTo(\App\Models\User::class, 'expert_id'); }
    public function media() { return $this->hasMany(Media::class, 'case_id')->orderBy('position')->orderBy('id'); }
    public function reports() { return $this->hasMany(Report::class, 'case_id')->orderByDesc('id'); }
    public function events() { return $this->hasMany(Event::class, 'case_id')->orderByDesc('id'); }
    public function responses() { return $this->hasMany(Response::class, 'case_id')->orderByDesc('id'); }
    public function asset() { return $this->hasOne(Asset::class, 'case_id'); }
    public function correspondences(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(
            Correspondence::class,
            'case_id'
        )->orderBy('id');
    }
}
