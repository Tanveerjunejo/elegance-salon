<?php
require '../includes/admin_layout.php';
require_once '../includes/appointments_helper.php';
require_role(['admin', 'receptionist']);

$errs = [];
function slot_list(): array {
    $o = [];
    for ($t = strtotime('10:00'); $t <= strtotime('18:30'); $t += 1800) {
        $o[] = date('H:i', $t);
    }
    return $o;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($do === 'status') {
        $res = update_appointment_status_safe($pdo, $id, trim($_POST['status'] ?? ''));
        if ($res['ok']) {
            flash('Appointment status updated and customer notified.');
            redirect_with_tab('appointments.php');
        }
        $errs['status'] = $res['error'];
    } elseif ($do === 'create') {
        $errs = validate($_POST, ['customer_id' => 'int', 'service_id' => 'int', 'staff_id' => 'int', 'date' => 'date', 'time' => 'time', 'notes' => '?text']);
        if (!$errs) {
            $res = create_appointment_safe(
                $pdo,
                (int)$_POST['customer_id'],
                (int)$_POST['service_id'],
                (int)$_POST['staff_id'],
                trim($_POST['date']),
                trim($_POST['time']),
                trim($_POST['notes'] ?? ''),
                'approved',
                true
            );
            if ($res['ok']) {
                flash('Appointment #' . $res['appointment_id'] . ' created and confirmed.');
                redirect_with_tab('appointments.php');
            }
            $errs[$res['field'] ?? 'time'] = $res['error'];
        }
    } elseif ($do === 'move') {
        $errs = validate($_POST, ['date' => 'date', 'time' => 'time', 'staff_id' => 'int']);
        if (!$errs) {
            $res = reschedule_appointment_safe(
                $pdo,
                $id,
                trim($_POST['date']),
                trim($_POST['time']),
                (int)$_POST['staff_id'],
                null,
                null,
                true
            );
            if ($res['ok']) {
                flash('Appointment #' . $id . ' rescheduled / stylist updated.');
                redirect_with_tab('appointments.php');
            }
            $errs[$res['field'] ?? 'time'] = $res['error'];
        }
    }
}

$f = [];
$p = [];
$status = $_GET['status'] ?? '';
$per = $_GET['per'] ?? '';
$custFilter = (int)($_GET['customer'] ?? 0);

if (in_array($status, ['pending', 'approved', 'rejected', 'completed', 'cancelled', 'no_show'], true)) {
    $f[] = 'a.status = ?';
    $p[] = $status;
}
if ($per === 'today') {
    $f[] = 'a.appt_date = CURDATE()';
} elseif ($per === 'week') {
    $f[] = 'YEARWEEK(a.appt_date, 1) = YEARWEEK(CURDATE(), 1)';
} elseif ($per === 'month') {
    $f[] = "DATE_FORMAT(a.appt_date, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')";
}
if ($custFilter > 0) {
    $f[] = 'a.customer_id = ?';
    $p[] = $custFilter;
}

$whereSql = $f ? ' WHERE ' . implode(' AND ', $f) : '';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;

$cntSt = $pdo->prepare("SELECT COUNT(*) FROM appointments a" . $whereSql);
$cntSt->execute($p);
$totalRows = (int)$cntSt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$st = $pdo->prepare(
    "SELECT a.*, u.full_name cust, s.name svc, COALESCE(NULLIF(a.duration_min,0), s.duration_min) dur, su.full_name stylist
     FROM appointments a
     JOIN users u ON u.id = a.customer_id
     JOIN services s ON s.id = a.service_id
     JOIN staff st ON st.id = a.staff_id
     JOIN users su ON su.id = st.user_id"
    . $whereSql .
    " ORDER BY a.appt_date DESC, a.appt_time DESC LIMIT ? OFFSET ?"
);
foreach ($p as $i => $val) {
    $st->bindValue($i + 1, $val);
}
$st->bindValue(count($p) + 1, $perPage, PDO::PARAM_INT);
$st->bindValue(count($p) + 2, $offset, PDO::PARAM_INT);
$st->execute();
$rows = $st->fetchAll();

$custs = $pdo->query("SELECT id, full_name FROM users WHERE role='customer' ORDER BY full_name")->fetchAll();
$staff = $pdo->query("SELECT s.id, u.full_name FROM staff s JOIN users u ON u.id=s.user_id WHERE s.is_active=1 ORDER BY u.full_name")->fetchAll();
$svcs = $pdo->query("SELECT s.id, s.name, s.duration_min, c.name cat FROM services s JOIN categories c ON c.id=s.category_id WHERE s.is_available=1 AND c.gender='women' ORDER BY c.name, s.name")->fetchAll();
$svcStaffMap = [];
foreach ($pdo->query('SELECT staff_id, service_id FROM staff_services') as $mr) {
    $svcStaffMap[(int)$mr['service_id']][] = (int)$mr['staff_id'];
}

$custProfile = null;
$custPrevSvcs = [];
if ($custFilter > 0) {
    $cpSt = $pdo->prepare("SELECT u.*, su.full_name pref_stylist FROM users u LEFT JOIN staff st ON st.id = u.preferred_staff_id LEFT JOIN users su ON su.id = st.user_id WHERE u.id = ? AND u.role = 'customer'");
    $cpSt->execute([$custFilter]);
    $custProfile = $cpSt->fetch();
    if ($custProfile) {
        $psSt = $pdo->prepare("SELECT s.name, COUNT(*) cnt FROM appointments a JOIN services s ON s.id = a.service_id WHERE a.customer_id = ? AND a.status NOT IN ('cancelled','rejected') GROUP BY s.id ORDER BY cnt DESC LIMIT 6");
        $psSt->execute([$custFilter]);
        $custPrevSvcs = $psSt->fetchAll();
    }
}

a_head('Appointments', ['admin', 'receptionist']);
$staffSel = function ($sel = '', $cls = 'form-select form-select-sm') use ($staff) {
    $h = '<select class="' . $cls . '" name="staff_id">';
    foreach ($staff as $s) {
        $h .= '<option value="' . (int)$s['id'] . '" ' . ($sel == $s['id'] ? 'selected' : '') . '>' . e($s['full_name']) . '</option>';
    }
    return $h . '</select>';
};
$timeSel = function ($sel = '', $cls = 'form-select form-select-sm') {
    $h = '<select class="' . $cls . '" name="time">';
    foreach (slot_list() as $t) {
        $h .= '<option value="' . $t . '" ' . ($sel === $t ? 'selected' : '') . '>' . $t . '</option>';
    }
    return $h . '</select>';
};
?>
<?= show_errs($errs) ?>
<?php if ($custProfile): ?>
<div class="cardx border-start border-4" style="border-color:var(--rose) !important;">
  <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
    <div>
      <h5 class="mb-1">Client Profile: <?= e($custProfile['full_name']) ?></h5>
      <div class="small text-muted">
        Email: <?= e($custProfile['email']) ?> &middot; Phone: <?= e($custProfile['phone'] ?: '-') ?>
        <?php if (!empty($custProfile['address'])): ?> &middot; Address: <?= e($custProfile['address']) ?><?php endif; ?>
        <?php if (!empty($custProfile['pref_stylist'])): ?> &middot; Preferred Stylist: <strong><?= e($custProfile['pref_stylist']) ?></strong><?php endif; ?>
      </div>
      <?php if (!empty($custProfile['preferences'])): ?><div class="small mt-1"><strong>Preferences:</strong> <?= e($custProfile['preferences']) ?></div><?php endif; ?>
      <?php if (!empty($custProfile['notes'])): ?><div class="small mt-1"><strong>Notes:</strong> <?= e($custProfile['notes']) ?></div><?php endif; ?>
      <?php if ($custPrevSvcs): ?>
        <div class="small mt-1"><strong>Services Used:</strong> <?= e(implode(', ', array_map(fn($x) => $x['name'] . ' (' . $x['cnt'] . 'x)', $custPrevSvcs))) ?></div>
      <?php endif; ?>
    </div>
    <a class="btn btn-sm btn-light" href="crud.php?m=customers&edit=<?= (int)$custProfile['id'] ?>">Edit Client</a>
  </div>
</div>
<?php endif; ?>
<div class="cardx">
  <h5>Create appointment</h5>
  <form method="post" class="row g-2" id="adminBookForm">
    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
    <input type="hidden" name="do" value="create">
    <div class="col-md-3">
      <select class="form-select" name="customer_id" required>
        <option value="">Customer</option>
        <?php foreach ($custs as $c): ?>
          <option value="<?= (int)$c['id'] ?>"><?= e($c['full_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-3">
      <select class="form-select" name="service_id" id="adminSvc" required>
        <option value="">Service</option>
        <?php
        $g = '';
        foreach ($svcs as $s) {
            if ($g !== $s['cat']) {
                if ($g !== '') echo '</optgroup>';
                $g = $s['cat'];
                echo '<optgroup label="' . e($g) . '">';
            }
            echo '<option value="' . (int)$s['id'] . '">' . e($s['name']) . ' (' . (int)$s['duration_min'] . 'm)</option>';
        }
        if ($g !== '') echo '</optgroup>';
        ?>
      </select>
    </div>
    <div class="col-md-2">
      <select class="form-select" name="staff_id" id="adminStaff" required>
        <option value="">Stylist</option>
        <?php foreach ($staff as $s): ?>
          <option value="<?= (int)$s['id'] ?>"><?= e($s['full_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2"><input class="form-control" type="date" name="date" id="adminDate" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required></div>
    <div class="col-md-2">
      <select class="form-select" name="time" id="adminTime" required>
        <option value="">Choose stylist</option>
      </select>
    </div>
    <div class="col-md-9"><input class="form-control" name="notes" placeholder="Notes (optional)" maxlength="255" <?= pat('text') ?>></div>
    <div class="col-md-3"><button class="btn btn-rose w-100">Create (auto-approved)</button></div>
  </form>
</div>

<div class="cardx">
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <form class="row g-2" method="get">
      <?php if ($custFilter > 0): ?><input type="hidden" name="customer" value="<?= $custFilter ?>"><?php endif; ?>
      <div class="col-auto">
        <select class="form-select" name="status">
          <option value="">All statuses</option>
          <?php foreach (['pending', 'approved', 'completed', 'cancelled', 'rejected', 'no_show'] as $s): ?>
            <option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= ucfirst(str_replace('_', ' ', $s)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-auto">
        <select class="form-select" name="per">
          <option value="">All dates</option>
          <option value="today" <?= $per === 'today' ? 'selected' : '' ?>>Today</option>
          <option value="week" <?= $per === 'week' ? 'selected' : '' ?>>This week</option>
          <option value="month" <?= $per === 'month' ? 'selected' : '' ?>>This month</option>
        </select>
      </div>
      <div class="col-auto"><button class="btn btn-rose">Filter</button></div>
      <?php if ($custFilter > 0 || $status !== '' || $per !== ''): ?>
        <div class="col-auto"><a class="btn btn-light" href="appointments.php">Reset</a></div>
      <?php endif; ?>
    </form>
    <small class="text-muted">Showing <?= count($rows) ?> of <?= $totalRows ?> appointments</small>
  </div>

  <div class="table-responsive">
    <table class="t">
      <tr>
        <th>#</th>
        <th>When</th>
        <th>Customer</th>
        <th>Service</th>
        <th>Stylist</th>
        <th>Total</th>
        <th>Status</th>
        <th>Actions</th>
      </tr>
      <?php foreach ($rows as $a):
          $finalTotal = max(0, ((float)$a['price'] - (float)$a['discount']) + (float)$a['tax_amount']);
      ?>
      <tr>
        <td><?= (int)$a['id'] ?></td>
        <td>
          <?= e($a['appt_date']) ?><br>
          <small><?= substr($a['appt_time'], 0, 5) ?><?= $a['end_time'] ? '-' . substr($a['end_time'], 0, 5) : '' ?> (<?= (int)$a['dur'] ?>m)</small>
        </td>
        <td><?= e($a['cust']) ?></td>
        <td><?= e($a['svc']) ?></td>
        <td><?= e($a['stylist']) ?></td>
        <td>
          <?= price_fmt($finalTotal) ?><br>
          <small class="text-muted text-capitalize"><?= e($a['payment_status'] ?? 'unpaid') ?></small>
        </td>
        <td><?= status_badge($a['status']) ?></td>
        <td>
          <form method="post" class="d-flex gap-1 mb-1 flex-wrap">
            <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="do" value="status">
            <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
            <?php foreach (['approved' => 'Approve', 'rejected' => 'Reject', 'completed' => 'Complete', 'no_show' => 'No-Show', 'cancelled' => 'Cancel'] as $k => $l): ?>
              <?php if ($a['status'] !== $k): ?>
                <button name="status" value="<?= $k ?>" class="btn btn-sm btn-outline-secondary"><?= $l ?></button>
              <?php endif; ?>
            <?php endforeach; ?>
          </form>
          <details class="admin-resched" data-appt="<?= (int)$a['id'] ?>" data-service="<?= (int)$a['service_id'] ?>">
            <summary class="small text-decoration-underline">Reschedule / assign</summary>
            <form method="post" class="d-flex flex-wrap gap-1 mt-1">
              <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
              <input type="hidden" name="do" value="move">
              <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
              <input class="form-control form-control-sm r-date" style="width:140px" type="date" name="date" value="<?= e($a['appt_date']) ?>" min="<?= date('Y-m-d') ?>" required>
              <?= $timeSel(substr($a['appt_time'], 0, 5), 'form-select form-select-sm r-time') ?>
              <?= $staffSel($a['staff_id'], 'form-select form-select-sm r-staff') ?>
              <button class="btn btn-sm btn-rose">Save</button>
            </form>
          </details>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?>
        <tr><td colspan="8">No appointments found.</td></tr>
      <?php endif; ?>
    </table>
  </div>
  <?= render_pagination($page, $totalPages) ?>
</div>
<script>
(function(){
  const svcStaffMap = <?= json_encode($svcStaffMap) ?>;
  const svc = document.getElementById('adminSvc');
  const stf = document.getElementById('adminStaff');
  const dt = document.getElementById('adminDate');
  const tm = document.getElementById('adminTime');
  const allStaffOpts = stf ? [...stf.options] : [];

  async function loadCreateSlots() {
    if (!stf || !dt || !tm) return;
    if (!stf.value || !dt.value) {
      tm.innerHTML = '<option value="">Choose stylist & date</option>';
      return;
    }
    tm.innerHTML = '<option value="">Loading...</option>';
    try {
      const qs = new URLSearchParams({
        staff_id: stf.value,
        date: dt.value,
        service_id: svc && svc.value ? svc.value : '0',
        allow_past: '1'
      });
      const r = await fetch('../api/slots.php?' + qs.toString());
      const slots = await r.json();
      tm.innerHTML = (slots && slots.length)
        ? slots.map(t => `<option value="${t}">${t}</option>`).join('')
        : '<option value="">No available slots</option>';
    } catch (e) {
      tm.innerHTML = '<option value="">Error loading slots</option>';
    }
  }

  function filterAdminStaff() {
    if (!svc || !stf) return;
    const cur = stf.value;
    const sid = svc.value;
    const allowed = (sid && svcStaffMap[sid] && svcStaffMap[sid].length) ? svcStaffMap[sid] : null;
    stf.innerHTML = '';
    allStaffOpts.forEach(o => {
      if (!o.value || !allowed || allowed.includes(+o.value)) stf.add(o.cloneNode(true));
    });
    stf.value = cur;
    if (stf.selectedIndex === -1) stf.selectedIndex = 0;
    loadCreateSlots();
  }

  if (svc) svc.addEventListener('change', filterAdminStaff);
  if (stf) stf.addEventListener('change', loadCreateSlots);
  if (dt) dt.addEventListener('change', loadCreateSlots);
  filterAdminStaff();

  document.querySelectorAll('.admin-resched').forEach(box => {
    const rDate = box.querySelector('.r-date');
    const rTime = box.querySelector('.r-time');
    const rStaff = box.querySelector('.r-staff');
    const loadR = async () => {
      if (!rDate.value || !rStaff.value) return;
      const prev = rTime.value;
      const qs = new URLSearchParams({
        staff_id: rStaff.value,
        date: rDate.value,
        service_id: box.dataset.service || '0',
        exclude_id: box.dataset.appt || '0',
        allow_past: '1'
      });
      try {
        const res = await fetch('../api/slots.php?' + qs.toString());
        const slots = await res.json();
        if (slots && slots.length) {
          rTime.innerHTML = slots.map(t => `<option value="${t}" ${t === prev ? 'selected' : ''}>${t}</option>`).join('');
        } else {
          rTime.innerHTML = '<option value="">No slots</option>';
        }
      } catch (e) {}
    };
    box.addEventListener('toggle', () => { if (box.open) loadR(); });
    rDate.addEventListener('change', loadR);
    rStaff.addEventListener('change', loadR);
  });
})();
</script>
<?php a_foot(); ?>
