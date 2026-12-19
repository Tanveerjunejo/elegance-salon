<?php
require 'includes/auth.php';
if (!is_logged_in()) {
    http_response_code(403);
    exit;
}

$u = $_SESSION['user'];
$where = '1';
$p = [];
if ($u['role'] === 'customer') {
    $where = 'a.customer_id = ?';
    $p[] = (int)$u['id'];
} elseif ($u['role'] === 'stylist') {
    $where = 't.user_id = ?';
    $p[] = (int)$u['id'];
}

$st = $pdo->prepare(
    "SELECT a.id, a.appt_date, a.appt_time, a.status, COALESCE(NULLIF(a.duration_min, 0), s.duration_min, 60) AS duration_min,
            s.name svc, c.full_name cust, su.full_name stylist
     FROM appointments a
     JOIN services s ON s.id = a.service_id
     JOIN staff t ON t.id = a.staff_id
     JOIN users su ON su.id = t.user_id
     JOIN users c ON c.id = a.customer_id
     WHERE a.status IN ('pending','approved') AND a.appt_date >= CURDATE() AND $where
     ORDER BY a.appt_date, a.appt_time"
);
$st->execute($p);

$salonName = get_setting($pdo, 'salon_name', SITE_NAME);
$salonAddress = str_replace([',', ';'], ['\,', '\;'], get_setting($pdo, 'salon_address', 'Shop 12, DHA, Karachi'));
$tzName = env_val('APP_TIMEZONE', 'Asia/Karachi');
$tzObj = new DateTimeZone($tzName);

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="elegance-appointments.ics"');

$o = [
    'BEGIN:VCALENDAR',
    'VERSION:2.0',
    'PRODID:-//' . str_replace(['/', "\r", "\n"], ' ', $salonName) . '//Appointments//EN',
    'CALSCALE:GREGORIAN',
    'METHOD:PUBLISH',
    'X-WR-CALNAME:' . $salonName . ' Appointments',
    'X-WR-TIMEZONE:' . $tzName,
];

foreach ($st->fetchAll() as $a) {
    $startDt = new DateTime($a['appt_date'] . ' ' . $a['appt_time'], $tzObj);
    $endDt = (clone $startDt)->modify('+' . max(15, (int)$a['duration_min']) . ' minutes');
    $startUtc = (clone $startDt)->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    $endUtc = (clone $endDt)->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    $icsStatus = $a['status'] === 'approved' ? 'CONFIRMED' : 'TENTATIVE';
    $summary = str_replace([',', ';', "\r", "\n"], [' ', ' ', ' ', ' '], $a['svc'] . ' - ' . $a['cust']);
    $desc = str_replace(["\r", "\n", ',', ';'], [' ', ' ', '\,', '\;'], "Stylist: {$a['stylist']} | Status: {$a['status']} | Ref #{$a['id']}");

    $o = array_merge($o, [
        'BEGIN:VEVENT',
        'UID:appt' . (int)$a['id'] . '@elegancesalon',
        'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        'DTSTART:' . $startUtc,
        'DTEND:' . $endUtc,
        'STATUS:' . $icsStatus,
        'SUMMARY:' . $summary,
        'DESCRIPTION:' . $desc,
        'LOCATION:' . $salonAddress,
        'END:VEVENT',
    ]);
}
$o[] = 'END:VCALENDAR';
echo implode("\r\n", $o) . "\r\n";
