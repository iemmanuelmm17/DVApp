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

    /** @param array<string,mixed> $scripts */
    public function __construct(Config $config, array $scripts, Logger $logger, DeeVochApi $api, Auth $auth, StateStore $state, Flow $flow)
    {
        $this->config = $config;
        $this->scripts = $scripts;
        $this->logger = $logger;
        $this->api = $api;
        $this->auth = $auth;
        $this->state = $state;
        $this->flow = $flow;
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
            . '<a href="index.php?page=simulate">Call simulator</a>'
            . '<form method="post" action="index.php?page=logout" style="display:inline"><input type="hidden" name="csrf" value="' . $this->esc($this->auth->csrfToken()) . '"><button type="submit">Logout' . $user . '</button></form></nav><hr>'
            . $body . '</body></html>';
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
            'scripts' => $this->scriptsPage(),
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
                . $this->esc((string)($lang['tts_language'] ?? '')) . '</td><td>'
                . $this->esc((string)($lang['voice'] ?? '')) . '</td></tr>';
        }
        $body = '<div class="card"><h2>System</h2><table>'
            . '<tr><th>PHP</th><td>' . $this->esc(PHP_VERSION) . '</td></tr>'
            . '<tr><th>API base URL</th><td>' . $this->esc((string)$this->config->get('deevoch_api.base_url', '')) . '</td></tr>'
            . '<tr><th>API key</th><td>' . ($apiKeySet ? 'set' : '<strong>NOT SET — edit config/config.php</strong>') . '</td></tr>'
            . '<tr><th>Card taking</th><td>' . ((bool)$this->config->get('features.card_taking_enabled', false) ? 'ENABLED' : 'disabled') . '</td></tr>'
            . '<tr><th>Admin users</th><td>' . count($users) . ' (file: ' . $this->esc($this->auth->usersFile()) . ')</td></tr>'
            . '<tr><th>Log dir writable</th><td>' . (is_writable($logDir) ? 'yes' : 'NO — check permissions') . '</td></tr>'
            . '<tr><th>State dir writable</th><td>' . (is_writable($stateDir) ? 'yes' : 'NO — check permissions') . '</td></tr>'
            . '</table></div>'
            . '<div class="card"><h2>Languages (phone menu)</h2><table><tr><th>Option</th><th>Label</th><th>Key</th><th>TTS language</th><th>Voice</th></tr>'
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

    private function scriptsPage(): string
    {
        $rows = '';
        foreach ($this->scripts as $key => $byLang) {
            if (!is_array($byLang)) {
                continue;
            }
            foreach ($byLang as $lang => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $type = (string)($entry['type'] ?? '');
                $text = $type === 'wav' ? (string)($entry['file'] ?? '') : (string)($entry['text'] ?? '');
                $rows .= '<tr><td>' . $this->esc((string)$key) . '</td><td>' . $this->esc((string)$lang) . '</td><td>'
                    . $this->esc($type) . '</td><td>' . $this->esc($text) . '</td></tr>';
            }
        }
        return $this->layout('Scripts', '<p>Edit scripts in <code>config/scripts.php</code> and settings in <code>config/config.php</code>.</p>'
            . '<table><tr><th>Key</th><th>Language</th><th>Type</th><th>Text / file</th></tr>' . $rows . '</table>');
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
