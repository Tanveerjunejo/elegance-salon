<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/google_calendar.php';

function get_staff_shift_windows(PDO $pdo, int $staffId, string $date): array
{
    $ts = strtotime($date);
    if ($ts === false) {
        return [];
    }
    $stAct = $pdo->prepare('SELECT is_active, work_start, work_end FROM staff WHERE id = ?');
    $stAct->execute([$staffId]);
    $staffRow = $stAct->fetch();
    if (!$staffRow || !(int)($staffRow['is_active'] ?? 1)) {
        return [];
    }

    $weekday = (int)date('N', $ts);

    $hasSchedulesSt = $pdo->prepare('SELECT COUNT(*) FROM staff_schedules WHERE staff_id = ?');
    $hasSchedulesSt->execute([$staffId]);
    $hasCustomSchedules = (int)$hasSchedulesSt->fetchColumn() > 0;

    if ($hasCustomSchedules) {
        $st = $pdo->prepare('SELECT start_time, end_time FROM staff_schedules WHERE staff_id = ? AND weekday = ? ORDER BY start_time');
        $st->execute([$staffId, $weekday]);
        $rows = $st->fetchAll();
        $windows = [];
        foreach ($rows as $r) {
            $windows[] = [
                'start' => substr($r['start_time'], 0, 5),
                'end' => substr($r['end_time'], 0, 5),
            ];
        }
        return $windows;
    }

    if ($weekday === 7) {
        return [];
    }
    return [[
        'start' => substr($staffRow['work_start'], 0, 5),
        'end' => substr($staffRow['work_end'], 0, 5),
    ]];
}

function get_staff_blocked_windows(PDO $pdo, int $staffId, string $date, bool &$isFullDayLeave = false): array
{
    $isFullDayLeave = false;
    $blocked = [];

    $st = $pdo->prepare('SELECT break_start, break_end FROM staff WHERE id = ?');
    $st->execute([$staffId]);
    if ($sRow = $st->fetch()) {
        if (!empty($sRow['break_start']) && !empty($sRow['break_end']) && $sRow['break_end'] > $sRow['break_start']) {
            $b1 = strtotime($date . ' ' . $sRow['break_start']);
            $b2 = strtotime($date . ' ' . $sRow['break_end']);
            if ($b1 !== false && $b2 !== false && $b2 > $b1) {
                $blocked[] = [$b1, $b2, 'scheduled break'];
            }
        }
    }

    try {
        $lvSt = $pdo->prepare("SELECT start_time, end_time, type, reason FROM staff_leaves WHERE staff_id = ? AND leave_date = ? AND status = 'approved'");
        $lvSt->execute([$staffId, $date]);
        foreach ($lvSt->fetchAll() as $lv) {
            if (empty($lv['start_time']) || empty($lv['end_time'])) {
                $isFullDayLeave = true;
                return $blocked;
            }
            $l1 = strtotime($date . ' ' . $lv['start_time']);
            $l2 = strtotime($date . ' ' . $lv['end_time']);
            if ($l1 !== false && $l2 !== false && $l2 > $l1) {
                $lbl = ($lv['type'] ?? 'leave') === 'break' ? 'break' : (($lv['type'] ?? '') === 'blocked' ? 'blocked time' : 'leave');
                $blocked[] = [$l1, $l2, $lbl];
            }
        }
    } catch (Throwable $e) {

    }

    return $blocked;
}

function get_available_slots(
    PDO $pdo,
    int $staffId,
    string $date,
    int $durationMin = 60,
    int $excludeApptId = 0,
    bool $allowPastToday = false,
    int $stepMinutes = 30
): array {
    if ($staffId <= 0 || !DateTime::createFromFormat('Y-m-d', $date)) {
        return [];
    }
    $durationMin = max(15, $durationMin);
    $windows = get_staff_shift_windows($pdo, $staffId, $date);
    if (empty($windows)) {
        return [];
    }
    $isFullLeave = false;
    $blockedWindows = get_staff_blocked_windows($pdo, $staffId, $date, $isFullLeave);
    if ($isFullLeave) {
        return [];
    }

    $st = $pdo->prepare(
        "SELECT a.id, a.appt_time, COALESCE(NULLIF(a.duration_min, 0), s.duration_min, 60) AS dur
         FROM appointments a
         JOIN services s ON s.id = a.service_id
         WHERE a.staff_id = ? AND a.appt_date = ? AND a.status NOT IN ('cancelled','rejected','no_show') AND a.id <> ?"
    );
    $st->execute([$staffId, $date, $excludeApptId]);
    $busy = [];
    foreach ($st->fetchAll() as $r) {
        $bStart = strtotime($date . ' ' . $r['appt_time']);
        $bEnd = $bStart + ((int)$r['dur'] * 60);
        $busy[] = [$bStart, $bEnd];
    }
    foreach ($blockedWindows as [$blStart, $blEnd]) {
        $busy[] = [$blStart, $blEnd];
    }

    $slots = [];
    $now = time();
    $stepSec = $stepMinutes * 60;
    $durSec = $durationMin * 60;

    foreach ($windows as $win) {
        $wStart = strtotime($date . ' ' . $win['start']);
        $wEnd = strtotime($date . ' ' . $win['end']);
        for ($t = $wStart; ($t + $durSec) <= $wEnd; $t += $stepSec) {
            if (!$allowPastToday && $t <= $now) {
                continue;
            }
            $slotEnd = $t + $durSec;
            $conflict = false;
            foreach ($busy as [$bStart, $bEnd]) {
                if ($t < $bEnd && $slotEnd > $bStart) {
                    $conflict = true;
                    break;
                }
            }
            if (!$conflict) {
                $s = date('H:i', $t);
                if (!in_array($s, $slots, true)) {
                    $slots[] = $s;
                }
            }
        }
    }

    sort($slots);
    return $slots;
}

function verify_slot_available_locked(
    PDO $pdo,
    int $staffId,
    string $date,
    string $time,
    int $durationMin,
    int $excludeApptId = 0,
    bool $allowPastToday = false
): ?string {

    $lockStaff = $pdo->prepare('SELECT id, is_active FROM staff WHERE id = ? FOR UPDATE');
    $lockStaff->execute([$staffId]);
    $stRow = $lockStaff->fetch();
    if (!$stRow) {
        return 'Selected stylist was not found.';
    }
    if (!(int)($stRow['is_active'] ?? 1)) {
        return 'Selected stylist is currently inactive.';
    }

    $timeNorm = substr($time, 0, 5);
    $startTs = strtotime($date . ' ' . $timeNorm);
    if ($startTs === false) {
        return 'Invalid appointment date or time.';
    }
    if ($date < date('Y-m-d')) {
        return 'Appointment date cannot be in the past.';
    }
    if (!$allowPastToday && $startTs <= time()) {
        return 'Selected time slot has already passed.';
    }

    $durationMin = max(15, $durationMin);
    $endTs = $startTs + ($durationMin * 60);

    $windows = get_staff_shift_windows($pdo, $staffId, $date);
    if (empty($windows)) {
        return 'The selected stylist is off duty on this day.';
    }

    $isFullLeave = false;
    $blockedWindows = get_staff_blocked_windows($pdo, $staffId, $date, $isFullLeave);
    if ($isFullLeave) {
        return 'The selected stylist is on approved leave on this date.';
    }

    $fitsWindow = false;
    foreach ($windows as $win) {
        $wStart = strtotime($date . ' ' . $win['start']);
        $wEnd = strtotime($date . ' ' . $win['end']);
        if ($startTs >= $wStart && $endTs <= $wEnd) {
            $fitsWindow = true;
            break;
        }
    }
    if (!$fitsWindow) {
        return "This {$durationMin}-minute service does not fit within the stylist's shift hours.";
    }

    foreach ($blockedWindows as [$blStart, $blEnd, $lbl]) {
        if ($startTs < $blEnd && $endTs > $blStart) {
            $range = date('H:i', $blStart) . '–' . date('H:i', $blEnd);
            return "Selected time overlaps with stylist's {$lbl} ({$range}).";
        }
    }

    $busySt = $pdo->prepare(
        "SELECT a.id, a.appt_time, COALESCE(NULLIF(a.duration_min, 0), s.duration_min, 60) AS dur
         FROM appointments a
         JOIN services s ON s.id = a.service_id
         WHERE a.staff_id = ? AND a.appt_date = ? AND a.status NOT IN ('cancelled','rejected','no_show') AND a.id <> ?
         FOR UPDATE"
    );
    $busySt->execute([$staffId, $date, $excludeApptId]);

    foreach ($busySt->fetchAll() as $b) {
        $bStart = strtotime($date . ' ' . $b['appt_time']);
        $bEnd = $bStart + ((int)$b['dur'] * 60);
        if ($startTs < $bEnd && $endTs > $bStart) {
            $conflictRange = date('H:i', $bStart) . '–' . date('H:i', $bEnd);
            return "Time overlaps with an existing booking ({$conflictRange}) for this stylist.";
        }
    }

    return null;
}

function verify_customer_no_duplicate_locked(
    PDO $pdo,
    int $customerId,
    string $date,
    string $time,
    int $durationMin,
    int $excludeApptId = 0
): ?string {
    $timeNorm = substr($time, 0, 5);
    $startTs = strtotime($date . ' ' . $timeNorm);
    if ($startTs === false) {
        return null;
    }
    $endTs = $startTs + (max(15, $durationMin) * 60);

    $st = $pdo->prepare(
        "SELECT a.id, a.appt_time, COALESCE(NULLIF(a.duration_min, 0), s.duration_min, 60) AS dur
         FROM appointments a
         JOIN services s ON s.id = a.service_id
         WHERE a.customer_id = ? AND a.appt_date = ? AND a.status NOT IN ('cancelled','rejected','no_show') AND a.id <> ?
         FOR UPDATE"
    );
    $st->execute([$customerId, $date, $excludeApptId]);

    foreach ($st->fetchAll() as $b) {
        $bStart = strtotime($date . ' ' . $b['appt_time']);
        $bEnd = $bStart + ((int)$b['dur'] * 60);
        if ($startTs < $bEnd && $endTs > $bStart) {
            return 'You already have an overlapping appointment (#' . (int)$b['id'] . ' at ' . date('H:i', $bStart) . ') on this date.';
        }
    }
    return null;
}

function compute_invoice_totals(float $price, float $discount, float $taxPct): array
{
    $subtotal = max(0.0, round($price, 2));
    $discount = max(0.0, min($subtotal, round($discount, 2)));
    $taxable = max(0.0, round($subtotal - $discount, 2));
    $taxPct = max(0.0, min(100.0, round($taxPct, 2)));
    $taxAmount = round($taxable * ($taxPct / 100.0), 2);
    $finalTotal = round($taxable + $taxAmount, 2);

    return [
        'subtotal' => $subtotal,
        'discount' => $discount,
        'taxable' => $taxable,
        'tax_pct' => $taxPct,
        'tax_amount' => $taxAmount,
        'total' => $finalTotal,
    ];
}

function recalculate_appointment_payment_status(PDO $pdo, int $appointmentId): string
{
    $st = $pdo->prepare('SELECT price, discount, tax_amount FROM appointments WHERE id = ?');
    $st->execute([$appointmentId]);
    $a = $st->fetch();
    if (!$a) {
        return 'unpaid';
    }

    $paidSt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE appointment_id = ? AND status = 'completed'");
    $paidSt->execute([$appointmentId]);
    $paid = (float)$paidSt->fetchColumn();

    $total = max(0.0, round(((float)$a['price'] - (float)$a['discount']) + (float)$a['tax_amount'], 2));
    if ($total <= 0.0 || $paid >= $total - 0.01) {
        $pStatus = ($paid > 0 || $total <= 0.0) ? 'paid' : 'unpaid';
    } elseif ($paid > 0.0) {
        $pStatus = 'partial';
    } else {
        $pStatus = 'unpaid';
    }

    $pdo->prepare('UPDATE appointments SET payment_status = ? WHERE id = ?')->execute([$pStatus, $appointmentId]);
    sync_staff_commission($pdo, $appointmentId);
    return $pStatus;
}

function sync_staff_commission(PDO $pdo, int $appointmentId): void
{
    try {
        $st = $pdo->prepare(
            "SELECT a.id, a.staff_id, a.price, a.discount, a.status, a.payment_status, s.commission_pct
             FROM appointments a
             JOIN staff s ON s.id = a.staff_id
             WHERE a.id = ?"
        );
        $st->execute([$appointmentId]);
        $a = $st->fetch();
        if (!$a) {
            return;
        }

        if ($a['status'] === 'completed' && $a['payment_status'] === 'paid') {
            $svcAmt = max(0.0, round((float)$a['price'] - (float)$a['discount'], 2));
            $pct = max(0.0, (float)$a['commission_pct']);
            $commAmt = round($svcAmt * ($pct / 100.0), 2);
            $pdo->prepare(
                "INSERT INTO staff_commissions (staff_id, appointment_id, service_amount, commission_pct, commission_amount, status, calculated_at)
                 VALUES (?, ?, ?, ?, ?, 'eligible', NOW())
                 ON DUPLICATE KEY UPDATE
                   staff_id = VALUES(staff_id),
                   service_amount = VALUES(service_amount),
                   commission_pct = VALUES(commission_pct),
                   commission_amount = VALUES(commission_amount),
                   status = IF(status = 'paid', 'paid', 'eligible')"
            )->execute([(int)$a['staff_id'], $appointmentId, $svcAmt, $pct, $commAmt]);
        } else {
            $pdo->prepare("UPDATE staff_commissions SET status = 'reversed' WHERE appointment_id = ? AND status <> 'reversed'")
                ->execute([$appointmentId]);
        }
    } catch (Throwable $e) {

    }
}

function create_appointment_safe(
    PDO $pdo,
    int $customerId,
    int $serviceId,
    int $staffId,
    string $date,
    string $time,
    string $notes = '',
    string $initialStatus = 'pending',
    bool $allowPastToday = false
): array {
    $svcSt = $pdo->prepare('SELECT id, name, price, duration_min, is_available FROM services WHERE id = ?');
    $svcSt->execute([$serviceId]);
    $svc = $svcSt->fetch();
    if (!$svc || !$svc['is_available']) {
        return ['ok' => false, 'field' => 'service_id', 'error' => 'Selected service is unavailable.'];
    }

    $mapCountSt = $pdo->prepare('SELECT COUNT(*) FROM staff_services WHERE service_id = ?');
    $mapCountSt->execute([$serviceId]);
    if ((int)$mapCountSt->fetchColumn() > 0) {
        $assignedSt = $pdo->prepare('SELECT 1 FROM staff_services WHERE staff_id = ? AND service_id = ?');
        $assignedSt->execute([$staffId, $serviceId]);
        if (!$assignedSt->fetchColumn()) {
            return ['ok' => false, 'field' => 'staff_id', 'error' => 'This stylist does not offer the selected service.'];
        }
    }

    $durationMin = max(15, (int)$svc['duration_min']);
    $timeNorm = substr($time, 0, 5) . ':00';
    $endTime = date('H:i:s', strtotime($date . ' ' . $timeNorm) + ($durationMin * 60));

    $taxRate = (float)get_setting($pdo, 'tax_rate', '13.00');
    $totals = compute_invoice_totals((float)$svc['price'], 0.0, $taxRate);

    try {
        $pdo->beginTransaction();
        $conflictErr = verify_slot_available_locked($pdo, $staffId, $date, $time, $durationMin, 0, $allowPastToday);
        if ($conflictErr !== null) {
            $pdo->rollBack();
            return ['ok' => false, 'field' => 'time', 'error' => $conflictErr];
        }
        $custDupErr = verify_customer_no_duplicate_locked($pdo, $customerId, $date, $time, $durationMin, 0);
        if ($custDupErr !== null) {
            $pdo->rollBack();
            return ['ok' => false, 'field' => 'time', 'error' => $custDupErr];
        }

        $ins = $pdo->prepare(
            'INSERT INTO appointments (customer_id, service_id, staff_id, appt_date, appt_time, duration_min, end_time, price, discount, tax_pct, tax_amount, status, payment_status, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, \'unpaid\', ?)'
        );
        $ins->execute([
            $customerId,
            $serviceId,
            $staffId,
            $date,
            $timeNorm,
            $durationMin,
            $endTime,
            $totals['subtotal'],
            $totals['tax_pct'],
            $totals['tax_amount'],
            $initialStatus,
            trim($notes),
        ]);
        $apptId = (int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $msg = $e->getCode() == 23000 ? 'That slot was just booked by another user. Please choose another time.' : 'Could not save appointment.';
        return ['ok' => false, 'field' => 'time', 'error' => $msg];
    }

    $custSt = $pdo->prepare('SELECT email, full_name FROM users WHERE id = ?');
    $custSt->execute([$customerId]);
    $cust = $custSt->fetch();
    if ($cust && !empty($cust['email'])) {
        $subject = $initialStatus === 'approved' ? 'Appointment confirmed - ' . SITE_NAME : 'Booking request received - ' . SITE_NAME;
        $body = $initialStatus === 'approved'
            ? "Hello {$cust['full_name']}, your {$svc['name']} appointment (#{$apptId}) is confirmed for {$date} at " . substr($timeNorm, 0, 5) . "."
            : "Hello {$cust['full_name']}, we received your booking request (#{$apptId}) for {$svc['name']} on {$date} at " . substr($timeNorm, 0, 5) . ". We will confirm shortly.";
        notify($cust['email'], $subject, $body);
    }

    $stfSt = $pdo->prepare('SELECT u.id, u.email, u.full_name FROM staff s JOIN users u ON u.id = s.user_id WHERE s.id = ?');
    $stfSt->execute([$staffId]);
    if ($stf = $stfSt->fetch()) {
        $custName = $cust['full_name'] ?? 'Customer';
        $tShort = substr($timeNorm, 0, 5);
        notify($stf['email'], 'New appointment assigned - ' . SITE_NAME, "Hello {$stf['full_name']}, appointment #{$apptId} ({$svc['name']}) for {$custName} on {$date} at {$tShort} ({$initialStatus}) is assigned to you.");
        if (function_exists('create_notification')) {
            create_notification($pdo, (int)$stf['id'], 'stylist', 'New Appointment Assigned', "{$svc['name']} with {$custName} on {$date} at {$tShort} ({$initialStatus}).", 'appointment', 'stylist.php');
        }
    }
    if (function_exists('create_notification')) {
        $custName = $cust['full_name'] ?? 'Customer';
        create_notification($pdo, null, 'admin', 'New Appointment #' . $apptId, "{$custName} booked {$svc['name']} on {$date} at " . substr($timeNorm, 0, 5) . " ({$initialStatus}).", 'appointment', 'appointments.php');
        create_notification($pdo, null, 'receptionist', 'New Appointment #' . $apptId, "{$custName} booked {$svc['name']} on {$date} at " . substr($timeNorm, 0, 5) . " ({$initialStatus}).", 'appointment', 'appointments.php');
    }
    if (function_exists('log_activity')) {
        log_activity($pdo, 'appointment_created', 'appointment', $apptId, "Service #{$serviceId}, Staff #{$staffId}, {$date} " . substr($timeNorm, 0, 5) . " ({$initialStatus})");
    }

    send_appointment_sms($pdo, $apptId, $initialStatus === 'approved' ? 'confirmation' : 'booking_received');
    google_sync_appointment($pdo, $apptId);

    return ['ok' => true, 'appointment_id' => $apptId];
}

function reschedule_appointment_safe(
    PDO $pdo,
    int $apptId,
    string $newDate,
    string $newTime,
    ?int $newStaffId = null,
    ?string $newStatus = null,
    ?int $restrictCustomerId = null,
    bool $allowPastToday = false
): array {
    try {
        $pdo->beginTransaction();

        $st = $pdo->prepare(
            "SELECT a.*, COALESCE(NULLIF(a.duration_min, 0), s.duration_min, 60) AS dur, s.name svc_name
             FROM appointments a
             JOIN services s ON s.id = a.service_id
             WHERE a.id = ? FOR UPDATE"
        );
        $st->execute([$apptId]);
        $a = $st->fetch();

        if (!$a) {
            $pdo->rollBack();
            return ['ok' => false, 'field' => 'appointment', 'error' => 'Appointment not found.'];
        }
        if ($restrictCustomerId !== null && (int)$a['customer_id'] !== $restrictCustomerId) {
            $pdo->rollBack();
            return ['ok' => false, 'field' => 'appointment', 'error' => 'You are not allowed to modify this appointment.'];
        }
        if ($restrictCustomerId !== null && (!in_array($a['status'], ['pending', 'approved'], true) || strtotime($a['appt_date'] . ' ' . $a['appt_time']) < time())) {
            $pdo->rollBack();
            return ['ok' => false, 'field' => 'appointment', 'error' => 'Past or finalized appointments cannot be rescheduled.'];
        }

        $targetStaffId = $newStaffId ?: (int)$a['staff_id'];

        if ($targetStaffId !== (int)$a['staff_id']) {
            $mapCountSt = $pdo->prepare('SELECT COUNT(*) FROM staff_services WHERE service_id = ?');
            $mapCountSt->execute([(int)$a['service_id']]);
            if ((int)$mapCountSt->fetchColumn() > 0) {
                $okSt = $pdo->prepare('SELECT 1 FROM staff_services WHERE staff_id = ? AND service_id = ?');
                $okSt->execute([$targetStaffId, (int)$a['service_id']]);
                if (!$okSt->fetchColumn()) {
                    $pdo->rollBack();
                    return ['ok' => false, 'field' => 'staff_id', 'error' => 'Selected stylist does not offer this service.'];
                }
            }
        }

        $durationMin = max(15, (int)$a['dur']);
        $conflictErr = verify_slot_available_locked($pdo, $targetStaffId, $newDate, $newTime, $durationMin, $apptId, $allowPastToday);
        if ($conflictErr !== null) {
            $pdo->rollBack();
            return ['ok' => false, 'field' => 'time', 'error' => $conflictErr];
        }
        $custDupErr = verify_customer_no_duplicate_locked($pdo, (int)$a['customer_id'], $newDate, $newTime, $durationMin, $apptId);
        if ($custDupErr !== null) {
            $pdo->rollBack();
            return ['ok' => false, 'field' => 'time', 'error' => $custDupErr];
        }

        $timeNorm = substr($newTime, 0, 5) . ':00';
        $endTime = date('H:i:s', strtotime($newDate . ' ' . $timeNorm) + ($durationMin * 60));
        $statusToSave = $newStatus ?? $a['status'];

        $upd = $pdo->prepare(
            "UPDATE appointments
             SET appt_date = ?, appt_time = ?, duration_min = ?, end_time = ?, staff_id = ?, status = ?,
                 reminder_sent_at = NULL, email_reminder_status = 'pending', email_reminder_sent_at = NULL, email_reminder_error = NULL,
                 sms_reminder_status = 'pending', sms_reminder_sent_at = NULL, sms_reminder_error = NULL, reminder_retry_count = 0
             WHERE id = ?"
        );
        $upd->execute([$newDate, $timeNorm, $durationMin, $endTime, $targetStaffId, $statusToSave, $apptId]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $msg = $e->getCode() == 23000 ? 'That slot is already taken.' : 'Could not reschedule appointment.';
        return ['ok' => false, 'field' => 'time', 'error' => $msg];
    }

    $custSt = $pdo->prepare('SELECT email, full_name FROM users WHERE id = ?');
    $custSt->execute([(int)$a['customer_id']]);
    $cust = $custSt->fetch();
    if ($cust) {
        notify(
            $cust['email'],
            'Appointment rescheduled - ' . SITE_NAME,
            "Hello {$cust['full_name']}, your {$a['svc_name']} appointment (#{$apptId}) has been rescheduled to {$newDate} at " . substr($newTime, 0, 5) . " (status: {$statusToSave})."
        );
    }
    $stfSt = $pdo->prepare('SELECT u.id, u.email, u.full_name FROM staff s JOIN users u ON u.id = s.user_id WHERE s.id = ?');
    $stfSt->execute([$targetStaffId]);
    if ($stf = $stfSt->fetch()) {
        $tShort = substr($newTime, 0, 5);
        notify($stf['email'], 'Appointment rescheduled - ' . SITE_NAME, "Hello {$stf['full_name']}, appointment #{$apptId} ({$a['svc_name']}) is scheduled for {$newDate} at {$tShort} ({$statusToSave}).");
        if (function_exists('create_notification')) {
            create_notification($pdo, (int)$stf['id'], 'stylist', 'Appointment Rescheduled #' . $apptId, "{$a['svc_name']} moved to {$newDate} at {$tShort}.", 'appointment', 'stylist.php');
        }
    }
    if (function_exists('log_activity')) {
        log_activity($pdo, 'appointment_rescheduled', 'appointment', $apptId, "Moved to {$newDate} " . substr($newTime, 0, 5) . " (Staff #{$targetStaffId})");
    }
    send_appointment_sms($pdo, $apptId, 'rescheduled');
    google_sync_appointment($pdo, $apptId);

    return ['ok' => true];
}

function update_appointment_status_safe(
    PDO $pdo,
    int $apptId,
    string $newStatus,
    ?int $restrictStaffId = null,
    ?int $restrictCustomerId = null
): array {
    $valid = ['pending', 'approved', 'rejected', 'completed', 'cancelled', 'no_show'];
    if (!in_array($newStatus, $valid, true)) {
        return ['ok' => false, 'error' => 'Invalid appointment status.'];
    }

    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare(
            "SELECT a.*, COALESCE(NULLIF(a.duration_min, 0), s.duration_min, 60) AS dur, s.name svc_name
             FROM appointments a
             JOIN services s ON s.id = a.service_id
             WHERE a.id = ? FOR UPDATE"
        );
        $st->execute([$apptId]);
        $a = $st->fetch();

        if (!$a) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Appointment not found.'];
        }
        if ($restrictStaffId !== null && (int)$a['staff_id'] !== $restrictStaffId) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Appointment does not belong to you.'];
        }
        if ($restrictCustomerId !== null) {
            if ((int)$a['customer_id'] !== $restrictCustomerId || !in_array($a['status'], ['pending', 'approved'], true) || strtotime($a['appt_date'] . ' ' . $a['appt_time']) < time()) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'This appointment cannot be cancelled.'];
            }
        }

        $wasInactive = in_array($a['status'], ['cancelled', 'rejected', 'no_show'], true);
        $becomesActive = !in_array($newStatus, ['cancelled', 'rejected', 'no_show'], true);
        if ($wasInactive && $becomesActive) {
            $conflictErr = verify_slot_available_locked(
                $pdo,
                (int)$a['staff_id'],
                $a['appt_date'],
                $a['appt_time'],
                (int)$a['dur'],
                $apptId,
                true
            );
            if ($conflictErr !== null) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Cannot reactivate appointment: ' . $conflictErr];
            }
        }

        $pdo->prepare('UPDATE appointments SET status = ? WHERE id = ?')->execute([$newStatus, $apptId]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $e->getCode() == 23000 ? 'Slot conflict prevents status update.' : 'Could not update status.'];
    }

    sync_staff_commission($pdo, $apptId);

    $custSt = $pdo->prepare('SELECT email, full_name FROM users WHERE id = ?');
    $custSt->execute([(int)$a['customer_id']]);
    if ($cust = $custSt->fetch()) {
        notify(
            $cust['email'],
            'Appointment ' . $newStatus . ' - ' . SITE_NAME,
            "Hello {$cust['full_name']}, your {$a['svc_name']} appointment (#{$apptId}) on {$a['appt_date']} at " . substr($a['appt_time'], 0, 5) . " is now {$newStatus}."
        );
    }

    $stfSt = $pdo->prepare('SELECT u.id, u.email, u.full_name FROM staff s JOIN users u ON u.id = s.user_id WHERE s.id = ?');
    $stfSt->execute([(int)$a['staff_id']]);
    if ($stf = $stfSt->fetch()) {
        $tShort = substr($a['appt_time'], 0, 5);
        notify($stf['email'], 'Appointment ' . $newStatus . ' - ' . SITE_NAME, "Hello {$stf['full_name']}, appointment #{$apptId} ({$a['svc_name']} on {$a['appt_date']} at {$tShort}) status changed to {$newStatus}.");
        if (function_exists('create_notification')) {
            create_notification($pdo, (int)$stf['id'], 'stylist', "Appointment #{$apptId} {$newStatus}", "{$a['svc_name']} on {$a['appt_date']} at {$tShort} is now {$newStatus}.", 'appointment', 'stylist.php');
        }
    }
    if (function_exists('log_activity')) {
        log_activity($pdo, 'appointment_status', 'appointment', $apptId, "Status updated to {$newStatus}");
    }

    $smsEvent = match ($newStatus) {
        'approved' => 'confirmation',
        'cancelled' => 'cancelled',
        'rejected' => 'rejected',
        'completed' => 'completed',
        default => 'status_update',
    };
    send_appointment_sms($pdo, $apptId, $smsEvent);
    google_sync_appointment($pdo, $apptId);

    return ['ok' => true];
}

function log_notification_delivery(
    PDO $pdo,
    ?int $appointmentId,
    ?int $userId,
    string $channel,
    string $recipient,
    string $eventType,
    ?string $subject,
    string $status,
    ?string $errorMessage = null,
    int $retryCount = 0
): void {
    try {
        $pdo->prepare(
            'INSERT INTO notification_logs (appointment_id, user_id, channel, recipient, event_type, subject, status, error_message, retry_count)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $appointmentId,
            $userId,
            $channel,
            substr($recipient, 0, 150),
            substr($eventType, 0, 50),
            $subject !== null ? substr($subject, 0, 200) : null,
            $status,
            $errorMessage !== null ? substr($errorMessage, 0, 500) : null,
            $retryCount,
        ]);
    } catch (Throwable $e) {
    }
}

function process_appointment_reminders(PDO $pdo, int $maxRetries = 3): array
{
    $st = $pdo->prepare(
        "SELECT a.id, a.customer_id, a.staff_id, a.appt_date, a.appt_time,
                a.email_reminder_status, a.sms_reminder_status, a.staff_reminder_status, a.reminder_retry_count,
                u.email, u.phone, u.full_name, s.name svc,
                su.id staff_user_id, su.email staff_email, su.full_name staff_name
         FROM appointments a
         JOIN users u ON u.id = a.customer_id
         JOIN services s ON s.id = a.service_id
         LEFT JOIN staff stf ON stf.id = a.staff_id
         LEFT JOIN users su ON su.id = stf.user_id
         WHERE a.appt_date = DATE_ADD(CURDATE(), INTERVAL 1 DAY)
           AND a.status IN ('pending','approved')
           AND a.reminder_retry_count < ?
           AND (a.email_reminder_status IN ('pending','failed')
                OR a.sms_reminder_status IN ('pending','failed')
                OR a.staff_reminder_status IN ('pending','failed'))"
    );
    $st->execute([$maxRetries]);
    $rows = $st->fetchAll();

    $processed = 0;
    $emailSent = 0;
    $emailFailed = 0;
    $smsSent = 0;
    $smsFailed = 0;
    $staffSent = 0;
    $staffFailed = 0;

    $upd = $pdo->prepare(
        'UPDATE appointments
         SET email_reminder_status = ?,
             email_reminder_sent_at = ?,
             email_reminder_error = ?,
             sms_reminder_status = ?,
             sms_reminder_sent_at = ?,
             sms_reminder_error = ?,
             staff_reminder_status = ?,
             staff_reminder_sent_at = ?,
             staff_reminder_error = ?,
             reminder_retry_count = ?,
             reminder_last_attempt_at = NOW(),
             reminder_sent_at = ?
         WHERE id = ?'
    );

    foreach ($rows as $r) {
        $aid = (int)$r['id'];
        $cid = (int)$r['customer_id'];
        $retries = (int)$r['reminder_retry_count'];
        $anyFailed = false;

        $emStatus = $r['email_reminder_status'];
        $emSentAt = null;
        $emErr = null;
        if ($emStatus !== 'sent') {
            if (empty($r['email'])) {
                $emStatus = 'failed';
                $emErr = 'Customer email missing';
                $emailFailed++;
                $anyFailed = true;
            } else {
                $mailErr = null;
                $subj = 'Appointment reminder - ' . SITE_NAME;
                $body = "Hello {$r['full_name']}, a reminder of your {$r['svc']} appointment tomorrow ({$r['appt_date']}) at " . substr($r['appt_time'], 0, 5) . ".";
                $okMail = notify($r['email'], $subj, $body, false, $mailErr);
                if ($okMail) {
                    $emStatus = 'sent';
                    $emSentAt = date('Y-m-d H:i:s');
                    $emailSent++;
                    log_notification_delivery($pdo, $aid, $cid, 'email', $r['email'], 'reminder', $subj, 'sent', null, $retries);
                } else {
                    $emStatus = 'failed';
                    $emErr = substr((string)($mailErr ?: 'Email delivery failed'), 0, 250);
                    $emailFailed++;
                    $anyFailed = true;
                    $logStatus = !mail_is_configured() ? 'not_configured' : 'failed';
                    log_notification_delivery($pdo, $aid, $cid, 'email', $r['email'], 'reminder', $subj, $logStatus, $emErr, $retries + 1);
                }
            }
        }

        $smStatus = $r['sms_reminder_status'];
        $smSentAt = null;
        $smErr = null;
        if ($smStatus !== 'sent' && $smStatus !== 'skipped') {
            if (empty($r['phone'])) {
                $smStatus = 'skipped';
                $smErr = 'No phone number on file';
                log_notification_delivery($pdo, $aid, $cid, 'sms', '-', 'reminder', null, 'skipped', $smErr, $retries);
            } else {
                $smsRes = send_appointment_sms($pdo, $aid, 'reminder');
                if ($smsRes && !empty($smsRes['ok'])) {
                    $smStatus = 'sent';
                    $smSentAt = date('Y-m-d H:i:s');
                    $smsSent++;
                    log_notification_delivery($pdo, $aid, $cid, 'sms', (string)$r['phone'], 'reminder', null, 'sent', null, $retries);
                } else {
                    $smStatus = 'failed';
                    $smErr = substr((string)($smsRes['error'] ?? $smsRes['status'] ?? 'SMS delivery failed'), 0, 250);
                    $smsFailed++;
                    $anyFailed = true;
                    $logSmsSt = (($smsRes['status'] ?? '') === 'not_configured') ? 'not_configured' : 'failed';
                    log_notification_delivery($pdo, $aid, $cid, 'sms', (string)$r['phone'], 'reminder', null, $logSmsSt, $smErr, $retries + 1);
                }
            }
        }

        $stStatus = $r['staff_reminder_status'];
        $stSentAt = null;
        $stErr = null;
        if ($stStatus !== 'sent' && $stStatus !== 'skipped') {
            $staffUserId = $r['staff_user_id'] !== null ? (int)$r['staff_user_id'] : null;
            if (empty($r['staff_email'])) {
                $stStatus = 'skipped';
                $stErr = 'No staff e-mail on file';
                log_notification_delivery($pdo, $aid, $staffUserId, 'email', '-', 'reminder_staff', null, 'skipped', $stErr, $retries);
            } else {
                $stMailErr = null;
                $stSubj = 'Appointment reminder (staff) - ' . SITE_NAME;
                $stBody = "Hello {$r['staff_name']}, a reminder that you have a {$r['svc']} appointment (#{$aid}) with {$r['full_name']} tomorrow ({$r['appt_date']}) at "
                    . substr($r['appt_time'], 0, 5) . ".";
                $okStMail = notify($r['staff_email'], $stSubj, $stBody, false, $stMailErr);
                if ($okStMail) {
                    $stStatus = 'sent';
                    $stSentAt = date('Y-m-d H:i:s');
                    $staffSent++;
                    log_notification_delivery($pdo, $aid, $staffUserId, 'email', (string)$r['staff_email'], 'reminder_staff', $stSubj, 'sent', null, $retries);
                } else {
                    $stStatus = 'failed';
                    $stErr = substr((string)($stMailErr ?: 'Staff e-mail delivery failed'), 0, 250);
                    $staffFailed++;
                    $anyFailed = true;
                    $logStStatus = !mail_is_configured() ? 'not_configured' : 'failed';
                    log_notification_delivery($pdo, $aid, $staffUserId, 'email', (string)$r['staff_email'], 'reminder_staff', $stSubj, $logStStatus, $stErr, $retries + 1);
                }
            }

            if ($staffUserId && $r['staff_reminder_status'] === 'pending') {
                create_notification(
                    $pdo,
                    $staffUserId,
                    null,
                    'Appointment reminder: tomorrow ' . substr($r['appt_time'], 0, 5),
                    "{$r['svc']} with {$r['full_name']} on {$r['appt_date']} at " . substr($r['appt_time'], 0, 5) . " (appointment #{$aid}).",
                    'appointment',
                    'stylist.php'
                );
            }
        }

        $newRetryCount = $anyFailed ? ($retries + 1) : $retries;

        $fullyComplete = ($emStatus === 'sent')
            && in_array($smStatus, ['sent', 'skipped'], true)
            && in_array($stStatus, ['sent', 'skipped'], true);
        $overallSentAt = $fullyComplete ? date('Y-m-d H:i:s') : null;

        if ($r['email_reminder_status'] === 'sent') {
            $emSentAt = $pdo->query("SELECT email_reminder_sent_at FROM appointments WHERE id = {$aid}")->fetchColumn() ?: date('Y-m-d H:i:s');
        }
        if ($r['sms_reminder_status'] === 'sent') {
            $smSentAt = $pdo->query("SELECT sms_reminder_sent_at FROM appointments WHERE id = {$aid}")->fetchColumn() ?: date('Y-m-d H:i:s');
        }
        if ($r['staff_reminder_status'] === 'sent') {
            $stSentAt = $pdo->query("SELECT staff_reminder_sent_at FROM appointments WHERE id = {$aid}")->fetchColumn() ?: date('Y-m-d H:i:s');
        }

        $upd->execute([
            $emStatus,
            $emSentAt,
            $emErr,
            $smStatus,
            $smSentAt,
            $smErr,
            $stStatus,
            $stSentAt,
            $stErr,
            $newRetryCount,
            $overallSentAt,
            $aid,
        ]);
        $processed++;
    }

    return [
        'processed' => $processed,
        'email_sent' => $emailSent,
        'email_failed' => $emailFailed,
        'sms_sent' => $smsSent,
        'sms_failed' => $smsFailed,
        'staff_sent' => $staffSent,
        'staff_failed' => $staffFailed,
    ];
}
