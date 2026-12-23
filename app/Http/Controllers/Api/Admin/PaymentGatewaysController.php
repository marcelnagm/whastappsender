<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Services\Payments\GatewayManager;
use App\Services\Payments\LocalGateway;
use App\Models\PaymentGateway;

/** Read-only view of the payment providers for platform admins (credentials are never returned). */
class PaymentGatewaysController extends ApiController
{
    public function index(GatewayManager $gateways)
    {
        $out = [];
        foreach (PaymentGateway::PROVIDERS as $provider) {
            $info = config("payments.providers.{$provider}");
            $gateway = $gateways->driver($provider);
            $out[] = [
                'provider' => $provider,
                'label' => $info['label'],
                'market' => $info['market'] ?? null,
                'languages' => $info['langs'],
                'currencies' => $gateway instanceof LocalGateway ? $gateway->currencies() : null,
                'configured' => $gateway->config()->isConfigured(),
                'ready' => $gateway->isReady() && $gateway->methods() !== [],
                'methods' => $gateway->methods(),
            ];
        }

        return $this->success($out);
    }
}
