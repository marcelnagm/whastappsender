<?php

namespace App\Http\Controllers;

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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Sales copilot: guard-rails and approval queue of the autonomous follow-up, hottest leads, churn risk and per-chat summary. */
class CopilotController extends Controller
{
    public function index(Request $request)
    {
        $owner = $request->user();
        $cfg = CopilotSetting::for($owner->id);
        $pending = CopilotAction::with(['chat:id,name', 'deal:id,title'])->where('user_id', $owner->id)->where('status', 'pending')->latest('id')->limit(50)->get();
        $recent = CopilotAction::with(['chat:id,name', 'deal:id,title'])->where('user_id', $owner->id)->where('status', '!=', 'pending')->latest('id')->limit(20)->get();
        $counts = CopilotAction::where('user_id', $owner->id)->where('created_at', '>=', now()->subDays(30))->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        $deals = Deal::with(['contact:id,name,score'])->where('user_id', $owner->id)->where('status', 'open')->orderByDesc('id')->limit(200)->get();
        $scores = app(DealForecast::class)->scoreMany($deals);
        $hot = $deals->filter(fn ($d) => ($scores[$d->id]['score'] ?? 0) >= 36)->sortByDesc(fn ($d) => $scores[$d->id]['score'])->take(10)->values();
        $atRisk = Contact::where('user_id', $owner->id)->whereNotNull('churn_risk')->where('churn_risk', '>=', 30)->orderByDesc('churn_risk')->limit(15)->get(['id', 'name', 'contact', 'churn_risk', 'churn_reasons']);

        return view('copilot.index', compact('cfg', 'pending', 'recent', 'counts', 'hot', 'scores', 'atRisk') + ['left' => app(AutoFollowup::class)->dailyLeft($owner, $cfg)]);
    }

    public function update(Request $request)
    {
        $d = $request->validate([
            'max_per_day' => 'required|integer|min:1|max:500', 'max_per_contact' => 'required|integer|min:1|max:5', 'min_silence_hours' => 'required|integer|min:1|max:720',
            'quiet_start' => 'required|integer|min:0|max:23', 'quiet_end' => 'required|integer|min:0|max:23', 'max_discount_pct' => 'required|integer|min:0|max:100',
            'min_chance' => 'required|integer|min:0|max:99', 'forbidden_words' => 'nullable|string|max:1000', 'instructions' => 'nullable|string|max:1500',
            'agent_language' => 'nullable|string|max:12|regex:/^[a-z]{2,3}([-_][A-Za-z]{2,4})?$/',
            'competitors' => 'nullable|string|max:1000', 'digest_frequency' => 'nullable|in:daily,weekly',
        ]);
        $d['agent_language'] = \App\Services\Copilot\ChatTranslator::normalize($d['agent_language'] ?? null);
        CopilotSetting::updateOrCreate(['user_id' => $request->user()->id], $d + [
            'followup_enabled' => $request->boolean('followup_enabled'), 'auto_transcribe' => $request->boolean('auto_transcribe'), 'voice_summary' => $request->boolean('voice_summary'), 'track_links' => $request->boolean('track_links'), 'smart_timing' => $request->boolean('smart_timing'), 'urgency_alerts' => $request->boolean('urgency_alerts'), 'read_proofs' => $request->boolean('read_proofs'), 'sentiment_alerts' => $request->boolean('sentiment_alerts'), 'track_objections' => $request->boolean('track_objections'),
            // autonomy is a deliberate step: approval stays on unless the box is explicitly unticked
            'require_approval' => !$request->boolean('autonomous'),
        ]);

        return back()->with('success', __('Copilot settings saved.'));
    }

    public function approve(Request $request, int $action)
    {
        $a = CopilotAction::where('user_id', $request->user()->id)->where('status', 'pending')->findOrFail($action);
        if ($request->filled('body')) {
            $a->body = mb_substr(trim($request->validate(['body' => 'string|max:1000'])['body']), 0, 1000);
        }
        // an edited draft is held to the same rules, so a person cannot slip past the guard-rails by accident
        if ($why = AutoFollowup::violation($a->body, CopilotSetting::for($a->user_id))) {
            return back()->with('error', $why);
        }
        $ok = app(AutoFollowup::class)->send($a, $request->user());

        return back()->with($ok ? 'success' : 'error', $ok ? __('Message sent.') : ($a->fresh()->reason ?: __('The message could not be sent.')));
    }

    public function reject(Request $request, int $action)
    {
        $a = CopilotAction::where('user_id', $request->user()->id)->where('status', 'pending')->findOrFail($action);
        $a->update(['status' => 'rejected', 'decided_by' => $request->user()->id, 'decided_at' => now()]);

        return back()->with('success', __('Draft discarded.'));
    }

    /** Cached summary + rule-based next action of one conversation (never spends AI). */
    public function show(Request $request, Chat $chat): JsonResponse
    {
        $this->authorizeChat($request, $chat);

        return response()->json($this->payload($chat, app(ChatSummarizer::class)->forChat($chat, $request->user())));
    }

    /** (Re)generates the summary with the AI agent. */
    public function summarize(Request $request, Chat $chat): JsonResponse
    {
        $this->authorizeChat($request, $chat);
        try {
            $s = app(ChatSummarizer::class)->forChat($chat, $request->user(), true);
        } catch (LlmException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($this->payload($chat, $s));
    }

    /** Voice note to text (body of the message). */
    public function transcribe(Request $request, \App\Models\ChatMessage $message): JsonResponse
    {
        $chat = Chat::findOrFail($message->chat_id);
        $this->authorizeChat($request, $chat);
        try {
            app(\App\Services\Copilot\AudioTranscriber::class)->transcribe($message, $request->user(), $request->boolean('force'));
        } catch (LlmException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => $message->fresh()->toApi()]);
    }

    /** Reads an image as a payment proof (a suggestion for a person; nothing is marked as paid). */
    public function proof(Request $request, \App\Models\ChatMessage $message): JsonResponse
    {
        $this->authorizeChat($request, Chat::findOrFail($message->chat_id));
        try {
            $svc = app(\App\Services\Copilot\PaymentProofReader::class);
            $p = $svc->read($message, $request->user(), $request->boolean('force'));
        } catch (LlmException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($svc->present($p));
    }

    /** Briefing of the customer of a conversation (no AI). */
    public function briefing(Request $request, Chat $chat): JsonResponse
    {
        $this->authorizeChat($request, $chat);

        return response()->json(app(\App\Services\Copilot\CustomerBriefing::class)->forChat($chat) ?? ['highlights' => [], 'empty' => true]);
    }

    /** Translates one message into the language the team reads (cached). */
    public function translate(Request $request, \App\Models\ChatMessage $message): JsonResponse
    {
        $this->authorizeChat($request, Chat::findOrFail($message->chat_id));
        $to = $request->validate(['to' => 'nullable|string|max:12'])['to'] ?? null;
        try {
            $r = app(\App\Services\Copilot\ChatTranslator::class)->message($message, $request->user(), $to, $request->boolean('force'));
        } catch (LlmException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($r);
    }

    /** Sends the product catalog to the conversation. */
    public function catalog(Request $request, Chat $chat): JsonResponse
    {
        $this->authorizeChat($request, $chat);

        return response()->json(app(\App\Services\Copilot\ChatCheckout::class)->sendCatalog($chat, $request->user(), $request->user()->id));
    }

    private function payload(Chat $chat, array $s): array
    {
        $risk = $chat->contact_id ? Contact::whereKey($chat->contact_id)->first(['churn_risk', 'churn_reasons']) : null;
        $s['churn'] = $risk && $risk->churn_risk !== null ? ['risk' => (int) $risk->churn_risk, 'level' => ChurnRisk::level((int) $risk->churn_risk), 'reasons' => $risk->churn_reasons ?? []] : null;

        return $s;
    }

    private function authorizeChat(Request $request, Chat $chat): void
    {
        abort_unless((int) $chat->user_id === (int) $request->user()->id, 403);
        $only = app(\App\Services\Chat\ChatAssignment::class)->restrictedTo($request->user());
        abort_if($only && $chat->assigned_to && (int) $chat->assigned_to !== $only, 403);
    }
}
