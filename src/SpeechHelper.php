<?php
/**
 * Pure speech-normalisation and phrase-matching helpers.
 */

declare(strict_types=1);

final class SpeechHelper
{
    public static function normaliseSpeech(string $speech): string
    {
        $text = mb_strtolower(trim($speech));
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /** Whole-word (or whole-phrase) match, so "card" never matches "cardigan". */
    public static function saidPhrase(string $text, string $phrase): bool
    {
        $phrase = self::normaliseSpeech($phrase);
        if ($phrase === '') {
            return false;
        }
        $pattern = '/\b' . str_replace(' ', '\s+', preg_quote($phrase, '/')) . '\b/u';
        return preg_match($pattern, $text) === 1;
    }
}
