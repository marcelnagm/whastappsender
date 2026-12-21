<?php

namespace App\Services\Campaigns;

use App\Jobs\GenerateCampaignItemJobsJob;
use App\Models\AbTest;
use App\Models\CampaignItem;
use App\Models\Deal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A/B test of campaign messages (WhatsApp). 2-4 existing messages compete on a random sample of the audience; each person in the
 * sample gets exactly one variant. After the window, the variant with the best rate (delivered, read, reply or conversion) is
 * the leader, and its message can be sent to everyone who was left out of the sample (by hand or automatically when the
 * difference is statistically significant).
 */
class AbTests
{
    public const METRICS = ['delivered', 'read', 'reply', 'conversion'];
    private const DELIVERED = ['DELIVERED', 'DELIVERED_ACK', 'READ', 'PLAYED', 'delivered', 'delivery_ack', 'read', 'played'];
    private const READ = ['READ', 'PLAYED', 'read', 'played'];
    private const CONVERSION_DAYS = 14;

    public function __construct(private CampaignAudience $audiences, private CampaignApproval $approval)
    {
    }

    public function create(User $owner, array $data): AbTest
    {
        $d = Validator::make($data, [
            'name' => 'required|string|min:2|max:120',
            'variants' => 'required|array|min:2|max:4',
            'variants.*' => 'integer|distinct',
            'audience' => 'nullable|array',
            'sample_pct' => 'sometimes|integer|min:5|max:100',
            'metric' => ['sometimes', Rule::in(self::METRICS)],
            'window_hours' => 'sometimes|integer|min:1|max:720',
            'auto_send_winner' => 'sometimes|boolean',
        ])->validate();
        $items = CampaignItem::where('user_id', $owner->id)->whereIn('id', $d['variants'])->get();
        if ($items->count() !== count($d['variants'])) {
            throw ValidationException::withMessages(['variants' => __('Every variant must be one of your campaign messages.')]);
        }
        foreach ($items as $i) {
            if ($i->welcome_enabled || $i->launched_at) {
                throw ValidationException::withMessages(['variants' => __('Variants must be new messages: not a welcome flow and not already sent.')]);
            }
        }
        $aud = CampaignAudience::normalize($d['audience'] ?? ['channels' => ['whatsapp']]);
        $aud['channels'] = ['whatsapp'];
        unset($aud['ab'], $aud['ab_rest']);

        return AbTest::create(['user_id' => $owner->id, 'name' => trim($d['name']), 'audience' => $aud, 'variants' => array_map('intval', $d['variants']), 'sample_pct' => $d['sample_pct'] ?? 20,
            'metric' => $d['metric'] ?? 'reply', 'window_hours' => $d['window_hours'] ?? 24, 'auto_send_winner' => (bool) ($d['auto_send_winner'] ?? false), 'status' => 'draft']);
    }

    /** Splits the sample at random (stable for the test) and launches every variant to its own slice. */
    public function start(AbTest $t): AbTest
    {
        if ($t->status !== 'draft') {
            throw ValidationException::withMessages(['status' => __('This test was already started.')]);
        }
        $items = CampaignItem::where('user_id', $t->user_id)->whereIn('id', $t->variants)->get()->keyBy('id');
        foreach ($items as $i) {
            if ($blocked = $this->approval->launchBlocker($i)) {
                throw ValidationException::withMessages(['variants' => $blocked]);
            }
        }
        if (\Illuminate\Support\Facades\Cache::has('system_panic_mode')) {
            throw ValidationException::withMessages(['status' => __('Sending is paused (panic mode).')]);
        }
        $ids = $this->audiences->query((int) $t->user_id, (array) $t->audience, 'whatsapp')->pluck('contacts.id')->all();
        $total = count($ids);
        $n = count($t->variants);
        $sample = (int) max($n * 2, min($total, (int) ceil($total * $t->sample_pct / 100)));
        if ($total < $n * 2) {
            throw ValidationException::withMessages(['audience' => __('The audience is too small for this test.')]);
        }
        mt_srand((int) $t->id * 7919);
        shuffle($ids);
        mt_srand();
        $rows = [];
        foreach (array_slice($ids, 0, $sample) as $k => $cid) {
            $rows[] = ['ab_test_id' => $t->id, 'contact_id' => $cid, 'item_id' => $t->variants[$k % $n]];
        }
        DB::transaction(function () use ($rows, $t) {
            foreach (array_chunk($rows, 500) as $c) {
                DB::table('ab_assignments')->insert($c);
            }
            $t->update(['status' => 'running', 'started_at' => now()]);
        });
        foreach ($t->variants as $vid) {
            $item = $items[$vid];
            $aud = (array) $t->audience + [];
            $aud['ab'] = ['test' => $t->id, 'item' => $vid];
            $this->approval->setAudience($item, $aud);
            $this->approval->markLaunched($item->fresh());
            GenerateCampaignItemJobsJob::dispatch((int) $vid)->onQueue('default');
        }

        return $t->fresh();
    }

    /** @return array{variants:array,metric:string,leader:?int,significant:bool,p_value:?float,ready:bool,window_ends_at:?string} */
    public function results(AbTest $t): array
    {
        $out = [];
        $start = $t->started_at;
        $end = $start ? $start->copy()->addHours($t->window_hours) : null;
        foreach ($t->variants as $vid) {
            $contacts = DB::table('ab_assignments')->where('ab_test_id', $t->id)->where('item_id', $vid)->pluck('contact_id')->all();
            $jobs = DB::table('whatsapp_job')->where('campaign_item_id', $vid)->whereIn('contact_id', $contacts ?: [0]);
            $sent = (clone $jobs)->where('status', 'processado')->pluck('evolution_status', 'contact_id');
            $delivered = $sent->filter(fn ($s) => in_array($s, self::DELIVERED, true))->count();
            $read = $sent->filter(fn ($s) => in_array($s, self::READ, true))->count();
            $replied = $conv = 0;
            if ($start && $sent->isNotEmpty()) {
                $sentIds = $sent->keys()->all();
                foreach (array_chunk($sentIds, 500) as $chunk) {
                    $replied += DB::table('chat_messages')->join('chats', 'chats.id', '=', 'chat_messages.chat_id')->whereIn('chats.contact_id', $chunk)
                        ->where('chat_messages.from_me', false)->where('chat_messages.message_timestamp', '>=', $start)->where('chat_messages.message_timestamp', '<=', $end)->distinct()->count('chats.contact_id');
                    $conv += Deal::where('user_id', $t->user_id)->whereIn('contact_id', $chunk)->where('status', 'won')->where('closed_at', '>=', $start)->where('closed_at', '<=', $start->copy()->addDays(self::CONVERSION_DAYS))->distinct()->count('contact_id');
                }
            }
            $n = $sent->count();
            $count = ['delivered' => $delivered, 'read' => $read, 'reply' => $replied, 'conversion' => $conv][$t->metric];
            $item = CampaignItem::find($vid, ['id', 'name']);
            $out[] = ['item_id' => $vid, 'name' => $item?->name, 'assigned' => count($contacts), 'sent' => $n, 'delivered' => $delivered, 'read' => $read, 'replied' => $replied, 'converted' => $conv,
                'rate_pct' => $n ? round($count / $n * 100, 1) : null, '_x' => $count, '_n' => $n];
        }
        usort($out, fn ($a, $b) => ($b['rate_pct'] ?? -1) <=> ($a['rate_pct'] ?? -1));
        $leader = null;
        $p = null;
        $sig = false;
        if (count($out) >= 2 && $out[0]['rate_pct'] !== null && $out[0]['rate_pct'] > ($out[1]['rate_pct'] ?? -1)) {
            $leader = $out[0]['item_id'];
            $p = self::pValue($out[0]['_x'], $out[0]['_n'], $out[1]['_x'], $out[1]['_n']);
            $sig = $p !== null && $p < 0.05 && $out[0]['_n'] >= 30 && $out[1]['_n'] >= 30;
        }
        $variants = array_map(function ($r) {
            unset($r['_x'], $r['_n']);

            return $r;
        }, $out);

        return ['variants' => $variants, 'metric' => $t->metric, 'leader' => $leader, 'significant' => $sig, 'p_value' => $p !== null ? round($p, 4) : null,
            'ready' => $end ? now()->greaterThanOrEqualTo($end) : false, 'window_ends_at' => $end?->toIso8601String()];
    }

    /** Two-sided two-proportion z-test. */
    public static function pValue(int $x1, int $n1, int $x2, int $n2): ?float
    {
        if ($n1 < 1 || $n2 < 1) {
            return null;
        }
        $p = ($x1 + $x2) / ($n1 + $n2);
        $se = sqrt($p * (1 - $p) * (1 / $n1 + 1 / $n2));
        if ($se == 0) {
            return 1.0;
        }
        $z = abs($x1 / $n1 - $x2 / $n2) / $se;
        // 2 * (1 - Phi(z)), Abramowitz-Stegun 26.2.17
        $t = 1 / (1 + 0.2316419 * $z);
        $d = 0.3989423 * exp(-$z * $z / 2);
        $tail = $d * $t * (0.3193815 + $t * (-0.3565638 + $t * (1.781478 + $t * (-1.821256 + $t * 1.330274))));

        return min(1.0, 2 * $tail);
    }

    /** Sends the winner (given, or the current leader) to everyone left out of the sample. */
    public function sendWinner(AbTest $t, ?int $itemId = null): AbTest
    {
        if ($t->status !== 'running') {
            throw ValidationException::withMessages(['status' => __('Only a running test can send its winner.')]);
        }
        $itemId ??= $this->results($t)['leader'];
        if (!$itemId || !in_array($itemId, $t->variants, true)) {
            throw ValidationException::withMessages(['item_id' => __('There is no winner yet: choose a variant.')]);
        }
        $src = CampaignItem::where('user_id', $t->user_id)->findOrFail($itemId);
        $aud = (array) $t->audience;
        $aud['ab_rest'] = $t->id;
        $rest = $this->audiences->count((int) $t->user_id, $aud)['total'];
        $copy = CampaignItem::create(['name' => mb_substr($src->name . ' (winner)', 0, 250), 'text' => $src->text, 'image' => $src->image, 'user_id' => $t->user_id, 'campaign_id' => $src->campaign_id]);
        $copy->forceFill(['approval_status' => CampaignApproval::APPROVED, 'audience' => $aud, 'audience_count' => $rest])->save();
        $this->approval->markLaunched($copy->fresh());
        $t->update(['status' => 'completed', 'winner_item_id' => $itemId, 'rest_item_id' => $copy->id, 'rest_count' => $rest, 'completed_at' => now()]);
        if ($rest > 0) {
            GenerateCampaignItemJobsJob::dispatch((int) $copy->id)->onQueue('default');
        }

        return $t->fresh();
    }

    public function cancel(AbTest $t): AbTest
    {
        abort_if(in_array($t->status, ['completed', 'cancelled'], true), 422, 'Already finished.');
        $t->update(['status' => 'cancelled', 'completed_at' => now()]);

        return $t;
    }

    /** Scheduled: tests whose window ended and that may send their winner on their own (only when the difference is significant). @return int sent */
    public function autoSend(): int
    {
        $n = 0;
        AbTest::where('status', 'running')->where('auto_send_winner', true)->get()->each(function (AbTest $t) use (&$n) {
            $r = $this->results($t);
            if ($r['ready'] && $r['significant'] && $r['leader']) {
                $this->sendWinner($t, $r['leader']);
                $n++;
            }
        });

        return $n;
    }

    public function present(AbTest $t, bool $withResults = true): array
    {
        return ['id' => $t->id, 'name' => $t->name, 'status' => $t->status, 'variants' => $t->variants, 'sample_pct' => $t->sample_pct, 'metric' => $t->metric, 'window_hours' => $t->window_hours,
            'auto_send_winner' => $t->auto_send_winner, 'audience' => $t->audience, 'started_at' => optional($t->started_at)->toIso8601String(), 'winner_item_id' => $t->winner_item_id, 'rest_item_id' => $t->rest_item_id, 'rest_count' => $t->rest_count]
            + ($withResults && $t->started_at ? ['results' => $this->results($t)] : []);
    }
}
