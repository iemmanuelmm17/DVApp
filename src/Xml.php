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

    /**
     * Absolute URL for a WAV file.
     *
     * NetSapiens Core fetches a <Play> itself, so a relative URL is a file it
     * cannot find: the caller hears silence, not the prompt. When no base is
     * configured the URL is still made absolute from the request that is
     * running (the scheme and Host Core just called us on), which is always
     * reachable by Core by definition.
     */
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
            $base = $this->requestBase();
        }
        if ($base === '') {
            return ltrim($file, '/');
        }
        return $base . '/' . ltrim($file, '/');
    }

    /** The origin this request arrived on, '' when there is no web request. */
    private function requestBase(): string
    {
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '' || preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host) !== 1) {
            return '';
        }
        $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
        $scheme = ($https !== '' && $https !== 'off') || (string)($_SERVER['SERVER_PORT'] ?? '') === '443'
            ? 'https'
            : 'http';
        return $scheme . '://' . $host;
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

    /**
     * The same response, rearranged into the one shape every screen may use:
     * a single <Gather> holding all of the screen's talk, with nothing before
     * it.
     *
     * A line played before the <Gather> is a turn of its own -- the caller
     * hears it, presses a key during it, and the key is gone. That is exactly
     * "it didn't recognize my press". Here, every <Say>/<Play> ahead of the
     * Gather is moved inside it, in the order it was said, and a response
     * that ends in a hand-over or a hang-up keeps its lines in front (there is
     * no Gather to answer, so nothing can be lost).
     *
     * @param list<string> $verbs
     * @return list<string>
     */
    public function insideGather(array $verbs): array
    {
        $kinds = [];
        $gatherAt = -1;
        foreach ($verbs as $i => $verb) {
            $verb = trim((string)$verb);
            if (str_starts_with($verb, '<Gather')) {
                $kinds[$i] = 'gather';
                if ($gatherAt < 0) {
                    $gatherAt = $i;
                }
            } elseif (str_starts_with($verb, '<Say') || str_starts_with($verb, '<Play')) {
                $kinds[$i] = 'talk';
            } elseif (str_starts_with($verb, '<Wait')) {
                $kinds[$i] = 'wait';
            } else {
                $kinds[$i] = 'other';
            }
        }
        if ($gatherAt < 0) {
            return $verbs;
        }
        // Collect what stands in front of the Gather. Only talk and a beep may
        // be moved; anything else in front (a verb the caller must answer, a
        // redirect) means the order is deliberate and nothing is touched.
        $lead = [];
        foreach ($verbs as $i => $verb) {
            if ($i >= $gatherAt) {
                break;
            }
            if ($kinds[$i] === 'talk') {
                $lead[] = trim((string)$verb);
                continue;
            }
            if ($kinds[$i] === 'wait') {
                $lead[] = trim((string)$verb);   // the beep belongs with the question
                continue;
            }
            return $verbs;
        }
        if ($lead === []) {
            return $verbs;
        }
        $gather = trim((string)$verbs[$gatherAt]);
        $closing = strrpos($gather, '</Gather>');
        $opening = strpos($gather, '>');
        if ($closing === false || $opening === false) {
            return $verbs;
        }
        $merged = substr($gather, 0, $opening + 1)
            . implode('', $lead)
            . substr($gather, $opening + 1);

        $out = [];
        foreach ($verbs as $i => $verb) {
            if ($i === $gatherAt) {
                $out[] = $merged;
                continue;
            }
            if ($i < $gatherAt) {
                continue; // said inside the Gather now
            }
            $out[] = $verb;
        }
        return $out;
    }

    /** Wrap verbs in <Response> and add the XML declaration. */
    public function response(array $verbs): string
    {
        $inner = implode("\n", $verbs);
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<Response>' . "\n" . $inner . "\n" . '</Response>' . "\n";
    }
}
