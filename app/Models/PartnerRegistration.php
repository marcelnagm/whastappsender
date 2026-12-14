<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerRegistration extends Model
{
    protected $table = 'partner_registrations';
    protected $fillable = ['user_id','partner_id','name','phone','company','notes','status','deal_id','protected_until'];
    protected $casts = ['protected_until'=>'datetime'];
}
