<?php

namespace App\Services\Copilot;

/** Replaces personal identifiers in a text with placeholders before it leaves for an AI provider. */
class PiiMasker
{
    /** @return array{0:string,1:int} masked text and how many identifiers were replaced */
    public static function mask(string $text): array
    {
        $n = 0;
        $rules = [
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i' => '[email]',
            '/\b\d{3}\.?\d{3}\.?\d{3}-?\d{2}\b/' => '[cpf]',
            '/\b\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}\b/' => '[cnpj]',
            '/\b(?:\d[ -]?){13,19}\b/' => '[card]',
            '/(?<!\w)(?:\+?\d{1,3}[ .-]?)?\(?\d{2}\)?[ .-]?9?\d{4}[ .-]?\d{4}(?!\w)/' => '[phone]',
        ];
        foreach ($rules as $re => $to) {
            $text = preg_replace_callback($re, function () use ($to, &$n) {
                $n++;

                return $to;
            }, $text) ?? $text;
        }

        return [$text, $n];
    }
}
