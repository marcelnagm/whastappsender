<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Charge extends Model
{
    protected $fillable = ['user_id', 'token', 'order_id', 'deal_id', 'contact_id', 'method', 'amount', 'description', 'due_date', 'status', 'provider_id', 'invoice_url', 'boleto_url', 'boleto_line', 'pix_payload', 'pix_qr', 'paid_at', 'reminders'];

    protected $casts = ['amount' => 'decimal:2', 'due_date' => 'date', 'paid_at' => 'datetime', 'reminders' => 'array'];

    protected $hidden = ['pix_qr'];
}
