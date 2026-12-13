<?php

namespace App\Services\Dashboard;

use App\Models\Instance;
use App\Models\OwnerNotificationSetting;
use App\Models\User;
use App\Services\Chat\ChatMessageRecorder;
use App\Services\Copilot\ChatSender;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** The dashboard briefing as a short text, sent to the owner every morning by e-mail and/or to their own WhatsApp. */
class DailySummary
{
    /** @return array{subject:string,body:string} */
    public function text(User $owner): array
    {
        $in = app(Overview::class)->for($owner)['insights'];
        $lines = [__('Good morning, :name', ['name' => $owner->name]), ''];
        if (($in['health']['score'] ?? null) !== null) {
            $lines[] = __('CRM health: :score/100', ['score' => $in['health']['score']]);
        }
        foreach ($in['briefing'] as $b) {
            $lines[] = '• ' . $b['text'];
        }
        $k = collect($in['kpis'] ?? [])->keyBy('key');
        if ($k->has('revenue')) {
            $lines[] = '';
            $lines[] = __('Closed revenue, last 14 days: :v', ['v' => number_format((float) $k['revenue']['now'], 2)]);
        }
        $lines[] = '';
        $lines[] = url('/');

        return ['subject' => __('Your day · :date', ['date' => now()->format('Y-m-d')]), 'body' => implode("\n", $lines)];
    }

    /** @return array<int,string> the channels it went out on */
    public function deliver(User $owner, OwnerNotificationSetting $s): array
    {
        $t = $this->text($owner);
        $sent = [];
        if ($s->daily_email && $owner->email) {
            Mail::raw($t['body'], fn ($m) => $m->to($owner->email)->subject($t['subject']));
            $sent[] = 'email';
        }
        if ($s->daily_whatsapp && $s->whatsapp_to) {
            $inst = Instance::where('user_id', $owner->id)->where('channel', 'whatsapp')->where('status', 'connected')->first();
            if (!$inst) {
                throw new \RuntimeException(__('No connected WhatsApp number to send the summary from.'));
            }
            $chat = app(ChatMessageRecorder::class)->findOrCreateChat($inst, preg_replace('/\D/', '', $s->whatsapp_to) . '@s.whatsapp.net');
            $r = app(ChatSender::class)->send($chat, $t['subject'] . "\n\n" . $t['body'], 'daily_summary');
            if (is_string($r)) {
                throw new \RuntimeException($r);
            }
            $sent[] = 'whatsapp';
        }

        return $sent;
    }

    /** @return array{sent:int,failed:int} */
    public function runDue($now = null): array
    {
        $now ??= now();
        $res = ['sent' => 0, 'failed' => 0];
        foreach (OwnerNotificationSetting::where('daily_enabled', true)->get() as $s) {
            if ($now->hour < $s->daily_hour || ($s->daily_last_on && $s->daily_last_on->isSameDay($now))) {
                continue;
            }
            $owner = User::find($s->user_id);
            if (!$owner) {
                continue;
            }
            try {
                $this->deliver($owner, $s);
                $s->forceFill(['daily_last_on' => $now->toDateString(), 'daily_last_error' => null])->save();
                $res['sent']++;
            } catch (Throwable $e) {
                $s->forceFill(['daily_last_on' => $now->toDateString(), 'daily_last_error' => mb_substr($e->getMessage(), 0, 400)])->save(); // once a day, not every hour
                $res['failed']++;
            }
        }

        return $res;
    }
}
