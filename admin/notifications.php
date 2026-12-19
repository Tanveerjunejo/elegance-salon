<?php
require '../includes/admin_layout.php';
require_once '../includes/appointments_helper.php';
require_role(['admin', 'receptionist', 'stylist']);

$role = $_SESSION['user']['role'];
$uid = (int)$_SESSION['user']['id'];
$isStaffOrMgr = in_array($role, ['admin', 'receptionist'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? '';

    if ($do === 'run_reminders' && $isStaffOrMgr) {
        $stats = process_appointment_reminders($pdo, 3);
        log_activity($pdo, 'manual_reminders', 'system', null, "Processed {$stats['processed']} reminder(s): Email {$stats['email_sent']} sent / {$stats['email_failed']} failed; SMS {$stats['sms_sent']} sent / {$stats['sms_failed']} failed; Staff {$stats['staff_sent']} sent / {$stats['staff_failed']} failed");
        $msg = "Processed {$stats['processed']} tomorrow reminder(s) — Email: {$stats['email_sent']} sent, {$stats['email_failed']} failed | SMS: {$stats['sms_sent']} sent, {$stats['sms_failed']} failed | Staff: {$stats['staff_sent']} sent, {$stats['staff_failed']} failed.";
        $type = ($stats['email_failed'] > 0 || $stats['sms_failed'] > 0) ? 'warning' : 'success';
        flash($msg, $type);
        redirect_with_tab('notifications.php');
    } elseif ($do === 'reset_retries' && $isStaffOrMgr) {
        $aid = (int)($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE appointments SET reminder_retry_count = 0 WHERE id = ?")->execute([$aid]);
        flash("Retry counter reset for appointment #{$aid}.");
        redirect_with_tab('notifications.php');
    } elseif ($do === 'mark_read') {
        $nid = (int)($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND (user_id = ? OR (user_id IS NULL AND role_target = ?))')
            ->execute([$nid, $uid, $role]);
        redirect_with_tab('notifications.php');
    } elseif ($do === 'mark_all_read') {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE is_read = 0 AND (user_id = ? OR (user_id IS NULL AND role_target = ?))')
            ->execute([$uid, $role]);
        flash('All notifications marked as read.');
        redirect_with_tab('notifications.php');
    }
}

$notifSt = $pdo->prepare('SELECT * FROM notifications WHERE user_id = ? OR (user_id IS NULL AND role_target = ?) ORDER BY is_read ASC, created_at DESC, id DESC LIMIT 30');
$notifSt->execute([$uid, $role]);
$notifs = $notifSt->fetchAll();

$logs = [];
$nLogs = [];
$upcomingRem = [];
$totalRows = 0;
$totalPages = 1;
$page = 1;
$statusFilter = $_GET['status'] ?? '';
$eventFilter = $_GET['event'] ?? '';

if ($isStaffOrMgr) {
    $upcomingRem = $pdo->query(
        "SELECT a.id, a.appt_date, a.appt_time, u.full_name cust, u.email, u.phone, s.name svc,
                a.email_reminder_status, a.email_reminder_sent_at, a.email_reminder_error,
                a.sms_reminder_status, a.sms_reminder_sent_at, a.sms_reminder_error,
                a.staff_reminder_status, a.staff_reminder_sent_at, a.staff_reminder_error,
                su.full_name staff_name,
                a.reminder_retry_count, a.reminder_last_attempt_at
         FROM appointments a
         JOIN users u ON u.id = a.customer_id
         JOIN services s ON s.id = a.service_id
         LEFT JOIN staff stf ON stf.id = a.staff_id
         LEFT JOIN users su ON su.id = stf.user_id
         WHERE a.appt_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 2 DAY)
           AND a.status IN ('pending','approved')
         ORDER BY a.appt_date ASC, a.appt_time ASC
         LIMIT 25"
    )->fetchAll();

    $nLogs = $pdo->query('SELECT * FROM notification_logs ORDER BY created_at DESC, id DESC LIMIT 25')->fetchAll();

    $w = [];
    $p = [];
    if (in_array($statusFilter, ['queued', 'sent', 'delivered', 'failed', 'not_configured'], true)) {
        $w[] = 'status = ?';
        $p[] = $statusFilter;
    }
    if ($eventFilter !== '' && preg_match('/^[a-z_]{2,40}$/', $eventFilter)) {
        $w[] = 'event_type = ?';
        $p[] = $eventFilter;
    }
    $whereSql = $w ? ' WHERE ' . implode(' AND ', $w) : '';

    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 20;
    $cntSt = $pdo->prepare('SELECT COUNT(*) FROM sms_logs' . $whereSql);
    $cntSt->execute($p);
    $totalRows = (int)$cntSt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $st = $pdo->prepare('SELECT * FROM sms_logs' . $whereSql . ' ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?');
    foreach ($p as $i => $val) {
        $st->bindValue($i + 1, $val);
    }
    $st->bindValue(count($p) + 1, $perPage, PDO::PARAM_INT);
    $st->bindValue(count($p) + 2, $offset, PDO::PARAM_INT);
    $st->execute();
    $logs = $st->fetchAll();
}

$gw = sms_gateway_status();
$smtpConfigured = mail_is_configured();
a_head('Notifications & Reminders', ['admin', 'receptionist', 'stylist']);
?>
<div class="cardx">
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <h5 class="mb-0">In-App Notifications</h5>
    <?php if ($notifs): ?>
      <form method="post" class="d-inline">
        <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="do" value="mark_all_read">
        <button class="btn btn-sm btn-outline-secondary">Mark All Read</button>
      </form>
    <?php endif; ?>
  </div>
  <div class="table-responsive">
    <table class="t">
      <tr><th>When</th><th>Category</th><th>Notification</th><th>Status</th><th></th></tr>
      <?php foreach ($notifs as $n): ?>
        <tr style="<?= !$n['is_read'] ? 'background:#fdf8f7;' : '' ?>">
          <td><small><?= e($n['created_at']) ?></small></td>
          <td><span class="badge bg-light text-dark border text-capitalize"><?= e($n['category']) ?></span></td>
          <td>
            <strong><?= e($n['title']) ?></strong><br>
            <small class="text-muted"><?= e($n['message']) ?></small>
          </td>
          <td><?= $n['is_read'] ? '<span class="badge bg-secondary">Read</span>' : '<span class="badge bg-danger">New</span>' ?></td>
          <td class="text-nowrap">
            <?php if (!empty($n['link'])): ?>
              <a class="btn btn-sm btn-light" href="<?= e($n['link']) ?>">Open</a>
            <?php endif; ?>
            <?php if (!$n['is_read']): ?>
              <form method="post" class="d-inline">
                <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="do" value="mark_read">
                <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                <button class="btn btn-sm btn-outline-secondary">Mark Read</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$notifs): ?>
        <tr><td colspan="5" class="text-muted">No notifications yet.</td></tr>
      <?php endif; ?>
    </table>
  </div>
</div>

<?php if ($isStaffOrMgr): ?>
<div class="cardx d-flex flex-wrap justify-content-between align-items-center gap-2">
  <div>
    <strong>Delivery Gateways:</strong>
    <span class="badge bg-<?= $smtpConfigured ? 'success' : 'warning text-dark' ?>">
      SMTP: <?= $smtpConfigured ? e(MAIL_HOST) : 'Not Configured (Local Log)' ?>
    </span>
    <span class="badge bg-<?= $gw['configured'] ? 'success' : 'warning text-dark' ?>">
      SMS: <?= $gw['configured'] ? e($gw['provider']) : 'Not Configured (' . e($gw['provider']) . ')' ?>
    </span>
    <div class="small text-muted mt-1"><?= e($gw['reason']) ?>. Failed deliveries are never marked as sent and can be retried up to 3 times.</div>
  </div>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
    <input type="hidden" name="do" value="run_reminders">
    <button class="btn btn-sm btn-rose">Process &amp; Retry Tomorrow's Reminders</button>
  </form>
</div>

<div class="cardx">
  <h5>Upcoming Appointment Reminder Status (Next 48 Hours)</h5>
  <div class="table-responsive">
    <table class="t">
      <tr><th>Appt</th><th>Customer</th><th>Customer Email</th><th>Customer SMS</th><th>Staff Reminder</th><th>Retries</th><th>Action</th></tr>
      <?php foreach ($upcomingRem as $ur):
          $emBadge = $ur['email_reminder_status'] === 'sent' ? 'success' : ($ur['email_reminder_status'] === 'failed' ? 'danger' : 'warning text-dark');
          $smBadge = $ur['sms_reminder_status'] === 'sent' ? 'success' : ($ur['sms_reminder_status'] === 'failed' ? 'danger' : ($ur['sms_reminder_status'] === 'skipped' ? 'secondary' : 'warning text-dark'));
          $stBadge = $ur['staff_reminder_status'] === 'sent' ? 'success' : ($ur['staff_reminder_status'] === 'failed' ? 'danger' : ($ur['staff_reminder_status'] === 'skipped' ? 'secondary' : 'warning text-dark'));
      ?>
        <tr>
          <td>#<?= (int)$ur['id'] ?><br><small><?= e($ur['appt_date']) ?> <?= substr($ur['appt_time'], 0, 5) ?></small></td>
          <td><?= e($ur['cust']) ?><br><small class="text-muted"><?= e($ur['svc']) ?></small></td>
          <td>
            <span class="badge bg-<?= $emBadge ?>"><?= e($ur['email_reminder_status']) ?></span>
            <?php if (!empty($ur['email_reminder_sent_at'])): ?><br><small class="text-muted"><?= e($ur['email_reminder_sent_at']) ?></small><?php endif; ?>
            <?php if (!empty($ur['email_reminder_error'])): ?><br><small class="text-danger"><?= e($ur['email_reminder_error']) ?></small><?php endif; ?>
          </td>
          <td>
            <span class="badge bg-<?= $smBadge ?>"><?= e($ur['sms_reminder_status']) ?></span>
            <?php if (!empty($ur['sms_reminder_sent_at'])): ?><br><small class="text-muted"><?= e($ur['sms_reminder_sent_at']) ?></small><?php endif; ?>
            <?php if (!empty($ur['sms_reminder_error'])): ?><br><small class="text-danger"><?= e($ur['sms_reminder_error']) ?></small><?php endif; ?>
          </td>
          <td>
            <span class="badge bg-<?= $stBadge ?>"><?= e($ur['staff_reminder_status']) ?></span>
            <?php if (!empty($ur['staff_name'])): ?><br><small class="text-muted"><?= e($ur['staff_name']) ?></small><?php endif; ?>
            <?php if (!empty($ur['staff_reminder_sent_at'])): ?><br><small class="text-muted"><?= e($ur['staff_reminder_sent_at']) ?></small><?php endif; ?>
            <?php if (!empty($ur['staff_reminder_error'])): ?><br><small class="text-danger"><?= e($ur['staff_reminder_error']) ?></small><?php endif; ?>
          </td>
          <td><?= (int)$ur['reminder_retry_count'] ?> / 3</td>
          <td>
            <?php if ((int)$ur['reminder_retry_count'] >= 3): ?>
              <form method="post">
                <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="do" value="reset_retries">
                <input type="hidden" name="id" value="<?= (int)$ur['id'] ?>">
                <button class="btn btn-sm btn-outline-secondary">Reset Retries</button>
              </form>
            <?php else: ?>
              <small class="text-muted">-</small>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$upcomingRem): ?><tr><td colspan="6" class="text-muted">No appointments scheduled within the next 48 hours.</td></tr><?php endif; ?>
    </table>
  </div>
</div>

<div class="cardx">
  <h5>Notification Delivery Logs</h5>
  <div class="table-responsive">
    <table class="t">
      <tr><th>Time</th><th>Channel</th><th>Recipient</th><th>Event</th><th>Status</th><th>Error / Info</th></tr>
      <?php foreach ($nLogs as $nl):
          $nb = $nl['status'] === 'sent' ? 'success' : ($nl['status'] === 'not_configured' ? 'warning text-dark' : ($nl['status'] === 'skipped' ? 'secondary' : 'danger'));
      ?>
        <tr>
          <td><small><?= e($nl['created_at']) ?></small></td>
          <td><span class="badge bg-light text-dark border text-uppercase"><?= e($nl['channel']) ?></span></td>
          <td><small><?= e($nl['recipient']) ?></small></td>
          <td><small><?= e($nl['event_type']) ?></small></td>
          <td><span class="badge bg-<?= $nb ?>"><?= e($nl['status']) ?></span></td>
          <td><small class="text-muted"><?= e($nl['error_message'] ?: '-') ?></small></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$nLogs): ?><tr><td colspan="6" class="text-muted">No delivery logs recorded yet.</td></tr><?php endif; ?>
    </table>
  </div>
</div>

<div class="cardx">
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <form method="get" class="d-flex gap-2 flex-wrap">
      <select class="form-select form-select-sm" name="status" style="width:auto">
        <option value="">All SMS statuses</option>
        <?php foreach (['sent', 'delivered', 'queued', 'failed', 'not_configured'] as $s): ?>
          <option value="<?= $s ?>" <?= $statusFilter === $s ? 'selected' : '' ?>><?= $s ?></option>
        <?php endforeach; ?>
      </select>
      <select class="form-select form-select-sm" name="event" style="width:auto">
        <option value="">All events</option>
        <?php foreach (['booking_received', 'confirmation', 'rescheduled', 'cancelled', 'rejected', 'reminder', 'reminder_staff', 'completed'] as $ev): ?>
          <option value="<?= $ev ?>" <?= $eventFilter === $ev ? 'selected' : '' ?>><?= $ev ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-sm btn-rose">Filter</button>
    </form>
    <small class="text-muted">Total SMS logs: <?= $totalRows ?></small>
  </div>

  <div class="table-responsive">
    <table class="t">
      <tr>
        <th>Time</th>
        <th>Appt</th>
        <th>Phone</th>
        <th>Event</th>
        <th>Message</th>
        <th>Provider</th>
        <th>Status</th>
        <th>Response</th>
      </tr>
      <?php foreach ($logs as $l):
          $badge = match ($l['status']) {
              'sent', 'delivered' => 'success',
              'queued' => 'info text-dark',
              'not_configured' => 'warning text-dark',
              default => 'danger',
          };
      ?>
      <tr>
        <td><small><?= e($l['created_at']) ?></small></td>
        <td><?= $l['appointment_id'] ? '#' . (int)$l['appointment_id'] : '-' ?></td>
        <td><?= e($l['recipient_phone']) ?></td>
        <td><span class="badge bg-light text-dark border"><?= e($l['event_type']) ?></span></td>
        <td><small><?= e($l['message']) ?></small></td>
        <td><small><?= e($l['provider']) ?></small></td>
        <td><span class="badge bg-<?= $badge ?>"><?= e($l['status']) ?></span></td>
        <td><small class="text-muted"><?= e(substr((string)$l['provider_response'], 0, 120)) ?></small></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$logs): ?>
        <tr><td colspan="8" class="text-muted">No SMS logs recorded yet.</td></tr>
      <?php endif; ?>
    </table>
  </div>
  <?= render_pagination($page, $totalPages) ?>
</div>
<?php endif; ?>
<?php a_foot(); ?>
