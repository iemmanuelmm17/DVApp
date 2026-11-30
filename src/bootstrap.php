<?php
/**
 * DVApp bootstrap — loads config + scripts, sets timezone and error handling.
 * Returns ['config' => Config, 'scripts' => array, 'logger' => Logger].
 * No Composer required: plain PHP 8.5 includes.
 */

declare(strict_types=1);

require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Logger.php';
require_once __DIR__ . '/DeeVochApi.php';
require_once __DIR__ . '/StateStore.php';
require_once __DIR__ . '/Xml.php';
require_once __DIR__ . '/AudioConverter.php';
require_once __DIR__ . '/ZipLookup.php';
require_once __DIR__ . '/Auth.php';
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

function dv_load(): array
{
    $configDir = __DIR__ . '/../config';

    // config.sample.php is tracked in git; config.php is local and git-ignored.
    $sampleFile = $configDir . '/config.sample.php';
    $localFile = $configDir . '/config.php';
    $sample = is_file($sampleFile) ? (require $sampleFile) : [];
    $local = is_file($localFile) ? (require $localFile) : [];
    $configArray = dv_merge_config(is_array($sample) ? $sample : [], is_array($local) ? $local : []);

    // Prompt scripts: local file wins per prompt; prompts it does not have
    // (added by an update) come from the tracked sample.
    $sampleScripts = is_file($configDir . '/scripts.sample.php') ? (require $configDir . '/scripts.sample.php') : [];
    $localScripts = is_file($configDir . '/scripts.php') ? (require $configDir . '/scripts.php') : [];
    $scripts = [];
    foreach ([$sampleScripts, $localScripts] as $set) {
        if (!is_array($set)) {
            continue;
        }
        foreach ($set as $key => $byLang) {
            if (!is_array($byLang)) {
                continue;
            }
            foreach ($byLang as $lang => $entry) {
                if (is_array($entry)) {
                    $scripts[$key][$lang] = $entry;
                }
            }
        }
    }

    $config = new Config(is_array($configArray) ? $configArray : []);
    date_default_timezone_set($config->get('app.timezone', 'America/New_York'));

    $logger = new Logger($config);

    // Never display errors to callers or browsers in production.
    ini_set('display_errors', '0');

    return ['config' => $config, 'scripts' => is_array($scripts) ? $scripts : [], 'logger' => $logger];
}
