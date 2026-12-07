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

// ===========================================================================
// The prompt settings page, driven the way an operator drives it
// ===========================================================================
// It renders, and it renders a row for every prompt in the flow.
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
$_GET = ['page' => 'prompts'];
$page = $admin->handle();
check('the prompt settings page renders', str_contains($page, 'Prompt settings'), substr($page, 0, 300));
check('with the listens-for column', str_contains($page, 'Listens for'), '');
check('and a row for the name screen', str_contains($page, 'set[signup_name][mode]'), '');
check('and a row for the main menu', str_contains($page, 'set[main_menu][tries]'), '');
check('and it offers every WAV-capable prompt as an error line', str_contains($page, 'set[signup_name][error_key]'), '');
check('and it says what a blank row means', str_contains($page, 'built-in'), '');

// Saving writes the file, and the flow obeys it on the next call.
$ivr = __DIR__ . '/../config/ivr.json';
$hadIvr = is_file($ivr);
$backup = $hadIvr ? (string)file_get_contents($ivr) : '';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'csrf' => (string)($_SESSION['dv_csrf'] ?? ''),
    'action' => 'save_prompts',
    'set' => [
        'signup_name' => [
            'mode' => 'digits',
            'digit_timeout' => '4',
            'tries' => '2',
            'on_fail' => 'main_menu',
            'error_key' => 'didnt_catch',
        ],
        'main_menu' => ['tries' => '5'],
    ],
];
$page = $admin->handle();
check('saving says how many prompts were set', str_contains($page, '2 prompt(s) have their own settings'), substr($page, 0, 400));
check('the file is written', is_file($ivr), 'config/ivr.json missing');
$written = is_file($ivr) ? (array)json_decode((string)file_get_contents($ivr), true) : [];
eq('the name screen keeps its input mode', 'digits', (string)($written['signup_name']['mode'] ?? ''));
eq('and its digit timeout', '4', (string)($written['signup_name']['digit_timeout'] ?? ''));
eq('and its tries', '2', (string)($written['signup_name']['tries'] ?? ''));
eq('and its failure route', 'main_menu', (string)($written['signup_name']['on_fail'] ?? ''));

// The IVR reads it: a fresh Sim with those settings listens for keys only and
// uses the digit timeout.
$sim2 = new Sim();
$sent = file_get_contents($ivr);
$config->setPrompts(new PromptSettings((array)json_decode($sent, true), array_keys(Flow::steps())));
// The Sim builds its own Config, so hand it the same object the flow reads.
$prop = new ReflectionProperty('Flow', 'config');
$prop->setAccessible(true);
$prop->setValue($sim2->flow, $config);
$sim2->store->save($sim2->key, ['step' => 'signup_name', 'language' => 'en', 'ani' => '7185550199', 'signup' => []]);
$xmlOut = $sim2->flow->handle(['OrigCallID' => $sim2->callId, 'NmsAni' => '7185550199', 'Digits' => '']);
check('the name screen now listens for keys only', str_contains($xmlOut, 'input="dtmf"'), $xmlOut);
check('and its digit timeout is the one saved', str_contains($xmlOut, 'digitEndTimeout="4"'), $xmlOut);

// A bad value is refused, and the file is not touched.
$_POST['set']['signup_name']['tries'] = '99';
$page = $admin->handle();
check('a try count out of range is refused', str_contains($page, 'Tries must be a whole number'), substr($page, 0, 400));
check('and the saved file is unchanged', (string)@file_get_contents($ivr) === $sent, 'config/ivr.json rewritten on a refused save');

// A failure route that is not a screen is refused.
$_POST['set']['signup_name']['tries'] = '2';
$_POST['set']['signup_name']['on_fail'] = 'not_a_screen';
$page = $admin->handle();
check('a failure route that is not a screen is refused', str_contains($page, 'not a screen'), substr($page, 0, 400));

// Put the install back the way it was.
if ($hadIvr) {
    file_put_contents($ivr, $backup);
} else {
    @unlink($ivr);
}
$config->setPrompts(new PromptSettings([], array_keys(Flow::steps())));

done();
