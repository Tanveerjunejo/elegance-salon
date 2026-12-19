<?php

(function () {
    $envFile = dirname(__DIR__) . '/.env';
    if (!is_file($envFile) || !is_readable($envFile)) {
        return;
    }
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }
        $key = trim(substr($line, 0, $pos));
        $val = trim(substr($line, $pos + 1));
        if ($key === '') {
            continue;
        }
        if (strlen($val) >= 2 && (($val[0] === '"' && $val[strlen($val) - 1] === '"') || ($val[0] === "'" && $val[strlen($val) - 1] === "'"))) {
            $val = substr($val, 1, -1);
        }
        if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
            putenv($key . '=' . $val);
            $_ENV[$key] = $val;
        }
    }
})();

if (!function_exists('env_val')) {
    function env_val(string $key, string $default = ''): string
    {
        $v = getenv($key);
        if ($v !== false) {
            return (string)$v;
        }
        if (array_key_exists($key, $_ENV)) {
            return (string)$_ENV[$key];
        }
        return $default;
    }
}

date_default_timezone_set(env_val('APP_TIMEZONE', 'Asia/Karachi'));

define('DB_HOST', env_val('DB_HOST', 'localhost'));
define('DB_NAME', env_val('DB_NAME', 'elegance_salon'));
define('DB_USER', env_val('DB_USER', 'root'));
define('DB_PASS', env_val('DB_PASS', ''));
define('SITE_NAME', 'Elegance Salon');
define('CRON_KEY', trim(env_val('CRON_KEY', '')));

define('BASE_URL', (function () {
    $root = str_replace('\\', '/', rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/\\'));
    $here = str_replace('\\', '/', dirname(__DIR__));
    $computedBase = $root !== '' ? rtrim(str_replace($root, '', $here), '/') : '/elegance-salon';
    if ($computedBase === $here) {
        $computedBase = '/elegance-salon';
    }
    return $computedBase;
})());

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

if (ob_get_level() === 0) {
    ob_start();
}

define('SESSION_IDLE_SECONDS', 7200);
define('SESSION_ABSOLUTE_SECONDS', 43200);

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
               || (($_SERVER['SERVER_PORT'] ?? '') == 443)
               || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.gc_maxlifetime', (string)SESSION_ABSOLUTE_SECONDS);

    session_name('ELEGANCESESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}
