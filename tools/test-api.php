<?php
/**
 * CLI tester for the Dee Voch phone API (no phone call needed).
 * Usage:
 *   php tools/test-api.php lookup 7185550199
 *   php tools/test-api.php send-code phone 7185550199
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
 *   php tools/test-api.php terms
 *   php tools/test-api.php call GET  customers/123/subscriptions --session <token>
 *   php tools/test-api.php call POST customers/123/subscriptions '{"plan_id":12}' \
 *        --session <token> [--confirm]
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
        $opts = ['customer' => 0, 'session' => '', 'line1' => '', 'line2' => '', 'city' => '', 'state' => '', 'card-id' => 0];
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
        out($api->quote($quoteBody, $opts['session'] === '' ? null : $opts['session']), $app['logger']);
        $createBody = [
            'customer_id' => $opts['customer'],
            'subscriptions' => [array_merge($sub, [
                'start' => $start,
                'auto_renew' => $autoRenew,
            ])],
            'card' => ['card_id' => $opts['card-id']],
            'expected_total' => (int)($plans[0]['price'] ?? 0),
        ];
        echo "\nCreate request body (expected_total is a placeholder: paste the quote total):\n"
            . json_encode($app['logger']->redact($createBody), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        if (!$confirm) {
            echo "DRY RUN - the quote was sent, the create was not. Add --card-id <id> --confirm to create.\n";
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
    case 'zone':
        out($api->getZone((string)($argv[2] ?? '')), $app['logger']);
        break;
    case 'terms':
        out($api->getTerms(), $app['logger']);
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
        echo "Usage: php tools/test-api.php <lookup|send-code|check-code|customer|subscriptions|renewal|renew|plans|zone|add|terms|call> ...\n";
        echo "  call <METHOD> <path> [json] [--session TOKEN] [--confirm]  probe any endpoint\n";
        exit(1);
}
