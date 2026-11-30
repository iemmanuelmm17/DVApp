<?php
/**
 * File-based call state store.
 *
 * NetSapiens Core posts to the Web Responder without cookies, so PHP
 * session_id() cannot track a call. We key state by OrigCallID +
 * TermCallID (falling back to NmsAni + a caller-supplied session id).
 * Files live outside the web root with restrictive permissions.
 */

declare(strict_types=1);

final class StateStore
{
    private string $dir;
    private int $ttl;

    public function __construct(Config $config)
    {
        $this->dir = (string)$config->get('state.dir', __DIR__ . '/../storage/state');
        $this->ttl = (int)$config->get('state.ttl_seconds', 1800);
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0770, true);
        }
    }

    /** Build a safe key from NetSapiens URL parameters. */
    public static function keyFromParams(array $params): string
    {
        $orig = self::clean((string)($params['OrigCallID'] ?? ''));
        $term = self::clean((string)($params['TermCallID'] ?? ''));
        $ani = self::clean((string)($params['NmsAni'] ?? ''));
        if ($orig !== '' || $term !== '') {
            return 'call-' . substr(hash('sha256', $orig . '|' . $term), 0, 32);
        }
        if ($ani !== '') {
            return 'ani-' . substr(hash('sha256', $ani), 0, 32);
        }
        return 'anon-' . substr(hash('sha256', (string)($params['dv_session'] ?? 'test')), 0, 32);
    }

    private static function clean(string $value): string
    {
        return trim(preg_replace('/[^A-Za-z0-9_\-]/', '', $value) ?? '');
    }

    private function path(string $key): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_\-]/', '', $key) ?? 'unknown';
        return rtrim($this->dir, '/\\') . DIRECTORY_SEPARATOR . $safe . '.json';
    }

    /** @return array<string,mixed>|null */
    public function load(string $key): ?array
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            return null;
        }
        if (time() - (int)@filemtime($path) > $this->ttl) {
            @unlink($path);
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /** @param array<string,mixed> $data */
    public function save(string $key, array $data): void
    {
        $path = $this->path($key);
        $data['_updated'] = time();
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return;
        }
        @file_put_contents($path, $json, LOCK_EX);
        @chmod($path, 0600);
    }

    public function delete(string $key): void
    {
        @unlink($this->path($key));
    }

    public function cleanup(): int
    {
        $removed = 0;
        $files = glob(rtrim($this->dir, '/\\') . DIRECTORY_SEPARATOR . '*.json') ?: [];
        foreach ($files as $file) {
            if (time() - (int)@filemtime($file) > $this->ttl) {
                if (@unlink($file)) {
                    $removed++;
                }
            }
        }
        return $removed;
    }
}
