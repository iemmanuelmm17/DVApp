# DVApp — Dee Voch phone IVR (NetSapiens Web Responder)

PHP 8.5 web app that lets callers do what a Dee Voch customer can do in their
online account, via a NetSapiens Web Responder. It talks to the
[Dee Voch phone API](https://dev.deevoch.com/api/phone/v1) and returns
NetSapiens XML verbs (`Response` / `Say` / `Play` / `Gather` / `Forward` /
`Hangup`).

**Scope: existing customers only. No new card entry — but renewals do work.**
The IVR never asks for a card number; it can only charge the card that is
already on the account (`features.renewal_charge_enabled = true`). New-customer
signup needs a new card, so it stays off (`features.card_taking_enabled =
false`) and those callers are transferred to the office.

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
| Talk to the office / hang up | `<Forward>` / `<Hangup>` |

Still transfer to office: cancel/refund/pause, plan changes, paying by
check/cash, entering a new card, new-customer signup, missed/damaged issues.

### Renewing from the phone

1. Caller picks a subscription (or arrives via "renew right away" when it has
   ended and won't auto-renew).
2. The IVR reads the quote: plan, price, currency, new start/end dates.
3. It asks: *"To renew now and charge the card on file ending in 4242, press 1."*
4. On `1` it calls the renew endpoint once, with an `Idempotency-Key` that is
   stable for that call + subscription, so a double key-press or a retry cannot
   charge twice.
5. Success → *"Your subscription has been renewed … from … to …"*. Declined /
   no card → the caller hears why and is transferred to the office. Nothing is
   ever captured by keystroke.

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
],
```

Test it safely from the CLI (dry run unless you add `--confirm`):

```bat
php tools/test-api.php renewal 42 9001 <session_token>
php tools/test-api.php renew 42 9001 <session_token>
php tools/test-api.php renew 42 9001 <session_token> --confirm
```

## Call flow diagram

```mermaid
flowchart TD
    A([Caller rings]) --> B["Hears: Thank you for calling Dee Voch.<br/>Press 1 for English · 2 for Yiddish · 3 for Hebrew"]
    B --> C{Do we know<br/>this number?}
    C -- No --> D["Hears: We do not have an account for this phone number.<br/>I will transfer you to our office."]
    C -- Yes --> E["Hears: Thank you. I found your account. Let us verify you first."]
    E --> F{Email on file?}
    F -- Yes --> G["Hears: To verify you, we will send a 6 digit code.<br/>For a text message, press 1. For email, press 2."]
    F -- No --> H["Hears: We sent a code by text message. Please read it to me."]
    G --> H
    H --> I["Hears: Please enter the 6 digit code now."]
    I --> J{Code<br/>correct?}
    J -- Wrong --> K["Hears: That code is not correct. You have tries left.<br/>Please enter the code again."]
    K --> I
    J -- Expired --> L["Hears: The code has expired. We will send a new code."]
    L --> H
    J -- Yes --> M["Hears: Thank you, you are verified."]
    M --> N{More than one<br/>person on this number?}
    N -- Yes --> O["Hears: This phone number has more than one account.<br/>Press 1 for name 1 · Press 2 for name 2"]
    N -- No --> P["Hears the main menu:<br/>1 Subscriptions · 2 Change address<br/>3 Auto-renew · 4 Renewal prices · 0 Office"]
    O --> P

    P -- "1" --> Q["Hears: You have 2 subscriptions on your account. Here they are.<br/>Subscription 1: 1 Year plan. It is active. It ends on January 1, 2027.<br/>Subscription 2: 6 Month plan. It is expired. It ends on March 3, 2026."]
    Q --> Q2["Hears: Press the number of the subscription you would like,<br/>or press 0 to speak with our office."]
    Q2 --> R["Hears: Subscription 1 Year plan. Status active.<br/>From ... to ... Delivery address: ...<br/>Auto renew is on. Card on file ends in 4242."]
    R --> R2{Ended and<br/>not auto-renewing?}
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

    P -- "3" --> X["Hears: Auto renew is currently on.<br/>Press 1 to turn on · 2 to turn off · 3 main menu · 0 Office"]
    S -- "3" --> X
    X -- "1 or 2" --> Y["Hears: Auto renew is now on/off."]

    P -- "4" --> Z["Hears: To renew the 1 Year plan, the price is ...<br/>It would run from ... to ...<br/>Then: press 1 to renew now with the card on file, 2 to go back."]
    Z -- "1" --> R4
    S -- "4" --> Z

    W --> AA["Hears: Press 1 to go back to the main menu.<br/>Press 0 to speak with our office."]
    Y --> AA
    Z --> AA
    S -- "5" --> P
    AA -- "1" --> P
    AA -- "0" --> AB["Hears: I will transfer you to our office. Please hold."]
    P -- "0" --> AB
    S -- "0" --> AB
    X -- "0" --> AB
    Q2 -- "0" --> AB
    AB --> AC([Call ends<br/>Thank you for calling Dee Voch. Goodbye.])
```

Source: `docs/flow.mmd` (renders on GitHub; paste into [mermaid.live](https://mermaid.live) to preview/edit).

## End-user guide (plain language)

What the caller hears at each step. No technical terms — share this with
office staff or testers. Source: `docs/flow-enduser.mmd`.

```mermaid
flowchart TD
    A([Caller rings]) --> B["Hears: Thank you for calling Dee Voch.<br/>Press 1 for English · 2 for Yiddish · 3 for Hebrew"]
    B --> C{Do we know<br/>this number?}
    C -- No --> D["Hears: We do not have an account for this phone number.<br/>I will transfer you to our office."]
    C -- Yes --> E["Hears: Thank you. I found your account. Let us verify you first."]
    E --> F{Email on file?}
    F -- Yes --> G["Hears: To verify you, we will send a 6 digit code.<br/>For a text message, press 1. For email, press 2."]
    F -- No --> H["Hears: We sent a code by text message. Please read it to me."]
    G --> H
    H --> I["Hears: Please enter the 6 digit code now."]
    I --> J{Code<br/>correct?}
    J -- Wrong --> K["Hears: That code is not correct. You have tries left.<br/>Please enter the code again."]
    K --> I
    J -- Expired --> L["Hears: The code has expired. We will send a new code."]
    L --> H
    J -- Yes --> M["Hears: Thank you, you are verified."]
    M --> N{More than one<br/>person on this number?}
    N -- Yes --> O["Hears: This phone number has more than one account.<br/>Press 1 for name 1 · Press 2 for name 2"]
    N -- No --> P["Hears the main menu:<br/>1 Subscriptions · 2 Change address<br/>3 Auto-renew · 4 Renewal prices · 0 Office"]
    O --> P

    P -- "1" --> Q["Hears: You have 2 subscriptions on your account. Here they are.<br/>Subscription 1: 1 Year plan. It is active. It ends on January 1, 2027.<br/>Subscription 2: 6 Month plan. It is expired. It ends on March 3, 2026."]
    Q --> Q2["Hears: Press the number of the subscription you would like,<br/>or press 0 to speak with our office."]
    Q2 --> R["Hears: Subscription 1 Year plan. Status active.<br/>From ... to ... Delivery address: ...<br/>Auto renew is on. Card on file ends in 4242."]
    R --> R2{Ended and<br/>not auto-renewing?}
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
    T --> U["ZIP code (keypad) → Street (say it) → Apartment (say it or skip)<br/>→ City (say it) → State (say it)"]
    U --> V["Hears: The new address is ...<br/>Press 1 to confirm · 2 to change again · 3 to cancel"]
    V -- "1" --> W["Hears: Your delivery address has been updated.<br/>+ any warnings"]

    P -- "3" --> X["Hears: Auto renew is currently on.<br/>Press 1 to turn on · 2 to turn off · 3 main menu · 0 Office"]
    S -- "3" --> X
    X -- "1 or 2" --> Y["Hears: Auto renew is now on/off."]

    P -- "4" --> Z["Hears: To renew the 1 Year plan, the price is ...<br/>It would run from ... to ...<br/>Then: press 1 to renew now with the card on file, 2 to go back."]
    Z -- "1" --> R4
    S -- "4" --> Z

    W --> AA["Hears: Press 1 to go back to the main menu.<br/>Press 0 to speak with our office."]
    Y --> AA
    Z --> AA
    S -- "5" --> P
    AA -- "1" --> P
    AA -- "0" --> AB["Hears: I will transfer you to our office. Please hold."]
    P -- "0" --> AB
    S -- "0" --> AB
    X -- "0" --> AB
    Q2 -- "0" --> AB
    AB --> AC([Call ends<br/>Thank you for calling Dee Voch. Goodbye.])
```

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
    scripts.sample.php reference prompts (tracked in git)
    scripts.php       YOUR prompts (git-ignored; edited in the web UI)
    users.txt         admin login: username:password per line
    users.txt.example
  src/               engine (no Composer, no DB, plain PHP 8.5)
  storage/
    logs/            ivr.log, api.log, admin.log, errors.log
    state/           per-call JSON state (outside web root)
  docs/flow.mmd      technical call flow diagram (Mermaid)
  docs/flow-enduser.mmd  plain-language flow + scripts (Mermaid)
  tools/test-api.php CLI tester for the Dee Voch API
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
   copy config\scripts.sample.php config\scripts.php
   ```
   Settings you leave out of `config.php` fall back to `config.sample.php`,
   so new settings added by an update apply automatically.
5. Edit `config/config.php`:
   - `deevoch_api.api_key` — paste the key Dee Voch sends you.
   - `deevoch_api.base_url` — dev: `https://dev.deevoch.com/api/phone/v1`;
     change to the live URL when you go live.
   - `app.public_base_url` — e.g. `https://phone.example.com` (needed for
     `<Play>` WAV URLs; leave empty for relative `<Gather action>` URLs).
   - `flow.transfer_number` — office number for `<Forward>`.
   - `audio.wav_base_url` — base URL for WAV files (if you use WAV prompts).
6. Create `config/users.txt` (copy from `users.txt.example`) — one login per
   line, `username:password`:
   ```
   admin:your-password
   ```
   It is git-ignored, so it never leaves your server.
7. Edit prompts in the web UI (Admin → Scripts), or in `config/scripts.php`.",1)

t = t.replace(### Updating an existing install

`git pull` never touches your settings or prompts: `config/config.php`,
`config/scripts.php`, `config/users.txt` and `public/audio/*.wav` are
git-ignored. Settings/prompts missing from your files are filled in from
`config.sample.php` / `scripts.sample.php`, so new options from an update work
without a manual merge. To see what changed in the reference config:

```bat
git diff HEAD~1 -- config/config.sample.php
```

### Test without a phone

### Test without a phone

```bat
php -S 127.0.0.1:8000 -t public public/router.php
```

Open `http://127.0.0.1:8000/` and log in. Use **Call simulator** to step
through the IVR — pick the step from the dropdown, type the keypad digits (and
a speech result where relevant); the simulator keeps one call's state between
runs. Use **Logs** to read `storage/logs/*.log`. CLI tester:

> **Getting 403 Forbidden on the public IP?** You are probably opening
> `http://<IP>/dvapp/` (project root, no index file). Open
> `http://<IP>/dvapp/public/` instead. If that still 403s, check that
> Apache `AllowOverride` is `All` for `d:/www` (so `.htaccess` is read)
> and restart Apache after pulling the fix.

```bat
php tools/test-api.php lookup 7185550199
php tools/test-api.php zone 11219
```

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
   - `<HttpSecret=...>` — optional; set the same value in
     `config.php` → `netsapiens.http_secret` to verify signed requests.
4. **WAV prompts** (optional): put `.wav` files in `public/audio/`, set
   `audio.wav_base_url`, and change script entries to
   `['type' => 'wav', 'file' => 'welcome.wav']`.

### Why file-based call state (not PHP session)

NetSapiens Core posts to the Web Responder without cookies, so
`session_id()` cannot track a call. DVApp stores per-call state in
`storage/state/<hash>.json`, keyed by `OrigCallID` + `TermCallID`
(TTL 30 min, matching the Dee Voch session). Session tokens and
verification IDs are never put in URLs.

## Config reference (`config/config.php`)

Everything is configurable — no code edits needed for normal changes:

- `deevoch_api.*` — base URL, API key, timeout, SSL verify.
- `features.*` — new-card taking / signup / **renewal charge** / address /
  auto-renew / renewal quote
- `renewal.*` — renew endpoint (method, path, extra body), idempotency prefix,
  confirmation and quote-only switch
- `address.*` — ZIP → city/state lookup: `zip_lookup`
  (`auto`/`deevoch_zones`/`zippopotam`/`none`), `zippopotam_url`, timeout,
  `multiple_cities` (`first`/`ask`), `announce`
  switches. Card taking is **off** and the IVR never calls charge endpoints.
- `languages[]` — phone menu options. Each entry: `key`, `label`, `option`
  (1/2/3…), `tts_language` (BCP-47 for `<Say language>`), `speech_language`
  (for `<Gather language>`), `voice` (for `<Say voice>`). Add a language by
  adding a line here **and** a translation for every key in `scripts.php`.
- `audio.*` — `default_type` (`tts`|`wav`), `wav_base_url`, TTS defaults,
  upload dir/size, target format (8000 Hz, mono, 16-bit, encoding),
  `ffmpeg_path`.
- `gather.*` — DTMF timeout, speech model / smartFormat / numerals.
- `flow.*` — transfer number, code length, max attempts/loops, verification
  channel, email fallback, close session on hangup.
- `state.*`, `logging.*`, `admin.*` (users file, session lifetime, login
  throttle), `netsapiens.http_secret`.

## Scripts (`config/scripts.php`)

Every prompt, in every language. The live file is git-ignored — edit it in the
web UI. `config/scripts.sample.php` is the tracked reference (and the fallback
if `scripts.php` is missing). Per-script `type: tts|wav`:

```php
'welcome' => [
    'en' => ['type' => 'tts', 'text' => 'Thank you for calling Dee Voch.'],
    'yi' => ['type' => 'tts', 'text' => '...'],
    'he' => ['type' => 'tts', 'text' => '...'],
    // WAV example: 'en' => ['type' => 'wav', 'file' => 'welcome.wav'],
],
```

Placeholders replaced at runtime: `{name} {phone} {email} {count} {options}
{number} {plan} {status} {start} {end} {end_note} {address} {auto_renew} {card}
{price} {currency} {purpose} {warnings} {attempts_left} {message} {zip} {city}
{state}`. Missing translations
fall back to English. **Please have a native speaker review the Yiddish and
Hebrew prompts** — they are drafts.

### Edit scripts + upload audio in the web UI

Admin → **Scripts** page (login required):

- **Prompt scripts**: change TTS text, switch any prompt between TTS and WAV,
  and see the exact XML (`<Say>` / `<Play>`) it will produce. WAV files come
  from a dropdown of everything in `public/audio/` — refreshed on every page
  load, so a fresh upload is selectable immediately. Voice and language are
  not editable per script in the UI (they come from `config/config.php`).
  Save writes `config/scripts.php` (backup: `config/scripts.php.bak`).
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

## Logging

`storage/logs/ivr.log` (call steps), `api.log` (every Dee Voch request +
response), `admin.log` (logins), `errors.log` (exceptions). Card numbers,
security codes, one-time codes, session tokens, API keys and passwords are
always redacted. Add log rotation (e.g. Windows Task Scheduler) if volume
grows. Clean expired state from the admin dashboard or
`StateStore::cleanup()`.

## Security notes

- `config/`, `src/`, `storage/` live outside `public/`; root `.htaccess`
  denies access if DocumentRoot is misconfigured.
- API key stays server-side only. Never log full card numbers/codes.
- Admin: text-file login + CSRF + login throttling + HttpOnly session cookie.
- The admin UI shows status only — no PHP version, file paths, endpoint URLs
  or other environment details.
- `users.txt` is git-ignored — never commit it.

## Open questions / recommendations

1. **Speech recognition is required for address changes** (a street address
   cannot be entered by keypad). If Deepgram is not available, set
   `features.address_change_needs_speech = false` and callers transfer to
   the office for address changes instead.
1a. **ZIP → city/state** uses `GET /zones/{zip}` when it returns a city/state,
   otherwise `api.zippopotam.us`. Confirm which one you want with
   `address.zip_lookup` (`auto` tries Dee Voch first). If neither is reachable
   from the server, set it to `none` and callers are asked for city and state
   by voice, as before.
2. **Yiddish/Hebrew TTS voices**: confirm `yi-US` / `he-IL` voice names in
   your NetSapiens Voice Services config; adjust `voice` per language.
3. **Landline callers**: SMS fails on landlines — DVApp offers email
   verification when an email is on file, else transfers to the office.
4. **Dev API**: card charges always decline on dev and SMS is not sent
   (ask Dee Voch for test codes). All read-only flows work on dev.
5. **WAV vs TTS**: TTS is configured everywhere for now; switch any prompt
   to WAV by changing its `type` — no code change needed.
