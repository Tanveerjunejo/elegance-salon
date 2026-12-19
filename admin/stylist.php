<?php
require '../includes/admin_layout.php';
require_once '../includes/appointments_helper.php';
require_role(['stylist']);

$me = $pdo->prepare('SELECT s.*, u.full_name FROM staff s JOIN users u ON u.id=s.user_id WHERE s.user_id=?');
$me->execute([$_SESSION['user']['id']]);
$me = $me->fetch();
if (!$me) {
    die('No staff profile linked to this account.');
}
$sid = (int)$me['id'];
$uid = (int)$_SESSION['user']['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? 'status';
    if ($do === 'google_disconnect') {
        google_disconnect_user($pdo, $uid);
        flash('Google Calendar disconnected.');
    } elseif ($do === 'google_sync_all') {
        $upSt = $pdo->prepare("SELECT id FROM appointments WHERE staff_id = ? AND status IN ('pending','approved') AND appt_date >= CURDATE()");
        $upSt->execute([$sid]);
        $c = 0;
        foreach ($upSt->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            $r = google_sync_appointment($pdo, (int)$aid);
            if (!empty($r['synced'])) $c++;
        }
        flash("Synced {$c} upcoming appointment(s) to Google Calendar.");
    } elseif ($do === 'task_status' && in_array($_POST['status'] ?? '', ['in_progress', 'completed'], true)) {
        $tid = (int)($_POST['task_id'] ?? 0);
        $nst = $_POST['status'];
        $up = $pdo->prepare('UPDATE staff_tasks SET status = ?, completed_at = ? WHERE id = ? AND staff_id = ?');
        $up->execute([$nst, $nst === 'completed' ? date('Y-m-d H:i:s') : null, $tid, $sid]);
        if ($up->rowCount() > 0) {
            log_activity($pdo, 'task_status', 'staff_task', $tid, "Stylist marked task #{$tid} as {$nst}");
            if ($nst === 'completed') {
                create_notification($pdo, null, 'admin', 'Task Completed', $me['full_name'] . " completed task #{$tid}.", 'task', 'tasks.php');
            }
            flash('Task status updated.');
        }
    } elseif (in_array($_POST['status'] ?? '', ['completed', 'cancelled'], true)) {
        $res = update_appointment_status_safe($pdo, (int)$_POST['id'], $_POST['status'], $sid);
        if ($res['ok']) {
            flash('Appointment status updated.');
        } else {
            flash($res['error'], 'danger');
        }
    }
    redirect_with_tab('stylist.php');
}

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 15;
$cntSt = $pdo->prepare('SELECT COUNT(*) FROM appointments WHERE staff_id = ?');
$cntSt->execute([$sid]);
$totalRows = (int)$cntSt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$apps = $pdo->prepare(
    "SELECT a.*, u.full_name cust, u.phone, s.name svc, COALESCE(NULLIF(a.duration_min,0), s.duration_min) dur
     FROM appointments a
     JOIN users u ON u.id = a.customer_id
     JOIN services s ON s.id = a.service_id
     WHERE a.staff_id = ?
     ORDER BY a.appt_date DESC, a.appt_time DESC
     LIMIT ? OFFSET ?"
);
$apps->bindValue(1, $sid, PDO::PARAM_INT);
$apps->bindValue(2, $perPage, PDO::PARAM_INT);
$apps->bindValue(3, $offset, PDO::PARAM_INT);
$apps->execute();
$apps = $apps->fetchAll();

$com = $pdo->prepare(
    "SELECT
       COALESCE(SUM(IF(a.payment_status = 'paid', (a.price - a.discount) * ? / 100, 0)), 0) AS all_time,
       COALESCE(SUM(IF(a.payment_status = 'paid' AND DATE_FORMAT(a.appt_date,'%Y-%m') = DATE_FORMAT(CURDATE(),'%Y-%m'), (a.price - a.discount) * ? / 100, 0)), 0) AS month,
       COUNT(*) AS n,
       SUM(IF(a.payment_status = 'paid', 1, 0)) AS paid_n
     FROM appointments a
     WHERE a.staff_id = ? AND a.status = 'completed'"
);
$com->execute([$me['commission_pct'], $me['commission_pct'], $sid]);
$com = $com->fetch();

$sch = $pdo->prepare("SELECT ELT(weekday,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday') day, shift, TIME_FORMAT(start_time,'%H:%i') s, TIME_FORMAT(end_time,'%H:%i') e FROM staff_schedules WHERE staff_id=? ORDER BY weekday");
$sch->execute([$sid]);
$sch = $sch->fetchAll();

$cus = $pdo->prepare("SELECT u.full_name, u.phone, COUNT(*) visits, MAX(a.appt_date) last FROM appointments a JOIN users u ON u.id=a.customer_id WHERE a.staff_id=? AND a.status<>'cancelled' GROUP BY u.id ORDER BY last DESC LIMIT 30");
$cus->execute([$sid]);
$cus = $cus->fetchAll();

$todaySt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE staff_id=? AND appt_date=CURDATE() AND status IN ('pending','approved')");
$todaySt->execute([$sid]);
$today = (int)$todaySt->fetchColumn();

$gConn = google_connection_info($pdo, $uid);
$gConfigured = google_is_configured();

$myTasksSt = $pdo->prepare("SELECT * FROM staff_tasks WHERE staff_id = ? AND status IN ('pending','in_progress') ORDER BY FIELD(priority,'high','medium','low'), due_date IS NULL, due_date ASC LIMIT 8");
$myTasksSt->execute([$sid]);
$myTasks = $myTasksSt->fetchAll();

a_head('My Work', ['stylist']);
?>
<div class="row g-3 mb-4">
  <div class="col-6 col-md-3"><div class="stat"><small>Today's appointments</small><b><?= $today ?></b></div></div>
  <div class="col-6 col-md-3"><div class="stat"><small>Completed (Paid / Total)</small><b><?= (int)$com['paid_n'] ?> / <?= (int)$com['n'] ?></b></div></div>
  <div class="col-6 col-md-3"><div class="stat"><small>Verified Commission (<?= e($me['commission_pct']) ?>%) Month</small><b><?= price_fmt($com['month']) ?></b></div></div>
  <div class="col-6 col-md-3"><div class="stat"><small>Verified Commission All Time</small><b><?= price_fmt($com['all_time']) ?></b></div></div>
</div>

<div class="cardx d-flex flex-wrap justify-content-between align-items-center gap-2">
  <div>
    <strong>Google Calendar Sync</strong><br>
    <?php if (!$gConfigured): ?>
      <small class="text-muted">Not configured on server yet (<code>config/google.php</code> / <code>.env</code>).</small>
    <?php elseif ($gConn): ?>
      <small class="text-success">Connected: <?= e($gConn['google_email'] ?: 'Google Account') ?></small>
    <?php else: ?>
      <small class="text-muted">Connect your Google account to sync assigned appointments automatically.</small>
    <?php endif; ?>
  </div>
  <div class="d-flex gap-2">
    <?php if ($gConfigured && $gConn): ?>
      <form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= csrf_token() ?>"><input type="hidden" name="do" value="google_sync_all"><button class="btn btn-sm btn-outline-secondary">Sync Upcoming</button></form>
      <form method="post" class="d-inline" onsubmit="return confirm('Disconnect Google Calendar?')"><input type="hidden" name="csrf" value="<?= csrf_token() ?>"><input type="hidden" name="do" value="google_disconnect"><button class="btn btn-sm btn-outline-danger">Disconnect</button></form>
    <?php elseif ($gConfigured): ?>
      <a class="btn btn-sm btn-rose" href="../google-auth.php">Connect Google Calendar</a>
    <?php endif; ?>
  </div>
</div>

<div class="cardx">
  <h5 class="section-title"><span class="section-step">1</span> My appointments</h5>
  <div class="table-responsive">
    <table class="t t-stack">
      <thead><tr><th>Date</th><th>Time</th><th>Customer</th><th>Service</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($apps as $a): ?>
      <tr>
        <td data-label="Date"><?= e($a['appt_date']) ?></td>
        <td data-label="Time"><?= substr($a['appt_time'], 0, 5) ?> <small class="text-muted">(<?= (int)$a['dur'] ?>m)</small></td>
        <td data-label="Customer"><?= e($a['cust']) ?><br><small><?= e($a['phone']) ?></small></td>
        <td data-label="Service"><?= e($a['svc']) ?></td>
        <td data-label="Status"><?= status_badge($a['status']) ?></td>
        <td data-label="Actions" class="text-end crud-actions">
          <?php if (in_array($a['status'], ['pending', 'approved'], true)): ?>
            <form method="post" class="d-flex gap-1">
              <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
              <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
              <button name="status" value="completed" class="btn btn-sm btn-success">Complete</button>
              <button name="status" value="cancelled" class="btn btn-sm btn-outline-secondary" onclick="return confirm('Cancel this appointment?')">Cancel</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$apps): ?><tr><td colspan="6">No appointments assigned yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?= render_pagination($page, $totalPages) ?>
</div>

<div class="cardx">
  <div class="d-flex justify-content-between align-items-center mb-2">
    <h5 class="mb-0 section-title"><span class="section-step">2</span> My assigned tasks</h5>
    <a class="btn btn-sm btn-light" href="tasks.php">View all tasks</a>
  </div>
  <div class="table-responsive">
    <table class="t t-stack">
      <thead><tr><th>Task</th><th>Priority</th><th>Due</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($myTasks as $tk): ?>
        <tr>
          <td data-label="Task"><strong><?= e($tk['title']) ?></strong><?= !empty($tk['description']) ? '<br><small class="text-muted">' . e($tk['description']) . '</small>' : '' ?></td>
          <td data-label="Priority"><span class="badge bg-<?= $tk['priority'] === 'high' ? 'danger' : ($tk['priority'] === 'low' ? 'secondary' : 'info text-dark') ?>"><?= e($tk['priority']) ?></span></td>
          <td data-label="Due"><?= $tk['due_date'] ? e($tk['due_date']) : '-' ?></td>
          <td data-label="Status"><span class="badge bg-warning text-dark"><?= e(str_replace('_', ' ', $tk['status'])) ?></span></td>
          <td data-label="Actions" class="text-end crud-actions">
            <form method="post" class="d-flex gap-1">
              <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
              <input type="hidden" name="do" value="task_status">
              <input type="hidden" name="task_id" value="<?= (int)$tk['id'] ?>">
              <?php if ($tk['status'] === 'pending'): ?><button name="status" value="in_progress" class="btn btn-sm btn-outline-primary">Start</button><?php endif; ?>
              <button name="status" value="completed" class="btn btn-sm btn-success">Complete</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$myTasks): ?><tr><td colspan="5" class="text-muted">No pending tasks assigned.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="cardx">
  <h5 class="section-title"><span class="section-step">3</span> My work schedule</h5>
  <p class="small">Booking hours: <?= substr($me['work_start'], 0, 5) ?> - <?= substr($me['work_end'], 0, 5) ?></p>
  <div class="table-responsive">
    <table class="t t-stack">
      <thead><tr><th>Day</th><th>Shift</th><th>Hours</th></tr></thead>
      <tbody>
        <?php foreach ($sch as $s): ?>
          <tr>
            <td data-label="Day"><?= e($s['day']) ?></td>
            <td data-label="Shift"><?= e($s['shift']) ?></td>
            <td data-label="Hours"><?= e($s['s']) ?> - <?= e($s['e']) ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$sch): ?><tr><td colspan="3" class="text-muted">No weekly shifts set.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="cardx">
  <h5 class="section-title"><span class="section-step">4</span> My customers</h5>
  <div class="table-responsive">
    <table class="t t-stack">
      <thead><tr><th>Name</th><th>Phone</th><th>Visits</th><th>Last visit</th></tr></thead>
      <tbody>
        <?php foreach ($cus as $c): ?>
          <tr>
            <td data-label="Name"><?= e($c['full_name']) ?></td>
            <td data-label="Phone"><?= e($c['phone']) ?></td>
            <td data-label="Visits"><?= (int)$c['visits'] ?></td>
            <td data-label="Last visit"><?= e($c['last']) ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$cus): ?><tr><td colspan="4" class="text-muted">No customers served yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php a_foot(); ?>
