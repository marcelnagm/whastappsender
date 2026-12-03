<?php

namespace App\Services\Copilot;

use App\Models\CallNote;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\Task;
use App\Models\User;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Insights\InsightGenerator;

/**
 * A phone call or meeting becomes a note: the recording is transcribed (Groq/OpenAI Whisper) or the text is pasted, the AI agent writes the
 * summary, the decisions and the action items, and, only when asked, the items that are ours become follow-up tasks. The transcript is
 * kept with the note. Recording a call is subject to the consent rules of your country: tell the other person.
 */
class CallSummarizer
{
    public function __construct(private LlmClient $llm, private InsightGenerator $agents, private AudioTranscriber $audio)
    {
    }

    /**
     * @param array{title?:?string,contact_id?:?int,chat_id?:?int,create_tasks?:bool} $opts
     *
     * @throws LlmException
     */
    public function summarize(User $owner, ?string $transcript, ?string $audioBinary, string $audioName, array $opts = []): CallNote
    {
        $contact = !empty($opts['contact_id']) ? Contact::where('user_id', $owner->id)->find((int) $opts['contact_id']) : null;
        $chat = !empty($opts['chat_id']) ? Chat::where('user_id', $owner->id)->find((int) $opts['chat_id']) : null;
        abort_if(!empty($opts['contact_id']) && !$contact, 404, 'Contact not found.');
        abort_if(!empty($opts['chat_id']) && !$chat, 404, 'Conversation not found.');
        $contact ??= $chat?->contact_id ? Contact::where('user_id', $owner->id)->find($chat->contact_id) : null;

        $source = 'text';
        if ($audioBinary !== null) {
            if (strlen($audioBinary) > (int) config('copilot.calls.max_mb', 25) * 1048576) {
                throw new LlmException(__('The recording is too large to transcribe.'));
            }
            if (!($tp = $this->audio->profileFor($owner))) {
                throw new LlmException(__('Turn on an AI agent on Groq or OpenAI (with its API key) to transcribe audio.'));
            }
            $transcript = $this->llm->transcribe($tp, $audioBinary, $audioName);
            AiUsageLog::record($owner->id, 'transcription', $tp, $tp->provider, $tp->model, null, null);
            $source = 'audio';
        }
        $transcript = trim((string) $transcript);
        if ($transcript === '') {
            throw new LlmException(__('There is nothing to summarize: send a transcript or a recording with speech.'));
        }
        if (!($profile = $this->agents->profileFor($owner))) {
            throw new LlmException(__('Create and turn on an AI agent (with its API key) to summarize calls.'));
        }

        $max = (int) config('copilot.calls.max_chars', 20000);
        $text = PiiMasker::mask(mb_substr($transcript, 0, $max))[0];
        $r = $this->llm->chat($profile, 'You write the notes of a business call or meeting from its transcript. Answer ONLY with JSON: '
            . '{"summary":"max 5 short sentences","decisions":["short decision"],"action_items":[{"title":"imperative task","owner":"us|customer","due_in_days":number or null}],"sentiment":"positive|neutral|negative"}. '
            . 'Use only what the transcript says: invent no names, prices, dates or promises. Write in the language of the transcript. Lists may be empty.',
            [['role' => 'user', 'content' => $text]]);
        AiUsageLog::record($owner->id, 'copilot_call', $profile, $profile->provider, $profile->model, $r['tokens_in'] ?? null, $r['tokens_out'] ?? null);

        $p = self::parse((string) $r['reply']);
        if (!$p) {
            throw new LlmException(__('The AI agent could not summarize this call.'));
        }
        $note = CallNote::create(['user_id' => $owner->id, 'contact_id' => $contact?->id, 'chat_id' => $chat?->id, 'title' => mb_substr(trim((string) ($opts['title'] ?? '')) ?: __('Call of :d', ['d' => now()->format('d/m H:i')]), 0, 160),
            'source' => $source, 'transcript' => mb_substr($transcript, 0, $max), 'summary' => $p['summary'], 'decisions' => $p['decisions'], 'action_items' => $p['action_items']]);

        if (!empty($opts['create_tasks'])) {
            $note->update(['tasks_created' => $this->tasks($owner, $note, $contact?->id, $chat?->id)]);
        }

        return $note->fresh();
    }

    /** @return ?array{summary:?string,decisions:array,action_items:array,sentiment:?string} */
    public static function parse(string $reply): ?array
    {
        if (!preg_match('/\{.*\}/s', $reply, $m) || !is_array($j = json_decode($m[0], true))) {
            return null;
        }
        $summary = is_string($j['summary'] ?? null) && trim($j['summary']) !== '' ? mb_substr(trim($j['summary']), 0, 800) : null;
        $list = fn ($v, $n) => collect(is_array($v) ? $v : [])->filter(fn ($x) => is_string($x) && trim($x) !== '')->map(fn ($x) => mb_substr(trim($x), 0, 200))->take($n)->values()->all();
        $items = collect(is_array($j['action_items'] ?? null) ? $j['action_items'] : [])->map(function ($i) {
            $title = is_array($i) ? ($i['title'] ?? null) : (is_string($i) ? $i : null);
            if (!is_string($title) || trim($title) === '') {
                return null;
            }
            $owner = is_array($i) && strtolower((string) ($i['owner'] ?? '')) === 'customer' ? 'customer' : 'us';
            $days = is_array($i) && is_numeric($i['due_in_days'] ?? null) ? max(0, min(365, (int) $i['due_in_days'])) : null;

            return ['title' => mb_substr(trim($title), 0, 200), 'owner' => $owner, 'due_in_days' => $days];
        })->filter()->take(10)->values()->all();
        if ($summary === null && !$items) {
            return null;
        }
        $s = is_string($j['sentiment'] ?? null) ? strtolower(trim($j['sentiment'])) : null;

        return ['summary' => $summary, 'decisions' => $list($j['decisions'] ?? [], 8), 'action_items' => $items, 'sentiment' => in_array($s, ['positive', 'neutral', 'negative'], true) ? $s : null];
    }

    /** Only the items that are ours become tasks; the customer's are left in the note. */
    private function tasks(User $owner, CallNote $note, ?int $contactId, ?int $chatId): int
    {
        $n = 0;
        foreach ($note->action_items ?? [] as $i) {
            if ($i['owner'] !== 'us') {
                continue;
            }
            Task::create(['user_id' => $owner->id, 'title' => $i['title'], 'notes' => __('From the call note: :t', ['t' => $note->title]), 'created_by' => $owner->id, 'assigned_to' => $owner->id,
                'contact_id' => $contactId, 'chat_id' => $chatId, 'due_at' => now()->addDays($i['due_in_days'] ?? 2)->setTime(9, 0)]);
            $n++;
        }

        return $n;
    }

    /** @return array<int,array<string,mixed>> */
    public function list(int $userId, int $limit = 20, ?int $contactId = null): array
    {
        return CallNote::where('user_id', $userId)->when($contactId, fn ($q) => $q->where('contact_id', $contactId))->latest('id')->limit($limit)->get()->map(fn ($n) => $this->present($n, false))->all();
    }

    public function present(CallNote $n, bool $withTranscript = true): array
    {
        return ['id' => $n->id, 'title' => $n->title, 'source' => $n->source, 'contact_id' => $n->contact_id, 'chat_id' => $n->chat_id, 'summary' => $n->summary, 'decisions' => $n->decisions ?? [],
            'action_items' => $n->action_items ?? [], 'tasks_created' => (int) $n->tasks_created, 'created_at' => $n->created_at->toIso8601String()] + ($withTranscript ? ['transcript' => $n->transcript] : []);
    }
}
