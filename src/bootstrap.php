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
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/Flow.php';
require_once __DIR__ . '/Admin.php';

function dv_load(): array
{
    $configArray = require __DIR__ . '/../config/config.php';
    $scripts = require __DIR__ . '/../config/scripts.php';

    $config = new Config(is_array($configArray) ? $configArray : []);
    date_default_timezone_set($config->get('app.timezone', 'America/New_York'));

    $logger = new Logger($config);

    // Never display errors to callers or browsers in production.
    ini_set('display_errors', '0');

    return ['config' => $config, 'scripts' => is_array($scripts) ? $scripts : [], 'logger' => $logger];
}
