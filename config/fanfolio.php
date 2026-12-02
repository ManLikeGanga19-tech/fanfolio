<?php

declare(strict_types=1);

/*
| FanFolio business configuration. Every value here comes from the brief, the backend
| spec or the screens. Open decisions use the exact placeholders from CLAUDE.md.
| All money is integer minor units: USD cents, and 1 credit = 1 USD cent.
*/

return [

    'brand' => [
        'name' => 'FanFolio',
        'domain' => env('FANFOLIO_DOMAIN', '[domain]'),
        'privacy_email' => env('FANFOLIO_PRIVACY_EMAIL', 'privacy@[domain]'),
        // "Contact support" on the canvas. Placeholder until the owner sets the domain and inbox.
        'support_email' => env('FANFOLIO_SUPPORT_EMAIL', 'support@[domain]'),
        'statement_descriptor' => 'FF*DIGITAL',
    ],

    'money' => [
        'currency' => 'USD',
        'credits_per_usd' => 100,
        'platform_fee_bps' => 2000,
        'earnings_hold_days' => 7,
        'payout_min_minor' => 2000,
        'payout_manual_review_above_minor' => 100000,
        'idempotency_ttl_hours' => 24,
        'wallet_lock_ttl_seconds' => 2,
        // How long a payment waits for another on the same wallet before answering "busy".
        'wallet_lock_wait_seconds' => 3,
    ],

    // Top-up packs (decision D-04): the paid amount is in USD cents; the bonus is in basis points of the credits bought.
    'topup' => [
        'packs' => [
            ['amount_minor' => 500, 'bonus_bps' => 0],
            ['amount_minor' => 1000, 'bonus_bps' => 0],
            ['amount_minor' => 2500, 'bonus_bps' => 400],
            ['amount_minor' => 5000, 'bonus_bps' => 1000],
        ],
        'methods' => ['card', 'crypto'],
    ],

    'subscriptions' => [
        'period_days' => [30, 90, 180],
        'past_due_grace_days' => 3,
        'renewal_batch_size' => 500,
    ],

    'identity' => [
        'max_active_devices' => 3,
        'password_min_length' => 12,
        // SEC-04: a sensitive change (payout method, new factor, consent) needs a factor confirmed this recently.
        'step_up_minutes' => 10,
        // Time allowed between the password and the second factor at login.
        'mfa_challenge_minutes' => 5,
        'recovery_codes' => 10,
        // Sign-up email one-time codes (decision D-12, in place of the phone code).
        'email_code' => [
            'digits' => 6,
            'ttl_minutes' => 10,
            'max_attempts' => 5,
            'resend_seconds' => 60,
        ],
        'username_change_days' => 30,
    ],

    'creators' => [
        // Decision D-09: the categories shown on the screens. Editable; stored as the key.
        'categories' => [
            'music' => 'Music',
            'comedy' => 'Comedy',
            'fitness' => 'Fitness',
            'art' => 'Art',
            'lifestyle' => 'Lifestyle',
        ],
        // Handles that would clash with app paths or impersonate the platform.
        'reserved_handles' => [
            'about', 'account', 'admin', 'api', 'app', 'billing', 'creator', 'creators',
            'explore', 'fanfolio', 'feed', 'help', 'login', 'logout', 'messages',
            'moderator', 'privacy', 'records-notice', 'root', 'security', 'settings',
            'signup', 'staff', 'studio', 'support', 'system', 'terms', 'wallet', 'webhooks',
        ],
    ],

    // Filament panel colours (Studio and Admin, dark theme). Must equal docs/design-system/tokens.json;
    // an architecture test checks this. Views never hard-code colours.
    'design' => [
        'brand' => '#e8a33d',
        'danger' => '#f0525b',
        'warning' => '#f5d06b',
        'success' => '#34c47c',
        // The panels' initials avatar (no outside avatar service).
        'surface-raised' => '#1e1e28',
        'ink' => '#f5f3ef',
    ],

    // The creator /studio panel (Filament). Approved creators with MFA only.
    'studio' => [
        'path' => 'studio',
    ],

    // M4 PR 4: posts (Content module).
    'content' => [
        'caption_max_chars' => 2000,
    ],

    // SEC-15: the /admin panel. Staff only, MFA always, from allowed addresses only.
    'admin' => [
        'path' => 'admin',
        // Comma-separated IPs or CIDR ranges. Empty means no address is allowed, except in local and testing.
        'ip_allowlist' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('FANFOLIO_ADMIN_IP_ALLOWLIST', ''))))),
        // SSO provider is undecided (CLAUDE.md open decisions). When switched on, the panel stays
        // closed until an SSO driver confirms the session.
        'sso_required' => (bool) env('FANFOLIO_ADMIN_SSO_REQUIRED', false),
    ],

    // SEC-01: two years, the minimum for the HSTS preload list.
    'security' => [
        'hsts_max_age' => 63072000,
    ],

    'media' => [
        'signed_url_ttl_seconds' => 60,
        // Spec "Direct upload": each pre-signed part URL is valid 15 minutes. Parts are
        // signed only when the browser is ready to send them (D-29), so long uploads never
        // meet an expired URL.
        'upload_url_ttl_minutes' => 15,
        'software_drm_max_height' => 480,

        // M4 PR 3, spec "Transcode": an H.264 + AAC ladder from 240p to 1080p, by the
        // picture's short side, never above the source. Height => video kbit/s.
        'ladder' => [240 => 400, 360 => 800, 480 => 1400, 720 => 2800, 1080 => 5000],
        // Locally the ladder stops at 480p to spare memory (plan "Pipeline" step 3).
        'max_height' => (int) env('FANFOLIO_MEDIA_MAX_HEIGHT', 1080),
        // Photos become a one-frame video (spec), in these sizes.
        'photo_heights' => [480, 1080],
        'photo_kbps' => 2000,
        'audio_kbps' => 128,
        'x264_preset' => env('FANFOLIO_MEDIA_X264_PRESET', 'veryfast'),
        // Every segment starts on a keyframe at the same times in every rendition and in
        // both A/B variants (D-26), so the edge can swap them segment by segment.
        'keyframe_seconds' => 2,
        'segment_seconds' => 4,
        // PSSH boxes Shaka Packager writes. "CommonSystem" is what clear-key reads; the
        // DRM provider (not chosen) will name its systems here.
        'protection_systems' => env('FANFOLIO_MEDIA_PROTECTION_SYSTEMS', 'CommonSystem'),
        // A 20 GB 4K original packaged twice takes hours; the media queue connection's
        // retry_after (config/queue.php) is longer than this.
        'processing_timeout_seconds' => 21600,

        // D-29: generous limits so creators can upload high-quality originals.
        'limits' => [
            'video_bytes' => 20 * 1024 * 1024 * 1024,
            'image_bytes' => 200 * 1024 * 1024,
            'audio_bytes' => 2 * 1024 * 1024 * 1024,
            'files_per_post' => 50,
        ],

        // Multipart uploads straight to the ingest bucket. S3 and R2 allow at most
        // 10,000 parts, so 64 MB parts cover any file under the limits above.
        'upload_part_bytes' => 64 * 1024 * 1024,
        'upload_parts_per_request' => 10,
        // Uploads still unfinished after this long are aborted and their parts deleted.
        'stale_upload_hours' => 24,

        // What a creator may upload, by file extension. The real type is read from the
        // file's bytes by the scan (M4 PR 2) before anything is processed.
        'types' => [
            'video' => ['mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm', 'mkv' => 'video/x-matroska'],
            'image' => ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'heic' => 'image/heic', 'heif' => 'image/heif', 'avif' => 'image/avif'],
            'audio' => ['mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'wav' => 'audio/wav', 'flac' => 'audio/flac', 'ogg' => 'audio/ogg'],
        ],

        // D-08: where published profile photos and covers are read from (the CDN domain of
        // the public-images bucket; locally MinIO's public bucket).
        'public_images_url' => env('R2_PUBLIC_IMAGES_URL', 'http://localhost:9000/fanfolio-public-images'),

        // Cloudflare R2 in production, MinIO locally (S3-compatible). Secrets come from the
        // environment, filled by the secrets manager.
        'storage' => [
            'endpoint' => env('R2_ENDPOINT'),
            // Where browsers send upload parts. Inside Docker the app reaches MinIO as
            // minio:9000 and the browser as localhost:9000; on R2 both are the same.
            'browser_endpoint' => env('R2_BROWSER_ENDPOINT', env('R2_ENDPOINT')),
            'access_key_id' => env('R2_ACCESS_KEY_ID'),
            'secret_access_key' => env('R2_SECRET_ACCESS_KEY'),
            'region' => env('R2_REGION', 'auto'),
            'path_style' => (bool) env('R2_PATH_STYLE', true),
            'buckets' => [
                'ingest' => env('R2_BUCKET_INGEST', 'fanfolio-ingest'),
                'quarantine' => env('R2_BUCKET_QUARANTINE', 'fanfolio-quarantine'),
                'media' => env('R2_BUCKET_MEDIA', 'fanfolio-media'),
                'cold' => env('R2_BUCKET_COLD', 'fanfolio-cold'),
                'public_images' => env('R2_BUCKET_PUBLIC_IMAGES', 'fanfolio-public-images'),
            ],
        ],
    ],

    'collaborations' => [
        'invite_ttl_days' => 7,
    ],

    'legal' => [
        'credit_refund_policy' => '[CREDIT REFUND POLICY]',
        'legal_text' => '[LEGAL TEXT]',
    ],

    // D-16: areas that refuse a VPN or proxy. Each switch is changed with two-admin approval
    // on Fees & settings (M3 PR 7). Top-ups check it from M3 PR 2; the others as they are built.
    'network_risk' => [
        'refuse' => [
            'staff_sign_in' => true,
            'creator_kyc' => true,
            'payouts' => true,
            'topups' => true,
        ],
    ],

    // D-21: the currencies a fan can see next to credits. Display only.
    'display_currencies' => ['USD', 'KES'],

    // Gateway drivers. Only "fake" exists until a provider is chosen (see CLAUDE.md open decisions).
    // A fake driver refuses to run in production.
    'drivers' => [
        'topup' => env('FANFOLIO_TOPUP_DRIVER', 'fake'),
        // Answers chargeback cases at the top-up processor (not chosen).
        'disputes' => env('FANFOLIO_DISPUTES_DRIVER', 'fake'),
        'payout' => [
            'bank' => env('FANFOLIO_PAYOUT_BANK_DRIVER', 'fake'),
            'usdt' => env('FANFOLIO_PAYOUT_USDT_DRIVER', 'fake'),
            'paxum' => env('FANFOLIO_PAYOUT_PAXUM_DRIVER', 'fake'),
        ],
        'fx' => env('FANFOLIO_FX_DRIVER', 'fake'),
        'kyc' => env('FANFOLIO_KYC_DRIVER', 'fake'),
        'sms' => env('FANFOLIO_SMS_DRIVER', 'fake'),
        // "hibp" is the Pwned Passwords range API (k-anonymity, no account or key).
        'breached_passwords' => env('FANFOLIO_BREACHED_PASSWORDS_DRIVER', 'fake'),
        // D-16: VPN and proxy detection; the IP-reputation provider is not chosen.
        'network_risk' => env('FANFOLIO_NETWORK_RISK_DRIVER', 'fake'),
        'drm' => env('FANFOLIO_DRM_DRIVER', 'fake'),
        'malware' => env('FANFOLIO_MALWARE_DRIVER', 'fake'),
        'abuse_hash' => env('FANFOLIO_ABUSE_HASH_DRIVER', 'fake'),
        'classifier' => env('FANFOLIO_CLASSIFIER_DRIVER', 'fake'),
        // D-26: the forensic A/B watermark; an invisible-watermark vendor is not chosen.
        'forensic_marker' => env('FANFOLIO_FORENSIC_MARKER_DRIVER', 'fake'),
        'leak_crawler' => env('FANFOLIO_LEAK_CRAWLER_DRIVER', 'fake'),
    ],

    // Decision D-14: development shortcuts (any email code, a stand-in KYC capture page,
    // "continue on this computer", fanfolio:dev-staff). Honoured only with APP_ENV=local;
    // the app refuses to boot in production with it on (App\Support\DevMode).
    'dev_mode' => (bool) env('FANFOLIO_DEV_MODE', false),

    // Settings for the fake drivers only (local and testing).
    'fake' => [
        'kyc_outcome' => env('FANFOLIO_FAKE_KYC_OUTCOME', 'pass'),
        'webhook_secret' => env('FANFOLIO_FAKE_WEBHOOK_SECRET'),
        'fx_rates' => [
            'USD:KES' => 130_000_000,
        ],
        // Addresses the fake NetworkRiskCheck treats as a VPN or proxy (D-16).
        'anonymised_ips' => [],
        // Known-safe test hashes the fake AbuseHashMatcher treats as a match (SEC-09), for
        // local walk-throughs. Comma-separated SHA-256 or perceptual hashes; never real list data.
        'abuse_hashes' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('FANFOLIO_FAKE_ABUSE_HASHES', ''))))),
    ],

];
