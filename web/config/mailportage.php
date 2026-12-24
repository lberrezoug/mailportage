<?php

// "gateway" is the address of the Docker host, as this container sees it.
$gateway = function (): string {
    foreach (@file('/proc/net/route') ?: [] as $line) {
        $f = preg_split('/\s+/', trim($line)) ?: [];
        if (($f[1] ?? '') === '00000000' && strlen($f[2] ?? '') === 8 && $f[2] !== '00000000') {
            return implode('.', array_map('hexdec', array_reverse(str_split($f[2], 2))));
        }
    }

    return '';
};

return [
    'schema' => env('MP_SCHEMA_FILE', base_path('../database/schema.sql')),

    // Public half of the master key. The private half only exists on the copy service.
    'master_public_key' => env('MP_MASTER_PUBLIC_KEY', ''),

    // Address of the reverse proxy, and nothing wider: whoever is trusted here can claim any visitor address.
    'trusted_proxies' => array_values(array_filter(array_map(
        fn (string $a): string => trim($a) === 'gateway' ? $gateway() : trim($a), explode(',', (string) env('MP_TRUSTED_PROXIES', ''))))),

    // Replaced by the settings of the service, when they are filled in.
    'operator_name' => '',

    'languages' => ['en' => 'English', 'fr' => 'Français'],
];
