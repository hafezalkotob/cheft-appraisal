<?php

namespace Cheft\Appraisal\Models;

use Illuminate\Database\Eloquent\Model;

class Media extends Model
{
    protected $table = 'appraisal_media';
    protected $guarded = ['id'];
    protected function casts(): array { return ['is_primary' => 'boolean']; }
    public function appraisalCase() { return $this->belongsTo(AppraisalCase::class, 'case_id'); }
}
