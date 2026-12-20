<?php

namespace App\Http\Controllers\Api;

use App\Models\Chat;
use App\Models\CommerceSetting;
use App\Models\Deal;
use App\Models\PrivacySetting;
use App\Services\AI\Llm\LlmException;
use App\Models\ChatMessage;
use App\Services\Copilot\AiDisclosure;
use App\Services\Copilot\AudioTranscriber;
use App\Services\Copilot\LinkTracker;
use App\Services\Copilot\CampaignRoi;
use App\Services\Copilot\ChatCheckout;
use App\Services\Copilot\ChatTranslator;
use App\Services\Copilot\CallSummarizer;
use App\Services\Copilot\ConversationQa;
use App\Services\Copilot\CompetitorWatch;
use App\Services\Copilot\CloseForecast;
use App\Services\Copilot\Digest;
use App\Services\Copilot\NextOffer;
use App\Services\Copilot\Reengage;
use App\Services\Copilot\ReplySuggest;
use App\Services\Copilot\SmartAssign;
use App\Services\Copilot\ObjectionWatch;
use App\Services\Copilot\RevenueForecast;
use App\Services\Copilot\SentimentTrend;
use App\Services\Copilot\PaymentProofReader;
use App\Services\Copilot\CrmAsk;
use App\Services\Copilot\CustomerBriefing;
use App\Services\Copilot\UrgencyWatch;
use App\Services\Copilot\SendTime;
use App\Services\Copilot\IdentityResolver;
use App\Services\Copilot\OutcomeMeter;
use App\Services\Copilot\PaymentReminders;
use App\Services\Copilot\RetentionRunner;
use App\Services\Copilot\SalesCoach;
use App\Services\Copilot\VerticalPacks;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/** Payment reminders, checkout in the chat, one identity across channels, active privacy, campaign return, coaching, industry packs and outcome metering (REST + MCP tools). */
class GrowthController extends ApiController
{
    // ---- payment reminders -----------------------------------------------------------------------------------------------

    public function paymentSettings()
    {
        return $this->success(CommerceSetting::for(Auth::id())->only(['payment_instructions', 'dunning_enabled', 'dunning_days']));
    }

    public function updatePaymentSettings(Request $request)
    {
        $d = $request->validate(['payment_instructions' => 'nullable|string|max:1500', 'dunning_enabled' => 'sometimes|boolean', 'dunning_days' => ['sometimes', 'string', 'max:40', 'regex:/^-?\d{1,3}(,-?\d{1,3}){0,5}$/']]);
        $cfg = CommerceSetting::for(Auth::id());
        $cfg->fill($d)->save();

        return $this->success($cfg->only(['payment_instructions', 'dunning_enabled', 'dunning_days']), 'Payment settings saved.');
    }

    public function reminders()
    {
        return $this->success(app(PaymentReminders::class)->upcoming(Auth::user()));
    }

    public function runReminders()
    {
        $cfg = CommerceSetting::for(Auth::id());
        abort_if(!$cfg->exists || !$cfg->dunning_enabled, 422, 'Turn on the payment reminders first.');

        return $this->success(app(PaymentReminders::class)->runFor($cfg));
    }

    public function markPaid(int $deal)
    {
        $d = Deal::where('user_id', Auth::id())->findOrFail($deal);

        return $this->success(['deal_id' => $d->id, 'renews_at' => app(PaymentReminders::class)->markPaid($d)->renews_at?->toDateString()]);
    }

    // ---- checkout in the chat --------------------------------------------------------------------------------------------

    public function sendCatalog(Chat $chat)
    {
        $this->authorizeOwner($chat);

        return $this->success(app(ChatCheckout::class)->sendCatalog($chat, Auth::user(), Auth::id()));
    }

    public function cart(Request $request, Chat $chat)
    {
        $this->authorizeOwner($chat);
        $d = $request->validate(['items' => 'required|array|min:1|max:30', 'items.*.product_id' => 'nullable|integer', 'items.*.name' => 'nullable|string|max:120',
            'items.*.unit_price' => 'nullable|numeric|min:0', 'items.*.quantity' => 'nullable|numeric|min:0.01|max:100000', 'items.*.discount_pct' => 'nullable|numeric|min:0|max:100', 'send' => 'sometimes|boolean']);

        return $this->success(app(ChatCheckout::class)->cart($chat, Auth::user(), $d['items'], Auth::id(), $request->boolean('send', true)));
    }

    public function confirmOrder(int $deal)
    {
        $d = Deal::where('user_id', Auth::id())->findOrFail($deal);
        $d = app(ChatCheckout::class)->confirmPayment($d);

        return $this->success(['deal_id' => $d->id, 'status' => $d->status]);
    }

    // ---- one identity across channels ------------------------------------------------------------------------------------

    public function identitySuggestions(Request $request)
    {
        return $this->success(app(IdentityResolver::class)->suggestions(Auth::id(), min(max((int) $request->input('limit', 50), 1), 200)));
    }

    public function linkIdentities(Request $request)
    {
        $d = $request->validate(['channel_contact_id' => 'required|integer', 'whatsapp_contact_id' => 'required|integer']);
        app(IdentityResolver::class)->apply(Auth::id(), $d['channel_contact_id'], $d['whatsapp_contact_id']);

        return $this->success(['linked' => true]);
    }

    public function autoLinkIdentities()
    {
        return $this->success(['linked' => app(IdentityResolver::class)->autoLink(Auth::id())]);
    }

    // ---- active privacy --------------------------------------------------------------------------------------------------

    public function privacySettings()
    {
        return $this->success(PrivacySetting::for(Auth::id())->only(['message_retention_months', 'inactive_contact_months', 'mask_pii_for_ai']));
    }

    public function updatePrivacySettings(Request $request)
    {
        $d = $request->validate(['message_retention_months' => 'nullable|integer|min:1|max:120', 'inactive_contact_months' => 'nullable|integer|min:6|max:240', 'mask_pii_for_ai' => 'sometimes|boolean']);
        $cfg = PrivacySetting::for(Auth::id());
        $cfg->fill($d)->save();

        return $this->success($cfg->only(['message_retention_months', 'inactive_contact_months', 'mask_pii_for_ai']), 'Privacy settings saved.');
    }

    public function aiDisclosure(Request $request)
    {
        return $this->success(app(AiDisclosure::class)->summary(Auth::id(), min(max((int) $request->input('days', 30), 1), 365)));
    }

    /** Dry run by default; dry_run=false really wipes. */
    public function retention(Request $request)
    {
        $cfg = PrivacySetting::for(Auth::id());
        abort_if(!$cfg->exists, 422, 'Save the privacy settings first.');

        return $this->success(app(RetentionRunner::class)->run($cfg, $request->boolean('dry_run', true)) + ['dry_run' => $request->boolean('dry_run', true)]);
    }

    // ---- return, coaching, packs, outcomes -------------------------------------------------------------------------------

    public function roi(Request $request)
    {
        return $this->success(app(CampaignRoi::class)->report(Auth::id(), min(max((int) $request->input('days', 90), 1), 365), $request->filled('window_days') ? max(1, (int) $request->input('window_days')) : null,
            $request->filled('cost_per_message') ? max(0, (float) $request->input('cost_per_message')) : null));
    }

    public function coaching(Request $request)
    {
        $days = min(max((int) $request->input('days', 30), 7), 180);
        $coach = app(SalesCoach::class);

        return $this->success($request->filled('agent_id') ? $coach->metrics(Auth::user(), (int) $request->input('agent_id'), $days) : $coach->team(Auth::user(), $days));
    }

    /** Written coaching note by the AI agent for one person (spends AI). */
    public function coach(Request $request, int $agent)
    {
        try {
            $r = app(SalesCoach::class)->coach(Auth::user(), $agent, min(max((int) $request->input('days', 30), 7), 180));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }

        return $this->success($r->only(['id', 'agent_id', 'period_days', 'metrics', 'tips', 'ai_text']));
    }

    public function packs()
    {
        return $this->success(app(VerticalPacks::class)->all());
    }

    public function applyPack(string $key)
    {
        return $this->success(app(VerticalPacks::class)->apply(Auth::user(), $key));
    }

    public function outcomes(Request $request)
    {
        $m = $request->filled('month') && preg_match('/^\d{4}-\d{2}$/', $request->input('month')) ? Carbon::createFromFormat('Y-m-d', $request->input('month') . '-01') : null;

        return $this->success(app(OutcomeMeter::class)->usage(Auth::user(), $m));
    }

    // ---- audio transcription and link tracking ---------------------------------------------------------------------------

    /** Voice note to text; the transcription becomes the body of the message. */
    public function transcribe(Request $request, Chat $chat, int $message)
    {
        $this->authorizeOwner($chat);
        $m = ChatMessage::where('chat_id', $chat->id)->findOrFail($message);
        try {
            $r = app(AudioTranscriber::class)->transcribe($m, Auth::user(), $request->boolean('force'));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }

        return $this->success(['message_id' => $m->id, 'text' => $r['text'], 'already_transcribed' => $r['already']]);
    }

    /** Summary, decisions and follow-up tasks of a customer's voice note (transcribes it first when needed). */
    public function voiceSummary(Request $request, Chat $chat, int $message)
    {
        $this->authorizeOwner($chat);
        $m = ChatMessage::where('chat_id', $chat->id)->findOrFail($message);
        try {
            $note = app(\App\Services\Voice\VoiceAssistant::class)->summarize($m, Auth::user(), $request->boolean('create_tasks', true));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }

        return $this->success($note, '', 201);
    }

    /** Speaks a text to the customer as a WhatsApp voice note (text to speech). */
    public function voiceReply(Request $request, Chat $chat)
    {
        $this->authorizeOwner($chat);
        $d = $request->validate(['text' => 'required|string|max:4000']);
        try {
            $m = app(\App\Services\Voice\VoiceAssistant::class)->reply($chat, $d['text'], Auth::user(), \App\Services\Team\TeamContext::actor($request)?->id);
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }

        return $this->success(['message_id' => $m->id, 'status' => $m->status], '', 201);
    }

    public function createLink(Request $request)
    {
        $d = $request->validate(['url' => 'required|string|max:2000', 'label' => 'nullable|string|max:120', 'campaign_id' => 'nullable|integer', 'contact_id' => 'nullable|integer']);
        $l = app(LinkTracker::class)->create(Auth::id(), $d['url'], $d);

        return $this->success(['id' => $l->id, 'code' => $l->code, 'short_url' => $l->shortUrl(), 'url' => $l->url]);
    }

    public function linkStats(Request $request)
    {
        $t = app(LinkTracker::class);

        return $this->success(['links' => $t->stats(Auth::id(), $request->filled('campaign_id') ? (int) $request->input('campaign_id') : null,
            $request->filled('contact_id') ? (int) $request->input('contact_id') : null, min(max((int) $request->input('limit', 50), 1), 200)), 'by_campaign' => $t->byCampaign(Auth::id())]);
    }

    /** Translate one message into the language the team reads (or `to`). */
    public function translate(Request $request, Chat $chat, int $message)
    {
        $this->authorizeOwner($chat);
        $m = ChatMessage::where('chat_id', $chat->id)->findOrFail($message);
        try {
            $r = app(ChatTranslator::class)->message($m, Auth::user(), $request->input('to'), $request->boolean('force'));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }

        return $this->success(['message_id' => $m->id] + $r);
    }

    /** Translate a free text (a draft) into `to`; nothing is stored or sent. */
    public function translateText(Request $request)
    {
        $d = $request->validate(['text' => 'required|string|max:4000', 'to' => 'required|string|max:12']);
        try {
            return $this->success(app(ChatTranslator::class)->text($d['text'], $d['to'], Auth::user()));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }
    }

    /** Hours of the day when a contact (or the whole account) usually writes. */
    public function sendTime(Request $request)
    {
        $contact = $request->filled('contact_id') ? (int) $request->input('contact_id') : null;
        if ($contact) {
            abort_unless(\App\Models\Contact::where('user_id', Auth::id())->whereKey($contact)->exists(), 404);
        }
        $r = app(SendTime::class)->forContact(Auth::id(), $contact);

        return $this->success($r + ['good_now' => app(SendTime::class)->isGoodNow(Auth::id(), $contact), 'timezone' => config('app.timezone')]);
    }

    /** Score one conversation (courtesy, clarity, resolution). */
    public function qaScore(Request $request, Chat $chat)
    {
        $this->authorizeOwner($chat);
        try {
            return $this->success(app(ConversationQa::class)->score($chat, Auth::user(), $request->boolean('refresh')));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }
    }

    public function qaReport(Request $request)
    {
        return $this->success(app(ConversationQa::class)->report(Auth::id(), min(max((int) $request->input('days', 30), 1), 365)));
    }

    /** Everything to know about a customer before answering (by chat_id or contact_id). No AI, no cost. */
    public function briefing(Request $request)
    {
        $d = $request->validate(['chat_id' => 'nullable|integer', 'contact_id' => 'nullable|integer']);
        abort_unless(!empty($d['chat_id']) || !empty($d['contact_id']), 422, 'Send chat_id or contact_id.');
        $svc = app(CustomerBriefing::class);
        if (!empty($d['chat_id'])) {
            $chat = Chat::findOrFail((int) $d['chat_id']);
            $this->authorizeOwner($chat);
            $b = $svc->forChat($chat);
            abort_if($b === null, 404, 'This conversation has no contact yet.');

            return $this->success($b);
        }
        $contact = \App\Models\Contact::findOrFail((int) $d['contact_id']);
        $this->authorizeOwner($contact);

        return $this->success($svc->forContact($contact));
    }

    /** Conversations flagged as urgent (angry, legal threat, cancellation). */
    public function urgent(Request $request)
    {
        return $this->success(app(UrgencyWatch::class)->list(Auth::id(), min(max((int) $request->input('days', 7), 1), 90), !$request->boolean('all'), min(max((int) $request->input('limit', 50), 1), 200)));
    }

    public function handleUrgent(int $alert)
    {
        $a = \App\Models\UrgencyAlert::where('user_id', Auth::id())->findOrFail($alert);
        app(UrgencyWatch::class)->handle($a);

        return $this->success(['id' => $a->id, 'handled' => true]);
    }

    // ---- sentiment, competitors, digest, revenue forecast ---------------------------------------------------------------------

    public function sentiment(Request $request, Chat $chat)
    {
        $this->authorizeOwner($chat);
        try {
            return $this->success(app(SentimentTrend::class)->read($chat, Auth::user(), $request->boolean('refresh')));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }
    }

    public function sentimentReport(Request $request)
    {
        return $this->success(app(SentimentTrend::class)->report(Auth::id(), min(max((int) $request->input('days', 30), 1), 365)));
    }

    public function competitors(Request $request)
    {
        return $this->success(app(CompetitorWatch::class)->report(Auth::id(), min(max((int) $request->input('days', 30), 1), 365)));
    }

    /** The last summaries; generate=true makes a new one now. */
    public function digest(Request $request)
    {
        if ($request->boolean('generate')) {
            return $this->generateDigest($request);
        }

        return $this->success(app(Digest::class)->history(Auth::id(), min(max((int) $request->input('limit', 10), 1), 50)));
    }

    public function objections(Request $request)
    {
        return $this->success(app(ObjectionWatch::class)->report(Auth::id(), min(max((int) $request->input('days', 30), 1), 365)));
    }

    /** Draft (never sent) of a reply to the customer's latest objection. */
    public function objectionReply(Chat $chat)
    {
        $this->authorizeOwner($chat);
        try {
            return $this->success(app(ObjectionWatch::class)->suggestReply($chat, Auth::user()));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }
    }

    public function closeForecast(Request $request)
    {
        $id = $request->filled('deal_id') ? (int) $request->input('deal_id') : null;
        $rows = app(CloseForecast::class)->forecast(Auth::id(), (int) $request->input('limit', 50), $id);
        abort_if($id && !$rows, 404);

        return $this->success($id ? $rows[0] : $rows);
    }

    /** Products to offer next (contact_id or chat_id). */
    public function nextOffer(Request $request)
    {
        $contact = $request->integer('contact_id');
        if (!$contact && $request->filled('chat_id')) {
            $chat = Chat::findOrFail($request->integer('chat_id'));
            $this->authorizeOwner($chat);
            $contact = (int) $chat->contact_id;
        }
        abort_if(!$contact || !\App\Models\Contact::where('user_id', Auth::id())->whereKey($contact)->exists(), 422, 'Send a contact_id or a chat_id of a conversation with a contact.');

        return $this->success(app(NextOffer::class)->forContact(Auth::id(), $contact, (int) $request->input('limit', 5)));
    }

    /** Draft (never sent) of the next reply of a conversation. */
    public function suggestReply(Chat $chat)
    {
        $this->authorizeOwner($chat);
        try {
            return $this->success(app(ReplySuggest::class)->suggest($chat, Auth::user()));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }
    }

    public function suggestAssignee(Chat $chat)
    {
        $this->authorizeOwner($chat);

        return $this->success(app(SmartAssign::class)->suggest($chat, Auth::user()));
    }

    public function assignSmart(Request $request, Chat $chat)
    {
        $this->authorizeOwner($chat);
        $d = $request->validate(['member_id' => 'nullable|integer|min:1']);

        return $this->success(app(SmartAssign::class)->apply($chat, Auth::user(), $d['member_id'] ?? null));
    }

    public function inactive(Request $request)
    {
        return $this->success(app(Reengage::class)->candidates(Auth::id(), (int) $request->input('days', 60), (int) $request->input('limit', 20)));
    }

    /** Pending drafts to bring quiet customers back; a person approves them in the drafts list. */
    public function reengage(Request $request)
    {
        $d = $request->validate(['days' => 'nullable|integer|min:7|max:730', 'limit' => 'nullable|integer|min:1|max:10', 'chat_id' => 'nullable|integer']);
        try {
            return $this->success(app(Reengage::class)->draft(Auth::user(), (int) ($d['days'] ?? 60), (int) ($d['limit'] ?? 5), $d['chat_id'] ?? null));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }
    }

    /** Draft the reply to leads nobody answered (pending until a person approves). chat_id for one conversation, else up to `limit` (max 10). */
    public function draftColdReplies(Request $request)
    {
        $d = $request->validate(['chat_id' => 'nullable|integer', 'limit' => 'nullable|integer|min:1|max:10']);
        try {
            return $this->success(app(\App\Services\Copilot\ColdLeadReply::class)->draft(Auth::user(), $d['chat_id'] ?? null, (int) ($d['limit'] ?? 5)));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }
    }

    public function generateDigest(Request $request)
    {
        $row = app(Digest::class)->generate(Auth::user(), $request->input('period') === 'weekly' ? 'weekly' : 'daily', $request->boolean('notify', true));

        return $this->success(['id' => $row->id, 'period' => $row->period, 'data' => $row->data]);
    }

    public function forecast(Request $request)
    {
        $at = $request->filled('month') && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->input('month')) ? Carbon::parse($request->input('month') . '-01') : null;

        return $this->success(app(RevenueForecast::class)->forecast(Auth::user(), $at));
    }

    /** Goals of the month (the same ones as Team performance): list with progress, set or remove. */
    public function goals()
    {
        return $this->success(app(\App\Services\Reports\TeamReport::class)->goals(Auth::user()));
    }

    public function setGoal(Request $request)
    {
        $d = $request->validate(['target' => 'required|numeric|min:0.01|max:99999999', 'member_id' => 'nullable|integer|min:0', 'metric' => 'nullable|in:' . implode(',', \App\Models\TeamGoal::METRICS)]);
        $member = (int) ($d['member_id'] ?? 0);
        if ($member && !app(\App\Services\Chat\ChatAssignment::class)->people(Auth::user())->contains('id', $member)) {
            return $this->success(null, 'This person is not part of the team.', 422);
        }
        $g = \App\Models\TeamGoal::updateOrCreate(['user_id' => Auth::id(), 'member_id' => $member, 'metric' => $d['metric'] ?? 'won_value'], ['target' => $d['target']]);

        return $this->success(['id' => $g->id, 'member_id' => $member, 'metric' => $g->metric, 'target' => $g->target]);
    }

    public function deleteGoal(int $goal)
    {
        \App\Models\TeamGoal::where('user_id', Auth::id())->findOrFail($goal)->delete();

        return $this->success(['id' => $goal, 'deleted' => true]);
    }

    /** A question in plain language answered from the account's own numbers (read-only queries). */
    public function ask(Request $request)
    {
        $d = $request->validate(['question' => 'required|string|max:500']);
        try {
            return $this->success(app(CrmAsk::class)->ask(Auth::user(), $d['question']));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }
    }

    // ---- payment proofs ---------------------------------------------------------------------------------------------------

    /** Read an image sent by the customer as a payment proof and compare it with the customer's deals (a suggestion, never a payment). */
    public function readProof(Request $request, Chat $chat, int $message)
    {
        $this->authorizeOwner($chat);
        $m = ChatMessage::where('chat_id', $chat->id)->findOrFail($message);
        try {
            $svc = app(PaymentProofReader::class);

            return $this->success($svc->present($svc->read($m, Auth::user(), $request->boolean('force'))));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }
    }

    public function proofs(Request $request)
    {
        $status = in_array($request->input('status'), ['pending', 'confirmed', 'dismissed', 'all'], true) ? $request->input('status') : 'pending';

        return $this->success(app(PaymentProofReader::class)->list(Auth::id(), $status, min(max((int) $request->input('limit', 50), 1), 200)));
    }

    /** A person confirms (closes the order / renews the subscription) or dismisses a proof. */
    public function reviewProof(Request $request, int $proof)
    {
        $d = $request->validate(['action' => 'required|in:confirm,dismiss']);
        $p = \App\Models\PaymentProof::where('user_id', Auth::id())->findOrFail($proof);
        $svc = app(PaymentProofReader::class);

        return $this->success($svc->present($svc->review($p, Auth::user(), $d['action'])));
    }

    // ---- call notes -------------------------------------------------------------------------------------------------------

    /** Notes of a call or meeting from a transcript, a recording (file `audio` or `audio_base64`) and optionally follow-up tasks. */
    public function summarizeCall(Request $request)
    {
        $d = $request->validate(['title' => 'nullable|string|max:160', 'transcript' => 'nullable|string|max:100000', 'audio' => 'nullable|file|max:25600|mimes:mp3,m4a,mp4,wav,webm,ogg,oga,mpeg,mpga,flac', 'audio_base64' => 'nullable|string|max:35000000',
            'audio_name' => ['nullable', 'string', 'max:80', 'regex:/^[\w.\- ]+\.(mp3|m4a|mp4|wav|webm|ogg|oga|mpeg|mpga|flac)$/i'], 'contact_id' => 'nullable|integer', 'chat_id' => 'nullable|integer', 'create_tasks' => 'nullable|boolean']);
        $binary = null;
        $name = $d['audio_name'] ?? 'call.mp3';
        if ($request->hasFile('audio')) {
            $binary = (string) file_get_contents($request->file('audio')->getRealPath());
            $name = preg_replace('/[^\w.\-]/', '_', $request->file('audio')->getClientOriginalName()) ?: $name;
        } elseif (!empty($d['audio_base64'])) {
            $binary = base64_decode((string) preg_replace('/^data:[^;]+;base64,/', '', $d['audio_base64']), true);
            abort_if($binary === false || $binary === '', 422, 'audio_base64 is not valid base64.');
        }
        abort_if($binary === null && trim((string) ($d['transcript'] ?? '')) === '', 422, 'Send a transcript or a recording.');
        try {
            $svc = app(CallSummarizer::class);
            $note = $svc->summarize(Auth::user(), $d['transcript'] ?? null, $binary, $name, $d);

            return $this->success($svc->present($note));
        } catch (LlmException $e) {
            return $this->success(null, $e->getMessage(), 422);
        }
    }

    public function calls(Request $request)
    {
        return $this->success(app(CallSummarizer::class)->list(Auth::id(), min(max((int) $request->input('limit', 20), 1), 100), $request->filled('contact_id') ? (int) $request->input('contact_id') : null));
    }
}
