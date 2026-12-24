<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;

/**
 * One text messenger. Drivers are stateless; every call gets the Instance holding the credentials
 * (ext_token / ext_secret / ext_id / ext_username / ext_extra). Text only: media is shown as a placeholder.
 */
abstract class MessengerDriver
{
    abstract public function key(): string;

    abstract public function label(): string;

    /** channel written on contacts / statistics (SMS providers share "sms") */
    public function contactChannel(): string
    {
        return $this->key();
    }

    /** jid prefix without colon */
    abstract public function prefix(): string;

    abstract public function icon(): string;

    /** @return array<string,array{label:string,secret:bool}> connect-form fields */
    abstract public function fields(): array;

    /**
     * Validates the credentials against the provider.
     *
     * @return array{name:string,username:string,ext_id:?string,ext_token:string,ext_extra:array}
     *
     * @throws MessengerException
     */
    abstract public function connect(array $credentials): array;

    /** auto = register() sets the webhook; manual = paste webhookUrl() in the provider console; poll = messengers:poll */
    public function inboundMode(): string
    {
        return 'auto';
    }

    /** True when the webhook URL itself carries the secret */
    public function secretInUrl(): bool
    {
        return false;
    }

    /** New events for providers without webhooks. @throws MessengerException */
    public function poll(Instance $instance): array
    {
        return [];
    }

    /** Tells the provider where to deliver messages (instance already saved). @throws MessengerException */
    public function register(Instance $instance): void
    {
    }

    public function unregister(Instance $instance): void
    {
    }

    /** @throws MessengerException returns the provider message id */
    abstract public function send(Instance $instance, string $remoteId, string $text): string;

    /**
     * Authenticates and decodes one webhook call.
     *
     * @return array{response:mixed,events:array<int,array{remote_id:string,name:?string,text:?string,type:string,message_id:string,timestamp:?int}>}
     */
    public function webhook(Request $request, Instance $instance): array
    {
        abort(404); // providers without webhooks (see poll)
    }

    /**
     * Sends a file the agent attached (same stored file as WhatsApp: ChatMessage::media_path on the default disk, e.g. MinIO).
     * $media: type (image|video|audio|document), mime, name, size, caption, url (temporary signed link the provider can fetch),
     * binary (closure returning the file contents, for providers that need an upload first).
     *
     * @throws MessengerException
     * @return string provider message id
     */
    public function sendMedia(Instance $instance, string $remoteId, array $media): string
    {
        throw new MessengerException(__(':channel supports text messages only.', ['channel' => $this->label()]));
    }

    /** True when the provider itself needs the customer to write first (reply window), in hours; null = no window */
    public function replyWindowHours(): ?int
    {
        return null;
    }

    public function webhookUrl(Instance $instance, bool $withSecret = false): string
    {
        $url = rtrim((string) config('app.url'), '/') . '/api/webhooks/messenger/' . $this->key() . '/' . $instance->id;

        return $withSecret ? $url . '?s=' . $instance->ext_secret : $url;
    }

    protected function requireHttps(Instance $instance): void
    {
        if (!str_starts_with($this->webhookUrl($instance), 'https://') && !app()->environment('testing')) {
            throw new MessengerException(__(':channel only delivers messages to https addresses. Set APP_URL to your public https domain.', ['channel' => $this->label()]));
        }
    }

    protected function extOf(array $media): string
    {
        return strtolower(pathinfo((string) ($media['name'] ?? ''), PATHINFO_EXTENSION)) ?: 'bin';
    }

    protected function ensureOk(\Illuminate\Http\Client\Response $r, string $what): array
    {
        $json = (array) $r->json();
        if ($r->failed()) {
            throw new MessengerException($what . ': ' . mb_substr((string) ($json['message'] ?? $json['error'] ?? $json['description'] ?? $r->body()), 0, 200));
        }

        return $json;
    }
}
