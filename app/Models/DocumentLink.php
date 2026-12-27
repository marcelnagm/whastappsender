<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentLink extends Model
{
    protected $fillable = ['document_id', 'contact_id', 'created_by', 'token', 'views', 'first_viewed_at', 'last_viewed_at'];

    protected $casts = ['first_viewed_at' => 'datetime', 'last_viewed_at' => 'datetime'];
}
