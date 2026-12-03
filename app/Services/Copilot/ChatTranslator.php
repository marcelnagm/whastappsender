<?php

namespace App\Services\Copilot;

use App\Models\ChatMessage;
use App\Models\CopilotSetting;
use App\Models\MessageTranslation;
use App\Models\User;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Insights\InsightGenerator;

/**
 * Translation inside the conversation: a customer message into the language the team reads (cached per message) and a draft into the
 * customer's language. It uses the account's own AI agent; the text goes through the same privacy filter as every other AI call.
 */
class ChatTranslator
{
    public function __construct(private LlmClient $llm, private InsightGenerator $agents)
    {
    }

    /** Language code as the AI should receive it (pt, en, zh-CN...) or null when it is not one. */
    public static function normalize(?string $code): ?string
    {
        $code = trim((string) $code);
        if (!preg_match('/^[a-z]{2,3}([-_][A-Za-z]{2,4})?$/', $code)) {
            return null;
        }

        return str_replace('_', '-', $code);
    }

    /** The language the team reads: the setting, else the user's interface language. */
    public function teamLanguage(User $owner): string
    {
        $cfg = CopilotSetting::where('user_id', $owner->id)->first();

        return self::normalize($cfg?->agent_language) ?? self::normalize($owner->preferredLocale() ?? config('app.locale')) ?? 'en';
    }

    /** @return array{text:string,source:?string,to:string,cached:bool,same_language:bool} */
    public function message(ChatMessage $message, User $owner, ?string $to = null, bool $force = false): array
    {
        $to = self::normalize($to) ?? $this->teamLanguage($owner);
        $body = trim((string) $message->body);
        if ($body === '') {
            throw new LlmException(__('This message has no text to translate.'));
        }
        $hit = MessageTranslation::where('message_id', $message->id)->where('lang', $to)->first();
        if ($hit && !$force) {
            return ['text' => $hit->text, 'source' => $hit->source_lang, 'to' => $to, 'cached' => true, 'same_language' => $hit->source_lang === $to];
        }

        [$text, $source] = $this->run($owner, $body, $to);
        MessageTranslation::updateOrCreate(['message_id' => $message->id, 'lang' => $to], ['source_lang' => $source, 'text' => $text]);

        return ['text' => $text, 'source' => $source, 'to' => $to, 'cached' => false, 'same_language' => $source === $to];
    }

    /** A free text (the draft of the attendant) into the language of the customer. Nothing is stored and nothing is sent. */
    public function text(string $text, string $to, User $owner): array
    {
        $lang = self::normalize($to);
        if (!$lang) {
            throw new LlmException(__('Use a language code such as en, es or pt-BR.'));
        }
        if (trim($text) === '') {
            throw new LlmException(__('There is no text to translate.'));
        }
        [$out, $source] = $this->run($owner, $text, $lang);

        return ['text' => $out, 'source' => $source, 'to' => $lang];
    }

    /** @return array{0:string,1:?string} translation and detected source language */
    private function run(User $owner, string $text, string $to): array
    {
        $profile = $this->agents->profileFor($owner);
        if (!$profile) {
            throw new LlmException(__('Create and turn on an AI agent (with its API key) to translate.'));
        }
        $text = mb_substr($text, 0, (int) config('copilot.translation.max_chars', 2000));
        $system = 'You translate a message of a customer conversation. Answer ONLY with JSON: {"source":"ISO 639-1 code of the original language","translation":"the translation"}. '
            . "Translate into the language with code {$to}. Keep names, numbers, links, emojis and line breaks exactly. Add nothing, explain nothing. If the text is already in {$to}, return it unchanged.";
        $r = $this->llm->chat($profile, $system, [['role' => 'user', 'content' => $text]]);
        AiUsageLog::record($owner->id, 'copilot_translate', $profile, $profile->provider, $profile->model, $r['tokens_in'] ?? null, $r['tokens_out'] ?? null);

        return self::parse((string) $r['reply'], $text);
    }

    /** Tolerant reader: a model that ignores the JSON format still gives a usable translation. */
    public static function parse(string $reply, string $original): array
    {
        if (preg_match('/\{.*\}/s', $reply, $m) && is_array($j = json_decode($m[0], true)) && is_string($j['translation'] ?? null) && trim($j['translation']) !== '') {
            $src = is_string($j['source'] ?? null) ? self::normalize(strtolower(trim($j['source']))) : null;

            return [trim($j['translation']), $src];
        }
        $plain = trim($reply);

        return [$plain !== '' ? $plain : $original, null];
    }
}
