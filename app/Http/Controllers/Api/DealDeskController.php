<?php

namespace App\Http\Controllers\Api;

use App\Services\Contacts\DataQuality;
use App\Services\Forms\MeetingPolls;
use App\Services\Pipeline\DealComments;
use App\Services\SalesOps\DealRooms;
use App\Services\SalesOps\LeadSla;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Lead response deadline, deal rooms, meeting polls, data quality and deal comments. */
class DealDeskController extends ApiController
{
    private function uid(): int
    {
        return (int) Auth::id();
    }

    public function sla(LeadSla $s)
    {
        return $this->success($s->report($this->uid()));
    }

    public function updateSla(Request $r, LeadSla $s)
    {
        $s->update($this->uid(), $r->all());

        return $this->success($s->report($this->uid()));
    }

    public function room(DealRooms $s, int $deal)
    {
        return $this->success(['room' => $s->get($this->uid(), $deal)]);
    }

    public function saveRoom(Request $r, DealRooms $s, int $deal)
    {
        $s->save($this->uid(), $deal, $r->except('deal'), TeamContext::actor($r)->id);

        return $this->success(['room' => $s->get($this->uid(), $deal)]);
    }

    public function polls(MeetingPolls $s)
    {
        return $this->success(['polls' => $s->list($this->uid())]);
    }

    public function createPoll(Request $r, MeetingPolls $s)
    {
        $p = $s->create($this->uid(), $r->all());

        return $this->success(['id' => $p->id, 'url' => route('polls.public', $p->token)], 'Created.', 201);
    }

    public function choose(Request $r, MeetingPolls $s, int $poll)
    {
        $d = $r->validate(['option' => 'required|integer']);

        return $this->success(['chosen' => $s->choose($this->uid(), $poll, (int) $d['option'])->chosen->format('Y-m-d H:i')]);
    }

    public function quality(DataQuality $s)
    {
        return $this->success($s->report($this->uid()));
    }

    public function comments(DealComments $s, int $deal)
    {
        return $this->success(['comments' => $s->list($this->uid(), $deal)]);
    }

    public function comment(Request $r, DealComments $s, int $deal)
    {
        return $this->success($s->add($this->uid(), TeamContext::actor($r), $deal, $r->input('body')), 'Created.', 201);
    }
}
