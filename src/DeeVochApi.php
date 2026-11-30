<?php
/**
 * Dee Voch phone API client (https://dev.deevoch.com/api/phone/v1).
 * JSON in, JSON out. Bearer API key on every request; X-Session-Token
 * on customer endpoints. All calls are logged with redaction.
 */

declare(strict_types=1);

final class DeeVochApi
{
    private Config $config;
    private Logger $logger;
    private string $baseUrl;
    private string $apiKey;

    public function __construct(Config $config, Logger $logger)
    {
        $this->config = $config;
        $this->logger = $logger;
        $this->baseUrl = rtrim((string)$config->get('deevoch_api.base_url', ''), '/');
        $this->apiKey = (string)$config->get('deevoch_api.api_key', '');
    }

    /**
     * Generic request.
     * @param array<string,mixed>|null $body
     * @param array<string,string> $extraHeaders
     * @return array{ok:bool,status:int,data:mixed,warnings:list<string>,error:array{code:string,message:string}|null,raw:mixed}
     */
    public function request(string $method, string $path, ?array $body = null, ?string $sessionToken = null, array $extraHeaders = []): array
    {
        $url = $this->baseUrl . '/' . ltrim($path, '/');
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
        ];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }
        if ($sessionToken !== null && $sessionToken !== '') {
            $headers[] = 'X-Session-Token: ' . $sessionToken;
        }
        foreach ($extraHeaders as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }

        $logFile = (string)$this->config->get('logging.api_log', 'api.log');
        $this->logger->info($logFile, 'API request', [
            'method' => $method,
            'path' => $path,
            'body' => $body,
            'has_session' => $sessionToken !== null && $sessionToken !== '',
        ]);

        $ch = curl_init($url);
        if ($ch === false) {
            return $this->failure(0, 'server_error', 'Could not initialise HTTP client.');
        }
        $payload = $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => (int)$this->config->get('deevoch_api.timeout_seconds', 15),
            CURLOPT_SSL_VERIFYPEER => (bool)$this->config->get('deevoch_api.verify_ssl', true),
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            $this->logger->error($logFile, 'API transport error', ['path' => $path, 'error' => $curlError]);
            return $this->failure(0, 'server_error', 'The service is unavailable. Please try again.');
        }

        $decoded = json_decode((string)$raw, true);
        $this->logger->info($logFile, 'API response', [
            'path' => $path,
            'status' => $status,
            'body' => $decoded,
        ]);

        if ($status >= 200 && $status < 300 && is_array($decoded)) {
            $data = $decoded['data'] ?? null;
            $warnings = $decoded['warnings'] ?? [];
            return [
                'ok' => true,
                'status' => $status,
                'data' => $data,
                'warnings' => is_array($warnings) ? array_values(array_map('strval', $warnings)) : [],
                'error' => null,
                'raw' => $decoded,
            ];
        }

        $error = is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])
            ? $decoded['error']
            : null;
        $code = isset($error['code']) ? (string)$error['code'] : 'server_error';
        $message = isset($error['message']) ? (string)$error['message'] : 'Something went wrong.';
        $result = $this->failure($status, $code, $message);
        $result['raw'] = $decoded;
        // Preserve extra error fields (attempts_left, fields, quote, ...).
        if (is_array($error)) {
            $result['error'] = array_merge($result['error'], $error);
        }
        return $result;
    }

    /** @return array{ok:bool,status:int,data:mixed,warnings:list<string>,error:array{code:string,message:string}|null,raw:mixed} */
    private function failure(int $status, string $code, string $message): array
    {
        return [
            'ok' => false,
            'status' => $status,
            'data' => null,
            'warnings' => [],
            'error' => ['code' => $code, 'message' => $message],
            'raw' => null,
        ];
    }

    // -- Caller verification -------------------------------------------

    public function lookup(string $phone): array
    {
        return $this->request('POST', 'callers/lookup', ['phone' => $phone]);
    }

    public function sendVerification(string $type, string $value): array
    {
        return $this->request('POST', 'verifications', ['type' => $type, 'value' => $value]);
    }

    public function checkVerification(string $verificationId, string $code): array
    {
        return $this->request('POST', 'verifications/' . rawurlencode($verificationId) . '/check', ['code' => $code]);
    }

    public function getSession(string $sessionToken): array
    {
        return $this->request('GET', 'session', null, $sessionToken);
    }

    public function closeSession(string $sessionToken): array
    {
        return $this->request('DELETE', 'session', null, $sessionToken);
    }

    // -- Customer account ----------------------------------------------

    public function getCustomer(int $customerId, string $sessionToken): array
    {
        return $this->request('GET', 'customers/' . $customerId, null, $sessionToken);
    }

    public function getSubscriptions(int $customerId, string $sessionToken): array
    {
        return $this->request('GET', 'customers/' . $customerId . '/subscriptions', null, $sessionToken);
    }

    public function getSubscription(int $customerId, int $subscriptionId, string $sessionToken): array
    {
        return $this->request('GET', 'customers/' . $customerId . '/subscriptions/' . $subscriptionId, null, $sessionToken);
    }

    /**
     * @param array{delivery?:array<string,string>,auto_renew?:bool} $changes
     */
    public function patchSubscription(int $customerId, int $subscriptionId, array $changes, string $sessionToken): array
    {
        return $this->request('PATCH', 'customers/' . $customerId . '/subscriptions/' . $subscriptionId, $changes, $sessionToken);
    }

    public function getRenewal(int $customerId, int $subscriptionId, string $sessionToken): array
    {
        return $this->request('GET', 'customers/' . $customerId . '/subscriptions/' . $subscriptionId . '/renewal', null, $sessionToken);
    }

    /**
     * Renew a subscription by charging the card already on file.
     * No card details are ever sent from here — that is what keeps the IVR
     * out of PCI scope.
     *
     * Endpoint is configurable (config.renewal.*) because the exact path can
     * differ between API versions.
     *
     * @param array<string,mixed> $extraBody
     * @return array{ok:bool,status:int,data:mixed,warnings:list<string>,error:array<string,mixed>|null,raw:mixed}
     */
    public function renewSubscription(
        int $customerId,
        int $subscriptionId,
        string $sessionToken,
        string $idempotencyKey,
        array $extraBody = []
    ): array {
        $method = (string)$this->config->get('renewal.method', 'POST');
        $template = (string)$this->config->get('renewal.path', 'customers/{customer_id}/subscriptions/{subscription_id}/renew');
        $path = str_replace(
            ['{customer_id}', '{subscription_id}'],
            [(string)$customerId, (string)$subscriptionId],
            $template
        );
        $configuredBody = $this->config->get('renewal.body', []);
        $body = array_merge(is_array($configuredBody) ? $configuredBody : [], $extraBody);
        $headers = [];
        if ($idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        return $this->request($method, $path, $body === [] ? null : $body, $sessionToken, $headers);
    }

    // -- Signup helpers (read-only; charges stay disabled) -------------

    public function getZone(string $zip): array
    {
        return $this->request('GET', 'zones/' . rawurlencode($zip));
    }

    public function getTerms(): array
    {
        return $this->request('GET', 'terms');
    }

    public function quote(array $body, ?string $sessionToken = null): array
    {
        return $this->request('POST', 'quote', $body, $sessionToken);
    }
}
