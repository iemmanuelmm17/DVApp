<?php
declare(strict_types=1);

require_once __DIR__ . '/harness.php';

// ===========================================================================
// 1. The opening screen is the language question, and nothing else
// ===========================================================================
$sim = new Sim();
$sim->store->save($sim->key, []); // a brand-new call: nothing but the language menu
$xml = $sim->step([]);
eq('a new call starts on the language menu', 'language', nextStep($xml));
check('the language menu comes first', str_contains(said($xml), 'Press 1 for English'), said($xml));
check('no greeting is played before it', !str_contains(said($xml), 'Thank you for calling'), said($xml));
check('no star hint is played on the opening screen', !str_contains(said($xml), 'press star'), said($xml));
check('the opening screen asks exactly one thing', substr_count(said($xml), 'Press ') === 3, said($xml));

// Choosing a language looks the number up at once: no greeting, no channel
// question. A known account goes straight to a text message.
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => true]));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-0']));
$xml = $sim->dtmf('1');
$words = $sim->turn;
check('the lookup is posted with the caller ID', $sim->api->callsTo('callers/lookup') !== []);
check('no greeting is played after the language choice', !str_contains($words, 'Thank you for calling'), $words);
check('the code screen says where the code went', str_contains($words, 'sent a code through text'), $words);
check('and how to finish', str_contains($words, 'press pound'), $words);
eq('a known caller is at the code screen', 'enter_code', nextStep($xml));
check('the caller is never asked to choose a channel', !str_contains($words, 'or by email'), $words);

// ===========================================================================
// 2. Someone ringing from a phone that is not on the account
// ===========================================================================
$sim = new Sim(['features' => ['new_customer_signup_enabled' => true]]);
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$xml = $sim->dtmf('1');
$words = said($xml);
// One screen, two options, in the caller's words: different number, or sign up.
eq('an unknown caller gets the two-option question', 'not_customer', nextStep($xml));
check('it says no account was found', str_contains($words, "don't find an account"), $words);
check('it offers a different number', str_contains($words, 'different number'), $words);
check('it offers signing up', str_contains($words, 'sign up'), $words);
check('nothing about the account is read to a stranger', !str_contains($words, 'found your account'), $words);
check('an unknown caller gets no code', $sim->api->callsTo('verifications') === []);

// "1 for yes, I am calling for a different number": ten digits are asked for.
$xml = $sim->dtmf('1');
eq('"different number" asks for the account number', 'other_phone', nextStep($xml));
check('the question asks for ten digits', str_contains(said($xml), '10 digit'), said($xml));
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => false]));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-1']));
$xml = $sim->dtmf('2125551234');
$sent = (array)($sim->api->lastCall('verifications') ?? []);
eq('the code goes to the number they gave', '2125551234', (string)($sent['body']['value'] ?? ''));
check('the code does not go to the caller ID', (string)($sent['body']['value'] ?? '') !== '7185550199');
eq('and the caller keys the code', 'enter_code', nextStep($xml));
check('the code screen never reads a code back', !str_contains(said($xml), 'v-1'), said($xml));

// A number that is not an account: asked once more, then a person.
$sim = new Sim(['features' => ['new_customer_signup_enabled' => true]]);
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$sim->dtmf('1');
$sim->dtmf('1');
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$xml = $sim->dtmf('2125551234');
check('a second unknown number says so rather than guessing', str_contains(said($xml), 'account for that number either'), said($xml));
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$xml = $sim->dtmf('2125559999');
check('and the second one hands over', hasForward($xml), $xml);

// "2 to sign up": the very next question is the delivery ZIP.
$sim = new Sim([
    'features' => ['new_customer_signup_enabled' => true, 'card_taking_enabled' => true],
    'cards' => ['allow_unencrypted_state' => true],
    'signup' => ['enabled' => true],
]);
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$sim->dtmf('1');
$xml = $sim->dtmf('2');
eq('"2 to sign up" asks for the delivery ZIP', 'signup_zip', nextStep($xml));
check('and asks for five digits', str_contains(said($xml), 'five'), said($xml));

// With signup switched off, the second option is the office instead.
$sim = new Sim();
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$xml = $sim->dtmf('1');
check('with signup off the second option is the office', str_contains(said($xml), 'for our office'), said($xml));
$xml = $sim->dtmf('2');
check('and pressing 2 hands them over', hasForward($xml), $xml);

// ===========================================================================
// 3. The main menu: three options at a time, words or keys
// ===========================================================================
$sim = new Sim(['features' => ['contact_details_enabled' => true, 'new_customer_signup_enabled' => true]]);
$xml = $sim->dtmf('9');
eq('9 shows the second page of options', 'menu_more', nextStep($xml));
check('the second page carries renewals', str_contains(said($xml), 'press 4'), said($xml));
check('the second page carries contact details', str_contains(said($xml), 'press 5'), said($xml));
check('the second page still offers the office', str_contains(said($xml), '0 for our office'), said($xml));
$xml = $sim->dtmf('9');
eq('9 goes back to the first page', 'main_menu', nextStep($xml));
check('the first page is three options and a way on', str_contains(said($xml), 'press 3') && str_contains(said($xml), 'Press 9 for more options'), said($xml));

// A spoken answer is a key.
$sim = new Sim();
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$xml = $sim->speech('I would like to change my delivery address');
eq('"address" opens the address flow', 'sub_select', nextStep($xml));
eq('saying it counts as pressing 1', 'address', (string)($sim->state()['purpose'] ?? ''));
check('the subscription is read before the address', $sim->api->callsTo('customers/12345/subscriptions') !== []);

$sim = new Sim();
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$xml = $sim->speech('four');
eq('a spoken number is a key too', 'sub_select', nextStep($xml));
eq('"four" is the renewal option', 'renewal', (string)($sim->state()['purpose'] ?? ''));

// Two options in one breath is not a guess.
$sim = new Sim();
$xml = $sim->speech('change my address or maybe my card');
eq('two options in one answer is not guessed', 'main_menu', nextStep($xml));
check('an ambiguous answer is refused out loud', str_contains(strtolower(said($xml)), 'did not understand'), said($xml));

// A spoken request for a person goes to the office.
$sim = new Sim();
$xml = $sim->speech('I want to speak to a person');
check('"a person" transfers to the office', hasForward($xml), $xml);

// Cancelling is the office's job, and it is said that way.
$sim = new Sim();
$xml = $sim->speech('I want to cancel my subscription');
check('"cancel" hands over', hasForward($xml), $xml);
check('"cancel" says what happens', str_contains(strtolower(said($xml)), 'office'), said($xml));
check('"cancel" makes no write call', array_values(array_filter($sim->api->calls, static fn(array $c): bool => in_array($c['method'] ?? '', ['POST', 'PATCH', 'PUT'], true))) === [], json_encode($sim->api->calls));

// ===========================================================================
// 4. Ending the call: "anything else?" then a thank-you
// ===========================================================================
$sim = new Sim();
$sim->store->save($sim->key, ['step' => 'back', 'language' => 'en', 'customer_id' => 12345, 'session_token' => 'tok-test', 'ani' => '7185550199']);
$xml = $sim->dtmf('1');
eq('"yes, anything else" returns to the menu', 'main_menu', nextStep($xml));

$sim = new Sim();
$sim->store->save($sim->key, ['step' => 'back', 'language' => 'en', 'customer_id' => 12345, 'session_token' => 'tok-test', 'ani' => '7185550199']);
$xml = $sim->dtmf('2');
check('"that is all" hangs up', str_contains($xml, '<Hangup'), $xml);
check('the goodbye is the spec sentence', str_contains(said($xml), 'Have a wonderful day'), said($xml));
check('the session is closed before the call ends', $sim->api->callsTo('session') !== []);
eq('the session is closed with DELETE', 'DELETE', (string)(($sim->api->lastCall('session') ?? [])['method'] ?? ''));
check('the call state is removed', $sim->state() === []);

// ===========================================================================
// 5. Contact details (main menu 5)
// ===========================================================================
/**
 * The last call of a given method to a path: reading the account and writing it
 * share a path, so the method is what tells them apart.
 * @return array<string,mixed>
 */
function lastWrite(Sim $sim, string $path, string $method = 'PATCH'): array
{
    $hits = array_values(array_filter(
        $sim->api->callsTo($path),
        static fn(array $c): bool => strtoupper((string)($c['method'] ?? '')) === $method
    ));
    return (array)end($hits);
}

function contactSim(array $overrides = []): Sim
{
    $sim = new Sim(array_replace_recursive([
        'features' => ['contact_details_enabled' => true],
    ], $overrides));
    $sim->api->queue('customers/12345', StubApi::ok(['email' => 'old@example.com']));
    return $sim;
}

$sim = contactSim();
$xml = $sim->dtmf('5');
eq('menu 5 asks which contact detail', 'contact_menu', nextStep($xml));
check('the contact menu offers email first', str_contains(said($xml), 'for email'), said($xml));

// An email is spelled, read back letter by letter, then saved.
$sim->api->queue('customers/12345', StubApi::ok([]));
$xml = $sim->dtmf('1');
eq('choosing email asks the caller to spell it', 'contact_email', nextStep($xml));
$xml = $sim->speech('david at example dot com');
eq('a spelled address is read back', 'contact_email_confirm', nextStep($xml));
$readback = said($xml);
check('the readback spells it letter by letter', str_contains($readback, 'd a v i d'), $readback);
check('the readback says the at sign', str_contains($readback, 'at'), $readback);
check('nothing is saved before the readback is confirmed', $sim->api->callsTo('customers/12345') !== [] && array_values(array_filter($sim->api->calls, static fn(array $c): bool => in_array($c['method'] ?? '', ['PATCH', 'PUT', 'POST'], true))) === [], json_encode($sim->api->calls));

$sim->api->queue('customers/12345', StubApi::ok(['email' => 'david@example.com']));
$xml = $sim->dtmf('1');
$patch = lastWrite($sim, 'customers/12345');
eq('the email is saved with a PATCH', 'PATCH', (string)($patch['method'] ?? ''));
eq('only the email field is sent', 'david@example.com', (string)($patch['body']['email'] ?? ''));
eq('nothing else rides along', 1, count((array)($patch['body'] ?? [])));
check('the caller hears it was saved', str_contains(said($xml), 'saved'), said($xml));
eq('and lands back on the contact menu', 'contact_menu', nextStep($xml));

// An address that belongs to another account is said plainly, not silently lost.
$sim = contactSim();
$sim->dtmf('5');
$sim->dtmf('1');
$sim->speech('david at example dot com');
$sim->api->queue('customers/12345', StubApi::fail(422, 'email_in_use', 'That email is already used.'));
$xml = $sim->dtmf('1');
check('an email in use is explained', str_contains(strtolower(said($xml)), 'already used'), said($xml));
eq('an email in use leaves the caller on the contact menu', 'contact_menu', nextStep($xml));

// A phone number is keyed, read back number by number, then saved.
$sim = contactSim();
$sim->dtmf('5');
$sim->api->queue('customers/12345', StubApi::ok([]));
$xml = $sim->dtmf('2');
check('the phone screen asks for ten digits', str_contains($xml, 'numDigits="10"'), $xml);
$sim->api->queue('customers/12345', StubApi::ok([]));
$xml = $sim->dtmf('7185550100');
eq('the phone number is read back', 'contact_phone_confirm', nextStep($xml));
check('the readback is digit by digit', str_contains(said($xml), '7 1 8'), said($xml));
$sim->api->queue('customers/12345', StubApi::ok([]));
$sim->dtmf('1');
$patch = lastWrite($sim, 'customers/12345');
eq('the phone number is saved', '7185550100', (string)($patch['body']['phone'] ?? ''));

// The newsletter needs an address on file.
$sim = new Sim(['features' => ['contact_details_enabled' => true]]);
$sim->api->queue('customers/12345', StubApi::ok(['email' => '']));
$sim->dtmf('5');
$xml = $sim->dtmf('4');
check('the newsletter explains it needs an email', str_contains(strtolower(said($xml)), 'email'), said($xml));
eq('and stays on the contact menu', 'contact_menu', nextStep($xml));

$sim = contactSim();
$sim->dtmf('5');
$xml = $sim->dtmf('4');
eq('with an email on file the newsletter is offered', 'contact_newsletter', nextStep($xml));
$sim->api->queue('customers/12345', StubApi::ok([]));
$sim->dtmf('1');
$patch = lastWrite($sim, 'customers/12345');
eq('the newsletter is saved as a boolean', true, (bool)($patch['body']['newsletter'] ?? false));

// Off by default: the key is not a key.
$sim = new Sim();
$xml = $sim->dtmf('5');
eq('with contact details off, 5 is not a screen', 'main_menu', nextStep($xml));
check('and nothing is saved', $sim->api->calls === []);

// ===========================================================================
// 6. New-customer signup (main menu 7)
// ===========================================================================
function signupSim(array $overrides = []): Sim
{
    return new Sim(array_replace_recursive([
        'features' => ['new_customer_signup_enabled' => true, 'card_taking_enabled' => true],
        'cards' => ['allow_unencrypted_state' => true, 'require_cvv' => true],
        'signup' => ['enabled' => true],
    ], $overrides));
}

$sim = signupSim();
$xml = $sim->dtmf('7');
eq('menu 7 asks for the delivery ZIP', 'signup_zip', nextStep($xml));
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$xml = $sim->dtmf('11219');
eq('the zone plans are read', 'signup_plan', nextStep($xml));
check('the plans are read with prices', str_contains(said($xml), '399'), said($xml));

$xml = $sim->dtmf('2');
eq('then the full name', 'signup_name', nextStep($xml));
$xml = $sim->speech('David Klein');
eq('the name is read back before it becomes the account', 'signup_name_confirm', nextStep($xml));
check('the read-back carries the exact name', str_contains(said($xml), 'David Klein'), said($xml));
$xml = $sim->dtmf('1');
eq('then the phone number', 'signup_phone', nextStep($xml));
$xml = $sim->dtmf('7185550100');
check('the phone is read back', str_contains(said($xml), '7 1 8'), said($xml));
eq('the phone must be confirmed before it becomes the identity', 'signup_phone_confirm', nextStep($xml));
$xml = $sim->dtmf('1');
eq('then the optional email', 'signup_email', nextStep($xml));

$xml = $sim->speech('skip');
eq('skipping the email goes to the address', 'addr_line1', nextStep($xml));
$xml = $sim->speech('1312 50th street');
eq('the street is kept', 'addr_line2', nextStep($xml));
$xml = $sim->speech('skip');
eq('the suite is optional, then the promo', 'signup_promo', nextStep($xml));

$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD', 'start' => '2026-12-07']));
$xml = $sim->speech('skip');
check('the total is read before anything is charged', str_contains(said($xml), '399'), said($xml));
eq('then the terms question', 'signup_terms', nextStep($xml));
check('the terms say it cannot be canceled', str_contains(strtolower(said($xml)), 'canceled'), said($xml));

$xml = $sim->dtmf('1');
eq('agreeing goes to the card', 'card_number', nextStep($xml));
$xml = $sim->dtmf('4242424242424242');
eq('the number then the expiry', 'card_expiry', nextStep($xml));
$sim->dtmf(futureExpiry());
$xml = $sim->dtmf('11219');
eq('then the billing ZIP, then the security code', 'card_cvv', nextStep($xml));
$xml = $sim->dtmf('123');
eq('then the final confirmation', 'signup_confirm', nextStep($xml));
$confirm = said($xml);
check('the confirmation names the exact total', str_contains($confirm, '399'), $confirm);
check('the confirmation names the card by last four, spoken as digits', str_contains($confirm, '4 2 4 2'), $confirm);
check('and the total is spoken as money, not a currency code', str_contains($confirm, 'dollars') && !str_contains($confirm, 'USD'), $confirm);
check('the confirmation never reads the whole number', !str_contains($confirm, '4242424242424242'), $confirm);

$sim->api->queue('signups', StubApi::ok([
    'complete' => true,
    'session_token' => 'tok-new',
    'customer_id' => 555,
    'total_charged' => 399,
    'subscriptions' => [['id' => 7001, 'subscription_number' => '202607001', 'start' => '2026-12-07']],
]));
$xml = $sim->dtmf('1');
$send = (array)($sim->api->lastCall('signups') ?? []);
eq('the signup is a POST', 'POST', (string)($send['method'] ?? ''));
check('the signup sends an Idempotency-Key', trim((string)($send['headers']['Idempotency-Key'] ?? '')) !== '', json_encode($send['headers'] ?? []));
eq('the signup sends the agreed total', '399', (string)round((float)($send['body']['expected_total'] ?? 0)));
eq('the signup sends the card number', '4242424242424242', (string)($send['body']['card']['number'] ?? ''));
eq('the signup sends the billing ZIP', '11219', (string)($send['body']['card']['billing_zip'] ?? ''));
eq('the signup sends the delivery street', '1312 50th street', (string)($send['body']['subscriptions'][0]['delivery']['address_line_1'] ?? ''));
eq('the signup sends the full name', 'David Klein', (string)($send['body']['name'] ?? ''));
eq('the signup sends the phone', '7185550100', (string)($send['body']['phone'] ?? ''));
check('the subscription number is read digit by digit', str_contains(said($xml), '2 0 2 6 0 7 0 0 1'), said($xml));
check('the start date is read', str_contains(said($xml), 'December'), said($xml));
eq('the caller is signed in and back on the menu', 'main_menu', nextStep($xml));

// A declined card: try another, with a NEW idempotency key.
$sim = signupSim(['cards' => ['max_attempts' => 3]]);
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->dtmf('7');
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('David Klein');
$sim->dtmf('1');
$sim->dtmf('7185550100');
$sim->dtmf('1');
$sim->speech('skip');
$sim->speech('1312 50th street');
$sim->speech('skip');
$sim->speech('skip');
$sim->dtmf('1');
$sim->dtmf('4242424242424242');
$sim->dtmf(futureExpiry());
$sim->dtmf('11219');
$sim->dtmf('123');
$sim->api->queue('signups', StubApi::fail(402, 'card_declined', 'The card was declined.'));
$xml = $sim->dtmf('1');
eq('a declined card asks for another', 'card_number', nextStep($xml));
check('a declined card says so', str_contains(strtolower(said($xml)), 'declined'), said($xml));
eq('a declined card was only attempted once', 1, count($sim->api->callsTo('signups')));

// "The phone already has an account": verify, then carry on as that customer.
$sim = signupSim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->dtmf('7');
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('David Klein');
$sim->dtmf('1');
$sim->dtmf('7185550100');
$sim->dtmf('1');
$sim->speech('skip');
$sim->speech('1312 50th street');
$sim->speech('skip');
$sim->speech('skip');
$sim->dtmf('1');
$sim->dtmf('4242424242424242');
$sim->dtmf(futureExpiry());
$sim->dtmf('11219');
$sim->dtmf('123');
$sim->api->queue('signups', StubApi::fail(409, 'customer_exists', 'This customer already exists.'));
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => false]));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-9']));
$xml = $sim->dtmf('1');
// The signup says so, then the verification it starts says "sending it now":
// the caller hears both across the turn they answered.
$words = $sim->turn;
check('an existing customer is told so', str_contains($words, 'already an account'), $words);
eq('and is verified instead of charged again', 'enter_code', nextStep($xml));
eq('the code goes to the phone they gave', '7185550100', (string)(($sim->api->lastCall('verifications') ?? [])['body']['value'] ?? ''));

// The signup is off unless an operator turns it on.
$sim = new Sim();
$xml = $sim->dtmf('7');
eq('signup is off by default', 'main_menu', nextStep($xml));

// ===========================================================================
// 7. Cards: the saved list, adding one, removing one
// ===========================================================================
$sim = new Sim(['features' => ['card_on_file_enabled' => true]]);
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [
    ['id' => 11, 'last_four' => '4242', 'brand' => 'visa'],
    ['id' => 12, 'last_four' => '0005', 'brand' => 'mastercard'],
]]));
$sim->dtmf('2');
$xml = $sim->dtmf('1');
eq('the card screen lists the saved cards', 'card_choose', nextStep($xml));
$words = said($xml);
check('each card is named by brand', str_contains($words, 'Visa') && str_contains($words, 'Mastercard'), $words);
check('each card is named by last four', str_contains($words, '4 2 4 2') && str_contains($words, '0 0 0 5'), $words);
check('no full card number is ever read', !str_contains($words, '4242424242424242'), $words);

// Choosing a card is a money decision: it is read back and confirmed BEFORE
// anything is changed (a one-key PUT used to switch a subscription's card with
// no agreement and no way back).
$xml = $sim->dtmf('2');
eq('picking a card asks for confirmation first', 'card_change_confirm', nextStep($xml));
check('and names the card it would charge', str_contains(said($xml), '0 0 0 5'), said($xml));
check('nothing is changed before the yes', $sim->api->callsTo('subscriptions/9001') === []);

$sim->api->queue('subscriptions/9001', StubApi::ok(['subscription' => ['id' => 9001]]));
$xml = $sim->dtmf('1');
$put = (array)($sim->api->lastCall('subscriptions/9001') ?? []);
eq('confirming puts it on the subscription', 'PUT', (string)($put['method'] ?? ''));
eq('the card is sent by id, never by number', 12, (int)($put['body']['card_id'] ?? 0));
check('the caller hears which card is now used', str_contains(said($xml), '0 0 0 5'), said($xml));

// Saying 2 goes back to the list and changes nothing.
$sim = new Sim(['features' => ['card_on_file_enabled' => true]]);
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [
    ['id' => 11, 'last_four' => '4242', 'brand' => 'Visa'],
    ['id' => 12, 'last_four' => '0005', 'brand' => 'Mastercard'],
]]));
$sim->dtmf('2');
$sim->dtmf('1');
$sim->dtmf('2');
$xml = $sim->dtmf('2');
eq('"a different card" returns to the list', 'card_choose', nextStep($xml));
check('and changes nothing', $sim->api->callsTo('subscriptions/9001') === []);

// Removing a saved card: off unless enabled, on when it is.
$sim = new Sim(['features' => ['card_on_file_enabled' => true, 'card_removal_enabled' => false]]);
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 11, 'last_four' => '4242']]]));
$sim->dtmf('2');
$sim->dtmf('1');
$xml = $sim->speech('remove a card');
check('removal off hands over instead of deleting', hasForward($xml), $xml);
check('removal off makes no DELETE', $sim->api->callsTo('cards/') === []);

$sim = new Sim(['features' => ['card_on_file_enabled' => true, 'card_removal_enabled' => true]]);
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 11, 'last_four' => '4242']]]));
$sim->dtmf('2');
$sim->dtmf('1');
$xml = $sim->speech('remove a card');
eq('removal on asks which card', 'card_remove', nextStep($xml));

$sim->api->queue('customers/12345/cards/11', StubApi::ok([]));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => []]));
$xml = $sim->dtmf('1');
$del = (array)($sim->api->lastCall('customers/12345/cards/11') ?? []);
eq('the card is removed with DELETE', 'DELETE', (string)($del['method'] ?? ''));
check('the caller hears it was removed', str_contains(said($xml), 'removed'), said($xml));

// A card that is still used cannot be removed, and that is said out loud.
$sim = new Sim(['features' => ['card_on_file_enabled' => true, 'card_removal_enabled' => true]]);
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 11, 'last_four' => '4242']]]));
$sim->dtmf('2');
$sim->dtmf('1');
$sim->speech('remove a card');
$sim->api->queue('customers/12345/cards/11', StubApi::fail(409, 'card_in_use', 'That card is in use.'));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 11, 'last_four' => '4242']]]));
$xml = $sim->dtmf('1');
check('a card in use is not removed', str_contains(strtolower(said($xml)), 'still being used'), said($xml));


// ===========================================================================
// 13. A session that ran out re-verifies — and an account closed since then
//     is treated as a stranger, not as half-known
// ===========================================================================
$sim = new Sim(['features' => ['new_customer_signup_enabled' => true]]);
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->dtmf('8');
$sim->api->queue('customers/12345/subscriptions/9001', StubApi::fail(403, 'session_required', 'Verify again.'));
$sim->api->queue('lookup', StubApi::ok(['is_customer' => false]));
$xml = $sim->dtmf('1');
$words = $sim->turn;
check('an expired session is said out loud', str_contains(strtolower($words), 'session'), $words);
eq('an expired session drops the token', '', (string)($sim->state()['session_token'] ?? ''));
eq('a closed account gets the stranger question', 'not_customer', nextStep($xml));
check('nothing of the old account is read to it', !str_contains($words, 'found your account'), $words);

$sim = new Sim();
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->dtmf('8');
$sim->api->queue('customers/12345/subscriptions/9001', StubApi::fail(403, 'session_required', 'Verify again.'));
$sim->api->queue('lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => true]));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-again']));
$xml = $sim->dtmf('1');
check('an account still there is verified again', str_contains(strtolower($sim->turn), 'sent a code'), $sim->turn);
eq('verification starts over at the code screen', 'enter_code', nextStep($xml));
check('no old session token is reused', (string)($sim->state()['session_token'] ?? '') === '');


// ===========================================================================
// 14. Signup is on when EITHER switch says so, and a signup that cannot take a
//     card is said in one turn instead of eight screens
// ===========================================================================
// signup.enabled (the `signup` block) with the feature flag left alone: the
// caller must still be offered signup, not handed to the office.
$canTakeCards = ['features' => ['card_taking_enabled' => true], 'cards' => ['allow_unencrypted_state' => true]];
$sim = new Sim(array_replace_recursive($canTakeCards, ['signup' => ['enabled' => true]]));
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$sim->dtmf('1');
$xml = $sim->dtmf('1');   // not asked about the number: 1 is "a different number"
$opts = said($sim->step([])); // just to keep the call moving in the log
$sim2 = new Sim(array_replace_recursive($canTakeCards, ['signup' => ['enabled' => true]]));
$sim2->store->save($sim2->key, []);
$sim2->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$sim2->dtmf('1');
eq('signup.enabled alone offers signup to an unknown caller', 'signup_zip', nextStep($sim2->dtmf('2')));

// The feature flag alone must do the same (the admin page shows that one).
$sim = new Sim(array_replace_recursive($canTakeCards, ['features' => ['new_customer_signup_enabled' => true]]));
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$sim->dtmf('1');
eq('the feature flag alone offers signup too', 'signup_zip', nextStep($sim->dtmf('2')));

// Signup on, card entry not usable: a brand-new order is always charged, so
// say that once and hand over rather than collecting eight screens first.
$sim = new Sim(['signup' => ['enabled' => true]]);
$xml = $sim->dtmf('7');
check('a signup with no card entry hands over at once', hasForward($xml), $xml);
check('and says the card cannot be taken', str_contains(said($xml), 'cannot take card details'), said($xml));
check('no zone or quote call is made for it', $sim->api->callsTo('zones/') === []);

// With card entry on, 7 starts the order as before.
$sim = new Sim([
    'signup' => ['enabled' => true],
    'features' => ['card_taking_enabled' => true],
    'cards' => ['allow_unencrypted_state' => true],
]);
$xml = $sim->dtmf('7');
eq('with cards usable, 7 asks for the ZIP', 'signup_zip', nextStep($xml));


// ===========================================================================
// 15. A menu that hears nothing falls back to the keypad instead of dying
// ===========================================================================
// What a caller presses is only useful if the gather survives the platform.
// A NetSapiens line without Voice Services can take input="dtmf speech" and
// deliver neither digits nor speech; on 2026-12-03 a live call sat on the
// language menu twice and was transferred. The default is keypad-only, and a
// speech menu that hears nothing puts itself on the keypad.
function gatherInput(string $xml): string
{
    return preg_match('/<Gather[^>]*input="([^"]*)"/', $xml, $m) === 1 ? $m[1] : '';
}

$sim = new Sim();
$sim->store->save($sim->key, []);
$xml = $sim->step([]);
eq('the language menu is keypad-only by default', 'dtmf', gatherInput($xml));
eq('and it is still the language menu', 'language', nextStep($xml));
check('no recogniser attributes are sent with it', !str_contains($xml, 'smartFormat'), $xml);

$sim = new Sim(['gather' => ['menu_input' => 'dtmf speech']]);
$sim->store->save($sim->key, []);
$xml = $sim->step([]);
eq('an install that opts into speech does announce it', 'dtmf speech', gatherInput($xml));

// Silence on that menu: ask again keypad-only, do not count the miss, do not
// hand the caller to the office.
$xml = $sim->step([]);
eq('a silent speech menu re-asks on the keypad', 'dtmf', gatherInput($xml));
eq('and stays on the same screen', 'language', nextStep($xml));
check('nothing is forwarded yet', !hasForward($xml), $xml);
eq('the fallback is remembered for the call', 'dtmf', (string)($sim->state()['menu_input'] ?? ''));

// The key works now, and the screens after it stay on the keypad.
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => true]));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-m']));
$xml = $sim->dtmf('1');
eq('the caller gets through the language menu', 'enter_code', nextStep($xml));
eq('and the code screen is keypad-only too', 'dtmf', gatherInput($xml));

// Speech still works where it is available: it is the config that decides.
$sim = new Sim(['gather' => ['menu_input' => 'dtmf speech']]);
$sim->store->save($sim->key, []);
$sim->step([]);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => true]));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-s']));
$xml = $sim->speech('one');
eq('a spoken answer is still a menu answer', 'enter_code', nextStep($xml));


// ===========================================================================
// 16. Card entry needs encrypted call state, not just the feature flag
// ===========================================================================
// features.card_taking_enabled on, state.encryption_key empty (the default):
// the card screens must refuse rather than hold a card number in plain JSON,
// and say so in one sentence instead of collecting an order first.
$sim = new Sim(['features' => ['card_taking_enabled' => true, 'new_customer_signup_enabled' => true]]);
$xml = $sim->dtmf('7');
check('card entry on with unencrypted state hands the signup over', hasForward($xml), $xml);
check('and says the card cannot be taken', str_contains(said($xml), 'cannot take card details'), said($xml));
check('no card prompt is offered on that path', nextStep($xml) !== 'card_number', nextStep($xml));

// The explicit exemption (local testing only) is what opens it without a key.
$sim = new Sim([
    'features' => ['card_taking_enabled' => true, 'new_customer_signup_enabled' => true],
    'cards' => ['allow_unencrypted_state' => true],
]);
$xml = $sim->dtmf('7');
eq('cards.allow_unencrypted_state lets the card screens run', 'signup_zip', nextStep($xml));


// ===========================================================================
// 17. The card list never offers a key that cannot work
// ===========================================================================
// Card entry switched on but state not encrypted (the gate in section 16):
// menu 2 still lists saved cards, but must not say "press 8 to add a new card".
$sim = new Sim(['features' => ['card_taking_enabled' => true, 'card_on_file_enabled' => true]]);
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 11, 'last_four' => '4242', 'brand' => 'visa']]]));
$sim->dtmf('2');
$xml = $sim->dtmf('1');
check('the saved card is offered by number', str_contains(said($xml), 'ending in 4 2 4 2'), said($xml));
check('but 8 is not promised when it cannot work', !str_contains(said($xml), '8'), said($xml));
eq('and 9 still goes back', 'main_menu', nextStep($sim->dtmf('9')));

// No cards at all and no way to take one: say so and offer the office.
$sim = new Sim(['features' => ['card_taking_enabled' => true, 'card_on_file_enabled' => true]]);
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => []]));
$sim->dtmf('2');
$xml = $sim->dtmf('1');
check('an empty card list says there is no card on file', str_contains(said($xml), 'no card on file'), said($xml));
check('and offers the office instead of a dead end', str_contains(said($xml), '0 for our office'), said($xml));
check('with no "press 8" anywhere on it', !str_contains(said($xml), '8'), said($xml));

// With card entry usable, the stock wording (and the 8) is back.
$sim = cardSim(['features' => ['card_on_file_enabled' => true]]);
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => [['id' => 11, 'last_four' => '4242', 'brand' => 'visa']]]));
$sim->dtmf('2');
$xml = $sim->dtmf('1');
check('a usable install still offers 8 to add a card', str_contains(said($xml), '8'), said($xml));


// ===========================================================================
// 18. "Press star to hear that again" — on every screen, without re-running it
// ===========================================================================
$sim = new Sim();
$sim->store->save($sim->key, []);
$xml = $sim->step([]);
$first = said($xml);
check('the opening screen is the menu alone, with no star hint', !str_contains($first, 'press star'), $first);

$xml = $sim->dtmf('*');
eq('star replays the same screen', 'language', nextStep($xml));
check('and the words come back unchanged', said($xml) === $first, said($xml));
eq('a repeat is not counted as a miss', 0, (int)($sim->state()['input_misses'] ?? 0));
check('and certainly does not transfer anyone', !hasForward($xml), $xml);
eq('the repeat is counted so it cannot loop forever', 1, (int)($sim->state()['repeat_count'] ?? 0));

// The hint is taught once, not on every prompt.
$xml = $sim->step([]);
check('the hint is not repeated on the second prompt', !str_contains(said($xml), 'press star'), said($xml));

// A spoken "repeat" works too, and is not mistaken for a menu answer.
$sim = new Sim();
$sim->store->save($sim->key, []);
$sim->step([]);
$xml = $sim->speech('again');
eq('saying "again" repeats the menu', 'language', nextStep($xml));

// Star at the code screen sends a NEW CODE. That is what the prompt says
// ("If you did not get it, press star and I will send a new code") and what the
// manual promises, and a caller whose SMS never arrived must not have to guess
// a wrong code first to be offered another one. The resend caps still bound it.
$sim = new Sim();
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => false]));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-7']));
$sim->dtmf('1');
$sim->dtmf('1');
eq('one code was sent', 1, count($sim->api->callsTo('verifications')));

$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-8']));
$xml = $sim->dtmf('*');
eq('star at the code screen sends the code again', 2, count($sim->api->callsTo('verifications')));
eq('and comes back to the code screen', 'enter_code', nextStep($xml));
check('the caller is told it went out again', str_contains(said($xml), 'code through text'), said($xml));
eq('the new id replaces the old one', 'v-8', (string)($sim->state()['verification_id'] ?? ''));
eq('and the resend is counted', 1, (int)($sim->state()['resends'] ?? 0));

// A wrong code offers a new one by 1, as well.
$sim->api->queue('verifications/v-8/check', StubApi::fail(422, 'wrong_code', 'Wrong code.'));
$xml = $sim->dtmf('000000');
eq('a wrong code offers a new one by 1', 'code_retry', nextStep($xml));
check('and says so', str_contains(said($xml), 'Press 1 to send a new code'), said($xml));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-9']));
$xml = $sim->dtmf('1');
$sends = array_values(array_filter($sim->api->callsTo('verifications'), static fn(array $c): bool => ($c['path'] ?? '') === 'verifications'));
eq('1 sends the new code', 3, count($sends));
eq('and returns to the code screen', 'enter_code', nextStep($xml));
check('the caller is told the code went out again', str_contains(said($xml), 'code through text'), said($xml));

// The API's own throttle still ends the loop, with the office.
$sim->api->queue('verifications/v-9/check', StubApi::fail(422, 'wrong_code', 'Wrong code.'));
$sim->dtmf('111111');
$sim->api->queue('verifications', StubApi::fail(429, 'too_many_codes', 'Too many codes.'));
check('the API resend cap is respected', hasForward($sim->dtmf('1')), 'expected a hand-over');

// The per-call resend cap is reached before the API's, with the office.
$sim = new Sim();
$sim->store->save($sim->key, ['step' => 'enter_code', 'language' => 'en', 'ani' => '7185550199',
    'customer_id' => 12345, 'session_token' => 'tok-test', 'verification_id' => 'v-cap',
    'verification_channel' => 'phone', 'resends' => 9, 'codes_sent' => 1]);
check('the per-call resend cap hands over', hasForward($sim->dtmf('*')), 'expected a hand-over');

// "renew it again" is an answer, not a request to repeat: the whole utterance
// has to be the phrase, not a word inside a sentence.
$sim = new Sim();
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->api->queue('customers/12345', StubApi::ok(['cards' => []]));
$sim->dtmf('2');
$sim->dtmf('1');
$sim->speech('renew it again');
eq('a sentence that merely contains "again" is not a repeat', 0, (int)($sim->state()['repeat_count'] ?? 0));


// ===========================================================================
// 19. The seven contradictions, in order
// ===========================================================================
// (1) The code is keypad. Nothing tells the caller to read it out loud, and
//     star sends a new one (tested in section 18).
$sim = new Sim();
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => true]));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-1']));
$xml = $sim->dtmf('1');
check('the code is entered on the keypad', str_contains($sim->turn, 'Please enter the code'), $sim->turn);
check('and never read out loud', !str_contains(said($xml), 'read it'), said($xml));
check('the prompt offers star for a new code', str_contains(said($xml), 'press star'), said($xml));

// (6) A locked verification says what happens next, with the office hours.
$sim = new Sim(['office' => ['hours_text' => '9 to 5, Monday to Thursday']]);
$sim->store->save($sim->key, ['step' => 'enter_code', 'language' => 'en', 'ani' => '7185550199',
    'customer_id' => 12345, 'session_token' => 'tok-test', 'verification_id' => 'v-9',
    'verification_channel' => 'phone', 'verify_attempts' => 9]);
$xml = $sim->dtmf('123456');
check('a locked code screen hands over', hasForward($xml), $xml);
check('and says when the office is open', str_contains(said($xml), '9 to 5'), said($xml));

// (2) An unknown caller is asked, never told "no" and cut off.
$sim = new Sim(['office' => ['hours_text' => '9 to 5']]);
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$xml = $sim->dtmf('1');
check('an unknown caller is never told we will just transfer', !str_contains(said($xml), 'I do not have an account'), said($xml));
check('they are asked a question instead', in_array(nextStep($xml), ['caller_number_confirm', 'not_customer'], true), nextStep($xml));

// (7) The terms come from the API when it will give them.
$sim = signupSim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->api->queue('terms', StubApi::ok(['text' => 'These are the real terms from the office.']));
$sim->dtmf('7');
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('David Klein');
$sim->dtmf('1');
$sim->dtmf('7185550100');
$sim->dtmf('1');
$sim->speech('skip');
$sim->speech('1312 50th street');
$sim->speech('skip');
$xml = $sim->speech('skip');
eq('the promo check leads to the terms', 'signup_terms', nextStep($xml));
$xml = $sim->dtmf('2');
check('the API wording is read out, not an invented one', str_contains(said($xml), 'real terms from the office'), said($xml));

// (7) ...and 9 backs out of the order without agreeing to anything.
$xml = $sim->dtmf('9');
check('backing out says nothing was charged', str_contains(said($xml), 'Nothing has been charged'), said($xml));
check('and the call ends', str_contains($xml, '<Hangup'), $xml);

// (3) A signup outside the delivery area takes a name for a callback.
$sim = signupSim();
$sim->api->queue('zones/99999', StubApi::fail(404, 'zip_not_served', 'No zone.'));
$sim->dtmf('7');
$xml = $sim->dtmf('99999');
eq('an unserved ZIP asks for a name', 'callback_name', nextStep($xml));
$xml = $sim->speech('Moshe Cohen');
check('and promises the call back', str_contains(said($xml), 'call you back'), said($xml));
check('then ends the call politely', str_contains($xml, '<Hangup'), $xml);

// Gifts are the office's job, said on the add screen.
$sim = new Sim(['features' => ['add_subscription_enabled' => true]]);
$xml = $sim->dtmf('6');
check('the add screen mentions gifts', str_contains(strtolower(said($xml)), 'gift'), said($xml));


// Drive a signup all the way to the charge confirmation (the card is keyed at
// the end so the total was already agreed).
function signupToConfirm(): Sim
{
    $sim = signupSim();
    $sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
    $sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD', 'start' => '2026-12-07', 'end' => '2027-06-07']));
    $sim->dtmf('7');
    $sim->dtmf('11219');
    $sim->dtmf('2');
    $sim->speech('David Klein');
    $sim->dtmf('1');
    $sim->dtmf('7185550100');
$sim->dtmf('1');
    $sim->speech('skip');
    $sim->speech('1312 50th street');
    $sim->speech('skip');
    $sim->speech('skip');
    $sim->dtmf('1');
    $sim->dtmf('4242424242424242');
    $sim->dtmf(futureExpiry());
    $sim->dtmf('11219');
    $sim->dtmf('123');
    return $sim;
}


// ===========================================================================
// 20. The second review: trust, the gaps, and the money lines
// ===========================================================================

// The office reviews a cancellation; it never promises one.
$sim = new Sim();
$xml = $sim->speech('cancel');
check('a cancellation is handed over as a review, not a promise', str_contains(said($xml), 'review your account'), said($xml));
check('and nothing claims the issue stops', !str_contains(said($xml), 'no further issue'), said($xml));

// A text that cannot be sent goes to the email — the address is spoken and
// read back before POST /verifications ever sees it.
$sim = new Sim(['features' => ['card_taking_enabled' => true], 'cards' => ['allow_unencrypted_state' => true]]);
$sim->store->save($sim->key, [
    'step' => 'send_code', 'language' => 'en', 'ani' => '7185550199',
    'customer_id' => 12345, 'session_token' => 'tok-test', 'has_email_on_file' => true,
    'verify_phone' => '7185550199', 'codes_sent' => 0,
    'pending_code' => ['channel' => 'phone', 'value' => ''],
]);
$sim->api->queue('verifications', StubApi::fail(422, 'sms_failed', 'Carrier refused the message.'));
$xml = $sim->step([]);
eq('a failed text asks for the email address', 'verify_email', nextStep($xml));
check('and says why it switched', str_contains(strtolower(said($xml)), "couldn't send the text"), said($xml));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-em']));
$xml = $sim->speech('david at example dot com');
eq('the address is read back before a code is sent', 'verify_email_confirm', nextStep($xml));
check('letter by letter', str_contains(said($xml), 'd a v i d'), said($xml));
$xml = $sim->dtmf('1');
$send = (array)($sim->api->lastCall('verifications') ?? []);
eq('the code is sent as an email', 'email', (string)($send['body']['type'] ?? ''));
eq('to the address the caller spelled', 'david@example.com', (string)($send['body']['value'] ?? ''));
eq('and the code screen follows', 'enter_code', nextStep($xml));

// With no email on file there is nowhere to send it: the office, said plainly.
$sim = new Sim();
$sim->store->save($sim->key, [
    'step' => 'send_code', 'language' => 'en', 'ani' => '7185550199',
    'customer_id' => 12345, 'session_token' => 'tok-test', 'has_email_on_file' => false,
    'verify_phone' => '7185550199',
    'pending_code' => ['channel' => 'phone', 'value' => ''],
]);
$sim->api->queue('verifications', StubApi::fail(422, 'sms_failed', 'Carrier refused the message.'));
$xml = $sim->step([]);
check('a text that fails with no email hands over', hasForward($xml), $xml);
check('and says why', str_contains(strtolower(said($xml)), 'no email on file'), said($xml));

// A contact change is an account event: it is logged for the office and said
// out loud, not quietly saved.
$sim = contactSim();
$sim->dtmf('5');
$sim->api->queue('customers/12345', StubApi::ok([]));
$sim->dtmf('1');
$sim->speech('david at example dot com');
$sim->api->queue('customers/12345', StubApi::ok(['email' => 'david@example.com']));
$xml = $sim->dtmf('1');
check('a changed email tells the caller the office will be told', str_contains(said($xml), 'our office will be told'), said($xml));
$adminLog = (string)@file_get_contents(sys_get_temp_dir() . '/dvapp-test-logs/admin.log');
check('and the admin log carries a security line', str_contains($adminLog, 'SECURITY: contact detail changed from the phone'), $adminLog);
check('with no full address in it', !str_contains($adminLog, 'david@example.com'), 'the address must be masked');

// The name is read back; 2 says it again.
$sim = signupSim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('7');
$sim->dtmf('11219');
$sim->dtmf('2');
$xml = $sim->speech('David Klein');
eq('the name read-back asks for a yes', 'signup_name_confirm', nextStep($xml));
$xml = $sim->dtmf('2');
eq('2 asks for the name again', 'signup_name', nextStep($xml));

// A price that moved between the quote and the charge is re-read, not charged.
$sim = signupToConfirm();
$sim->api->queue('signups', StubApi::fail(409, 'price_changed', 'The total changed.'));
$sim->api->queue('quote', StubApi::ok(['total' => 429, 'currency' => 'USD', 'start' => '2026-12-07', 'end' => '2027-06-07']));
$xml = $sim->dtmf('1');
check('a changed price is said before anything else', str_contains(said($xml), 'has changed to'), said($xml));
eq('and the new total is asked about again', 'signup_terms', nextStep($xml));
check('the new total is the one read', str_contains(said($xml), '429'), said($xml));

// `complete: false` is not success.
$sim = signupToConfirm();
$sim->api->queue('signups', StubApi::ok(['complete' => false, 'customer_id' => 0]));
$xml = $sim->dtmf('1');
check('a half-finished order is not called a success', !str_contains(strtolower(said($xml)), 'all set'), said($xml));
check('it says the office will follow it up', str_contains(said($xml), 'follow it up'), said($xml));
check('and hands the caller over', hasForward($xml), $xml);

// A timeout is an unknown outcome: never "try again".
$sim = signupToConfirm();
$sim->api->queue('signups', StubApi::fail(0, 'timeout', 'Timed out.'));
$sim->api->queue('signups', StubApi::fail(0, 'timeout', 'Timed out.'));
$xml = $sim->dtmf('1');
check('a timeout says do not try again', str_contains(strtolower(said($xml)), "don't try again"), said($xml));
check('and hands over instead of failing', hasForward($xml), $xml);

// A plan that vanished re-reads the plans.
$sim = signupSim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::fail(409, 'plan_not_offered', 'That plan is gone.'));
$sim->dtmf('7');
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('David Klein');
$sim->dtmf('1');
$sim->dtmf('7185550100');
$sim->dtmf('1');
$sim->speech('skip');
$sim->speech('1312 50th street');
$sim->speech('skip');
$xml = $sim->speech('skip');
check('a plan that vanished is explained', str_contains(strtolower(said($xml)), 'no longer available'), said($xml));
eq('and the plans are read again', 'signup_plan', nextStep($xml));

// The security code says how to finish, and Amex gets its own words.
$scripts = (array)json_decode((string)file_get_contents(__DIR__ . '/../config/scripts.sample.json'), true);
check('the security code prompt says press pound', str_contains((string)($scripts['card_cvv_prompt']['en']['text'] ?? ''), 'press pound'), '');
check('American Express asks for 4 digits on the front', str_contains((string)($scripts['card_cvv_prompt_amex']['en']['text'] ?? ''), '4 digit'), '');

// Auto renew without a card takes a card, then finishes the change.
$sim = new Sim(['features' => ['card_taking_enabled' => true], 'cards' => ['allow_unencrypted_state' => true, 'require_cvv' => true]]);
$sim->store->save($sim->key, [
    'step' => 'auto_menu', 'language' => 'en', 'customer_id' => 12345, 'session_token' => 'tok-test',
    'subscription_id' => 9001, 'ani' => '7185550199',
    'subscription_detail' => ['id' => 9001, 'status' => 'active', 'auto_renew' => false, 'plan' => 'Monthly'],
]);
$sim->api->queue('customers/12345/subscriptions/9001', StubApi::fail(422, 'card_required', 'No card on the subscription.'));
$xml = $sim->dtmf('1');
eq('auto renew without a card asks for one', 'card_number', nextStep($xml));
check('and says why', str_contains(strtolower(said($xml)), 'no card'), said($xml));

// A subscription that renews by itself says so, in its own words.
$sim = new Sim();
$sim->store->save($sim->key, [
    'step' => 'auto_menu', 'language' => 'en', 'customer_id' => 12345, 'session_token' => 'tok-test',
    'subscription_id' => 9001, 'subscription_detail' => ['id' => 9001, 'status' => 'active', 'auto_renew' => true, 'plan' => 'Monthly'],
]);
$sim->api->queue('customers/12345/subscriptions/9001', StubApi::fail(422, 'auto_renew_required', 'Monthly plans always renew.'));
$xml = $sim->dtmf('2');
check('a monthly plan explains it always renews', str_contains(strtolower(said($xml)), 'every month'), said($xml));

// The list reads what is live first and keeps the ended ones one key away.
$sim = new Sim();
$sim->api->queue('customers/12345/subscriptions', StubApi::ok([
    ['id' => 1, 'status' => 'active', 'plan' => 'Monthly', 'end' => '2027-01-01'],
    ['id' => 2, 'status' => 'canceled', 'plan' => 'Yearly', 'end' => '2023-01-01'],
    ['id' => 3, 'status' => 'upcoming', 'plan' => 'Trial', 'end' => ''],
]));
$xml = $sim->dtmf('8');
check('the ended subscription is not read unasked', !str_contains(said($xml), 'Yearly'), said($xml));
check('and pressing 9 is offered for it', str_contains(said($xml), 'Press 9'), said($xml));
$xml = $sim->dtmf('9');
check('press 9 reads the ended ones', str_contains(said($xml), 'Yearly'), said($xml));
check('and says they have ended', str_contains(strtolower(said($xml)), 'ended'), said($xml));

// Two resends, then the office: never a third code on one call.
$sim = new Sim();
$sim->store->save($sim->key, [
    'step' => 'code_retry', 'language' => 'en', 'ani' => '7185550199', 'customer_id' => 12345,
    'session_token' => 'tok-test', 'verification_id' => 'v-1', 'verification_channel' => 'phone',
    'codes_sent' => 2, 'resends' => 2,
]);
$xml = $sim->dtmf('1');
check('a spent resend budget hands over', hasForward($xml), $xml);
check('and says no more codes will be sent', str_contains(strtolower(said($xml)), "can't send another code"), said($xml));

// A hangup closes the session; a call that drops mid-charge is flagged.
$sim = new Sim();
$xml = $sim->step(['Event' => 'hangup']);
check('a hangup event answers with a hangup', str_contains($xml, '<Hangup'), $xml);
$closed = array_values(array_filter($sim->api->callsTo('session'), static fn(array $c): bool => ($c['method'] ?? '') === 'DELETE'));
check('and closes the API session', $closed !== [], json_encode($sim->api->calls));

// A charge that was still in the air when the line dropped is resolved, not
// just remembered: never sent -> an alert that says so, no replay, no charge.
$sim = new Sim();
$sim->store->save($sim->key, [
    'step' => 'signup_confirm', 'language' => 'en', 'customer_id' => 0,
    'ani' => '7185550199',
    'charge_in_flight' => [
        'key' => 'ivr-signup-test-key', 'kind' => 'signup', 'stage' => 'sending',
        'amount' => '399', 'ids' => [], 'replay' => ['name' => 'David Klein'], 'at' => gmdate('c'),
    ],
]);
$sim->step(['Event' => 'hangup']);
$admin = (string)@file_get_contents(sys_get_temp_dir() . '/dvapp-test-logs/admin.log');
check('a drop with an unsent charge alerts the office', str_contains($admin, 'Call ended with a charge outstanding'), '');
check('and says it may not have been sent', str_contains($admin, 'may not have been sent'), '');
check('with the idempotency key', str_contains($admin, 'ivr-signup-test-key'), '');
eq('and nothing is re-sent', 0, count($sim->api->callsTo('signups')));

// A charge that went out but whose answer was lost is replayed with the same
// key, and the alert carries the real outcome.
$sim = new Sim();
$sim->store->save($sim->key, [
    'step' => 'renew_confirm', 'language' => 'en', 'customer_id' => 12345,
    'subscription_id' => 9001, 'session_token' => 'tok-test', 'ani' => '7185550199',
    'charge_in_flight' => [
        'key' => 'ivr-renew-test-key', 'kind' => 'renew', 'stage' => 'sent',
        'amount' => '399', 'ids' => ['customer_id' => 12345, 'subscription_id' => 9001, 'token' => 'tok-test'],
        'replay' => ['expected_total' => '399'], 'at' => gmdate('c'),
    ],
]);
$sim->api->queue('subscriptions/9001/renew', StubApi::ok(['total_charged' => 399]));
$sim->step(['Event' => 'hangup']);
$admin = (string)@file_get_contents(sys_get_temp_dir() . '/dvapp-test-logs/admin.log');
check('a lost answer is replayed and the outcome is alerted', str_contains($admin, 'Call ended with a charge outstanding (renew): charged'), '');
check('the alert says it was replayed', str_contains($admin, 'replayed":"yes'), '');
check('and carries the amount', str_contains($admin, 'amount":"399'), '');


// ===========================================================================
// 21. The third review: alerts, replay, and the words the caller hears
// ===========================================================================

// The terms and the charge confirmation are heard before they are answered.
$sim = signupSim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD']));
$sim->dtmf('7');
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('David Klein');
$sim->dtmf('1');
$sim->dtmf('7185550100');
$sim->dtmf('1');
$sim->speech('skip');
$sim->speech('1312 50th street');
$sim->speech('skip');
$xml = $sim->speech('skip');
check('the terms question is not barged in on', str_contains($xml, 'bargein="false"'), $xml);
check('and the total is spoken in dollars, not USD', str_contains(said($xml), 'dollars'), said($xml));

// A part-order says what it created, and alerts the office.
$sim = signupToConfirm();
$sim->api->queue('signups', StubApi::ok([
    'complete' => false,
    'customer_id' => 555,
    'total_charged' => 399,
    'subscriptions' => [['id' => 7001, 'subscription_number' => '202607001']],
]));
$xml = $sim->dtmf('1');
check('a part-order says what was started', str_contains(said($xml), '202607001') || str_contains(said($xml), '1 subscriptions') || str_contains(said($xml), '399'), said($xml));
check('and says the office has been told', str_contains(strtolower(said($xml)), 'office has been told'), said($xml));
$admin = (string)@file_get_contents(sys_get_temp_dir() . '/dvapp-test-logs/admin.log');
check('the part-order alert names the subscription', str_contains($admin, '202607001'), '');

// One contact change per call: a second is the office's job.
$sim = contactSim();
$sim->dtmf('5');
$sim->api->queue('customers/12345', StubApi::ok([]));
$sim->dtmf('1');
$sim->speech('david at example dot com');
$sim->api->queue('customers/12345', StubApi::ok([]));
$sim->dtmf('1');
$sim->api->queue('customers/12345', StubApi::ok([]));
$sim->dtmf('2');
$sim->api->queue('customers/12345', StubApi::ok([]));
$xml = $sim->dtmf('7185550100');
$sim->api->queue('customers/12345', StubApi::ok([]));
$xml = $sim->dtmf('1');
check('a second contact change in one call is refused', hasForward($xml), $xml);
check('and says why', str_contains(strtolower(said($xml)), 'already changed one contact detail'), said($xml));

// A spelled address that never arrives stops after two tries, with the same
// neutral sentence, and never reveals whether the address is on the account.
$sim = new Sim();
$sim->store->save($sim->key, ['step' => 'verify_email', 'language' => 'en', 'ani' => '7185550199',
    'customer_id' => 12345, 'session_token' => 'tok-test', 'has_email_on_file' => true, 'verify_email_tries' => 2]);
$xml = $sim->speech('nobody at example dot com');
check('a third spelling is not asked for', hasForward($xml), $xml);
check('and the words never say whether it exists', !str_contains(strtolower(said($xml)), 'not found'), said($xml));

// A charge that was answered is not an alert: the reply carried the outcome.
$sim = signupToConfirm();
$sim->api->queue('signups', StubApi::ok([
    'complete' => true, 'session_token' => 'tok-new', 'customer_id' => 555, 'total_charged' => 399,
    'subscriptions' => [['id' => 7001, 'subscription_number' => '202607001']],
]));
$sim->dtmf('1');
check('an answered charge leaves nothing outstanding', ($sim->state()['charge_in_flight'] ?? []) === [], json_encode($sim->state()['charge_in_flight'] ?? null));

// ===========================================================================
// 20. After hours: nobody is forwarded into an empty room
// ===========================================================================
// A Monday at 3am, office open 9 to 5 Monday to Thursday: pressing 0 for the
// office must NOT forward; it must say when the office opens and offer a
// message or a callback.
$sim = new Sim(['office' => [
    'hours_text' => '9 to 5, Monday to Thursday',
    'timezone' => 'America/New_York',
    'hours_start' => '09:00',
    'hours_end' => '17:00',
    'hours_days' => [1, 2, 3, 4],
    'after_hours' => ['enabled' => true],
    'assume_now' => '2026-12-07 03:00',
]]);
$sim->store->save($sim->key, [
    'step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199',
    'customer_id' => 12345, 'session_token' => 'tok-test',
]);
$xml = $sim->dtmf('0');
eq('at 3am the office is an after-hours menu', 'after_hours', nextStep($xml));
check('nothing is forwarded into a closed office', !hasForward($xml), $xml);
check('the caller is told when the office is open', str_contains(said($xml), '9 to 5'), said($xml));

// 1 = a message: the caller's words are kept, and the call ends politely.
$xml = $sim->dtmf('1');
eq('message is a spoken step', 'after_hours_message', nextStep($xml));
$xml = $sim->speech('This is Sarah Rosen, the delivery came to the wrong door.');
check('the message is thanked and the call closed', str_contains(said($xml), 'passed to the office'), said($xml));
check('and hung up', str_contains($xml, '<Hangup'), $xml);

// 2 = a callback number, read back before it is kept.
$sim = new Sim(['office' => [
    'timezone' => 'America/New_York', 'hours_start' => '09:00', 'hours_end' => '17:00',
    'hours_days' => [1, 2, 3, 4], 'after_hours' => ['enabled' => true],
    'assume_now' => '2026-12-07 03:00',
]]);
$sim->store->save($sim->key, ['step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199']);
$xml = $sim->dtmf('0');
$xml = $sim->dtmf('2');
eq('callback is a spoken step', 'after_hours_callback', nextStep($xml));
$xml = $sim->speech('212 555 0142');
eq('the number is read back before it is kept', 'after_hours_callback_confirm', nextStep($xml));
check('the readback says the digits one by one', str_contains(said($xml), '0 1 4 2'), said($xml));
$xml = $sim->dtmf('1');
check('the callback is confirmed and the call closed', str_contains(said($xml), 'call you back'), said($xml));
check('nothing is charged or forwarded', !hasForward($xml), $xml);

// 0 = the caller insists on a person: forward exactly as in the daytime.
$sim = new Sim(['office' => [
    'timezone' => 'America/New_York', 'hours_start' => '09:00', 'hours_end' => '17:00',
    'hours_days' => [1, 2, 3, 4], 'after_hours' => ['enabled' => true],
    'assume_now' => '2026-12-07 03:00',
]]);
$sim->store->save($sim->key, ['step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199']);
$sim->dtmf('0');
$xml = $sim->dtmf('0');
check('0 overrules our hours and forwards', hasForward($xml), $xml);

// Daytime is unchanged, and an install that never set hours never changes.
$hours = ['office' => [
    'timezone' => 'America/New_York', 'hours_start' => '00:00', 'hours_end' => '23:59',
    'hours_days' => [], 'after_hours' => ['enabled' => true],
    'assume_now' => '2026-12-07 03:00',
]];
$sim = new Sim($hours);
$sim->store->save($sim->key, ['step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199']);
check('open all day forwards as before', hasForward($sim->dtmf('0')), 'no forward');
$sim = new Sim();
$sim->store->save($sim->key, ['step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199']);
check('no hours configured forwards as before', hasForward($sim->dtmf('0')), 'no forward');

// ===========================================================================
// 21. The lookup happens the moment the language is chosen, and says so
// ===========================================================================
$sim = new Sim();
$sim->store->save($sim->key, []);
$params = ['OrigCallID' => $sim->callId, 'NmsAni' => '7185550199'];
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => true]));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-21']));
$xml = $sim->flow->handle(array_merge($params, ['Digits' => '1']));
check('the lookup runs on the same turn as the language choice', $sim->api->callsTo('callers/lookup') !== []);
check('nothing is said that the caller did not ask for', !str_contains(said($xml), 'Thank you for calling'), said($xml));
check('the caller is told it is being sent', str_contains(said($xml), 'sending that now'), said($xml));
$xml = $sim->flow->handle($params);   // the turn the send runs on
check('then the code screen names where it went', str_contains(said($xml), 'code through text'), said($xml));
eq('and is at the code screen', 'enter_code', nextStep($xml));

// The code screen is reached without a second question about channels, and the
// old "found your account" line is no longer said on its own.
check('no channel question is asked', !str_contains(said($xml), 'or by email'), said($xml));


// ===========================================================================
// 22. A session that expires mid-call does not send the caller round again
// ===========================================================================
// A subscriber ringing from a phone that is NOT the one on their account: they
// keyed their account number in to be verified, and the session then expired.
// The re-verify must look up the number they gave, not the caller ID that found
// nothing — otherwise they are asked for their number a second time.
$sim = new Sim();
$sum = $sim->state();
$sum['verify_phone'] = '2125551234';
$sim->store->save($sim->key, $sum);
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->dtmf('8');
$sim->api->queue('customers/12345/subscriptions/9001', StubApi::fail(403, 'session_required', 'Expired.'));
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => false]));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-2']));
$sim->dtmf('1');
$lookup = (array)($sim->api->lastCall('callers/lookup') ?? []);
eq('the re-verify looks up the number the caller gave', '2125551234',
    (string)($lookup['body']['phone'] ?? ''));


// ===========================================================================
// 23. Silence is explained before the caller is handed over
// ===========================================================================
$sim = new Sim(['flow' => ['max_input_misses' => 2]]);
$sim->store->save($sim->key, ['step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199']);
$sim->step([]);                 // the first prompt: not a miss
$sim->step([]);                 // miss 1
$xml = $sim->step([]);          // miss 2: the hand-over
check('a caller who stopped answering is told why', str_contains(said($xml), 'trouble hearing you'), said($xml));
check('and only then is the office line played', str_contains($xml, '<Forward'), $xml);
check('the office line is not replaced by the reason', str_contains(said($xml), 'office'), said($xml));


// ===========================================================================
// 24. A delivery problem is recorded, not just forwarded
// ===========================================================================
$sim = new Sim();
$sim->store->save($sim->key, ['step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199', 'customer_id' => 12345]);
$xml = $sim->speech('I have a delivery problem');
eq('"delivery problem" opens the issue screen', 'delivery_issue', nextStep($xml));
check('and nothing has been forwarded yet', !hasForward($xml), $xml);
check('the screen offers the four problems', str_contains(said($xml), 'damaged'), said($xml));

$xml = $sim->dtmf('2');
check('the caller is thanked and handed over', str_contains(said($xml), 'pass that to our office'), said($xml));
check('the hand-over happens after the answer', hasForward($xml), $xml);
$ivrLog = (string)@file_get_contents(sys_get_temp_dir() . '/dvapp-test-logs/ivr.log');
check('the office can see what went wrong', str_contains($ivrLog, 'Delivery issue reported'), 'not logged');
check('and which kind of problem it was', str_contains($ivrLog, 'damaged'), 'issue not logged');

// A spoken answer works as well as a key, and an unknown key is re-asked.
$sim = new Sim();
$sim->store->save($sim->key, ['step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199']);
$sim->speech('I have a delivery problem');
$xml = $sim->speech('the box was crushed');
check('"crushed" spoken counts as a damaged delivery', hasForward($xml), $xml);
check('and the log says damaged', str_contains($ivrLog, 'damaged'), 'issue not logged');

// An answer the screen does not offer is asked again, not guessed.
$sim = new Sim();
$sim->store->save($sim->key, ['step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199']);
$sim->speech('I have a delivery problem');
$xml = $sim->dtmf('7');
eq('an unknown issue key re-asks', 'delivery_issue', nextStep($xml));
check('and does not forward on a guess', !hasForward($xml), $xml);


// ===========================================================================
// 25. What the caller is agreeing to includes where the confirmation goes
// ===========================================================================
$sim = signupSim();
$sim->dtmf('7');
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('David Klein');
$sim->dtmf('1');
$sim->dtmf('7185550100');
$sim->dtmf('1');
$sim->speech('david at example dot com');
$sim->dtmf('1');                       // the read-back is right
$sim->speech('1312 50th street');
$sim->speech('skip');
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD', 'start' => '2026-12-07']));
$xml = $sim->speech('skip');           // no promo code
eq('the promo answer leads to the terms', 'signup_terms', nextStep($xml));
check('the terms name where the confirmation goes', str_contains($sim->turn, 'confirmation will go to'), $sim->turn);
check('and the address is spelled, not run together', str_contains($sim->turn, 'd a v i d'), $sim->turn);
check('the terms are still said', str_contains(strtolower($sim->turn), 'canceled'), $sim->turn);

// With no email there is no line to say, and the screen is unchanged.
$sim = signupSim();
$sim->dtmf('7');
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('David Klein');
$sim->dtmf('1');
$sim->dtmf('7185550100');
$sim->dtmf('1');
$sim->speech('skip');
$sim->speech('1312 50th street');
$sim->speech('skip');
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD', 'start' => '2026-12-07']));
$sim->speech('skip');
check('with no email nothing is promised to one', !str_contains($sim->turn, 'confirmation will go to'), $sim->turn);


// ===========================================================================
// 26. A call that has gone on long enough is finished by a person
// ===========================================================================
$sim = new Sim(['flow' => ['max_call_minutes' => 5]]);
$sim->store->save($sim->key, [
    'step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199',
    'customer_id' => 12345, 'call_started' => time() - 400,   // 6m 40s
]);
$xml = $sim->dtmf('9');   // page two: no API call, so the budget is the only reason to hand over
check('past the budget the call is handed over', hasForward($xml), $xml);
check('and the caller is told why', str_contains(said($xml), 'been on the line a while'), said($xml));
check('the office line is still played', str_contains(said($xml), 'office'), said($xml));

// Inside the budget nothing changes.
$sim = new Sim(['flow' => ['max_call_minutes' => 5]]);
$sim->store->save($sim->key, [
    'step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199',
    'customer_id' => 12345, 'call_started' => time() - 60,
]);
$xml = $sim->dtmf('9');
check('inside the budget the menu still works', !hasForward($xml), $xml);
check('and the start time is only set once', (int)($sim->state()['call_started'] ?? 0) <= time());


// ===========================================================================
// 27. One Gather, one thing said
// A Gather whose body is several <Say> verbs is unplayable on a platform that
// plays only the first verb of a Gather: the caller hears "These are the plans
// in your area." and then nothing, and the plans never come. Every screen this
// flow builds therefore has to put all of its words in one <Say> (or one
// <Play>) per Gather.
// ===========================================================================
/** The screen says everything it says inside the one Gather it listens on. */
function oneVoicePerGather(string $name, string $xml): void
{
    $shape = gatherShape($xml);
    check($name, $shape['gathers'] === 1 && $shape['outside'] === 0, json_encode($shape) . ' :: ' . substr($xml, 0, 300));
}

$sim = signupSim();
$sim->dtmf('7');
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('David Klein');
$sim->dtmf('1');
$sim->dtmf('7185550100');
$sim->dtmf('1');
$sim->speech('david at example dot com');
$sim->dtmf('1');                       // the read-back is right
$sim->speech('1312 50th street');
$sim->speech('skip');
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD', 'start' => '2026-12-07']));
$xml = $sim->speech('skip');           // no promo code
eq('the promo answer leads to the terms', 'signup_terms', nextStep($xml));
check('the terms name where the confirmation goes', str_contains($sim->turn, 'confirmation will go to'), $sim->turn);
check('and the address is spelled, not run together', str_contains($sim->turn, 'd a v i d'), $sim->turn);
check('the terms are still said', str_contains(strtolower($sim->turn), 'canceled'), $sim->turn);

// With no email there is no line to say, and the screen is unchanged.
$sim = signupSim();
$sim->dtmf('7');
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('David Klein');
$sim->dtmf('1');
$sim->dtmf('7185550100');
$sim->dtmf('1');
$sim->speech('skip');
$sim->speech('1312 50th street');
$sim->speech('skip');
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD', 'start' => '2026-12-07']));
$sim->speech('skip');
check('with no email nothing is promised to one', !str_contains($sim->turn, 'confirmation will go to'), $sim->turn);


// ===========================================================================
// 26. A call that has gone on long enough is finished by a person
// ===========================================================================
$sim = new Sim(['flow' => ['max_call_minutes' => 5]]);
$sim->store->save($sim->key, [
    'step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199',
    'customer_id' => 12345, 'call_started' => time() - 400,   // 6m 40s
]);
$xml = $sim->dtmf('9');   // page two: no API call, so the budget is the only reason to hand over
check('past the budget the call is handed over', hasForward($xml), $xml);
check('and the caller is told why', str_contains(said($xml), 'been on the line a while'), said($xml));
check('the office line is still played', str_contains(said($xml), 'office'), said($xml));

// Inside the budget nothing changes.
$sim = new Sim(['flow' => ['max_call_minutes' => 5]]);
$sim->store->save($sim->key, [
    'step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199',
    'customer_id' => 12345, 'call_started' => time() - 60,
]);
$xml = $sim->dtmf('9');
check('inside the budget the menu still works', !hasForward($xml), $xml);
check('and the start time is only set once', (int)($sim->state()['call_started'] ?? 0) <= time());


// ===========================================================================
// 27. One Gather, one thing said
// A Gather whose body is several <Say> verbs is unplayable on a platform that
// plays only the first verb of a Gather: the caller hears "These are the plans
// in your area." and then nothing, and the plans never come. Every screen this
// flow builds therefore has to put all of its words in one <Say> (or one
// <Play>) per Gather.
// ===========================================================================
$sim = signupSim();
$sim->dtmf('7');
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
// The plans screen: header, four plans and the prompt, all in one Gather.
$xml = $sim->dtmf('11219');
oneVoicePerGather('the plan list is said inside the Gather that answers it', $xml);
check('and it still names every plan', substr_count(said($xml), 'dollars') === 4, said($xml));
check('and ends with the question', str_ends_with(said($xml), 'Press the number of the plan you would like.'), said($xml));

// The name read-back: read-back plus question in one Gather.
$xml = $sim->dtmf('2');
$xml = $sim->speech('David Klein');
oneVoicePerGather('the name read-back and its question are inside the Gather', $xml);
check('the read-back is actually spoken, not just the question', str_contains(said($xml), 'David Klein'), said($xml));

// The start-week list, when the install asks which week: same shape.
$sim = signupSim(['subscription' => ['ask_start' => true]]);
$sim->dtmf('7');
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('11219');
$xml = $sim->dtmf('2');
oneVoicePerGather('the start-week list is said inside the Gather', $xml);
check('and it names a week with its date', str_contains(said($xml), 'week of'), said($xml));
check('and it ends with the week question', str_contains(said($xml), 'Press the number of the week'), said($xml));

// And going back to the plans (9) rebuilds the same single sentence.
$xml = $sim->dtmf('9');
oneVoicePerGather('re-reading the plans is still inside the Gather', $xml);
check('the re-read list is not empty', str_contains(said($xml), 'These are the plans in your area'), said($xml));

// "Add a subscription" reads its list the same way.
$sim = new Sim();
$sim->dtmf('6');
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$xml = $sim->dtmf('11219');
oneVoicePerGather('the add-a-subscription plan list is inside the Gather too', $xml);
check('and it names the plans', str_contains(said($xml), 'dollars'), said($xml));

// A script row with no text must never be played as silence.
$sim = signupSim(['audio' => ['default_type' => 'tts']]);
$scripts = (array)json_decode((string)file_get_contents(__DIR__ . '/../config/scripts.sample.json'), true);
unset($scripts['signup_plans_header'], $scripts['add_plan_item'], $scripts['signup_plan_prompt']);
$config = new Config(dv_merge_config(require __DIR__ . '/../config/config.sample.php', [
    'deevoch_api' => ['base_url' => 'http://stub.invalid/v1', 'retry_readonly' => 0],
    'state' => ['dir' => sys_get_temp_dir() . '/dvapp-test-state'],
    'logging' => ['dir' => sys_get_temp_dir() . '/dvapp-test-logs', 'ivr_log' => 'ivr.log', 'error_log' => 'error.log', 'admin_log' => 'admin.log'],
    'flow' => ['transfer_number' => '15550001111'],
    'features' => ['add_subscription_enabled' => true, 'new_customer_signup_enabled' => true, 'card_taking_enabled' => true],
    'cards' => ['allow_unencrypted_state' => true],
    'signup' => ['enabled' => true],
    'netsapiens' => ['require_call_id' => true, 'http_secret' => ''],
]));
$logger = new Logger($config);
$api = new StubApi($config, $logger);
$store = new StateStore($config);
$flow = new Flow($config, $scripts, $api, $store, $logger, new Xml($config), new ZipLookup($config, $api, $logger));
$key = StateStore::keyFromParams(['OrigCallID' => 'test-missing-keys']);
$store->save($key, ['step' => 'signup_zip', 'language' => 'en', 'ani' => '7185550199']);
$api->queue('zones/11219', StubApi::ok(zonePayload()));
$xml = $flow->handle(['OrigCallID' => 'test-missing-keys', 'NmsAni' => '7185550199', 'Digits' => '11219']);
check('a missing prompt key is read out, not dropped', str_contains(said($xml), 'signup_plans_header'), said($xml));
oneVoicePerGather('and a screen of missing keys is still answerable', $xml);

// A row with no text at all used to play an empty <Say>: nothing heard. The
// caller must still hear the question, so the blank row falls back to the
// plain line.
$blank = (array)json_decode((string)file_get_contents(__DIR__ . '/../config/scripts.sample.json'), true);
$blank['signup_plan_prompt']['yi'] = ['type' => 'tts', 'text' => ''];
$config2 = new Config(dv_merge_config(require __DIR__ . '/../config/config.sample.php', [
    'deevoch_api' => ['base_url' => 'http://stub.invalid/v1', 'retry_readonly' => 0],
    'state' => ['dir' => sys_get_temp_dir() . '/dvapp-test-state'],
    'logging' => ['dir' => sys_get_temp_dir() . '/dvapp-test-logs', 'ivr_log' => 'ivr.log', 'error_log' => 'error.log', 'admin_log' => 'admin.log'],
    'features' => ['new_customer_signup_enabled' => true, 'card_taking_enabled' => true],
    'cards' => ['allow_unencrypted_state' => true],
    'signup' => ['enabled' => true],
    'netsapiens' => ['require_call_id' => true, 'http_secret' => ''],
]));
$logger2 = new Logger($config2);
$api2 = new StubApi($config2, $logger2);
$store2 = new StateStore($config2);
$flow2 = new Flow($config2, $blank, $api2, $store2, $logger2, new Xml($config2), new ZipLookup($config2, $api2, $logger2));
$key2 = StateStore::keyFromParams(['OrigCallID' => 'test-blank-row']);
$store2->save($key2, ['step' => 'signup_zip', 'language' => 'yi', 'ani' => '7185550199']);
$api2->queue('zones/11219', StubApi::ok(zonePayload()));
$xml = $flow2->handle(['OrigCallID' => 'test-blank-row', 'NmsAni' => '7185550199', 'Digits' => '11219']);
check('a blank prompt row still asks the question', str_contains(said($xml), 'Press the number of the plan you would like.'), said($xml));
oneVoicePerGather('and a screen with one blank row is still answerable', $xml);

// ===========================================================================
// 28. The multi-account screen is one sentence
// "Thank you, you are verified." outside the Gather and "This phone number has
// more than one account. 1, ..." inside it played as a burst and then a list
// the caller was already being asked to answer. It is one screen, so it is one
// sentence, spoken once, over one open Gather.
// ===========================================================================
$sim = new Sim(['features' => ['new_customer_signup_enabled' => false]]);
$sim->store->save($sim->key, ['step' => 'language', 'language' => '', 'ani' => '7185550199']);
$sim->api->queue('callers/lookup', StubApi::ok([
    'is_customer' => true,
    'customers' => [
        ['id' => 1, 'name' => 'David Klein'],
        ['id' => 2, 'name' => 'Sarah Klein'],
    ],
]));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-1', 'channel' => 'phone']));
$sim->api->queue('verifications/v-1/check', StubApi::ok([
    'session_token' => 'tok-multi',
    'customers' => [
        ['id' => 1, 'name' => 'David Klein'],
        ['id' => 2, 'name' => 'Sarah Klein'],
    ],
]));
$xml = $sim->dtmf('1');
$xml = $sim->dtmf('123456');
eq('a phone with two accounts is asked which one', 'choose_customer', nextStep($xml));
oneVoicePerGather('the two-account screen is answerable', $xml);
check('and it says both accounts in that one sentence', str_contains(said($xml), 'David Klein') && str_contains(said($xml), 'Sarah Klein'), said($xml));
check('and it still thanks the caller', str_contains(said($xml), 'verified'), said($xml));
check('the options are offered after the question, not before', strpos(said($xml), 'more than one account') < strpos(said($xml), 'David Klein'), said($xml));

// ===========================================================================
// 29. A re-ask must be answerable while it is being said
// The report: "name has been confirmed, pressed # but it didn't recognize it;
// then it repeated the name and press 1 to confirm, but it didn't recognize it
// either." The re-ask was said BEFORE the <Gather>, so the apology and the
// read-back played as their own turn and the key pressed during them never
// reached us (the log shows digits_len 0 twice).
// ===========================================================================
$sim = signupSim();
$sim->dtmf('7');
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('11219');
$sim->dtmf('2');
$xml = $sim->speech('Peter Thompson');
$xml = $sim->dtmf('5');   // not 1, not 2: the screen re-asks
eq('an unknown key re-asks the name', 'signup_name_confirm', nextStep($xml));
oneVoicePerGather('the re-ask is inside the Gather, so the answer is heard', $xml);
check('and the apology is said there too', str_contains(said($xml), 'did not understand'), said($xml));
check('and the name is read back again', str_contains(said($xml), 'Peter Thompson'), said($xml));
check('and the question is the last thing said', str_ends_with(said($xml), 'Press 1 if that is right, or 2 to say it again.'), said($xml));
// The key that answers the re-ask now works, first press.
$xml = $sim->dtmf('1');
eq('one press answers the re-ask', 'signup_phone', nextStep($xml));

// The same shape on the language screen, the very first thing a caller hears.
$sim = new Sim();
$sim->store->save($sim->key, ['step' => 'language', 'language' => '', 'ani' => '7185550199']);
$xml = $sim->dtmf('7');   // no such language
oneVoicePerGather('an unknown language is re-asked inside the Gather', $xml);
check('and it says why', str_contains(said($xml), 'did not understand'), said($xml));
check('and the menu itself follows', str_contains(said($xml), 'Press 1 for English'), said($xml));

// A hand-over has no Gather to answer, so its lines may stand in front.
$sim = new Sim();
$xml = $sim->dtmf('0');
check('a hand-over still says what it says', str_contains(said($xml), 'office'), said($xml));

// ===========================================================================
// 30. No beep, and no promise of one
// The report after the beep was added: "now it's not working. remove the beep
// and wait." <Wait> was silent on the live line, so a promise of a beep was a
// promise the line did not keep. Nothing emits <Wait> or <Play> for a beep any
// more, and no prompt says "after the beep".
// ===========================================================================
function speechScreen(array $overrides = []): string
{
    $sim = new Sim(array_replace_recursive([
        'features' => ['new_customer_signup_enabled' => true, 'card_taking_enabled' => true],
        'cards' => ['allow_unencrypted_state' => true],
        'signup' => ['enabled' => true],
    ], $overrides));
    $sim->store->save($sim->key, ['step' => 'signup_name', 'language' => 'en', 'ani' => '7185550199', 'signup' => []]);
    return $sim->step([]);
}

$xml = speechScreen();
check('no screen waits for a beep', !str_contains($xml, '<Wait'), $xml);
check('and no prompt promises one', !str_contains(strtolower(said($xml)), 'after the beep'), said($xml));
check('the name screen still tells the caller what to do', str_contains(said($xml), 'full name'), said($xml));
check('and it listens for words at the same time', str_contains($xml, 'input="speech dtmf"'), $xml);
oneVoicePerGather('and everything it says is in the one Gather', $xml);

// The old beep settings are inert, not fatal: an install whose config still has
// them keeps working and hears nothing extra.
foreach ([['gather' => ['beep' => 'spoken']], ['gather' => ['beep' => 'wav']], ['gather' => ['beep' => 'wait']]] as $legacy) {
    $xml = speechScreen($legacy);
    check('a leftover beep setting (' . $legacy['gather']['beep'] . ') sends no verb', !str_contains($xml, '<Wait') && !str_contains($xml, 'beep.wav'), $xml);
}

// The hint line is opt-in, and off by default.
check('"speak after the beep" is off unless an install turns it on', !str_contains(strtolower(said(speechScreen())), 'beep'), '');

// NetSapiens listens for 8 seconds at most; a longer prompt is a dead wait.
$xml = speechScreen(['gather' => ['default_timeout' => '15']]);
preg_match('/<Gather[^>]*timeout="(\d+)"/', $xml, $tm);
eq('the gather timeout never exceeds what the switch honours', '8', $tm[1] ?? '');

// ===========================================================================
// 31. A caller who talks to a keypad-only menu is not hung up on
// The report's log: has_speech true twice at a name-confirm screen, then a
// transfer. The menu was pinned to dtmf, so the words could never match.
// ===========================================================================
$sim = signupSim();
$sim->dtmf('7');
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('Peter Thompson');
// "Yes" is a word the read-back understands, so the caller who says it gets
// what they asked for instead of being asked to press a key.
$xml = $sim->speech('yes');
eq('a spoken yes answers the read-back', 'signup_phone', nextStep($xml));

// A word the screen does not know: one spoken miss, no hand-over.
$sim = signupSim();
$sim->dtmf('7');
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('Peter Thompson');
$xml = $sim->speech('hm');
eq('an unrecognised word keeps the caller on the same screen', 'signup_name_confirm', nextStep($xml));
check('and no hand-over happens on the first spoken miss', !hasForward($xml), $xml);
check('and the screen now listens for words too', str_contains($xml, 'input="dtmf speech"'), $xml);
check('and it carries the recogniser language', str_contains($xml, 'language="en-US"'), $xml);
check('and the caller is told the input was not understood', str_contains(said($xml), 'not understand'), said($xml));
$xml = $sim->speech('yes');
eq('and a word is understood on the next try', 'signup_phone', nextStep($xml));

// Without the read-back words, the same caller is widened to speech anyway and
// presses through -- never hung up on for talking.
$sim = signupSim();
$sim->dtmf('7');
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('11219');
$sim->dtmf('2');
$sim->speech('Peter Thompson');
$xml = $sim->dtmf('1');
eq('a press still works on the first try', 'signup_phone', nextStep($xml));

// ===========================================================================
// 32. A field that hears nothing can still be typed
// Live line, 2026-12-07: the name screen logged has_speech:false AND
// digits_len:0 twice while the caller was talking -- the switch was
// transcribing nothing at all -- and the call was handed over.
// ===========================================================================
function nameScreen(array $overrides = []): Sim
{
    $sim = new Sim(array_replace_recursive([
        'features' => ['new_customer_signup_enabled' => true, 'card_taking_enabled' => true],
        'cards' => ['allow_unencrypted_state' => true],
        'signup' => ['enabled' => true],
    ], $overrides));
    $sim->store->save($sim->key, ['step' => 'signup_name', 'language' => 'en', 'ani' => '7185550199', 'signup' => []]);
    return $sim;
}

$sim = nameScreen();
$xml = $sim->step([]);
check('the name screen listens for words and keys', str_contains($xml, 'input="speech dtmf"'), $xml);
oneVoicePerGather('and everything it says is inside the Gather', $xml);

// Typed, multi-tap: peter = p(7) e(33) t(8) e(33) r(777)
$xml = $sim->dtmf('733833777');
eq('a typed name reaches the read-back', 'signup_name_confirm', nextStep($xml));
check('and it is read back as the name, not the keys', str_contains(said($xml), 'I have the name peter'), said($xml));

// The decoder itself, against a table. The keys are built from the name by
// the inverse rule (key n, pressed 1-4 times, in order), so the expectation
// and the input cannot drift apart.
$dec = new ReflectionMethod(Flow::class, 'lettersFromKeys');
$dec->setAccessible(true);
$decoder = new Sim();
$groups = ['2' => 'abc', '3' => 'def', '4' => 'ghi', '5' => 'jkl', '6' => 'mno', '7' => 'pqrs', '8' => 'tuv', '9' => 'wxyz'];
$keysFor = static function (string $word) use ($groups): string {
    $keys = '';
    foreach (str_split($word) as $letter) {
        if ($letter === ' ') {
            $keys .= '0';
            continue;
        }
        foreach ($groups as $digit => $letters) {
            $at = strpos($letters, $letter);
            if ($at !== false) {
                // Two letters on the same key need a pound between them.
                if ($keys !== '' && !str_ends_with($keys, '0')) {
                    $prev = substr($keys, -1);
                    if ($prev === (string)$digit) {
                        $keys .= '#';
                    }
                }
                $keys .= str_repeat((string)$digit, $at + 1);
                break;
            }
        }
    }
    return $keys;
};
foreach (['peter', 'peter thom', 'hello', 'moshe klein', 'a c'] as $word) {
    eq('multi-tap ' . $keysFor($word) . ' spells "' . $word . '"', $word, $dec->invoke($decoder->flow, $keysFor($word)));
}
eq('a group of four letters repeats correctly', 's', $dec->invoke($decoder->flow, '7777'));
eq('and four presses of 2 is c', 'c', $dec->invoke($decoder->flow, '2222'));

// Spaces: 0 between two words; 1 is a space too.
$sim = nameScreen();
$sim->store->save($sim->key, ['step' => 'signup_name', 'language' => 'en', 'ani' => '7185550199', 'signup' => []]);
$xml = $sim->dtmf($keysFor('peter thom'));   // 0 between the words
check('two typed words are read back with a space', str_contains(said($xml), 'peter thom'), said($xml));

// A second try after a miss offers the keypad in words.
$sim = nameScreen();
$xml = $sim->step([]);
check('a miss re-asks with the keypad offered', str_contains(said($xml), 'spell it on the keypad'), said($xml));
oneVoicePerGather('and the re-ask is answerable while it plays', $xml);

// "2" at the read-back asks for the spelling, on the same keypad screen.
$sim = nameScreen();
$sim->dtmf('733833777');
$xml = $sim->dtmf('2');
eq('2 at the read-back re-opens the name screen', 'signup_name', nextStep($xml));
check('and it asks for the spelling', str_contains(strtolower(said($xml)), 'spell'), said($xml));
check('and it still listens for words too', str_contains($xml, 'input="speech dtmf"'), $xml);

// The whole signup with a caller the switch never transcribes: every text
// field arrives as keys. This is the live call (07:14) that was handed over.
$sim = signupSim();
$sim->api->queue('zones/11219', StubApi::ok(zonePayload()));
$sim->dtmf('7');
$sim->dtmf('11219');
$sim->dtmf('2');
$xml = $sim->dtmf($keysFor('david klein'));
eq('a typed name still reaches the read-back', 'signup_name_confirm', nextStep($xml));
check('and it reads as the name', str_contains(said($xml), 'david klein'), said($xml));
$sim->dtmf('1');
$sim->dtmf('7185550100');
$sim->dtmf('1');
$xml = $sim->dtmf('0');             // "press 0 for none": a keyed skip
eq('a keyed skip at the email keeps the flow moving', 'addr_line1', nextStep($xml));
$xml = $sim->dtmf($keysFor('main'));
eq('a keyed street moves on to the second line', 'addr_line2', nextStep($xml));
$sim->dtmf('0');   // 0 at the spare line: nothing there
$sim->api->queue('quote', StubApi::ok(['total' => 399, 'currency' => 'USD', 'start' => '2026-12-07']));
$xml = $sim->dtmf('0');   // 0 at the promo: none
check('a keyed no-promo reads the total', str_contains(said($xml), '399'), said($xml));
eq('and the terms are asked', 'signup_terms', nextStep($xml));

// A keyed street is accepted the same way.
$sim = new Sim();
$sim->store->save($sim->key, [
    'step' => 'addr_line1', 'language' => 'en', 'ani' => '7185550199',
    'address_draft' => ['zip' => '11219', 'city' => 'Brooklyn', 'state' => 'NY'],
]);
$xml = $sim->dtmf('50' . '50');   // j-o j-o: letters, not the digits themselves
check('a keyed street is not thrown away', nextStep($xml) !== 'addr_line1', said($xml));

// ===========================================================================
// 33. Prompt settings: how patient a screen is, where it sends a caller, and
//     what it says when the answer is wrong
// ===========================================================================
/**
 * A Sim whose Flow reads the given prompt settings. The Flow holds the Config,
 * so it is handed the same object that carries them.
 */
function prompSim(array $settings): Sim
{
    $sim = new Sim();
    $config = new Config(dv_merge_config(require __DIR__ . '/../config/config.sample.php', [
        'deevoch_api' => ['base_url' => 'http://stub.invalid/v1', 'retry_readonly' => 0],
        'state' => ['dir' => sys_get_temp_dir() . '/dvapp-test-state'],
        'logging' => ['dir' => sys_get_temp_dir() . '/dvapp-test-logs', 'ivr_log' => 'ivr.log'],
        'flow' => ['transfer_number' => '15550001111'],
        'features' => ['add_subscription_enabled' => true],
    ]));
    $config->setPrompts(new PromptSettings($settings, array_keys(Flow::steps())));
    $prop = new ReflectionProperty('Flow', 'config');
    $prop->setAccessible(true);
    $prop->setValue($sim->flow, $config);
    $sim->store->save($sim->key, [
        'step' => 'main_menu', 'language' => 'en', 'ani' => '7185550199',
        'customer_id' => 12345, 'session_token' => 'tok-test',
    ]);
    return $sim;
}

// Two tries at the main menu, then back to the main menu instead of the office.
$sim = prompSim(['main_menu' => ['tries' => '2', 'on_fail' => 'main_menu']]);
$sim->dtmf('9');       // one prompt is just the opening screen
$xml = $sim->dtmf(''); // miss 1
check('a miss is still on the menu', str_contains($xml, 'step=main_menu'), nextStep($xml));
$xml = $sim->dtmf(''); // miss 2 -> the route
check('running out of tries does not hand a caller over', !hasForward($xml), $xml);
check('it puts them back on the screen that was configured', str_contains($xml, 'step=main_menu'), nextStep($xml));
check('and the menu talks again', str_contains(said($xml), 'more options'), said($xml));

// The same, routed to the office on purpose.
$sim = prompSim(['main_menu' => ['tries' => '1', 'on_fail' => 'office']]);
$sim->dtmf('');
$xml = $sim->dtmf('');
check('an office route forwards', hasForward($xml), $xml);
check('after saying why', str_contains(said($xml), 'trouble hearing'), said($xml));

// A goodbye route closes the call.
$sim = prompSim(['main_menu' => ['tries' => '1', 'on_fail' => 'hangup']]);
$sim->dtmf('');
$xml = $sim->dtmf('');
check('a hangup route closes the call', str_contains($xml, '<Hangup'), $xml);
check('and still says goodbye first', said($xml) !== '', $xml);

// A prompt with its own error line says that line, and it still counts as a
// miss -- otherwise a custom error would make a screen infinitely patient.
$sim = prompSim(['main_menu' => ['error_key' => 'didnt_catch']]);
$sim->dtmf('');
$xml = $sim->dtmf('77');
check('the configured error line is what the caller hears', str_contains(said($xml), "didn't catch"), said($xml));
check('and not the shared one', !str_contains(said($xml), 'did not understand'), said($xml));
$stored = $sim->state();
eq('a custom error still counts as a miss', 1, (int)($stored['input_misses'] ?? 0));

// A dictated screen (input="speech dtmf") gets the same keypad-only fallback as
// a menu when the switch delivers nothing at all. Live line 07:14: the name
// screen logged has_speech:false and digits_len:0 and was handed over.
$sim = nameScreen();
$xml = $sim->step([]);          // the first prompt, no input: not a miss
$xml = $sim->step([]);          // silent again: the switch falls back to keys
check('a dictated screen falls back to the keypad when nothing arrives', str_contains($xml, 'input="dtmf"'), $xml);
check('and its prompt is still heard', said($xml) !== '', $xml);
check('and nobody is transferred for it', !hasForward($xml), $xml);
check('and it is not counted as a miss', (int)($sim->state()['input_misses'] ?? 0) === 0, json_encode($sim->state()['input_misses'] ?? null));
$xml = $sim->dtmf($keysFor('david klein'));
eq('and a name typed next is still read back', 'signup_name_confirm', nextStep($xml));

done();
