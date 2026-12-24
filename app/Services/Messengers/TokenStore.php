<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Support\Facades\Cache;

/**
 * Short-lived access tokens with (possibly single-use) refresh tokens, kept encrypted on the instance. The lock stops
 * two workers from spending the same refresh token.
 */
class TokenStore
{
    /** @param \Closure(array):array $refresh receives ext_extra, returns access_token, expires_at and optionally refresh_token */
    public static function get(Instance $instance, \Closure $refresh): string
    {
        if ((int) ($instance->ext_extra['expires_at'] ?? 0) > time()) {
            return (string) $instance->ext_token;
        }

        return Cache::lock('messenger-token:' . $instance->id, 60)->block(30, function () use ($instance, $refresh) {
            $instance->refresh();
            if ((int) ($instance->ext_extra['expires_at'] ?? 0) > time()) {
                return (string) $instance->ext_token;
            }
            $new = $refresh((array) $instance->ext_extra);
            $token = $new['access_token'];
            unset($new['access_token']);
            $instance->forceFill(['ext_token' => $token, 'ext_extra' => array_merge((array) $instance->ext_extra, $new)])->save();

            return $token;
        });
    }

    public static function put(Instance $instance, array $values): void
    {
        $instance->forceFill(['ext_extra' => array_merge((array) $instance->ext_extra, $values)])->save();
    }
}
