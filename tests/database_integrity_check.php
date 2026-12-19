<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI only.');
}

require_once __DIR__ . '/../includes/db.php';

$expectedTables = [
    'activity_logs', 'appointments', 'backup_logs', 'blog_posts', 'categories',
    'feedback', 'google_calendar_events', 'google_tokens', 'inv_categories',
    'inventory', 'inventory_history', 'login_attempts', 'newsletter',
    'notification_logs', 'notifications', 'packages', 'password_resets',
    'payments', 'product_sale_items', 'product_sale_payments', 'product_sales',
    'purchase_orders', 'services', 'settings', 'sms_logs', 'staff',
    'staff_commissions', 'staff_leaves', 'staff_schedules', 'staff_services',
    'staff_tasks', 'stock_usage', 'suppliers', 'users',
];

$actualTables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$missing = array_diff($expectedTables, $actualTables);
$pass = 0;
$fail = 0;

$check = function (string $label, bool $ok, string $info = '') use (&$pass, &$fail) {
    if ($ok) $pass++; else $fail++;
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . ($info !== '' ? " :: $info" : '') . "\n";
};

$check('All 34 expected tables exist', empty($missing), empty($missing) ? count($actualTables) . ' tables' : 'Missing: ' . implode(', ', $missing));

$negStock = (int)$pdo->query('SELECT COUNT(*) FROM inventory WHERE quantity < 0')->fetchColumn();
$check('Zero negative inventory stock rows', $negStock === 0, "Found $negStock");

$dupComm = (int)$pdo->query('SELECT COUNT(*) FROM (SELECT appointment_id FROM staff_commissions GROUP BY appointment_id HAVING COUNT(*) > 1) x')->fetchColumn();
$check('Zero duplicate commission rows per appointment', $dupComm === 0, "Found $dupComm");

$orphanAppts = (int)$pdo->query('SELECT COUNT(*) FROM appointments a LEFT JOIN users u ON u.id = a.customer_id LEFT JOIN staff s ON s.id = a.staff_id WHERE u.id IS NULL OR s.id IS NULL')->fetchColumn();
$check('Zero orphan appointments', $orphanAppts === 0, "Found $orphanAppts");

$orphanPay = (int)$pdo->query('SELECT COUNT(*) FROM payments p LEFT JOIN appointments a ON a.id = p.appointment_id WHERE a.id IS NULL')->fetchColumn();
$check('Zero orphan payments', $orphanPay === 0, "Found $orphanPay");

$orphanSaleItems = (int)$pdo->query('SELECT COUNT(*) FROM product_sale_items i LEFT JOIN product_sales s ON s.id = i.sale_id WHERE s.id IS NULL')->fetchColumn();
$check('Zero orphan product sale items', $orphanSaleItems === 0, "Found $orphanSaleItems");

$doubleBooked = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT staff_id, appt_date, appt_time FROM appointments WHERE status NOT IN ('cancelled','rejected','no_show') GROUP BY staff_id, appt_date, appt_time HAVING COUNT(*) > 1) d")->fetchColumn();
$check('Zero double-booked active appointments', $doubleBooked === 0, "Found $doubleBooked");

$badReminders = (int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE reminder_sent_at IS NOT NULL AND (email_reminder_status = 'failed' OR sms_reminder_status = 'failed')")->fetchColumn();
$check('Zero failed reminders falsely marked as sent', $badReminders === 0, "Found $badReminders");

echo "\nDB INTEGRITY SUMMARY: $pass passed, $fail failed.\n";
exit($fail === 0 ? 0 : 1);
