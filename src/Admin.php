<?php
/**
 * Admin web UI: login, dashboard, API tester, logs, scripts, call simulator.
 * All pages except login require the text-file login (see Auth).
 */

declare(strict_types=1);

final class Admin
{
    private Config $config;
    /** @var array<string,mixed> */
    private array $scripts;
    private Logger $logger;
    private DeeVochApi $api;
    private Auth $auth;
    private StateStore $state;
    private Flow $flow;
    private AudioConverter $audio;
    private Xml $xml;

    /** @param array<string,mixed> $scripts */
    public function __construct(Config $config, array $scripts, Logger $logger, DeeVochApi $api, Auth $auth, StateStore $state, Flow $flow, AudioConverter $audio, Xml $xml)
    {
        $this->config = $config;
        $this->scripts = $scripts;
        $this->logger = $logger;
        $this->api = $api;
        $this->auth = $auth;
        $this->state = $state;
        $this->flow = $flow;
        $this->audio = $audio;
        $this->xml = $xml;
    }

    /** Build marker, so it is obvious which copy of the files is live. */
    private function version(): string
    {
        $file = __DIR__ . '/../VERSION';
        $v = is_file($file) ? trim((string)@file_get_contents($file)) : '';
        if ($v === '') {
            $v = 'unknown';
        }
        // Also show when this copy of the UI code was last modified.
        $mtime = @filemtime(__FILE__);
        return $v . ($mtime !== false ? ' (' . date('Y-m-d H:i', $mtime) . ')' : '');
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private function layout(string $title, string $body): string
    {
        $user = '';
        $this->auth->startSession();
        if (!empty($_SESSION['dv_admin_user'])) {
            $user = ' — ' . $this->esc((string)$_SESSION['dv_admin_user']);
        }
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $this->esc($title) . ' — DVApp</title>'
            . '<style>body{font-family:system-ui,sans-serif;max-width:960px;margin:2rem auto;padding:0 1rem;line-height:1.5}'
            . 'nav a{margin-right:1rem}pre{background:#f4f4f4;padding:1rem;overflow:auto}'
            . 'table{border-collapse:collapse;width:100%}td,th{border:1px solid #ccc;padding:.4rem;text-align:left;vertical-align:top}'
            . 'input,select,textarea{padding:.4rem;margin:.2rem 0}button{padding:.5rem 1rem;cursor:pointer}'
            . '.card{border:1px solid #ddd;border-radius:8px;padding:1rem;margin:1rem 0}.muted{color:#666}</style></head>'
            . '<body><h1>DVApp — ' . $this->esc($title) . '</h1>'
            . '<nav><a href="index.php">Dashboard</a><a href="index.php?page=api">API tester</a>'
            . '<a href="index.php?page=logs">Logs</a><a href="index.php?page=scripts">Scripts</a>'
            . '<a href="index.php?page=flow">Call flow</a>'
            . '<a href="index.php?page=simulate">Call simulator</a>'
            . '<form method="post" action="index.php?page=logout" style="display:inline"><input type="hidden" name="csrf" value="' . $this->esc($this->auth->csrfToken()) . '"><button type="submit">Logout' . $user . '</button></form></nav><hr>'
            . $body
            . '<hr><p class="muted">DVApp build ' . $this->esc($this->version()) . ' · loaded from ' . $this->esc(__DIR__) . '</p></body></html>';
    }

    public function handle(): string
    {
        $page = (string)($_GET['page'] ?? 'dashboard');
        $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');

        if ($page === 'logout' && $method === 'POST') {
            if ($this->auth->csrfValid((string)($_POST['csrf'] ?? ''))) {
                $this->auth->logout();
            }
            header('Location: index.php');
            return '';
        }

        if ($page === 'login' || !$this->auth->isLoggedIn()) {
            return $this->loginPage($method);
        }

        return match ($page) {
            'api' => $this->apiPage($method),
            'logs' => $this->logsPage(),
            'scripts' => $this->scriptsPage($method),
            'flow' => $this->flowPage(),
            'simulate' => $this->simulatePage($method),
            'cleanup' => $this->cleanupPage($method),
            default => $this->dashboardPage(),
        };
    }

    private function loginPage(string $method): string
    {
        $error = '';
        if ($method === 'POST') {
            if ($this->auth->tooManyAttempts()) {
                $error = 'Too many attempts. Try again in 15 minutes.';
            } elseif ($this->auth->check((string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''))) {
                $this->auth->clearAttempts();
                $this->auth->login((string)$_POST['username']);
                $this->logger->info((string)$this->config->get('logging.admin_log', 'admin.log'), 'Admin login', ['user' => (string)$_POST['username']]);
                header('Location: index.php');
                return '';
            } else {
                $this->auth->recordAttempt();
                $this->logger->warning((string)$this->config->get('logging.admin_log', 'admin.log'), 'Admin login failed', ['user' => (string)($_POST['username'] ?? '')]);
                $error = 'Invalid username or password.';
            }
        }
        $users = $this->auth->loadUsers();
        $hint = $users === []
            ? '<p class="muted">No users found. Copy config/users.txt.example to config/users.txt and edit it.</p>'
            : '';
        return $this->layout('Login',
            ($error !== '' ? '<p><strong>' . $this->esc($error) . '</strong></p>' : '')
            . $hint
            . '<form method="post" action="index.php?page=login">'
            . '<label>Username<br><input name="username" required autocomplete="username"></label><br>'
            . '<label>Password<br><input name="password" type="password" required autocomplete="current-password"></label><br>'
            . '<button type="submit">Login</button></form>');
    }

    private function dashboardPage(): string
    {
        $apiKeySet = (string)$this->config->get('deevoch_api.api_key', '') !== '';
        $users = $this->auth->loadUsers();
        $logDir = $this->logger->logDir();
        $stateDir = (string)$this->config->get('state.dir', '');
        $langs = $this->config->languages();
        $langRows = '';
        foreach ($langs as $lang) {
            $langRows .= '<tr><td>' . $this->esc((string)($lang['option'] ?? '')) . '</td><td>'
                . $this->esc((string)($lang['label'] ?? '')) . '</td><td>'
                . $this->esc((string)($lang['key'] ?? '')) . '</td><td>'
                . $this->esc((string)($lang['tts_language'] ?? '')) . '</td></tr>';
        }
        $body = '<div class="card"><h2>System</h2><table>'
            . '<tr><th>Build</th><td>' . $this->esc($this->version()) . '</td></tr>'
            . '<tr><th>PHP</th><td>' . $this->esc(PHP_VERSION) . '</td></tr>'
            . '<tr><th>API base URL</th><td>' . $this->esc((string)$this->config->get('deevoch_api.base_url', '')) . '</td></tr>'
            . '<tr><th>API key</th><td>' . ($apiKeySet ? 'set' : '<strong>NOT SET — edit config/config.php</strong>') . '</td></tr>'
            . '<tr><th>Card taking (new cards)</th><td>' . ((bool)$this->config->get('features.card_taking_enabled', false) ? 'ENABLED' : 'disabled') . '</td></tr>'
            . '<tr><th>ZIP lookup (address)</th><td>' . $this->esc((string)$this->config->get('address.zip_lookup', 'auto')) . '</td></tr>'
            . '<tr><th>Renewal charge (card on file)</th><td>' . ((bool)$this->config->get('features.renewal_charge_enabled', true) ? 'enabled — ' : 'disabled — ')
            . $this->esc((string)$this->config->get('renewal.method', 'POST') . ' ' . (string)$this->config->get('renewal.path', '')) . '</td></tr>'
            . '<tr><th>Admin users</th><td>' . count($users) . ' (file: ' . $this->esc($this->auth->usersFile()) . ')</td></tr>'
            . '<tr><th>Log dir writable</th><td>' . (is_writable($logDir) ? 'yes' : 'NO — check permissions') . '</td></tr>'
            . '<tr><th>State dir writable</th><td>' . (is_writable($stateDir) ? 'yes' : 'NO — check permissions') . '</td></tr>'
            . '</table></div>'
            . '<div class="card"><h2>Languages (phone menu)</h2><table><tr><th>Option</th><th>Label</th><th>Key</th><th>TTS language</th></tr>'
            . '<tr><td colspan="4" class="muted">Read-only here — change languages and voice in config/config.php.</td></tr>'
            . $langRows . '</table></div>'
            . '<div class="card"><h2>Maintenance</h2>'
            . '<form method="post" action="index.php?page=cleanup"><input type="hidden" name="csrf" value="' . $this->esc($this->auth->csrfToken()) . '"><button type="submit">Clean expired call state</button></form>'
            . '<p class="muted">Responder: responder.php — point NetSapiens “To Web” at its full URL. See README.md for dial-translation setup.</p></div>';
        return $this->layout('Dashboard', $body);
    }

    private function cleanupPage(string $method): string
    {
        if ($method === 'POST' && $this->auth->csrfValid((string)($_POST['csrf'] ?? ''))) {
            $removed = $this->state->cleanup();
            return $this->layout('Cleanup', '<p>Removed ' . (int)$removed . ' expired state file(s).</p><p><a href="index.php">Back to dashboard</a></p>');
        }
        header('Location: index.php');
        return '';
    }

    private function apiPage(string $method): string
    {
        $result = '';
        if ($method === 'POST') {
            if (!$this->auth->csrfValid((string)($_POST['csrf'] ?? ''))) {
                $result = '<p><strong>Invalid CSRF token.</strong></p>';
            } else {
                $httpMethod = strtoupper((string)($_POST['method'] ?? 'GET'));
                $path = trim((string)($_POST['path'] ?? 'terms'));
                $bodyJson = trim((string)($_POST['body'] ?? ''));
                $body = null;
                if ($bodyJson !== '') {
                    $body = json_decode($bodyJson, true);
                    if (!is_array($body)) {
                        $result = '<p><strong>Body is not valid JSON.</strong></p>';
                    }
                }
                if ($result === '') {
                    $session = trim((string)($_POST['session_token'] ?? ''));
                    $res = $this->api->request($httpMethod, $path, $body, $session !== '' ? $session : null);
                    $result = '<p>Status: ' . (int)$res['status'] . ' — ' . ($res['ok'] ? 'OK' : 'Error ' . $this->esc((string)($res['error']['code'] ?? ''))) . '</p>'
                        . '<pre>' . $this->esc(json_encode($this->logger->redact($res['raw']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '(no body)') . '</pre>';
                }
            }
        }
        $body = '<p>Test Dee Voch phone API calls. Responses are logged (redacted) to api.log.</p>'
            . '<form method="post" action="index.php?page=api">'
            . '<input type="hidden" name="csrf" value="' . $this->esc($this->auth->csrfToken()) . '">'
            . '<label>Method <select name="method"><option>GET</option><option>POST</option><option>PATCH</option><option>PUT</option><option>DELETE</option></select></label> '
            . '<label>Path <input name="path" value="terms" size="40"></label><br>'
            . '<label>Session token (optional) <input name="session_token" size="50"></label><br>'
            . '<label>Body (JSON, optional)<br><textarea name="body" rows="6" cols="80" placeholder=\'{"phone":"7185550199"}\'></textarea></label><br>'
            . '<button type="submit">Send</button></form>' . $result;
        return $this->layout('API tester', $body);
    }

    private function logsPage(): string
    {
        $files = [
            (string)$this->config->get('logging.ivr_log', 'ivr.log'),
            (string)$this->config->get('logging.api_log', 'api.log'),
            (string)$this->config->get('logging.admin_log', 'admin.log'),
            (string)$this->config->get('logging.error_log', 'errors.log'),
        ];
        $selected = (string)($_GET['file'] ?? $files[0]);
        if (!in_array($selected, $files, true)) {
            $selected = $files[0];
        }
        $options = '';
        foreach ($files as $file) {
            $options .= '<option value="' . $this->esc($file) . '"' . ($file === $selected ? ' selected' : '') . '>' . $this->esc($file) . '</option>';
        }
        $body = '<form method="get" action="index.php"><input type="hidden" name="page" value="logs">'
            . '<label>Log file <select name="file">' . $options . '</select></label> <button type="submit">View</button></form>'
            . '<pre>' . $this->esc($this->logger->tail($selected, 300)) . '</pre>';
        return $this->layout('Logs', $body);
    }

    private function scriptsPage(string $method): string
    {
        $message = '';
        $error = '';

        // --- Save edited TTS/WAV scripts --------------------------------
        if ($method === 'POST' && (string)($_POST['action'] ?? '') === 'save_scripts') {
            if (!$this->auth->csrfValid((string)($_POST['csrf'] ?? ''))) {
                $error = 'Invalid CSRF token.';
            } else {
                [$ok, $msg] = $this->saveScriptsFromPost();
                if ($ok) {
                    $message = $msg;
                } else {
                    $error = $msg;
                }
            }
        }

        // --- Upload + convert audio --------------------------------------
        if ($method === 'POST' && (string)($_POST['action'] ?? '') === 'upload_audio') {
            if (!$this->auth->csrfValid((string)($_POST['csrf'] ?? ''))) {
                $error = 'Invalid CSRF token.';
            } else {
                [$ok, $msg] = $this->handleAudioUpload();
                if ($ok) {
                    $message = $msg;
                } else {
                    $error = $msg;
                }
            }
        }

        // --- Delete an uploaded WAV --------------------------------------
        if ($method === 'POST' && (string)($_POST['action'] ?? '') === 'delete_audio') {
            if (!$this->auth->csrfValid((string)($_POST['csrf'] ?? ''))) {
                $error = 'Invalid CSRF token.';
            } else {
                [$ok, $msg] = $this->handleAudioDelete((string)($_POST['file'] ?? ''));
                if ($ok) {
                    $message = $msg;
                } else {
                    $error = $msg;
                }
            }
        }

        $uploadDir = (string)$this->config->get('audio.upload_dir', __DIR__ . '/../public/audio');
        $encoding = (string)$this->config->get('audio.target_encoding', 'pcm_s16le');
        $rate = (int)$this->config->get('audio.target_sample_rate', 8000);
        $channels = (int)$this->config->get('audio.target_channels', 1);
        $maxMb = (int)$this->config->get('audio.upload_max_mb', 10);

        $audioFiles = '';
        $files = glob(rtrim($uploadDir, '/\\') . DIRECTORY_SEPARATOR . '*.wav') ?: [];
        sort($files);
        // Names for the WAV dropdowns. Rebuilt on every page load, so a new
        // upload shows up in the dropdown immediately after it finishes.
        $wavNames = array_map(static fn(string $f): string => basename($f), $files);
        // Which prompts currently point at each uploaded file.
        $usedBy = [];
        foreach ($this->scripts as $key => $byLang) {
            if (!is_array($byLang)) {
                continue;
            }
            foreach ($byLang as $lang => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $ref = basename((string)($entry['file'] ?? ''));
                if ($ref !== '') {
                    $usedBy[$ref][] = $key . ' / ' . $lang;
                }
            }
        }

        if ($files === []) {
            $audioFiles = '<p class="muted">No WAV files yet. Upload one above, then pick it in a script.</p>';
        } else {
            $audioFiles = '<table><tr><th>File</th><th>Size</th><th>Used by</th><th>Modified</th><th>Delete</th></tr>';
            foreach ($files as $fileName) {
                $base = basename($fileName);
                $used = $usedBy[$base] ?? [];
                $usedText = $used === [] ? '<span class="muted">not used</span>' : $this->esc(implode(', ', $used));
                // Confirmation text, shown before the delete goes ahead.
                $confirm = 'Permanently delete "' . $base . '"?'
                    . "\n\nThis cannot be undone. The file is removed from public/audio/ "
                    . 'and any prompt using it will stop playing it.'
                    . ($used === []
                        ? "\n\nNo prompts are using it."
                        : "\n\nUsed by: " . implode(', ', $used));
                $audioFiles .= '<tr><td>' . $this->esc($base) . '</td><td>'
                    . $this->esc(number_format(((int)@filesize($fileName)) / 1024, 1) . ' KB') . '</td><td>'
                    . $usedText . '</td><td>'
                    . $this->esc(date('Y-m-d H:i', (int)@filemtime($fileName))) . '</td><td>'
                    . '<form method="post" action="index.php?page=scripts" data-confirm="' . $this->esc($confirm) . '" style="margin:0">'
                    . '<input type="hidden" name="csrf" value="' . $this->esc($this->auth->csrfToken()) . '">'
                    . '<input type="hidden" name="action" value="delete_audio">'
                    . '<input type="hidden" name="file" value="' . $this->esc($base) . '">'
                    . '<button type="submit">Delete</button></form></td></tr>';
            }
            $audioFiles .= '</table>';
        }

        $uploadForm = '<div class="card"><h2>Upload audio (WAV)</h2>'
            . '<p>Upload a <code>.wav</code> file. It is converted to NetSapiens format: '
            . $channels . ' channel (mono), ' . $rate . ' Hz, encoding <code>' . $this->esc($encoding) . '</code> '
            . '(16-bit PCM; PCMU/PCMA needs ffmpeg). Max ' . $maxMb . ' MB. '
            . 'Converted files land in <code>public/audio/</code>.</p>'
            . '<form method="post" action="index.php?page=scripts" enctype="multipart/form-data">'
            . '<input type="hidden" name="csrf" value="' . $this->esc($this->auth->csrfToken()) . '">'
            . '<input type="hidden" name="action" value="upload_audio">'
            . '<input type="file" name="audio" accept=".wav,audio/wav,audio/x-wav" required> '
            . '<button type="submit">Upload &amp; convert</button></form>'
            . '<p class="muted"><strong>Deleting a WAV is permanent.</strong> Deleted files cannot be '
            . 'recovered — you would have to upload and convert them again.</p>'
            . $audioFiles
            . '<script>document.querySelectorAll("form[data-confirm]").forEach(function(f){'
            . 'f.addEventListener("submit",function(e){if(!window.confirm(f.getAttribute("data-confirm"))){e.preventDefault();}});'
            . '});</script></div>';

        // --- Scripts editor ----------------------------------------------
        $rows = '';
        foreach ($this->scripts as $key => $byLang) {
            if (!is_array($byLang)) {
                continue;
            }
            foreach ($byLang as $lang => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $type = (string)($entry['type'] ?? $this->config->get('audio.default_type', 'tts'));
                $text = (string)($entry['text'] ?? '');
                $file = (string)($entry['file'] ?? '');
                $name = 'scripts[' . $key . '][' . $lang . ']';
                // WAV choices: every uploaded file, plus the current value in
                // case it points at a file not in the upload folder.
                $choices = $wavNames;
                if ($file !== '' && !in_array($file, $choices, true)) {
                    $choices[] = $file;
                }
                $fileOptions = '';
                foreach ($choices as $choice) {
                    $fileOptions .= '<option value="' . $this->esc($choice) . '"'
                        . ($choice === $file ? ' selected' : '') . '>' . $this->esc($choice) . '</option>';
                }
                $preview = $type === 'wav' && $file !== ''
                    ? $this->xml->play($this->xml->wavUrl($file))
                    : $this->xml->say($text !== '' ? $text : '(empty)');
                $rows .= '<tr><td>' . $this->esc((string)$key) . '</td><td>' . $this->esc((string)$lang) . '</td>'
                    . '<td><select name="' . $this->esc($name) . '[type]" class="type-select">'
                    . '<option value="tts"' . ($type === 'tts' ? ' selected' : '') . '>TTS</option>'
                    . '<option value="wav"' . ($type === 'wav' ? ' selected' : '') . '>WAV</option></select></td>'
                    . '<td><textarea name="' . $this->esc($name) . '[text]" rows="2" cols="45" class="text-field">' . $this->esc($text) . '</textarea>'
                    . '<select name="' . $this->esc($name) . '[file]" class="file-field">'
                    . '<option value="">— choose a WAV —</option>' . $fileOptions . '</select></td>'
                    . '<td><code>' . $this->esc($preview) . '</code></td></tr>';
            }
        }

        $editor = '<div class="card"><h2>Prompt scripts (TTS / WAV)</h2>'
            . '<p>Edit text for TTS, or pick a WAV file. Saving writes <code>config/scripts.php</code> '
            . '(a backup is kept as <code>config/scripts.php.bak</code>). '
            . 'Add new keys/languages by editing the file directly.</p>'
            . '<form method="post" action="index.php?page=scripts">'
            . '<input type="hidden" name="csrf" value="' . $this->esc($this->auth->csrfToken()) . '">'
            . '<input type="hidden" name="action" value="save_scripts">'
            . '<table><tr><th>Key</th><th>Lang</th><th>Type</th><th>Text (TTS) / WAV file</th><th>Preview XML</th></tr>'
            . $rows . '</table>'
            . '<p><button type="submit">Save scripts</button></p></form>'
            . '<script>document.querySelectorAll(".type-select").forEach(function(s){function t(){var r=s.closest("tr");r.querySelector(".text-field").style.display=s.value==="tts"?"":"none";r.querySelector(".file-field").style.display=s.value==="wav"?"":"none";}s.addEventListener("change",t);t();});</script></div>';

        $flash = ($message !== '' ? '<p><strong>' . $this->esc($message) . '</strong></p>' : '')
            . ($error !== '' ? '<p><strong>' . $this->esc($error) . '</strong></p>' : '');

        return $this->layout('Scripts', $flash . $uploadForm . $editor);
    }

    /** @return array{0:bool,1:string} */
    private function saveScriptsFromPost(): array
    {
        $posted = $_POST['scripts'] ?? null;
        if (!is_array($posted)) {
            return [false, 'No scripts submitted.'];
        }
        $new = [];
        foreach ($this->scripts as $key => $byLang) {
            if (!is_array($byLang)) {
                continue;
            }
            $new[(string)$key] = [];
            foreach ($byLang as $lang => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $input = $posted[(string)$key][(string)$lang] ?? null;
                if (!is_array($input)) {
                    return [false, 'Missing data for ' . $key . ' / ' . $lang . '.'];
                }
                $type = (string)($input['type'] ?? 'tts');
                if (!in_array($type, ['tts', 'wav'], true)) {
                    return [false, 'Invalid type for ' . $key . ' / ' . $lang . '.'];
                }
                $text = trim((string)($input['text'] ?? ''));
                $file = trim((string)($input['file'] ?? ''));
                if ($type === 'tts' && $text === '') {
                    return [false, 'TTS text is empty for ' . $key . ' / ' . $lang . '.'];
                }
                if ($type === 'wav' && $file === '') {
                    return [false, 'WAV file is empty for ' . $key . ' / ' . $lang . '.'];
                }
                $entryOut = ['type' => $type];
                if ($type === 'tts') {
                    $entryOut['text'] = $text;
                } else {
                    $entryOut['file'] = $file;
                }
                // Voice/language are not part of a script any more: they come
                // from config/config.php (languages[] / audio.tts_default_*),
                // so they are dropped here and never written back.
                $new[(string)$key][(string)$lang] = $entryOut;
            }
        }

        $scriptsFile = __DIR__ . '/../config/scripts.php';
        if (is_file($scriptsFile)) {
            @copy($scriptsFile, $scriptsFile . '.bak');
        }
        $exported = var_export($new, true);
        $header = "<?php\n/**\n * DVApp prompt scripts — edited via web UI on " . date('Y-m-d H:i:s')
            . ".\n * Backup of previous version: config/scripts.php.bak\n *\n * Format per script: 'key' => ['en' => ['type' => 'tts', 'text' => '...'], ...]\n * type: 'tts' (<Say>) or 'wav' (<Play> with 'file').\n * Voice and language are NOT set per script — they come from the languages[]\n * list and audio.tts_default_* in config/config.php.\n * Placeholders: {name} {phone} {email} {count} {options} {plan} {status}\n * {start} {end} {address} {auto_renew} {card} {price} {currency}\n * {warnings} {attempts_left} {message} {zip}\n */\n\ndeclare(strict_types=1);\n\nreturn " . $exported . ";\n";
        if (@file_put_contents($scriptsFile, $header) === false) {
            return [false, 'Could not write config/scripts.php. Check file permissions.'];
        }
        $this->scripts = $new;
        $this->logger->info((string)$this->config->get('logging.admin_log', 'admin.log'), 'Scripts saved via web UI');
        return [true, 'Scripts saved to config/scripts.php (backup: config/scripts.php.bak).'];
    }

    /**
     * Permanently remove an uploaded WAV from the audio folder.
     * Refuses anything that is not a plain .wav name inside that folder.
     * @return array{0:bool,1:string}
     */
    private function handleAudioDelete(string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            return [false, 'No file name supplied.'];
        }
        // No paths, no traversal, only plain .wav names.
        if ($name !== basename($name) || str_contains($name, '..') || str_contains($name, '/') || str_contains($name, '\\')) {
            return [false, 'Invalid file name.'];
        }
        if (!preg_match('/\.[wW][aA][vV]$/', $name)) {
            return [false, 'Only .wav files can be deleted here.'];
        }
        $uploadDir = (string)$this->config->get('audio.upload_dir', __DIR__ . '/../public/audio');
        $dir = realpath($uploadDir);
        if ($dir === false) {
            return [false, 'Audio folder not found.'];
        }
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            return [false, 'File not found: ' . $name];
        }
        // Final guard: the resolved file must sit directly in the audio folder.
        if (dirname($real) !== $dir) {
            return [false, 'Refusing to delete a file outside the audio folder.'];
        }
        $size = (int)@filesize($real);
        if (!@unlink($real)) {
            return [false, 'Could not delete ' . $name . '. Close any program using it and try again.'];
        }
        $this->logger->info(
            (string)$this->config->get('logging.admin_log', 'admin.log'),
            'Audio deleted',
            ['file' => $name, 'bytes' => $size]
        );

        // Prompts still pointing at the file now play nothing.
        $stillUsed = [];
        foreach ($this->scripts as $key => $byLang) {
            if (!is_array($byLang)) {
                continue;
            }
            foreach ($byLang as $lang => $entry) {
                if (is_array($entry) && basename((string)($entry['file'] ?? '')) === $name) {
                    $stillUsed[] = $key . ' / ' . $lang;
                }
            }
        }
        $message = 'Deleted ' . $name . ' permanently.';
        if ($stillUsed !== []) {
            $message .= ' Heads up — these prompts still point at it and need a new file or a switch to TTS: '
                . implode(', ', $stillUsed) . '.';
        }
        return [true, $message];
    }

    /** @return array{0:bool,1:string} */
    private function handleAudioUpload(): array
    {
        $file = $_FILES['audio'] ?? null;
        if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return [false, 'No audio file uploaded.'];
        }
        $maxMb = (int)$this->config->get('audio.upload_max_mb', 10);
        if ((int)($file['size'] ?? 0) > $maxMb * 1024 * 1024) {
            return [false, 'File too large (max ' . $maxMb . ' MB).'];
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        if (!is_uploaded_file($tmp)) {
            return [false, 'Upload failed.'];
        }
        // WAV magic check (RIFF....WAVE).
        $head = @file_get_contents($tmp, false, null, 0, 12);
        if ($head === false || substr($head, 0, 4) !== 'RIFF' || substr($head, 8, 4) !== 'WAVE') {
            return [false, 'Not a WAV file. Upload a .wav file.'];
        }
        $uploadDir = (string)$this->config->get('audio.upload_dir', __DIR__ . '/../public/audio');
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0770, true);
        }
        $name = AudioConverter::safeWavName((string)($file['name'] ?? 'audio.wav'));
        $dest = rtrim($uploadDir, '/\\') . DIRECTORY_SEPARATOR . $name;
        $result = $this->audio->convert($tmp, $dest);
        if (!$result['ok']) {
            return [false, $result['message']];
        }
        $this->logger->info((string)$this->config->get('logging.admin_log', 'admin.log'), 'Audio uploaded', ['file' => $name, 'method' => $result['method']]);
        return [true, 'Uploaded ' . $name . ' — ' . $result['message'] . ' Now pick it in a WAV script above.'];
    }

    /**
     * Call flow tab: the plain-language chart (what the caller hears) and the
     * technical chart, rendered from docs/*.mmd.
     */
    private function flowPage(): string
    {
        $docsDir = __DIR__ . '/../docs';
        $endUser = @file_get_contents($docsDir . '/flow-enduser.mmd');
        $technical = @file_get_contents($docsDir . '/flow.mmd');
        $endUser = is_string($endUser) ? trim($endUser) : '';
        $technical = is_string($technical) ? trim($technical) : '';

        if ($endUser === '' && $technical === '') {
            return $this->layout('Call flow', '<p><strong>docs/flow-enduser.mmd and docs/flow.mmd were not found.</strong></p>');
        }

        $section = static function (string $title, string $hint, string $src): string {
            if ($src === '') {
                return '<div class="card"><h2>' . $title . '</h2><p class="muted">File not found.</p></div>';
            }
            $safe = htmlspecialchars($src, ENT_QUOTES, 'UTF-8');
            return '<div class="card"><h2>' . $title . '</h2><p class="muted">' . $hint . '</p>'
                . '<div class="diagram"><pre class="mermaid">' . $safe . '</pre></div>'
                . '<details><summary>Show diagram source (edit in docs/)</summary><pre>' . $safe . '</pre></details></div>';
        };

        $body = '<p>These charts are generated from the Mermaid files in <code>docs/</code>.</p>'
            . $section('End-user view', 'Plain language: what the caller hears at each step. Safe to share with staff and testers.', $endUser)
            . $section('Technical view', 'Same call, with the API calls and step names.', $technical)
            . '<script src="https://cdn.jsdelivr.net/npm/mermaid@11/dist/mermaid.min.js"></script>'
            . '<script>if(window.mermaid){mermaid.initialize({startOnLoad:true,theme:"default",flowchart:{useMaxWidth:true}});}'
            . 'else{document.querySelectorAll(".mermaid").forEach(function(p){p.insertAdjacentHTML("afterend","<p class=\\"muted\\">Diagram library could not load (no internet?). Use the source below.</p>");});}</script>';

        return $this->layout('Call flow', $body);
    }

    private function simulatePage(string $method): string
    {
        $result = '';
        if ($method === 'POST') {
            if (!$this->auth->csrfValid((string)($_POST['csrf'] ?? ''))) {
                $result = '<p><strong>Invalid CSRF token.</strong></p>';
            } else {
                $params = [
                    'NmsAni' => trim((string)($_POST['ani'] ?? '17185550199')),
                    'NmsDnis' => trim((string)($_POST['dnis'] ?? '12125551212')),
                    'OrigCallID' => trim((string)($_POST['orig'] ?? 'sim-1')),
                    'TermCallID' => trim((string)($_POST['term'] ?? 'sim-2')),
                    'step' => trim((string)($_POST['step'] ?? 'language')),
                    'Digits' => trim((string)($_POST['digits'] ?? '')),
                    'SpeechResult' => trim((string)($_POST['speech'] ?? '')),
                ];
                $xml = $this->flow->handle($params);
                $result = '<pre>' . $this->esc($xml) . '</pre>';
            }
        }
        $body = '<p>Simulate a NetSapiens Web Responder request without a phone call. Use the same OrigCallID/TermCallID across steps to keep call state.</p>'
            . '<form method="post" action="index.php?page=simulate">'
            . '<input type="hidden" name="csrf" value="' . $this->esc($this->auth->csrfToken()) . '">'
            . '<label>Caller (NmsAni) <input name="ani" value="17185550199"></label> '
            . '<label>Step <input name="step" value="language"></label><br>'
            . '<label>OrigCallID <input name="orig" value="sim-1"></label> <label>TermCallID <input name="term" value="sim-2"></label><br>'
            . '<label>Digits <input name="digits" value=""></label> <label>SpeechResult <input name="speech" value=""></label><br>'
            . '<button type="submit">Run step</button></form>' . $result;
        return $this->layout('Call simulator', $body);
    }
}
