<?php

namespace App\Http\Controllers;

use App\Services\Catalog\Purchasing;
use App\Services\SalesOps\Playbooks;
use App\Services\SalesOps\TimeTracking;
use App\Services\SalesOps\WorkOrders;
use App\Services\Team\Announcements;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use App\Models\PipelineStage;
use App\Models\Product;

/** Screens "Work orders", "Time tracking", "Purchasing", "Playbooks" and "Announcements". */
class TeamWorkPageController extends Controller
{
    private function done()
    {
        return back()->with('success', __('Saved.'));
    }

    public function workOrders(Request $r, WorkOrders $s)
    {
        return view('team-work.work-orders', ['orders' => $s->list($r->user()->id)]);
    }

    public function saveWorkOrder(Request $r, WorkOrders $s, ?int $order = null)
    {
        $s->save($r->user()->id, $r->except('_token', '_method'), $order);

        return $this->done();
    }

    public function time(Request $r, TimeTracking $s)
    {
        return view('team-work.time', ['report' => $s->report($r->user()->id, app(TeamContext::class)->can('team') ? null : TeamContext::actor($r)->id)]);
    }

    public function addTime(Request $r, TimeTracking $s)
    {
        $s->add($r->user()->id, TeamContext::actor($r), ['billable' => $r->boolean('billable')] + $r->all());

        return $this->done();
    }

    public function purchasing(Request $r, Purchasing $s)
    {
        return view('team-work.purchasing', ['report' => $s->report($r->user()->id), 'products' => Product::where('user_id', $r->user()->id)->orderBy('name')->limit(500)->get(['id', 'name'])]);
    }

    public function addSupplier(Request $r, Purchasing $s)
    {
        $s->addSupplier($r->user()->id, $r->all());

        return $this->done();
    }

    public function order(Request $r, Purchasing $s)
    {
        $s->order($r->user()->id, ['supplier_id' => $r->input('supplier_id'), 'expected_on' => $r->input('expected_on'), 'items' => [$r->only(['product_id', 'qty', 'cost'])]]);

        return $this->done();
    }

    public function receive(Request $r, Purchasing $s, int $order)
    {
        $s->receive($r->user()->id, $order, TeamContext::actor($r)->id);

        return $this->done();
    }

    public function cancelOrder(Request $r, Purchasing $s, int $order)
    {
        $s->cancel($r->user()->id, $order);

        return $this->done();
    }

    public function playbooks(Request $r, Playbooks $s)
    {
        return view('team-work.playbooks', ['playbooks' => $s->list($r->user()->id), 'stages' => PipelineStage::where('user_id', $r->user()->id)->orderBy('position')->get(['id', 'name'])]);
    }

    public function savePlaybook(Request $r, Playbooks $s)
    {
        $s->save($r->user()->id, $r->all());

        return $this->done();
    }

    public function deletePlaybook(Request $r, Playbooks $s, int $playbook)
    {
        $s->delete($r->user()->id, $playbook);

        return back()->with('success', __('Removed.'));
    }

    public function announcements(Request $r, Announcements $s)
    {
        return view('team-work.announcements', ['announcements' => $s->list($r->user()->id, TeamContext::actor($r))]);
    }

    public function publish(Request $r, Announcements $s)
    {
        $s->publish($r->user()->id, TeamContext::actor($r), $r->all());

        return $this->done();
    }

    public function markRead(Request $r, Announcements $s, int $announcement)
    {
        $s->read($r->user()->id, TeamContext::actor($r), $announcement);

        return back();
    }

    public function deleteAnnouncement(Request $r, Announcements $s, int $announcement)
    {
        $s->delete($r->user()->id, $announcement);

        return back()->with('success', __('Removed.'));
    }
}
