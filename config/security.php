<?php

$rawProxies = trim((string) env('TRUSTED_PROXIES', '127.0.0.1,::1'));

if ($rawProxies === '*') {
    $trustedProxies = '*';
} elseif ($rawProxies === '') {
    $trustedProxies = ['127.0.0.1', '::1'];
} else {
    $trustedProxies = array_values(array_filter(array_map('trim', explode(',', $rawProxies))));
}

return [
    'trusted_proxies' => $trustedProxies,
];