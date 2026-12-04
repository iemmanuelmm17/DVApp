<?php
/**
 * NetSapiens Web Responder XML builder (v44.4 verbs).
 * Supported: Response, Say (TTS), Play (WAV), Gather, Forward, Hangup, Wait.
 */

declare(strict_types=1);

final class Xml
{
    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    public function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** Absolute or relative action URL for a Gather callback. */
    public function actionUrl(string $step, array $extra = []): string
    {
        $file = (string)$this->config->get('app.responder_file', 'responder.php');
        $base = rtrim((string)$this->config->get('app.public_base_url', ''), '/');
        $params = array_merge(['step' => $step], $extra);
        $query = http_build_query($params);
        if ($base !== '') {
            return $base . '/' . ltrim($file, '/') . '?' . $query;
        }
        return $file . '?' . $query;
    }

    /** Absolute URL for a WAV file. */
    public function wavUrl(string $file): string
    {
        if (preg_match('#^https?://#i', $file) === 1) {
            return $file;
        }
        $base = rtrim((string)$this->config->get('audio.wav_base_url', ''), '/');
        if ($base === '') {
            $base = rtrim((string)$this->config->get('app.public_base_url', ''), '/');
        }
        if ($base === '') {
            return ltrim($file, '/');
        }
        return $base . '/' . ltrim($file, '/');
    }

    public function say(string $text, ?string $language = null, ?string $voice = null): string
    {
        $attrs = '';
        if ($language !== null && $language !== '') {
            $attrs .= ' language="' . $this->esc($language) . '"';
        }
        // Some NetSapiens builds expect the TTS voice under a different
        // attribute name (audio.voice_attribute). Anything invalid falls back
        // to 'voice' so a typo can never produce broken XML.
        $voiceAttr = trim((string)$this->config->get('audio.voice_attribute', 'voice'));
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/', $voiceAttr) !== 1) {
            $voiceAttr = 'voice';
        }
        if ($voice !== null && $voice !== '') {
            $attrs .= ' ' . $voiceAttr . '="' . $this->esc($voice) . '"';
        }
        return '<Say' . $attrs . '>' . $this->esc($text) . '</Say>';
    }

    public function play(string $url): string
    {
        return '<Play>' . $this->esc($url) . '</Play>';
    }

    /**
     * @param array{numDigits?:string,input?:string,timeout?:string,digitEndTimeout?:string,language?:string,model?:string,smartFormat?:string,numerals?:string,hints?:string} $attrs
     */
    public function gather(string $action, array $attrs, string $inner): string
    {
        $attrStr = ' action="' . $this->esc($action) . '"';
        // NetSapiens accepts 'digitEndTimeout'; older docs use 'digitEndTimeOut'.
        if (isset($attrs['digitEndTimeout']) && (string)$attrs['digitEndTimeout'] !== '') {
            $attrStr .= ' digitEndTimeout="' . $this->esc((string)$attrs['digitEndTimeout']) . '"';
        }
        foreach (['numDigits', 'input', 'timeout', 'language', 'model', 'smartFormat', 'numerals', 'hints', 'bargein', 'bargeIn'] as $name) {
            if (isset($attrs[$name]) && (string)$attrs[$name] !== '') {
                $attrStr .= ' ' . $name . '="' . $this->esc((string)$attrs[$name]) . '"';
            }
        }
        return '<Gather' . $attrStr . '>' . $inner . '</Gather>';
    }

    public function forward(string $number): string
    {
        return '<Forward>' . $this->esc($number) . '</Forward>';
    }

    public function hangup(): string
    {
        return '<Hangup/>';
    }

    public function wait(string $seconds = '1'): string
    {
        return '<Wait timeout="' . $this->esc($seconds) . '"></Wait>';
    }

    /** Wrap verbs in <Response> and add the XML declaration. */
    public function response(array $verbs): string
    {
        $inner = implode("\n", $verbs);
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<Response>' . "\n" . $inner . "\n" . '</Response>' . "\n";
    }
}
