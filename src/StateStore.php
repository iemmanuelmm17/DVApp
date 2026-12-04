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
    /** Header for encrypted files; lets old plaintext files be read safely. */
    private const MAGIC = "DVAPP-STATE-1\n";

    private string $dir;
    private int $ttl;
    private string $key;

    public function __construct(Config $config)
    {
        $this->dir = (string)$config->get('state.dir', __DIR__ . '/../storage/state');
        $this->ttl = max(60, (int)$config->get('state.ttl_seconds', 900));
        $this->key = trim((string)$config->get('state.encryption_key', ''));
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0770, true);
        }
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public function ttl(): int
    {
        return $this->ttl;
    }

    /** True when state files are encrypted at rest. */
    public function isEncrypted(): bool
    {
        return $this->key !== '';
    }

    /**
     * Encryption is available only when the sodium extension is loaded.
     * A configured key without sodium is refused rather than silently ignored.
     */
    public function encryptionUsable(): bool
    {
        return $this->key !== '' && function_exists('sodium_crypto_secretbox');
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

    private function derivedKey(): string
    {
        return hash('sha256', 'dvapp-state|' . $this->key, true);
    }

    private function encode(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return '';
        }
        if (!$this->encryptionUsable()) {
            return $json;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = sodium_crypto_secretbox($json, $nonce, $this->derivedKey());
        return self::MAGIC . base64_encode($nonce . $box);
    }

    /** @return array<string,mixed>|null */
    private function decode(string $raw): ?array
    {
        if (str_starts_with($raw, self::MAGIC)) {
            if (!$this->encryptionUsable()) {
                return null;
            }
            $blob = base64_decode(substr($raw, strlen(self::MAGIC)), true);
            if (!is_string($blob) || strlen($blob) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                return null;
            }
            $nonce = substr($blob, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $box = substr($blob, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $json = sodium_crypto_secretbox_open($box, $nonce, $this->derivedKey());
            if (!is_string($json)) {
                return null;
            }
        } else {
            // Plaintext file written before encryption was enabled (or with no
            // key configured).
            $json = $raw;
        }
        $data = json_decode($json, true);
        return is_array($data) ? $data : null;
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
        return $this->decode($raw);
    }

    /**
     * Write the state: temp file + rename (never a half-written file) and
     * per-file permissions where the OS supports them.
     *
     * @param array<string,mixed> $data
     */
    public function save(string $key, array $data): void
    {
        $data = $this->minimise($data);
        $data['_updated'] = time();

        // Never persist a full customer/subscription payload: those are held in
        // memory for the current step only.
        $payload = $this->encode($data);
        if ($payload === '') {
            return;
        }
        $path = $this->path($key);
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $payload, LOCK_EX) === false) {
            @unlink($tmp);
            return;
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return;
        }
        @chmod($path, 0600);
    }

    /**
     * Strip bulky API payloads from the state before it touches disk.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function minimise(array $data): array
    {
        // Flow stores slim copies of the customer/subscription lists; these
        // names are the raw API payloads and must never be persisted.
        $drop = ['customer', 'verification', 'lookup', 'lookup_results', 'session', 'profile', 'raw', 'response', 'data'];
        foreach ($drop as $key) {
            unset($data[$key]);
        }
        // Keep individual scalar fields short: a state file must stay tiny.
        // last_prompt / replayable_prompt are whole XML responses (a menu with
        // six prompts and a real action URL is ~700 bytes), and truncating XML
        // mid-tag is worse than storing it: they are exempt and capped by the
        // field's own limit instead.
        $keepWhole = ['last_prompt' => 4096, 'replayable_prompt' => 4096];
        foreach ($data as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            $limit = $keepWhole[(string)$key] ?? 500;
            if (strlen($value) > $limit) {
                $data[$key] = substr($value, 0, $limit);
            }
        }
        return $data;
    }

    public function delete(string $key): void
    {
        @unlink($this->path($key));
    }

    /** @return list<string> */
    public function files(): array
    {
        $found = glob(rtrim($this->dir, '/\\') . DIRECTORY_SEPARATOR . '*.json') ?: [];
        $out = [];
        foreach ($found as $file) {
            $out[] = $file;
        }
        return $out;
    }

    /**
     * Everything older than the TTL is removed. $limit bounds the work done
     * inside a phone-call request; 0 means no limit (the cleanup tool).
     */
    public function cleanup(int $limit = 0): int
    {
        $removed = 0;
        $now = time();
        foreach ($this->files() as $file) {
            if (basename($file)[0] === '.') {
                continue;
            }
            if ($now - (int)@filemtime($file) > $this->ttl) {
                if (@unlink($file)) {
                    $removed++;
                }
            }
            if ($limit > 0 && $removed >= $limit) {
                break;
            }
        }
        // Leftover temp files from an interrupted write.
        foreach (glob(rtrim($this->dir, '/\\') . DIRECTORY_SEPARATOR . '*.tmp') ?: [] as $tmp) {
            if ($now - (int)@filemtime($tmp) > 300) {
                @unlink($tmp);
            }
        }
        return $removed;
    }

    /**
     * Expired state files whose contents still hold a live API session token.
     * Used by tools/cleanup.php so a leaked token is closed instead of just
     * deleted.
     *
     * @return list<array{key:string,token:string,age:int}>
     */
    public function expiredSessions(): array
    {
        $out = [];
        $now = time();
        foreach ($this->files() as $file) {
            $age = $now - (int)@filemtime($file);
            if ($age <= $this->ttl) {
                continue;
            }
            $raw = @file_get_contents($file);
            if ($raw === false || $raw === '') {
                continue;
            }
            $data = $this->decode($raw);
            $token = (string)($data['session_token'] ?? '');
            if ($token !== '') {
                $out[] = [
                    'key' => basename($file, '.json'),
                    'token' => $token,
                    'age' => $age,
                ];
            }
        }
        return $out;
    }
}
