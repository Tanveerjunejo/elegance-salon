<?php
require '../includes/admin_layout.php';
require_once '../includes/google_calendar.php';
require_role(['admin', 'receptionist', 'stylist']);

$role = $_SESSION['user']['role'];
$uid = (int)$_SESSION['user']['id'];
$mine = null;
if ($role === 'stylist') {
    $q = $pdo->prepare('SELECT id FROM staff WHERE user_id = ?');
    $q->execute([$uid]);
    $mine = (int)$q->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? '';
    if ($do === 'google_disconnect') {
        google_disconnect_user($pdo, $uid);
        flash('Google Calendar disconnected.');
    } elseif ($do === 'google_sync_all') {
        if ($mine) {
            $upSt = $pdo->prepare("SELECT id FROM appointments WHERE staff_id = ? AND status IN ('pending','approved') AND appt_date >= CURDATE()");
            $upSt->execute([$mine]);
        } else {
            $upSt = $pdo->query("SELECT id FROM appointments WHERE status IN ('pending','approved') AND appt_date >= CURDATE() LIMIT 50");
        }
        $c = 0;
        foreach ($upSt->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            $r = google_sync_appointment($pdo, (int)$aid);
            if (!empty($r['synced'])) $c++;
        }
        flash("Synced {$c} upcoming appointment(s) to Google Calendar.");
    } elseif ($do === 'google_retry_errors') {
        $errSt = $pdo->prepare("SELECT DISTINCT appointment_id FROM google_calendar_events WHERE user_id = ? AND sync_status = 'error' LIMIT 25");
        $errSt->execute([$uid]);
        $retried = 0;
        foreach ($errSt->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            $r = google_sync_appointment($pdo, (int)$aid);
            if (!empty($r['synced'])) $retried++;
        }
        flash("Retried failed syncs: {$retried} appointment(s) synced.");
    }
    redirect_with_tab('calendar.php');
}

$v = in_array($_GET['v'] ?? 'month', ['week', 'day'], true) ? $_GET['v'] : 'month';
$d = rx_ok('date', $_GET['d'] ?? '') ? $_GET['d'] : date('Y-m-d');
$ts = strtotime($d);
$sf = $mine ?: (int)($_GET['staff'] ?? 0);

if ($v === 'month') {
    $start = strtotime('monday this week', strtotime(date('Y-m-01', $ts)));
    $end = strtotime('sunday this week', strtotime(date('Y-m-t', $ts)));
    $prev = date('Y-m-d', strtotime('-1 month', $ts));
    $next = date('Y-m-d', strtotime('+1 month', $ts));
    $title = date('F Y', $ts);
} elseif ($v === 'week') {
    $start = strtotime('monday this week', $ts);
    $end = strtotime('+6 days', $start);
    $prev = date('Y-m-d', strtotime('-7 days', $ts));
    $next = date('Y-m-d', strtotime('+7 days', $ts));
    $title = date('d M', $start) . ' - ' . date('d M Y', $end);
} else {
    $start = $end = $ts;
    $prev = date('Y-m-d', strtotime('-1 day', $ts));
    $next = date('Y-m-d', strtotime('+1 day', $ts));
    $title = date('l, d F Y', $ts);
}

$sql = "SELECT a.*, u.full_name cust, s.name svc, su.full_name stylist
        FROM appointments a
        JOIN users u ON u.id = a.customer_id
        JOIN services s ON s.id = a.service_id
        JOIN staff st ON st.id = a.staff_id
        JOIN users su ON su.id = st.user_id
        WHERE a.appt_date BETWEEN ? AND ?" . ($sf ? ' AND a.staff_id = ?' : '') . ' ORDER BY a.appt_time';
$st = $pdo->prepare($sql);
$params = [date('Y-m-d', $start), date('Y-m-d', $end)];
if ($sf) $params[] = $sf;
$st->execute($params);
$by = [];
foreach ($st->fetchAll() as $a) {
    $by[$a['appt_date']][] = $a;
}

$shiftSql = "SELECT ss.weekday, u.full_name, TIME_FORMAT(ss.start_time,'%H:%i') s, TIME_FORMAT(ss.end_time,'%H:%i') e
             FROM staff_schedules ss
             JOIN staff t ON t.id = ss.staff_id
             JOIN users u ON u.id = t.user_id" . ($sf ? ' WHERE t.id = ?' : '');
$shSt = $pdo->prepare($shiftSql);
$shSt->execute($sf ? [$sf] : []);
$shift = [];
foreach ($shSt->fetchAll() as $r) {
    $shift[$r['weekday']][] = explode(' ', $r['full_name'])[0] . ' ' . $r['s'] . '-' . $r['e'];
}

$staff = $pdo->query("SELECT s.id, u.full_name FROM staff s JOIN users u ON u.id = s.user_id ORDER BY u.full_name")->fetchAll();
$gConn = google_connection_info($pdo, $uid);
$gConfigured = google_is_configured();
$gErrCount = 0;
if ($gConfigured && $gConn) {
    $geSt = $pdo->prepare("SELECT COUNT(*) FROM google_calendar_events WHERE user_id = ? AND sync_status = 'error'");
    $geSt->execute([$uid]);
    $gErrCount = (int)$geSt->fetchColumn();
}

a_head('Calendar');
$qs = fn($arr) => '?' . http_build_query(array_merge(['v' => $v, 'd' => $d, 'staff' => $sf], $arr));
?>
<div class="cardx d-flex flex-wrap justify-content-between align-items-center gap-2">
  <div>
    <strong>Google Calendar Integration</strong><br>
    <?php if (!$gConfigured): ?>
      <small class="text-muted">OAuth credentials not configured yet. Configure <code>GOOGLE_CLIENT_ID</code> &amp; <code>GOOGLE_CLIENT_SECRET</code> in <code>.env</code> (see <code>config/google.php</code>).</small>
    <?php elseif ($gConn): ?>
      <small class="text-success">Connected as <strong><?= e($gConn['google_email'] ?: 'Google Account') ?></strong> &mdash; appointments sync automatically.</small>
      <?php if ($gErrCount > 0): ?>
        <br><small class="text-danger"><?= $gErrCount ?> event sync error(s) pending retry.</small>
      <?php endif; ?>
    <?php else: ?>
      <small class="text-muted">Connect your Google account to sync appointments directly with Google Calendar.</small>
    <?php endif; ?>
  </div>
  <div class="d-flex gap-2">
    <?php if ($gConfigured && $gConn): ?>
      <?php if ($gErrCount > 0): ?>
        <form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= csrf_token() ?>"><input type="hidden" name="do" value="google_retry_errors"><button class="btn btn-sm btn-warning">Retry Failed (<?= $gErrCount ?>)</button></form>
      <?php endif; ?>
      <form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= csrf_token() ?>"><input type="hidden" name="do" value="google_sync_all"><button class="btn btn-sm btn-outline-secondary">Sync Upcoming</button></form>
      <form method="post" class="d-inline" onsubmit="return confirm('Disconnect Google Calendar?')"><input type="hidden" name="csrf" value="<?= csrf_token() ?>"><input type="hidden" name="do" value="google_disconnect"><button class="btn btn-sm btn-outline-danger">Disconnect</button></form>
    <?php elseif ($gConfigured): ?>
      <a class="btn btn-sm btn-rose" href="../google-auth.php?return=<?= urlencode(BASE_URL . '/admin/calendar.php') ?>">Connect Google Account</a>
    <?php endif; ?>
  </div>
</div>

<div class="cardx d-flex flex-wrap gap-2 align-items-center justify-content-between">
  <div class="btn-group">
    <a class="btn btn-light" href="<?= e($qs(['d' => $prev])) ?>">&laquo;</a>
    <a class="btn btn-light" href="<?= e($qs(['d' => date('Y-m-d')])) ?>">Today</a>
    <a class="btn btn-light" href="<?= e($qs(['d' => $next])) ?>">&raquo;</a>
  </div>
  <h5 class="m-0"><?= e($title) ?></h5>
  <div class="d-flex gap-2 flex-wrap">
    <div class="btn-group">
      <?php foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month'] as $k => $l): ?>
        <a class="btn <?= $v === $k ? 'btn-rose' : 'btn-light' ?>" href="<?= e($qs(['v' => $k])) ?>"><?= e($l) ?></a>
      <?php endforeach; ?>
    </div>
    <?php if (!$mine): ?>
      <form method="get">
        <input type="hidden" name="v" value="<?= e($v) ?>">
        <input type="hidden" name="d" value="<?= e($d) ?>">
        <select class="form-select" name="staff" onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()">
          <option value="0">All staff</option>
          <?php foreach ($staff as $s): ?>
            <option value="<?= (int)$s['id'] ?>" <?= $sf == $s['id'] ? 'selected' : '' ?>><?= e($s['full_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </form>
    <?php endif; ?>
    <a class="btn btn-light" href="../ical.php">Export .ics</a>
  </div>
</div>

<div class="cal <?= $v === 'day' ? 'one' : '' ?>">
  <?php if ($v !== 'day') foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $h) echo "<div class='h'>$h</div>"; ?>
  <?php for ($t = $start; $t <= $end; $t = strtotime('+1 day', $t)): $k = date('Y-m-d', $t); ?>
    <div class="d" style="<?= $v === 'month' && date('m', $t) !== date('m', $ts) ? 'opacity:.5' : '' ?>">
      <b><?= date($v === 'day' ? 'd M' : 'j', $t) ?></b>
      <?php if ($v !== 'month' && !empty($shift[date('N', $t)])): ?>
        <div class="text-muted" style="font-size:.68rem">Shifts: <?= e(implode(', ', $shift[date('N', $t)])) ?></div>
      <?php endif; ?>
      <?php foreach (($by[$k] ?? []) as $a): ?>
        <a class="ev <?= e($a['status']) ?>" title="<?= e($a['svc'] . ' - ' . $a['stylist']) ?>" href="<?= $role === 'stylist' ? 'stylist.php' : 'appointments.php?customer=' . (int)$a['customer_id'] ?>">
          <?= substr($a['appt_time'], 0, 5) . ' ' . e($a['cust']) . ($v === 'month' ? '' : ' - ' . e($a['svc'])) ?>
        </a>
      <?php endforeach; ?>
    </div>
  <?php endfor; ?>
</div>
<p class="small mt-3"><span class="badge" style="background:#e0a800;color:#222">Pending</span> <span class="badge bg-primary">Approved</span> <span class="badge bg-success">Completed</span> <span class="badge bg-secondary">Cancelled/Rejected</span></p>
<?php a_foot(); ?>
