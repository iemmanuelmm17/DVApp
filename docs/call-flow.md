# The call, step by step

What a caller actually hears and presses, in order, on this build (1.13.0 — every
finding in `docs/flow-review.md` applied). Diagrams: `docs/flow.mmd` (the whole
state machine, with API calls) and `docs/flow-enduser.mmd` (the same without the
API detail). Prompt text: `docs/scripts-en.md`.

Everything below is keypad **or** speech: every menu listens for the words in
`choices.<step>` as well as the digits, and `0` is the office on every screen
unless it says otherwise. `*` replays what the caller just heard.

Nothing is played before a prompt: there is no beep, and no prompt asks the
caller to wait for one. Every screen's "listens for", digit timeout, number of
tries, failure route and error line can be changed in the admin under
**Prompt settings** (`index.php?page=prompts`) without touching code; the
table below describes the shipped defaults.

The screens that ask for **text** — a name, a street, an email, a promo code —
take the microphone *and* the keypad. On a switch whose Voice Services is not
transcribing, `input="speech"` returns nothing at all, so those screens send
`input="speech dtmf"` and read a keyed answer as letters: `733833777` is *peter*
(7=p, 33=e, 8=t, 33=e, 777=r), `0` is a space, `#` separates two letters on the
same key (`6#666` = *mo*), and `#` at the end finishes. A bare `0` on an optional
field means *none* (no email, no promo).

---

## 1. The first ten seconds

| # | The caller hears | They press | What happens |
|---|---|---|---|
| 1 | *"Press 1 for English. Press 2 for Yiddish. Press 3 for Hebrew."* | `1` | Language is kept for the whole call. This is the **first and only** thing said on a new call: no greeting, no "press star" hint. |
| 2 | *(known number)* *"We have found your account and sent a code through text. Please enter the code, then press pound when finished."* | the code | The caller-ID lookup runs on the language turn, and the text goes out at once. There is no channel question. |
| 3 | *(wrong code)* *"That code did not match…"* — `*` sends a new one (3 a call) | code / `*` | Five wrong codes hands the call to the office. |

**If the number is not on an account** — one screen, two options:

| # | The caller hears | They press |
|---|---|---|
| 2a | *"We don't find an account with the number you're calling from. Are you calling for a different number? Press 1 for yes, 2 to sign up."* | `1` / `2` / `0` |
| 2b | *(1)* *"Please enter the 10 digit phone number. Press pound when you are finished."* | the number |
| 2c | *(found)* *"We have found your account and sent a code through text…"* → the code screen. *(not found)* *"I don't see an account for that number either"* and the number is asked for again; after two tries, the office. |
| 2d | *(2)* *"What is the ZIP code we would deliver to? Please key in five digits."* → §4 signup | five digits |

With signup switched off, 2 is the office instead, and the prompt says so.

## 2. The main menu

Read three at a time, never the whole list in one breath.

**Page 1**

| Key | Says | Goes to |
|---|---|---|
| `1` | change a delivery address | pick a subscription → ZIP → street → confirm |
| `2` | change the card on file | pick a subscription → card list |
| `3` | auto-renew | pick a subscription → on/off |
| `9` | more options | page 2 |
| `0` | the office | hand-over (see §6) |
| *says* | *"delivery problem"* | §5 — a missed or damaged delivery |

**Page 2** — `4` renew now · `5` contact details · `6` new subscription ·
`7` sign up · `8` my subscriptions · `9` back · `0` office.
Every key works from either page; the paging is only about how much is said at
once.

Between the two pages the screen changes, so the per-screen miss counter resets —
which is why a whole-call clock (`flow.max_call_minutes`, 20) hands over at the
limit instead of letting a caller loop forever.

---

## 3. Subscription screens

After picking a subscription (`1..N`, `0` office) the caller hears what it is,
then:

- **`1` Renew now** — when the API says `can.renew_now`. Quote read in full
  (plan, dates, card last four, every warning), then `1` charge · `2` back ·
  `0` office. The quote is fetched **again** immediately before charging; if the
  total moved, the caller is asked again (up to `renewal.max_price_changes`).
  One Idempotency-Key per confirmation, reused on a timeout retry, never on a new
  confirmation. A 409 `request_in_progress` is polled, not re-charged
  (`renewal.in_progress_tries`). Success leads with **"paid through 14 March"**
  before the price.
- **`2` Address** — ZIP (keypad) → `GET /zones/{zip}` → street (speech) → suite →
  city/state only if the zone did not know them → read back → `PATCH` the changed
  fields only. Offered only when `features.address_change_enabled` **and**
  `features.address_change_needs_speech` allow it; otherwise the menu says why
  instead of starting a flow that cannot finish.
- **`3` Auto-renew** — current state read out, `1` on · `2` off · `9` menu ·
  `0` office. Monthly plans always renew and the screen says so.
- **`4` Renewal price** — the quote, no charge.
- **`5` Main menu** · **`0`** office.

**Changing which card pays:** the list reads the saved cards (brand + last four),
`1..N` asks **`1` use that card · `2` back** before anything changes, then
`PUT .../card` with the card id only. `8` adds a card (keyed, never spoken,
Luhn-checked, expiry, optional ZIP and CVV). Saying *"remove"* deletes one, and
`409 card_in_use` is said plainly with nothing removed. Adding a card ends
*"Nothing has been charged."*

---

## 4. Money paths

**Add a subscription** — menu `6`: ZIP → `GET /zones/{zip}` → plans read with
prices (1..8) → start week when offered → street/suite → `POST /quote` →
existing card (1..N) or add one → total, dates, address and card read back →
`1` add and charge · `2` another plan · `0` office. The quote is re-checked
immediately before the charge; a moved total is re-confirmed. `POST
/customers/{id}/subscriptions` with a fresh Idempotency-Key, the card, and the
expected total.

**Sign up** — menu `7`: ZIP → plans → name (spoken **or typed**, read back) →
phone (read back) → email (optional, spelled and read back; `0` for none) →
street/suite (spoken or typed) → promo code (`0` for none; unknown or
ineligible is said kindly and the order carries on) → `POST /quote` with the total
read in words → **terms** (*"Your confirmation will go to d a v i d at example
dot com"*, then the agreement; `2` reads the API's own terms, once) → card number,
expiry, ZIP, CVV → `1` charge · `2` no · `0` office → `POST /signups`.

A ZIP with no service is a **screen**, not a dead end: `1` another ZIP ·
`2`/`0` office · `9` main menu.

Every success screen says what was created, the dates, the amount, and ends on
*"Is there anything else?"* (`1` menu · `2` goodbye · `0` office).

---

## 5. Delivery problems

The menu says *"for a missed or damaged delivery, say delivery problem."* There is
no free digit on either page, so this one route is spoken:

| Key | Problem |
|---|---|
| `1` | missed this week |
| `2` | damaged |
| `3` | wrong address |
| `4` | something else |
| `0` | office |

*"Thank you, I'll pass that to our office now."* The reason goes to `ivr.log`
(**Delivery issue reported**, with caller ID, customer id and subscription id),
an alert goes to the office, and the transfer carries it. Previously this line
sent the caller to the office with no record at all.

---

## 6. Handing a caller to a person

Every route to the office — `0`, *"agent"*, *"cancel"*, a caller who stopped
answering, a call past its time budget, a delivery issue — passes through one
place:

1. **Is the office open?** `office.hours_start` / `hours_end` / `hours_days` /
   `timezone`. No hours set = always open, which is the old behaviour.
2. **Open** → the office line, then `<Forward>`, and a log line
   (**Transferred to the office**, with step, reason, caller ID, and whether a
   transfer number is configured). With no `flow.transfer_number` the caller is
   *not* left in silence: the office is alerted instead.
3. **Closed** → *"Our office is closed right now. We are open 9 AM to 5 PM,
   Monday to Thursday."* and `1` leave a message (kept as text — this app never
   records audio) · `2` leave a callback number (keyed, read back, alerted) ·
   `0` try the office anyway.

**Why the caller is being handed over is always said** when it is the reason:
a caller who has gone quiet hears *"I'm having trouble hearing you, so I'll pass
you to a person"* first; a call past its clock hears *"We have been on the line a
while…"*. Silence and rejections are bounded by `flow.max_input_misses` (3) per
screen and `flow.max_call_minutes` (20) for the call.

---

## 7. What the caller never hears any more

| Before | Now |
|---|---|
| a fatal error on every dictated field | speech and ZIP screens work |
| the key name read out loud ("card_choose_prompt_no_add") | a logged warning and the stock wording |
| *"I have . Is that right?"* | the address is asked for again instead |
| *"I don't understand"* to "renewal" | `3` auto-renew and `4` renew are different answers |
| a transfer with no words and no log | a reason, a log line, an alert if it cannot connect |
| a caller forwarded into a closed office | the after-hours menu |
| a 30-second silence while a code is sent | *"One moment, I am sending that now"* |
| a greeting and a star hint before the language menu | the menu is the first thing heard |
| a channel question before the code | the lookup goes straight to a text message |
| *"is this the number on your account?"* as a separate screen | one question: different number, or sign up |
| a card changed the moment it was chosen | `1` use that card · `2` back, nothing charged |

---

## 8. Where the seams are tested

| Test | What it pins |
|---|---|
| `tests/flow-map.php` | every dispatched step is registered and has a method; every `$this->x->method()` exists; every prompt the flow asks for is in `scripts.sample.json`; no phrase maps to two keys of one menu; every config key the code reads is in `config.sample.php`; every step that gathers is saved. |
| `tests/admin-sim.php` | every step the admin simulator offers runs through a real `Flow` — the dropdown can no longer list a screen that fatals. |
| `tests/voice-flow.php` | 317 checks over the call: greeting/lookup pacing, the caller-ID screen, after-hours, delivery issues, the time budget, star semantics, card confirmation, terms. |
| `tests/add-flow.php` (227) · `tests/regression.php` (45) · `tests/unit.php` (12) | the money paths and the primitives. |

`tests/flow-map.php` was checked against the original bugs by re-introducing each
one at a time: it caught all five. CI runs all six suites.
