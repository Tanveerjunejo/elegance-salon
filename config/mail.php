<?php

require_once __DIR__ . '/config.php';

if (!defined('MAIL_HOST')) {
    $mailHost = trim(env_val('MAIL_HOST', ''));
    $mailPort = (int)env_val('MAIL_PORT', '587');
    if ($mailPort <= 0 || $mailPort > 65535) {
        $mailPort = 587;
    }

    $mailSecure = strtolower(trim(env_val('MAIL_SECURE', 'tls')));
    if (in_array($mailSecure, ['starttls', 'tls'], true)) {
        $mailSecure = 'tls';
    } elseif (in_array($mailSecure, ['ssl', 'smtps'], true)) {
        $mailSecure = 'ssl';
    } else {
        $mailSecure = '';
    }
    if ($mailPort === 465 && $mailSecure === 'tls') {
        $mailSecure = 'ssl';
    } elseif ($mailPort === 587 && $mailSecure === 'ssl') {
        $mailSecure = 'tls';
    }

    $mailUser = trim(env_val('MAIL_USER', ''));
    $mailPass = env_val('MAIL_PASS', '');
    if (stripos($mailHost, 'gmail') !== false || stripos($mailHost, 'google') !== false) {

        $mailPass = str_replace(' ', '', $mailPass);
    }

    $authRaw = strtolower(trim(env_val('MAIL_AUTH', 'true')));
    $mailAuth = !in_array($authRaw, ['0', 'false', 'no', 'off'], true);

    $mailFrom = trim(env_val('MAIL_FROM', ''));
    if ($mailFrom === '' || stripos($mailFrom, 'elegance.test') !== false) {

        $mailFrom = filter_var($mailUser, FILTER_VALIDATE_EMAIL) ? $mailUser : 'no-reply@localhost.localdomain';
    }

    define('MAIL_HOST', $mailHost);
    define('MAIL_PORT', $mailPort);
    define('MAIL_SECURE', $mailSecure);
    define('MAIL_AUTH', $mailAuth);
    define('MAIL_USER', $mailUser);
    define('MAIL_PASS', $mailPass);
    define('MAIL_FROM', $mailFrom);
    define('MAIL_FROM_NAME', trim(env_val('MAIL_FROM_NAME', '')) !== '' ? trim(env_val('MAIL_FROM_NAME', '')) : SITE_NAME);
    define('MAIL_TIMEOUT', max(5, min(60, (int)env_val('MAIL_TIMEOUT', '15'))));

    define('MAIL_VERIFY_PEER', !in_array(strtolower(trim(env_val('MAIL_VERIFY_PEER', 'true'))), ['0', 'false', 'no', 'off'], true));
}
