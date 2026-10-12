<?php

namespace Cheft\Appraisal\Models;

use Illuminate\Database\Eloquent\Model;

class Otp extends Model
{
    protected $table = 'appraisal_otps';
    protected $guarded = ['id'];
    protected function casts(): array { return ['expires_at' => 'datetime', 'used_at' => 'datetime']; }
    public $incrementing = false;
    protected $keyType = 'string';
}
