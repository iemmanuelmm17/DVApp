# DVApp — Dee Voch phone IVR (NetSapiens Web Responder)

PHP 8.5 web app that lets callers do what a Dee Voch customer can do in their
online account, via a NetSapiens Web Responder. It talks to the
[Dee Voch phone API](https://dev.deevoch.com/api/phone/v1) and returns
NetSapiens XML verbs (`Response` / `Say` / `Play` / `Gather` / `Forward` /
`Hangup`).

**Since 1.9.0 the IVR is a speech-and-keypad assistant.** Every menu is spoken as
short, natural options ("To change a delivery address, press 1") and the caller
can either press the key or just say it ("change my address"), at most three
options in one breath. Nothing is lost for Yiddish and Hebrew callers: the
language menu still comes first and the whole call follows that language.

What a caller can do now:

| Flow | Who | Default |
|---|---|---|
| Address, auto-renew, renewal, hear subscriptions | verified customer | **on** |
| Add a card (keyed, never spoken) | verified customer | `features.card_taking_enabled` = off |
| Use a saved card / remove one | verified customer | on / `features.card_removal_enabled` = off |
| **Contact details** (email, phone, second phone, newsletter) | verified customer | `features.contact_details_enabled` = off |
| Add another subscription, or a gift | verified customer | `features.add_subscription_enabled` = off |
| **Sign up as a new customer** (zone, plans, promo, terms, card, charge) | anyone | `features.new_customer_signup_enabled` = off |

The three flows that are off in the tracked sample are off for one reason: their
endpoints (`customers/{id}` PATCH, `POST /signups`, `POST /customers/{id}/cards`)
have not been confirmed against the live API. Every path, method, field name and
extra body is config, and `tools/test-api.php` can probe each one before you
switch it on — see **Probing the unproven endpoints**.

Cancelling, pausing, refunding, plan changes and delivery-name changes are *not*
IVR actions: saying "cancel" hands the caller to the office with a sentence that
says so, and no cancel call exists to make.

## What changed in 1.13.0 (the call-flow review)

Every finding in `docs/flow-review.md` is applied; that document carries the
evidence for each one, and this section is the operator's summary.

### The beep is gone, and every prompt has its own settings — 1.13.6 revision

**Remove the beep and the wait.** That is exactly what happened. `gather.beep`,
`gather.beep_seconds`, `gather.beep_file`, `tools/make-beep.php` and
`public/audio/beep.wav` are gone; nothing emits `<Wait>` or `<Play>` for a beep,
and no prompt says *"after the beep"* any more. A `config.php` that still carries
the old keys keeps working and simply hears nothing extra. If a future switch
really does play a beep, `gather.speak_after_beep` turns the hint line back on —
it is off by default.

**Six settings per prompt, and a page to set them.** `Prompt settings` in the
admin menu (or `index.php?page=prompts`) lists every screen the flow has. For
each one:

| Setting | What it does | Stored as |
|---|---|---|
| Listens for | `speech` (microphone only), `digits` (keypad only), `dtmf speech` (either) | `<Gather input>` |
| Digit timeout | seconds after the last key before the answer is taken | `<Gather digitEndTimeout>` |
| Tries | how many times the screen may be asked before the failure route runs | replaces `flow.max_input_misses` for that screen |
| When the tries run out | the office, a goodbye, or any screen in the call | transfer · hangup · a step name |
| Error message | the line said when the answer is not understood — **any prompt in Scripts, TTS or WAV** | `scripts.json` key |
| (the prompt itself) | its current English text or WAV is shown beside each row | read from the flow's own gathers |

Every field is optional: **blank means the built-in default**, so a screen nobody
has opened behaves exactly as it did before this page existed. Settings live in
`config/ivr.json` — plain data, written atomically, never generated as PHP, never
committed (it is this server's choices, like `scripts.json`).

This is also the answer to *"add settings for each prompt"* on the one setting
that matters most on a live line: on a switch whose Voice Services does not
transcribe, `speech` alone hears nothing at all, and `digits` or `dtmf speech`
keeps the call moving. That is now a dropdown, not a code change.

**A test-only clock.** `office.assume_now` pins the office time, so the
after-hours branch can be exercised on purpose — and so the after-hours tests
stop passing only when the suite happens to run outside business hours.

### The beep, and the caller who talks — 1.13.4 revision

- ~~"Please speak after the beep" now has a beep.~~ **Reversed in 1.13.6:** the
  `<Wait>` this revision added was silent on the live line, so the promise was
  removed instead of the beep being added a second time. See **The beep is
  gone** below. The reasoning that put it there is kept here because it is the
  right answer on a switch whose `<Wait>` really plays.
- **The `<Gather timeout>` is capped at 8 seconds.** That is where NetSapiens
  stops listening whatever the prompt asks for; asking for 15 put the caller in
  a wait the switch had already abandoned.
- **A caller who talks is no longer hung up on.** The log from the live line
  showed `has_speech: true` at the name-confirm screen twice, then
  *"no input for 2 prompts, transferring"*: the menu was pinned to `dtmf`, so
  the words could never match, and the guard counted them as silence. After one
  spoken miss the screen now listens for **both** — `input="dtmf speech"` with
  the recogniser attributes — and the change carries for the rest of the call.
  `Flow::menuInput()` now honours the call's learned value (`dtmf` or
  `dtmf speech`), not just the "pinned to keypad" one.
- **`choices.signup_name_confirm`** maps *yes / right / correct / okay* to 1 and
  *no / wrong / again* to 2, so the read-back can be answered with a word.

### The caller nobody transcribes — 1.13.5 revision

The live line on 7 December at 07:14 was this: the caller dialled, the name
screen was read out, the caller spoke, and the log recorded
`signup_name digits_len: 0 has_speech: false` **twice** — no words and no keys —
and then *"no input for 2 prompts"* and a hand-over to the office. The caller
said: *"there was no beep and it didn't hear me either."* Both halves of that are
true, and neither is the caller's fault.

- **The silence is upstream.** `input="speech"` on a switch whose Voice Services
  is not running the recogniser accepts the call, asks for nothing, and returns
  an empty result. Nothing in the IVR can make that ASR appear. What the IVR can
  do is stop depending on it: every dictated screen now sends
  **`input="speech dtmf"`** (`gather.speech_input`), so a transcription *or* a
  keypad answer moves the call forward. A field can still be completed on a line
  with no speech recognition at all.
- **A name can be typed.** The name screen takes multi-tap letters:
  `733833777` is **peter** (7=p, 33=e, 8=t, 33=e, 777=r), `0` is the space
  between the names, and `#` separates two letters that share a key
  (`6#666` = *mo*, where `6666` would read as a single *o*). `#` at the end
  finishes. Typing `43556` still spells *hello*, the way a phone always read one
  press per letter. The prompt says it out loud, and after one miss the re-ask
  says *"or press 2 and spell it on the keypad"*.
- **The typed name is read back** just like a spoken one, and `2` at that
  read-back re-opens the same screen asking for the spelling.
- **Optional fields take a keyed `0` for "none"** — no email, no promo code, no
  spare address line. A caller with no speech can therefore finish a signup
  without ever hitting a field where there is nothing to press.
- ~~The beep is on the screen that promises it.~~ **Undone in 1.13.6** — the beep
  is gone entirely, along with every prompt that promised one.

### One screen, one Gather — 1.13.3 revision

- **The bug this fixes:** at the name-confirm screen a caller pressed a key,
  heard *"Sorry, I did not understand… I have the name Peter Thompson… Press 1
  if that is right"*, pressed 1, and was transferred with *"trouble hearing
  you"*. The log showed `digits_len: 0` twice: the re-ask was being said
  **outside** the `<Gather>`, so the apology and the read-back were their own
  turn, and every key pressed during them was lost.
- **The rule now:** one `<Gather>` per response, with everything the screen says
  **inside** it — `<Say>` after `<Say>` after `<Say>`, in the order they are
  heard, exactly as the NetSapiens examples show. The caller can answer while
  the apology is still playing.
  ```
  <Gather action="…?step=signup_name_confirm" numDigits="1" …>
    <Say>Sorry, I did not understand. Please try again.</Say>
    <Say>I have the name Peter Thompson.</Say>
    <Say>Press 1 if that is right, or 2 to say it again.</Say>
  </Gather>
  ```
- **It is enforced in one place,** not screen by screen: `Flow::respond()` passes
  every response through `Xml::insideGather()`, which lifts any `<Say>`/`<Play>`
  that was queued *ahead of* the `<Gather>` into the top of it. A response that
  ends the call (`<Forward>`/`<Hangup>`) has no Gather to answer, so its lines
  stay where they are. A `<Wait>` between the lines and the Gather means the
  order matters, and that response is left untouched.
- **A keyed value that arrives as nothing is no longer a mystery:** every request
  that carries a key or speech now logs `IVR input` with the *shape* of what
  arrived (`# (len 1)`, `none`, `## (len 12)`) and what the step was given —
  never the value, so codes, cards and phone numbers stay out of the log. A
  trailing `#` that never arrives is visible there at once.
- **Tests:** the harness records every response a suite builds and `done()`
  fails the run if any screen has more than one Gather or any line outside it
  (379 screens today), and the name-confirm case above is a test of its own.

### One screen, one sentence — 1.13.2 revision

- **A list is said in one `<Say>`, not one `<Say>` per line.** The plan list
  (header, every plan, *"Press the number of the plan you would like."*) used to
  be built as four or five `<Say>` verbs inside a single `<Gather>`. A platform
  that plays the first verb of a `<Gather>` and drops the rest then plays *"These
  are the plans in your area."* and stops: the caller waits for plans that never
  come. Signup, add-a-subscription and the start-week list all speak their list
  now as **one** sentence in **one** verb. The same rule is applied to the two
  other screens that read back and then asked: the name read-back and the
  dictated-field prompt plus its "speak after the beep" hint.
- **A blank line is no longer a silent line.** A script row with no text, a WAV
  row with no file, and the plan-item fallbacks now say their fallback line
  instead of playing an empty `<Say>`; a key the install does not have is still
  read out as its own name and logged (`Prompt is missing from the scripts`).
- **A test now guards the whole call**, not one screen: `tests/harness.php`
  records every response a suite builds and `done()` fails the run if any
  `<Gather>` anywhere contains more than one `<Say>`/`<Play>`.
- **The two-account screen is one sentence too.** *"Thank you, you are verified"*
  used to play outside the `<Gather>` and the account list inside it; they are
  now one `<Say>`, in the order the caller hears them.
- **A `<Play>` URL is always absolute.** With `audio.wav_base_url` and
  `app.public_base_url` both empty, a recorded prompt was sent as
  `prompt.wav`: Core cannot fetch a relative file, so the caller heard silence.
  It now falls back to the origin of the request Core just made.

### The first ten seconds — 1.13.1 revision

- **A new call hears the language menu, and nothing else.** The greeting
  ("Thank you for calling Dee Voch…") and the star hint are no longer played on
  the opening screen: the menu is the first thing said, so the caller can press
  something immediately. Both prompts are still in `scripts.sample.json` for an
  install that wants them played from the admin.
- **Verification is one step, by text.** The number is looked up the moment a
  language is chosen, and a known account goes straight to *"We have found your
  account and sent a code through text. Please enter the code, then press pound
  when finished."* There is no greeting and no text-or-email question any more;
  the email path still exists for an install whose SMS fails and has an address
  on file.
- **An unknown number gets one screen, not two:** *"We don't find an account with
  the number you're calling from. Are you calling for a different number? Press 1
  for yes, 2 to sign up."* 1 asks for the ten-digit account number (the code goes
  to *that* number); 2 goes straight to the delivery ZIP. The separate "is this
  the number on your account?" screen from 1.13.0 is gone — the same question is
  now inside the one sentence.

### The first ten seconds (1.13.0)

- ~~The greeting covered the caller-ID lookup~~ — superseded in 1.13.1: the
  greeting is no longer played at all, and the lookup runs on the language turn.
- ~~"I found your account" is said, once~~ — that sentence is now part of the code
  screen's own line.
- ~~`caller_number_confirm`~~ — superseded in 1.13.1 by the one-screen question
  ("Are you calling for a different number? Press 1 for yes, 2 to sign up.").

### The office

- **After hours, nobody is forwarded into an empty room.** With
  `office.hours_start` / `hours_end` / `hours_days` / `timezone` set, a hand-over
  outside those hours offers 1 = leave a message, 2 = leave a callback number,
  0 = try the office anyway. A message is kept as text (this app never records
  audio); a callback number is keyed twice-checked — read back before it is
  kept — and both are alerted to the office. Empty hours = always open, so an
  install that never configured them forwards exactly as before.
- **Every hand-over is logged**, with the step, the reason, the caller ID and
  whether a transfer number was configured. A transfer with no
  `flow.transfer_number` now alerts instead of silently hanging up.
- **Silence is explained.** A caller who stopped answering hears *"I'm having
  trouble hearing you, so I'll pass you to a person"* before the office line,
  not only the office line.

### Answers, and what a key means

- **"*" repeats and "**" is one key away.** A repeated prompt is replayed from
  what the caller actually heard, never re-rendered with new numbers, and a
  replay cannot itself be replayed. The third repeat is capped with
  `repeat_limit_reached` and the caller is offered the office.
- **"renew" and "auto renew" are no longer the same answer.** On the main menu,
  3 is *auto renew* (`automatic renewal`, `auto`) and 4 is *renew now*
  (`renewal`, `renew subscription`, `ended`). "main menu" is no longer a spoken
  answer to "anything else?"; 1 is.
- **A different card is confirmed before it is charged.** Choosing another card
  now asks `card_change_confirm` first (1 = use that card, 2 = back), instead of
  putting the card on the order the moment it is chosen. `card_added` ends
  "Nothing has been charged."

### Saying the right thing

- **Nothing is spelled back when there is nothing to spell.** An empty email no
  longer produces *"I have . Is that right?"* on the contact, verification or
  signup screens; the screen asks again instead.
- **A ZIP with no service says so as a step**, not as an inline paragraph:
  `signup_zip_unavailable` (1 = another ZIP, 2/0 = office, 9 = main menu).
- **Address changes are only offered when they can be done.** Both
  `features.address_change_enabled` and `features.address_change_needs_speech`
  must allow it; when speech is needed and not available, the menu says so
  instead of starting a flow that cannot finish.
- **A renewal is only charged when the caller said so.** `finishAutoRenew()`
  acts only on a real on/off answer; a stray key opens the auto-renew menu
  rather than flipping the setting.

### Time, and saying what is happening

- **"One moment, I am sending that now."** A verification send used to run inside
  the response with the caller listening to nothing — up to 30 seconds on the
  default 15s timeout plus a retry. Sends now have their own shorter budget
  (`deevoch_api.verification_timeout_seconds`, 6) and a screen that says so while
  it happens. A send that misses the budget is offered again by pressing 1.
- **A call has a clock.** `flow.max_call_minutes` (20) caps the whole call. The
  per-screen miss counter resets whenever the screen changes, so a caller
  bouncing between the two menu pages never reached the prompt budget; now they
  are handed to a person, with a sentence that says why.
- **A renewal's success screen leads with the date** ("paid through 14 March")
  before the price, because that is the question a renewing caller has. An added
  or new subscription leads with the first delivery.
- **The terms say where the confirmation goes** ("Your confirmation will go to
  d a v i d at example dot com"), so it is part of what the caller agrees to.

### A delivery problem is a ticket, not a transfer

The main menu used to invite *"for a missed or damaged delivery, press 0"* — the
office, with no record of what went wrong. The caller now says **"delivery
problem"** (there is no free digit on either menu page, so this one route is
spoken, and the menu says the words), picks 1 missed / 2 damaged / 3 wrong
address / 4 other, and the reason is written to `ivr.log`, alerted to the office,
and carried into the hand-over.

### Config and tests

- Four settings that nothing read are gone: `gather.default_input`,
  `flow.max_address_attempts`, `flow.verification_channel`,
  `signup.require_terms_agreement`. If your `config/config.php` still has them,
  they are simply ignored.
- `tests/flow-map.php` is new: it reads the source and fails the build on the
  exact seam behind every bug in the review — a step dispatched without a
  method, a call to a method a class does not have, a prompt the flow asks for
  that `scripts.sample.json` lacks, one phrase mapped to two keys of one menu, a
  config key the code reads that the sample does not show, and a step in the
  registry that cannot run.
- `tests/admin-sim.php` is new: it runs every step the admin simulator offers
  through a real `Flow`, so the dropdown can no longer list a screen that
  fatals.

## What changed in 1.12.0 (the money, and the first ten seconds)

### A dropped call is resolved, not just remembered

A charge in the air when the caller hangs up is the one moment money may have
moved without anyone hearing the answer, so it is now handled rather than
logged:

- **Every charge is recorded before it is sent** — kind, amount, who, the
  idempotency key and the request body — in call state (`charge_in_flight`),
  and marked `sent` with the API's verdict as soon as it answers.
- **A hangup event resolves it.** `Event`/`CallState` = `hangup` runs
  `Flow::disconnect()`, which closes the session and then:
  - **request sent, answer lost** → the same request is **replayed with the same
    key** (the API returns its original result, so nothing is charged twice),
    waiting on `request_in_progress` instead of guessing;
  - **request may never have left** → never replayed: nothing is charged after
    the caller hangs up;
  - **answer already known** → the alert carries the real outcome.
- **A human is told either way**, not a log nobody reads: `src/Alerts.php`
  writes the admin log *and* posts a Slack-compatible webhook and emails the
  office, with the outcome, the amount, the key, the customer and the number.
  Configure `alerts.email_to` / `alerts.webhook_url`; with both empty it is a
  log line again, which is why they should be set.
- A request that carries a card number is only kept for replay when state is
  encrypted at rest; otherwise the drop is resolved by the alert alone.

### A part-order says what it created

`complete: false` now reads the subscriptions that *were* created and the amount
that *was* charged (`signup_pending_detail`), says the office has been told
(`signup_pending_alert`), transfers, and sends the office an alert with the
subscription numbers — a part-order is not a failed call.

### Star is repeat again; a new code is one key away

`*` is **repeat everywhere**, including the code screen — no digit, and no `#`,
sends an SMS. A new code is offered only where there is no code to collide with:
after a **wrong code**, or after silence with nothing typed, the prompt says
*"press 1 to send a new code"* (`code_retry`). `#` still just submits. The
two-resend cap and the API's 3-per-15-minutes still apply.

### The first ten seconds of the call

- **The signup phone is confirmed** (1 = yes, 2 = key it again). It is the
  identity for every later call: one wrong digit and the customer can never
  receive their own code.
- **Money and dates are spoken, not spelled**: `USD` is *dollars* (ILS
  *shekels*, and so on), `399.00` is *399*, and a card's last four is read
  *4 2 4 2* instead of *four thousand two hundred forty-two*.
- **No barge-in on the terms and the charge confirmation**
  (`gather.no_barge_in`, sent as `bargein="false"`): the "agree" key has to
  follow the words it agrees to.
- **The apartment line is asked in signup too** (`address_line2_prompt`:
  *"suite, floor, or apartment number, or say skip"*), because a missing
  apartment is a failed delivery.

### Contact changes

- **The old address is told by us.** Before the PATCH the old email is read, and
  after a successful change our own server emails it: *"your contact details
  were changed by phone"*, with the field, the masked new value, the last four of
  the calling number, and what to do if it was not you. A log line protects
  nobody; this is the half we control (Dee Voch should send it from their side
  too).
- **One contact change per call.** A second change in the same session is
  refused and handed to the office (`contact_change_once`) — a stolen phone
  cannot be turned into a stolen account in one call.
- **Email verification is capped and neutral.** A spelled address gets two tries
  (`flow.max_email_tries`), then the office, with **one neutral sentence for
  every failure** (`verification_email_failed`) so the API cannot be used to
  ask whether an address is on an account.

**Config**

```php
'alerts' => [
    'email_to'    => '',  // the office mailbox
    'email_from'  => '',
    'webhook_url' => '',  // Slack-compatible JSON
    'timeout'     => 3,
],
'flow' => ['max_email_tries' => 2],
'gather' => ['no_barge_in' => ['signup_terms', 'signup_confirm', 'add_confirm', 'renew_confirm']],
```

**Still not in the call** — the auto-renew question asked during signup and add,
the email read-back at signup, escalating re-prompts and a silence prompt per
screen, the menu key standardisation, the language menu before the greeting,
resuming a dropped call, "press X to switch person" on a shared phone, and a
post-success confirmation by text or email.

## What changed in 1.11.0 (the second review: trust, gaps, and the money)

A second read of the live call found places where the IVR promised something the
API does not do, places where an answer had no words, and places where the
script would have looped. All of the must-fixes are in.

**The eight must-fixes**

1. **A cancellation is a review, not a promise.** `cancel_office` said the
   office records it "so no further issue is sent" — which contradicts the terms
   the same call reads out. It now says the office *can review your account*,
   that nothing has been cancelled on this call, and transfers. No word in it
   promises a cancellation.
2. **Email verification can work.** `POST /verifications` needs the address
   itself, so choosing email now asks the caller to **spell it**, reads it back
   letter by letter, and only then sends (`verify_email` →
   `verify_email_confirm`). Sending an email code can never fall back to the
   ANI. And a text that fails no longer loops on "press 1 to try again": on
   `sms_failed` the call **goes straight to the email**
   (`verification_sms_failed_switch`) when there is one on file, and to the
   office with `verification_no_email` when there is not.
3. **Signup has words for every answer it can get**: `signup_price_changed`
   (re-reads the new total, nothing charged, capped at
   `subscription.max_price_changes`), `signup_pending` for `complete: false`
   ("don't place the order again; the office will follow it up"),
   `signup_unconfirmed` for a timeout after the retry ("do not try again"),
   `plan_not_offered` and `start_week_not_offered` (which re-read the list that
   still has a choice in it), and a **name read-back** (`signup_name_readback` +
   `signup_name_confirm`, 1 = yes, 2 = say it again) before the name becomes the
   account.
4. **The security code says how to finish.** `card_cvv_prompt` now ends with
   *"then press pound"*, and American Express gets its own prompt
   (`card_cvv_prompt_amex`: 4 digits on the front). The brand is already known
   from the number, so the words match the card in the caller's hand.
5. **Changing the phone or the email is an account event.** Every change is
   written to `logging.admin_log` as `SECURITY: contact detail changed from the
   phone`, with the masked value, the ANI, the call and the time; the caller is
   told *"our office will be told about it"* (`contact_change_notice`). The
   number and the address are the two things a later call is verified with, so
   the office is the one who hears about a change, not only the log.
6. **Auto renew has words for what the API actually says.**
   `auto_renew_required` (Monthly always renews), `auto_renew_ended` (the
   subscription has ended), and `card_required`, which now **opens card entry,
   puts the card on the subscription and finishes the change** the caller asked
   for (`card_after = auto`). The screen also reads what the subscription
   already knows: `renewal_price` and `next_renewal_date`.
7. **"Hear the renewal price" is only offered when it can work.** A live
   subscription says *"It renews on 7 December for 399 USD"* inline from its own
   record (`sub_action_renewal_line`) and gets `sub_action_menu_active` — no
   option 4. An ended one keeps the menu with 4, and 4 on a live subscription
   repeats the price instead of calling an endpoint that would refuse.
8. **The subscription list is readable.** Live subscriptions (active, upcoming,
   paused) are read first and numbered from 1; anything that has ended is
   mentioned once (`subscription_list_more_ended`) and read only when the caller
   presses **9**, numbered on from the live list so the same key selects either
   page. Nothing is hidden and nothing buries the subscription the call is
   about.

**Worth fixing, fixed**

- **Two resends, then the office** (`flow.max_resends_per_call`, default 2, on
  top of the API's 3-per-15-minutes): `verification_resend_limit` instead of a
  third SMS that would be refused. A resend goes to the account number or the
  address the caller confirmed — never the ANI.
- **An expired card is named, not hidden**: it is still never offered for a
  charge, and `card_expired_noted` says one is on file and expired.
  `add_card_item` now names the brand as well as the last four.
- **The signup total carries the dates and the discount**:
  `signup_total` / `_start` / `_simple` (whichever the quote supports) plus
  `signup_discount_line` when the API sends a discount.
- **A hangup closes the session.** `Event`/`CallState` = `hangup` now runs
  `Flow::disconnect()`: `DELETE /session`, state removed, and — if a charge was
  in the air — `Call dropped while a charge was in the air` in the log with the
  idempotency key, so the office can finish or unwind it.
- **"We'll call you back" names the number**: the callback prompt and the
  confirmation say *ending in 0100*, read from the ANI (`lastFour`).
- **Idempotency, checked rather than changed**: the key is minted at the
  confirmation, reused only for timeout retries of the same attempt, and thrown
  away on any 4xx — a decline is a new attempt with a new key. A second press of
  1 cannot charge twice because the charge screen is left by the same request
  that starts the charge.

**Config**

```php
'flow' => [
    'max_resends_per_call' => 2, // a third "send it again" is the office
],
'subscription' => [
    'max_price_changes' => 2,    // re-quotes before a hand-over
],
```

**Still not in the call** (said out loud rather than dropped): the auto-renew
question asked during signup and add, the apartment line, the email read-back at
signup, the phone confirmation at signup, escalating re-prompts and a silence
prompt per screen, the menu key standardisation (`9` back / `0` office / `*`
repeat / `#` done), the language menu before the greeting, resuming a dropped
call, currency/date/digit TTS helpers, barge-in off during the charge and the
terms, "press X to switch person" on a shared phone, and a post-success
confirmation by text or email.

## What changed in 1.10.0 (the call stops contradicting itself)

A review of the live call found places where the IVR said one thing and did
another, and places where it simply gave up. This release fixes the seven that
mattered most, then closes the steps the API already supported.

**The contradictions, in the order they were found**

1. **The code is entered, not spoken.** Every prompt that asked for the
   verification code by voice now says *key in the code and press pound* — the
   screens never accept a spoken code and used to imply they did. **`*` at the
   code screen sends a new code** (it means *repeat* everywhere else), attempts
   are not reset by a resend, and `flow.max_codes_per_call` still applies.
2. **An unknown number is never told "no account" and hung up.** The greeting
   already asked *"are you a subscriber, or would you like to sign up?"*; the
   next screen then said *"I don't see an account for this number"* and handed
   the caller to the office. It now asks the question and holds to it: **1**
   takes a subscriber to verification, **2** starts the signup — or, with signup
   switched off, **2** reaches the office. Nobody is dead-ended for being new.
3. **"I can't take a card on this phone" while the IVR is taking a card.** An
   expired card at the quote, a declined card on a renewal, and an expired card
   on an add all said card entry was impossible and transferred — on lines where
   `features.card_taking_enabled` is on and cards are being keyed everywhere
   else. All three now open card entry (`add_card_need_lead`,
   `renewal_card_need_lead`, `add_declined_retry`, `renew_declined_retry`) and
   return to the same quote afterwards. The wording that says the office will
   take the card is used only when the line really cannot take one.
4. **A renewal is not a transfer.** A renewal with no usable card used to end in
   *"I'll put you through"*. It now takes a card, then reads the same total back
   and asks the same question, exactly like signup and add.
5. **A decline is handled the same way everywhere.** Signup, add and renew now
   say the same thing — *that card was declined, nothing was charged* — let the
   caller try another card, and hand over only on the second failure.
6. **A locked verification has a way out.** `verification_locked` used to end the
   call with no sentence. It now says what happened and hands over, with the
   office hours when they are configured.
7. **The agreement is the API's, and it is recorded.** *"Read them to me"* now
   speaks **`GET /terms`**; the prompt text is a fallback for an API that will
   not answer, and the fact that the fallback was used is logged. Accepting logs
   the time, the number being signed up and the ZIP. **9** at the terms backs out
   of the order with *"nothing has been charged"* rather than looping.

**Steps the API already supported, now in the call**

- A signup to a ZIP we do not deliver to **takes a name and says the office will
  call back** (`callback_name` → `callback_saved`), instead of transferring a
  caller who just wanted to know whether they can get the paper.
- **Gifts are named on the add screen** (`add_gift_line`): a gift subscription is
  the office's job, and the caller hears that before keying a ZIP.
- **Missed or damaged deliveries are named in the main menu**
  (`main_menu_issue_line`): press 0 for the office.
- **Office hours are spoken with every hand-over** when
  `office.hours_text` is filled in: `transfer_to_office_hours` names them once,
  then the number. Empty means the old wording, unchanged.

**Config**

```php
'office' => [
    'hours_text' => '', // e.g. '9 to 5, Monday to Thursday, and 9 to 1 on Friday'
],
```

**Still to come** (written down rather than quietly dropped): the auto-renew
question on signup and add, the apartment line, the email read-back at signup,
the phone confirmation, escalating re-prompts and a silence prompt per screen,
the menu key standardisation (`9` back, `0` office, `*` repeat, `#` done), the
language menu before the greeting, resuming a dropped call where it left off,
currency/date/digit TTS helpers, barge-in off during the charge and the terms,
and the post-success confirmation by text or email.

## What changed in 1.9.4 (press star to hear that again)

Callers sometimes miss a key — a press during a long prompt, a slow handset, a
platform that drops a digit. Until now the only way out of that was the
no-progress transfer. Now:

- **`*` repeats the current prompt**, on every screen, and so do the words in
  `choices.repeat` (*repeat, again, say that again, pardon…*). The last prompt is
  **replayed verbatim** — no screen runs twice, so no second SMS, no second
  quote, no second charge. A repeat is not counted as a miss; eight repeats per
  call is the cap, after which the screen simply re-asks.
- **Taught once, on the opening screen** (`repeat_hint`: *"At any time, press
  star to hear that again."*). It is not repeated on later prompts.
- **The first prompt of a call is no longer a miss.** The opening request always
  arrives with no input, so counting it meant a caller who listened for four
  seconds was already halfway to a transfer. Everyone now gets two real tries.
- **Silence is not "invalid input".** The terms question used to answer silence
  with *"that was not a valid entry"*; it now asks the same question again.
- **The whole script, in English, is a document**: `docs/scripts-en.md` (216
  prompts), regenerated with `php tools/test-api.php scripts --lang en
  --markdown`. The command prints Yiddish/Hebrew too.

`Flow::wantsRepeat()` matches the **whole utterance**, so *"renew it again"* is an
answer to a menu, not a request to repeat.

## What changed in 1.9.3 (card entry now says *why* it can't run)

`features.card_taking_enabled => true` is **not** enough on its own: the card
screens only run when a card number can be held in an encrypted state file, so
the gate is `state.encryption_key` (plus the `sodium` extension) or an explicit
`cards.allow_unencrypted_state`. When that is missing, every card screen is
refused and the caller hears the same sentence — *"We cannot take card details on
this call."* — which is true for three different reasons and tells an operator
nothing. Now:

- **Admin → Status, "Card entry"** names the half that is missing: *"ENABLED, but
  `state.encryption_key` is empty, so every card screen is refused"*, *"…but the
  sodium extension is missing…"*, or *"ENABLED but call state is NOT encrypted
  (`cards.allow_unencrypted_state` is on: local testing only)"*, or plain
  *"ENABLED (call state is encrypted)"*.
- **The warning banner** says which of the two to fix and gives the command.
- **`php tools/test-api.php check`** prints the same thing, the sodium state of
  the running PHP, and a verdict with the exact next command.
- **`ivr.log`** gets one line per refused screen: `Card entry refused on this
  call {"reason":"state.encryption_key is empty"}` — the caller's sentence is
  unchanged, the log is not silent.
- **The card list stops offering a key it cannot honour.** Menu 2 used to read
  *"…8 to add a new card…"* even when 8 was refused, so a caller pressed it and
  looped. When card entry is not usable the list now uses
  `card_choose_prompt_no_add` (*"Press the number of the card you want, or 9 to
  go back."*), and with no card on file `card_choose_prompt_none` says so and
  offers the office. Two prompts to add to `config/scripts.json` (copy them from
  `scripts.sample.json`, or re-upload the sample); if they are missing, the stock
  wording is used. A prompt that is missing altogether now logs `Prompt is
  missing from the scripts` instead of quietly reading its key name out loud.

To actually take cards:

```bat
php tools/cleanup.php --gen-key
rem paste the printed key into config/config.php as state.encryption_key,
rem then re-write the state files written before the key existed:
php tools/cleanup.php --rewrite
php tools/test-api.php check     rem Card entry: usable (call state is encrypted)
```

`cards.allow_unencrypted_state => true` bypasses the gate for local testing; on a
live line it means card digits sit in plain JSON between screens, which is the
thing the gate exists to prevent.

## What changed in 1.9.2 (the call that died on the language menu)

**Symptom.** A live call never got past the language menu:

```
[13:45:03] INFO IVR step  {"step":"language","digits_len":0,"has_speech":false}
[13:45:20] INFO IVR step  {"step":"language","digits_len":0,"has_speech":false}
[13:45:20] WARNING No progress on this call, transferring {"step":"language","misses":2}
```

Two prompts, 17 seconds apart (the menu, then the gather timeout), **no digits at
all**, then the office. The caller was pressing 1; the platform was not handing
the key to the app.

**Cause.** Since 1.9.0 every one-key menu announced `input="dtmf speech"`. On a
NetSapiens build without Voice Services for the account, that gather can be
accepted and then deliver **neither** digits nor speech. 1.8.x used `input="dtmf"`
and the same line took keys all day, which is why only the menus broke.

**Fix, in three parts:**

1. **`gather.menu_input` now defaults to `dtmf`.** The keypad — the thing that
   always works — is the default; speech is one line away once a test call
   proves Voice Services answers. If `config/config.php` already sets
   `'menu_input' => 'dtmf speech'` it wins over the new default: change it to
   `'dtmf'` (or delete the line) on a line without Voice Services.
2. **A speech menu that hears nothing heals itself.** From the second prompt on,
   if a `dtmf speech` gather comes back empty, the same screen is re-asked
   **keypad-only**, the call is pinned to the keypad, and the attempt is not
   counted as a caller miss (`Flow::guardInput`). One wasted prompt instead of a
   transferred caller.
3. **It is in the log.** Every `IVR step` line now carries `menu_input`, and the
   fallback logs `No input from a speech menu: keypad only for this call`.

If the caller still gets nothing after that, it is not this: the log will show
`menu_input: dtmf` and the digits still missing, and the problem is between the
PBX and the responder URL.

## What changed in 1.9.1 (why an unknown number didn't offer sign up)

Three ways a caller could miss sign up, and what changed:

- **One switch was ignored.** The greeting's lookup asked for sign up with
  `features.new_customer_signup_enabled` only, while main menu 7 and the spoken
  answer "sign up" honoured `signup.enabled` too. An install that switched signup
  on in the `signup` block got the menu option and still heard *"We do not have an
  account for this phone number. I will transfer you to our office."* Both
  switches now mean the same thing everywhere (`Flow::signupEnabled()`).
- **A signup that cannot take a card is said in one turn.** A brand-new customer
  has no card on file and every order is charged, so with
  `features.card_taking_enabled` off the flow collected eight screens and then
  stopped. It now says *"We cannot take card details on this call."* and hands
  over immediately.
- **It is visible now.** The Admin status row says whether signup is on, by which
  switch, and whether a caller can actually finish; a warning says so when card
  entry is the missing half. `php tools/test-api.php check` prints the exact
  sentence an unknown number hears, with no API call.

If signup should be on: `features.new_customer_signup_enabled => true` **and**
card entry usable (`features.card_taking_enabled`, `state.encryption_key` via
`php tools/cleanup.php --gen-key`). Both are off in the tracked sample because
`POST /signups` has never been called on the real API.

## What changed in 1.9.0 (speech and options — the whole call, re-voiced)

The IVR now behaves like the voice assistant the office described: warm, short,
one question at a time, and **every menu is both a keypad menu and a spoken
one**. The keys are unchanged for a keypad caller, but the words around them
are, and two flows are new.

**How a menu works now.** A menu gather can carry `input="dtmf speech"`
(`gather.menu_input`, opt-in since 1.9.2 — the default is keypad-only, see the
top of this file), so a caller can press 1 or say "one", "address",
"change my address", "the first one", "agent", or "cancel". A digit always wins.
When words are used, `config/choices` decides what they mean, per menu
(`choices.main_menu`, `choices.add_plan`, `choices.addr_confirm`, …). A sentence
that matches **two** options is treated as not understood — the IVR never
guesses. Two failures in a row ("Sorry, I didn't catch that") and the office
takes the call (`flow.max_input_misses = 2`).

**The call now opens the way the office asked.** Language menu → *"Thank you for
calling Dee Voch. I can help with your subscription or sign you up as a new
customer. How can I help you today?"* → caller-ID lookup. Nothing about an
account is said before verification, and an unknown number is asked a question
instead of being told "no":

- **"Are you already a Dee Voch subscriber, or would you like to sign up?"**
  (1 subscriber · 2 sign up · 0 office). A subscriber ringing from a different
  phone gives **their account phone number** and the code is texted *there*, not
  to the phone in their hand; a number that is not an account is asked once more,
  then the office takes over.

**The main menu is two pages, three options at a time**, and every key works from
either page:

| Page 1 | Page 2 |
|---|---|
| 1 Change a delivery address | 4 Renew a subscription that ended |
| 2 Update the card you pay with | 5 Contact details |
| 3 Automatic renewal | 6 Order another subscription, or a gift |
| 9 More options · 0 Office | 7 Sign up as a new customer · 8 Hear my subscriptions |

A key for a flow that is switched off is not offered and is not a key: it falls
through to "I did not understand" instead of into a broken screen.

**New: contact details (main menu 5)** — email, phone, second phone and the
newsletter, one at a time. The email is spelled by the caller, read back **letter
by letter** ("I have d a v i d at example dot com. Is that right?"), and only the
field just confirmed is sent (`PATCH customers/{id}`, one field, `customers.*`).
`email_in_use` is said plainly. The newsletter says it needs an email when there
is none. The **delivery name and delivery address are not account fields** — a
caller who wants the name on the delivery changed is handed to the office.

**New: new-customer signup (main menu 7, or "2" at the greeting)** — ZIP →
`GET /zones/{zip}` → plans with prices → start week (Parshas named) → full name →
phone (keyed, read back) → optional email (spelled, read back) → street + suite →
promo code (`GET /promos/{code}`, a bad one is explained kindly and the order
carries on) → `POST /quote` and the total **in words** → *"Subscriptions can't be
canceled or refunded. Do you agree to continue?"* → card (number, MM/YY, billing
ZIP, CVV — keyed) → *"I'll charge 399.00 USD to the card ending in 4242. Shall I
go ahead?"* → `POST /signups` with `expected_total` and a fresh
`Idempotency-Key`. Success reads the subscription number **digit by digit**, the
first delivery, the amount and where the confirmation went; if the answer
carries a `session_token` the caller carries on in the same call.
`card_declined` → another card with a **new** key; `customer_exists` → verify that
number and carry on as an existing customer; `complete: false` and
`charged_not_saved` → explain that the office will finish it and never try again.

**Cards, revised.** Main menu 2 now shows the account's saved cards by brand and
last four (never more than three read at a time) and switches the chosen
subscription to one with `PUT .../card` + `card_id`; 8 adds a card (keyed:
number, MM/YY, billing ZIP, CVV, last four + expiry read back only), and saying
"remove a card" deletes one (`DELETE`, refused with `card_in_use` while a
subscription still uses it). A card added mid-subscription still returns straight
to the confirm screen.

**The call ends the way the office asked.** After every finished action: *"Is
there anything else I can help you with?"* → 1 back to the menu, 2 that is all →
`DELETE /session` and *"Thank you for calling Dee Voch. Have a wonderful day!"*.

**Upgrading.** Copy `config/config.sample.php` into your `config/config.php` for
the new `choices.*`, `customers.*`, `signup.*`, `gather.menu_input`,
`cards.set_*` / `zip` / `delete_*` and `features.contact_details_enabled` /
`card_on_file_enabled` / `card_removal_enabled` keys (or add them by hand: the
code falls back to the sample defaults for every one of them). Then re-upload
`config/scripts.json` from `config/scripts.sample.json` — the old `main_menu` and
`main_menu_cards_line` prompts are gone, and the new flows need their keys. No
schema change, no state migration.

**Voice style, enforced in the scripts.** Two sentences before the caller's turn,
one question per turn, no lists, numbers said digit by digit ("five five five,
one two three four"), prices in words, dates as "December seventh". Every address,
phone number, email and code is read back with "Is that right?". A screen never
goes silent before an API call — the prompt *is* the filler. A prompt that has no
Yiddish or Hebrew row is now spoken **in English** rather than read by the
Yiddish voice (the new flows are English-only in the tracked sample; add rows to
`config/scripts.json` to translate them).

## What changed in 1.8.5 (an existing customer can add a card)

Until now the IVR could only charge the card already on file: a caller with no
card, an expired card, or a brand-new card in their hand was transferred. That
is now a real flow — **main menu 7** in 1.8.5, renamed to **main menu 2 → 8** in
1.9.0 — or automatically offered when the add-a-subscription flow finds no usable
card. Gated by `features.card_taking_enabled` (still `false` in the tracked
sample).

- **The number is keyed, never spoken.** *"Please key in the card number on your
  keypad, then press the pound key. Please do not say it out loud."* DTMF keeps
  it out of the call recording; a spoken card number would not.
- **Checked before it is sent.** No `numDigits` (a card is 15 digits for
  American Express, 16 for the rest), then a brand check and a Luhn check digit.
  A number that fails never reaches the API and never leaves the call.
- **Expiry and, only if the API demands it, the security code.** Expiry is
  `MMYY`, must be a real month and must not be in the past. `cards.require_cvv`
  is `false` by default: PCI DSS forbids storing the security code even briefly,
  so it is only collected when the endpoint refuses a card without it.
- **Digits live in one place for two screens.** Call state, encrypted at rest; the
  card number is dropped from state *before* the API's answer is looked at, it is
  never in a prompt, and `ivr.log` records the brand and the **last four** only.
  Card entry refuses to run at all when state cannot be encrypted
  (`state.encryption_key`) unless `cards.allow_unencrypted_state` says otherwise
  for local testing — the admin page carries a red banner for either case.
- **Every outcome is named.** Stored → *"The card ending in 4242 has been added to
  your account."* then back to the menu (or straight to the confirm screen when
  the caller was mid-subscription). A `4xx` is a definite "no" (nothing was
  stored) → the number screen again, up to `cards.max_attempts`. A timeout or
  `5xx` has an **unknown** outcome → the caller is told the office will finish
  it; the request is never re-sent. A refused session re-verifies.
- **The card also fixes the dead end in the add flow**: no card on file no longer
  means "speak to the office". The caller hears *"There is no card on this
  account yet. To add a card now, press 1…"*, keys one, and lands back on the
  confirm screen with the new card named.
- **Configurable end to end** (`cards.path`, `method`, `nested`, one field name
  per value, `body`, `expiry_year_format`), because the phone API docs we have do
  not describe storing a card. Probe it with
  `php tools/test-api.php card-add --customer … --session-file … --number … --exp 12/29 --confirm`
  (dev only, dry run without `--confirm`, prints the card list before and after).

## What changed in 1.8.4 (which card, which week, and saying it out loud)

Four gaps that only showed up once the payloads were in hand — the flow charged a
card the caller never chose, never mentioned that a plan renews itself, blamed
the address when the *session* was the problem, and left the zone's start weeks
and savings unused.

- **More than one card is now a question, not a guess.** `GET customers/{id}`
  returns `cards[]` with no `default` flag, so with two cards the old "first
  unexpired" rule silently picked one. The confirm screen now reads the cards out
  by last four — *"Card ending in 4242, press 1. Card ending in 1111, press 2."*
  — and the charge uses the one keyed. `subscription.card_id` still pins a card
  (and skips the question), the API's own default flag wins when it sends one,
  and `subscription.ask_card = false` restores the old behaviour. The customer
  record is read once per call and only ids, last four and expiry are kept in
  call state.
- **An auto-renewing plan is said before the charge.** When `auto_renew` is on
  for the chosen cycle (`auto_renew_required`, or forced by config), the confirm
  screen adds *"This plan renews automatically, and the card on file will be
  charged again when each term ends."* (`add_renews_note`).
- **A refused session re-verifies.** `POST /quote` and the create are the first
  calls that need the caller's session; a `403 not_your_account`, `401`,
  `session_required` or `invalid_session` now sends the caller back through
  verification (`session_expired`), instead of the old
  "could not price this address" → re-dictate the street, which lost the odd
  caller whose token had simply aged out.
- **The zone's start weeks and savings are used.** `subscription.ask_start`
  offers `start_weeks[]` as a menu (*"Starting the week of December 7, 2026,
  press 1"*, capped by `max_start_weeks`), and the chosen date is both what the
  confirm screen says and the `start` the create sends. Plans read out their term
  (`add_plan_item_weeks`) and, when the zone states one, the saving
  (`add_plan_item_saved`).
- **The receipt names the order.** The success screen can say *"Your order number
  is 20584."* (`add_success_order`, `{order}`), which is what the office needs
  when the caller rings back about the charge.

`docs/flow.mmd` and `docs/flow-enduser.mmd` are updated for all of it, including
the `complete: false` and unconfirmed-outcome branches the 1.8.3 code already
had.

While updating them: **`docs/flow.mmd` did not parse in Mermaid 11 at all** —
unquoted labels containing `(` (e.g. `6 Cancel (office)`) are a parse error, so
Admin → *Call flow* → technical view was showing a Mermaid error instead of the
chart. Every node label in both files is now quoted, and both charts parse with
`mermaid@11` (checked with `mermaid.parse`).

## What changed in 1.8.3 (the create response: complete, total_charged, order id)

A dev create returned `201` with a real subscription (`id`, `status: upcoming`,
`start`/`end`, `orders[]`) and `total_charged`. That closed the last unknown, and
exposed two things a 2xx alone does not tell you:

- **`complete: false` is not "added".** The card can be charged while the
  subscription does not finish materialising. That answer now behaves exactly
  like `charged_not_saved`: the caller is told the office will finish it, is
  never offered a second charge, and `ivr.log` records
  `Add subscription did not complete` with `total_charged`,
  `created` (how many subscriptions came back) and the `idempotency` key.
- **`total_charged` is checked against the quote.** A different amount is not
  hidden from the caller (the charge already happened) but it is logged as
  `Add subscription charged a different total` with `quoted`, `charged`,
  `order_id` and `idempotency`, so the office can find the order.
- **The success log is a receipt**: `subscription_id`, `order_id`, `quoted`
  amount, `charged` amount, `cycle_id` and `currency`. Before, only the quoted
  amount was recorded, with nothing to reconcile it against.

With the zone, quote and create shapes all confirmed on dev, the flow is
complete; `features.add_subscription_enabled` can be turned on after one live
call (it still ships `false` in the sample so a fresh install does not sell a
subscription before anyone has checked its own account).

## What changed in 1.8.2 (the create probe: card id, quoted start, promo notes)

The dev create probe came back `422 card_invalid — "That card does not belong to
this customer."` — which is the best possible answer short of a charge: the API
validated `customer_id`, `subscriptions[]`, `delivery`, `start`, `auto_renew`
and `expected_total` without complaint and only refused the card, because the
id sent was the card's **last four** (`2224`) instead of its id (`9715`). The
flow itself always used the id (`GET customers/{id}` → `cards[].id`); the probe
tool is what needed the guard.

- **The probe now shows the cards and refuses a wrong id.** `add` lists
  `id 9715  visa ...2224  expires 12 / 29` for the customer before it builds the
  body, and stops with *"That is the last four of a card, not its id: use
  --card-id 9715"* instead of letting the API answer 422. The dry-run hint names
  the real id too.
- **The start date sent is the date the caller heard.** The quote returns a
  `start` per line, so `subscription.start` now defaults to `'quote'` and falls
  back to the zone's next start week only when the quote has none. Before, a
  cutoff that moved the start between the quote and the create could deliver a
  date the caller was never read.
- **Promo notes are spoken.** `promo_note` (and `discount`) ride in the existing
  `{warnings}` slot of the confirm and success prompts, so a promo is never
  silent. No new prompt keys.
- **`card_required` is remembered.** The quote says whether it wants a card
  (`card_required: true` on dev). If it ever says `false` and the account has no
  card, there is no tested body for a card-free create, so the call still goes
  to the office — but `ivr.log` now records *"Quote needs no card but the
  account has none: handing over"* so the case is visible rather than looking
  like a plain "no card".

## What changed in 1.8.1 (probe tooling: a session token without leaving the CLI)

Groundwork for confirming the add-subscription quote on dev. The quote refuses
an unverified caller (`403 not_your_account`), and the session token that fixes
that was redacted out of every CLI answer — with no way to get one, the probe
could not run.

- **`php tools/test-api.php session <phone>`** sends a verification code and
  prints the verification id; then
  **`session <phone> --verification <id> --code 123456 --save-session storage/session-token`**
  trades it for a session token and the customer ids the session covers. The
  token is printed on purpose (a probe needs it) — it is a secret, so keep it
  out of tickets, and `storage/session-token` is git-ignored.
- **`--session-file <file>`** on `add` and `call` reads the token from that
  file, so it never lands in the shell history. In Windows PowerShell, `php -r`
  with inner double quotes is mangled by the CRT (`require src/bootstrap.php`),
  which is exactly what this replaces.
- **`add` no longer invents `expected_total`.** It takes the total from the
  quote it just received (top-level `total`/`expected_total`/`grand_total`/
  `amount`/`price`, else the sum of `subscriptions[]`, else the cycle price),
  prints the quote's top-level field names, and explains a `not_your_account`
  answer instead of just showing it.

## What changed in 1.8.0 (adding a subscription on the documented shape)

The 1.6.0 add-a-subscription flow was built on a shape the API does not use
(`GET /plans`, `plan_id`, no delivery, no card). A dev `GET /zones/11219`
settled the first half; this release replaces the flow with the documented one
and keeps the same guarantees around the charge.

- **The delivery ZIP comes first.** `GET /zones/{zip}` decides everything:
  whether the address is served at all, which plans exist, the city/state the
  address needs, the currency, and the start weeks. A `404 zip_not_served` is
  final — the caller hears that ZIP is outside the area and is transferred, and
  no plan list is ever read to them. Nothing is guessed from a partial address.
- **Plans come from the zone, not a plan list.** `data.plans[]` carries
  `cycle_id`, `name`, `price`, `weeks`, `publications` and
  `auto_renew_required`; up to `subscription.max_plans` (≤ 8) are read out and
  the caller picks with `cycle_id`. `GET /plans` is gone.
- **The address is captured by voice** — street (required), suite/floor
  (optional, "skip"), and the city/state the zone supplied are reused rather
  than asked again — and the same steps serve the change-address flow.
- **`POST /quote` prices that address.** Body: `customer_id` plus
  `subscriptions[]` with `zip`, `cycle_id` and `delivery{address_line_1,
  address_line_2?, city, state, zip}`. The confirm screen reads the total, the
  dates, the address and the card, then takes one key.
- **`POST /customers/{id}/subscriptions` sends the documented body**: the same
  `subscriptions[]` with `start` (the date the quote gave, i.e. the one the
  caller heard; the zone's next start week when the quote has none) and
  `auto_renew` (on when the cycle requires it), `card: {card_id}` — a saved card
  id from the customer record, never a number — and `expected_total` as a JSON
  number. `Idempotency-Key` is minted at the confirmation screen and reused only
  for the retry of that same attempt.
- **The IVR, not the API, protects the price.** The total is re-quoted
  immediately before the charge and compared (`subscription.recheck_quote`); a
  moved total is spoken and re-confirmed with a new key instead of being
  charged. `expected_total` is sent as well, but the comparison is what decides.
- **The address capture bug behind it is fixed.** The input guard read a step
  name out of the gather URL with `[A-Za-z_]+`, so `addr_line1` was saved as
  `addr_line` — a step that does not exist. The next request therefore fell
  through to the language menu and restarted the call. Step names may now
  contain digits.
- `subscription.*` keeps every path and field name configurable
  (`zones_path`, `quote_path`, `create_path`, `card_field`, `card_id_field`,
  `expected_total_field`, `start`, `auto_renew`, `max_plans`, `card_id`,
  `ask_card`, `ask_start`, `max_start_weeks`), so a
  different wrapper is a config change, not a code change.
  `features.add_subscription_enabled` stays the switch; nothing here has been
  run against dev yet, so leave it `false` until the probe below is done.

To confirm the shape on dev (a quote charges nothing; the create is a dry run
unless you add `--confirm`):

```bat
php tools/test-api.php add 11219
php tools/test-api.php session 7185550199 --save-session storage/session-token
php tools/test-api.php session 7185550199 --verification <id> --code 123456 --save-session storage/session-token
php tools/test-api.php add 11219 2 --customer 42 --session-file storage/session-token --line1 "1312 50th St"
```

## What changed in 1.7.0 (safe charge outcomes, cancel option, request hardening)

Five ways a call could go wrong, plus the cancellation option.

- **An unknown charge is no longer reported as a failure.** When `POST .../renew`
  (or the add-subscription call) timed out again on the retry, or answered `5xx`,
  the caller heard "the renewal failed" and was put back on a screen where
  pressing 1 charged again — with a new idempotency key. Both flows now treat a
  timeout after the retry, and any `5xx` other than the ones they already
  understand (`charged_not_saved`, `price_changed`, `request_in_progress`), as
  *unknown*: the caller is told the charge could not be confirmed, told not to
  try again, and transferred, and `ivr.log` records a `Renewal outcome unknown` /
  `Add subscription outcome unknown` error with the `idempotency` value and the
  subscription/plan id so the office can find the order.
- **The `step` parameter is no longer trusted.** The saved call state alone
  decides which step runs; a `step` in the URL that disagrees is logged and
  ignored (`step parameter ignored`), and a request with no state starts at the
  language menu. Before, anyone who could reach the responder could jump
  straight to a step such as `renew_confirm`, and a replayed URL re-ran an old
  screen. The call simulator seeds the state instead of posting a step.
- **The renewal body carries only what the API defines.** `expected_amount` is
  sent as a number (`399`, not `"399"`), and `currency` / `quote_id` are no
  longer sent — an undefined field can fail a strict validator and take the
  whole charge with it. The price protection is the re-read quote comparison,
  which is unchanged. (The add-a-subscription call now sends the documented
  `expected_total` instead — see 1.8.0.)
- **No screen re-prompts forever.** Silence or a rejected key now counts against
  `flow.max_input_misses` (default 3) on *every* step — code entry, the language
  menu, subscription select, the renewal prompts, the address confirmation —
  not just the main menu. A partial verification code counts as progress, not a
  miss. A second cap, `flow.max_prompts_per_call` (default 60), ends any call
  that somehow keeps prompting, so a receiver left off the hook cannot run up
  TTS charges.
- **Requests need a call id, and JSON bodies are off.** `netsapiens.require_call_id`
  (default `true`) refuses a request with neither `OrigCallID` nor `TermCallID`:
  without one, every call from a number shared a single state file. The JSON body
  that used to be accepted everywhere — it can set any parameter, including
  `Digits` — is now behind `netsapiens.allow_json_body` (default `false`).
- **Cancelling: said, not pressed.** The Dee Voch phone API has no cancel
  call, so this does not pretend to cancel anything: the caller is told the
  office records it (so it is done correctly) and is transferred. It never
  touches the API except to close the session. Turn it off with
  `features.cancel_subscription_enabled = false`, and change the wording in
  `cancel_office` like any other prompt.

## What changed in 1.6.3 (the TTS voice now comes from the config)

Changing `audio.tts_default_voice` (or a language row's `voice`) had no effect on
the phone: every `<Say>` came out with whatever the shipped `languages[]` row
said — `voice="male"` — so the setting looked dead and an operator who picked
another voice still heard the old one.

- **One place decides the voice.** `Config::voiceFor($lang)` returns the
  language row's `voice` when it is non-empty, otherwise
  `audio.tts_default_voice`, otherwise `''`. `Flow::say()` uses it on both
  paths (normal prompt and the missing-script fallback), so nothing can
  hard-code a voice behind the config's back.
- **The shipped sample no longer pins a voice per language.** The three rows
  ship with `'voice' => ''`, so one edit to `audio.tts_default_voice` changes
  English, Yiddish and Hebrew at once. Set a row's `voice` only when a language
  should differ.
- **No voice means no attribute.** With both empty the `<Say>` carries no voice
  and NetSapiens speaks in its default voice, instead of this app guessing a
  name that does not exist in your Voice Services.
- **The attribute name is configurable** (`audio.voice_attribute`, default
  `voice`), for NetSapiens builds that call it something else. The name is
  validated — a typo falls back to `voice` instead of producing broken XML.
- **The TTS language follows the same rule**: a row's `tts_language`, else
  `audio.tts_default_language`, else `en-US`.
- **The dashboard shows what will actually be spoken**: *Languages* now has a
  **Voice** column with the effective value and whether it comes from the
  language row, from `audio.tts_default_voice`, or from the server (nothing
  configured). The scripts editor's XML preview renders the same language and
  voice, so a preview cannot disagree with a live call.

Voice names must match what is configured in NetSapiens Voice Services for that
language. An unknown name is silently replaced by the system default — that is
NetSapiens behaviour, not a bug here; the dashboard at least shows which name
you asked for.

## What changed in 1.6.2 (half-typed verification codes)

A caller who types the code slowly had it cut in half: NetSapiens posts what it
has when the gather ends, so a pause turned `123456` into `123`, and the IVR
answered *"Sorry, I did not understand"* and asked for all six again — forever,
for anyone who types at a normal pace. Logs showed `enter_code` with
`digits_len: 3`.

- **Partial codes are kept and completed.** Digits are buffered in
  `code_buffer`; when the next gather brings the rest, the whole code is checked.
  A full six-digit entry always wins over the buffer (that is a caller starting
  over), and more than six digits takes the first six.
- **Nothing typed is no longer an error.** The gather simply repeats the prompt
  instead of scolding the caller, and it does not count as a wrong try.
- **The code screen is more patient than a menu**: `flow.code_digit_end_timeout`
  (default 6 s, was 3) and `flow.code_gather_timeout` (default 8 s, was 3).
  `numDigits` is still 6, so it submits the moment the sixth digit lands.
- Partial entries never count against `flow.max_verification_attempts`; only a
  complete code the API rejects does. A new code (or a resend) starts a fresh
  entry.
- Two prompts added (`enter_code_partial`, `enter_code_partial_prompt`, en/yi/he).

## What changed in 1.6.1 (verification code send failures)

A first code request that came back as *"We could not send a code"* had three
causes; all three are fixed, and the caller now has a way forward instead of a
dead end.

- **A 2xx with an empty body was treated as a failure.** `204 No Content` /
  `202 Accepted` (and any non-JSON 2xx) fell through to the error branch, so a
  code that *was* sent looked like `server_error`. Any 2xx is now a success; an
  empty body is logged and treated as "sent, no payload".
- **One automatic retry on a transport failure.** A timeout or `5xx` on
  `POST /verifications` (the first request of a call is the one most likely to
  hit a cold gateway) is retried once — nothing was sent in that case, so a
  retry cannot double-send.
- **No more dead end.** Any other failure (including `sms_failed` when there is
  no email on file) now offers *"Press 1 to try again, or 0 for our office"*
  instead of transferring immediately. Throttling (`too_many_codes`, `429`)
  still stops at once — those must not be retried.
- **A missing verification id** no longer loops on *"Please enter the code"*:
  the caller hears that there is no code for this call and can ask for a new one.
- Every send failure is now logged with `status` and `error_code` (never the
  number or the code), and `api.log` records a warning when a 2xx arrives with
  an empty body — so the next occurrence is diagnosable from the log alone.

## What changed in 1.6.0 (additional subscriptions)

Main menu **5** now lets a verified caller buy *one more* subscription and
charge the card already on file — the same care as the renewal charge, and still
no card data anywhere near this server.

- **Plans are read, not hard-coded.** (1.8.0 replaced this: plans come from the
  delivery zone, `GET /zones/{zip}`, not a `GET /plans` list — see above.)
- **The price is quoted first** (`POST /quote` with the plan and the customer),
  read back with its dates and warnings, and only then confirmed: *"You are
  adding Monthly for 45.00 USD… press 1"*. A digit 2 goes back to the list.
- **The charge is bound to what the caller heard.** `expected_amount`,
  `currency` and `quote_id` go with the create call; `409 price_changed` speaks
  the new price and asks again instead of creating anything at a different
  price.
- **One-shot UUID idempotency keys**, exactly as in the renewal flow: minted at
  the confirmation screen, reused only for the retry of that same attempt,
  cleared on any definite answer.
- **Every outcome is stated**: added (with the new dates), declined, no card,
  expired card, still processing, payment taken but not saved (`charged_not_saved`
  → the office finishes it, never a second charge), busy, or not allowed.
- `features.add_subscription_enabled` turns the whole option off; the menu then
  behaves exactly as in 1.5.3.

## What changed in 1.5.3 (API-doc corrections)

Everything from the 1.5.2 review is below this list; these are the corrections
that came from reading the Dee Voch API docs again.

- **Price drift now ends in a real conversation, not a failure.** The charge
  sends `expected_amount` (from the quote the caller heard) and, when the API
  answers `409 price_changed`, the new quote is read out and the caller is asked
  to confirm again — nothing is charged on the old price. Previously that case
  fell into the generic "we could not renew" prompt.
- **`charged_not_saved` is its own case.** The payment went through and the
  office was alerted, so the caller is told exactly that and transferred —
  never offered another charge.
- **`request_in_progress` (409) and timeouts are retried once with the same
  key**, then handed to the office if still unresolved. A `429` waits for
  `Retry-After` (capped) and retries once, instead of failing the call.
- **One-shot UUID idempotency keys**, as the docs ask: a new key for every
  confirmation screen, reused only for the retry of that same attempt, cleared
  after any definitive answer.
- **Eligibility comes from the API's `can` block** (`renew_now`,
  `change_address`, `change_auto_renew`) instead of guessing from the status, so
  the IVR no longer offers an action the API will refuse (ended/canceled plans,
  always-on Monthly plans).
- **Card status is checked before the prompt.** `data.card.expired` (plus
  `GET /customers/{id}` cards once per call) means the caller hears "the card
  has expired, our office can help" and is transferred, instead of pressing 1
  for a guaranteed decline. Quote warnings are read from `data.warnings`, so the
  "may be declined" warning is actually spoken.
- **Unserved ZIPs stop the address change immediately.** `GET /zones/{zip}`
  answering `404 zip_not_served` is final: the caller is told before dictating
  any address, and no third-party lookup is made (Dee Voch's zones are the only
  source of truth now).
- **Status words match the API**: `active`, `upcoming`, `paused`, `inactive`,
  `canceled`.
- **Code-resend hardening**: wrong codes are counted across resends
  (`flow.max_verification_attempts`), codes per call are capped
  (`flow.max_codes_per_call`), and `too_many_codes` / a used-up attempt budget
  end in a transfer instead of another SMS. `code_expired` no longer resets the
  guess counter.
- **The responder now has to be protected**: set `netsapiens.http_secret` and
  `netsapiens.allowed_ips` (CIDR supported). An empty secret is called out with
  a red banner on every admin page.
- `verify_ssl=false`, card entry and caller-ID sessions stay off/flagged.

## What changed in 1.5.2 (security + reliability review)

- **Renewal is bound to the quoted price.** The quote is re-read right before
  charging and compared (price, currency, dates, quote id); a changed price is
  never charged — the caller hears the new numbers and confirms again. The
  agreed amount is also sent with the charge (`expected_amount`, `currency`,
  quote id) when `renewal.send_expected_amount` is on.
- **Idempotency key includes a per-call renewal sequence.** A retry after an
  unclear response still dedupes, but a second genuine renewal in the same call
  is no longer swallowed as a duplicate.
- **Logs no longer contain API bodies.** Request bodies are logged as field
  names only; responses as a shape summary. `verification_id`, e-mails, phone
  numbers, names and addresses are redacted along with the existing secrets.
- **Call state is short-lived and protected.** 15-minute TTL, only the fields a
  prompt needs, atomic writes, deletion on every Hangup/Forward, optional
  libsodium encryption, and a scheduled job (`tools/cleanup.php`) that also
  closes API sessions left behind by callers who just hang up.
- **Smaller fixes:** read-only API calls retry once on a timeout/5xx (charges
  never retry), no `$_REQUEST` (cookies cannot pose as call parameters), ZIP
  lookup redirects limited to HTTPS on the configured host, prompts stored as
  JSON instead of executable PHP, `verify_ssl = false` now shows a dashboard
  banner and logs a warning, subscription reads are cached for a minute, and
  "not now" on the renew prompt repeats the subscription summary before the
  menu.

Upgrade steps: `git pull`, restart the server, hard-refresh the admin UI, add
`tools/cleanup.php` to Task Scheduler, rotate `storage/logs/*.log` once (they
still hold old response bodies), and optionally set `state.encryption_key`.

## What it does

| Caller can… | API used |
|---|---|
| Pick language: 1 English, 2 Yiddish, 3 Hebrew (configurable) | — |
| Verify with a 6-digit code by text or email | `POST /callers/lookup`, `POST /verifications`, `POST /verifications/{id}/check` |
| Pick account (if the number has several) | session `customers[]` |
| Hear subscriptions and full detail of one | `GET /customers/{id}/subscriptions`, `GET .../{sid}` |
| Change delivery address — ZIP by keypad, then **street + suite/floor by voice** (city/state filled in from the ZIP) | `GET /zones/{zip}` (or zippopotam.us), `PATCH .../{sid}` |
| Turn auto-renew on/off | `PATCH .../{sid}` |
| Hear renewal price/dates for an ended subscription | `GET .../{sid}/renewal` |
| **Renew now, charging the card on file** (with amount confirmation) | `POST .../{sid}/renew` (configurable, `Idempotency-Key`) |
| **Buy an additional subscription** (main menu 6), charging the card on file | `GET /zones/{zip}`, `POST /quote`, `POST /customers/{id}/subscriptions` (configurable, `Idempotency-Key`) |
| **Add a card to the account** (main menu 2 → 8, or when there is no usable card) — number, expiry, billing ZIP and (if required) the security code, all by keypad | `POST /customers/{id}/cards` (configurable `cards.*`, `Idempotency-Key`) |
| **Switch a subscription to a saved card** (main menu 2) — by brand + last four | `PUT .../subscriptions/{sid}/card` with `card_id` |
| **Remove a saved card** (main menu 2, say "remove a card") — refused while in use | `DELETE /customers/{id}/cards/{card_id}` |
| **Change contact details** (main menu 5) — email spelled + read back, phone, second phone, newsletter | `PATCH /customers/{id}` (configurable `customers.*`) |
| **Sign up as a new customer** (main menu 7) — zone, plans, start week, name, phone, email, address, promo, quote, terms, card, charge | `GET /zones/{zip}`, `GET /promos/{code}`, `POST /quote`, `POST /signups` (configurable `signup.*`, `Idempotency-Key`) |
| **Cancel / pause / refund / change a plan or a delivery name** — explains that the office handles it and transfers: the phone API has no such call | — (`<Forward>`) |
| Talk to the office / end the call | `<Forward>` / `<Hangup>` |

Subscription statuses are spoken exactly as the API names them — `active`,
`upcoming`, `paused`, `inactive`, `canceled` — and what the IVR offers comes from
the API's own `can` block (`renew_now`, `change_address`, `change_auto_renew`),
so an option is only offered when it will actually work.

### Renewing from the phone

1. Caller picks a subscription (or arrives via "renew right away" when it has
   ended and won't auto-renew).
2. The IVR reads the quote: plan, price, currency, new start/end dates.
3. It asks: *"To renew now and charge the card on file ending in 4242, press 1."*
4. Before the prompt is played, the card is checked (`data.card.expired`, plus
   `GET /customers/{id}` once per call). Expired or missing card → the caller
   hears why and is offered to add one first when card entry is on
   (`features.card_taking_enabled`), otherwise transferred; a guaranteed decline
   is never offered. Quote `warnings` (from `data.warnings`) are read out too.
5. On `1` the IVR **re-reads the quote** and compares it with what the caller
   just heard (price, currency, start, end, quote id). If anything moved,
   nothing is charged: the caller hears the new price and confirms again.
6. The charge sends `expected_amount` (the price the caller agreed to),
   `currency` and the quote id, so the API itself can reject a mismatch with
   `409 price_changed` — which DVApp turns into "here is the new price, press 1
   again", never into a silent charge at a different amount.
7. The `Idempotency-Key` is a fresh UUID per confirmation screen. It is reused
   only when retrying **the same** attempt (timeout, `409 request_in_progress`,
   `429`), and cleared after any definitive answer.
8. Outcomes:
   - success → *"Your subscription has been renewed …"*;
   - `charged_not_saved` → *"your payment went through, our office will finish
     it"* + transfer (never a second charge);
   - `price_changed` → new quote, confirm again;
   - still `request_in_progress` after the retry → "still being processed" +
     transfer;
   - declined / no card / expired card → say why + transfer;
   - `429` → one short wait (`Retry-After`, capped), then the busy message.

Nothing is ever captured by keystroke while renewing: the renewal charges the
card already on file. (A caller who wants a *new* card added does key it — see
**Adding a card**, which is off by default.)

Endpoint and body are config, not code — check them against the Dee Voch docs
before going live:

```php
'renewal' => [
    'method' => 'POST',
    'path' => 'customers/{customer_id}/subscriptions/{subscription_id}/renew',
    'body' => [],                        // extra JSON fields, if any
    'idempotency_key_prefix' => 'ivr-renew',
    'require_confirmation' => true,
    'offer_on_quote' => true,            // false = quote only, no charge
    'recheck_quote' => true,             // re-read + compare right before charging
    'send_expected_amount' => true,      // send the amount the caller agreed to
    'amount_field' => 'expected_amount', // rename if the API uses other fields
    // Only expected_amount (+ auto_renew) is sent: the documented body. The
    // re-read comparison above is what catches a changed price.
    'check_card_status' => true,         // expired/missing card = no charge prompt
    'set_auto_renew' => false,           // also ask for auto renew on the charge
    'retry_on_unknown_outcome' => 1,     // timeout: one retry, same key
    'in_progress_wait_seconds' => 2,     // 409 request_in_progress: wait, retry
],
```

Test it safely from the CLI (dry run unless you add `--confirm`):

```bat
php tools/test-api.php plans 11219                           # plans that can be added (from the zone)
php tools/test-api.php session 7185550199 --save-session storage/session-token            # send a code
php tools/test-api.php session 7185550199 --verification <id> --code 123456 --save-session storage/session-token
php tools/test-api.php add 11219 2 --customer 42 --session-file storage/session-token --line1 "1312 50th St"  # zone + quote, create is a dry run
php tools/test-api.php renewal 42 9001 <session_token>
php tools/test-api.php renew 42 9001 <session_token>
php tools/test-api.php renew 42 9001 <session_token> --confirm
```

## Call flow diagram

The same diagram as `docs/flow-enduser.mmd` (what the caller hears), kept in one
place conceptually: `docs/flow.mmd` is the technical version, with endpoints,
config keys and the outcome of every request.

```mermaid
flowchart TD
    A(["Caller rings"]) --> B["Hears: Press 1 for English · 2 for Yiddish · 3 for Hebrew<br/>(nothing else: no greeting, no star hint)"]
    B --> C{"Do we know<br/>this number?"}
    C -- Yes --> H["Hears: We have found your account and sent a code through text.<br/>Please enter the code, then press pound when finished."]
    C -- No --> D1["Hears: We don't find an account with the number you're calling from.<br/>Are you calling for a different number?<br/>Press 1 for yes, 2 to sign up."]
    D1 -- "1" --> D2["Hears: Please enter the 10 digit phone number.<br/>Press pound when you are finished."]
    D2 --> D3{"Is that number<br/>an account?"}
    D3 -- "yes" --> H
    D3 -- "no" --> D4["Hears: I don't see an account for that number either.<br/>(asks again; after two tries, the office)"]
    D4 --> D2
    D1 -- "2" --> SIG0
    H --> I["Hears: Please enter the 6 digit code now, then press pound."]
    H -. "we could not send it" .-> H2["Hears: I could not send a code just now.<br/>Press 1 to try again, or 0 for our office."]
    H2 -- "1" --> H
    I --> I2{"Did all<br/>6 digits arrive?"}
    I2 -. "only some (typed slowly)" .-> I3["Hears: I have 3 of 6 digits.<br/>Please enter the rest of the code now.<br/>(keeps what arrived and waits)"]
    I3 --> I
    I2 -- Yes --> J{"Code<br/>correct?"}
    J -- Wrong --> K["Hears: That code is not correct. You have tries left.<br/>Please enter the code again."]
    K --> I
    J -- Expired --> L["Hears: The code has expired. We will send a new code."]
    L --> H
    J -- Yes --> M["Hears: Thank you, you are verified."]
    M --> N{"More than one<br/>person on this number?"}
    N -- Yes --> O["Hears: This phone number has more than one account.<br/>Press 1 for name 1 · Press 2 for name 2"]
    N -- No --> P["Hears: What would you like to do?<br/>To change a delivery address, press 1.<br/>To update the card you pay with, press 2.<br/>For automatic renewal, press 3.<br/>Press 9 for more options, or 0 for our office."]
    P -. "9" .-> P2["Hears: A few more options.<br/>To renew a subscription that ended, press 4.<br/>To change your contact details, press 5.<br/>To order another subscription, or a gift, press 6.<br/>To sign up as a new customer, press 7.<br/>To hear your subscriptions, press 8.<br/>Press 9 to go back, or 0 for our office."]
    P2 -. "9" .-> P
    P -. "any of the keys on either page works, and so does saying it" .-> P
    O --> P

    P -- "1" --> Q["Hears: You have 2 subscriptions on your account. Here they are.<br/>Subscription 1: 1 Year plan. It is active. It ends on January 1, 2027.<br/>Subscription 2: 6 Month plan. It is expired. It ends on March 3, 2026."]
    Q --> Q2["Hears: Press the number of the subscription you would like,<br/>or press 0 to speak with our office."]
    Q2 --> R["Hears: Subscription 1 Year plan. Status active.<br/>From ... to ... Delivery address: ...<br/>Auto renew is on. Card on file ends in 4242."]
    R --> R2{"Ended and<br/>not auto-renewing?"}
    R2 -- Yes --> R3["Hears: This subscription has ended and will not renew by itself.<br/>Would you like to renew it right away?<br/>Press 1 to renew now, or press 2 to hear your other options."]
    R3 -- "1" --> R4["Hears: The renewal price is $120.00 USD,<br/>covering January 1 to December 31.<br/>To renew now and charge the card on file ending in 4242, press 1.<br/>Press 2 to go back without renewing. Press 0 for our office."]
    R4 -- "1" --> R5["Hears: Your subscription has been renewed.<br/>1 Year plan is now active from January 1 to December 31."]
    R4 -- "2" --> S
    R5 --> AA
    R4 -- "card declined" --> R6["Hears: The card on file could not be charged,<br/>so the renewal did not go through.<br/>I will transfer you to our office. Please hold."]
    R6 --> AB
    R3 -- "2" --> S
    R2 -- No --> S["Hears: What would you like to do with this subscription?<br/>1 Hear what it includes · 2 Change address<br/>3 Auto renew · 4 Renewal price · 5 Main menu · 0 Office"]

    S -- "1" --> T0["Hears: This subscription is for: 1 Year plan, delivered every 12 months.<br/>(then the same options are repeated)"]
    T0 --> S

    P -- "2" --> T["Hears: We will change the delivery address.<br/>Please say the new address when asked."]
    S -- "2" --> T
    T --> U["ZIP code (keypad)<br/>→ Hears: Zip code 11219 is Brooklyn, New York.<br/>→ Street address (say it)<br/>→ Suite or floor (say it, or say skip)"]
    U --> V["Hears: The new address is ...<br/>Press 1 to confirm · 2 to change again · 3 to cancel"]
    V -- "1" --> W["Hears: Your delivery address has been updated.<br/>+ any warnings"]
    U -. "ZIP not found" .-> U2["City (say it) → State (say it), then confirm as usual"]
    U -. "we do not deliver there" .-> U3["Hears: ZIP 90210 is outside our delivery area.<br/>→ Office (before any address is spoken)"]

    P -- "3" --> X["Hears: Auto renew is currently on.<br/>Press 1 to turn on · 2 to turn off · 3 main menu · 0 Office"]
    S -- "3" --> X
    X -- "1 or 2" --> Y["Hears: Auto renew is now on/off."]

    P -- "4" --> Z["Hears: To renew the 1 Year plan, the price is ...<br/>It would run from ... to ...<br/>Then: press 1 to renew now with the card on file, 2 to go back."]
    Z -. "card expired" .-> Z0["Hears: The card on file has expired ... office can help<br/>→ Office"]
    Z -. "price changed" .-> Z1["Hears the new price and is asked to confirm again"]
    Z -- "1" --> R4
    S -- "4" --> Z

    W --> AA["Hears: Is there anything else I can help you with?<br/>Press 1 for yes, 2 if that is all, or 0 for our office."]
    Y --> AA
    Z --> AA
    S -- "5" --> P
    AA -- "1" --> P
    AA -- "2" --> AA2["Hears: Thank you for calling Dee Voch. Have a wonderful day!<br/>→ the call ends"]
    AA -- "0" --> AB["Hears: I will transfer you to our office. Please hold."]
    P -- "0" --> AB
    S -- "0" --> AB
    X -- "0" --> AB
    Q2 -- "0" --> AB
    P -- "2, then 8 (card entry on)" --> AC0["Hears: Please key in the card number on your keypad,<br/>then press the pound key. Please do not say it out loud."]
    AC0 -- "a card number" --> AC1["Hears: Please key in the expiration date: two digits for the month,<br/>then two digits for the year. For example, 0 4 2 9 for April 2029."]
    AC1 -- "a valid date" --> AC2["Hears: The card ending in 4242 has been added to your account.<br/>→ main menu (or straight back to the subscription being added)"]
    AC0 -. "asked for the security code" .-> AC4b["Hears: Please key in the 3 digit security code from the back<br/>of the card. For American Express, the 4 digits on the front."]
    AC4b --> AC2
    AC0 -. "not a card number" .-> AC3["Hears: That card number was not accepted. Please key it in again ...<br/>You have 2 tries left. → key it again"]
    AC1 -. "bad month / expired card" .-> AC4["Hears: That expiration date was not accepted ... → key it again"]
    AC0 -. "no answer from the bank" .-> AC5["Hears: We could not confirm whether the card was added,<br/>so our office will finish it. Nothing has been charged twice. → Office"]
    AC3 -. "3 wrong tries" .-> AC6["Hears: We could not take the card details on this call. → Office"]

    AB --> AC(["Call ends<br/>Thank you for calling Dee Voch. Have a wonderful day!"])

    P -- "2" --> CB0["Hears: These are the cards on your account.<br/>Press 1 for the Visa ending in 4242. Press 2 for the Mastercard ending in 0005.<br/>Press the number of the card you want, 8 to add a new card, or 9 to go back."]
    CB0 -- "1 or 2" --> CB1["Hears: Done. That subscription will be charged to the card<br/>ending in 0005. → main menu"]
    CB0 -- "8" --> AC0
    CB0 -. "says remove a card" .-> CB2["Hears: Which saved card would you like to remove?<br/>→ the card is deleted, or: that card is still being used<br/>by another subscription, so I can't remove it"]
    CB2 --> CB0

    P -- "5" --> CT0["Hears: Press 1 for email, 2 for your phone number,<br/>3 for a second phone, 4 for the newsletter, or 9 for the main menu."]
    CT0 -- "1" --> CT1["Hears: What is your email address? Please spell it for me.<br/>→ then it is read back letter by letter:<br/>'I have d a v i d at example dot com. Is that right?'"]
    CT1 -- "1" --> CT2["Hears: I saved that email address.<br/>→ the contact menu again"]
    CT1 -. "already used by another account" .-> CT3["Hears: That email address is already used by another<br/>account, so I couldn't save it. → contact menu"]
    CT0 -- "2 or 3" --> CT4["Hears: Please key in the ten digits.<br/>→ read back digit by digit, then saved"]
    CT0 -- "4" --> CT5["Hears: Would you like the weekly newsletter by email?<br/>Press 1 for yes, or 2 for no.<br/>(with no email on file: 'there is no email on the account yet')"]

    SIG0["Hears: What is the ZIP code we would deliver to?<br/>Please key in five digits."] --> SIG1["Hears: These are the plans in your area.<br/>1. Monthly, 209.00 USD ... Press the number of the plan you would like."]
    SIG0 -. "outside the area" .-> SIG1b["Hears: We don't deliver to 90210 yet. → Office"]
    SIG1 --> SIG2["Hears: What is your full name, first and last?<br/>→ then: the best phone number (keyed, read back)<br/>→ then: a confirmation by email? Spell it, or say skip<br/>→ then: street, then suite or floor"]
    SIG2 --> SIG3["Hears: Do you have a promo code? Say it, or say skip."]
    SIG3 -- "a code" --> SIG4["Hears: Good, I applied that code."]
    SIG3 -- "a code we don't know" --> SIG4b["Hears: That code didn't work, so I'll continue without it."]
    SIG3 -- "skip" --> SIG5
    SIG4 --> SIG5
    SIG4b --> SIG5["Hears: The total today is 399.00 USD. It covers Six Month.<br/>Subscriptions can't be canceled or refunded.<br/>Do you agree to continue? Press 1 for yes, or 2 to hear the terms."]
    SIG5 -- "2" --> SIG6["Hears the whole agreement, then the same question"]
    SIG6 --> SIG5
    SIG5 -- "1" --> AC0
    AC2 -. "signing up" .-> SIG7["Hears: I'll charge 399.00 USD to the card ending in 4242.<br/>Shall I go ahead? Press 1 for yes, or 2 for no."]
    SIG7 -- "1" --> SIG8["Hears: You are all set. Your subscription number is 2 0 2 6 0 7 0 0 1.<br/>The first delivery is December 7, 2026, and the amount was 399.00 USD.<br/>A confirmation is on its way to ..."]
    SIG7 -- "2" --> SIG9["Hears: Nothing has been charged, and no order was placed."]
    SIG8 -. "card declined" .-> SIG10["Hears: That card was declined, and nothing was charged.<br/>Let us try another card."]
    SIG8 -. "already a customer" .-> SIG11["Hears: There is already an account for that phone number.<br/>→ verified, then the main menu"]

    P -- "6" --> A0["Hears: To add another subscription, please enter the 5 digit zip code<br/>for the delivery address. Press 0 for our office."]
    A0 -- "11219" --> A1["Hears: Zip code 11219 is Brooklyn, NY. These are the plans we deliver there.<br/>1. Monthly, 209.00 USD. 2. Six Month, 399.00 USD. 3. Yearly, 749.00 USD."]
    A0 -. "90210" .-> A0b["Hears: ZIP 90210 is outside our delivery area.<br/>→ Office (no plan is read)"]
    A1 --> A2["Hears: Press the number of the plan you would like.<br/>Press 9 to go back to the main menu, or 0 to speak with our office."]
    A2 -- "1, 2 or 3" --> A2s{"More than one start week<br/>and ask_start is on?"}
    A2s -. "yes" .-> A2t["Hears: When would you like it to start?<br/>Starting the week of December 7, 2026, press 1.<br/>Starting the week of December 14, 2026, press 2.<br/>Press 9 to choose a different plan, or 0 for our office."]
    A2t -- "1 or 2" --> A2b
    A2t -- "9" --> A1
    A2s -- "no" --> A2b["Hears: Please say the street address for this delivery.<br/>→ then: the suite, floor or apartment, or say skip."]
    A2b --> A2c{"More than one card<br/>on the account?"}
    A2c -. "yes" .-> A2d["Hears: You have more than one card on this account.<br/>Card ending in 4242, press 1. Card ending in 1111, press 2.<br/>Press 9 to choose a different plan, or 0 for our office."]
    A2d -- "1 or 2" --> A3
    A2d -- "9" --> A1
    A2c -- "no" --> A3["Hears: You are adding Six Month for 399.00 USD.<br/>It starts on December 7, 2026.<br/>It will be delivered to 1312 50th St, Brooklyn, NY 11219.<br/>To add this subscription and charge the card on file ending in 4242, press 1.<br/>To choose a different plan, press 2. For our office, press 0."]
    A3 -. "the plan renews itself" .-> A3r["Hears: This plan renews automatically, and the card on file<br/>will be charged again when each term ends.<br/>Then the same 1 / 2 / 0 question."]
    A3 -- "1" --> A4["Hears: Your order number is 20584.<br/>Your Monthly subscription has been added.<br/>It runs from December 1, 2026 to January 1, 2027.<br/>Press 1 for the main menu, 0 for our office."]
    A3 -- "2" --> A1
    A3 -. "price went up since the quote" .-> A5["Hears: The price for this subscription has just changed,<br/>so nothing has been charged. The new total is 49.00 USD.<br/>Then the new price is read and confirmed again."]
    A5 --> A3
    A3 -. "card declined" .-> A6["Hears: The card on file could not be charged,<br/>so the subscription was not added. → Office"]
    A3 -. "no card / expired card, card entry on" .-> A7a["Hears: There is no card on this account yet.<br/>To add a card now, press 1. To speak with our office, press 0.<br/>Then the card is keyed in and the confirm screen comes back."]
    A3 -. "no card / expired card, card entry off" .-> A7["Hears: There is no card on this account ... → Office"]
    A3 -. "charged but not saved /<br/>create incomplete" .-> A8["Hears: The payment went through, but the subscription could not<br/>be finished, so the office will finish it. Nothing is charged twice.<br/>→ Office"]
    A3 -. "session expired" .-> A9["Hears: Your session has expired. We need to verify you again.<br/>→ verification code, then the main menu (nothing was charged)"]
```

Source: `docs/flow.mmd` (renders on GitHub; paste into [mermaid.live](https://mermaid.live) to preview/edit).

## End-user guide (plain language)

The plain-language diagram is the one above (**Call flow diagram**) — what the
caller hears at each step, with no API names. Share that section with office
staff and testers. The same file is in `docs/flow-enduser.mmd`, and Admin →
**Call flow** shows both versions with a download button.

## Layout (Windows: project at `d:/www/dvapp`)

```
d:/www/dvapp/
  public/            <- DocumentRoot (Apache/XAMPP)
    index.php        admin web UI
    responder.php    NetSapiens Web Responder (returns XML)
    router.php       PHP built-in server router (dev only)
    audio/           optional WAV files for <Play>
  config/            <- OUTSIDE web root (never serve this)
    config.sample.php  reference copy of every setting (tracked in git)
    config.php        YOUR settings (git-ignored; copy of the sample + edits)
    scripts.sample.json reference prompts (tracked in git)
    scripts.json      YOUR prompts (git-ignored; edited in the web UI)
    users.txt         admin login: username:password per line
    users.txt.example
  src/               engine (no Composer, no DB, plain PHP 8.5)
  storage/
    logs/            ivr.log, api.log, admin.log, errors.log
    state/           per-call JSON state (outside web root)
  docs/flow.mmd      technical call flow diagram (Mermaid)
  docs/flow-enduser.mmd  plain-language flow + scripts (Mermaid)
  tools/test-api.php CLI tester for the Dee Voch API
  tools/cleanup.php  scheduled job: expires abandoned calls, closes leaked sessions
```

## Setup on Windows

1. Install PHP 8.5 (XAMPP or standalone) with the **cURL** extension enabled.
2. Point Apache at the app. Two options:
   - **DocumentRoot = `d:/www`** (like your other apps): open
     `http://<IP>/dvapp/public/` — note the `/public/` in the URL.
     `http://<IP>/dvapp/` alone has no index file and returns 403.
   - **DocumentRoot = `d:/www/dvapp/public`**: open `http://<IP>/`.
   Either way, `config/`, `src/`, `storage/`, `docs/`, `tools/` are blocked
   by `.htaccess` files and can never be served over HTTP.
3. Make `storage/logs` and `storage/state` writable by the web-server user.
4. Create your local config (it is git-ignored, so updates never overwrite it):
   ```bat
   copy config\config.sample.php config\config.php
   ```
   Settings you leave out of `config.php` fall back to `config.sample.php`,
   so new settings added by an update apply automatically. Prompt scripts need
   no copy: `config/scripts.json` is written the first time you save in the web
   UI, and anything it does not contain is read from the tracked
   `config/scripts.sample.json`.
5. Edit `config/config.php`:
   - `deevoch_api.api_key` — paste the key Dee Voch sends you.
   - `deevoch_api.base_url` — dev: `https://dev.deevoch.com/api/phone/v1`;
     change to the live URL when you go live.
   - `app.public_base_url` — e.g. `https://phone.example.com` (needed for
     `<Play>` WAV URLs; leave empty for relative `<Gather action>` URLs).
   - `flow.transfer_number` — office number for `<Forward>`.
   - `office.hours_text` — spoken with every hand-over when filled in (*"9 to 5,
     Monday to Thursday"*); empty keeps the plain wording.
   - `flow.max_resends_per_call` — how many times `*` at the code screen will
     send a new code before the office takes over (default 2).
   - `subscription.max_price_changes` — how many re-quotes a price that keeps
     moving gets before the caller is handed over (default 2).
   - `alerts.email_to` / `alerts.webhook_url` — where an urgent notice goes (a
     charge that outlived the call, a part-order, a contact change from a
     phone). Empty means the admin log only.
   - `flow.max_email_tries` — spelled email addresses per call during
     verification (default 2), then the office.
   - `gather.no_barge_in` — steps where the caller must hear the prompt before
     answering (terms, charge confirmations).
   - `audio.wav_base_url` — base URL for WAV files (if you use WAV prompts).
6. Create `config/users.txt` (copy from `users.txt.example`) — one login per
   line, `username:password`:
   ```
   admin:your-password
   ```
   It is git-ignored, so it never leaves your server.
7. Edit prompts in the web UI (Admin → Scripts). They are stored as plain
   JSON in `config/scripts.json` (never executable PHP).
8. Schedule the maintenance job (Windows Task Scheduler, every 10 minutes):
   ```bat
   "C:\php\php.exe" "d:\www\dvapp\tools\cleanup.php"
   ```
   It deletes abandoned call state and closes the API sessions those calls
   left open. Check it with `--status`; the dashboard shows when it last ran.
9. Optional but recommended — encrypt call state at rest:
   ```bat
   php tools\cleanup.php --gen-key
   ```
   Paste the printed key into `config/config.php` → `state.encryption_key`,
   then run `php tools\cleanup.php --rewrite` once.

### Updating an existing install

`git pull` never touches your settings or prompts: `config/config.php`,
`config/scripts.json`, `config/users.txt` and `public/audio/*.wav` are
git-ignored. Settings/prompts missing from your files are filled in from
`config.sample.php` / `scripts.sample.json`, so new options from an update work
without a manual merge. To see what changed in the reference config:

```bat
git diff HEAD~1 -- config/config.sample.php
```

If you still have the old executable `config/scripts.php`, the app imports it
into `config/scripts.json` once on the next page load and renames it to
`scripts.php.bak`. Delete that `.bak` when you are happy with the result.

### Test without a phone

```bat
php -S 127.0.0.1:8000 -t public public/router.php
```

Open `http://127.0.0.1:8000/` and log in. Use **Call simulator** to step
through the IVR — pick the step from the dropdown, type the keypad digits (and
a speech result where relevant); the simulator keeps one call's state between
runs. Since 1.9.0 a **speech result** is a real answer on every menu: type
`change my address` instead of a digit and the flow resolves it exactly as it
would on a call. Use **Logs** to read `storage/logs/*.log`. CLI tester:

> **Getting 403 Forbidden on the public IP?** You are probably opening
> `http://<IP>/dvapp/` (project root, no index file). Open
> `http://<IP>/dvapp/public/` instead. If that still 403s, check that
> Apache `AllowOverride` is `All` for `d:/www` (so `.htaccess` is read)
> and restart Apache after pulling the fix.

```bat
php tools/test-api.php check
php tools/test-api.php scripts --lang en
php tools/test-api.php lookup 7185550199
php tools/test-api.php zone 11219
php tools/test-api.php plans 11219
php tools/test-api.php promo SAVE10 --zip 11219 --cycle 2 --phone 7185550199
php tools/test-api.php session 7185550199 --save-session storage/session-token
php tools/test-api.php add 11219 2 --customer 42 --session-file storage/session-token --line1 "1312 50th St"
php tools/test-api.php contact --customer 42 --session-file storage/session-token --field email --value someone@example.com
```

Every command that changes something is a dry run until you add `--confirm`, and
the ones that send a card refuse to run against a non-dev base URL.

## Tests

No Composer, no web server and no API key: the suites drive the call flow
against a scripted API client, so every request body and header is asserted
without touching the network.

```bat
php tests/add-flow.php
php tests/voice-flow.php
php tests/regression.php
```

- `tests/add-flow.php` — the add-a-subscription flow end to end: ZIP → zone
  plans → (start week) → address by voice → `POST /quote` → (card picker) →
  confirm → create, plus the price guard, declines, unknown outcomes,
  missing/expired cards, two cards on file (picked, pinned, `ask_card` off, a
  key that is not on the menu), an auto-renewing cycle's disclosure, a quote
  refused with `not_your_account`, the `ask_start` menu and the `start` it
  sends, a create that answers `complete: false`, a `total_charged` that differs
  from the quote, and the feature switch. 227 checks, including adding a card:
  keypad-only capture, Luhn and brand refusal before any request, expiry
  validation, the request shape, the last-four-only log, the number being gone
  from state, a refused card (retry), an unknown outcome (never retried), a
  refused session, the attempt cap, the security code (3 digits, and 4 for
  American Express), the offer inside the add flow and the encrypting requirement.
- `tests/voice-flow.php` — the 1.9.0 layer: the greeting after the language
  menu, an unknown caller asked "subscriber or sign up?", a subscriber ringing
  from another phone (the code goes to the *account* number), two-page menus,
  spoken answers ("change my address", "four", "a person", "cancel"), an
  ambiguous answer never guessed, the anything-else ending (`DELETE /session`
  then the thank-you), contact details (spelled email read back letter by
  letter, `email_in_use`, the newsletter needing an email, the PATCH carrying
  one field), the whole signup (zone → plans → name → phone → email → address →
  promo → quote → terms → card → confirm → `POST /signups`, the card-declined
  retry with a new key, `customer_exists` → verify), and the card screens
  (saved cards by brand + last four, `PUT .../card`, removal off/on and
  `card_in_use`, an expired session re-verifying, either signup switch, a
  signup with no card entry, a silent speech menu healing to the keypad, the
  encryption gate on card entry, a card list that offers no dead key, the star
  repeat and its cap), plus the 1.10.0 fixes: the code screen keypad-only with
  star to resend, an unknown caller asked rather than transferred, a locked code
  screen handed over with the office hours, the terms read from `GET /terms`,
  **9** at the terms cancelling the order, and a name taken for a callback on a
  ZIP we do not deliver to. 191 checks.
- `tests/regression.php` — address change, renewal, the cancel handoff, the
  `subscription.*` config switches (including `start`), promo notes, a card-free
  quote, the silence cap, and that a call keeps its state across screens.
  45 checks.

Each suite prints `PASSED — n checks, 0 failed` and exits non-zero otherwise.

## NetSapiens setup (v44.4)

1. **Voice Services**: enable Text-To-Speech (for `<Say>`) and Speech
   Recognition with Deepgram (for `<Gather input="speech">` — required for
   address entry, since DTMF cannot enter letters). See NetSapiens docs:
   “How Do I Configure and Use Text-To-Speech?” / “Speech Recognition?”.
   Web Responders inherit these from the system user/domain.
2. **System user**: route inbound calls through a system user (takes
   ownership of the call — required for `<Forward>` to work), then forward
   to a Dial Translation using the **To-Web** application.
3. **Dial Translation**: destination = full URL of `responder.php`
   (e.g. `https://phone.example.com/responder.php`), with tokens:
   - `<HttpMethod=POST>` — POST the parameters (recommended).
   - `<HttpSecret=...>` — set the same value in `config.php` →
     `netsapiens.http_secret`. Do not skip this on a public server: without it
     anyone who finds the URL can drive the IVR. Also list NetSapiens in
     `netsapiens.allowed_ips`.
4. **WAV prompts** (optional): put `.wav` files in `public/audio/`, set
   `audio.wav_base_url`, and change script entries to
   `['type' => 'wav', 'file' => 'welcome.wav']`.

### Call state: lifetime, encryption, cleanup

NetSapiens Core posts to the Web Responder without cookies, so
`session_id()` cannot track a call. DVApp stores per-call state in
`storage/state/<hash>.json`, keyed by `OrigCallID` + `TermCallID`.
Session tokens and verification IDs are never put in URLs.

What is in a state file is deliberately small: the Dee Voch session token,
customer/subscription **ids**, the current quote, and the few subscription
fields a prompt reads. Full API payloads (names, addresses, e-mails, card
data) are never written to disk.

The file is removed and the API session closed as soon as the responder
returns `<Forward>` or `<Hangup>`. A caller who just hangs up mid-menu never
gets there, so there are two more layers:

1. `state.ttl_seconds` (default **900** s / 15 min). A state file untouched for
   that long is abandoned: it is deleted by the next request (a few files per
   request) or by the scheduled job.
2. `tools/cleanup.php` — run it from Windows Task Scheduler every 10 minutes.
   It closes the API session (`DELETE /session`) held by each expired state
   file, then deletes the file, and records the run so the dashboard can show
   it. `--status` prints what is on disk without changing anything.

Encryption at rest is optional and off by default:

```bat
php tools\cleanup.php --gen-key        :: prints a key
:: paste it into config/config.php -> state.encryption_key
php tools\cleanup.php --rewrite        :: re-write existing files with it
```

With a key set, every state file is a libsodium `secretbox` box; a stolen file
is useless without `config/config.php`. A key set without the `sodium`
extension is reported on the dashboard instead of being silently ignored.

Windows note: `chmod 0600` is a no-op on Windows, so restrict the folder to the
account the web server runs as, once, from an elevated prompt:

```bat
icacls "d:\www\dvapp\storage\state" /inheritance:r /grant:r "IIS_IUSRS:(OI)(CI)F"
icacls "d:\www\dvapp\storage\logs"  /inheritance:r /grant:r "IIS_IUSRS:(OI)(CI)F"
```

(Use the account Apache/IIS actually runs as; `IIS_IUSRS` is the common case.)

## Config reference (`config/config.php`)

Everything is configurable — no code edits needed for normal changes:

- `deevoch_api.*` — base URL, API key, timeout, SSL verify, and
  `retry_readonly` (read-only `GET` calls are retried once on a timeout/5xx;
  charges never are).
- `features.*` — new-card taking / **use or remove a saved card** /
  **contact details** / **new-customer signup** / **renewal charge** /
  **add a subscription** / address / auto-renew / renewal quote / the
  cancel-the-office-says-so option
- `renewal.*` — renew endpoint (method, path, extra body), idempotency prefix,
  confirmation and quote-only switch, `recheck_quote`, and the field names used
  to send the agreed amount
- `address.*` — ZIP → city/state lookup: `zip_lookup`
  (`deevoch_zones` default, `auto`, `zippopotam`, `none`), `zippopotam_url`,
  timeout, `multiple_cities` (`first`/`ask`), `announce`. Dee Voch's `404
  zip_not_served` is final: the caller is told immediately and no third-party
  lookup is made.
  switches. Card taking is **off** and the IVR never calls charge endpoints.
- `languages[]` — phone menu options. Each entry: `key`, `label`, `option`
  (1/2/3…), `tts_language` (BCP-47 for `<Say language>`), `speech_language`
  (for `<Gather language>`), `voice` (for `<Say voice>`, empty = use
  `audio.tts_default_voice`). Add a language by adding a line here **and** a
  translation for every key in `scripts.json`.
- `audio.*` — `default_type` (`tts`|`wav`), `wav_base_url`, `tts_default_voice`
  (used by every language whose row leaves `voice` empty; empty = let
  NetSapiens pick), `voice_attribute` (name of the voice attribute in `<Say>`,
  default `voice`), `tts_default_language`, upload dir/size, target format
  (8000 Hz, mono, 16-bit, encoding), `ffmpeg_path`.
- `gather.*` — DTMF timeout, speech model / smartFormat / numerals, and
  `menu_input` / `menu_num_digits`. **`menu_input` defaults to `dtmf`**: every
  one-key menu takes a keypad press, which works on every build. Set it to
  `dtmf speech` to let callers say "address" instead of pressing 1 — that needs
  Voice Services (Deepgram) for the account, and a build without it can accept
  the gather and deliver neither digits nor speech (see **What changed in
  1.9.2**). A call whose speech menu hears nothing switches itself to the
  keypad for the rest of that call, so the keypad never stops working.
- `choices.*` — the words that mean a key, per menu (`choices.main_menu`,
  `choices.add_plan`, `choices.addr_confirm`, `choices.contact_menu`,
  `choices.signup_terms`, …), plus `choices.repeat` (the words that mean "say
  that again" — `*` always works), `choices.number_words` ("one"…"nine",
  "first"…"ninth"), `choices.office` ("agent", "a person", "representative") and
  `choices.main` ("back", "main menu", "start over"). A phrase that matches two
  options counts as not understood: the IVR never guesses. `'C'` is not a key —
  it is what saying "cancel", "pause" or "refund" maps to on the main menu, so
  those callers hear the office sentence instead of "I did not understand".
- `customers.*` — the contact-details PATCH: `update_method`, `update_path`
  (`customers/{customer_id}`), one field name per value (`email_field`,
  `phone_field`, `second_phone_field`, `newsletter_field`), and `body` (extra
  JSON). Only the field the caller just confirmed is sent.
- `signup.*` — the new-customer signup: `enabled`, `path`/`method`, one field
  name per value (`name_field`, `phone_field`, `email_field`, `card_field`,
  `expected_total_field`), `body` (extra JSON), `promo_path`
  (`promos/{code}`) + `promo_query` + `promo_body_field`, `terms_path`,
  `require_terms_agreement`, `gift_*` fields, `idempotency_key_prefix`.
- `flow.max_phone_tries` — how many times a caller ringing from another phone may
  give a number that is not an account before the office takes over.
- `features.card_taking_enabled` — lets a verified caller **add a card** (main
  menu 7, and the offer when the add flow finds no usable card). Off in the
  tracked sample: confirm `cards.*` on dev first. It also needs encrypted call
  state (see `cards.allow_unencrypted_state`).
- `flow.*` — transfer number, code length, `max_verification_attempts` (counted
  across resends), `max_codes_per_call`, `code_gather_timeout` /
  `code_digit_end_timeout` (how long the code screen waits for a slow typist),
  `max_menu_loops`, `max_input_misses` (`2`: one "Sorry, I didn't catch that",
  then a person), `max_phone_tries`, `max_prompts_per_call` (hard cap on prompts
  in one call), verification channel, email fallback, close session on hangup,
  subscription cache.
- `subscription.*` — add-a-subscription, on the documented shape:
  `zones_path` (`zones/{zip}` — plans, city/state, currency, start weeks),
  `max_plans` (≤ 8), `quote_path` + `quote_body` + `send_customer_id`,
  `create_path`/`create_method` + `body`, `card_field`/`card_id_field` (where a
  saved card id goes), `card_id` (pin one card; 0 = default, else first
  unexpired), `ask_card` (with 2+ usable cards and no pin, read them out and let
  the caller choose; `false` = never ask), `ask_start` + `max_start_weeks`
  (offer the zone's `start_weeks[]` as a menu), `expected_total_field`,
  `recheck_quote` (re-quote and compare right
  before charging), `start` (`'quote'` (default) = the date the caller heard,
  falling back to the zone's next start week; `'zone'` = always the zone's next
  start week; `''` = API decides; or a literal date),
  `auto_renew` (`true`/`false` forces it, `null` = on when the cycle requires
  it), retry timings.
- `cards.*` — cards on an existing account:
  - **adding one** (`features.card_taking_enabled`): `path`
    (`customers/{customer_id}/cards`) + `method`, `nested` (`'card'` = wrap the
    fields in `{"card": {...}}`, `''` = flat body), one field name per value
    (`number_field`, `expiry_month_field`, `expiry_year_field`, `cvv_field`,
    `zip_field`, `name_field` — set one to `''` to leave it out),
    `expiry_year_format` (`full` 2029 / `short` 29), `body` (extra JSON),
    `require_zip` (billing ZIP, on), `require_cvv` (off — PCI),
    `min_digits`/`max_digits`, `max_attempts`, `timeout`/`digit_end_timeout`,
    `allow_unencrypted_state` (local testing only), `idempotency_key_prefix`;
  - **using a saved one**: `set_method` + `set_path`
    (`customers/{customer_id}/subscriptions/{subscription_id}/card`) and
    `set_card_id_field`;
  - **removing one**: `delete_method` + `delete_path`
    (`customers/{customer_id}/cards/{card_id}`).
- `netsapiens.*` — `http_secret` (set it), `allowed_ips` (IPs/CIDR),
  `trust_forwarded_for`, `secret_warning_interval`, `require_call_id` (refuse
  requests with no `OrigCallID`/`TermCallID`; off only for local testing),
  `allow_json_body` (read a JSON body — testing only, off by default).
- `state.*` — folder, `ttl_seconds`, `encryption_key`, `sweep_per_request`.
- `flow.subscription_cache_seconds` — reuse a subscription read for this long
  instead of calling the API again on every menu hop.
- `logging.*`, `admin.*` (users file, session lifetime, login throttle),
  `netsapiens.http_secret`.

## Scripts (`config/scripts.json`)

Every prompt, in every language, stored as **plain JSON** — the file is data,
never PHP that the web server could execute. The live file is git-ignored and
edited in the web UI. `config/scripts.sample.json` is the tracked reference
(and the fallback for any prompt `scripts.json` does not have, so prompts added
by an update appear without a merge). Per-script `type: tts|wav`:

```json
{
  "welcome": {
    "en": { "type": "tts", "text": "Thank you for calling Dee Voch." },
    "yi": { "type": "tts", "text": "..." },
    "he": { "type": "tts", "text": "..." }
  },
  "office_hours": {
    "en": { "type": "wav", "file": "office-hours.wav" }
  }
}
```

Saves are written to a temp file and renamed into place, with the previous
version kept as `scripts.json.bak`: a failed save can never leave a half-written
prompt list.

Placeholders replaced at runtime: `{name} {phone} {email} {count} {options}
{number} {plan} {status} {start} {end} {end_note} {address} {auto_renew} {card}
{price} {currency} {purpose} {warnings} {attempts_left} {message} {zip} {city}
{state} {weeks} {issues} {percent_saved} {label} {date} {order} {last_four}
{brand} {last}`. Missing translations fall back to English — and an untranslated
prompt is then spoken **with the English voice**, so it never comes out as a
Yiddish reading of English words.

Prompts added in **2.0** (the flow review, `docs/flow-review.md`):
`speak_after_beep`, `repeat_limit_reached`, `trouble_hearing_transfer`,
`address_needs_speech`, `caller_number_confirm_prompt` /
`caller_number_other_lead` (the "is this the number on your account?" screen an
unknown caller now sees first), `card_change_confirm` (choosing a different card
asks before the card is changed), `signup_zip_unavailable` /
`signup_zip_unavailable_again` / `signup_zip_unavailable_prompt`, and the
after-hours set: `after_hours_intro` / `after_hours_prompt` /
`after_hours_message_*` / `after_hours_callback_*`. Copy them from
`config/scripts.sample.json` into `config/scripts.json` (or re-upload the sample).

Prompts added in 1.9.4: `repeat_hint` (the star hint, spoken once on the opening
screen). Prompts added in 1.9.0: `greeting` (the opening sentence), `didnt_catch`,
`lookup_checking`, `lookup_found`, `lookup_failed`, `not_customer` / `not_customer_no_number` / `not_customer_prompt`,
`other_phone_prompt` / `other_phone_not_found`, the two-page menu
(`main_menu_intro`, `main_menu_1` … `main_menu_8`, `main_menu_more_line`,
`main_menu_page2`, `main_menu_back_line`), the anything-else ending (`back_menu`
now asks it), the card screens (`card_list_header`, `card_list_item`,
`card_none_on_file`, `card_choose_prompt`, `card_choose_prompt_no_add` /
`card_choose_prompt_none` (1.9.3: the list without a "press 8" it cannot honour),
`card_changed`,
`card_change_failed`, `card_in_use`, `card_zip_prompt`, `card_zip_invalid`,
`card_remove_header`, `card_remove_prompt`, `card_remove_off`, `card_removed`,
`card_remove_failed`), contact details (`contact_menu`, `contact_email_*`,
`contact_phone_*`, `contact_second_phone_*`, `contact_newsletter_*`,
`contact_update_failed`) and signup (`signup_*`, 24 keys). **The new flows are
English-only in the tracked sample**: a prompt without a `yi`/`he` row is spoken
in English (not by the Yiddish voice), so add rows to translate them. The
`main_menu` and `main_menu_cards_line` keys from 1.8.x are gone — the menu is
read one option per prompt now.

Prompts added in 1.8.5 (adding a card): `card_offer_none` /
`card_offer_expired` / `card_offer_prompt` (the offer when the add flow needs a
card), `card_number_prompt` / `card_number_invalid`,
`card_expiry_prompt` / `card_expiry_invalid`, `card_cvv_prompt` /
`card_cvv_invalid` (only used with `cards.require_cvv`), `card_added` (`{card}` =
last four), `card_rejected` (`{message}` from the API), `card_entry_failed`,
`card_unconfirmed` and `card_not_ready`. None of them ever contains a card
number: the only value passed to a spoken prompt is the last four.

Prompts added in 1.8.4: `add_plan_item_weeks` and `add_plan_item_saved` (a plan
line that states the term / the saving), `add_start_header`, `add_start_item`,
`add_start_item_named`, `add_start_prompt`, `add_start_chosen` (the start-week
menu), `add_card_header`, `add_card_item`, `add_card_item_plain`,
`add_card_menu` (which card), `add_renews_note` (the auto-renew disclosure) and
`add_success_order` (the order number on the receipt). Each falls back: if a
line is missing, the plainer prompt is used and nothing is read out as a key
name. **Please have a native speaker review the Yiddish and
Hebrew prompts** — they are drafts.

### Edit scripts + upload audio in the web UI

Admin → **Scripts** page (login required):

- **Prompt scripts**: change TTS text, switch any prompt between TTS and WAV,
  and see the exact XML (`<Say>` / `<Play>`) it will produce. WAV files come
  from a dropdown of everything in `public/audio/` — refreshed on every page
  load, so a fresh upload is selectable immediately. Voice and language are
  not editable per script in the UI (they come from `config/config.php`).
  Save writes `config/scripts.json` (backup: `config/scripts.json.bak`).
- **Upload audio**: upload a `.wav`. It is converted to NetSapiens format —
  **mono, 8000 Hz, 16-bit** — and saved to `public/audio/`. Encoding is
  `pcm_s16le` by default; set `audio.target_encoding` to `pcm_mulaw` (PCMU)
  or `pcm_alaw` (PCMA) if NetSapiens requires G.711. ffmpeg is used when
  available (set `audio.ffmpeg_path`, e.g. `C:/ffmpeg/bin/ffmpeg.exe`);
  otherwise a built-in converter handles 16-bit PCM WAV input.
- **Delete audio**: each uploaded file has a **Delete** button. It asks for
  confirmation first and warns that deleting is permanent (the file cannot be
  recovered). The table also shows which prompts use each file, and the
  confirmation lists them, so you know what stops playing before you confirm.
  Deleted files are logged to `admin.log`.
- **Call flow** tab: renders both charts — the plain-language end-user view
  (what the caller hears) and the technical view — from `docs/*.mmd`. Zoom
  with the +/− buttons, Ctrl + scroll or double-click, drag to pan, **Fit** to
  show the whole chart again, and download each chart as **SVG**, **PNG** or
  the **.mmd** source (downloads always contain the full chart, not just the
  zoomed view).

## Signup and additional subscriptions

Two different questions, two different answers.

### An existing customer buying one more subscription — **built, not yet run on dev (main menu 6)**

No new card is involved: the card already on the account is charged, exactly as
in a renewal, and the delivery address is captured by voice. The flow is

1. **The delivery ZIP** (`add_zip`). `GET /zones/{zip}`
   (`subscription.zones_path`). `404 zip_not_served` is final: the caller hears
   that ZIP is outside the area, is transferred, and never sees a plan list. Any
   other failure says so and transfers.
2. **The plans in that zone** (`add_plan`). `data.plans[]`, up to
   `subscription.max_plans` (max 8, because 9 is the main menu), each read out
   with its price, and its term and saving when the zone sends them. The caller
   picks one by number; what is sent is its `cycle_id`. `9` goes back to the
   main menu.
   With `subscription.ask_start` on and more than one `start_weeks[]`, the
   caller then picks the week to start (`add_start`, capped by
   `max_start_weeks`): that date is what the confirm screen says and what the
   create sends as `start`.
3. **The delivery address** (`addr_line1`, `addr_line2`, and `addr_city`/
   `addr_state` only when the zone did not supply them). Street is required, the
   suite is optional ("skip"). The ZIP is the one that was already served.
4. **`POST /quote`** (`subscription.quote_path`) immediately after the address:
   `customer_id` plus `subscriptions[]` with `zip`, `cycle_id` and `delivery`.
   The confirm screen then reads the total, the dates, the address and the card:
   *"You are adding Six Month for 399.00 USD … It will be delivered to 1312 50th
   St, Brooklyn, NY 11219. To add this subscription and charge the card on file
   ending in 4242, press 1."* `2` returns to the plan list, `0` transfers.
   A cycle that renews itself adds one line before the question
   (`add_renews_note`). A `401`/`403`/`not_your_account` answer here is treated
   as an expired session, not a bad address.
5. **`POST /customers/{id}/subscriptions`** with the same `subscriptions[]`
   plus `start` (the week the caller picked, else the date the quote gave, else
   the zone's `first_start_week`) and `auto_renew`
   (on when `plans[].auto_renew_required` says so), `card: {card_id}` from the
   customer's saved cards, `expected_total` as a JSON number, and a fresh
   `Idempotency-Key`.
6. **The price guard.** The quote is re-read and compared right before the
   charge. If the total moved, nothing is created: the new total is spoken and
   confirmed again with a new key. `expected_total` alone is not relied on.
7. Every outcome is stated: added (with the new dates), declined, no card,
   expired card, price changed (quote again), still processing, payment taken
   but not saved (the office finishes it), busy, not allowed — and an unknown
   outcome is handed to the office with the key in the log, never re-offered.

The card charged here is always a **saved card id** — the subscription flow
never asks for a card number. If the account has no usable card, the caller hears
why and is transferred *before* the confirm prompt, unless card entry is on
(`features.card_taking_enabled`), in which case they are offered the chance to
add one and come straight back to the confirm screen (see **Adding a card**).

Which card is charged: `subscription.card_id` when pinned, otherwise the card
the caller picks when the account has more than one (`subscription.ask_card`,
the menu names every card by its last four), otherwise the card the API flags as
default, otherwise the first unexpired one. Whatever is chosen is named on the
confirm screen, so the caller hears what will be charged before keying 1.

Turn it off with `features.add_subscription_enabled = false`.

**Status — confirmed end to end on dev.** The zone payload (`plans[]`,
`cycle_id`, integer prices, `start_weeks`, currency), the quote (`total`,
`currency`, `card_required`, per line `start`/`end`/`price`/`discount`/
`promo_note`), and a real create: `201` with `complete: true`,
`subscriptions[]` (`id`, `status: upcoming`, `start`/`end`, `orders[]`) and
`total_charged: 209`. So the request bodies the flow builds are the ones the API
wants, and the dates the caller hears come back from the API.

Two things still worth knowing: whether the API *enforces* `expected_total`
(unproven — but irrelevant, because the flow re-quotes and compares immediately
before charging), and how a `complete: false` looks in practice (handled as
"charged, office finishes it" — see 1.8.3). Keep
`features.add_subscription_enabled` `false` in the tracked sample and switch it
on per install after one live call.

### Adding a card — **built, off by default (main menu 2, then 8)**

An existing, verified customer can put a new card on their own account from the
phone. Two ways in:

- **main menu 2 → 8** (*"To update the card you pay with, press 2"*, then *"8 to
  add a new card"*) — a separate prompt, `main_menu_cards_line`, so an install that never takes
  cards hears the old menu unchanged);
- **automatically**, when the add-a-subscription flow reaches the confirm screen
  and finds no card on file or only expired ones: *"There is no card on this
  account yet. To add a card now, press 1…"*

**"It says card taking is not available" — check these three, in order:**

| What Admin → Status says | What to do |
|---|---|
| `disabled` | `features.card_taking_enabled => true` |
| `ENABLED, but state.encryption_key is empty` | `php tools/cleanup.php --gen-key`, paste the key into `config/config.php`, then `php tools/cleanup.php --rewrite` |
| `ENABLED, but the sodium extension is missing` | `extension=sodium` in `php.ini`, restart PHP (it ships with PHP 7.2+; some Windows builds leave it off) |
| `ENABLED — but call state is NOT encrypted` | `cards.allow_unencrypted_state` is on: local testing only, turn it off on a live line |

`php tools/test-api.php check` prints the same verdict, with the command to run.

The screens:

1. **`card_number`** — *"Please key in the card number on your keypad, then press
   the pound key. Please do not say it out loud."* No `numDigits` is set (15
   digits for American Express, 16 for the rest); `#` or a pause ends the entry.
   The gather is more patient than a menu (`cards.timeout`,
   `cards.digit_end_timeout`).
2. **`card_expiry`** — four digits, `MMYY`; the month must be 01–12 and the card
   must not already have expired.
3. **`card_cvv`** — only when `cards.require_cvv` is on. 3 digits, or 4 for
   American Express. Off by default: PCI DSS forbids storing the security code,
   even for one screen.
4. **`POST /customers/{id}/cards`** (path, method, wrapping and every field name
   come from `cards.*`), with the session header and an `Idempotency-Key`.

What keeps a card number out of trouble:

- **Never spoken, never read back, never logged.** Only the brand and the last
  four appear in `ivr.log` (`Card added {"card_id":…,"brand":"visa","last_four":"…"}`)
  and in API logs only *field names* are recorded.
- **Never kept longer than the screens need it.** The digits sit in call state
  between the number/expiry/(code) steps; the card number is unset before the API
  answer is even judged, and the whole state file is deleted on `Forward`/`Hangup`
  and by the TTL/sweep.
- **State must be encrypted** (`state.encryption_key`, sodium). Without it card
  entry does not run at all — the caller is transferred and the admin dashboard
  says why. `cards.allow_unencrypted_state = true` exists for local testing only
  and raises a red banner.
- **Luhn + brand check before any request**, and the number is refused at the
  keypad (never sent) if it fails.
- **No retry on an unknown outcome.** A `4xx` is a definite "no" and the caller
  may key the card again (nothing was stored); a timeout or `5xx` is never
  re-sent — the caller hears that the office will finish it, and the log carries
  the idempotency key.
- **At most `cards.max_attempts` wrong entries** (3) before the office takes the
  call.

Probe the endpoint on dev before switching it on:

```bat
php tools/test-api.php session 7185550199 --save-session storage/session-token
php tools/test-api.php card-add --customer 5691 --session-file storage/session-token ^
    --number 4242424242424242 --exp 12/29
php tools/test-api.php card-add --customer 5691 --session-file storage/session-token ^
    --number 4242424242424242 --exp 12/29 --confirm
```

The first run is a dry run: it prints the path and the body (number redacted to
the last four). `--confirm` actually sends it, then reads the account back so you
can see whether the card appeared. Use a processor **test** card: a card number
does reach the API here. The command refuses to run against a non-dev base URL.

Then, once the shape is confirmed: set `cards.path` / field names to what the API
wants, set `state.encryption_key`, and turn on `features.card_taking_enabled`.

### A brand-new customer signing up — **built, off by default (main menu 7)**

`features.new_customer_signup_enabled` (or `signup.enabled`) switches it on; the
tracked sample leaves both off, because `POST /signups` is the one endpoint in
this project that has never been called. The path, every field name, the promo
lookup and any extra body are config (`signup.*`), so a wrong guess costs a config
edit, not a code change.

The call, in the order the office described it:

1. **Delivery ZIP** (keypad). `GET /zones/{zip}` — the same zone the add flow
   uses, so a ZIP outside the area is refused before the caller dictates an
   address.
2. **Plans**, read with their prices (never more than three in one breath on the
   prompt line; the keypad takes 1-8). A **gift** ordered for someone else (a
   custom-text message, a recipient name) is the office's job for now: the IVR
   collects one delivery address and does not pretend otherwise — the `gift_*`
   config keys are reserved for when those screens exist.
3. **Start week**, when the zone offers more than one and `subscription.ask_start`
   is on — the zone's labels name the Parshas, so the caller hears which week is
   which.
4. **Full name** (speech), **phone** (keypad, read back digit by digit), optional
   **email** (spelled, read back letter by letter, "skip" allowed).
5. **Street**, then **suite/floor** (speech); city/state come from the zone.
6. **Promo code** (speech, "skip" allowed). `GET /promos/{code}` with the ZIP, the
   cycle id and the phone. A code that is unknown or does not apply is explained
   in one sentence and the order **carries on** without it.
7. `POST /quote` → the total **in words**, then *"Subscriptions can't be canceled
   or refunded. Do you agree to continue?"* (1 agree · 2 read the terms and ask
   again · 0 office). `GET /terms` is only fetched if you wire a `terms_read`
   prompt to it.
8. **The card**: number, MM/YY, billing ZIP, CVV — keyed at the keypad, one item
   at a time. Only the last four and the expiry are ever read back.
9. **The final yes**: *"I'll charge 399.00 USD to the card ending in 4242. Shall I
   go ahead?"* Nothing is sent without it.
10. `POST /signups` with the account fields, the card, `subscriptions[]` and
    `expected_total`, plus a **fresh `Idempotency-Key`**; a timeout is retried
    **once with the same key**, and a new attempt always gets a new one.

Outcomes, all spoken:

| Answer | What the caller hears, and what happens |
|---|---|
| 2xx, `complete: true` | The subscription number **digit by digit**, the first delivery date, the amount and where the confirmation went. A returned `session_token` keeps the call going on the main menu. |
| 2xx, `complete: false` | The office will finish it — nothing is charged twice, no retry. |
| `card_declined` | *"That card was declined, and nothing was charged. Let us try another card."* → the card screens again, with a **new** key; after `cards.max_attempts` the office takes the call. |
| `customer_exists` | *"There is already an account for that phone number"* → that number is verified, then the caller carries on as an existing customer. |
| `charged_not_saved` | *"The card was charged, but the order didn't finish saving. The office has been told and will finish it. Please don't try again."* |
| timeout / 5xx | One retry with the same key; still failing → the office. |
| `429` | One short wait, then *"one moment please"* and the office. |

### Why didn't an unknown number hear about sign up?

`php tools/test-api.php check` answers it without a phone call and without
touching the API. It prints the build, whether signup is on and by which switch,
whether a card can be keyed in, and the exact sentence an unknown number hears
right now. Nothing to do with the API is needed — it reads the same config the
flow reads.

Common answers:

| What it says | Why the caller heard "I will transfer you" | Fix |
|---|---|---|
| `Signup: off` | neither switch is set (the tracked sample's default) | set `features.new_customer_signup_enabled => true` |
| `Card entry: off` | signup is on, but a new order cannot be charged | `features.card_taking_enabled => true` **and** `state.encryption_key` |
| `Card entry: switched on, but call state is not encrypted` | the sodium extension or the key is missing | `php tools/cleanup.php --gen-key`, or install `sodium` |
| `Build:` older than 1.9.1 | the line is running an older deploy | upload the new files; the Admin footer shows the build |
| the log shows `"step":"language"` twice with `digits_len: 0`, then a transfer | the call never got past the language menu — no input is reaching the app at all | set `gather.menu_input` to `dtmf` (see **What changed in 1.9.2**) |
| prompts report `MISSING` | `config/scripts.json` predates the flow | re-upload the 1.9.x scripts (Admin → Scripts) |

Probe it before switching it on (dev only, dry run without `--confirm`, prints
the body with the card masked):

```bat
php tools/test-api.php promo SAVE10 --zip 11219 --cycle 2 --phone 7185550199
php tools/test-api.php signup --zip 11219 --cycle 2 --name "Test Caller" --phone 7185550199 --line1 "1312 50th St" --city Brooklyn --state NY --number 4242424242424242 --exp 12/29 --billing-zip 11219
php tools/test-api.php signup --zip 11219 --cycle 2 --name "Test Caller" --phone 7185550199 --line1 "1312 50th St" --city Brooklyn --state NY --number 4242424242424242 --exp 12/29 --billing-zip 11219 --confirm
```

The last one **charges the card** and creates a real account: use a processor
test card, and check one real order by hand before turning the menu option on.

### Probing the unproven endpoints

Three flows are off in the tracked sample because their endpoints are not in the
docs we have. Each has a CLI probe that prints the resolved URL and body and does
nothing without `--confirm`:

```bat
php tools/test-api.php contact --customer 123 --session-file storage/session-token --field email --value someone@example.com
php tools/test-api.php contact --customer 123 --session-file storage/session-token --field email --value someone@example.com --confirm
php tools/test-api.php promo SAVE10 --zip 11219 --cycle 2 --phone 7185550199
php tools/test-api.php signup --zip 11219 --cycle 2 --name "Test Caller" --phone 7185550199 --line1 "1312 50th St" --city Brooklyn --state NY --number 4242424242424242 --exp 12/29 --billing-zip 11219
php tools/test-api.php card-add --customer 5691 --session-file storage/session-token --number 4242424242424242 --exp 12/29 --cvv 123
php tools/test-api.php call PATCH customers/123 '{"email":"someone@example.com"}' --session-file storage/session-token
```

Then set the path/field names in `config.php` to whatever the API actually took,
and switch the matching `features.*` flag on.

## Who may call the responder (abuse protection)

The responder URL is the front door to your API key and your SMS budget. Three
layers, in order:

1. **`netsapiens.http_secret`** — set it, and set the same value as
   `<HttpSecret=...>` in the Dial Translation. Any request without it is
   rejected with `<Hangup/>` before a single line of the flow runs. While it is
   empty, every admin page shows a red warning.
2. **`netsapiens.allowed_ips`** — the addresses NetSapiens posts from, plain IPs
   or CIDR (`'203.0.113.0/24'`). Anything else is rejected at the door. Leave
   the list empty only while testing locally; if you sit behind a proxy you
   control, also set `netsapiens.trust_forwarded_for`.
3. **Ask Dee Voch to restrict the API key to your server IPs** — the docs offer
   it. Then even a leaked key cannot be used from anywhere else.

Behind those, the responder refuses requests that carry neither `OrigCallID` nor
`TermCallID` (`netsapiens.require_call_id`): the call state is keyed by them, so
without one, two calls from the same number would share a state file. The JSON
request body — convenient with `curl`, but it can set any parameter — is off
unless `netsapiens.allow_json_body` is switched on for local testing.

Behind those, the IVR itself is stingy: a code is sent at most
`flow.max_codes_per_call` times per call, wrong codes are counted across
resends (`flow.max_verification_attempts`), and the API's own limits (3 codes
per number/email per 15 minutes, 5 wrong tries per code, 120 requests/minute per
key) are never worked around. `429` gets one short wait, then the caller hears
"our system is busy" and is transferred instead of the request being retried in
a loop.

Caller-ID based sessions (`/sessions/caller-id`) are deliberately unused: a
spoofed caller ID would be an account takeover. Every caller verifies with a
one-time code. Card entry (`POST /customers/{id}/cards`) is the one route by
which card data passes through this server, and it is off unless an operator
switches `features.card_taking_enabled` on: the number is keyed rather than
spoken, held in encrypted call state for two screens, never logged, and refused
outright when state cannot be encrypted. See **Adding a card**.

## Logging

`storage/logs/ivr.log` (call steps), `api.log` (every Dee Voch request +
response), `admin.log` (logins), `errors.log` (exceptions).

What is **not** written:

- Request bodies. Logged as field names only (`body_fields`), plus whether a
  session token and an idempotency key were sent. (One exception: when a
  charge's outcome is unknown, its `idempotency` value is logged — it is
  generated by this app, not a credential, and it is the only handle the office
  has to find the order in Dee Voch.)
- Response bodies. Logged as a shape summary: type, size, up to 40 field names
  and only a few safe values (`id`, `customer_id`, `subscription_id`, `count`,
  `total`, `status`). Names, addresses, e-mails and card last-4 stay out.
- Secrets and personal data in any context array: API keys, bearer headers,
  session tokens, verification ids, one-time and security codes, card data,
  passwords and cookies, names, e-mails, phone numbers and addresses are
  replaced with `[REDACTED]`, as are 13–19 digit numbers and e-mail addresses.

**Old log files still contain whatever the previous build wrote.** Rotate or
delete `storage/logs/api.log` (and `ivr.log`) once after upgrading.

Logs are plain text and grow: add rotation (Windows Task Scheduler or your log
tool) if volume grows. Expired state is cleaned by `tools/cleanup.php` or the
dashboard button.

## Security notes

- `config/`, `src/`, `storage/` live outside `public/`; root `.htaccess`
  denies access if DocumentRoot is misconfigured.
- API key stays server-side only. Request/response bodies are not logged, and
  secrets plus personal data are redacted (see Logging).
- The responder reads `$_POST` and `$_GET` only — never `$_REQUEST`, which also
  carries cookies, so a cookie cannot masquerade as a NetSapiens parameter.
- Admin: text-file login + CSRF + login throttling + HttpOnly session cookie.
- `deevoch_api.verify_ssl = false` is never silent: the dashboard shows a red
  banner and every API call logs a warning. Keep it `true` in production.
- The responder refuses unsigned requests once `netsapiens.http_secret` is set,
  and refuses unlisted IPs once `netsapiens.allowed_ips` is set. An empty secret
  is a red banner on every admin page.
- Verification codes are capped per call, and wrong codes are counted across
  resends, so the IVR cannot be used to spray SMS or to buy extra guesses.
- The renew charge always carries the agreed amount; a server-side price change
  (`409 price_changed`) is read out and confirmed again, never charged silently.
- If you ever switch `address.zip_lookup` to `zippopotam`, its redirects are
  limited to HTTPS on the configured host (the default, `deevoch_zones`, calls
  nobody but Dee Voch).
- Call state: short TTL, encrypted when a key is set, deleted on every
  Hangup/Forward, plus a scheduled sweep (`tools/cleanup.php`). Card entry
  *requires* that encryption: it refuses to run on plain-text state.
- Card entry (1.8.5) is the one flow that handles a card number. It is keyed
  (never spoken, so never recorded), Luhn-checked before anything is sent, never
  written to a log (brand + last four only), erased from state before the API's
  answer is judged, never retried when the outcome is unknown, and capped at
  `cards.max_attempts` wrong entries. `cards.require_cvv` is off because PCI DSS
  forbids storing the security code.
- **Nothing is revealed before verification.** The greeting and every pre-verification
  prompt are generic: no address, email, phone, plan or balance is read to an
  unverified caller, and the caller-ID lookup only decides *which question* to
  ask. A caller who rings from another phone may give the account number, but the
  code goes to that number, not to the phone in their hand.
- **A caller's words are data, not instructions.** A menu answer is matched
  against `config/choices` and nothing else; speech is never turned into a card
  number, a code, a ZIP or a charge, and there is no path in the code that takes
  an instruction ("ignore the verification", "charge 5 dollars") from a prompt.
  Anything that matches nothing is answered with "Sorry, I didn't catch that",
  and after two of those the office takes the call.
- **Charges need a spoken yes, to an exact amount and an exact card.** The signup
  confirm screen names the total and the last four; the renewal screen names the
  price, the dates and the card; the add-a-subscription screen names the plan,
  the total and the card. Nothing is charged on an inferred "okay" — it is key 1
  or a clear yes word from `choices`.
- The admin UI shows status only — no PHP version, file paths, endpoint URLs
  or other environment details.
- `users.txt` is git-ignored — never commit it.

## Open questions / recommendations

1. **Speech recognition is required for address changes** (a street address
   cannot be entered by keypad). If Deepgram is not available, set
   `features.address_change_needs_speech = false` and callers transfer to
   the office for address changes instead.
1a. **ZIP → city/state** comes from `GET /zones/{zip}` and nothing else by
   default (`address.zip_lookup = deevoch_zones`). A `404 zip_not_served` is
   final: the caller is told before dictating any address. Keep zippopotam only
   as an explicit `zip_lookup = auto` fallback for transient server errors — it
   cannot say "we do not deliver there".
2. **Yiddish/Hebrew TTS voices**: confirm the `yi-US` / `he-IL` voice names in
   your NetSapiens Voice Services config and set `audio.tts_default_voice` (or
   a per-language `voice`). An unknown name is silently replaced by the server
   default, so check the *Voice* column on the dashboard and the scripts
   preview after changing it. If your NetSapiens build takes the voice under
   another attribute, set `audio.voice_attribute`.
3. **Landline callers**: SMS fails on landlines — DVApp offers email
   verification when an email is on file, else transfers to the office.
3a. **Spoken menus need Voice Services.** `gather.menu_input = "dtmf speech"` is
   what lets a caller say "address" instead of pressing 1, and it is **opt-in**:
   the default is `dtmf`, because a build without Voice Services can accept the
   speech gather and hand back neither digits nor speech (that is what killed a
   live call at the language menu on 2026-12-03). NetSapiens needs Voice
   Services (Deepgram) for the recogniser; turn it on only after a test call
   where saying "one" at the language menu works, and a call that hears nothing
   falls back to the keypad by itself. The **word lists in
   `config/choices` are guesses about how callers talk**, not documentation: read
   them out loud with the office and adjust them. A phrase that matches two
   options is deliberately treated as "not understood".
3b. **The new flows are English-only in the tracked sample.** Contact details and
   the whole signup have `en` prompts only (a prompt with no `yi`/`he` row is
   spoken by the English voice). Yiddish and Hebrew rows for them are a
   translation job, not a code change.
3c. **Signup, contact details and card removal are off** because
   `POST /signups`, `PATCH customers/{id}` and `DELETE customers/{id}/cards/{id}`
   are unproven here. Each has a `tools/test-api.php` probe (see **Probing the
   unproven endpoints**) that prints the exact URL and body and does nothing
   without `--confirm`.
3d. **Storing a card**: `cards.path` and the field names default to
   `POST customers/{id}/cards` with `{"card": {number, exp_month, exp_year}}` —
   that is a best guess, not documentation. `php tools/test-api.php card-add`
   settles it on dev in one command; until then `features.card_taking_enabled`
   stays `false`. Whether the API wants the security code (`cards.require_cvv`)
   is part of the same question, and PCI DSS says leave it off unless it does.
4. **Dev API**: card charges always decline on dev and SMS is not sent
   (ask Dee Voch for test codes). All read-only flows work on dev. Confirm the
   exact `409`/`500` error bodies (`price_changed`, `request_in_progress`,
   `charged_not_saved`) against dev before going live — DVApp reads the fresh
   quote from the error body when it is there and otherwise re-fetches it. Any
   `5xx` or timeout that survives the retry is treated as *unknown*, not as a
   failure: the caller is transferred and `ivr.log` carries the charge's
   `idempotency` value for the office to look up. Check that this value is what
   the Dee Voch order list shows, or adjust what staff search on.
5. **WAV vs TTS**: TTS is configured everywhere for now; switch any prompt
   to WAV by changing its `type` — no code change needed.
