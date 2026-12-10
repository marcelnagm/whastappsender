<?php

namespace App\Services\Analytics;

use Illuminate\Support\Facades\DB;

/** When campaign messages get answered: the share of contacts that wrote back, by hour of day and by weekday of the send. */
class BestSendWindow
{
    public const MIN_SAMPLE = 3; // a slot with fewer messages than this is too small to recommend

    public function report(int $userId, ?int $days = null): array
    {
        $rows = DB::table('whatsapp_job as j')->where('j.user_id', $userId)->whereNotNull('j.campaign_id')->where('j.status', 'processado')
            ->where('j.created_at', '>=', Period::since($days))
            ->selectRaw('j.created_at as at')
            ->selectRaw('exists (select 1 from chats ch join chat_messages m on m.chat_id = ch.id where ch.contact_id = j.contact_id and ch.user_id = j.user_id and m.from_me = 0 and m.created_at >= j.created_at) as answered')
            ->cursor();
        $hours = array_fill(0, 24, ['sent' => 0, 'answered' => 0]);
        $wd = array_fill(1, 7, ['sent' => 0, 'answered' => 0]);
        foreach ($rows as $r) {
            $t = \Carbon\Carbon::parse($r->at);
            $a = (int) (bool) $r->answered;
            $hours[$t->hour]['sent']++;
            $hours[$t->hour]['answered'] += $a;
            $wd[$t->dayOfWeekIso]['sent']++;
            $wd[$t->dayOfWeekIso]['answered'] += $a;
        }
        $fmt = function (array $slots, string $key) {
            $out = [];
            foreach ($slots as $k => $s) {
                $out[] = [$key => $k, 'sent' => $s['sent'], 'answered' => $s['answered'], 'answer_pct' => $s['sent'] > 0 ? round($s['answered'] / $s['sent'] * 100, 1) : null];
            }

            return $out;
        };
        $byHour = $fmt($hours, 'hour');
        $byDay = $fmt($wd, 'weekday');
        $best = function (array $list) {
            $ok = array_values(array_filter($list, fn ($s) => $s['sent'] >= self::MIN_SAMPLE && $s['answered'] > 0));
            usort($ok, fn ($a, $b) => [$b['answer_pct'], $b['sent']] <=> [$a['answer_pct'], $a['sent']]);

            return $ok[0] ?? null;
        };
        $bh = $best($byHour);
        $bd = $best($byDay);

        return ['days' => Period::days($days), 'messages' => array_sum(array_column($byHour, 'sent')), 'min_sample' => self::MIN_SAMPLE,
            'best_hour' => $bh ? $bh['hour'] : null, 'best_weekday' => $bd ? $bd['weekday'] : null, 'by_hour' => $byHour, 'by_weekday' => $byDay];
    }
}
