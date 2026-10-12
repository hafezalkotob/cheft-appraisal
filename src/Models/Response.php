<?php

namespace Cheft\Appraisal\Models;

use Illuminate\Database\Eloquent\Model;

class Response extends Model
{
    protected $table = 'appraisal_responses';
    protected $guarded = ['id'];
    protected function casts(): array { return []; }
}