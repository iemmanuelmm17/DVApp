<?php
/**
 * DVApp admin web interface (login, dashboard, API tester, logs, scripts,
 * call simulator). Point your web server DocumentRoot at public/.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

$app = dv_load();

$auth = new Auth($app['config']);
$api = new DeeVochApi($app['config'], $app['logger']);
$state = new StateStore($app['config']);
$xml = new Xml($app['config']);
$audio = new AudioConverter($app['config']);
$zipLookup = new ZipLookup($app['config'], $api, $app['logger']);
$flow = new Flow($app['config'], $app['scripts'], $api, $state, $app['logger'], $xml, $zipLookup);
$admin = new Admin($app['config'], $app['scripts'], $app['logger'], $api, $auth, $state, $flow, $audio, $xml);

echo $admin->handle();
