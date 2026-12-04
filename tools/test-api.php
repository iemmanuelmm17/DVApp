<?php
/**
 * CLI tester for the Dee Voch phone API (no phone call needed).
 * Usage:
 *   php tools/test-api.php lookup 7185550199
 *   php tools/test-api.php send-code phone 7185550199
 *   php tools/test-api.php scripts [--lang en|yi|he] [--markdown]
 *       Every prompt, in one language, as the caller hears it. Read-only.
 *   php tools/test-api.php check-code <verification_id> 123456
 *   php tools/test-api.php customer <customer_id> <session_token>
 *   php tools/test-api.php subscriptions <customer_id> <session_token>
 *   php tools/test-api.php renewal <customer_id> <subscription_id> <session_token>
 *   php tools/test-api.php renew <customer_id> <subscription_id> <session_token> [--confirm]
 *       Without --confirm this only prints what WOULD be sent (no charge).
 *   php tools/test-api.php plans 11219
 *       The plans to add, read from the zone (there is no plan list endpoint).
 *   php tools/test-api.php zone 11219
 *   php tools/test-api.php add 11219 [cycle_id] --customer 123 --session TOKEN \
 *        --line1 "1312 50th St" [--card-id 45] [--confirm]
 *       Guided probe of the add-a-subscription shape: zone, quote, create.
 *       --session-file <file> reads the token written by `session`.
 *   php tools/test-api.php session 7185550199
 *   php tools/test-api.php session 7185550199 --verification <id> --code 123456 \
 *        --save-session storage/session-token
 *       Dev-only: send a code, then trade it for a customer session token
 *       (printing it) and the customer ids it covers. Nothing is charged.
 *   php tools/test-api.php card-add --customer 5691 --session-file storage/session-token \\
 *        --number 4242424242424242 --exp 12/29 [--cvv 123] [--name "..."] [--confirm]
 *       Guided probe of storing a card on an existing account (the shape the
 *       IVR's add-a-card screens use). Dry run unless --confirm, dev only.
 *       Use a processor TEST card: a card number reaches the API here.
 *   php tools/test-api.php promo SAVE10 --zip 11219 --cycle 2 --phone 7185550199
 *       Is a promo code good for that zone, cycle and phone? (read-only)
 *   php tools/test-api.php signup --zip 11219 --cycle 2 --name "Test Caller" \
 *        --phone 7185550199 --line1 "1312 50th St" --city Brooklyn --state NY \
 *        --number 4242424242424242 --exp 12/29 --billing-zip 11219 [--confirm]
 *       Guided probe of the new-customer signup (reads the zone and quotes
 *       first, then prints the body with the card masked). Charges on
 *       --confirm, dev only. Use a processor TEST card.
 *   php tools/test-api.php contact --customer 123 --session-file storage/session-token \
 *        --field email --value someone@example.com [--confirm]
 *       The contact-details PATCH, one field at a time.
 *   php tools/test-api.php terms
 *   php tools/test-api.php check
 *       Why a number got the answer it got: is signup on, by which switch, can
 *       a card be taken, and exactly what an unknown number is told. No API call.
 *   php tools/test-api.php call GET  customers/123/subscriptions --session <token>
 *   php tools/test-api.php call POST customers/123/subscriptions '{"cycle_id":2}' \
 *        --session <token> [--confirm]
 *       --session-file <file> reads a token written by `session --save-session`.
 *       Generic probe: asks the API what an endpoint does without any flow code
 *       depending on the answer. Any method other than GET is a dry run unless
 *       --confirm is given. Use it to settle open questions (does a new
 *       subscription need a card? what does a 409 body look like?) on dev.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

$app = dv_load();
$api = new DeeVochApi($app['config'], $app['logger']);
$argv = $GLOBALS['argv'] ?? [];
$cmd = (string)($argv[1] ?? '');

function out(array $res, Logger $logger): void
{
    echo 'OK: ' . ($res['ok'] ? 'yes' : 'no') . '  HTTP ' . (int)$res['status'] . "\n";
    if (!$res['ok']) {
        echo 'Error: ' . (string)($res['error']['code'] ?? '') . ' — ' . (string)($res['error']['message'] ?? '') . "\n";
    }
    echo json_encode($logger->redact($res['raw']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

switch ($cmd) {
    case 'lookup':
        out($api->lookup((string)($argv[2] ?? '')), $app['logger']);
        break;
    case 'send-code':
        out($api->sendVerification((string)($argv[2] ?? 'phone'), (string)($argv[3] ?? '')), $app['logger']);
        break;
    case 'check-code':
        out($api->checkVerification((string)($argv[2] ?? ''), (string)($argv[3] ?? '')), $app['logger']);
        break;
    case 'customer':
        out($api->getCustomer((int)($argv[2] ?? 0), (string)($argv[3] ?? '')), $app['logger']);
        break;
    case 'subscriptions':
        out($api->getSubscriptions((int)($argv[2] ?? 0), (string)($argv[3] ?? '')), $app['logger']);
        break;
    case 'renewal':
        out($api->getRenewal((int)($argv[2] ?? 0), (int)($argv[3] ?? 0), (string)($argv[4] ?? '')), $app['logger']);
        break;
    case 'renew':
        // Dry run unless --confirm: renewing charges the card on file.
        $customerId = (int)($argv[2] ?? 0);
        $subId = (int)($argv[3] ?? 0);
        $token = (string)($argv[4] ?? '');
        $path = str_replace(
            ['{customer_id}', '{subscription_id}'],
            [(string)$customerId, (string)$subId],
            (string)$app['config']->get('renewal.path', '')
        );
        echo 'Endpoint: ' . $app['config']->get('renewal.method', 'POST') . ' ' . $path . "\n";
        if (!in_array('--confirm', $argv, true)) {
            echo "DRY RUN - nothing charged. Re-run with --confirm to charge the card on file.\n";
            break;
        }
        out(
            $api->renewSubscription($customerId, $subId, $token, 'cli-renew-' . bin2hex(random_bytes(8))),
            $app['logger']
        );
        break;
    case 'plans':
        // The plans that can be added come from the zone, not a plan list.
        out($api->getZone((string)($argv[2] ?? '')), $app['logger']);
        break;
    case 'session':
        // Dev-only: get a customer session token, so the quote/create probes
        // can run as a verified caller (the API answers 403 not_your_account
        // without one). Two steps, exactly like a phone call:
        //   php tools/test-api.php session 7185550199
        //       -> sends a code and prints the verification id
        //   php tools/test-api.php session 7185550199 \
        //        --verification <id> --code 123456 [--save-session storage/session-token]
        //       -> prints the session token and the customer ids it covers
        // The token is printed on purpose: a probe needs it. It is a secret —
        // keep it out of tickets and chat, and let it expire.
        $phone = (string)($argv[2] ?? '');
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        if (strlen($digits) < 7 || strlen($digits) > 15) {
            echo "Usage: php tools/test-api.php session <phone>\n";
            echo "       php tools/test-api.php session <phone> --verification <id> --code <code> [--save-session <file>]\n";
            exit(1);
        }
        $opts = ['verification' => '', 'code' => '', 'save-session' => ''];
        $args = array_slice($argv, 3);
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $a = (string)$args[$i];
            if (str_starts_with($a, '--')) {
                $name = substr($a, 2);
                if (array_key_exists($name, $opts)) {
                    $opts[$name] = (string)($args[$i + 1] ?? '');
                    $i++;
                }
            }
        }
        if ($opts['verification'] === '') {
            $res = $api->sendVerification('phone', $phone);
            out($res, $app['logger']);
            $data = is_array($res['data']) ? $res['data'] : [];
            $id = (string)($data['verification_id'] ?? '');
            if ($res['ok'] && $id !== '') {
                echo "\nVerification id: " . $id . "\n";
                if (isset($data['channel'])) {
                    echo 'Sent by: ' . (string)$data['channel'] . "\n";
                }
                // Dev only: some builds return the code so no SMS is needed.
                foreach (['code', 'debug_code', 'test_code', 'dev_code'] as $field) {
                    if (!empty($data[$field]) && is_scalar($data[$field])) {
                        echo 'Code (dev): ' . (string)$data[$field] . "\n";
                    }
                }
                echo "Next: php tools/test-api.php session " . $phone
                    . " --verification " . $id . " --code <the code you received>\n";
            }
            break;
        }
        if (trim($opts['code']) === '') {
            echo "Need --code with --verification.\n";
            exit(1);
        }
        $res = $api->checkVerification($opts['verification'], $opts['code']);
        out($res, $app['logger']);
        $data = is_array($res['data']) ? $res['data'] : [];
        $token = (string)($data['session_token'] ?? '');
        if (!$res['ok'] || $token === '') {
            echo "\nNo session token in the answer. Wrong or expired code?\n";
            exit(1);
        }
        echo "\nSession token (secret, keep it out of tickets): " . $token . "\n";
        $customers = is_array($data['customers'] ?? null) ? $data['customers'] : [];
        if ($customers !== []) {
            echo "Customer ids on this session:\n";
            foreach ($customers as $customer) {
                if (!is_array($customer)) {
                    continue;
                }
                $name = trim((string)($customer['name'] ?? ''));
                $masked = $name === '' ? '' : '  ' . mb_substr($name, 0, 1) . '***';
                echo '  ' . (int)($customer['id'] ?? 0) . $masked . "\n";
            }
        } else {
            echo "(no customers in the answer: is this number on an account?)\n";
        }
        if ($opts['save-session'] !== '') {
            $file = $opts['save-session'];
            $dir = dirname($file);
            if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
                @mkdir($dir, 0770, true);
            }
            if (@file_put_contents($file, $token) === false) {
                echo "Could not write " . $file . "\n";
            } else {
                @chmod($file, 0600);
                echo "Token saved to " . $file . " (used by --session-file)\n";
            }
        }
        echo "\nNext: php tools/test-api.php add <zip> <cycle_id> --customer <id>"
            . ($opts['save-session'] !== '' ? " --session-file " . $opts['save-session'] : " --session <token>")
            . " --line1 \"1312 50th St\"\n";
        break;
    case 'add':
        // Guided probe of the add-a-subscription shape (dev):
        //   php tools/test-api.php add 11219
        //       zone only: prints the cycles (cycle_id, price) and start weeks.
        //   php tools/test-api.php add 11219 2 --customer 123 --session TOKEN \
        //        --line1 "1312 50th St" [--line2 "Apt 3"] [--city Boro Park] \
        //        [--state NY] [--card-id 45] [--confirm]
        //       Builds the documented bodies. The quote is always sent (it
        //       charges nothing); the create needs --confirm and a card id.
        $zip = (string)($argv[2] ?? '');
        $cycleId = (int)($argv[3] ?? 0);
        $opts = [
            'customer' => 0, 'session' => '', 'session-file' => '', 'line1' => '', 'line2' => '',
            'city' => '', 'state' => '', 'card-id' => 0,
        ];
        $confirm = in_array('--confirm', $argv, true);
        $args = array_slice($argv, 3);
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $a = (string)$args[$i];
            if (str_starts_with($a, '--')) {
                $name = substr($a, 2);
                if (array_key_exists($name, $opts)) {
                    $opts[$name] = $name === 'customer' || $name === 'card-id'
                        ? (int)($args[$i + 1] ?? 0)
                        : (string)($args[$i + 1] ?? '');
                    $i++;
                }
            }
        }
        // A token from `session ... --save-session` keeps it out of the shell
        // history and out of the command line.
        if ($opts['session-file'] !== '') {
            $fromFile = trim((string)@file_get_contents($opts['session-file']));
            if ($fromFile === '') {
                echo 'Could not read a session token from ' . $opts['session-file'] . "\n";
                echo "Create one with: php tools/test-api.php session <phone> --verification <id> --code <code> --save-session " . $opts['session-file'] . "\n";
                exit(1);
            }
            $opts['session'] = $fromFile;
        }
        $zoneRes = $api->getZone($zip);
        if (!$zoneRes['ok']) {
            out($zoneRes, $app['logger']);
            exit(1);
        }
        $zone = is_array($zoneRes['data']) ? $zoneRes['data'] : [];
        $plans = is_array($zone['plans'] ?? null) ? $zone['plans'] : [];
        echo 'Zone: ' . count($plans) . ' cycles, currency ' . (string)($zone['currency'] ?? '?')
            . ', first start ' . (string)($zone['first_start_week'] ?? '?') . "\n";
        foreach ($plans as $plan) {
            echo '  cycle ' . (string)($plan['cycle_id'] ?? '?')
                . '  price ' . (string)($plan['price'] ?? '?')
                . '  weeks ' . (string)($plan['weeks'] ?? '?')
                . '  issues ' . (string)($plan['publications'] ?? '?')
                . '  auto_renew_required ' . (!empty($plan['auto_renew_required']) ? 'yes' : 'no') . "\n";
        }
        // The card to charge is the customer's card *id*, never the last four
        // on the card. Show what the account has, and refuse an id it does not
        // own before anything is sent.
        $cards = [];
        if ((int)$opts['customer'] > 0 && $opts['session'] !== '') {
            $customerRes = $api->getCustomer((int)$opts['customer'], (string)$opts['session']);
            if ($customerRes['ok'] && is_array($customerRes['data'])) {
                $cards = is_array($customerRes['data']['cards'] ?? null) ? $customerRes['data']['cards'] : [];
            }
            if (!$customerRes['ok']) {
                echo "Cards: could not read customers/" . (int)$opts['customer'] . ' ('
                    . (string)($customerRes['error']['code'] ?? 'error') . ")\n";
            } elseif ($cards === []) {
                echo "Cards on file: none (the IVR would hand this caller to the office)\n";
            } else {
                echo "Cards on file (use the id, not the last four):\n";
                foreach ($cards as $card) {
                    if (!is_array($card)) {
                        continue;
                    }
                    echo '  id ' . (int)($card['id'] ?? 0)
                        . '  ' . (string)($card['type'] ?? 'card')
                        . ' ...' . (string)($card['last_four'] ?? '')
                        . '  expires ' . (string)($card['expires'] ?? '?')
                        . (!empty($card['expired']) ? '  EXPIRED' : '') . "\n";
                }
            }
        }
        if ((int)$opts['card-id'] > 0 && $cards !== []) {
            $known = [];
            foreach ($cards as $card) {
                if (is_array($card)) {
                    $known[(int)($card['id'] ?? 0)] = (string)($card['last_four'] ?? '');
                }
            }
            if (!array_key_exists((int)$opts['card-id'], $known)) {
                echo "\nNo card with id " . (int)$opts['card-id'] . ' on customer ' . (int)$opts['customer'] . ".\n";
                foreach ($known as $id => $lastFour) {
                    if ($lastFour !== '' && $lastFour === (string)$opts['card-id']) {
                        echo 'That is the last four of a card, not its id: use --card-id ' . $id . ".\n";
                    }
                }
                echo 'Card ids here: ' . implode(', ', array_keys($known)) . "\n";
                exit(1);
            }
        }
        if (!preg_match('/^\d{5}$/', $zip) || $cycleId <= 0) {
            echo "\nNext: php tools/test-api.php add " . ($zip === '' ? '<zip>' : $zip)
                . " <cycle_id> --customer <id> --session <token> --line1 \"1312 50th St\"\n";
            break;
        }
        $start = (string)($zone['first_start_week'] ?? '');
        $autoRenew = false;
        foreach ($plans as $plan) {
            if ((int)($plan['cycle_id'] ?? 0) === $cycleId) {
                $autoRenew = !empty($plan['auto_renew_required']);
            }
        }
        if (trim($opts['line1']) === '') {
            echo "\nAddress not given, so nothing was sent. The quote body would be:\n";
            $sub = [
                'zip' => $zip,
                'cycle_id' => $cycleId,
                'delivery' => [
                    'address_line_1' => '<address_line_1>',
                    'city' => '<city>',
                    'state' => '<state>',
                    'zip' => $zip,
                ],
            ];
            echo json_encode(['customer_id' => $opts['customer'], 'subscriptions' => [$sub]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            break;
        }
        $delivery = [
            'address_line_1' => $opts['line1'],
            'city' => $opts['city'] !== '' ? $opts['city'] : (string)($zone['city'] ?? ''),
            'state' => $opts['state'] !== '' ? $opts['state'] : (string)($zone['state'] ?? ''),
            'zip' => $zip,
        ];
        if (trim($opts['line2']) !== '') {
            $delivery['address_line_2'] = $opts['line2'];
        }
        $sub = ['zip' => $zip, 'cycle_id' => $cycleId, 'delivery' => $delivery];
        $quoteBody = ['customer_id' => $opts['customer'], 'subscriptions' => [$sub]];
        echo "\nQuote request body:\n" . json_encode($app['logger']->redact($quoteBody), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $quoteRes = $api->quote($quoteBody, $opts['session'] === '' ? null : $opts['session']);
        out($quoteRes, $app['logger']);
        $quoteData = is_array($quoteRes['data']) ? $quoteRes['data'] : [];
        if ($quoteData !== []) {
            echo 'Quote top-level fields: '
                . implode(', ', array_slice(array_map('strval', array_keys($quoteData)), 0, 20)) . "\n";
        }
        if (!$quoteRes['ok'] && (string)($quoteRes['error']['code'] ?? '') === 'not_your_account') {
            echo "The quote needs a verified caller: get a session token with\n"
                . "  php tools/test-api.php session <phone>\n";
        }
        $quoteTotal = 0.0;
        foreach (['expected_total', 'total', 'grand_total', 'amount', 'price'] as $field) {
            if (isset($quoteData[$field]) && is_numeric($quoteData[$field])) {
                $quoteTotal = (float)$quoteData[$field];
                break;
            }
        }
        if ($quoteTotal <= 0) {
            // No top-level total: add the lines up, like the flow does.
            foreach (is_array($quoteData['subscriptions'] ?? null) ? $quoteData['subscriptions'] : [] as $line) {
                if (!is_array($line)) {
                    continue;
                }
                foreach (['expected_total', 'total', 'price', 'amount'] as $field) {
                    if (isset($line[$field]) && is_numeric($line[$field])) {
                        $quoteTotal += (float)$line[$field];
                        break;
                    }
                }
            }
        }
        if ($quoteTotal <= 0) {
            $quoteTotal = (float)($plans[0]['price'] ?? 0);
        }
        $createBody = [
            'customer_id' => $opts['customer'],
            'subscriptions' => [array_merge($sub, [
                'start' => $start,
                'auto_renew' => $autoRenew,
            ])],
            'card' => ['card_id' => $opts['card-id']],
            'expected_total' => $quoteTotal == (int)$quoteTotal ? (int)$quoteTotal : round($quoteTotal, 2),
        ];
        echo "\nCreate request body (expected_total from the quote):\n"
            . json_encode($app['logger']->redact($createBody), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        if (!$confirm) {
            $hint = '';
            foreach ($cards as $card) {
                if (is_array($card) && empty($card['expired'])) {
                    $hint = ' --card-id ' . (int)($card['id'] ?? 0);
                    break;
                }
            }
            echo "DRY RUN - the quote was sent, the create was not. Add"
                . ($hint !== '' ? $hint : ' --card-id <id>') . " --confirm to create.\n";
            break;
        }
        if ((int)$opts['card-id'] <= 0 || (int)$opts['customer'] <= 0) {
            echo "Need --customer and --card-id to create.\n";
            exit(1);
        }
        out(
            $api->createSubscription(
                (int)$opts['customer'],
                (string)$opts['session'],
                'cli-add-' . bin2hex(random_bytes(8)),
                ['subscriptions' => $createBody['subscriptions'], 'card' => $createBody['card'], 'expected_total' => $createBody['expected_total']]
            ),
            $app['logger']
        );
        break;
    case 'card-add':
        // Probe for the add-a-card endpoint. Everything the IVR sends is built
        // by DeeVochApi::addCard() from config (cards.*), so this prints the
        // body that would go out — with the card number and CVV redacted — and
        // then, with --confirm, reads the account's cards back so the answer is
        // visible without guessing.
        $opts = [
            'customer' => 0, 'session' => '', 'session-file' => '',
            'number' => '', 'exp' => '', 'cvv' => '', 'name' => '',
        ];
        $confirm = in_array('--confirm', $argv, true);
        $args = array_slice($argv, 2);
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $a = (string)$args[$i];
            if (str_starts_with($a, '--')) {
                $name = substr($a, 2);
                if (array_key_exists($name, $opts)) {
                    $value = (string)($args[$i + 1] ?? '');
                    $opts[$name] = $name === 'customer' ? (int)$value : $value;
                    $i++;
                }
            }
        }
        if ($opts['session-file'] !== '') {
            $fromFile = trim((string)@file_get_contents((string)$opts['session-file']));
            if ($fromFile === '') {
                echo 'Could not read a session token from ' . (string)$opts['session-file'] . "\n";
                exit(1);
            }
            $opts['session'] = $fromFile;
        }
        if ((int)$opts['customer'] <= 0 || (string)$opts['session'] === '') {
            echo "Usage: php tools/test-api.php card-add --customer 123 --session-file storage/session-token "
                . "--number 4242424242424242 --exp 12/29 [--cvv 123] [--confirm]\n";
            exit(1);
        }
        $number = (string)preg_replace('/\D/', '', (string)$opts['number']);
        $exp = (string)preg_replace('/\D/', '', (string)$opts['exp']);
        if (strlen($number) < 13 || !preg_match('/^(0[1-9]|1[0-2])(\d{2})$/', $exp, $m)) {
            echo "Need a test card number (13-19 digits) and --exp MM/YY, e.g. --number 4242424242424242 --exp 12/29\n";
            exit(1);
        }
        $base = rtrim((string)$app['config']->get('deevoch_api.base_url', ''), '/');
        $isDev = (bool)preg_match('#//[^/]*dev\.#i', $base);
        $card = [
            'number' => $number,
            'exp_month' => str_pad((string)((int)$m[1]), 2, '0', STR_PAD_LEFT),
            'exp_year' => (string)(2000 + (int)$m[2]),
            'cvv' => (string)preg_replace('/\D/', '', (string)$opts['cvv']),
            'name' => (string)$opts['name'],
        ];
        $path = str_replace('{customer_id}', (string)(int)$opts['customer'], (string)$app['config']->get('cards.path', 'customers/{customer_id}/cards'));
        $nested = trim((string)$app['config']->get('cards.nested', 'card'));
        $sample = [
            'number' => '...' . substr($number, -4),
            'exp_month' => $card['exp_month'],
            'exp_year' => $card['exp_year'],
        ];
        $body = $nested !== '' ? [$nested => $sample] : $sample;
        echo 'Request: ' . (string)$app['config']->get('cards.method', 'POST') . ' ' . $base . '/' . $path . "\n";
        // The number is already masked in $sample, so this is safe to print and
        // more useful than the logger's redaction (which would hide the whole
        // nested object).
        echo 'Body: ' . json_encode($body, JSON_UNESCAPED_SLASHES) . "\n";
        if ((bool)$app['config']->get('cards.require_cvv', false)) {
            echo 'A security code is sent as well (cards.require_cvv).' . "\n";
        }
        if (!$isDev) {
            echo "This is NOT the dev API: refusing to send a card number.\n";
            exit(1);
        }
        if (!$confirm) {
            echo "DRY RUN - nothing sent. Add --confirm to store the card.\n";
            break;
        }
        out(
            $api->addCard(
                (int)$opts['customer'],
                (string)$opts['session'],
                $card,
                'cli-card-' . bin2hex(random_bytes(8))
            ),
            $app['logger']
        );
        // Did it land? Read the account back: the new card should be listed.
        $after = $api->getCustomer((int)$opts['customer'], (string)$opts['session']);
        if ($after['ok'] && is_array($after['data'])) {
            $cards = is_array($after['data']['cards'] ?? null) ? $after['data']['cards'] : [];
            echo 'Cards on the account now: ' . count($cards) . "\n";
            foreach ($cards as $row) {
                if (!is_array($row)) {
                    continue;
                }
                echo '  id ' . (int)($row['id'] ?? 0)
                    . '  ' . (string)($row['type'] ?? 'card')
                    . ' ...' . (string)($row['last_four'] ?? '')
                    . '  expires ' . (string)($row['expires'] ?? '?')
                    . (!empty($row['expired']) ? '  EXPIRED' : '') . "\n";
            }
        }
        break;
    case 'promo':
        // Is a promo code good for a zone/cycle/phone? Read-only, so it runs
        // as-is. GET signup.promo_path with ?zip=&cycle_id=&phone=.
        $code = (string)($argv[2] ?? '');
        if ($code === '') {
            echo "Usage: php tools/test-api.php promo <code> [--zip 11219] [--cycle 2] [--phone 7185550199]\n";
            exit(1);
        }
        $opts = ['zip' => '', 'cycle' => '', 'phone' => ''];
        $args = array_slice($argv, 3);
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $a = (string)$args[$i];
            if (str_starts_with($a, '--')) {
                $name = substr($a, 2);
                if (array_key_exists($name, $opts)) {
                    $opts[$name] = (string)($args[$i + 1] ?? '');
                    $i++;
                }
            }
        }
        $path = str_replace('{code}', rawurlencode($code), trim((string)$app['config']->get('signup.promo_path', 'promos/{code}'), '/'));
        echo 'Endpoint: GET ' . $path . '?' . http_build_query([
            'zip' => (string)$opts['zip'], 'cycle_id' => (string)$opts['cycle'], 'phone' => (string)$opts['phone'],
        ]) . "\n";
        out($api->getPromo($code, [
            'zip' => (string)$opts['zip'], 'cycle_id' => (string)$opts['cycle'], 'phone' => (string)$opts['phone'],
        ]), $app['logger']);
        break;
    case 'signup':
        // Guided probe of the new-customer signup shape. The body is built from
        // config (signup.*), so this prints exactly what the IVR would send,
        // with the card masked. Dry run unless --confirm; dev only.
        $opts = [
            'zip' => '', 'cycle' => 0, 'name' => '', 'phone' => '', 'email' => '',
            'line1' => '', 'line2' => '', 'city' => '', 'state' => '', 'promo' => '',
            'number' => '', 'exp' => '', 'cvv' => '', 'billing-zip' => '',
        ];
        $confirm = in_array('--confirm', $argv, true);
        $args = array_slice($argv, 2);
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $a = (string)$args[$i];
            if (str_starts_with($a, '--')) {
                $name = substr($a, 2);
                if (array_key_exists($name, $opts)) {
                    $value = (string)($args[$i + 1] ?? '');
                    $opts[$name] = $name === 'cycle' ? (int)$value : $value;
                    $i++;
                }
            }
        }
        if ((string)$opts['zip'] === '' || (int)$opts['cycle'] <= 0) {
            echo "Usage: php tools/test-api.php signup --zip 11219 --cycle 2 --name \"Test Caller\" \\\n"
                . "         --phone 7185550199 --line1 \"1312 50th St\" --city Brooklyn --state NY \\\n"
                . "         --number 4242424242424242 --exp 12/29 --billing-zip 11219 [--confirm]\n";
            echo "       Reads the zone first, so the price and the delivery are real.\n";
            exit(1);
        }
        $zone = $api->getZone((string)$opts['zip']);
        if (!$zone['ok'] || !is_array($zone['data'])) {
            out($zone, $app['logger']);
            echo "Could not read the zone; nothing sent.\n";
            exit(1);
        }
        $plans = is_array($zone['data']['plans'] ?? null) ? $zone['data']['plans'] : [];
        foreach ($plans as $row) {
            if (is_array($row) && (int)($row['cycle_id'] ?? 0) === (int)$opts['cycle']) {
                echo 'Plan ' . (string)($row['name'] ?? '') . ' at ' . (string)($row['price'] ?? '') . "\n";
            }
        }
        $number = (string)preg_replace('/\D/', '', (string)$opts['number']);
        $exp = (string)preg_replace('/\D/', '', (string)$opts['exp']);
        $card = [
            'number' => $number,
            'exp_month' => strlen($exp) === 4 ? substr($exp, 0, 2) : '',
            'exp_year' => strlen($exp) === 4 ? (string)(2000 + (int)substr($exp, 2)) : '',
            'cvv' => (string)preg_replace('/\D/', '', (string)$opts['cvv']),
            'billing_zip' => (string)$opts['billing-zip'],
        ];
        $quote = $api->quote(['subscriptions' => [[
            'zip' => (string)$opts['zip'],
            'cycle_id' => (int)$opts['cycle'],
            'delivery' => [
                'address_line_1' => (string)$opts['line1'],
                'address_line_2' => (string)$opts['line2'],
                'city' => (string)$opts['city'],
                'state' => (string)$opts['state'],
                'zip' => (string)$opts['zip'],
            ],
        ]]]);
        $total = 0.0;
        if ($quote['ok'] && is_array($quote['data']) && is_numeric($quote['data']['total'] ?? null)) {
            $total = (float)$quote['data']['total'];
            echo 'Quoted total: ' . number_format($total, 2) . "\n";
        } else {
            out($quote, $app['logger']);
            echo "The quote failed; the signup body would not be complete.\n";
        }
        $sampleCard = ['number' => '...' . substr($number, -4)]
            + array_filter($card, static fn ($v): bool => $v !== '' && $v !== $number);
        $body = [
            (string)$app['config']->get('signup.name_field', 'name') => (string)$opts['name'],
            (string)$app['config']->get('signup.phone_field', 'phone') => (string)$opts['phone'],
            (string)$app['config']->get('signup.email_field', 'email') => (string)$opts['email'],
            (string)$app['config']->get('signup.promo_body_field', 'promo_code') => (string)$opts['promo'],
            (string)$app['config']->get('signup.expected_total_field', 'expected_total') => number_format($total, 2, '.', ''),
            (string)$app['config']->get('signup.card_field', 'card') => $sampleCard,
            'subscriptions' => [[
                'zip' => (string)$opts['zip'],
                'cycle_id' => (int)$opts['cycle'],
                'delivery' => [
                    'address_line_1' => (string)$opts['line1'],
                    'address_line_2' => (string)$opts['line2'],
                    'city' => (string)$opts['city'],
                    'state' => (string)$opts['state'],
                    'zip' => (string)$opts['zip'],
                ],
            ]],
        ];
        echo 'Request: ' . (string)$app['config']->get('signup.method', 'POST') . ' ' . (string)$app['config']->get('signup.path', 'signups') . "\n";
        echo 'Body: ' . json_encode($body, JSON_UNESCAPED_SLASHES) . "\n";
        $base = rtrim((string)$app['config']->get('deevoch_api.base_url', ''), '/');
        if (!preg_match('#//[^/]*dev\.#i', $base)) {
            echo "This is NOT the dev API: refusing to send a card number.\n";
            exit(1);
        }
        if (!$confirm) {
            echo "DRY RUN - nothing sent. Add --confirm to create the account (this CHARGES the card).\n";
            break;
        }
        out($api->createSignup($body + [(string)$app['config']->get('signup.card_field', 'card') => $card], 'cli-signup-' . bin2hex(random_bytes(8))), $app['logger']);
        break;
    case 'contact':
        // Change a contact field on dev the way the IVR does (PATCH, one field).
        $opts = ['customer' => 0, 'session' => '', 'session-file' => '', 'field' => 'email', 'value' => ''];
        $confirm = in_array('--confirm', $argv, true);
        $args = array_slice($argv, 2);
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $a = (string)$args[$i];
            if (str_starts_with($a, '--')) {
                $name = substr($a, 2);
                if (array_key_exists($name, $opts)) {
                    $value = (string)($args[$i + 1] ?? '');
                    $opts[$name] = $name === 'customer' ? (int)$value : $value;
                    $i++;
                }
            }
        }
        if ((string)$opts['session-file'] !== '') {
            $opts['session'] = trim((string)@file_get_contents((string)$opts['session-file']));
        }
        if ((int)$opts['customer'] <= 0 || (string)$opts['session'] === '') {
            echo "Usage: php tools/test-api.php contact --customer 123 --session-file storage/session-token \\\n"
                . "         --field email --value someone@example.com [--confirm]\n";
            exit(1);
        }
        $fieldName = (string)$app['config']->get('customers.' . (string)$opts['field'] . '_field', (string)$opts['field']);
        $body = [$fieldName => (string)$opts['value']];
        echo 'Request: ' . (string)$app['config']->get('customers.update_method', 'PATCH') . ' '
            . str_replace('{customer_id}', (string)(int)$opts['customer'], (string)$app['config']->get('customers.update_path', 'customers/{customer_id}')) . "\n";
        echo 'Body: ' . json_encode($body, JSON_UNESCAPED_SLASHES) . "\n";
        if (!$confirm) {
            echo "DRY RUN - nothing changed. Add --confirm to write it.\n";
            break;
        }
        out($api->updateCustomer((int)$opts['customer'], (string)$opts['session'], $body), $app['logger']);
        break;
    case 'zone':
        out($api->getZone((string)($argv[2] ?? '')), $app['logger']);
        break;
    case 'terms':
        out($api->getTerms(), $app['logger']);
        break;
    case 'scripts':
        // The prompt list, exactly as it would be spoken (one language, the
        // order of config/scripts.json). --markdown turns it into a table for
        // docs; the default is "key<TAB>text" for a spreadsheet.
        $lang = 'en';
        $markdown = false;
        $args = array_slice($argv, 2);
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = (string)$args[$i];
            if ($arg === '--markdown') {
                $markdown = true;
            } elseif ($arg === '--lang') {
                $lang = (string)($args[$i + 1] ?? 'en');
                $i++;
            } elseif (str_starts_with($arg, '--lang=')) {
                $lang = substr($arg, 7);
            }
        }
        $lang = preg_match('/^[a-z]{2}$/', $lang) === 1 ? $lang : 'en';
        $all = (array)($app['scripts'] ?? []);
        if ($all === []) {
            echo "No prompt scripts found in config/.\n";
            exit(1);
        }
        ksort($all);
        if ($markdown) {
            echo '| Prompt | ' . strtoupper($lang) . " |\n|---|---|\n";
        }
        foreach ($all as $key => $byLang) {
            $entry = is_array($byLang) ? ($byLang[$lang] ?? $byLang['en'] ?? null) : null;
            if (!is_array($entry)) {
                $text = '(not translated: no ' . $lang . ' row)';
            } elseif ((string)($entry['type'] ?? 'tts') === 'wav' && (string)($entry['file'] ?? '') !== '') {
                $text = '(audio file: ' . (string)$entry['file'] . ')';
            } else {
                $text = (string)($entry['text'] ?? '');
            }
            if ($markdown) {
                echo '| `' . $key . '` | ' . str_replace('|', '\|', $text) . " |\n";
            } else {
                echo $key . "\t" . $text . "\n";
            }
        }
        echo "\n" . count($all) . " prompts, " . ($lang === 'en' ? 'English' : $lang) . " where available.\n";
        break;
    case 'check':
        // "I called from an unregistered number and it did not offer sign up."
        // Mirrors the live decision in Flow::notCustomer(): signup is on when
        // EITHER features.new_customer_signup_enabled or signup.enabled is set,
        // and a signup can only finish when a card can be keyed in.
        $cfg = $app['config'];
        $scripts = (array)($app['scripts'] ?? []);
        $flag = (bool)$cfg->get('features.new_customer_signup_enabled', false);
        $block = (bool)$cfg->get('signup.enabled', false);
        $signup = $flag || $block;
        $switch = $flag && $block
            ? 'features.new_customer_signup_enabled and signup.enabled'
            : ($flag ? 'features.new_customer_signup_enabled' : 'signup.enabled');
        $cards = (bool)$cfg->get('features.card_taking_enabled', false);
        $store = new StateStore($cfg);
        $keySet = trim((string)$cfg->get('state.encryption_key', '')) !== '';
        $sodium = function_exists('sodium_crypto_secretbox');
        $plainOk = (bool)$cfg->get('cards.allow_unencrypted_state', false);
        $cardReady = $cards && ($store->encryptionUsable() || $plainOk);
        $cardWhy = '';
        if (!$cards) {
            $cardWhy = 'off (features.card_taking_enabled)';
        } elseif ($cardReady) {
            $cardWhy = $plainOk && !$store->encryptionUsable()
                ? 'usable, but call state is NOT encrypted (cards.allow_unencrypted_state is on)'
                : 'usable (call state is encrypted)';
        } elseif (!$keySet) {
            $cardWhy = 'switched on, but state.encryption_key is empty, so every card screen is refused';
        } elseif (!$sodium) {
            $cardWhy = 'switched on with a key, but this PHP has no sodium extension, so every card screen is refused';
        } else {
            $cardWhy = 'switched on, but call state cannot be encrypted';
        }
        $lang = 'en';
        $line = static function (array $scripts, string $key, string $lang): string {
            $text = (string)($scripts[$key][$lang]['text'] ?? '');
            return $text !== '' ? $text : '(prompt "' . $key . '" is MISSING from the prompt scripts)';
        };
        $build = trim((string)@file_get_contents(__DIR__ . '/../VERSION'));
        $scriptsFile = __DIR__ . '/../config/scripts.json';
        echo 'Build:            ' . ($build !== '' ? $build : 'unknown') . "\n";
        echo 'Prompt scripts:   ' . (is_file($scriptsFile) ? 'config/scripts.json' : 'config/scripts.sample.json (no scripts.json yet)')
            . ', ' . count($scripts) . " prompts\n";
        echo 'Signup:           ' . ($signup ? 'ON (' . $switch . ')' : 'off (neither switch is set)') . "\n";
        echo 'Card entry:       ' . $cardWhy . "\n";
        echo 'Sodium (libsodium):' . ($sodium ? ' available' : ' MISSING - php.ini needs extension=sodium') . "\n";
        // A prompt that is an empty TTS text and has no WAV is silence, and a
        // silent screen is indistinguishable from a broken gather to a caller:
        // they press nothing, twice, and the call is transferred.
        // A prompt that is an empty TTS text and has no WAV is silence, and a
        // silent screen is indistinguishable from a broken gather to a caller:
        // they press nothing, twice, and the call is transferred. A missing
        // translation is NOT a problem (the English voice reads it), so each
        // key only has to say something in at least one language.
        $critical = [
            'welcome', 'language_menu', 'language_prompt', 'greeting',
            'not_customer', 'not_customer_prompt', 'main_menu_intro',
            'back_menu', 'invalid_input', 'transfer_to_office',
        ];
        $promptProblems = [];
        foreach ($critical as $key) {
            if (!isset($scripts[$key]) || !is_array($scripts[$key])) {
                $promptProblems[] = $key . ' is missing (the key name would be spoken)';
                continue;
            }
            $audible = false;
            foreach ($scripts[$key] as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $type = (string)($entry['type'] ?? 'tts');
                $file = (string)($entry['file'] ?? '');
                $text = trim((string)($entry['text'] ?? ''));
                if (($type === 'wav' && $file !== '') || $text !== '') {
                    $audible = true;
                    break;
                }
            }
            if (!$audible) {
                $promptProblems[] = $key . ' has no text and no audio: it is SILENCE';
            }
        }
        echo 'Prompts:          ' . ($promptProblems === []
            ? 'the opening prompts all have something to say'
            : count($promptProblems) . ' problem(s) in the opening prompts') . "\n";
        foreach ($promptProblems as $problem) {
            echo '                  - ' . $problem . "\n";
        }
        $menuInput = (string)$cfg->get('gather.menu_input', 'dtmf');
        echo 'Menu input:       ' . $menuInput . ($menuInput === 'dtmf'
            ? ' (keypad only)'
            : ' (keypad + speech: needs Voice Services, and a call that hears nothing falls back to the keypad)') . "\n";
        echo "\nAn unknown number now hears:\n";
        if ($signup) {
            echo '  1. ' . $line($scripts, 'not_customer', $lang) . "\n";
            echo '  2. ' . $line($scripts, 'not_customer_prompt', $lang) . "\n";
        } else {
            echo '  1. ' . $line($scripts, 'lookup_not_found', $lang) . "\n";
        }
        echo "\n";
        if ($cards && !$cardReady) {
            echo "Card verdict: the feature is ON but card screens cannot run, so a caller hears\n";
            echo "\"We cannot take card details on this call\" and is transferred. ";
            echo !$keySet
                ? "Run:\n  php tools/cleanup.php --gen-key\nand paste the key into config/config.php as state.encryption_key.\n"
                : "Enable the sodium extension in php.ini (extension=sodium), then restart PHP.\n";
        }
        if (!$signup) {
            echo "Verdict: sign up is NOT offered — the caller is transferred.\n";
            echo "To offer it, set features.new_customer_signup_enabled = true (or signup.enabled = true)\n";
            echo "in config/config.php, and make card entry usable (features.card_taking_enabled plus\n";
            echo "state.encryption_key — \"php tools/cleanup.php --gen-key\").\n";
        } elseif (!$cardReady) {
            echo "Verdict: sign up IS offered, but it cannot finish: pick 2 and the caller is told the card\n";
            echo "cannot be taken and is transferred. Turn on card entry and set state.encryption_key.\n";
        } else {
            echo "Verdict: sign up IS offered and can be completed on this line.\n";
        }
        if ($signup && !isset($scripts['signup_zip_prompt'])) {
            echo "\nWARNING: the prompt scripts have no signup_* entries — upload the 1.9.0 scripts.json\n";
            echo "(Admin -> Scripts, or copy config/scripts.sample.json to config/scripts.json).\n";
        }
        echo "\nIf the Admin page footer shows a build older than 1.9.0, this flow is not on the phone\n";
        echo "line yet: deploy the 1.9.0 files first.\n";
        if ($promptProblems !== []) {
            echo "\nA prompt with no text and no audio is silence. A caller who hears nothing presses\n";
            echo "nothing, and the call is transferred at that screen — fix the prompt on Admin ->\n";
            echo "Scripts (or upload its WAV) before blaming the flow.\n";
        }
        if ($menuInput !== 'dtmf') {
            echo "\nIf callers press 1 and the log shows digits_len 0 twice on the language menu, this\n";
            echo "line is not delivering DTMF through a speech gather: set gather.menu_input to \"dtmf\".\n";
        }
        break;
    case 'call':
        // Generic probe. Prints the exact URL, refuses to change anything
        // without --confirm, and redacts the response like every other command.
        $method = strtoupper((string)($argv[2] ?? 'GET'));
        $path = trim((string)($argv[3] ?? ''), '/');
        if ($path === '' || !preg_match('#^[A-Za-z0-9_\-/{}]+$#', $path)) {
            echo "Usage: php tools/test-api.php call <METHOD> <path> [json-body] [--session TOKEN] [--confirm]\n";
            exit(1);
        }
        $args = array_slice($argv, 4);
        $token = '';
        $bodyRaw = '';
        $confirm = false;
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $a = (string)$args[$i];
            if ($a === '--confirm') {
                $confirm = true;
            } elseif ($a === '--session') {
                $token = (string)($args[$i + 1] ?? '');
                $i++;
            } elseif ($a === '--session-file') {
                $token = trim((string)@file_get_contents((string)($args[$i + 1] ?? '')));
                $i++;
            } elseif ($a !== '') {
                $bodyRaw = $a;
            }
        }
        $body = null;
        if ($bodyRaw !== '') {
            $decoded = json_decode($bodyRaw, true);
            if (!is_array($decoded)) {
                echo "Body must be a JSON object.\n";
                exit(1);
            }
            $body = $decoded;
        }
        $base = rtrim((string)$app['config']->get('deevoch_api.base_url', ''), '/');
        $isDev = (bool)preg_match('#//[^/]*dev\.#i', $base);
        echo 'Request: ' . $method . ' ' . $base . '/' . $path . "\n";
        if ($token !== '') {
            echo 'Session: yes (token hidden)' . "\n";
        }
        if ($body !== null) {
            echo 'Body: ' . json_encode($app['logger']->redact($body), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        }
        $writes = $method !== 'GET';
        if ($writes && !$confirm) {
            echo $isDev
                ? "DRY RUN - nothing sent. Re-run with --confirm to send it.\n"
                : "DRY RUN - nothing sent. This is NOT the dev API; add --confirm only if you mean it.\n";
            exit(0);
        }
        if ($writes && !$isDev) {
            echo "WARNING: writing to a non-dev base URL." . "\n";
        }
        out($api->request($method, $path, $body, $token === '' ? null : $token), $app['logger']);
        break;
    default:
        echo "Usage: php tools/test-api.php <lookup|send-code|check-code|session|customer|subscriptions|renewal|renew|plans|zone|add|terms|promo|signup|contact|card-add|scripts|check|call> ...\n";
        echo "  call <METHOD> <path> [json] [--session TOKEN] [--confirm]  probe any endpoint\n";
        exit(1);
}
