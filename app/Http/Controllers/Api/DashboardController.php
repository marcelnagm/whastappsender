<?php

namespace App\Http\Controllers\Api;

use App\Models\Contact;
use App\Models\Instance;
use App\Models\WhatsappJob;
use Illuminate\Http\Request;

class DashboardController extends ApiController
{
    public function index(Request $request)
    {
        $userId = $request->user()->id;

        return $this->success([
            'contacts_count' => Contact::where('user_id', $userId)->count(),
            'delivery_rate' => WhatsappJob::getDeliveryRate($userId),
            'error_rate' => WhatsappJob::getErrorRate($userId),
            'connected_instances' => Instance::where('user_id', $userId)->where('status', 'connected')->count(),
        ]);
    }

    /** The whole dashboard (what needs attention now, health score, key numbers, goal, deals going cold, agenda, recent events), limited to what the role may see. */
    public function overview(Request $request)
    {
        $mc = app(\App\Services\Dashboard\Overview::class)->for($request->user());
        $mc['generated_at'] = $mc['generated_at']->toIso8601String();

        return $this->success($mc);
    }

    public function layout()
    {
        return $this->success(app(\App\Services\Dashboard\DashboardLayout::class)->get((int) \App\Services\Team\TeamContext::actor()->id));
    }

    public function setLayout(\Illuminate\Http\Request $r)
    {
        $d = $r->validate(['sections' => 'nullable|array', 'sections.*' => 'string', 'hidden' => 'nullable|array', 'hidden.*' => 'string']);

        return $this->success(app(\App\Services\Dashboard\DashboardLayout::class)->set((int) \App\Services\Team\TeamContext::actor()->id, $d['sections'] ?? [], $d['hidden'] ?? []));
    }

    public function summarySettings()
    {
        return $this->success(app(\App\Services\Dashboard\NotificationSettings::class)->view((int) \Illuminate\Support\Facades\Auth::id()));
    }

    public function updateSummarySettings(\Illuminate\Http\Request $r)
    {
        return $this->success(app(\App\Services\Dashboard\NotificationSettings::class)->save((int) \Illuminate\Support\Facades\Auth::id(), $r->only(\App\Services\Dashboard\NotificationSettings::FIELDS)));
    }

    /** send today's summary now, on the channels that are set (does not count as the daily one) */
    public function sendSummaryNow()
    {
        $u = \Illuminate\Support\Facades\Auth::user();
        try {
            $sent = app(\App\Services\Dashboard\DailySummary::class)->deliver($u, \App\Models\OwnerNotificationSetting::for($u->id));
        } catch (\Throwable $e) {
            return $this->success(null, $e->getMessage(), 422);
        }

        return $this->success(['sent_on' => $sent]);
    }
}
