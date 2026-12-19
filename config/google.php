<?php

require_once __DIR__ . '/config.php';

if (!defined('GOOGLE_CLIENT_ID')) {
    define('GOOGLE_CLIENT_ID', trim(env_val('GOOGLE_CLIENT_ID', '')));
    define('GOOGLE_CLIENT_SECRET', trim(env_val('GOOGLE_CLIENT_SECRET', '')));
    define('GOOGLE_REDIRECT_URI', trim(env_val('GOOGLE_REDIRECT_URI', '')));
    define('GOOGLE_TIMEZONE', env_val('GOOGLE_TIMEZONE', 'Asia/Karachi'));
}

function google_redirect_uri(): string
{
    if (GOOGLE_REDIRECT_URI !== '') {
        return GOOGLE_REDIRECT_URI;
    }
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $base = defined('BASE_URL') ? BASE_URL : '/elegance-salon';
    return rtrim($protocol . '://' . $host . $base, '/') . '/google-callback.php';
}

function google_is_configured(): bool
{
    return GOOGLE_CLIENT_ID !== '' && GOOGLE_CLIENT_SECRET !== '';
}
