<?php
// push notification credentials (docs/server/push.md) — keep the secrets in .env, not here

return [
    // FCM: the path of a service-account JSON file; empty — pushes are printed to STDERR
    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS', ''),
    ],
    // Web Push / UnifiedPush: the key pair from `phpn push:vapid`
    'vapid' => [
        'public' => env('VAPID_PUBLIC_KEY', ''),
        'private' => env('VAPID_PRIVATE_KEY', ''),
        'subject' => env('VAPID_SUBJECT', 'mailto:admin@example.com'),
    ],
];
