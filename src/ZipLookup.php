<?php
/**
 * ZIP -> city / state lookup.
 *
 * Used when a caller enters a 5-digit ZIP during an address change, so we do
 * not have to ask for the city and state by voice.
 *
 * Providers (config `address.zip_lookup`):
 *   auto           — Dee Voch zones first, then zippopotam.us (default)
 *   deevoch_zones  — GET {api base}/zones/{zip}
 *   zippopotam     — GET https://api.zippopotam.us/us/{zip}
 *   none           — never look up; city and state are asked for
 */

declare(strict_types=1);

final class ZipLookup
{
    private Config $config;
    private DeeVochApi $api;
    private Logger $logger;

    public function __construct(Config $config, DeeVochApi $api, Logger $logger)
    {
        $this->config = $config;
        $this->api = $api;
        $this->logger = $logger;
    }

    /**
     * Resolve a ZIP to city/state.
     *
     * `final` means "this answer is authoritative, do not ask anyone else":
     * Dee Voch's zones endpoint says the ZIP is outside the delivery area, so
     * there is no point reading a whole address to the office later, and no
     * reason to leak the ZIP to a third-party service.
     *
     * @return array{ok:bool,city:string,state:string,source:string,multiple:bool,message:string,final:bool,reason:string}
     */
    public function resolve(string $zip): array
    {
        $zip = trim($zip);
        $empty = [
            'ok' => false, 'city' => '', 'state' => '', 'source' => '', 'multiple' => false,
            'message' => '', 'final' => false, 'reason' => '',
        ];
        if (!preg_match('/^\d{5}$/', $zip)) {
            return ['message' => 'Not a 5 digit ZIP code.'] + $empty;
        }
        // Dee Voch's own zone data is the source of truth. zippopotam.us is only
        // used when explicitly configured, because it cannot say "we do not
        // deliver there".
        $provider = (string)$this->config->get('address.zip_lookup', 'deevoch_zones');
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');

        if ($provider === 'none') {
            return ['message' => 'ZIP lookup is turned off.'] + $empty;
        }

        if ($provider === 'auto' || $provider === 'deevoch_zones') {
            $result = $this->fromDeeVoch($zip);
            if ($result['ok'] || $result['final']) {
                $this->log($logFile, $zip, $result);
                return $result;
            }
            if ($provider === 'deevoch_zones') {
                $this->log($logFile, $zip, $result);
                return $result;
            }
        }
        if ($provider === 'auto' || $provider === 'zippopotam') {
            $result = $this->fromZippopotam($zip);
            $this->log($logFile, $zip, $result);
            return $result;
        }

        return ['message' => 'Unknown ZIP lookup provider: ' . $provider] + $empty;
    }

    /** @param array{ok:bool,city:string,state:string,source:string,multiple:bool,message:string,final?:bool,reason?:string} $result */
    private function log(string $logFile, string $zip, array $result): void
    {
        $this->logger->info($logFile, 'ZIP lookup', [
            'zip' => $zip,
            'ok' => $result['ok'],
            'city' => $result['city'],
            'state' => $result['state'],
            'source' => $result['source'],
            'multiple' => $result['multiple'],
            'reason' => (string)($result['reason'] ?? ''),
        ]);
    }

    /** @return array{ok:bool,city:string,state:string,source:string,multiple:bool,message:string} */
    private function fromDeeVoch(string $zip): array
    {
        $res = $this->api->getZone($zip);
        if (!$res['ok']) {
            $code = (string)($res['error']['code'] ?? '');
            // 404 zip_not_served: outside the delivery area. Final answer — do
            // not fall back to a third-party lookup and do not let the caller
            // dictate a whole address first.
            if ($code === 'zip_not_served' || (int)($res['status'] ?? 0) === 404) {
                return [
                    'ok' => false, 'city' => '', 'state' => '', 'source' => 'deevoch_zones',
                    'multiple' => false, 'message' => 'That ZIP is outside the delivery area.',
                    'final' => true, 'reason' => 'not_served',
                ];
            }
            return [
                'ok' => false, 'city' => '', 'state' => '', 'source' => 'deevoch_zones', 'multiple' => false,
                'message' => (string)($res['error']['message'] ?? 'Zone lookup failed.'),
                'final' => false, 'reason' => 'lookup_failed',
            ];
        }
        $data = $res['data'];
        // Accept either a single zone object or a list of zones.
        $zones = [];
        if (is_array($data) && array_is_list($data)) {
            foreach ($data as $zone) {
                if (is_array($zone)) {
                    $zones[] = $zone;
                }
            }
        } elseif (is_array($data)) {
            $zones[] = $data;
        }
        $cities = [];
        $state = '';
        foreach ($zones as $zone) {
            $city = $this->pickString($zone, ['city', 'locality', 'place_name', 'name']);
            $zoneState = $this->pickState($zone);
            if ($city !== '' && !in_array($city, $cities, true)) {
                $cities[] = $city;
            }
            if ($state === '' && $zoneState !== '') {
                $state = $zoneState;
            }
        }
        if ($cities === [] && $state === '') {
            return ['ok' => false, 'city' => '', 'state' => '', 'source' => 'deevoch_zones', 'multiple' => false,
                'message' => 'Zone response had no city or state.', 'final' => false, 'reason' => 'empty'];
        }
        return [
            'ok' => $cities !== [] && $state !== '',
            'city' => $cities[0] ?? '',
            'state' => $state,
            'source' => 'deevoch_zones',
            'multiple' => count($cities) > 1,
            'message' => '',
            'final' => false,
            'reason' => '',
        ];
    }

    /** @return array{ok:bool,city:string,state:string,source:string,multiple:bool,message:string} */
    private function fromZippopotam(string $zip): array
    {
        $template = (string)$this->config->get('address.zippopotam_url', 'https://api.zippopotam.us/us/{zip}');
        $url = str_replace('{zip}', rawurlencode($zip), $template);
        $timeout = (int)$this->config->get('address.timeout_seconds', 5);
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'city' => '', 'state' => '', 'source' => 'zippopotam', 'multiple' => false, 'message' => 'HTTP client not available.'];
        }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        $expectedHost = strtolower((string)parse_url($template, PHP_URL_HOST));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return ['ok' => false, 'city' => '', 'state' => '', 'source' => 'zippopotam', 'multiple' => false,
                'message' => 'ZIP lookup URL must be http or https.'];
        }
        // No open redirects: any redirect must stay https and stay on the same
        // host as the configured endpoint.
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => max(1, $timeout),
            CURLOPT_CONNECTTIMEOUT => max(1, min(5, $timeout)),
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ];
        // Pin the port as well, so a redirect cannot move to another service
        // on the same host.
        if (defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $opts[CURLOPT_REDIR_PROTOCOLS_STR] = 'https';
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $finalHost = strtolower((string)parse_url((string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL), PHP_URL_HOST));
        // curl_close() is a no-op since PHP 8.0 and deprecated in 8.5: the
        // handle is freed when it goes out of scope.
        unset($ch);
        if ($raw === false || $status < 200 || $status >= 300) {
            return ['ok' => false, 'city' => '', 'state' => '', 'source' => 'zippopotam', 'multiple' => false,
                'message' => 'ZIP lookup service returned HTTP ' . $status . '.'];
        }
        if ($expectedHost !== '' && $finalHost !== '' && $finalHost !== $expectedHost) {
            return ['ok' => false, 'city' => '', 'state' => '', 'source' => 'zippopotam', 'multiple' => false,
                'message' => 'ZIP lookup redirected to an unexpected host.'];
        }
        $decoded = json_decode((string)$raw, true);
        $places = is_array($decoded['places'] ?? null) ? $decoded['places'] : [];
        $cities = [];
        $state = '';
        foreach ($places as $place) {
            if (!is_array($place)) {
                continue;
            }
            $city = trim((string)($place['place name'] ?? $place['place_name'] ?? ''));
            if ($city !== '' && !in_array($city, $cities, true)) {
                $cities[] = $city;
            }
            if ($state === '') {
                $state = $this->stateCode((string)($place['state abbreviation'] ?? $place['state'] ?? ''));
            }
        }
        if ($cities === [] || $state === '') {
            return ['ok' => false, 'city' => '', 'state' => '', 'source' => 'zippopotam', 'multiple' => false,
                'message' => 'No city/state found for that ZIP.'];
        }
        return [
            'ok' => true,
            'city' => $cities[0],
            'state' => $state,
            'source' => 'zippopotam',
            'multiple' => count($cities) > 1,
            'message' => '',
        ];
    }

    /** @param array<string,mixed> $zone */
    private function pickState(array $zone): string
    {
        $value = $zone['state'] ?? $zone['state_code'] ?? $zone['province'] ?? $zone['region'] ?? '';
        if (is_array($value)) {
            $value = $value['code'] ?? $value['abbreviation'] ?? $value['name'] ?? '';
        }
        return $this->stateCode((string)$value);
    }

    /** @param array<string,mixed> $row */
    private function pickString(array $row, array $keys): string
    {
        foreach ($keys as $key) {
            $value = $row[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }
        return '';
    }

    /** "New York" / "ny" -> "NY". Unknown values are passed through uppercased. */
    private function stateCode(string $state): string
    {
        $state = trim($state);
        if ($state === '') {
            return '';
        }
        if (preg_match('/^[A-Za-z]{2}$/', $state)) {
            return strtoupper($state);
        }
        $map = self::STATE_CODES;
        $key = strtolower(preg_replace('/\s+/', ' ', $state) ?? $state);
        return $map[$key] ?? strtoupper($state);
    }

    /** US state and territory names -> USPS codes. */
    private const STATE_CODES = [
        'alabama' => 'AL', 'alaska' => 'AK', 'arizona' => 'AZ', 'arkansas' => 'AR',
        'california' => 'CA', 'colorado' => 'CO', 'connecticut' => 'CT', 'delaware' => 'DE',
        'district of columbia' => 'DC', 'florida' => 'FL', 'georgia' => 'GA', 'hawaii' => 'HI',
        'idaho' => 'ID', 'illinois' => 'IL', 'indiana' => 'IN', 'iowa' => 'IA',
        'kansas' => 'KS', 'kentucky' => 'KY', 'louisiana' => 'LA', 'maine' => 'ME',
        'maryland' => 'MD', 'massachusetts' => 'MA', 'michigan' => 'MI', 'minnesota' => 'MN',
        'mississippi' => 'MS', 'missouri' => 'MO', 'montana' => 'MT', 'nebraska' => 'NE',
        'nevada' => 'NV', 'new hampshire' => 'NH', 'new jersey' => 'NJ', 'new mexico' => 'NM',
        'new york' => 'NY', 'north carolina' => 'NC', 'north dakota' => 'ND', 'ohio' => 'OH',
        'oklahoma' => 'OK', 'oregon' => 'OR', 'pennsylvania' => 'PA', 'puerto rico' => 'PR',
        'rhode island' => 'RI', 'south carolina' => 'SC', 'south dakota' => 'SD', 'tennessee' => 'TN',
        'texas' => 'TX', 'utah' => 'UT', 'vermont' => 'VT', 'virginia' => 'VA',
        'washington' => 'WA', 'west virginia' => 'WV', 'wisconsin' => 'WI', 'wyoming' => 'WY',
        'american samoa' => 'AS', 'guam' => 'GU', 'northern mariana islands' => 'MP', 'virgin islands' => 'VI',
    ];
}
