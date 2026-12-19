<?php

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/appointments_helper.php';

if (PHP_SAPI !== 'cli') {
    $providedKey = (string)($_SERVER['HTTP_X_CRON_KEY'] ?? $_GET['key'] ?? '');
    if ($providedKey === '' && !empty($_SERVER['HTTP_AUTHORIZATION']) && stripos($_SERVER['HTTP_AUTHORIZATION'], 'Bearer ') === 0) {
        $providedKey = trim(substr($_SERVER['HTTP_AUTHORIZATION'], 7));
    }
    if (CRON_KEY === '' || strlen(CRON_KEY) < 12) {
        http_response_code(403);
        die('Forbidden: CRON_KEY is not configured in .env (or use CLI).');
    }
    if ($providedKey === '' || !hash_equals(CRON_KEY, $providedKey)) {
        http_response_code(403);
        die('Forbidden.');
    }
}

$remStats = process_appointment_reminders($pdo, 3);

$low = $pdo->query('SELECT name, quantity FROM inventory WHERE quantity <= reorder_level')->fetchAll(PDO::FETCH_ASSOC);
$due = (int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE status IN ('approved','completed') AND payment_status <> 'paid'")->fetchColumn();

$autoPOs = auto_generate_purchase_orders($pdo, 'cron');

$todayStr = date('Y-m-d');
$lastAlertDate = get_setting($pdo, 'last_admin_alert_date', '');
$adminNotified = false;

if (($low || $due) && $lastAlertDate !== $todayStr) {
    $adm = $pdo->query("SELECT id, email FROM users WHERE role='admin'")->fetchAll();
    $body = 'Low stock: ' . ($low ? implode(', ', array_map(fn($l) => $l['name'] . ' (' . $l['quantity'] . ')', $low)) : 'none') . "\nPending payments: $due";
    foreach ($adm as $a) {
        $mErr = null;
        $sent = notify($a['email'], 'Salon alerts: low stock / pending payments', $body, false, $mErr);
        log_notification_delivery($pdo, null, (int)$a['id'], 'email', $a['email'], 'admin_daily_alert', 'Salon alerts', $sent ? 'sent' : (!mail_is_configured() ? 'not_configured' : 'failed'), $mErr);
    }
    if ($low) {
        create_notification($pdo, null, 'admin', 'Low Inventory Alert', count($low) . ' item(s) at or below reorder level: ' . implode(', ', array_column($low, 'name')), 'inventory', 'purchase.php');
    }
    if ($due) {
        create_notification($pdo, null, 'admin', 'Pending Payments Alert', "{$due} appointment(s) have unpaid or partial balances.", 'payment', 'payments.php?due=1');
    }
    set_setting($pdo, 'last_admin_alert_date', $todayStr);
    $adminNotified = true;
}

log_activity($pdo, 'cron_reminders', 'system', null, "Processed: {$remStats['processed']}, Email OK/Fail: {$remStats['email_sent']}/{$remStats['email_failed']}, SMS OK/Fail: {$remStats['sms_sent']}/{$remStats['sms_failed']}, Staff OK/Fail: {$remStats['staff_sent']}/{$remStats['staff_failed']}");
echo "Reminders processed: {$remStats['processed']} (Email sent: {$remStats['email_sent']}, failed: {$remStats['email_failed']}; SMS sent: {$remStats['sms_sent']}, failed: {$remStats['sms_failed']}; Staff sent: {$remStats['staff_sent']}, failed: {$remStats['staff_failed']}). Alerts: " . count($low) . " low-stock items, $autoPOs purchase order(s) auto-generated, $due pending payments." . ($adminNotified ? " Admin summary processed." : " Daily admin summary already processed today.") . "\n";
