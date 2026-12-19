<?php

namespace App\Http\Controllers\Api;

use App\Models\Contact;
use App\Models\Order;
use App\Services\Catalog\Catalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Online catalog (storefront): settings, personal links and orders. */
class CatalogController extends ApiController
{
    private function shape(Catalog $c)
    {
        $s = $c->settings((int) Auth::id());

        return $s->toArray() + ['url' => $c->url($s)];
    }

    public function settings(Catalog $c)
    {
        return $this->success($this->shape($c));
    }

    public function updateSettings(Request $r, Catalog $c)
    {
        $d = $r->validate(['enabled' => 'sometimes|boolean', 'title' => 'sometimes|string|max:120', 'intro' => 'nullable|string|max:2000', 'ask_address' => 'sometimes|boolean', 'min_order' => 'sometimes|numeric|min:0|max:999999999']);
        $s = $c->settings((int) Auth::id());
        $s->fill($d)->save();

        return $this->success($this->shape($c));
    }

    /** A link that already knows who the customer is (their price list applies and the order goes to their contact). */
    public function link(Request $r, Catalog $c)
    {
        $d = $r->validate(['contact_id' => 'required|integer']);
        $s = $c->settings((int) Auth::id());
        abort_if(!$s->exists || !$s->enabled, 422, __('Turn the online catalog on first.'));
        $contact = Contact::where('user_id', Auth::id())->findOrFail($d['contact_id']);

        return $this->success(['url' => $c->url($s, $contact)]);
    }

    public function orders(Request $r, Catalog $c)
    {
        $rows = Order::where('user_id', Auth::id())->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))->latest('id')->limit(min(200, (int) $r->input('limit', 50)))->get();

        return $this->success(['orders' => $rows->map(fn ($o) => $c->row($o))]);
    }

    public function updateOrder(Request $r, Catalog $c, int $order)
    {
        $d = $r->validate(['status' => 'required|string']);

        return $this->success($c->row($c->setStatus(Order::where('user_id', Auth::id())->findOrFail($order), $d['status'])));
    }
}
