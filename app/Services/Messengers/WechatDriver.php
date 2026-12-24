<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * WeChat Official Account (plaintext mode). ext_id = AppID, ext_token = AppSecret, ext_secret = the "Token" typed in the
 * WeChat console next to the server URL. Customer service messages are only accepted for 48 h after the customer's message.
 */
class WechatDriver extends MessengerDriver
{
    private const API = 'https://api.weixin.qq.com/cgi-bin/';

    public function key(): string { return 'wechat'; }
    public function label(): string { return 'WeChat'; }
    public function prefix(): string { return 'wx'; }
    public function icon(): string { return 'bi-wechat'; }
    public function replyWindowHours(): ?int { return 48; }

    public function inboundMode(): string { return 'manual'; }

    public function fields(): array
    {
        return ['app_id' => ['label' => 'AppID', 'secret' => false], 'token' => ['label' => 'AppSecret', 'secret' => true]];
    }

    private function accessToken(string $appId, string $secret): string
    {
        return Cache::remember('wechat_at_' . md5($appId . $secret), 6000, function () use ($appId, $secret) {
            $j = (array) Http::timeout(20)->get(self::API . 'token', ['grant_type' => 'client_credential', 'appid' => $appId, 'secret' => $secret])->json();
            if (empty($j['access_token'])) {
                throw new MessengerException('WeChat: ' . ($j['errmsg'] ?? 'token request failed'));
            }

            return (string) $j['access_token'];
        });
    }

    public function connect(array $c): array
    {
        $appId = trim((string) ($c['app_id'] ?? ''));
        $secret = trim((string) ($c['token'] ?? ''));
        $this->accessToken($appId, $secret);

        return ['name' => 'WeChat ' . $appId, 'username' => $appId, 'ext_id' => $appId, 'ext_token' => $secret, 'ext_extra' => []];
    }

    public function send(Instance $instance, string $remoteId, string $text): string
    {
        $at = $this->accessToken((string) $instance->ext_id, (string) $instance->ext_token);
        $j = (array) Http::timeout(20)->post(self::API . 'message/custom/send?access_token=' . $at, [
            'touser' => $remoteId, 'msgtype' => 'text', 'text' => ['content' => $text],
        ])->json();
        if ((int) ($j['errcode'] ?? 0) !== 0) {
            Cache::forget('wechat_at_' . md5($instance->ext_id . $instance->ext_token));
            throw new MessengerException('WeChat: ' . ($j['errmsg'] ?? 'send failed'));
        }

        return 'wx' . bin2hex(random_bytes(6));
    }

    /** Temporary media upload, then a customer-service message with the media_id. WeChat has no generic file message. */
    public function sendMedia(Instance $instance, string $remoteId, array $media): string
    {
        $type = ['image' => 'image', 'audio' => 'voice', 'video' => 'video'][$media['type']] ?? null;
        if (!$type) {
            throw new MessengerException(__('WeChat accepts images, voice and video only.'));
        }
        $at = $this->accessToken((string) $instance->ext_id, (string) $instance->ext_token);
        $up = (array) Http::timeout(60)->attach('media', ($media['binary'])(), $media['name'])->post(self::API . 'media/upload?access_token=' . $at . '&type=' . $type)->json();
        if (empty($up['media_id'])) {
            throw new MessengerException('WeChat: ' . ($up['errmsg'] ?? 'media upload failed'));
        }
        $body = ['touser' => $remoteId, 'msgtype' => $type, $type => ['media_id' => $up['media_id']] + ($type === 'video' ? ['title' => mb_substr($media['name'], 0, 60), 'description' => (string) $media['caption']] : [])];
        $j = (array) Http::timeout(20)->post(self::API . 'message/custom/send?access_token=' . $at, $body)->json();
        if ((int) ($j['errcode'] ?? 0) !== 0) {
            throw new MessengerException('WeChat: ' . ($j['errmsg'] ?? 'send failed'));
        }
        if ($media['caption'] && $type !== 'video') {
            $this->send($instance, $remoteId, $media['caption']);
        }

        return 'wx' . bin2hex(random_bytes(6));
    }

    private function signatureOk(Request $r, Instance $i): bool
    {
        $parts = [(string) $i->ext_secret, (string) $r->query('timestamp'), (string) $r->query('nonce')];
        sort($parts, SORT_STRING);

        return hash_equals(sha1(implode('', $parts)), (string) $r->query('signature'));
    }

    public function webhook(Request $request, Instance $instance): array
    {
        abort_unless($this->signatureOk($request, $instance), 401);

        if ($request->isMethod('get')) { // server URL verification
            return ['response' => response((string) $request->query('echostr'), 200)->header('Content-Type', 'text/plain'), 'events' => []];
        }

        $events = [];
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($request->getContent(), \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_use_internal_errors($prev);
        if ($xml && (string) $xml->FromUserName !== '' && (string) $xml->MsgType !== 'event') {
            $text = (string) $xml->MsgType === 'text' ? (string) $xml->Content : null;
            $events[] = [
                'media' => (string) $xml->MsgType === 'image' && (string) $xml->PicUrl !== '' ? ['url' => str_replace('http://', 'https://', (string) $xml->PicUrl), 'mime' => 'image/jpeg'] : null,
                'remote_id' => (string) $xml->FromUserName, 'name' => null, 'text' => $text,
                'type' => $text !== null ? 'text' : 'unsupported',
                'message_id' => (string) ($xml->MsgId ?: uniqid('wx')), 'timestamp' => (int) $xml->CreateTime ?: null,
            ];
        }

        return ['response' => response('success', 200)->header('Content-Type', 'text/plain'), 'events' => $events];
    }
}
