<?php

namespace App\Services\Analytics;

use App\Models\ChatMessage;

/** When customers write: inbound messages by hour of the day and weekday, to plan who is online. Times are in the app time zone. */
class PeakHours
{
    public function report(int $userId, ?int $days = null): array
    {
        $hours = array_fill(0, 24, 0);
        $weekdays = array_fill(0, 7, 0);
        $slots = [];
        $total = 0;
        ChatMessage::where('user_id', $userId)->where('from_me', false)->where('created_at', '>=', Period::since($days))->select('id', 'created_at', 'message_timestamp')->chunkById(500, function ($rows) use (&$hours, &$weekdays, &$slots, &$total) {
            foreach ($rows as $m) {
                $t = $m->message_timestamp ?: $m->created_at;
                $t = \Carbon\Carbon::parse($t);
                $hours[$t->hour]++;
                $weekdays[$t->dayOfWeek]++;
                $slots[$t->dayOfWeek . '-' . $t->hour] = ($slots[$t->dayOfWeek . '-' . $t->hour] ?? 0) + 1;
                $total++;
            }
        });
        arsort($slots);
        $top = [];
        foreach (array_slice($slots, 0, 5, true) as $k => $n) {
            [$d, $h] = explode('-', $k);
            $top[] = ['weekday' => (int) $d, 'hour' => (int) $h, 'messages' => $n];
        }

        return ['days' => Period::days($days), 'messages' => $total, 'busiest_hour' => $total ? (int) array_search(max($hours), $hours) : null, 'busiest_weekday' => $total ? (int) array_search(max($weekdays), $weekdays) : null,
            'by_hour' => $hours, 'by_weekday' => $weekdays, 'top_slots' => $top];
    }
}
