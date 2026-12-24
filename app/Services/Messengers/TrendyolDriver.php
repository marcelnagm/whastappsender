<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Trendyol "questions to the seller" (Turkey). Credentials: seller id, API key and API secret. Each customer question
 * arrives by polling; the reply answers the latest open question of that customer (10 to 2000 characters).
 */
class TrendyolDriver extends MessengerDriver
{
    private const API = 'https://apigw.trendyol.com/integration/qna/sellers/';

    public function key(): string { return 'trendyol'; }
    public function label(): string { return 'Trendyol'; }
    public function prefix(): string { return 'ty'; }
    public function icon(): string { return 'bi-bag'; }
    public function inboundMode(): string { return 'poll'; }

    public function fields(): array
    {
        return [
            'seller_id' => ['label' => 'Seller ID', 'secret' => false],
            'token' => ['label' => 'API key', 'secret' => true],
            'api_secret' => ['label' => 'API secret', 'secret' => true],
        ];
    }

    private function http(string $seller, string $key, string $secret)
    {
        return Http::timeout(20)->withBasicAuth($key, $secret)->withHeaders(['User-Agent' => $seller . ' - SelfIntegration']);
    }

    private function client(Instance $i)
    {
        return $this->http((string) $i->ext_id, (string) $i->ext_token, (string) ($i->ext_extra['api_secret'] ?? ''));
    }

    public function connect(array $c): array
    {
        $seller = trim((string) ($c['seller_id'] ?? ''));
        $key = trim((string) ($c['token'] ?? ''));
        $secret = trim((string) ($c['api_secret'] ?? ''));
        if (!ctype_digit($seller)) {
            throw new MessengerException(__('The seller ID must contain digits only.'));
        }
        $this->ensureOk($this->http($seller, $key, $secret)->get(self::API . $seller . '/questions/filter', ['size' => 1]), 'Trendyol');

        return ['name' => 'Trendyol ' . $seller, 'username' => $seller, 'ext_id' => $seller, 'ext_token' => $key, 'ext_extra' => ['api_secret' => $secret]];
    }

    public function send(Instance $instance, string $remoteId, string $text): string
    {
        $length = mb_strlen($text);
        if ($length < 10 || $length > 2000) {
            throw new MessengerException(__('Trendyol answers must have 10 to 2000 characters.'));
        }
        $chat = \App\Models\Chat::where('instance_id', $instance->id)->where('remote_jid', 'ty:' . $remoteId)->first();
        $last = $chat ? \App\Models\ChatMessage::where('chat_id', $chat->id)->where('from_me', false)->latest('message_timestamp')->latest('id')->value('message_id') : null;
        if (!$last) {
            throw new MessengerException(__('There is no customer question to answer.'));
        }
        $question = substr($last, strrpos($last, ':') + 1);
        $r = $this->ensureOk($this->client($instance)->post(self::API . $instance->ext_id . '/questions/' . rawurlencode($question) . '/answers', ['text' => $text]), 'Trendyol');

        return (string) ($r['answerId'] ?? $question . '-a' . time());
    }

    public function poll(Instance $instance): array
    {
        $rows = $this->ensureOk($this->client($instance)->get(self::API . $instance->ext_id . '/questions/filter', [
            'status' => 'WAITING_FOR_ANSWER', 'size' => 50,
        ]), 'Trendyol')['content'] ?? [];

        $events = [];
        foreach (array_reverse($rows) as $q) {
            if (empty($q['id']) || empty($q['customerId'])) {
                continue;
            }
            $events[] = [
                'remote_id' => (string) $q['customerId'], 'name' => !empty($q['userName']) ? $q['userName'] : null,
                'text' => (string) ($q['text'] ?? ''), 'type' => 'text', 'message_id' => (string) $q['id'],
                'timestamp' => !empty($q['creationDate']) ? intdiv((int) $q['creationDate'], 1000) : null,
            ];
        }

        return $events; // already stored questions are ignored (unique message id)
    }
}
