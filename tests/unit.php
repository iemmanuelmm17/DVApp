<?php
declare(strict_types=1);

require_once __DIR__ . '/harness.php';

// ===========================================================================
// FlowFormatter
// ===========================================================================
eq('spokenCurrency maps USD', 'dollars', FlowFormatter::spokenCurrency('USD'));
eq('spokenCurrency maps ils case-insensitively', 'shekels', FlowFormatter::spokenCurrency(' ils '));
eq('spokenCurrency falls back for unknown', 'JPY', FlowFormatter::spokenCurrency('JPY'));

eq('speakDigits spaces digits', '4 2 4 2', FlowFormatter::speakDigits('4242'));
eq('speakDigits strips non-digits', '1 2 3', FlowFormatter::speakDigits('1-2-3'));

eq(
    'renderText formats currency and last4',
    'Charged 399 dollars to card ending in 4 2 4 2.',
    FlowFormatter::renderText('Charged {amount} {currency} to card ending in {last4}.', [
        'amount' => '399',
        'currency' => 'USD',
        'last4' => '4242',
    ])
);

eq('fmtMoney omits .00 for whole numbers', '399', FlowFormatter::fmtMoney(399.00));
eq('fmtMoney keeps cents when non-zero', '399.50', FlowFormatter::fmtMoney(399.5));
eq('fmtAddress joins non-empty parts', '1312 50th St, Brooklyn, NY, 11219', FlowFormatter::fmtAddress([
    'address_line_1' => '1312 50th St',
    'address_line_2' => '',
    'city' => 'Brooklyn',
    'state' => 'NY',
    'zip' => '11219',
]));

// ===========================================================================
// SpeechHelper
// ===========================================================================
eq('normaliseSpeech lowercases and strips punctuation', 'hello world 123', SpeechHelper::normaliseSpeech('  Hello, World! 123. '));
check('saidPhrase matches whole word', SpeechHelper::saidPhrase('i want to pay by card', 'card'));
check('saidPhrase does not match partial word', !SpeechHelper::saidPhrase('i bought a cardigan', 'card'));

// ===========================================================================
// Xml
// ===========================================================================
$cfg = new Config([
    'app' => ['public_base_url' => 'https://ivr.example.com', 'responder_file' => 'responder.php'],
    'audio' => ['voice_attribute' => 'voice'],
]);
$xml = new Xml($cfg);
eq('Xml::say escapes text and attributes', '<Say language="en-US" voice="male">A &amp; B</Say>', $xml->say('A & B', 'en-US', 'male'));
eq('Xml::actionUrl builds full URL', 'https://ivr.example.com/responder.php?step=language', $xml->actionUrl('language'));
check('Xml::response wraps verbs', str_contains($xml->response([$xml->hangup()]), "<Response>\n<Hangup/>\n</Response>"));

// ===========================================================================
// StateStore
// ===========================================================================
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dvapp-unit-' . bin2hex(random_bytes(4));
$store = new StateStore(new Config(['state' => ['dir' => $tmpDir, 'ttl_seconds' => 120]]));
$key = StateStore::keyFromParams(['OrigCallID' => 'orig-1', 'TermCallID' => 'term-1']);
$store->save($key, ['step' => 'menu', 'language' => 'en']);
$loaded = $store->load($key);
eq('StateStore saves and loads state', 'menu', (string)($loaded['step'] ?? ''));
$store->delete($key);
eq('StateStore deletes state', null, $store->load($key));
@rmdir($tmpDir);

// ===========================================================================
// Auth
// ===========================================================================
$usersFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dvapp-users-' . bin2hex(random_bytes(4)) . '.txt';
file_put_contents($usersFile, "# comment\nadmin:secret123\n");
$auth = new Auth(new Config(['admin' => ['users_file' => $usersFile]]));
check('Auth::check accepts valid credentials', $auth->check('admin', 'secret123'));
check('Auth::check rejects invalid password', !$auth->check('admin', 'wrong'));
check('Auth::check rejects unknown user', !$auth->check('nobody', 'secret123'));
@unlink($usersFile);

echo "\nAll unit tests passed.\n";
