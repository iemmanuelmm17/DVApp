<?php
/**
 * Admin web UI: login, dashboard, logs, scripts, call flow, call simulator.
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

    /**
     * Build marker only — no paths, timestamps or environment details.
     * Enough to tell which release is live, nothing useful to an attacker.
     */
    /**
     * The card-entry row an operator reads after setting
     * features.card_taking_enabled: whether the screens can run at all, and if
     * they cannot, which half is missing. The caller only ever hears "we cannot
     * take card details", so this is the only place the reason is visible.
     */
    private function cardEntryStatus(): string
    {
        if (!(bool)$this->config->get('features.card_taking_enabled', false)) {
            return 'disabled';
        }
        if ($this->state->encryptionUsable()) {
            return 'ENABLED (call state is encrypted)';
        }
        if ((bool)$this->config->get('cards.allow_unencrypted_state', false)) {
            return 'ENABLED — <strong style="color:#c00">but call state is NOT encrypted</strong> '
                . '(cards.allow_unencrypted_state is on: local testing only)';
        }
        if ($this->state->isEncrypted()) {
            return 'ENABLED, but <strong style="color:#c00">the sodium extension is missing</strong>, '
                . 'so every card screen is refused';
        }
        return 'ENABLED, but <strong style="color:#c00">state.encryption_key is empty</strong>, '
            . 'so every card screen is refused';
    }

    /** Is new-customer signup switched on? Either switch does it (Flow::signupEnabled). */
    private function signupOn(): bool
    {
        return (bool)$this->config->get('features.new_customer_signup_enabled', false)
            || (bool)$this->config->get('signup.enabled', false);
    }

    /** Which switch turned signup on, for the warning text. */
    private function signupSwitch(): string
    {
        $flag = (bool)$this->config->get('features.new_customer_signup_enabled', false);
        $block = (bool)$this->config->get('signup.enabled', false);
        if ($flag && $block) {
            return 'features.new_customer_signup_enabled and signup.enabled';
        }
        if ($flag) {
            return 'features.new_customer_signup_enabled';
        }
        return $block ? 'signup.enabled' : 'neither switch';
    }

    /** Can a card actually be keyed in on this install? (Flow::cardEntryReady) */
    private function cardEntryOn(): bool
    {
        if (!(bool)$this->config->get('features.card_taking_enabled', false)) {
            return false;
        }
        return $this->state->encryptionUsable()
            || (bool)$this->config->get('cards.allow_unencrypted_state', false);
    }

    /**
     * The status row a phone operator reads to answer "why didn't it offer me
     * sign up?": the switch that is on, and whether a caller can finish.
     */
    private function signupStatus(): string
    {
        if (!$this->signupOn()) {
            return 'disabled — an unknown number is told so and transferred to the office';
        }
        if (!$this->cardEntryOn()) {
            return '<strong>switched on</strong> (' . $this->esc($this->signupSwitch()) . '), but card '
                . 'entry is not usable: a caller who chooses sign up is transferred at once';
        }
        return 'ENABLED (' . $this->esc($this->signupSwitch()) . ')';
    }

    private function version(): string
    {
        $file = __DIR__ . '/../VERSION';
        $v = is_file($file) ? trim((string)@file_get_contents($file)) : '';
        return $v !== '' ? $v : 'unknown';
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
            . '<nav><a href="index.php">Dashboard</a>'
            . '<a href="index.php?page=logs">Logs</a><a href="index.php?page=scripts">Scripts</a>'
            . '<a href="index.php?page=prompts">Prompt settings</a>'
            . '<a href="index.php?page=flow">Call flow</a>'
            . '<a href="index.php?page=simulate">Call simulator</a>'
            . '<form method="post" action="index.php?page=logout" style="display:inline"><input type="hidden" name="csrf" value="' . $this->esc($this->auth->csrfToken()) . '"><button type="submit">Logout' . $user . '</button></form></nav><hr>'
            . $this->warningBanner()
            . $body
            . '<hr><p class="muted">DVApp build ' . $this->esc($this->version()) . '</p></body></html>';
    }

    /**
     * Loud banner for settings that weaken security, so they are never left on
     * by accident.
     */
    private function warningBanner(): string
    {
        $warnings = [];
        if (!(bool)$this->config->get('deevoch_api.verify_ssl', true)) {
            $warnings[] = 'TLS certificate verification is OFF for API calls '
                . '(deevoch_api.verify_ssl = false). Card data and session tokens can be intercepted.';
        }
        if ((string)$this->config->get('netsapiens.http_secret', '') === '') {
            $warnings[] = 'No responder secret is set (netsapiens.http_secret). Anyone who can reach the '
                . 'responder URL can drive the IVR: request codes for arbitrary numbers, spend the phone '
                . 'budget and burn the shared API request limit. Set the same value as <HttpSecret=...> '
                . 'in the NetSapiens Dial Translation.';
        }
        if ((bool)$this->config->get('netsapiens.allow_json_body', false)) {
            $warnings[] = 'The responder accepts a JSON body (netsapiens.allow_json_body). It can set any '
                . 'parameter, including the keypad digits: turn it off outside local testing.';
        }
        if (!(bool)$this->config->get('netsapiens.require_call_id', true)) {
            $warnings[] = 'Requests without a call id are accepted (netsapiens.require_call_id = false). '
                . 'Two calls from one number then share one state file: turn it back on outside local testing.';
        }
        if ((bool)$this->config->get('features.card_taking_enabled', false)) {
            $warnings[] = 'Card entry is ENABLED (features.card_taking_enabled): callers can key a new '
                . 'card number into the IVR. Confirm the endpoint on dev, keep TLS verification on, and '
                . 'have the office understand that card data now passes through this server.';
            if (!(bool)$this->config->get('cards.allow_unencrypted_state', false) && !$this->state->encryptionUsable()) {
                $warnings[] = $this->state->isEncrypted()
                    ? 'Card entry is enabled and state.encryption_key is set, but this PHP has no sodium '
                        . 'extension: the card screens are refused, so a caller who wants to add a card is '
                        . 'told it cannot be done and transferred. Enable extension=sodium in php.ini and '
                        . 'restart PHP.'
                    : 'Card entry is enabled but state.encryption_key is EMPTY: the card screens are refused, '
                        . 'so a caller who wants to add a card is told it cannot be done and transferred. '
                        . 'Run "php tools/cleanup.php --gen-key" and paste the key into config/config.php '
                        . 'as state.encryption_key (then "php tools/cleanup.php --rewrite").';
            }
            if ((bool)$this->config->get('cards.allow_unencrypted_state', false) && !$this->state->encryptionUsable()) {
                $warnings[] = 'cards.allow_unencrypted_state is ON: card numbers are written to plain-text '
                    . 'call-state files between screens. Local testing only.';
            }
            if ((bool)$this->config->get('cards.require_cvv', false)) {
                $warnings[] = 'cards.require_cvv is ON: the card security code is collected (and held in '
                    . 'call state for one step). PCI DSS forbids storing it, even briefly — leave this off '
                    . 'unless the API refuses a card without it.';
            }
        }
        if ($this->signupOn()) {
            $warnings[] = 'New-customer signup is ENABLED (' . $this->esc($this->signupSwitch())
                . '): a caller can create an account and be charged on this line. The signup endpoint '
                . 'is not in the API docs we have — confirm signup.path, every signup.*_field and the '
                . 'promo lookup on dev first, and check one real order before going live.';
            if (!$this->cardEntryOn()) {
                $warnings[] = 'New-customer signup is on but card entry is not usable, and every new order '
                    . 'is charged to a card: a caller who chooses sign up is told the card cannot be taken '
                    . 'and is transferred at once. Turn on features.card_taking_enabled (and set '
                    . 'state.encryption_key) to take the order on the phone.';
            }
        }
        if ((bool)$this->config->get('features.contact_details_enabled', false)) {
            $warnings[] = 'Contact details are ENABLED (features.contact_details_enabled): the IVR writes to '
                . 'the customer record. customers.update_path/method and the field names are config — confirm '
                . 'them on dev with tests first, because a wrong field name can blank a field.';
        }
        if ((bool)$this->config->get('features.card_removal_enabled', false)) {
            $warnings[] = 'Card removal is ENABLED (features.card_removal_enabled): a caller can delete a saved '
                . 'card. The API refuses while a subscription uses it (card_in_use) and that is said out loud.';
        }
        if ((string)$this->config->get('gather.menu_input', 'dtmf') !== 'dtmf') {
            $warnings[] = 'Menus listen for speech as well as keys (gather.menu_input = '
                . '"' . $this->esc((string)$this->config->get('gather.menu_input', 'dtmf')) . '"): '
                . 'this needs Voice Services (Deepgram) on the NetSapiens server. If the line does not have '
                . 'it, the speech menu can deliver neither digits nor speech: set gather.menu_input to "dtmf" '
                . 'and every menu goes back to keypad-only. A call that gets no answer at all from a speech '
                . 'menu switches itself to the keypad after one prompt (the log says "keypad only for this call").';
        }
        if ($warnings === []) {
            return '';
        }
        $items = '';
        foreach ($warnings as $warning) {
            $items .= '<li>' . $this->esc($warning) . '</li>';
        }
        return '<div class="card" style="border-color:#c00;background:#fff4f4">'
            . '<h2 style="color:#c00">Security warning</h2><ul>' . $items . '</ul></div>';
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
            'logs' => $this->logsPage(),
            'scripts' => $this->scriptsPage($method),
            'prompts' => $this->promptsPage($method),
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
        $logWritable = $logDir !== '' && is_dir($logDir) && is_writable($logDir);
        $stateWritable = $stateDir !== '' && is_dir($stateDir) && is_writable($stateDir);
        $secretSet = (string)$this->config->get('netsapiens.http_secret', '') !== '';
        $allowedIps = $this->config->get('netsapiens.allowed_ips', []);
        $ipCount = is_array($allowedIps) ? count($allowedIps) : 0;
        $tlsChecked = (bool)$this->config->get('deevoch_api.verify_ssl', true);
        if ($this->state->isEncrypted()) {
            $stateSecurity = $this->state->encryptionUsable()
                ? 'encrypted (libsodium secretbox)'
                : '<strong style="color:#c00">key set but encryption unavailable — install/enable the sodium extension</strong>';
        } else {
            $stateSecurity = 'not encrypted — relies on file permissions and the short lifetime '
                . '(set state.encryption_key to encrypt)';
        }
        $lastCleanup = 'never — schedule tools/cleanup.php (every 10 minutes is enough)';
        $marker = rtrim($this->state->dir(), '/\\') . DIRECTORY_SEPARATOR . '.last-cleanup';
        if (is_file($marker)) {
            $ago = time() - (int)@filemtime($marker);
            $lastCleanup = $ago < 90 ? 'a moment ago'
                : ($ago < 5400 ? (int)round($ago / 60) . ' minutes ago' : (int)round($ago / 3600) . ' hours ago');
        }
        $langs = $this->config->languages();
        $langRows = '';
        foreach ($langs as $lang) {
            $key = (string)($lang['key'] ?? '');
            $ownVoice = trim((string)($lang['voice'] ?? ''));
            $voice = $this->config->voiceFor($key);
            $voiceCell = $voice === ''
                ? '<em>server default</em>'
                : $this->esc($voice) . ' <span class="muted">('
                    . ($ownVoice !== '' ? 'language row' : 'audio.tts_default_voice') . ')</span>';
            $langRows .= '<tr><td>' . $this->esc((string)($lang['option'] ?? '')) . '</td><td>'
                . $this->esc((string)($lang['label'] ?? '')) . '</td><td>'
                . $this->esc($key) . '</td><td>'
                . $this->esc($this->config->ttsLanguageFor($key)) . '</td><td>'
                . $voiceCell . '</td></tr>';
        }
        $voiceAttr = (string)$this->config->get('audio.voice_attribute', 'voice');
        // Status only: no PHP version, no file paths, no endpoint URLs.
        $body = '<div class="card"><h2>Status</h2><table>'
            . '<tr><th>Build</th><td>' . $this->esc($this->version()) . '</td></tr>'
            . '<tr><th>API key</th><td>' . ($apiKeySet ? 'set' : '<strong>NOT SET — edit config/config.php</strong>') . '</td></tr>'
            . '<tr><th>Card entry (add a card)</th><td>' . $this->cardEntryStatus() . '</td></tr>'
            . '<tr><th>Menu input</th><td>' . $this->esc((string)$this->config->get('gather.menu_input', 'dtmf'))
            . ' (keypad always works)</td></tr>'
            . '<tr><th>New-customer signup</th><td>' . $this->signupStatus() . '</td></tr>'
            . '<tr><th>Contact details</th><td>' . ((bool)$this->config->get('features.contact_details_enabled', false) ? 'ENABLED' : 'disabled') . '</td></tr>'
            . '<tr><th>Renewal charge (card on file)</th><td>' . ((bool)$this->config->get('features.renewal_charge_enabled', true) ? 'enabled' : 'disabled') . '</td></tr>'
            . '<tr><th>Address ZIP lookup</th><td>' . ((string)$this->config->get('address.zip_lookup', 'auto') === 'none' ? 'off' : 'on') . '</td></tr>'
            . '<tr><th>Responder secret</th><td>' . ($secretSet ? 'set' : '<strong style="color:#c00">NOT SET — open to anyone who finds the URL</strong>') . '</td></tr>'
            . '<tr><th>Responder IP allowlist</th><td>' . ($ipCount > 0 ? $ipCount . ' entr' . ($ipCount === 1 ? 'y' : 'ies') : 'not set — accepts any source IP') . '</td></tr>'
            . '<tr><th>Admin users</th><td>' . count($users) . '</td></tr>'
            . '<tr><th>Logs writable</th><td>' . ($logWritable ? 'yes' : 'NO — check permissions') . '</td></tr>'
            . '<tr><th>Call state writable</th><td>' . ($stateWritable ? 'yes' : 'NO — check permissions') . '</td></tr>'
            . '<tr><th>TLS certificate check</th><td>' . ($tlsChecked
                ? 'on'
                : '<strong style="color:#c00">OFF — API traffic can be intercepted</strong>') . '</td></tr>'
            . '<tr><th>Call state on disk</th><td>' . $stateSecurity . '</td></tr>'
            . '<tr><th>Call state lifetime</th><td>' . (int)$this->state->ttl() . ' seconds after last activity</td></tr>'
            . '<tr><th>Abandoned-call cleanup</th><td>' . $lastCleanup . '</td></tr>'
            . '</table></div>'
            . '<div class="card"><h2>Languages (phone menu)</h2><table><tr><th>Option</th><th>Label</th><th>Key</th><th>TTS language</th><th>Voice</th></tr>'
            . '<tr><td colspan="5" class="muted">Read-only here — change languages and voice in config/config.php. '
            . 'A language row\'s own <code>voice</code> wins; when it is empty, <code>audio.tts_default_voice</code> is used '
            . '(sent as the <code>' . $this->esc($voiceAttr) . '</code> attribute on <code>&lt;Say&gt;</code>). '
            . 'A name NetSapiens does not have in Voice Services falls back to the server default for that language.</td></tr>'
            . $langRows . '</table></div>'
            . '<div class="card"><h2>Maintenance</h2>'
            . '<form method="post" action="index.php?page=cleanup"><input type="hidden" name="csrf" value="' . $this->esc($this->auth->csrfToken()) . '"><button type="submit">Clean expired call state</button></form>'
            . '<p class="muted">Point NetSapiens “To Web” at the responder URL. See README.md for dial-translation setup.</p></div>';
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
                    : $this->xml->say(
                        $text !== '' ? $text : '(empty)',
                        $this->config->ttsLanguageFor((string)$lang),
                        $this->config->voiceFor((string)$lang)
                    );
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
            . '<p>Edit text for TTS, or pick a WAV file. Saving writes <code>config/scripts.json</code> '
            . '(a backup is kept as <code>config/scripts.json.bak</code>). '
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

    /**
     * Per-prompt settings: how each screen listens, how patient it is, where a
     * caller goes when that patience runs out, and what it says when the answer
     * is wrong.
     *
     * Every row is one prompt. A field left blank means "use the built-in
     * default", so an install that never opens this page behaves exactly as it
     * did before the page existed. Saving writes config/ivr.json — data, read
     * by PromptSettings, never generated as PHP.
     */
    /** The screens a caller can be sent back to when a prompt runs out of tries. */
    private const BACK_ROUTES = [
        'main_menu' => '1. Main menu',
        'menu_more' => '2. Main menu, second page',
        'back' => '3. Back menu',
        'contact_menu' => '4. Contact details menu',
        'sub_select' => '5. Their subscriptions',
        'auto_menu' => '6. Auto-renew menu',
    ];

    private function promptsPage(string $method): string
    {
        $message = '';
        $error = '';

        if ($method === 'POST') {
            if (!$this->auth->csrfValid((string)($_POST['csrf'] ?? ''))) {
                $error = 'Invalid CSRF token.';
            } else {
                [$ok, $msg] = $this->savePromptSettingsFromPost();
                if ($ok) {
                    $message = $msg;
                } else {
                    $error = $msg;
                }
            }
        }

        // Every prompt the flow knows, in the order the flow numbers them.
        $steps = Flow::steps();
        $settings = $this->config->prompts();
        $wavNames = [];
        foreach ((array)glob(rtrim((string)$this->config->get('audio.upload_dir', __DIR__ . '/../public/audio'), '/\\') . DIRECTORY_SEPARATOR . '*.wav') as $file) {
            $wavNames[] = basename((string)$file);
        }
        sort($wavNames);

        // Script keys an operator can use as an error prompt: one per row, so
        // a WAV error line is a choice and not a guess.
        $scriptKeys = array_keys($this->scripts);
        sort($scriptKeys);

        // Which script key each step gathers with.
        $promptKeyFor = self::promptKeysByStep();

        $rows = '';
        $configured = 0;
        foreach ($steps as $key => $label) {
            $key = (string)$key;
            $own = $settings->for($key);
            $isSet = $own !== [];
            if ($isSet) {
                $configured++;
            }
            $mode = (string)($own['mode'] ?? '');
            $modeSelect = '<select name="set[' . $this->esc($key) . '][mode]">'
                . '<option value=""' . ($mode === '' ? ' selected' : '') . '>default</option>';
            foreach (PromptSettings::MODES as $value => $text) {
                $modeSelect .= '<option value="' . $this->esc($value) . '"' . ($mode === $value ? ' selected' : '') . '>' . $this->esc($text) . '</option>';
            }
            $modeSelect .= '</select>';

            $digit = (string)($own['digit_timeout'] ?? '');
            $digitInput = '<input type="number" min="1" max="10" name="set[' . $this->esc($key) . '][digit_timeout]" value="'
                . $this->esc($digit) . '" style="width:4.5rem" placeholder="—">';

            $tries = (string)($own['tries'] ?? '');
            $triesInput = '<input type="number" min="1" max="9" name="set[' . $this->esc($key) . '][tries]" value="'
                . $this->esc($tries) . '" style="width:4rem" placeholder="—">';

            // Failure route: the office, a hang-up, or one of the screens a
            // caller can sensibly be sent back to. Sending someone who could not
            // answer "which plan?" to a plan list is not a route; sending them
            // to the menu is. config/ivr.json still accepts any screen name.
            $onFail = (string)($own['on_fail'] ?? '');
            $routeSelect = '<select name="set[' . $this->esc($key) . '][on_fail]">'
                . '<option value=""' . ($onFail === '' ? ' selected' : '') . '>default (office)</option>'
                . '<option value="office"' . ($onFail === 'office' ? ' selected' : '') . '>transfer to the office</option>'
                . '<option value="hangup"' . ($onFail === 'hangup' ? ' selected' : '') . '>say goodbye and hang up</option>';
            foreach (self::BACK_ROUTES as $target => $targetLabel) {
                $routeSelect .= '<option value="' . $this->esc($target) . '"' . ($onFail === $target ? ' selected' : '') . '>back to: '
                    . $this->esc($targetLabel) . '</option>';
            }
            if ($onFail !== '' && !in_array($onFail, ['office', 'hangup'], true) && !isset(self::BACK_ROUTES[$onFail])) {
                // A route set in the file that this page does not offer still
                // shows, so saving cannot silently change it.
                $routeSelect .= '<option value="' . $this->esc($onFail) . '" selected>back to: ' . $this->esc($onFail) . '</option>';
            }
            $routeSelect .= '</select>';

            // Error line: any script key (TTS or WAV), typed with the shared
            // datalist below as the list of choices. One datalist for the page
            // rather than three hundred options inside every row.
            $errorKey = (string)($own['error_key'] ?? '');
            $errorSelect = '<input list="script-keys" name="set[' . $this->esc($key) . '][error_key]" value="'
                . $this->esc($errorKey) . '" placeholder="invalid_input" style="width:11rem">';

            // What the prompt currently is, so the row is recognisable: the
            // first words of the English text, or the WAV it plays. The script
            // key a step gathers with is read from the flow's own source, not
            // guessed from the step name -- address_line1_prompt and
            // main_menu_more_line are not <step>_prompt.
            $says = '';
            // A step whose gather names its prompt in a variable (the name
            // screen, the code screen) falls back to the <step>_prompt
            // convention, which is what most of the flow uses.
            $shownKey = $promptKeyFor[$key] ?? '';
            if ($shownKey === '' && isset($this->scripts[$key . '_prompt'])) {
                $shownKey = $key . '_prompt';
            }
            if ($shownKey !== '') {
                $entry = $this->scripts[$shownKey]['en'] ?? null;
                if (!is_array($entry)) {
                    $entry = $this->scriptEntryAnyLang($shownKey);
                }
                if (is_array($entry)) {
                    $says = (string)($entry['type'] ?? '') === 'wav'
                        ? $shownKey . ' [WAV] ' . (string)($entry['file'] ?? '')
                        : $shownKey . ': ' . $this->shorten((string)($entry['text'] ?? ''), 70);
                } else {
                    $says = $shownKey . ' (no text)';
                }
            }

            $rows .= '<tr' . ($isSet ? ' style="background:#f6fbf6"' : '') . '>'
                . '<td><code>' . $this->esc($key) . '</code><div class="muted">' . $this->esc($label) . '</div>'
                . ($says !== '' ? '<div class="muted">“' . $this->esc($says) . '”</div>' : '') . '</td>'
                . '<td>' . $modeSelect . '</td>'
                . '<td>' . $digitInput . '</td>'
                . '<td>' . $triesInput . '</td>'
                . '<td>' . $routeSelect . '</td>'
                . '<td>' . $errorSelect . '</td></tr>';
        }

        $flash = ($message !== '' ? '<p><strong style="color:#060">' . $this->esc($message) . '</strong></p>' : '')
            . ($error !== '' ? '<p><strong style="color:#c00">' . $this->esc($error) . '</strong></p>' : '');

        $body = $flash
            . '<div class="card"><h2>Prompt settings</h2>'
            . '<p>One row per screen. Every field is optional: <strong>default</strong> means the built-in '
            . 'behaviour, so a blank row is a screen you have not changed.</p>'
            . '<datalist id="script-keys">'
            . implode('', array_map(fn(string $k): string => '<option value="' . $this->esc($k) . '">', $scriptKeys))
            . '</datalist>'
            . '<table><tr><th>Prompt</th><th>Listens for</th><th>Digit timeout (s)</th><th>Tries</th>'
            . '<th>When the tries run out</th><th>Error message</th></tr>'
            . $rows . '</table>'
            . '<p class="muted">' . (int)$configured . ' of ' . count($steps) . ' prompts have their own settings. '
            . 'Saved to <code>config/ivr.json</code> (a backup is kept as <code>config/ivr.json.bak</code>).</p>'
            . '<form method="post" action="index.php?page=prompts">'
            . '<input type="hidden" name="csrf" value="' . $this->esc($this->auth->csrfToken()) . '">'
            . '<input type="hidden" name="action" value="save_prompts">'
            . '<p><button type="submit">Save prompt settings</button></p></form></div>'

            . '<div class="card"><h2>What the fields mean</h2><table>'
            . '<tr><th>Listens for</th><td><code>speech</code> — the microphone only. <code>dtmf</code> — the keypad only. '
            . '<code>dtmf speech</code> — either, which is what a menu on a switch with Voice Services wants. '
            . 'On a switch that never transcribes, <code>speech</code> alone hears nothing at all: the live line '
            . 'logged <code>has_speech:false</code> and <code>digits_len:0</code> while the caller was talking.</td></tr>'
            . '<tr><th>Digit timeout</th><td>How long the switch waits after the last key before it takes the answer '
            . '(the <code>digitEndTimeout</code> attribute). A single-key menu wants <strong>1</strong>; a ZIP, '
            . 'phone number or spelled word wants <strong>3</strong>.</td></tr>'
            . '<tr><th>Tries</th><td>How many times the screen may be asked — silence or an answer it did not '
            . 'understand — before the failure route below runs.</td></tr>'
            . '<tr><th>When the tries run out</th><td>The office, a goodbye, or any screen in the call. '
            . 'Sending a caller back to the main menu instead of the office is the usual reason to set it.</td></tr>'
            . '<tr><th>Error message</th><td>The line said when the answer is not understood. Any prompt name from '
            . '<a href="index.php?page=scripts">Scripts</a> (start typing to see them all), TTS or WAV — so the '
            . 'error can be a recorded voice. Blank means the shared <code>invalid_input</code> line. '
            . 'A custom line still counts as a miss, so a caller who keeps getting it is still handed over '
            . 'after the tries above.</td></tr>'
            . '</table></div>';

        return $this->layout('Prompt settings', $body);
    }

    /**
     * Read the submitted rows, validate them through PromptSettings::cleanRow,
     * merge into config/ivr.json and write it atomically.
     * @return array{0:bool,1:string}
     */
    private function savePromptSettingsFromPost(): array
    {
        $posted = $_POST['set'] ?? null;
        if (!is_array($posted)) {
            return [false, 'No settings submitted.'];
        }
        $steps = Flow::steps();
        $settings = $this->config->prompts();
        $known = array_map('strval', array_keys($settings->all()));
        $new = [];
        $changed = 0;
        foreach ($posted as $key => $row) {
            $key = (string)$key;
            if (!isset($steps[$key]) || !is_array($row)) {
                continue;   // not a prompt this install has
            }
            $clean = PromptSettings::cleanRow($row);
            if (is_string($clean)) {
                return [false, $key . ': ' . $clean];
            }
            // A step target must exist, or a typo sends the caller nowhere.
            if (isset($clean['on_fail'])
                && !in_array($clean['on_fail'], ['office', 'hangup', 'goodbye'], true)
                && !isset($steps[$clean['on_fail']])) {
                return [false, $key . ': the failure route "' . $clean['on_fail'] . '" is not a screen in this call.'];
            }
            if ($clean !== []) {
                $new[$key] = $clean;
                $changed++;
            }
        }
        // Keep rows this form did not render (a prompt added by a newer build
        // while an old page was open) rather than dropping them.
        foreach ($known as $key) {
            if (!isset($new[$key]) && isset($posted[$key])) {
                continue;   // submitted blank on purpose: cleared
            }
            if (!isset($new[$key])) {
                $existing = $settings->for($key);
                if ($existing !== [] && !array_key_exists($key, $posted)) {
                    $new[$key] = $existing;
                }
            }
        }

        $file = __DIR__ . '/../config/ivr.json';
        if (is_file($file)) {
            @copy($file, $file . '.bak');
        }
        if (!dv_scripts_write($file, $new)) {
            return [false, 'Could not write config/ivr.json. Check file permissions.'];
        }
        $this->config->setPrompts(new PromptSettings($new, array_keys($steps)));
        $this->logger->info((string)$this->config->get('logging.admin_log', 'admin.log'), 'Prompt settings saved via web UI', [
            'configured' => $changed,
        ]);
        return [true, 'Saved: ' . $changed . ' prompt(s) have their own settings. '
            . 'Every other prompt uses the built-in default. (backup: config/ivr.json.bak)'];
    }

    /**
     * The script key each screen gathers with, read once from the flow's own
     * source: `$this->gatherDtmf('main_menu', '1', 'main_menu_more_line', ...)`
     * and `$this->gatherSpeech('addr_line1', 'address_line1_prompt', ...)`.
     *
     * Reading the source is honest — the alternative is a hand-kept map that
     * drifts the first time a prompt is renamed — and it only ever produces a
     * label in the GUI.
     *
     * @return array<string,string>
     */
    private static function promptKeysByStep(): array
    {
        $file = __DIR__ . '/Flow.php';
        $src = @file_get_contents($file);
        if (!is_string($src)) {
            return [];
        }
        $map = [];
        // gatherDtmf(step, numDigits, promptKey, lang) and
        // gatherSpeech(step, promptKey, lang) -- the prompt key is the last
        // quoted argument before the language. The step is captured with "no
        // following quote" so a call whose step is a variable
        // (gatherCardDigits($step, ...)) does not swallow the next call's name.
        $pattern = "/->(?:gatherDtmf|gatherSpeech)\(\s*'([a-z0-9_]+)'(?!\w)(?:\s*,\s*'[^']*')*\s*,\s*'([a-z0-9_]+)'\s*,/";
        if (preg_match_all($pattern, $src, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                // The first prompt a step gathers with is the one the caller
                // hears when the screen opens.
                $map[$hit[1]] = $map[$hit[1]] ?? $hit[2];
            }
        }
        return $map;
    }

    /** @return array<string,string>|null a script entry in any language */
    private function scriptEntryAnyLang(string $key): ?array
    {
        $byLang = $this->scripts[$key] ?? null;
        if (!is_array($byLang)) {
            return null;
        }
        foreach ($byLang as $entry) {
            if (is_array($entry)) {
                return $entry;
            }
        }
        return null;
    }

    /** First $max characters of a line, with an ellipsis. */
    private function shorten(string $text, int $max): string
    {
        $text = trim((string)preg_replace('/\s+/', ' ', $text));
        return mb_strlen($text) <= $max ? $text : mb_substr($text, 0, $max - 1) . '…';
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

        // Plain JSON, written to a temp file and renamed into place: the file
        // is data, never executable PHP, and a failed save cannot truncate a
        // working script list.
        $scriptsFile = __DIR__ . '/../config/scripts.json';
        if (is_file($scriptsFile)) {
            @copy($scriptsFile, $scriptsFile . '.bak');
        }
        if (!dv_scripts_write($scriptsFile, $new)) {
            return [false, 'Could not write config/scripts.json. Check file permissions.'];
        }
        $this->scripts = $new;
        $this->logger->info((string)$this->config->get('logging.admin_log', 'admin.log'), 'Scripts saved via web UI');
        return [true, 'Scripts saved to config/scripts.json (backup: config/scripts.json.bak).'];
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
        $docs = [
            'enduser' => ['file' => 'flow-enduser.mmd', 'title' => 'End-user view', 'download' => 'call-flow-end-user',
                'hint' => 'Plain language: what the caller hears at each step. Safe to share with staff and testers.'],
            'technical' => ['file' => 'flow.mmd', 'title' => 'Technical view', 'download' => 'call-flow-technical',
                'hint' => 'The same call with API calls and step names.'],
        ];

        $sections = '';
        $found = 0;
        foreach ($docs as $doc) {
            $src = @file_get_contents($docsDir . '/' . $doc['file']);
            $src = is_string($src) ? trim($src) : '';
            if ($src === '') {
                $sections .= '<div class="card"><h2>' . $this->esc($doc['title']) . '</h2>'
                    . '<p class="muted">Diagram file missing: <code>docs/' . $this->esc($doc['file']) . '</code></p></div>';
                continue;
            }
            $found++;
            $safe = $this->esc($src);
            $sections .= '<div class="card"><h2>' . $this->esc($doc['title']) . '</h2>'
                . '<p class="muted">' . $this->esc($doc['hint']) . '</p>'
                . '<div class="diagram" data-name="' . $this->esc($doc['download']) . '">'
                . '<div class="diagram-tools">'
                . '<button type="button" data-act="out" title="Zoom out">&minus;</button>'
                . '<button type="button" data-act="in" title="Zoom in">+</button>'
                . '<button type="button" data-act="fit" title="Show the whole chart">Fit</button>'
                . '<span class="muted">Ctrl + scroll to zoom, double-click to zoom in, drag to move</span>'
                . '<span class="spacer"></span>'
                . '<button type="button" data-act="svg">Download SVG</button>'
                . '<button type="button" data-act="png">Download PNG</button>'
                . '<button type="button" data-act="mmd">Download .mmd</button>'
                . '</div>'
                . '<div class="diagram-view"><pre class="mermaid">' . $safe . '</pre></div>'
                . '<textarea class="mmd-source" hidden>' . $safe . '</textarea>'
                . '</div>'
                . '<details><summary>Show diagram source</summary><pre>' . $safe . '</pre></details>'
                . '</div>';
        }

        if ($found === 0) {
            return $this->layout('Call flow', '<p><strong>No diagram files found in docs/.</strong></p>');
        }

        $body = '<style>'
            . '.diagram{border:1px solid #ddd;border-radius:8px;overflow:hidden;background:#fff}'
            . '.diagram-tools{display:flex;gap:.4rem;align-items:center;padding:.4rem;border-bottom:1px solid #eee;flex-wrap:wrap;background:#fafafa}'
            . '.diagram-tools .spacer{flex:1}'
            . '.diagram-view{height:65vh;overflow:hidden;cursor:grab;touch-action:none;user-select:none;background:#fff}'
            . '.diagram-view>pre.mermaid{background:transparent;padding:0;margin:0;display:block}'
            . '.diagram-view svg{width:100%!important;height:100%!important;max-width:none!important;display:block}'
            . '.diagram-view.dragging{cursor:grabbing}'
            . '</style>'
            . '<p>The charts come from the Mermaid files in <code>docs/</code>. Zoom with the buttons, '
            . 'Ctrl + scroll or double-click; drag to pan. Download as SVG, PNG or the Mermaid source.</p>'
            . $sections
            . '<script src="https://cdn.jsdelivr.net/npm/mermaid@11/dist/mermaid.min.js"></script>'
            . '<script>' . "\n"
            . 'function save(blob,name){var u=URL.createObjectURL(blob);var a=document.createElement("a");'
            . 'a.href=u;a.download=name;document.body.appendChild(a);a.click();a.remove();'
            . 'setTimeout(function(){URL.revokeObjectURL(u);},1500);}'
            . 'function fileName(box,ext){return (box.getAttribute("data-name")||"call-flow")+"."+ext;}'
            . 'function serialize(svg,base){var c=svg.cloneNode(true);'
            . 'c.setAttribute("xmlns","http://www.w3.org/2000/svg");'
            . 'c.removeAttribute("style");'
            . 'c.setAttribute("viewBox",base.x+" "+base.y+" "+base.w+" "+base.h);'
            . 'c.setAttribute("width",base.w);'
            . 'c.setAttribute("height",base.h);'
            . 'var st=document.createElementNS("http://www.w3.org/2000/svg","style");'
            . 'st.textContent="text{font-family:system-ui,sans-serif}";c.insertBefore(st,c.firstChild);'
            . 'return new XMLSerializer().serializeToString(c);}'
            // Zoom works on the SVG viewBox, never on a CSS transform, so the
            // graph keeps its layout and stays sharp at every zoom level.
            . 'function setup(box){'
            . 'var view=box.querySelector(".diagram-view");'
            . 'var svg=view?view.querySelector("svg"):null;'
            . 'if(!view||!svg||!svg.viewBox){return false;}'
            . 'svg.removeAttribute("style");'
            . 'svg.setAttribute("preserveAspectRatio","xMidYMid meet");'
            . 'var vb=svg.viewBox.baseVal;'
            . 'if(!vb||!vb.width||!vb.height){return false;}'
            . 'var base={x:vb.x,y:vb.y,w:vb.width,h:vb.height};'
            . 'var st={x:base.x,y:base.y,w:base.w,h:base.h};'
            . 'function apply(){svg.setAttribute("viewBox",st.x+" "+st.y+" "+st.w+" "+st.h);}'
            . 'function rect(){return svg.getBoundingClientRect();}'
            . 'function zoomAt(f,cx,cy){'
            . 'var nw=st.w*f,nh=st.h*f;'
            . 'var minW=base.w/15,maxW=base.w*4;'
            . 'if(nw<minW||nw>maxW){return;}'
            . 'var r=rect();'
            . 'var fx=Math.min(1,Math.max(0,(cx-r.left)/Math.max(1,r.width)));'
            . 'var fy=Math.min(1,Math.max(0,(cy-r.top)/Math.max(1,r.height)));'
            . 'var px=st.x+fx*st.w,py=st.y+fy*st.h;'
            . 'st.x=px-fx*nw;st.y=py-fy*nh;st.w=nw;st.h=nh;apply();}'
            . 'function zoomCenter(f){var r=rect();zoomAt(f,r.left+r.width/2,r.top+r.height/2);}'
            . 'function fit(){st.x=base.x;st.y=base.y;st.w=base.w;st.h=base.h;apply();}'
            . 'fit();'
            . 'box.querySelectorAll("[data-act]").forEach(function(btn){btn.addEventListener("click",function(){'
            . 'var a=btn.getAttribute("data-act");'
            . 'if(a==="in"){zoomCenter(1/1.25);}'
            . 'else if(a==="out"){zoomCenter(1.25);}'
            . 'else if(a==="fit"){fit();}'
            . 'else if(a==="mmd"){var ta=box.querySelector(".mmd-source");'
            . 'save(new Blob([ta?ta.value:""],{type:"text/plain"}),fileName(box,"mmd"));}'
            . 'else if(a==="svg"){save(new Blob([serialize(svg,base)],{type:"image/svg+xml"}),fileName(box,"svg"));}'
            . 'else if(a==="png"){'
            . 'var w=base.w,h=base.h,data=serialize(svg,base),img=new Image();'
            . 'img.onload=function(){var s2=2,cv=document.createElement("canvas");'
            . 'cv.width=Math.max(1,Math.round(w*s2));cv.height=Math.max(1,Math.round(h*s2));'
            . 'var ctx=cv.getContext("2d");ctx.fillStyle="#ffffff";ctx.fillRect(0,0,cv.width,cv.height);'
            . 'ctx.setTransform(s2,0,0,s2,0,0);ctx.drawImage(img,0,0,w,h);'
            . 'cv.toBlob(function(b){if(b){save(b,fileName(box,"png"));}else{alert("PNG export failed, use Download SVG.");}});};'
            . 'img.onerror=function(){alert("PNG export failed, use Download SVG.");};'
            . 'img.src="data:image/svg+xml;base64,"+btoa(unescape(encodeURIComponent(data)));}'
            . '});});'
            . 'view.addEventListener("wheel",function(e){if(!e.ctrlKey&&!e.metaKey){return;}'
            . 'e.preventDefault();zoomAt(e.deltaY<0?1/1.15:1.15,e.clientX,e.clientY);},{passive:false});'
            . 'view.addEventListener("dblclick",function(e){e.preventDefault();zoomAt(1/1.6,e.clientX,e.clientY);});'
            . 'var drag=false,lx=0,ly=0;'
            . 'function start(x,y){drag=true;lx=x;ly=y;view.classList.add("dragging");}'
            . 'function move(x,y){if(!drag){return;}var r=rect();'
            . 'st.x-=(x-lx)*(st.w/Math.max(1,r.width));'
            . 'st.y-=(y-ly)*(st.h/Math.max(1,r.height));'
            . 'lx=x;ly=y;apply();}'
            . 'function stop(){drag=false;view.classList.remove("dragging");}'
            . 'view.addEventListener("mousedown",function(e){e.preventDefault();start(e.clientX,e.clientY);});'
            . 'window.addEventListener("mousemove",function(e){move(e.clientX,e.clientY);});'
            . 'window.addEventListener("mouseup",stop);'
            . 'view.addEventListener("touchstart",function(e){if(e.touches.length===1){start(e.touches[0].clientX,e.touches[0].clientY);}},{passive:true});'
            . 'view.addEventListener("touchmove",function(e){if(e.touches.length===1){move(e.touches[0].clientX,e.touches[0].clientY);}},{passive:true});'
            . 'view.addEventListener("touchend",stop);'
            . 'return true;}'
            . 'function initAll(tries){'
            . 'var boxes=document.querySelectorAll(".diagram");var pending=0;'
            . 'boxes.forEach(function(box){if(box.getAttribute("data-ready")==="1"){return;}'
            . 'if(setup(box)){box.setAttribute("data-ready","1");}else{pending++;}});'
            . 'if(pending>0&&(tries||0)<40){setTimeout(function(){initAll((tries||0)+1);},150);}'
            . 'else if(pending>0){document.querySelectorAll(".diagram-view").forEach(function(v){'
            . 'v.insertAdjacentHTML("beforebegin","<p class=\\"muted\\">Could not render this diagram. Use the source or the download buttons.</p>");});}}'
            . 'if(window.mermaid){mermaid.initialize({startOnLoad:false,theme:"default",flowchart:{useMaxWidth:false}});'
            . 'var started=(mermaid.run?mermaid.run({querySelector:".mermaid"}):Promise.resolve());'
            . 'Promise.resolve(started).then(function(){initAll(0);}).catch(function(){initAll(0);});}'
            . 'else{document.querySelectorAll(".diagram-view").forEach(function(v){'
            . 'v.insertAdjacentHTML("beforebegin","<p class=\\"muted\\">Diagram library could not load (no internet?). Use the source or download buttons below.</p>");});}'
            . '</script>';

        return $this->layout('Call flow', $body);
    }

    private function simulatePage(string $method): string
    {
        $result = '';
        $ani = '17185550199';
        $step = 'language';
        $digits = '';
        $speech = '';

        if ($method === 'POST') {
            if (!$this->auth->csrfValid((string)($_POST['csrf'] ?? ''))) {
                $result = '<p><strong>Invalid CSRF token.</strong></p>';
            } else {
                $ani = trim((string)($_POST['ani'] ?? $ani));
                $step = trim((string)($_POST['step'] ?? $step));
                $digits = trim((string)($_POST['digits'] ?? ''));
                $speech = trim((string)($_POST['speech'] ?? ''));
                if (!array_key_exists($step, Flow::steps())) {
                    $step = 'language';
                }
                // Call IDs are fixed internally: one simulator = one call.
                $params = [
                    'NmsAni' => $ani,
                    'NmsDnis' => '12125551212',
                    'OrigCallID' => 'sim-orig',
                    'TermCallID' => 'sim-term',
                    'Digits' => $digits,
                    'SpeechResult' => $speech,
                ];
                // The saved state decides which step runs (Flow::handle), so
                // the dropdown seeds it — the same way a real call gets there.
                // `step` is not passed as a parameter: it is not trusted.
                $simKey = StateStore::keyFromParams($params);
                $seeded = $this->state->load($simKey) ?? [];
                $seeded['step'] = $step;
                $seeded['ani'] = $ani;
                $seeded['language'] = (string)($seeded['language'] ?? $this->config->defaultLanguageKey());
                $this->state->save($simKey, $seeded);
                $xml = $this->flow->handle($params);
                $result = '<div class="card"><h3>XML returned</h3><pre>' . $this->esc($xml) . '</pre></div>';
            }
        }

        $options = '';
        foreach (Flow::steps() as $value => $label) {
            $options .= '<option value="' . $this->esc($value) . '"'
                . ($value === $step ? ' selected' : '') . '>' . $this->esc($label) . '</option>';
        }

        $body = '<p>Run one step of the IVR without a phone call. The dropdown lists every '
            . 'step the responder understands; the call keeps its state between runs.</p>'
            . '<form method="post" action="index.php?page=simulate">'
            . '<input type="hidden" name="csrf" value="' . $this->esc($this->auth->csrfToken()) . '">'
            . '<label>Step <select name="step">' . $options . '</select></label><br>'
            . '<label>Caller number <input name="ani" value="' . $this->esc($ani) . '" size="16"></label><br>'
            . '<label>Keypad digits <input name="digits" value="' . $this->esc($digits) . '" size="10"></label> '
            . '<label>Speech result <input name="speech" value="' . $this->esc($speech) . '" size="30"></label><br>'
            . '<button type="submit">Run step</button></form>'
            . $result;
        return $this->layout('Call simulator', $body);
    }
}
