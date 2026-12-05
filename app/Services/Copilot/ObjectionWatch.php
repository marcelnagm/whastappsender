<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\CopilotSetting;
use App\Models\Deal;
use App\Models\Objection;
use App\Models\User;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Insights\InsightGenerator;
use Illuminate\Support\Str;

/**
 * Why customers hesitate: price, timing, "let me think", someone else decides, trust, no interest, no budget. With "Track objections" on, each
 * inbound text is matched against a lexicon in Portuguese, English and Spanish (no AI: free and instant) and the objection is recorded with a
 * short masked snippet. The report shows which objections are most common and how the deals of those customers ended. On request the AI agent
 * drafts a reply to the customer's latest objection; nothing is ever sent by itself.
 */
class ObjectionWatch
{
    /** category => phrases (lower case, no accents) matched as whole words */
    public const LEXICON = [
        'price' => ['caro', 'muito caro', 'esta caro', 'preco alto', 'mais barato', 'desconto', 'valor alto', 'expensive', 'too expensive', 'cheaper', 'discount', 'too much', 'costoso', 'muy caro', 'precio alto', 'mas barato', 'descuento'],
        'timing' => ['agora nao', 'mais tarde', 'proximo mes', 'semana que vem', 'ano que vem', 'nao e o momento', 'not now', 'maybe later', 'next month', 'next year', 'not the right time', 'ahora no', 'mas adelante', 'otro momento', 'el proximo mes'],
        'think' => ['vou pensar', 'preciso pensar', 'deixa eu pensar', 'deixa eu ver', 'vou avaliar', 'let me think', 'i will think', 'need to think', 'i ll think', 'lo voy a pensar', 'necesito pensarlo', 'dejame pensar'],
        'authority' => ['falar com meu socio', 'falar com minha esposa', 'falar com meu marido', 'falar com meu chefe', 'minha diretoria', 'preciso consultar', 'my boss', 'my partner', 'my wife', 'my husband', 'talk to my team', 'check with my', 'consultar con mi', 'hablar con mi socio', 'mi jefe'],
        'trust' => ['golpe', 'e confiavel', 'nao conheco', 'e seguro', 'tem garantia', 'scam', 'is it safe', 'is it legit', 'do not trust', 'es seguro', 'no confio', 'estafa', 'es confiable'],
        'no_interest' => ['nao tenho interesse', 'sem interesse', 'nao preciso', 'nao quero', 'not interested', 'do not need', 'no thanks', 'no me interesa', 'no necesito', 'no quiero'],
        'budget' => ['sem dinheiro', 'sem verba', 'sem orcamento', 'nao tenho orcamento', 'nao tenho como pagar', 'no budget', 'cannot afford', 'can t afford', 'sin presupuesto', 'no tengo dinero', 'no puedo pagar'],
    ];

    public function __construct(private LlmClient $llm, private InsightGenerator $agents)
    {
    }

    /** @return array<int,string> categories found in the text (one hit per category) */
    public static function classify(string $text): array
    {
        $hay = ' ' . trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text)))) . ' ';
        $hit = [];
        foreach (self::LEXICON as $cat => $phrases) {
            foreach ($phrases as $p) {
                if (str_contains($hay, ' ' . $p . ' ')) {
                    $hit[] = $cat;
                    break;
                }
            }
        }

        return $hit;
    }

    public function onInbound(Chat $chat, User $owner, ChatMessage $m): int
    {
        if (!$m->body || $m->from_me || !CopilotSetting::where('user_id', $owner->id)->where('track_objections', true)->exists()) {
            return 0;
        }
        $n = 0;
        foreach (self::classify((string) $m->body) as $cat) {
            $row = Objection::firstOrCreate(['message_id' => $m->id, 'category' => $cat], ['user_id' => $owner->id, 'chat_id' => $chat->id, 'contact_id' => $chat->contact_id,
                'snippet' => mb_substr(PiiMasker::mask((string) $m->body)[0], 0, 200)]);
            $n += $row->wasRecentlyCreated ? 1 : 0;
        }

        return $n;
    }

    /** Objections per category in the last N days with the outcome of the deals of those customers. */
    public function report(int $userId, int $days = 30): array
    {
        $rows = Objection::where('user_id', $userId)->where('created_at', '>=', now()->subDays($days))->get();
        $list = $rows->groupBy('category')->map(function ($g, $cat) use ($userId) {
            $contacts = $g->pluck('contact_id')->filter()->unique()->values();
            $deals = $contacts->isEmpty() ? collect() : Deal::where('user_id', $userId)->whereIn('contact_id', $contacts)->whereIn('status', ['won', 'lost'])->get(['status']);

            return ['category' => (string) $cat, 'label' => self::label((string) $cat), 'count' => $g->count(), 'conversations' => $g->pluck('chat_id')->unique()->count(), 'customers' => $contacts->count(),
                'deals_won' => $deals->where('status', 'won')->count(), 'deals_lost' => $deals->where('status', 'lost')->count(), 'examples' => $g->sortByDesc('id')->take(3)->pluck('snippet')->values()->all()];
        })->sortByDesc('count')->values()->all();

        return ['days' => $days, 'total' => $rows->count(), 'objections' => $list];
    }

    public static function label(string $cat): string
    {
        return match ($cat) {
            'price' => __('Price'), 'timing' => __('Timing'), 'think' => __('Needs to think'), 'authority' => __('Someone else decides'),
            'trust' => __('Trust'), 'no_interest' => __('No interest'), default => __('No budget'),
        };
    }

    /**
     * A draft reply to the latest objection of the conversation, for a person to edit. Nothing is sent.
     *
     * @return array{category:string,label:string,objection:string,draft:string}
     */
    public function suggestReply(Chat $chat, User $owner): array
    {
        $o = Objection::where('chat_id', $chat->id)->where('user_id', $owner->id)->latest('id')->first();
        if (!$o) {
            throw new LlmException(__('No objection recorded in this conversation.'));
        }
        if (!($profile = $this->agents->profileFor($owner))) {
            throw new LlmException(__('Create and turn on an AI agent (with its API key) to draft replies.'));
        }
        $msgs = ChatMessage::where('chat_id', $chat->id)->where('deleted', false)->whereNotNull('body')->where('body', '!=', '')->orderByDesc('id')->limit(10)->get()->reverse();
        $lines = $msgs->map(fn ($m) => ($m->from_me ? 'US' : 'CUSTOMER') . ': ' . PiiMasker::mask(mb_substr((string) $m->body, 0, 300))[0])->implode("\n");
        $system = 'You help a salesperson answer a customer objection (' . $o->category . '). Write ONE short, honest, respectful WhatsApp reply (at most 3 sentences) in the language of the customer. '
            . 'Acknowledge the concern, answer it with what the conversation shows and move the conversation forward with a question. Never invent prices, discounts, deadlines or guarantees, never pressure. Answer ONLY with the reply text.';
        $r = $this->llm->chat($profile, $system, [['role' => 'user', 'content' => $lines]]);
        AiUsageLog::record($owner->id, 'copilot_objection', $profile, $profile->provider, $profile->model, $r['tokens_in'] ?? null, $r['tokens_out'] ?? null);
        $draft = trim((string) $r['reply']);
        if ($draft === '') {
            throw new LlmException(__('The AI agent could not draft a reply.'));
        }

        return ['category' => $o->category, 'label' => self::label($o->category), 'objection' => (string) $o->snippet, 'draft' => mb_substr($draft, 0, 600)];
    }
}
