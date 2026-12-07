<?php
/**
 * Config wrapper with dot-notation access + language helpers.
 */

declare(strict_types=1);

final class Config
{
    /** @var array<string, mixed> */
    private array $data;
    /** Per-prompt settings; empty until bootstrap or the GUI fills it. */
    private ?PromptSettings $promptSettings = null;

    /** @param array<string, mixed> $data */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $parts = explode('.', $key);
        $value = $this->data;
        foreach ($parts as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }

    public function set(string $key, mixed $value): void
    {
        $parts = explode('.', $key);
        $ref = &$this->data;
        foreach ($parts as $part) {
            if (!isset($ref[$part]) || !is_array($ref[$part])) {
                $ref[$part] = [];
            }
            $ref = &$ref[$part];
        }
        $ref = $value;
        unset($ref);
    }

    /** @return list<array{key:string,label:string,option:string,tts_language:string,speech_language:string,voice:string}> */
    public function languages(): array
    {
        $list = $this->get('languages', []);
        return is_array($list) ? array_values($list) : [];
    }

    /** @return array{key:string,label:string,option:string,tts_language:string,speech_language:string,voice:string}|null */
    public function languageByKey(string $key): ?array
    {
        foreach ($this->languages() as $lang) {
            if (($lang['key'] ?? '') === $key) {
                return $lang;
            }
        }
        return null;
    }

    /** @return array{key:string,label:string,option:string,tts_language:string,speech_language:string,voice:string}|null */
    public function languageByOption(string $option): ?array
    {
        foreach ($this->languages() as $lang) {
            if (($lang['option'] ?? '') === $option) {
                return $lang;
            }
        }
        return null;
    }

    /**
     * Effective <Say> voice for a language: the language row's own `voice`
     * when set, otherwise audio.tts_default_voice. Empty means "let NetSapiens
     * use whatever Voice Services has for that language".
     */
    public function voiceFor(string $langKey): string
    {
        $lang = $this->languageByKey($langKey);
        $voice = trim((string)($lang['voice'] ?? ''));
        if ($voice === '') {
            $voice = trim((string)$this->get('audio.tts_default_voice', ''));
        }
        return $voice;
    }

    /**
     * Speech-recogniser language for a language key ("en-US"): what the
     * <Gather language> attribute and the spoken hints are set to.
     *
     * The language row wins (its `speech_language`), then audio.speech_default_language,
     * then the TTS default. This used to be a call to a method that did not
     * exist (Config::speechLanguage), which made every dictated field — the
     * verification email, every address line, the signup name — a fatal error.
     */
    public function speechLanguage(string $langKey): string
    {
        $lang = $this->languageByKey($langKey);
        $language = trim((string)($lang['speech_language'] ?? ''));
        if ($language === '') {
            $language = trim((string)$this->get('audio.speech_default_language', ''));
        }
        if ($language === '') {
            $language = trim((string)$this->get('audio.tts_default_language', ''));
        }
        return $language !== '' ? $language : 'en-US';
    }

    /**
     * Voice for a language's TTS rows. Same rule as voiceFor(); kept as its own
     * name because call sites read "the voice we speak this language with".
     */
    public function ttsVoice(string $langKey): string
    {
        return $this->voiceFor($langKey);
    }

    /** Effective <Say> language: the row's `tts_language`, else the default. */
    public function ttsLanguageFor(string $langKey): string
    {
        $lang = $this->languageByKey($langKey);
        $language = trim((string)($lang['tts_language'] ?? ''));
        if ($language === '') {
            $language = trim((string)$this->get('audio.tts_default_language', 'en-US'));
        }
        return $language !== '' ? $language : 'en-US';
    }

    /**
     * Per-prompt behaviour set from the admin GUI (config/ivr.json).
     *
     * Held on the Config so every component that already has one can ask a
     * prompt how it listens, without a second dependency threaded through
     * Flow, Admin and the tests.
     */
    public function prompts(): PromptSettings
    {
        if ($this->promptSettings === null) {
            $this->promptSettings = new PromptSettings([], []);
        }
        return $this->promptSettings;
    }

    public function setPrompts(PromptSettings $prompts): void
    {
        $this->promptSettings = $prompts;
    }

    public function defaultLanguageKey(): string
    {
        $langs = $this->languages();
        return (string)($langs[0]['key'] ?? 'en');
    }
}
