<?php

namespace App\Http\Controllers;

use App\Services\Contacts\DataQuality;
use App\Services\Forms\MeetingPolls;
use App\Services\Pipeline\DealComments;
use App\Services\SalesOps\DealRooms;
use App\Services\SalesOps\LeadSla;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use App\Models\Deal;
use App\Models\SharedDocument;

/** Screens "Lead response", the deal page (comments and room), "Meeting polls" and "Data quality". */
class DealDeskPageController extends Controller
{
    private function lines(Request $r, string $key): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $r->input($key)))));
    }

    private function done()
    {
        return back()->with('success', __('Saved.'));
    }

    public function sla(Request $r, LeadSla $s)
    {
        return view('deal-desk.sla', ['report' => $s->report($r->user()->id)]);
    }

    public function updateSla(Request $r, LeadSla $s)
    {
        $s->update($r->user()->id, ['enabled' => $r->boolean('enabled'), 'hours' => $r->input('hours')]);

        return $this->done();
    }

    public function deal(Request $r, DealComments $c, DealRooms $rooms, int $deal)
    {
        $uid = $r->user()->id;

        return view('deal-desk.deal', ['deal' => Deal::where('user_id', $uid)->findOrFail($deal), 'comments' => $c->list($uid, $deal), 'room' => $rooms->get($uid, $deal),
            'documents' => SharedDocument::where('user_id', $uid)->latest('id')->limit(50)->get(['id', 'name'])]);
    }

    public function comment(Request $r, DealComments $s, int $deal)
    {
        $s->add($r->user()->id, TeamContext::actor($r), $deal, $r->input('body'));

        return $this->done();
    }

    public function saveRoom(Request $r, DealRooms $s, int $deal)
    {
        $s->save($r->user()->id, $deal, ['message' => $r->input('message'), 'steps' => $this->lines($r, 'steps'), 'document_ids' => (array) $r->input('document_ids', []),
            'active' => $r->boolean('active')], TeamContext::actor($r)->id);

        return $this->done();
    }

    public function polls(Request $r, MeetingPolls $s)
    {
        return view('deal-desk.polls', ['polls' => $s->list($r->user()->id)]);
    }

    public function createPoll(Request $r, MeetingPolls $s)
    {
        $s->create($r->user()->id, ['title' => $r->input('title'), 'options' => array_values(array_filter((array) $r->input('options')))]);

        return $this->done();
    }

    public function choose(Request $r, MeetingPolls $s, int $poll)
    {
        $s->choose($r->user()->id, $poll, $r->integer('option'));

        return $this->done();
    }

    public function quality(Request $r, DataQuality $s)
    {
        return view('deal-desk.quality', ['report' => $s->report($r->user()->id)]);
    }
}
