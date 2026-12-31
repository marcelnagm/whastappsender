<?php

namespace App\Services\Diagnostics;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Read-only GET requests to every external service, from the server that runs the application.
 * Nothing is created, charged or sent. Credentials are never part of the result.
 *
 * Status: ok (2xx with the configured key), auth_failed (401/403 with the key), error (other answer with the key),
 * reachable (the host answered; no key was tested), unreachable (no answer: DNS, firewall, TLS or timeout).
 */
class IntegrationCheck
{
    /** Hosts checked for network and TLS only (their keys belong to accounts or have no safe read call). */
    private const HOSTS = [
        'payments' => [
            'abacatepay' => 'https://api.abacatepay.com/v1', 'allegro' => 'https://api.allegro.pl', 'antom' => 'https://open-sea-global.alipay.com',
            'asaas' => 'https://api.asaas.com/v3', 'barion' => 'https://api.barion.com', 'efi' => 'https://cobrancas.api.efipay.com.br',
            'komoju' => 'https://komoju.com/api/v1', 'liqpay' => 'https://www.liqpay.ua/api/request', 'mercadopago' => 'https://api.mercadopago.com',
            'mollie' => 'https://api.mollie.com/v2', 'pagarme' => 'https://api.pagar.me/core/v5', 'pagbank' => 'https://api.pagseguro.com',
            'paypal' => 'https://api-m.paypal.com', 'paytabs' => 'https://secure.paytabs.com', 'paytr' => 'https://www.paytr.com',
            'payu' => 'https://secure.payu.com', 'razorpay' => 'https://api.razorpay.com/v1', 'safepay' => 'https://api.getsafepay.com',
            'sslcommerz' => 'https://securepay.sslcommerz.com', 'stripe' => 'https://api.stripe.com/v1', 'tap' => 'https://api.tap.company/v2',
            'viva' => 'https://api.vivapayments.com', 'vnpay' => 'https://pay.vnpay.vn', 'xendit' => 'https://api.xendit.co',
            'yookassa' => 'https://api.yookassa.ru/v3',
        ],
        'channels' => [
            'telegram' => 'https://api.telegram.org', 'facebook' => 'https://graph.facebook.com', 'instagram' => 'https://graph.instagram.com',
            'tiktok' => 'https://business-api.tiktok.com', 'line' => 'https://api.line.me', 'vk' => 'https://api.vk.com',
            'max' => 'https://platform-api2.max.ru', 'viber' => 'https://chatapi.viber.com', 'zalo' => 'https://openapi.zalo.me',
            'wechat' => 'https://api.weixin.qq.com', 'avito' => 'https://api.avito.ru', 'twilio' => 'https://api.twilio.com',
            'telnyx' => 'https://api.telnyx.com', 'trendyol' => 'https://apigw.trendyol.com',
        ],
        'services' => [
            'google_oauth' => 'https://oauth2.googleapis.com/token', 'google_calendar' => 'https://www.googleapis.com/calendar/v3',
            'microsoft_login' => 'https://login.microsoftonline.com', 'microsoft_graph' => 'https://graph.microsoft.com/v1.0',
        ],
    ];

    /**
     * @return array<int,array{group:string,name:string,url:string,status:string,http:?int,ms:?int}>
     */
    public function run(?string $only = null): array
    {
        $targets = array_values(array_filter($this->targets(), fn ($t) => !$only || $t['name'] === $only || $t['group'] === $only));
        $results = [];
        foreach (array_chunk($targets, 10) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn ($t) => $pool->withHeaders($t['headers'])->connectTimeout(5)->timeout(10)->withoutRedirecting()->get($t['url']),
                $chunk
            ));
            foreach ($chunk as $i => $t) {
                $results[] = $this->result($t, $responses[$i] ?? null);
            }
        }

        return $results;
    }

    private function result(array $t, mixed $response): array
    {
        $http = $response instanceof Response ? $response->status() : null;
        $seconds = $response instanceof Response ? ($response->handlerStats()['total_time'] ?? null) : null;
        $status = match (true) {
            $http === null => 'unreachable',
            !$t['auth'] => 'reachable',
            $http >= 200 && $http < 300 => 'ok',
            $http === 401 || $http === 403 => 'auth_failed',
            default => 'error',
        };

        return ['group' => $t['group'], 'name' => $t['name'], 'url' => $t['url'], 'status' => $status, 'http' => $http,
            'ms' => $seconds === null ? null : (int) round($seconds * 1000)];
    }

    /** @return array<int,array{group:string,name:string,url:string,headers:array,auth:bool}> */
    private function targets(): array
    {
        $targets = [];
        $add = function (string $group, string $name, string $url, array $headers = []) use (&$targets) {
            $targets[] = ['group' => $group, 'name' => $name, 'url' => $url, 'headers' => $headers, 'auth' => $headers !== []];
        };

        // AI providers: list models with the platform key, when there is one.
        foreach ((array) config('ai.providers') as $id => $p) {
            if (empty($p['base_url'])) {
                continue;
            }
            $base = rtrim($p['base_url'], '/');
            $key = (string) ($p['key'] ?? '');
            $headers = $key === '' ? [] : match ($p['protocol'] ?? 'openai') {
                'anthropic' => ['x-api-key' => $key, 'anthropic-version' => '2023-06-01'],
                'gemini' => ['x-goog-api-key' => $key],
                default => ['Authorization' => 'Bearer ' . $key],
            };
            $add('ai', $id, $base . ($id === 'openrouter' && $key !== '' ? '/key' : '/models'), $headers);
        }

        // WhatsApp (Evolution API).
        $url = (string) config('services.whatsapp.url');
        if ($url !== '') {
            $base = str_contains($url, '://') ? rtrim($url, '/') : config('services.whatsapp.protocol', 'http') . '://' . $url . ':' . config('services.whatsapp.port', '8080');
            $key = (string) config('services.whatsapp.apikey');
            $add('channels', 'evolution', $base . '/instance/fetchInstances', $key === '' ? [] : ['apikey' => $key]);
        }

        foreach (self::HOSTS as $group => $hosts) {
            foreach ($hosts as $name => $host) {
                $add($group, $name, $host);
            }
        }

        $add('services', 'brasilapi', 'https://brasilapi.com.br/api/cnpj/v1/00000000000191');
        if (config('rag.qdrant.url')) {
            $key = (string) config('rag.qdrant.api_key');
            $add('services', 'qdrant', rtrim((string) config('rag.qdrant.url'), '/') . '/collections', $key === '' ? [] : ['api-key' => $key]);
        }

        return $targets;
    }
}
