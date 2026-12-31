<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * SMS through Twilio. ext_id = Account SID, ext_token = Auth Token, ext_username = sender (E.164 number, or a Messaging Service SID "MG…").
 * Inbound: set the number's "A message comes in" webhook to the URL shown (it carries our secret) - requests are also checked with X-Twilio-Signature.
 */
class TwilioSmsDriver extends MessengerDriver
{
    private const API = 'https://api.twilio.com/2010-04-01/Accounts/';

    public function key(): string { return 'sms_twilio'; }
    public function label(): string { return 'SMS (Twilio)'; }
    public function contactChannel(): string { return 'sms'; }
    public function prefix(): string { return 'sm'; }
    public function icon(): string { return 'bi-chat-text'; }

    public function inboundMode(): string { return 'manual'; }
    public function secretInUrl(): bool { return true; }

    public function fields(): array
    {
        return [
            'account_sid' => ['label' => 'Twilio Account SID', 'secret' => false],
            'token' => ['label' => 'Twilio Auth Token', 'secret' => true],
            'from' => ['label' => 'Sender number (+15551234567) or Messaging Service SID', 'secret' => false],
        ];
    }

    public function connect(array $c): array
    {
        $sid = trim((string) ($c['account_sid'] ?? ''));
        $token = trim((string) ($c['token'] ?? ''));
        $from = trim((string) ($c['from'] ?? ''));
        if (!preg_match('/^AC[0-9a-f]{32}$/i', $sid)) {
            throw new MessengerException(__('Invalid Twilio Account SID.'));
        }
        if (!preg_match('/^(\+\d{6,15}|MG[0-9a-f]{32})$/i', $from)) {
            throw new MessengerException(__('Sender must be a number like +15551234567 or a Messaging Service SID.'));
        }
        $r = Http::timeout(20)->withBasicAuth($sid, $token)->get(self::API . $sid . '.json');
        $j = $this->ensureOk($r, 'Twilio');

        return ['name' => (string) ($j['friendly_name'] ?? 'Twilio SMS'), 'username' => $from, 'ext_id' => $sid, 'ext_token' => $token, 'ext_extra' => []];
    }

    public function send(Instance $instance, string $remoteId, string $text): string
    {
        $from = (string) $instance->ext_username;
        $form = ['To' => $remoteId, 'Body' => $text] + (str_starts_with($from, 'MG') ? ['MessagingServiceSid' => $from] : ['From' => $from]);
        $r = $this->ensureOk(Http::timeout(20)->withBasicAuth((string) $instance->ext_id, (string) $instance->ext_token)->asForm()->post(self::API . $instance->ext_id . '/Messages.json', $form), 'Twilio');

        return (string) ($r['sid'] ?? uniqid('sm'));
    }

    /** MMS (images, video, audio, PDF; the carrier decides what it delivers). */
    public function sendMedia(Instance $instance, string $remoteId, array $media): string
    {
        $from = (string) $instance->ext_username;
        $form = ['To' => $remoteId, 'MediaUrl' => $media['url']] + (str_starts_with($from, 'MG') ? ['MessagingServiceSid' => $from] : ['From' => $from]);
        if ($media['caption']) {
            $form['Body'] = $media['caption'];
        }
        $r = $this->ensureOk(Http::timeout(30)->withBasicAuth((string) $instance->ext_id, (string) $instance->ext_token)->asForm()->post(self::API . $instance->ext_id . '/Messages.json', $form), 'Twilio');

        return (string) ($r['sid'] ?? uniqid('sm'));
    }

    private function signatureOk(Request $request, Instance $instance): bool
    {
        // Twilio signs the values as sent; TrimStrings / ConvertEmptyStringsToNull change the request bag, so read the raw body
        parse_str((string) $request->getContent(), $params);
        $params = $params ?: $request->post(); // the test client sends no raw body
        ksort($params, SORT_STRING);
        $data = $this->webhookUrl($instance, true);
        foreach ($params as $k => $v) {
            $data .= $k . (is_array($v) ? '' : $v);
        }
        $expected = base64_encode(hash_hmac('sha1', $data, (string) $instance->ext_token, true));

        return hash_equals($expected, (string) $request->header('X-Twilio-Signature', ''));
    }

    public function webhook(Request $request, Instance $instance): array
    {
        abort_unless(hash_equals((string) $instance->ext_secret, (string) $request->query('s', '')), 401);
        abort_unless($this->signatureOk($request, $instance), 401);

        $events = [];
        $from = (string) $request->input('From', '');
        if ($from !== '' && !str_contains($from, ':') && $request->input('MessageSid')) { // "whatsapp:+55…" belongs to the WhatsApp channel
            $body = (string) $request->input('Body', '');
            $media = (int) $request->input('NumMedia', 0) > 0 && $request->input('MediaUrl0')
                ? ['url' => (string) $request->input('MediaUrl0'), 'mime' => $request->input('MediaContentType0'), 'auth' => [(string) $instance->ext_id, (string) $instance->ext_token]] : null;
            $events[] = [
                'media' => $media,
                'remote_id' => $from, 'name' => $request->input('ProfileName'), 'text' => $body !== '' ? $body : null,
                'type' => $body !== '' ? 'text' : 'unsupported', 'message_id' => (string) $request->input('MessageSid'), 'timestamp' => time(),
            ];
        }

        return ['response' => response('<?xml version="1.0" encoding="UTF-8"?><Response></Response>', 200)->header('Content-Type', 'text/xml'), 'events' => $events];
    }
}
