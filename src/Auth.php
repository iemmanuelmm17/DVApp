<?php
/**
 * Admin login from a simple text file (username:password per line).
 * Session-based, CSRF-protected, with basic brute-force throttling.
 */

declare(strict_types=1);

final class Auth
{
    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    public function usersFile(): string
    {
        return (string)$this->config->get('admin.users_file', __DIR__ . '/../config/users.txt');
    }

    /** @return array<string,string> username => password */
    public function loadUsers(): array
    {
        $file = $this->usersFile();
        if (!is_file($file)) {
            return [];
        }
        $users = [];
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $users[substr($line, 0, $pos)] = substr($line, $pos + 1);
        }
        return $users;
    }

    public function check(string $username, string $password): bool
    {
        $users = $this->loadUsers();
        if (!isset($users[$username])) {
            // Constant-time-ish: still compare against a dummy.
            hash_equals('dummy', $password);
            return false;
        }
        return hash_equals($users[$username], $password);
    }

    public function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_set_cookie_params([
            'lifetime' => (int)$this->config->get('admin.session_lifetime', 3600),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public function isLoggedIn(): bool
    {
        $this->startSession();
        return !empty($_SESSION['dv_admin_user']);
    }

    public function login(string $username): void
    {
        $this->startSession();
        session_regenerate_id(true);
        $_SESSION['dv_admin_user'] = $username;
        $_SESSION['dv_csrf'] = bin2hex(random_bytes(16));
    }

    public function logout(): void
    {
        $this->startSession();
        $_SESSION = [];
        session_destroy();
    }

    public function csrfToken(): string
    {
        $this->startSession();
        if (empty($_SESSION['dv_csrf'])) {
            $_SESSION['dv_csrf'] = bin2hex(random_bytes(16));
        }
        return (string)$_SESSION['dv_csrf'];
    }

    public function csrfValid(?string $token): bool
    {
        $this->startSession();
        return is_string($token) && !empty($_SESSION['dv_csrf']) && hash_equals((string)$_SESSION['dv_csrf'], $token);
    }

    // -- Brute-force throttle (file per IP) ----------------------------

    private function attemptsFile(): string
    {
        $dir = __DIR__ . '/../storage/state';
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        return $dir . DIRECTORY_SEPARATOR . 'login-' . substr(hash('sha256', $ip), 0, 16) . '.json';
    }

    public function tooManyAttempts(): bool
    {
        $file = $this->attemptsFile();
        if (!is_file($file)) {
            return false;
        }
        $data = json_decode((string)@file_get_contents($file), true);
        if (!is_array($data)) {
            return false;
        }
        $max = (int)$this->config->get('admin.max_login_attempts', 10);
        return (int)($data['count'] ?? 0) >= $max && (time() - (int)($data['first'] ?? 0)) < 900;
    }

    public function recordAttempt(): void
    {
        $file = $this->attemptsFile();
        $data = json_decode((string)@file_get_contents($file), true);
        if (!is_array($data) || (time() - (int)($data['first'] ?? 0)) >= 900) {
            $data = ['count' => 1, 'first' => time()];
        } else {
            $data['count'] = (int)($data['count'] ?? 0) + 1;
        }
        @file_put_contents($file, json_encode($data), LOCK_EX);
    }

    public function clearAttempts(): void
    {
        @unlink($this->attemptsFile());
    }
}
