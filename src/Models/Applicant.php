<?php

namespace Cheft\Appraisal\Models;

use Illuminate\Database\Eloquent\Model;

class Applicant extends Model
{
    protected $table = 'appraisal_applicants';
    protected $guarded = ['id'];
    protected function casts(): array { return ['verified_at' => 'datetime']; }
}