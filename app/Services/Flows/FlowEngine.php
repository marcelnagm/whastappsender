<?php

namespace App\Services\Flows;

use App\Models\BotFlow;
use App\Models\BotFlowSession;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Deal;
use App\Models\User;
use App\Services\Copilot\ChatSender;
use Illuminate\Support\Facades\Log;

/**
 * Native chatbot flows. A flow is a map of blocks (message, question, condition, tag, deal, ai, handoff, end); each block
 * names the next one. The engine runs blocks until one waits for the customer (a question) or the flow ends.
 * Nothing goes out except through ChatSender (opt-out and reply window respected).
 */
class FlowEngine
{
    public const TYPES = ['message', 'question', 'condition', 'tag', 'deal', 'ai', 'handoff', 'end'];
    public const MAX_NODES = 60;
    private const MAX_STEPS = 30;

    /** @return list<string> problems found in the blocks, empty when the flow is valid */
    public static function validate(array $nodes, ?string $start): array
    {
        $errors = [];
        if (!$nodes || count($nodes) > self::MAX_NODES) {
            return [__('A flow needs between 1 and :n blocks.', ['n' => self::MAX_NODES])];
        }
        if (!$start || !isset($nodes[$start])) {
            $errors[] = __('Choose the first block.');
        }
        foreach ($nodes as $id => $n) {
            if (!is_string($id) || !preg_match('/^[a-z0-9_]{1,40}$/', $id) || !is_array($n) || !in_array($n['type'] ?? null, self::TYPES, true)) {
                $errors[] = __('Block :id is invalid.', ['id' => (string) $id]);
                continue;
            }
            foreach (['next', 'yes', 'no'] as $k) {
                if (!empty($n[$k]) && !isset($nodes[$n[$k]])) {
                    $errors[] = __('Block :id points to a block that does not exist.', ['id' => $id]);
                }
            }
            if (in_array($n['type'], ['message', 'question'], true) && trim((string) ($n['text'] ?? '')) === '') {
                $errors[] = __('Block :id needs a text.', ['id' => $id]);
            }
            if ($n['type'] === 'question' && empty($n['var'])) {
                $errors[] = __('Block :id needs a variable name.', ['id' => $id]);
            }
            if ($n['type'] === 'tag' && trim((string) ($n['tag'] ?? '')) === '') {
                $errors[] = __('Block :id needs a tag.', ['id' => $id]);
            }
        }

        return $errors;
    }

    /** Cleans what the editor sent: known keys only, limited lengths. */
    public static function clean(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $id => $n) {
            if (!is_array($n)) {
                continue;
            }
            $c = ['type' => (string) ($n['type'] ?? '')];
            foreach (['text', 'var', 'op', 'value', 'tag', 'title', 'prompt', 'note', 'next', 'yes', 'no'] as $k) {
                if (isset($n[$k]) && is_scalar($n[$k])) {
                    $c[$k] = mb_substr(trim((string) $n[$k]), 0, in_array($k, ['text', 'prompt'], true) ? 1000 : 160);
                }
            }
            if (!empty($n['options']) && is_array($n['options'])) {
                $c['options'] = array_values(array_filter(array_map(fn ($o) => mb_substr(trim((string) $o), 0, 80), array_slice($n['options'], 0, 10))));
            }
            $out[(string) $id] = $c;
        }

        return $out;
    }

    public static function isActive(int $chatId): bool
    {
        return BotFlowSession::where('chat_id', $chatId)->where('status', 'active')->where('updated_at', '>', now()->subHours(12))->exists();
    }

    /** Is a flow talking to this customer (so the AI agent waits)? */
    public static function isActiveFor(int $userId, int $contactId, int $instanceId): bool
    {
        $chatIds = Chat::where('user_id', $userId)->where('contact_id', $contactId)->where('instance_id', $instanceId)->pluck('id');

        return $chatIds->isNotEmpty() && BotFlowSession::whereIn('chat_id', $chatIds)->where('status', 'active')->where('updated_at', '>', now()->subHours(12))->exists();
    }

    /** True when the flow took the message (so the team distribution and greeting wait). */
    public function onInbound(Chat $chat, User $owner, ChatMessage $m): bool
    {
        $text = trim((string) $m->body);
        if ($text === '') {
            return false;
        }
        $s = BotFlowSession::where('chat_id', $chat->id)->first();
        if ($s && $s->status === 'active' && $s->updated_at->gt(now()->subHours(12)) && $s->node) {
            $flow = BotFlow::where('user_id', $owner->id)->find($s->flow_id);
            if ($flow && $flow->active) {
                $this->answer($flow, $s, $chat, $owner, $text);

                return true;
            }
        }
        if ($chat->assigned_to || $chat->needs_human_at || ($s && $s->updated_at->gt(now()->subHours(12)))) {
            return false; // a person is on it, or a flow just ended
        }
        foreach (BotFlow::where('user_id', $owner->id)->where('active', true)->whereIn('trigger', ['keyword', 'first'])->orderBy('id')->get() as $flow) {
            if ($this->matches($flow, $chat, $text)) {
                $this->start($flow, $chat, $owner);

                return true;
            }
        }

        return false;
    }

    private function matches(BotFlow $flow, Chat $chat, string $text): bool
    {
        if ($flow->trigger === 'first') {
            return !ChatMessage::where('chat_id', $chat->id)->where('from_me', true)->exists();
        }
        $t = mb_strtolower($text);
        foreach (array_filter(array_map('trim', explode(',', mb_strtolower((string) $flow->keywords)))) as $k) {
            if ($k !== '' && str_contains($t, $k)) {
                return true;
            }
        }

        return false;
    }

    public function start(BotFlow $flow, Chat $chat, User $owner): BotFlowSession
    {
        $vars = ['name' => (string) ($chat->contact->name ?? $chat->name ?? '')];
        $s = BotFlowSession::updateOrCreate(['chat_id' => $chat->id], ['user_id' => $owner->id, 'flow_id' => $flow->id, 'node' => null, 'vars' => $vars, 'status' => 'active', 'retries' => 0]);
        $this->run($flow, $s, $chat, $owner, $flow->start);

        return $s->fresh();
    }

    private function answer(BotFlow $flow, BotFlowSession $s, Chat $chat, User $owner, string $text): void
    {
        $n = $flow->nodes[$s->node] ?? null;
        if (!$n || $n['type'] !== 'question') {
            $this->finish($s, 'done');

            return;
        }
        $value = $text;
        if (!empty($n['options'])) {
            $i = ctype_digit($text) ? (int) $text - 1 : null;
            $hit = $i !== null && isset($n['options'][$i]) ? $n['options'][$i] : collect($n['options'])->first(fn ($o) => mb_strtolower($o) === mb_strtolower($text));
            if ($hit === null) {
                if ($s->retries >= 1) {
                    $this->finish($s, 'handoff');
                    app(\App\Services\Chat\HumanRequests::class)->request($chat, __('The customer did not pick a valid option.'));

                    return;
                }
                $s->update(['retries' => $s->retries + 1]);
                $this->say($chat, __('Please choose one of the options:') . "\n" . $this->optionsText($n['options']));

                return;
            }
            $value = $hit;
        }
        $vars = (array) $s->vars;
        $vars[$n['var']] = mb_substr($value, 0, 500);
        $s->update(['vars' => $vars, 'node' => null, 'retries' => 0]);
        $this->run($flow, $s, $chat, $owner, $n['next'] ?? null);
    }

    private function run(BotFlow $flow, BotFlowSession $s, Chat $chat, User $owner, ?string $id): void
    {
        try {
            for ($step = 0; $id && $step < self::MAX_STEPS; $step++) {
                $n = $flow->nodes[$id] ?? null;
                if (!$n) {
                    break;
                }
                $vars = (array) $s->fresh()->vars;
                switch ($n['type']) {
                    case 'message':
                        $this->say($chat, $this->fill($n['text'], $vars));
                        $id = $n['next'] ?? null;
                        break;
                    case 'question':
                        $body = $this->fill($n['text'], $vars);
                        $this->say($chat, empty($n['options']) ? $body : $body . "\n" . $this->optionsText($n['options']));
                        $s->update(['node' => $id]);

                        return; // waits for the customer
                    case 'condition':
                        $id = $this->test($n, $vars) ? ($n['yes'] ?? null) : ($n['no'] ?? null);
                        break;
                    case 'tag':
                        $this->tag($chat, $this->fill($n['tag'], $vars));
                        $id = $n['next'] ?? null;
                        break;
                    case 'deal':
                        $this->deal($chat, $owner, $this->fill($n['title'] ?? ($n['text'] ?? __('Deal from the chatbot')), $vars));
                        $id = $n['next'] ?? null;
                        break;
                    case 'ai':
                        $this->ai($chat, $owner, $n['prompt'] ?? '', $vars);
                        $id = $n['next'] ?? null;
                        break;
                    case 'handoff':
                        if (!empty($n['text'])) {
                            $this->say($chat, $this->fill($n['text'], $vars));
                        }
                        $this->finish($s, 'handoff');
                        app(\App\Services\Chat\HumanRequests::class)->request($chat->fresh(), mb_substr($n['note'] ?? __('Chatbot flow handed over'), 0, 150));

                        return;
                    default: // end
                        $id = null;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Flow failed: ' . $e->getMessage(), ['flow_id' => $flow->id, 'chat_id' => $chat->id]);
        }
        $this->finish($s, 'done');
    }

    private function finish(BotFlowSession $s, string $status): void
    {
        $s->update(['status' => $status, 'node' => null]);
    }

    private function say(Chat $chat, string $text): void
    {
        $r = app(ChatSender::class)->send($chat, $text, 'flow');
        if (is_string($r)) {
            throw new \RuntimeException($r);
        }
    }

    private function optionsText(array $options): string
    {
        return collect($options)->map(fn ($o, $i) => ($i + 1) . ') ' . $o)->implode("\n");
    }

    private function fill(string $text, array $vars): string
    {
        return preg_replace_callback('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', fn ($m) => (string) ($vars[$m[1]] ?? ''), $text);
    }

    private function test(array $n, array $vars): bool
    {
        $v = mb_strtolower((string) ($vars[$n['var'] ?? ''] ?? ''));
        $x = mb_strtolower((string) ($n['value'] ?? ''));

        return match ($n['op'] ?? 'equals') {
            'contains' => $x !== '' && str_contains($v, $x),
            'not_empty' => $v !== '',
            'number_gt' => is_numeric($v) && is_numeric($x) && (float) $v > (float) $x,
            default => $v === $x,
        };
    }

    private function tag(Chat $chat, string $name): void
    {
        $tag = $name === '' ? null : \App\Models\ChatTag::where('user_id', $chat->user_id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();
        if ($tag && $chat->tags()->syncWithoutDetaching([$tag->id])['attached']) {
            app(\App\Services\Automation\Automations::class)->fire('tag.added', User::find($chat->user_id), ['chat' => $chat, 'tag_id' => $tag->id]);
        }
    }

    private function deal(Chat $chat, User $owner, string $title): void
    {
        if (!$chat->contact_id || Deal::where('user_id', $owner->id)->where('contact_id', $chat->contact_id)->where('status', 'open')->exists()) {
            return;
        }
        $pipe = app(\App\Services\Pipeline\SalesPipeline::class);
        $pipe->open($pipe->defaultFor($owner), ['title' => mb_substr($title, 0, 160), 'value' => 0, 'contact_id' => $chat->contact_id, 'source' => 'chatbot']);
    }

    private function ai(Chat $chat, User $owner, string $prompt, array $vars): void
    {
        $profile = app(\App\Services\Insights\InsightGenerator::class)->profileFor($owner);
        if (!$profile || trim($prompt) === '') {
            return;
        }
        $r = app(\App\Services\AI\Llm\LlmClient::class)->chat($profile, 'You answer a customer in a chat on behalf of a business. Be brief and polite. Use only the information given; invent no prices or promises.',
            [['role' => 'user', 'content' => $this->fill($prompt, $vars)]]);
        $reply = trim((string) ($r['reply'] ?? ''));
        if ($reply !== '') {
            $this->say($chat, mb_substr($reply, 0, 1000));
        }
    }
}
