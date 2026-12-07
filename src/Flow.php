<?php
/**
 * IVR state machine (NetSapiens Web Responder).
 *
 * Flow, 1.9.0 (speech + keypad menus):
 *   language -> greeting -> lookup
 *     -> known caller:  verify channel -> enter code -> choose customer -> menu
 *     -> unknown caller: "subscriber or sign up?" -> account number, or signup
 *   main menu (two pages, never more than three options in one breath)
 *     -> subscriptions / address / card / auto-renew / renewal / contact
 *        details / add a subscription / sign up / anything else.
 *
 * Every menu takes a keypad press OR a spoken answer: a digit always wins, and
 * when the caller answers with words the lists in config `choices` say what
 * they meant. A phrase that matches two options is treated as not understood —
 * the IVR never guesses.
 *
 * State is file-based (see StateStore). Never put session tokens or
 * verification ids in URLs. All API errors map to spoken scripts.
 *
 * Card numbers are the one exception to "no secrets in state": the digits are
 * keyed on the phone and held between screens (see startCardEntry), only while
 * the state file is encrypted, and dropped before the API's answer is judged.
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
    private Alerts $alerts;

    /** Did this request send a charge? Then its record needs clearing after. */
    private bool $chargeTouched = false;
    /** Was the response just built by the "press star" replay path? */
    private bool $isReplay = false;
    /**
     * What a menu gather announces for THIS call: '' = the configured
     * gather.menu_input, 'dtmf' = keypad only. Set from the call state in
     * handle(); see the fallback in guardInput().
     */
    private string $menuInputCall = '';
    /**
     * Letters keyed so far while a dictated field had no speech (multi-tap).
     * The call state carries it between requests; this only holds it while a
     * response is being built.
     */
    private string $typedLetters = '';

    /** @param array<string,mixed> $scripts */
    public function __construct(
        Config $config,
        array $scripts,
        DeeVochApi $api,
        StateStore $state,
        Logger $logger,
        Xml $xml,
        ?ZipLookup $zipLookup = null,
        ?Alerts $alerts = null
    ) {
        $this->config = $config;
        $this->scripts = $scripts;
        $this->api = $api;
        $this->state = $state;
        $this->logger = $logger;
        $this->xml = $xml;
        $this->zipLookup = $zipLookup;
        $this->alerts = $alerts ?? new Alerts($config, $logger);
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
            'verify_email' => '3a. Verification: spell the email address',
            'verify_email_confirm' => '3b. Verification: read the email back',
            'enter_code' => '4. Enter the verification code',
            'code_retry' => '4a. Verification: 1 to send a new code',
            'verify_retry' => '4b. Code could not be sent: try again',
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
            'add_zip' => '20. Add a subscription: delivery ZIP',
            'add_plan' => '21. Add a subscription: choose a plan',
            'add_start' => '22. Add a subscription: choose the start week (ask_start)',
            'add_card' => '23. Add a subscription: choose the card (2+ cards)',
            'add_confirm' => '24. Add a subscription: confirm the charge',
            'card_offer' => '25. Add a card: the offer (no card / expired card)',
            'card_number' => '26. Add a card: card number (keypad, never voice)',
            'card_expiry' => '27. Add a card: expiration date',
            'card_cvv' => '28. Add a card: security code (only if cards.require_cvv)',
            'send_code' => '27a. Sending the code (the wait, said out loud)',
            'delivery_issue' => '28b. Delivery problem: missed, damaged, address?',
            'after_hours' => '60. Office closed: message, callback or hold?',
            'after_hours_callback_confirm' => '61. After hours: is the callback number right?',
            'after_hours_message' => '62. After hours: leave a message',
            'after_hours_callback' => '63. After hours: which number to call back?',
            'not_customer' => '29. Unknown caller: subscriber or sign up?',
            'other_phone' => '30. Unknown caller: their account phone number',
            'menu_more' => '31. Main menu, second page',
            'contact_menu' => '32. Contact details menu',
            'contact_email' => '33. Contact details: email',
            'contact_email_confirm' => '34. Contact details: read the email back',
            'contact_phone' => '35. Contact details: phone',
            'contact_phone_confirm' => '36. Contact details: read the phone back',
            'contact_second_phone' => '37. Contact details: second phone',
            'contact_newsletter' => '38. Contact details: newsletter',
            'card_menu' => '39. Cards: add or remove',
            'card_choose' => '40. Cards: which saved card',
            'card_change_confirm' => '40a. Cards: confirm which card is charged',
            'card_remove' => '40b. Cards: which card to remove',
            'card_zip' => '41. Add a card: billing ZIP',
            'signup_zip' => '42. Sign up: delivery ZIP',
            'signup_zip_unavailable' => '42a. Sign up: we do not deliver to that ZIP',
            'signup_zip_unavailable' => '42a. Sign up: zone has no plans (try another ZIP)',
            'signup_plan' => '43. Sign up: choose a plan',
            'signup_start' => '44. Sign up: choose the start week',
            'signup_name' => '45. Sign up: full name',
            'signup_name_confirm' => '45a. Sign up: read the name back',
            'signup_phone' => '46. Sign up: phone number',
            'signup_phone_confirm' => '46a. Sign up: confirm the phone number',
            'signup_email' => '47. Sign up: email (optional)',
            'signup_email_confirm' => '48. Sign up: read the email back',
            'signup_promo' => '49. Sign up: promo code',
            'signup_terms' => '50. Sign up: agree to the terms',
            'callback_name' => '51. Outside the area: take a name for a callback',
            'signup_confirm' => '51. Sign up: confirm the charge',
            'anything_else' => '52. Is there anything else?',
            'back' => '53. Back menu',
            'transfer' => '54. Transfer to office',
            'goodbye' => '55. Hang up / goodbye',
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

    /**
     * The words of a script key, or '' when there are none to say.
     *
     * A row with no text (or an empty WAV slot) and a key the install does not
     * have both used to be played as a blank <Say>: the caller heard nothing
     * and the screen went silent. A missing key still reads its own name, which
     * is a bug report, not silence, and is logged as such.
     * @param array<string,string> $vars
     */
    private function scriptText(string $key, string $lang, array $vars = []): string
    {
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        $entry = $this->scriptEntry($key, $lang);
        if ($entry === null || (string)($entry['type'] ?? '') === 'wav') {
            if ($entry === null) {
                $this->logger->warning($logFile, 'Prompt is missing from the scripts', [
                    'key' => $key,
                    'language' => $this->spokenLanguage($key, $lang),
                ]);
            }
            // Nothing to say: a missing key reads its own name (that is a bug
            // report, not silence) and a WAV row is spoken by the caller as a
            // <Play> instead.
            return $entry === null ? trim($this->renderText($key, $vars)) : '';
        }
        $text = trim($this->renderText((string)($entry['text'] ?? ''), $vars));
        if ($text !== '') {
            return $text;
        }
        // A translated row saved with no text is a mistake, not an instruction
        // to stop talking: English is understood better than a missing
        // sentence, and a missing one is noticed in this log.
        $en = $this->scripts[$key]['en'] ?? null;
        if (is_array($en) && (string)($en['type'] ?? '') !== 'wav') {
            $fallback = trim($this->renderText((string)($en['text'] ?? ''), $vars));
            if ($fallback !== '') {
                $this->logger->warning($logFile, 'Prompt is blank in this language: reading English', [
                    'key' => $key,
                    'language' => (string)$lang,
                ]);
                return $fallback;
            }
        }
        $this->logger->warning($logFile, 'Prompt is missing from the scripts', [
            'key' => $key,
            'language' => (string)$lang,
        ]);
        return trim($this->renderText($key, $vars));
    }

    /** @param array<string,string> $vars */
    private function renderText(string $template, array $vars): string
    {
        return FlowFormatter::renderText($template, $vars);
    }

    /** USD -> "dollars", ILS -> "shekels": what a person says out loud. */
    private function spokenCurrency(string $code): string
    {
        return FlowFormatter::spokenCurrency($code);
    }

    /** "4242" -> "4 2 4 2" */
    private function speakDigits(string $value): string
    {
        return FlowFormatter::speakDigits($value);
    }

    /**
     * The language a prompt is actually spoken in: the caller's, or English
     * when that prompt has no row for it. Without this, an untranslated line
     * would be read by the Yiddish voice and come out as noise.
     */
    private function spokenLanguage(string $key, string $lang): string
    {
        $entry = $this->scripts[$key] ?? null;
        if (!is_array($entry)) {
            return $lang;
        }
        if (isset($entry[$lang]) && is_array($entry[$lang])) {
            return $lang;
        }
        return isset($entry['en']) && is_array($entry['en']) ? 'en' : $lang;
    }

    /**
     * What a dictated field actually got: the words, or -- when the switch
     * transcribed nothing -- the letters keyed into it.
     * @param array<string,mixed> $state
     */
    private function fieldText(array $state, string $speech): string
    {
        $spoken = trim($speech);
        if ($spoken !== '') {
            return $spoken;
        }
        return $this->lettersFromKeys((string)($state['_digits'] ?? ''));
    }

    /**
     * The "none of it" answer typed on a keypad, for a field that is optional.
     *
     * The prompt says "press 0 for none": 0 alone is a decision, while 0 with
     * letters around it is a space ("david0klein"). Speech keeps its own words
     * ("skip", "no", "none"), handled where the field is.
     * @param array<string,mixed> $state
     */
    private function keysSayNone(array $state): bool
    {
        $digits = trim((string)($state['_digits'] ?? ''));
        return $digits !== '' && trim($digits, '01#') === '';
    }

    /**
     * The letters a multi-tap keypad can produce: the phone is the one kind of
     * "speaking" every switch understands, so a field with no speech can still
     * be filled in.
     * @return array<string,string>
     */
    private function keypadLetters(): array
    {
        return [
            '2' => 'abc', '3' => 'def', '4' => 'ghi', '5' => 'jkl',
            '6' => 'mno', '7' => 'pqrs', '8' => 'tuv', '9' => 'wxyz',
        ];
    }

    /**
     * Keyed letters into words. Key n is pressed 1-4 times for its letter
     * (7,7 = q; 7,7,7,7 = s), 0 separates words and 1 is a space. A digit with
     * no letter group (0, 1) only ever separates.
     */
    private function lettersFromKeys(string $digits): string
    {
        $groups = $this->keypadLetters();
        $out = '';
        // "#" separates two letters that live on the same key (m = 6,
        // o = 666: "6#666", or the two would run together as 6666 = o). The
        // trailing # that ends the field was already stripped by handle().
        foreach (explode('#', $digits) as $chunk) {
            $chunk = (string)preg_replace('/\D/', '', $chunk);
            $length = strlen($chunk);
            for ($i = 0; $i < $length; $i++) {
                $digit = $chunk[$i];
                if ($digit === '0' || $digit === '1') {
                    $out .= ' ';
                    continue;
                }
                if (!isset($groups[$digit])) {
                    continue;
                }
                $run = 1;
                while ($i + $run < $length && $chunk[$i + $run] === $digit) {
                    $run++;
                }
                $letters = $groups[$digit];
                $out .= $letters[min($run, strlen($letters)) - 1];
                $i += $run - 1;
            }
        }
        return trim((string)preg_replace('/\s+/', ' ', $out));
    }

    /**
     * Build a Say/Play verb for a script key.
     * @param array<string,string> $vars
     */
    private function say(string $key, string $lang, array $vars = []): string
    {
        $entry = $this->scriptEntry($key, $lang);
        $lang = $this->spokenLanguage($key, $lang);
        if ($entry === null) {
            // What the caller hears in this case is the key name itself, which
            // is how "card_choose_prompt_no_add" ends up being read out loud.
            $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Prompt is missing from the scripts', [
                'key' => $key,
                'language' => $lang,
            ]);
        }
        $type = (string)($entry['type'] ?? $this->config->get('audio.default_type', 'tts'));
        if ($type === 'wav') {
            $file = (string)($entry['file'] ?? '');
            if ($file !== '') {
                return $this->xml->play($this->xml->wavUrl($file));
            }
            // A WAV row whose file is missing or blank says nothing; a blank
            // <Play> is dead air, so fall through to the key's text if it has
            // one, and say nothing at all if it does not.
            $text = $this->scriptText($key, $lang, $vars);
            return $text === '' ? '' : $this->xml->say(
                $text,
                $this->config->ttsLanguageFor($lang),
                $this->config->voiceFor($lang)
            );
        }
        // A row saved with no text falls back to English, then to its key, so a
        // screen never plays a blank <Say>.
        $text = $this->scriptText($key, $lang, $vars);
        if ($text === '') {
            return '';
        }
        // Voice and language come from config only: the language row wins, and
        // an empty value there falls through to audio.tts_default_*.
        // Values left over in a script entry are ignored on purpose.
        return $this->xml->say(
            $text,
            $this->config->ttsLanguageFor($lang),
            $this->config->voiceFor($lang)
        );
    }

    /**
     * How long to wait after the last digit. Single-digit menus end the
     * moment one key is pressed; multi-digit entry (code, ZIP) waits for
     * the caller to finish typing.
     */
    private function digitEndTimeout(string $numDigits, string $step = ''): string
    {
        // The prompt's own setting first (the GUI), then the per-shape default.
        if ($step !== '') {
            $own = $this->config->prompts()->digitTimeout($step);
            if ($own !== '') {
                return $own;
            }
        }
        $isSingle = $numDigits !== '' && (int)$numDigits === 1;
        return (string)$this->config->get(
            $isSingle ? 'gather.digit_end_timeout_single' : 'gather.digit_end_timeout_multi',
            $isSingle ? '1' : '3'
        );
    }

    /**
     * The line a screen says when the answer is not understood.
     *
     * A prompt may name its own (the GUI's "error message": any scripts.json
     * key, TTS or WAV), and falls back to the shared `invalid_input` line when
     * it has none. The key named here is also the one guardInput() counts as a
     * rejection, so a custom error line still counts as a miss.
     */
    private function errorPrompt(string $defaultKey, string $lang, string $step = ''): string
    {
        $key = $step !== '' ? $this->config->prompts()->errorKey($step) : '';
        return $this->say($key !== '' ? $key : $defaultKey, $lang);
    }

    /**
     * A screen made of several script lines, spoken as one.
     *
     * A list of plans (header, one line per plan, the "press the number"
     * prompt) inside a single Gather is one thing said to the caller, not four:
     * a platform that plays the first verb of a Gather and treats the rest as
     * unreachable hears only the header, and the caller waits for a plan list
     * that never comes. Joining the lines into one Say also gives TTS the
     * whole sentence to phrase, instead of four clipped fragments.
     *
     * Lines keep their own language row, so a list with an untranslated item
     * still reads the item in English; a run of consecutive lines in the same
     * (effective) language becomes one Say, and a WAV row stays its own Play.
     *
     * @param list<array{key:string,vars:array<string,string>}> $lines
     */
    private function sayLines(array $lines, string $lang): string
    {
        $verbs = [];
        $run = '';
        $runLang = '';
        // <Say> requires its language; a run is only ever started with one.
        foreach ($lines as $line) {
            $key = (string)($line['key'] ?? '');
            $vars = (array)($line['vars'] ?? []);
            $entry = $this->scriptEntry($key, $lang);
            $spoken = $this->spokenLanguage($key, $lang);
            if ($entry !== null && (string)($entry['type'] ?? '') === 'wav' && !empty($entry['file'])) {
                // A recorded line cannot be merged into text: close the text
                // run and let the WAV play on its own.
                if ($run !== '') {
                    $verbs[] = $this->xml->say($run, $this->config->ttsLanguageFor($runLang), $this->config->voiceFor($runLang));
                    $run = '';
                }
                $verbs[] = $this->xml->play($this->xml->wavUrl((string)$entry['file']));
                continue;
            }
            $text = $this->scriptText($key, $lang, $vars);
            if ($text === '') {
                continue;
            }
            if ($spoken !== $runLang && $run !== '') {
                $verbs[] = $this->xml->say($run, $this->config->ttsLanguageFor($runLang), $this->config->voiceFor($runLang));
                $run = '';
            }
            $runLang = $spoken;
            // A space between lines: every script line already ends in its own
            // punctuation, so a sentence break is not added twice.
            $run = $run === '' ? $text : rtrim($run) . ' ' . $text;
        }
        if ($run !== '') {
            $verbs[] = $this->xml->say($run, $this->config->ttsLanguageFor($runLang), $this->config->voiceFor($runLang));
        }
        return implode('', $verbs);
    }

    /**
     * A list screen as one spoken sentence: header, one line per item, prompt.
     * @param list<array<string,mixed>> $items
     * @param array{header:string,item:string,named:string,prompt:string} $keys
     */
    private function listLines(array $items, array $keys, callable $vars, string $lang): string
    {
        $lines = [['key' => $keys['header'], 'vars' => []]];
        foreach (array_values($items) as $index => $item) {
            $itemVars = $vars($item, $index);
            $named = (string)($itemVars['label'] ?? '') !== '';
            $lines[] = ['key' => $named ? $keys['named'] : $keys['item'], 'vars' => $itemVars];
        }
        $lines[] = ['key' => $keys['prompt'], 'vars' => []];
        return $this->sayLines($lines, $lang);
    }

    /**
     * The start weeks as one spoken list: header, a line per week, the prompt.
     * @param list<array<string,mixed>> $weeks
     */
    private function startWeekLines(array $weeks, string $lang, string $headerKey = 'signup_start_header', string $promptKey = 'signup_start_prompt'): string
    {
        return $this->listLines($weeks, [
            'header' => $headerKey,
            'item' => 'add_start_item',
            'named' => 'add_start_item_named',
            'prompt' => $promptKey,
        ], function (array $week, int $index): array {
            return [
                'number' => (string)($index + 1),
                'date' => $this->fmtDate((string)($week['date'] ?? '')),
                'label' => (string)($week['label'] ?? ''),
            ];
        }, $lang);
    }

    /**
     * The cycles a zone sells, as one spoken list. Shared by signup and by
     * "add a subscription", so the two can never read the list differently.
     * @param list<array<string,mixed>> $plans
     */
    private function planLines(array $plans, string $headerKey, string $promptKey, string $lang): string
    {
        $lines = [['key' => $headerKey, 'vars' => []]];
        foreach (array_values($plans) as $index => $plan) {
            $lines[] = [
                'key' => $this->planItemVerb($plan, $index + 1, $lang),
                'vars' => $this->planVars($plan, $index + 1),
            ];
        }
        $lines[] = ['key' => $promptKey, 'vars' => []];
        return $this->sayLines($lines, $lang);
    }

    /**
     * @param array<string,string> $vars
     * @param array<string,string> $attrOverrides
     */
    private function gatherDtmf(string $step, string $numDigits, string $promptKey, string $lang, array $vars = [], array $extra = [], array $attrOverrides = []): string
    {
        $attrs = $this->gatherAttrs($step, $numDigits, $lang, $attrOverrides);
        return $this->xml->gather($this->xml->actionUrl($step, $extra), $attrs, $this->say($promptKey, $lang, $vars));
    }

    /**
     * The attributes every Gather of this flow is built with. A list screen
     * that says several lines and then gathers to a step reuses this, so it
     * can never drift from the single-prompt gathers beside it.
     * @param array<string,string> $attrOverrides
     * @return array<string,string>
     */
    private function gatherAttrs(string $step, string $numDigits, string $lang, array $attrOverrides = []): array
    {
        // A one-key gather is a menu, and menus also listen for words. Anything
        // longer (a code, a ZIP, a card number) stays keypad-only: speech is
        // never turned into digits for those.
        $isMenu = (int)$numDigits === 1;
        if ($isMenu) {
            $numDigits = (string)$this->config->get('gather.menu_num_digits', '1');
        }
        // A dictated field (a name, a street, an email) keeps the microphone and
        // the keypad open even when it is asked through gatherDtmf; anything
        // else that is not a menu (a code, a ZIP, a card) stays keypad-only.
        $input = $isMenu
            ? $this->menuInput()
            : (in_array($step, self::DICTATED_STEPS, true) ? $this->speechInput() : 'dtmf');
        // A prompt the operator has configured wins over all of the above: the
        // GUI is where "this screen listens for words", "this one only takes
        // keys" and the digit timeout are actually decided.
        $prompts = $this->config->prompts();
        $configuredInput = $prompts->input($step);
        if ($configuredInput !== '') {
            $input = $configuredInput;
        }
        $attrs = [
            'numDigits' => $numDigits,
            'input' => $input,
            'timeout' => (string)$this->config->get('gather.default_timeout', '3'),
            'digitEndTimeout' => $this->digitEndTimeout($numDigits, $step),
        ];
        if (str_contains($input, 'speech')) {
            $attrs = array_merge($attrs, $this->speechAttrs($lang));
        }
        $attrs = array_merge($attrs, $attrOverrides);
        // NetSapiens stops listening after 8 seconds whatever the prompt asks
        // for, so a longer value is never honoured -- cap it here rather than
        // send a number the switch ignores.
        $maxTimeout = (int)$this->config->get('gather.max_timeout', 8);
        if ($maxTimeout > 0 && (int)($attrs['timeout'] ?? 0) > $maxTimeout) {
            $attrs['timeout'] = (string)$maxTimeout;
        }
        // The terms and the charge confirmation must be heard before they are
        // answered: a key pressed against the text is a key that was not
        // listened to.
        $noBargeIn = $this->config->get('gather.no_barge_in', []);
        if (is_array($noBargeIn) && in_array($step, array_map('strval', $noBargeIn), true)) {
            $attrs['bargein'] = 'false';
        }
        return $attrs;
    }

    /**
     * What this call's one-key gathers announce. `dtmf` is the safe answer and
     * the default: a NetSapiens build with no Voice Services can accept
     * `input="dtmf speech"` and then hand back neither digits nor speech, which
     * on a live line looks exactly like a caller who presses nothing. A call
     * that hits that is pinned to `dtmf` for the rest of its life (guardInput).
     */
    /**
     * What a dictated field listens for: the recogniser and the keypad.
     *
     * speech-only is only safe on a line whose ASR is proven to transcribe. With
     * no Voice Services the switch accepts input="speech" and delivers neither
     * speech nor digits, which on a live line is a caller talking into silence
     * and then being handed over. gather.speech_input widens or narrows it.
     */
    private function speechInput(): string
    {
        $value = trim((string)$this->config->get('gather.speech_input', 'speech dtmf'));
        return $value !== '' ? $value : 'speech dtmf';
    }

    private function menuInput(): string
    {
        // A call that failed on a speech menu is pinned to the keypad, and a
        // call whose caller was heard speaking is widened to both: whichever
        // the call has learned, it outranks the install's default.
        if (in_array($this->menuInputCall, ['dtmf', 'dtmf speech'], true)) {
            return $this->menuInputCall;
        }
        return (string)$this->config->get('gather.menu_input', 'dtmf');
    }

    /**
     * The code gather is more forgiving than a menu: callers type slowly, and
     * a short pause must not cut the code in half. (flow.code_gather_timeout /
     * flow.code_digit_end_timeout; a partial entry is completed on the next
     * gather, see stepEnterCode.)
     * @param array<string,string> $vars
     */
    private function gatherCode(string $numDigits, string $promptKey, string $lang, array $vars = []): string
    {
        return $this->gatherDtmf('enter_code', $numDigits, $promptKey, $lang, $vars, [], [
            'timeout' => (string)$this->config->get('flow.code_gather_timeout', '8'),
            'digitEndTimeout' => (string)$this->config->get('flow.code_digit_end_timeout', '6'),
        ]);
    }

    /**
     * Phone number gather: give callers enough time to type all 10 digits
     * without being cut off mid-number.
     */
    private function gatherPhone(string $promptKey, string $lang, string $numDigits = '10'): string
    {
        return $this->gatherDtmf('other_phone', $numDigits, $promptKey, $lang, [], [], [
            'timeout' => '10',
            'digitEndTimeout' => '6',
        ]);
    }

    /**
     * The recogniser attributes for a language. Shared by free-text gathers
     * and by menus, so a spoken menu answer is recognised the same way a
     * dictated street is.
     * @return array<string,string>
     */
    private function speechAttrs(string $lang): array
    {
        $langInfo = $this->config->languageByKey($lang);
        $attrs = [
            'language' => (string)($langInfo['speech_language'] ?? 'en-US'),
        ];
        $model = (string)$this->config->get('gather.speech_model', '');
        if ($model !== '') {
            $attrs['model'] = $model;
        }
        $attrs['smartFormat'] = (string)$this->config->get('gather.speech_smart_format', 'yes');
        $attrs['numerals'] = (string)$this->config->get('gather.speech_numerals', 'yes');
        return $attrs;
    }

    /** @param array<string,string> $vars */
    private function gatherSpeech(string $step, string $promptKey, string $lang, array $vars = []): string
    {
        // Keypad as well as voice, always: on a switch whose Voice Services is
        // not transcribing, input="speech" hands back nothing at all (the live
        // line logged has_speech:false and digits_len:0 twice while the caller
        // was talking), and a name is the one field a caller can type.
        $attrs = $this->gatherAttrs($step, '', $lang, [
            'input' => $this->speechInput(),
            'timeout' => (string)$this->config->get('gather.default_timeout', '3'),
        ]);
        // No hint line is added here. "Please speak after the beep" is a line
        // an operator switches on when their switch really plays a beep
        // (gather.speak_after_beep); adding it unasked made every dictated
        // screen promise something the line did not do.
        $lines = [['key' => $promptKey, 'vars' => $vars]];
        return $this->xml->gather($this->xml->actionUrl($step), $attrs, $this->sayLines($lines, $lang));
    }

    // -- Spoken options ----------------------------------------------------

    /** Steps whose answer can be spoken as well as keyed. */
    private const DICTATED_STEPS = [
        'signup_name', 'addr_line1', 'addr_line2', 'addr_city', 'addr_state',
        'signup_email', 'signup_promo', 'contact_email', 'callback_name',
        'verify_email', 'after_hours_message', 'after_hours_callback',
    ];

    /** Steps whose answer is dictated/typed text, never a menu choice. */
    private const TEXT_STEPS = [
        'addr_line1', 'addr_line2', 'addr_city', 'addr_state', 'addr_zip',
        'add_zip', 'signup_zip', 'signup_start', 'signup_plan', 'other_phone',
        'enter_code', 'contact_email', 'contact_phone', 'contact_second_phone',
        'signup_name', 'signup_phone', 'signup_promo', 'card_number',
        'card_expiry', 'card_cvv', 'card_zip',
    ];

    /** "Change My Address." -> "change my address" */
    private function normaliseSpeech(string $speech): string
    {
        return SpeechHelper::normaliseSpeech($speech);
    }

    /**
     * Did the caller ask to hear that again? Star on the keypad, or a phrase
     * from `choices.repeat` (an operator can add Yiddish/Hebrew ones). Checked
     * before any menu mapping, because it is not an answer to the question.
     */
    private function wantsRepeat(string $digits, string $speech): bool
    {
        if (trim($digits) === '*') {
            return true;
        }
        $text = $this->normaliseSpeech($speech);
        if ($text === '') {
            return false;
        }
        $phrases = $this->config->get('choices.repeat', [
            'repeat', 'again', 'say that again', 'say it again', 'come again',
            'once more', 'pardon', 'what did you say',
        ]);
        // Whole utterance only: "renew it again" is an answer to the menu, "again"
        // on its own is a request to hear the question once more.
        foreach ((array)$phrases as $phrase) {
            if ($text === $this->normaliseSpeech((string)$phrase)) {
                return true;
            }
        }
        return false;
    }

    /** Whole-word (or whole-phrase) match, so "card" never matches "cardigan". */
    private function saidPhrase(string $text, string $phrase): bool
    {
        return SpeechHelper::saidPhrase($text, $phrase);
    }

    /**
     * What a spoken answer means on this screen. '' means "not understood",
     * and so does a sentence that matches two different options: the IVR never
     * guesses which one the caller meant.
     */
    private function spokenChoice(string $step, string $speech): string
    {
        $text = $this->normaliseSpeech($speech);
        if ($text === '') {
            return '';
        }
        $hits = [];
        $add = static function (array &$hits, string $digit, string $text, callable $said, array $words): void {
            foreach ($words as $word) {
                if ($said($text, (string)$word)) {
                    $hits[$digit] = true;
                }
            }
        };
        $map = $this->config->get('choices.' . $step, []);
        if (is_array($map)) {
            foreach ($map as $digit => $words) {
                $add($hits, (string)$digit, $text, [$this, 'saidPhrase'], is_array($words) ? $words : [$words]);
            }
        }
        // Words only said after nothing else matched, so a menu that numbers
        // its options can never be hijacked by them.
        if ($hits === []) {
            $numbers = $this->config->get('choices.number_words', []);
            if (is_array($numbers)) {
                foreach ($numbers as $digit => $words) {
                    $add($hits, (string)$digit, $text, [$this, 'saidPhrase'], is_array($words) ? $words : [$words]);
                }
            }
        }
        if ($hits === []) {
            $office = $this->config->get('choices.office', []);
            $add($hits, '0', $text, [$this, 'saidPhrase'], is_array($office) ? $office : []);
        }
        if ($hits === [] && in_array($step, $this->mainMenuSteps(), true)) {
            $main = $this->config->get('choices.main', []);
            $add($hits, '9', $text, [$this, 'saidPhrase'], is_array($main) ? $main : []);
        }
        if (count($hits) !== 1) {
            return '';
        }
        return (string)array_key_first($hits);
    }

    /** @return list<string> */
    private function mainMenuSteps(): array
    {
        return ['main_menu', 'menu_more', 'anything_else', 'sub_action', 'contact_menu', 'card_menu'];
    }

    /**
     * A spoken answer becomes the key the step already understands, so every
     * existing screen takes words as well as digits without being rewritten.
     */
    private function menuChoice(string $step, string $digits, string $speech): string
    {
        $digits = trim($digits);
        if ($digits !== '') {
            return $digits;
        }
        if (trim($speech) === '' || in_array($step, self::TEXT_STEPS, true)) {
            return $digits;
        }
        return $this->spokenChoice($step, $speech);
    }

    // -- Formatting helpers ----------------------------------------------

    private function fmtDate(string $date): string
    {
        return FlowFormatter::fmtDate($date);
    }

    private function fmtMoney(mixed $amount): string
    {
        return FlowFormatter::fmtMoney($amount);
    }

    private function fmtAddress(array $delivery): string
    {
        return FlowFormatter::fmtAddress($delivery);
    }

    // -- Terminal actions --------------------------------------------------

    /** @param array<string,mixed> $state */
    /**
     * When the office is open, said the way a person would say it: the
     * operator's own wording when they set office.hours_text, otherwise the
     * configured window ("9 to 5"). Never an empty gap in the sentence.
     */
    private function officeHoursPhrase(): string
    {
        $text = trim((string)$this->config->get('office.hours_text', ''));
        if ($text !== '') {
            return $text;
        }
        $start = trim((string)$this->config->get('office.hours_start', ''));
        $end = trim((string)$this->config->get('office.hours_end', ''));
        if ($start === '' || $end === '') {
            return 'during business hours';
        }
        $pretty = static function (string $hhmm): string {
            $parts = explode(':', $hhmm);
            $hour = (int)($parts[0] ?? 0);
            $minutes = (string)($parts[1] ?? '00');
            $suffix = $hour >= 12 ? 'PM' : 'AM';
            $hour12 = $hour % 12 === 0 ? 12 : $hour % 12;
            return $minutes === '00' ? $hour12 . ' ' . $suffix : $hour12 . ':' . $minutes . ' ' . $suffix;
        };
        $days = array_values(array_filter(array_map('intval', (array)$this->config->get('office.hours_days', [])),
            static fn(int $d): bool => $d >= 1 && $d <= 7));
        $names = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
        $dayText = '';
        if ($days !== [] && count($days) < 7) {
            $dayText = ' ' . $names[min($days)] . ' to ' . $names[max($days)] . ',';
        }
        return trim($dayText . ' ' . $pretty($start) . ' to ' . $pretty($end));
    }

    /**
     * Is the office open right now?  Always true unless hours_start AND
     * hours_end are set: an install that never configured its hours keeps
     * forwarding as it always did. The check is in the office timezone, so a
     * host in UTC and a caller in Brooklyn agree on when "6 o'clock" is.
     */
    /**
     * The office clock.
     *
     * `office.assume_now` pins it ("2026-12-07 03:00") so the after-hours
     * branch can be exercised on purpose: setting it is also how the office
     * checks what a caller hears at 3am without waiting until 3am. Unset, it
     * is the real local time in office.timezone.
     */
    private function clock(): \DateTimeImmutable
    {
        $zone = trim((string)$this->config->get('office.timezone', ''));
        $tz = null;
        if ($zone !== '') {
            try {
                $tz = new \DateTimeZone($zone);
            } catch (\Throwable) {
                $tz = null;
            }
        }
        $fixed = trim((string)$this->config->get('office.assume_now', ''));
        if ($fixed !== '') {
            try {
                return new \DateTimeImmutable($fixed, $tz);
            } catch (\Throwable) {
                // A typo in a test setting must never cost a caller a person.
            }
        }
        return new \DateTimeImmutable('now', $tz);
    }

    private function officeOpen(?\DateTimeImmutable $now = null): bool
    {
        if ($now === null) {
            $now = $this->clock();
        }
        $start = trim((string)$this->config->get('office.hours_start', ''));
        $end = trim((string)$this->config->get('office.hours_end', ''));
        if ($start === '' || $end === '') {
            return true;
        }
        $clock = $now;
        $today = (int)$clock->format('N'); // 1 = Monday
        $days = array_map('intval', (array)$this->config->get('office.hours_days', []));
        $days = array_values(array_filter($days, static fn(int $d): bool => $d >= 1 && $d <= 7));
        if ($days !== [] && !in_array($today, $days, true)) {
            return false;
        }
        $toMinutes = static function (string $hhmm): ?int {
            if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($hhmm), $m)) {
                return null;
            }
            return ((int)$m[1]) * 60 + (int)$m[2];
        };
        $from = $toMinutes($start);
        $to = $toMinutes($end);
        if ($from === null || $to === null) {
            return true; // unreadable hours: stay open rather than strand a call
        }
        $minute = ((int)$clock->format('G')) * 60 + (int)$clock->format('i');
        if ($to >= $from) {
            return $minute >= $from && $minute < $to; // same-day window
        }
        // Overnight window (22:00-06:00): open from `start` to midnight, and
        // from midnight to `end` on the day the window was opened.
        return $minute >= $from || $minute < $to;
    }

    private function transfer(array $state, string $key, string $reason = '', bool $ignoreHours = false, string $leadKey = ''): string
    {
        $lang = (string)($state['language'] ?? $this->config->defaultLanguageKey());
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        // Outside office hours a transfer rings a phone nobody is sitting at.
        // Offer the caller a message or a callback instead — but only when the
        // install has actually told us its hours.
        if (!$ignoreHours && $this->config->get('office.after_hours.enabled', true) && !$this->officeOpen()) {
            return $this->afterHours($state, $key, $reason);
        }
        $verbs = [];
        if ($leadKey !== '') {
            // The reason for the hand-over, in the caller's own language, said
            // before the office line rather than instead of it.
            $verbs[] = $this->say($leadKey, $lang);
        }
        $verbs[] = $this->officeTransferVerb($lang);
        $number = trim((string)$this->config->get('flow.transfer_number', ''));
        // A hand-over used to leave no trace at all: the caller who needed a
        // person and the caller who pressed a wrong key twice looked identical
        // in the log, and an install with no transfer number said "please hold"
        // and hung up on them. Both are recorded here, once, for every path.
        $this->logger->info($logFile, 'Transferred to the office', [
            'step' => (string)($state['step'] ?? ''),
            'reason' => $reason !== '' ? $reason : 'hand-over',
            'ani' => (string)($state['ani'] ?? ''),
            'has_transfer_number' => $number !== '',
        ]);
        if ($number !== '') {
            $verbs[] = $this->xml->forward($number);
        } else {
            $this->alerts->notify(
                'Transfer wanted but flow.transfer_number is empty: the caller was hung up on',
                [
                    'step' => (string)($state['step'] ?? ''),
                    'reason' => $reason !== '' ? $reason : 'hand-over',
                    'ani' => (string)($state['ani'] ?? ''),
                    'fix' => 'set flow.transfer_number in config/config.php',
                ],
                'error'
            );
            $verbs[] = $this->xml->hangup();
        }
        // State is closed and removed centrally in handle() as soon as the
        // response contains <Forward> or <Hangup>.
        return $this->respond($verbs);
    }

    /**
     * "I will transfer you to our office." — with the opening hours when the
     * operator has set office.hours_text, so a caller who is sent to a person
     * knows when that person answers.
     */
    private function officeTransferVerb(string $lang): string
    {
        $hours = trim((string)$this->config->get('office.hours_text', ''));
        if ($hours !== '' && $this->scriptEntry('transfer_to_office_hours', $lang) !== null) {
            return $this->say('transfer_to_office_hours', $lang, ['hours' => $hours]);
        }
        return $this->say('transfer_to_office', $lang);
    }

    /** @param array<string,mixed> $state */
    private function goodbye(array $state, string $key): string
    {
        $lang = (string)($state['language'] ?? $this->config->defaultLanguageKey());
        $verbs = [$this->say('goodbye', $lang), $this->xml->hangup()];
        // State is closed and removed centrally in handle().
        return $this->respond($verbs);
    }

    /**
     * Where a prompt sends the caller when its tries run out.
     *
     * '' means "not configured here": the caller gets the built-in hand-over,
     * which is what every screen did before the GUI existed. A configured
     * route is honoured literally — the office, a goodbye, or a named screen —
     * because that is the whole point of setting it per prompt.
     *
     * @param array<string,mixed> $state
     */
    private function failureRoute(array $state, string $key, string $step, string $route, int $misses): ?string
    {
        if ($route === '') {
            return null;
        }
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        if ($route === 'office') {
            return $this->transfer($state, $key, 'no input for ' . $misses . ' prompt(s) at ' . $step,
                false, 'trouble_hearing_transfer');
        }
        if ($route === 'hangup' || $route === 'goodbye') {
            return $this->goodbye($state, $key);
        }
        // A screen. Forget the miss count so the screen it lands on is not
        // already one attempt down, and say where the caller is going.
        $state['input_misses'] = 0;
        $state['miss_step'] = '';
        $state['step'] = $route;
        $this->state->save($key, $state);
        $this->logger->info($logFile, 'Sent back to a screen after no input', [
            'from' => $step,
            'to' => $route,
            'misses' => $misses,
        ]);
        // A greeting for the screen we are returning to, then the screen
        // itself: the caller asked for nothing but is being moved anyway.
        return $this->replayStep($state, $route, $key);
    }

    /**
     * Run a screen again without input, for a route that lands on a menu.
     * Only the menu screens this feature targets are listed: anything else is
     * left to the next request, which is the saved step anyway.
     *
     * @param array<string,mixed> $state
     */
    private function replayStep(array $state, string $step, string $key): string
    {
        return match ($step) {
            'main_menu' => $this->stepMainMenu($state, '', $key),
            'menu_more' => $this->stepMenuMore($state, '', $key),
            'back' => $this->stepBack($state, '', $key),
            'contact_menu' => $this->stepContactMenu($state, '', $key),
            'sub_select' => $this->stepSubSelect($state, '', $key),
            'auto_menu' => $this->stepAutoMenu($state, '', $key),
            default => $this->stepMainMenu($state, '', $key),
        };
    }

    /**
     * The caller hung up. Nothing is said (there is nobody listening), but the
     * session is closed and, if a charge was still in the air, the office gets
     * a line it can act on instead of a half-finished order nobody knows about.
     */
    private function disconnect(string $key): string
    {
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        $state = $this->state->load($key) ?? [];
        if ($state === []) {
            return $this->respond([$this->xml->hangup()]);
        }
        $record = is_array($state['charge_in_flight'] ?? null) ? $state['charge_in_flight'] : [];
        if ($record !== []) {
            $this->resolveDroppedCharge($state, $record);
        }
        if ((bool)$this->config->get('flow.close_session_on_hangup', true)) {
            $this->closeSession($state);
        }
        $this->state->delete($key);
        return $this->respond([$this->xml->hangup()]);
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

        // Some switches post a final event when the caller hangs up. It is the
        // only chance to close the session and to flag a call that dropped
        // while a charge was in the air — before the state file is swept.
        $event = strtolower(trim((string)($params['Event'] ?? $params['CallState'] ?? '')));
        if (in_array($event, ['hangup', 'disconnect', 'disconnected', 'call ended', 'call_ended', 'terminated', 'bye'], true)) {
            return $this->disconnect($key);
        }

        $state = $this->state->load($key) ?? [];
        $state['_key'] = $key;
        // A wall-clock start, so a caller looping between the two menu pages
        // (which resets the per-screen miss counter) cannot hold the line for
        // longer than a person would keep talking to them.
        if (!isset($state['call_started'])) {
            $state['call_started'] = time();
            // Saved now, or a step that ends the call (a hand-over, a hang-up)
            // would delete the file before the start time ever reached it and
            // the next call would inherit a fresh budget.
            $this->state->save($key, $state);
        }
        $state['language'] = (string)($state['language'] ?? $this->config->defaultLanguageKey());
        if (!empty($params['NmsAni'])) {
            $state['ani'] = (string)$params['NmsAni'];
        }
        // A call that has already been put back on the keypad stays there.
        $this->menuInputCall = (string)($state['menu_input'] ?? '');

        // Every digit screen says "then press pound", so a caller who does
        // exactly that must not have `123456#` rejected as invalid input. The
        // trailing terminator is stripped once, here, for every step; a bare
        // "*" is kept because it means "repeat" and is handled below.
        $digits = (string)($params['Digits'] ?? '');
        if (trim($digits) !== '*') {
            $digits = rtrim($digits, "# \t\n\r");
        }
        $speech = (string)($params['SpeechResult'] ?? '');
        $lang = (string)$state['language'];
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');

        // The saved state alone decides which step runs. The `step` parameter
        // is only a label in the action URL we handed out: trusting it would
        // let anyone who can reach the responder jump straight to a step such
        // as renew_confirm (and a stale/duplicated URL could re-run an old
        // screen). A call with no state starts at the language menu.
        $step = (string)($state['step'] ?? '');
        if ($step === '') {
            $step = 'language';
        }
        $given = trim((string)($params['step'] ?? ''));
        if ($given !== '' && $given !== $step) {
            $this->logger->warning($logFile, 'step parameter ignored', [
                'given_step' => substr($given, 0, 32),
                'state_step' => $step,
            ]);
        }

        // "Press star to hear that again" — a global key, not a menu option, so
        // it works on every screen including the ones with no free digit. The
        // last prompt is replayed verbatim, which means no step runs twice: no
        // second SMS, no second quote, no second charge.
        //
        // At the code screen star means "send it again", not "say that again":
        // the prompt there says so, and a caller whose SMS never arrived must
        // not have to guess a wrong code first to be offered a new one.
        $codeScreen = in_array($step, ['enter_code', 'code_retry'], true);
        if ($codeScreen && (trim($digits) === '*' || $this->wantsRepeat('', $speech))) {
            $this->logger->info($logFile, 'New code asked for with star', ['step' => $step]);
            return $this->resendCode($state, $key);
        }
        if ($this->wantsRepeat($digits, $speech)) {
            // A repeat replays the prompt that was heard, never a previous
            // replay: `replayable_prompt` is only written for a real prompt, so
            // "press star twice" cannot erode the screen down to an old answer.
            $replay = (string)($state['replayable_prompt'] ?? $state['last_prompt'] ?? '');
            // The cap is per screen: a caller who leans on the key at the menu
            // should still be able to repeat the code prompt later.
            $repeats = (string)($state['repeat_step'] ?? '') === $step ? (int)($state['repeat_count'] ?? 0) : 0;
            if ($replay !== '' && $repeats < 8) {
                $state['repeat_count'] = $repeats + 1;
                $state['repeat_step'] = $step;
                $this->isReplay = true;
                $this->state->save($key, $state);
                $this->logger->info($logFile, 'Prompt repeated for the caller', [
                    'step' => $step,
                    'repeat' => $repeats + 1,
                ]);
                return $replay;
            }
            // Nothing to repeat yet, or the caller has heard it enough times:
            // ask the caller to choose a way forward instead of silently
            // re-asking a screen they cannot get through.
            if ($replay !== '' && $repeats >= 8) {
                $this->logger->warning($logFile, 'Repeat limit reached', ['step' => $step]);
                return $this->blockedResponse($state, $key, 'repeat_limit_reached');
            }
            $digits = '';
            $speech = '';
        }

        // A menu takes a press or a word. Resolved once, here, so every step
        // sees the same kind of answer.
        $digits = $this->menuChoice($step, $digits, $speech);
        // A step that normally reads speech also gets the keys that arrived,
        // so a field can be spelled on a keypad when the switch transcribes
        // nothing. Never overrides speech: words win.
        $state['_digits'] = $digits;

        $this->logger->info($logFile, 'IVR step', [
            'step' => $step,
            'ani' => $state['ani'] ?? '',
            'digits_len' => strlen($digits),
            'has_speech' => $speech !== '',
            'language' => $lang,
            'menu_input' => $this->menuInput(),
        ]);

        $xml = match ($step) {
            'language' => $this->stepLanguage($state, $digits, $key),
            'lookup' => $this->stepLookup($state, $key),
            'verify_email' => $this->stepVerifyEmail($state, $speech, $key),
            'verify_email_confirm' => $this->stepVerifyEmailConfirm($state, $digits, $key),
            'enter_code' => $this->stepEnterCode($state, $digits, $key),
            'code_retry' => $this->stepCodeRetry($state, $digits, $key),
            'verify_retry' => $this->stepVerifyRetry($state, $digits, $key),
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
            'add_zip' => $this->stepAddZip($state, $digits, $key),
            'add_plan' => $this->stepAddPlan($state, $digits, $key),
            'add_card' => $this->stepAddCard($state, $digits, $key),
            'add_start' => $this->stepAddStart($state, $digits, $key),
            'add_confirm' => $this->stepAddConfirm($state, $digits, $key),
            'card_offer' => $this->stepCardOffer($state, $digits, $key),
            'card_number' => $this->stepCardNumber($state, $digits, $key),
            'card_expiry' => $this->stepCardExpiry($state, $digits, $key),
            'card_cvv' => $this->stepCardCvv($state, $digits, $key),
            'card_zip' => $this->stepCardZip($state, $digits, $key),
            'card_choose' => $this->stepCardChoose($state, $digits, $key),
            'card_change_confirm' => $this->stepCardChangeConfirm($state, $digits, $key),
            'card_remove' => $this->stepCardRemove($state, $digits, $key),
            'send_code' => $this->stepSendCode($state, $key),
            'delivery_issue' => $this->stepDeliveryIssue($state, $digits, $key),
            'after_hours' => $this->stepAfterHours($state, $digits, $key),
            // Speech steps: the message is the caller's words, the callback
            // number is a spoken number.
            'after_hours_message' => $this->stepAfterHoursMessage($state, $speech, $key),
            'after_hours_callback' => $this->stepAfterHoursCallback($state, $speech, $key),
            'after_hours_callback_confirm' => $this->stepAfterHoursCallbackConfirm($state, $digits, $key),
            'not_customer' => $this->stepNotCustomer($state, $digits, $key),
            'other_phone' => $this->stepOtherPhone($state, $digits, $key),
            'menu_more' => $this->stepMenuMore($state, $digits, $key),
            'contact_menu' => $this->stepContactMenu($state, $digits, $key),
            'contact_email' => $this->stepContactEmail($state, $speech, $key),
            'contact_email_confirm' => $this->stepContactEmailConfirm($state, $digits, $key),
            'contact_phone' => $this->stepContactPhone($state, $digits, $key),
            'contact_phone_confirm' => $this->stepContactPhoneConfirm($state, $digits, $key),
            'contact_second_phone' => $this->stepContactSecondPhone($state, $digits, $key),
            'contact_newsletter' => $this->stepContactNewsletter($state, $digits, $key),
            'signup_zip' => $this->stepSignupZip($state, $digits, $key),
            'signup_zip_unavailable' => $this->stepSignupZipUnavailable($state, $digits, $key),
            'signup_plan' => $this->stepSignupPlan($state, $digits, $key),
            'signup_start' => $this->stepSignupStart($state, $digits, $key),
            'signup_name' => $this->stepSignupName($state, $speech, $key),
            'signup_name_confirm' => $this->stepSignupNameConfirm($state, $digits, $key),
            'signup_phone' => $this->stepSignupPhone($state, $digits, $key),
            'signup_phone_confirm' => $this->stepSignupPhoneConfirm($state, $digits, $key),
            'signup_email' => $this->stepSignupEmail($state, $speech, $key),
            'signup_email_confirm' => $this->stepSignupEmailConfirm($state, $digits, $key),
            'signup_promo' => $this->stepSignupPromo($state, $speech, $key),
            'signup_terms' => $this->stepSignupTerms($state, $digits, $key),
            'callback_name' => $this->stepCallbackName($state, $speech, $key),
            'signup_confirm' => $this->stepSignupConfirm($state, $digits, $key),
            'anything_else' => $this->stepBack($state, $digits, $key),
            'back' => $this->stepBack($state, $digits, $key),
            'transfer' => $this->transfer($state, $key),
            'goodbye' => $this->goodbye($state, $key),
            default => $this->stepLanguage($state, '', $key),
        };

        // Silence or a rejected key must not loop forever (and must not keep
        // buying TTS). Bounded here, once, for every step.
        $xml = $this->guardInput($xml, $step, $lang, $key, $digits, $speech, $this->isReplay);

        // Any response that hangs up or forwards the caller ends this call:
        // close the Dee Voch session and drop the state file now, instead of
        // leaving a live token on disk until the TTL expires.
        if (str_contains($xml, '<Hangup') || str_contains($xml, '<Forward')) {
            $this->closeSession($state);
            $this->state->delete($key);
        } elseif ($this->chargeTouched) {
            // The charge was answered in this request and the response that
            // says so is on its way out: the record's job is done. Only a
            // charge that never got this far is left for disconnect() to
            // resolve (and to alert about).
            $this->clearChargeIfAnswered($key);
            $this->chargeTouched = false;
        }

        return $xml;
    }

    /**
     * Bound the "same question, over and over" loops. A screen that asks the
     * same thing again after silence, or after saying the input was not
     * understood / not found, counts as a miss; anything that moves the caller
     * on (a partial code, a menu hop) resets the counter. A cap on prompts per
     * call backstops any step this rule would miss, so a call left off the hook
     * cannot keep paying for prompts.
     */
    private function guardInput(string $xml, string $step, string $lang, string $key, string $digits, string $speech, bool $isReplay = false): string
    {
        if (str_contains($xml, '<Forward') || str_contains($xml, '<Hangup')) {
            return $xml; // terminal: handle() closes the call
        }
        // Digits are part of a step name (addr_line1, addr_line2): matching
        // only [A-Za-z_] would read "addr_line1" as "addr_line", overwrite the
        // saved step with a step that does not exist, and restart the call.
        if (preg_match('/action="[^"]*[?&]step=([A-Za-z_][A-Za-z0-9_]*)/', $xml, $m) !== 1) {
            return $xml; // no gather, nothing repeats
        }
        $stored = $this->state->load($key);
        if ($stored === null) {
            return $xml;
        }
        $silent = trim($digits) === '' && trim($speech) === '';

        // A menu that offered both keypad and speech and got neither is not
        // evidence that the caller is asleep: some NetSapiens builds accept
        // input="dtmf speech" and then deliver nothing at all, so a caller
        // pressing 1 hears the menu again and the call dies at the first
        // screen. Ask the same screen once more keypad-only, pin the rest of
        // the call to the keypad, and do not count this attempt as a miss.
        // Only from the second prompt on: the opening request of every call
        // arrives with no input at all, which is not the caller failing to
        // answer a question they were never asked.
        $promptsBefore = (int)($stored['prompt_count'] ?? 0);
        // Either order: menus send "dtmf speech", the dictated screens send
        // "speech dtmf". Only matching the menus left a caller on a name screen
        // pressing keys into a gather that had already proven it heard nothing.
        if ($silent && $promptsBefore >= 1
            && preg_match('/<Gather[^>]*input="(dtmf speech|speech dtmf)"[^>]*>/', $xml, $gm) === 1) {
            $xml = str_replace($gm[0], str_replace('input="' . $gm[1] . '"', 'input="dtmf"', $gm[0]), $xml);
            $stored['last_prompt'] = $xml;
            $stored['menu_input'] = 'dtmf';
            $stored['input_misses'] = 0;
            $stored['miss_step'] = $step;
            $stored['prompt_count'] = (int)($stored['prompt_count'] ?? 0) + 1;
            $this->state->save($key, $stored);
            $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'No input from a speech menu: keypad only for this call', [
                'step' => $step,
                'menu_input' => (string)$gm[1] . ' -> dtmf',
            ]);
            return $xml;
        }
        $rejected = false;
        // Anything a screen says by way of "that was not an answer" is a miss:
        // a word that matched nothing, a code that was not entered, a card the
        // API refused. Silence is counted separately above.
        $rejectedKeys = [
            'invalid_input',
            'subscription_not_found',
            'address_zip_unknown',
            'wrong_code',
            'didnt_catch',
            'enter_code_missing',
            'card_entry_failed',
            'verification_retry',
        ];
        // A prompt with its own error line counts the same as the shared one:
        // the caller was told the answer was wrong, so this is a miss however
        // the sentence was worded.
        $ownError = $this->config->prompts()->errorKey($step);
        if ($ownError !== '') {
            $rejectedKeys[] = $ownError;
        }
        foreach ($rejectedKeys as $promptKey) {
            if (str_contains($xml, $this->say($promptKey, $lang))) {
                $rejected = true;
                break;
            }
        }
        $nextStep = $m[1];
        if ((string)($stored['step'] ?? '') !== $nextStep) {
            // The saved step decides what runs next, so a step that gathers
            // somewhere it did not save would strand the caller on the previous
            // screen. The target we actually emitted wins, and the gap is
            // logged: it means a step is missing its save().
            $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Gather step was not saved', [
                'saved_step' => (string)($stored['step'] ?? ''),
                'gather_step' => $nextStep,
            ]);
            $stored['step'] = $nextStep;
        }
        // Misses are counted per screen: moving to another step (even one that
        // does not gather, such as lookup) starts the count again, and any
        // answer that is not silence or a rejection resets it.
        $carried = (string)($stored['miss_step'] ?? '') === $step ? (int)($stored['input_misses'] ?? 0) : 0;
        $promptCount = (int)($stored['prompt_count'] ?? 0) + 1;
        // The first prompt of a call is not a miss: the caller has not had a
        // chance to answer yet (the opening request arrives with no input).
        $misses = ($silent || $rejected) && $promptsBefore >= 1 ? $carried + 1 : 0;
        // A prompt may set its own patience (the GUI's "number of tries"), and
        // where a call goes when that patience runs out. Both override the
        // global flow.max_input_misses and the office transfer below.
        $prompts = $this->config->prompts();
        $ownTries = $prompts->tries($step);
        $maxMisses = $ownTries > 0
            ? $ownTries
            : max(1, (int)$this->config->get('flow.max_input_misses', 3));
        $maxPrompts = max(10, (int)$this->config->get('flow.max_prompts_per_call', 60));
        $maxMinutes = max(1, (int)$this->config->get('flow.max_call_minutes', 20));
        $minutes = (time() - (int)($stored['call_started'] ?? time())) / 60;
        if ($minutes >= $maxMinutes) {
            // The budget is spent, not the caller's patience: hand over with
            // the reason, and say so.
            $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Call time budget reached, transferring', [
                'step' => $step,
                'minutes' => (int)$minutes,
                'limit' => $maxMinutes,
            ]);
            return $this->transfer($stored, $key, 'call time budget (' . $maxMinutes . ' min) reached at ' . $step,
                false, 'call_time_limit');
        }
        if ($misses >= $maxMisses || $promptCount >= $maxPrompts) {
            $onFail = $prompts->onFail($step);
            $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'No progress on this call', [
                'step' => $step,
                'misses' => $misses,
                'prompts' => $promptCount,
                'route' => $onFail !== '' ? $onFail : 'office',
            ]);
            // The prompt's own failure route, when it has one.
            $routed = $this->failureRoute($stored, $key, $step, $onFail, $misses);
            if ($routed !== null) {
                return $routed;
            }
            // Say why: a caller who has been sitting in silence is owed the
            // reason, and it is the one hand-over where the reason is useful.
            return $this->transfer($stored, $key, 'no input for ' . $misses . ' prompt(s) at ' . $step,
                false, 'trouble_hearing_transfer');
        }
        // Someone who talks and is still not understood twice is struggling with
        // the *input*, not with the question -- and on a menu that only listens
        // for keys, talking is all they can do. Do not hang up on them after a
        // third try: listen for words as well, and say so. One press, one word
        // or the office, on a switch that has Voice Services.
        if ($misses >= 1 && trim($speech) !== '' && $this->menuInput() === 'dtmf') {
            if ((int)($stored['speech_menu_tried'] ?? 0) === 0) {
                $stored['speech_menu_tried'] = 1;
                $stored['menu_input'] = 'dtmf speech';
                $stored['input_misses'] = 0;
                $this->state->save($key, $stored);
                $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'A caller who talks is offered the speech menu', [
                    'step' => $step,
                    'speech_len' => mb_strlen(trim($speech)),
                ]);
                $this->menuInputCall = 'dtmf speech';
                $xml = $this->reenableSpeech($xml);
            }
        }
        $stored['input_misses'] = $misses;
        $stored['miss_step'] = $step;
        $stored['prompt_count'] = $promptCount;
        // What "*"/"repeat" replays. Only a real prompt updates this: a replay
        // is flagged by handle() so that "star" can never replay a replay.
        if (!$isReplay) {
            $stored['replayable_prompt'] = $xml;
            $stored['repeat_count'] = (string)($stored['repeat_step'] ?? '') === $step
                ? (int)($stored['repeat_count'] ?? 0)
                : 0;
        }
        $stored['last_prompt'] = $xml;
        $this->state->save($key, $stored);
        return $xml;
    }

    /**
     * The one way a response leaves this class: the screen is rearranged into
     * the shape every caller can answer -- a single <Gather> holding all of the
     * screen's talk -- before it is rendered.
     * @param list<string> $verbs
     */
    private function respond(array $verbs): string
    {
        return $this->xml->response($this->xml->insideGather($verbs));
    }

    /**
     * The same screen, listening for words as well as keys: the gather's input
     * attribute and the recogniser's language are added to the response that is
     * already built, so a screen never has to be written twice.
     */
    private function reenableSpeech(string $xml): string
    {
        if (preg_match('/<Gather[^>]*>/', $xml, $m) !== 1) {
            return $xml;
        }
        $tag = $m[0];
        $new = preg_replace('/input="[^"]*"/', 'input="dtmf speech"', $tag) ?? $tag;
        if (!str_contains($new, 'input="dtmf speech"')) {
            $new = str_replace('<Gather', '<Gather input="dtmf speech"', $new);
        }
        $attrs = $this->speechAttrs((string)($this->config->defaultLanguageKey()));
        $extra = '';
        foreach ($attrs as $name => $value) {
            if (!str_contains($new, ' ' . $name . '=')) {
                $extra .= ' ' . $name . '="' . $this->xml->esc((string)$value) . '"';
            }
        }
        // After the last attribute, before the closing bracket: splicing into
        // the middle of an attribute value produces broken XML.
        $new = preg_replace('/>$/', $extra . '>', $new, 1) ?? $new;
        return str_replace($tag, $new, $xml);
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
        $verbs = [];
        if (trim($digits) !== '') {
            // A key that is not on the language menu: say so instead of
            // silently replaying the question (which also hides the loop from
            // the no-progress guard).
            $verbs[] = $this->errorPrompt('invalid_input', $lang, 'language');
        }
        // The opening screen is the language question and nothing else. A
        // greeting used to be stacked in front of it and a star hint after it:
        // four seconds of sentences before the caller could press anything.
        // (An install that wants a greeting at the top of the call can add it
        // back in the admin's script editor; this flow does not play one.)
        $verbs[] = $this->gatherDtmf('language', '1', 'language_menu', $lang, ['options' => $this->languageMenuOptions()]);
        return $this->respond($verbs);
    }

    /**
     * The caller-ID lookup, the moment the language is chosen.
     *
     * A known number goes straight to a text message — no greeting, no "let me
     * verify you first", no channel question: one lookup, one code, one screen.
     * An unknown number is asked, once, whether it is ringing about a different
     * number, and gets signup as its second option.
     * @param array<string,mixed> $state
     */
    private function stepLookup(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $ani = (string)($state['ani'] ?? '');
        if ($ani === '') {
            // No caller ID at all: nothing to look up, so ask.
            return $this->startCallerLookup($state, $key, '');
        }
        $res = $this->api->lookup($ani);
        if (!$res['ok']) {
            $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Caller lookup failed', [
                'status' => (int)$res['status'],
                'error_code' => (string)($res['error']['code'] ?? ''),
            ]);
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            return $this->startCallerLookup($state, $key, 'lookup_failed');
        }
        $data = is_array($res['data']) ? $res['data'] : [];
        $state['has_email_on_file'] = (bool)($data['has_email_on_file'] ?? false);
        if (!($data['is_customer'] ?? false)) {
            return $this->startCallerLookup($state, $key, '');
        }
        // A known number goes straight to the text message. A code is the only
        // proof of identity this flow asks for; a channel question spent a
        // whole turn on a choice almost nobody needs.
        return $this->sendCode($state, 'phone', $key, '', [], 'deferred');
    }

    /**
     * "We don't find an account with the number you're calling from. Are you
     * calling for a different number? Press 1 for yes, 2 to sign up."
     *
     * The number is named, once, before the question: "no account for this
     * number" without the number is the sentence callers argue with.
     * @param array<string,mixed> $state
     */
    private function startCallerLookup(array $state, string $key, string $leadKey = '', array $lead = []): string
    {
        $lang = (string)$state['language'];
        $verbs = $lead;
        if ($leadKey !== '') {
            $verbs[] = $this->say($leadKey, $lang);
        }
        $verbs[] = $this->say('not_customer', $lang);
        $this->save($state, 'not_customer', $key);
        $prompt = $this->signupEnabled() ? 'not_customer_prompt' : 'not_customer_prompt_office';
        $verbs[] = $this->gatherDtmf('not_customer', '1', $prompt, $lang);

        return $this->respond($verbs);
    }

    /**
     * The office is shut. Rather than forward the caller into an empty room,
     * say when the office opens and offer 1 = leave a message, 2 = leave a
     * number, 0 = try the office anyway (the rule an after-hours caller needs
     * most is the one that lets them overrule us).
     * @param array<string,mixed> $state
     */
    private function afterHours(array $state, string $key, string $reason = ''): string
    {
        $lang = (string)($state['language'] ?? $this->config->defaultLanguageKey());
        $verbs = [$this->say('after_hours_intro', $lang, ['hours' => $this->officeHoursPhrase()])];
        $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Office closed: after-hours menu', [
            'step' => (string)($state['step'] ?? ''),
            'reason' => $reason !== '' ? $reason : 'hand-over',
            'ani' => (string)($state['ani'] ?? ''),
        ]);
        $state['after_hours_reason'] = $reason !== '' ? $reason : 'hand-over';
        $state['after_hours_step'] = 'after_hours';
        $this->save($state, 'after_hours', $key);
        $verbs[] = $this->gatherDtmf('after_hours', '1', 'after_hours_prompt', $lang);

        return $this->respond($verbs);
    }

    /** @param array<string,mixed> $state */
    private function stepAfterHours(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '1') {
            $state['after_hours_mode'] = 'message';
            $this->save($state, 'after_hours_message', $key);
            return $this->respond([
                $this->say('after_hours_message_intro', $lang),
                $this->gatherSpeech('after_hours_message', 'after_hours_message_prompt', $lang),
            ]);
        }
        if ($digits === '2') {
            $state['after_hours_mode'] = 'callback';
            return $this->showAfterHoursCallback($state, $key);
        }
        if ($digits === '0') {
            // The caller insists: forward exactly as a daytime transfer would.
            $state['after_hours_step'] = '';
            return $this->transfer($state, $key, 'after hours: caller asked for the office', true);
        }
        $this->save($state, 'after_hours', $key);
        return $this->respond([
            $this->errorPrompt('invalid_input', $lang, 'after_hours'),
            $this->gatherDtmf('after_hours', '1', 'after_hours_prompt', $lang),
        ]);
    }

    /**
     * A message left after hours, written where the office will look for it and
     * never transcribed: the caller's own voice is the record.
     * @param array<string,mixed> $state
     */
    private function stepAfterHoursMessage(array $state, string $speech, string $key): string
    {
        $lang = (string)$state['language'];
        $caller = (string)($state['ani'] ?? 'unknown number');
        $message = trim($speech);
        if ($message === '') {
            $this->save($state, 'after_hours_message', $key);
            return $this->respond([
                $this->say('after_hours_message_empty', $lang),
                $this->gatherSpeech('after_hours_message', 'after_hours_message_prompt', $lang),
            ]);
        }
        $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'After-hours message left', [
            'ani' => $caller,
            'reason' => (string)($state['after_hours_reason'] ?? 'hand-over'),
            'message' => $message,
        ]);
        $this->alerts->notify(
            'After-hours message from ' . $caller,
            [
                'ani' => $caller,
                'reason' => (string)($state['after_hours_reason'] ?? 'hand-over'),
                'message' => $message,
            ],
            'info'
        );
        return $this->respond([
            $this->say('after_hours_message_thanks', $lang),
            $this->xml->hangup(),
        ]);
    }

    /**
     * A number to ring back, confirmed before it is kept: a callback number
     * read back wrong is a callback that never happens.
     * @param array<string,mixed> $state
     */
    private function showAfterHoursCallback(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $this->save($state, 'after_hours_callback', $key);
        return $this->respond([
            $this->say('after_hours_callback_intro', $lang),
            $this->say('after_hours_callback_prompt', $lang),
            $this->gatherDtmf('after_hours_callback', '10', 'after_hours_callback_key', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepAfterHoursCallback(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $number = (string)preg_replace('/\D/', '', $digits);
        if (mb_strlen($number) < 7) {
            return $this->showAfterHoursCallback($state, $key);
        }
        $state['callback_number'] = $number;
        $this->save($state, 'after_hours_callback_confirm', $key);
        return $this->respond([
            $this->gatherDtmf('after_hours_callback_confirm', '1', 'after_hours_callback_readback', $lang, [
                'number' => $this->speakDigits($number),
            ]),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepAfterHoursCallbackConfirm(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '2') {
            $state['callback_number'] = '';
            return $this->showAfterHoursCallback($state, $key);
        }
        if ($digits !== '1') {
            $this->save($state, 'after_hours_callback_confirm', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'after_hours_callback_confirm'),
                $this->gatherDtmf('after_hours_callback_confirm', '1', 'after_hours_callback_readback', $lang, [
                    'number' => $this->speakDigits((string)($state['callback_number'] ?? '')),
                ]),
            ]);
        }
        $number = (string)($state['callback_number'] ?? '');
        $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'After-hours callback requested', [
            'ani' => (string)($state['ani'] ?? ''),
            'callback_number' => $number,
            'reason' => (string)($state['after_hours_reason'] ?? 'hand-over'),
        ]);
        $this->alerts->notify(
            'After-hours callback requested: ' . $number,
            [
                'ani' => (string)($state['ani'] ?? ''),
                'callback_number' => $number,
                'reason' => (string)($state['after_hours_reason'] ?? 'hand-over'),
            ],
            'info'
        );
        return $this->respond([
            $this->say('after_hours_callback_thanks', $lang),
            $this->xml->hangup(),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepNotCustomer(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '1') {
            // "Yes, I am calling for a different number": ask for the ten digits
            // and look that number up. The code goes to the account number, not
            // to the phone in their hand.
            $state['has_email_on_file'] = false;
            $state['verify_phone'] = '';
            $state['other_phone_tries'] = 0;
            $state['other_phone_partial'] = '';
            $this->save($state, 'other_phone', $key);
            return $this->respond([
                $this->gatherPhone('other_phone_prompt', $lang),
            ]);
        }
        if ($digits === '2') {
            // "No, I want to sign up" — the next question is the delivery ZIP.
            // With signup switched off it is the office, said once, not a
            // silent "we have no account for you".
            return $this->signupEnabled() ? $this->startSignup($state, $key) : $this->transfer($state, $key);
        }
        $this->save($state, 'not_customer', $key);
        return $this->respond([
            $this->errorPrompt('invalid_input', $lang, 'not_customer'),
            $this->gatherDtmf('not_customer', '1', $this->signupEnabled() ? 'not_customer_prompt' : 'not_customer_prompt_office', $lang),
        ]);
    }

    /**
     * The account phone number of a subscriber ringing from somewhere else.
     * Looked up before any code is sent: a number that is not an account gets
     * no SMS, and the caller is asked once more before the office takes over.
     * @param array<string,mixed> $state
     */
    private function stepOtherPhone(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '9') {
            return $this->goMainMenu($state, $key);
        }
        $cleanDigits = preg_replace('/\D/', '', $digits) ?? '';
        $combined = (string)($state['other_phone_partial'] ?? '') . $cleanDigits;
        if (strlen($combined) === 11 && str_starts_with($combined, '1')) {
            $combined = substr($combined, 1);
        }
        if ($cleanDigits !== '' && strlen($combined) > 0 && strlen($combined) < 10) {
            $state['other_phone_partial'] = $combined;
            $remaining = (string)(10 - strlen($combined));
            $this->save($state, 'other_phone', $key);
            return $this->respond([
                $this->gatherPhone('other_phone_prompt', $lang, $remaining),
            ]);
        }
        $number = $combined;
        $state['other_phone_partial'] = '';
        if (!preg_match('/^\d{10}$/', $number)) {
            $this->save($state, 'other_phone', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'other_phone'),
                $this->gatherPhone('other_phone_prompt', $lang),
            ]);
        }
        $res = $this->api->lookup($number);
        $data = $res['ok'] && is_array($res['data']) ? $res['data'] : [];
        if (!$res['ok'] || !($data['is_customer'] ?? false)) {
            $tries = (int)($state['other_phone_tries'] ?? 0) + 1;
            $state['other_phone_tries'] = $tries;
            $this->logger->info($logFile, 'Account phone not found', [
                'status' => (int)$res['status'],
                'try' => $tries,
            ]);
            if (!$res['ok'] && $this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            if ($tries >= max(1, (int)$this->config->get('flow.max_phone_tries', 2))) {
                $this->save($state, 'transfer', $key);
                return $this->respond([
                    $this->say('other_phone_not_found', $lang),
                    $this->xml->wait('1'),
                    $this->say('transfer_to_office', $lang),
                    $this->transferNumberVerb(),
                ]);
            }
            $this->save($state, 'other_phone', $key);
            return $this->respond([
                $this->say('other_phone_not_found', $lang),
                $this->gatherPhone('other_phone_prompt', $lang),
            ]);
        }
        $state['verify_phone'] = $number;
        $state['has_email_on_file'] = (bool)($data['has_email_on_file'] ?? false);
        // Verified account found: the text goes out at once.
        return $this->sendCode($state, 'phone', $key, '', [], 'deferred');
    }

    private function transferNumberVerb(): string
    {
        $number = trim((string)$this->config->get('flow.transfer_number', ''));
        return $number !== '' ? $this->xml->forward($number) : $this->xml->hangup();
    }

    /**
     * @param array<string,mixed> $state
     * @param string $value the number/address to send to ('' = the caller ID)
     * @param list<string> $lead verbs already spoken in this response
     */
    /**
     * "Spell the email address on your account." A code cannot be sent to an
     * address nobody said out loud, and a caller who cannot spell it gets the
     * office rather than an SMS that never arrives.
     * @param array<string,mixed> $state
     * @param list<string> $lead what this response has said already
     */
    private function beginEmailVerification(array $state, string $key, array $lead = []): string
    {
        $lang = (string)$state['language'];
        $state['verify_email'] = '';
        $this->save($state, 'verify_email', $key);
        $lead[] = $this->gatherSpeech('verify_email', 'verify_email_prompt', $lang);
        return $this->respond($lead);
    }

    /** @param array<string,mixed> $state */
    private function stepVerifyEmail(array $state, string $speech, string $key): string
    {
        $lang = (string)$state['language'];
        if (trim($speech) === '') {
            $this->save($state, 'verify_email', $key);
            return $this->respond([
                $this->say('didnt_catch', $lang),
                $this->gatherSpeech('verify_email', 'verify_email_prompt', $lang),
            ]);
        }
        $tries = (int)($state['verify_email_tries'] ?? 0) + 1;
        $state['verify_email_tries'] = $tries;
        $maxTries = max(1, (int)$this->config->get('flow.max_email_tries', 2));
        if ($tries > $maxTries) {
            // Not a spelling problem any more: stop asking, and never say
            // whether the address is on file.
            return $this->blockedResponse($state, $key, 'verification_email_failed');
        }
        $email = $this->normaliseEmail($speech);
        if ($email === '') {
            $this->save($state, 'verify_email', $key);
            return $this->respond([
                $this->say('contact_email_invalid', $lang),
                $this->gatherSpeech('verify_email', 'verify_email_prompt', $lang),
            ]);
        }
        // The address is kept for this call only, and only so the code can be
        // sent to it: it is dropped as soon as the code is out.
        $state['verify_email'] = $email;
        $this->save($state, 'verify_email_confirm', $key);
        return $this->respond([
            $this->gatherDtmf('verify_email_confirm', '1', 'verify_email_readback', $lang, [
                'email' => $this->spellOut($email),
            ]),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepVerifyEmailConfirm(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '2') {
            return $this->beginEmailVerification($state, $key, []);
        }
        $email = (string)($state['verify_email'] ?? '');
        if ($email === '') {
            // Nothing to confirm any more: ask for the address again rather
            // than reading back an empty string.
            return $this->beginEmailVerification($state, $key, []);
        }
        if ($digits !== '1') {
            $this->save($state, 'verify_email_confirm', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'verify_email_confirm'),
                $this->gatherDtmf('verify_email_confirm', '1', 'verify_email_readback', $lang, [
                    'email' => $this->spellOut($email),
                ]),
            ]);
        }
        return $this->sendCode($state, 'email', $key, $email, [], 'deferred');
    }

    /**
     * Send a verification code.
     *
     * The last parameter is how this is allowed to be slow. 'inline' (the
     * default) is the old behaviour: the request runs inside this response and
     * the caller waits with nothing said. The screens that follow an answer the
     * caller just gave (the channel question, the email confirm, "try again")
     * pass 'deferred', which says "sending it now" and does the send on the turn
     * that sentence causes — so the caller hears why nothing is happening
     * instead of sitting in silence for the length of an API timeout.
     */
    private function sendCode(array $state, string $channel, string $key, string $value = '', array $lead = [], string $pace = 'inline'): string
    {
        $lang = (string)$state['language'];
        if ($pace === 'deferred') {
            $state['pending_code'] = ['channel' => $channel, 'value' => $value];
            $state['save_after_send'] = (string)($state['step'] ?? '');
            $this->save($state, 'send_code', $key);
            $verbs = $lead;
            // The sentence is the Gather's own prompt, so it is said once and
            // the platform calls us back when it finishes: the send runs on
            // that turn, while the caller has already been told it is happening.
            $verbs[] = $this->gatherDtmf('send_code', '1', 'verification_sending', $lang, [], [], [
                'timeout' => '3',
                'bargein' => 'false',
            ]);
            return $this->respond($verbs);
        }

        // A verification code is only sent a few times per call. The API also
        // caps 3 per number/email per 15 minutes, but we must not turn a call
        // into a resend loop that pumps SMS.
        $maxCodes = max(1, (int)$this->config->get('flow.max_codes_per_call', 3));
        $sent = (int)($state['codes_sent'] ?? 0);
        if ($sent >= $maxCodes) {
            $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Verification resend limit reached', [
                'channel' => $channel,
                'codes_sent' => $sent,
            ]);
            return $this->blockedResponse($state, $key, 'verification_too_many');
        }

        // Ringing from another phone: the code goes to the account number the
        // caller gave us, never to the phone they happen to be holding.
        $ani = '';
        if ($channel === 'email') {
            // An email code is sent to an address, never to a phone number:
            // POST /verifications takes the value it should reach.
            $ani = $value !== '' ? $value : (string)($state['verify_email'] ?? '');
            if ($ani === '') {
                return $this->beginEmailVerification($state, $key, $lead);
            }
        } else {
            $ani = $value !== '' ? $value : (string)($state['verify_phone'] ?? '');
            if ($ani === '') {
                $ani = (string)($state['ani'] ?? '');
            }
        }
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        // The send is synchronous inside the web request: with a 15s API
        // timeout and one retry the caller can sit in a Gather for half a
        // minute with nothing said. Play a line before the request so the wait
        // is explained — the platform speaks it while we are still answering.
        $res = $this->api->sendVerification($channel, $ani);

        // The first request of a call is the one most likely to time out (cold
        // gateway): nothing was sent in that case, so one retry is safe and
        // saves the caller a transfer.
        $status = (int)$res['status'];
        if (!$res['ok'] && ($status === 0 || $status >= 500)) {
            $this->logger->warning($logFile, 'Verification send failed, retrying once', [
                'channel' => $channel,
                'status' => $status,
                'error_code' => (string)($res['error']['code'] ?? ''),
            ]);
            $res = $this->api->sendVerification($channel, $ani);
        }

        if (!$res['ok']) {
            $code = (string)($res['error']['code'] ?? '');
            $status = (int)$res['status'];
            // Never log the number or the code — just what the API said.
            $this->logger->warning($logFile, 'Verification send failed', [
                'channel' => $channel,
                'status' => $status,
                'error_code' => $code,
            ]);
            // Throttling is the caller's business and says nothing about the
            // account, so it keeps its own answer.
            if ($code === 'too_many_codes') {
                return $this->blockedResponse($state, $key, 'verification_too_many');
            }
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            // An email that is not on the account answers differently from a
            // rejected one; the caller hears one neutral sentence either way,
            // and never learns whether the address exists.
            if ($channel === 'email') {
                return $this->blockedResponse($state, $key, 'verification_email_failed');
            }
            // A text that cannot be delivered is not a retry loop: go to the
            // email on the account, and to the office when there is none.
            if ($code === 'sms_failed' && $channel === 'phone') {
                if ((bool)($state['has_email_on_file'] ?? false)
                    && (bool)$this->config->get('flow.offer_email_verification', true)) {
                    $this->logger->info($logFile, 'Verification switched from SMS to email', ['reason' => 'sms_failed']);
                    $emailLead = $lead;
                    $emailLead[] = $this->say('verification_sms_failed_switch', $lang);
                    return $this->beginEmailVerification($state, $key, $emailLead);
                }
                return $this->blockedResponse($state, $key, 'verification_no_email');
            }
            // The API throttles codes per number/email: stop, do not retry.
            if ($code === 'too_many_codes') {
                return $this->blockedResponse($state, $key, 'verification_too_many');
            }
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            // Anything else: let the caller try again instead of ending the
            // call on one bad request.
            $state['verification_channel'] = $channel;
            $this->save($state, 'verify_retry', $key);
            return $this->respond(array_merge($lead, [
                $this->say('verification_retry', $lang),
                $this->gatherDtmf('verify_retry', '1', 'verification_retry_prompt', $lang),
            ]));
        }
        $data = is_array($res['data']) ? $res['data'] : [];
        $state['verification_id'] = (string)($data['verification_id'] ?? '');
        $state['verification_channel'] = $channel;
        $state['codes_sent'] = $sent + 1;
        $state['code_buffer'] = ''; // a new code is typed from the start
        // A first code (not a resend) starts the spelling count again: a caller
        // who mistyped their email early in the call must not be locked out of
        // a later, separate verification for mistakes already paid for.
        if ((int)($state['codes_sent'] ?? 0) <= 1) {
            $state['verify_email_tries'] = 0;
        }
        // Wrong-code attempts are counted across resends (see stepEnterCode).
        $this->save($state, 'enter_code', $key);
        $prompt = $channel === 'email' ? 'verification_sent_email' : 'verification_sent_sms';
        return $this->respond(array_merge($lead, [
            $this->say($prompt, $lang),
            $this->gatherCode((string)$this->config->get('flow.verification_code_length', 6), 'enter_code', $lang),
        ]));
    }

    /**
     * The send a "sending it now" screen promised: finish it, then put the
     * caller on the screen the send was started from (the code entry, or the
     * "we could not send it" screen when the API refuses).
     * @param array<string,mixed> $state
     */
    private function stepSendCode(array $state, string $key): string
    {
        $pending = is_array($state['pending_code'] ?? null) ? $state['pending_code'] : [];
        $state['pending_code'] = [];
        $channel = (string)($pending['channel'] ?? 'phone');
        $value = (string)($pending['value'] ?? '');
        // sendCode() decides the next screen itself: enter_code on success,
        // verify_retry when the API refuses. Nothing else is needed here.
        return $this->sendCode($state, $channel, $key, $value);
    }

    /**
     * "For a missed or damaged delivery, press 0." The office used to be the
     * whole of that sentence: no subscription, no reason, no record — an
     * anonymous transfer that the office had to take down from scratch while
     * the caller repeated themselves. Now the caller says what went wrong,
     * which delivery it is, and the hand-over carries it.
     * @param array<string,mixed> $state
     */
    private function stepDeliveryIssue(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $kinds = [
            '1' => 'missed this week',
            '2' => 'damaged',
            '3' => 'wrong address',
            '4' => 'something else',
        ];
        if ($digits === '0') {
            return $this->transfer($state, $key, 'delivery issue: caller chose the office');
        }
        if (!isset($kinds[$digits])) {
            $this->save($state, 'delivery_issue', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'delivery_issue'),
                $this->gatherDtmf('delivery_issue', '1', 'delivery_issue_prompt', $lang),
            ]);
        }
        $state['delivery_issue'] = $kinds[$digits];
        $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Delivery issue reported', [
            'ani' => (string)($state['ani'] ?? ''),
            'customer_id' => (int)($state['customer_id'] ?? 0),
            'issue' => $kinds[$digits],
            'subscription_id' => (string)($state['subscription_id'] ?? ''),
        ]);
        $this->alerts->notify(
            'Delivery issue: ' . $kinds[$digits],
            [
                'ani' => (string)($state['ani'] ?? ''),
                'customer_id' => (int)($state['customer_id'] ?? 0),
                'issue' => $kinds[$digits],
                'subscription_id' => (string)($state['subscription_id'] ?? ''),
            ],
            'warning'
        );
        // Thank them, say who it is going to, then hand over with the reason.
        return $this->transfer($state, $key, 'delivery issue: ' . $kinds[$digits], false, 'delivery_issue_reported');
    }

    /**
     * "We could not send a code" — press 1 to try again, 0 for the office.
     * @param array<string,mixed> $state
     */
    private function stepVerifyRetry(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '1') {
            return $this->sendCode($state, (string)($state['verification_channel'] ?? 'phone'), $key, '', [], 'deferred');
        }
        $this->save($state, 'verify_retry', $key);
        return $this->respond([
            $this->errorPrompt('invalid_input', $lang, 'verify_retry'),
            $this->gatherDtmf('verify_retry', '1', 'verification_retry_prompt', $lang),
        ]);
    }

    /**
     * Send the code again — from `*` at the code screen, or after the API says
     * the code expired. The attempt counter is deliberately not reset: a new
     * code must not hand the caller a fresh set of guesses.
     * @param array<string,mixed> $state
     */
    private function resendCode(array $state, string $key, string $leadKey = ''): string
    {
        $lang = (string)$state['language'];
        $codeLength = (string)$this->config->get('flow.verification_code_length', 6);
        $maxAttempts = max(1, (int)$this->config->get('flow.max_verification_attempts', 5));

        if ((int)($state['verify_attempts'] ?? 0) >= $maxAttempts) {
            return $this->blockedResponse($state, $key, 'verification_locked');
        }
        $channel = (string)($state['verification_channel'] ?? 'phone');
        // The API allows three codes per number per quarter of an hour; the
        // caller gets two resends on a call, then the office. A third resend
        // would only be refused (or cost an SMS that never arrives).
        $maxResends = max(0, (int)$this->config->get('flow.max_resends_per_call', 2));
        if ((int)($state['resends'] ?? 0) >= $maxResends) {
            $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Verification resend cap reached', [
                'resends' => (int)($state['resends'] ?? 0),
            ]);
            return $this->blockedResponse($state, $key, 'verification_resend_limit');
        }
        $maxCodes = max(1, (int)$this->config->get('flow.max_codes_per_call', 3));
        if ((int)($state['codes_sent'] ?? 0) >= $maxCodes) {
            return $this->blockedResponse($state, $key, 'verification_resend_limit');
        }
        $lead = $leadKey !== '' ? [$this->say($leadKey, $lang), $this->xml->wait('1')] : [];
        $resendTo = $channel === 'email'
            ? (string)($state['verify_email'] ?? '')
            : (string)(($state['verify_phone'] ?? '') !== '' ? $state['verify_phone'] : ($state['ani'] ?? ''));
        if ($channel === 'email' && $resendTo === '') {
            return $this->beginEmailVerification($state, $key, $lead);
        }
        $resend = $this->api->sendVerification($channel, $resendTo);
        if (!$resend['ok']) {
            $resendCode = (string)($resend['error']['code'] ?? '');
            if ($resendCode === 'too_many_codes' || $this->isRateLimited($resend)) {
                return $this->blockedResponse($state, $key, 'verification_too_many');
            }
            $this->save($state, 'transfer', $key);
            return $this->respond(array_merge($lead, [
                $this->say('verification_failed', $lang),
                $this->officeTransferVerb($lang),
                $this->transferNumberVerb(),
            ]));
        }
        $data = is_array($resend['data']) ? $resend['data'] : [];
        $state['verification_id'] = (string)($data['verification_id'] ?? '');
        $state['codes_sent'] = (int)($state['codes_sent'] ?? 0) + 1;
        $state['resends'] = (int)($state['resends'] ?? 0) + 1;
        $state['code_buffer'] = '';
        $this->save($state, 'enter_code', $key);
        $prompt = $channel === 'email' ? 'verification_sent_email' : 'verification_sent_sms';
        return $this->respond(array_merge($lead, [
            $this->say($prompt, $lang),
            $this->gatherCode($codeLength, 'enter_code', $lang),
        ]));
    }

    /** @param array<string,mixed> $state */
    /**
     * After a wrong code, or silence: 1 sends a new code, anything else is the
     * code itself. The offer lives here and nowhere else, because during entry
     * every digit belongs to the code.
     * @param array<string,mixed> $state
     */
    private function stepCodeRetry(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $typed = trim($digits);
        if ($typed === '1') {
            return $this->resendCode($state, $key);
        }
        if ($typed === '0') {
            return $this->transfer($state, $key);
        }
        if ($typed === '') {
            $codeLength = (string)$this->config->get('flow.verification_code_length', 6);
            $this->save($state, 'code_retry', $key);
            return $this->respond([
                $this->gatherDtmf('code_retry', $codeLength, 'code_resend_offer', $lang),
            ]);
        }
        return $this->stepEnterCode($state, $typed, $key);
    }

private function stepEnterCode(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $codeLength = (string)$this->config->get('flow.verification_code_length', 6);
        $maxAttempts = max(1, (int)$this->config->get('flow.max_verification_attempts', 5));

        // Attempts are counted across resends, so `code_expired` after five
        // wrong tries cannot be used to get a fresh set of guesses.
        $attempts = (int)($state['verify_attempts'] ?? 0);
        if ($attempts >= $maxAttempts) {
            $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Verification attempts exceeded', [
                'attempts' => $attempts,
            ]);
            return $this->blockedResponse($state, $key, 'verification_locked');
        }

        $verificationId = (string)($state['verification_id'] ?? '');
        if ($verificationId === '') {
            // The send succeeded but gave us nothing to check against (an empty
            // 2xx body, or a state that lost the id). Asking for the code again
            // would loop forever, so offer a real way forward.
            $state['verification_channel'] = (string)($state['verification_channel'] ?? 'phone');
            $this->save($state, 'verify_retry', $key);
            return $this->respond([
                $this->say('enter_code_missing', $lang),
                $this->gatherDtmf('verify_retry', '1', 'verification_retry_prompt', $lang),
            ]);
        }
        // Callers type at their own pace, and NetSapiens posts what it has when
        // the gather ends: a pause in the middle of the code must not throw the
        // digits away. Partial entries are kept and completed on the next one.
        $needed = (int)$codeLength;
        $typed = trim($digits);
        if ($typed === '') {
            // Nothing typed yet (the gather timed out): just ask again. This is
            // not a wrong code, so it costs no attempt.
            // Silence at the code screen is not a wrong code: ask again, and
            // say that 1 sends a new one (only here, with no digits buffered).
            $this->save($state, 'code_retry', $key);
            return $this->respond([
                $this->gatherDtmf('code_retry', $codeLength, 'code_resend_offer', $lang),
            ]);
        }
        if (!preg_match('/^\d+$/', $typed)) {
            $this->save($state, 'enter_code', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'enter_code'),
                $this->gatherCode($codeLength, 'enter_code', $lang),
            ]);
        }
        if (strlen($typed) >= $needed) {
            // A complete code arrived in one go: it wins over anything buffered
            // (the caller started over).
            $code = substr($typed, 0, $needed);
            $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Code entry complete', [
                'digits' => strlen($typed),
                'from_buffer' => false,
            ]);
        } else {
            $buffered = (string)($state['code_buffer'] ?? '');
            $code = substr($buffered . $typed, 0, $needed);
            if (strlen($code) < $needed) {
                $state['code_buffer'] = $code;
                $this->save($state, 'enter_code', $key);
                $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Code entry partial', [
                    'digits' => strlen($code),
                    'needed' => $needed,
                ]);
                return $this->respond([
                    $this->say('enter_code_partial', $lang, [
                        'count' => (string)strlen($code),
                        'length' => (string)$needed,
                    ]),
                    $this->gatherCode($codeLength, 'enter_code_partial_prompt', $lang),
                ]);
            }
            $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Code entry complete', [
                'digits' => strlen($typed),
                'from_buffer' => true,
            ]);
        }
        $state['code_buffer'] = '';
        $digits = $code;
        $res = $this->api->checkVerification($verificationId, $digits);
        if ($res['ok']) {
            $data = is_array($res['data']) ? $res['data'] : [];
            $state['session_token'] = (string)($data['session_token'] ?? '');
            $customers = $data['customers'] ?? [];
            $state['customers'] = $this->slimCustomers(is_array($customers) ? $customers : []);
            $state['menu_loops'] = 0;
            $state['verify_attempts'] = 0;
            $state['codes_sent'] = 0;
            if (count($state['customers']) > 1) {
                $options = [];
                foreach ($state['customers'] as $i => $customer) {
                    $options[] = ($i + 1) . ', ' . (string)($customer['name'] ?? '');
                }
                $this->save($state, 'choose_customer', $key);
                // One screen, one sentence: the thanks and the list are said
                // by the same <Say>, in the order the caller answers them.
                return $this->respond([
                    $this->xml->gather(
                        $this->xml->actionUrl('choose_customer'),
                        $this->gatherAttrs('choose_customer', '1', $lang),
                        $this->sayLines([
                            ['key' => 'verified', 'vars' => []],
                            ['key' => 'choose_customer', 'vars' => ['options' => implode('. ', $options)]],
                        ], $lang)
                    ),
                ]);
            }
            if (count($state['customers']) === 1) {
                $state['customer_id'] = (int)($state['customers'][0]['id'] ?? 0);
                // A different account than any earlier attempt in this call:
                // the card list held for it must not be reused.
                unset($state['cards_cache']);
                $state['customer_name'] = (string)($state['customers'][0]['name'] ?? '');
            }
            return $this->goMainMenu($state, $key);
        }

        $code = (string)($res['error']['code'] ?? '');
        if ($code === 'wrong_code') {
            $attempts++;
            $state['verify_attempts'] = $attempts;
            $apiLeft = (string)($res['error']['attempts_left'] ?? '');
            $left = $apiLeft !== '' ? $apiLeft : (string)max(0, $maxAttempts - $attempts);
            if ($attempts >= $maxAttempts) {
                $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Verification attempts exceeded', [
                    'attempts' => $attempts,
                ]);
                return $this->blockedResponse($state, $key, 'verification_locked');
            }
            // One key to a new code, offered only here — never during entry,
            // where any digit would collide with the code itself.
            $this->save($state, 'code_retry', $key);
            return $this->respond([
                $this->say('wrong_code', $lang, ['attempts_left' => $left]),
                $this->gatherDtmf('code_retry', $codeLength, 'code_resend_offer', $lang),
            ]);
        }
        if ($code === 'code_expired') {
            return $this->resendCode($state, $key, 'code_expired');
        }
        if ($this->isRateLimited($res)) {
            return $this->blockedResponse($state, $key, 'system_busy');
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
            unset($state['cards_cache']);
            $state['customer_name'] = (string)($customers[$index]['name'] ?? '');
            return $this->goMainMenu($state, $key);
        }
        $options = [];
        foreach ($customers as $i => $customer) {
            $options[] = ($i + 1) . ', ' . (string)($customer['name'] ?? '');
        }
        $this->save($state, 'choose_customer', $key);
        return $this->respond([
            $this->errorPrompt('invalid_input', $lang, 'choose_customer'),
            $this->gatherDtmf('choose_customer', '1', 'choose_customer', $lang, ['options' => implode('. ', $options)]),
        ]);
    }

    /** The caller's first name, for a menu that sounds like a person. */
    private function firstName(array $state): string
    {
        $name = trim((string)($state['customer_name'] ?? ''));
        if ($name === '') {
            return '';
        }
        $parts = preg_split('/\s+/', $name) ?: [];
        return (string)($parts[0] ?? '');
    }

    /**
     * Which options this install can actually do. A key that is off is not
     * spoken, so the menu never promises something the IVR will refuse.
     * @return list<string>
     */
    private function menuPageOne(): array
    {
        $keys = [];
        if ($this->addressChangeReady()) {
            $keys[] = '1';
        }
        if ($this->cardMenuReady()) {
            $keys[] = '2';
        }
        if ((bool)$this->config->get('features.auto_renew_change_enabled', true)) {
            $keys[] = '3';
        }
        return $keys;
    }

    /** @return list<string> */
    private function menuPageTwo(): array
    {
        $keys = [];
        if ((bool)$this->config->get('features.renewal_quote_enabled', true)) {
            $keys[] = '4';
        }
        if ((bool)$this->config->get('features.contact_details_enabled', false)) {
            $keys[] = '5';
        }
        if ((bool)$this->config->get('features.add_subscription_enabled', false)) {
            $keys[] = '6';
        }
        if ($this->signupEnabled()) {
            $keys[] = '7';
        }
        $keys[] = '8'; // hearing your subscriptions is always possible
        return $keys;
    }

    /**
     * Main menu, first page: at most three options in one breath, then "nine
     * for more". Every key still works from either page — the paging is only
     * about how much is said at once.
     * @param array<string,mixed> $state
     */
    private function goMainMenu(array $state, string $key, ?string $leadScript = null, array $leadVars = [], array $leadVerbs = []): string
    {
        $lang = (string)$state['language'];
        $verbs = $leadVerbs;
        if ($leadScript !== null) {
            $verbs[] = $this->say($leadScript, $lang, $leadVars);
        }
        $name = $this->firstName($state);
        $verbs[] = $this->say('main_menu_intro', $lang, ['name' => $name]);
        foreach ($this->menuPageOne() as $option) {
            $verbs[] = $this->say('main_menu_' . $option, $lang);
        }
        if ($this->scriptEntry('main_menu_issue_line', $lang) !== null) {
            $verbs[] = $this->say('main_menu_issue_line', $lang);
        }
        $this->save($state, 'main_menu', $key);
        $verbs[] = $this->gatherDtmf('main_menu', '1', 'main_menu_more_line', $lang);
        return $this->respond($verbs);
    }

    /** @param array<string,mixed> $state */
    private function showMenuPageTwo(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $verbs = [$this->say('main_menu_page2', $lang)];
        foreach ($this->menuPageTwo() as $option) {
            $verbs[] = $this->say('main_menu_' . $option, $lang);
        }
        $this->save($state, 'menu_more', $key);
        $verbs[] = $this->gatherDtmf('menu_more', '1', 'main_menu_back_line', $lang);
        return $this->respond($verbs);
    }

    /** @param array<string,mixed> $state */
    private function stepMenuMore(array $state, string $digits, string $key): string
    {
        return $this->menuAnswer($state, $digits, $key, 'menu_more');
    }

    /** @param array<string,mixed> $state */
    private function stepMainMenu(array $state, string $digits, string $key): string
    {
        return $this->menuAnswer($state, $digits, $key, 'main_menu');
    }

    /**
     * One key map for both menu pages: whichever page was read out, a key that
     * this install can honour is honoured.
     * @param array<string,mixed> $state
     */
    private function menuAnswer(array $state, string $digits, string $key, string $step = 'main_menu'): string
    {
        $lang = (string)$state['language'];
        $state['menu_loops'] = (int)($state['menu_loops'] ?? 0);
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === 'C') {
            // Said, not pressed: cancelling, pausing or a refund is the
            // office's job, and it is said that way rather than as a refusal.
            if (!(bool)$this->config->get('features.cancel_subscription_enabled', true)) {
                return $this->transfer($state, $key);
            }
            return $this->cancelHandoff($state, $key);
        }
        if ($digits === '9') {
            // "More options" from the first page, "back" from the second: one
            // key, one meaning — the other page.
            return (string)($state['step'] ?? '') === 'menu_more'
                ? $this->goMainMenu($state, $key)
                : $this->showMenuPageTwo($state, $key);
        }
        if ($digits === '1') {
            $state['purpose'] = 'address';
            return $this->listSubscriptions($state, $key);
        }
        if ($digits === '2' && $this->cardMenuReady()) {
            $state['purpose'] = 'card';
            $state['card_context'] = 'subscription';
            return $this->listSubscriptions($state, $key);
        }
        if ($digits === '3') {
            $state['purpose'] = 'auto';
            return $this->listSubscriptions($state, $key);
        }
        if ($digits === '4') {
            $state['purpose'] = 'renewal';
            return $this->listSubscriptions($state, $key);
        }
        if ($digits === '5' && (bool)$this->config->get('features.contact_details_enabled', false)) {
            return $this->showContactMenu($state, $key);
        }
        if ($digits === '6' && (bool)$this->config->get('features.add_subscription_enabled', false)) {
            $state['signup_mode'] = false;
            return $this->showAddZip($state, $key);
        }
        if ($digits === '7' && $this->signupEnabled()) {
            return $this->startSignup($state, $key);
        }
        if ($digits === '8') {
            $state['purpose'] = 'view';
            return $this->listSubscriptions($state, $key);
        }
        if ($digits === 'I') {
            // "For a missed or damaged delivery, say 'delivery problem'."
            // There is no free digit on either page — 1 is address, 2 card,
            // 3 auto-renew, 4 to 8 on page two — so this one call reason is
            // reached by what the caller says, and the line inviting it says
            // exactly that. Previously the line invited the office, which
            // arrived there with no record of what had gone wrong.
            $this->save($state, 'delivery_issue', $key);
            return $this->respond([
                $this->gatherDtmf('delivery_issue', '1', 'delivery_issue_prompt', $lang),
            ]);
        }
        // A key that this install cannot honour is not a key at all: it falls
        // through to "I did not understand", never into a broken screen.
        $state['menu_loops']++;
        if ($state['menu_loops'] > (int)$this->config->get('flow.max_menu_loops', 5)) {
            return $this->transfer($state, $key);
        }
        $this->save($state, 'main_menu', $key);
        return $this->respond([
            $this->errorPrompt('invalid_input', $lang, $step),
            $this->gatherDtmf('main_menu', '1', 'main_menu_more_line', $lang),
        ]);
    }

    /**
     * "Cancel a subscription" from the main menu. The Dee Voch phone API has
     * no cancel endpoint, so nothing is changed here: the caller is told that
     * the office records it, then transferred. (features.cancel_subscription_enabled
     * turns even that off.)
     * @param array<string,mixed> $state
     */
    private function cancelHandoff(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $this->save($state, 'goodbye', $key);
        return $this->respond([
            $this->say('cancel_office', $lang),
            $this->xml->wait('1'),
            $this->say('transfer_to_office', $lang),
            $this->transferNumberVerb(),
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
        // The API returns every subscription, including ones that ended years
        // ago. The live ones are read first, the ended ones only when asked
        // for: nothing is hidden, and nothing buries the subscription the
        // caller actually called about.
        $current = [];
        $ended = [];
        foreach ($subs as $sub) {
            if (!is_array($sub)) {
                continue;
            }
            if ($this->isEndedStatus((string)($sub['status'] ?? ''))) {
                $ended[] = $sub;
            } else {
                $current[] = $sub;
            }
        }
        $ordered = array_merge($current, $ended);
        $state['subscriptions_ended_from'] = count($current);
        // Only what the list prompts read is kept on disk.
        $state['subscriptions'] = $this->slimSubscriptions($ordered);
        if ($subs === []) {
            // The gather below answers to `back`, so that is the saved step:
            // the step in the state is what runs, not the URL.
            $this->save($state, 'back', $key);
            return $this->respond([
                $this->say('no_subscriptions', $lang),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }
        // Friendly: say how many there are, then read the live ones out, then
        // ask. The ended ones are one key away, never read unasked.
        $verbs = [$this->say('subscriptions_header', $lang, ['count' => (string)count($subs)])];
        $read = $current !== [] ? $current : $ended;
        foreach (array_values($read) as $i => $sub) {
            $verbs[] = $this->say('subscription_list_item', $lang, [
                'number' => (string)($i + 1),
                'plan' => $this->planName($sub),
                'status' => $this->statusWord((string)($sub['status'] ?? '')),
                'end_note' => $this->subscriptionEndNote($sub),
            ]);
        }
        $hasEnded = $current !== [] && $ended !== [];
        if ($hasEnded) {
            $verbs[] = $this->say('subscription_list_more_ended', $lang);
        }
        // One key is enough for up to 9 subscriptions.
        $numDigits = count($subs) > 9 ? '2' : '1';
        $verbs[] = $this->gatherDtmf('sub_select', $numDigits, $hasEnded ? 'subscription_select_ended' : 'subscription_select', $lang);
        $this->save($state, 'sub_select', $key);
        return $this->respond($verbs);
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
        // Statuses the Dee Voch API actually sends: active, upcoming, paused,
        // inactive, canceled. The rest are older/longer spellings.
        return match ($status) {
            '', 'active' => 'active',
            'upcoming', 'scheduled', 'pending' => 'upcoming',
            'paused', 'hold', 'on_hold' => 'paused',
            'inactive', 'expired', 'ended', 'lapsed' => 'inactive',
            'canceled', 'cancelled' => 'canceled',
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
        // The API owns the rule: can.renew_now. The fallback below only applies
        // when the API did not send a can block.
        $can = $this->canDo($sub, 'renew_now');
        if ($can !== null) {
            return $can;
        }
        if (!empty($sub['auto_renew'])) {
            return false;
        }
        return strtolower((string)($sub['status'] ?? '')) === 'inactive';
    }

    /**
     * The API refused the session (it is good for 30 minutes): say so, throw
     * away everything that belonged to it, and verify again from the top. The
     * re-lookup goes through the same doors as a fresh call, so an account that
     * has since been closed is treated as a stranger rather than half-known.
     * @param array<string,mixed> $state
     */
    private function sessionExpired(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $verbs = [$this->say('session_expired', $lang)];
        $state['session_token'] = '';
        $state['customer_id'] = 0;
        // This is a new verification, not the continuation of the first one:
        // the guesses, the resends and the spelling attempts all start again.
        $state['verify_attempts'] = 0;
        $state['verify_email_tries'] = 0;
        $state['resends'] = 0;
        $state['codes_sent'] = 0;
        $state['code_buffer'] = '';
        // Re-verification may land on a different account: no card from the old
        // session may be charged after it.
        unset($state['cards_cache']);
        $state['add_card'] = [];
        // A card half-keyed into this session is not carried across a re-verify.
        unset($state['card_entry']);
        $this->save($state, 'lookup', $key);
        // The number to look up is the one whose account we already had: a
        // caller who keyed in their office number must not be looked up by the
        // phone in their hand (that is how a subscriber is asked for their
        // number twice) and must not be re-verified against the wrong account.
        $ani = trim((string)($state['verify_phone'] ?? ''));
        if ($ani === '') {
            $ani = (string)($state['ani'] ?? '');
        }
        if ($ani === '') {
            return $this->startCallerLookup($state, $key, 'not_customer_no_number', $verbs);
        }
        $res = $this->api->lookup($ani);
        if (!$res['ok']) {
            $verbs[] = $this->say('transfer_to_office', $lang);
            $verbs[] = $this->transferNumberVerb();
            $this->save($state, 'transfer', $key);
            return $this->respond($verbs);
        }
        $data = is_array($res['data']) ? $res['data'] : [];
        $state['has_email_on_file'] = (bool)($data['has_email_on_file'] ?? false);
        if (!($data['is_customer'] ?? false)) {
            return $this->startCallerLookup($state, $key, '', $verbs);
        }
        return $this->sendCode($state, 'phone', $key, '', $verbs, 'deferred');
    }

    /**
     * Can an address be changed on this line? A street address cannot be typed
     * on a keypad, so it needs speech recognition: features.address_change_enabled
     * turns the flow on, and features.address_change_needs_speech says the line
     * has Voice Services to dictate into. With either off the option is not
     * offered — rather than inviting a caller to say a street into a line that
     * cannot hear them (which is what the manual always said happened).
     */
    private function addressChangeReady(): bool
    {
        return (bool)$this->config->get('features.address_change_enabled', true)
            && (bool)$this->config->get('features.address_change_needs_speech', true);
    }

    /** Can main menu 2 do anything at all on this install? */
    private function cardMenuReady(): bool
    {
        return $this->cardEntryReady()
            || (bool)$this->config->get('features.card_on_file_enabled', true);
    }

    /** Has this subscription finished? The API's own statuses, not a guess. */
    private function isEndedStatus(string $status): bool
    {
        return in_array($this->statusWord($status), ['inactive', 'canceled'], true);
    }

    /** "It ends on 12 March." — or nothing at all when the API gave no date. */
    private function subscriptionEndNote(array $sub): string
    {
        $end = $this->fmtDate((string)($sub['end'] ?? ''));
        if ($end === '') {
            return '';
        }
        return $this->isEndedStatus((string)($sub['status'] ?? '')) ? 'It ended on ' . $end . '.' : 'It ends on ' . $end . '.';
    }

    /**
     * "Press 9 for the ones that have ended": read them, numbered on from the
     * live list so the same key selects either page.
     * @param array<string,mixed> $state
     */
    private function showEndedSubscriptions(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $subs = is_array($state['subscriptions'] ?? null) ? $state['subscriptions'] : [];
        $from = (int)($state['subscriptions_ended_from'] ?? 0);
        $ended = array_slice($subs, $from);
        if ($ended === []) {
            $this->save($state, 'sub_select', $key);
            return $this->respond([
                $this->say('no_subscriptions', $lang),
                $this->gatherDtmf('sub_select', '1', 'subscription_select', $lang),
            ]);
        }
        $verbs = [$this->say('subscription_list_ended_header', $lang)];
        foreach (array_values($ended) as $i => $sub) {
            $verbs[] = $this->say('subscription_list_item', $lang, [
                'number' => (string)($from + $i + 1),
                'plan' => $this->planName($sub),
                'status' => $this->statusWord((string)($sub['status'] ?? '')),
                'end_note' => $this->subscriptionEndNote($sub),
            ]);
        }
        $verbs[] = $this->gatherDtmf('sub_select', '1', 'subscription_select', $lang);
        $this->save($state, 'sub_select', $key);
        return $this->respond($verbs);
    }

    /** @param array<string,mixed> $state */
    private function stepSubSelect(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $subs = is_array($state['subscriptions'] ?? null) ? $state['subscriptions'] : [];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '9' && (int)($state['subscriptions_ended_from'] ?? 0) > 0 && (int)($state['subscriptions_ended_from'] ?? 0) < count($subs)) {
            return $this->showEndedSubscriptions($state, $key);
        }
        $index = (int)$digits - 1;
        if (!isset($subs[$index])) {
            $this->save($state, 'sub_select', $key);
            return $this->respond([
                $this->say('subscription_not_found', $lang),
                $this->gatherDtmf('sub_select', count($subs) > 9 ? '2' : '1', 'subscription_select', $lang),
            ]);
        }
        $state['subscription_id'] = (int)($subs[$index]['id'] ?? 0);
        $purpose = (string)($state['purpose'] ?? 'view');
        if ($purpose === 'address') {
            $state['address_draft'] = [];
            $state['address_mode'] = 'change';
            $this->save($state, 'addr_zip', $key);
            return $this->respond([
                $this->say('address_start', $lang),
                $this->gatherDtmf('addr_zip', '5', 'address_zip_prompt', $lang),
            ]);
        }
        if ($purpose === 'card') {
            return $this->showCardMenu($state, $key);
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
                // The subscription already knows what the next delivery costs
                // and when it is: never make the caller ask for a quote to
                // hear it.
                'renewal_price' => (string)($sub['renewal_price'] ?? ''),
                'next_renewal_date' => (string)($sub['next_renewal_date'] ?? ''),
                'currency' => (string)($sub['currency'] ?? ''),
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
            'renewal_price' => (string)($sub['renewal_price'] ?? ''),
            'next_renewal_date' => (string)($sub['next_renewal_date'] ?? ''),
            'currency' => (string)($sub['currency'] ?? ''),
            // The API's own eligibility flags — never re-implemented here.
            'can' => is_array($sub['can'] ?? null) ? [
                'renew_now' => (bool)($sub['can']['renew_now'] ?? false),
                'change_address' => (bool)($sub['can']['change_address'] ?? false),
                'change_auto_renew' => (bool)($sub['can']['change_auto_renew'] ?? false),
            ] : [],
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
            return $this->respond([
                $this->say($detailKey, $lang, $vars),
                $this->gatherDtmf('renew_now', '1', 'renew_now_prompt', $lang, $vars),
            ]);
        }

        $this->save($state, 'sub_action', $key);
        $verbs = [$this->say($detailKey, $lang, $vars)];
        // A live subscription already knows what the next delivery costs and
        // when it is: say that, then offer the choices that can actually run.
        // "Hear the renewal price" is only a real option once it has ended.
        $renewLine = $this->renewalLineVerb($sub, $lang);
        if ($renewLine !== null) {
            $verbs[] = $renewLine;
        }
        $verbs[] = $this->gatherDtmf('sub_action', '1', $this->subActionMenuKey($sub), $lang);
        return $this->respond($verbs);
    }

    /**
     * "It renews on 7 December for 399 USD" from the subscription itself, so
     * a caller never has to ask for a quote to hear what is coming.
     * @param array<string,mixed> $sub
     */
    private function renewalLineVerb(array $sub, string $lang): ?string
    {
        $date = $this->fmtDate((string)($sub['next_renewal_date'] ?? ''));
        $price = $this->fmtMoney($sub['renewal_price'] ?? '');
        $currency = (string)($sub['currency'] ?? '');
        if ($date === '' || $price === '') {
            return null;
        }
        if ($this->scriptEntry('sub_action_renewal_line', $lang) === null) {
            return null;
        }
        return $this->say('sub_action_renewal_line', $lang, [
            'date' => $date,
            'price' => $price,
            'currency' => $currency,
        ]);
    }

    /**
     * Which "what would you like to do" menu this subscription can honour:
     * the one with "hear the renewal price" only when it has ended.
     * @param array<string,mixed> $sub
     */
    private function subActionMenuKey(array $sub): string
    {
        return $this->isEndedStatus((string)($sub['status'] ?? '')) ? 'sub_action_menu' : 'sub_action_menu_active';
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
            $verbs = [$this->say($detailKey, $lang, $vars)];
            $renewLine = $this->renewalLineVerb($sub, $lang);
            if ($renewLine !== null) {
                $verbs[] = $renewLine;
            }
            $verbs[] = $this->gatherDtmf('sub_action', '1', $this->subActionMenuKey($sub), $lang);
            return $this->respond($verbs);
        }
        $this->save($state, 'renew_now', $key);
        return $this->respond([
            $this->errorPrompt('invalid_input', $lang, 'renew_now'),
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
        return $this->respond([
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
        $verbs = [$this->say('subscription_purpose', $lang, ['purpose' => $purpose])];
        $renewLine = $this->renewalLineVerb($sub, $lang);
        if ($renewLine !== null) {
            $verbs[] = $renewLine;
        }
        // Replay the menu after the description so the caller isn't stranded.
        $verbs[] = $this->gatherDtmf('sub_action', '1', $this->subActionMenuKey($sub), $lang);
        return $this->respond($verbs);
    }

    /** @param array<string,mixed> $state */
private function stepSubAction(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $sub = is_array($state['subscription_detail'] ?? null) ? $state['subscription_detail'] : [];
        // 1 = what the subscription includes
        if ($digits === '1') {
            return $this->stepSubPurpose($state, '', $key);
        }
        // 2 = change delivery address
        if ($digits === '2') {
            if (!$this->addressChangeReady()) {
                return $this->blockedResponse($state, $key, 'address_needs_speech');
            }
            if ($this->canDo($sub, 'change_address') === false) {
                return $this->blockedResponse($state, $key, 'address_not_allowed');
            }
            $state['purpose'] = 'address';
            $state['address_draft'] = [];
            $state['address_mode'] = 'change';
            $this->save($state, 'addr_zip', $key);
            return $this->respond([
                $this->say('address_start', $lang),
                $this->gatherDtmf('addr_zip', '5', 'address_zip_prompt', $lang),
            ]);
        }
        // 3 = auto renew
        if ($digits === '3') {
            return $this->showAutoMenu($state, $key);
        }
        // 4 = renewal price. Only a subscription that has ended can be quoted;
        // for a live one the price was already said, so it is repeated rather
        // than sent to an endpoint that would refuse.
        if ($digits === '4') {
            if (!$this->isEndedStatus((string)($sub['status'] ?? ''))) {
                $this->save($state, 'sub_action', $key);
                $verbs = [];
                $renewLine = $this->renewalLineVerb($sub, $lang);
                if ($renewLine !== null) {
                    $verbs[] = $this->say('subscription_purpose', $lang, ['purpose' => $this->describeSubscription($sub)]);
                    $verbs[] = $renewLine;
                } else {
                    $verbs[] = $this->say('renewal_not_allowed', $lang);
                }
                $verbs[] = $this->gatherDtmf('sub_action', '1', $this->subActionMenuKey($sub), $lang);
                return $this->respond($verbs);
            }
            return $this->showRenewal($state, $key);
        }
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits !== '5' && $digits !== '') {
            $this->save($state, 'sub_action', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'sub_action'),
                $this->gatherDtmf('sub_action', '1', $this->subActionMenuKey($sub), $lang),
            ]);
        }
        return $this->goMainMenu($state, $key);
    }

    // -- Add a subscription (existing customer, card on file) --------------
    //
    // Built on the documented shape (dev-verified 2026-12):
    //   GET  zones/{zip}                   -> zone + plans[] with cycle_id and price
    //   POST quote                         -> {subscriptions:[{zip, cycle_id, delivery}]}
    //   POST customers/{id}/subscriptions  -> {subscriptions:[…],
    //                                          card:{card_id:…}, expected_total:…}
    // The delivery address is required, and the card is a saved card id — this
    // code never sends, stores or asks for a card number.

    /**
     * Start of "add a subscription". The delivery ZIP comes first: it decides
     * which plans exist and it is part of the delivery the API wants. Nothing
     * is charged until the caller confirms the total.
     * @param array<string,mixed> $state
     */
    private function showAddZip(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $state['add_zip'] = '';
        $state['add_zone'] = [];
        $state['add_plans'] = [];
        $state['add_cycle'] = [];
        $state['add_quote'] = [];
        $state['add_card'] = [];
        $state['add_key'] = '';
        $state['address_draft'] = [];
        $state['address_mode'] = 'add';
        $this->save($state, 'add_zip', $key);
        $verbs = [];
        if ($this->scriptEntry('add_gift_line', $lang) !== null) {
            $verbs[] = $this->say('add_gift_line', $lang);
        }
        $verbs[] = $this->gatherDtmf('add_zip', '5', 'add_zip_prompt', $lang);
        return $this->respond($verbs);
    }

    /** @param array<string,mixed> $state */
    private function stepAddZip(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if (!preg_match('/^\d{5}$/', $digits)) {
            $this->save($state, 'add_zip', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'add_zip'),
                $this->gatherDtmf('add_zip', '5', 'add_zip_prompt', $lang),
            ]);
        }
        $res = $this->api->getZone($digits);
        if (!$res['ok']) {
            $code = (string)($res['error']['code'] ?? '');
            $status = (int)$res['status'];
            if ($code === 'session_required') {
                return $this->sessionExpired($state, $key);
            }
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            // 404 zip_not_served is the authoritative "we do not deliver
            // there": say so and stop, before any address is dictated.
            if ($code === 'zip_not_served' || $status === 404) {
                $this->logger->info($logFile, 'Add refused: ZIP not served', ['zip' => $digits]);
                return $this->blockedResponse($state, $key, 'add_zip_not_served', ['zip' => $digits]);
            }
            $this->logger->warning($logFile, 'Could not read the zone', [
                'zip' => $digits,
                'status' => $status,
                'error_code' => $code,
            ]);
            return $this->blockedResponse($state, $key, 'add_zip_failed');
        }
        $zone = is_array($res['data']) ? $res['data'] : [];
        $plans = $this->addPlans($zone, $digits);
        if ($plans === []) {
            $this->logger->warning($logFile, 'The zone has no usable plans', ['zip' => $digits]);
            return $this->blockedResponse($state, $key, 'add_no_plans');
        }
        $city = trim((string)($zone['city'] ?? ''));
        $zoneState = trim((string)($zone['state'] ?? ''));
        $start = trim((string)($zone['first_start_week'] ?? ''));
        if ($start === '') {
            $weeks = $this->listOfArrays($zone['start_weeks'] ?? []);
            $start = trim((string)($weeks[0]['date'] ?? ''));
        }
        $state['add_zip'] = $digits;
        $state['add_zone'] = [
            'city' => $city,
            'state' => $zoneState,
            'currency' => strtoupper((string)($zone['currency'] ?? '')),
            'start' => $start,
        ];
        $state['address_draft'] = [
            'zip' => $digits,
            'city' => $city,
            'state' => $zoneState,
            'address_line_1' => '',
            'address_line_2' => '',
        ];
        $state['address_mode'] = 'add';
        $state['add_plans'] = $plans;
        $state['add_start_weeks'] = $this->addStartWeeks($zone);
        $state['add_start'] = '';
        $state['add_quote'] = [];
        $state['add_key'] = '';
        $verbs = [];
        if ($city !== '' && $zoneState !== '') {
            $verbs[] = $this->say('address_zip_found', $lang, ['zip' => $digits, 'city' => $city, 'state' => $zoneState]);
        }
        $verbs[] = $this->xml->gather(
            $this->xml->actionUrl('add_plan'),
            $this->gatherAttrs('add_plan', '1', $lang, [
                'timeout' => (string)$this->config->get('gather.timeout_seconds', '8'),
            ]),
            $this->planLines($plans, 'add_plans_header', 'add_plan_prompt', $lang)
        );
        $this->save($state, 'add_plan', $key);
        return $this->respond($verbs);
    }

    /**
     * The cycles a zone sells, as the prompts need them. The API returns
     * `plans[]` with a per-cycle `cycle_id`, `name` and `price`; a row without
     * a cycle id cannot be ordered, so it is skipped rather than read out.
     * @param array<string,mixed> $zone
     * @return list<array<string,mixed>>
     */
    private function addPlans(array $zone, string $zip): array
    {
        $rows = [];
        foreach (['plans', 'cycles', 'subscriptions'] as $wrapper) {
            if (isset($zone[$wrapper]) && is_array($zone[$wrapper])) {
                $rows = $this->listOfArrays($zone[$wrapper]);
                break;
            }
        }
        $currency = strtoupper((string)($zone['currency'] ?? ''));
        // 9 is the main menu, so at most eight cycles fit on the keypad.
        $max = min(8, max(1, (int)$this->config->get('subscription.max_plans', 5)));
        $out = [];
        foreach ($rows as $row) {
            $cycleId = (int)($row['cycle_id'] ?? $row['cycleId'] ?? 0);
            if ($cycleId <= 0) {
                continue;
            }
            $name = trim((string)($row['name'] ?? $row['title'] ?? ''));
            if ($name === '') {
                continue;
            }
            $out[] = [
                'cycle_id' => $cycleId,
                'name' => $name,
                'price' => (string)($row['price'] ?? $row['amount'] ?? ''),
                'currency' => $currency !== '' ? $currency : strtoupper((string)($row['currency'] ?? '')),
                'weeks' => (int)($row['weeks'] ?? 0),
                'issues' => (int)($row['publications'] ?? 0),
                // The zone only states a saving on some cycles; 0 means "not
                // stated", never "no saving".
                'percent_saved' => is_numeric($row['percent_saved'] ?? null) ? (int)$row['percent_saved'] : 0,
                'auto_renew_required' => !empty($row['auto_renew_required']),
                'zip' => $zip,
            ];
            if (count($out) >= $max) {
                break;
            }
        }
        return $out;
    }

    /** @return array<string,string> */
    private function planVars(array $plan, int $number): array
    {
        return [
            'number' => (string)$number,
            'plan' => (string)($plan['name'] ?? ''),
            'price' => $this->fmtMoney($plan['price'] ?? ''),
            'currency' => (string)($plan['currency'] ?? ''),
            'weeks' => (string)(int)($plan['weeks'] ?? 0),
            'issues' => (string)(int)($plan['issues'] ?? 0),
            'percent_saved' => (string)(int)($plan['percent_saved'] ?? 0),
        ];
    }

    /**
     * How to read one cycle out. The zone states the term (and, on some cycles,
     * the saving); a script that has the richer line is used, otherwise the
     * plain line is said. A missing key falls back instead of being read out as
     * its own name.
     * @param array<string,mixed> $plan
     */
    private function planItemVerb(array $plan, int $number, string $lang): string
    {
        if ((int)($plan['percent_saved'] ?? 0) > 0 && $this->scriptEntry('add_plan_item_saved', $lang) !== null) {
            return 'add_plan_item_saved';
        }
        if ((int)($plan['weeks'] ?? 0) > 0 && $this->scriptEntry('add_plan_item_weeks', $lang) !== null) {
            return 'add_plan_item_weeks';
        }
        return 'add_plan_item';
    }

    /**
     * Which cycle the caller picked: then the delivery address, because the
     * quote is priced for a specific address and cycle together.
     * @param array<string,mixed> $state
     */
    private function stepAddPlan(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $plans = is_array($state['add_plans'] ?? null) ? $state['add_plans'] : [];
        if ($digits === '9') {
            return $this->goMainMenu($state, $key);
        }
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '') {
            // Nothing pressed: repeat the list, do not leave the caller on a
            // screen with no prompt.
            return $this->showAddPlans($state, $key);
        }
        $index = (int)$digits - 1;
        if (!isset($plans[$index])) {
            $this->save($state, 'add_plan', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'add_plan'),
                $this->gatherDtmf('add_plan', '1', 'add_plan_prompt', $lang),
            ]);
        }
        $state['add_cycle'] = $plans[$index];
        $state['add_quote'] = [];
        $state['add_key'] = '';
        $state['add_card'] = [];
        if ($this->shouldAskStart($state)) {
            return $this->showAddStart($state, $key);
        }
        return $this->respond($this->beginAddAddress($state, $key));
    }

    /**
     * The start weeks the zone publishes, as {date, label}. Only rows with a
     * real date are kept: a week the API cannot start on is not a choice.
     * @param array<string,mixed> $zone
     * @return list<array{date:string,label:string}>
     */
    private function addStartWeeks(array $zone): array
    {
        $out = [];
        foreach ($this->listOfArrays($zone['start_weeks'] ?? []) as $row) {
            $date = trim((string)($row['date'] ?? ''));
            if ($date === '' || strtotime($date) === false) {
                continue;
            }
            // Labels often carry the date again ("... - 2026-12-07"); the date
            // is spoken from `date`, so only the name is kept.
            $label = trim((string)($row['label'] ?? ''));
            $label = trim((string)preg_replace('/[\s\-–—,:]*\d{4}-\d{2}-\d{2}\s*$/u', '', $label));
            $out[] = ['date' => $date, 'label' => $label];
        }
        return $out;
    }

    /**
     * Is there a real choice of start week? Off by default: the first week is
     * what the API starts on anyway, and a caller who does not care should not
     * be made to answer one more question.
     * @param array<string,mixed> $state
     */
    private function shouldAskStart(array $state): bool
    {
        if (!(bool)$this->config->get('subscription.ask_start', false)) {
            return false;
        }
        $weeks = is_array($state['add_start_weeks'] ?? null) ? $state['add_start_weeks'] : [];
        return count($weeks) > 1;
    }

    /**
     * "Which week should it start?" — one entry per start week the zone offers.
     * @param array<string,mixed> $state
     */
    private function showAddStart(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $weeks = is_array($state['add_start_weeks'] ?? null) ? $state['add_start_weeks'] : [];
        $cap = max(0, (int)$this->config->get('subscription.max_start_weeks', 0));
        if ($cap > 0) {
            // 8 weeks is all the keypad has room for beside 9 and 0.
            $weeks = array_slice($weeks, 0, min(8, $cap));
        }
        $verbs = [$this->xml->gather(
            $this->xml->actionUrl('add_start'),
            $this->gatherAttrs('add_start', '1', $lang, [
                'timeout' => (string)$this->config->get('gather.timeout_seconds', '8'),
            ]),
            $this->startWeekLines($weeks, $lang, 'add_start_header', 'add_start_prompt')
        )];
        $this->save($state, 'add_start', $key);
        return $this->respond($verbs);
    }

    /**
     * The chosen start week, then the delivery address.
     * @param array<string,mixed> $state
     */
    private function stepAddStart(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $weeks = is_array($state['add_start_weeks'] ?? null) ? $state['add_start_weeks'] : [];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '9') {
            return $this->showAddPlans($state, $key);
        }
        if ($digits === '') {
            return $this->showAddStart($state, $key);
        }
        $index = (int)$digits - 1;
        if (!isset($weeks[$index])) {
            $this->save($state, 'add_start', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'add_start'),
                $this->gatherDtmf('add_start', '1', 'add_start_prompt', $lang),
            ]);
        }
        $state['add_start'] = (string)$weeks[$index]['date'];
        $verbs = [$this->say('add_start_chosen', $lang, ['date' => $this->fmtDate($state['add_start'])])];
        foreach ($this->beginAddAddress($state, $key) as $verb) {
            $verbs[] = $verb;
        }
        $this->save($state, 'addr_line1', $key);
        return $this->respond($verbs);
    }

    /**
     * The verbs that ask for the delivery address, and the state that goes with
     * them. Shared by the plan step and the start-week step so both always leave
     * the call on the same prompt.
     * @param array<string,mixed> $state
     * @return list<string>
     */
    private function beginAddAddress(array $state, string $key): array
    {
        $lang = (string)$state['language'];
        $state['address_mode'] = 'add';
        $draft = is_array($state['address_draft'] ?? null) ? $state['address_draft'] : [];
        $draft['zip'] = (string)($state['add_zip'] ?? ($draft['zip'] ?? ''));
        $state['address_draft'] = $draft;
        $this->save($state, 'addr_line1', $key);
        return [
            $this->say('add_address_start', $lang),
            $this->gatherSpeech('addr_line1', 'address_line1_prompt', $lang),
        ];
    }

    /**
     * Re-read the cycles already in call state (no API call: the zone is not
     * re-fetched). Used after "pick another plan" and on silence.
     * @param array<string,mixed> $state
     */
    private function showAddPlans(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $plans = is_array($state['add_plans'] ?? null) ? $state['add_plans'] : [];
        if ($plans === []) {
            return $this->showAddZip($state, $key);
        }
        $verbs = [$this->xml->gather(
            $this->xml->actionUrl('add_plan'),
            $this->gatherAttrs('add_plan', '1', $lang, [
                'timeout' => (string)$this->config->get('gather.timeout_seconds', '8'),
            ]),
            $this->planLines($plans, 'add_plans_header', 'add_plan_prompt', $lang)
        )];
        $this->save($state, 'add_plan', $key);
        return $this->respond($verbs);
    }

    /**
     * Price the chosen cycle for the address the caller just gave and show the
     * confirm screen. Nothing is charged here. $prefix says an extra line
     * first (used when the total moved between the quote and the charge).
     * @param array<string,mixed> $state
     */
    private function startAddQuote(array $state, string $key, string $prefix = ''): string
    {
        $lang = (string)$state['language'];
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        $customerId = (int)($state['customer_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        $cycle = is_array($state['add_cycle'] ?? null) ? $state['add_cycle'] : [];
        if ($customerId <= 0 || $token === '' || $cycle === []) {
            return $this->transfer($state, $key);
        }
        $res = $this->api->quote($this->addQuoteBody($cycle, $state), $token);
        if (!$res['ok']) {
            $code = (string)($res['error']['code'] ?? '');
            // The quote is the first call that needs the caller's session, so
            // this is where an expired (or refused) session shows up. Re-verify
            // rather than blaming the address.
            if (in_array($code, ['session_required', 'not_your_account', 'invalid_session', 'session_expired'], true)
                || (int)$res['status'] === 401
                || (int)$res['status'] === 403) {
                return $this->sessionExpired($state, $key);
            }
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            if ($code === 'zip_not_served') {
                return $this->blockedResponse($state, $key, 'add_zip_not_served', ['zip' => (string)($state['add_zip'] ?? '')]);
            }
            $this->logger->warning($logFile, 'Add-subscription quote failed', [
                'status' => (int)$res['status'],
                'error_code' => $code,
                'cycle_id' => (int)($cycle['cycle_id'] ?? 0),
            ]);
            // The address is the part the caller can fix, so ask for it again
            // instead of ending the call.
            $this->save($state, 'addr_line1', $key);
            return $this->respond([
                $this->say('add_quote_failed', $lang, ['message' => (string)($res['error']['message'] ?? '')]),
                $this->gatherSpeech('addr_line1', 'address_line1_prompt', $lang),
            ]);
        }
        $quote = $this->addQuoteFromData(is_array($res['data']) ? $res['data'] : [], $cycle, $state, $res['warnings']);
        return $this->showAddQuote($state, $key, $quote, $prefix);
    }

    /**
     * Quote body: the documented `subscriptions[]` shape plus the customer the
     * price is for.
     * @param array<string,mixed> $cycle
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function addQuoteBody(array $cycle, array $state): array
    {
        $body = $this->config->get('subscription.quote_body', []);
        $body = is_array($body) ? $body : [];
        $customerId = (int)($state['customer_id'] ?? 0);
        if ((bool)$this->config->get('subscription.send_customer_id', true) && $customerId > 0) {
            $body['customer_id'] = $customerId;
        }
        $body['subscriptions'] = [$this->subscriptionRequest($cycle, $state, false)];
        return $body;
    }

    /**
     * One entry of `subscriptions[]`: where it is delivered and which cycle.
     * `start` and `auto_renew` are only meaningful on create.
     * @param array<string,mixed> $cycle
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function subscriptionRequest(array $cycle, array $state, bool $forCreate): array
    {
        $draft = is_array($state['address_draft'] ?? null) ? $state['address_draft'] : [];
        $zip = (string)($draft['zip'] ?? ($state['add_zip'] ?? ''));
        $delivery = [
            'address_line_1' => (string)($draft['address_line_1'] ?? ''),
            'city' => (string)($draft['city'] ?? ''),
            'state' => (string)($draft['state'] ?? ''),
            'zip' => $zip,
        ];
        $line2 = trim((string)($draft['address_line_2'] ?? ''));
        if ($line2 !== '') {
            $delivery['address_line_2'] = $line2;
        }
        $sub = [
            'zip' => $zip,
            'cycle_id' => (int)($cycle['cycle_id'] ?? 0),
            'delivery' => $delivery,
        ];
        if ($forCreate) {
            $start = $this->addStartDate($state);
            if ($start !== '') {
                $sub['start'] = $start;
            }
            $sub['auto_renew'] = $this->addAutoRenew($cycle);
        }
        return $sub;
    }

    /**
     * The start date to send: the zone's next start week by default (the API
     * publishes them), the date the caller heard, an explicit date from config,
     * or nothing at all ('' = let the API pick).
     * @param array<string,mixed> $state
     */
    private function addStartDate(array $state): string
    {
        $mode = (string)$this->config->get('subscription.start', 'quote');
        if ($mode === '') {
            return '';
        }
        $zone = is_array($state['add_zone'] ?? null) ? $state['add_zone'] : [];
        $quote = is_array($state['add_quote'] ?? null) ? $state['add_quote'] : [];
        if ($mode === 'quote') {
            // The week the caller picked wins over everything: it is the date
            // they heard on the confirm screen.
            $chosen = (string)($state['add_start'] ?? '');
            if ($chosen !== '') {
                return $chosen;
            }
            // Otherwise the date the caller actually heard. A quote that carries
            // no start falls back to the zone's next start week rather than
            // sending nothing.
            $start = (string)($quote['start'] ?? '');
            return $start !== '' ? $start : (string)($zone['start'] ?? '');
        }
        if ($mode === 'zone') {
            return (string)($zone['start'] ?? '');
        }
        return $mode; // literal YYYY-MM-DD
    }

    /**
     * Some cycles can only be sold with auto renew on (the zone says so);
     * config can force it either way.
     * @param array<string,mixed> $cycle
     */
    private function addAutoRenew(array $cycle): bool
    {
        $forced = $this->config->get('subscription.auto_renew', null);
        if (is_bool($forced)) {
            return $forced;
        }
        return !empty($cycle['auto_renew_required']);
    }

    /**
     * Normalise a quote for the prompts. The documented response carries the
     * totals and `subscriptions[]`; the total's exact field name is not
     * documented, so the usual spellings are accepted and, failing those, the
     * subscriptions are added up.
     * @param array<string,mixed> $data
     * @param array<string,mixed> $cycle
     * @param array<string,mixed> $state
     * @param list<string> $warnings
     * @return array<string,mixed>
     */
    private function addQuoteFromData(array $data, array $cycle, array $state, array $warnings): array
    {
        $subs = $this->listOfArrays($data['subscriptions'] ?? $data['items'] ?? []);
        $first = $subs[0] ?? [];
        $zone = is_array($state['add_zone'] ?? null) ? $state['add_zone'] : [];
        $total = $this->quoteTotal($data, $subs, (string)($cycle['price'] ?? ''));
        // A per-line promo note is spoken in the existing {warnings} slot, so a
        // discount or a "first delivery on us" is never silent.
        $notes = $warnings;
        foreach ($subs as $line) {
            $promo = trim((string)($line['promo_note'] ?? ''));
            if ($promo !== '' && !in_array($promo, $notes, true)) {
                $notes[] = $promo;
            }
        }
        return [
            'plan' => (string)($cycle['name'] ?? ''),
            'cycle_id' => (int)($cycle['cycle_id'] ?? 0),
            'price' => $total,
            'amount' => $this->moneyKey($total),
            'currency' => strtoupper((string)($data['currency'] ?? ($first['currency'] ?? ($zone['currency'] ?? '')))),
            'start' => (string)($data['start'] ?? ($first['start'] ?? ($zone['start'] ?? ''))),
            'end' => (string)($data['end'] ?? ($first['end'] ?? '')),
            // Does the API want a card for this subscription? Absent = yes.
            'card_required' => !array_key_exists('card_required', $data) || (bool)$data['card_required'],
            // A discount is spoken as its own line, not folded silently into
            // the total the caller is asked to agree to.
            'discount' => (string)($data['discount'] ?? ($first['discount'] ?? '')),
            'warnings' => $notes,
            'address' => '',
            'card' => '',
        ];
    }

    /**
     * The total the quote is for: a top-level total when the API sends one,
     * otherwise the sum of the subscription lines, otherwise the cycle price.
     * @param array<string,mixed> $data
     * @param list<array<string,mixed>> $subs
     */
    private function quoteTotal(array $data, array $subs, string $fallback): string
    {
        foreach (['expected_total', 'total', 'grand_total', 'amount', 'subtotal', 'price'] as $field) {
            if (isset($data[$field]) && is_numeric($data[$field])) {
                return (string)$data[$field];
            }
        }
        $sum = 0.0;
        $found = false;
        foreach ($subs as $sub) {
            foreach (['expected_total', 'total', 'price', 'amount'] as $field) {
                if (isset($sub[$field]) && is_numeric($sub[$field])) {
                    $sum += (float)$sub[$field];
                    $found = true;
                    break;
                }
            }
        }
        if ($found) {
            return (string)round($sum, 2);
        }
        return $fallback;
    }

    /**
     * The confirm screen: the price, the dates, the address it will be
     * delivered to, and the card that will be charged. One key confirms.
     * @param array<string,mixed> $state
     * @param array<string,mixed> $quote
     */
    private function showAddQuote(array $state, string $key, array $quote, string $prefix = ''): string
    {
        $lang = (string)$state['language'];
        $cardInfo = $this->usableCards($state);
        if ($cardInfo['reason'] === 'session') {
            return $this->sessionExpired($state, $key);
        }
        if ($cardInfo['cards'] === []) {
            $reason = $cardInfo['reason'] === 'expired' ? 'add_card_expired' : 'add_no_card';
            if (($quote['card_required'] ?? true) === false) {
                // The API would sell this cycle without a card, but there is no
                // prompt (and no tested body) for a card-free create, so the
                // office takes it rather than the IVR guessing.
                $this->logger->warning(
                    (string)$this->config->get('logging.ivr_log', 'ivr.log'),
                    'Quote needs no card but the account has none: handing over',
                    ['cycle_id' => (int)($quote['cycle_id'] ?? 0)]
                );
            }
            if ($this->cardEntryReady()) {
                // The caller can finish this themselves: take a card, then come
                // straight back to this screen.
                return $this->showCardOffer($state, $key, $quote, $reason);
            }
            return $this->blockedResponse($state, $key, $reason);
        }
        $usable = $cardInfo['cards'];
        $card = is_array($state['add_card'] ?? null) ? $state['add_card'] : [];
        $ids = [];
        foreach ($usable as $row) {
            $ids[] = (int)$row['id'];
        }
        if ($card === [] || !in_array((int)($card['id'] ?? 0), $ids, true)) {
            // Two cards and no pin: ask instead of guessing which one to charge.
            if ($this->shouldAskWhichCard($usable)) {
                return $this->showAddCardMenu($state, $key, $quote, $prefix, $usable);
            }
            $picked = $this->pickCard($usable);
            if ($picked === null) {
                return $this->blockedResponse($state, $key, 'add_no_card');
            }
            $card = $picked;
        }
        $quote['card'] = (string)($card['last_four'] ?? '');
        $state['add_card'] = $card;
        // A start week the caller picked replaces the quote's start, and its end
        // date no longer describes the subscription, so it is not read out.
        $chosenStart = (string)($state['add_start'] ?? '');
        if ($chosenStart !== '') {
            $quote['start'] = $chosenStart;
            $quote['end'] = '';
        }
        $state['add_quote'] = $quote;
        // A new confirmation screen is a new charge decision, so it gets a new
        // key. Retries inside addSubscription() reuse it.
        $state['add_key'] = $this->newAddKey();
        $vars = $this->addQuoteVars($quote, []);
        $verbs = [];
        if ($prefix !== '') {
            $verbs[] = $this->say($prefix, $lang, $vars);
        }
        $verbs[] = $this->say($this->addDatesScript('add_quote', $quote), $lang, $vars);
        $draft = is_array($state['address_draft'] ?? null) ? $state['address_draft'] : [];
        $address = $this->fmtAddress($draft);
        if ($address !== '') {
            $verbs[] = $this->say('add_delivery', $lang, ['address' => $address]);
        }
        // A cycle that renews itself must be said out loud: the create sends
        // auto_renew on for those plans, so the caller has to hear it before
        // pressing 1.
        $cycle = is_array($state['add_cycle'] ?? null) ? $state['add_cycle'] : [];
        if ($cycle !== [] && $this->addAutoRenew($cycle)) {
            $verbs[] = $this->say('add_renews_note', $lang);
        }
        $prompt = $quote['card'] === '' ? 'add_confirm_prompt_generic' : 'add_confirm_prompt';
        $verbs[] = $this->gatherDtmf('add_confirm', '1', $prompt, $lang, ['card' => (string)$quote['card']]);
        $this->save($state, 'add_confirm', $key);
        return $this->respond($verbs);
    }

    /** @return array<string,string> */
    private function addQuoteVars(array $quote, array $plan): array
    {
        $name = (string)($quote['plan'] ?? '');
        if ($name === '') {
            $name = (string)($plan['name'] ?? '');
        }
        return [
            'plan' => $name,
            'price' => $this->fmtMoney($quote['price'] ?? ''),
            'currency' => (string)($quote['currency'] ?? ''),
            'start' => $this->fmtDate((string)($quote['start'] ?? '')),
            'end' => $this->fmtDate((string)($quote['end'] ?? '')),
            'warnings' => implode(' ', is_array($quote['warnings'] ?? null) ? $quote['warnings'] : []),
            'card' => '',
        ];
    }

    /**
     * Quotes rarely carry both dates. Pick the prompt that matches, so a
     * missing end date is never read out as "runs to ."
     * @param array<string,mixed> $quote
     */
    private function addDatesScript(string $base, array $quote): string
    {
        $start = (string)($quote['start'] ?? '');
        $end = (string)($quote['end'] ?? '');
        if ($start !== '' && $end !== '') {
            return $base;
        }
        if ($start !== '') {
            return $base . '_start';
        }
        return $base . '_simple';
    }

    /**
     * The cards that can be charged: saved ids from the customer record, never
     * numbers. Fetched once per call (GET customers/{id}) and cached as ids,
     * last four and expiry only.
     * @param array<string,mixed> $state
     * @return array{cards:list<array<string,mixed>>,reason:string} reason: ok|none|expired|session
     */
    private function usableCards(array &$state): array
    {
        $cards = is_array($state['cards_cache'] ?? null) ? $state['cards_cache'] : null;
        if ($cards === null) {
            $customerId = (int)($state['customer_id'] ?? 0);
            $token = (string)($state['session_token'] ?? '');
            if ($customerId <= 0 || $token === '') {
                return ['cards' => [], 'reason' => 'none'];
            }
            $res = $this->api->getCustomer($customerId, $token);
            if (!$res['ok']) {
                $code = (string)($res['error']['code'] ?? '');
                if (in_array($code, ['session_required', 'not_your_account'], true) || (int)$res['status'] === 401 || (int)$res['status'] === 403) {
                    return ['cards' => [], 'reason' => 'session'];
                }
                return ['cards' => [], 'reason' => 'none'];
            }
            $data = is_array($res['data']) ? $res['data'] : [];
            $cards = [];
            foreach ($this->listOfArrays($data['cards'] ?? []) as $row) {
                $id = (int)($row['id'] ?? $row['card_id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $cards[] = [
                    'id' => $id,
                    'last_four' => (string)($row['last_four'] ?? $row['last4'] ?? ''),
                    'brand' => (string)($row['brand'] ?? $row['type'] ?? $row['card_type'] ?? ''),
                    'expired' => !empty($row['expired']),
                    'default' => !empty($row['default']) || !empty($row['is_default']) || !empty($row['primary']),
                ];
            }
            // Only ids, last four and expiry are kept on disk — never the
            // customer payload they came in.
            $state['cards_cache'] = $cards;
        }
        $usable = [];
        foreach ($cards as $card) {
            if (empty($card['expired'])) {
                $usable[] = $card;
            }
        }
        if ($usable !== []) {
            return ['cards' => $usable, 'reason' => 'ok'];
        }
        return ['cards' => [], 'reason' => $cards === [] ? 'none' : 'expired'];
    }

    /**
     * Which card to use without asking: `subscription.card_id` when pinned, the
     * card flagged default, otherwise the first unexpired one.
     * @param list<array<string,mixed>> $usable
     * @return array<string,mixed>|null
     */
    private function pickCard(array $usable): ?array
    {
        $pinned = (int)$this->config->get('subscription.card_id', 0);
        if ($pinned > 0) {
            foreach ($usable as $card) {
                if ((int)$card['id'] === $pinned) {
                    return $card;
                }
            }
        }
        foreach ($usable as $card) {
            if (!empty($card['default'])) {
                return $card;
            }
        }
        return $usable[0] ?? null;
    }

    /**
     * Two named cards and no pin: the caller picks. A card with no last four
     * cannot be read out, so it does not count towards "there is a choice".
     * @param list<array<string,mixed>> $usable
     */
    private function shouldAskWhichCard(array $usable): bool
    {
        if ((int)$this->config->get('subscription.card_id', 0) > 0) {
            return false;
        }
        if (!(bool)$this->config->get('subscription.ask_card', true)) {
            return false;
        }
        $named = 0;
        foreach ($usable as $card) {
            if (trim((string)($card['last_four'] ?? '')) !== '') {
                $named++;
            }
        }
        return $named > 1;
    }

    /**
     * "Which card?" — one entry per stored card, named by its last four. The
     * quote is kept in call state so the confirm screen can follow without
     * pricing it again.
     * @param array<string,mixed> $state
     * @param array<string,mixed> $quote
     * @param list<array<string,mixed>> $usable
     */
    private function showAddCardMenu(array $state, string $key, array $quote, string $prefix, array $usable): string
    {
        $lang = (string)$state['language'];
        $state['add_quote'] = $quote;
        $state['add_card_prefix'] = $prefix;
        $state['add_card_options'] = [];
        $verbs = [$this->say('add_card_header', $lang)];
        foreach (array_values($usable) as $index => $card) {
            $lastFour = trim((string)($card['last_four'] ?? ''));
            $state['add_card_options'][] = ['id' => (int)$card['id'], 'last_four' => $lastFour];
            // The brand is part of how a person recognises their card; a bare
            // "ending in 4242" makes the caller guess.
            $key2 = $lastFour === '' ? 'add_card_item_plain' : 'add_card_item';
            $verbs[] = $this->say($key2, $lang, [
                'number' => (string)($index + 1),
                'card' => $lastFour,
                'last_four' => $lastFour,
                'brand' => $this->cardBrandName((string)($card['brand'] ?? '')),
            ]);
        }
        $verbs[] = $this->gatherDtmf('add_card', '1', 'add_card_menu', $lang);
        $this->save($state, 'add_card', $key);
        return $this->respond($verbs);
    }

    /**
     * The caller's card choice, then the confirm screen.
     * @param array<string,mixed> $state
     */
    private function stepAddCard(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $options = is_array($state['add_card_options'] ?? null) ? $state['add_card_options'] : [];
        $quote = is_array($state['add_quote'] ?? null) ? $state['add_quote'] : [];
        $prefix = (string)($state['add_card_prefix'] ?? '');
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '9') {
            return $this->showAddPlans($state, $key);
        }
        if ($options === []) {
            // Nothing to choose from any more: price it again from scratch.
            return $this->showAddZip($state, $key);
        }
        if ($digits === '') {
            $usable = [];
            foreach ($options as $option) {
                $usable[] = ['id' => (int)$option['id'], 'last_four' => (string)$option['last_four']];
            }
            return $this->showAddCardMenu($state, $key, $quote, $prefix, $usable);
        }
        $index = (int)$digits - 1;
        if (!isset($options[$index])) {
            $this->save($state, 'add_card', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'add_card'),
                $this->gatherDtmf('add_card', '1', 'add_card_menu', $lang),
            ]);
        }
        $state['add_card'] = [
            'id' => (int)$options[$index]['id'],
            'last_four' => (string)$options[$index]['last_four'],
        ];
        $state['add_card_prefix'] = '';
        return $this->showAddQuote($state, $key, $quote, $prefix);
    }

    // -- Adding a card (existing customer) -------------------------------
    // The only place a card number is ever collected. Everything is keyed on
    // the keypad, never spoken, and the digits live in call state for the two
    // or three screens it takes to collect them — never in a log line, never in
    // a prompt, and wiped the moment the API answers. Off unless
    // features.card_taking_enabled is on, and (unless explicitly allowed) only
    // when the state file is encrypted at rest.

    /**
     * Why card entry cannot run on this call: '' when it can, else one of
     * 'off' (the feature is not switched on), 'no_key' (state.encryption_key is
     * empty), 'no_sodium' (a key is set but the sodium extension is missing).
     *
     * The distinction matters because "we cannot take card details" is the one
     * thing a caller hears for all three, and an operator who has just set
     * features.card_taking_enabled = true needs to know which half is missing.
     * Card numbers are never held in a state file that is not encrypted, unless
     * cards.allow_unencrypted_state says so out loud (local testing only).
     */
    private function cardEntryBlocker(): string
    {
        if (!(bool)$this->config->get('features.card_taking_enabled', false)) {
            return 'off';
        }
        if ($this->state->encryptionUsable()) {
            return '';
        }
        if ((bool)$this->config->get('cards.allow_unencrypted_state', false)) {
            return '';
        }
        return $this->state->isEncrypted() ? 'no_sodium' : 'no_key';
    }

    /** Is card entry switched on, and can the digits be held safely? */
    private function cardEntryReady(): bool
    {
        $blocker = $this->cardEntryBlocker();
        if ($blocker !== '' && $blocker !== 'off') {
            // Say it in the log once per screen: the caller only ever hears
            // "we cannot take card details", which is true for three very
            // different reasons.
            $this->logger->info($this->cardLog(), 'Card entry refused on this call', [
                'reason' => $blocker === 'no_key'
                    ? 'state.encryption_key is empty'
                    : 'state.encryption_key is set but the sodium extension is missing',
            ]);
        }
        return $blocker === '';
    }

    /** @param array<string,mixed> $state */
    private function cardLog(): string
    {
        return (string)$this->config->get('logging.ivr_log', 'ivr.log');
    }

    /**
     * Start collecting a card. $after says what happens once it is stored:
     * 'menu' (back to the main menu) or 'add' (carry on with the subscription
     * that needed it).
     * @param array<string,mixed> $state
     */
    private function startCardEntry(array $state, string $key, string $after, string $leadKey = ''): string
    {
        $lang = (string)$state['language'];
        $verbs = [];
        if ($leadKey !== '' && $this->scriptEntry($leadKey, $lang) !== null) {
            $verbs[] = $this->say($leadKey, $lang);
        }
        $state['card_entry'] = [];
        $state['card_attempts'] = 0;
        $state['card_after'] = $after;
        $this->save($state, 'card_number', $key);
        $verbs[] = $this->gatherCardDigits('card_number', 'card_number_prompt', $lang);
        return $this->respond($verbs);
    }

    /**
     * A gather for card digits. The length differs (15 digits for American
     * Express, 16 for the rest), so no numDigits is set: the caller ends the
     * entry with pound, or by pausing.
     * @param array<string,string> $vars
     */
    private function gatherCardDigits(string $step, string $promptKey, string $lang, string $digits = '', array $vars = []): string
    {
        return $this->gatherDtmf($step, $digits, $promptKey, $lang, $vars, [], [
            'timeout' => (string)$this->config->get('cards.timeout', '6'),
            'digitEndTimeout' => (string)$this->config->get('cards.digit_end_timeout', '5'),
        ]);
    }

    /**
     * Say what was wrong and ask again, up to cards.max_attempts. After that the
     * office takes the call: a caller fighting the keypad should not be left in
     * a loop with their card.
     * @param array<string,mixed> $state
     */
    private function cardRetry(array $state, string $key, string $step, string $promptKey, string $sayKey, array $vars = []): string
    {
        $lang = (string)$state['language'];
        $max = max(1, (int)$this->config->get('cards.max_attempts', 3));
        $attempts = (int)($state['card_attempts'] ?? 0) + 1;
        $state['card_attempts'] = $attempts;
        if ($attempts >= $max) {
            unset($state['card_entry']);
            return $this->blockedResponse($state, $key, 'card_entry_failed');
        }
        $vars['attempts_left'] = (string)max(0, $max - $attempts);
        $this->save($state, $step, $key);
        return $this->respond([
            $this->say($sayKey, $lang, $vars),
            $this->gatherCardDigits($step, $promptKey, $lang),
        ]);
    }

    /**
     * The "no card on file" offer: add one now, or speak to the office.
     * @param array<string,mixed> $state
     * @param array<string,mixed> $quote
     */
    private function showCardOffer(array $state, string $key, array $quote, string $reason): string
    {
        $lang = (string)$state['language'];
        $state['add_quote'] = $quote;
        $state['card_after'] = 'add';
        $this->save($state, 'card_offer', $key);
        // The "I cannot take a card on the phone" prompts belong to the transfer
        // path; when the caller can add one, say only what is missing.
        $lead = $reason === 'add_card_expired' ? 'card_offer_expired' : 'card_offer_none';
        return $this->respond([
            $this->say($lead, $lang),
            $this->gatherDtmf('card_offer', '1', 'card_offer_prompt', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepCardOffer(array $state, string $digits, string $key): string
    {
        if (!$this->cardEntryReady()) {
            return $this->transfer($state, $key);
        }
        $lang = (string)$state['language'];
        if ($digits === '1') {
            return $this->startCardEntry($state, $key, 'add');
        }
        if ($digits === '0' || $digits === '9') {
            return $this->transfer($state, $key);
        }
        return $this->respond([
            $this->errorPrompt('invalid_input', $lang, 'card_offer'),
            $this->gatherDtmf('card_offer', '1', 'card_offer_prompt', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepCardNumber(array $state, string $digits, string $key): string
    {
        if (!$this->cardEntryReady()) {
            // The feature was switched off (or state stopped being encrypted)
            // between two screens: never collect or send a card we cannot hold.
            unset($state['card_entry']);
            return $this->blockedResponse($state, $key, 'card_not_ready');
        }
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        $pan = (string)preg_replace('/\D/', '', $digits);
        $min = max(12, (int)$this->config->get('cards.min_digits', 13));
        $max = min(19, (int)$this->config->get('cards.max_digits', 19));
        $brand = $this->cardBrand($pan);
        if ($pan === '' || strlen($pan) < $min || strlen($pan) > $max || $brand === '' || !$this->luhnOk($pan)) {
            $this->logger->info($this->cardLog(), 'Card number not accepted at the keypad', [
                'digits' => strlen($pan),
                'brand' => $brand,
            ]);
            return $this->cardRetry($state, $key, 'card_number', 'card_number_prompt', 'card_number_invalid');
        }
        $state['card_entry'] = array_merge(
            is_array($state['card_entry'] ?? null) ? $state['card_entry'] : [],
            [
                'number' => $pan,
                'brand' => $brand,
                'last_four' => substr($pan, -4),
            ]
        );
        $this->save($state, 'card_expiry', $key);
        return $this->respond([
            $this->gatherCardDigits('card_expiry', 'card_expiry_prompt', $lang, '4'),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepCardExpiry(array $state, string $digits, string $key): string
    {
        if (!$this->cardEntryReady()) {
            // The feature was switched off (or state stopped being encrypted)
            // between two screens: never collect or send a card we cannot hold.
            unset($state['card_entry']);
            return $this->blockedResponse($state, $key, 'card_not_ready');
        }
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        $clean = (string)preg_replace('/\D/', '', $digits);
        if (!preg_match('/^(0[1-9]|1[0-2])(\d{2})$/', $clean, $m)) {
            return $this->cardRetry($state, $key, 'card_expiry', 'card_expiry_prompt', 'card_expiry_invalid');
        }
        $month = (int)$m[1];
        $year = 2000 + (int)$m[2];
        // A card is good through the last day of its month.
        $expiresAt = mktime(0, 0, 0, $month + 1, 1, $year);
        if ($expiresAt === false || $expiresAt <= time()) {
            return $this->cardRetry($state, $key, 'card_expiry', 'card_expiry_prompt', 'card_expiry_invalid');
        }
        $entry = is_array($state['card_entry'] ?? null) ? $state['card_entry'] : [];
        $entry['exp_month'] = str_pad((string)$month, 2, '0', STR_PAD_LEFT);
        $entry['exp_year'] = (string)$year;
        $state['card_entry'] = $entry;
        if ((bool)$this->config->get('cards.require_zip', true)) {
            return $this->showCardZip($state, $key);
        }
        if ((bool)$this->config->get('cards.require_cvv', false)) {
            $this->save($state, 'card_cvv', $key);
            return $this->respond([
                $this->gatherCardDigits('card_cvv', $this->cvvPromptKey((string)($entry['brand'] ?? '')), $lang, '4', ['brand' => (string)($entry['brand'] ?? '')]),
            ]);
        }
        return $this->submitCard($state, $key);
    }

    /** @param array<string,mixed> $state */
    private function stepCardCvv(array $state, string $digits, string $key): string
    {
        if (!$this->cardEntryReady()) {
            // The feature was switched off (or state stopped being encrypted)
            // between two screens: never collect or send a card we cannot hold.
            unset($state['card_entry']);
            return $this->blockedResponse($state, $key, 'card_not_ready');
        }
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        $cvv = (string)preg_replace('/\D/', '', $digits);
        $entry = is_array($state['card_entry'] ?? null) ? $state['card_entry'] : [];
        $brand = (string)($entry['brand'] ?? '');
        // 4 digits only for American Express.
        $lengths = $brand === 'amex' ? [4] : [3, 4];
        if (!in_array(strlen($cvv), $lengths, true)) {
            $entry = is_array($state['card_entry'] ?? null) ? $state['card_entry'] : [];
            return $this->cardRetry($state, $key, 'card_cvv', $this->cvvPromptKey((string)($entry['brand'] ?? '')), 'card_cvv_invalid');
        }
        $entry['cvv'] = $cvv;
        $state['card_entry'] = $entry;
        return $this->submitCard($state, $key);
    }

    /**
     * Send the card and deal with every answer. The digits are dropped from
     * call state before the request is judged, so even a thrown error cannot
     * leave them behind.
     * @param array<string,mixed> $state
     */
    private function submitCard(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $logFile = $this->cardLog();
        $entry = is_array($state['card_entry'] ?? null) ? $state['card_entry'] : [];
        $after = (string)($state['card_after'] ?? '');
        // A signup card is sent with the signup itself: nothing is stored on an
        // account (there is no account yet) and nothing is charged here.
        if ($after === 'signup') {
            $state['signup_card'] = [
                'number' => (string)($entry['number'] ?? ''),
                'last_four' => (string)($entry['last_four'] ?? ''),
                'brand' => (string)($entry['brand'] ?? ''),
                'exp_month' => (string)($entry['exp_month'] ?? ''),
                'exp_year' => (string)($entry['exp_year'] ?? ''),
                'cvv' => (string)($entry['cvv'] ?? ''),
                'billing_zip' => (string)($entry['billing_zip'] ?? ''),
            ];
            unset($state['card_entry']);
            $state['card_after'] = '';
            return $this->showSignupConfirm($state, $key);
        }
        $customerId = (int)($state['customer_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        $pan = (string)($entry['number'] ?? '');
        $brand = (string)($entry['brand'] ?? '');
        $lastFour = (string)($entry['last_four'] ?? '');
        if ($pan === '' || $customerId <= 0 || $token === '') {
            unset($state['card_entry']);
            return $this->blockedResponse($state, $key, 'card_not_ready');
        }
        $card = [
            'number' => $pan,
            'exp_month' => (string)($entry['exp_month'] ?? ''),
            'exp_year' => (string)($entry['exp_year'] ?? ''),
            'cvv' => (string)($entry['cvv'] ?? ''),
            'billing_zip' => (string)($entry['billing_zip'] ?? ''),
            'name' => (string)($state['customer_name'] ?? ''),
        ];
        // The digits are not needed past this point: they are dropped from the
        // state before the request is even judged.
        unset($state['card_entry']);
        // The key makes a retried request the same request. A new entry gets a
        // new key, so adding a second card later is a new card, not a replay.
        $idempotencyKey = $this->newIdempotencyKey(
            (string)$this->config->get('cards.idempotency_key_prefix', 'ivr-card')
        );
        $res = $this->api->addCard($customerId, $token, $card, $idempotencyKey);
        // The local copy of the number goes too.
        $card = ['number' => ''];

        if (!$res['ok']) {
            $code = (string)($res['error']['code'] ?? '');
            $status = (int)$res['status'];
            if (in_array($code, ['session_required', 'not_your_account', 'invalid_session', 'session_expired'], true)
                || $status === 401
                || $status === 403) {
                return $this->sessionExpired($state, $key);
            }
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            // A 4xx is a definite "no": nothing was stored, so the caller may
            // key the card again without any risk of a duplicate.
            if ($status >= 400 && $status < 500) {
                $this->logger->warning($logFile, 'Card add refused', [
                    'customer_id' => $customerId,
                    'status' => $status,
                    'error_code' => $code,
                    'brand' => $brand,
                    'last_four' => $lastFour,
                ]);
                return $this->cardRetry(
                    $state,
                    $key,
                    'card_number',
                    'card_number_prompt',
                    'card_rejected',
                    ['message' => (string)($res['error']['message'] ?? '')]
                );
            }
            // Timeout or 5xx: the card may or may not be on the account now.
            // Never guess, and never key it twice.
            $this->logger->error($logFile, 'Card add outcome unknown', [
                'customer_id' => $customerId,
                'status' => $status,
                'error_code' => $code,
                'brand' => $brand,
                'last_four' => $lastFour,
                'idempotency' => $idempotencyKey,
            ]);
            return $this->blockedResponse($state, $key, 'card_unconfirmed');
        }

        $data = is_array($res['data']) ? $res['data'] : [];
        $cards = $this->listOfArrays($data['cards'] ?? []);
        $cardData = $cards[0] ?? $data;
        $cardId = (int)($cardData['id'] ?? $cardData['card_id'] ?? 0);
        $storedLastFour = trim((string)($cardData['last_four'] ?? $cardData['last4'] ?? ''));
        if ($storedLastFour === '') {
            $storedLastFour = $lastFour;
        }
        $state['card_attempts'] = 0;
        $this->logger->info($logFile, 'Card added', [
            'customer_id' => $customerId,
            'card_id' => $cardId,
            'brand' => $brand,
            'last_four' => $storedLastFour,
        ]);
        // The account's card list changed: the next screen must read it again.
        unset($state['cards_cache']);
        $state['card_after'] = '';
        if ($after === 'card_choose') {
            // Added from "which card": say so, then straight back to the list,
            // where the card they just keyed can be picked.
            return $this->showCardMenu($state, $key, 'card_added', ['card' => $storedLastFour]);
        }
        if ($after === 'renew') {
            // The renewal needed a card; now it has one. Back to the quote,
            // where the caller is asked for a clear yes before anything is
            // charged.
            return $this->showRenewal($state, $key);
        }
        if ($after === 'auto') {
            // "Auto renew can't be turned on without a card": the card is on
            // the account and, from here, on the subscription — then the change
            // the caller asked for is finished, not abandoned.
            return $this->finishAutoRenew($state, $key, $cardId, $storedLastFour);
        }
        if ($after === 'add') {
            $quote = is_array($state['add_quote'] ?? null) ? $state['add_quote'] : [];
            if ($quote !== []) {
                // Straight back to the confirm screen, which now finds the new
                // card. The price is re-checked again before the charge.
                return $this->showAddQuote($state, $key, $quote, 'card_added');
            }
            return $this->goMainMenu($state, $key, 'card_added', ['card' => $storedLastFour]);
        }
        return $this->goMainMenu($state, $key, 'card_added', ['card' => $storedLastFour]);
    }

    /**
     * After a card was added for "turn auto renew on": put it on the
     * subscription, then run the change again through the same handler, so a
     * second refusal is answered with the same words as the first.
     * @param array<string,mixed> $state
     */
    private function finishAutoRenew(array $state, string $key, int $cardId, string $lastFour): string
    {
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        $customerId = (int)($state['customer_id'] ?? 0);
        $subId = (int)($state['subscription_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        // Empty means "no auto-renew change was in flight" (a card added for
        // its own sake), which must not be read as either on or off.
        $pending = (string)($state['auto_pending'] ?? '');
        $state['auto_pending'] = '';
        if ($cardId > 0 && $subId > 0 && $token !== '') {
            $res = $this->api->setSubscriptionCard($customerId, $subId, $cardId, $token);
            if (!$res['ok']) {
                $this->logger->warning($logFile, 'Card not put on the subscription', [
                    'customer_id' => $customerId,
                    'subscription_id' => $subId,
                    'card_id' => $cardId,
                    'last_four' => $lastFour,
                    'status' => (int)$res['status'],
                    'error_code' => (string)($res['error']['code'] ?? ''),
                ]);
            }
        }
        // Only finish the change the caller actually asked for. This used to
        // fall through to "on" for any pending value that was not "off", which
        // could turn a caller's auto-renew OFF when it had never been set.
        if ($pending === 'on' || $pending === 'off') {
            return $this->stepAutoMenu($state, $pending === 'off' ? '2' : '1', $key);
        }
        // The card was stored for its own sake (add a card): say so, then show
        // the auto-renew menu with the true current state.
        return $this->showAutoMenu($state, $key);
    }

    /** 13–19 digits with a valid Luhn check digit. */
    private function luhnOk(string $pan): bool
    {
        if ($pan === '' || !ctype_digit($pan)) {
            return false;
        }
        $sum = 0;
        $double = false;
        for ($i = strlen($pan) - 1; $i >= 0; $i--) {
            $digit = (int)$pan[$i];
            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
            $double = !$double;
        }
        return $sum % 10 === 0;
    }

    /**
     * Card brand from the leading digits: only used to log a support line and
     * to know whether the security code has 3 or 4 digits. '' = not a card we
     * recognise, so it is refused at the keypad rather than sent on.
     */
    private function cardBrand(string $pan): string
    {
        $len = strlen($pan);
        if ($len < 2) {
            return '';
        }
        if ($pan[0] === '4' && in_array($len, [13, 16, 19], true)) {
            return 'visa';
        }
        $two = (int)substr($pan, 0, 2);
        $four = $len >= 4 ? (int)substr($pan, 0, 4) : 0;
        if (in_array($two, [51, 52, 53, 54, 55], true) && $len === 16) {
            return 'mastercard';
        }
        if ($four >= 2221 && $four <= 2720 && $len === 16) {
            return 'mastercard';
        }
        if (in_array($two, [34, 37], true) && $len === 15) {
            return 'amex';
        }
        if ($len === 14 && $two === 36) {
            return 'diners';
        }
        if ((in_array($two, [60, 65], true) || $four === 6011) && $len === 16) {
            return 'discover';
        }
        if ($two === 35 && $len === 16) {
            return 'jcb';
        }
        return '';
    }

    /**
     * Create body for the documented endpoint: `subscriptions[]` (zip, cycle,
     * full delivery, start, auto_renew), the saved card id, and
     * `expected_total` as a number so the API can refuse a different total
     * instead of charging it.
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function subscriptionBody(array $state): array
    {
        $cycle = is_array($state['add_cycle'] ?? null) ? $state['add_cycle'] : [];
        $quote = is_array($state['add_quote'] ?? null) ? $state['add_quote'] : [];
        $card = is_array($state['add_card'] ?? null) ? $state['add_card'] : [];
        $body = $this->config->get('subscription.body', []);
        $body = is_array($body) ? $body : [];
        $customerId = (int)($state['customer_id'] ?? 0);
        if ((bool)$this->config->get('subscription.send_customer_id', true) && $customerId > 0) {
            $body['customer_id'] = $customerId;
        }
        $body['subscriptions'] = [$this->subscriptionRequest($cycle, $state, true)];
        $cardField = (string)$this->config->get('subscription.card_field', 'card');
        $cardIdField = (string)$this->config->get('subscription.card_id_field', 'card_id');
        if ($cardField !== '' && $cardIdField !== '' && (int)($card['id'] ?? 0) > 0) {
            $body[$cardField] = [$cardIdField => (int)$card['id']];
        }
        $totalField = (string)$this->config->get('subscription.expected_total_field', 'expected_total');
        $total = $this->amountValue($quote['price'] ?? null);
        if ($totalField !== '' && $total !== null) {
            $body[$totalField] = $total;
        }
        return $body;
    }

    /** @param array<string,mixed> $state */
    private function stepAddConfirm(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '2') {
            // Choose another cycle: the quote and its key are dropped, and a new
            // key is minted when the next quote is confirmed.
            $state['add_quote'] = [];
            $state['add_key'] = '';
            $state['add_cycle'] = [];
            $state['add_card'] = [];
            return $this->showAddPlans($state, $key);
        }
        if ($digits !== '1') {
            $quote = is_array($state['add_quote'] ?? null) ? $state['add_quote'] : [];
            $card = (string)($quote['card'] ?? '');
            $prompt = $card === '' ? 'add_confirm_prompt_generic' : 'add_confirm_prompt';
            $this->save($state, 'add_confirm', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'add_confirm'),
                $this->gatherDtmf('add_confirm', '1', $prompt, $lang, ['card' => $card]),
            ]);
        }
        return $this->addSubscription($state, $key);
    }

    /**
     * Create the subscription, then say what happened. Every outcome is
     * definite or handed over: the caller is never left wondering whether it
     * was added, and never offered a second charge by accident.
     * @param array<string,mixed> $state
     */
    private function addSubscription(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        $customerId = (int)($state['customer_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        $cycle = is_array($state['add_cycle'] ?? null) ? $state['add_cycle'] : [];
        $quote = is_array($state['add_quote'] ?? null) ? $state['add_quote'] : [];
        $cycleId = (int)($cycle['cycle_id'] ?? 0);
        $card = is_array($state['add_card'] ?? null) ? $state['add_card'] : [];
        if ($customerId <= 0 || $token === '' || $cycleId <= 0 || $quote === [] || (int)($card['id'] ?? 0) <= 0) {
            return $this->transfer($state, $key);
        }

        // 1. Re-price against the same address right before the charge. The API
        //    may ignore expected_total, so this comparison — not the API — is
        //    what guarantees the caller is charged the total they heard.
        if ((bool)$this->config->get('subscription.recheck_quote', true)) {
            $fresh = $this->api->quote($this->addQuoteBody($cycle, $state), $token);
            if (!$fresh['ok']) {
                $code = (string)($fresh['error']['code'] ?? '');
                if ($code === 'session_required') {
                    return $this->sessionExpired($state, $key);
                }
                if ($this->isRateLimited($fresh)) {
                    return $this->blockedResponse($state, $key, 'system_busy');
                }
                $this->logger->warning($logFile, 'Add-subscription re-quote failed', [
                    'status' => (int)$fresh['status'],
                    'error_code' => $code,
                    'cycle_id' => $cycleId,
                ]);
                $this->save($state, 'back', $key);
                return $this->respond([
                    $this->say('add_failed', $lang, ['message' => (string)($fresh['error']['message'] ?? '')]),
                    $this->gatherDtmf('back', '1', 'back_menu', $lang),
                ]);
            }
            $freshQuote = $this->addQuoteFromData(is_array($fresh['data']) ? $fresh['data'] : [], $cycle, $state, $fresh['warnings']);
            if ((string)($freshQuote['amount'] ?? '') !== (string)($quote['amount'] ?? '')) {
                $this->logger->warning($logFile, 'Add-subscription price changed before charge', [
                    'cycle_id' => $cycleId,
                    'old_amount' => (string)($quote['amount'] ?? ''),
                    'new_amount' => (string)($freshQuote['amount'] ?? ''),
                ]);
                return $this->showAddQuote($state, $key, $freshQuote, 'add_price_changed');
            }
        }

        $idempotencyKey = (string)($state['add_key'] ?? '');
        if ($idempotencyKey === '') {
            $idempotencyKey = $this->newAddKey();
            $state['add_key'] = $idempotencyKey;
        }
        $body = $this->subscriptionBody($state);
        $this->markCharge($state, $key, $idempotencyKey, 'add', [
            'customer_id' => $customerId,
            'token' => $token,
        ], (string)($quote['price'] ?? ''), $body);
        $res = $this->api->createSubscription($customerId, $token, $idempotencyKey, $body);
        $verdict = $this->chargeOutcome($res);
        $this->chargeAnswered($state, $key, $verdict['outcome'], $verdict['detail']);

        // One retry with the SAME key on a timeout or while an earlier request
        // for this subscription is still being processed.
        $retries = max(0, (int)$this->config->get('subscription.retry_on_unknown_outcome', 1));
        $attempt = 0;
        while ($attempt < $retries) {
            $status = (int)$res['status'];
            $code = (string)($res['error']['code'] ?? '');
            if ($status !== 0 && $code !== 'request_in_progress') {
                break;
            }
            $attempt++;
            $wait = $code === 'request_in_progress'
                ? max(1, (int)$this->config->get('subscription.in_progress_wait_seconds', 2))
                : max(0, (int)$this->config->get('subscription.timeout_retry_wait_seconds', 1));
            $this->logger->warning($logFile, 'Add subscription retry with same key', [
                'customer_id' => $customerId,
                'cycle_id' => $cycleId,
                'status' => $status,
                'error_code' => $code,
                'attempt' => $attempt,
            ]);
            if ($wait > 0) {
                sleep($wait);
            }
            $res = $this->api->createSubscription($customerId, $token, $idempotencyKey, $body);
        }

        $status = (int)$res['status'];
        $code = (string)($res['error']['code'] ?? '');
        $warnings = implode(' ', $res['warnings']);

        // A 2xx is not automatically an "added". The create response carries
        // `complete`, and when it is false the card may already have been
        // charged while the subscription did not finish: that is the same
        // situation as charged_not_saved, so the caller is told the office will
        // finish it and is never offered a second charge.
        $created = is_array($res['data']) ? $res['data'] : [];
        if ($res['ok'] && array_key_exists('complete', $created) && $created['complete'] === false) {
            $state['add_key'] = '';
            $state['add_quote'] = [];
            $state['add_plans'] = [];
            $state['add_cycle'] = [];
            $this->logger->error($logFile, 'Add subscription did not complete', [
                'customer_id' => $customerId,
                'cycle_id' => $cycleId,
                'status' => $status,
                'total_charged' => (string)($created['total_charged'] ?? ''),
                'created' => count($this->listOfArrays($created['subscriptions'] ?? [])),
                'idempotency' => $idempotencyKey,
            ]);
            return $this->blockedResponse($state, $key, 'add_charged_not_saved');
        }

        if ($res['ok']) {
            $done = $this->addResult($created, $quote, $cycle);
            $state['add_quote'] = [];
            $state['add_key'] = '';
            $state['add_card'] = [];
            $state['add_plans'] = [];
            $state['add_cycle'] = [];
            $state['add_zip'] = '';
            $state['add_zone'] = [];
            $state['address_draft'] = [];
            $state['address_mode'] = '';
            // The subscription list on disk no longer matches the account.
            $state['subscriptions'] = [];
            $state['subscription_id'] = 0;
            $this->save($state, 'back', $key);
            // What the create says it did: the subscription, the order and the
            // amount actually charged. A total that differs from the quote is
            // logged (never hidden) so the office can see it on the order.
            $createdSubs = $this->listOfArrays($created['subscriptions'] ?? []);
            $orders = $this->listOfArrays($createdSubs[0]['orders'] ?? []);
            $orderId = (int)($orders[0]['id'] ?? 0);
            $charged = $created['total_charged'] ?? null;
            $chargedKey = is_numeric($charged) ? $this->moneyKey((string)$charged) : '';
            $quoted = (string)($quote['amount'] ?? '');
            if ($chargedKey !== '' && $quoted !== '' && $chargedKey !== $quoted) {
                $this->logger->warning($logFile, 'Add subscription charged a different total', [
                    'customer_id' => $customerId,
                    'cycle_id' => $cycleId,
                    'quoted' => $quoted,
                    'charged' => $chargedKey,
                    'order_id' => $orderId,
                    'idempotency' => $idempotencyKey,
                ]);
            }
            $this->logger->info($logFile, 'Subscription added', [
                'customer_id' => $customerId,
                'cycle_id' => $cycleId,
                'subscription_id' => (int)($createdSubs[0]['id'] ?? 0),
                'order_id' => $orderId,
                'amount' => $quoted,
                'charged' => $chargedKey,
                'currency' => (string)($quote['currency'] ?? ''),
            ]);
            $vars = $this->addQuoteVars($done, []);
            $vars['warnings'] = $warnings;
            // The order the charge landed on, so the receipt can name it and a
            // caller who rings back can be found by it.
            $vars['order'] = $orderId > 0 ? (string)$orderId : '';
            $verbs = [];
            if ($orderId > 0 && $this->scriptEntry('add_success_order', $lang) !== null) {
                $verbs[] = $this->say('add_success_order', $lang, $vars);
            }
            $verbs[] = $this->say($this->addDatesScript('add_success', $done), $lang, $vars);
            $verbs[] = $this->gatherDtmf('back', '1', 'back_menu', $lang);
            return $this->respond($verbs);
        }

        // A definite answer ends this attempt and uses the key up.
        if ($status >= 400 && $status < 500) {
            $state['add_key'] = '';
        }

        // Charged but not saved: never charge again, hand over to the office.
        if ($code === 'charged_not_saved') {
            $this->logger->error($logFile, 'Subscription charged but not saved', [
                'customer_id' => $customerId,
                'cycle_id' => $cycleId,
                'status' => $status,
                'idempotency' => $idempotencyKey,
            ]);
            $state['add_quote'] = [];
            $state['add_key'] = '';
            return $this->blockedResponse($state, $key, 'add_charged_not_saved');
        }

        // The total moved between the quote and the charge: nothing was
        // created, so price it again and ask the caller to confirm.
        if (in_array($code, ['price_changed', 'expected_total_mismatch', 'total_mismatch'], true)) {
            $this->logger->warning($logFile, 'Subscription price changed at creation time', [
                'customer_id' => $customerId,
                'cycle_id' => $cycleId,
                'old_amount' => (string)($quote['amount'] ?? ''),
            ]);
            $state['add_key'] = '';
            return $this->startAddQuote($state, $key, 'add_price_changed');
        }

        // Still processing after the retry: not confirmed, so hand over.
        if ($code === 'request_in_progress') {
            $state['add_key'] = '';
            $this->logger->warning($logFile, 'Add subscription still in progress, handing over', [
                'customer_id' => $customerId,
                'cycle_id' => $cycleId,
                'idempotency' => $idempotencyKey,
            ]);
            $this->save($state, 'goodbye', $key);
            return $this->respond([
                $this->say('add_pending', $lang),
                $this->officeTransferVerb($lang),
                $this->transferNumberVerb(),
            ]);
        }

        if ($this->isRateLimited($res)) {
            return $this->blockedResponse($state, $key, 'system_busy');
        }

        // Unknown outcome: a timeout that survived the retry, or any other 5xx,
        // may still have created (and charged) the subscription. The caller must
        // not be offered "press 1" again — that is a second charge — so the call
        // goes to the office with the key in the log.
        if ($status === 0 || $status >= 500) {
            $state['add_key'] = '';
            $this->logger->error($logFile, 'Add subscription outcome unknown', [
                'customer_id' => $customerId,
                'cycle_id' => $cycleId,
                'status' => $status,
                'error_code' => $code,
                'idempotency' => $idempotencyKey,
            ]);
            $state['add_quote'] = [];
            $state['add_plans'] = [];
            $state['add_cycle'] = [];
            $this->save($state, 'goodbye', $key);
            return $this->respond([
                $this->say('add_unconfirmed', $lang),
                $this->xml->wait('1'),
                $this->say('transfer_to_office', $lang),
                $this->transferNumberVerb(),
            ]);
        }

        if (in_array($code, ['session_required', 'not_your_account', 'invalid_session', 'session_expired'], true)
            || $status === 401
            || $status === 403) {
            return $this->sessionExpired($state, $key);
        }
        if ($code === 'card_required') {
            return $this->blockedResponse($state, $key, 'add_no_card');
        }
        if ($code === 'card_expired') {
            if ($this->cardEntryReady()) {
                return $this->startCardEntry($state, $key, 'add', 'add_card_need_lead');
            }
            return $this->blockedResponse($state, $key, 'add_card_expired');
        }
        if ($code === 'zip_not_served') {
            return $this->blockedResponse($state, $key, 'add_zip_not_served', ['zip' => (string)($state['add_zip'] ?? '')]);
        }
        if (in_array($code, ['card_declined', 'insufficient_funds', 'payment_failed', 'payment_declined'], true)) {
            $this->logger->warning($logFile, 'Add subscription charge failed', [
                'customer_id' => $customerId,
                'cycle_id' => $cycleId,
                'error_code' => $code,
                'status' => $status,
            ]);
            if ($this->cardEntryReady()) {
                // Same rule as signup: a decline is not the end of the call
                // while the caller can key another card.
                return $this->startCardEntry($state, $key, 'add', 'add_declined_retry');
            }
            return $this->blockedResponse($state, $key, 'add_declined');
        }
        if (in_array($code, ['cannot_add', 'not_allowed', 'duplicate', 'already_subscribed', 'cycle_unavailable', 'plan_unavailable', 'plan_not_found'], true)) {
            return $this->blockedResponse($state, $key, 'add_not_allowed');
        }

        $this->save($state, 'back', $key);
        return $this->respond([
            $this->say('add_failed', $lang, ['message' => (string)($res['error']['message'] ?? '')]),
            $this->gatherDtmf('back', '1', 'back_menu', $lang),
        ]);
    }

    /**
     * What the create response says was added, for the success prompt: the new
     * start/end dates when the API returns them, otherwise what was quoted.
     * @param array<string,mixed> $data
     * @param array<string,mixed> $quote
     * @param array<string,mixed> $cycle
     * @return array<string,mixed>
     */
    private function addResult(array $data, array $quote, array $cycle): array
    {
        $subs = $this->listOfArrays($data['subscriptions'] ?? $data['subscription'] ?? []);
        $sub = $subs[0] ?? $data;
        $done = $quote;
        $done['plan'] = (string)($cycle['name'] ?? ($quote['plan'] ?? ''));
        if (is_array($sub)) {
            if ((string)($sub['start'] ?? '') !== '') {
                $done['start'] = (string)$sub['start'];
            }
            if ((string)($sub['end'] ?? '') !== '') {
                $done['end'] = (string)$sub['end'];
            }
        }
        return $done;
    }

    /**
     * A list of arrays from whatever the API sent (list, single object, or a
     * wrapper with one of those inside).
     * @return list<array<string,mixed>>
     */
    private function listOfArrays(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        if (!array_is_list($value)) {
            // A single object (subscription, card, zone) is a list of one.
            foreach (['items', 'data', 'results'] as $wrapper) {
                if (isset($value[$wrapper]) && is_array($value[$wrapper])) {
                    return $this->listOfArrays($value[$wrapper]);
                }
            }
            return [$value];
        }
        $out = [];
        foreach ($value as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** A fresh idempotency key for one "add a subscription" screen. */
    private function newAddKey(): string
    {
        return $this->newIdempotencyKey(
            (string)$this->config->get('subscription.idempotency_key_prefix', 'ivr-add')
        );
    }

    // -- Address change ----------------------------------------------------

    /** @param array<string,mixed> $state */
    private function stepAddrZip(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if (!preg_match('/^\d{5}$/', $digits)) {
            $this->save($state, 'addr_zip', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'addr_zip'),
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
            : ['ok' => false, 'city' => '', 'state' => '', 'source' => '', 'multiple' => false, 'message' => '', 'final' => false, 'reason' => ''];

        // Outside the delivery area: say so now, before the caller dictates a
        // whole address that can never be used.
        if (!empty($lookup['final']) && (string)($lookup['reason'] ?? '') === 'not_served') {
            $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Address change refused: ZIP not served', [
                'zip' => $digits,
            ]);
            return $this->blockedResponse($state, $key, 'address_zip_not_served', ['zip' => $digits]);
        }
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
        return $this->respond($verbs);
    }

    /** @param array<string,mixed> $state */
    private function stepAddrLine1(array $state, string $speech, string $key): string
    {
        $lang = (string)$state['language'];
        // Spoken, or spelled on the keypad when the switch transcribes nothing.
        $speech = $this->fieldText($state, $speech);
        if (trim($speech) === '') {
            $this->save($state, 'addr_line1', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'addr_line1'),
                $this->gatherSpeech('addr_line1', 'address_line1_prompt', $lang),
            ]);
        }
        $draft = is_array($state['address_draft'] ?? null) ? $state['address_draft'] : [];
        $draft['address_line_1'] = trim($speech);
        $state['address_draft'] = $draft;
        $this->save($state, 'addr_line2', $key);
        return $this->respond([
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
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'addr_city'),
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
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'addr_state'),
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
            return $this->respond([
                $this->gatherSpeech('addr_city', 'address_city_prompt', $lang),
            ]);
        }
        if (trim((string)($draft['state'] ?? '')) === '') {
            $this->save($state, 'addr_state', $key);
            return $this->respond([
                $this->gatherSpeech('addr_state', 'address_state_prompt', $lang),
            ]);
        }
        // Adding a subscription: the address is only half of it — the price
        // depends on it, so quote now and confirm the total on one screen.
        $mode = (string)($state['address_mode'] ?? 'change');
        if ($mode === 'add') {
            return $this->startAddQuote($state, $key);
        }
        // Signing up: the promo code comes after the address, then the quote.
        if ($mode === 'signup') {
            return $this->showSignupPromo($state, $key);
        }
        $this->save($state, 'addr_confirm', $key);
        return $this->respond([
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
            return $this->respond([
                $this->gatherDtmf('addr_zip', '5', 'address_zip_prompt', $lang),
            ]);
        }
        if ($digits !== '1') {
            $this->save($state, 'addr_confirm', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'addr_confirm'),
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
            return $this->respond([
                $this->say('address_failed', $lang, ['message' => $message]),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }
        $warnings = implode(' ', $res['warnings']);
        $this->save($state, 'back', $key);
        return $this->respond([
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
        // The API decides whether auto renew may change (ended/canceled plans
        // and always-on Monthly plans say no). Do not offer what would fail —
        // and say which of the two reasons it is, because they need different
        // answers from the caller.
        if ($this->canDo($sub, 'change_auto_renew') === false) {
            return $this->blockedResponse($state, $key, $this->autoRenewBlockedKey($sub));
        }
        $current = !empty($sub['auto_renew']) ? 'on' : 'off';
        $this->save($state, 'auto_menu', $key);
        $vars = ['status' => $current];
        $verbs = [$this->say('auto_renew_current', $lang, $vars)];
        // What it renews for, and when: already on the subscription.
        $renewLine = $this->renewalLineVerb($sub, $lang);
        if ($renewLine !== null) {
            $verbs[] = $renewLine;
        }
        $verbs[] = $this->gatherDtmf('auto_menu', '1', 'auto_renew_menu', $lang);
        return $this->respond($verbs);
    }

    /**
     * Why auto renew cannot change here: the subscription has ended, or the
     * plan renews by itself every month. "Cannot be changed" alone leaves the
     * caller guessing which.
     * @param array<string,mixed> $sub
     */
    private function autoRenewBlockedKey(array $sub): string
    {
        return $this->isEndedStatus((string)($sub['status'] ?? '')) ? 'auto_renew_ended' : 'auto_renew_required';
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
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'auto_menu'),
                $this->gatherDtmf('auto_menu', '1', 'auto_renew_menu', $lang),
            ]);
        }
        $customerId = (int)($state['customer_id'] ?? 0);
        $subId = (int)($state['subscription_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        $res = $this->api->patchSubscription($customerId, $subId, ['auto_renew' => $digits === '1'], $token);
        if (!$res['ok']) {
            $code = (string)($res['error']['code'] ?? '');
            $message = (string)($res['error']['message'] ?? 'Please call our office.');
            // Always-on plans refuse the change; say so instead of "failed".
            if ($code === 'auto_renew_required' || $code === 'cannot_change') {
                return $this->blockedResponse($state, $key, 'auto_renew_required');
            }
            if (in_array($code, ['cannot_change_auto_renew', 'auto_renew_not_allowed', 'ended', 'subscription_ended'], true)) {
                return $this->blockedResponse($state, $key, 'auto_renew_ended');
            }
            // No usable card on the subscription: take one, then come back and
            // finish the change the caller asked for.
            if ($code === 'card_required' && $this->cardEntryReady()) {
                // Take the card, then finish the change — and say both, so the
                // caller knows why a card is suddenly being asked for.
                $state['auto_pending'] = $digits === '1' ? 'on' : 'off';
                $state['card_entry'] = [];
                $state['card_attempts'] = 0;
                $state['card_after'] = 'auto';
                $this->save($state, 'card_number', $key);
                return $this->respond([
                    $this->say('auto_renew_card_required', $lang),
                    $this->say('auto_renew_card_lead', $lang),
                    $this->gatherCardDigits('card_number', 'card_number_prompt', $lang),
                ]);
            }
            if ($code === 'card_required') {
                return $this->blockedResponse($state, $key, 'auto_renew_card_required');
            }
            if ($code === 'session_required') {
                return $this->sessionExpired($state, $key);
            }
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            $this->save($state, 'back', $key);
            return $this->respond([
                $this->say('auto_renew_failed', $lang, ['message' => $message]),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }
        $warnings = implode(' ', $res['warnings']);
        $this->save($state, 'back', $key);
        return $this->respond([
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

        // The API owns the eligibility rules: honour can.renew_now instead of
        // guessing from the status.
        $detail = is_array($state['subscription_detail'] ?? null) ? $state['subscription_detail'] : [];
        if ($this->canDo($detail, 'renew_now') === false) {
            $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Renewal not allowed by API', [
                'subscription_id' => $subId,
            ]);
            return $this->blockedResponse($state, $key, 'renewal_not_allowed');
        }

        $res = $this->api->getRenewal($customerId, $subId, $token);
        if (!$res['ok']) {
            $code = (string)($res['error']['code'] ?? '');
            if ($code === 'session_required') {
                return $this->sessionExpired($state, $key);
            }
            if ($code === 'card_required') {
                return $this->blockedResponse($state, $key, 'renewal_no_card');
            }
            if ($code === 'cannot_renew') {
                return $this->blockedResponse($state, $key, 'renewal_not_allowed');
            }
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            $this->save($state, 'back', $key);
            return $this->respond([
                $this->say('error_generic', $lang),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }
        $data = is_array($res['data']) ? $res['data'] : [];

        // Warnings live inside data for GET .../renewal ("card has expired and
        // will probably be declined"), not at the top level.
        $warnings = $this->quoteWarnings($data, $res['warnings']);
        $quote = $this->quoteFromRenewalData($data);
        $quote['warnings'] = $warnings;
        $state['renewal_quote'] = $quote;

        $card = $this->renewalCardStatus($state, $data, $customerId, $token);
        $vars = $this->quoteVars($quote);
        $vars['warnings'] = implode(' ', $warnings);
        $vars['card'] = $card['last_four'];

        // No usable card: the IVR cannot take a new one, so stop before the
        // caller hears "press 1 to be declined".
        // A renewal needs a usable card. When this line can take one, take it
        // now and come back to the quote; only a line that cannot take cards
        // says so and hands over.
        if ($card['missing'] || $card['expired']) {
            if ($this->cardEntryReady()) {
                return $this->startCardEntry($state, $key, 'renew', 'renewal_card_need_lead');
            }
            return $this->blockedResponse($state, $key, $card['missing'] ? 'renewal_no_card' : 'renewal_card_expired');
        }

        $canCharge = (bool)$this->config->get('features.renewal_charge_enabled', true)
            && (bool)$this->config->get('renewal.offer_on_quote', true);
        if (!$canCharge) {
            // Read-only mode: just the quote, caller finishes in the office.
            $this->save($state, 'back', $key);
            return $this->respond([
                $this->say('renewal_detail', $lang, $vars),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }

        // A fresh idempotency key for THIS confirmation screen. It survives a
        // timeout retry but never a new screen, so two separate renewals can
        // never be deduplicated into one.
        $state['renewal_key'] = $this->newRenewalKey();
        $state['renewal_card'] = $card['last_four'];
        $this->save($state, 'renew_confirm', $key);
        $prompt = $card['last_four'] === '' ? 'renew_confirm_prompt_generic' : 'renew_confirm_prompt';
        return $this->respond([
            $this->say('renewal_detail', $lang, $vars),
            $this->gatherDtmf('renew_confirm', '1', $prompt, $lang, $vars),
        ]);
    }

    /**
     * Warnings from a renewal quote: data.warnings first, then the top level.
     * @param array<string,mixed> $data
     * @param list<string> $topLevel
     * @return list<string>
     */
    private function quoteWarnings(array $data, array $topLevel): array
    {
        $out = [];
        $raw = $data['warnings'] ?? null;
        if (is_array($raw)) {
            foreach ($raw as $warning) {
                if (is_scalar($warning) && trim((string)$warning) !== '') {
                    $out[] = trim((string)$warning);
                }
            }
        } elseif (is_string($raw) && trim($raw) !== '') {
            $out[] = trim($raw);
        }
        if ($out === []) {
            foreach ($topLevel as $warning) {
                if (is_scalar($warning) && trim((string)$warning) !== '') {
                    $out[] = trim((string)$warning);
                }
            }
        }
        $card = is_array($data['card'] ?? null) ? $data['card'] : [];
        if (!empty($card['expired'])) {
            $out[] = 'The card on file has expired.';
        }
        return $out;
    }

    /**
     * Card that would be charged: last four plus whether it is expired.
     * Uses the quote, then the subscription we already read, then (once per
     * call) GET /customers/{id} for the cards block.
     *
     * @param array<string,mixed> $state
     * @param array<string,mixed> $data Quote or subscription payload
     * @return array{last_four:string,expired:bool,missing:bool}
     */
    private function renewalCardStatus(array &$state, array $data, int $customerId, string $token): array
    {
        $card = is_array($data['card'] ?? null) ? $data['card'] : [];
        $lastFour = (string)($card['last_four'] ?? $data['card_last_four'] ?? '');
        // The quote's own card block wins over anything cached: it describes
        // the card this charge would use.
        $fromData = $lastFour !== '';
        $expired = !empty($card['expired']);
        if ($lastFour === '') {
            // Already read once in this call (renewal, then add a subscription):
            // no need to hit the API again just to say the last four.
            $lastFour = (string)($state['card_last4'] ?? '');
        }
        if (!$expired) {
            $quoted = is_array($state['renewal_quote']['card'] ?? null) ? $state['renewal_quote']['card'] : [];
            $expired = !empty($quoted['expired']);
            if ($lastFour === '') {
                $lastFour = (string)($quoted['last_four'] ?? '');
            }
        }
        // Only claim "no card" when the customer record actually says so: a
        // failed lookup must not block a renewal the API would allow.
        $knownCards = false;

        if ($lastFour === '') {
            $detail = is_array($state['subscription_detail'] ?? null) ? $state['subscription_detail'] : [];
            $subCard = is_array($detail['card'] ?? null) ? $detail['card'] : [];
            $lastFour = (string)($subCard['last_four'] ?? '');
        }

        // The quote only carries the card when it is about to be charged; the
        // customer record has the full list (and the expiry flag).
        $checkStatus = (bool)$this->config->get('renewal.check_card_status', true);
        $cachedAt = (int)($state['card_status_at'] ?? 0);
        $cacheSeconds = 120;
        if ($checkStatus && $customerId > 0 && $token !== '' && (time() - $cachedAt) > $cacheSeconds) {
            $res = $this->api->getCustomer($customerId, $token);
            if ($res['ok'] && is_array($res['data'])) {
                $cards = is_array($res['data']['cards'] ?? null) ? $res['data']['cards'] : [];
                $match = null;
                foreach ($cards as $candidate) {
                    if (!is_array($candidate)) {
                        continue;
                    }
                    if ($lastFour !== '' && (string)($candidate['last_four'] ?? '') === $lastFour) {
                        $match = $candidate;
                        break;
                    }
                    if ($match === null && (!empty($candidate['default']) || !empty($candidate['is_default']))) {
                        $match = $candidate;
                    }
                }
                if ($match === null && count($cards) === 1 && is_array($cards[0])) {
                    $match = $cards[0];
                }
                if ($match !== null) {
                    $lastFour = (string)($match['last_four'] ?? $lastFour);
                    $expired = $expired || !empty($match['expired']);
                }
                $knownCards = true;
                $state['card_status_at'] = time();
                if ($cards === [] && !$fromData) {
                    // The account has no cards at all: forget anything cached
                    // from earlier in the call.
                    $lastFour = '';
                    unset($state['card_last4']);
                } elseif ($lastFour !== '') {
                    $state['card_last4'] = $lastFour;
                }
            }
        }

        return [
            'last_four' => $lastFour,
            'expired' => $expired,
            'missing' => $knownCards && $lastFour === '',
        ];
    }

    /** @param array<string,mixed> $state */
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
                    return $this->blockedResponse($state, $key, 'renewal_no_card');
                }
                if ($code === 'cannot_renew') {
                    return $this->blockedResponse($state, $key, 'renewal_not_allowed');
                }
                if ($this->isRateLimited($fresh)) {
                    return $this->blockedResponse($state, $key, 'system_busy');
                }
                $this->save($state, 'back', $key);
                return $this->respond([
                    $this->say('renew_failed', $lang, ['message' => (string)($fresh['error']['message'] ?? '')]),
                    $this->gatherDtmf('back', '1', 'back_menu', $lang),
                ]);
            }
            $freshData = is_array($fresh['data']) ? $fresh['data'] : [];
            $freshQuote = $this->quoteFromRenewalData($freshData);
            $freshQuote['warnings'] = $this->quoteWarnings($freshData, $fresh['warnings']);
            if (!$this->sameQuote($quote, $freshQuote)) {
                $this->logger->warning(
                    (string)$this->config->get('logging.ivr_log', 'ivr.log'),
                    'Renewal quote changed before charge',
                    ['subscription_id' => $subId, 'old_amount' => $quote['amount'] ?? '', 'new_amount' => $freshQuote['amount']]
                );
                return $this->confirmNewQuote($state, $key, $freshQuote, 'renew_price_changed');
            }
            $quote = $freshQuote;
            $state['renewal_quote'] = $quote;
        }

        // 2. Never charge a card we know is expired or missing.
        $card = $this->renewalCardStatus($state, $quote, $customerId, $token);
        if ($card['missing']) {
            return $this->blockedResponse($state, $key, 'renewal_no_card');
        }
        if ($card['expired']) {
            return $this->blockedResponse($state, $key, 'renewal_card_expired');
        }

        // 3. Tie the charge to the amount that was read out. The documented
        //    renew body is `expected_amount` as a number (399, not "399") plus
        //    `auto_renew`; fields the API does not define are not sent at all,
        //    because a strict validator would reject the whole charge over
        //    them. The re-read comparison above is what protects the caller
        //    from a price that moved.
        $expected = [];
        if ((bool)$this->config->get('renewal.send_expected_amount', true)) {
            $amountField = (string)$this->config->get('renewal.amount_field', 'expected_amount');
            $amount = $this->amountValue((string)($quote['price'] ?? ''));
            if ($amountField !== '' && $amount !== null) {
                $expected[$amountField] = $amount;
            }
        }
        if ((bool)$this->config->get('renewal.set_auto_renew', false)) {
            $expected['auto_renew'] = true;
        }

        // One key per confirmation screen: retries reuse it, a new screen gets
        // a new one.
        $idempotencyKey = (string)($state['renewal_key'] ?? '');
        if ($idempotencyKey === '') {
            $idempotencyKey = $this->newRenewalKey();
            $state['renewal_key'] = $idempotencyKey;
        }

        // 4. Charge — one retry with the SAME key on a timeout or while another
        //    request for this renewal is still in progress.
        $this->markCharge($state, $key, $idempotencyKey, 'renew', [
            'customer_id' => $customerId,
            'subscription_id' => $subId,
            'token' => $token,
        ], (string)($quote['price'] ?? ''), ['expected_total' => $expected]);
        $res = $this->api->renewSubscription($customerId, $subId, $token, $idempotencyKey, $expected);
        $verdict = $this->chargeOutcome($res);
        $this->chargeAnswered($state, $key, $verdict['outcome'], $verdict['detail']);
        $retries = max(0, (int)$this->config->get('renewal.retry_on_unknown_outcome', 1));
        $attempt = 0;
        while ($attempt < $retries) {
            $status = (int)$res['status'];
            $code = (string)($res['error']['code'] ?? '');
            if ($status !== 0 && $code !== 'request_in_progress') {
                break;
            }
            $attempt++;
            $wait = $code === 'request_in_progress'
                ? max(1, (int)$this->config->get('renewal.in_progress_wait_seconds', 2))
                : max(0, (int)$this->config->get('renewal.timeout_retry_wait_seconds', 1));
            $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Renewal retry with same key', [
                'subscription_id' => $subId,
                'status' => $status,
                'error_code' => $code,
                'attempt' => $attempt,
            ]);
            if ($wait > 0) {
                sleep($wait);
            }
            $res = $this->api->renewSubscription($customerId, $subId, $token, $idempotencyKey, $expected);
        }

        $warnings = implode(' ', $res['warnings']);
        $status = (int)$res['status'];
        $code = (string)($res['error']['code'] ?? '');

        if ($res['ok']) {
            $data = is_array($res['data']) ? $res['data'] : [];
            // The API may return the renewed subscription directly, or wrap it.
            $sub = is_array($data['subscription'] ?? null) ? $data['subscription'] : $data;
            $state['subscription_id'] = 0;
            $state['renewal_quote'] = [];
            $state['renewal_key'] = '';
            $state['renewal_card'] = '';
            $this->save($state, 'back', $key);
            $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Renewal charged', [
                'customer_id' => $customerId,
                'subscription_id' => $subId,
                'amount' => (string)($quote['amount'] ?? ''),
                'currency' => (string)($quote['currency'] ?? ''),
                'warnings' => $warnings,
            ]);
            return $this->respond([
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

        // Definite answer from the server: this attempt is over and the key is
        // used up. (An unknown outcome keeps the key so a retry can be deduped.)
        if ($status >= 400 && $status < 500) {
            $state['renewal_key'] = '';
        }

        // 5. The charge went through but the order was not saved. Never charge
        //    again: the office was alerted and will finish it.
        if ($code === 'charged_not_saved') {
            $this->logger->error((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Renewal charged but not saved', [
                'customer_id' => $customerId,
                'subscription_id' => $subId,
                'status' => $status,
                'idempotency' => $idempotencyKey,
            ]);
            $state['renewal_quote'] = [];
            $state['renewal_key'] = '';
            $state['subscription_id'] = 0;
            $this->save($state, 'goodbye', $key);
            return $this->respond([
                $this->say('renew_charged_not_saved', $lang, ['message' => (string)($res['error']['message'] ?? '')]),
                $this->xml->wait('1'),
                $this->say('transfer_to_office', $lang),
                $this->transferNumberVerb(),
            ]);
        }

        // 6. The price moved between the quote and the charge: nothing is
        //    charged, read the new price and ask again.
        if ($code === 'price_changed' || ($status === 409 && $code === '')) {
            $newQuote = $this->quoteFromPriceChanged($res, $customerId, $subId, $token);
            if ($newQuote !== null) {
                $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Renewal price changed at charge time', [
                    'subscription_id' => $subId,
                    'old_amount' => $quote['amount'] ?? '',
                    'new_amount' => $newQuote['amount'] ?? '',
                ]);
                return $this->confirmNewQuote($state, $key, $newQuote, 'renew_price_changed');
            }
        }

        // 7. Still in progress after a retry: the charge is not confirmed, so
        //    hand over instead of letting the caller try again.
        if ($code === 'request_in_progress') {
            $state['renewal_key'] = '';
            $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Renewal still in progress, handing over', [
                'customer_id' => $customerId,
                'subscription_id' => $subId,
                'idempotency' => $idempotencyKey,
            ]);
            $this->save($state, 'goodbye', $key);
            return $this->respond([
                $this->say('renew_pending', $lang),
                $this->say('transfer_to_office', $lang),
                $this->transferNumberVerb(),
            ]);
        }
        if ($code === 'too_many_requests' || $status === 429) {
            // Nothing was processed (the key limit is per request, not per
            // charge), so this is "busy", not "maybe charged".
            return $this->blockedResponse($state, $key, 'system_busy');
        }

        // 8. Unknown outcome. A timeout that survived the retry, or any other
        //    5xx, may still have charged the card: the order could be sitting
        //    in Dee Voch with no response to prove it. Sending the caller back
        //    to a "press 1 to renew" screen would let them charge twice, so the
        //    call goes to the office and the idempotency key is logged — staff
        //    can look the charge up by it.
        if ($status === 0 || $status >= 500) {
            $state['renewal_key'] = '';
            $this->logger->error((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Renewal outcome unknown', [
                'customer_id' => $customerId,
                'subscription_id' => $subId,
                'status' => $status,
                'error_code' => $code,
                'idempotency' => $idempotencyKey,
            ]);
            $state['renewal_quote'] = [];
            $state['subscription_id'] = 0;
            $this->save($state, 'goodbye', $key);
            return $this->respond([
                $this->say('renew_unconfirmed', $lang),
                $this->xml->wait('1'),
                $this->say('transfer_to_office', $lang),
                $this->transferNumberVerb(),
            ]);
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
            if ($this->cardEntryReady() && $code !== 'card_required') {
                // One more card, same as signup and add.
                return $this->startCardEntry($state, $key, 'renew', 'renew_declined_retry');
            }
            $this->save($state, 'goodbye', $key);
            return $this->respond([
                $this->say('renew_declined', $lang, ['message' => (string)($res['error']['message'] ?? '')]),
                $this->officeTransferVerb($lang),
                $this->transferNumberVerb(),
            ]);
        }
        $this->save($state, 'back', $key);
        return $this->respond([
            $this->say('renew_failed', $lang, ['message' => (string)($res['error']['message'] ?? '')]),
            $this->gatherDtmf('back', '1', 'back_menu', $lang),
        ]);
    }

    /**
     * Read a new quote to the caller and ask for confirmation again. Always a
     * NEW idempotency key: this is a new charge decision.
     * @param array<string,mixed> $state
     * @param array<string,mixed> $quote
     */
    private function confirmNewQuote(array $state, string $key, array $quote, string $script): string
    {
        $lang = (string)$state['language'];
        $card = (string)($state['renewal_card'] ?? '');
        $state['renewal_quote'] = $quote;
        $state['renewal_key'] = $this->newRenewalKey();
        $this->save($state, 'renew_confirm', $key);
        $vars = $this->quoteVars($quote);
        $vars['card'] = $card;
        $vars['warnings'] = implode(' ', is_array($quote['warnings'] ?? null) ? $quote['warnings'] : []);
        $prompt = $card === '' ? 'renew_confirm_prompt_generic' : 'renew_confirm_prompt';
        return $this->respond([
            $this->say($script, $lang, $vars),
            $this->say('renewal_detail', $lang, $vars),
            $this->gatherDtmf('renew_confirm', '1', $prompt, $lang, $vars),
        ]);
    }

    /**
     * Pull the fresh quote out of a 409 price_changed response, falling back to
     * a fresh GET .../renewal when the body does not carry one.
     * @param array<string,mixed> $res
     * @return array<string,mixed>|null
     */
    private function quoteFromPriceChanged(array $res, int $customerId, int $subId, string $token): ?array
    {
        $candidates = [
            $res['error']['quote'] ?? null,
            $res['error']['data'] ?? null,
            $res['error']['renewal'] ?? null,
            $res['raw']['quote'] ?? null,
            $res['raw']['data'] ?? null,
            $res['data'] ?? null,
        ];
        foreach ($candidates as $candidate) {
            if (is_array($candidate) && isset($candidate['price'])) {
                $quote = $this->quoteFromRenewalData($candidate);
                $quote['warnings'] = $this->quoteWarnings($candidate, []);
                return $quote;
            }
        }
        $fresh = $this->api->getRenewal($customerId, $subId, $token);
        if (!$fresh['ok'] || !is_array($fresh['data'])) {
            return null;
        }
        $data = $fresh['data'];
        $quote = $this->quoteFromRenewalData($data);
        $quote['warnings'] = $this->quoteWarnings($data, $fresh['warnings']);
        return $quote;
    }

    /**
     * A fresh idempotency key for one confirmation screen. The docs ask for a
     * UUID per attempt; a prefix makes it easy to spot in Dee Voch's logs.
     */
    private function newRenewalKey(): string
    {
        return $this->newIdempotencyKey(
            (string)$this->config->get('renewal.idempotency_key_prefix', 'ivr-renew')
        );
    }

    /**
     * One UUID per confirmation screen, with a readable prefix so a charge is
     * easy to find in Dee Voch's logs.
     */
    private function newIdempotencyKey(string $prefix): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40); // version 4
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80); // RFC 4122 variant
        $hex = bin2hex($bytes);
        $uuid = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
        return $prefix !== '' ? $prefix . '-' . $uuid : $uuid;
    }

    /** True when the API says this request hit the 120/min key limit. */
    private function isRateLimited(array $res): bool
    {
        return (int)($res['status'] ?? 0) === 429
            || (string)($res['error']['code'] ?? '') === 'too_many_requests';
    }

    /**
     * Say why an action is not available, then hand the caller to the office.
     * @param array<string,mixed> $state
     */
    private function blockedResponse(array $state, string $key, string $script, array $vars = []): string
    {
        $lang = (string)($state['language'] ?? $this->config->defaultLanguageKey());
        $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Transferred to the office', [
            'step' => (string)($state['step'] ?? ''),
            'reason' => $script,
            'ani' => (string)($state['ani'] ?? ''),
            'has_transfer_number' => trim((string)$this->config->get('flow.transfer_number', '')) !== '',
        ]);
        $this->save($state, 'goodbye', $key);
        return $this->respond([
            $this->say($script, $lang, $vars),
            $this->officeTransferVerb($lang),
            $this->transferNumberVerb(),
        ]);
    }

    /**
     * can.* from a subscription, or null when the API did not send the block.
     * @param array<string,mixed> $sub
     */
    private function canDo(array $sub, string $what): ?bool
    {
        $can = $sub['can'] ?? null;
        if (!is_array($can) || !array_key_exists($what, $can)) {
            return null;
        }
        return (bool)$can[$what];
    }

    /** Normalised amount for comparisons, e.g. "120.00" -> "120.00". */
    /**
     * A quoted price as the number the API expects: 399, not "399" (a strict
     * validator rejects the string form). Cents stay a float. Null when there
     * is nothing numeric to send.
     */
    private function amountValue(mixed $amount): int|float|null
    {
        if (is_int($amount) || is_float($amount)) {
            $value = (float)$amount;
        } else {
            $clean = preg_replace('/[^0-9.]/', '', trim((string)$amount)) ?? '';
            if ($clean === '' || !is_numeric($clean)) {
                return null;
            }
            $value = (float)$clean;
        }
        return fmod($value, 1.0) === 0.0 ? (int)$value : round($value, 2);
    }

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
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'renew_confirm'),
                $this->gatherDtmf('renew_confirm', '1', $prompt, $lang, ['card' => $card]),
            ]);
        }
        return $this->chargeRenewal($state, $key);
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
            // Card state travels with the quote: an expired card must never be
            // offered for charging.
            'card' => is_array($data['card'] ?? null) ? [
                'last_four' => (string)($data['card']['last_four'] ?? ''),
                'expired' => !empty($data['card']['expired']),
            ] : [],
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

    // -- Cards: which card, add one, remove one ---------------------------
    // Nothing here reads a card number out loud or writes one down: the
    // number is collected at the keypad (see startCardEntry) and only the last
    // four are ever spoken or logged.

    /** @param array<string,mixed> $state */
    private function showCardMenu(array $state, string $key, ?string $lead = null, array $leadVars = []): string
    {
        $lang = (string)$state['language'];
        $verbs = [];
        if ($lead !== null) {
            $verbs[] = $this->say($lead, $lang, $leadVars);
        }
        $choices = $this->savedCardChoices($state);
        if ($choices['reason'] === 'session') {
            return $this->sessionExpired($state, $key);
        }
        if ($choices['cards'] !== []) {
            $verbs[] = $this->say('card_list_header', $lang);
            foreach ($choices['cards'] as $index => $card) {
                $verbs[] = $this->say('card_list_item', $lang, [
                    'number' => (string)($index + 1),
                    'last_four' => (string)($card['last_four'] ?? ''),
                    'brand' => $this->cardBrandName((string)($card['brand'] ?? '')),
                ]);
            }
        } else {
            $verbs[] = $this->say('card_none_on_file', $lang);
        }
        // An expired card is not offered for a charge, but it is not made
        // invisible either: "where is my card?" has an answer.
        if ($choices['expired'] > 0 && $this->scriptEntry('card_expired_noted', $lang) !== null) {
            $verbs[] = $this->say('card_expired_noted', $lang);
        }
        $state['card_options'] = $choices['cards'];
        $this->save($state, 'card_choose', $key);
        $verbs[] = $this->gatherDtmf('card_choose', '1', $this->cardChoosePrompt($choices['cards'] !== [], $lang), $lang, [
            'last' => (string)max(1, count($choices['cards'])),
        ]);
        return $this->respond($verbs);
    }

    /**
     * The saved cards, as ids and last four only.
     * @param array<string,mixed> $state
     * @return array{cards:list<array<string,mixed>>,reason:string}
     */
    private function savedCardChoices(array &$state): array
    {
        $usable = $this->usableCards($state);
        $all = is_array($state['cards_cache'] ?? null) ? $state['cards_cache'] : [];
        $expired = 0;
        foreach ($all as $card) {
            if (!empty($card['expired'])) {
                $expired++;
            }
        }
        return ['cards' => $usable['cards'], 'reason' => $usable['reason'], 'expired' => $expired];
    }

    /**
     * Which wording the card list uses. The stock prompt offers "8 to add a new
     * card"; offering a key that cannot work is worse than not mentioning it, so
     * an install that cannot take cards (off, or state not encrypted) uses a
     * prompt without the 8 — and with no cards at all it says so, and offers the
     * office instead of leading the caller round a loop.
     */
    private function cardChoosePrompt(bool $hasCards, string $lang): string
    {
        if ($this->cardEntryReady()) {
            return 'card_choose_prompt';
        }
        $wanted = $hasCards ? 'card_choose_prompt_no_add' : 'card_choose_prompt_none';
        // An install whose scripts.json predates these prompts keeps the stock
        // wording rather than hearing a prompt key read out loud.
        return $this->scriptEntry($wanted, $lang) !== null ? $wanted : 'card_choose_prompt';
    }

    /** "Visa" / "Mastercard" / "American Express" / "card" */
    /**
     * The security code is 3 digits on the back, except on American Express
     * where it is 4 on the front — so the words and the count match the card
     * the caller is holding, and the prompt always says how to finish.
     */
    private function cvvPromptKey(string $brand): string
    {
        return strtolower($brand) === 'amex' ? 'card_cvv_prompt_amex' : 'card_cvv_prompt';
    }

    private function cardBrandName(string $brand): string
    {
        return match (strtolower($brand)) {
            'visa' => 'Visa',
            'mastercard' => 'Mastercard',
            'amex' => 'American Express',
            'discover' => 'Discover',
            'jcb' => 'JCB',
            'diners' => 'Diners Club',
            default => 'card',
        };
    }

    /**
     * A saved card was chosen: charge this subscription to it. 8 adds a card
     * instead (only when card entry is usable at all).
     * @param array<string,mixed> $state
     */
    private function stepCardChoose(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $cards = is_array($state['card_options'] ?? null) ? $state['card_options'] : [];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '9') {
            return $this->goMainMenu($state, $key);
        }
        if ($digits === 'R') {
            return $this->showCardRemove($state, $key);
        }
        if ($digits === '8' && $this->cardEntryReady()) {
            $state['card_return'] = 'card_choose';
            return $this->startCardEntry($state, $key, 'card_choose');
        }
        $index = (int)$digits - 1;
        if (!isset($cards[$index])) {
            $this->save($state, 'card_choose', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'card_choose'),
                $this->gatherDtmf('card_choose', '1', $this->cardChoosePrompt($cards !== [], $lang), $lang, ['last' => (string)max(1, count($cards))]),
            ]);
        }
        // A one-key change of the card a subscription is charged to is a money
        // decision: read it back and make the caller agree first, the same way
        // every charge screen does. The chosen card is held in call state only.
        $state['card_pending'] = [
            'id' => (int)($cards[$index]['id'] ?? 0),
            'last_four' => (string)($cards[$index]['last_four'] ?? ''),
        ];
        $state['card_return'] = 'card_choose';
        $this->save($state, 'card_change_confirm', $key);
        return $this->respond([
            $this->gatherDtmf('card_change_confirm', '1', 'card_change_confirm', $lang, [
                'last_four' => $this->speakDigits((string)($cards[$index]['last_four'] ?? '')),
                'card' => $this->speakDigits((string)($cards[$index]['last_four'] ?? '')),
            ]),
        ]);
    }

    /**
     * "Charge this subscription to the card ending in 4242?" — yes changes it,
     * 2 goes back to the list, 0 is the office. Nothing has changed before the 1.
     * @param array<string,mixed> $state
     */
    private function stepCardChangeConfirm(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $pending = is_array($state['card_pending'] ?? null) ? $state['card_pending'] : [];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '2' || $pending === []) {
            $state['card_pending'] = [];
            return $this->showCardMenu($state, $key);
        }
        if ($digits !== '1') {
            $this->save($state, 'card_change_confirm', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'card_change_confirm'),
                $this->gatherDtmf('card_change_confirm', '1', 'card_change_confirm', $lang, [
                    'last_four' => $this->speakDigits((string)($pending['last_four'] ?? '')),
                    'card' => $this->speakDigits((string)($pending['last_four'] ?? '')),
                ]),
            ]);
        }
        $state['card_pending'] = [];
        $card = ['id' => (int)($pending['id'] ?? 0), 'last_four' => (string)($pending['last_four'] ?? '')];
        $customerId = (int)($state['customer_id'] ?? 0);
        $subId = (int)($state['subscription_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        if ($customerId <= 0 || $subId <= 0 || $token === '') {
            return $this->transfer($state, $key);
        }
        $res = $this->api->setSubscriptionCard($customerId, $subId, (int)($card['id'] ?? 0), $token);
        if (!$res['ok']) {
            $code = (string)($res['error']['code'] ?? '');
            $status = (int)$res['status'];
            if (in_array($code, ['session_required', 'not_your_account', 'invalid_session', 'session_expired'], true)
                || $status === 401 || $status === 403) {
                return $this->sessionExpired($state, $key);
            }
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Card change refused', [
                'status' => $status,
                'error_code' => $code,
                'last_four' => (string)($card['last_four'] ?? ''),
            ]);
            $messageKey = $code === 'card_in_use' ? 'card_in_use' : 'card_change_failed';
            $this->save($state, 'back', $key);
            return $this->respond([
                $this->say($messageKey, $lang),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }
        $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Subscription card changed', [
            'customer_id' => $customerId,
            'subscription_id' => $subId,
            'last_four' => (string)($card['last_four'] ?? ''),
        ]);
        // The subscription now names a different card: the cached copy is stale.
        unset($state['subscription_detail']);
        $state['subscription_id'] = 0;
        return $this->goMainMenu($state, $key, 'card_changed', ['last_four' => (string)($card['last_four'] ?? '')]);
    }

    /**
     * Removing a saved card. The API refuses while a subscription still uses
     * it (card_in_use); that is said out loud and the card stays.
     * @param array<string,mixed> $state
     */
    private function showCardRemove(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $cards = is_array($state['card_options'] ?? null) ? $state['card_options'] : [];
        if (!(bool)$this->config->get('features.card_removal_enabled', false)) {
            return $this->blockedResponse($state, $key, 'card_remove_off');
        }
        if ($cards === []) {
            return $this->showCardMenu($state, $key, 'card_none_on_file');
        }
        $verbs = [$this->say('card_remove_header', $lang)];
        foreach ($cards as $index => $card) {
            $verbs[] = $this->say('card_list_item', $lang, [
                'number' => (string)($index + 1),
                'last_four' => (string)($card['last_four'] ?? ''),
                'brand' => $this->cardBrandName((string)($card['brand'] ?? '')),
            ]);
        }
        $this->save($state, 'card_remove', $key);
        $verbs[] = $this->gatherDtmf('card_remove', '1', 'card_remove_prompt', $lang);
        return $this->respond($verbs);
    }

    /** @param array<string,mixed> $state */
    private function stepCardRemove(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $cards = is_array($state['card_options'] ?? null) ? $state['card_options'] : [];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '9') {
            return $this->showCardMenu($state, $key);
        }
        $index = (int)$digits - 1;
        if (!isset($cards[$index])) {
            $this->save($state, 'card_remove', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'card_remove'),
                $this->gatherDtmf('card_remove', '1', 'card_remove_prompt', $lang),
            ]);
        }
        $card = $cards[$index];
        $customerId = (int)($state['customer_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        if ($customerId <= 0 || $token === '') {
            return $this->transfer($state, $key);
        }
        $res = $this->api->deleteCard($customerId, (int)($card['id'] ?? 0), $token);
        if (!$res['ok']) {
            $code = (string)($res['error']['code'] ?? '');
            $status = (int)$res['status'];
            if (in_array($code, ['session_required', 'not_your_account', 'invalid_session', 'session_expired'], true)
                || $status === 401 || $status === 403) {
                return $this->sessionExpired($state, $key);
            }
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Card removal refused', [
                'status' => $status,
                'error_code' => $code,
                'last_four' => (string)($card['last_four'] ?? ''),
            ]);
            $messageKey = $code === 'card_in_use' ? 'card_in_use' : 'card_remove_failed';
            return $this->showCardMenu($state, $key, $messageKey);
        }
        $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Card removed', [
            'customer_id' => $customerId,
            'last_four' => (string)($card['last_four'] ?? ''),
        ]);
        unset($state['cards_cache'], $state['subscription_detail']);
        return $this->showCardMenu($state, $key, 'card_removed', ['last_four' => (string)($card['last_four'] ?? '')]);
    }

    /**
     * The billing ZIP of a new card: only asked when cards.require_zip is on.
     * @param array<string,mixed> $state
     */
    private function showCardZip(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $this->save($state, 'card_zip', $key);
        return $this->respond([
            $this->gatherDtmf('card_zip', '5', 'card_zip_prompt', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepCardZip(array $state, string $digits, string $key): string
    {
        if (!$this->cardEntryReady()) {
            unset($state['card_entry']);
            return $this->blockedResponse($state, $key, 'card_not_ready');
        }
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        $zip = (string)preg_replace('/\D/', '', $digits);
        if (!preg_match('/^\d{5}$/', $zip)) {
            return $this->cardRetry($state, $key, 'card_zip', 'card_zip_prompt', 'card_zip_invalid');
        }
        $entry = is_array($state['card_entry'] ?? null) ? $state['card_entry'] : [];
        $entry['billing_zip'] = $zip;
        $state['card_entry'] = $entry;
        if ((bool)$this->config->get('cards.require_cvv', false)) {
            $this->save($state, 'card_cvv', $key);
            return $this->respond([
                $this->gatherCardDigits('card_cvv', $this->cvvPromptKey((string)($entry['brand'] ?? '')), $lang, '4', ['brand' => (string)($entry['brand'] ?? '')]),
            ]);
        }
        return $this->submitCard($state, $key);
    }

    // -- Contact details (main menu 5) -------------------------------------
    // One field at a time, each read back before it is saved. The delivery
    // name and address belong to the subscription, not the account: those go
    // to the office.

    /** @param array<string,mixed> $state */
    private function showContactMenu(array $state, string $key, ?string $lead = null): string
    {
        $lang = (string)$state['language'];
        $this->loadContactCustomer($state);
        $verbs = [];
        if ($lead !== null) {
            $verbs[] = $this->say($lead, $lang);
        }
        $this->save($state, 'contact_menu', $key);
        $verbs[] = $this->gatherDtmf('contact_menu', '1', 'contact_menu', $lang);
        return $this->respond($verbs);
    }

    /** @param array<string,mixed> $state */
    private function stepContactMenu(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '9') {
            return $this->goMainMenu($state, $key);
        }
        if ($digits === '1') {
            $this->save($state, 'contact_email', $key);
            return $this->respond([
                $this->say('contact_email_prompt', $lang),
                $this->gatherSpeech('contact_email', 'contact_email_spell', $lang),
            ]);
        }
        if ($digits === '2') {
            $this->save($state, 'contact_phone', $key);
            return $this->respond([
                $this->gatherDtmf('contact_phone', '10', 'contact_phone_prompt', $lang),
            ]);
        }
        if ($digits === '3') {
            $this->save($state, 'contact_second_phone', $key);
            return $this->respond([
                $this->say('contact_second_phone_prompt', $lang),
                $this->gatherDtmf('contact_second_phone', '10', 'contact_second_phone_say', $lang),
            ]);
        }
        if ($digits === '4') {
            return $this->showNewsletterQuestion($state, $key);
        }
        $this->save($state, 'contact_menu', $key);
        return $this->respond([
            $this->errorPrompt('invalid_input', $lang, 'contact_menu'),
            $this->gatherDtmf('contact_menu', '1', 'contact_menu', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function showNewsletterQuestion(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        if (!$this->contactEmailKnown($state)) {
            // Without an address on file the newsletter has nowhere to go: say
            // so, and leave the caller on the menu rather than saving nothing.
            $this->save($state, 'contact_menu', $key);
            return $this->respond([
                $this->say('contact_newsletter_needs_email', $lang),
                $this->gatherDtmf('contact_menu', '1', 'contact_menu', $lang),
            ]);
        }
        $this->save($state, 'contact_newsletter', $key);
        return $this->respond([
            $this->gatherDtmf('contact_newsletter', '1', 'contact_newsletter_prompt', $lang),
        ]);
    }

    /**
     * Read the account once, so the newsletter question knows whether there is
     * an address to send it to. Only the email is kept, and a failed read just
     * means "ask" — never an error on a menu screen.
     * @param array<string,mixed> $state
     */
    private function loadContactCustomer(array &$state): void
    {
        if (is_array($state['customer_detail'] ?? null)) {
            return;
        }
        $customerId = (int)($state['customer_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        if ($customerId <= 0 || $token === '') {
            return;
        }
        $res = $this->api->getCustomer($customerId, $token);
        if (!$res['ok'] || !is_array($res['data'])) {
            return;
        }
        $data = $res['data'];
        $state['customer_detail'] = [
            'email' => (string)($data['email'] ?? ''),
            'phone' => (string)($data['phone'] ?? ''),
            'newsletter' => !empty($data['newsletter']),
        ];
    }

    /** @param array<string,mixed> $state */
    private function contactEmailKnown(array $state): bool
    {
        $draft = is_array($state['contact_draft'] ?? null) ? $state['contact_draft'] : [];
        if (trim((string)($draft['email'] ?? '')) !== '') {
            return true;
        }
        $customer = is_array($state['customer_detail'] ?? null) ? $state['customer_detail'] : [];
        return trim((string)($customer['email'] ?? '')) !== '';
    }

    /**
     * An email address, spelled by the caller, read back letter by letter
     * before anything is saved.
     * @param array<string,mixed> $state
     */
    private function stepContactEmail(array $state, string $speech, string $key): string
    {
        $lang = (string)$state['language'];
        $value = trim($speech);
        if ($value === '') {
            $this->save($state, 'contact_email', $key);
            return $this->respond([
                $this->say('didnt_catch', $lang),
                $this->gatherSpeech('contact_email', 'contact_email_spell', $lang),
            ]);
        }
        if (in_array(mb_strtolower($value), ['skip', 'none', 'cancel', 'stop', 'never mind'], true)) {
            return $this->showContactMenu($state, $key);
        }
        $email = $this->normaliseEmail($value);
        if ($email === '') {
            $this->save($state, 'contact_email', $key);
            return $this->respond([
                $this->say('contact_email_invalid', $lang),
                $this->gatherSpeech('contact_email', 'contact_email_spell', $lang),
            ]);
        }
        $draft = is_array($state['contact_draft'] ?? null) ? $state['contact_draft'] : [];
        $draft['email'] = $email;
        $state['contact_draft'] = $draft;
        $this->save($state, 'contact_email_confirm', $key);
        return $this->respond([
            $this->gatherDtmf('contact_email_confirm', '1', 'contact_email_readback', $lang, [
                'email' => $this->spellOut($email),
            ]),
        ]);
    }

    /**
     * "d a v i d at example dot com" — never one long word.
     *
     * An empty address spells as nothing at all: the read-back prompt would
     * otherwise say "I have ." (a real screen, when a re-ask arrived with the
     * draft it had already been cleared of).
     */
    private function spellOut(string $email): string
    {
        if (trim($email) === '') {
            return '';
        }
        $parts = preg_split('//u', $email, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $spoken = [];
        foreach ($parts as $char) {
            $spoken[] = match ($char) {
                '@' => 'at',
                '.' => 'dot',
                '-' => 'dash',
                '_' => 'underscore',
                default => $char,
            };
        }
        return implode(' ', $spoken);
    }

    /** @param array<string,mixed> $state */
    private function stepContactEmailConfirm(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $draft = is_array($state['contact_draft'] ?? null) ? $state['contact_draft'] : [];
        $email = (string)($draft['email'] ?? '');
        if ($digits === '2') {
            $draft['email'] = '';
            $state['contact_draft'] = $draft;
            $this->save($state, 'contact_email', $key);
            return $this->respond([
                $this->say('contact_email_spell', $lang),
                $this->gatherSpeech('contact_email', 'contact_email_spell', $lang),
            ]);
        }
        if ($digits !== '1') {
            $this->save($state, 'contact_email_confirm', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'contact_email_confirm'),
                $this->gatherDtmf('contact_email_confirm', '1', 'contact_email_readback', $lang, ['email' => $this->spellOut($email)]),
            ]);
        }
        return $this->saveContact($state, $key, 'email', $email, 'contact_email_saved');
    }

    /** @param array<string,mixed> $state */
    private function stepContactPhone(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        $number = $this->phoneDigits($digits);
        if ($number === '') {
            $this->save($state, 'contact_phone', $key);
            return $this->respond([
                $this->say('contact_phone_invalid', $lang),
                $this->gatherDtmf('contact_phone', '10', 'contact_phone_prompt', $lang),
            ]);
        }
        $draft = is_array($state['contact_draft'] ?? null) ? $state['contact_draft'] : [];
        $draft['phone'] = $number;
        $state['contact_draft'] = $draft;
        $this->save($state, 'contact_phone_confirm', $key);
        return $this->respond([
            $this->gatherDtmf('contact_phone_confirm', '1', 'contact_phone_readback', $lang, [
                'phone' => $this->spellDigits($number),
            ]),
        ]);
    }

    /** A US number from keypad digits: '' when it is not one. */
    private function phoneDigits(string $digits): string
    {
        $number = (string)preg_replace('/\D/', '', $digits);
        if (strlen($number) === 11 && str_starts_with($number, '1')) {
            $number = substr($number, 1);
        }
        return preg_match('/^\d{10}$/', $number) === 1 ? $number : '';
    }

    /** "5 5 5, 1 2 3 4" — digits one at a time, in two groups. */
    private function spellDigits(string $digits): string
    {
        if (!preg_match('/^\d{10}$/', $digits)) {
            return implode(' ', preg_split('//', $digits, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        }
        return implode(' ', str_split(substr($digits, 0, 3))) . ', ' . implode(' ', str_split(substr($digits, 3)));
    }

    /** @param array<string,mixed> $state */
    private function stepContactPhoneConfirm(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $draft = is_array($state['contact_draft'] ?? null) ? $state['contact_draft'] : [];
        if ($digits === '2') {
            $draft['phone'] = '';
            $state['contact_draft'] = $draft;
            $this->save($state, 'contact_phone', $key);
            return $this->respond([
                $this->gatherDtmf('contact_phone', '10', 'contact_phone_prompt', $lang),
            ]);
        }
        if ($digits !== '1') {
            $this->save($state, 'contact_phone_confirm', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'contact_phone_confirm'),
                $this->gatherDtmf('contact_phone_confirm', '1', 'contact_phone_readback', $lang, [
                    'phone' => $this->spellDigits((string)($draft['phone'] ?? '')),
                ]),
            ]);
        }
        return $this->saveContact($state, $key, 'phone', (string)($draft['phone'] ?? ''), 'contact_phone_saved');
    }

    /** @param array<string,mixed> $state */
    private function stepContactSecondPhone(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '9') {
            return $this->showContactMenu($state, $key);
        }
        $number = $this->phoneDigits($digits);
        if ($number === '') {
            $this->save($state, 'contact_second_phone', $key);
            return $this->respond([
                $this->say('contact_phone_invalid', $lang),
                $this->gatherDtmf('contact_second_phone', '10', 'contact_second_phone_say', $lang),
            ]);
        }
        return $this->saveContact($state, $key, 'second_phone', $number, 'contact_second_phone_saved');
    }

    /** @param array<string,mixed> $state */
    private function stepContactNewsletter(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits !== '1' && $digits !== '2') {
            $this->save($state, 'contact_newsletter', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'contact_newsletter'),
                $this->gatherDtmf('contact_newsletter', '1', 'contact_newsletter_prompt', $lang),
            ]);
        }
        return $this->saveContact($state, $key, 'newsletter', $digits === '1' ? '1' : '0', 'contact_newsletter_saved');
    }

    /**
     * Save one contact field: only the field the caller just confirmed is
     * sent, and a refusal (email_in_use) is read out in plain words.
     * @param array<string,mixed> $state
     */
    private function saveContact(array $state, string $key, string $field, string $value, string $doneKey): string
    {
        $lang = (string)$state['language'];
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        $customerId = (int)($state['customer_id'] ?? 0);
        $token = (string)($state['session_token'] ?? '');
        if ($customerId <= 0 || $token === '') {
            return $this->transfer($state, $key);
        }
        // The number and the address are what every later call is verified
        // with. One change per call is a cheap limit that stops a stolen phone
        // from being turned into a stolen account in a single session.
        if (in_array($field, ['email', 'phone'], true) && (int)($state['contact_changes'] ?? 0) >= 1) {
            $this->logger->warning($logFile, 'Second contact change in one call refused', [
                'customer_id' => $customerId,
                'field' => $field,
            ]);
            return $this->blockedResponse($state, $key, 'contact_change_once');
        }
        // The address to tell about the change: the copy already read for the
        // menu when there is one, and a single GET when there is not.
        $oldEmail = '';
        if (in_array($field, ['email', 'phone'], true)) {
            $cached = is_array($state['customer_detail'] ?? null) ? $state['customer_detail'] : [];
            $oldEmail = trim((string)($cached['email'] ?? ''));
            if ($oldEmail === '') {
                $before = $this->api->getCustomer($customerId, $token);
                if ($before['ok'] && is_array($before['data'])) {
                    $oldEmail = trim((string)($before['data']['email'] ?? ''));
                }
            }
        }
        $fieldName = (string)$this->config->get('customers.' . $field . '_field', $field);
        $changes = [$fieldName => $field === 'newsletter' ? ($value === '1') : $value];
        $extra = $this->config->get('customers.body', []);
        if (is_array($extra) && $extra !== []) {
            $changes = array_merge($extra, $changes);
        }
        $res = $this->api->updateCustomer($customerId, $token, $changes);
        if (!$res['ok']) {
            $code = (string)($res['error']['code'] ?? '');
            $status = (int)$res['status'];
            if (in_array($code, ['session_required', 'not_your_account', 'invalid_session', 'session_expired'], true)
                || $status === 401 || $status === 403) {
                return $this->sessionExpired($state, $key);
            }
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            $this->logger->warning($logFile, 'Contact update refused', [
                'customer_id' => $customerId,
                'field' => $fieldName,
                'status' => $status,
                'error_code' => $code,
            ]);
            $messageKey = $code === 'email_in_use' ? 'contact_email_in_use' : 'contact_update_failed';
            return $this->showContactMenu($state, $key, $messageKey);
        }
        $this->logger->info($logFile, 'Contact detail updated', [
            'customer_id' => $customerId,
            'field' => $fieldName,
        ]);
        // The phone number and the email are the identity every later call is
        // verified with, so changing one is an account event: it goes in the
        // admin log with the call id and the ANI, not only in the call log.
        // (There is no API to tell the old address or number — the office is
        // the one who can.)
        if (in_array($field, ['email', 'phone'], true)) {
            $mask = $field === 'email' ? $this->maskEmail($value) : $this->maskPhone($value);
            $this->logger->warning(
                (string)$this->config->get('logging.admin_log', 'admin.log'),
                'SECURITY: contact detail changed from the phone',
                [
                    'customer_id' => $customerId,
                    'field' => $fieldName,
                    'new_value' => $mask,
                    'ani' => (string)($state['ani'] ?? ''),
                    'call_key' => substr((string)($state['_key'] ?? ''), 0, 12),
                    'at' => gmdate('c'),
                ]
            );
            $state['contact_changes'] = (int)($state['contact_changes'] ?? 0) + 1;
            // Tell the old address, from our own server: a log line protects
            // nobody, an email the customer can act on does. (Dee Voch should
            // do this too — this is the half we control.)
            if ($oldEmail !== '' && $this->alerts->sendEmail(
                $oldEmail,
                'Your Dee Voch contact details were changed by phone',
                "Your Dee Voch account details were changed from a phone call on " . gmdate('F j, Y') . ".

"
                . "Changed: " . ($field === 'email' ? 'the email address' : 'the phone number') . "
"
                . "New value: " . $mask . "
"
                . "Calling from a number ending in: " . $this->lastFour((string)($state['ani'] ?? '')) . "

"
                . "If this was not you, call our office straight away."
            )) {
                $this->logger->info($logFile, 'Contact change notice emailed', ['customer_id' => $customerId]);
            } else {
                $this->logger->warning($logFile, 'Contact change notice could not be emailed', ['customer_id' => $customerId]);
            }
        }
        // The account record changed: the cached copy is stale.
        unset($state['customer_detail']);
        $state['contact_draft'] = [];
        // Said out loud, so nobody believes a changed number is invisible.
        $notice = in_array($field, ['email', 'phone'], true) ? 'contact_change_notice' : $doneKey;
        return $this->showContactMenu($state, $key, $notice);
    }

    /** "d***d@example.com": enough for the office to recognise, not to reuse. */
    private function maskEmail(string $email): string
    {
        [$user, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $first = mb_substr($user, 0, 1);
        $last = $user === '' ? '' : mb_substr($user, -1);
        return $first . '***' . $last . '@' . $domain;
    }

    /**
     * "A charge is in the air right now." Written to state before the request
     * leaves, so a call that drops mid-charge leaves a line the office can
     * follow (idempotency key, step, who) instead of a silent half-order.
     * @param array<string,mixed> $state
     */
    private function markCharge(
        array $state,
        string $key,
        string $idempotencyKey,
        string $kind = '',
        array $ids = [],
        string $amount = '',
        ?array $body = null
    ): void {
        // Everything needed to *finish the story* after a drop: which request
        // it was (so it can be replayed with the same key), for how much, for
        // whom. A body that carries a card number is only kept when the state
        // is encrypted at rest; otherwise it is dropped and the drop is
        // resolved by a human rather than by a replay.
        $replay = $body;
        if (is_array($body) && isset($body['card']) && is_array($body['card']) && !$this->state->encryptionUsable()) {
            $replay = null;
        }
        $state['charge_in_flight'] = [
            'key' => $idempotencyKey,
            'kind' => $kind,
            'stage' => 'sending',
            'amount' => $amount,
            'ids' => $ids,
            'replay' => $replay,
            'at' => gmdate('c'),
        ];
        $this->state->save($key, $state);
    }

    /**
     * The API answered: keep what it said, so a call that ends here leaves a
     * record the office can trust rather than "something may have happened".
     * @param array<string,mixed> $state
     */
    private function chargeAnswered(array $state, string $key, string $outcome, string $detail = ''): void
    {
        $record = is_array($state['charge_in_flight'] ?? null) ? $state['charge_in_flight'] : [];
        if ($record === []) {
            return;
        }
        $record['stage'] = 'sent';
        $record['outcome'] = $outcome;
        $record['detail'] = $detail;
        $state['charge_in_flight'] = $record;
        $this->state->save($key, $state);
        $this->chargeTouched = true;
    }

    /**
     * Classify a create/charge response in one place, so the alert and the
     * caller hear the same verdict.
     * @param array<string,mixed> $res
     * @return array{outcome:string,detail:string}
     */
    private function chargeOutcome(array $res): array
    {
        if ($res['ok']) {
            $data = is_array($res['data'] ?? null) ? $res['data'] : [];
            if (array_key_exists('complete', $data) && !$data['complete']) {
                return ['outcome' => 'pending', 'detail' => 'received but not complete'];
            }
            $charged = $data['total_charged'] ?? ($data['expected_total'] ?? '');
            return ['outcome' => 'charged', 'detail' => $charged !== '' ? 'total charged ' . (string)$charged : ''];
        }
        $code = (string)($res['error']['code'] ?? '');
        if (in_array($code, ['card_declined', 'insufficient_funds', 'payment_failed', 'payment_declined', 'card_expired', 'card_required'], true)) {
            return ['outcome' => 'declined', 'detail' => 'code ' . $code];
        }
        $status = (int)($res['status'] ?? 0);
        if ($status === 0 || $status >= 500) {
            return ['outcome' => 'unknown', 'detail' => 'status ' . $status];
        }
        return ['outcome' => 'refused', 'detail' => 'status ' . $status . ' code ' . $code];
    }

    /**
     * Called with the response about to go out: an answered charge has been
     * spoken in it, so the record is no longer pending. A charge that never
     * reached this point stays for disconnect() to resolve.
     */
    private function clearChargeIfAnswered(string $key): void
    {
        $state = $this->state->load($key) ?? [];
        $record = is_array($state['charge_in_flight'] ?? null) ? $state['charge_in_flight'] : [];
        if ($record === [] || (string)($record['stage'] ?? '') !== 'sent') {
            return;
        }
        $state['charge_in_flight'] = [];
        $this->state->save($key, $state);
    }

    /**
     * The caller hung up and a charge may be outstanding. This is the one place
     * money may have moved without anyone hearing the answer, so it is resolved
     * rather than remembered:
     *
     *  - stage "sent" without an outcome (the request went out, the answer was
     *    lost): replay it with the SAME idempotency key. The API returns the
     *    original result (Idempotent-Replayed), so nothing is charged twice,
     *    and `request_in_progress` is waited on rather than guessed at.
     *  - stage "sending" (it may never have left): never replayed — a request
     *    that was never sent must not become a charge after the caller hung up.
     *  - anything else: reported with whatever is known.
     *
     * Every case ends in an alert a human will actually see (log, webhook,
     * email) with the real outcome, not "something may have happened".
     * @param array<string,mixed> $state
     * @param array<string,mixed> $record
     */
    private function resolveDroppedCharge(array $state, array $record): void
    {
        $key = (string)($record['key'] ?? '');
        $kind = (string)($record['kind'] ?? '');
        $stage = (string)($record['stage'] ?? '');
        $outcome = (string)($record['outcome'] ?? '');
        $detail = (string)($record['detail'] ?? '');
        $replay = is_array($record['replay'] ?? null) ? $record['replay'] : null;

        $resolved = '';
        $tries = 0;
        if ($stage === 'sent' && $outcome === '' && $replay !== null) {
            // The one safe replay: the request was sent and its answer was lost.
            // kind-specific, so a dropped renewal and a dropped order each
            // honour the block they were configured under.
            $prefix = $kind === 'renew' ? 'renewal' : 'subscription';
            $max = max(1, (int)$this->config->get($prefix . '.in_progress_tries',
                (int)$this->config->get('subscription.in_progress_tries', 3)));
            while ($tries < $max) {
                $tries++;
                $res = $this->replayCharge($record, $replay);
                $verdict = $this->chargeOutcome($res);
                $resolved = $verdict['outcome'];
                $detail = $verdict['detail'];
                $stillWorking = (string)($res['error']['code'] ?? '') === 'request_in_progress'
                    || (int)($res['status'] ?? 0) === 0;
                if (!$stillWorking) {
                    break;
                }
                $wait = max(1, (int)$this->config->get('subscription.in_progress_wait_seconds', 2));
                if ($tries < $max) {
                    sleep($wait);
                }
            }
        } elseif ($stage === 'sent' && $outcome !== '') {
            // The answer arrived inside a request that never finished: the
            // caller hung up without hearing it.
            $resolved = $outcome;
        }

        $verdictWord = match (true) {
            $resolved === 'charged' => 'charged',
            $resolved === 'pending' => 'received but not complete',
            $resolved === 'declined' => 'declined, nothing charged',
            $resolved === 'refused' => 'refused, nothing charged',
            $resolved === 'unknown' => 'unknown — the API did not answer',
            default => $stage === 'sending'
                ? 'unknown — the request may not have been sent at all'
                : 'unknown — could not be replayed',
        };

        $this->alerts->notify(
            'Call ended with a charge outstanding (' . ($kind !== '' ? $kind : 'charge') . '): ' . $verdictWord,
            [
                'outcome' => $verdictWord,
                'kind' => $kind,
                'amount' => (string)($record['amount'] ?? ''),
                'idempotency' => $key,
                'customer_id' => (string)($record['ids']['customer_id'] ?? ($state['customer_id'] ?? '')),
                'subscription_id' => (string)($record['ids']['subscription_id'] ?? ($state['subscription_id'] ?? '')),
                'ani' => (string)($state['ani'] ?? ''),
                'detail' => $detail,
                'replayed' => $tries > 0 ? 'yes (same key, ' . $tries . ' attempt(s))' : 'no',
                'started' => (string)($record['at'] ?? ''),
            ],
            $verdictWord === 'charged' || $verdictWord === 'unknown' ? 'error' : 'warning'
        );
    }

    /**
     * Re-send the exact request that may already have run. The idempotency key
     * makes it the same request: the API replays its original answer instead of
     * charging a second time.
     * @param array<string,mixed> $record
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private function replayCharge(array $record, array $body): array
    {
        $token = (string)($record['ids']['token'] ?? '');
        $customerId = (int)($record['ids']['customer_id'] ?? 0);
        $subId = (int)($record['ids']['subscription_id'] ?? 0);
        $key = (string)($record['key'] ?? '');
        return match ((string)($record['kind'] ?? '')) {
            'signup' => $this->api->createSignup($body, $key),
            'add' => $this->api->createSubscription($customerId, $token, $key, $body),
            'renew' => $this->api->renewSubscription(
                $customerId,
                $subId,
                $token,
                $key,
                isset($body['expected_total']) ? ['expected_total' => $body['expected_total']] : []
            ),
            default => ['ok' => false, 'status' => 0, 'data' => [], 'warnings' => [], 'error' => ['code' => 'no_replay', 'message' => 'Nothing to replay.']],
        };
    }

    /** The last four digits of a number, or "" when there is nothing to say. */
    private function lastFour(string $number): string
    {
        $digits = (string)preg_replace('/\D/', '', $number);
        return strlen($digits) >= 4 ? substr($digits, -4) : '';
    }

    /** "***-***-0100": the last four only, same as a card. */
    private function maskPhone(string $phone): string
    {
        $digits = (string)preg_replace('/\D/', '', $phone);
        return $digits === '' ? '***' : '***' . substr($digits, -4);
    }

    /** Lower-case, one @, a dot after it: anything else is not an address. */
    private function normaliseEmail(string $spoken): string
    {
        $text = mb_strtolower(trim($spoken));
        $text = str_replace([' at ', ' dot ', ' underscore ', ' dash '], ['@', '.', '_', '-'], ' ' . $text . ' ');
        $text = trim(str_replace(' ', '', $text));
        $text = preg_replace('/[^a-z0-9@._+-]/', '', $text) ?? '';
        if (substr_count($text, '@') !== 1) {
            return '';
        }
        [$user, $domain] = explode('@', $text, 2);
        if ($user === '' || $domain === '' || !str_contains($domain, '.') || str_ends_with($domain, '.')) {
            return '';
        }
        return $text;
    }

    // -- New-customer signup (main menu 7, or "I would like to sign up") ---
    //
    //   POST /signups            (signup.path)      -> create account + order
    //   GET  /promos/{code}      (signup.promo_path) -> is this code valid here
    //   GET  /terms              (signup.terms_path) -> only if the caller asks
    //   POST /quote              (shared with add)   -> the total
    //
    // The signup endpoint is not in the API docs we have: the path, every
    // field name, the promo lookup and the extra body all come from config,
    // and the whole screen is behind features.new_customer_signup_enabled.
    // Nothing is charged without a spoken yes to an exact total and card.

    /**
     * Is new-customer signup switched on? Either flag does it: the feature flag
     * (what the admin status page shows) or the `signup` block's own switch, so
     * an install that turned it on in either place gets the same flow.
     */
    private function signupEnabled(): bool
    {
        return (bool)$this->config->get('features.new_customer_signup_enabled', false)
            || (bool)$this->config->get('signup.enabled', false);
    }

    /** @param array<string,mixed> $state */
    private function startSignup(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        if (!$this->signupEnabled()) {
            return $this->transfer($state, $key);
        }
        if (!$this->cardEntryReady()) {
            // A brand-new customer has no card on file and every order is
            // charged, so a signup with no way to take a card would collect
            // eight screens and then stop. Say it now, then hand over.
            $this->save($state, 'transfer', $key);
            return $this->respond([
                $this->say('card_not_ready', $lang),
                $this->say('transfer_to_office', $lang),
                $this->transferNumberVerb(),
            ]);
        }
        $state['signup_mode'] = true;
        $state['signup'] = [];
        $state['signup_card'] = [];
        $state['signup_key'] = '';
        $state['signup_quote'] = [];
        $state['signup_promo'] = [];
        $state['add_plans'] = [];
        $state['add_cycle'] = [];
        $state['add_start_weeks'] = [];
        $state['address_draft'] = [];
        $this->save($state, 'signup_zip', $key);
        return $this->respond([
            $this->gatherDtmf('signup_zip', '5', 'signup_zip_prompt', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepSignupZip(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '9') {
            return $this->goMainMenu($state, $key);
        }
        if (!preg_match('/^\d{5}$/', $digits)) {
            $this->save($state, 'signup_zip', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'signup_zip'),
                $this->gatherDtmf('signup_zip', '5', 'signup_zip_prompt', $lang),
            ]);
        }
        $res = $this->api->getZone($digits);
        if (!$res['ok']) {
            $code = (string)($res['error']['code'] ?? '');
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            if ($code === 'zip_not_served' || (int)$res['status'] === 404) {
                // "I can take your name for the office" has to be true: take it,
                // then promise the call back instead of dropping the caller.
                $this->logger->info($logFile, 'Signup refused: ZIP not served', ['zip' => $digits]);
                $state['signup_zip_outside'] = $digits;
                $this->save($state, 'callback_name', $key);
                // "We'll call you back" names the number it will call, so the
                // office never rings a line the caller did not expect.
                return $this->respond([
                    $this->say('signup_zip_not_served', $lang, ['zip' => $digits]),
                    $this->gatherSpeech('callback_name', 'callback_name_prompt', $lang, [
                        'last_four' => $this->lastFour((string)($state['ani'] ?? '')),
                    ]),
                ]);
            }
            $this->logger->warning($logFile, 'Could not read the zone for signup', [
                'zip' => $digits,
                'status' => (int)$res['status'],
                'error_code' => $code,
            ]);
            $this->save($state, 'signup_zip', $key);
            return $this->respond([
                $this->say('add_zip_failed', $lang),
                $this->gatherDtmf('signup_zip', '5', 'signup_zip_prompt', $lang),
            ]);
        }
        $zone = is_array($res['data']) ? $res['data'] : [];
        $plans = $this->addPlans($zone, $digits);
        if ($plans === []) {
            // A zone we serve but cannot sell from is a dead end worth a menu:
            // the caller can try another ZIP, go back, or ask for a person.
            $this->logger->info($logFile, 'Signup refused: zone has no plans this install can sell', ['zip' => $digits]);
            $this->save($state, 'signup_zip_unavailable', $key);
            return $this->respond([
                $this->say('signup_zip_unavailable', $lang, ['zip' => $digits]),
                $this->gatherDtmf('signup_zip_unavailable', '1', 'signup_zip_unavailable_prompt', $lang),
            ]);
        }
        $city = trim((string)($zone['city'] ?? ''));
        $zoneState = trim((string)($zone['state'] ?? ''));
        $start = trim((string)($zone['first_start_week'] ?? ''));
        if ($start === '') {
            $weeks = $this->listOfArrays($zone['start_weeks'] ?? []);
            $start = trim((string)($weeks[0]['date'] ?? ''));
        }
        $state['add_zip'] = $digits;
        $state['add_zone'] = [
            'city' => $city,
            'state' => $zoneState,
            'currency' => strtoupper((string)($zone['currency'] ?? '')),
            'start' => $start,
        ];
        $state['add_plans'] = $plans;
        $state['add_start_weeks'] = $this->addStartWeeks($zone);
        $state['add_start'] = '';
        $state['address_draft'] = [
            'zip' => $digits,
            'city' => $city,
            'state' => $zoneState,
            'address_line_1' => '',
            'address_line_2' => '',
        ];
        $state['signup_quote'] = [];
        $state['signup_key'] = '';
        $verbs = [];
        if ($city !== '' && $zoneState !== '') {
            $verbs[] = $this->say('address_zip_found', $lang, ['zip' => $digits, 'city' => $city, 'state' => $zoneState]);
        }
        // One <Say> for the whole screen: header, every plan, the prompt.
        $verbs[] = $this->xml->gather(
            $this->xml->actionUrl('signup_plan'),
            $this->gatherAttrs('signup_plan', '1', $lang, [
                'timeout' => (string)$this->config->get('gather.timeout_seconds', '8'),
            ]),
            $this->planLines($plans, 'signup_plans_header', 'signup_plan_prompt', $lang)
        );
        $this->save($state, 'signup_plan', $key);
        return $this->respond($verbs);
    }

    /**
     * The zone answered but has no plan this install can sell. Nothing is
     * wrong with the caller, so nothing is charged and nobody is transferred
     * unless they ask: 1 re-asks for a ZIP, 9 is the main menu, 2/0 the office.
     * @param array<string,mixed> $state
     */
    private function stepSignupZipUnavailable(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $digits = trim($digits);
        if ($digits === '1') {
            $this->save($state, 'signup_zip', $key);
            return $this->respond([
                $this->say('signup_zip_unavailable_again', $lang),
                $this->gatherDtmf('signup_zip', '5', 'signup_zip_prompt', $lang),
            ]);
        }
        if ($digits === '2' || $digits === '0') {
            return $this->transfer($state, $key, 'signup: no plans in the zone');
        }
        if ($digits === '9') {
            return $this->goMainMenu($state, $key);
        }
        $this->save($state, 'signup_zip_unavailable', $key);
        return $this->respond([
            $this->errorPrompt('invalid_input', $lang, 'signup_zip_unavailable'),
            $this->gatherDtmf('signup_zip_unavailable', '1', 'signup_zip_unavailable_prompt', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepSignupPlan(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $plans = array_values(is_array($state['add_plans'] ?? null) ? $state['add_plans'] : []);
        $digits = trim($digits);
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '9') {
            return $this->goMainMenu($state, $key);
        }
        if ($digits === '') {
            return $this->showSignupPlans($state, $key);
        }
        $index = ctype_digit($digits) ? ((int)$digits - 1) : -1;
        if (!isset($plans[$index])) {
            $this->save($state, 'signup_plan', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'signup_plan'),
                $this->gatherDtmf('signup_plan', '1', 'signup_plan_prompt', $lang),
            ]);
        }
        $state['add_cycle'] = $plans[$index];
        $state['signup_quote'] = [];
        $state['signup_key'] = '';
        if ($this->shouldAskStart($state)) {
            return $this->showSignupStart($state, $key);
        }
        return $this->showSignupName($state, $key);
    }

    /** @param array<string,mixed> $state */
    /**
     * "That plan is no longer available": say it, then read the list again.
     * A vanished start week reads the weeks again; a vanished plan goes back
     * to the plans (and from there to the weeks).
     * @param array<string,mixed> $state
     */
    private function reReadSignupPlans(array $state, string $key, string $reasonKey): string
    {
        $lang = (string)$state['language'];
        $verbs = [$this->say($reasonKey, $lang)];
        $weeks = is_array($state['add_start_weeks'] ?? null) ? $state['add_start_weeks'] : [];
        if ($reasonKey === 'start_week_not_offered' && $weeks !== []) {
            $cap = max(0, (int)$this->config->get('subscription.max_start_weeks', 0));
            if ($cap > 0) {
                $weeks = array_slice($weeks, 0, min(8, $cap));
            }
            $verbs[] = $this->xml->gather(
                $this->xml->actionUrl('signup_start'),
                $this->gatherAttrs('signup_start', '1', $lang, [
                    'timeout' => (string)$this->config->get('gather.timeout_seconds', '8'),
                ]),
                $this->startWeekLines($weeks, $lang)
            );
            $this->save($state, 'signup_start', $key);
            return $this->respond($verbs);
        }
        $plans = is_array($state['add_plans'] ?? null) ? $state['add_plans'] : [];
        if ($plans === []) {
            return $this->startSignup($state, $key);
        }
        $verbs[] = $this->xml->gather(
            $this->xml->actionUrl('signup_plan'),
            $this->gatherAttrs('signup_plan', '1', $lang, [
                'timeout' => (string)$this->config->get('gather.timeout_seconds', '8'),
            ]),
            $this->planLines($plans, 'signup_plans_header', 'signup_plan_prompt', $lang)
        );
        $this->save($state, 'signup_plan', $key);
        return $this->respond($verbs);
    }

    private function showSignupPlans(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $plans = is_array($state['add_plans'] ?? null) ? $state['add_plans'] : [];
        if ($plans === []) {
            return $this->startSignup($state, $key);
        }
        // One <Say> for the whole screen: header, every plan, the prompt.
        $verbs[] = $this->xml->gather(
            $this->xml->actionUrl('signup_plan'),
            $this->gatherAttrs('signup_plan', '1', $lang, [
                'timeout' => (string)$this->config->get('gather.timeout_seconds', '8'),
            ]),
            $this->planLines($plans, 'signup_plans_header', 'signup_plan_prompt', $lang)
        );
        $this->save($state, 'signup_plan', $key);
        return $this->respond($verbs);
    }

    /**
     * The start week, when the zone offers a real choice. The Parshas are
     * named by the zone's labels, so the caller hears which week is which.
     * @param array<string,mixed> $state
     */
    private function showSignupStart(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $weeks = is_array($state['add_start_weeks'] ?? null) ? $state['add_start_weeks'] : [];
        $cap = max(0, (int)$this->config->get('subscription.max_start_weeks', 0));
        if ($cap > 0) {
            $weeks = array_slice($weeks, 0, min(8, $cap));
        }
        $this->save($state, 'signup_start', $key);
        return $this->respond([
            $this->xml->gather(
                $this->xml->actionUrl('signup_start'),
                $this->gatherAttrs('signup_start', '1', $lang, [
                    'timeout' => (string)$this->config->get('gather.timeout_seconds', '8'),
                ]),
                $this->startWeekLines($weeks, $lang)
            ),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepSignupStart(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $weeks = is_array($state['add_start_weeks'] ?? null) ? $state['add_start_weeks'] : [];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '9') {
            return $this->showSignupPlans($state, $key);
        }
        $index = (int)$digits - 1;
        if (!isset($weeks[$index])) {
            $this->save($state, 'signup_start', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'signup_start'),
                $this->gatherDtmf('signup_start', '1', 'signup_start_prompt', $lang),
            ]);
        }
        $state['add_start'] = (string)($weeks[$index]['date'] ?? '');
        return $this->showSignupName($state, $key);
    }

    /**
     * The name, and the question that goes with it.
     *
     * $promptKey lets the same screen re-ask: the first time it is the
     * question, after a missed attempt it is the question plus what to press
     * ("...or press 2 to spell it on the keypad"). Both are the same screen, so
     * there is one place where the name is asked.
     * @param array<string,mixed> $state
     */
    private function showSignupName(array $state, string $key, string $promptKey = 'signup_name_prompt'): string
    {
        $lang = (string)$state['language'];
        $this->save($state, 'signup_name', $key);
        $prompt = $this->scriptEntry($promptKey, $lang) !== null
            ? $promptKey
            : 'signup_name_prompt';
        return $this->respond([
            $this->gatherDtmf('signup_name', '', $prompt, $lang),
        ]);
    }

    /**
     * The spoken name, or -- when the switch transcribes nothing -- the name
     * keyed in. A name is two words, and two words fit on a keypad: each word
     * is its letters (7,3,8,3,7 = peter; 0 between words; 1 for a space).
     * @param array<string,mixed> $state
     */
    private function stepSignupName(array $state, string $speech, string $key): string
    {
        $lang = (string)$state['language'];
        $digits = trim((string)($state['_digits'] ?? ''));
        $name = trim($speech);
        $typed = $digits !== '';
        if ($name === '' && $typed) {
            $name = $this->lettersFromKeys($digits);
        }
        if ($name === '' || mb_strlen($name) < 2) {
            // Nothing usable: say what to do, in the re-ask that offers the
            // keypad as well.
            $this->save($state, 'signup_name', $key);
            $this->say('didnt_catch', $lang);
            return $this->showSignupName($state, $key, 'signup_name_prompt_again');
        }
        $signup = is_array($state['signup'] ?? null) ? $state['signup'] : [];
        $signup['name'] = $name;
        $signup['name_typed'] = $typed;
        $state['signup'] = $signup;
        // The account is created under exactly this text, so it is read back
        // before anything else is asked.
        $this->save($state, 'signup_name_confirm', $key);
        $inner = $this->sayLines([
            ['key' => 'signup_name_readback', 'vars' => ['name' => $name]],
            ['key' => 'signup_name_confirm_prompt', 'vars' => []],
        ], $lang);
        return $this->respond([
            $this->xml->gather(
                $this->xml->actionUrl('signup_name_confirm'),
                $this->gatherAttrs('signup_name_confirm', '1', $lang, [
                    'timeout' => (string)$this->config->get('gather.timeout_seconds', '8'),
                ]),
                $inner
            ),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepSignupNameConfirm(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $signup = is_array($state['signup'] ?? null) ? $state['signup'] : [];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '2') {
            // Spell it again: the same name screen, opened with the spelling
            // question rather than the voice one.
            return $this->showSignupName($state, $key, 'signup_name_spell_prompt');
        }
        if ($digits !== '1') {
            $this->save($state, 'signup_name_confirm', $key);
            $name = (string)($signup['name'] ?? '');
            $verbs = [$this->errorPrompt('invalid_input', $lang, 'signup_name_confirm')];
            if ($name !== '') {
                $verbs[] = $this->say('signup_name_readback', $lang, ['name' => $name]);
            }
            $verbs[] = $this->gatherDtmf('signup_name_confirm', '1', 'signup_name_confirm_prompt', $lang);
            return $this->respond($verbs);
        }
        $this->save($state, 'signup_phone', $key);
        return $this->respond([
            $this->gatherDtmf('signup_phone', '10', 'signup_phone_prompt', $lang),
        ]);
    }

    /**
     * The phone is keyed (a number read out by a caller is a number we would
     * have to guess at), then read back before it becomes their account.
     * @param array<string,mixed> $state
     */
    private function stepSignupPhone(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '9') {
            return $this->showSignupName($state, $key);
        }
        $number = $this->phoneDigits($digits);
        if ($number === '') {
            $this->save($state, 'signup_phone', $key);
            return $this->respond([
                $this->say('contact_phone_invalid', $lang),
                $this->gatherDtmf('signup_phone', '10', 'signup_phone_prompt', $lang),
            ]);
        }
        $signup = is_array($state['signup'] ?? null) ? $state['signup'] : [];
        $signup['phone'] = $number;
        $state['signup'] = $signup;
        // This number is the identity for every later call: one wrong digit and
        // the customer can never receive a code. It is read back and confirmed.
        $this->save($state, 'signup_phone_confirm', $key);
        return $this->respond([
            $this->say('signup_phone_confirm_readback', $lang, ['phone' => $this->spellDigits($number)]),
            $this->gatherDtmf('signup_phone_confirm', '1', 'signup_phone_confirm_prompt', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepSignupPhoneConfirm(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $signup = is_array($state['signup'] ?? null) ? $state['signup'] : [];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '2') {
            $this->save($state, 'signup_phone', $key);
            return $this->respond([
                $this->gatherDtmf('signup_phone', '10', 'signup_phone_prompt', $lang),
            ]);
        }
        if ($digits !== '1') {
            $this->save($state, 'signup_phone_confirm', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'signup_phone_confirm'),
                $this->say('signup_phone_confirm_readback', $lang, ['phone' => $this->spellDigits((string)($signup['phone'] ?? ''))]),
                $this->gatherDtmf('signup_phone_confirm', '1', 'signup_phone_confirm_prompt', $lang),
            ]);
        }
        $this->save($state, 'signup_email', $key);
        return $this->respond([
            $this->gatherDtmf('signup_email', '1', 'signup_email_prompt', $lang),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepSignupEmail(array $state, string $speech, string $key): string
    {
        $lang = (string)$state['language'];
        $value = $this->fieldText($state, $speech);
        // 0 on its own: no email, as the prompt says. A 0 inside a spelled
        // address is a space, so this only fires when nothing else was keyed.
        if ($this->keysSayNone($state) && trim($speech) === '') {
            return $this->showSignupAddress($state, $key);
        }
        if ($value === '') {
            // Nothing said: the email is optional, so move on rather than
            // blocking a signup on a mailbox.
            return $this->showSignupAddress($state, $key);
        }
        if (in_array(mb_strtolower($value), ['skip', 'no', 'none', 'no thanks', 'without', 'nothing'], true)) {
            return $this->showSignupAddress($state, $key);
        }
        $email = $this->normaliseEmail($value);
        if ($email === '') {
            $this->save($state, 'signup_email', $key);
            return $this->respond([
                $this->say('contact_email_invalid', $lang),
                $this->gatherSpeech('signup_email', 'signup_email_spell', $lang),
            ]);
        }
        if ($email === '') {
            // Nothing to read back (the address normalised to nothing): the
            // email is optional, so carry on instead of spelling an empty string.
            return $this->showSignupAddress($state, $key);
        }
        $signup = is_array($state['signup'] ?? null) ? $state['signup'] : [];
        $signup['email_draft'] = $email;
        $state['signup'] = $signup;
        $this->save($state, 'signup_email_confirm', $key);
        return $this->respond([
            $this->gatherDtmf('signup_email_confirm', '1', 'contact_email_readback', $lang, [
                'email' => $this->spellOut($email),
            ]),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepSignupEmailConfirm(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $signup = is_array($state['signup'] ?? null) ? $state['signup'] : [];
        $email = (string)($signup['email_draft'] ?? '');
        if ($digits === '2') {
            $signup['email_draft'] = '';
            $state['signup'] = $signup;
            $this->save($state, 'signup_email', $key);
            return $this->respond([
                $this->gatherSpeech('signup_email', 'signup_email_spell', $lang),
            ]);
        }
        if ($email === '') {
            // The draft was cleared before the answer arrived: ask again rather
            // than spell nothing back.
            $this->save($state, 'signup_email', $key);
            return $this->respond([
                $this->gatherSpeech('signup_email', 'signup_email_spell', $lang),
            ]);
        }
        if ($digits !== '1') {
            $this->save($state, 'signup_email_confirm', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'signup_email_confirm'),
                $this->gatherDtmf('signup_email_confirm', '1', 'contact_email_readback', $lang, ['email' => $this->spellOut($email)]),
            ]);
        }
        $signup['email'] = $email;
        $signup['email_draft'] = '';
        $state['signup'] = $signup;
        return $this->showSignupAddress($state, $key);
    }

    /**
     * The delivery address: street and apartment, with the city and state the
     * zone already told us (asked for only when the zone did not know).
     * @param array<string,mixed> $state
     */
    private function showSignupAddress(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $state['address_mode'] = 'signup';
        $draft = is_array($state['address_draft'] ?? null) ? $state['address_draft'] : [];
        $draft['zip'] = (string)($state['add_zip'] ?? ($draft['zip'] ?? ''));
        $state['address_draft'] = $draft;
        $this->save($state, 'addr_line1', $key);
        return $this->respond([
            $this->say('signup_address_start', $lang),
            $this->gatherSpeech('addr_line1', 'address_line1_prompt', $lang),
        ]);
    }

    /**
     * The promo code, if there is one. A code that the API does not know (or
     * that does not apply here) is said kindly and the signup carries on: a
     * mistyped code must never cost the order.
     * @param array<string,mixed> $state
     */
    private function showSignupPromo(array $state, string $key, ?string $lead = null): string
    {
        $lang = (string)$state['language'];
        $verbs = [];
        if ($lead !== null) {
            $verbs[] = $this->say($lead, $lang);
        }
        $this->save($state, 'signup_promo', $key);
        $verbs[] = $this->gatherSpeech('signup_promo', 'signup_promo_prompt', $lang);
        return $this->respond($verbs);
    }

    /** @param array<string,mixed> $state */
    private function stepSignupPromo(array $state, string $speech, string $key): string
    {
        $lang = (string)$state['language'];
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        $value = trim($speech);
        $signup = is_array($state['signup'] ?? null) ? $state['signup'] : [];
        // A bare keyed 0 is "none", as the prompt says; a spelled code keeps
        // the 0s that are part of it.
        if ($this->keysSayNone($state) && trim($speech) === '') {
            $signup['promo_code'] = '';
            $state['signup'] = $signup;
            return $this->showSignupQuote($state, $key);
        }
        if ($value === '' || in_array(mb_strtolower($value), ['skip', 'no', 'none', 'no thanks', 'without'], true)) {
            $signup['promo_code'] = '';
            $state['signup'] = $signup;
            return $this->showSignupQuote($state, $key);
        }
        $code = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $value));
        if ($code === '') {
            return $this->showSignupPromo($state, $key, 'signup_promo_invalid_code');
        }
        $cycle = is_array($state['add_cycle'] ?? null) ? $state['add_cycle'] : [];
        $res = $this->api->getPromo($code, [
            'zip' => (string)($state['add_zip'] ?? ''),
            'cycle_id' => (string)(int)($cycle['cycle_id'] ?? 0),
            'phone' => (string)($signup['phone'] ?? ''),
        ]);
        $message = (string)($res['error']['message'] ?? '');
        if (!$res['ok']) {
            $this->logger->info($logFile, 'Promo code refused', [
                'status' => (int)$res['status'],
                'error_code' => (string)($res['error']['code'] ?? ''),
            ]);
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            $signup['promo_code'] = '';
            $state['signup'] = $signup;
            // Say why in plain words, then keep going: the order is not lost.
            return $this->showSignupQuote($state, $key, $message !== ''
                ? $this->say('signup_promo_refused_message', $lang, ['message' => $message])
                : 'signup_promo_invalid_code');
        }
        $signup['promo_code'] = $code;
        $signup['promo'] = is_array($res['data']) ? $res['data'] : [];
        $state['signup'] = $signup;
        return $this->showSignupQuote($state, $key, 'signup_promo_applied');
    }

    /**
     * Ask the API what this order costs, and say the total in words before any
     * card is taken.
     * @param array<string,mixed> $state
     */
    private function showSignupQuote(array $state, string $key, ?string $lead = null, array $leadVars = []): string
    {
        $lang = (string)$state['language'];
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        $cycle = is_array($state['add_cycle'] ?? null) ? $state['add_cycle'] : [];
        if ($cycle === []) {
            return $this->startSignup($state, $key);
        }
        $verbs = [];
        if ($lead !== null) {
            $verbs[] = $this->say($lead, $lang, $leadVars);
        }
        $body = $this->addQuoteBody($cycle, $state);
        $signup = is_array($state['signup'] ?? null) ? $state['signup'] : [];
        if ((string)($signup['promo_code'] ?? '') !== '') {
            $promoField = (string)$this->config->get('signup.promo_body_field', 'promo_code');
            $body[$promoField] = (string)$signup['promo_code'];
        }
        $res = $this->api->quote($body, null);
        if (!$res['ok']) {
            $quoteCode = (string)($res['error']['code'] ?? '');
            $this->logger->warning($logFile, 'Signup quote failed', [
                'status' => (int)$res['status'],
                'error_code' => $quoteCode,
            ]);
            if ($this->isRateLimited($res)) {
                return $this->blockedResponse($state, $key, 'system_busy');
            }
            // The plan or the week is gone: read the list again rather than
            // ending the call on an error the caller cannot act on.
            if (in_array($quoteCode, ['plan_not_offered', 'plan_unavailable', 'plan_not_found', 'cycle_unavailable'], true)) {
                return $this->reReadSignupPlans($state, $key, 'plan_not_offered');
            }
            if (in_array($quoteCode, ['start_week_not_offered', 'start_not_offered', 'start_unavailable'], true)) {
                return $this->reReadSignupPlans($state, $key, 'start_week_not_offered');
            }
            return $this->blockedResponse($state, $key, 'signup_quote_failed');
        }
        $quote = $this->addQuoteFromData(is_array($res['data']) ? $res['data'] : [], $cycle, $state, $res['warnings']);
        $state['signup_quote'] = $quote;
        $vars = $this->addQuoteVars($quote, $cycle);
        $vars['warnings'] = implode(' ', $res['warnings']);
        // The dates are part of what the money buys, so they are read with the
        // money — and a discount is never silent.
        $verbs[] = $this->say($this->addDatesScript('signup_total', $quote), $lang, $vars);
        $discount = (string)($quote['discount'] ?? '');
        if ($discount !== '' && $this->moneyKey($discount) !== '' && $this->moneyKey($discount) !== '0') {
            $verbs[] = $this->say('signup_discount_line', $lang, [
                'discount' => $this->fmtMoney($discount),
                'currency' => (string)($quote['currency'] ?? ''),
            ]);
        }
        // What they are agreeing to includes what happens next: if an email was
        // given, say where the confirmation goes, so it is part of the yes. The
        // email is asked for before this screen for exactly that reason.
        $email = (string)($state['signup']['email'] ?? '');
        if ($email !== '') {
            $verbs[] = $this->say('signup_terms_email_line', $lang, ['email' => $this->spellOut($email)]);
        }
        $this->save($state, 'signup_terms', $key);
        $verbs[] = $this->gatherDtmf('signup_terms', '1', 'signup_terms_prompt', $lang);
        return $this->respond($verbs);
    }

    /**
     * The agreement, in the API's words when it will give them (GET /terms),
     * and in the prompt's words only when it will not. The office must never
     * hear the IVR invent a term the customer never agreed to.
     * @param array<string,mixed> $state
     */
    private function termsVerb(string $lang): string
    {
        $res = $this->api->getTerms();
        if ($res['ok']) {
            $data = is_array($res['data']) ? $res['data'] : [];
            $text = '';
            foreach (['text', 'terms', 'body', 'content'] as $field) {
                if (isset($data[$field]) && is_string($data[$field]) && trim($data[$field]) !== '') {
                    $text = trim($data[$field]);
                    break;
                }
            }
            if ($text !== '') {
                // Long legal text is one utterance: it is read, not cut up.
                return $this->xml->say($text, $this->config->ttsLanguageFor($lang), $this->config->voiceFor($lang));
            }
        }
        $this->logger->warning((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Terms not available from the API, using the prompt', [
            'status' => (int)($res['status'] ?? 0),
        ]);
        return $this->say('signup_terms_text', $lang);
    }

    /**
     * A ZIP we do not deliver to yet: the caller's name and the number they are
     * on are enough for the office to call them back when it opens in that
     * area. Nothing is ordered, nothing is charged.
     * @param array<string,mixed> $state
     */
    private function stepCallbackName(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $name = trim((string)$digits);
        if ($name === '') {
            $this->save($state, 'callback_name', $key);
            return $this->respond([
                $this->say('didnt_catch', $lang),
                $this->gatherSpeech('callback_name', 'callback_name_prompt', $lang),
            ]);
        }
        $this->logger->info((string)$this->config->get('logging.ivr_log', 'ivr.log'), 'Callback request saved', [
            'at' => gmdate('c'),
            'name' => $name,
            'phone' => (string)($state['ani'] ?? ''),
            'zip' => (string)($state['signup_zip_outside'] ?? ''),
        ]);
        $state['callback_saved'] = true;
        $this->save($state, 'goodbye', $key);
        return $this->respond([
            $this->say('callback_saved', $lang, [
                'name' => $name,
                'last_four' => $this->lastFour((string)($state['ani'] ?? '')),
            ]),
            $this->say('goodbye', $lang),
            $this->xml->hangup(),
        ]);
    }

    /** @param array<string,mixed> $state */
    private function stepSignupTerms(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        $state['terms_reads'] = (int)($state['terms_reads'] ?? 0);
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '9') {
            // Back out of the order without agreeing to anything: say plainly
            // that nothing was ordered, then end the call.
            $this->logger->info($logFile, 'Signup abandoned at the terms', [
                'zip' => (string)($state['signup']['zip'] ?? ''),
            ]);
            return $this->respond([
                $this->say('signup_not_charged', $lang),
                $this->say('goodbye', $lang),
                $this->xml->hangup(),
            ]);
        }
        if ($digits === '2') {
            // "Read them to me": said once, in full, then the question again.
            if ($state['terms_reads'] >= 1) {
                $this->logger->info($logFile, 'Terms read twice, transferring', ['step' => 'signup_terms']);
                return $this->blockedResponse($state, $key, 'signup_terms_transfer');
            }
            $state['terms_reads']++;
            return $this->respond([
                $this->termsVerb($lang),
                $this->gatherDtmf('signup_terms', '1', 'signup_terms_prompt', $lang),
            ]);
        }
        if ($digits === '') {
            // Silence is not a wrong answer: ask the same question again rather
            // than telling the caller they pressed something invalid. The
            // no-progress guard still counts the miss and hands over after two.
            $this->save($state, 'signup_terms', $key);
            return $this->respond([
                $this->gatherDtmf('signup_terms', '1', 'signup_terms_prompt', $lang),
            ]);
        }
        if ($digits !== '1') {
            $this->save($state, 'signup_terms', $key);
            return $this->respond([
                $this->errorPrompt('invalid_input', $lang, 'signup_terms'),
                $this->gatherDtmf('signup_terms', '1', 'signup_terms_prompt', $lang),
            ]);
        }
        // The agreement is the gate, whether or not the wording is shown: a
        // caller who says yes to "cannot be canceled or refunded" has agreed.
        // Log it with the time, the number being signed up (not the code), and
        // the ZIP: this is the record that the agreement was given.
        $this->logger->info($logFile, 'Terms accepted on the phone', [
            'at' => gmdate('c'),
            'phone' => (string)($state['signup']['phone'] ?? ''),
            'zip' => (string)($state['signup']['zip'] ?? ''),
            'terms_heard' => (int)($state['terms_reads'] ?? 0) > 0,
        ]);
        return $this->showSignupCard($state, $key);
    }

    /** @param array<string,mixed> $state */
    private function showSignupCard(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        if (!$this->cardEntryReady()) {
            // Without encrypted state the IVR must not collect a card at all.
            return $this->blockedResponse($state, $key, 'signup_card_not_ready');
        }
        return $this->startCardEntry($state, $key, 'signup');
    }

    /**
     * The last screen: the exact total and the card, then a spoken yes.
     * @param array<string,mixed> $state
     */
    private function showSignupConfirm(array $state, string $key, ?string $lead = null, array $leadVars = []): string
    {
        $lang = (string)$state['language'];
        $quote = is_array($state['signup_quote'] ?? null) ? $state['signup_quote'] : [];
        $card = is_array($state['signup_card'] ?? null) ? $state['signup_card'] : [];
        $vars = $this->addQuoteVars($quote, is_array($state['add_cycle'] ?? null) ? $state['add_cycle'] : []);
        $vars['last_four'] = (string)($card['last_four'] ?? '');
        $verbs = [];
        if ($lead !== null) {
            $verbs[] = $this->say($lead, $lang, $leadVars);
        }
        $this->save($state, 'signup_confirm', $key);
        $verbs[] = $this->gatherDtmf('signup_confirm', '1', 'signup_confirm_prompt', $lang, $vars);
        return $this->respond($verbs);
    }

    /** @param array<string,mixed> $state */
    private function stepSignupConfirm(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '1') {
            return $this->submitSignup($state, $key);
        }
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '2' || $digits === '9') {
            // Nothing has been charged: drop the card and start over.
            $state['signup_card'] = [];
            $state['signup_quote'] = [];
            $this->save($state, 'goodbye', $key);
            return $this->respond([
                $this->say('signup_not_charged', $lang),
                $this->xml->wait('1'),
                $this->say('goodbye', $lang),
                $this->xml->hangup(),
            ]);
        }
        return $this->showSignupConfirm($state, $key);
    }

    /**
     * Send the signup. One Idempotency-Key per new attempt, reused only for a
     * retry of the same timed-out attempt; a declined card gets a new key.
     * @param array<string,mixed> $state
     */
    private function submitSignup(array $state, string $key): string
    {
        $lang = (string)$state['language'];
        $logFile = (string)$this->config->get('logging.ivr_log', 'ivr.log');
        $signup = is_array($state['signup'] ?? null) ? $state['signup'] : [];
        $card = is_array($state['signup_card'] ?? null) ? $state['signup_card'] : [];
        $quote = is_array($state['signup_quote'] ?? null) ? $state['signup_quote'] : [];
        $cycle = is_array($state['add_cycle'] ?? null) ? $state['add_cycle'] : [];
        if ($card === [] || $quote === [] || $cycle === []) {
            return $this->startSignup($state, $key);
        }
        $body = $this->signupBody($state, $signup, $card, $cycle);
        $card = []; // the number is not needed past this point
        $state['signup_card'] = [];
        if ((string)($state['signup_key'] ?? '') === '') {
            $state['signup_key'] = $this->newIdempotencyKey((string)$this->config->get('signup.idempotency_key_prefix', 'ivr-signup'));
        }
        $idempotencyKey = (string)$state['signup_key'];
        $this->markCharge($state, $key, $idempotencyKey, 'signup', [], (string)($quote['amount'] ?? ''), $body);
        $res = $this->api->createSignup($body, $idempotencyKey);
        $verdict = $this->chargeOutcome($res);
        $this->chargeAnswered($state, $key, $verdict['outcome'], $verdict['detail']);
        $status = (int)$res['status'];
        $code = (string)($res['error']['code'] ?? '');
        $retries = max(0, (int)$this->config->get('subscription.retry_on_unknown_outcome', 1));
        $attempt = 0;
        while ($attempt < $retries && ($status === 0 || $status >= 500)) {
            $attempt++;
            $this->logger->warning($logFile, 'Signup retry with same key', [
                'status' => $status,
                'error_code' => $code,
                'attempt' => $attempt,
            ]);
            $wait = max(0, (int)$this->config->get('subscription.timeout_retry_wait_seconds', 1));
            if ($wait > 0) {
                sleep($wait);
            }
            $res = $this->api->createSignup($body, $idempotencyKey);
            $status = (int)$res['status'];
            $code = (string)($res['error']['code'] ?? '');
        }
        $data = is_array($res['data']) ? $res['data'] : [];
        // `complete: false` is a real answer, not a success: the order is not
        // finished, and saying "you're all set" would be a lie.
        if ($res['ok'] && array_key_exists('complete', $data) && !$data['complete']) {
            $this->logger->warning($logFile, 'Signup received but not complete', [
                'complete' => false,
                'idempotency' => $idempotencyKey,
            ]);
            $created = $this->listOfArrays($data['subscriptions'] ?? []);
            $amount = $this->fmtMoney($data['total_charged'] ?? ($quote['amount'] ?? ''));
            $verbs = [$this->say('signup_pending', $lang)];
            if ($created !== []) {
                $verbs[] = $this->say('signup_pending_detail', $lang, [
                    'count' => (string)count($created),
                    'amount' => $amount,
                    'currency' => (string)($quote['currency'] ?? ''),
                ]);
            }
            $verbs[] = $this->say('signup_pending_alert', $lang);
            $verbs[] = $this->say('transfer_to_office', $lang);
            $verbs[] = $this->transferNumberVerb();
            // The office is told, with the numbers: this is a part-order with
            // money on it, not a failed call.
            $this->alerts->notify('Signup received but not complete', [
                'customer_id' => (string)($data['customer_id'] ?? ''),
                'subscriptions' => implode(', ', array_map(
                    static fn(array $row): string => (string)($row['subscription_number'] ?? $row['id'] ?? ''),
                    $created
                )),
                'charged' => $amount,
                'idempotency' => $idempotencyKey,
                'ani' => (string)($state['ani'] ?? ''),
            ], 'error');
            $this->save($state, 'goodbye', $key);
            return $this->respond($verbs);
        }
        if ($res['ok']) {
            $created = $this->listOfArrays($data['subscriptions'] ?? []);
            $order = $created[0] ?? $data;
            $number = (string)($order['subscription_number'] ?? $order['number'] ?? $order['id'] ?? '');
            $charged = $data['total_charged'] ?? ($quote['amount'] ?? '');
            $chargedKey = is_numeric($charged) ? $this->moneyKey((string)$charged) : '';
            $quotedKey = (string)($quote['amount'] ?? '');
            if ($chargedKey !== '' && $quotedKey !== '' && $chargedKey !== $quotedKey) {
                $this->logger->warning($logFile, 'Signup charged a different total', [
                    'quoted' => $quotedKey,
                    'charged' => $chargedKey,
                    'idempotency' => $idempotencyKey,
                ]);
            }
            $this->logger->info($logFile, 'Signup created', [
                'subscription' => $number,
                'amount' => $quotedKey,
                'charged' => $chargedKey,
                'idempotency' => $idempotencyKey,
            ]);
            return $this->finishSignup($state, $key, $data, $quote, $number);
        }
        // A definite answer uses the key up; a new attempt needs a new one.
        if ($status >= 400 && $status < 500) {
            $state['signup_key'] = '';
        }
        if ($code === 'price_changed') {
            // The total moved between the quote and the charge: read the new
            // one and ask again. Nothing has been charged.
            $tries = (int)($state['signup_price_tries'] ?? 0) + 1;
            $state['signup_price_tries'] = $tries;
            $this->logger->info($logFile, 'Signup price changed', [
                'attempt' => $tries,
                'idempotency' => $idempotencyKey,
            ]);
            if ($tries > max(1, (int)$this->config->get('subscription.max_price_changes', 2))) {
                return $this->blockedResponse($state, $key, 'signup_price_changed_transfer');
            }
            return $this->showSignupQuote($state, $key, 'signup_price_changed', [
                'price' => (string)($this->fmtMoney($res['error']['data']['total'] ?? '')),
                'currency' => (string)($quote['currency'] ?? ''),
            ]);
        }
        if ($code === 'customer_exists') {
            $this->logger->info($logFile, 'Signup refused: the customer already exists', [
                'idempotency' => $idempotencyKey,
            ]);
            return $this->signupExisting($state, $key, (string)($signup['phone'] ?? ''));
        }
        if ($code === 'card_declined') {
            $state['signup_card'] = [];
            $state['signup_key'] = '';
            $tries = (int)($state['signup_card_tries'] ?? 0) + 1;
            $state['signup_card_tries'] = $tries;
            if ($tries >= max(1, (int)$this->config->get('cards.max_attempts', 3))) {
                return $this->blockedResponse($state, $key, 'signup_card_declined_transfer');
            }
            if (!$this->cardEntryReady()) {
                return $this->blockedResponse($state, $key, 'signup_card_not_ready');
            }
            $state['card_entry'] = [];
            $state['card_attempts'] = 0;
            $state['card_after'] = 'signup';
            $this->save($state, 'card_number', $key);
            return $this->respond([
                $this->say('signup_card_declined', $lang),
                $this->gatherCardDigits('card_number', 'card_number_prompt', $lang),
            ]);
        }
        if ($code === 'charged_not_saved') {
            $this->logger->error($logFile, 'Signup charged but not saved', [
                'idempotency' => $idempotencyKey,
            ]);
            return $this->blockedResponse($state, $key, 'signup_charged_not_saved');
        }
        if ($this->isRateLimited($res)) {
            return $this->blockedResponse($state, $key, 'system_busy');
        }
        $this->logger->error($logFile, 'Signup failed', [
            'status' => $status,
            'error_code' => $code,
            'idempotency' => $idempotencyKey,
        ]);
        // A timeout after the retry is an unknown outcome, not a failure: the
        // order may exist. Say "do not try again", never "try again".
        if ($status === 0 || $code === 'request_in_progress' || $code === 'timeout' || $code === 'unconfirmed') {
            return $this->blockedResponse($state, $key, 'signup_unconfirmed');
        }
        return $this->blockedResponse($state, $key, 'signup_failed');
    }

    /**
     * The signup payload. Every field name is config (signup.*), because the
     * signup endpoint is not documented for the phone API.
     * @param array<string,mixed> $state
     * @param array<string,mixed> $signup
     * @param array<string,mixed> $card
     * @param array<string,mixed> $cycle
     * @return array<string,mixed>
     */
    private function signupBody(array $state, array $signup, array $card, array $cycle): array
    {
        $configured = $this->config->get('signup.body', []);
        $body = is_array($configured) ? $configured : [];
        $body[(string)$this->config->get('signup.name_field', 'name')] = (string)($signup['name'] ?? '');
        $body[(string)$this->config->get('signup.phone_field', 'phone')] = (string)($signup['phone'] ?? '');
        $email = (string)($signup['email'] ?? '');
        if ($email !== '') {
            $body[(string)$this->config->get('signup.email_field', 'email')] = $email;
        }
        $promo = (string)($signup['promo_code'] ?? '');
        if ($promo !== '') {
            $body[(string)$this->config->get('signup.promo_body_field', 'promo_code')] = $promo;
        }
        $total = (string)($state['signup_quote']['amount'] ?? '');
        if ($total !== '') {
            $body[(string)$this->config->get('signup.expected_total_field', 'expected_total')] = $total;
        }
        $cardField = (string)$this->config->get('signup.card_field', 'card');
        $body[$cardField] = array_filter([
            'number' => (string)($card['number'] ?? ''),
            'exp_month' => (string)($card['exp_month'] ?? ''),
            'exp_year' => (string)($card['exp_year'] ?? ''),
            'cvv' => (string)($card['cvv'] ?? ''),
            'billing_zip' => (string)($card['billing_zip'] ?? ''),
            'name' => (string)($signup['name'] ?? ''),
        ], static fn ($value): bool => (string)$value !== '');
        $sub = $this->subscriptionRequest($cycle, $state, true);
        $body['subscriptions'] = [$sub];
        return $body;
    }

    /**
     * Say what the order is: the subscription number digit by digit, the first
     * delivery, the amount, and where the confirmation went.
     * @param array<string,mixed> $state
     * @param array<string,mixed> $data
     * @param array<string,mixed> $quote
     */
    private function finishSignup(array $state, string $key, array $data, array $quote, string $number): string
    {
        $lang = (string)$state['language'];
        $signup = is_array($state['signup'] ?? null) ? $state['signup'] : [];
        $vars = $this->addQuoteVars($quote, is_array($state['add_cycle'] ?? null) ? $state['add_cycle'] : []);
        $vars['number'] = $number !== '' ? $this->spellDigits($number) : '';
        $vars['email'] = (string)($signup['email'] ?? '');
        $vars['name'] = (string)($signup['name'] ?? '');
        $verbs = [$this->say($number !== '' ? 'signup_success' : 'signup_success_no_number', $lang, $vars)];
        if ((string)($vars['email'] ?? '') !== '' && $this->scriptEntry('signup_success_email', $lang) !== null) {
            $verbs[] = $this->say('signup_success_email', $lang, $vars);
        }
        // A session token in the answer means the account is live: the caller
        // can carry on in the same call.
        $token = (string)($data['session_token'] ?? '');
        $customerId = (int)($data['customer_id'] ?? ($data['customer']['id'] ?? 0));
        $state['signup_mode'] = false;
        $state['signup'] = [];
        $state['signup_quote'] = [];
        $state['add_cycle'] = [];
        $state['add_plans'] = [];
        $state['address_draft'] = [];
        $state['address_mode'] = '';
        if ($token !== '' && $customerId > 0) {
            $state['session_token'] = $token;
            $state['customer_id'] = $customerId;
            $state['customer_name'] = (string)($signup['name'] ?? '');
            $state['subscriptions'] = [];
            unset($state['cards_cache'], $state['customer_detail']);
            return $this->goMainMenu($state, $key, null, [], $verbs);
        }
        $this->save($state, 'goodbye', $key);
        $verbs[] = $this->say('goodbye', $lang);
        $verbs[] = $this->xml->hangup();
        return $this->respond($verbs);
    }

    /**
     * "You already have an account": verify that number, then carry on as an
     * existing customer adding a subscription.
     * @param array<string,mixed> $state
     */
    private function signupExisting(array $state, string $key, string $phone): string
    {
        $lang = (string)$state['language'];
        $number = $this->phoneDigits($phone);
        if ($number === '') {
            return $this->blockedResponse($state, $key, 'signup_customer_exists');
        }
        $res = $this->api->lookup($number);
        $data = $res['ok'] && is_array($res['data']) ? $res['data'] : [];
        if (!($data['is_customer'] ?? false)) {
            return $this->blockedResponse($state, $key, 'signup_customer_exists');
        }
        $state['verify_phone'] = $number;
        $state['has_email_on_file'] = (bool)($data['has_email_on_file'] ?? false);
        $state['signup_mode'] = false;
        $state['signup_card'] = [];
        $state['signup_quote'] = [];
        $state['signup_key'] = '';
        return $this->sendCode($state, 'phone', $key, '', [$this->say('signup_customer_exists', $lang)], 'deferred');
    }

    /**
     * "Is there anything else I can help you with?" — asked after every finished
     * action. 1 = back to the menu, 2 = that is all (thank you, and the session
     * is closed), 0 = the office.
     * @param array<string,mixed> $state
     */
    private function stepBack(array $state, string $digits, string $key): string
    {
        $lang = (string)$state['language'];
        if ($digits === '0') {
            return $this->transfer($state, $key);
        }
        if ($digits === '2') {
            return $this->goodbye($state, $key);
        }
        if ($digits === '') {
            $this->save($state, 'back', $key);
            return $this->respond([
                $this->say('didnt_catch', $lang),
                $this->gatherDtmf('back', '1', 'back_menu', $lang),
            ]);
        }
        return $this->goMainMenu($state, $key);
    }
}
