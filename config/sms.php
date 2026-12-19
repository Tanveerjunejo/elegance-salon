<?php

require_once __DIR__ . '/config.php';

if (!defined('SMS_PROVIDER')) {
    define('SMS_PROVIDER', strtolower(trim(env_val('SMS_PROVIDER', ''))));
    define('SMS_SENDER_ID', env_val('SMS_SENDER_ID', 'Elegance'));
    define('TWILIO_ACCOUNT_SID', env_val('TWILIO_ACCOUNT_SID', ''));
    define('TWILIO_AUTH_TOKEN', env_val('TWILIO_AUTH_TOKEN', ''));
    define('TWILIO_FROM_NUMBER', env_val('TWILIO_FROM_NUMBER', ''));
    define('VONAGE_API_KEY', env_val('VONAGE_API_KEY', ''));
    define('VONAGE_API_SECRET', env_val('VONAGE_API_SECRET', ''));
    define('SMS_GATEWAY_URL', env_val('SMS_GATEWAY_URL', ''));
    define('SMS_API_KEY', env_val('SMS_API_KEY', ''));
    define('SMS_HTTP_METHOD', strtoupper(env_val('SMS_HTTP_METHOD', 'POST')));
}
