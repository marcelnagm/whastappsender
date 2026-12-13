<?php

namespace App\Services\Analytics;

use App\Models\ChatMessage;

/**
 * What customers talk about: the words that show up in the most conversations (each word counted once per chat), against the previous period,
 * so a topic that is rising stands out. Counting only: no AI, nothing leaves the server. Common words in English, Portuguese and Spanish are ignored.
 */
class ConversationTopics
{
    public const MAX_MESSAGES = 30000;
    public const MIN_CHATS = 3;

    private const STOP = 'a o e é de do da dos das em no na nos nas um uma uns umas que se por para com sem mais menos muito muita como mas ou ao aos já não nao sim tem tenho temos ter foi ser está esta estou estão são sou eu você voce vocês nós ele ela eles elas meu minha seu sua isso isto esse essa este aqui ali lá então entao também tambem quando onde qual quais quem porque pra pro obrigado obrigada bom boa dia tarde noite olá ola oi tudo bem favor por favor fazer vou vai quero queria posso pode podem gostaria '
        . 'the and for you your with that this have has had are was were not but can will would could from they them their what when where which who how why please thanks thank hello hi hey yes just want need like get got any all out about there here been being also than then into over some more very much too its our ours mine '
        . 'los las una unos unas del por con para que como pero sin muy más esto esta este eso esa ese hola gracias buenos buenas día dias tengo tiene quiero necesito puede favor está estoy son soy';

    public function report(int $userId, ?int $days = null, int $limit = 20, ?\Carbon\Carbon $until = null): array
    {
        $days = Period::days($days, 30);
        $now = $until ?? now();
        $cut = $now->copy()->subDays($days)->startOfDay();
        $from = $now->copy()->subDays($days * 2)->startOfDay();
        $stop = array_flip(preg_split('/\s+/', trim(self::STOP)));
        $cur = [];
        $prev = [];
        $curChats = [];
        $prevChats = [];
        $q = ChatMessage::where('user_id', $userId)->where('from_me', false)->where('type', 'text')->whereNotNull('body')->where('created_at', '>=', $from)->when($until, fn ($q) => $q->where('created_at', '<=', $until))->orderByDesc('id')->limit(self::MAX_MESSAGES);
        foreach ($q->get(['chat_id', 'body', 'created_at']) as $m) {
            $isCur = $m->created_at >= $cut;
            if ($isCur) {
                $curChats[$m->chat_id] = true;
            } else {
                $prevChats[$m->chat_id] = true;
            }
            $text = preg_replace('~https?://\S+|\d+~u', ' ', mb_strtolower((string) $m->body));
            preg_match_all('/\p{L}{4,}/u', $text, $w);
            foreach (array_unique($w[0]) as $word) {
                if (isset($stop[$word])) {
                    continue;
                }
                if ($isCur) {
                    $cur[$word][$m->chat_id] = true;
                } else {
                    $prev[$word][$m->chat_id] = true;
                }
            }
        }
        $total = count($curChats);
        $list = [];
        foreach ($cur as $word => $chats) {
            $n = count($chats);
            if ($n < self::MIN_CHATS) {
                continue;
            }
            $before = count($prev[$word] ?? []);
            $list[] = ['topic' => $word, 'chats' => $n, 'share_pct' => $total ? round($n / $total * 100, 1) : null, 'previous_chats' => $before,
                'trend' => $before === 0 ? 'new' : ($n >= $before * 1.5 ? 'rising' : ($n * 1.5 <= $before ? 'falling' : 'steady'))];
        }
        usort($list, fn ($a, $b) => [$b['chats'], $a['topic']] <=> [$a['chats'], $b['topic']]);
        $rising = array_values(array_filter($list, fn ($r) => in_array($r['trend'], ['new', 'rising'], true)));

        return ['days' => $days, 'chats' => $total, 'min_chats' => self::MIN_CHATS, 'top' => $list[0]['topic'] ?? null, 'rising' => array_slice(array_column($rising, 'topic'), 0, 5), 'topics' => array_slice($list, 0, max(1, min($limit, 100)))];
    }
}
