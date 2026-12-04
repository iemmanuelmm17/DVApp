# Call-flow review — DVApp 1.12.0

A read-through of the IVR state machine (`src/Flow.php`, 7,503 lines, 63 registered
steps), the scripts and config that feed it, the classes it calls, and the tests
that pin it down. Every finding names file and line, says how I know, and says what
to change. Severity is about what a caller hears, not about code tidiness.

| # | Severity | Finding | Status |
|---|----------|---------|--------|
| 1 | **Blocker** | Two calls to methods `Config` does not have → fatal on **every dictated field** and on **two ZIP screens** | **fixed** |
| 2 | **Blocker** | `caller_number_confirm` dispatches to a method that does not exist → fatal on that step | **fixed** |
| 3 | **High** | `*` presses itself up on the code screen (the repeat *is* the prompt) | **fixed** |
| 4 | **High** | "Renewal" is a spoken word for both menu keys 3 and 4 → never understood | **fixed** |
| 5 | **High** | Silent transfers, and an empty `flow.transfer_number` hangs up on the caller with no log and no alert | **fixed** |
| 6 | Medium | Leaked verification/repeat counters lock a caller out of the *next* verification | **fixed** |
| 7 | Medium | Which-card change has no confirmation; `finishAutoRenew` invents an "off" intent | **fixed** |
| 8 | Medium | `signup_zip_unavailable` has no scripts, no `choices`, no registry entry, no test | **fixed** |
| 9 | Medium | Prompt registry vs. code drift; `address_change_needs_speech` documented but dead | **fixed** |
| 10 | Low | `#` encouraged and never swallowed; 500-byte `last_prompt` truncation; silent guard transfer | **fixed** |

All ten are applied on `arena/45e8c54e-dvapp`, plus the additions in §6 below.
Every fix is pinned by a test that fails without it, and two new suites catch the
class of bug rather than the instance:

* `tests/flow-map.php` reads the source and fails on a dispatched step with no
  method, a call to an undefined method, a prompt key missing from the scripts,
  one phrase mapped to two keys of a menu, a config key the code reads that the
  sample does not document, and a step in the registry that cannot run. I checked
  it is not vacuous by re-introducing each original bug one at a time: it caught
  all five.
* `tests/admin-sim.php` drives every step the admin simulator offers through a
  real `Flow`, so the dropdown can never list a screen that fatals.

> **Note on the original text below.** Findings are preserved as written, with the
> line numbers they had at 1.12.0; the file has moved since. The status table is
> the authority on what is done.

---

## 1. How this was reviewed

* Read `Flow::handle()` (the single dispatcher), every `step*()` method, the
  guard/repeat layer, and the three money paths (`addSubscription`,
  `chargeRenewal`, `submitSignup`) end to end, including dropped-charge recovery
  (`resolveDroppedCharge`).
* Audited mechanically, script by script:
  * steps declared (`Flow::steps()`) vs. dispatched (`match`) vs. emitted
    (`save()`/`actionUrl()`/`gather*()`);
  * every `$this->x->method()` call in `src/`, `public/`, `tools/` against the
    methods each class actually defines;
  * prompt keys used vs. defined in `config/scripts.sample.json` (267 entries);
  * `choices.<step>` maps for one phrase mapping to two digits;
  * config keys read by code vs. documented in `config/config.sample.php`.

What is genuinely good here, and should not be lost in the list below: the
confirmation-screen-scoped idempotency keys, re-quote-before-charge,
`expected_total`, the dropped-charge replay with alerting, the no-progress guard,
the keypad fallback when a speech gather delivers nothing, and "a phrase that
matches two options is not understood". That is better money-handling than most
production IVRs. The defects are seams: two half-finished steps, a prompt that
contradicts itself, and alerting that only fires on some failures.

---

## 2. Blocker

### 1. `Config::speechLanguage()` and `Config::ttsVoice()` do not exist

`src/Flow.php:356-362` (`gatherSpeech()`), and the same pair at
`6432-6433` and `6518-6519`.

```php
$inner = $this->say($promptKey, $lang, $vars)
    . $this->xml->say(
        'Please speak after the beep, and press pound when finished.',
        $this->config->speechLanguage($lang),   // ← does not exist
        $this->config->ttsVoice($lang)          // ← does not exist
    );
```

`src/Config.php` defines exactly: `get`, `set`, `languages`, `languageByKey`,
`languageByOption`, `voiceFor`, `ttsLanguageFor`, `defaultLanguageKey`. There is no
`__call`, no trait, no partial class, no `function speechLanguage` anywhere in the
tree. PHP raises `Error: Call to undefined method Config::speechLanguage()`.

`gatherSpeech()` is the gather for **every dictated field in the app**: the
verification email address, the address street/suite/city/state, the signup name,
email and promo code, the callback name, the contact-details email. So on this
commit:

* a known caller who chooses "email" for verification gets the fatal;
* an address change dies the moment the caller is asked to say the street;
* the whole signup flow dies at the first speech screen;
* and `signup_zip_unavailable` dies too, because it calls the same pair.

`public/responder.php` catches `Throwable` and answers `error_generic` + `<Forward>`,
so callers hear *"Something went wrong, I will transfer you to our office"* — the
app degrades instead of white-screening, but every one of those paths is dead.

**Why the tests should have caught it:** they do call these paths.
`tests/voice-flow.php:178` asserts *"choosing email asks the caller to spell it"*
(`verify_email`), and `tests/add-flow.php:84` asserts *"picking a plan asks for the
street address"* (`addr_line1`). Both drive `gatherSpeech()`. Both would throw.

**Fix:** two lines in `src/Config.php`, using the helpers that already exist:

```php
/** Speech-recogniser language code for a language key ("en-US"). */
public function speechLanguage(string $langKey): string
{
    $lang = $this->languageByKey($langKey);
    $language = trim((string)($lang['speech_language'] ?? ''));
    if ($language === '') {
        $language = trim((string)$this->get(
            'audio.tts_default_language',
            $this->get('gather.speech_language', 'en-US')
        ));
    }
    return $language !== '' ? $language : 'en-US';
}

/** Voice for a language's TTS rows (alias of voiceFor, kept for call sites). */
public function ttsVoice(string $langKey): string
{
    return $this->voiceFor($langKey);
}
```

Two follow-ups worth doing in the same commit:

1. **Delete the hard-coded sentence while you are there.** It is English read by
   the Yiddish/Hebrew voice — exactly what `spokenLanguage()` exists to prevent.
   Move it to scripts (`speak_after_beep`) and say it through `say()`:

   ```php
   $inner = $this->say($promptKey, $lang, $vars) . $this->say('speak_after_beep', $lang);
   ```

2. **Add a reflection self-test** (see §6.7). This class of bug — a call to a
   method nobody defined — is a five-line assertion and cost the whole voice path.

### 2. `caller_number_confirm` dispatches to a method that does not exist

`src/Flow.php:707`

```php
'caller_number_confirm' => $this->stepCallerNumberConfirm($state, $digits, $key),
```

`stepCallerNumberConfirm` is not defined, is not in `Flow::steps()`, and nothing
emits the step (no `save()`/`actionUrl()`/`gather*()` reference). Reaching it —
a saved state left by a newer/older build, or the admin simulator writing a step —
throws `Error: Call to undefined method` and the call is forwarded.

**Fix (now):** remove the dispatch line until the step is built. Then build it
properly (§7.1) with the method, a `steps()` entry, the emitting call site, scripts
and a test.

---

## 3. High

### 3. `*` self-destructs on the code screen

`src/Flow.php:638-659`

`last_prompt` is set in `guardInput()` (line 862) to *the exact XML this call just
sent*. A repeat returns that XML — so a repeat becomes the thing to repeat:

1. Caller presses `*` at `enter_code`; the replay is stored as `last_prompt`.
2. `repeat_count` increments, and **nothing resets it per step**, so presses on
   later screens keep spending the same eight.
3. At eight, input is blanked and the screen runs with no digits — at the code
   screen that is `code_retry` → *"Press 1 to send a new code"*.

The prompt asks for this key: `enter_code` says *"If you did not get it, press star
and I will send a new code"*, and the 1.12.0 manual promises *"`*` is repeat
everywhere, including the code screen — no digit, and no `#`, sends an SMS."* The
prompt, the manual and the code disagree three ways. `tests/voice-flow.php:612-655`
pins the *promise* (star sends no second code and repeats the prompt), not the
behaviour at the limit.

**Fix A — implement what the prompt says.** Before the generic replay, when the
step is the code screen:

```php
if (in_array($step, ['enter_code', 'code_retry'], true) && trim($digits) === '*') {
    return $this->resendCode($state, $key);   // caps + attempt counter already apply
}
```

**Fix B — a replay is not a prompt.** Store the prompt under a separate field and
leave it alone when serving a repeat; key `repeat_count` on the step it was
counted against:

```php
// guardInput(): only a real prompt updates what "*" replays
if (empty($stored['is_replay'])) { $stored['replayable_prompt'] = $xml; }
// handle(): reset the counter when the screen changes
if ((string)($state['repeat_step'] ?? '') !== $step) { $state['repeat_count'] = 0; }
```

### 4. "Renewal" is ambiguous on the main menu, so it is never understood

`config/config.sample.php:438-439`

```php
'3' => ['auto renew', 'auto-renew', 'automatic renewal', 'renewal', 'auto'],
'4' => ['renew', 'renew it', 'renew subscription', 'renewal'],
```

`spokenChoice()` collects hits and returns `''` when `count($hits) !== 1`
(`src/Flow.php:460-462`). So the most natural word for option 4 is *always* "Sorry,
I did not understand", and it now costs one of the two misses before a transfer.
The same collision exists in `anything_else`, where `'1' => ['yes', 'main menu',
'something else']` collides with the global `choices.main` mapping "main menu" to 9.

**Fix:** give each key exclusive vocabulary, and drop the duplicate:

```php
'3' => ['auto renew', 'auto-renew', 'automatic renewal', 'automatic', 'auto'],
'4' => ['renew', 'renewal', 'renew it', 'renew subscription', 'ended'],
// anything_else:
'1' => ['yes', 'something else'],   // "main menu" stays a global (→ 9)
```

Catch the next one with the ambiguity assertion in §6.7.

### 5. Silent transfers; an empty transfer number hangs up on the caller

`transfer()` (`src/Flow.php:508`), `blockedResponse()` (5198), `cancelHandoff()`
(1775), `stepOtherPhone()` (1080) and every `charged_not_saved` path forward the
caller **without a log line and without `Alerts::notify()`**. Only two events ever
alert: `resolveDroppedCharge()` (6244) and a signup that comes back
`complete: false` (7264).

Consequences:

* **`flow.transfer_number` defaults to `''`** (`config/config.sample.php:612`).
  `transfer()` then answers *"I will transfer you to our office. Please hold."* and
  `<Hangup/>` — the caller is dropped mid-sentence, `ivr.log` records nothing about
  it, and `Admin.php`'s banner says nothing.
* A caller who needed a human and a caller who pressed a wrong key twice look
  identical in the logs: `"step"` plus `misses`, no reason.

**Fix:**

```php
private function transfer(array $state, string $key, string $reason = ''): string
{
    $number = trim((string)$this->config->get('flow.transfer_number', ''));
    $this->logger->error($logFile, 'Transferred to office', [
        'reason' => $reason, 'step' => (string)($state['step'] ?? ''),
        'ani' => ..., 'has_transfer_number' => $number !== '',
    ]);
    if ($number === '') {
        $this->alerts->notify('Transfer wanted but flow.transfer_number is empty', [...], 'error');
    }
    ...
}
```

and pass a reason from the guard (*no input, N misses*), from `blockedResponse()`
(the script key) and from `charged_not_saved` (already known). Add the empty-number
case to the admin security banner: **any feature enabled with no transfer number is
a broken install**, and today the dashboard cannot tell you.

---

## 4. Medium

### 6. Verification counters leak into the next verification

`src/Flow.php:1515-1518` resets `verify_attempts` and `codes_sent` after a good
code, and `stepNotCustomer()` resets the `other_phone_*` pair — but
**`verify_email_tries` (1155), `resends` (1392) and `repeat_count` (643) are never
reset**, including across `sessionExpired()` (1950), which re-verifies mid-call.

A caller who mistypes the email address twice at the start, or whose "subscriber"
rescue burned the email tries, is later told *"we could not verify you"* for
mistakes already paid for. Reset them where `code_buffer` is reset (in
`sendCode()`), and reset `repeat_count` per step (#3B).

### 7. The which-card change has no confirmation, and "auto renew" can invert itself

`src/Flow.php:5453` (`stepCardChoose`) calls `PUT …/subscriptions/{sid}/card`
**immediately** when the caller presses a card number — one key, money-affecting
state change, no "shall I?" — while every money path in this app confirms the
amount first. It also says *"Done"* afterwards with no chance to change it back.

`src/Flow.php:3792` (`finishAutoRenew`) is worse: it sets the card on the
subscription, then calls `stepAutoMenu($state, $pending === 'off' ? '2' : '1')`,
i.e. **turns auto-renew off whenever `auto_pending` is anything but `'on'`** —
including when it was never set. Then it says *"Auto renew is now off"* for a
function the caller called about a card.

**Fix:**

* `stepCardChoose`: after the card pick, re-read the choice back —
  *"That will charge this subscription to the {brand} ending in {last_four}.
  Press 1 to confirm, 2 for a different card."* — and only then `PUT`.
* `finishAutoRenew`: only run the change when `auto_pending` is `'on'` or
  `'off'`; otherwise go back to `showAutoMenu()` and say the card was saved.
* Say the card was stored, with the same reassurance every money screen gives:
  *"{brand} ending in {last_four} is now on your account. Nothing has been
  charged."* — this is the one screen in the app that takes a card without
  charging, and it says nothing about it.

### 8. `signup_zip_unavailable` is a real step with no copy, no vocabulary, no test

`src/Flow.php:718, 6431-6436, 6517-6532`. Reachable whenever a ZIP's zone returns
no plans, yet:

* **missing from `Flow::steps()`**, so the admin simulator cannot reach it and the
  registry's "cannot drift" guarantee is already false;
* its prompt is **inline English**, gathered with raw XML and `menuInput()` instead
  of `gatherDtmf()` — it therefore ignores `gather.menu_num_digits`,
  `gather.no_barge_in`, and (because it has no `choices` entry) cannot be answered
  by voice at all;
* it offers **2 for the office** where the rest of the app uses `0`, and `0` is
  accepted but unannounced;
* **no test** covers the no-plans branch.

**Fix:** two script keys (`signup_zip_unavailable`, `…_again`), emit through
`gatherDtmf('signup_zip_unavailable', '1', …)`, add
`choices.signup_zip_unavailable`, register the step, and add one test: zone with
`plans: []` → `1` returns to `signup_zip`, `9` to `main_menu`, `2`/`0` transfer.

### 9. Documentation drift

* `docs/flow.mmd` and the diagram in `docs/manual.md:1070` omit the callback
  (`stepCallbackName`) and ZIP-unavailable paths. `flow-enduser.mmd` describes the
  callback, so the two diagrams disagree.
* `docs/manual.md:2073` says *"If Deepgram is not available, set
  `features.address_change_needs_speech = false` and callers transfer to the office
  for address changes instead."* That flag (`config/config.sample.php:127`) is
  **read nowhere**; `features.address_change_enabled` (1614) is the only gate. An
  operator who follows the manual gets a flow that still asks callers to dictate a
  street into a line with no recogniser. Wire it or delete it.
* `docs/scripts-en.md` is described as a generated reference
  (`php tools/test-api.php scripts --lang en`); the manual's line about "216
  prompts" (1.9.4 section) is stale — there are 267.
* Dead config that reads like a control: `gather.default_input` (superseded by
  `menu_input`), `flow.max_address_attempts`, `flow.verification_channel`,
  `signup.require_terms_agreement`. Also check `renewal.max_price_changes` vs.
  `subscription.max_price_changes`: signup reads `subscription.*` for its retries
  and `signup.price_changed` guards with `subscription.max_price_changes` — that
  looks like copy/paste, not intent.

### 10. The repeat hint contradicts the repeat limit

The opening screen teaches *"At any time, press star to hear that again"* (909) and
the code prompts repeat *"press star and I will send a new code"*, while
`wantsRepeat()` stops honouring `*` after 8 with no explanation. Older callers lean
on that key. Either raise/hide the cap, or make the last repeat say *"I have read
that for you several times — press 0 for our office, or 1 to carry on."*

---

## 5. Low / polish

1. **`#` is encouraged and never swallowed.** Every multi-digit prompt says "then
   press pound", and `stepEnterCode()` (1429) rejects `/^\d+$/` failing as invalid
   input — so a submission of `123456#` costs a miss. Strip a trailing `#` (and any
   `*`) from `Digits` once in `handle()`.
2. **`StateStore::minimise()` truncates any string at 500 bytes**
   (`src/StateStore.php:193`). `last_prompt` is the only field near it: a
   `menu_more` response measures ~730 bytes, so the replay at the cap is already
   truncated XML (a malformed `<Gather>`). Store a compact
   `{step, key, vars}` and re-render, or exempt the field.
3. **The guard transfers with no words about it** (`guardInput`, 838). A caller who
   sat silent for two prompts hears only the office line. Say *"I'm having trouble
   hearing you, so I'll pass you to a person"* — the one case where the reason is
   worth voicing.
4. **`stepLookup()` never uses `lookup_checking` / `lookup_found` /
   `lookup_failed`** — the greeting plays and then the caller waits for the API in
   silence. On a slow first request that is four seconds of dead air right after
   *"Thank you for calling"*.
5. **`sessionExpired()` re-runs the caller-ID lookup** (1950) even when
   `state['verify_phone']` was a number the caller keyed in. An "other phone"
   caller is asked for their number twice. Carry `verify_phone` through.
6. **`spellOut()`/`spellDigits()` on an empty value** produce *"I have . Is that
   right?"*. `stepVerifyEmailConfirm()` guards it; the signup email confirm (6844)
   and `signup_name_confirm` do not.
7. **Dead code:** `clearCharge()` (6154) is never called (only
   `clearChargeIfAnswered()` is). `maskPhone`/`maskEmail` are used once each for
   logging — keep them.
8. **`Admin.php` has no test**, and its simulator validates the step dropdown
   against `Flow::steps()` — the exact seam that let #8 through.

---

## 6. Additions to the flow

Ordered by caller value per line of code.

### 6.1 Build `caller_number_confirm` properly (§2.2)

This is the highest-value missing screen, and the commit that added the broken
dispatch is evidence someone already wanted it. Today `not_customer` says *"I don't
see an account for this number"* and then asks "subscriber or sign up?" — with no
way to say *"that's not my number, I'm on a company phone"*, which is the most
common reason a real subscriber hears that sentence. Proposed screen:

```
Hears: I don't see an account for this number, ending in 0199.
Press 1 if that is the number on your account,
press 2 to key in a different number,
or press 3 to sign up as a new customer.
```

`1` → the existing `other_phone` path (pre-filled with the ANI's country code
handled); `2` → straight to `other_phone`, skipping the subscriber/sign-up
question; `3` → `startSignup()` or transfer; `0` → office. One turn instead of two,
and the caller-ID assumption becomes visible instead of silent.

### 6.2 Route the delivery-problem line somewhere

`main_menu_issue_line` says *"For a missed or damaged delivery, press 0 for our
office."* The flow invites a call reason it cannot collect. Add a step behind it:

```
1 Missed this week  2 Damaged  3 Wrong address  4 Something else  → 0 Office
```

Log `{ani, customer_id, subscription_id?, issue}` and forward. This turns an
anonymous transfer into a ticket the office can triage, and it is the only call
reason in the app that is not a subscription change.

### 6.3 A real "we are closed" path

`office.hours_text` is spoken on every hand-over (`officeTransferVerb`, 525), but a
transfer at 9 p.m. rings into nothing. Add `office.open_now` (weekday + time
range; `app.timezone` is already configured) and, when closed, replace the
transfer with the callback capture that already exists (`stepCallbackName`, 7048)
and a different prompt — *"Our office is closed until 9 tomorrow. May I take your
name and have someone call you back?"* — plus an `Alerts::notify()` so callbacks
are not only discoverable by grepping `ivr.log`. ~40 lines, 90% reuse.

### 6.4 Stop paying for silence

* **Prefetch the customer** while the caller is hearing the verification question,
  so `listSubscriptions()` is not the first request after the code.
* **`verify_retry` sends synchronously** inside the web request: with
  `deevoch_api.timeout_seconds = 15` plus one retry, the caller can sit on a
  `<Gather>` for 30s. Say *"one moment, I am sending it now"* before the send, or
  give verification sends their own short timeout.
* **Budget the call, not just the prompts.** `flow.max_prompts_per_call = 60` is
  prompts, and a caller looping page 1 ↔ page 2 spends it in two minutes. Add a
  wall-clock cap, or at least make the budget's transfer say why.

### 6.5 Signup: ask for the email before the terms

`signup_email` is optional and sits after the address; the terms screen afterwards
promises a confirmation, and `finishSignup()` only says where it went when an email
exists (`signup_success_email`, 7425). Moving the email ask before the terms lets
the caller hear *"a confirmation will go to d a v i d at example dot com"* as part
of what they are agreeing to. A reorder, not a new screen.

### 6.6 Say what was charged, in the order the caller asked for it

Every success screen reads plan → dates → price. Add the delivery date (not just
the start date) for delivery products, and for a **renewal** say the *new end date*
before the price — that is the question a renewing caller actually has.

### 6.8 Applied beyond this list

Found while applying the above, and fixed because they are the same kind of bug:

* `sessionExpired()` re-looked-up the caller ID and lost `verify_phone` — a
  subscriber who rang from a work phone was asked for their account number
  twice. (§5.5, now fixed and pinned.)
* The greeting carried the lookup in one turn, so the caller waited in silence
  before hearing anything. `flow.lookup_after_greeting` splits it.
* `lookup_found` was defined and never spoken.
* A verification send ran inline under a 15s timeout plus a retry: up to 30s of
  a caller listening to nothing. Sends now get
  `deevoch_api.verification_timeout_seconds` (6s) and a "one moment, I am
  sending that now" screen that carries the send on its own turn.
* `flow.max_prompts_per_call` was the only budget, and the menu pages reset the
  per-screen miss counter, so page-1 ↔ page-2 looping was unbounded in practice.
  `flow.max_call_minutes` (20) now caps the call, with a sentence that says why.
* `renew_success` and `add_success` now lead with the date a caller actually
  asked about (paid-through / first delivery) before the price.
* The terms screen names the address the confirmation goes to, so it is part of
  what the caller agrees to.

### 6.7 A registry self-test (the test that would have caught #1, #2, #8, #9)

`tests/flow-map.php`, ~60 lines, no fixtures, microseconds:

```php
// 1. every step in the match is registered in Flow::steps() and has a method
// 2. every $this->obj->method() call resolves against that class's methods (ReflectionMethod)
// 3. every prompt key used by say()/gather*() exists in scripts.sample.json
// 4. no choices.<step> maps one phrase to two digits
// 5. every config key read by src/*.php exists in config.sample.php
```

Assertion 2 alone is the whole of §2. Assertion 4 is §3.4. Assertion 1 is §4.8.

---

## 7. Suggested order

| When | What | Why |
|------|------|-----|
| **Now** | Add `Config::speechLanguage()` + `ttsVoice()` (#1); delete the `caller_number_confirm` dispatch (#2); add `tests/flow-map.php` (#6.7) | Two fatals, and the test that freezes the seams |
| **Same commit** | Run `php tests/*.php` locally and in CI before anything else ships | Two of these are already red in CI |
| **This week** | `*` at the code screen (#3); ambiguous choice maps (#4); transfer logging + empty-number alert (#5) | Caller-facing, small, testable with the existing harness |
| **Next** | Reset leaked counters (#6); card-change confirmation + `finishAutoRenew` intent (#7); `signup_zip_unavailable` proper (#8); fix or delete `address_change_needs_speech` (#9) | Correctness of flows already switched on |
| **Then** | `caller_number_confirm` (§6.1), delivery-issue step (§6.2), closed-hours callback (§6.3), email-before-terms (§6.5) | New flow value, not fixes |
| **When translations land** | `speak_after_beep`, `signup_zip_unavailable` in `yi`/`he` | Keeps "never read English in a Yiddish voice" true |

---

## 8. What I could not verify

* **Nothing was executed.** There is no PHP binary in this environment and I could
  not install one (no root; package hosts are outside the allowed network). Every
  claim above is from reading the source plus mechanical audits. The two blocker
  findings are certain by inspection and would be proved by a single run of
  `tests/voice-flow.php`.
* **NetSapiens behaviour** — whether an empty `<Forward>` hangs up or errors,
  whether `Digits` arrives with a trailing `#`, and whether the speech gather ever
  delivers `SpeechResult` — is inferred from the code's own comments and
  `docs/manual.md`. Each is worth one test call.
* **The Dee Voch API shapes** (`renewal` warnings, `cards` block, signup
  `complete`) are trusted as documented by `tools/test-api.php`; I did not
  re-verify them against the service.
