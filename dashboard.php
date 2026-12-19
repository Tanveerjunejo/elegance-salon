<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/appointments_helper.php';
require_role(['customer']);
$pageTitle = 'My Dashboard';
require 'includes/header.php';

$errs = [];
$uid = (int)$_SESSION['user']['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    $do = $_POST['do'] ?? '';

    if ($do === 'cancel') {
        $res = update_appointment_status_safe($pdo, $id, 'cancelled', null, $uid);
        if ($res['ok']) {
            flash('Appointment cancelled.');
            redirect_with_tab('dashboard.php');
        }
        $errs['appointment'] = $res['error'];
    } elseif ($do === 'move') {
        $errs = validate($_POST, ['date' => 'date', 'time' => 'time']);
        if (!$errs) {
            $res = reschedule_appointment_safe($pdo, $id, trim($_POST['date']), trim($_POST['time']), null, 'pending', $uid, false);
            if ($res['ok']) {
                flash('Appointment rescheduled. Awaiting confirmation.');
                redirect_with_tab('dashboard.php');
            }
            $errs[$res['field'] ?? 'time'] = $res['error'];
        }
    } elseif ($do === 'update_profile') {
        $errs = validate($_POST, [
            'full_name' => 'name',
            'phone' => 'phone',
            'address' => '?address',
            'preferences' => '?text',
        ]);
        $gender = $_POST['gender'] ?? '';
        if ($gender !== '' && !in_array($gender, ['male', 'female', 'other'], true)) {
            $errs['gender'] = 'Invalid gender option.';
        }
        $prefStaff = (int)($_POST['preferred_staff_id'] ?? 0);
        if (!$errs) {
            $newName = trim($_POST['full_name']);
            $pdo->prepare('UPDATE users SET full_name = ?, phone = ?, address = ?, gender = ?, preferences = ?, preferred_staff_id = ? WHERE id = ?')
                ->execute([
                    $newName,
                    trim($_POST['phone']),
                    trim((string)($_POST['address'] ?? '')) ?: null,
                    $gender !== '' ? $gender : null,
                    trim((string)($_POST['preferences'] ?? '')) ?: null,
                    $prefStaff > 0 ? $prefStaff : null,
                    $uid,
                ]);
            $_SESSION['user']['name'] = $newName;
            log_activity($pdo, 'customer_profile_update', 'user', $uid, 'Customer updated profile & preferences');
            flash('Profile and preferences saved.');
            redirect_with_tab('dashboard.php');
        }
    } elseif ($do === 'change_password') {
        $cur = (string)($_POST['current_password'] ?? '');
        $new = (string)($_POST['new_password'] ?? '');
        $cfm = (string)($_POST['confirm_password'] ?? '');
        $hSt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $hSt->execute([$uid]);
        $hash = (string)$hSt->fetchColumn();
        if ($cur === '' || !password_verify($cur, $hash)) {
            $errs['current_password'] = 'Current password is incorrect.';
        } elseif (!rx_ok('password', $new)) {
            $errs['new_password'] = $RULES['password'][1];
        } elseif ($new !== $cfm) {
            $errs['confirm_password'] = 'New passwords do not match.';
        }
        if (!$errs) {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), $uid]);
            invalidate_user_sessions($pdo, $uid, true);
            log_activity($pdo, 'password_changed', 'user', $uid, 'Customer changed password');
            flash('Password updated. Other active sessions have been logged out.');
            redirect_with_tab('dashboard.php');
        }
    } elseif ($do === 'google_disconnect') {
        google_disconnect_user($pdo, $uid);
        flash('Google Calendar disconnected.');
        redirect_with_tab('dashboard.php');
    } elseif ($do === 'google_sync_all') {
        $upSt = $pdo->prepare("SELECT id FROM appointments WHERE customer_id = ? AND status IN ('pending','approved') AND appt_date >= CURDATE()");
        $upSt->execute([$uid]);
        $count = 0;
        foreach ($upSt->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            $r = google_sync_appointment($pdo, (int)$aid);
            if (!empty($r['synced'])) $count++;
        }
        flash("Synced {$count} upcoming appointment(s) to Google Calendar.");
        redirect_with_tab('dashboard.php');
    }
}

$meSt = $pdo->prepare('SELECT id, full_name, email, phone, address, gender, preferences, preferred_staff_id FROM users WHERE id = ?');
$meSt->execute([$uid]);
$me = $meSt->fetch();

$staffOpts = $pdo->query("SELECT s.id, u.full_name FROM staff s JOIN users u ON u.id = s.user_id WHERE s.is_active = 1 ORDER BY u.full_name")->fetchAll();

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;
$cntSt = $pdo->prepare('SELECT COUNT(*) FROM appointments WHERE customer_id = ?');
$cntSt->execute([$uid]);
$totalRows = (int)$cntSt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$st = $pdo->prepare(
    "SELECT a.*, s.name service, COALESCE(NULLIF(a.duration_min,0), s.duration_min) dur, u.full_name stylist
     FROM appointments a
     JOIN services s ON s.id = a.service_id
     JOIN staff st ON st.id = a.staff_id
     JOIN users u ON u.id = st.user_id
     WHERE a.customer_id = ?
     ORDER BY a.appt_date DESC, a.appt_time DESC
     LIMIT ? OFFSET ?"
);
$st->bindValue(1, $uid, PDO::PARAM_INT);
$st->bindValue(2, $perPage, PDO::PARAM_INT);
$st->bindValue(3, $offset, PDO::PARAM_INT);
$st->execute();
$rows = $st->fetchAll();

$myPaySt = $pdo->prepare(
    "SELECT p.id, p.appointment_id, p.amount, p.method, p.status, p.paid_at, s.name svc
     FROM payments p
     JOIN appointments a ON a.id = p.appointment_id
     JOIN services s ON s.id = a.service_id
     WHERE a.customer_id = ?
     ORDER BY p.paid_at DESC
     LIMIT 15"
);
$myPaySt->execute([$uid]);
$myPayments = $myPaySt->fetchAll();

$mySalesSt = $pdo->prepare('SELECT id, invoice_no, total_amount, paid_amount, payment_status, created_at FROM product_sales WHERE customer_id = ? ORDER BY created_at DESC LIMIT 10');
$mySalesSt->execute([$uid]);
$mySales = $mySalesSt->fetchAll();

$gConn = google_connection_info($pdo, $uid);
$gConfigured = google_is_configured();
?>
<?php require 'includes/banner.php'; ?>
<div class="container sec">
  <?php
  if (!empty($_SESSION['flash'])) {
      $ft = in_array($_SESSION['flash_type'] ?? 'success', ['success','danger','warning','info'], true) ? $_SESSION['flash_type'] : 'success';
      echo '<div class="alert alert-'.$ft.'">' . e($_SESSION['flash']) . '</div>';
      unset($_SESSION['flash'], $_SESSION['flash_type']);
  }
  echo show_errs($errs);
  ?>

  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <h2 class="h2 mb-0">Hello, <?= e($me['full_name'] ?? $_SESSION['user']['name']) ?></h2>
    <div class="d-flex flex-wrap gap-2">
      <a class="btn btn-rose" href="book.php">New appointment</a>
      <a class="btn btn-line" href="ical.php">Add to calendar (.ics)</a>
      <a class="btn btn-outline-secondary" href="feedback.php">Submit Feedback</a>
    </div>
  </div>

  <details class="card border-0 shadow-sm mb-4" style="border-radius:14px;" <?= !empty($errs['current_password']) || !empty($errs['new_password']) || !empty($errs['confirm_password']) ? 'open' : '' ?>>
    <summary class="card-body fw-semibold" style="cursor:pointer;">
      My Profile, Preferences &amp; Change Password
    </summary>
    <div class="card-body border-top pt-3">
      <div class="row g-4">
        <div class="col-lg-7">
          <h6 class="fw-semibold mb-3">Update Profile &amp; Preferences</h6>
          <form method="post" class="row g-2">
            <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="do" value="update_profile">
            <div class="col-md-6">
              <label class="form-label small">Full Name</label>
              <input class="form-control form-control-sm" name="full_name" value="<?= e($me['full_name'] ?? '') ?>" required <?= pat('name') ?>>
            </div>
            <div class="col-md-6">
              <label class="form-label small">Phone</label>
              <input class="form-control form-control-sm" type="tel" name="phone" value="<?= e($me['phone'] ?? '') ?>" required <?= pat('phone') ?>>
            </div>
            <div class="col-md-6">
              <label class="form-label small">Preferred Stylist</label>
              <select class="form-select form-select-sm" name="preferred_staff_id">
                <option value="0">-- No Preference --</option>
                <?php foreach ($staffOpts as $so): ?>
                  <option value="<?= (int)$so['id'] ?>" <?= (int)($me['preferred_staff_id'] ?? 0) === (int)$so['id'] ? 'selected' : '' ?>><?= e($so['full_name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label small">Gender</label>
              <select class="form-select form-select-sm" name="gender">
                <option value="">-- Prefer not to say --</option>
                <?php foreach (['female' => 'Female', 'male' => 'Male', 'other' => 'Other'] as $gk => $gl): ?>
                  <option value="<?= $gk ?>" <?= ($me['gender'] ?? '') === $gk ? 'selected' : '' ?>><?= $gl ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-12">
              <label class="form-label small">Address</label>
              <input class="form-control form-control-sm" name="address" value="<?= e($me['address'] ?? '') ?>" <?= pat('address') ?>>
            </div>
            <div class="col-12">
              <label class="form-label small">Service / Care Preferences</label>
              <textarea class="form-control form-control-sm" name="preferences" rows="2" maxlength="500" <?= pat_ta('text') ?>><?= e($me['preferences'] ?? '') ?></textarea>
            </div>
            <div class="col-12"><button class="btn btn-sm btn-rose">Save Profile</button></div>
          </form>
        </div>
        <div class="col-lg-5">
          <h6 class="fw-semibold mb-3">Change Password</h6>
          <form method="post" class="row g-2">
            <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="do" value="change_password">
            <div class="col-12">
              <label class="form-label small">Current Password</label>
              <div class="password-wrap position-relative">
                <input class="form-control form-control-sm" type="password" name="current_password" required>
                <?= pwd_toggle_btn() ?>
              </div>
            </div>
            <div class="col-12">
              <label class="form-label small">New Password</label>
              <div class="password-wrap position-relative">
                <input class="form-control form-control-sm" type="password" name="new_password" required <?= pat('password') ?>>
                <?= pwd_toggle_btn() ?>
              </div>
            </div>
            <div class="col-12">
              <label class="form-label small">Confirm New Password</label>
              <div class="password-wrap position-relative">
                <input class="form-control form-control-sm" type="password" name="confirm_password" required>
                <?= pwd_toggle_btn() ?>
              </div>
            </div>
            <div class="col-12"><button class="btn btn-sm btn-outline-dark">Update Password</button></div>
          </form>
        </div>
      </div>
    </div>
  </details>

  <div class="card border-0 shadow-sm mb-4" style="border-radius:14px;">
    <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-3">
      <div>
        <h6 class="mb-1 fw-semibold">Google Calendar Auto-Sync</h6>
        <?php if (!$gConfigured): ?>
          <div class="small text-muted">Google Calendar OAuth is not configured on the server yet. Set <code>GOOGLE_CLIENT_ID</code> and <code>GOOGLE_CLIENT_SECRET</code> in <code>.env</code> (see <code>config/google.php</code>).</div>
        <?php elseif ($gConn): ?>
          <div class="small text-success">Connected as <strong><?= e($gConn['google_email'] ?: 'Google Account') ?></strong> &mdash; new bookings, reschedules, and cancellations sync automatically.</div>
        <?php else: ?>
          <div class="small text-muted">Connect your Google account to automatically sync appointments, updates, and cancellations to your Google Calendar.</div>
        <?php endif; ?>
      </div>
      <div class="d-flex gap-2 flex-wrap">
        <?php if ($gConfigured && $gConn): ?>
          <form method="post" class="d-inline">
            <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="do" value="google_sync_all">
            <button class="btn btn-sm btn-line">Sync Upcoming</button>
          </form>
          <form method="post" class="d-inline" onsubmit="return confirm('Disconnect your Google Calendar account?')">
            <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="do" value="google_disconnect">
            <button class="btn btn-sm btn-outline-danger">Disconnect</button>
          </form>
        <?php elseif ($gConfigured): ?>
          <a class="btn btn-sm btn-rose" href="google-auth.php">Connect Google Calendar</a>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <h4 class="mb-3">My Appointments</h4>
  <div class="table-responsive">
    <table class="t table align-middle">
      <tr>
        <th>#</th>
        <th>Service</th>
        <th>Stylist</th>
        <th>Date &amp; Time</th>
        <th>Total</th>
        <th>Status</th>
        <th>Payment</th>
        <th>Actions</th>
      </tr>
      <?php foreach ($rows as $r):
          $can = in_array($r['status'], ['pending', 'approved'], true) && strtotime($r['appt_date'] . ' ' . $r['appt_time']) >= time();
          $finalTotal = max(0, ((float)$r['price'] - (float)$r['discount']) + (float)$r['tax_amount']);
          $payBadge = match ($r['payment_status'] ?? 'unpaid') {
              'paid' => '<span class="badge bg-success">Paid</span>',
              'partial' => '<span class="badge bg-info text-dark">Partial</span>',
              default => '<span class="badge bg-warning text-dark">Unpaid</span>',
          };
      ?>
      <tr>
        <td><?= (int)$r['id'] ?></td>
        <td><?= e($r['service']) ?><br><small class="text-muted"><?= (int)$r['dur'] ?> min</small></td>
        <td><?= e($r['stylist']) ?></td>
        <td><?= e($r['appt_date']) ?><br><small><?= substr($r['appt_time'], 0, 5) ?><?= $r['end_time'] ? ' - ' . substr($r['end_time'], 0, 5) : '' ?></small></td>
        <td><?= price_fmt($finalTotal) ?><?= (float)$r['tax_amount'] > 0 ? '<br><small class="text-muted">incl. tax</small>' : '' ?></td>
        <td><span class="badge bg-light text-dark text-capitalize border"><?= e(str_replace('_', ' ', $r['status'])) ?></span></td>
        <td><?= $payBadge ?></td>
        <td>
          <?php if ($can): ?>
            <form method="post" class="d-inline">
              <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <input type="hidden" name="do" value="cancel">
              <button class="btn btn-sm btn-outline-secondary" onclick="return confirm('Cancel this appointment?')">Cancel</button>
            </form>
            <details class="d-inline resched-box" data-staff="<?= (int)$r['staff_id'] ?>" data-service="<?= (int)$r['service_id'] ?>" data-appt="<?= (int)$r['id'] ?>">
              <summary class="btn btn-sm btn-line">Reschedule</summary>
              <form method="post" class="d-flex flex-wrap gap-1 mt-2">
                <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <input type="hidden" name="do" value="move">
                <input class="form-control form-control-sm resched-date" style="width:145px" type="date" name="date" min="<?= date('Y-m-d') ?>" value="<?= e($r['appt_date']) ?>" required>
                <select class="form-select form-select-sm resched-time" style="width:110px" name="time" required>
                  <option value="">Select date</option>
                </select>
                <button class="btn btn-sm btn-rose">Save</button>
              </form>
            </details>
          <?php endif; ?>
          <?php if ($can && !$gConn):
              $s0 = strtotime($r['appt_date'] . ' ' . $r['appt_time']);
              $durSec = max(15, (int)$r['dur']) * 60;
              $gc = 'https://calendar.google.com/calendar/render?action=TEMPLATE&text=' . urlencode($r['service'] . ' at ' . get_setting($pdo, 'salon_name', SITE_NAME)) . '&dates=' . date('Ymd\THis', $s0) . '/' . date('Ymd\THis', $s0 + $durSec) . '&location=' . urlencode(get_setting($pdo, 'salon_address', 'Shop 12, DHA, Karachi'));
          ?>
            <a class="btn btn-sm btn-light" target="_blank" href="<?= e($gc) ?>">Add to Google</a>
          <?php endif; ?>
          <?php if (in_array($r['status'], ['approved', 'completed'], true)): ?>
            <a class="btn btn-sm btn-light" target="_blank" href="admin/invoice.php?id=<?= (int)$r['id'] ?>">Invoice</a>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?>
        <tr><td colspan="8" class="text-muted text-center py-4">No appointments yet.</td></tr>
      <?php endif; ?>
    </table>
  </div>
  <?= render_pagination($page, $totalPages) ?>

  <?php if ($myPayments || $mySales): ?>
  <div class="row g-4 mt-4">
    <?php if ($myPayments): ?>
    <div class="col-lg-6">
      <div class="card border-0 shadow-sm h-100" style="border-radius:14px;">
        <div class="card-body">
          <h5 class="mb-3">My Service Payment History</h5>
          <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
              <thead><tr><th>Date</th><th>Service</th><th>Amount</th><th>Method</th><th>Status</th></tr></thead>
              <tbody>
                <?php foreach ($myPayments as $mp): ?>
                  <tr>
                    <td><small><?= e(date('d M Y', strtotime($mp['paid_at']))) ?></small></td>
                    <td><a target="_blank" href="admin/invoice.php?id=<?= (int)$mp['appointment_id'] ?>"><?= e($mp['svc']) ?> (#<?= (int)$mp['appointment_id'] ?>)</a></td>
                    <td><strong><?= price_fmt($mp['amount']) ?></strong></td>
                    <td><small class="text-capitalize"><?= e(str_replace('_', ' ', $mp['method'])) ?></small></td>
                    <td><span class="badge bg-<?= $mp['status'] === 'completed' ? 'success' : ($mp['status'] === 'refunded' ? 'info text-dark' : 'secondary') ?>"><?= e($mp['status']) ?></span></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($mySales): ?>
    <div class="col-lg-6">
      <div class="card border-0 shadow-sm h-100" style="border-radius:14px;">
        <div class="card-body">
          <h5 class="mb-3">My Product Purchases</h5>
          <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
              <thead><tr><th>Invoice</th><th>Date</th><th>Total</th><th>Status</th><th></th></tr></thead>
              <tbody>
                <?php foreach ($mySales as $ms): ?>
                  <tr>
                    <td><strong><?= e($ms['invoice_no']) ?></strong></td>
                    <td><small><?= e(date('d M Y', strtotime($ms['created_at']))) ?></small></td>
                    <td><?= price_fmt($ms['total_amount']) ?></td>
                    <td><span class="badge bg-<?= $ms['payment_status'] === 'paid' ? 'success' : 'warning text-dark' ?>"><?= e($ms['payment_status']) ?></span></td>
                    <td><a class="btn btn-sm btn-light" target="_blank" href="admin/invoice.php?sale_id=<?= (int)$ms['id'] ?>">Receipt</a></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<script>
document.querySelectorAll('.resched-box').forEach(box => {
  const dateInp = box.querySelector('.resched-date');
  const timeSel = box.querySelector('.resched-time');
  const loadSlots = async () => {
    if (!dateInp.value) return;
    timeSel.innerHTML = '<option value="">Loading...</option>';
    try {
      const qs = new URLSearchParams({
        staff_id: box.dataset.staff,
        service_id: box.dataset.service,
        exclude_id: box.dataset.appt,
        date: dateInp.value
      });
      const res = await fetch('api/slots.php?' + qs.toString());
      const slots = await res.json();
      timeSel.innerHTML = (slots && slots.length)
        ? slots.map(t => `<option value="${t}">${t}</option>`).join('')
        : '<option value="">No slots</option>';
    } catch (e) {
      timeSel.innerHTML = '<option value="">Error</option>';
    }
  };
  box.addEventListener('toggle', () => { if (box.open) loadSlots(); });
  dateInp.addEventListener('change', loadSlots);
});
</script>
<?php require 'includes/footer.php'; ?>
