<?php

namespace App\Http\Controllers\Api;

use App\Services\Catalog\Purchasing;
use App\Services\SalesOps\Playbooks;
use App\Services\SalesOps\TimeTracking;
use App\Services\SalesOps\WorkOrders;
use App\Services\Team\Announcements;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Work orders, time entries, purchasing, playbooks and announcements. */
class TeamWorkController extends ApiController
{
    private function uid(): int
    {
        return (int) Auth::id();
    }

    public function workOrders(WorkOrders $s)
    {
        return $this->success(['work_orders' => $s->list($this->uid())]);
    }

    public function saveWorkOrder(Request $r, WorkOrders $s, ?int $order = null)
    {
        return $this->success(['id' => $s->save($this->uid(), $r->all(), $order)->id], 'Saved.', $order ? 200 : 201);
    }

    public function time(TimeTracking $s)
    {
        return $this->success($s->report($this->uid(), app(TeamContext::class)->can('team') ? null : TeamContext::actor()->id));
    }

    public function addTime(Request $r, TimeTracking $s)
    {
        return $this->success(['id' => $s->add($this->uid(), TeamContext::actor($r), $r->all())->id], 'Created.', 201);
    }

    public function purchasing(Purchasing $s)
    {
        return $this->success($s->report($this->uid()));
    }

    public function addSupplier(Request $r, Purchasing $s)
    {
        return $this->success(['id' => $s->addSupplier($this->uid(), $r->all())->id], 'Created.', 201);
    }

    public function order(Request $r, Purchasing $s)
    {
        return $this->success($s->order($this->uid(), $r->all()), 'Created.', 201);
    }

    public function receive(Request $r, Purchasing $s, int $order)
    {
        $s->receive($this->uid(), $order, TeamContext::actor($r)->id);

        return $this->success(['id' => $order, 'status' => 'received']);
    }

    public function cancelOrder(Purchasing $s, int $order)
    {
        $s->cancel($this->uid(), $order);

        return $this->success(['id' => $order, 'status' => 'canceled']);
    }

    public function playbooks(Request $r, Playbooks $s)
    {
        return $this->success(['playbooks' => $s->list($this->uid(), $r->integer('deal_id') ?: null)]);
    }

    public function savePlaybook(Request $r, Playbooks $s, ?int $playbook = null)
    {
        return $this->success(['id' => $s->save($this->uid(), $r->all(), $playbook)->id], 'Saved.', $playbook ? 200 : 201);
    }

    public function deletePlaybook(Playbooks $s, int $playbook)
    {
        $s->delete($this->uid(), $playbook);

        return $this->success(['id' => $playbook]);
    }

    public function announcements(Request $r, Announcements $s)
    {
        return $this->success(['announcements' => $s->list($this->uid(), TeamContext::actor($r))]);
    }

    public function publish(Request $r, Announcements $s)
    {
        return $this->success(['id' => $s->publish($this->uid(), TeamContext::actor($r), $r->all())->id], 'Created.', 201);
    }

    public function markRead(Request $r, Announcements $s, int $announcement)
    {
        $s->read($this->uid(), TeamContext::actor($r), $announcement);

        return $this->success(['id' => $announcement]);
    }

    public function deleteAnnouncement(Announcements $s, int $announcement)
    {
        $s->delete($this->uid(), $announcement);

        return $this->success(['id' => $announcement]);
    }
}
