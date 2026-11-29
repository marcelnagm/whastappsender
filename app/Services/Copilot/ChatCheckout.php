<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\CommerceSetting;
use App\Models\Deal;
use App\Models\PipelineStage;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Pipeline\DealItems;
use App\Services\Pipeline\LeadDeals;
use App\Services\Pipeline\Proposals;
use App\Services\Pipeline\SalesPipeline;

/**
 * Checkout inside the conversation: the catalog goes to the chat as a message, the cart becomes the items of the deal and a proposal
 * (public page where the customer accepts), and the message carries the total, the proposal link and the account's payment
 * instructions. A person confirms the payment, which closes the deal as won. The CRM does not take the payment itself.
 */
class ChatCheckout
{
    public function __construct(private ChatSender $sender, private DealItems $items, private Proposals $proposals, private LeadDeals $deals, private SalesPipeline $funnel)
    {
    }

    /** @return array<int,array{id:int,name:string,price:float,unit:?string}> */
    public function catalog(User $owner, int $limit = 30): array
    {
        return Product::where('user_id', $owner->id)->where('active', true)->orderBy('name')->limit($limit)->get()
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'price' => (float) $p->price, 'unit' => $p->unit])->all();
    }

    public function sendCatalog(Chat $chat, User $owner, ?int $by = null): array
    {
        $cat = $this->catalog($owner);
        abort_if(!$cat, 422, __('Register products first.'));
        $lines = array_map(fn ($p) => '• ' . $p['name'] . ' — ' . number_format($p['price'], 2, ',', '.'), $cat);
        $res = $this->sender->send($chat, __('Our catalog:') . "\n" . implode("\n", $lines) . "\n\n" . __('Tell me what you would like and I will prepare your order.'), 'checkout', $by);

        return ['sent' => !is_string($res), 'reason' => is_string($res) ? $res : null, 'products' => count($cat)];
    }

    /**
     * @param array<int,array{product_id?:int,name?:string,unit_price?:float,quantity?:int|float}> $items
     * @return array{deal_id:int,proposal_id:int,url:string,total:float,sent:bool,reason:?string}
     */
    public function cart(Chat $chat, User $owner, array $items, ?int $by = null, bool $send = true): array
    {
        abort_if((int) $chat->user_id !== (int) $owner->id, 403);
        abort_if(!$items, 422, __('Add at least one item.'));
        $deal = $this->deals->openDealFor($chat) ?? $this->deals->manual($chat, $owner);
        abort_if(!$deal, 422, __('Could not open a deal for this conversation.'));

        $deal->items()->delete();
        foreach ($items as $i) {
            $this->items->add($deal, array_intersect_key($i, array_flip(['product_id', 'name', 'unit_price', 'quantity', 'discount_pct'])) + ['quantity' => 1]);
        }
        $deal = $deal->fresh();

        $proposal = Proposal::where('deal_id', $deal->id)->whereIn('status', ['draft', 'sent', 'viewed'])->latest('id')->first();
        $proposal = $proposal ? $this->proposals->refresh($proposal) : $this->proposals->createFor($deal, $by);
        $total = (float) $proposal->total;

        $sent = false;
        $reason = null;
        if ($send) {
            $how = trim((string) CommerceSetting::for($owner->id)->payment_instructions);
            $lines = collect($proposal->items)->map(fn ($i) => '• ' . ($i['quantity'] ?? 1) . 'x ' . $i['name'] . ' — ' . number_format((float) ($i['total'] ?? 0), 2, ',', '.'))->implode("\n");
            $text = __('Your order:') . "\n" . $lines . "\n" . __('Total: :t', ['t' => number_format($total, 2, ',', '.')]) . "\n\n" . __('Review and accept here: :url', ['url' => $proposal->url()])
                . ($how !== '' ? "\n\n" . __('How to pay:') . "\n" . $how : '');
            $res = $this->sender->send($chat, $text, 'checkout', $by);
            $sent = !is_string($res);
            $reason = is_string($res) ? $res : null;
            if ($sent) {
                $this->proposals->markSent($proposal);
            }
        }

        return ['deal_id' => $deal->id, 'proposal_id' => $proposal->id, 'url' => $proposal->url(), 'total' => $total, 'sent' => $sent, 'reason' => $reason];
    }

    /** A person confirms the payment: the deal is won (its first "won" stage). */
    public function confirmPayment(Deal $deal): Deal
    {
        abort_if($deal->status !== 'open', 422, __('Only open deals can be confirmed.'));
        $stage = PipelineStage::where('pipeline_id', $deal->pipeline_id)->where('kind', 'won')->orderBy('position')->orderBy('id')->firstOrFail();

        return $this->funnel->move($deal, $stage);
    }
}
