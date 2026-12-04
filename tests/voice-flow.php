<?php
declare(strict_types=1);

require_once __DIR__ . '/harness.php';

// ===========================================================================
// 1. The greeting, in the caller's language, after the language menu
// ===========================================================================
$sim = new Sim();
$sim->store->save($sim->key, []); // a brand-new call: nothing but the language menu
$xml = $sim->step([]);
eq('a new call starts on the language menu', 'language', nextStep($xml));
check('the language menu comes first', str_contains(said($xml), 'Press 1 for English'), said($xml));

$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => true]));
$xml = $sim->dtmf('1');
$words = said($xml);
check('the greeting is the spec sentence', str_contains($words, 'Thank you for calling Dee Voch'), $words);
check('the greeting offers both jobs', str_contains($words, 'sign you up'), $words);
check('the greeting asks one question', substr_count($words, '?') === 1, $words);
check('the lookup is posted with the caller ID', $sim->api->callsTo('callers/lookup') !== []);
check('the account is verified next', str_contains($words, 'verify'), $words);
eq('a known caller chooses a code channel', 'verify_channel', nextStep($xml));

// One question per turn: the greeting asks once, and the screen that follows
// asks once more — never two answerable questions in the same breath.
check('the opening turn asks a single question before the next screen', substr_count($words, '?') <= 2, $words);
check('the caller only ever has to answer one thing at a time', substr_count($words, 'press 1') <= 1, $words);

// ===========================================================================
// 2. Someone ringing from a phone that is not on the account
// ===========================================================================
$sim = new Sim(['features' => ['new_customer_signup_enabled' => true]]);
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$xml = $sim->dtmf('1');
eq('an unknown caller is asked which they are', 'not_customer', nextStep($xml));
check('the question offers both answers', str_contains(said($xml), 'already a Dee Voch subscriber'), said($xml));
check('nothing about an account is read to an unknown caller', !str_contains(said($xml), 'found your account'), said($xml));
check('an unknown caller gets no code', $sim->api->callsTo('verifications') === []);

// "I am a subscriber, ringing from work": the account number is asked for and
// the code is sent there, not to the phone in their hand.
$xml = $sim->dtmf('1');
eq('saying "subscriber" asks for the account number', 'other_phone', nextStep($xml));
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => false]));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-1']));
$xml = $sim->dtmf('2125551234');
$sent = (array)($sim->api->lastCall('verifications') ?? []);
eq('the code goes to the account number', '2125551234', (string)($sent['body']['value'] ?? ''));
check('the code does not go to the caller ID', (string)($sent['body']['value'] ?? '') !== '7185550199');
eq('the caller then keys the code', 'enter_code', nextStep($xml));
check('the code screen never reads a code back', !str_contains(said($xml), 'v-1'), said($xml));

// A number that is not an account: asked once more, then a person.
$sim = new Sim(['features' => ['new_customer_signup_enabled' => true]]);
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$sim->dtmf('1');
$sim->dtmf('1');
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$xml = $sim->dtmf('2125551234');
check('an unknown account number is not texted', $sim->api->callsTo('verifications') === []);
check('an unknown account number says so', str_contains(said($xml), 'that number'), said($xml));
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$xml = $sim->dtmf('2125559999');
check('a second unknown number hands over', hasForward($xml), $xml);

// With signup switched off, an unknown caller is still asked a question: the
// office is the second option, not a silent hand-over.
$sim = new Sim();
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$xml = $sim->dtmf('1');
eq('with signup off an unknown caller is asked, not transferred', 'not_customer', nextStep($xml));
check('and the second option is the office', str_contains(said($xml), '2 to speak with our office'), said($xml));
check('nothing is forwarded before they answer', !hasForward($xml), $xml);
$xml = $sim->dtmf('2');
check('pressing 2 hands them over', hasForward($xml), $xml);
check('the office is offered in one sentence', str_contains(said($xml), 'office'), said($xml));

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
check('an existing customer is told so', str_contains(said($xml), 'already an account'), said($xml));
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

$sim->api->queue('subscriptions/9001', StubApi::ok(['subscription' => ['id' => 9001]]));
$xml = $sim->dtmf('2');
$put = (array)($sim->api->lastCall('subscriptions/9001') ?? []);
eq('picking a card puts it on the subscription', 'PUT', (string)($put['method'] ?? ''));
eq('the card is sent by id, never by number', 12, (int)($put['body']['card_id'] ?? 0));
check('the caller hears which card is now used', str_contains(said($xml), '0 0 0 5'), said($xml));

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
$words = said($xml);
check('an expired session is said out loud', str_contains(strtolower($words), 'session'), $words);
eq('an expired session drops the token', '', (string)($sim->state()['session_token'] ?? ''));
eq('a closed account gets the stranger question', 'not_customer', nextStep($xml));
check('nothing of the old account is read to it', !str_contains($words, 'found your account'), $words);

$sim = new Sim();
$sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
$sim->dtmf('8');
$sim->api->queue('customers/12345/subscriptions/9001', StubApi::fail(403, 'session_required', 'Verify again.'));
$sim->api->queue('lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => true]));
$xml = $sim->dtmf('1');
check('an account still there is verified again', str_contains(strtolower(said($xml)), 'verify you'), said($xml));
eq('verification starts over at the channel question', 'verify_channel', nextStep($xml));
check('no old session token is reused', (string)($sim->state()['session_token'] ?? '') === '');


// ===========================================================================
// 14. Signup is on when EITHER switch says so, and a signup that cannot take a
//     card is said in one turn instead of eight screens
// ===========================================================================
// signup.enabled (the `signup` block) with the feature flag left alone: the
// caller must still be offered signup, not handed to the office.
$sim = new Sim(['signup' => ['enabled' => true]]);
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$xml = $sim->dtmf('1');
eq('signup.enabled alone offers signup to an unknown caller', 'not_customer', nextStep($xml));
check('the question names signing up', str_contains(said($xml), 'sign up'), said($xml));
check('and the call is not already being handed over', !hasForward($xml), $xml);

// The feature flag alone must do the same (the admin page shows that one).
$sim = new Sim(['features' => ['new_customer_signup_enabled' => true]]);
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => false]));
$xml = $sim->dtmf('1');
eq('the feature flag alone offers signup too', 'not_customer', nextStep($xml));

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
$xml = $sim->dtmf('1');
eq('the caller gets through the language menu', 'verify_channel', nextStep($xml));
eq('and the next menu is keypad-only too', 'dtmf', gatherInput($xml));

// Speech still works where it is available: it is the config that decides.
$sim = new Sim(['gather' => ['menu_input' => 'dtmf speech']]);
$sim->store->save($sim->key, []);
$sim->step([]);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => true]));
$xml = $sim->speech('one');
eq('a spoken answer is still a menu answer', 'verify_channel', nextStep($xml));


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
check('the opening screen teaches the repeat key', str_contains($first, 'press star'), $first);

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

// Repeating a screen that has a side effect must not perform it twice: the
// code screen is the one where that would cost the caller an SMS. Star repeats
// (it never sends), and a new code is offered by 1 only after a wrong code.
$sim = new Sim();
$sim->store->save($sim->key, []);
$sim->api->queue('callers/lookup', StubApi::ok(['is_customer' => true, 'has_email_on_file' => false]));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-7']));
$sim->dtmf('1');
$sim->dtmf('1');
eq('one code was sent', 1, count($sim->api->callsTo('verifications')));
$xml = $sim->dtmf('*');
eq('star at the code screen sends no second code', 1, count($sim->api->callsTo('verifications')));
eq('it repeats the code prompt instead', 'enter_code', nextStep($xml));

$sim->api->queue('verifications/v-7/check', StubApi::fail(422, 'wrong_code', 'Wrong code.'));
$xml = $sim->dtmf('000000');
eq('a wrong code offers a new one by 1', 'code_retry', nextStep($xml));
check('and says so', str_contains(said($xml), 'Press 1 to send a new code'), said($xml));
$sim->api->queue('verifications', StubApi::ok(['verification_id' => 'v-8']));
$xml = $sim->dtmf('1');
$sends = array_values(array_filter($sim->api->callsTo('verifications'), static fn(array $c): bool => ($c['path'] ?? '') === 'verifications'));
eq('1 sends the new code', 2, count($sends));
eq('and returns to the code screen', 'enter_code', nextStep($xml));
check('the caller is told the code went out again', str_contains(said($xml), 'text message'), said($xml));
// The API's own throttle still ends the loop, with the office.
$sim->api->queue('verifications/v-8/check', StubApi::fail(422, 'wrong_code', 'Wrong code.'));
$sim->dtmf('111111');
$sim->api->queue('verifications', StubApi::fail(429, 'too_many_codes', 'Too many codes.'));
check('the API resend cap is respected', hasForward($sim->dtmf('1')), 'expected a hand-over');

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
$sim->dtmf('1');
$xml = $sim->dtmf('1');
check('the code is entered on the keypad', str_contains(said($xml), 'enter it on your keypad'), said($xml));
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
check('they are asked a question instead', nextStep($xml) === 'not_customer', nextStep($xml));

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
    'step' => 'verify_channel', 'language' => 'en', 'ani' => '7185550199',
    'customer_id' => 12345, 'session_token' => 'tok-test', 'has_email_on_file' => true,
    'verify_phone' => '7185550199', 'codes_sent' => 0,
]);
$sim->api->queue('verifications', StubApi::fail(422, 'sms_failed', 'Carrier refused the message.'));
$xml = $sim->dtmf('1');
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
    'step' => 'verify_channel', 'language' => 'en', 'ani' => '7185550199',
    'customer_id' => 12345, 'session_token' => 'tok-test', 'has_email_on_file' => false,
    'verify_phone' => '7185550199',
]);
$sim->api->queue('verifications', StubApi::fail(422, 'sms_failed', 'Carrier refused the message.'));
$xml = $sim->dtmf('1');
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

done();
