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

    /** @param array<string,mixed> $scripts */
    public function __construct(Config $config, array $scripts, DeeVochApi $api, StateStore $state, Logger $logger, Xml $xml)
    {
        $this->config = $config;
        $this->scripts = $scripts;
        $this->api = $api;
        $this->state = $state;
        $this->logger = $logger;
        $this->xml = $xml;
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
            return $this->xml->say($text, $langInfo['tts_language'] ?? null, $langInfo['voice'] ?? null);
        }
        $type = (string)($entry['type'] ?? $this->config->get('audio.default_type', 'tts'));
        if ($type === 'wav' && !empty($entry['file'])) {
            return $this->xml->play($this->xml->wavUrl((string)$entry['file']));
        }
        $text = $this->renderText((string)($entry['text'] ?? $key), $vars);
        $language = (string)($entry['language'] ?? $langInfo['tts_language'] ?? $this->config->get('audio.tts_default_language', 'en-US'));
        $voice = (string)($entry['voice'] ?? $langInfo['voice'] ?? $this->config->get('audio.tts_default_voice', 'female'));
        return $this->xml->say($text, $language, $voice);
    }

    /** @param array<string,string> $vars */
    private function gatherDtmf(string $step, string $numDigits, string $promptKey, string $lang, array $vars = [], array $extra = []): string
    {
        $attrs = [
            'numDigits' => $numDigits,
            'input' => 'dtmf',
            'timeout' => (string)$this->config->get('gather.default_timeout', '5'),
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
        $this->closeSession($state);
        $this->state->delete($key);
        return $this->xml->response($verbs);
    }

    /** @param array<string,mixed> $state */
    private function goodbye(array $state, string $key): string
    {
        $lang = (string)($state['language'] ?? $this->config->defaultLanguageKey());
        $verbs = [$this->say('goodbye', $lang), $this->xml->hangup()];
        $this->closeSession($state);
        $this->state->delete($key);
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
            $state['customers'] = is_array($customers) ? array_values($customers) : [];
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
        $state['subscriptions'] = $subs;
        if ($subs === []) {
            $this->save($state, 'main_menu', $key);
            return $this->xml->response([
                $this->say('no_subscriptions', $lang),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }
        $this->save($state, 'sub_select', $key);
        return $this->xml->response([
            $this->say('subscriptions_header', $lang, ['count' => (string)count($subs)]),
            $this->gatherDtmf('sub_select', '2', 'subscription_select', $lang),
        ]);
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
        $index = (int)$digits - 1;
        if (!isset($subs[$index])) {
            $this->save($state, 'sub_select', $key);
            return $this->xml->response([
                $this->say('subscription_not_found', $lang),
                $this->gatherDtmf('sub_select', '2', 'subscription_select', $lang),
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

    /** @param array<string,mixed> $state */
    private function showSubDetail(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $customerId = (int)($state['customer_id'] ?? 0);
        $subId = (int)($state['subscription_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        $res = $this->api->getSubscription($customerId, $subId, $token);
        if (!$res['ok']) {
            if ((string)($res['error']['code'] ?? '') === 'session_required') {
                return $this->sessionExpired($state, $key);
            }
            return $this->transfer($state, $key);
        }
        $sub = is_array($res['data']) ? $res['data'] : [];
        $state['subscription_detail'] = $sub;
        $plan = is_array($sub['plan'] ?? null) ? (string)($sub['plan']['name'] ?? '') : '';
        $delivery = is_array($sub['delivery'] ?? null) ? $sub['delivery'] : [];
        $card = is_array($sub['card'] ?? null) ? (string)($sub['card']['last_four'] ?? '') : '';
        $this->save($state, 'sub_action', $key);
        return $this->xml->response([
            $this->say('subscription_detail', $lang, [
                'plan' => $plan,
                'status' => (string)($sub['status'] ?? ''),
                'start' => $this->fmtDate((string)($sub['start'] ?? '')),
                'end' => $this->fmtDate((string)($sub['end'] ?? '')),
                'address' => $this->fmtAddress($delivery),
                'auto_renew' => !empty($sub['auto_renew']) ? 'on' : 'off',
                'card' => $card,
            ]),
            $this->gatherDtmf('sub_action', '1', 'sub_action_menu', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepSubAction(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '1') {
            $state['purpose'] = 'address';
            $state['address_draft'] = [];
            $this->save($state, 'addr_zip', $key);
            return $this->xml->response([
                $this->say('address_start', $lang),
                $this->gatherDtmf('addr_zip', '5', 'address_zip_prompt', $lang),
            ]);
        }
        if ($digits === '2') {
            return $this->showAutoMenu($state, $key);
        }
        if ($digits === '3') {
            return $this->showRenewal($state, $key);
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
        $state['address_draft'] = $draft;
        $this->save($state, 'addr_line1', $key);
        return $this->xml->response([
            $this->gatherSpeech('addr_line1', 'address_line1_prompt', $lang),
        ]);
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
        $this->save($state, 'addr_city', $key);
        return $this->xml->response([
            $this->gatherSpeech('addr_city', 'address_city_prompt', $lang),
        ]);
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
        $this->save($state, 'addr_state', $key);
        return $this->xml->response([
            $this->gatherSpeech('addr_state', 'address_state_prompt', $lang),
        ]);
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
        $this->save($state, 'addr_confirm', $key);
        $address = $this->fmtAddress($draft);
        return $this->xml->response([
            $this->gatherDtmf('addr_confirm', '1', 'address_confirm', $lang, ['address' => $address]),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepAddrConfirm(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $draft = is_array($state['address_draft'] ?? null) ? $state['address_draft'] : [];
        if ($digits === '2') {
            $state['address_draft'] = [];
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
        $res = $this->api->getSubscription($customerId, $subId, $token);
        if (!$res['ok']) {
            if ((string)($res['error']['code'] ?? '') === 'session_required') {
                return $this->sessionExpired($state, $key);
            }
            return $this->transfer($state, $key);
        }
        $sub = is_array($res['data']) ? $res['data'] : [];
        $state['subscription_detail'] = $sub;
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
        $this->save($state, 'back', $key);
        return $this->xml->response([
            $this->say('renewal_detail', $lang, [
                'plan' => (string)($data['plan'] ?? ''),
                'price' => $this->fmtMoney($data['price'] ?? ''),
                'currency' => (string)($data['currency'] ?? ''),
                'start' => $this->fmtDate((string)($data['start'] ?? '')),
                'end' => $this->fmtDate((string)($data['end'] ?? '')),
                'warnings' => $warnings,
            ]),
            $this->gatherDtmf('back', '1', 'back_menu', $lang),
        ]);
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
