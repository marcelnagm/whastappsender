<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Digest extends Model
{
    protected $table = 'digests';

    protected $fillable = ['user_id', 'period', 'data'];

    protected $casts = ['data' => 'array'];
}
