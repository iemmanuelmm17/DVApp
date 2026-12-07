<?php
/**
 * DVApp bootstrap — loads config + scripts, sets timezone and error handling.
 * Returns ['config' => Config, 'scripts' => array, 'logger' => Logger].
 * No Composer required: plain PHP 8.5 includes.
 */

declare(strict_types=1);

require_once __DIR__ . '/PromptSettings.php';
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Logger.php';
require_once __DIR__ . '/DeeVochApi.php';
require_once __DIR__ . '/StateStore.php';
require_once __DIR__ . '/Xml.php';
require_once __DIR__ . '/AudioConverter.php';
require_once __DIR__ . '/ZipLookup.php';
require_once __DIR__ . '/Alerts.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/FlowFormatter.php';
require_once __DIR__ . '/SpeechHelper.php';
require_once __DIR__ . '/Flow.php';
require_once __DIR__ . '/Admin.php';

/**
 * Recursively merge $override on top of $base. Local settings always win;
 * anything the local file omits keeps the sample value, so settings added by
 * an update apply without editing config.php.
 *
 * @param array<string,mixed> $base
 * @param array<string,mixed> $override
 * @return array<string,mixed>
 */
function dv_merge_config(array $base, array $override): array
{
    foreach ($override as $key => $value) {
        if (is_array($value) && isset($base[$key]) && is_array($base[$key])) {
            $base[$key] = dv_merge_config($base[$key], $value);
        } else {
            $base[$key] = $value;
        }
    }
    return $base;
}

/**
 * Read a prompt-script JSON file. Returns [] when missing or unreadable;
 * entries that are not arrays of language => entry are dropped.
 *
 * @return array<string,array<string,array<string,string>>>
 */
function dv_scripts_read(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return [];
    }
    $out = [];
    foreach ($data as $key => $byLang) {
        if (!is_string($key) || !is_array($byLang)) {
            continue;
        }
        foreach ($byLang as $lang => $entry) {
            if (!is_string($lang) || !is_array($entry)) {
                continue;
            }
            $type = (string)($entry['type'] ?? 'tts');
            if (!in_array($type, ['tts', 'wav'], true)) {
                continue;
            }
            $clean = ['type' => $type];
            if ($type === 'wav') {
                $clean['file'] = (string)($entry['file'] ?? '');
            } else {
                $clean['text'] = (string)($entry['text'] ?? '');
            }
            $out[$key][$lang] = $clean;
        }
    }
    return $out;
}

/**
 * Write prompt scripts as JSON: temp file, then rename, so a crash can never
 * leave a half-written script list behind. No PHP is ever generated here, so
 * the file cannot be executed even if the folder is web-reachable.
 *
 * @param array<string,mixed> $scripts
 */
function dv_scripts_write(string $file, array $scripts): bool
{
    $json = json_encode($scripts, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    $dir = dirname($file);
    if (!is_dir($dir) || !is_writable($dir)) {
        return false;
    }
    $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (@file_put_contents($tmp, $json . "\n") === false) {
        return false;
    }
    @chmod($tmp, 0640);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    @chmod($file, 0640);
    return true;
}

/**
 * @param array<string,array<string,array<string,string>>> $sample
 * @param array<string,array<string,array<string,string>>> $local
 * @return array<string,array<string,array<string,string>>>
 */
function dv_merge_scripts(array $sample, array $local): array
{
    $merged = [];
    foreach ([$sample, $local] as $set) {
        foreach ($set as $key => $byLang) {
            foreach ($byLang as $lang => $entry) {
                $merged[$key][$lang] = $entry;
            }
        }
    }
    return $merged;
}

/**
 * True when $ip matches one of the allowlist entries. Entries may be plain
 * IPv4/IPv6 addresses or CIDR ranges ("203.0.113.0/24", "2001:db8::/32").
 * An empty list allows everything (used while testing).
 *
 * @param list<string> $ranges
 */
function dv_ip_allowed(string $ip, array $ranges): bool
{
    $ip = trim($ip);
    if ($ip === '') {
        return false;
    }
    $ipBin = @inet_pton($ip);
    if ($ipBin === false) {
        return false;
    }
    foreach ($ranges as $range) {
        $range = trim((string)$range);
        if ($range === '') {
            continue;
        }
        if (!str_contains($range, '/')) {
            $candidate = @inet_pton($range);
            if ($candidate !== false && $candidate === $ipBin) {
                return true;
            }
            continue;
        }
        [$subnet, $bits] = explode('/', $range, 2);
        $subnetBin = @inet_pton(trim($subnet));
        if ($subnetBin === false || strlen($subnetBin) !== strlen($ipBin)) {
            continue;
        }
        $bits = (int)$bits;
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            continue;
        }
        $wholeBytes = intdiv($bits, 8);
        $remainder = $bits % 8;
        if (substr($ipBin, 0, $wholeBytes) !== substr($subnetBin, 0, $wholeBytes)) {
            continue;
        }
        if ($remainder === 0) {
            return true;
        }
        $mask = 0xff << (8 - $remainder) & 0xff;
        if ((ord($ipBin[$wholeBytes]) & $mask) === (ord($subnetBin[$wholeBytes]) & $mask)) {
            return true;
        }
    }
    return false;
}

function dv_load(): array
{
    $configDir = __DIR__ . '/../config';

    // config.sample.php is tracked in git; config.php is local and git-ignored.
    $sampleFile = $configDir . '/config.sample.php';
    $localFile = $configDir . '/config.php';
    $sample = is_file($sampleFile) ? (require $sampleFile) : [];
    $local = is_file($localFile) ? (require $localFile) : [];
    $configArray = dv_merge_config(is_array($sample) ? $sample : [], is_array($local) ? $local : []);

    $config = new Config(is_array($configArray) ? $configArray : []);
    date_default_timezone_set($config->get('app.timezone', 'America/New_York'));

    $logger = new Logger($config);

    // Never display errors to callers or browsers in production.
    ini_set('display_errors', '0');

    // Prompt scripts are plain JSON, not executable PHP: local file wins per
    // prompt, prompts it does not have (added by an update) come from the
    // tracked sample.
    $scriptsFile = $configDir . '/scripts.json';
    $sampleScripts = dv_scripts_read($configDir . '/scripts.sample.json');
    $localScripts = dv_scripts_read($scriptsFile);

    // One-time upgrade from the old config/scripts.php: copy its contents into
    // scripts.json (old file is kept as scripts.php.bak) and never execute it
    // again.
    $legacyFile = $configDir . '/scripts.php';
    if ($localScripts === [] && !is_file($scriptsFile) && is_file($legacyFile)) {
        $legacy = require $legacyFile;
        if (is_array($legacy)) {
            $imported = [];
            foreach ($legacy as $key => $byLang) {
                if (!is_array($byLang)) {
                    continue;
                }
                foreach ($byLang as $lang => $entry) {
                    if (is_array($entry)) {
                        $type = (string)($entry['type'] ?? 'tts');
                        $imported[(string)$key][(string)$lang] = $type === 'wav'
                            ? ['type' => 'wav', 'file' => (string)($entry['file'] ?? '')]
                            : ['type' => 'tts', 'text' => (string)($entry['text'] ?? '')];
                    }
                }
            }
            if ($imported !== [] && dv_scripts_write($scriptsFile, $imported)) {
                $localScripts = $imported;
                @copy($legacyFile, $legacyFile . '.bak');
                @unlink($legacyFile);
                $logger->info(
                    (string)$config->get('logging.admin_log', 'admin.log'),
                    'Prompt scripts migrated from scripts.php to scripts.json'
                );
            }
        }
    }

    $scripts = dv_merge_scripts($sampleScripts, $localScripts);

    // Per-prompt behaviour written by the admin GUI. Plain JSON, read as data
    // and never generated as PHP. Anything unreadable is treated as "no
    // settings", which is the pre-GUI behaviour for every prompt.
    $ivrFile = $configDir . '/ivr.json';
    $ivrRaw = is_file($ivrFile) ? @file_get_contents($ivrFile) : false;
    $ivrData = is_string($ivrRaw) && trim($ivrRaw) !== '' ? json_decode($ivrRaw, true) : [];
    $config->setPrompts(new PromptSettings(
        is_array($ivrData) ? $ivrData : [],
        array_keys(Flow::steps())
    ));

    return ['config' => $config, 'scripts' => $scripts, 'logger' => $logger];
}
