<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'frontend' => [
        // Public storefront SPA — used to build device-pairing verification links.
        'client_url' => env('CLIENT_FRONTEND_URL', 'http://localhost:5173'),
        // Admin SPA — invitation and notification links.
        'admin_url' => env('ADMIN_FRONTEND_URL', 'http://localhost:5174'),
    ],

    'cloudflare' => [
        // API token needs the Zone > Cache Purge permission for this zone.
        'zone_id' => env('CLOUDFLARE_ZONE_ID'),
        'cache_api_token' => env('CLOUDFLARE_CACHE_API_TOKEN'),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'bunny' => [
        // === REQUIRED ===
        // Stream API base (constant, don't change)
        'stream_base_url' => env('BUNNY_STREAM_BASE_URL', 'https://video.bunnycdn.com'),
        'stats_api_base' => env('BUNNY_STATS_API_BASE', 'https://video.bunnycdn.com'),

        // Serve the resolved HLS playlist to the web client instead of Bunny's
        // iframe embed. Off by default: the iframe player performs MediaCage DRM
        // decryption, and our Shaka setup only carries license servers when
        // content_formats.meta.drm.servers is populated. Turn this on per
        // environment only after confirming DRM and CORS work end to end —
        // ad breaks and our own subtitle/quality controls depend on it.
        'web_native_playback' => env('BUNNY_WEB_NATIVE_PLAYBACK', false),

        // Token Authentication Key (Library → Settings → Security)
        // Used to sign HLS playback URLs so only authorized viewers can play.
        'token_key' => env('BUNNY_STREAM_TOKEN_KEY'),

        // Webhook secret (Library → Webhooks → Secret) — used to validate
        // HMAC-SHA256 signature on incoming webhook events.
        'webhook_secret' => env('BUNNY_WEBHOOK_SECRET'),

        // Per-library API Keys (Library → Settings → API).
        // Filmoteca uses 2 libraries: movies (full feature films, DRM) and
        // trailers (short previews, no DRM). The right key is auto-selected
        // by BunnyLibraryResolver based on content_format.format_type.
        // library_id is NOT stored here — each content_format row carries its
        // own bunny_library_id, set when the film is added in admin.
        'libraries' => [
            'movies' => [
                'api_key' => env('MOVIES_BUNNY_API_KEY'),
                'token_key' => env('MOVIES_BUNNY_TOKEN_KEY', env('BUNNY_STREAM_TOKEN_KEY')),
            ],
            'trailers' => [
                'api_key' => env('TRAILERS_BUNNY_API_KEY'),
                'token_key' => env('TRAILERS_BUNNY_TOKEN_KEY', env('BUNNY_STREAM_TOKEN_KEY')),
            ],
        ],

        // Default Stream API key for legacy/fallback paths. Resolves to the
        // movies library key when the format doesn't specify a kind.
        'stream_api_key' => env('BUNNY_STREAM_API_KEY', env('MOVIES_BUNNY_API_KEY')),

        // === OPTIONAL (only if you want global CDN dashboard) ===
        // Account API Key (Bunny Dashboard → Account → API).
        // Needed only for pull-zone-level stats (total bandwidth, cache hit
        // rate). Per-video bandwidth comes from Stream library stats already.
        'account_api_key' => env('BUNNY_ACCOUNT_API_KEY'),
        'cdn_api_key' => env('BUNNY_CDN_API_KEY', env('BUNNY_ACCOUNT_API_KEY')),
        'cdn_pull_zone_id' => env('BUNNY_CDN_PULL_ZONE_ID'),
        'cdn_api_base' => env('BUNNY_CDN_API_BASE', 'https://api.bunny.net'),

        // === NOT NEEDED for filmoteca ===
        // Storage Zone is only used when uploading raw files via API.
        // Filmoteca uploads videos directly through Bunny dashboard, so these
        // can stay empty. Kept here for completeness if you ever script bulk
        // poster uploads or migrate to direct uploads.
        'storage_zone_name' => env('BUNNY_STORAGE_ZONE_NAME'),
        'storage_api_key' => env('BUNNY_STORAGE_API_KEY'),
    ],

    'pay_filmoteca' => [
        'base_url' => env('PAY_FILMOTECA_BASE_URL', 'https://pay.filmoteca.md'),
        'username' => env('PAY_FILMOTECA_USERNAME'),
        'password' => env('PAY_FILMOTECA_PASSWORD'),
        'api_key' => env('PAY_FILMOTECA_API_KEY'),
        'callback_url' => env('PAY_FILMOTECA_CALLBACK_URL'),
        'success_url' => env('PAY_FILMOTECA_SUCCESS_URL'),
        'failed_url' => env('PAY_FILMOTECA_FAILED_URL'),
        'timeout' => (int) env('PAY_FILMOTECA_TIMEOUT', 60),
    ],

    // Which top-up methods the web offers. Card still goes through pay.filmoteca.md until
    // the CyberSource integration replaces it; switch it off while that channel is down.
    'payments' => [
        'card_enabled' => (bool) env('PAYMENTS_CARD_ENABLED', true),
        // Who processes card top-ups: 'cybersource' (Victoriabank, direct) or 'pay_filmoteca' (legacy).
        'card_provider' => env('PAYMENTS_CARD_PROVIDER', 'pay_filmoteca'),
        // Who gets payments:health alerts (stuck payments, unknown refunds, failed releases).
        'alert_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('PAYMENTS_ALERT_EMAILS', ''))))),
        // The merchant printed on the payment receipt emailed after every card payment.
        'merchant' => [
            'name' => env('PAYMENTS_MERCHANT_NAME', 'Filmoteca.md'),
            'legal_name' => env('PAYMENTS_MERCHANT_LEGAL_NAME'),
            'idno' => env('PAYMENTS_MERCHANT_IDNO'),
            'address' => env('PAYMENTS_MERCHANT_ADDRESS'),
            'website' => env('PAYMENTS_MERCHANT_WEBSITE', 'https://filmoteca.md'),
            // Shown on the receipt only when set (never the no-reply sender).
            'support_email' => env('PAYMENTS_SUPPORT_EMAIL'),
        ],
        // Email the payment receipt after every card payment (Victoriabank checks it on each test case).
        'send_receipts' => (bool) env('PAYMENTS_SEND_RECEIPTS', true),
    ],

    // Holder reports (cap. 6): who gets the "payouts due by the 20th" alert; falls back to PAYMENTS_ALERT_EMAILS.
    'reporting' => [
        'alert_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('REPORTING_ALERT_EMAILS', ''))))),
    ],

    // Victoriabank card acquiring through CyberSource: Unified Checkout embedded in our page
    // (bank scenario A — direct payment, nothing stored). Guide: VB-CyberSource-Ghid-Integrare v1.2,
    // SDK: packages/victoriabank-cybersource-sdk. Keys come from Business Center → Key Management.
    'cybersource' => [
        'enabled' => (bool) env('CYBERSOURCE_ENABLED', false),
        // 'test' (apitest.cybersource.com) or 'production' (api.cybersource.com).
        'environment' => env('CYBERSOURCE_ENVIRONMENT', 'test'),
        // Override only for the Victoriabank simulator, e.g. http://127.0.0.1:8770.
        'base_url' => env('CYBERSOURCE_BASE_URL'),
        'merchant_id' => env('CYBERSOURCE_MERCHANT_ID'),
        // REST – Shared Secret key (JWT v2). HTTP Signature is not accepted for new integrations (R8).
        'key_id' => env('CYBERSOURCE_KEY_ID'),
        'shared_secret' => env('CYBERSOURCE_SHARED_SECRET'),
        // Every origin that loads the card form: https, host and port, no path (R13 / §5.4).
        'target_origins' => array_values(array_filter(array_map(
            fn (string $origin): string => rtrim(trim($origin), '/'),
            explode(',', (string) env('CYBERSOURCE_TARGET_ORIGINS', '')),
        ))),
        // true (Victoriabank, 2026-12-09: authorization and clearing in ONE request): sale (CAPTURE),
        // released with a void. false: AUTH, then a separate capture before crediting (not accepted
        // by the bank for certification). Saving a card / paying with a saved card is always a sale.
        'capture' => (bool) env('CYBERSOURCE_CAPTURE', true),
        // PANENTRY, plus APPLEPAY / GOOGLEPAY once the bank enables them on the MID.
        'payment_types' => array_values(array_filter(array_map('trim', explode(',', (string) env('CYBERSOURCE_PAYMENT_TYPES', 'PANENTRY'))))),
        // Apple Pay / Google Pay (device cryptogram): count the wallet cryptogram as authentication
        // (guide §15, provisional until the bank confirms). false = such payments are reversed.
        'wallet_cryptogram_as_3ds' => (bool) env('CYBERSOURCE_WALLET_CRYPTOGRAM_AS_3DS', true),
        // Accept 3-D Secure "attempted" (ECI 06 Visa / 01 Mastercard)? null = the bank's rule file policy.
        // Victoriabank asks for full 3-D Secure (2026-12-01): attempted is not accepted unless set to true.
        'accept_attempted_3ds' => (bool) env('CYBERSOURCE_ACCEPT_ATTEMPTED_3DS', false),
        // Victoriabank: a Visa payment counts as full 3-D Secure only with its XID (Mastercard: AAV/CAVV).
        'require_visa_xid' => (bool) env('CYBERSOURCE_REQUIRE_VISA_XID', true),
        // Saved cards (bank scenario B, customer-initiated only): 0.00 verification + token, then
        // later top-ups with the token and 3-D Secure. Needs Token Management enabled on the MID.
        'saved_cards' => (bool) env('CYBERSOURCE_SAVED_CARDS', true),
        // Keep every CyberSource call (redacted) as evidence for the bank's test cases: payments:evidence.
        'record_evidence' => (bool) env('CYBERSOURCE_RECORD_EVIDENCE', true),
        // Webhook subscription digital-signature key (v-c-signature).
        'webhook_key_id' => env('CYBERSOURCE_WEBHOOK_KEY_ID'),
        'webhook_key' => env('CYBERSOURCE_WEBHOOK_KEY'),
        // Private key (PEM) of the "REST – API Response MLE" key, to decrypt payment webhooks.
        'webhook_mle_private_key_path' => env('CYBERSOURCE_WEBHOOK_MLE_PRIVATE_KEY_PATH'),
        'webhook_mle_private_key_passphrase' => env('CYBERSOURCE_WEBHOOK_MLE_PRIVATE_KEY_PASSPHRASE'),
        // Longer than CyberSource's own processing window (§11.3).
        'timeout' => (int) env('CYBERSOURCE_TIMEOUT', 65),
        // How requests reach CyberSource: 'official' = the official CyberSource SDK (JWT v2 + Message-Level
        // Encryption, required in production and recommended by the bank for certification in TEST);
        // 'builtin' = the bank SDK's signer over Laravel's HTTP client (simulator, debugging; no MLE).
        // Empty = official in production, builtin otherwise.
        'transport' => env('CYBERSOURCE_TRANSPORT'),
        // Request MLE (official transport): encrypts every request body with CyberSource's public MLE
        // certificate. Default on in production. The certificate (PEM) comes from the Business Center key.
        'mle_request' => env('CYBERSOURCE_MLE_REQUEST'),
        'mle_request_cert_path' => env('CYBERSOURCE_MLE_REQUEST_CERT_PATH'),
        'mle_request_key_alias' => env('CYBERSOURCE_MLE_REQUEST_KEY_ALIAS'),
        // Response MLE (optional): CyberSource encrypts responses for our key.
        'mle_response' => (bool) env('CYBERSOURCE_MLE_RESPONSE', false),
        'mle_response_kid' => env('CYBERSOURCE_MLE_RESPONSE_KID'),
        'mle_response_private_key_path' => env('CYBERSOURCE_MLE_RESPONSE_PRIVATE_KEY_PATH'),
        'mle_response_private_key_password' => env('CYBERSOURCE_MLE_RESPONSE_PRIVATE_KEY_PASSWORD'),
    ],

    // Victoriabank Business IPS API — MIA instant payments (BNM) by QR code.
    // Docs: VictoriaBank-Business-IPS-Integration-API v2.1.3; plan in docs/victoriabank-payments-integration-plan.md.
    'mia' => [
        'enabled' => (bool) env('MIA_ENABLED', false),
        'base_url' => env('MIA_BASE_URL', 'https://test-ipspj.victoriabank.md'),
        'username' => env('MIA_USERNAME'),
        'password' => env('MIA_PASSWORD'),
        // Account the QR payments are credited to.
        'iban' => env('MIA_IBAN'),
        // Name shown in the payer's banking app (≤ 25 chars, letters/digits/spaces).
        'dba' => env('MIA_DBA', 'Filmoteca'),
        'qr_ttl_minutes' => (int) env('MIA_QR_TTL_MINUTES', 15),
        'timeout' => (int) env('MIA_TIMEOUT', 30),
        // Certificates (PEM paths) that may sign POST /api/signals. Configure the next one here
        // alongside the current one during rotation; the bundled VBCA.crt expires on 3 July 2027.
        'signal_certificates' => array_values(array_filter(array_map('trim', explode(
            ',',
            (string) (env('MIA_SIGNAL_CERTIFICATES') ?: resource_path('victoriabank/VBCA.crt')),
        )))),
    ],

    // Apple In-App Purchase (StoreKit 2, iOS credit packs). See docs/ios-in-app-purchase-audit.md.
    // Everything below is safe to leave unset for local `.storekit`-file development — only the
    // Sandbox/Production paths need real values, and those require the Paid Applications
    // Agreement to be Active before they can be used at all.
    'apple' => [
        'bundle_id' => env('APPLE_BUNDLE_ID', 'md.filmoteca.ios'),
        // Numeric App Store Connect app ID — required before Production redemptions can work.
        'app_apple_id' => env('APPLE_APP_APPLE_ID') ?: '6790725769',
        // Apple's public root CA (https://www.apple.com/certificateauthority/AppleRootCA-G3.cer),
        // bundled in resources/apple. Override with a comma-separated list of paths if
        // Apple ever rotates/adds a root.
        'root_certificate_paths' => array_filter(array_map('trim', explode(
            ',',
            env('APPLE_ROOT_CA_PATHS') ?: resource_path('apple/AppleRootCA-G3.cer'),
        ))),
        'enable_online_checks' => (bool) env('APPLE_IAP_ENABLE_ONLINE_CHECKS', true),
        // Credit Sandbox purchases (TestFlight, App Review) for every account, not only those
        // flagged `is_test_account`. App Review fails without it: reviewers register their own
        // accounts and their purchases are always Sandbox.
        'sandbox_for_all_accounts' => (bool) env('APPLE_IAP_SANDBOX_FOR_ALL_ACCOUNTS', true),
        // In-App Purchase Key (.p8) contents, Key ID and Issuer ID — from App Store Connect →
        // Users and Access → Integrations → In-App Purchase. Needed only for the optional
        // CONSUMPTION_REQUEST response; redemption and refund handling work without them.
        'signing_key' => env('APPLE_IAP_SIGNING_KEY'),
        'key_id' => env('APPLE_IAP_KEY_ID'),
        'issuer_id' => env('APPLE_IAP_ISSUER_ID'),
    ],

    // IMDb ratings (ImdbRatingService). Free key, 1,000 requests a day: https://www.omdbapi.com/apikey.aspx
    'omdb' => [
        'key' => env('OMDB_API_KEY'),
    ],

];
