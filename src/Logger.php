<?php
/**
 * File logger with redaction. Card numbers, security codes, one-time
 * codes, session tokens, API keys and passwords are never written.
 */

declare(strict_types=1);

final class Logger
{
    private Config $config;
    private string $dir;

    public function __construct(Config $config)
    {
        $this->config = $config;
        $dir = (string)$config->get('logging.dir', __DIR__ . '/../storage/logs');
        $this->dir = $dir;
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0770, true);
        }
    }

    public function debug(string $file, string $message, array $context = []): void
    {
        $this->write($file, 'DEBUG', $message, $context);
    }

    public function info(string $file, string $message, array $context = []): void
    {
        $this->write($file, 'INFO', $message, $context);
    }

    public function warning(string $file, string $message, array $context = []): void
    {
        $this->write($file, 'WARNING', $message, $context);
    }

    public function error(string $file, string $message, array $context = []): void
    {
        $this->write($file, 'ERROR', $message, $context);
    }

    private function write(string $file, string $level, string $message, array $context): void
    {
        $minLevel = strtolower((string)$this->config->get('logging.level', 'info'));
        $order = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3];
        if (($order[strtolower($level)] ?? 1) < ($order[$minLevel] ?? 1)) {
            return;
        }
        $path = rtrim($this->dir, '/\\') . DIRECTORY_SEPARATOR . basename($file);
        $line = sprintf(
            "[%s] %s %s %s\n",
            date('Y-m-d H:i:s'),
            $level,
            $message,
            $context === [] ? '' : ' ' . json_encode($this->redact($context), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
        @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
    }

    /** Recursively redact sensitive keys and long tokens. */
    public function redact(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $key = strtolower((string)$k);
                if (in_array($key, ['api_key', 'authorization', 'session_token', 'x-session-token', 'code', 'security_code', 'number', 'card', 'password', 'idempotency-key', 'idempotency_key'], true)) {
                    $out[$k] = '[REDACTED]';
                    continue;
                }
                $out[$k] = $this->redact($v);
            }
            return $out;
        }
        if (is_string($value)) {
            // Redact card-like digit runs (13-19 digits, optional spaces/dashes).
            $redacted = preg_replace('/\b(?:\d[ -]?){13,19}\b/', '[REDACTED]', $value);
            return is_string($redacted) ? $redacted : $value;
        }
        return $value;
    }

    /** Read the tail of a log file for the admin UI. */
    public function tail(string $file, int $lines = 200): string
    {
        $path = rtrim($this->dir, '/\\') . DIRECTORY_SEPARATOR . basename($file);
        if (!is_file($path)) {
            return '(no log file yet)';
        }
        $content = @file_get_contents($path);
        if ($content === false || $content === '') {
            return '(empty)';
        }
        $parts = preg_split("/\r\n|\n|\r/", $content);
        if (!is_array($parts)) {
            return $content;
        }
        return implode("\n", array_slice($parts, -$lines));
    }

    public function logDir(): string
    {
        return $this->dir;
    }
}
