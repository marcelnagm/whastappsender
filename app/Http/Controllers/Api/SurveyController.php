<?php

namespace App\Http\Controllers\Api;

use App\Models\Chat;
use App\Models\CsatSetting;
use App\Models\CsatSurvey;
use App\Models\User;
use App\Services\Chat\Csat;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Satisfaction survey (CSAT 1-5 / NPS 0-10): settings, results per attendant, answers, and sending one by hand. */
class SurveyController extends ApiController
{
    public function settings()
    {
        return $this->success(CsatSetting::for(Auth::id())->only(['enabled', 'scale', 'question', 'thanks', 'expire_hours', 'on_ticket', 'on_deal_won', 'alert_at_or_below']));
    }

    public function update(Request $request)
    {
        $d = $request->validate(['enabled' => 'sometimes|boolean', 'scale' => 'sometimes|in:csat,nps', 'question' => 'nullable|string|max:500', 'thanks' => 'nullable|string|max:500',
            'expire_hours' => 'sometimes|integer|min:1|max:168', 'on_ticket' => 'sometimes|boolean', 'on_deal_won' => 'sometimes|boolean', 'alert_at_or_below' => 'nullable|integer|min:0|max:10']);
        CsatSetting::updateOrCreate(['user_id' => Auth::id()], $d);

        return $this->settings();
    }

    /** Results of the last N days (default 30) for the configured scale, with the average per attendant. */
    public function stats(Request $request)
    {
        $cfg = CsatSetting::for(Auth::id());
        $s = Csat::stats(Auth::id(), $cfg->scale, min(365, max(1, (int) $request->query('days', 30))));
        $names = User::whereIn('id', array_keys($s['by_agent']))->pluck('name', 'id');
        $s['by_agent'] = collect($s['by_agent'])->map(fn ($v, $id) => ['agent_id' => $id ?: null, 'agent' => $names[$id] ?? null] + $v)->values()->all();
        $s['scale'] = $cfg->scale;

        return $this->success($s);
    }

    /** Latest answers; filter by max_score (low grades) or source (close, ticket, deal). */
    public function responses(Request $request)
    {
        $q = CsatSurvey::with('chat:id,name,phone')->where('user_id', Auth::id())->where('status', 'answered')
            ->when($request->query('max_score') !== null, fn ($w) => $w->where('score', '<=', (int) $request->query('max_score')))
            ->when($request->query('source'), fn ($w, $s) => $w->where('source', $s))
            ->orderByDesc('id');

        return $this->success($q->paginate(min(100, max(1, (int) $request->query('per_page', 30)))));
    }

    /** Sends the question to a conversation now (not twice while one is open). */
    public function send(Chat $chat)
    {
        abort_unless((int) $chat->user_id === (int) Auth::id(), 404);
        $s = app(Csat::class)->ask($chat, 'manual');

        return $s ? $this->success($s, '', 201) : $this->error(__('The survey was not sent (it is off, the customer never wrote, the reply window is closed or one is already open).'), 422);
    }
}
