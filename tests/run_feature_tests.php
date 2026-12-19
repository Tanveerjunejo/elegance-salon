<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI only.');
}

$BASE = rtrim(getenv('TEST_BASE_URL') ?: 'http://localhost/elegance-salon-fixed%20(2)/elegance-salon', '/');
require_once __DIR__ . '/../includes/db.php';

$results = [];
function assert_ok(string $name, bool $cond, string $detail = ''): void {
    global $results;
    $results[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
    echo ($cond ? "[PASS] " : "[FAIL] ") . $name . ($detail !== '' ? " :: $detail" : "") . "\n";
}

class HttpClient {
    public string $cookieFile;

    public function __construct(string $name) {
        $this->cookieFile = sys_get_temp_dir() . '/elegance_test_' . $name . '_' . uniqid() . '.cookies';
    }
    public function __destruct() {
        if (is_file($this->cookieFile)) @unlink($this->cookieFile);
    }

    public function req(string $method, string $url, array $post = [], bool $follow = true): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => 'EleganceAuditTest/3.0',
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hdrSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $finalUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        return ['code' => $code, 'headers' => substr($raw, 0, $hdrSize), 'body' => substr($raw, $hdrSize), 'url' => $finalUrl];
    }

    public function extractCsrf(string $html): string {
        if (preg_match('/name="csrf"\s+value="([^"]+)"/', $html, $m)) return $m[1];
        if (preg_match('/value="([^"]+)"\s+name="csrf"/', $html, $m)) return $m[1];
        return '';
    }

    public function login(string $baseUrl, string $email, string $password): bool {
        $r1 = $this->req('GET', $baseUrl . '/login.php');
        $r2 = $this->req('POST', $baseUrl . '/login.php', [
            'csrf' => $this->extractCsrf($r1['body']),
            'email' => $email,
            'password' => $password,
        ]);
        return $r2['code'] === 200 && strpos($r2['url'], 'login.php') === false;
    }
}

$tag = 'FT' . substr(uniqid(), -6);
$cust = 'tanveerhussainjunejo93+customer@gmail.com';

echo "=== A. SUBMIT FEEDBACK ===\n";
$pub = new HttpClient('fb');
$r = $pub->req('GET', $BASE . '/feedback.php');
$csrf = $pub->extractCsrf($r['body']);
assert_ok("Feedback form renders with CSRF token", $csrf !== '');
$pub->req('POST', $BASE . '/feedback.php', ['csrf' => $csrf, 'name' => 'Test Reviewer', 'email' => 'tester@example.com', 'rating' => 5, 'message' => "Great salon experience $tag - lovely staff."]);
$st = $pdo->prepare("SELECT COUNT(*) FROM feedback WHERE type='feedback' AND message LIKE ?");
$st->execute(["%$tag%"]);
assert_ok("Submitted feedback is stored", (int)$st->fetchColumn() === 1);
$bad = $pub->req('POST', $BASE . '/feedback.php', ['csrf' => 'wrong', 'name' => 'x', 'rating' => 5, 'message' => "csrf test $tag"]);
$st->execute(["%csrf test $tag%"]);
assert_ok("Feedback without valid CSRF is rejected", (int)$st->fetchColumn() === 0);
$admin = new HttpClient('admin');
assert_ok("Admin login", $admin->login($BASE, 'tanveerhussainjunejo93+admin@gmail.com', 'Pass@1234'));
assert_ok("Admin sees feedback in moderation list", strpos($admin->req('GET', $BASE . '/admin/feedback.php?status=pending')['body'], $tag) !== false);

echo "\n=== B. CONTACT US ===\n";
$c = $pub->req('GET', $BASE . '/contact.php')['body'];
foreach (['dev_org_email' => 'Email Address', 'dev_org_address' => 'Physical Address', 'dev_org_phone' => 'Contact Number'] as $k => $label) {
    $v = (string)$pdo->query("SELECT setting_value FROM settings WHERE setting_key='$k'")->fetchColumn();
    assert_ok("Contact Us shows developer $label", $v !== '' && strpos($c, htmlspecialchars($v, ENT_QUOTES)) !== false);
}

echo "\n=== C. BOOKING + EMAIL CONFIRMATION, RESCHEDULE, CANCEL, iCAL ===\n";
$cu = new HttpClient('cust');
assert_ok("Customer login", $cu->login($BASE, $cust, 'Pass@1234'));
$uid = (int)$pdo->query("SELECT id FROM users WHERE email='$cust'")->fetchColumn();
$pdo->prepare("DELETE FROM appointments WHERE customer_id = ?")->execute([$uid]);
$serviceId = (int)$pdo->query("SELECT id FROM services WHERE is_available=1 ORDER BY id LIMIT 1")->fetchColumn();
$slotsFound = [];
for ($d = 2; $d <= 14 && count($slotsFound) < 2; $d++) {
    $date = date('Y-m-d', strtotime("+$d day"));
    foreach ([1, 2, 3, 4] as $staffId) {
        $s = json_decode($cu->req('GET', $BASE . "/api/slots.php?staff_id=$staffId&date=$date&service_id=$serviceId")['body'], true);
        if (is_array($s) && count($s) >= 2) {
            $times = array_map(fn($x) => is_array($x) ? ($x['time'] ?? $x['value'] ?? '') : $x, $s);
            $slotsFound = ['date' => $date, 'staff' => $staffId, 'times' => array_values(array_filter($times))];
            break 2;
        }
    }
}
assert_ok("Available time slots are listed for a service", !empty($slotsFound) && count($slotsFound['times']) >= 2);
if (!empty($slotsFound)) {
    @unlink(__DIR__ . '/../storage/sms.log');
    $f = $cu->req('GET', $BASE . '/book.php');
    $cu->req('POST', $BASE . '/book.php', ['csrf' => $cu->extractCsrf($f['body']), 'service_id' => $serviceId, 'staff_id' => $slotsFound['staff'], 'date' => $slotsFound['date'], 'time' => $slotsFound['times'][0], 'notes' => "test $tag"]);
    $ap = $pdo->prepare("SELECT id, status, appt_date, appt_time FROM appointments WHERE customer_id=? AND notes LIKE ?");
    $ap->execute([$uid, "%$tag%"]);
    $appt = $ap->fetch();
    assert_ok("Customer can book an appointment", (bool)$appt);
    if ($appt) {
        $ical = $cu->req('GET', $BASE . '/ical.php');
        assert_ok("iCal export contains the appointment", strpos($ical['body'], 'BEGIN:VCALENDAR') !== false && strpos($ical['body'], 'BEGIN:VEVENT') !== false);
        $dash = $cu->req('GET', $BASE . '/dashboard.php');
        $cu->req('POST', $BASE . '/dashboard.php', ['csrf' => $cu->extractCsrf($dash['body']), 'do' => 'move', 'id' => $appt['id'], 'date' => $slotsFound['date'], 'time' => $slotsFound['times'][1]]);
        $ap->execute([$uid, "%$tag%"]);
        $moved = $ap->fetch();
        assert_ok("Customer can reschedule the appointment", substr($moved['appt_time'], 0, 5) === substr($slotsFound['times'][1], 0, 5));
        $dash = $cu->req('GET', $BASE . '/dashboard.php');
        $cu->req('POST', $BASE . '/dashboard.php', ['csrf' => $cu->extractCsrf($dash['body']), 'do' => 'cancel', 'id' => $appt['id']]);
        $ap->execute([$uid, "%$tag%"]);
        assert_ok("Customer can cancel the appointment", $ap->fetch()['status'] === 'cancelled');
        $catch = getenv('TEST_MAIL_CATCH_FILE');
        if ($catch && is_file($catch)) {
            $mail = (string)file_get_contents($catch);
            assert_ok("Booking confirmation email delivered to customer", strpos($mail, "TO:['$cust']") !== false && strpos($mail, 'Booking request received') !== false);
            assert_ok("Reschedule + cancellation emails delivered", strpos($mail, 'Appointment rescheduled') !== false && strpos($mail, 'Appointment cancelled') !== false);
        } else {
            echo "   (skipped email delivery assertions: set TEST_MAIL_CATCH_FILE to a local SMTP catcher dump)\n";
        }
    }
}

echo "\n=== D. AUTOMATIC PURCHASE ORDERS ===\n";
$pdo->exec("DELETE FROM purchase_orders");
$pdo->exec("UPDATE inventory SET quantity = 20, reorder_level = 5 WHERE id = 1");
$pdo->exec("UPDATE inventory SET quantity = 30, reorder_level = 5 WHERE id <> 1 AND quantity <= reorder_level");
$cnt = fn() => (int)$pdo->query("SELECT COUNT(*) FROM purchase_orders WHERE item_id = 1 AND status = 'pending'")->fetchColumn();
assert_ok("No PO while stock is healthy", $cnt() === 0);
$pg = $admin->req('GET', $BASE . '/admin/purchase.php');
$admin->req('POST', $BASE . '/admin/purchase.php', ['csrf' => $admin->extractCsrf($pg['body']), 'do' => 'use', 'item_id' => 1, 'qty' => 5, 'note' => "usage $tag"]);
assert_ok("No PO while stock still above reorder level (15 left)", $cnt() === 0);
$pg = $admin->req('GET', $BASE . '/admin/purchase.php');
$admin->req('POST', $BASE . '/admin/purchase.php', ['csrf' => $admin->extractCsrf($pg['body']), 'do' => 'use', 'item_id' => 1, 'qty' => 11, 'note' => "usage2 $tag"]);
assert_ok("Purchase order is AUTOMATICALLY created when stock hits reorder level", $cnt() === 1);
$po = $pdo->query("SELECT qty, unit_cost FROM purchase_orders WHERE item_id = 1")->fetch();
assert_ok("Auto PO qty tops stock up to 2x reorder level (10-4=6)", (int)$po['qty'] === 6 && (float)$po['unit_cost'] > 0);
$pg = $admin->req('GET', $BASE . '/admin/purchase.php');
$admin->req('POST', $BASE . '/admin/purchase.php', ['csrf' => $admin->extractCsrf($pg['body']), 'do' => 'use', 'item_id' => 1, 'qty' => 1, 'note' => "usage3 $tag"]);
assert_ok("No duplicate PO while one is already open", $cnt() === 1);
$pdo->exec("UPDATE inventory SET quantity = 2 WHERE id = 2");
$pdo->exec("DELETE FROM purchase_orders WHERE item_id = 2");
$out = shell_exec('php ' . escapeshellarg(__DIR__ . '/../cron_reminders.php') . ' 2>&1');
assert_ok("Cron job runs and auto-generates POs", strpos((string)$out, 'auto-generated') !== false && (int)$pdo->query("SELECT COUNT(*) FROM purchase_orders WHERE item_id = 2")->fetchColumn() === 1, trim((string)$out));
assert_ok("Admin was alerted about low stock / auto POs", (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE category='inventory'")->fetchColumn() > 0);

echo "\n=== E. CALENDAR, REPORTS, INVOICE, ADMIN PANEL ===\n";
foreach (['/admin/calendar.php' => 200, '/admin/reports.php' => 200, '/admin/payments.php' => 200, '/admin/staff.php' => 200, '/admin/crud.php?m=customers' => 200, '/admin/crud.php?m=inventory' => 200, '/admin/crud.php?m=suppliers' => 200, '/admin/notifications.php' => 200, '/admin/settings.php' => 200, '/admin/tasks.php' => 200] as $p => $code) {
    $r = $admin->req('GET', $BASE . $p);
    assert_ok("Admin page $p loads without PHP errors", $r['code'] === $code && !preg_match('/(Fatal error|Warning:|Notice:|Parse error|Uncaught)/', $r['body']));
}

$failed = count(array_filter($results, fn($x) => !$x['ok']));
echo "\nSUMMARY: " . (count($results) - $failed) . " / " . count($results) . " assertions passed.\n";
exit($failed ? 1 : 0);
