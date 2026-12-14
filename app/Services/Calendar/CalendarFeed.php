<?php

namespace App\Services\Calendar;

use App\Models\Booking;
use App\Models\CalendarFeed as Feed;
use App\Models\Deal;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Str;

/** Read-only iCalendar feed (tasks, bookings, expected closes): subscribe from Google Calendar, Outlook or Apple Calendar. */
class CalendarFeed
{
    public function token(User $u, bool $rotate = false): string
    {
        $f = Feed::firstOrNew(['user_id' => $u->id]);
        if (!$f->exists || $rotate) {
            $f->token = Str::lower(Str::random(40));
            $f->save();
        }

        return $f->token;
    }

    public function url(User $u, bool $rotate = false): string
    {
        return url('/ical/' . $this->token($u, $rotate) . '.ics');
    }

    public function build(User $u): string
    {
        $owner = (int) ($u->parent_user_id ?: $u->id);
        $member = $u->parent_user_id !== null;
        $e = [];

        $tasks = Task::where('user_id', $owner)->whereNull('done_at')->whereNotNull('due_at')->when($member, fn ($q) => $q->where('assigned_to', $u->id))->limit(500)->get();
        foreach ($tasks as $t) {
            $e[] = $this->event("task-{$t->id}", $t->title, $t->due_at, $t->due_at->copy()->addMinutes(30), (string) $t->notes);
        }
        if (!$member || true) {
            foreach (Booking::where('user_id', $owner)->where('status', '!=', 'cancelled')->where('starts_at', '>=', now()->subDays(7))->limit(500)->get() as $b) {
                $e[] = $this->event("booking-{$b->id}", 'Booking: ' . $b->name, $b->starts_at, $b->ends_at ?? $b->starts_at->copy()->addHour(), trim($b->phone . ' ' . $b->email));
            }
        }
        $deals = Deal::where('user_id', $owner)->where('status', 'open')->whereNotNull('expected_close_date')->when($member, fn ($q) => $q->where('assigned_to', $u->id))->limit(500)->get();
        foreach ($deals as $d) {
            $e[] = $this->event("deal-{$d->id}", 'Expected close: ' . $d->title, $d->expected_close_date, null, number_format((float) $d->value, 2), true);
        }

        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SAMA Envios//CRM//EN\r\nCALSCALE:GREGORIAN\r\nX-WR-CALNAME:SAMA\r\n" . implode('', $e) . "END:VCALENDAR\r\n";
    }

    private function event(string $uid, string $title, $start, $end, string $desc = '', bool $allDay = false): string
    {
        $fmt = fn ($d) => $d->copy()->utc()->format('Ymd\THis\Z');
        $lines = ['BEGIN:VEVENT', 'UID:' . $uid . '@sama', 'DTSTAMP:' . now()->utc()->format('Ymd\THis\Z'), 'SUMMARY:' . $this->esc($title)];
        $lines[] = $allDay ? 'DTSTART;VALUE=DATE:' . $start->format('Ymd') : 'DTSTART:' . $fmt($start);
        if ($end && !$allDay) {
            $lines[] = 'DTEND:' . $fmt($end);
        }
        if ($desc !== '') {
            $lines[] = 'DESCRIPTION:' . $this->esc($desc);
        }
        $lines[] = 'END:VEVENT';

        return implode("\r\n", $lines) . "\r\n";
    }

    private function esc(string $s): string
    {
        return str_replace(["\\", ";", ",", "\r\n", "\n"], ["\\\\", "\;", "\\,", "\\n", "\\n"], mb_substr($s, 0, 500));
    }
}
