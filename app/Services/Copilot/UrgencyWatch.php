<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\CopilotSetting;
use App\Models\UrgencyAlert;
use App\Models\User;
use App\Services\Chat\HumanRequests;
use Illuminate\Support\Str;

/**
 * Real-time alert for a customer who is angry, threatens to complain or sue, wants to cancel or asks for money back. It reads each inbound text
 * with plain rules (no AI call, so nothing is spent and nothing leaves the server), scores it from 0 to 100 and, above the minimum, flags the
 * conversation as "needs a person" and notifies who is in charge. It never answers the customer. The rules are a lexicon in Portuguese, English
 * and Spanish: a message in another language is only caught by its shouting or by the words it shares, so read the numbers as a safety net.
 */
class UrgencyWatch
{
    /** category => [weight, phrases (lower case, no accents)] */
    private const LEXICON = [
        'legal' => [50, ['procon', 'advogado', 'processar', 'justica', 'reclame aqui', 'reclameaqui', 'denunciar', 'denuncia', 'ouvidoria', 'lawyer', 'attorney', 'sue you', 'lawsuit', 'legal action',
            'report you', 'abogado', 'demandar', 'chargeback', 'consumer protection']],
        'cancel' => [35, ['cancelar', 'cancelamento', 'quero cancelar', 'estorno', 'reembolso', 'devolver meu dinheiro', 'devolucao do dinheiro', 'quero meu dinheiro', 'cancel my', 'cancel the', 'cancel it', 'refund',
            'money back', 'cancelar mi', 'reembolsar', 'devolver mi dinero', 'quiero mi dinero']],
        'anger' => [30, ['absurdo', 'pessimo', 'pessima', 'vergonha', 'lixo', 'golpe', 'enganado', 'enganada', 'fraude', 'palhacada', 'inaceitavel', 'nunca mais', 'horrivel', 'ridiculo', 'descaso', 'desrespeito',
            'scam', 'terrible', 'worst', 'unacceptable', 'fraud', 'ridiculous', 'disgusting', 'never again', 'estafa', 'pesimo', 'verguenza', 'inaceptable', 'nunca mas']],
        'urgent' => [25, ['urgente', 'urgencia', 'emergencia', 'imediatamente', 'o quanto antes', 'urgent', 'asap', 'immediately', 'right now', 'emergency', 'ahora mismo', 'inmediatamente']],
    ];

    /** @return array{score:int,level:string,reasons:array<int,string>} */
    public static function analyze(?string $text): array
    {
        $raw = trim((string) $text);
        if ($raw === '') {
            return ['score' => 0, 'level' => 'none', 'reasons' => []];
        }
        $norm = ' ' . trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower(Str::ascii($raw)))) . ' ';
        $score = 0;
        $reasons = [];
        foreach (self::LEXICON as $cat => [$w, $phrases]) {
            foreach ($phrases as $p) {
                if (str_contains($norm, ' ' . $p . ' ') || (mb_strlen($p) >= 6 && str_contains($norm, ' ' . $p))) {
                    $score += $w;
                    $reasons[] = $cat;
                    break; // one hit per category
                }
            }
        }
        // shouting: most of the letters in capitals, or a run of exclamation marks
        $letters = preg_replace('/[^\p{L}]/u', '', $raw);
        if (mb_strlen($letters) >= 12 && mb_strlen(preg_replace('/[^\p{Lu}]/u', '', $letters)) / mb_strlen($letters) >= 0.7) {
            $score += 15;
            $reasons[] = 'shouting';
        } elseif (preg_match('/[!?]{3,}/', $raw)) {
            $score += 10;
            $reasons[] = 'shouting';
        }
        $score = min(100, $score);

        return ['score' => $score, 'level' => $score >= 60 ? 'high' : ($score >= 30 ? 'medium' : 'none'), 'reasons' => array_values(array_unique($reasons))];
    }

    /** Called for every inbound message; returns the alert it raised, if any. */
    public function onInbound(Chat $chat, User $owner, ChatMessage $m): ?UrgencyAlert
    {
        if (!CopilotSetting::where('user_id', $owner->id)->where('urgency_alerts', true)->exists() || $chat->closed_at) {
            return null;
        }
        $r = self::analyze((string) $m->body);
        if ($r['score'] < (int) config('copilot.urgency.min_score', 35)) {
            return null;
        }
        $recent = UrgencyAlert::where('chat_id', $chat->id)->where('created_at', '>', now()->subHours((int) config('copilot.urgency.cooldown_hours', 6)))->exists();
        if ($recent) {
            return null;
        }
        $alert = UrgencyAlert::create(['user_id' => $owner->id, 'chat_id' => $chat->id, 'message_id' => $m->id, 'score' => $r['score'], 'level' => $r['level'], 'reasons' => $r['reasons']]);
        app(HumanRequests::class)->request($chat->fresh(), __('Urgent: :why', ['why' => implode(', ', array_map(fn ($x) => self::label($x), $r['reasons']))]));

        return $alert;
    }

    public static function label(string $reason): string
    {
        return match ($reason) {
            'legal' => __('legal threat'), 'cancel' => __('wants to cancel or a refund'), 'anger' => __('angry'), 'urgent' => __('asks for urgency'), default => __('shouting'),
        };
    }

    /** @return array<int,array<string,mixed>> */
    public function list(int $userId, int $days = 7, bool $onlyOpen = true, int $limit = 50): array
    {
        $q = UrgencyAlert::where('user_id', $userId)->where('created_at', '>=', now()->subDays($days))->latest('id')->limit($limit);
        $rows = $q->get();
        $chats = Chat::whereIn('id', $rows->pluck('chat_id'))->get()->keyBy('id');
        $out = [];
        foreach ($rows as $a) {
            $chat = $chats[$a->chat_id] ?? null;
            $open = !$a->handled_at && $chat && $chat->needs_human_at && !$chat->closed_at;
            if ($onlyOpen && !$open) {
                continue;
            }
            $out[] = ['id' => $a->id, 'chat_id' => $a->chat_id, 'name' => $chat?->displayName(), 'score' => (int) $a->score, 'level' => $a->level, 'reasons' => $a->reasons ?? [],
                'open' => $open, 'at' => $a->created_at->toIso8601String()];
        }

        return $out;
    }

    public function handle(UrgencyAlert $a): void
    {
        $a->update(['handled_at' => now()]);
    }
}
