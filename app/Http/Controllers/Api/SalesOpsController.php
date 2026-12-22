<?php

namespace App\Http\Controllers\Api;

use App\Models\AssignmentRule;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\DiscountApproval;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\Ticket;
use App\Models\User;
use App\Services\SalesOps\DiscountGuard;
use App\Services\SalesOps\LeadAssigner;
use App\Services\SalesOps\PriceBook;
use App\Services\SalesOps\Tickets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Sales operations: lead assignment rules, price lists, discount approvals and support tickets. */
class SalesOpsController extends ApiController
{
    // ---- assignment rules --------------------------------------------------------------------------------------------

    public function rules()
    {
        return $this->success(['rules' => AssignmentRule::where('user_id', Auth::id())->orderBy('priority')->orderBy('id')->get()]);
    }

    private function ruleData(Request $r, bool $create): array
    {
        if (is_string($r->input('match_regions'))) {
            $r->merge(['match_regions' => explode(',', $r->input('match_regions'))]);
        }
        $d = $r->validate([
            'name' => ($create ? 'required' : 'sometimes') . '|string|max:120', 'active' => 'sometimes|boolean', 'priority' => 'sometimes|integer|min:1|max:9999',
            'match_channel' => 'nullable|string|max:30', 'match_prefix' => 'nullable|string|max:20', 'match_source' => 'nullable|string|max:60',
            'strategy' => 'sometimes|in:round_robin,least_loaded', 'agents' => ($create ? 'required' : 'sometimes') . '|array|min:1', 'agents.*' => 'integer',
            'fallback_hours' => 'nullable|integer|min:1|max:720',
            'match_regions' => 'nullable|array|max:100', 'match_regions.*' => 'string|max:60', 'region_field' => 'nullable|string|max:40',
            'match_segment_id' => 'nullable|integer', 'match_min_value' => 'nullable|numeric|min:0', 'match_max_value' => 'nullable|numeric|min:0',
        ]);
        if (isset($d['match_regions'])) {
            $d['match_regions'] = array_values(array_filter(array_map('trim', $d['match_regions']), 'strlen')) ?: null;
        }
        if (!empty($d['region_field'])) {
            abort_unless(\App\Models\ContactField::where('user_id', Auth::id())->where('key', $d['region_field'])->exists(), 422, __('Choose one of your contact fields.'));
        }
        if (!empty($d['match_segment_id'])) {
            abort_unless(\App\Models\ContactSegment::where('user_id', Auth::id())->whereKey($d['match_segment_id'])->exists(), 422, __('Choose one of your segments.'));
        }
        if (isset($d['match_min_value'], $d['match_max_value']) && $d['match_min_value'] > $d['match_max_value']) {
            abort(422, __('The minimum value cannot be above the maximum.'));
        }
        if (isset($d['agents'])) {
            $allowed = User::where(fn ($q) => $q->where('id', Auth::id())->orWhere('parent_user_id', Auth::id()))->pluck('id')->all();
            $d['agents'] = array_values(array_intersect(array_map('intval', $d['agents']), $allowed));
            abort_if(!$d['agents'], 422, __('Choose people of your team.'));
        }

        return $d;
    }

    public function createRule(Request $r)
    {
        return $this->success(AssignmentRule::create($this->ruleData($r, true) + ['user_id' => Auth::id()])->fresh(), 'Created.', 201);
    }

    public function updateRule(Request $r, int $rule)
    {
        $m = AssignmentRule::where('user_id', Auth::id())->findOrFail($rule);
        $m->update($this->ruleData($r, false));

        return $this->success($m->fresh());
    }

    public function deleteRule(int $rule)
    {
        AssignmentRule::where('user_id', Auth::id())->findOrFail($rule)->delete();

        return $this->success(['id' => $rule]);
    }

    public function territoryCoverage(LeadAssigner $a)
    {
        return $this->success($a->coverage((int) Auth::id()));
    }

    public function applyRules(LeadAssigner $a)
    {
        return $this->success(['assigned' => $a->assignOpenDeals((int) Auth::id())]);
    }

    public function reassignNow(LeadAssigner $a)
    {
        return $this->success(['reassigned' => $a->reassignStale((int) Auth::id())]);
    }

    // ---- price lists -------------------------------------------------------------------------------------------------

    public function priceLists()
    {
        return $this->success(['price_lists' => PriceList::where('user_id', Auth::id())->orderBy('id')->get()->map(fn ($l) => $l->toArray() + [
            'items' => PriceListItem::where('price_list_id', $l->id)->orderBy('product_id')->orderBy('min_qty')->get(['product_id', 'price', 'min_qty']),
        ])]);
    }

    public function createPriceList(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|max:120', 'discount_pct' => 'nullable|numeric|min:0|max:100', 'is_default' => 'sometimes|boolean']);
        if (!empty($d['is_default'])) {
            PriceList::where('user_id', Auth::id())->update(['is_default' => false]);
        }

        return $this->success(PriceList::create($d + ['user_id' => Auth::id()])->fresh(), 'Created.', 201);
    }

    public function setPriceItem(Request $r, int $list)
    {
        $l = PriceList::where('user_id', Auth::id())->findOrFail($list);
        $d = $r->validate(['product_id' => 'required|integer', 'price' => 'required|numeric|min:0|max:9999999', 'min_qty' => 'nullable|numeric|min:0.01|max:9999999']);
        Product::where('user_id', Auth::id())->findOrFail($d['product_id']);
        $row = PriceListItem::updateOrCreate(['price_list_id' => $l->id, 'product_id' => $d['product_id'], 'min_qty' => $d['min_qty'] ?? 1], ['price' => $d['price']]);

        return $this->success($row->fresh());
    }

    public function deletePriceList(int $list)
    {
        $l = PriceList::where('user_id', Auth::id())->findOrFail($list);
        PriceListItem::where('price_list_id', $l->id)->delete();
        Contact::where('user_id', Auth::id())->where('price_list_id', $l->id)->update(['price_list_id' => null]);
        $l->delete();

        return $this->success(['id' => $list]);
    }

    public function assignPriceList(Request $r, int $contact)
    {
        $d = $r->validate(['price_list_id' => 'nullable|integer']);
        $c = Contact::where('user_id', Auth::id())->findOrFail($contact);
        if (!empty($d['price_list_id'])) {
            PriceList::where('user_id', Auth::id())->findOrFail($d['price_list_id']);
        }
        $c->update(['price_list_id' => $d['price_list_id'] ?? null]);

        return $this->success(['contact_id' => $c->id, 'price_list_id' => $c->price_list_id]);
    }

    public function price(Request $r, PriceBook $book)
    {
        $d = $r->validate(['product_id' => 'required|integer', 'contact_id' => 'nullable|integer', 'quantity' => 'nullable|numeric|min:0.01']);
        $p = Product::where('user_id', Auth::id())->findOrFail($d['product_id']);
        $c = !empty($d['contact_id']) ? Contact::where('user_id', Auth::id())->findOrFail($d['contact_id']) : null;

        return $this->success($book->priceFor($p, $c, (float) ($d['quantity'] ?? 1)) + ['catalog_price' => (float) $p->price]);
    }

    // ---- discount approvals ------------------------------------------------------------------------------------------

    public function discountPolicy(DiscountGuard $g)
    {
        return $this->success(['max_pct' => (float) $g->policy((int) Auth::id())->max_pct]);
    }

    public function setDiscountPolicy(Request $r, DiscountGuard $g)
    {
        $d = $r->validate(['max_pct' => 'required|numeric|min:0|max:100']);
        $p = $g->policy((int) Auth::id());
        $p->update($d);

        return $this->success(['max_pct' => (float) $p->max_pct]);
    }

    public function approvals(Request $r)
    {
        return $this->success(['approvals' => DiscountApproval::where('user_id', Auth::id())->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))->latest('id')->limit(100)->get()]);
    }

    public function requestApproval(Request $r, DiscountGuard $g)
    {
        $d = $r->validate(['deal_id' => 'required|integer', 'discount_pct' => 'nullable|numeric|min:0.01|max:100', 'reason' => 'nullable|string|max:500']);
        $deal = Deal::where('user_id', Auth::id())->findOrFail($d['deal_id']);

        return $this->success($g->request(Auth::user(), $deal, isset($d['discount_pct']) ? (float) $d['discount_pct'] : null, $d['reason'] ?? null), 'Requested.', 201);
    }

    public function decideApproval(Request $r, DiscountGuard $g, int $approval)
    {
        $d = $r->validate(['approve' => 'required|boolean', 'note' => 'nullable|string|max:500']);
        $a = DiscountApproval::where('user_id', Auth::id())->findOrFail($approval);

        return $this->success($g->decide(Auth::user(), $a, (bool) $d['approve'], $d['note'] ?? null));
    }

    // ---- tickets -----------------------------------------------------------------------------------------------------

    public function tickets(Request $r)
    {
        $q = Ticket::where('user_id', Auth::id())
            ->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))
            ->when($r->filled('priority'), fn ($q) => $q->where('priority', $r->input('priority')))
            ->when($r->filled('assigned_to'), fn ($q) => $q->where('assigned_to', (int) $r->input('assigned_to')))
            ->when($r->boolean('overdue'), fn ($q) => $q->whereIn('status', ['open', 'pending'])->where('due_at', '<', now()))
            ->when($r->filled('contact_id'), fn ($q) => $q->where('contact_id', (int) $r->input('contact_id')));

        return $this->success(['tickets' => $q->latest('id')->limit(100)->get()]);
    }

    private function ticketRefs(array $d): void
    {
        $uid = Auth::id();
        if (!empty($d['contact_id'])) {
            Contact::where('user_id', $uid)->findOrFail($d['contact_id']);
        }
        if (!empty($d['deal_id'])) {
            Deal::where('user_id', $uid)->findOrFail($d['deal_id']);
        }
        if (!empty($d['assigned_to'])) {
            abort_unless(User::where('id', $d['assigned_to'])->where(fn ($q) => $q->where('id', $uid)->orWhere('parent_user_id', $uid))->exists(), 422, __('Choose people of your team.'));
        }
    }

    public function createTicket(Request $r, Tickets $t)
    {
        $d = $r->validate([
            'subject' => 'required|string|max:200', 'description' => 'nullable|string|max:10000', 'category' => 'nullable|string|max:60', 'priority' => 'nullable|in:low,normal,high,urgent',
            'contact_id' => 'nullable|integer', 'chat_id' => 'nullable|integer', 'deal_id' => 'nullable|integer', 'assigned_to' => 'nullable|integer',
        ]);
        $this->ticketRefs($d);

        return $this->success($t->create((int) Auth::id(), Auth::user(), $d), 'Created.', 201);
    }

    public function ticket(int $ticket)
    {
        $m = Ticket::where('user_id', Auth::id())->findOrFail($ticket);

        return $this->success($m->toArray() + ['comments' => \App\Models\TicketComment::where('ticket_id', $m->id)->orderBy('id')->get()]);
    }

    public function updateTicket(Request $r, Tickets $t, int $ticket)
    {
        $d = $r->validate([
            'subject' => 'sometimes|string|max:200', 'description' => 'nullable|string|max:10000', 'category' => 'nullable|string|max:60', 'priority' => 'sometimes|in:low,normal,high,urgent',
            'status' => 'sometimes|in:open,pending,solved,closed', 'assigned_to' => 'nullable|integer',
        ]);
        $this->ticketRefs($d);

        return $this->success($t->update(Ticket::where('user_id', Auth::id())->findOrFail($ticket), $d));
    }

    public function commentTicket(Request $r, Tickets $t, int $ticket)
    {
        $d = $r->validate(['body' => 'required|string|max:5000', 'internal' => 'sometimes|boolean']);

        return $this->success($t->comment(Ticket::where('user_id', Auth::id())->findOrFail($ticket), Auth::user(), $d['body'], (bool) ($d['internal'] ?? false)), 'Added.', 201);
    }

    public function ticketStats(Request $r, Tickets $t)
    {
        return $this->success($t->stats((int) Auth::id(), max(1, min(365, (int) $r->input('days', 30)))));
    }
}
