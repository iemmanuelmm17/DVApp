# DVApp — NetSapiens Web Responder & Admin Dashboard

DVApp is a zero-dependency PHP 8.5 IVR Web Responder for NetSapiens Core (v44.4 XML verbs) paired with an admin web interface for managing scripts, audio prompts, call logs, and call-flow simulation.

## Quick Start (Windows / XAMPP or PHP 8.5)

1. Copy `config/config.sample.php` to `config/config.php` and fill in your Dee Voch API credentials, NetSapiens `http_secret`, and `allowed_ips`.
2. Copy `config/users.txt.example` to `config/users.txt` and update the admin credentials.
3. Point your Apache `DocumentRoot` to `public/` (or for local testing, run `php -S 127.0.0.1:8000 -t public public/router.php`).
4. Open the admin dashboard at `/` and point NetSapiens Dial Translation ("To Web") to `/responder.php`.

## Running Tests

No Composer install is required. Run the standalone test scripts with PHP 8.5:

```bash
php tests/unit.php
php tests/regression.php
php tests/admin-sim.php
php tests/add-flow.php
php tests/voice-flow.php
```

## Documentation

- [Full Reference Manual](docs/manual.md) — Complete setup, NetSapiens Dial Translation, security hardening, audio conversion, and API details.
- **Admin → Prompt settings** (`index.php?page=prompts`) — per-screen "listens for", digit timeout, tries, failure route and error line. Blank means the built-in default; saved to `config/ivr.json`.
- [English Scripts](docs/scripts-en.md) — Prompt inventory and wording reference.
- [The Call, Step by Step](docs/call-flow.md) — what the caller hears and presses, in order, including the after-hours path and the delivery-problem route.
- [Call Flow Diagram (Technical)](docs/flow.mmd) & [Call Flow Diagram (End-User)](docs/flow-enduser.mmd).
- [Call-Flow Review](docs/flow-review.md) — findings, evidence and status.
