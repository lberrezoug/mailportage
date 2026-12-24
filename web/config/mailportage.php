<?php

return [
    'schema' => env('MP_SCHEMA_FILE', base_path('../database/schema.sql')),

    // Public half of the master key. The private half only exists on the copy service.
    'master_public_key' => env('MP_MASTER_PUBLIC_KEY', ''),

    // Address of the reverse proxy, so that the real visitor address is known.
    'trusted_proxies' => array_values(array_filter(explode(',', (string) env('MP_TRUSTED_PROXIES', '')))),

    'languages' => ['en' => 'English', 'fr' => 'Français'],
];
