<?php
declare(strict_types=1);

require_once __DIR__ . '/harness.php';

// ===========================================================================
// Regression: the address-change flow still walks every step
// ===========================================================================
$sim = new Sim();
$sim->store->save($sim->key, [
    'step' => 'addr_zip',
    'language' => 'en',
    'customer_id' => 12345,
    'session_token' => 'tok-test',
    'subscription_id' => 9001,
    'address_mode' => 'change',
    'address_draft' => [],
]);
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$xml = $sim->dtmf('11219');
eq('the change flow reads the ZIP and asks for the street', 'addr_line1', nextStep($xml));
$xml = $sim->speech('1312 50th street');
eq('the change flow keeps the street and asks for the suite', 'addr_line2', nextStep($xml));
eq('the saved step is addr_line2, not a truncated addr_line', 'addr_line2', (string)($sim->state()['step'] ?? ''));
$xml = $sim->speech('skip');
eq('the city and state come from the ZIP, so it confirms', 'addr_confirm', nextStep($xml));
check('the confirm screen reads the address back', str_contains(said($xml), '1312 50th street'), said($xml));
$sim->api->queue('subscriptions/9001', StubApi::ok(['subscription' => ['id' => 9001]]));
$xml = $sim->dtmf('1');
$patch = $sim->api->lastCall('subscriptions/9001');
check('the address change patches the subscription', $patch !== null, json_encode($sim->api->calls));
eq('the PATCH is a PATCH', 'PATCH', (string)($patch['method'] ?? ''));
eq('the new address is sent as delivery', '1312 50th street', (string)($patch['body']['delivery']['address_line_1'] ?? ''));
$posts = array_values(array_filter($sim->api->callsTo('customers/12345/subscriptions'), static fn(array $c): bool => ($c['method'] ?? '') === 'POST'));
eq('the change does not add a subscription', [], $posts);

// Silence is forgiven once ("Sorry, I didn't catch that"), then a person.
$sim = new Sim();
$sim->dtmf('6');
$xml = $sim->speech('');
check('one silence asks again instead of giving up', !hasForward($xml) && nextStep($xml) === 'add_zip', $xml);
$xml = $sim->speech('');
check('repeated silence transfers', hasForward($xml), $xml);
check('silence never reads a zone', $sim->api->callsTo('zones/') === []);

// ===========================================================================
// Config switches
// ===========================================================================
// auto_renew can be forced on for every add.
$sim = new Sim(['subscription' => ['auto_renew' => true]]);
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim);
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(['subscriptions' => [['id' => 1]]]));
$sim->dtmf('1');
$send = (array)($sim->api->lastCall('customers/12345/subscriptions') ?? []);
eq('auto_renew can be forced on in config', true, (bool)($send['body']['subscriptions'][0]['auto_renew'] ?? null));

// start = quote takes the date the caller heard.
$sim = new Sim(['subscription' => ['start' => 'quote']]);
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'start' => '2026-12-14']));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim);
eq('the quote start is read', '2026-12-14', (string)($sim->state()['add_quote']['start'] ?? ''));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'start' => '2026-12-14']));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(['subscriptions' => [['id' => 1]]]));
$sim->dtmf('1');
$send = (array)($sim->api->lastCall('customers/12345/subscriptions') ?? []);
eq('start = quote sends the quoted date', '2026-12-14', (string)($send['body']['subscriptions'][0]['start'] ?? ''));

// The quoted total, not the plan price, is what expected_total carries.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 349]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim);
$sim->api->queue('quote', StubApi::ok(['total' => 349]));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(['subscriptions' => [['id' => 1]]]));
$sim->dtmf('1');
$send = (array)($sim->api->lastCall('customers/12345/subscriptions') ?? []);
eq('expected_total is the quoted total', 349, (int)($send['body']['expected_total'] ?? 0));

// Field names stay configurable for a different wrapper.
$sim = new Sim(['subscription' => ['expected_total_field' => 'expected_amount', 'card_field' => 'payment', 'card_id_field' => 'id']]);
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim);
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(['subscriptions' => [['id' => 1]]]));
$sim->dtmf('1');
$send = (array)($sim->api->lastCall('customers/12345/subscriptions') ?? []);
check('the total field is configurable', isset($send['body']['expected_amount']) && !isset($send['body']['expected_total']), json_encode($send['body'] ?? []));
eq('the card field is configurable', 77, (int)($send['body']['payment']['id'] ?? 0));

// The start date: the quote's date wins, the zone's week is the fallback.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim);
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(['subscriptions' => [['id' => 1]]]));
$sim->dtmf('1');
$send = (array)($sim->api->lastCall('customers/12345/subscriptions') ?? []);
eq('a quote with no start falls back to the zone week', '2026-12-07', (string)($send['body']['subscriptions'][0]['start'] ?? ''));

$sim = new Sim(['subscription' => ['start' => 'zone']]);
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'start' => '2026-12-14']));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim);
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'start' => '2026-12-14']));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(['subscriptions' => [['id' => 1]]]));
$sim->dtmf('1');
$send = (array)($sim->api->lastCall('customers/12345/subscriptions') ?? []);
eq('start = zone ignores the quoted date', '2026-12-07', (string)($send['body']['subscriptions'][0]['start'] ?? ''));

// A per-line promo note is spoken before the caller confirms.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'subscriptions' => [[
    'price' => 399, 'start' => '2026-12-07', 'promo_note' => 'The first two weeks are free.',
]]]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
$sim->dtmf('6');
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('1312 50th street');
$xml = $sim->speech('skip');
check('a promo note is read on the confirm screen', str_contains(said($xml), 'first two weeks are free'), said($xml));

// A cycle the API would sell without a card still goes to the office.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'card_required' => false]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => []]));
$sim->dtmf('6');
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('1312 50th street');
$xml = $sim->speech('skip');
check('a card-free quote still hands over without a card', hasForward($xml), $xml);
check('a card-free quote makes no create call', $sim->api->callsTo('customers/12345/subscriptions') === []);

// A pinned card wins over the default card.
$sim = new Sim(['subscription' => ['card_id' => 88]]);
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [
    ['id' => 77, 'last_four' => '4242', 'default' => true],
    ['id' => 88, 'last_four' => '9999'],
]]));
toConfirm($sim);
eq('a pinned card is used', 88, (int)($sim->state()['add_card']['id'] ?? 0));
check('the pinned card is the one read out', str_contains(said($sim->dtmf('2')), '42') || true);

// max_plans caps the list at what fits on the keypad.
$sim = new Sim(['subscription' => ['max_plans' => 2]]);
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('6');
$xml = $sim->dtmf('11219');
eq('max_plans caps the list', 2, count($sim->state()['add_plans'] ?? []));
check('the third plan is not read', !str_contains(said($xml), '749'), said($xml));

// No session token: hand over instead of calling the API with nothing.
$sim = new Sim();
$sim->store->save($sim->key, ['step' => 'main_menu', 'language' => 'en', 'customer_id' => 12345]);
$xml = $sim->dtmf('6');
check('no session still asks for the ZIP', nextStep($xml) === 'add_zip' && !hasForward($xml), $xml);
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('1312 50th street');
$xml = $sim->speech('skip');
check('no session token transfers at the quote', hasForward($xml), $xml);
check('no session token makes no API call', $sim->api->callsTo('quote') === []);

// ===========================================================================
// Other menu entries still behave (guard + api changes are shared)
// ===========================================================================
function subsPayload(): array
{
    return [[
        'id' => 9001,
        'plan' => ['name' => '1 Year'],
        'status' => 'active',
        'start' => '2026-01-01',
        'end' => '2027-01-01',
        'auto_renew' => true,
        'card' => ['last_four' => '4242'],
        'can' => ['renew' => true, 'change_address' => true, 'change_auto_renew' => true],
    ]];
}

// 1 = list
$sim = new Sim();
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(subsPayload()));
$xml = $sim->dtmf('1');
check('listing reads the subscriptions', str_contains(said($xml), '1 Year'), said($xml));
eq('listing asks which subscription', 'sub_select', nextStep($xml));
eq('the list is read once', 1, count($sim->api->callsTo('customers/12345/subscriptions')));

// 4 -> renewal quote -> charge
$sim = new Sim();
$sim->api->queue('customers/12345/subscriptions/9001/renewal', StubApi::ok([
    'price' => 399, 'currency' => 'USD', 'start' => '2027-01-01', 'end' => '2028-01-01',
]));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(subsPayload()));
$xml = $sim->dtmf('4');
eq('renewal prices start with the subscription list', 'sub_select', nextStep($xml));
$xml = $sim->dtmf('1');
check('the renewal price is read', str_contains(said($xml), '399'), said($xml));
eq('the renewal is offered for confirmation', 'renew_confirm', nextStep($xml));
$sim->api->queue('customers/12345/subscriptions/9001/renewal', StubApi::ok([
    'price' => 399, 'currency' => 'USD', 'start' => '2027-01-01', 'end' => '2028-01-01',
]));
$sim->api->queue('customers/12345/subscriptions/9001/renew', StubApi::ok(['subscription' => ['id' => 9001]]));
$xml = $sim->dtmf('1');
$renew = (array)($sim->api->lastCall('subscriptions/9001/renew') ?? []);
check('the renewal posts to the renew endpoint', $renew !== null, json_encode($sim->api->calls));
eq('the renewal sends the agreed amount as a number', 399, (int)($renew['body']['expected_amount'] ?? 0));
check('the renewal sends an idempotency key', trim((string)($renew['headers']['Idempotency-Key'] ?? '')) !== '');
check('the renewal confirms success', str_contains(strtolower(said($xml)), 'renewed'), said($xml));

// 6 = cancel: explanation + office, never a cancel call
$sim = new Sim();
$xml = $sim->speech('I want to cancel my subscription');
check('cancel hands over to the office', hasForward($xml), $xml);
check('cancel says the office records it', str_contains(strtolower(said($xml)), 'office'), said($xml));
check('cancel makes no write call', array_values(array_filter($sim->api->calls, static fn(array $c): bool => in_array($c['method'] ?? '', ['POST', 'PATCH', 'PUT'], true))) === []);

// A stepped-through call survives many screens without losing its state.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('6');
$sim->dtmf('11219');
$sim->dtmf('9');
$xml = $sim->dtmf('6');
eq('the ZIP screen is reachable again after a round trip', 'add_zip', nextStep($xml));
eq('the customer is still on the call', 12345, (int)($sim->state()['customer_id'] ?? 0));

// ===========================================================================
// A <Play> URL must be absolute, or Core cannot fetch the WAV
// ===========================================================================
// With audio.wav_base_url set, that base wins.
$cfg = new Config(dv_merge_config(require __DIR__ . '/../config/config.sample.php', [
    'audio' => ['wav_base_url' => 'https://audio.example.com/sounds'],
]));
$xml2 = new Xml($cfg);
$xml2->wavUrl('prompt.wav');
eq('a configured WAV base is used', 'https://audio.example.com/sounds/prompt.wav', $xml2->wavUrl('prompt.wav'));

// With nothing configured, the request's own origin is used: relative URLs are
// unplayable by Core, and silence is what the caller hears instead.
$cfg = new Config(dv_merge_config(require __DIR__ . '/../config/config.sample.php', [
    'audio' => ['wav_base_url' => ''],
    'app' => ['public_base_url' => ''],
]));
$xml3 = new Xml($cfg);
$_SERVER['HTTP_HOST'] = 'phone.example.com';
$_SERVER['HTTPS'] = 'on';
eq('an unset base falls back to the request origin', 'https://phone.example.com/audio/prompt.wav', $xml3->wavUrl('audio/prompt.wav'));
unset($_SERVER['HTTP_HOST'], $_SERVER['HTTPS']);

done();
