<?php

namespace Cheft\Appraisal\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AppraisalCase extends Model
{
    use SoftDeletes;

    protected $table = 'appraisal_cases';

    protected $guarded = ['id'];

    public function getRouteKeyName(): string
    {
        return 'tracking';
    }

    protected function casts(): array
    {
        return [
            'declared' => 'array',
            'review' => 'array',
            'submitted_at' => 'datetime',
            'finalized_at' => 'datetime',
            'first_assigned_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function expert()
    {
        return $this->belongsTo(User::class, 'expert_id');
    }

    public function media()
    {
        return $this->hasMany(Media::class, 'case_id')
            ->orderBy('position')
            ->orderBy('id');
    }

    public function reports()
    {
        return $this->hasMany(Report::class, 'case_id')
            ->orderByDesc('id');
    }

    public function responses()
    {
        return $this->hasMany(Response::class, 'case_id')
            ->orderByDesc('id');
    }

    public function correspondences(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(
            Correspondence::class,
            'case_id'
        )->orderBy('id');
    }
}