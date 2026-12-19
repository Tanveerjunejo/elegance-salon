<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/google_calendar.php';

require_role(['admin', 'receptionist', 'stylist', 'customer']);

$user = current_user();
$role = $user['role'];

$defaultReturn = match ($role) {
    'customer' => BASE_URL . '/dashboard.php',
    'stylist' => BASE_URL . '/admin/stylist.php',
    default => BASE_URL . '/admin/calendar.php',
};

$ret = trim((string)($_GET['return'] ?? ''));
$returnTo = safe_local_path($ret, $defaultReturn);

if (!google_is_configured()) {
    flash('Google Calendar API credentials are not configured yet. Please set GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in .env (see config/google.php).', 'warning');
    redirect_to($returnTo);
}

$state = bin2hex(random_bytes(24));
$_SESSION['google_oauth_state'] = [
    'state' => $state,
    'user_id' => (int)$user['id'],
    'role' => $role,
    'return_to' => $returnTo,
    'expires' => time() + 600,
];

header('Location: ' . google_build_auth_url($state));
exit;
