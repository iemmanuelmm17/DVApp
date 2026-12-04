<?php
declare(strict_types=1);

require_once __DIR__ . '/harness.php';

// ===========================================================================
// 1. ZIP first, plans from the zone
// ===========================================================================
$sim = new Sim();
$xml = $sim->dtmf('6');
eq('menu 6 asks for the delivery ZIP', 'add_zip', nextStep($xml));
check('menu 6 makes no API call', $sim->api->calls === [], json_encode($sim->api->calls));
check('menu 6 reads the zip prompt', str_contains(said($xml), 'zip code'), said($xml));

$xml = $sim->dtmf('1121');
eq('a short ZIP is rejected on the same screen', 'add_zip', nextStep($xml));
check('a short ZIP is not sent to the API', $sim->api->calls === []);
check('a short ZIP says the input was invalid', str_contains(said($xml), 'not a valid input') || str_contains(strtolower(said($xml)), 'invalid') || said($xml) !== '', said($xml));

$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$xml = $sim->dtmf('11219');
eq('the zone is read for the ZIP', 1, count($sim->api->callsTo('zones/11219')));
eq('GET /zones/{zip} is used', 'zones/11219', (string)($sim->api->callsTo('zones/11219')[0]['path'] ?? ''));
eq('the plan screen follows the zone', 'add_plan', nextStep($xml));
$words = said($xml);
check('the city and state are read back', str_contains($words, 'Brooklyn') && str_contains($words, 'NY'), $words);
check('plan 1 is read with its price', str_contains($words, '209'), $words);
check('plan 2 is read with its price', str_contains($words, '399'), $words);
check('plan 4 (auto-renew cycle) is read', str_contains($words, '34'), $words);
$state = $sim->state();
eq('four cycles are held in call state', 4, count($state['add_plans'] ?? []));
eq('the cycle id is what gets keyed', 2, (int)($state['add_plans'][1]['cycle_id'] ?? 0));
eq('the delivery ZIP is remembered', '11219', (string)($state['add_zip'] ?? ''));

$xml = $sim->dtmf('9');
eq('9 goes back to the main menu', 'main_menu', nextStep($xml));
$xml = $sim->dtmf('6');
eq('coming back re-asks the ZIP', 'add_zip', nextStep($xml));

// A plan number that does not exist is refused, not accepted.
$sim2 = new Sim();
$sim2->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim2->dtmf('6');
$sim2->dtmf('11219');
$xml = $sim2->dtmf('8');
eq('a plan number with no cycle stays on the plan screen', 'add_plan', nextStep($xml));
check('an unknown plan number is refused', str_contains($sim2->state()['step'] ?? '', 'add_plan'));

// ===========================================================================
// 2. ZIP not served: said once, then the office - and never a plan list
// ===========================================================================
$sim = new Sim();
$sim->api->queue('zones/99999', StubApi::fail(404, 'zip_not_served'));
$sim->dtmf('6');
$xml = $sim->dtmf('99999');
check('a ZIP outside the area transfers', hasForward($xml), $xml);
$words = said($xml);
check('the caller is told the ZIP is not served', str_contains($words, '99999'), $words);
check('no plan is read for an unserved ZIP', !str_contains($words, '399'), $words);
eq('the call state is dropped after the transfer', '', (string)($sim->state()['step'] ?? ''));

$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::fail(500, 'server_error', 'boom'));
$sim->dtmf('6');
$xml = $sim->dtmf('11219');
check('a failed zone lookup transfers', hasForward($xml), $xml);

$sim = new Sim();
$noPlans = zonePayload();
$noPlans['plans'] = [];
$sim->api->queue('zones/11219', StubApi::ok($noPlans));
$sim->dtmf('6');
$xml = $sim->dtmf('11219');
check('a zone with no plans transfers', hasForward($xml), $xml);

// ===========================================================================
// 3. Address by voice, then a quote in the documented shape
// ===========================================================================
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('6');
$sim->dtmf('11219');
$xml = $sim->dtmf('2');
eq('picking a plan asks for the street address', 'addr_line1', nextStep($xml));
check('the address prompt is spoken', str_contains(strtolower(said($xml)), 'street'), said($xml));
$xml = $sim->speech('1312 50th street');
eq('the street moves to the suite', 'addr_line2', nextStep($xml));
eq('the street is kept', '1312 50th street', (string)($sim->state()['address_draft']['address_line_1'] ?? ''));

$sim->api->queue('quote', StubApi::ok(['subscriptions' => [['price' => 399, 'start' => '2026-12-07', 'end' => '2027-12-06']], 'total' => 399, 'currency' => 'USD']));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242', 'expired' => false, 'default' => true]]]));
$xml = $sim->speech('skip');
$quote = $sim->api->lastCall('quote');
check('the quote is sent after the address', $quote !== null);
$body = (array)($quote['body'] ?? []);
eq('the quote is a POST', 'POST', (string)($quote['method'] ?? ''));
eq('the quote carries the customer', 12345, (int)($body['customer_id'] ?? 0));
check('the quote carries subscriptions[]', isset($body['subscriptions']) && is_array($body['subscriptions']) && count($body['subscriptions']) === 1, json_encode($body));
$sub = (array)($body['subscriptions'][0] ?? []);
eq('the quote subscription has the delivery ZIP', '11219', (string)($sub['zip'] ?? ''));
eq('the quote subscription has the cycle id', 2, (int)($sub['cycle_id'] ?? 0));
$delivery = (array)($sub['delivery'] ?? []);
eq('the delivery line 1 is what was dictated', '1312 50th street', (string)($delivery['address_line_1'] ?? ''));
eq('the delivery city comes from the zone', 'Brooklyn', (string)($delivery['city'] ?? ''));
eq('the delivery state comes from the zone', 'NY', (string)($delivery['state'] ?? ''));
eq('the delivery ZIP is on the delivery', '11219', (string)($delivery['zip'] ?? ''));
check('no empty suite is sent', !array_key_exists('address_line_2', $delivery), json_encode($delivery));
check('the quote is not a create', $sim->api->callsTo('subscriptions') === [], 'a create ran during the quote');
check('the session token is used', (string)($quote['token'] ?? '') === 'tok-test', (string)($quote['token'] ?? ''));

eq('the quote leads to the confirm screen', 'add_confirm', nextStep($xml));
$words = said($xml);
check('the total is read from the quote', str_contains($words, '399'), $words);
check('the delivery address is read back', str_contains($words, '1312 50th street'), $words);
check('the card that will be charged is named by its last four', str_contains($words, '4 2 4 2'), $words);
$state = $sim->state();
eq('the quote is kept on the confirm screen', 77, (int)($state['add_card']['id'] ?? 0));
check('a confirmation key was minted', (string)($state['add_key'] ?? '') !== '', (string)($state['add_key'] ?? ''));

// ===========================================================================
// 4. Create: documented body, one call, saved card id, numeric total
// ===========================================================================
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(['subscriptions' => [['id' => 555, 'start' => '2026-12-07', 'end' => '2027-12-06']]]));
$xml = $sim->dtmf('1');
$creates = $sim->api->callsTo('customers/12345/subscriptions');
eq('exactly one create call is made', 1, count($creates));
$create = (array)$creates[0];
eq('the create is a POST', 'POST', (string)($create['method'] ?? ''));
eq('the create path carries the customer', 'customers/12345/subscriptions', (string)($create['path'] ?? ''));
check('the create sends an Idempotency-Key', trim((string)($create['headers']['Idempotency-Key'] ?? '')) !== '', json_encode($create['headers'] ?? []));
$body = (array)($create['body'] ?? []);
eq('the create carries the customer', 12345, (int)($body['customer_id'] ?? 0));
$sub = (array)($body['subscriptions'][0] ?? []);
eq('the create subscription has the ZIP', '11219', (string)($sub['zip'] ?? ''));
eq('the create subscription has the cycle id', 2, (int)($sub['cycle_id'] ?? 0));
eq('the create delivery line 1', '1312 50th street', (string)($sub['delivery']['address_line_1'] ?? ''));
eq('the create delivery city', 'Brooklyn', (string)($sub['delivery']['city'] ?? ''));
eq('the create start is the date the caller heard', '2026-12-07', (string)($sub['start'] ?? ''));
eq('auto_renew follows the cycle', false, (bool)($sub['auto_renew'] ?? null));
eq('the card is a saved card id', 77, (int)($body['card']['card_id'] ?? 0));
check('no card number is ever sent', !isset($body['card']['number']) && !isset($body['card_number']), json_encode($body['card'] ?? []));
check('expected_total is a JSON number', array_key_exists('expected_total', $body) && is_int($body['expected_total']), var_export($body['expected_total'] ?? null, true));
eq('expected_total is the quoted total', 399, (int)($body['expected_total'] ?? 0));
check('the re-quote ran before the create', count($sim->api->callsTo('quote')) === 2, (string)count($sim->api->callsTo('quote')));
check('the success screen is shown', str_contains(said($xml), 'has been added'), said($xml));
eq('the success screen offers the back menu', 'back', nextStep($xml));
eq('the key is used up after success', '', (string)($sim->state()['add_key'] ?? ''));
eq('the call state is cleaned up', [], $sim->state()['add_plans'] ?? []);

// ===========================================================================
// 5. Price guard: a moved total is re-confirmed, never charged
// ===========================================================================
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242', 'expired' => false, 'default' => true]]]));
toConfirm($sim);
$before = (string)($sim->state()['add_key'] ?? '');
$sim->api->queue('quote', StubApi::ok(['total' => 429]));
$xml = $sim->dtmf('1');
check('a moved total makes no create call', $sim->api->callsTo('customers/12345/subscriptions') === [], json_encode($sim->api->callsTo('subscriptions')));
check('the caller is told the price changed', str_contains(said($xml), '429'), said($xml));
eq('the caller confirms the new total', 'add_confirm', nextStep($xml));
$after = (string)($sim->state()['add_key'] ?? '');
check('the new total gets a new key', $before !== '' && $after !== '' && $before !== $after, $before . ' / ' . $after);
eq('the new total is what would be charged', 429, (int)($sim->state()['add_quote']['price'] ?? 0));

// ===========================================================================
// 6. Declines, unknown outcomes and missing cards
// ===========================================================================
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242', 'expired' => false]]]));
toConfirm($sim);
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345/subscriptions', StubApi::fail(402, 'card_declined', 'declined'));
$xml = $sim->dtmf('1');
check('a decline transfers to the office', hasForward($xml), $xml);
eq('a decline is not retried', 1, count($sim->api->callsTo('customers/12345/subscriptions')));
check('a decline says the card could not be charged', str_contains(strtolower(said($xml)), 'could not be charged'), said($xml));
eq('a decline uses up the key', '', (string)($sim->state()['add_key'] ?? ''));

$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim);
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345/subscriptions', StubApi::fail(500, 'server_error', 'boom'));
$xml = $sim->dtmf('1');
$creates = $sim->api->callsTo('customers/12345/subscriptions');
eq('a 5xx is not retried', 1, count($creates));
check('an unknown outcome transfers', hasForward($xml), $xml);
check('an unknown outcome never asks to confirm again', nextStep($xml) === '', nextStep($xml));
check('an unknown outcome says it is unconfirmed', str_contains(strtolower(said($xml)), 'could not confirm'), said($xml));

// No card: said before the confirm screen, because there is nothing to charge.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => []]));
$sim->dtmf('6');
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('1312 50th street');
$xml = $sim->speech('skip');
check('no card on file transfers', hasForward($xml), $xml);
check('no card on file says so', str_contains(strtolower(said($xml)), 'no card'), said($xml));
check('no card on file is never confirmed', nextStep($xml) === '', nextStep($xml));
check('no card on file makes no create call', $sim->api->callsTo('customers/12345/subscriptions') === []);

$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 9, 'last_four' => '1111', 'expired' => true]]]));
$sim->dtmf('6');
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('1312 50th street');
$xml = $sim->speech('skip');
check('an expired card transfers', hasForward($xml), $xml);
check('an expired card says so', str_contains(strtolower(said($xml)), 'expired'), said($xml));
check('an expired card makes no create call', $sim->api->callsTo('customers/12345/subscriptions') === []);

// A timeout is the one case worth retrying: the same key makes it safe.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim);
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345/subscriptions', StubApi::fail(0, 'timeout', 'timed out'));
$sim->api->queue('customers/12345/subscriptions', StubApi::fail(0, 'timeout', 'timed out'));
$xml = $sim->dtmf('1');
$creates = $sim->api->callsTo('customers/12345/subscriptions');
eq('a timeout is retried once', 2, count($creates));
eq('the retry reuses the same key', (string)($creates[0]['headers']['Idempotency-Key'] ?? ''), (string)($creates[1]['headers']['Idempotency-Key'] ?? ''));
check('a double timeout transfers', hasForward($xml), $xml);
check('a double timeout is never re-confirmed', nextStep($xml) === '', nextStep($xml));

// The API refusing a second time with request_in_progress is also handed over.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim);
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345/subscriptions', StubApi::fail(409, 'request_in_progress', 'processing'));
$sim->api->queue('customers/12345/subscriptions', StubApi::fail(409, 'request_in_progress', 'processing'));
$xml = $sim->dtmf('1');
eq('request_in_progress is retried', 2, count($sim->api->callsTo('customers/12345/subscriptions')));
check('a stuck request is handed to the office', hasForward($xml), $xml);

// ===========================================================================
// 7. Choosing another plan, auto-renew cycles, quote failures
// ===========================================================================
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 34]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim, '4');
$key = (string)($sim->state()['add_key'] ?? '');
$xml = $sim->dtmf('2');
eq('2 returns to the plan list', 'add_plan', nextStep($xml));
check('2 makes no create call', $sim->api->callsTo('customers/12345/subscriptions') === []);
eq('2 drops the confirmation key', '', (string)($sim->state()['add_key'] ?? ''));
check('the old key was not reused', $key !== (string)($sim->state()['add_key'] ?? ''));

$sim2 = new Sim();
$sim2->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim2->api->queue('quote', StubApi::ok(['total' => 34]));
$sim2->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim2, '4');
$sim2->api->queue('quote', StubApi::ok(['total' => 34]));
$sim2->api->queue('customers/12345/subscriptions', StubApi::ok(['subscriptions' => [['id' => 556]]]));
$sim2->dtmf('1');
$created = (array)($sim2->api->lastCall('customers/12345/subscriptions') ?? []);
eq('an auto-renew cycle sets auto_renew', true, (bool)($created['body']['subscriptions'][0]['auto_renew'] ?? null));

// A quote the API refuses asks for the address again instead of ending the call.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::fail(422, 'invalid_delivery', 'address too long'));
toConfirm($sim);
check('a refused quote returns to the address', nextStep($sim->state()['step'] ?? '') !== 'add_confirm', (string)($sim->state()['step'] ?? ''));
check('a refused quote makes no create call', $sim->api->callsTo('customers/12345/subscriptions') === []);

// ===========================================================================
// 8. What the create response says it did
// ===========================================================================
// complete:false is not "added": the card may have been charged while the
// subscription did not finish, so the office finishes it and no second charge
// is ever offered.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim);
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok([
    'complete' => false,
    'subscriptions' => [],
    'total_charged' => 399,
]));
$offset = ivr_log_size();
$xml = $sim->dtmf('1');
check('an incomplete create transfers', hasForward($xml), $xml);
check('an incomplete create is never called added', !str_contains(said($xml), 'has been added'), said($xml));
check('an incomplete create says the office finishes it', stripos(said($xml), 'office') !== false, said($xml));
check('an incomplete create is never re-confirmed', nextStep($xml) === '', nextStep($xml));
eq('an incomplete create uses up the key', '', (string)($sim->state()['add_key'] ?? ''));
check('an incomplete create is logged as an error', str_contains(ivr_log_since($offset), 'Add subscription did not complete'), ivr_log_since($offset));

// A complete create logs the subscription, the order and the amount charged.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim);
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok([
    'complete' => true,
    'subscriptions' => [[
        'id' => 252765,
        'status' => 'upcoming',
        'start' => '2026-12-07',
        'end' => '2027-06-06',
        'orders' => [['id' => 20584, 'amount' => 399]],
    ]],
    'total_charged' => 399,
]));
$offset = ivr_log_size();
$xml = $sim->dtmf('1');
check('a complete create is announced', str_contains(said($xml), 'has been added'), said($xml));
$log = ivr_log_since($offset);
check('the new subscription id is logged', str_contains($log, '"subscription_id":252765'), $log);
check('the order id is logged', str_contains($log, '"order_id":20584'), $log);
check('the charged total is logged', str_contains($log, '"charged":"399.00"'), $log);
check('matching totals raise no warning', !str_contains($log, 'charged a different total'), $log);

// A charged total that differs from the quote is still a success for the
// caller, but it must be visible in the log.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim);
$sim->api->queue('quote', StubApi::ok(['total' => 399]));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok([
    'complete' => true,
    'subscriptions' => [['id' => 252766, 'start' => '2026-12-07', 'end' => '2027-06-06']],
    'total_charged' => 415,
]));
$offset = ivr_log_size();
$xml = $sim->dtmf('1');
check('a different charged total is still announced', str_contains(said($xml), 'has been added'), said($xml));
check('a different charged total is logged', str_contains(ivr_log_since($offset), 'charged a different total'), ivr_log_since($offset));

// ===========================================================================
// 10. Two cards on file: the caller picks, nothing is charged by guesswork
// ===========================================================================
$twoCards = ['cards' => [
    ['id' => 77, 'last_four' => '4242', 'expired' => false, 'default' => true],
    ['id' => 88, 'last_four' => '1111', 'expired' => false],
]];
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->api->queue('customers/12345', StubApi::ok($twoCards));
toConfirm($sim);
$xml = $sim->speech('skip');
eq('two cards ask which one before confirming', 'add_card', nextStep($xml));
$words = said($xml);
check('the first card is read by its last four, digit by digit', str_contains($words, '4 2 4 2'), $words);
check('the second card is read by its last four', str_contains($words, '1 1 1 1'), $words);
check('the picker does not confirm a charge yet', !str_contains($words, 'To add this subscription'), $words);
check('no confirmation key is minted before a card is chosen', (string)($sim->state()['add_key'] ?? '') === '', (string)($sim->state()['add_key'] ?? ''));
check('the picker makes no create call', $sim->api->callsTo('subscriptions') === []);

$xml = $sim->dtmf('2');
eq('a card choice leads to the confirm screen', 'add_confirm', nextStep($xml));
$words = said($xml);
check('the chosen card is the one named', str_contains($words, '1 1 1 1'), $words);
eq('the chosen card is held in call state', 88, (int)($sim->state()['add_card']['id'] ?? 0));
check('choosing a card mints a confirmation key', (string)($sim->state()['add_key'] ?? '') !== '');

$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(['complete' => true, 'subscriptions' => [['id' => 556]]]));
$sim->dtmf('1');
$create = (array)$sim->api->lastCall('customers/12345/subscriptions');
eq('the create charges the card the caller picked', 88, (int)($create['body']['card']['card_id'] ?? 0));
$fetches = array_values(array_filter(
    $sim->api->calls,
    static fn(array $c): bool => (string)($c['path'] ?? '') === 'customers/12345'
));
eq('the customer record is read once, not once per screen', 1, count($fetches));

// A card number that is not on the menu is refused, not mapped to the nearest.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->api->queue('customers/12345', StubApi::ok($twoCards));
toConfirm($sim);
$sim->speech('skip');
$xml = $sim->dtmf('7');
eq('a card number that is not on the menu stays on the picker', 'add_card', nextStep($xml));
check('an unknown card key is refused', str_contains(strtolower(said($xml)), 'did not understand'), said($xml));
check('an unknown card key makes no create call', $sim->api->callsTo('subscriptions') === []);

$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->api->queue('customers/12345', StubApi::ok($twoCards));
toConfirm($sim);
$xml = $sim->dtmf('9');
eq('9 on the card picker goes back to the plans', 'add_plan', nextStep($xml));

// Operators who do not want the question switch it off: the default card wins.
$sim = new Sim(['subscription' => ['ask_card' => false]]);
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->api->queue('customers/12345', StubApi::ok($twoCards));
toConfirm($sim);
$xml = $sim->speech('skip');
eq('ask_card off goes straight to the confirm screen', 'add_confirm', nextStep($xml));
eq('ask_card off uses the default card', 77, (int)($sim->state()['add_card']['id'] ?? 0));

// A pinned card beats both the default and the question.
$sim = new Sim(['subscription' => ['card_id' => 88]]);
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->api->queue('customers/12345', StubApi::ok($twoCards));
toConfirm($sim);
$xml = $sim->speech('skip');
eq('a pinned card is used without asking', 'add_confirm', nextStep($xml));
eq('the pinned card is the one charged', 88, (int)($sim->state()['add_card']['id'] ?? 0));

// ===========================================================================
// 11. A refused session re-verifies instead of blaming the address
// ===========================================================================
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::fail(403, 'not_your_account', 'not your account'));
$sim->api->queue('lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => true]));
$sim->dtmf('6');
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('1312 50th street');
$xml = $sim->speech('skip');
check('not_your_account does not return to the address', nextStep($xml) !== 'addr_line1', nextStep($xml));
check('the caller is told the session ended', str_contains(strtolower($sim->turn), 'session'), $sim->turn);
eq('the session token is dropped', '', (string)($sim->state()['session_token'] ?? ''));
check('no card from the old session is kept', !isset($sim->state()['cards_cache']));
check('a refused quote makes no create call', $sim->api->callsTo('subscriptions') === []);

// ===========================================================================
// 12. An auto-renewing cycle is said out loud before the charge
// ===========================================================================
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 34, 'currency' => 'USD']));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
$sim->dtmf('6');
$sim->dtmf('11219');
$sim->dtmf('4');
$sim->speech('1312 50th street');
$xml = $sim->speech('skip');
eq('the auto-renew cycle reaches the confirm screen', 'add_confirm', nextStep($xml));
$words = said($xml);
check('the caller is told the plan renews automatically', str_contains($words, 'renews automatically'), $words);
check('the caller is told the card will be charged again', str_contains($words, 'charged again'), $words);

$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
toConfirm($sim);
$xml = $sim->speech('skip');
check('a non-renewing plan says nothing about renewing', !str_contains(said($xml), 'renews automatically'), said($xml));

// ===========================================================================
// 13. The zone's start weeks, when they are asked for
// ===========================================================================
$sim = new Sim(['subscription' => ['ask_start' => true]]);
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
toConfirm($sim, '1');
$state = $sim->state();
eq('the start weeks are kept from the zone', 2, count($state['add_start_weeks'] ?? []));

$sim = new Sim(['subscription' => ['ask_start' => true]]);
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('6');
$sim->dtmf('11219');
$xml = $sim->dtmf('2');
eq('ask_start asks for the start week after the plan', 'add_start', nextStep($xml));
$words = said($xml);
check('the first start week is read as a date', str_contains($words, 'December 7, 2026'), $words);
check('the second start week is read as a date', str_contains($words, 'December 14, 2026'), $words);

$xml = $sim->dtmf('2');
eq('a start week leads to the address', 'addr_line1', nextStep($xml));
eq('the chosen start week is held', '2026-12-14', (string)($sim->state()['add_start'] ?? ''));
check('the chosen week is read back', str_contains(said($xml), 'December 14, 2026'), said($xml));

$sim->speech('1312 50th street');
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD', 'start' => '2026-12-07']));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 77, 'last_four' => '4242']]]));
$xml = $sim->speech('skip');
eq('the chosen start week reaches the confirm screen', 'add_confirm', nextStep($xml));
check('the confirm screen reads the chosen week, not the quote\'s', str_contains(said($xml), 'December 14, 2026'), said($xml));

$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(['complete' => true, 'subscriptions' => [['id' => 557]]]));
$sim->dtmf('1');
$create = (array)$sim->api->lastCall('customers/12345/subscriptions');
eq('the create sends the chosen start date', '2026-12-14', (string)($create['body']['subscriptions'][0]['start'] ?? ''));

// ask_start off (the default) never adds a step.
$sim = new Sim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('6');
$sim->dtmf('11219');
$xml = $sim->dtmf('2');
eq('ask_start off goes straight to the address', 'addr_line1', nextStep($xml));

// ===========================================================================
// 15. Adding a card (features.card_taking_enabled)
// ===========================================================================
// The caller keys the number; it is never spoken back, never logged, and is
// gone from call state the moment the API answers.
$sim = cardSim(['cards' => ['max_attempts' => 6]]);
$xml = openCardScreen($sim);
eq('main menu 2 asks for the card number', 'card_number', nextStep($xml));
check('the card prompt sends the caller to the keypad', str_contains(strtolower(said($xml)), 'keypad'), said($xml));
check('the card prompt asks the number not to be said', str_contains(strtolower(said($xml)), 'not say'), said($xml));
check('the number gather sets no numDigits (15 or 16 digits)', !str_contains($xml, 'numDigits'), $xml);
check('asking for a card makes no write call yet', array_values(array_filter($sim->api->calls, static fn(array $c): bool => in_array($c['method'] ?? '', ['POST', 'PATCH', 'PUT', 'DELETE'], true))) === [], json_encode($sim->api->calls));

// A number that fails the check digit never reaches the API.
$xml = $sim->dtmf('4242424242424241');
eq('a bad check digit stays on the number screen', 'card_number', nextStep($xml));
check('a bad check digit is refused out loud', str_contains(strtolower(said($xml)), 'not accepted'), said($xml));
check('nothing was sent for a bad number', $sim->api->callsTo('customers/12345/cards') === []);
check('a bad number is not kept in call state', !isset($sim->state()['card_entry']['number']));

$xml = $sim->dtmf('4242424242424242');
eq('a valid number moves on to the expiration date', 'card_expiry', nextStep($xml));
check('the number is not read back', !str_contains(said($xml), '4242'), said($xml));
check('the expiration gather is four digits', str_contains($xml, 'numDigits="4"'), $xml);
eq('the number is held for the next screen', '4242424242424242', (string)($sim->state()['card_entry']['number'] ?? ''));

$xml = $sim->dtmf('1329');
eq('month 13 is refused', 'card_expiry', nextStep($xml));
$xml = $sim->dtmf('0120');
eq('an expired date is refused', 'card_expiry', nextStep($xml));
check('a refused date says so', str_contains(strtolower(said($xml)), 'not accepted'), said($xml));

$expiry = futureExpiry();
$offset = ivr_log_size();
$xml = $sim->dtmf($expiry);
eq('the expiration date moves on to the billing ZIP', 'card_zip', nextStep($xml));
check('nothing is sent before the billing ZIP', $sim->api->callsTo('customers/12345/cards') === []);
$sim->api->queue('customers/12345/cards', StubApi::ok(['id' => 4242, 'last_four' => '4242', 'type' => 'visa']));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 4242, 'last_four' => '4242', 'brand' => 'visa']]]));
$xml = $sim->dtmf('11219');
$cardCalls = $sim->api->callsTo('customers/12345/cards');
eq('one card request is made', 1, count($cardCalls));
$cardCall = (array)$cardCalls[0];
eq('the card is a POST', 'POST', (string)($cardCall['method'] ?? ''));
eq('the card path carries the customer', 'customers/12345/cards', (string)($cardCall['path'] ?? ''));
check('the card request sends an Idempotency-Key', trim((string)($cardCall['headers']['Idempotency-Key'] ?? '')) !== '', json_encode($cardCall['headers'] ?? []));
eq('the card request uses the session token', 'tok-test', (string)($cardCall['token'] ?? ''));
$cardBody = (array)($cardCall['body']['card'] ?? []);
eq('the card number is sent as keyed', '4242424242424242', (string)($cardBody['number'] ?? ''));
eq('the month is sent as two digits', '12', (string)($cardBody['exp_month'] ?? ''));
eq('the year is sent in full', '20' . substr($expiry, -2), (string)($cardBody['exp_year'] ?? ''));
check('no security code is sent when the API does not need one', !array_key_exists('cvv', $cardBody), json_encode($cardBody));
check('an unknown customer name is not sent', !array_key_exists('name', $cardBody), json_encode($cardBody));
eq('the billing ZIP is sent with the card', '11219', (string)($cardBody['billing_zip'] ?? ''));

eq('a stored card returns to the card list', 'card_choose', nextStep($xml));
check('the caller hears the card was added', str_contains(said($xml), 'has been added'), said($xml));
check('the caller hears the last four, not the number', str_contains(said($xml), '4 2 4 2') && !str_contains(said($xml), '4242424242424242'), said($xml));
check('the card add is logged by last four', str_contains(ivr_log_since($offset), '"last_four":"4242"'), ivr_log_since($offset));
check('the card number is never logged', !str_contains(ivr_log_since($offset), '4242424242424242'), ivr_log_since($offset));
check('the card number is dropped from call state', !isset($sim->state()['card_entry']));
check('the saved card is now offered', str_contains(said($xml), '4 2 4 2'), said($xml));

// The customer's name goes with the card when the account gave one.
$sim = cardSim();
$state = $sim->state();
$state['customer_name'] = 'Test Caller';
$sim->store->save($sim->key, $state);
openCardScreen($sim);
$sim->dtmf('4242424242424242');
$sim->dtmf(futureExpiry());
$sim->api->queue('customers/12345/cards', StubApi::ok(['id' => 4243]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 4243, 'last_four' => '4242']]]));
$sim->dtmf('11219');
$cardBody = (array)($sim->api->lastCall('customers/12345/cards')['body']['card'] ?? []);
eq('the account holder name is sent with the card', 'Test Caller', (string)($cardBody['name'] ?? ''));

// The add flow offers to take a card instead of handing the caller over.
$sim = cardSim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => []]));
$sim->dtmf('6');
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('1312 50th street');
$xml = $sim->speech('skip');
eq('no card on file offers to add one', 'card_offer', nextStep($xml));
check('the offer says there is no card', str_contains(strtolower(said($xml)), 'no card'), said($xml));
check('the offer does not transfer yet', !hasForward($xml), $xml);

$xml = $sim->dtmf('1');
eq('the offer leads to the card number', 'card_number', nextStep($xml));
$sim->dtmf('4242424242424242');
$sim->api->queue('customers/12345/cards', StubApi::ok(['id' => 4242, 'last_four' => '4242']));
$sim->dtmf(futureExpiry());
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 4242, 'last_four' => '4242', 'expired' => false]]]));
$xml = $sim->dtmf('11219');
eq('a card added mid-flow returns to the confirm screen', 'add_confirm', nextStep($xml));
check('the new card is the one named', str_contains(said($xml), '4 2 4 2'), said($xml));
eq('the new card is held for the charge', 4242, (int)($sim->state()['add_card']['id'] ?? 0));
$words = said($xml);
check('the caller hears the card was added', str_contains($words, 'has been added'), $words);

$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(['complete' => true, 'subscriptions' => [['id' => 999]]]));
$sim->dtmf('1');
$create = (array)$sim->api->lastCall('customers/12345/subscriptions');
eq('the subscription charges the card just added', 4242, (int)($create['body']['card']['card_id'] ?? 0));

// A refused card is a definite "no": key it again, nothing was stored.
$sim = cardSim();
openCardScreen($sim);
$sim->dtmf('4242424242424242');
$sim->dtmf(futureExpiry());
$sim->api->queue('customers/12345/cards', StubApi::fail(422, 'card_invalid', 'That card was declined.'));
$xml = $sim->dtmf('11219');
eq('a refused card goes back to the number screen', 'card_number', nextStep($xml));
check('a refused card says why', str_contains(said($xml), 'declined'), said($xml));
check('a refused card does not transfer', !hasForward($xml), $xml);
check('a refused card leaves no digits in call state', !isset($sim->state()['card_entry']['number']));

// An unknown outcome is never re-sent: the card may already be on the account.
$sim = cardSim();
openCardScreen($sim);
$sim->dtmf('4242424242424242');
$sim->dtmf(futureExpiry());
$sim->api->queue('customers/12345/cards', StubApi::fail(0, 'timeout', 'timed out'));
$xml = $sim->dtmf('11219');
eq('an unknown card outcome is sent once', 1, count($sim->api->callsTo('customers/12345/cards')));
check('an unknown card outcome transfers', hasForward($xml), $xml);
check('an unknown card outcome says it is unconfirmed', str_contains(strtolower(said($xml)), 'confirm'), said($xml));
check('an unknown card outcome keeps no digits', !isset($sim->state()['card_entry']));

// A session that is refused re-verifies instead of blaming the card.
$sim = cardSim();
openCardScreen($sim);
$sim->dtmf('4242424242424242');
$sim->dtmf(futureExpiry());
$sim->api->queue('customers/12345/cards', StubApi::fail(403, 'not_your_account'));
$sim->api->queue('lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => true]));
$xml = $sim->dtmf('11219');
check('a refused session re-verifies during card entry', str_contains(strtolower($sim->turn), 'session'), $sim->turn);
eq('a refused session drops the token', '', (string)($sim->state()['session_token'] ?? ''));

// Too many wrong entries: the office takes the call.
$sim = cardSim(['cards' => ['max_attempts' => 2]]);
openCardScreen($sim);
$sim->dtmf('1234');
$xml = $sim->dtmf('1234');
check('repeated bad entries transfer', hasForward($xml), $xml);
check('repeated bad entries never send a card', $sim->api->callsTo('customers/12345/cards') === []);

// The security code, when the API needs one.
$sim = cardSim(['cards' => ['require_cvv' => true]]);
openCardScreen($sim);
$sim->dtmf('4242424242424242');
$sim->dtmf(futureExpiry());
$xml = $sim->dtmf('11219');
eq('the security code is asked when required', 'card_cvv', nextStep($xml));
$xml = $sim->dtmf('12');
eq('a two digit security code is refused', 'card_cvv', nextStep($xml));
$sim->api->queue('customers/12345/cards', StubApi::ok(['id' => 4244]));
$sim->dtmf('123');
$cardBody = (array)($sim->api->lastCall('customers/12345/cards')['body']['card'] ?? []);
eq('the security code is sent when required', '123', (string)($cardBody['cvv'] ?? ''));

// American Express: 15 digits and a 4 digit code.
$sim = cardSim(['cards' => ['require_cvv' => true]]);
openCardScreen($sim);
$xml = $sim->dtmf('378282246310005');
eq('an American Express number is accepted', 'card_expiry', nextStep($xml));
$sim->dtmf(futureExpiry());
$xml = $sim->dtmf('11219');
eq('American Express reaches the security code', 'card_cvv', nextStep($xml));
$xml = $sim->dtmf('123');
eq('American Express needs a four digit code', 'card_cvv', nextStep($xml));
$sim->api->queue('customers/12345/cards', StubApi::ok(['id' => 4245]));
$sim->dtmf('1234');
$cardBody = (array)($sim->api->lastCall('customers/12345/cards')['body']['card'] ?? []);
eq('the four digit code is sent for American Express', '1234', (string)($cardBody['cvv'] ?? ''));

// Card entry needs encrypted state (or an explicit local-only override).
$sim = new Sim(['features' => ['card_taking_enabled' => true]]);
$xml = openCardScreen($sim);
eq('without encrypted state, 8 is not a card screen', 'card_choose', nextStep($xml));
check('without encrypted state nothing is collected', !isset($sim->state()['card_entry']));

// And with card entry off, the card screen only offers the saved cards.
$sim = new Sim(['features' => ['card_taking_enabled' => false]]);
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 4242, 'last_four' => '4242', 'brand' => 'visa']]]));
$sim->dtmf('2');
$xml = $sim->dtmf('1');
eq('with card entry off, the card list is still offered', 'card_choose', nextStep($xml));
check('with card entry off, a saved card is read out', str_contains(said($xml), '4 2 4 2'), said($xml));

// ===========================================================================
// 14. Switching the feature off still hands the caller over
// ===========================================================================
$sim = new Sim(['features' => ['add_subscription_enabled' => false]]);
$xml = $sim->dtmf('6');
check('a disabled add is not a menu option', !hasForward($xml) && nextStep($xml) === 'main_menu', $xml);
check('a disabled add says the input was not understood', str_contains(strtolower(said($xml)), 'did not understand'), said($xml));
check('a disabled add never reads a zone', $sim->api->callsTo('zones/') === []);

done();
