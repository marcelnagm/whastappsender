<?php

namespace App\Http\Controllers;

use App\Models\CatalogSetting;
use App\Models\CommerceSetting;
use App\Models\Order;
use App\Models\User;
use App\Services\Catalog\Catalog;
use Illuminate\Http\Request;

/** What the customer sees: the products, a cart and a form. No login. */
class PublicCatalogController extends Controller
{
    public function __construct(private Catalog $catalog)
    {
    }

    private function cfg(string $slug): CatalogSetting
    {
        return CatalogSetting::where('slug', $slug)->where('enabled', true)->firstOrFail();
    }

    private function page($view, array $data)
    {
        return response()->view($view, $data)->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer');
    }

    public function show(Request $request, string $slug)
    {
        $cfg = $this->cfg($slug);
        $contact = $this->catalog->contactFromLink($cfg, $request->query('c'));

        return $this->page('catalog.public', ['cfg' => $cfg, 'company' => User::find($cfg->user_id)?->name, 'products' => $this->catalog->products($cfg->user_id), 'contact' => $contact]);
    }

    public function checkout(Request $request, string $slug)
    {
        $cfg = $this->cfg($slug);
        $d = $request->validate([
            'name' => 'required|string|min:2|max:120', 'phone' => 'required|string|max:40', 'email' => 'nullable|email|max:160',
            'address' => ($cfg->ask_address ? 'required' : 'nullable') . '|string|max:500', 'note' => 'nullable|string|max:500',
            'items' => 'required|array|min:1|max:' . Catalog::MAX_LINES, 'items.*' => 'integer|min:0|max:' . Catalog::MAX_QTY, 'c' => 'nullable|string|max:400', 'coupon' => 'nullable|string|max:32',
        ]);
        try {
            $order = $this->catalog->place($cfg, $d, $d['items'], $this->catalog->contactFromLink($cfg, $d['c'] ?? null));
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return back()->withInput()->withErrors(['items' => $e->getMessage() ?: __('Something went wrong.')]);
        }

        return redirect()->route('catalog.thanks', [$cfg->slug, $order->token]);
    }

    public function pay(Request $request, string $slug, string $token, \App\Services\Receivables\Receivables $rec)
    {
        $cfg = $this->cfg($slug);
        abort_unless(preg_match('/^[a-z0-9]{40}$/', $token), 404);
        $order = Order::where('user_id', $cfg->user_id)->where('token', $token)->firstOrFail();
        $d = $request->validate(['method' => 'required|in:pix,boleto', 'document' => ($request->input('method') === 'boleto' ? 'required' : 'nullable') . '|string|max:20']);
        if (!$rec->account($cfg->user_id) || $order->status !== 'new' || \App\Models\Charge::where('order_id', $order->id)->whereIn('status', ['pending', 'overdue'])->exists()) {
            return back();
        }
        try {
            $rec->charge($cfg->user_id, \App\Models\Contact::findOrFail($order->contact_id), (float) $order->total, $d + ['description' => __('Order #:n', ['n' => $order->number])], $order);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return back()->withErrors(['method' => $e->getMessage() ?: __('Something went wrong.')]);
        }

        return back();
    }

    public function thanks(string $slug, string $token)
    {
        $cfg = $this->cfg($slug);
        abort_unless(preg_match('/^[a-z0-9]{40}$/', $token), 404);
        $order = Order::where('user_id', $cfg->user_id)->where('token', $token)->firstOrFail();
        $proposal = $order->proposal_id ? \App\Models\Proposal::find($order->proposal_id) : null;

        return $this->page('catalog.thanks', ['cfg' => $cfg, 'order' => $order, 'proposal' => $proposal, 'canPay' => (bool) app(\App\Services\Receivables\Receivables::class)->account($cfg->user_id),
            'charge' => \App\Models\Charge::where('order_id', $order->id)->whereIn('status', ['pending', 'overdue', 'paid'])->latest('id')->first(), 'company' => User::find($cfg->user_id)?->name,
            'how' => trim((string) CommerceSetting::for($cfg->user_id)->payment_instructions)]);
    }
}
