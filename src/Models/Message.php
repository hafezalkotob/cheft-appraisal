<?php

namespace Cheft\Appraisal\Models;

use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    protected $table = 'appraisal_messages';
    protected $guarded = ['id'];
    protected function casts(): array { return ['payload' => 'encrypted:array', 'available_at' => 'datetime', 'sent_at' => 'datetime']; }

    public function appraisalCase()
    {
        return $this->belongsTo(AppraisalCase::class, 'case_id')
            ->withTrashed();
    }
}