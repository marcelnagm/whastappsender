<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An organization (B2B account) that groups contacts and deals. */
class Company extends Model
{
    protected $fillable = ['parent_id', 'user_id', 'name', 'domain', 'phone', 'industry', 'notes', 'tax_id', 'address', 'city'];

    public function contacts()
    {
        return $this->hasMany(Contact::class);
    }

    public function deals()
    {
        return $this->hasMany(Deal::class);
    }
}
