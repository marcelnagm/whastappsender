<?php

/*
|--------------------------------------------------------------------------
| Supported Languages
|--------------------------------------------------------------------------
|
| Every key must match a translation file in /lang (for example lang/pt_BR.json
| and the lang/pt_BR/ folder). To add a language, add an entry here and create
| its translation files; the selector picks it up automatically.
|
| name   : English name (used in aria-labels / tooltips)
| native : name shown to the user in the selector
| flag   : emoji shown next to the name
| html   : value for <html lang="..."> (BCP 47)
| carbon : locale used by Carbon for dates (diffForHumans, translatedFormat...)
| rtl    : true for right-to-left scripts (sets dir="rtl" on <html>)
|
*/

return [

    // Used when nothing else can be detected (user, session, cookie, browser).
    'default' => env('APP_LOCALE', 'en'),

    'supported' => [
        'en' => [
            'name' => 'English',
            'native' => 'English',
            'flag' => '🇺🇸',
            'html' => 'en',
            'carbon' => 'en',
        ],
        'pt_BR' => [
            'name' => 'Portuguese (Brazil)',
            'native' => 'Português (Brasil)',
            'flag' => '🇧🇷',
            'html' => 'pt-BR',
            'carbon' => 'pt_BR',
        ],
        'es' => [
            'name' => 'Spanish',
            'native' => 'Español',
            'flag' => '🇪🇸',
            'html' => 'es',
            'carbon' => 'es',
        ],
        'zh_CN' => [
            'name' => 'Chinese (Simplified)',
            'native' => '简体中文',
            'flag' => '🇨🇳',
            'html' => 'zh-CN',
            'carbon' => 'zh_CN',
        ],
        'hi' => [
            'name' => 'Hindi',
            'native' => 'हिन्दी',
            'flag' => '🇮🇳',
            'html' => 'hi',
            'carbon' => 'hi',
        ],
        'ar' => [
            'name' => 'Arabic',
            'native' => 'العربية',
            'flag' => '🇸🇦',
            'html' => 'ar',
            'carbon' => 'ar',
            'rtl' => true,
        ],
        'fr' => [
            'name' => 'French',
            'native' => 'Français',
            'flag' => '🇫🇷',
            'html' => 'fr',
            'carbon' => 'fr',
        ],
        'bn' => [
            'name' => 'Bengali',
            'native' => 'বাংলা',
            'flag' => '🇧🇩',
            'html' => 'bn',
            'carbon' => 'bn',
        ],
        'ru' => [
            'name' => 'Russian',
            'native' => 'Русский',
            'flag' => '🇷🇺',
            'html' => 'ru',
            'carbon' => 'ru',
        ],
        'ur' => [
            'name' => 'Urdu',
            'native' => 'اردو',
            'flag' => '🇵🇰',
            'html' => 'ur',
            'carbon' => 'ur',
            'rtl' => true,
        ],
        'id' => [
            'name' => 'Indonesian',
            'native' => 'Bahasa Indonesia',
            'flag' => '🇮🇩',
            'html' => 'id',
            'carbon' => 'id',
        ],
        'de' => [
            'name' => 'German',
            'native' => 'Deutsch',
            'flag' => '🇩🇪',
            'html' => 'de',
            'carbon' => 'de',
        ],
        'ja' => [
            'name' => 'Japanese',
            'native' => '日本語',
            'flag' => '🇯🇵',
            'html' => 'ja',
            'carbon' => 'ja',
        ],
        'mr' => [
            'name' => 'Marathi',
            'native' => 'मराठी',
            'flag' => '🇮🇳',
            'html' => 'mr',
            'carbon' => 'mr',
        ],
        'te' => [
            'name' => 'Telugu',
            'native' => 'తెలుగు',
            'flag' => '🇮🇳',
            'html' => 'te',
            'carbon' => 'te',
        ],
        'tr' => [
            'name' => 'Turkish',
            'native' => 'Türkçe',
            'flag' => '🇹🇷',
            'html' => 'tr',
            'carbon' => 'tr',
        ],
        'ta' => [
            'name' => 'Tamil',
            'native' => 'தமிழ்',
            'flag' => '🇮🇳',
            'html' => 'ta',
            'carbon' => 'ta',
        ],
        'vi' => [
            'name' => 'Vietnamese',
            'native' => 'Tiếng Việt',
            'flag' => '🇻🇳',
            'html' => 'vi',
            'carbon' => 'vi',
        ],
        'it' => [
            'name' => 'Italian',
            'native' => 'Italiano',
            'flag' => '🇮🇹',
            'html' => 'it',
            'carbon' => 'it',
        ],
        'pl' => [
            'name' => 'Polish',
            'native' => 'Polski',
            'flag' => '🇵🇱',
            'html' => 'pl',
            'carbon' => 'pl',
        ],
        'uk' => [
            'name' => 'Ukrainian',
            'native' => 'Українська',
            'flag' => '🇺🇦',
            'html' => 'uk',
            'carbon' => 'uk',
        ],
        'nl' => [
            'name' => 'Dutch',
            'native' => 'Nederlands',
            'flag' => '🇳🇱',
            'html' => 'nl',
            'carbon' => 'nl',
        ],
        'ro' => [
            'name' => 'Romanian',
            'native' => 'Română',
            'flag' => '🇷🇴',
            'html' => 'ro',
            'carbon' => 'ro',
        ],
        'el' => [
            'name' => 'Greek',
            'native' => 'Ελληνικά',
            'flag' => '🇬🇷',
            'html' => 'el',
            'carbon' => 'el',
        ],
        'cs' => [
            'name' => 'Czech',
            'native' => 'Čeština',
            'flag' => '🇨🇿',
            'html' => 'cs',
            'carbon' => 'cs',
        ],
        'hu' => [
            'name' => 'Hungarian',
            'native' => 'Magyar',
            'flag' => '🇭🇺',
            'html' => 'hu',
            'carbon' => 'hu',
        ],
    ],

    'session_key' => 'locale',

    // Cookie that remembers the choice of guests (1 year).
    'cookie' => 'locale',
    'cookie_minutes' => 525600,
];
