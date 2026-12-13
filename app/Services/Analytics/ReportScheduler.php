<?php

namespace App\Services\Analytics;

use App\Models\ReportSchedule;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Throwable;

/** Sends the scheduled reports. Runs every hour: a schedule goes out once per day / Monday / 1st of the month, from 07:00 on. */
class ReportScheduler
{
    public const SEND_FROM_HOUR = 7;
    public const MAX_RECIPIENTS = 10;
    public const MAX_PER_ACCOUNT = 20;

    public function create(User $user, array $d): ReportSchedule
    {
        $v = Validator::make($d, [
            'report' => 'required|string', 'frequency' => 'required|in:' . implode(',', ReportSchedule::FREQUENCIES), 'format' => 'nullable|in:' . implode(',', ReportExport::FORMATS),
            'days' => 'nullable|integer|min:7|max:365', 'compare' => 'nullable|in:' . implode(',', ReportCatalog::COMPARE_WITH),
            'recipients' => 'required|array|min:1|max:' . self::MAX_RECIPIENTS, 'recipients.*' => 'email:rfc|max:190',
        ]);
        $v->after(function ($v) use ($user, $d) {
            if (!isset(ReportCatalog::visibleTo($user)[$d['report'] ?? ''])) {
                $v->errors()->add('report', 'Unknown report.');
            }
            if (ReportSchedule::where('user_id', $user->id)->count() >= self::MAX_PER_ACCOUNT) {
                $v->errors()->add('report', 'Too many schedules.');
            }
        });
        $x = $v->validate();

        return ReportSchedule::create(['user_id' => $user->id, 'report' => $x['report'], 'days' => $x['days'] ?? 30, 'compare' => ReportCatalog::comparable($x['report']) ? ($x['compare'] ?? null) : null,
            'frequency' => $x['frequency'], 'format' => $x['format'] ?? 'pdf', 'recipients' => array_values(array_unique(array_map('strtolower', $x['recipients']))), 'active' => true]);
    }

    public function isDue(ReportSchedule $s, $now): bool
    {
        if (!$s->active || $now->hour < self::SEND_FROM_HOUR || ($s->last_sent_at && $s->last_sent_at >= $now->copy()->startOfDay())) {
            return false;
        }

        return match ($s->frequency) {
            'daily' => true,
            'weekly' => $now->isoWeekday() === 1,
            'monthly' => $now->day === 1,
            default => false,
        };
    }

    /** @return array{sent:int,failed:int} */
    public function runDue($now = null): array
    {
        $now ??= now();
        $sent = 0;
        $failed = 0;
        foreach (ReportSchedule::where('active', true)->with('user')->get() as $s) {
            if (!$s->user || !$this->isDue($s, $now)) {
                continue;
            }
            try {
                $this->send($s);
                $s->forceFill(['last_sent_at' => $now, 'last_error' => null])->save();
                $sent++;
            } catch (Throwable $e) {
                $s->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();
                $failed++;
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    public function send(ReportSchedule $s): void
    {
        $f = app(ReportExport::class)->make($s->report, $s->user, $s->format, $s->days, $s->compare);
        Mail::raw(__('Your scheduled report is attached: :title (:n days).', ['title' => $f['title'], 'n' => $s->days]), function ($m) use ($s, $f) {
            $m->to($s->recipients)->subject($f['title'] . ' · ' . now()->format('Y-m-d'))->attachData($f['content'], $f['filename'], ['mime' => explode(';', $f['mime'])[0]]);
        });
    }
}
