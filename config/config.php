<?php
/**
 * DVApp configuration — EVERY setting lives here (and in config/scripts.php).
 * Edit this file on the server. Never put this file inside public/.
 *
 * Deployment (Windows): project root is d:/www/dvapp, web root is
 * d:/www/dvapp/public. Point Apache/XAMPP DocumentRoot at public/.
 *
 * PHP 8.5, no Composer, no database, no external dependencies.
 */

declare(strict_types=1);

return [
    // ------------------------------------------------------------------
    // App
    // ------------------------------------------------------------------
    'app' => [
        'name' => 'DVApp',
        'timezone' => 'America/New_York',
        // Absolute public URL of public/ — used to build <Play> WAV URLs and
        // <Gather action="..."> URLs. Must be reachable by NetSapiens Core.
        // Example: 'https://phone.example.com'
        // Leave empty to use relative URLs (responder.php?step=...).
        'public_base_url' => '',
        'responder_file' => 'responder.php',
        'admin_file' => 'index.php',
    ],

    // ------------------------------------------------------------------
    // Dee Voch phone API (https://dev.deevoch.com/api/phone/v1 on dev)
    // ------------------------------------------------------------------
    'deevoch_api' => [
        'base_url' => 'https://dev.deevoch.com/api/phone/v1',
        'api_key' => '', // <-- paste the API key here (never in client code)
        'timeout_seconds' => 15,
        'verify_ssl' => true,
        // 120 req/min per API key. We throttle client-side to stay under it.
        'rate_limit_per_minute' => 120,
    ],

    // ------------------------------------------------------------------
    // Feature flags — card taking is OFF. Even if the API supports charges,
    // the IVR will never call renew / signups / card endpoints.
    // ------------------------------------------------------------------
    'features' => [
        'card_taking_enabled' => false,
        'new_customer_signup_enabled' => false, // existing customers only (v1)
        'address_change_enabled' => true,
        'auto_renew_change_enabled' => true,
        'renewal_quote_enabled' => true,
        // Address text (street/city/state) needs speech recognition because
        // DTMF cannot enter letters. Requires Voice Services (Deepgram).
        // If speech is not available, set to false: callers are transferred
        // to the office for address changes instead.
        'address_change_needs_speech' => true,
    ],

    // ------------------------------------------------------------------
    // Languages — option 1/2/3 on the phone menu. Add/remove freely;
    // the menu is built from this list. BCP-47 codes feed <Say language>
    // and <Gather language> (speech). Voice feeds <Say voice>.
    // ------------------------------------------------------------------
    'languages' => [
        ['key' => 'en', 'label' => 'English', 'option' => '1', 'tts_language' => 'en-US', 'speech_language' => 'en-US', 'voice' => 'female'],
        ['key' => 'yi', 'label' => 'Yiddish', 'option' => '2', 'tts_language' => 'yi-US', 'speech_language' => 'yi-US', 'voice' => 'female'],
        ['key' => 'he', 'label' => 'Hebrew', 'option' => '3', 'tts_language' => 'he-IL', 'speech_language' => 'he-IL', 'voice' => 'female'],
        // Add a 4th language by copying a line and adding scripts in scripts.php.
    ],

    // ------------------------------------------------------------------
    // Audio — per-script type is tts|wav (see scripts.php). This is only
    // the fallback when a script entry omits its type.
    // ------------------------------------------------------------------
    'audio' => [
        'default_type' => 'tts', // 'tts' (<Say>) or 'wav' (<Play>)
        // Base URL for WAV files. <Play> needs an absolute URL.
        // Example: 'https://phone.example.com/audio'
        'wav_base_url' => '',
        'wav_dir' => '', // optional local dir to serve WAVs from (public/audio)
        'tts_default_voice' => 'female', // 'male'|'female'|voice name|voice id
        'tts_default_language' => 'en-US',
        // Uploaded WAVs are converted to NetSapiens format on upload:
        // mono, 8000 Hz, 16-bit. Encoding: 'pcm_s16le' (16-bit PCM, default),
        // 'pcm_mulaw' (PCMU) or 'pcm_alaw' (PCMA) — the latter two need ffmpeg.
        'upload_dir' => __DIR__ . '/../public/audio',
        'upload_max_mb' => 10,
        'target_sample_rate' => 8000,
        'target_channels' => 1,
        'target_encoding' => 'pcm_s16le', // pcm_s16le | pcm_mulaw | pcm_alaw
        // Path to ffmpeg (for mu-law/alaw + non-PCM input). '' = auto-detect.
        // Windows example: 'C:/ffmpeg/bin/ffmpeg.exe'
        'ffmpeg_path' => '',
    ],

    // ------------------------------------------------------------------
    // NetSapiens Gather defaults (overridable per step in src/Flow.php)
    // ------------------------------------------------------------------
    'gather' => [
        'default_input' => 'dtmf', // 'dtmf' | 'speech' | 'dtmf speech'
        'default_timeout' => '5', // seconds, DTMF timeout
        'speech_model' => 'nova-2-general', // Deepgram; '' to omit
        'speech_smart_format' => 'yes',
        'speech_numerals' => 'yes',
    ],

    // ------------------------------------------------------------------
    // Call flow
    // ------------------------------------------------------------------
    'flow' => [
        // Office number to <Forward> to. Empty = hang up instead.
        'transfer_number' => '',
        'verification_code_length' => 6,
        'max_verification_attempts' => 5, // API locks after 5 wrong tries
        'max_menu_loops' => 5, // then offer transfer
        'max_address_attempts' => 3,
        // Verification channel: 'phone' (SMS) or 'email'
        'verification_channel' => 'phone',
        // If true, offer email verification when SMS fails / landline.
        'offer_email_verification' => true,
        // End the Dee Voch session when the call ends (DELETE /session).
        'close_session_on_hangup' => true,
    ],

    // ------------------------------------------------------------------
    // State store — NetSapiens Core posts without cookies, so PHP session
    // does NOT work for Web Responders. We store call state in JSON files
    // keyed by OrigCallID + TermCallID, outside the web root.
    // ------------------------------------------------------------------
    'state' => [
        'dir' => __DIR__ . '/../storage/state',
        'ttl_seconds' => 1800, // 30 min, matches Dee Voch session lifetime
    ],

    // ------------------------------------------------------------------
    // Logging — card numbers, security codes, one-time codes, session
    // tokens and API keys are always redacted (see src/Logger.php).
    // ------------------------------------------------------------------
    'logging' => [
        'dir' => __DIR__ . '/../storage/logs',
        'level' => 'info', // debug|info|warning|error
        'ivr_log' => 'ivr.log',
        'api_log' => 'api.log',
        'admin_log' => 'admin.log',
        'error_log' => 'errors.log',
    ],

    // ------------------------------------------------------------------
    // Admin web UI login — simple text file, one user per line:
    //   username:password
    // File lives outside public/. See config/users.txt.example.
    // ------------------------------------------------------------------
    'admin' => [
        'users_file' => __DIR__ . '/users.txt',
        'session_lifetime' => 3600, // seconds
        'max_login_attempts' => 10, // per IP per 15 min
    ],

    // ------------------------------------------------------------------
    // NetSapiens Web Responder security (optional).
    // If you set WebRespSecret / HttpSecret in NetSapiens, set the same
    // secret here to verify signed requests. Empty = no verification.
    // ------------------------------------------------------------------
    'netsapiens' => [
        'http_secret' => '',
    ],
];
