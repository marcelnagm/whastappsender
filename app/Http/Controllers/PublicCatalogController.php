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
            'items' => 'required|array|min:1|max:' . Catalog::MAX_LINES, 'items.*' => 'integer|min:0|max:' . Catalog::MAX_QTY, 'c' => 'nullable|string|max:400',
        ]);
        try {
            $order = $this->catalog->place($cfg, $d, $d['items'], $this->catalog->contactFromLink($cfg, $d['c'] ?? null));
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return back()->withInput()->withErrors(['items' => $e->getMessage() ?: __('Something went wrong.')]);
        }

        return redirect()->route('catalog.thanks', [$cfg->slug, $order->token]);
    }

    public function thanks(string $slug, string $token)
    {
        $cfg = $this->cfg($slug);
        abort_unless(preg_match('/^[a-z0-9]{40}$/', $token), 404);
        $order = Order::where('user_id', $cfg->user_id)->where('token', $token)->firstOrFail();
        $proposal = $order->proposal_id ? \App\Models\Proposal::find($order->proposal_id) : null;

        return $this->page('catalog.thanks', ['cfg' => $cfg, 'order' => $order, 'proposal' => $proposal, 'company' => User::find($cfg->user_id)?->name,
            'how' => trim((string) CommerceSetting::for($cfg->user_id)->payment_instructions)]);
    }
}
