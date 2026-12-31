<?php

namespace App\Services\Messengers;

use Illuminate\Support\Facades\Http;

/** Downloads a customer's attachment announced by a provider webhook (https only, public hosts only, size capped). */
class MediaFetcher
{
    /** @return array{binary:string,mime:string}|null */
    public static function fetch(string $url, array $auth = [], ?string $mime = null): ?array
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!$host || parse_url($url, PHP_URL_SCHEME) !== 'https' || !self::publicHost($host)) {
            return null;
        }
        try {
            $req = Http::timeout(30)->withOptions(['allow_redirects' => false]);
            if ($auth) {
                $req = $req->withBasicAuth($auth[0], $auth[1]);
            }
            $r = $req->get($url);
            // one hop (Twilio media redirects to its CDN): the target is checked again and never gets the credentials
            if ($r->redirect()) {
                $next = (string) $r->header('Location');
                $nextHost = parse_url($next, PHP_URL_HOST);
                if (!$nextHost || parse_url($next, PHP_URL_SCHEME) !== 'https' || !self::publicHost($nextHost)) {
                    return null;
                }
                $r = Http::timeout(30)->withOptions(['allow_redirects' => false])->get($next);
            }
            if (!$r->successful() || strlen($r->body()) > (int) config('chat.max_upload_kb', 16384) * 1024) {
                return null;
            }

            return ['binary' => $r->body(), 'mime' => $mime ?: (string) strtok((string) $r->header('Content-Type'), ';')];
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function publicHost(string $host): bool
    {
        if (app()->environment('testing') && str_ends_with($host, '.test')) {
            return true;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return (bool) $ips;
    }

    public static function typeFromMime(?string $mime): string
    {
        return match (true) {
            str_starts_with((string) $mime, 'image/') => 'image',
            str_starts_with((string) $mime, 'video/') => 'video',
            str_starts_with((string) $mime, 'audio/') => 'audio',
            default => 'document',
        };
    }
}
