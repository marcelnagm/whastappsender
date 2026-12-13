<?php

namespace App\Services\Dashboard;

use App\Models\OwnerNotificationSetting;
use App\Models\User;
use App\Notifications\AutomationNotice;
use Illuminate\Support\Facades\Mail;

/**
 * Tells the owner when something slips, once per event: the CRM health falls to a lower band, leads waiting for an answer pass the limit
 * they chose, or the month goal stops being on track. In the bell, and by e-mail when asked. Each rule re-arms when the problem is gone.
 */
class ProactiveAlerts
{
    private const BANDS = ['critical' => 0, 'attention' => 1, 'good' => 2, 'great' => 3];

    /** @return array<int,string> the messages sent */
    public function check(User $owner, OwnerNotificationSetting $s, $now = null): array
    {
        $now ??= now();
        $in = app(Overview::class)->for($owner)['insights'];
        $st = $s->alert_state ?? [];
        $out = [];
        $msgs = [];

        $band = $in['health']['status'] ?? null;
        $was = $st['health'] ?? null;
        if ($band !== null) {
            if ($was !== null && self::BANDS[$band] < self::BANDS[$was]) {
                $msgs[] = [__('CRM health fell to :status (:score/100).', ['status' => $this->label($band), 'score' => $in['health']['score']]), route('home.index')];
            }
            $st['health'] = $band;
        }
        $cold = (int) ($in['cold_leads']['count'] ?? 0);
        $over = $cold > $s->alert_cold_over;
        if ($over && empty($st['cold'])) {
            $msgs[] = [__(':n leads are waiting for an answer for more than a day.', ['n' => $cold]), route('chat.index')];
        }
        $st['cold'] = $over;
        $g = $in['month']['goal'] ?? null;
        $risk = $g && !$g['reached'] && !$g['on_track'] && ($in['month']['day'] ?? 0) >= 10;
        if ($risk && empty($st['goal'])) {
            $msgs[] = [__('The month goal is at risk: :pct% reached.', ['pct' => $g['pct']]), route('pipeline.index')];
        }
        $st['goal'] = (bool) $risk;
        $s->forceFill(['alert_state' => $st])->save();

        foreach ($msgs as [$text, $url]) {
            $owner->notify(new AutomationNotice($text, $url));
            if ($s->alerts_email && $owner->email) {
                Mail::raw($text . "\n\n" . $url, fn ($m) => $m->to($owner->email)->subject(__('Alert') . ' · ' . $text));
            }
            $out[] = $text;
        }

        return $out;
    }

    public function runAll(): int
    {
        $n = 0;
        foreach (OwnerNotificationSetting::where('alerts_enabled', true)->get() as $s) {
            if ($owner = User::find($s->user_id)) {
                $n += count($this->check($owner, $s));
            }
        }

        return $n;
    }

    private function label(string $band): string
    {
        return ['critical' => __('Critical'), 'attention' => __('Needs attention'), 'good' => __('Good'), 'great' => __('Great')][$band];
    }
}
