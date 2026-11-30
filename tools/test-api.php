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
 *   php tools/test-api.php zone 11219
 *   php tools/test-api.php terms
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
    case 'zone':
        out($api->getZone((string)($argv[2] ?? '')), $app['logger']);
        break;
    case 'terms':
        out($api->getTerms(), $app['logger']);
        break;
    default:
        echo "Usage: php tools/test-api.php <lookup|send-code|check-code|customer|subscriptions|renewal|renew|zone|terms> ...\n";
        exit(1);
}
