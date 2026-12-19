<?php
require_once __DIR__ . '/../includes/appointments_helper.php';

header('Content-Type: application/json; charset=utf-8');

$staffId = (int)($_GET['staff_id'] ?? 0);
$date = trim((string)($_GET['date'] ?? ''));
$serviceId = (int)($_GET['service_id'] ?? 0);
$excludeId = (int)($_GET['exclude_id'] ?? 0);
$allowPast = !empty($_GET['allow_past']);

if ($staffId <= 0 || !DateTime::createFromFormat('Y-m-d', $date)) {
    echo '[]';
    exit;
}

$durationMin = 60;
if ($serviceId > 0) {
    $st = $pdo->prepare('SELECT duration_min FROM services WHERE id = ?');
    $st->execute([$serviceId]);
    $d = $st->fetchColumn();
    if ($d !== false && (int)$d > 0) {
        $durationMin = (int)$d;
    }
} elseif ($excludeId > 0) {
    $st = $pdo->prepare('SELECT COALESCE(NULLIF(a.duration_min, 0), s.duration_min, 60) FROM appointments a JOIN services s ON s.id = a.service_id WHERE a.id = ?');
    $st->execute([$excludeId]);
    $d = $st->fetchColumn();
    if ($d !== false && (int)$d > 0) {
        $durationMin = (int)$d;
    }
}

$slots = get_available_slots($pdo, $staffId, $date, $durationMin, $excludeId, $allowPast);
echo json_encode($slots);
