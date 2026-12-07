<?php
/**
 * Per-prompt behaviour, set from the admin GUI and read by the IVR.
 *
 * Every prompt key can carry a small set of settings that decide how the
 * caller is listened to after hearing it, how many times it may be repeated
 * before the call is handed over, and what is said when the answer is wrong:
 *
 *   mode          voice      microphone only
 *                 digits     keypad only
 *                 both       either (the default for menus)
 *   digit_timeout seconds of silence after the last key before the answer is
 *                 taken: the digitEndTimeout attribute
 *   tries         how many prompts (silence or a rejected answer) before the
 *                 failure rule below runs
 *   on_fail       office     transfer to the office
 *                 hangup     say goodbye and close the call
 *                 <step>     go back to that screen (menu_more, main_menu, ...)
 *   error_key     the scripts.json key said when the answer is not understood
 *
 * The settings live in config/ivr.json, a file this application writes and
 * reads as data only. It is installed next to config.php and is never
 * generated as PHP, so it cannot be executed even if the folder is reachable.
 *
 * Absent settings mean "behave as before": menu_mode, gather.digit_end_timeout_*
 * and flow.max_input_misses still supply the values for prompts nobody has
 * opened in the GUI. That is deliberate — an operator can tune one screen
 * without having to reproduce every default in a file first.
 */

declare(strict_types=1);

final class PromptSettings
{
    /** Values the GUI offers, and the IVR accepts, for <Gather input>. */
    public const MODES = [
        'voice' => 'speech',
        'digits' => 'dtmf',
        'both' => 'dtmf speech',
    ];

    /** Values the GUI offers for what happens when the tries run out. */
    public const ON_FAIL = ['office', 'hangup', 'menu', 'menu_more', 'back', 'goodbye'];

    /** @var array<string,array<string,string>> */
    private array $data;

    /** @var list<string> */
    private array $steps;

    /**
     * @param array<string,mixed> $data   decoded config/ivr.json
     * @param list<string>        $steps  every prompt/step key the flow knows
     */
    public function __construct(array $data, array $steps)
    {
        $this->steps = $steps;
        $this->data = [];
        foreach ($data as $key => $row) {
            if (!is_string($key) || !is_array($row)) {
                continue;
            }
            foreach ($row as $field => $value) {
                // Only known fields, only scalar values: a settings file is
                // data and is never trusted to be shaped like one.
                if (!in_array((string)$field, ['mode', 'digit_timeout', 'tries', 'on_fail', 'error_key'], true)) {
                    continue;
                }
                if (!is_scalar($value)) {
                    continue;
                }
                $clean = trim((string)$value);
                if ($clean === '') {
                    continue;
                }
                $this->data[$key][(string)$field] = $clean;
            }
        }
    }

    /** Is this a key the flow actually has? Settings for anything else are ignored. */
    private function known(string $key): bool
    {
        return in_array($key, $this->steps, true);
    }

    /** @return array<string,string> */
    public function for(string $key): array
    {
        if (!$this->known($key)) {
            return [];
        }
        return $this->data[$key] ?? [];
    }

    public function has(string $key): bool
    {
        return $this->for($key) !== [];
    }

    /**
     * <Gather input> for this prompt, or '' when the prompt has no setting and
     * the caller of this method should decide for itself.
     */
    public function input(string $key): string
    {
        $mode = $this->for($key)['mode'] ?? '';
        return self::MODES[$mode] ?? '';
    }

    /** digitEndTimeout, or '' when unset. */
    public function digitTimeout(string $key): string
    {
        $value = $this->for($key)['digit_timeout'] ?? '';
        if ($value === '' || !ctype_digit($value)) {
            return '';
        }
        // NetSapiens counts whole seconds, and a 0 is "no wait at all", which
        // would end the answer before the caller can press a second key.
        return (string)max(1, min(10, (int)$value));
    }

    /** How many attempts before the failure rule runs, or 0 when unset. */
    public function tries(string $key): int
    {
        $value = $this->for($key)['tries'] ?? '';
        if ($value === '' || !ctype_digit($value)) {
            return 0;
        }
        return max(1, min(9, (int)$value));
    }

    /** office | hangup | goodbye | a step key, or '' when unset. */
    public function onFail(string $key): string
    {
        $value = $this->for($key)['on_fail'] ?? '';
        if ($value === '') {
            return '';
        }
        if (in_array($value, ['office', 'hangup', 'goodbye'], true)) {
            return $value;
        }
        // Any other value must name a screen that exists, or a typo would send
        // the caller to a step no dispatcher knows.
        return $this->known($value) ? $value : '';
    }

    /** The scripts.json key said on a rejected answer, or '' when unset. */
    public function errorKey(string $key): string
    {
        return $this->for($key)['error_key'] ?? '';
    }

    /** @return array<string,array<string,string>> the whole file, for the GUI */
    public function all(): array
    {
        return $this->data;
    }

    /** Just the prompts that have at least one setting set. */
    public function configured(): int
    {
        return count($this->data);
    }

    /**
     * Validate one row exactly as the GUI submits it. Returns the clean row,
     * or a string explaining what is wrong with it.
     *
     * @param array<string,mixed> $row
     * @return array<string,string>|string
     */
    public static function cleanRow(array $row, bool $allowStepTarget = true)
    {
        $out = [];
        $mode = (string)($row['mode'] ?? '');
        if ($mode !== '') {
            if (!isset(self::MODES[$mode])) {
                return 'Unknown input mode "' . $mode . '".';
            }
            $out['mode'] = $mode;
        }
        $timeout = trim((string)($row['digit_timeout'] ?? ''));
        if ($timeout !== '') {
            if (!ctype_digit($timeout) || (int)$timeout < 1 || (int)$timeout > 10) {
                return 'Digit timeout must be a whole number of seconds from 1 to 10.';
            }
            $out['digit_timeout'] = (string)(int)$timeout;
        }
        $tries = trim((string)($row['tries'] ?? ''));
        if ($tries !== '') {
            if (!ctype_digit($tries) || (int)$tries < 1 || (int)$tries > 9) {
                return 'Tries must be a whole number from 1 to 9.';
            }
            $out['tries'] = (string)(int)$tries;
        }
        $onFail = trim((string)($row['on_fail'] ?? ''));
        if ($onFail !== '') {
            if ($onFail !== '' && !in_array($onFail, self::ON_FAIL, true) && !preg_match('/^[a-z][a-z0-9_]*$/', $onFail)) {
                return 'The failure route must be the office, a hang-up, or a screen name.';
            }
            if (!$allowStepTarget && !in_array($onFail, self::ON_FAIL, true)) {
                return 'That failure route is not a screen this install has.';
            }
            $out['on_fail'] = $onFail;
        }
        $errorKey = trim((string)($row['error_key'] ?? ''));
        if ($errorKey !== '') {
            if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/', $errorKey)) {
                return 'The error prompt must be a prompt name (letters, digits, underscore).';
            }
            $out['error_key'] = $errorKey;
        }
        return $out;
    }
}
