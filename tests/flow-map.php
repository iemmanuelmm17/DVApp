<?php
/**
 * The map check: the seams between the flow, its registry, its scripts and its
 * config, asserted mechanically.
 *
 *   php tests/flow-map.php
 *
 * Every assertion here stands for a bug that shipped at least once:
 *
 *   1. a step dispatched in Flow::handle() that has no method  → fatal on that
 *      step (caller_number_confirm);
 *   2. a call to a method a class does not define                → fatal on every
 *      dictated field (Config::speechLanguage);
 *   3. a prompt key used by the flow but missing from scripts    → the key is
 *      read out loud to the caller;
 *   4. one spoken phrase mapped to two keys of the same menu     → the answer is
 *      never understood ("renewal" on the main menu);
 *   5. a config key the code reads but the sample does not show  → an operator
 *      cannot find the setting that is breaking their line;
 *   6. a step in the registry that cannot run                    → the admin
 *      simulator offers a screen that fatals.
 *
 * No fixtures, no network, no state: this reads the source.
 */
declare(strict_types=1);

require_once __DIR__ . '/harness.php';

$root = dirname(__DIR__);
$flow = (string)file_get_contents($root . '/src/Flow.php');
$scripts = json_decode((string)file_get_contents($root . '/config/scripts.sample.json'), true);
$sampleConfig = (require $root . '/config/config.sample.php');
$scripts = is_array($scripts) ? $scripts : [];

// ---------------------------------------------------------------------------
// 1. Registry vs. dispatcher vs. methods
// ---------------------------------------------------------------------------

/** `$xml = match ($step) { ... }` in handle(). */
preg_match('/\$xml = match \(\$step\) \{(.*?)\n        \};/s', $flow, $m);
$dispatched = [];
foreach (preg_split('/\n/', (string)($m[1] ?? '')) as $line) {
    if (preg_match("/^\s*'([a-z0-9_]+)' => \\\$this->(\w+)\(/", $line, $hit)) {
        $dispatched[$hit[1]] = $hit[2];
    }
}

$registered = Flow::steps();
$registeredKeys = array_map('strval', array_keys($registered));

// Every dispatched step is registered (the admin simulator and the docs read
// the registry, so an unregistered step is invisible there).
$unregistered = array_values(array_diff(array_keys($dispatched), $registeredKeys));
eq('every dispatched step is in Flow::steps()', [], $unregistered);

// Every registered step is dispatched (a registry entry that cannot run).
$undispatched = array_values(array_diff(
    $registeredKeys,
    array_keys($dispatched),
    // Terminal actions reached by name, not by the match, and a legacy label
    // the admin simulator used to offer (card_menu was one page of the old
    // main menu; the flow routes every card screen through card_choose).
    ['transfer', 'goodbye', 'lookup', 'card_menu']
));
eq('every registered step is dispatched', [], $undispatched);

// Every dispatched step calls a method that exists.
$missingMethods = [];
foreach ($dispatched as $step => $method) {
    if (!method_exists(Flow::class, $method)) {
        $missingMethods[] = $step . ' -> ' . $method . '()';
    }
}
eq('every dispatched step calls a defined method', [], $missingMethods);

// ---------------------------------------------------------------------------
// 2. Every `$this->x->method()` call resolves against that class
// ---------------------------------------------------------------------------
$props = [
    'config' => Config::class,
    'api' => DeeVochApi::class,
    'state' => StateStore::class,
    'logger' => Logger::class,
    'xml' => Xml::class,
    'alerts' => Alerts::class,
    'zipLookup' => ZipLookup::class,
];
$dangling = [];
foreach (glob($root . '/src/*.php') ?: [] as $file) {
    $code = (string)file_get_contents($file);
    foreach ($props as $prop => $class) {
        preg_match_all('/\$this->' . $prop . '->(\w+)\(/', $code, $hits);
        foreach (array_unique($hits[1]) as $called) {
            if (!method_exists($class, $called)) {
                $dangling[] = basename($file) . ': $this->' . $prop . '->' . $called . '()';
            }
        }
    }
}
eq('no call to an undefined method', [], array_values(array_unique($dangling)));

// ---------------------------------------------------------------------------
// 3. Prompt keys used by the flow exist in the scripts
// ---------------------------------------------------------------------------

/**
 * The top-level arguments of every `name(` call in $code, with multi-line and
 * nested calls handled. Returns a list of ['name' => ..., 'args' => [...]].
 * @return list<array{name:string,args:list<string>}>
 */
function flow_calls(string $code, array $names): array
{
    $calls = [];
    $pattern = '/(?<![\w$])(' . implode('|', array_map('preg_quote', $names)) . ')\(/';
    preg_match_all($pattern, $code, $hits, PREG_OFFSET_CAPTURE);
    foreach ($hits[1] as $hit) {
        [$name, $start] = $hit;
        $i = $start + strlen($name) + 1;
        $depth = 0;
        $args = [];
        $current = '';
        $inString = false;
        $len = strlen($code);
        for (; $i < $len; $i++) {
            $ch = $code[$i];
            if ($inString) {
                $current .= $ch;
                if ($ch === "'" && ($code[$i - 1] ?? '') !== '\\') {
                    $inString = false;
                }
                continue;
            }
            if ($ch === "'") {
                $inString = true;
                $current .= $ch;
                continue;
            }
            if ($ch === '(') {
                $depth++;
                $current .= $ch;
                continue;
            }
            if ($ch === ')') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
                $current .= $ch;
                continue;
            }
            if ($ch === ',' && $depth === 0) {
                $args[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $args[] = trim($current);
        $calls[] = ['name' => $name, 'args' => $args];
    }
    return $calls;
}

$used = [];
$check = static function (string $argument) use (&$used): void {
    $argument = trim($argument);
    // A ternary or a literal comparison: both branches are real prompts.
    preg_match_all("/'([a-z0-9_]+)'/", $argument, $quoted);
    if ($quoted[1] === []) {
        return; // built at run time (a variable or a method call)
    }
    // One quoted literal (or a ternary / a comparison of literals): those are
    // the prompts. Anything with array access or a method call in it is built
    // at run time and cannot be checked here.
    if (count($quoted[1]) === 0 || str_contains($argument, "' .") || str_contains($argument, "['")) {
        return;
    }
    foreach (array_unique($quoted[1]) as $key) {
        if (strlen($key) > 1) {
            $used[] = $key;
        }
    }
};

foreach (flow_calls($flow, ['say', 'gatherDtmf', 'gatherSpeech', 'gatherCode', 'gatherPhone', 'gatherCardDigits', 'scriptEntry']) as $call) {
    $args = $call['args'];
    if ($call['name'] === 'say' || $call['name'] === 'scriptEntry') {
        $check($args[0] ?? '');
        continue;
    }
    // gather*(step, [numDigits,] promptKey, ...)
    $after = array_slice($args, 1);
    foreach ($after as $argument) {
        if (preg_match("/^'[0-9]+'$/", trim($argument))) {
            continue; // numDigits
        }
        $check($argument);
        break;
    }
}
// Keys built from a number (main_menu_1 .. main_menu_9); the prefix
// 'main_menu_' is never a key on its own.
foreach (['1', '2', '3', '4', '5', '6', '7', '8'] as $n) {
    $used[] = 'main_menu_' . $n;
}
$missingScripts = [];
$used = array_values(array_filter(array_unique($used), static fn(string $k): bool => $k !== 'main_menu_'));
foreach ($used as $key) {
    if (!isset($scripts[$key])) {
        $missingScripts[] = $key;
    }
}
eq('every prompt the flow asks for exists in scripts.sample.json', [], $missingScripts);

// Every prompt is a real entry with text (a `wav` entry carries a file).
$brokenEntries = [];
foreach ($scripts as $key => $entry) {
    if (!is_array($entry)) {
        $brokenEntries[] = $key . ' (not an object)';
        continue;
    }
    foreach ($entry as $lang => $row) {
        if (!is_array($row)) {
            $brokenEntries[] = $key . '.' . $lang . ' (not an object)';
            continue;
        }
        $type = (string)($row['type'] ?? 'tts');
        if ($type === 'wav' && trim((string)($row['file'] ?? '')) === '') {
            $brokenEntries[] = $key . '.' . $lang . ' (wav without file)';
        }
        if ($type !== 'wav' && trim((string)($row['text'] ?? '')) === '') {
            $brokenEntries[] = $key . '.' . $lang . ' (no text)';
        }
    }
}
eq('every script entry has something to say', [], $brokenEntries);

// ---------------------------------------------------------------------------
// 4. No spoken phrase means two different keys of the same menu
// ---------------------------------------------------------------------------
$choices = is_array($sampleConfig['choices'] ?? null) ? $sampleConfig['choices'] : [];
$collisions = [];
foreach ($choices as $step => $map) {
    if (!is_array($map)) {
        continue;
    }
    $seen = [];
    foreach ($map as $digit => $words) {
        foreach ((array)$words as $word) {
            $norm = SpeechHelper::normaliseSpeech((string)$word);
            if ($norm === '') {
                continue;
            }
            if (isset($seen[$norm]) && $seen[$norm] !== (string)$digit) {
                $collisions[] = $step . ": '" . $word . "' is both " . $seen[$norm] . ' and ' . $digit;
            }
            $seen[$norm] = (string)$digit;
        }
    }
}
eq('no phrase maps to two keys of one menu', [], $collisions);

// A menu's choice map may only name keys that menu (or the spill-over) uses.
$knownSpill = ['office', 'main', 'repeat', 'number_words', 'yes', 'no'];
foreach (array_keys($choices) as $step) {
    if (in_array($step, $knownSpill, true)) {
        continue;
    }
    if (!isset($dispatched[$step]) && $step !== 'language') {
        // Not every choice map is a step (card_choose uses R/8), so only warn
        // when the name looks like a step this app no longer has.
        if (str_starts_with($step, 'step_')) {
            $collisions[] = 'choices.' . $step . ' names no step';
        }
    }
}
eq('every choice map names a real step', [], $collisions);

// ---------------------------------------------------------------------------
// 5. Config keys read by the flow are documented in the sample
// ---------------------------------------------------------------------------
$documented = [];
$walk = static function (array $node, string $prefix, array &$out) use (&$walk): void {
    foreach ($node as $key => $value) {
        $path = $prefix === '' ? (string)$key : $prefix . '.' . (string)$key;
        $out[$path] = true;
        if (is_array($value) && $value !== [] && array_keys($value) !== range(0, count($value) - 1)) {
            $walk($value, $path, $out);
        }
    }
};
$walk($sampleConfig, '', $documented);

// A dynamic prefix (`choices.<step>`, `features.*`) is checked at block level.
$undocumented = [];
foreach (glob($root . '/src/*.php') ?: [] as $file) {
    $code = (string)file_get_contents($file);
    preg_match_all("/\\\$this->config->get\('([a-zA-Z0-9_.]+)'/", $code, $hits);
    foreach (array_unique($hits[1]) as $key) {
        if (str_ends_with($key, '.')) {
            continue; // built from a variable
        }
        if (isset($documented[$key])) {
            continue;
        }
        // Accept a documented parent block with the key nested under it.
        $found = false;
        foreach (array_keys($documented) as $path) {
            if (str_starts_with($path, $key . '.')) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            $undocumented[] = basename($file) . ': ' . $key;
        }
    }
}
eq('every config key the code reads is in config.sample.php', [], array_values(array_unique($undocumented)));

// ---------------------------------------------------------------------------
// 6. Steps that gather save the step they gather
// ---------------------------------------------------------------------------
// guardInput() re-saves the gather target when it differs, but a mismatch means
// a step forgot its save() and the caller is stuck on the previous screen.
$saved = [];
preg_match_all("/save\(\\\$state,\s*'([a-z0-9_]+)'/", $flow, $hits);
$saved = $hits[1];
$gathered = [];
preg_match_all("/gather(?:Dtmf|Speech|Code)\(\s*'([a-z0-9_]+)'/", $flow, $gathered);
$gathered = $gathered[1];
// gatherPhone() takes the PROMPT key first (the step is the action), so its
// first argument is a prompt, not a step.
preg_match_all("/gatherPhone\(\s*'([a-z0-9_]+)'/", $flow, $phones);
$promptOnly = $phones[1] ?? [];
preg_match_all("/actionUrl\('([a-z0-9_]+)'/", $flow, $hits);
$gathered = array_merge($gathered, $hits[1]);
// other_phone_prompt is a PROMPT key that happens to be passed as the first
// argument of gatherPhone(); it is not a step.
$neverSaved = array_values(array_diff(array_unique($gathered), array_unique($saved), ['transfer', 'goodbye'], $promptOnly));
eq('every step that gathers is saved somewhere', [], $neverSaved);

done();
