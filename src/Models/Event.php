<?php

namespace Cheft\Appraisal\Models;

use Illuminate\Database\Eloquent\Model;

class Event extends Model
{
    protected $table = 'appraisal_events';
    protected $guarded = ['id'];
    protected function casts(): array { return ['details' => 'array', 'created_at' => 'datetime']; }
    public $timestamps = false;
}
