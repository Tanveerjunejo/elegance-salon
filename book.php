<?php 
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/appointments_helper.php';
require_role(['customer']);
$pageTitle = 'Book Appointment';
require 'includes/header.php';

$svcs = $pdo->query("SELECT s.id, s.name, s.price, s.duration_min, c.name cat FROM services s JOIN categories c ON c.id=s.category_id WHERE s.is_available=1 AND c.gender='women' ORDER BY c.name, s.name")->fetchAll();
$staff = $pdo->query("SELECT st.id, u.full_name, st.title FROM staff st JOIN users u ON u.id=st.user_id WHERE st.is_active=1 ORDER BY u.full_name")->fetchAll();
$map = [];
foreach ($pdo->query('SELECT staff_id, service_id FROM staff_services') as $r) {
    $map[$r['service_id']][] = (int)$r['staff_id'];
}
$taxRate = (float)get_setting($pdo, 'tax_rate', '13.00');
$taxLabel = get_setting($pdo, 'tax_label', 'Sales Tax (GST)');

$errs = [];
$msg = '';
$selectedService = $_GET['service'] ?? $_POST['service_id'] ?? '';
$selectedStaff = $_POST['staff_id'] ?? '';
$selectedDate = $_POST['date'] ?? $_GET['date'] ?? date('Y-m-d');
$selectedNotes = $_POST['notes'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $errs = validate($_POST, ['service_id' => 'int', 'staff_id' => 'int', 'date' => 'date', 'time' => 'time', 'notes' => '?text']);
    if (!$errs) {
        $res = create_appointment_safe(
            $pdo,
            (int)$_SESSION['user']['id'],
            (int)$_POST['service_id'],
            (int)$_POST['staff_id'],
            trim($_POST['date']),
            trim($_POST['time']),
            trim($_POST['notes'] ?? ''),
            'pending',
            false
        );
        if ($res['ok']) {
            $msg = 'Booking request #' . $res['appointment_id'] . ' received. We will confirm your appointment shortly.';
            $selectedNotes = '';
        } else {
            $errs[$res['field'] ?? 'time'] = $res['error'];
        }
    }
}
?>
<div class="auth-box" style="max-width:600px">
  <h3>Book an appointment</h3>
  <?php if ($msg): ?>
    <div class="alert alert-success"><?= e($msg) ?> <a href="dashboard.php">View my appointments</a></div>
  <?php endif; ?>
  <?= show_errs($errs) ?>
  <form method="post" id="bf">
    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
    <label class="form-label small fw-semibold">Service</label>
    <select class="form-select mb-3" name="service_id" id="svc" required>
      <option value="">Choose a service</option>
      <?php
      $g = '';
      foreach ($svcs as $s) {
          if ($g !== $s['cat']) {
              if ($g !== '') echo '</optgroup>';
              $g = $s['cat'];
              echo '<optgroup label="' . e($g) . '">';
          }
          $sel = ((string)$selectedService === (string)$s['id']) ? 'selected' : '';
          echo '<option value="' . (int)$s['id'] . '" data-dur="' . (int)$s['duration_min'] . '" data-price="' . (float)$s['price'] . '" ' . $sel . '>'
             . e($s['name']) . ' - ' . price_fmt($s['price']) . ' (' . (int)$s['duration_min'] . ' min)</option>';
      }
      if ($g !== '') echo '</optgroup>';
      ?>
    </select>

    <label class="form-label small fw-semibold">Stylist</label>
    <select class="form-select mb-3" name="staff_id" id="staff" required>
      <option value="">Choose a stylist</option>
      <?php foreach ($staff as $s): ?>
        <option value="<?= (int)$s['id'] ?>" <?= ((string)$selectedStaff === (string)$s['id']) ? 'selected' : '' ?>>
          <?= e($s['full_name']) . ($s['title'] ? ' - ' . e($s['title']) : '') ?>
        </option>
      <?php endforeach; ?>
    </select>

    <label class="form-label small fw-semibold">Appointment Date</label>
    <input class="form-control mb-3" type="date" name="date" id="date" min="<?= date('Y-m-d') ?>" value="<?= e($selectedDate) ?>" required>

    <label class="form-label small fw-semibold">Available Time Slot</label>
    <select class="form-select mb-3" name="time" id="time" required>
      <option value="">Choose stylist and date first</option>
    </select>

    <div id="priceSummary" class="alert alert-light border small mb-3 d-none">
      <div class="d-flex justify-content-between"><span>Service Price:</span><strong id="sumSub">-</strong></div>
      <div class="d-flex justify-content-between"><span><?= e($taxLabel) ?> (<?= e(number_format($taxRate, 2)) ?>%):</span><span id="sumTax">-</span></div>
      <div class="d-flex justify-content-between border-top pt-1 mt-1"><span>Estimated Total:</span><strong id="sumTotal">-</strong></div>
    </div>

    <label class="form-label small fw-semibold">Notes (Optional)</label>
    <textarea class="form-control mb-3" name="notes" placeholder="Any specific requirements or notes" maxlength="255" <?= pat_ta('text') ?>><?= e($selectedNotes) ?></textarea>
    <button class="btn btn-rose w-100">Request appointment</button>
  </form>
</div>
<script>
const map = <?= json_encode($map) ?>;
const taxRate = <?= json_encode($taxRate) ?>;
const svc = document.getElementById('svc');
const staff = document.getElementById('staff');
const date = document.getElementById('date');
const time = document.getElementById('time');
const all = [...staff.options];

function updatePriceSummary() {
  const opt = svc.options[svc.selectedIndex];
  const box = document.getElementById('priceSummary');
  if (!opt || !opt.dataset.price) {
    box.classList.add('d-none');
    return;
  }
  const p = parseFloat(opt.dataset.price) || 0;
  const tax = Math.round(p * (taxRate / 100) * 100) / 100;
  const tot = Math.round((p + tax) * 100) / 100;
  const fmt = v => 'Rs ' + v.toLocaleString(undefined, {maximumFractionDigits: 2});
  document.getElementById('sumSub').textContent = fmt(p);
  document.getElementById('sumTax').textContent = fmt(tax);
  document.getElementById('sumTotal').textContent = fmt(tot);
  box.classList.remove('d-none');
}

function filterStaff() {
  const cur = staff.value;
  const selSvc = svc.value;
  const hasMap = selSvc && map[selSvc] && map[selSvc].length > 0;
  const ok = hasMap ? map[selSvc] : null;
  staff.innerHTML = '';
  all.forEach(o => {
    if (!o.value || !ok || ok.includes(+o.value)) staff.add(o.cloneNode(true));
  });
  staff.value = cur;
  if (staff.selectedIndex === -1) staff.selectedIndex = 0;
  updatePriceSummary();
  load();
}

async function load() {
  if (!staff.value || !date.value) {
    time.innerHTML = '<option value="">Choose stylist and date first</option>';
    return;
  }
  time.innerHTML = '<option value="">Checking slots...</option>';
  try {
    const qs = new URLSearchParams({
      staff_id: staff.value,
      date: date.value,
      service_id: svc.value || '0'
    });
    const r = await fetch('api/slots.php?' + qs.toString());
    const s = await r.json();
    time.innerHTML = (s && s.length)
      ? s.map(t => `<option value="${t}">${t}</option>`).join('')
      : '<option value="">No slots available for this date/duration</option>';
  } catch (e) {
    time.innerHTML = '<option value="">Could not load slots</option>';
  }
}

svc.onchange = filterStaff;
staff.onchange = date.onchange = load;
filterStaff();
</script>
<?php require 'includes/footer.php'; ?>
