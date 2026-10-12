<?php

namespace Cheft\Appraisal\Models;

use Illuminate\Database\Eloquent\Model;

class Asset extends Model
{
    protected $table = 'appraisal_assets';
    protected $guarded = ['id'];
    protected function casts(): array { return ['snapshot' => 'array', 'media_snapshot' => 'array', 'entered_at' => 'datetime']; }
    public function appraisalCase() { return $this->belongsTo(AppraisalCase::class, 'case_id'); }
    public function report() { return $this->belongsTo(Report::class); }
}
