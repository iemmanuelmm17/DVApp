<?php
/**
 * Config wrapper with dot-notation access + language helpers.
 */

declare(strict_types=1);

final class Config
{
    /** @var array<string, mixed> */
    private array $data;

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

    public function defaultLanguageKey(): string
    {
        $langs = $this->languages();
        return (string)($langs[0]['key'] ?? 'en');
    }
}
