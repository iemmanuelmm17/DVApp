<?php
/**
 * Pure formatting helpers for IVR prompts, currency, digits, dates, and addresses.
 */

declare(strict_types=1);

final class FlowFormatter
{
    /** @param array<string,string> $vars */
    public static function renderText(string $template, array $vars): string
    {
        $map = [];
        foreach ($vars as $k => $v) {
            $value = (string)$v;
            // "399 USD" is not speech: a caller should hear "399 dollars".
            if ($k === 'currency') {
                $value = self::spokenCurrency($value);
            }
            // A card's last four is a label, not a number: 4242 is "4 2 4 2".
            if (in_array($k, ['last_four', 'last4'], true) || ($k === 'card' && preg_match('/^\d{2,6}$/', $value) === 1)) {
                $value = self::speakDigits($value);
            }
            $map['{' . $k . '}'] = $value;
        }
        return strtr($template, $map);
    }

    /** USD -> "dollars", ILS -> "shekels": what a person says out loud. */
    public static function spokenCurrency(string $code): string
    {
        $name = match (strtoupper(trim($code))) {
            'USD' => 'dollars',
            'ILS' => 'shekels',
            'EUR' => 'euros',
            'GBP' => 'pounds',
            'CAD' => 'Canadian dollars',
            'AUD' => 'Australian dollars',
            'ZAR' => 'rand',
            default => '',
        };
        return $name !== '' ? $name : $code;
    }

    /** "4242" -> "4 2 4 2" */
    public static function speakDigits(string $value): string
    {
        $digits = (string)preg_replace('/\D/', '', $value);
        return $digits === '' ? $value : implode(' ', str_split($digits));
    }

    public static function fmtDate(string $date): string
    {
        $ts = strtotime($date);
        return $ts === false ? $date : date('F j, Y', $ts);
    }

    public static function fmtMoney(mixed $amount): string
    {
        if (!is_numeric($amount)) {
            return (string)$amount;
        }
        $value = (float)$amount;
        // "399" reads as three hundred ninety-nine; "399.00" reads as a
        // currency code to some engines and as two extra words to the caller.
        return abs($value - round($value)) < 0.005
            ? number_format($value, 0)
            : number_format($value, 2);
    }

    /** @param array<string,mixed> $delivery */
    public static function fmtAddress(array $delivery): string
    {
        $parts = array_filter([
            (string)($delivery['address_line_1'] ?? ''),
            (string)($delivery['address_line_2'] ?? ''),
            (string)($delivery['city'] ?? ''),
            (string)($delivery['state'] ?? ''),
            (string)($delivery['zip'] ?? ''),
        ], static fn (string $s): bool => trim($s) !== '');
        return implode(', ', $parts);
    }
}
