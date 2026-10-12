<?php

namespace Cheft\Appraisal\Models;

use Illuminate\Database\Eloquent\Model;

class Report extends Model
{
    protected $table = 'appraisal_reports';
    protected $guarded = ['id'];
    protected function casts(): array { return ['fields' => 'array', 'signed_at' => 'datetime']; }
    public function expert() { return $this->belongsTo(\App\Models\User::class, 'expert_id'); }
}
