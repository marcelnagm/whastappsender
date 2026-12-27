<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Deal extends Model
{
    protected $fillable = ['user_id', 'company_id', 'pipeline_id', 'stage_id', 'contact_id', 'chat_id', 'assigned_to', 'title', 'value', 'status', 'lost_reason',
        'erp_order_ref', 'erp_error', 'expected_close_date', 'source', 'origin', 'position', 'closed_at', 'billing_cycle', 'renews_at', 'currency', 'original_value', 'fx_rate'];

    protected $casts = ['value' => 'decimal:2', 'expected_close_date' => 'date', 'closed_at' => 'datetime', 'stale_notified_at' => 'datetime', 'renews_at' => 'date', 'renewal_notified_at' => 'datetime', 'churned_at' => 'datetime'];

    protected static function booted(): void
    {
        // a subscription won gets its first renewal date
        static::saving(fn (Deal $d) => app(\App\Services\Pipeline\Renewals::class)->schedule($d));
        // a deal moves its person along the lifecycle (opportunity, customer)
        static::saved(function (Deal $d) {
            if ($d->wasRecentlyCreated || $d->wasChanged('status')) {
                try {
                    app(\App\Services\Partners\Commissions::class)->onStatusChange($d);
                } catch (\Throwable $e) {
                    report($e); // commissions must never block closing a deal
                }
            }
            if ($d->wasRecentlyCreated || $d->wasChanged('status')) {
                // stock and loyalty points must never block closing a deal
                foreach ([\App\Services\Catalog\Stock::class, \App\Services\Contacts\Loyalty::class, \App\Services\Tasks\Projects::class] as $service) {
                    try {
                        app($service)->syncDeal($d);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            }
            if ($d->wasRecentlyCreated || $d->wasChanged(['status', 'contact_id'])) {
                app(\App\Services\Contacts\Lifecycle::class)->onDeal($d);
            }
        });
    }

    public function stage()
    {
        return $this->belongsTo(PipelineStage::class, 'stage_id');
    }

    public function items()
    {
        return $this->hasMany(DealItem::class)->orderBy('id');
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }
}
