<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Contract extends Model
{
    protected $table = 'contracts';
    protected $fillable = ['user_id','deal_id','contact_id','number','token','title','body','total','starts_on','ends_on','term_months','auto_renew','adjustment_pct','notice_days','status','sent_at','signed_name','signed_ip','signed_hash','signed_at','notified_at','renewals','created_by'];
    protected $casts = ['starts_on'=>'date','ends_on'=>'date','auto_renew'=>'boolean','sent_at'=>'datetime','signed_at'=>'datetime','notified_at'=>'datetime'];
}
