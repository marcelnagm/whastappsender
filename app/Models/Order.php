<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    public const STATUSES = ['new', 'paid', 'fulfilled', 'cancelled'];

    protected $fillable = ['user_id', 'number', 'token', 'deal_id', 'proposal_id', 'contact_id', 'status', 'total', 'customer_name', 'customer_phone', 'customer_email', 'address', 'note', 'paid_at', 'coupon_code', 'discount'];

    protected $casts = ['total' => 'decimal:2', 'paid_at' => 'datetime'];

    public function deal()
    {
        return $this->belongsTo(Deal::class);
    }
}
