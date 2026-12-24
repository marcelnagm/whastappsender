<?php

namespace App\Services\Messengers;

/** Registry of the generic messenger drivers (Viber, VK, WeChat, MAX, RCS). */
class Messengers
{
    public const KEYS = ['viber', 'vk', 'wechat', 'max', 'rcs', 'sms_twilio', 'sms_telnyx', 'line', 'zalo', 'allegro', 'trendyol', 'avito', 'apple'];

    /** contact / chat jid prefix per channel ("wc" is taken by the website chat) */
    public const PREFIXES = ['vb' => 'viber', 'vk' => 'vk', 'wx' => 'wechat', 'mx' => 'max', 'rc' => 'rcs', 'sm' => 'sms', 'ln' => 'line', 'zl' => 'zalo', 'al' => 'allegro', 'ty' => 'trendyol', 'av' => 'avito', 'am' => 'apple'];

    public static function driver(string $key): MessengerDriver
    {
        return match ($key) {
            'viber' => new ViberDriver(),
            'vk' => new VkDriver(),
            'wechat' => new WechatDriver(),
            'max' => new MaxDriver(),
            'rcs' => new RcsDriver(),
            'sms_twilio' => new TwilioSmsDriver(),
            'sms_telnyx' => new TelnyxSmsDriver(),
            'line' => new LineDriver(),
            'zalo' => new ZaloDriver(),
            'allegro' => new AllegroDriver(),
            'trendyol' => new TrendyolDriver(),
            'avito' => new AvitoDriver(),
            'apple' => new AppleDriver(),
            default => throw new \InvalidArgumentException("Unknown channel $key"),
        };
    }

    /** @return array<string,MessengerDriver> */
    public static function all(): array
    {
        return collect(self::KEYS)->mapWithKeys(fn ($k) => [$k => self::driver($k)])->all();
    }
}
