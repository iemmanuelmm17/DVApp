<?php
/**
 * Shared harness for the call-flow tests: a scripted API (so every request
 * body and header can be asserted without a network), one simulated call at a
 * time, and tiny XML readers. Run the suites with plain PHP:
 *
 *   php tests/add-flow.php
 *   php tests/regression.php
 *
 * No Composer, no server, no API key: config comes from config.sample.php and
 * state/logs go to the system temp folder.
 */
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

// ---------------------------------------------------------------------------
// A scripted stand-in for the Dee Voch API: the flow talks to this instead of
// the network, so every request body can be asserted exactly.
// ---------------------------------------------------------------------------
final class StubApi extends DeeVochApi
{
    /** @var list<array<string,mixed>> */
    public array $calls = [];
    /** @var array<string,list<array<string,mixed>>> */
    public array $queue = [];

    public function queue(string $match, array $res): void
    {
        $this->queue[$match][] = $res;
    }

    public function request(string $method, string $path, ?array $body = null, ?string $sessionToken = null, array $extraHeaders = [], ?int $timeoutSeconds = null): array
    {
        $this->calls[] = [
            'method' => $method,
            'path' => $path,
            'body' => $body,
            'token' => (string)$sessionToken,
            'headers' => $extraHeaders,
        ];
        // The longest matching pattern wins: `customers/7/cards` must not be
        // answered by a queued `customers/7` (the customer read), whatever order
        // the test queued them in.
        $best = null;
        $bestLength = -1;
        foreach ($this->queue as $match => $items) {
            if ($items !== [] && str_contains($path, $match) && strlen($match) > $bestLength) {
                $best = (string)$match;
                $bestLength = strlen($match);
            }
        }
        if ($best !== null) {
            return array_shift($this->queue[$best]);
        }
        return self::fail(404, 'not_found', 'stub has no response for ' . $path);
    }

    /** @param array<string,mixed> $data */
    public static function ok(array $data, array $warnings = []): array
    {
        return ['ok' => true, 'status' => 200, 'data' => $data, 'warnings' => $warnings, 'error' => null, 'raw' => ['data' => $data]];
    }

    public static function fail(int $status, string $code, string $message = ''): array
    {
        $error = ['code' => $code, 'message' => $message !== '' ? $message : $code];
        return ['ok' => false, 'status' => $status, 'data' => null, 'warnings' => [], 'error' => $error, 'raw' => ['error' => $error]];
    }

    /** @return list<array<string,mixed>> */
    public function callsTo(string $needle): array
    {
        return array_values(array_filter($this->calls, static fn(array $c): bool => str_contains((string)$c['path'], $needle)));
    }

    public function lastCall(string $needle): ?array
    {
        $hits = $this->callsTo($needle);
        return $hits === [] ? null : $hits[count($hits) - 1];
    }
}

// The dev zone payload, trimmed to what the flow reads.
function zonePayload(): array
{
    return [
        'zip' => '11219',
        'zone' => ['id' => 7, 'name' => 'Boro Park'],
        'city' => 'Brooklyn',
        'state' => 'NY',
        'country' => 'US',
        'currency' => 'USD',
        'plans' => [
            ['cycle_id' => 1, 'name' => 'Monthly', 'publications' => 25, 'weeks' => 26, 'price' => 209, 'percent_saved' => null, 'auto_renew_required' => false, 'free_gifts' => []],
            ['cycle_id' => 2, 'name' => 'Six Month', 'publications' => 50, 'weeks' => 52, 'price' => 399, 'percent_saved' => null, 'auto_renew_required' => false, 'free_gifts' => []],
            ['cycle_id' => 3, 'name' => 'Yearly', 'publications' => 100, 'weeks' => 104, 'price' => 749, 'percent_saved' => null, 'auto_renew_required' => false, 'free_gifts' => []],
            ['cycle_id' => 6, 'name' => 'Trial', 'publications' => 4, 'weeks' => 4, 'price' => 34, 'percent_saved' => null, 'auto_renew_required' => true, 'free_gifts' => []],
        ],
        'start_weeks' => [
            ['date' => '2026-12-07', 'label' => 'פרשת מקץ - 2026-12-07'],
            ['date' => '2026-12-14', 'label' => 'פרשת ויגש - 2026-12-14'],
        ],
        'first_start_week' => '2026-12-07',
    ];
}

// ---------------------------------------------------------------------------
// One simulated call, with the state seeded at the main menu.
// ---------------------------------------------------------------------------
final class Sim
{
    public StubApi $api;
    public Flow $flow;
    public StateStore $store;
    public string $key;
    public string $callId;

    public function __construct(array $overrides = [])
    {
        $sample = require __DIR__ . '/../config/config.sample.php';
        $overrides = array_replace_recursive([
            'deevoch_api' => ['base_url' => 'http://stub.invalid/v1', 'retry_readonly' => 0],
            'state' => ['dir' => sys_get_temp_dir() . '/dvapp-test-state'],
            'logging' => [
                // Logger writes basename($file) inside logging.dir.
                'dir' => sys_get_temp_dir() . '/dvapp-test-logs',
                'ivr_log' => 'ivr.log',
                'error_log' => 'error.log',
                'admin_log' => 'admin.log',
            ],
            'flow' => ['transfer_number' => '15550001111'],
            'features' => ['add_subscription_enabled' => true],
            'netsapiens' => ['require_call_id' => true, 'http_secret' => ''],
        ], $overrides);
        $config = new Config(dv_merge_config($sample, $overrides));
        $scripts = (array)json_decode((string)file_get_contents(__DIR__ . '/../config/scripts.sample.json'), true);
        $logger = new Logger($config);
        $this->api = new StubApi($config, $logger);
        $this->store = new StateStore($config);
        $xml = new Xml($config);
        $lookup = new ZipLookup($config, $this->api, $logger);
        $this->flow = new Flow($config, $scripts, $this->api, $this->store, $logger, $xml, $lookup);
        $this->callId = 'test-' . bin2hex(random_bytes(6));
        $this->key = StateStore::keyFromParams(['OrigCallID' => $this->callId]);
        $this->store->save($this->key, [
            'step' => 'main_menu',
            'language' => 'en',
            'ani' => '7185550199',
            'customer_id' => 12345,
            'session_token' => 'tok-test',
        ]);
    }

    /** Everything said to the caller on the last step(), hand-off turns included. */
    public string $turn = '';

    public function step(array $params = []): string
    {
        $xml = $this->flow->handle(array_merge([
            'OrigCallID' => $this->callId,
            'NmsAni' => '7185550199',
        ], $params));
        $GLOBALS['dv_responses'][] = $xml;
        $this->turn = said($xml);
        // The greeting is played on its own turn and the caller-ID lookup runs
        // on the one it causes (flow.lookup_after_greeting). A real caller
        // stays on the line for that: follow it here, so a test speaks about
        // the step the caller ends up on rather than about the hand-off.
        for ($hop = 0; $hop < 3 && in_array($this->nextStepOf($xml), ['lookup', 'send_code'], true); $hop++) {
            $xml = $this->flow->handle([
                'OrigCallID' => $this->callId,
                'NmsAni' => '7185550199',
            ]);
            $GLOBALS['dv_responses'][] = $xml;
            // A turn the caller only listens to still says something: keep it,
            // so a test can assert what was heard across the whole turn.
            $this->turn = trim($this->turn . ' ' . said($xml));
        }
        return $xml;
    }

    /** The step a response gathers to, if it gathers at all. */
    private function nextStepOf(string $xml): string
    {
        return nextStep($xml); // the same reading the tests use
    }

    public function dtmf(string $digits): string
    {
        return $this->step(['Digits' => $digits]);
    }

    public function speech(string $text): string
    {
        return $this->step(['SpeechResult' => $text]);
    }

    public function state(): array
    {
        return $this->store->load($this->key) ?? [];
    }
}

// -- Small XML readers -------------------------------------------------------
function said(string $xml): string
{
    preg_match_all('#<(?:Say|Play)[^>]*>(.*?)</(?:Say|Play)>#s', $xml, $m);
    $text = implode(' ', $m[1]);
    return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_XML1, 'UTF-8'));
}

function nextStep(string $xml): string
{
    if (!preg_match('#<Gather[^>]*action="([^"]*)"#', $xml, $m)) {
        return '';
    }
    $query = (string)parse_url(html_entity_decode($m[1]), PHP_URL_QUERY);
    parse_str($query, $q);
    return (string)($q['step'] ?? '');
}

function hasForward(string $xml): bool
{
    return str_contains($xml, '<Forward');
}

$GLOBALS['dv_failures'] = 0;
$GLOBALS['dv_checks'] = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    $GLOBALS['dv_checks']++;
    if (!$ok) {
        $GLOBALS['dv_failures']++;
        echo 'FAIL ' . $name . ($detail !== '' ? ' :: ' . $detail : '') . "\n";
        return;
    }
    echo 'ok   ' . $name . "\n";
}

function eq(string $name, mixed $expected, mixed $actual): void
{
    check($name, $expected === $actual, 'expected ' . var_export($expected, true) . ' got ' . var_export($actual, true));
}

/** Drive a call from the main menu to the confirm screen with a fixed quote. */
function toConfirm(Sim $sim, string $plan = '2'): string
{
    $sim->dtmf('6');
    $sim->dtmf('11219');
    $sim->dtmf($plan);
    $sim->speech('1312 50th street');
    $sim->speech('skip');
    return '';
}

/**
 * One subscription, in the shape the API returns it: enough for the card screen
 * and the subscription menus to have something real to read.
 * @return list<array<string,mixed>>
 */
function oneSub(): array
{
    return [[
        'id' => 9001,
        'plan' => ['name' => '1 Year'],
        'status' => 'active',
        'start' => '2026-01-01',
        'end' => '2027-01-01',
        'auto_renew' => true,
        'card' => ['last_four' => '4242'],
        'delivery' => ['address_line_1' => '1312 50th street', 'city' => 'Brooklyn', 'state' => 'NY', 'zip' => '11219'],
        'can' => ['renew' => true, 'change_address' => true, 'change_auto_renew' => true],
    ]];
}

/**
 * Main menu 2 -> the subscription -> "add a card": the screens a caller walks
 * to key a new card in. Returns the card-number screen's XML.
 */
function openCardScreen(Sim $sim, string $subKey = '1', string $addKey = '8'): string
{
    $sim->api->queue('customers/12345/subscriptions', StubApi::ok(oneSub()));
    $sim->api->queue('customers/12345', StubApi::ok(['cards' => []]));
    $sim->dtmf('2');
    $sim->dtmf($subKey);
    return $sim->dtmf($addKey);
}

/**
 * A call with card entry switched on. The suite runs without the sodium
 * extension, so state cannot be encrypted here: cards.allow_unencrypted_state
 * is what lets the card screens run at all in this environment (production
 * refuses them without encryption — see section 15 of add-flow.php).
 */
function cardSim(array $overrides = []): Sim
{
    return new Sim(array_replace_recursive([
        'features' => ['card_taking_enabled' => true],
        'cards' => ['allow_unencrypted_state' => true],
    ], $overrides));
}

/** An expiry the API will accept, whatever day the suite runs on. */
function futureExpiry(): string
{
    return sprintf('%02d%02d', (int)date('n'), ((int)date('y') + 5) % 100);
}

/** Byte size of the ivr log, so a test can read only what it caused. */
function ivr_log_size(): int
{
    return strlen((string)@file_get_contents(sys_get_temp_dir() . '/dvapp-test-logs/ivr.log'));
}

/** The ivr log written since $offset bytes. */
function ivr_log_since(int $offset): string
{
    $all = (string)@file_get_contents(sys_get_temp_dir() . '/dvapp-test-logs/ivr.log');
    return substr($all, $offset);
}

// Every response the suites produce, so the whole flow can be checked for the
// one defect no single test would notice: a <Gather> that tries to say two
// things at once. A platform that plays only the first verb of a Gather goes
// silent on those screens, which on a live line is indistinguishable from "the
// plans are not playing".
$GLOBALS['dv_responses'] = [];

/**
 * Every <Say>/<Play> in a response, and whether it sits inside the <Gather>.
 * @return array{inside:int,outside:int,gathers:int}
 */
function gatherShape(string $xml): array
{
    preg_match_all('#<Gather[^>]*>(.*?)</Gather>#s', $xml, $g);
    $inside = 0;
    foreach ($g[1] as $body) {
        $inside += preg_match_all('#<(?:Say|Play)\b#', $body);
    }
    $total = preg_match_all('#<(?:Say|Play)\b#', $xml);
    return [
        'inside' => $inside,
        'outside' => $total - $inside,
        'gathers' => count($g[0]),
    ];
}

/**
 * The rule every screen must follow: one <Gather>, and all of its talk inside
 * it. A line outside the Gather is a turn of its own, and a key pressed during
 * it is lost -- the caller presses 1, hears the question again, and reports
 * "it didn't recognize my press". A response that ends the call (a hand-over,
 * a hang-up) has no Gather to answer, so its lines may stand alone.
 */
function checkEveryScreenIsAnswerable(): void
{
    $checked = 0;
    foreach ((array)$GLOBALS['dv_responses'] as $xml) {
        $xml = (string)$xml;
        $shape = gatherShape($xml);
        if ($shape['gathers'] === 0) {
            continue; // nothing to answer on this turn
        }
        $checked++;
        $terminal = str_contains($xml, '<Forward') || str_contains($xml, '<Hangup');
        if ($shape['gathers'] > 1) {
            $GLOBALS['dv_checks']++;
            $GLOBALS['dv_failures']++;
            echo 'FAIL a response holds ' . $shape['gathers'] . ' gathers, not one :: ' . substr($xml, 0, 300) . "\n";
            return;
        }
        if ($shape['outside'] > 0) {
            $GLOBALS['dv_checks']++;
            $GLOBALS['dv_failures']++;
            echo 'FAIL ' . $shape['outside'] . ' line(s) play outside the Gather '
                . ($terminal ? '(terminal response)' : '') . ' :: ' . substr($xml, 0, 400) . "\n";
            return;
        }
    }
    if ($checked === 0) {
        return;
    }
    check('every screen in the run is one Gather holding all its talk (' . $checked . ' screens)', true);
}

/** Print the totals; exits non-zero when anything failed. */
function done(): void
{
    checkEveryScreenIsAnswerable();
    $failed = (int)$GLOBALS['dv_failures'];
    echo "\n" . ($failed === 0 ? 'PASSED' : 'FAILED') . ' — ' . (int)$GLOBALS['dv_checks'] . ' checks, ' . $failed . " failed\n";
    if ($failed !== 0) {
        exit(1);
    }
}
