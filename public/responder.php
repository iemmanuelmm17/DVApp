<?php
/**
 * NetSapiens Web Responder entry point.
 *
 * NetSapiens Core POSTs here (Dial Translation "To Web" + <HttpMethod=POST>)
 * with URL parameters: NmsAni, NmsDnis, OrigCallID, TermCallID, Digits,
 * SpeechResult, ... We always return XML verbs (Response/Say/Play/Gather/
 * Forward/Hangup). See README.md for the NetSapiens setup.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

$app = dv_load();
$config = $app['config'];
$logger = $app['logger'];

$logFile = (string)$config->get('logging.ivr_log', 'ivr.log');

/**
 * Reject a request before any work is done. Always answers with XML, because
 * the caller is a phone switch, not a browser.
 */
$reject = static function (string $reason, int $status = 403) use ($logger, $logFile): void {
    $logger->warning($logFile, 'Responder rejected', ['reason' => $reason]);
    http_response_code($status);
    header('Content-Type: application/xml; charset=UTF-8');
    header('Cache-Control: no-store');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<Response><Hangup/></Response>' . "\n";
    exit;
};

// IP allowlist: the addresses NetSapiens posts from. Empty list = allow all
// (fine for local testing, not for a public server).
$allowedIps = $config->get('netsapiens.allowed_ips', []);
if (is_array($allowedIps) && $allowedIps !== []) {
    // Only trust X-Forwarded-For when explicitly configured (behind a proxy).
    $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ((bool)$config->get('netsapiens.trust_forwarded_for', false)) {
        $forwarded = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($forwarded !== '') {
            $clientIp = trim(explode(',', $forwarded)[0]);
        }
    }
    if (!dv_ip_allowed($clientIp, array_values(array_map('strval', $allowedIps)))) {
        $reject('ip not allowed');
    }
}

// NetSapiens HttpSecret check (set netsapiens.http_secret in config). This is
// what stops anyone who can reach the URL from driving the IVR: without it,
// codes could be requested for arbitrary numbers and the shared 120 req/min
// API budget could be burned from the outside.
// $_REQUEST is deliberately not used anywhere in this file: it also contains
// cookies, so a caller-supplied cookie could impersonate a URL parameter.
$secret = (string)$config->get('netsapiens.http_secret', '');
if ($secret !== '') {
    $given = (string)($_POST['HttpSecret'] ?? $_GET['HttpSecret'] ?? $_SERVER['HTTP_X_HTTP_SECRET'] ?? '');
    if (!hash_equals($secret, $given)) {
        $reject('bad secret');
    }
} else {
    // Not fatal (a fresh install must still be testable), and shown as a red
    // banner in the admin UI. Logged at most once an hour so a busy line does
    // not fill ivr.log with the same line every step.
    $marker = rtrim((string)$config->get('state.dir', __DIR__ . '/../storage/state'), '/\\')
        . DIRECTORY_SEPARATOR . '.missing-secret-warning';
    $interval = max(60, (int)$config->get('netsapiens.secret_warning_interval', 3600));
    if (!is_file($marker) || (time() - (int)@filemtime($marker)) > $interval) {
        $logger->warning($logFile, 'netsapiens.http_secret is empty: the responder accepts unsigned requests');
        @touch($marker);
    }
}

// NetSapiens posts parameters in the URL (GET) or POST body depending on
// the HttpMethod token. Accept both, plus a JSON body for testing.
$params = [];
foreach (['NmsAni', 'NmsDnis', 'AccountUser', 'AccountDomain', 'AccountLastDial', 'Digits', 'SpeechResult', 'OrigCallID', 'TermCallID', 'ToUser', 'ToDomain', 'step', 'dv_session', 'Event', 'CallState'] as $name) {
    // POST body first, then query string; never cookies.
    if (isset($_POST[$name]) && is_scalar($_POST[$name])) {
        $params[$name] = (string)$_POST[$name];
    } elseif (isset($_GET[$name]) && is_scalar($_GET[$name])) {
        $params[$name] = (string)$_GET[$name];
    }
}
// A JSON body is a testing convenience, and it can set any parameter at all
// (including Digits). Off unless explicitly enabled, so a public responder
// only ever reads the parameters NetSapiens sends.
if ((bool)$config->get('netsapiens.allow_json_body', false)
    && str_contains((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    $raw = (string)@file_get_contents('php://input');
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        foreach ($decoded as $k => $v) {
            if (is_scalar($v)) {
                $params[(string)$k] = (string)$v;
            }
        }
    }
}

// NetSapiens always sends OrigCallID and TermCallID; the call state is keyed by
// them. Without either one, every call from a number would share one state
// file (and a request with no number at all would share a single "anonymous"
// state). Refuse those instead of guessing.
$hasCallId = trim((string)($params['OrigCallID'] ?? '')) !== ''
    || trim((string)($params['TermCallID'] ?? '')) !== '';
if (!$hasCallId && (bool)$config->get('netsapiens.require_call_id', true)) {
    $reject('no call id', 400);
}

$api = new DeeVochApi($config, $logger);
$state = new StateStore($config);
$xml = new Xml($config);
$zipLookup = new ZipLookup($config, $api, $logger);
$flow = new Flow($config, $app['scripts'], $api, $state, $logger, $xml, $zipLookup);

try {
    $response = $flow->handle($params);
} catch (Throwable $e) {
    $logger->error((string)$config->get('logging.error_log', 'errors.log'), 'Responder exception', ['message' => $e->getMessage()]);
    // Fallback: use the configured "error_generic" prompt and defaults, then
    // forward to the office (or hang up when no transfer number is set).
    $fallbackText = (string)($app['scripts']['error_generic']['en']['text'] ?? 'Something went wrong. I will transfer you to our office.');
    $verbs = [
        $xml->say(
            $fallbackText,
            (string)$config->get('audio.tts_default_language', 'en-US'),
            (string)$config->get('audio.tts_default_voice', 'male')
        ),
    ];
    $transferNumber = trim((string)$config->get('flow.transfer_number', ''));
    $verbs[] = $transferNumber !== '' ? $xml->forward($transferNumber) : $xml->hangup();
    $response = $xml->response($verbs);
}

header('Content-Type: application/xml; charset=UTF-8');
header('Cache-Control: no-store');
echo $response;
