<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentProof extends Model
{
    protected $fillable = ['user_id', 'chat_id', 'message_id', 'is_proof', 'amount', 'currency', 'paid_on', 'payer', 'bank', 'reference', 'confidence', 'deal_id', 'match', 'status', 'decided_at', 'decided_by'];

    protected $casts = ['is_proof' => 'boolean', 'amount' => 'float', 'decided_at' => 'datetime'];
}
