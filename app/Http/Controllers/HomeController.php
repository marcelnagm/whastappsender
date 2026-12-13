<?php

namespace App\Http\Controllers;

use App\Services\Chat\ChatAssignment;
use App\Services\Dashboard\MissionControl;
use App\Services\Team\TeamContext;
use Illuminate\Support\Facades\Auth;

class HomeController extends Controller
{
    public function index(MissionControl $control)
    {
        if ($owner = Auth::user()) {
            $mc = app(\App\Services\Dashboard\Overview::class)->for($owner);

            return view('home.index', compact('mc'));
        }

        // Public pricing on the landing page (skipped until the billing migration has run)
        $plans = \Illuminate\Support\Facades\Schema::hasTable('plans')
            ? \App\Models\Plan::where('is_active', true)->orderBy('sort')->get()
            : collect();

        return view('home.guest', compact('plans'));
    }

    /** Dashboard button: draft AI replies for the leads nobody answered; they wait in the copilot drafts for approval */
    public function draftColdReplies(\Illuminate\Http\Request $request, \App\Services\Copilot\ColdLeadReply $reply)
    {
        try {
            $r = $reply->draft($request->user(), $request->filled('chat_id') ? (int) $request->input('chat_id') : null, 5);
        } catch (\App\Services\AI\Llm\LlmException $e) {
            return redirect()->route('home.index')->with('error', $e->getMessage());
        }

        return redirect()->route('home.index')->with('status', __(':n drafts are waiting for your approval.', ['n' => $r['drafted'] + $r['existing']]));
    }

    public function saveLayout(\Illuminate\Http\Request $request)
    {
        $layout = app(\App\Services\Dashboard\DashboardLayout::class);
        $id = (int) \App\Services\Team\TeamContext::actor()->id;
        if ($request->boolean('reset')) {
            $layout->set($id, [], []);
        } else {
            $layout->set($id, (array) $request->input('sections', []), array_diff(\App\Services\Dashboard\DashboardLayout::blocks(), (array) $request->input('visible', [])));
        }

        return redirect()->route('home.index');
    }

    public function saveSummary(\Illuminate\Http\Request $request, \App\Services\Dashboard\NotificationSettings $settings)
    {
        $d = ['daily_enabled' => $request->boolean('daily_enabled'), 'daily_email' => $request->boolean('daily_email'), 'daily_whatsapp' => $request->boolean('daily_whatsapp'), 'alerts_enabled' => $request->boolean('alerts_enabled'), 'alerts_email' => $request->boolean('alerts_email'),
            'daily_hour' => $request->input('daily_hour', 8), 'alert_cold_over' => $request->input('alert_cold_over', 10), 'whatsapp_to' => $request->input('whatsapp_to') ?: null];
        $settings->save((int) $request->user()->id, $d);

        return redirect()->route('home.index')->with('status', __('Saved.'));
    }
}
