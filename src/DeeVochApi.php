<?php
/**
 * Dee Voch phone API client (https://dev.deevoch.com/api/phone/v1).
 * JSON in, JSON out. Bearer API key on every request; X-Session-Token
 * on customer endpoints. All calls are logged with redaction.
 */

declare(strict_types=1);

/**
 * Not final: the call-flow tests script the transport by subclassing
 * request(), so every request body and header can be asserted without a
 * network. Production code always uses this class as-is.
 */
class DeeVochApi
{
    private Config $config;
    private Logger $logger;
    private string $baseUrl;
    private string $apiKey;
    private bool $sslWarned = false;

    public function __construct(Config $config, Logger $logger)
    {
        $this->config = $config;
        $this->logger = $logger;
        $this->baseUrl = rtrim((string)$config->get('deevoch_api.base_url', ''), '/');
        $this->apiKey = (string)$config->get('deevoch_api.api_key', '');
    }

    /**
     * Certificate checking is on by default. Turning it off is sometimes needed
     * against a staging box with a private CA, but it must never be silent: the
     * dashboard shows it and the first call of each request logs it.
     */
    private function sslVerificationEnabled(): bool
    {
        return (bool)$this->config->get('deevoch_api.verify_ssl', true);
    }

    private function warnIfSslDisabled(): void
    {
        if ($this->sslWarned || $this->sslVerificationEnabled()) {
            return;
        }
        $this->sslWarned = true;
        $this->logger->warning(
            (string)$this->config->get('logging.api_log', 'api.log'),
            'TLS certificate verification is DISABLED (deevoch_api.verify_ssl = false). '
            . 'Traffic to the API can be intercepted. Turn it back on for production.'
        );
    }

    /**
     * Generic request.
     * @param array<string,mixed>|null $body
     * @param array<string,string> $extraHeaders
     * @return array{ok:bool,status:int,data:mixed,warnings:list<string>,error:array{code:string,message:string}|null,raw:mixed}
     */
    public function request(string $method, string $path, ?array $body = null, ?string $sessionToken = null, array $extraHeaders = [], ?int $timeoutSeconds = null): array
    {
        // A single retry on timeout / 5xx, but ONLY for read-only calls.
        // Charging calls are never retried blindly; they rely on the caller
        // supplying an Idempotency-Key instead.
        $isReadOnly = strtoupper($method) === 'GET';
        $retries = $isReadOnly ? max(0, (int)$this->config->get('deevoch_api.retry_readonly', 1)) : 0;
        // 429 means "nothing was processed", so one short wait is safe for any
        // method — including a charge, which keeps its Idempotency-Key.
        $rateLimitRetries = max(0, (int)$this->config->get('deevoch_api.retry_rate_limited', 1));
        $attempt = 0;
        $limited = 0;
        $result = $this->failure(0, 'server_error', 'Request was not sent.');
        while (true) {
            $attempt++;
            $result = $this->perform($method, $path, $body, $sessionToken, $extraHeaders, $timeoutSeconds);
            $status = (int)$result['status'];
            if ($status === 429 && $limited < $rateLimitRetries) {
                $limited++;
                $wait = $this->retryAfterSeconds($result);
                $this->logger->warning(
                    (string)$this->config->get('logging.api_log', 'api.log'),
                    'API rate limited, waiting',
                    ['path' => $path, 'wait_seconds' => $wait, 'attempt' => $attempt]
                );
                usleep($wait * 1000000);
                $attempt--;
                continue;
            }
            $retryable = $status === 0 || $status >= 500;
            if (!$retryable || $attempt > $retries) {
                break;
            }
            $this->logger->warning(
                (string)$this->config->get('logging.api_log', 'api.log'),
                'API retry',
                ['path' => $path, 'attempt' => $attempt, 'status' => $status]
            );
            usleep(250000);
        }
        return $result;
    }

    /**
     * How long to wait after a 429: the server's Retry-After when it sends one
     * (capped, so a phone call is never held for long), otherwise 1 second.
     * @param array<string,mixed> $result
     */
    private function retryAfterSeconds(array $result): int
    {
        $max = max(1, (int)$this->config->get('deevoch_api.retry_after_max_seconds', 5));
        $after = $result['retry_after'] ?? null;
        if (is_numeric($after) && (int)$after > 0) {
            return min($max, max(1, (int)$after));
        }
        return 1;
    }

    /**
     * One HTTP attempt.
     * @param array<string,mixed>|null $body
     * @param array<string,string> $extraHeaders
     * @return array{ok:bool,status:int,data:mixed,warnings:list<string>,error:array{code:string,message:string}|null,raw:mixed}
     */
    private function perform(string $method, string $path, ?array $body, ?string $sessionToken, array $extraHeaders, ?int $timeoutSeconds = null): array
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
        $this->warnIfSslDisabled();

        // Never log request bodies: they carry phone numbers, one-time codes
        // and customer data. Field names are enough to debug.
        $this->logger->info($logFile, 'API request', [
            'method' => strtoupper($method),
            'path' => $path,
            'body_fields' => is_array($body) ? array_keys($body) : [],
            'has_session' => $sessionToken !== null && $sessionToken !== '',
            'has_idempotency' => isset($extraHeaders['Idempotency-Key']),
        ]);

        $ch = curl_init($url);
        if ($ch === false) {
            return $this->failure(0, 'server_error', 'Could not initialise HTTP client.');
        }
        $payload = $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $verifyTls = $this->sslVerificationEnabled();
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeoutSeconds !== null && $timeoutSeconds > 0
                ? $timeoutSeconds
                : (int)$this->config->get('deevoch_api.timeout_seconds', 15),
            CURLOPT_SSL_VERIFYPEER => $verifyTls,
            CURLOPT_SSL_VERIFYHOST => $verifyTls ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);
        $retryAfter = defined('CURLINFO_RETRY_AFTER') ? curl_getinfo($ch, CURLINFO_RETRY_AFTER) : null;
        // curl_close() is a no-op since PHP 8.0 and deprecated in 8.5: the
        // handle is freed when it goes out of scope.
        unset($ch);

        if ($raw === false) {
            $this->logger->error($logFile, 'API transport error', ['path' => $path, 'error' => $curlError]);
            return $this->failure(0, 'server_error', 'The service is unavailable. Please try again.');
        }

        $decoded = json_decode((string)$raw, true);

        // Log a summary only — names, addresses, emails, card last-4 and
        // verification ids must never reach the log file.
        $logContext = [
            'path' => $path,
            'status' => $status,
            'error_code' => is_array($decoded) && is_array($decoded['error'] ?? null)
                ? (string)($decoded['error']['code'] ?? '')
                : '',
            'warnings' => is_array($decoded) && is_array($decoded['warnings'] ?? null)
                ? count($decoded['warnings'])
                : 0,
            'data' => $this->summarize($decoded['data'] ?? null),
        ];
        if ($status === 429) {
            $logContext['retry_after'] = $retryAfter;
        }
        $this->logger->info($logFile, 'API response', $logContext);

        if ($status >= 200 && $status < 300) {
            // Any 2xx is a success, even with an empty or non-JSON body
            // (204 No Content, 202 Accepted). Treating those as failures used
            // to turn a sent verification code into "we could not send a code".
            if (!is_array($decoded)) {
                $this->logger->warning($logFile, 'API success with an empty body', [
                    'path' => $path,
                    'status' => $status,
                    'body_bytes' => strlen((string)$raw),
                ]);
                $decoded = [];
            }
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
        $result['retry_after'] = $retryAfter;
        // Preserve extra error fields (attempts_left, fields, quote, ...).
        if (is_array($error)) {
            $result['error'] = array_merge($result['error'], $error);
        }
        return $result;
    }

    /**
     * Shape-only summary of a response body for logging: no values, except a
     * few non-personal identifiers that make support calls possible.
     * @return array<string,mixed>
     */
    private function summarize(mixed $data): array
    {
        if (!is_array($data)) {
            return ['type' => gettype($data)];
        }
        $safeIds = ['id', 'customer_id', 'subscription_id', 'count', 'total', 'status'];
        $summary = [
            'type' => array_is_list($data) ? 'list' : 'object',
            'size' => array_is_list($data) ? count($data) : count(array_keys($data)),
            'fields' => array_slice(array_map('strval', array_keys($data)), 0, 40),
        ];
        foreach ($safeIds as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                $summary[$key] = is_bool($data[$key]) ? $data[$key] : (string)$data[$key];
            }
        }
        return $summary;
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

    /**
     * A verification send is synchronous inside the web request, and the caller
     * is sitting in a Gather while it runs. With deevoch_api.timeout_seconds at
     * 15 and one retry that is up to half a minute of silence, so this call
     * gets its own shorter budget (deevoch_api.verification_timeout_seconds);
     * a send that misses it is retried by the caller pressing 1, not by making
     * them wait twice as long.
     */
    public function sendVerification(string $type, string $value): array
    {
        return $this->request('POST', 'verifications', ['type' => $type, 'value' => $value], null, [],
            max(1, (int)$this->config->get('deevoch_api.verification_timeout_seconds', 6)));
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

    // -- Additional subscription for an existing customer ---------------
    // The card on file is charged, exactly like a renewal: no card data is
    // ever sent from here.

    /**
     * The plans that can be added to an account come from the delivery zone
     * (subscription.zones_path): `GET zones/{zip}` returns `plans[]` with the
     * `cycle_id` the create call needs. There is no standalone plan list.
     */

    /**
     * Create one more subscription for a customer that already exists.
     * Path and body are configurable (subscription.*) because the exact shape
     * differs between API versions.
     *
     * @param array<string,mixed> $body
     * @return array{ok:bool,status:int,data:mixed,warnings:list<string>,error:array<string,mixed>|null,raw:mixed}
     */
    public function createSubscription(int $customerId, string $sessionToken, string $idempotencyKey, array $body): array
    {
        $method = (string)$this->config->get('subscription.create_method', 'POST');
        $template = (string)$this->config->get('subscription.create_path', 'customers/{customer_id}/subscriptions');
        $path = str_replace('{customer_id}', (string)$customerId, $template);
        $configured = $this->config->get('subscription.body', []);
        $payload = array_merge(is_array($configured) ? $configured : [], $body);
        $headers = [];
        if ($idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        return $this->request($method, $path, $payload === [] ? null : $payload, $sessionToken, $headers);
    }

    // -- Cards on file ---------------------------------------------------
    // Adding a card is the ONE place this app touches a card number. It is off
    // by default (features.card_taking_enabled), every field name and the path
    // come from config because the endpoint is not in the docs we have, and the
    // number is never logged: only the brand and the last four ever leave
    // addCard().

    /**
     * Store a new card on an existing customer's account.
     *
     * Config (cards.*): path/method, whether the fields are wrapped
     * (`nested`), the field name for each value, extra `body` fields, and how
     * the expiry year is written (`full` 2029 or `short` 29).
     *
     * @param array{number:string,exp_month:string,exp_year:string,cvv?:string,name?:string} $card
     * @return array{ok:bool,status:int,data:mixed,warnings:list<string>,error:array<string,mixed>|null,raw:mixed}
     */
    public function addCard(int $customerId, string $sessionToken, array $card, string $idempotencyKey = ''): array
    {
        $method = (string)$this->config->get('cards.method', 'POST');
        $template = (string)$this->config->get('cards.path', 'customers/{customer_id}/cards');
        $path = str_replace('{customer_id}', (string)$customerId, $template);

        $yearFormat = strtolower((string)$this->config->get('cards.expiry_year_format', 'full'));
        $year = (string)($card['exp_year'] ?? '');
        if ($year !== '' && $yearFormat === 'short' && strlen($year) === 4) {
            $year = substr($year, -2);
        }

        $values = [
            'number' => (string)($card['number'] ?? ''),
            'exp_month' => (string)($card['exp_month'] ?? ''),
            'exp_year' => $year,
            'cvv' => (string)($card['cvv'] ?? ''),
            'billing_zip' => (string)($card['billing_zip'] ?? ''),
            'name' => (string)($card['name'] ?? ''),
        ];
        $fieldNames = [
            'number' => (string)$this->config->get('cards.number_field', 'number'),
            'exp_month' => (string)$this->config->get('cards.expiry_month_field', 'exp_month'),
            'exp_year' => (string)$this->config->get('cards.expiry_year_field', 'exp_year'),
            'cvv' => (string)$this->config->get('cards.cvv_field', 'cvv'),
            'billing_zip' => (string)$this->config->get('cards.zip_field', 'billing_zip'),
            'name' => (string)$this->config->get('cards.name_field', 'name'),
        ];
        $fields = [];
        foreach ($values as $key => $value) {
            // A field with no configured name, or no value (an empty CVV, an
            // unknown customer name), is simply not sent.
            if ($fieldNames[$key] === '' || $value === '') {
                continue;
            }
            $fields[$fieldNames[$key]] = $value;
        }

        $nested = trim((string)$this->config->get('cards.nested', 'card'));
        $extra = $this->config->get('cards.body', []);
        $body = is_array($extra) ? $extra : [];
        if ($nested !== '') {
            $body[$nested] = $fields;
        } else {
            $body = array_merge($body, $fields);
        }

        $headers = [];
        if ($idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        return $this->request($method, $path, $body, $sessionToken, $headers);
    }

    // -- Signup helpers (read-only; charges stay disabled) -------------

    /**
     * Zone for a delivery ZIP: plans, city/state, currency and the start weeks.
     * Path is configurable (subscription.zones_path, `{zip}` is replaced).
     */
    public function getZone(string $zip): array
    {
        $template = (string)$this->config->get('subscription.zones_path', 'zones/{zip}');
        $path = str_replace('{zip}', rawurlencode($zip), trim($template, '/'));
        return $this->request('GET', $path === '' ? 'zones/' . rawurlencode($zip) : $path);
    }

    public function getTerms(): array
    {
        return $this->request('GET', 'terms');
    }

    /**
     * Is this promo code good for this zone, cycle and phone? The path, the
     * query and the shape are config (signup.promo_*) because the endpoint is
     * not in the docs we have.
     * @param array<string,string> $query zip / cycle_id / phone
     */
    public function getPromo(string $code, array $query = []): array
    {
        $template = (string)$this->config->get('signup.promo_path', 'promos/{code}');
        $path = str_replace('{code}', rawurlencode($code), trim($template, '/'));
        if ((bool)$this->config->get('signup.promo_query', true) && $query !== []) {
            $path .= '?' . http_build_query($query);
        }
        return $this->request('GET', $path);
    }

    /**
     * Create an account and its first order in one call.
     *
     * This endpoint is not documented for the phone API: the path, every field
     * name and the extra body all come from config (signup.*), and the whole
     * screen is behind features.new_customer_signup_enabled. A fresh
     * Idempotency-Key per attempt — the caller reuses it only to retry the
     * same timed-out attempt.
     * @param array<string,mixed> $body
     */
    public function createSignup(array $body, string $idempotencyKey): array
    {
        $method = (string)$this->config->get('signup.method', 'POST');
        $path = trim((string)$this->config->get('signup.path', 'signups'), '/');
        $headers = [];
        if ($idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        return $this->request($method, $path === '' ? 'signups' : $path, $body === [] ? null : $body, null, $headers);
    }

    /**
     * Change account contact details. Only the fields handed in are sent: the
     * caller's IVR flow decides which one it just confirmed.
     * @param array<string,mixed> $changes
     */
    public function updateCustomer(int $customerId, string $sessionToken, array $changes): array
    {
        $method = (string)$this->config->get('customers.update_method', 'PATCH');
        $template = (string)$this->config->get('customers.update_path', 'customers/{customer_id}');
        $path = str_replace('{customer_id}', (string)$customerId, $template);
        return $this->request($method, $path, $changes, $sessionToken);
    }

    /**
     * Point a subscription at a saved card. Only the saved card's id is sent —
     * a number is never part of this call.
     */
    public function setSubscriptionCard(int $customerId, int $subscriptionId, int $cardId, string $sessionToken): array
    {
        $method = (string)$this->config->get('cards.set_method', 'PUT');
        $template = (string)$this->config->get('cards.set_path', 'customers/{customer_id}/subscriptions/{subscription_id}/card');
        $path = str_replace(
            ['{customer_id}', '{subscription_id}'],
            [(string)$customerId, (string)$subscriptionId],
            $template
        );
        return $this->request($method, $path, ['card_id' => $cardId], $sessionToken);
    }

    /**
     * Remove a saved card. The API refuses while a subscription still uses it
     * (card_in_use), and the IVR says so rather than pretending otherwise.
     */
    public function deleteCard(int $customerId, int $cardId, string $sessionToken): array
    {
        $method = (string)$this->config->get('cards.delete_method', 'DELETE');
        $template = (string)$this->config->get('cards.delete_path', 'customers/{customer_id}/cards/{card_id}');
        $path = str_replace(
            ['{customer_id}', '{card_id}'],
            [(string)$customerId, (string)$cardId],
            $template
        );
        return $this->request($method, $path, null, $sessionToken);
    }

    /**
     * Price a subscription before it is created. Path is configurable
     * (subscription.quote_path).
     */
    public function quote(array $body, ?string $sessionToken = null): array
    {
        $template = (string)$this->config->get('subscription.quote_path', 'quote');
        $path = trim($template, '/');
        return $this->request('POST', $path === '' ? 'quote' : $path, $body, $sessionToken);
    }
}
