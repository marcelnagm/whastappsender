<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    protected $table = 'tickets';
    protected $fillable = ['user_id','number','contact_id','chat_id','deal_id','assigned_to','created_by','subject','description','category','priority','status','due_at','first_response_at','solved_at'];
    protected $casts = ['due_at'=>'datetime','first_response_at'=>'datetime','solved_at'=>'datetime'];
}
