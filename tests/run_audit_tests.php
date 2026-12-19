<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI only.');
}

$BASE = rtrim(getenv('TEST_BASE_URL') ?: 'http://localhost/elegance-salon-fixed%20(2)/elegance-salon', '/');
require_once __DIR__ . '/../includes/db.php';

$results = [];

function mail_transcript(): string {
    $catch = getenv('TEST_MAIL_CATCH_FILE');
    $raw = ($catch && is_file($catch))
        ? (string)file_get_contents($catch)
        : (string)(@file_get_contents(__DIR__ . '/../storage/mail.log') ?: '');

    $raw = str_replace(["=\r\n", "=\n"], '', $raw);
    return str_replace('=3D', '=', $raw);
}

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

echo "=== 1. PUBLIC PAGES & PHP ERROR CHECK ===\n";
$pub = new HttpClient('pub');
$publicPages = [
    '/index.php', '/about.php', '/services.php', '/service-details.php?id=1',
    '/pricing.php', '/team.php', '/team-details.php?id=1', '/gallery.php',
    '/video-gallery.php', '/blog.php', '/blog-details.php?id=1', '/faq.php',
    '/contact.php', '/feedback.php', '/login.php', '/register.php', '/forgot-password.php'
];
foreach ($publicPages as $p) {
    $r = $pub->req('GET', $BASE . $p);
    $hasPhpErr = (bool)preg_match('/(Fatal error|Parse error|Warning:|Notice:|Uncaught PDOException)/i', $r['body']);
    assert_ok("Public GET $p", $r['code'] === 200 && !$hasPhpErr, "HTTP {$r['code']}");
}
$r404 = $pub->req('GET', $BASE . '/404.php');
assert_ok("Public GET /404.php returns 404", $r404['code'] === 404);
assert_ok("Contact Us renders Application-Developing Org section", strpos($pub->req('GET', $BASE . '/contact.php')['body'], 'Application-Developing Organization') !== false);
assert_ok("About Us renders Mission & Vision", strpos($pub->req('GET', $BASE . '/about.php')['body'], 'Our Mission') !== false);

echo "\n=== 2. SECURITY & DIRECT ACCESS CHECKS ===\n";
$anon = new HttpClient('anon');
foreach (['/.htaccess', '/.env.example', '/.gitignore', '/setup.php', '/config/config.php', '/storage/mail.log', '/database.sql', '/README.txt', '/migrations/003_master_completion.sql', '/tests/run_audit_tests.php'] as $secPath) {
    $r = $anon->req('GET', $BASE . $secPath);
    assert_ok("Blocked direct HTTP access to $secPath", $r['code'] === 403, "HTTP {$r['code']}");
}
assert_ok("CRON blocked without key", $anon->req('GET', $BASE . '/cron_reminders.php')['code'] === 403);
assert_ok("CRON rejects hardcoded 'elegance_cron'", $anon->req('GET', $BASE . '/cron_reminders.php?key=elegance_cron')['code'] === 403);
assert_ok("CRON rejects hardcoded 'CHANGE_ME'", $anon->req('GET', $BASE . '/cron_reminders.php?key=CHANGE_ME')['code'] === 403);

foreach (['/admin/index.php', '/admin/appointments.php', '/admin/payments.php', '/admin/sales.php', '/admin/leaves.php', '/admin/reports.php', '/admin/settings.php', '/admin/backups.php', '/admin/tasks.php', '/admin/stylist.php', '/admin/profile.php', '/dashboard.php', '/book.php'] as $prot) {
    $r = $anon->req('GET', $BASE . $prot, [], false);
    $blocked = $r['code'] === 302 || $r['code'] === 401 || $r['code'] === 403;
    assert_ok("Unauthenticated access gated on $prot", $blocked);
}
assert_ok("Unauthenticated ical.php returns 403", $anon->req('GET', $BASE . '/ical.php')['code'] === 403);

echo "\n=== 3. ROLE-BASED AUTH, SESSIONS & RBAC ===\n";
$admin = new HttpClient('admin');
assert_ok("Admin login", $admin->login($BASE, 'tanveerhussainjunejo93+admin@gmail.com', 'Pass@1234'));
assert_ok("Admin access admin/index.php", strpos($admin->req('GET', $BASE . '/admin/index.php')['body'], 'Admin Dashboard') !== false);
assert_ok("Admin access admin/sales.php", strpos($admin->req('GET', $BASE . '/admin/sales.php')['body'], 'New Product Sale') !== false);
assert_ok("Admin access admin/leaves.php", strpos($admin->req('GET', $BASE . '/admin/leaves.php')['body'], 'Scheduled Leaves') !== false);
assert_ok("Admin access admin/reports.php", strpos($admin->req('GET', $BASE . '/admin/reports.php')['body'], 'Reports &amp; Analytics') !== false);
assert_ok("Admin access admin/settings.php", strpos($admin->req('GET', $BASE . '/admin/settings.php')['body'], 'Application-Developing Organization') !== false);
assert_ok("Admin access admin/backups.php", strpos($admin->req('GET', $BASE . '/admin/backups.php')['body'], 'Database Backup Management') !== false);
assert_ok("Admin access admin/profile.php", strpos($admin->req('GET', $BASE . '/admin/profile.php')['body'], 'Change Password') !== false);

$secondTab = new HttpClient('second_tab');
copy($admin->cookieFile, $secondTab->cookieFile);
$rTab = $secondTab->req('GET', $BASE . '/admin/index.php', [], false);
assert_ok("Second tab / copied URL stays logged in", $rTab['code'] === 200 && strpos($rTab['body'], 'Admin Dashboard') !== false);
assert_ok("Protected pages send no-store cache headers", stripos($rTab['headers'], 'no-store') !== false);

$loggedOut = new HttpClient('logout_check');
copy($admin->cookieFile, $loggedOut->cookieFile);
$loggedOut->req('GET', $BASE . '/logout.php');
$rAfter = $loggedOut->req('GET', $BASE . '/admin/index.php', [], false);
assert_ok("After logout protected page redirects to login", $rAfter['code'] === 302 && strpos($rAfter['headers'], 'login.php') !== false);

$forged = new HttpClient('forged');
file_put_contents($forged->cookieFile, "# Netscape HTTP Cookie File\nlocalhost\tFALSE\t/\tFALSE\t0\tELEGANCESESSID\tforgedsessionid1234567890abcdef\n");
assert_ok("Forged session cookie gets no access", $forged->req('GET', $BASE . '/admin/index.php', [], false)['code'] === 302);

assert_ok("Admin re-login after logout-session test", $admin->login($BASE, 'tanveerhussainjunejo93+admin@gmail.com', 'Pass@1234'));

$recep = new HttpClient('recep');
assert_ok("Receptionist login", $recep->login($BASE, 'tanveerhussainjunejo93+reception@gmail.com', 'Pass@1234'));
assert_ok("Receptionist access admin/index.php", strpos($recep->req('GET', $BASE . '/admin/index.php')['body'], 'Receptionist Dashboard') !== false);
assert_ok("Receptionist access admin/sales.php", strpos($recep->req('GET', $BASE . '/admin/sales.php')['body'], 'New Product Sale') !== false);
$rRecepRep = $recep->req('GET', $BASE . '/admin/reports.php');
assert_ok("Receptionist blocked from admin/reports.php", strpos($rRecepRep['body'], 'Receptionist Dashboard') !== false && strpos($rRecepRep['body'], 'Collected revenue trend') === false);
assert_ok("Receptionist blocked from admin/settings.php", strpos($recep->req('GET', $BASE . '/admin/settings.php')['body'], 'Application-Developing Organization') === false);

$stylist = new HttpClient('stylist');
assert_ok("Stylist login", $stylist->login($BASE, 'tanveerhussainjunejo93+ayesha@gmail.com', 'Pass@1234'));
assert_ok("Stylist access admin/stylist.php", strpos($stylist->req('GET', $BASE . '/admin/stylist.php')['body'], 'My assigned tasks') !== false);
assert_ok("Stylist blocked from admin/payments.php", strpos($stylist->req('GET', $BASE . '/admin/payments.php')['body'], 'Appointments Billing') === false);
assert_ok("Stylist blocked from admin/sales.php", strpos($stylist->req('GET', $BASE . '/admin/sales.php')['body'], 'New Product Sale') === false);

$cust = new HttpClient('cust');
assert_ok("Customer login", $cust->login($BASE, 'tanveerhussainjunejo93+customer@gmail.com', 'Pass@1234'));
assert_ok("Customer access dashboard.php", strpos($cust->req('GET', $BASE . '/dashboard.php')['body'], 'My Profile, Preferences') !== false);
assert_ok("Customer blocked from admin/index.php", strpos($cust->req('GET', $BASE . '/admin/index.php')['body'], 'Admin Dashboard') === false);

echo "\n=== 4. LOGIN RATE LIMITING ===\n";
$rl = new HttpClient('rl');
for ($i = 1; $i <= 5; $i++) {
    $g = $rl->req('GET', $BASE . '/login.php');
    $rl->req('POST', $BASE . '/login.php', ['csrf' => $rl->extractCsrf($g['body']), 'email' => 'ratelimit@elegance.test', 'password' => 'WrongPass1']);
}
$g6 = $rl->req('GET', $BASE . '/login.php');
$r6 = $rl->req('POST', $BASE . '/login.php', ['csrf' => $rl->extractCsrf($g6['body']), 'email' => 'ratelimit@elegance.test', 'password' => 'WrongPass1']);
assert_ok("6th login attempt rate-limited", strpos($r6['body'], 'Too many failed login attempts') !== false);
$pdo->exec("DELETE FROM login_attempts WHERE email = 'ratelimit@elegance.test'");

echo "\n=== 5. BOOKING, LEAVES/BREAKS, PAYMENTS, COMMISSIONS & NO-SHOW ===\n";
$testDate = date('Y-m-d', strtotime('next wednesday +21 days'));

$lvPage = $admin->req('GET', $BASE . '/admin/leaves.php');
$lvRes = $admin->req('POST', $BASE . '/admin/leaves.php', [
    'csrf' => $admin->extractCsrf($lvPage['body']),
    'do' => 'create',
    'staff_id' => 1,
    'leave_date' => $testDate,
    'type' => 'break',
    'start_time' => '12:00',
    'end_time' => '13:00',
    'reason' => 'AUDIT_BREAK_BLOCK',
]);
$testLeaveId = (int)$pdo->query("SELECT id FROM staff_leaves WHERE reason = 'AUDIT_BREAK_BLOCK' ORDER BY id DESC LIMIT 1")->fetchColumn();
assert_ok("Admin created staff break/blocked window", $testLeaveId > 0, $testLeaveId > 0 ? '' : substr(strip_tags($lvRes['body']), 0, 300));

$slotsWithBreak = json_decode($anon->req('GET', $BASE . "/api/slots.php?staff_id=1&service_id=1&date=$testDate")['body'], true);
assert_ok("Blocked break window 12:00 excluded from api/slots.php", is_array($slotsWithBreak) && !in_array('12:00', $slotsWithBreak, true));

$bookPage = $cust->req('GET', $BASE . '/book.php');
$bBreak = $cust->req('POST', $BASE . '/book.php', [
    'csrf' => $cust->extractCsrf($bookPage['body']),
    'service_id' => 1,
    'staff_id' => 1,
    'date' => $testDate,
    'time' => '12:00',
    'notes' => 'SHOULD_FAIL_BREAK',
]);
assert_ok("Booking during staff break rejected", strpos(strtolower($bBreak['body']), 'break') !== false, substr(preg_replace('/\s+/', ' ', strip_tags($bBreak['body'])), 0, 500));

$bookPage2 = $cust->req('GET', $BASE . '/book.php');
$bRes = $cust->req('POST', $BASE . '/book.php', [
    'csrf' => $cust->extractCsrf($bookPage2['body']),
    'service_id' => 1,
    'staff_id' => 1,
    'date' => $testDate,
    'time' => '11:00',
    'notes' => 'AUDIT_TEST_BOOKING',
]);
$testApptId = (int)$pdo->query("SELECT id FROM appointments WHERE notes = 'AUDIT_TEST_BOOKING' ORDER BY id DESC LIMIT 1")->fetchColumn();
assert_ok("Customer created valid booking", $testApptId > 0, substr(preg_replace('/\s+/', ' ', strip_tags($bRes['body'])), 0, 500));

$admApptPage = $admin->req('GET', $BASE . '/admin/appointments.php');
$admin->req('POST', $BASE . '/admin/appointments.php', [
    'csrf' => $admin->extractCsrf($admApptPage['body']),
    'do' => 'status',
    'id' => $testApptId,
    'status' => 'completed',
]);
$payPage = $admin->req('GET', $BASE . '/admin/payments.php');
$admin->req('POST', $BASE . '/admin/payments.php', [
    'csrf' => $admin->extractCsrf($payPage['body']),
    'do' => 'pay',
    'id' => $testApptId,
    'amount' => '2260',
    'discount' => '0',
    'method' => 'cash',
    'pay_status' => 'completed',
]);
$commRows = $pdo->query("SELECT COUNT(*), MAX(status), MAX(commission_amount) FROM staff_commissions WHERE appointment_id = $testApptId")->fetch(PDO::FETCH_NUM);
assert_ok("Completed & paid appointment creates single commission entry", (int)$commRows[0] === 1 && $commRows[1] === 'eligible' && (float)$commRows[2] > 0);

$admApptPage2 = $admin->req('GET', $BASE . '/admin/appointments.php');
$admin->req('POST', $BASE . '/admin/appointments.php', [
    'csrf' => $admin->extractCsrf($admApptPage2['body']),
    'do' => 'status',
    'id' => $testApptId,
    'status' => 'no_show',
]);
$commRev = $pdo->query("SELECT status FROM staff_commissions WHERE appointment_id = $testApptId")->fetchColumn();
assert_ok("No-show status reverses commission eligibility", $commRev === 'reversed');

echo "\n=== 6. PRODUCT SALES POS, IDEMPOTENCY, INVOICE & REFUND ===\n";
$invItemId = 1;
$stockBefore = (int)$pdo->query("SELECT quantity FROM inventory WHERE id = $invItemId")->fetchColumn();
$salesPage = $admin->req('GET', $BASE . '/admin/sales.php');
preg_match('/name="sale_token"\s+value="([^"]+)"/', $salesPage['body'], $tm);
$saleToken = $tm[1] ?? bin2hex(random_bytes(8));
$saleCsrf = $admin->extractCsrf($salesPage['body']);

$saleRes = $admin->req('POST', $BASE . '/admin/sales.php', [
    'csrf' => $saleCsrf,
    'do' => 'create_sale',
    'sale_token' => $saleToken,
    'customer_id' => 0,
    'customer_name' => 'Audit POS Buyer',
    'customer_phone' => '03001112233',
    'item_id' => [$invItemId],
    'qty' => [2],
    'discount' => '0',
    'paid_amount' => '3164',
    'method' => 'cash',
]);
$testSaleId = (int)$pdo->query("SELECT id FROM product_sales WHERE customer_name = 'Audit POS Buyer' ORDER BY id DESC LIMIT 1")->fetchColumn();
$stockAfterSale = (int)$pdo->query("SELECT quantity FROM inventory WHERE id = $invItemId")->fetchColumn();
assert_ok("Product sale created & stock deducted", $testSaleId > 0 && $stockAfterSale === $stockBefore - 2, substr(preg_replace('/\s+/', ' ', strip_tags($saleRes['body'])), 0, 700));

$salesPageRetry = $admin->req('GET', $BASE . '/admin/sales.php');
$saleRes = $admin->req('POST', $BASE . '/admin/sales.php', [
    'csrf' => $admin->extractCsrf($salesPageRetry['body']),
    'do' => 'create_sale',
    'sale_token' => $saleToken,
    'customer_id' => 0,
    'customer_name' => 'Audit POS Buyer',
    'item_id' => [$invItemId],
    'qty' => [2],
    'discount' => '0',
    'paid_amount' => '3164',
    'method' => 'cash',
]);
$stockAfterRetry = (int)$pdo->query("SELECT quantity FROM inventory WHERE id = $invItemId")->fetchColumn();
assert_ok("Retried sale_token prevents duplicate stock deduction", $stockAfterRetry === $stockAfterSale);

$saleInv = $admin->req('GET', $BASE . "/admin/invoice.php?sale_id=$testSaleId");
assert_ok("Product sale invoice renders cleanly", $saleInv['code'] === 200 && strpos($saleInv['body'], 'PRODUCT SALE INVOICE') !== false && strpos($saleInv['body'], 'Audit POS Buyer') !== false);

$salesPage2 = $admin->req('GET', $BASE . '/admin/sales.php');
$admin->req('POST', $BASE . '/admin/sales.php', [
    'csrf' => $admin->extractCsrf($salesPage2['body']),
    'do' => 'refund_sale',
    'sale_id' => $testSaleId,
]);
$stockAfterRefund = (int)$pdo->query("SELECT quantity FROM inventory WHERE id = $invItemId")->fetchColumn();
assert_ok("Product sale refund restores inventory stock", $stockAfterRefund === $stockBefore);

echo "\n=== 7. REMINDER DELIVERY FAILURE TRACKING ===\n";
$remTestDate = date('Y-m-d', strtotime('+1 day'));
$pdo->prepare("INSERT INTO appointments (customer_id, service_id, staff_id, appt_date, appt_time, duration_min, price, status) VALUES (3, 1, 1, ?, '15:00:00', 60, 2000, 'approved')")
    ->execute([$remTestDate]);
$testRemApptId = (int)$pdo->lastInsertId();
$notPage = $admin->req('GET', $BASE . '/admin/notifications.php');
$admin->req('POST', $BASE . '/admin/notifications.php', [
    'csrf' => $admin->extractCsrf($notPage['body']),
    'do' => 'run_reminders',
]);
$remRow = $pdo->query("SELECT reminder_sent_at, email_reminder_status, sms_reminder_status, staff_reminder_status, reminder_retry_count FROM appointments WHERE id = $testRemApptId")->fetch();

$remChannelsOk = $remRow
    && in_array($remRow['email_reminder_status'], ['sent', 'skipped'], true)
    && in_array($remRow['sms_reminder_status'], ['sent', 'skipped'], true)
    && in_array($remRow['staff_reminder_status'], ['sent', 'skipped'], true);
assert_ok(
    "A failed email/SMS delivery is NEVER recorded as a sent reminder",
    $remRow && ($remChannelsOk ? $remRow['reminder_sent_at'] !== null : $remRow['reminder_sent_at'] === null),
    "email={$remRow['email_reminder_status']} sms={$remRow['sms_reminder_status']} staff={$remRow['staff_reminder_status']} sent_at=" . var_export($remRow['reminder_sent_at'], true)
);
assert_ok("One reminder run increments the retry counter at most once", $remRow && (int)$remRow['reminder_retry_count'] <= 1, "retries: " . (int)($remRow['reminder_retry_count'] ?? -1));

$remStaffRow = $pdo->query("SELECT staff_reminder_status, staff_reminder_error FROM appointments WHERE id = $testRemApptId")->fetch();
assert_ok(
    "Staff reminder attempted for the assigned stylist (not left pending)",
    $remStaffRow && in_array($remStaffRow['staff_reminder_status'], ['sent', 'failed', 'skipped'], true),
    (string)($remStaffRow['staff_reminder_status'] ?? 'missing')
);
$staffLogCount = (int)$pdo->query("SELECT COUNT(*) FROM notification_logs WHERE appointment_id = $testRemApptId AND event_type = 'reminder_staff'")->fetchColumn();
assert_ok("Staff reminder delivery is logged in notification_logs", $staffLogCount >= 1, "rows: $staffLogCount");
$staffUserIdForRem = (int)$pdo->query("SELECT u.id FROM appointments a JOIN staff stf ON stf.id = a.staff_id JOIN users u ON u.id = stf.user_id WHERE a.id = $testRemApptId")->fetchColumn();
$staffInApp = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = $staffUserIdForRem AND title LIKE 'Appointment reminder%'")->fetchColumn();
assert_ok("Stylist receives an in-app appointment reminder", $staffInApp >= 1, "rows: $staffInApp");
assert_ok("Failed staff reminder does NOT falsely mark reminder_sent_at", $remRow && $remRow['reminder_sent_at'] === null);

echo "\n=== 8. HASHED PASSWORD RESET, SESSION INVALIDATION & CHANGE PASSWORD ===\n";
$regClient = new HttpClient('reg');
$regEmail = 'audittest' . time() . '@gmail.com';
$regGet = $regClient->req('GET', $BASE . '/register.php');
$regClient->req('POST', $BASE . '/register.php', [
    'csrf' => $regClient->extractCsrf($regGet['body']),
    'name' => 'Audit User',
    'email' => $regEmail,
    'phone' => '03009998877',
    'password' => 'AuditPass1',
    'password2' => 'AuditPass1',
]);
$uReg = $pdo->query("SELECT id, verification_token FROM users WHERE email = " . $pdo->quote($regEmail))->fetch();
$mailLog = mail_transcript();
preg_match_all('/verify-email\.php\?token=([a-f0-9]{64})/', html_entity_decode($mailLog), $verifyMatches);
$verifyToken = end($verifyMatches[1]) ?: '';
assert_ok("Verification email contains a secure raw token", $verifyToken !== '' && hash('sha256', $verifyToken) === $pdo->query("SELECT verification_token_hash FROM users WHERE email = " . $pdo->quote($regEmail))->fetchColumn());
$regClient->req('GET', $BASE . '/verify-email.php?token=' . urlencode($verifyToken));
assert_ok("Verified test customer login", $regClient->login($BASE, $regEmail, 'AuditPass1'));

$dashGet = $regClient->req('GET', $BASE . '/dashboard.php');
$regClient->req('POST', $BASE . '/dashboard.php', [
    'csrf' => $regClient->extractCsrf($dashGet['body']),
    'do' => 'change_password',
    'current_password' => 'AuditPass1',
    'new_password' => 'AuditPass2',
    'confirm_password' => 'AuditPass2',
]);
$svAfterChg = (int)$pdo->query("SELECT session_version FROM users WHERE id = " . (int)$uReg['id'])->fetchColumn();
assert_ok("Customer password change increments session_version", $svAfterChg === 2);

$fpClient = new HttpClient('fp');
$fpGet = $fpClient->req('GET', $BASE . '/forgot-password.php');
$fpPost = $fpClient->req('POST', $BASE . '/forgot-password.php', [
    'csrf' => $fpClient->extractCsrf($fpGet['body']),
    'email' => $regEmail,
]);
$mailLog = mail_transcript();
preg_match_all('/reset-password\.php\?token=([a-f0-9]{64})/', html_entity_decode($mailLog), $resetMatches);
$rawToken = end($resetMatches[1]) ?: '';
$storedTok = $pdo->query("SELECT token FROM password_resets WHERE email = " . $pdo->quote($regEmail) . " ORDER BY id DESC LIMIT 1")->fetchColumn();
assert_ok("Password reset token stored as SHA-256 hash in DB", $rawToken !== '' && $storedTok === hash('sha256', $rawToken));

$rpGet = $fpClient->req('GET', $BASE . '/reset-password.php?token=' . urlencode($rawToken));
$fpClient->req('POST', $BASE . '/reset-password.php', [
    'csrf' => $fpClient->extractCsrf($rpGet['body']),
    'token' => $rawToken,
    'password' => 'AuditPass3',
    'password2' => 'AuditPass3',
]);

$oldSess = $regClient->req('GET', $BASE . '/dashboard.php');
assert_ok("Old session invalidated after password reset", strpos($oldSess['url'], 'login.php') !== false);
assert_ok("Login succeeds with reset password", $fpClient->login($BASE, $regEmail, 'AuditPass3'));

$reuseGet = $fpClient->req('GET', $BASE . '/reset-password.php?token=' . urlencode($rawToken));
assert_ok("Used password reset link is rejected", strpos($reuseGet['body'], 'invalid, has expired, or has already been used') !== false);

$expiredToken = str_repeat('f', 64);
$pdo->prepare('INSERT INTO password_resets (email, token, expires_at, used_at) VALUES (?, ?, DATE_SUB(NOW(), INTERVAL 1 HOUR), NULL)')
    ->execute([$regEmail, $expiredToken]);
$expiredGet = $fpClient->req('GET', $BASE . '/reset-password.php?token=' . urlencode($expiredToken));
assert_ok("Expired password reset link is rejected", strpos($expiredGet['body'], 'invalid, has expired, or has already been used') !== false);

$smtpSettingsGet = $admin->req('GET', $BASE . '/admin/settings.php');
$smtpSettingsPost = $admin->req('POST', $BASE . '/admin/settings.php', [
    'csrf' => $admin->extractCsrf($smtpSettingsGet['body']),
    'test_smtp' => '1',
    'test_email' => 'tanveerhussainjunejo93+admin@gmail.com',
]);
assert_ok("SMTP test reports unconfigured state or successful delivery", strpos($smtpSettingsPost['body'], 'Local Log Mode') !== false || strpos($smtpSettingsPost['body'], 'Test email accepted') !== false);

echo "\n=== 9. CSV EXPORTS (ALL 7 TYPES) ===\n";
foreach (['appointments', 'payments', 'product_sales', 'staff', 'inventory', 'usage', 'purchase_orders'] as $csvType) {
    $csvRes = $admin->req('GET', $BASE . "/admin/reports.php?export=csv&type=$csvType&from=2020-01-01&to=" . date('Y-m-d'));
    assert_ok("CSV export ($csvType)", $csvRes['code'] === 200 && strpos($csvRes['headers'], 'text/csv') !== false && strlen($csvRes['body']) > 10);
}

echo "\n=== CLEANUP TEST ARTIFACTS ===\n";
if ($testApptId > 0) {
    $pdo->exec("DELETE FROM staff_commissions WHERE appointment_id = $testApptId");
    $pdo->exec("DELETE FROM payments WHERE appointment_id = $testApptId");
    $pdo->exec("DELETE FROM appointments WHERE id = $testApptId");
}
if ($testRemApptId > 0) {
    $pdo->exec("DELETE FROM notification_logs WHERE appointment_id = $testRemApptId");
    $pdo->exec("DELETE FROM sms_logs WHERE appointment_id = $testRemApptId");
    $pdo->exec("DELETE FROM notifications WHERE title LIKE 'Appointment reminder%' AND message LIKE '%appointment #{$testRemApptId})%'");
    $pdo->exec("DELETE FROM appointments WHERE id = $testRemApptId");
}
if ($testLeaveId > 0) $pdo->exec("DELETE FROM staff_leaves WHERE id = $testLeaveId");
if ($testSaleId > 0) {
    $pdo->exec("DELETE FROM inventory_history WHERE action_type IN ('product_sale','sale_refund') AND ref_id = $testSaleId");
    $pdo->exec("DELETE FROM product_sales WHERE id = $testSaleId");
}
$pdo->exec("DELETE FROM users WHERE email = " . $pdo->quote($regEmail));
$pdo->exec("DELETE FROM password_resets WHERE email = " . $pdo->quote($regEmail));
$pdo->exec("DELETE FROM activity_logs WHERE details LIKE '%AUDIT_%' OR details LIKE '%audittest_%' OR details LIKE '%ratelimit@%'");

$passed = count(array_filter($results, fn($r) => $r['ok']));
$total = count($results);
echo "\nSUMMARY: $passed / $total assertions passed.\n";
exit($passed === $total ? 0 : 1);
