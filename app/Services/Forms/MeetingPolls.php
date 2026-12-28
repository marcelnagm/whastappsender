<?php

namespace App\Services\Forms;

use App\Models\MeetingPoll;
use App\Models\PollVote;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** "Which time works for you?": a public link where people mark the options they can make. */
class MeetingPolls
{
    public function create(int $userId, array $input): MeetingPoll
    {
        $d = validator($input, ['title' => 'required|string|max:160', 'options' => 'required|array|min:2|max:10', 'options.*' => 'required|date'])->validate();
        $options = array_values(array_unique(array_map(fn ($o) => Carbon::parse($o)->format('Y-m-d H:i'), $d['options'])));
        abort_if(count($options) < 2, 422, __('Give at least two different times.'));

        return MeetingPoll::create(['user_id' => $userId, 'token' => Str::random(32), 'title' => $d['title'], 'options' => $options]);
    }

    public function vote(MeetingPoll $p, array $input): void
    {
        abort_if($p->chosen, 422, __('This poll is closed.'));
        $d = validator($input, ['name' => 'required|string|max:120', 'choices' => 'nullable|array|max:10', 'choices.*' => 'integer|min:0|max:9'])->validate();
        $choices = array_values(array_unique(array_filter(array_map('intval', $d['choices'] ?? []), fn ($i) => isset($p->options[$i]))));
        abort_if(PollVote::where('poll_id', $p->id)->count() >= 100, 422, __('This poll is closed.'));
        // a name votes once: nobody can overwrite somebody else's answer
        abort_if(PollVote::where('poll_id', $p->id)->where('name', $d['name'])->exists(), 422, __('This name has already voted.'));
        PollVote::create(['poll_id' => $p->id, 'name' => $d['name'], 'choices' => $choices]);
    }

    public function choose(int $userId, int $id, int $option): MeetingPoll
    {
        $p = MeetingPoll::where('user_id', $userId)->findOrFail($id);
        abort_unless(isset($p->options[$option]), 422, __('Invalid option.'));
        $p->update(['chosen' => $p->options[$option]]);

        return $p;
    }

    public function list(int $userId): array
    {
        $polls = MeetingPoll::where('user_id', $userId)->latest('id')->limit(50)->get();
        $votes = PollVote::whereIn('poll_id', $polls->pluck('id'))->get()->groupBy('poll_id');

        return $polls->map(function ($p) use ($votes) {
            $v = $votes[$p->id] ?? collect();

            return ['id' => $p->id, 'title' => $p->title, 'url' => route('polls.public', $p->token), 'chosen' => $p->chosen?->format('Y-m-d H:i'),
                'options' => collect($p->options)->map(fn ($o, $i) => ['index' => $i, 'at' => $o, 'names' => $v->filter(fn ($x) => in_array($i, $x->choices, true))->pluck('name')->values()->all()])->all()];
        })->all();
    }
}
