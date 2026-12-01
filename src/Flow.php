<?php
/**
 * IVR state machine (NetSapiens Web Responder).
 *
 * Flow (existing customers only, no card taking):
 *   language -> lookup -> verify channel -> enter code -> choose customer
 *   -> main menu -> subscriptions / address / auto-renew / renewal quote
 *   -> back / transfer / goodbye.
 *
 * State is file-based (see StateStore). Never put session tokens or
 * verification ids in URLs. All API errors map to spoken scripts.
 */

declare(strict_types=1);

final class Flow
{
    private Config $config;
    /** @var array<string,mixed> */
    private array $scripts;
    private DeeVochApi $api;
    private StateStore $state;
    private Logger $logger;
    private Xml $xml;
    private ?ZipLookup $zipLookup;

    /** @param array<string,mixed> $scripts */
    public function __construct(Config $config, array $scripts, DeeVochApi $api, StateStore $state, Logger $logger, Xml $xml, ?ZipLookup $zipLookup = null)
    {
        $this->config = $config;
        $this->scripts = $scripts;
        $this->api = $api;
        $this->state = $state;
        $this->logger = $logger;
        $this->xml = $xml;
        $this->zipLookup = $zipLookup;
    }

    /**
     * Every step the responder understands, with a friendly label. Used by
     * the admin call simulator so its dropdown cannot drift out of sync.
     * @return array<string,string>
     */
    public static function steps(): array
    {
        return [
            'language' => '1. Language menu (start of call)',
            'lookup' => '2. Lookup caller (NmsAni)',
            'verify_channel' => '3. Verification channel (1 text / 2 email)',
            'enter_code' => '4. Enter the verification code',
            'choose_customer' => '5. Choose which customer account',
            'main_menu' => '6. Main menu',
            'sub_select' => '7. Choose a subscription',
            'sub_action' => '8. Subscription menu',
            'sub_purpose' => '9. What the subscription includes',
            'renew_now' => '10. Renew right away? (ended subscription)',
            'renew_confirm' => '11. Confirm the renewal charge',
            'addr_zip' => '12. Address: ZIP code',
            'addr_line1' => '13. Address: street',
            'addr_line2' => '14. Address: suite / floor',
            'addr_city' => '15. Address: city (only if ZIP unknown)',
            'addr_state' => '16. Address: state (only if ZIP unknown)',
            'addr_confirm' => '17. Address: confirm',
            'auto_menu' => '18. Auto-renew menu',
            'renewal' => '19. Renewal price',
            'back' => '20. Back menu',
            'transfer' => '21. Transfer to office',
            'goodbye' => '22. Hang up / goodbye',
        ];
    }

    // -- Script helpers -------------------------------------------------

    /** Resolve a script entry for a language, falling back to English. */
    private function scriptEntry(string $key, string $lang): ?array
    {
        $entry = $this->scripts[$key] ?? null;
        if (!is_array($entry)) {
            return null;
        }
        if (isset($entry[$lang]) && is_array($entry[$lang])) {
            return $entry[$lang];
        }
        if (isset($entry['en']) && is_array($entry['en'])) {
            return $entry['en'];
        }
        foreach ($entry as $value) {
            if (is_array($value)) {
                return $value;
            }
        }
        return null;
    }

    /** @param array<string,string> $vars */
    private function renderText(string $template, array $vars): string
    {
        $map = [];
        foreach ($vars as $k => $v) {
            $map['{' . $k . '}'] = $v;
        }
        return strtr($template, $map);
    }

    /**
     * Build a Say/Play verb for a script key.
     * @param array<string,string> $vars
     */
    private function say(string $key, string $lang, array $vars = []): string
    {
        $entry = $this->scriptEntry($key, $lang);
        $langInfo = $this->config->languageByKey($lang);
        if ($entry === null) {
            $text = $this->renderText($key, $vars);
            $language = trim((string)($langInfo['tts_language'] ?? ''));
            $voice = trim((string)($langInfo['voice'] ?? ''));
            return $this->xml->say(
                $text,
                $language !== '' ? $language : (string)$this->config->get('audio.tts_default_language', 'en-US'),
                $voice !== '' ? $voice : (string)$this->config->get('audio.tts_default_voice', 'male')
            );
        }
        $type = (string)($entry['type'] ?? $this->config->get('audio.default_type', 'tts'));
        if ($type === 'wav' && !empty($entry['file'])) {
            return $this->xml->play($this->xml->wavUrl((string)$entry['file']));
        }
        $text = $this->renderText((string)($entry['text'] ?? $key), $vars);
        // Voice and language come from config only (languages[] then
        // audio.tts_default_*). Values left over in a script entry are ignored.
        $language = trim((string)($langInfo['tts_language'] ?? ''));
        if ($language === '') {
            $language = (string)$this->config->get('audio.tts_default_language', 'en-US');
        }
        $voice = trim((string)($langInfo['voice'] ?? ''));
        if ($voice === '') {
            $voice = (string)$this->config->get('audio.tts_default_voice', 'male');
        }
        return $this->xml->say($text, $language, $voice);
    }

    /**
     * How long to wait after the last digit. Single-digit menus end the
     * moment one key is pressed; multi-digit entry (code, ZIP) waits for
     * the caller to finish typing.
     */
    private function digitEndTimeout(string $numDigits): string
    {
        $isSingle = $numDigits !== '' && (int)$numDigits === 1;
        return (string)$this->config->get(
            $isSingle ? 'gather.digit_end_timeout_single' : 'gather.digit_end_timeout_multi',
            $isSingle ? '1' : '3'
        );
    }

    /** @param array<string,string> $vars */
    private function gatherDtmf(string $step, string $numDigits, string $promptKey, string $lang, array $vars = [], array $extra = []): string
    {
        $attrs = [
            'numDigits' => $numDigits,
            'input' => 'dtmf',
            'timeout' => (string)$this->config->get('gather.default_timeout', '3'),
            'digitEndTimeout' => $this->digitEndTimeout($numDigits),
        ];
        return $this->xml->gather($this->xml->actionUrl($step, $extra), $attrs, $this->say($promptKey, $lang, $vars));
    }

    /** @param array<string,string> $vars */
    private function gatherSpeech(string $step, string $promptKey, string $lang, array $vars = []): string
    {
        $langInfo = $this->config->languageByKey($lang);
        $attrs = [
            'input' => 'speech',
            'language' => (string)($langInfo['speech_language'] ?? 'en-US'),
            'timeout' => (string)$this->config->get('gather.default_timeout', '3'),
        ];
        $model = (string)$this->config->get('gather.speech_model', '');
        if ($model !== '') {
            $attrs['model'] = $model;
        }
        $attrs['smartFormat'] = (string)$this->config->get('gather.speech_smart_format', 'yes');
        $attrs['numerals'] = (string)$this->config->get('gather.speech_numerals', 'yes');
        return $this->xml->gather($this->xml->actionUrl($step), $attrs, $this->say($promptKey, $lang, $vars));
    }

    // -- Formatting helpers ----------------------------------------------

    private function fmtDate(string $date): string
    {
        $ts = strtotime($date);
        return $ts === false ? $date : date('F j, Y', $ts);
    }

    private function fmtMoney(mixed $amount): string
    {
        return is_numeric($amount) ? number_format((float)$amount, 2) : (string)$amount;
    }

    private function fmtAddress(array $delivery): string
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

    // -- Terminal actions --------------------------------------------------

    /** @param array<string,mixed> $state */
    private function transfer(array $state, string $key): string
    {
        $lang = (string)($state['language'] ?? $this->config->defaultLanguageKey());
        $verbs = [$this->say('transfer_to_office', $lang)];
        $number = trim((string)$this->config->get('flow.transfer_number', ''));
        if ($number !== '') {
            $verbs[] = $this->xml->forward($number);
        } else {
            $verbs[] = $this->xml->hangup();
        }
        // State is closed and removed centrally in handle() as soon as the
        // response contains <Forward> or <Hangup>.
        return $this->xml->response($verbs);
    }

    /** @param array<string,mixed> $state */
    private function goodbye(array $state, string $key): string
    {
        $lang = (string)($state['language'] ?? $this->config->defaultLanguageKey());
        $verbs = [$this->say('goodbye', $lang), $this->xml->hangup()];
        // State is closed and removed centrally in handle().
        return $this->xml->response($verbs);
    }

    /** @param array<string,mixed> $state */
    private function closeSession(array $state): void
    {
        $token = (string)($state['session_token'] ?? '');
        if ($token !== '' && (bool)$this->config->get('flow.close_session_on_hangup', true)) {
            $this->api->closeSession($token);
        }
    }

    // -- Main entry --------------------------------------------------------

    /**
     * @param array<string,string> $params NetSapiens URL parameters.
     */
    public function handle(array $params): string
    {
        // Opportunistic, bounded clean-up: a caller who simply hangs up never
        // reaches a terminal step, so nothing else would remove that state
        // file. The scheduled job (tools/cleanup.php) does the rest.
        $sweep = (int)$this->config->get('state.sweep_per_request', 5);
        if ($sweep > 0 && random_int(1, 3) === 1) {
            $this->state->cleanup($sweep);
        }

        $key = StateStore::keyFromParams($params);
        $state = $this->state->load($key) ?? [];
        $state['_key'] = $key;
        $state['language'] = (string)($state['language'] ?? $this->config->defaultLanguageKey());
        if (!empty($params['NmsAni'])) {
            $state['ani'] = (string)$params['NmsAni'];
        }

        $step = (string)($params['step'] ?? $state['step'] ?? 'language');
        $digits = (string)($params['Digits'] ?? '');
        $speech = (string)($params['SpeechResult'] ?? '');
        $lang = (string)$state['language'];

        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        $this->logger->info($logFile, 'IVR step', [
            'step' => $step,
            'ani' => $state['ani'] ?? '',
            'digits_len' => strlen($digits),
            'has_speech' => $speech !== '',
            'language' => $lang,
        ]);

        $xml = match ($step) {
            'language' => $this->stepLanguage($state, $digits, $key),
            'lookup' => $this->stepLookup($state, $key),
            'verify_channel' => $this->stepVerifyChannel($state, $digits, $key),
            'enter_code' => $this->stepEnterCode($state, $digits, $key),
            'choose_customer' => $this->stepChooseCustomer($state, $digits, $key),
            'main_menu' => $this->stepMainMenu($state, $digits, $key),
            'sub_select' => $this->stepSubSelect($state, $digits, $key),
            'sub_action' => $this->stepSubAction($state, $digits, $key),
            'sub_purpose' => $this->stepSubPurpose($state, $digits, $key),
            'renew_now' => $this->stepRenewNow($state, $digits, $key),
            'renew_confirm' => $this->stepRenewConfirm($state, $digits, $key),
            'addr_zip' => $this->stepAddrZip($state, $digits, $key),
            'addr_line1' => $this->stepAddrLine1($state, $speech, $key),
            'addr_line2' => $this->stepAddrLine2($state, $speech, $key),
            'addr_city' => $this->stepAddrCity($state, $speech, $key),
            'addr_state' => $this->stepAddrState($state, $speech, $key),
            'addr_confirm' => $this->stepAddrConfirm($state, $digits, $key),
            'auto_menu' => $this->stepAutoMenu($state, $digits, $key),
            'renewal' => $this->stepRenewal($state, $key),
            'back' => $this->stepBack($state, $digits, $key),
            'transfer' => $this->transfer($state, $key),
            'goodbye' => $this->goodbye($state, $key),
            default => $this->stepLanguage($state, '', $key),
        };

        // Any response that hangs up or forwards the caller ends this call:
        // close the Dee Voch session and drop the state file now, instead of
        // leaving a live token on disk until the TTL expires.
        if (str_contains($xml, '<Hangup') || str_contains($xml, '<Forward')) {
            $this->closeSession($state);
            $this->state->delete($key);
        }

        return $xml;
    }

    /** @param array<string,mixed> $state */
    private function save(array $state, string $step, string $key): void
    {
        $state['step'] = $step;
        $this->state->save($key, $state);
    }

    // -- Steps -------------------------------------------------------------

    /** Build "Press 1 for English. Press 2 for Yiddish..." from config. */
    private function languageMenuOptions(): string
    {
        $parts = [];
        foreach ($this->config->languages() as $lang) {
            $parts[] = 'Press ' . (string)($lang['option'] ?? '') . ' for ' . (string)($lang['label'] ?? '');
        }
        return implode('. ', $parts) . '.';
    }

    /** @param array<string,mixed> $state */
    private function stepLanguage(array $state, string $digits, string $key): string
    {
        $langInfo = $this->config->languageByOption($digits);
        if ($langInfo !== null) {
            $state['language'] = (string)$langInfo['key'];
            $this->save($state, 'lookup', $key);
            return $this->stepLookup($state, $key);
        }
        $lang = (string)$state['language'];
        $this->save($state, 'language', $key);
        return $this->xml->response([
            $this->say('welcome', $lang),
            $this->gatherDtmf('language', '1', 'language_menu', $lang, ['options' => $this->languageMenuOptions()]),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepLookup(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $ani = (string)($state['ani'] ?? '');
        if ($ani === '') {
            $this->save($state, 'transfer', $key);
            return $this->transfer($state, $key);
        }
        $res = $this->api->lookup($ani);
        if (!$res['ok']) {
            $this->save($state, 'transfer', $key);
            return $this->transfer($state, $key);
        }
        $data = is_array($res['data']) ? $res['data'] : [];
        $state['has_email_on_file'] = (bool)($data['has_email_on_file'] ?? false);
        if (!($data['is_customer'] ?? false)) {
            $this->save($state, 'transfer', $key);
            return $this->xml->response([
                $this->say('lookup_not_found', $lang),
                $this->xml->wait('1'),
                $this->say('transfer_to_office', $lang),
                $this->transferNumberVerb(),
            ]);
        }
        if ($state['has_email_on_file'] && (bool)$this->config->get('flow.offer_email_verification', true)) {
            $this->save($state, 'verify_channel', $key);
            return $this->xml->response([
                $this->say('lookup_found', $lang),
                $this->gatherDtmf('verify_channel', '1', 'verification_choose_channel', $lang),
            ]);
        }
        return $this->sendCode($state, 'phone', $key);
    }

    private function transferNumberVerb(): string
    {
        $number = trim((string)$this->config->get('flow.transfer_number', ''));
        return $number !== '' ? $this->xml->forward($number) : $this->xml->hangup();
    }

    /** @param array<string,mixed> $state */
    private function stepVerifyChannel(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '1') {
            return $this->sendCode($state, 'phone', $key);
        }
        if ($digits === '2') {
            return $this->sendCode($state, 'email', $key);
        }
        $this->save($state, 'verify_channel', $key);
        return $this->xml->response([
            $this->say('invalid_input', $lang),
            $this->gatherDtmf('verify_channel', '1', 'verification_choose_channel', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function sendCode(array $state, string $channel, string $key): string
    {
        $lang = (string)$state['language'];
        $ani = (string)($state['ani'] ?? '');
        $res = $this->api->sendVerification($channel, $ani);
        if (!$res['ok']) {
            $code = (string)($res['error']['code'] ?? '');
            if ($code === 'sms_failed' && $channel === 'phone' && (bool)($state['has_email_on_file'] ?? false)) {
                $this->save($state, 'verify_channel', $key);
                return $this->xml->response([
                    $this->say('verification_failed', $lang),
                    $this->gatherDtmf('verify_channel', '1', 'verification_choose_channel', $lang),
                ]);
            }
            $this->save($state, 'transfer', $key);
            return $this->xml->response([
                $this->say('verification_failed', $lang),
                $this->xml->wait('1'),
                $this->say('transfer_to_office', $lang),
                $this->transferNumberVerb(),
            ]);
        }
        $data = is_array($res['data']) ? $res['data'] : [];
        $state['verification_id'] = (string)($data['verification_id'] ?? '');
        $state['verification_channel'] = $channel;
        $state['verify_attempts'] = 0;
        $this->save($state, 'enter_code', $key);
        $prompt = $channel === 'email' ? 'verification_sent_email' : 'verification_sent_sms';
        return $this->xml->response([
            $this->say($prompt, $lang),
            $this->gatherDtmf('enter_code', (string)$this->config->get('flow.verification_code_length', 6), 'enter_code', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepEnterCode(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $verificationId = (string)($state['verification_id'] ?? '');
        if ($verificationId === '' || !preg_match('/^\d{6}$/', $digits)) {
            $this->save($state, 'enter_code', $key);
            return $this->xml->response([
                $this->say('invalid_input', $lang),
                $this->gatherDtmf('enter_code', (string)$this->config->get('flow.verification_code_length', 6), 'enter_code', $lang),
            ]);
        }
        $res = $this->api->checkVerification($verificationId, $digits);
        if ($res['ok']) {
            $data = is_array($res['data']) ? $res['data'] : [];
            $state['session_token'] = (string)($data['session_token'] ?? '');
            $customers = $data['customers'] ?? [];
            $state['customers'] = $this->slimCustomers(is_array($customers) ? $customers : []);
            $state['menu_loops'] = 0;
            if (count($state['customers']) > 1) {
                $options = [];
                foreach ($state['customers'] as $i => $customer) {
                    $options[] = ($i + 1) . ', ' . (string)($customer['name'] ?? '');
                }
                $this->save($state, 'choose_customer', $key);
                return $this->xml->response([
                    $this->say('verified', $lang),
                    $this->gatherDtmf('choose_customer', '1', 'choose_customer', $lang, ['options' => implode('. ', $options)]),
                ]);
            }
            if (count($state['customers']) === 1) {
                $state['customer_id'] = (int)($state['customers'][0]['id'] ?? 0);
                $state['customer_name'] = (string)($state['customers'][0]['name'] ?? '');
            }
            return $this->goMainMenu($state, $key);
        }
        $code = (string)($res['error']['code'] ?? '');
        if ($code === 'wrong_code') {
            $attemptsLeft = (string)($res['error']['attempts_left'] ?? '');
            $this->save($state, 'enter_code', $key);
            return $this->xml->response([
                $this->say('wrong_code', $lang, ['attempts_left' => $attemptsLeft]),
                $this->gatherDtmf('enter_code', (string)$this->config->get('flow.verification_code_length', 6), 'enter_code', $lang),
            ]);
        }
        if ($code === 'code_expired') {
            $channel = (string)($state['verification_channel'] ?? 'phone');
            $resend = $this->api->sendVerification($channel, (string)($state['ani'] ?? ''));
            if (!$resend['ok']) {
                $this->save($state, 'transfer', $key);
                return $this->xml->response([
                    $this->say('code_expired', $lang),
                    $this->say('verification_failed', $lang),
                    $this->xml->wait('1'),
                    $this->say('transfer_to_office', $lang),
                    $this->transferNumberVerb(),
                ]);
            }
            $data = is_array($resend['data']) ? $resend['data'] : [];
            $state['verification_id'] = (string)($data['verification_id'] ?? '');
            $state['verify_attempts'] = 0;
            $this->save($state, 'enter_code', $key);
            $prompt = $channel === 'email' ? 'verification_sent_email' : 'verification_sent_sms';
            return $this->xml->response([
                $this->say('code_expired', $lang),
                $this->xml->wait('1'),
                $this->say($prompt, $lang),
                $this->gatherDtmf('enter_code', (string)$this->config->get('flow.verification_code_length', 6), 'enter_code', $lang),
            ]);
        }
        $this->save($state, 'transfer', $key);
        return $this->transfer($state, $key);
    }

    /** @param array<string,mixed> $state */
    private function stepChooseCustomer(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $customers = is_array($state['customers'] ?? null) ? $state['customers'] : [];
        $index = (int)$digits - 1;
        if (isset($customers[$index])) {
            $state['customer_id'] = (int)($customers[$index]['id'] ?? 0);
            $state['customer_name'] = (string)($customers[$index]['name'] ?? '');
            return $this->goMainMenu($state, $key);
        }
        $options = [];
        foreach ($customers as $i => $customer) {
            $options[] = ($i + 1) . ', ' . (string)($customer['name'] ?? '');
        }
        $this->save($state, 'choose_customer', $key);
        return $this->xml->response([
            $this->say('invalid_input', $lang),
            $this->gatherDtmf('choose_customer', '1', 'choose_customer', $lang, ['options' => implode('. ', $options)]),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function goMainMenu(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $this->save($state, 'main_menu', $key);
        return $this->xml->response([
            $this->gatherDtmf('main_menu', '1', 'main_menu', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepMainMenu(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $state['menu_loops'] = (int)($state['menu_loops'] ?? 0);
        if ($digits === '1') {
            $state['purpose'] = 'view';
            return $this->listSubscriptions($state, $key);
        }
        if ($digits === '2') {
            if (!(bool)$this->config->get('features.address_change_enabled', true)) {
                return $this->transfer($state, $key);
            }
            $state['purpose'] = 'address';
            return $this->listSubscriptions($state, $key);
        }
        if ($digits === '3') {
            if (!(bool)$this->config->get('features.auto_renew_change_enabled', true)) {
                return $this->transfer($state, $key);
            }
            $state['purpose'] = 'auto';
            return $this->listSubscriptions($state, $key);
        }
        if ($digits === '4') {
            if (!(bool)$this->config->get('features.renewal_quote_enabled', true)) {
                return $this->transfer($state, $key);
            }
            $state['purpose'] = 'renewal';
            return $this->listSubscriptions($state, $key);
        }
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        $state['menu_loops']++;
        if ($state['menu_loops'] > (int)$this->config->get('flow.max_menu_loops', 5)) {
            return $this->transfer($state, $key);
        }
        $this->save($state, 'main_menu', $key);
        return $this->xml->response([
            $this->say('invalid_input', $lang),
            $this->gatherDtmf('main_menu', '1', 'main_menu', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function listSubscriptions(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $customerId = (int)($state['customer_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        if ($customerId <= 0 || $token === '') {
            return $this->transfer($state, $key);
        }
        $res = $this->api->getSubscriptions($customerId, $token);
        if (!$res['ok']) {
            if ((string)($res['error']['code'] ?? '') === 'session_required') {
                return $this->sessionExpired($state, $key);
            }
            return $this->transfer($state, $key);
        }
        $subs = is_array($res['data']) ? array_values($res['data']) : [];
        // Only what the list prompts read is kept on disk.
        $state['subscriptions'] = $this->slimSubscriptions($subs);
        if ($subs === []) {
            $this->save($state, 'main_menu', $key);
            return $this->xml->response([
                $this->say('no_subscriptions', $lang),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }
        // Friendly: say how many there are, then read each one out, then ask.
        $verbs = [$this->say('subscriptions_header', $lang, ['count' => (string)count($subs)])];
        foreach ($subs as $i => $sub) {
            $end = $this->fmtDate((string)($sub['end'] ?? ''));
            $verbs[] = $this->say('subscription_list_item', $lang, [
                'number' => (string)($i + 1),
                'plan' => $this->planName($sub),
                'status' => $this->statusWord((string)($sub['status'] ?? '')),
                'end_note' => $end === '' ? 'It has no end date.' : 'It ends on ' . $end . '.',
            ]);
        }
        // One key is enough for up to 9 subscriptions.
        $numDigits = count($subs) > 9 ? '2' : '1';
        $verbs[] = $this->gatherDtmf('sub_select', $numDigits, 'subscription_select', $lang);
        $this->save($state, 'sub_select', $key);
        return $this->xml->response($verbs);
    }

    /** Plan name from a subscription (defensive: API shape may vary). */
    private function planName(array $sub): string
    {
        if (is_array($sub['plan'] ?? null)) {
            return (string)($sub['plan']['name'] ?? $sub['plan']['title'] ?? 'your plan');
        }
        return (string)($sub['plan_name'] ?? $sub['plan'] ?? 'your plan');
    }

    /** Turn API status codes into words that sound natural when spoken. */
    private function statusWord(string $status): string
    {
        $status = strtolower(trim($status));
        return match ($status) {
            '', 'active' => 'active',
            'expired', 'ended', 'lapsed' => 'expired',
            'cancelled', 'canceled' => 'cancelled',
            'paused', 'hold', 'on_hold' => 'paused',
            'pending' => 'pending',
            default => str_replace('_', ' ', $status),
        };
    }

    /**
     * Plain-language description of what a subscription includes.
     * Uses whichever fields the API returns; never fails.
     */
    private function describeSubscription(array $sub): string
    {
        $parts = [];
        $plan = is_array($sub['plan'] ?? null) ? $sub['plan'] : [];
        $name = $this->planName($sub);
        if ($name !== '' && $name !== 'your plan') {
            $parts[] = $name . ' plan';
        }
        $description = trim((string)($plan['description'] ?? $sub['description'] ?? ''));
        if ($description !== '') {
            $parts[] = $description;
        }
        $qty = (int)($sub['quantity'] ?? $plan['quantity'] ?? 0);
        if ($qty > 1) {
            $parts[] = $qty . ' copies';
        }
        // Delivery frequency, when present (e.g. interval = month, count = 1).
        $interval = (string)($plan['interval'] ?? $sub['interval'] ?? '');
        if ($interval !== '') {
            $count = (int)($plan['interval_count'] ?? $sub['interval_count'] ?? 1);
            $parts[] = 'delivered every ' . ($count > 1 ? $count . ' ' : '') . $interval . ($count > 1 ? 's' : '');
        }
        // Line items, when present.
        $items = $sub['items'] ?? $plan['items'] ?? null;
        if (is_array($items)) {
            $names = [];
            foreach ($items as $item) {
                if (is_array($item)) {
                    $label = trim((string)($item['name'] ?? $item['title'] ?? ''));
                    if ($label !== '') {
                        $names[] = $label;
                    }
                } elseif (is_string($item) && trim($item) !== '') {
                    $names[] = trim($item);
                }
            }
            if ($names !== []) {
                $parts[] = implode(', ', $names);
            }
        }
        return implode('. ', $parts);
    }

    /** True when the subscription has ended and will not renew by itself. */
    private function needsRenewalFirst(array $sub): bool
    {
        $status = strtolower((string)($sub['status'] ?? ''));
        $autoRenew = !empty($sub['auto_renew']);
        if ($autoRenew) {
            return false;
        }
        if (in_array($status, ['expired', 'ended', 'lapsed', 'cancelled', 'canceled', 'paused', 'pending'], true)) {
            return true;
        }
        $end = (string)($sub['end'] ?? '');
        if ($end !== '') {
            $ts = strtotime($end);
            if ($ts !== false && $ts < strtotime('today')) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $state */
    private function sessionExpired(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $state['session_token'] = '';
        $state['customer_id'] = 0;
        $this->save($state, 'lookup', $key);
        // Single <Response>: say the message, then re-run lookup inline.
        $ani = (string)($state['ani'] ?? '');
        if ($ani === '') {
            return $this->transfer($state, $key);
        }
        $res = $this->api->lookup($ani);
        if (!$res['ok']) {
            return $this->transfer($state, $key);
        }
        $data = is_array($res['data']) ? $res['data'] : [];
        $state['has_email_on_file'] = (bool)($data['has_email_on_file'] ?? false);
        if (!($data['is_customer'] ?? false)) {
            return $this->xml->response([
                $this->say('session_expired', $lang),
                $this->say('lookup_not_found', $lang),
                $this->xml->wait('1'),
                $this->say('transfer_to_office', $lang),
                $this->transferNumberVerb(),
            ]);
        }
        if ($state['has_email_on_file'] && (bool)$this->config->get('flow.offer_email_verification', true)) {
            $this->save($state, 'verify_channel', $key);
            return $this->xml->response([
                $this->say('session_expired', $lang),
                $this->say('lookup_found', $lang),
                $this->gatherDtmf('verify_channel', '1', 'verification_choose_channel', $lang),
            ]);
        }
        return $this->sendCode($state, 'phone', $key);
    }

    /** @param array<string,mixed> $state */
    private function stepSubSelect(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $subs = is_array($state['subscriptions'] ?? null) ? $state['subscriptions'] : [];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        $index = (int)$digits - 1;
        if (!isset($subs[$index])) {
            $this->save($state, 'sub_select', $key);
            return $this->xml->response([
                $this->say('subscription_not_found', $lang),
                $this->gatherDtmf('sub_select', count($subs) > 9 ? '2' : '1', 'subscription_select', $lang),
            ]);
        }
        $state['subscription_id'] = (int)($subs[$index]['id'] ?? 0);
        $purpose = (string)($state['purpose'] ?? 'view');
        if ($purpose === 'address') {
            $state['address_draft'] = [];
            $this->save($state, 'addr_zip', $key);
            return $this->xml->response([
                $this->say('address_start', $lang),
                $this->gatherDtmf('addr_zip', '5', 'address_zip_prompt', $lang),
            ]);
        }
        if ($purpose === 'auto') {
            return $this->showAutoMenu($state, $key);
        }
        if ($purpose === 'renewal') {
            return $this->showRenewal($state, $key);
        }
        return $this->showSubDetail($state, $key);
    }

    /**
     * Read a subscription, reusing the copy already in call state for a short
     * while so menu hops do not hit the API again.
     * @param array<string,mixed> $state
     * @return array{0:?array<string,mixed>,1:?string} [data, errorCodeIfSessionRequired]
     */
    private function subscriptionData(array &$state, string $key, int $customerId, int $subId, string $token): array
    {
        $cached = is_array($state['subscription_detail'] ?? null) ? $state['subscription_detail'] : null;
        $cachedAt = (int)($state['subscription_detail_at'] ?? 0);
        $subCached = (int)($state['subscription_detail_id'] ?? 0);
        $storedStep = (string)($state['step'] ?? '');
        $maxAge = (int)$this->config->get('flow.subscription_cache_seconds', 60);
        if ($cached !== null && $subCached === $subId && $maxAge > 0 && (time() - $cachedAt) <= $maxAge) {
            return [$cached, null];
        }
        $res = $this->api->getSubscription($customerId, $subId, $token);
        if (!$res['ok']) {
            return [null, (string)($res['error']['code'] ?? '')];
        }
        $sub = is_array($res['data']) ? $res['data'] : [];
        $state['subscription_detail'] = $this->slimSubscription($sub);
        $state['subscription_detail_at'] = time();
        $state['subscription_detail_id'] = $subId;
        // Persist under the step that is running, so the caller's later save()
        // (which carries this same cached copy) keeps it.
        $this->save($state, $storedStep !== '' ? $storedStep : 'sub_action', $key);
        return [$sub, null];
    }

    /**
     * Minimal account list: what the "press 1 for …" prompt needs, nothing else.
     * @param list<mixed> $customers
     * @return list<array{id:int,name:string}>
     */
    private function slimCustomers(array $customers): array
    {
        $out = [];
        foreach ($customers as $customer) {
            if (!is_array($customer)) {
                continue;
            }
            $out[] = [
                'id' => (int)($customer['id'] ?? 0),
                'name' => (string)($customer['name'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Minimal subscription list for the "which subscription" menu.
     * @param list<mixed> $subs
     * @return list<array<string,mixed>>
     */
    private function slimSubscriptions(array $subs): array
    {
        $out = [];
        foreach ($subs as $sub) {
            if (!is_array($sub)) {
                continue;
            }
            $out[] = [
                'id' => (int)($sub['id'] ?? 0),
                'plan' => is_array($sub['plan'] ?? null)
                    ? ['name' => (string)($sub['plan']['name'] ?? $sub['plan']['title'] ?? '')]
                    : (string)($sub['plan_name'] ?? $sub['plan'] ?? ''),
                'status' => (string)($sub['status'] ?? ''),
                'start' => (string)($sub['start'] ?? ''),
                'end' => (string)($sub['end'] ?? ''),
                'auto_renew' => !empty($sub['auto_renew']),
            ];
        }
        return $out;
    }

    /**
     * Only the fields we speak are stored on disk — never the whole account
     * payload with its e-mail, phone and address history.
     * @param array<string,mixed> $sub
     * @return array<string,mixed>
     */
    private function slimSubscription(array $sub): array
    {
        $delivery = is_array($sub['delivery'] ?? null) ? $sub['delivery'] : [];
        $card = is_array($sub['card'] ?? null) ? (string)($sub['card']['last_four'] ?? '') : '';
        $plan = is_array($sub['plan'] ?? null) ? $sub['plan'] : [];
        // Plan wording (description, frequency, item names) is needed to answer
        // "what is this for?"; it is product information, not personal data.
        $items = [];
        foreach (is_array($sub['items'] ?? null) ? $sub['items'] : [] as $item) {
            if (is_array($item)) {
                $label = trim((string)($item['name'] ?? $item['title'] ?? ''));
            } else {
                $label = is_string($item) ? trim($item) : '';
            }
            if ($label !== '') {
                $items[] = $label;
            }
        }
        return [
            'plan' => $plan === []
                ? (string)($sub['plan_name'] ?? $sub['plan'] ?? '')
                : [
                    'name' => (string)($plan['name'] ?? $plan['title'] ?? ''),
                    'description' => (string)($plan['description'] ?? ''),
                    'interval' => (string)($plan['interval'] ?? ''),
                    'interval_count' => (int)($plan['interval_count'] ?? 1),
                    'quantity' => (int)($plan['quantity'] ?? 0),
                ],
            'description' => (string)($sub['description'] ?? ''),
            'quantity' => (int)($sub['quantity'] ?? 0),
            'interval' => (string)($sub['interval'] ?? ''),
            'interval_count' => (int)($sub['interval_count'] ?? 1),
            'items' => $items,
            'status' => (string)($sub['status'] ?? ''),
            'start' => (string)($sub['start'] ?? ''),
            'end' => (string)($sub['end'] ?? ''),
            'auto_renew' => !empty($sub['auto_renew']),
            'card' => $card === '' ? [] : ['last_four' => $card],
            'delivery' => [
                'address_line_1' => (string)($delivery['address_line_1'] ?? ''),
                'address_line_2' => (string)($delivery['address_line_2'] ?? ''),
                'city' => (string)($delivery['city'] ?? ''),
                'state' => (string)($delivery['state'] ?? ''),
                'zip' => (string)($delivery['zip'] ?? ''),
            ],
        ];
    }

    /**
     * Spoken variables for a subscription detail prompt.
     * @param array<string,mixed> $sub
     * @return array<string,string>
     */
    private function subDetailVars(array $sub): array
    {
        $delivery = is_array($sub['delivery'] ?? null) ? $sub['delivery'] : [];
        $card = is_array($sub['card'] ?? null) ? (string)($sub['card']['last_four'] ?? '') : '';
        return [
            'plan' => $this->planName($sub),
            'status' => $this->statusWord((string)($sub['status'] ?? '')),
            'start' => $this->fmtDate((string)($sub['start'] ?? '')),
            'end' => $this->fmtDate((string)($sub['end'] ?? '')),
            'address' => $this->fmtAddress($delivery),
            'auto_renew' => !empty($sub['auto_renew']) ? 'on' : 'off',
            'card' => $card,
        ];
    }

    /** @param array<string,mixed> $state */
    private function showSubDetail(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $customerId = (int)($state['customer_id'] ?? 0);
        $subId = (int)($state['subscription_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        [$sub, $errorCode] = $this->subscriptionData($state, $key, $customerId, $subId, $token);
        if ($sub === null) {
            if ($errorCode === 'session_required') {
                return $this->sessionExpired($state, $key);
            }
            return $this->transfer($state, $key);
        }
        $vars = $this->subDetailVars($sub);
        $card = (string)($vars['card'] ?? '');
        // No card on file: don't say "card on file ends in ." — say something useful.
        $detailKey = $card === '' ? 'subscription_detail_no_card' : 'subscription_detail';

        // If it has ended and won't renew itself, offer to renew right away
        // instead of dropping the caller back to the main menu.
        if ($this->needsRenewalFirst($sub)) {
            $this->save($state, 'renew_now', $key);
            return $this->xml->response([
                $this->say($detailKey, $lang, $vars),
                $this->gatherDtmf('renew_now', '1', 'renew_now_prompt', $lang, $vars),
            ]);
        }

        $this->save($state, 'sub_action', $key);
        return $this->xml->response([
            $this->say($detailKey, $lang, $vars),
            $this->gatherDtmf('sub_action', '1', 'sub_action_menu', $lang),
        ]);
    }

    /**
     * "Do you want to renew right away?" after telling the caller the
     * subscription has ended. 1 = go to the price + charge confirmation,
     * 2 = hear the rest of the options.
     * @param array<string,mixed> $state
     */
    private function stepRenewNow(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '1') {
            return $this->renewNow($state, $key);
        }
        if ($digits === '2') {
            // Not renewing: repeat what the subscription looks like, then the
            // usual choices — never jump straight into a bare menu.
            $this->save($state, 'sub_action', $key);
            $sub = is_array($state['subscription_detail'] ?? null) ? $state['subscription_detail'] : [];
            $vars = $this->subDetailVars($sub);
            $detailKey = (string)($vars['card'] ?? '') === '' ? 'subscription_detail_no_card' : 'subscription_detail';
            return $this->xml->response([
                $this->say($detailKey, $lang, $vars),
                $this->gatherDtmf('sub_action', '1', 'sub_action_menu', $lang),
            ]);
        }
        $this->save($state, 'renew_now', $key);
        return $this->xml->response([
            $this->say('invalid_input', $lang),
            $this->gatherDtmf('renew_now', '1', 'renew_now_prompt', $lang),
        ]);
    }

    /**
     * "Renew right away" after a subscription has ended: show the quote, then
     * offer to charge the card on file. When charging is switched off, read
     * the quote and hand the caller to the office instead.
     * @param array<string,mixed> $state
     */
    private function renewNow(array $state, string $key): string
    {
        // Same screen as the renewal-price option: read the quote, then ask
        // the caller to confirm charging the card on file.
        if ((bool)$this->config->get('features.renewal_charge_enabled', true)) {
            return $this->showRenewal($state, $key);
        }
        $lang = (string)$state['language'];
        $customerId = (int)($state['customer_id'] ?? 0);
        $subId = (int)($state['subscription_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        $res = $this->api->getRenewal($customerId, $subId, $token);
        $vars = ['plan' => '', 'price' => '', 'currency' => '', 'start' => '', 'end' => ''];
        if ($res['ok'] && is_array($res['data'])) {
            $data = $res['data'];
            $vars = [
                'plan' => (string)($data['plan'] ?? ''),
                'price' => $this->fmtMoney($data['price'] ?? ''),
                'currency' => (string)($data['currency'] ?? ''),
                'start' => $this->fmtDate((string)($data['start'] ?? '')),
                'end' => $this->fmtDate((string)($data['end'] ?? '')),
            ];
        }
        $state['subscription_id'] = 0;
        $this->save($state, 'goodbye', $key);
        // Only quote a price when the API gave us one.
        $prompt = ($vars['price'] !== '') ? 'renew_now_transfer' : 'renew_now_transfer_simple';
        return $this->xml->response([
            $this->say($prompt, $lang, $vars),
            $this->transferNumberVerb(),
        ]);
    }

    /**
     * Read what the subscription is for, then come back to the same menu.
     * @param array<string,mixed> $state
     */
    private function stepSubPurpose(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $sub = is_array($state['subscription_detail'] ?? null) ? $state['subscription_detail'] : [];
        $purpose = $sub === [] ? '' : $this->describeSubscription($sub);
        if ($purpose === '') {
            $purpose = 'this plan';
        }
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        $this->save($state, 'sub_action', $key);
        $verb = $this->say('subscription_purpose', $lang, ['purpose' => $purpose]);
        // Replay the menu after the description so the caller isn't stranded.
        return $this->xml->response([
            $verb,
            $this->gatherDtmf('sub_action', '1', 'sub_action_menu', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepSubAction(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        // 1 = what the subscription includes
        if ($digits === '1') {
            return $this->stepSubPurpose($state, '', $key);
        }
        // 2 = change delivery address
        if ($digits === '2') {
            $state['purpose'] = 'address';
            $state['address_draft'] = [];
            $this->save($state, 'addr_zip', $key);
            return $this->xml->response([
                $this->say('address_start', $lang),
                $this->gatherDtmf('addr_zip', '5', 'address_zip_prompt', $lang),
            ]);
        }
        // 3 = auto renew
        if ($digits === '3') {
            return $this->showAutoMenu($state, $key);
        }
        // 4 = renewal price
        if ($digits === '4') {
            return $this->showRenewal($state, $key);
        }
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits !== '5' && $digits !== '') {
            $this->save($state, 'sub_action', $key);
            return $this->xml->response([
                $this->say('invalid_input', $lang),
                $this->gatherDtmf('sub_action', '1', 'sub_action_menu', $lang),
            ]);
        }
        return $this->goMainMenu($state, $key);
    }

    // -- Address change ----------------------------------------------------

    /** @param array<string,mixed> $state */
    private function stepAddrZip(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if (!preg_match('/^\d{5}$/', $digits)) {
            $this->save($state, 'addr_zip', $key);
            return $this->xml->response([
                $this->say('invalid_input', $lang),
                $this->gatherDtmf('addr_zip', '5', 'address_zip_prompt', $lang),
            ]);
        }
        $draft = is_array($state['address_draft'] ?? null) ? $state['address_draft'] : [];
        $draft['zip'] = $digits;
        $draft['city'] = '';
        $draft['state'] = '';
        $state['address_draft'] = $draft;

        // Look the ZIP up so we only have to ask for the street.
        $lookup = $this->zipLookup !== null
            ? $this->zipLookup->resolve($digits)
            : ['ok' => false, 'city' => '', 'state' => '', 'source' => '', 'multiple' => false, 'message' => ''];
        $multiple = (bool)($lookup['multiple'] ?? false);
        $askWhenMultiple = (string)$this->config->get('address.multiple_cities', 'first') === 'ask';
        $resolved = (bool)($lookup['ok'] ?? false) && !($multiple && $askWhenMultiple);
        $lookedUpCity = $resolved ? (string)($lookup['city'] ?? '') : '';
        $lookedUpState = $resolved ? (string)($lookup['state'] ?? '') : '';

        // Keep whatever the lookup did give us; anything missing is asked for.
        $draft['city'] = $lookedUpCity;
        $draft['state'] = $lookedUpState;
        $state['address_draft'] = $draft;
        $state['address_zip_known'] = $lookedUpCity !== '' && $lookedUpState !== '';
        $this->save($state, 'addr_line1', $key);

        $verbs = [];
        if ($state['address_zip_known'] && (bool)$this->config->get('address.announce', true)) {
            $verbs[] = $this->say('address_zip_found', $lang, [
                'zip' => $digits,
                'city' => $lookedUpCity,
                'state' => $lookedUpState,
            ]);
        } elseif ($lookedUpCity === '' && $lookedUpState === '') {
            // Nothing found: tell the caller we will ask for city and state.
            $verbs[] = $this->say('address_zip_unknown', $lang);
        }
        $verbs[] = $this->gatherSpeech('addr_line1', 'address_line1_prompt', $lang);
        return $this->xml->response($verbs);
    }

    /** @param array<string,mixed> $state */
    private function stepAddrLine1(array $state, string $speech, string $key): string
    {
        $lang = (string)$state['language'];
        if (trim($speech) === '') {
            $this->save($state, 'addr_line1', $key);
            return $this->xml->response([
                $this->say('invalid_input', $lang),
                $this->gatherSpeech('addr_line1', 'address_line1_prompt', $lang),
            ]);
        }
        $draft = is_array($state['address_draft'] ?? null) ? $state['address_draft'] : [];
        $draft['address_line_1'] = trim($speech);
        $state['address_draft'] = $draft;
        $this->save($state, 'addr_line2', $key);
        return $this->xml->response([
            $this->gatherSpeech('addr_line2', 'address_line2_prompt', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepAddrLine2(array $state, string $speech, string $key): string
    {
        $lang = (string)$state['language'];
        $draft = is_array($state['address_draft'] ?? null) ? $state['address_draft'] : [];
        $value = trim($speech);
        $draft['address_line_2'] = (strtolower($value) === 'skip' || $value === '') ? '' : $value;
        $state['address_draft'] = $draft;
        return $this->continueAddress($state, $key);
    }

    /** @param array<string,mixed> $state */
    private function stepAddrCity(array $state, string $speech, string $key): string
    {
        $lang = (string)$state['language'];
        if (trim($speech) === '') {
            $this->save($state, 'addr_city', $key);
            return $this->xml->response([
                $this->say('invalid_input', $lang),
                $this->gatherSpeech('addr_city', 'address_city_prompt', $lang),
            ]);
        }
        $draft = is_array($state['address_draft'] ?? null) ? $state['address_draft'] : [];
        $draft['city'] = trim($speech);
        $state['address_draft'] = $draft;
        return $this->continueAddress($state, $key);
    }

    /** @param array<string,mixed> $state */
    private function stepAddrState(array $state, string $speech, string $key): string
    {
        $lang = (string)$state['language'];
        $value = strtoupper(trim($speech));
        if (!preg_match('/^[A-Z]{2}$/', $value)) {
            $this->save($state, 'addr_state', $key);
            return $this->xml->response([
                $this->say('invalid_input', $lang),
                $this->gatherSpeech('addr_state', 'address_state_prompt', $lang),
            ]);
        }
        $draft = is_array($state['address_draft'] ?? null) ? $state['address_draft'] : [];
        $draft['state'] = $value;
        $state['address_draft'] = $draft;
        return $this->continueAddress($state, $key);
    }

    /**
     * Ask only for the pieces we still need: city and state are skipped when
     * the ZIP lookup already supplied them.
     * @param array<string,mixed> $state
     */
    private function continueAddress(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $draft = is_array($state['address_draft'] ?? null) ? $state['address_draft'] : [];
        if (trim((string)($draft['city'] ?? '')) === '') {
            $this->save($state, 'addr_city', $key);
            return $this->xml->response([
                $this->gatherSpeech('addr_city', 'address_city_prompt', $lang),
            ]);
        }
        if (trim((string)($draft['state'] ?? '')) === '') {
            $this->save($state, 'addr_state', $key);
            return $this->xml->response([
                $this->gatherSpeech('addr_state', 'address_state_prompt', $lang),
            ]);
        }
        $this->save($state, 'addr_confirm', $key);
        return $this->xml->response([
            $this->gatherDtmf('addr_confirm', '1', 'address_confirm', $lang, ['address' => $this->fmtAddress($draft)]),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepAddrConfirm(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $draft = is_array($state['address_draft'] ?? null) ? $state['address_draft'] : [];
        if ($digits === '2') {
            $state['address_draft'] = [];
            $state['address_zip_known'] = false;
            $this->save($state, 'addr_zip', $key);
            return $this->xml->response([
                $this->gatherDtmf('addr_zip', '5', 'address_zip_prompt', $lang),
            ]);
        }
        if ($digits !== '1') {
            $this->save($state, 'addr_confirm', $key);
            return $this->xml->response([
                $this->say('invalid_input', $lang),
                $this->gatherDtmf('addr_confirm', '1', 'address_confirm', $lang, ['address' => $this->fmtAddress($draft)]),
            ]);
        }
        $customerId = (int)($state['customer_id'] ?? 0);
        $subId = (int)($state['subscription_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        $delivery = [
            'address_line_1' => (string)($draft['address_line_1'] ?? ''),
            'address_line_2' => (string)($draft['address_line_2'] ?? ''),
            'city' => (string)($draft['city'] ?? ''),
            'state' => (string)($draft['state'] ?? ''),
            'zip' => (string)($draft['zip'] ?? ''),
        ];
        $res = $this->api->patchSubscription($customerId, $subId, ['delivery' => $delivery], $token);
        if (!$res['ok']) {
            $message = (string)($res['error']['message'] ?? 'Please call our office.');
            $this->save($state, 'back', $key);
            return $this->xml->response([
                $this->say('address_failed', $lang, ['message' => $message]),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }
        $warnings = implode(' ', $res['warnings']);
        $this->save($state, 'back', $key);
        return $this->xml->response([
            $this->say('address_done', $lang, ['warnings' => $warnings]),
            $this->gatherDtmf('back', '1', 'back_menu', $lang),
        ]);
    }

    // -- Auto-renew --------------------------------------------------------

    /** @param array<string,mixed> $state */
    private function showAutoMenu(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $customerId = (int)($state['customer_id'] ?? 0);
        $subId = (int)($state['subscription_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        [$sub, $errorCode] = $this->subscriptionData($state, $key, $customerId, $subId, $token);
        if ($sub === null) {
            if ($errorCode === 'session_required') {
                return $this->sessionExpired($state, $key);
            }
            return $this->transfer($state, $key);
        }
        $current = !empty($sub['auto_renew']) ? 'on' : 'off';
        $this->save($state, 'auto_menu', $key);
        return $this->xml->response([
            $this->say('auto_renew_current', $lang, ['status' => $current]),
            $this->gatherDtmf('auto_menu', '1', 'auto_renew_menu', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepAutoMenu(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '3') {
            return $this->goMainMenu($state, $key);
        }
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits !== '1' && $digits !== '2') {
            $this->save($state, 'auto_menu', $key);
            return $this->xml->response([
                $this->say('invalid_input', $lang),
                $this->gatherDtmf('auto_menu', '1', 'auto_renew_menu', $lang),
            ]);
        }
        $customerId = (int)($state['customer_id'] ?? 0);
        $subId = (int)($state['subscription_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        $res = $this->api->patchSubscription($customerId, $subId, ['auto_renew' => $digits === '1'], $token);
        if (!$res['ok']) {
            $message = (string)($res['error']['message'] ?? 'Please call our office.');
            $this->save($state, 'back', $key);
            return $this->xml->response([
                $this->say('auto_renew_failed', $lang, ['message' => $message]),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }
        $warnings = implode(' ', $res['warnings']);
        $this->save($state, 'back', $key);
        return $this->xml->response([
            $this->say('auto_renew_done', $lang, ['status' => $digits === '1' ? 'on' : 'off', 'warnings' => $warnings]),
            $this->gatherDtmf('back', '1', 'back_menu', $lang),
        ]);
    }

    // -- Renewal quote (read-only; charging is disabled) -------------------

    /** @param array<string,mixed> $state */
    private function showRenewal(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $customerId = (int)($state['customer_id'] ?? 0);
        $subId = (int)($state['subscription_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        $res = $this->api->getRenewal($customerId, $subId, $token);
        if (!$res['ok']) {
            $code = (string)($res['error']['code'] ?? '');
            if ($code === 'session_required') {
                return $this->sessionExpired($state, $key);
            }
            $this->save($state, 'back', $key);
            $prompt = $code === 'card_required' ? 'renewal_no_card' : 'error_generic';
            return $this->xml->response([
                $this->say($prompt, $lang),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }
        $data = is_array($res['data']) ? $res['data'] : [];
        $warnings = implode(' ', $res['warnings']);
        $card = is_array($data['card'] ?? null) ? (string)($data['card']['last_four'] ?? '') : (string)($data['card_last_four'] ?? '');
        if ($card === '') {
            // Quote may not include the card; fall back to the subscription we
            // already read for this caller.
            $detail = is_array($state['subscription_detail'] ?? null) ? $state['subscription_detail'] : [];
            $card = is_array($detail['card'] ?? null) ? (string)($detail['card']['last_four'] ?? '') : '';
        }
        // Remember the quote so the confirmation can repeat the amount and the
        // charge call can be tied to exactly what the caller agreed to.
        $state['renewal_quote'] = $this->quoteFromRenewalData($data);
        $vars = [
            'plan' => (string)($data['plan'] ?? ''),
            'price' => $this->fmtMoney($data['price'] ?? ''),
            'currency' => (string)($data['currency'] ?? ''),
            'start' => $this->fmtDate((string)($data['start'] ?? '')),
            'end' => $this->fmtDate((string)($data['end'] ?? '')),
            'warnings' => $warnings,
            'card' => $card,
        ];
        $canCharge = (bool)$this->config->get('features.renewal_charge_enabled', true)
            && (bool)$this->config->get('renewal.offer_on_quote', true);
        if (!$canCharge) {
            // Read-only mode: just the quote, caller finishes in the office.
            $this->save($state, 'back', $key);
            return $this->xml->response([
                $this->say('renewal_detail', $lang, $vars),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }
        // The card is only remembered so the confirmation prompt can name it;
        // the idempotency key is created at charge time from the per-call
        // renewal sequence (see chargeRenewal()).
        $state['renewal_card'] = $card;
        $this->save($state, 'renew_confirm', $key);
        // If the quote does not include the card, still allow the charge with
        // a prompt that does not name a card.
        $prompt = $card === '' ? 'renew_confirm_prompt_generic' : 'renew_confirm_prompt';
        return $this->xml->response([
            $this->say('renewal_detail', $lang, $vars),
            $this->gatherDtmf('renew_confirm', '1', $prompt, $lang, $vars),
        ]);
    }

    /**
     * Idempotency key for a renewal charge: one per call + customer +
     * subscription + renewal sequence number. A retry after an unclear
     * response reuses the key (the API dedupes it), while a genuinely new
     * renewal later in the same call gets a new key because renewal_seq has
     * moved on.
     */
    private function renewalIdempotencyKey(array $state): string
    {
        $prefix = (string)$this->config->get('renewal.idempotency_key_prefix', 'ivr-renew');
        $call = (string)($state['_key'] ?? '');
        if ($call === '') {
            $call = (string)($state['ani'] ?? '');
        }
        // renewal_seq increments after every completed attempt, so retries of
        // one confirmation screen share a key (deduped) while a genuinely new
        // renewal of the same subscription gets a fresh one.
        $seed = $call . '|' . (string)($state['customer_id'] ?? '') . '|' . (string)($state['subscription_id'] ?? '')
            . '|' . (string)($state['renewal_seq'] ?? 0);
        return $prefix . '-' . substr(hash('sha256', $seed), 0, 32);
    }

    /** Normalised amount for comparisons, e.g. "120.00" -> "120.00". */
    private function moneyKey(mixed $amount): string
    {
        if (is_int($amount) || is_float($amount)) {
            return number_format((float)$amount, 2, '.', '');
        }
        $text = trim((string)$amount);
        if ($text === '') {
            return '';
        }
        $clean = preg_replace('/[^0-9.\-]/', '', $text) ?? '';
        return is_numeric($clean) ? number_format((float)$clean, 2, '.', '') : $text;
    }

    /**
     * "Press 1 to charge the card on file" — the only place that charges.
     * @param array<string,mixed> $state
     */
    private function stepRenewConfirm(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '2') {
            return $this->goMainMenu($state, $key);
        }
        if ($digits !== '1') {
            $card = (string)($state['renewal_card'] ?? '');
            $prompt = $card === '' ? 'renew_confirm_prompt_generic' : 'renew_confirm_prompt';
            $this->save($state, 'renew_confirm', $key);
            return $this->xml->response([
                $this->say('invalid_input', $lang),
                $this->gatherDtmf('renew_confirm', '1', $prompt, $lang, ['card' => $card]),
            ]);
        }
        return $this->chargeRenewal($state, $key);
    }

    /**
     * Charge the card on file and renew. Card numbers never reach us; the
     * API uses what the customer already has on their account.
     * @param array<string,mixed> $state
     */
    private function chargeRenewal(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $customerId = (int)($state['customer_id'] ?? 0);
        $subId = (int)($state['subscription_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        if ($customerId <= 0 || $subId <= 0 || $token === '') {
            return $this->transfer($state, $key);
        }
        $quote = is_array($state['renewal_quote'] ?? null) ? $state['renewal_quote'] : [];

        // 1. Re-read the quote and refuse to charge a different amount than
        //    the one the caller agreed to. (config renewal.recheck_quote)
        if ((bool)$this->config->get('renewal.recheck_quote', true)) {
            $fresh = $this->api->getRenewal($customerId, $subId, $token);
            if (!$fresh['ok']) {
                $code = (string)($fresh['error']['code'] ?? '');
                if ($code === 'session_required') {
                    return $this->sessionExpired($state, $key);
                }
                if ($code === 'card_required') {
                    $this->save($state, 'back', $key);
                    return $this->xml->response([
                        $this->say('renewal_no_card', $lang),
                        $this->gatherDtmf('back', '1', 'back_menu', $lang),
                    ]);
                }
                $this->save($state, 'back', $key);
                return $this->xml->response([
                    $this->say('renew_failed', $lang, ['message' => (string)($fresh['error']['message'] ?? '')]),
                    $this->gatherDtmf('back', '1', 'back_menu', $lang),
                ]);
            }
            $freshQuote = $this->quoteFromRenewalData(is_array($fresh['data']) ? $fresh['data'] : []);
            if (!$this->sameQuote($quote, $freshQuote)) {
                // Price/currency/dates moved: nothing is charged, the caller
                // hears the new numbers and confirms again.
                $state['renewal_quote'] = $freshQuote;
                $this->save($state, 'renew_confirm', $key);
                $this->logger->warning(
                    (string)$this->config->get('logging.ivr_log', 'ivr.log'),
                    'Renewal quote changed before charge',
                    ['subscription_id' => $subId, 'old_amount' => $quote['amount'] ?? '', 'new_amount' => $freshQuote['amount']]
                );
                $card = (string)($state['renewal_card'] ?? '');
                $prompt = $card === '' ? 'renew_confirm_prompt_generic' : 'renew_confirm_prompt';
                $vars = $this->quoteVars($freshQuote);
                $vars['card'] = $card;
                return $this->xml->response([
                    $this->say('renew_price_changed', $lang, $vars),
                    $this->say('renewal_detail', $lang, $vars),
                    $this->gatherDtmf('renew_confirm', '1', $prompt, $lang, $vars),
                ]);
            }
            $quote = $freshQuote;
            $state['renewal_quote'] = $quote;
        }

        // 2. Tie the charge to the amount that was read out. Fields are
        //    configurable in case the API names them differently.
        $expected = [];
        if ((bool)$this->config->get('renewal.send_expected_amount', true)) {
            $amountField = (string)$this->config->get('renewal.amount_field', 'expected_amount');
            $currencyField = (string)$this->config->get('renewal.currency_field', 'currency');
            $quoteIdField = (string)$this->config->get('renewal.quote_id_field', 'quote_id');
            if ($amountField !== '' && (string)($quote['price'] ?? '') !== '') {
                $expected[$amountField] = (string)$quote['price'];
            }
            if ($currencyField !== '' && (string)($quote['currency'] ?? '') !== '') {
                $expected[$currencyField] = (string)$quote['currency'];
            }
            if ($quoteIdField !== '' && (string)($quote['quote_id'] ?? '') !== '') {
                $expected[$quoteIdField] = (string)$quote['quote_id'];
            }
        }

        $idempotencyKey = (string)($state['renewal_idempotency_key'] ?? '');
        if ($idempotencyKey === '') {
            $idempotencyKey = $this->renewalIdempotencyKey($state);
            $state['renewal_idempotency_key'] = $idempotencyKey;
        }

        $res = $this->api->renewSubscription($customerId, $subId, $token, $idempotencyKey, $expected);
        $warnings = implode(' ', $res['warnings']);

        if ($res['ok']) {
            $data = is_array($res['data']) ? $res['data'] : [];
            // The API may return the renewed subscription directly, or wrap it.
            $sub = is_array($data['subscription'] ?? null) ? $data['subscription'] : $data;
            // Bump the sequence so a later renewal of this subscription in the
            // same call is a new charge, not a deduplicated replay.
            $state['renewal_seq'] = (int)($state['renewal_seq'] ?? 0) + 1;
            $state['subscription_id'] = 0;
            $state['renewal_quote'] = [];
            $state['renewal_idempotency_key'] = '';
            $this->save($state, 'back', $key);
            $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Renewal charged', [
                'customer_id' => $customerId,
                'subscription_id' => $subId,
                'amount' => (string)($quote['amount'] ?? ''),
                'currency' => (string)($quote['currency'] ?? ''),
                'warnings' => $warnings,
            ]);
            return $this->xml->response([
                $this->say('renew_success', $lang, [
                    'plan' => $this->planName($sub) !== 'your plan' ? $this->planName($sub) : (string)($quote['plan'] ?? ''),
                    'start' => $this->fmtDate((string)($sub['start'] ?? $quote['start'] ?? '')),
                    'end' => $this->fmtDate((string)($sub['end'] ?? $quote['end'] ?? '')),
                    'price' => $this->fmtMoney($quote['price'] ?? ''),
                    'currency' => (string)($quote['currency'] ?? ''),
                    'warnings' => $warnings,
                ]),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }

        $code = (string)($res['error']['code'] ?? '');
        $message = (string)($res['error']['message'] ?? '');
        $status = (int)$res['status'];

        // A definite answer from the server (4xx) ends this attempt; an
        // unknown outcome (timeout / 5xx) keeps the same idempotency key so a
        // retry is deduplicated instead of charging twice.
        if ($status >= 400 && $status < 500) {
            $state['renewal_seq'] = (int)($state['renewal_seq'] ?? 0) + 1;
            $state['renewal_idempotency_key'] = '';
        }

        if ($code === 'session_required') {
            return $this->sessionExpired($state, $key);
        }
        // Card problems end the self-service path: no card on file, declined,
        // or expired. Say what happened, then hand over to the office.
        if (in_array($code, ['card_required', 'card_declined', 'card_expired', 'insufficient_funds', 'payment_failed'], true)) {
            $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Renewal charge failed', [
                'subscription_id' => $subId,
                'error_code' => $code,
                'status' => $status,
            ]);
            $this->save($state, 'goodbye', $key);
            return $this->xml->response([
                $this->say('renew_declined', $lang, ['message' => $message]),
                $this->transferNumberVerb(),
            ]);
        }
        $this->save($state, 'back', $key);
        return $this->xml->response([
            $this->say('renew_failed', $lang, ['message' => $message]),
            $this->gatherDtmf('back', '1', 'back_menu', $lang),
        ]);
    }

    /** Normalised quote from a GET .../renewal response. @return array<string,mixed> */
    private function quoteFromRenewalData(array $data): array
    {
        return [
            'plan' => (string)($data['plan'] ?? ''),
            'price' => (string)($data['price'] ?? ''),
            'currency' => strtoupper((string)($data['currency'] ?? '')),
            'start' => (string)($data['start'] ?? ''),
            'end' => (string)($data['end'] ?? ''),
            'quote_id' => (string)($data['id'] ?? $data['quote_id'] ?? $data['quoteId'] ?? ''),
            'amount' => $this->moneyKey($data['price'] ?? ''),
            'quoted_at' => time(),
        ];
    }

    /** True when two quotes describe the same charge. */
    private function sameQuote(array $old, array $new): bool
    {
        if ($old === []) {
            return false;
        }
        if ((string)($old['amount'] ?? '') !== (string)($new['amount'] ?? '')) {
            return false;
        }
        if (strtoupper((string)($old['currency'] ?? '')) !== strtoupper((string)($new['currency'] ?? ''))) {
            return false;
        }
        if ((string)($old['start'] ?? '') !== (string)($new['start'] ?? '')) {
            return false;
        }
        if ((string)($old['end'] ?? '') !== (string)($new['end'] ?? '')) {
            return false;
        }
        $oldId = (string)($old['quote_id'] ?? '');
        $newId = (string)($new['quote_id'] ?? '');
        if ($oldId !== '' && $newId !== '' && $oldId !== $newId) {
            return false;
        }
        return true;
    }

    /** @return array<string,string> */
    private function quoteVars(array $quote): array
    {
        return [
            'plan' => (string)($quote['plan'] ?? ''),
            'price' => $this->fmtMoney($quote['price'] ?? ''),
            'currency' => (string)($quote['currency'] ?? ''),
            'start' => $this->fmtDate((string)($quote['start'] ?? '')),
            'end' => (string)($quote['end'] ?? ''),
            'card' => '',
        ];
    }

    /** @param array<string,mixed> $state */
    private function stepRenewal(array $state, string $key): string
    {
        return $this->showRenewal($state, $key);
    }

    /** @param array<string,mixed> $state */
    private function stepBack(array $state, string $digits, string $key): string
    {
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        return $this->goMainMenu($state, $key);
    }
}
