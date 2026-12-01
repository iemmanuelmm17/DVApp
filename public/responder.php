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

// Optional NetSapiens HttpSecret check (set netsapiens.http_secret in config).
// $_REQUEST is deliberately not used anywhere in this file: it also contains
// cookies, so a caller-supplied cookie could impersonate a URL parameter.
$secret = (string)$config->get('netsapiens.http_secret', '');
if ($secret !== '') {
    $given = (string)($_POST['HttpSecret'] ?? $_GET['HttpSecret'] ?? $_SERVER['HTTP_X_HTTP_SECRET'] ?? '');
    if (!hash_equals($secret, $given)) {
        $logger->warning($logFile, 'Responder rejected (bad secret)');
        http_response_code(403);
        header('Content-Type: application/xml; charset=UTF-8');
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<Response><Hangup/></Response>' . "\n";
        exit;
    }
}

// NetSapiens posts parameters in the URL (GET) or POST body depending on
// the HttpMethod token. Accept both, plus a JSON body for testing.
$params = [];
foreach (['NmsAni', 'NmsDnis', 'AccountUser', 'AccountDomain', 'AccountLastDial', 'Digits', 'SpeechResult', 'OrigCallID', 'TermCallID', 'ToUser', 'ToDomain', 'step', 'dv_session'] as $name) {
    // POST body first, then query string; never cookies.
    if (isset($_POST[$name]) && is_scalar($_POST[$name])) {
        $params[$name] = (string)$_POST[$name];
    } elseif (isset($_GET[$name]) && is_scalar($_GET[$name])) {
        $params[$name] = (string)$_GET[$name];
    }
}
if (str_contains((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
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
