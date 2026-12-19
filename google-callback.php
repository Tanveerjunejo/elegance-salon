<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/google_calendar.php';

$oauthState = $_SESSION['google_oauth_state'] ?? null;
unset($_SESSION['google_oauth_state']);

$stateParam = trim((string)($_GET['state'] ?? ''));
$codeParam = trim((string)($_GET['code'] ?? ''));
$errorParam = trim((string)($_GET['error'] ?? ''));

if (!$oauthState || empty($oauthState['state']) || time() > ($oauthState['expires'] ?? 0) || $stateParam === '' || !hash_equals($oauthState['state'], $stateParam)) {
    http_response_code(400);
    die('Invalid or expired Google OAuth state. Please log in and try connecting again.');
}

$userId = (int)$oauthState['user_id'];
$role = (string)($oauthState['role'] ?? 'customer');
$returnTo = safe_local_path((string)($oauthState['return_to'] ?? ''), dashboard_for($role));

if (!is_logged_in() || (int)$_SESSION['user']['id'] !== $userId) {
    redirect_to(BASE_URL . '/login.php?notice=login_required');
}

$redirectBack = function () use ($returnTo) {
    redirect_to($returnTo);
};

if ($errorParam !== '') {
    flash('Google Calendar connection cancelled or denied: ' . $errorParam, 'warning');
    $redirectBack();
}

if ($codeParam === '' || !google_is_configured()) {
    flash('Google OAuth authorization code missing or integration not configured.', 'danger');
    $redirectBack();
}

$tokenRes = google_exchange_auth_code($codeParam);
if (!$tokenRes['ok'] || empty($tokenRes['data']['access_token'])) {
    $errMsg = $tokenRes['data']['error_description'] ?? $tokenRes['data']['error'] ?? $tokenRes['raw'] ?? 'Token exchange failed';
    flash('Could not connect Google Calendar: ' . $errMsg, 'danger');
    $redirectBack();
}

$email = google_fetch_account_email((string)$tokenRes['data']['access_token']);
google_save_user_tokens($pdo, $userId, $tokenRes['data'], $email);

$syncedCount = 0;
try {
    if ($role === 'customer') {
        $st = $pdo->prepare("SELECT id FROM appointments WHERE customer_id = ? AND status IN ('pending','approved') AND appt_date >= CURDATE()");
        $st->execute([$userId]);
    } elseif ($role === 'stylist') {
        $st = $pdo->prepare("SELECT a.id FROM appointments a JOIN staff s ON s.id = a.staff_id WHERE s.user_id = ? AND a.status IN ('pending','approved') AND a.appt_date >= CURDATE()");
        $st->execute([$userId]);
    } else {
        $st = $pdo->query("SELECT id FROM appointments WHERE status IN ('pending','approved') AND appt_date >= CURDATE() LIMIT 50");
    }
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $aid) {
        $r = google_sync_appointment($pdo, (int)$aid);
        if (!empty($r['synced'])) $syncedCount++;
    }
} catch (Throwable $e) {

}

flash('Google Calendar connected' . ($email ? " ({$email})" : '') . "! Synced {$syncedCount} upcoming appointment(s).");
$redirectBack();
