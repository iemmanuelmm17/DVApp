<?php
/**
 * The one way this server tells a human something urgent.
 *
 * A log line is not a notification: nobody reads it at 11pm. This class writes
 * the log line *and* sends it out — a webhook (Slack-compatible JSON) and an
 * email to the office — so a charge that happened after the caller hung up, or
 * an account detail changed from a phone, reaches someone who can act on it.
 *
 * It is deliberately best-effort: an alert that fails must never break the call
 * flow, so every send is wrapped and every failure is only logged.
 *
 * Config:
 *   'alerts' => [
 *       'email_to'    => 'office@example.com',  // '' = no email
 *       'email_from'  => 'ivr@example.com',
 *       'webhook_url' => 'https://hooks.slack.com/services/…', // '' = none
 *       'timeout'     => 3,
 *   ],
 */

declare(strict_types=1);

final class Alerts
{
    private Config $config;
    private Logger $logger;

    public function __construct(Config $config, Logger $logger)
    {
        $this->config = $config;
        $this->logger = $logger;
    }

    /**
     * Tell the office. Always logged; emailed and posted when configured.
     *
     * @param array<string,scalar|null> $details
     */
    public function notify(string $subject, array $details = [], string $severity = 'warning'): void
    {
        $logFile = (string)$this->config->get('logging.admin_log', 'admin.log');
        $method = $severity === 'error' ? 'error' : 'warning';
        $this->logger->{$method}($logFile, 'ALERT: ' . $subject, $details);

        $body = $this->format($subject, $details);
        $this->postWebhook($subject, $body);
        $to = trim((string)$this->config->get('alerts.email_to', ''));
        if ($to !== '') {
            $this->sendEmail($to, '[Dee Voch IVR] ' . $subject, $body);
        }
    }

    /**
     * A plain email — used for the "your details were changed by phone" notice
     * to the customer, which is not an alert but is the same pipe.
     */
    public function sendEmail(string $to, string $subject, string $body): bool
    {
        $to = trim($to);
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $from = trim((string)$this->config->get('alerts.email_from', ''));
        if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $from = 'no-reply@' . (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        }
        $headers = [
            'From: ' . $from,
            'Content-Type: text/plain; charset=UTF-8',
            'MIME-Version: 1.0',
            'X-Mailer: DVApp IVR',
        ];
        $ok = false;
        try {
            $ok = @mail($to, $subject, $body, implode("\r\n", $headers));
        } catch (Throwable $e) {
            $ok = false;
        }
        if (!$ok) {
            $this->logger->warning(
                (string)$this->config->get('logging.error_log', 'errors.log'),
                'Email could not be sent',
                ['subject' => substr($subject, 0, 80), 'to_domain' => substr(strrchr($to, '@') ?: '', 1)]
            );
        }
        return (bool)$ok;
    }

    /**
     * Slack-compatible: a single "text" field. Any other endpoint that accepts
     * JSON will get the same body.
     *
     * @param array<string,scalar|null> $details
     */
    private function postWebhook(string $subject, string $body): void
    {
        $url = trim((string)$this->config->get('alerts.webhook_url', ''));
        if ($url === '') {
            return;
        }
        $payload = json_encode(['text' => '*Dee Voch IVR — ' . $subject . "*\n" . $body], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            return;
        }
        $timeout = max(1, (int)$this->config->get('alerts.timeout', 3));
        try {
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $payload,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => $timeout,
                    CURLOPT_CONNECTTIMEOUT => $timeout,
                ]);
                curl_exec($ch);
                curl_close($ch);
                return;
            }
            $context = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $payload,
                'timeout' => $timeout,
            ]]);
            @file_get_contents($url, false, $context);
        } catch (Throwable $e) {
            $this->logger->warning(
                (string)$this->config->get('logging.error_log', 'errors.log'),
                'Alert webhook failed',
                ['subject' => substr($subject, 0, 80)]
            );
        }
    }

    /** @param array<string,scalar|null> $details */
    private function format(string $subject, array $details): string
    {
        $lines = [$subject, ''];
        foreach ($details as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $lines[] = str_replace('_', ' ', (string)$name) . ': ' . (string)$value;
        }
        $lines[] = '';
        $lines[] = 'Time: ' . gmdate('c');
        return implode("\n", $lines);
    }
}
