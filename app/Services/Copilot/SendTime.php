<?php

namespace App\Services\Copilot;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * When does this person usually write to us? From the hours of their own messages (a burst counts once per hour) we take the three busiest
 * hours; with too little history of the contact the account's overall pattern is used, and with too little of that nothing is claimed.
 * It reads hours of the day only (not weekdays), in the server timezone, like the quiet hours of the follow-up agent.
 */
class SendTime
{
    /** @return array{hours:array<int,int>,source:string,samples:int,histogram:array<int,int>} source is contact | account | none */
    public function forContact(int $userId, ?int $contactId): array
    {
        $cMin = (int) config('copilot.send_time.min_contact_samples', 3);
        if ($contactId) {
            $h = $this->histogram($userId, $contactId);
            if (array_sum($h) >= $cMin) {
                return $this->result($h, 'contact');
            }
        }
        $h = $this->histogram($userId, null);
        if (array_sum($h) >= (int) config('copilot.send_time.min_account_samples', 20)) {
            return $this->result($h, 'account');
        }

        return ['hours' => [], 'source' => 'none', 'samples' => array_sum($h), 'histogram' => $h];
    }

    /** True when sending now matches the pattern (within one hour of a busy hour); true too when there is no pattern to follow. */
    public function isGoodNow(int $userId, ?int $contactId, ?Carbon $at = null): bool
    {
        $r = $this->forContact($userId, $contactId);
        if (!$r['hours']) {
            return true;
        }
        $now = (int) ($at ?? now())->format('G');
        foreach ($r['hours'] as $h) {
            $d = abs($now - $h);
            if (min($d, 24 - $d) <= 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int,int> messages per hour 0..23 */
    public function histogram(int $userId, ?int $contactId): array
    {
        $since = now()->subDays((int) config('copilot.send_time.days', 180));
        $q = DB::table('chat_messages')->join('chats', 'chats.id', '=', 'chat_messages.chat_id')
            ->where('chat_messages.user_id', $userId)->where('chat_messages.from_me', false)->where('chat_messages.deleted', false)
            ->where('chat_messages.message_timestamp', '>=', $since);
        if ($contactId) {
            $q->where('chats.contact_id', $contactId);
        }
        $seen = [];
        $hist = array_fill(0, 24, 0);
        foreach ($q->orderBy('chat_messages.message_timestamp')->limit(20000)->get(['chat_messages.chat_id', 'chat_messages.message_timestamp']) as $row) {
            $t = Carbon::parse($row->message_timestamp);
            $key = $row->chat_id . '|' . $t->format('Y-m-d-G');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $hist[(int) $t->format('G')]++;
        }

        return $hist;
    }

    private function result(array $hist, string $source): array
    {
        $order = $hist;
        arsort($order);
        $hours = array_keys(array_filter(array_slice($order, 0, 3, true), fn ($n) => $n > 0));
        sort($hours);

        return ['hours' => array_values($hours), 'source' => $source, 'samples' => array_sum($hist), 'histogram' => $hist];
    }
}
