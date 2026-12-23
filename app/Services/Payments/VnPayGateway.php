<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Request;

/**
 * VNPAY (Vietnam, https://sandbox.vnpayment.vn/apis): the hosted page is a signed URL (VNPAY QR, ATM, cards). TMN code =
 * public key, hash secret = secret. Register the IPN URL in the merchant portal; it arrives as a signed GET.
 */
class VnPayGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::VNPAY;
    }

    protected function defaultCurrencies(): array
    {
        return ['VND'];
    }

    private function sign(array $params): string
    {
        ksort($params);

        return hash_hmac('sha512', http_build_query($params, '', '&', PHP_QUERY_RFC1738), (string) $this->config->access_token);
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $oid = $this->ref($invoice);
        $now = now('Asia/Ho_Chi_Minh');
        $params = [
            'vnp_Version' => '2.1.0',
            'vnp_Command' => 'pay',
            'vnp_TmnCode' => (string) $this->config->public_key,
            'vnp_Amount' => (int) $invoice->amount_cents,   // VNPAY wants the amount times 100
            'vnp_CreateDate' => $now->format('YmdHis'),
            'vnp_ExpireDate' => $now->copy()->addMinutes(30)->format('YmdHis'),
            'vnp_CurrCode' => 'VND',
            'vnp_IpAddr' => $this->ip(),
            'vnp_Locale' => $this->lang() === 'vi' ? 'vn' : 'en',
            'vnp_OrderInfo' => 'Invoice ' . $invoice->number,
            'vnp_OrderType' => 'other',
            'vnp_ReturnUrl' => $this->back($invoice),
            'vnp_TxnRef' => $oid,
        ];
        ksort($params);
        $base = $this->sandbox() ? 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html' : 'https://pay.vnpay.vn/vpcpay.html';

        return ['id' => $oid, 'url' => $base . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC1738) . '&vnp_SecureHash=' . $this->sign($params)];
    }

    protected function fetch(string $id, string $type): ?array
    {
        return $this->remembered($id) ?? [];
    }

    public function testConnection(): array
    {
        return ['ok' => true, 'account' => 'VNPAY (' . __('credentials are checked on the first payment') . ')', 'error' => null];
    }

    private function signedParams(Request $request): array
    {
        return array_filter($request->query(), fn ($v, $k) => str_starts_with((string) $k, 'vnp_') && !in_array($k, ['vnp_SecureHash', 'vnp_SecureHashType'], true), ARRAY_FILTER_USE_BOTH);
    }

    public function verifyWebhook(Request $request): bool
    {
        return (string) $this->config->access_token !== '' && hash_equals($this->sign($this->signedParams($request)), strtolower((string) $request->query('vnp_SecureHash')));
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) $request->query('vnp_TxnRef', '');
        if ($id === '') {
            return [];
        }
        $paid = $request->query('vnp_ResponseCode') === '00' && $request->query('vnp_TransactionStatus', '00') === '00';
        $this->remember($id, ['status' => $paid ? 'paid' : 'failed', 'amount_cents' => (int) $request->query('vnp_Amount') ?: null, 'currency' => 'VND']);

        return [['type' => 'ipn', 'id' => $id]];
    }

    public function webhookAck()
    {
        return response()->json(['RspCode' => '00', 'Message' => 'Confirm Success']);
    }
}
