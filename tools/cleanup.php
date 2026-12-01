<?php
/**
 * Scheduled maintenance for call state.
 *
 * A caller who simply hangs up mid-menu never reaches a terminal step, so the
 * responder cannot close that Dee Voch session or delete the state file. This
 * job does both: it closes the API session held by every expired state file,
 * then deletes the files.
 *
 * Run it from Windows Task Scheduler every 10 minutes:
 *
 *   "C:\php\php.exe" "d:\www\dvapp\tools\cleanup.php"
 *
 * Options (all optional):
 *   --status              show what is on disk, change nothing
 *   --no-close-sessions   delete expired files without closing API sessions
 *   --gen-key             print a fresh key for state.encryption_key
 *   --rewrite             re-write every state file with the current settings
 *                         (use after adding state.encryption_key)
 *   --quiet               no output except errors
 *
 * Never reachable over HTTP (tools/ is denied, and this refuses to run under
 * a web server SAPI).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../src/bootstrap.php';

$args = array_slice($argv ?? [], 1);
$has = static fn (string $flag): bool => in_array($flag, $args, true);
$quiet = $has('--quiet');

$say = static function (string $line) use ($quiet): void {
    if (!$quiet) {
        echo $line, PHP_EOL;
    }
};

if ($has('--gen-key')) {
    $key = base64_encode(random_bytes(32));
    $say('Add this to config/config.php as:');
    $say("    'state' => [");
    $say("        'encryption_key' => '" . $key . "',");
    $say('    ],');
    $say('');
    $say('Keep a copy somewhere safe: without it, existing state files cannot be read.');
    exit(0);
}

$app = dv_load();
/** @var Config $config */
$config = $app['config'];
/** @var Logger $logger */
$logger = $app['logger'];

$logFile = (string)$config->get('logging.admin_log', 'admin.log');
$state = new StateStore($config);

if ($state->isEncrypted() && !$state->encryptionUsable()) {
    fwrite(STDERR, "state.encryption_key is set but the sodium extension is not available." . PHP_EOL);
    exit(1);
}

if ($has('--status')) {
    $files = $state->files();
    $old = 0;
    $now = time();
    foreach ($files as $file) {
        if ($now - (int)@filemtime($file) > $state->ttl()) {
            $old++;
        }
    }
    $say('State files: ' . count($files) . ' (expired: ' . $old . ')');
    $say('Lifetime: ' . $state->ttl() . ' seconds after last activity');
    $say('At rest: ' . ($state->isEncrypted() ? 'encrypted' : 'plaintext (file permissions only)'));
    $say('Folder writable: ' . (is_writable($state->dir()) ? 'yes' : 'no'));
    exit(0);
}

if ($has('--rewrite')) {
    $done = 0;
    foreach ($state->files() as $file) {
        $key = basename($file, '.json');
        $data = $state->load($key);
        if ($data === null) {
            continue;
        }
        $state->save($key, $data);
        $done++;
    }
    $say('Re-wrote ' . $done . ' state file(s) with the current settings.');
    $logger->info($logFile, 'State files re-written', ['count' => $done, 'encrypted' => $state->isEncrypted()]);
    exit(0);
}

$closed = 0;
$failed = 0;
if (!$has('--no-close-sessions')) {
    $api = new DeeVochApi($config, $logger);
    foreach ($state->expiredSessions() as $session) {
        $res = $api->closeSession($session['token']);
        if ($res['ok']) {
            $closed++;
        } else {
            $failed++;
        }
    }
}

$removed = $state->cleanup();

// Marker so the dashboard can show when this last ran.
@touch(rtrim($state->dir(), '/\\') . DIRECTORY_SEPARATOR . '.last-cleanup');

$logger->info($logFile, 'Scheduled state cleanup', [
    'removed' => $removed,
    'sessions_closed' => $closed,
    'sessions_failed' => $failed,
]);

$say('Removed ' . $removed . ' expired state file(s); closed ' . $closed . ' leaked API session(s)'
    . ($failed > 0 ? '; ' . $failed . ' could not be closed' : '') . '.');

exit(0);
