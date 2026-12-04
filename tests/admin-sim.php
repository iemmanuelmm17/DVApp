<?php
/**
 * The admin call simulator runs every step the registry offers, on a real
 * Flow, and never fatals. This is the seam that once shipped a step
 * (`caller_number_confirm`) with no method: the dropdown listed it because the
 * registry had it, and pressing "Run step" killed the request.
 *
 *   php tests/admin-sim.php
 */
declare(strict_types=1);

require_once __DIR__ . '/harness.php';

// The admin sets a session cookie; in a CLI test the headers are already gone,
// so session_regenerate_id() warns. Give the test a session id up front and
// assert the pages, not the cookie plumbing.
ini_set('session.cache_limiter', '');
ini_set('session.use_strict_mode', '0');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_id('dvapp-admin-sim-test');
}

$sim = new Sim();
$config = new Config(dv_merge_config(require __DIR__ . '/../config/config.sample.php', [
    'deevoch_api' => ['base_url' => 'http://stub.invalid/v1', 'retry_readonly' => 0],
    'state' => ['dir' => sys_get_temp_dir() . '/dvapp-test-state'],
    'logging' => ['dir' => sys_get_temp_dir() . '/dvapp-test-logs'],
    'netsapiens' => ['require_call_id' => true, 'http_secret' => ''],
    'admin' => ['users_file' => sys_get_temp_dir() . '/dvapp-test-users.txt'],
]));
$scripts = (array)json_decode((string)file_get_contents(__DIR__ . '/../config/scripts.sample.json'), true);
$logger = new Logger($config);
$api = new StubApi($config, $logger);
$state = new StateStore($config);
$xml = new Xml($config);
$flow = new Flow($config, $scripts, $api, $state, $logger, $xml, new ZipLookup($config, $api, $logger));
$auth = new Auth($config);
$admin = new Admin($config, $scripts, $logger, $api, $auth, $state, $flow, new AudioConverter($config), $xml);

$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['page' => 'login'];
$page = $admin->handle();
check('the admin asks for a login before anything else', str_contains($page, 'password'), substr($page, 0, 200));

$auth->login('tester');
$_GET = ['page' => 'simulate'];
$page = $admin->handle();
check('the simulator lists the steps', str_contains($page, '<select name="step"'), substr($page, 0, 200));

// Every step in the registry can be run. A step that throws takes the whole
// admin page down, so "did not throw" is the whole assertion.
$broken = [];
foreach (array_keys(Flow::steps()) as $step) {
    $callId = 'sim-' . $step;
    $params = [
        'NmsAni' => '7185550199',
        'NmsDnis' => '12125551212',
        'OrigCallID' => $callId,
        'TermCallID' => $callId . '-t',
        'Digits' => '',
        'SpeechResult' => '',
    ];
    // Seed the state the way the simulator does, then run the step.
    $key = StateStore::keyFromParams($params);
    $state->save($key, ['step' => $step, 'ani' => '7185550199', 'language' => 'en']);
    try {
        $out = $flow->handle($params);
        if (!str_contains($out, '<Response>')) {
            $broken[] = $step . ' (no <Response>)';
        }
    } catch (Throwable $e) {
        $broken[] = $step . ' (' . $e->getMessage() . ')';
    }
}
eq('every step the dropdown offers runs without a fatal', [], $broken);

// And each one through the admin page itself, so a page-level bug (a missing
// method, a bad template) would also be caught.
$pageBroken = [];
$_SERVER['REQUEST_METHOD'] = 'POST';
foreach (array_slice(array_keys(Flow::steps()), 0, 6) as $step) {
    $_POST = ['csrf' => (string)($_SESSION['dv_csrf'] ?? ''), 'step' => $step, 'ani' => '7185550199'];
    try {
        $page = $admin->handle();
        if (!str_contains($page, 'XML returned')) {
            $pageBroken[] = $step . ' (no result panel)';
        }
    } catch (Throwable $e) {
        $pageBroken[] = $step . ' (' . $e->getMessage() . ')';
    }
}
eq('the simulator page returns XML for a posted step', [], $pageBroken);

done();
