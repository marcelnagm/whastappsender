<?php

namespace App\Http\Controllers\Api;

use App\Models\Chat;
use App\Models\Contact;
use App\Models\CopilotAction;
use App\Models\CopilotSetting;
use App\Models\Deal;
use App\Services\AI\Llm\LlmException;
use App\Services\Copilot\AutoFollowup;
use App\Services\Copilot\ChatSummarizer;
use App\Services\Copilot\ChurnRisk;
use App\Services\Forecast\DealForecast;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Sales copilot over REST and MCP tools: guard-rails, drafts to approve, hottest leads, churn risk and conversation summary. */
class CopilotController extends ApiController
{
    private const FIELDS = ['followup_enabled', 'require_approval', 'max_per_day', 'max_per_contact', 'min_silence_hours', 'quiet_start', 'quiet_end', 'max_discount_pct', 'min_chance', 'forbidden_words', 'instructions', 'auto_transcribe', 'track_links', 'agent_language', 'smart_timing', 'urgency_alerts', 'read_proofs', 'sentiment_alerts', 'competitors', 'digest_frequency', 'track_objections', 'voice_summary'];

    public function settings()
    {
        return $this->success(CopilotSetting::for(Auth::id())->only(self::FIELDS));
    }

    public function updateSettings(Request $request)
    {
        $d = $request->validate([
            'followup_enabled' => 'sometimes|boolean', 'require_approval' => 'sometimes|boolean', 'auto_transcribe' => 'sometimes|boolean', 'voice_summary' => 'sometimes|boolean', 'track_links' => 'sometimes|boolean', 'smart_timing' => 'sometimes|boolean', 'urgency_alerts' => 'sometimes|boolean', 'read_proofs' => 'sometimes|boolean', 'sentiment_alerts' => 'sometimes|boolean', 'track_objections' => 'sometimes|boolean', 'competitors' => 'nullable|string|max:1000', 'digest_frequency' => 'nullable|in:daily,weekly', 'agent_language' => 'nullable|string|max:12|regex:/^[a-z]{2,3}([-_][A-Za-z]{2,4})?$/',
            'max_per_day' => 'sometimes|integer|min:1|max:500', 'max_per_contact' => 'sometimes|integer|min:1|max:5', 'min_silence_hours' => 'sometimes|integer|min:1|max:720',
            'quiet_start' => 'sometimes|integer|min:0|max:23', 'quiet_end' => 'sometimes|integer|min:0|max:23', 'max_discount_pct' => 'sometimes|integer|min:0|max:100',
            'min_chance' => 'sometimes|integer|min:0|max:99', 'forbidden_words' => 'nullable|string|max:1000', 'instructions' => 'nullable|string|max:1500',
        ]);
        $cfg = CopilotSetting::for(Auth::id());
        $cfg->fill($d)->save();

        return $this->success($cfg->only(self::FIELDS), 'Copilot settings saved.');
    }

    public function drafts(Request $request)
    {
        $status = in_array($request->input('status'), ['pending', 'sent', 'rejected', 'blocked', 'expired'], true) ? $request->input('status') : 'pending';
        $rows = CopilotAction::where('user_id', Auth::id())->where('status', $status)->latest('id')->limit(min(max((int) $request->input('limit', 20), 1), 100))->get()
            ->map(fn ($a) => $a->only(['id', 'chat_id', 'deal_id', 'kind', 'body', 'status', 'reason', 'created_at', 'decided_at']));

        return $this->success($rows);
    }

    public function approve(Request $request, int $action)
    {
        $a = CopilotAction::where('user_id', Auth::id())->where('status', 'pending')->findOrFail($action);
        if ($request->filled('body')) {
            $a->body = mb_substr(trim((string) $request->input('body')), 0, 1000);
        }
        if ($why = AutoFollowup::violation($a->body, CopilotSetting::for($a->user_id))) {
            return $this->success(['sent' => false, 'reason' => $why], $why, 422);
        }
        $ok = app(AutoFollowup::class)->send($a, Auth::user());

        return $this->success(['sent' => $ok, 'status' => $a->fresh()->status, 'reason' => $a->fresh()->reason]);
    }

    public function reject(int $action)
    {
        $a = CopilotAction::where('user_id', Auth::id())->where('status', 'pending')->findOrFail($action);
        $a->update(['status' => 'rejected', 'decided_by' => Auth::id(), 'decided_at' => now()]);

        return $this->success(['status' => 'rejected']);
    }

    /** Runs the follow-up agent for the caller's account now (respects every guard-rail). */
    public function run()
    {
        $cfg = CopilotSetting::for(Auth::id());
        abort_if(!$cfg->exists || !$cfg->followup_enabled, 422, 'Turn on the autonomous follow-up first.');

        return $this->success(app(AutoFollowup::class)->runFor(Auth::user(), $cfg));
    }

    /** Open deals by chance to close (rules + history of the account) with the reasons. */
    public function leads(Request $request)
    {
        $deals = Deal::where('user_id', Auth::id())->where('status', 'open')->orderByDesc('id')->limit(200)->get();
        $scores = app(DealForecast::class)->scoreMany($deals);
        $rows = $deals->map(fn ($d) => ['deal_id' => $d->id, 'title' => $d->title, 'value' => (float) $d->value, 'chat_id' => $d->chat_id] + collect($scores[$d->id])->only(['score', 'level', 'reasons', 'next'])->all())
            ->sortByDesc('score')->take(min(max((int) $request->input('limit', 20), 1), 100))->values();

        return $this->success($rows);
    }

    public function churn(Request $request)
    {
        $min = max(0, min(100, (int) $request->input('min_risk', 30)));
        $rows = Contact::where('user_id', Auth::id())->whereNotNull('churn_risk')->where('churn_risk', '>=', $min)->orderByDesc('churn_risk')->limit(min(max((int) $request->input('limit', 20), 1), 100))->get()
            ->map(fn ($c) => ['contact_id' => $c->id, 'name' => $c->name, 'contact' => $c->contact, 'risk' => (int) $c->churn_risk, 'level' => ChurnRisk::level((int) $c->churn_risk), 'reasons' => $c->churn_reasons]);

        return $this->success($rows);
    }

    public function refreshChurn(Contact $contact)
    {
        $this->authorizeOwner($contact);

        return $this->success(app(ChurnRisk::class)->refresh($contact));
    }

    /** Cached summary + next action; with refresh=true the AI agent writes a new one. */
    public function summary(Request $request, Chat $chat)
    {
        $this->authorizeOwner($chat);
        try {
            return $this->success(app(ChatSummarizer::class)->forChat($chat, Auth::user(), $request->boolean('refresh')));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }
    }
}
