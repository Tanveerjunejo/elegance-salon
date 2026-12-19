<?php
require '../includes/admin_layout.php';
require '../includes/reports_section.php';
require_role(['admin', 'receptionist', 'stylist']);

if ($_SESSION['user']['role'] === 'stylist') {
    redirect_with_tab('stylist.php');
}

$admin = $_SESSION['user']['role'] === 'admin';

$presets = [
    '7d'  => ['label' => '7 Days',    'days' => 6],
    '30d' => ['label' => '30 Days',   'days' => 29],
    '3m'  => ['label' => '3 Months',  'days' => 89],
    '12m' => ['label' => '12 Months', 'days' => 364],
    'all' => ['label' => 'All Time',  'days' => null],
];

$range = isset($_GET['range']) && isset($presets[$_GET['range']]) ? $_GET['range'] : '30d';
$validDate = static fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
$customFrom = $_GET['from'] ?? '';
$customTo = $_GET['to'] ?? '';
$isCustom = $validDate($customFrom) && $validDate($customTo);

$today = date('Y-m-d');
if ($isCustom) {
    $from = min($customFrom, $customTo);
    $to = max($customFrom, $customTo);
    $range = '';
} elseif ($range === 'all') {
    $first = $pdo->query("SELECT MIN(appt_date) FROM appointments")->fetchColumn();
    $from = $validDate($first) ? $first : date('Y-m-d', strtotime('-1 year'));
    $to = $today;
} else {
    $from = date('Y-m-d', strtotime('-' . $presets[$range]['days'] . ' day'));
    $to = $today;
}

$spanDays = max(1, (int)((strtotime($to) - strtotime($from)) / 86400) + 1);
$grouping = $spanDays <= 31 ? 'day' : ($spanDays <= 120 ? 'week' : 'month');
$groupLabel = ['day' => 'daily', 'week' => 'weekly', 'month' => 'monthly'][$grouping];

$period = ['from' => $from, 'to' => $to];

$custCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='customer'")->fetchColumn();
$staffCount = (int)$pdo->query("SELECT COUNT(*) FROM staff WHERE is_active=1")->fetchColumn();

$apptAgg = $pdo->prepare("
    SELECT
      COUNT(*) AS total_appts,
      SUM(IF(status = 'pending', 1, 0)) AS pending_appts,
      SUM(IF(status = 'completed', 1, 0)) AS completed_appts,
      SUM(IF(status IN ('cancelled','rejected','no_show'), 1, 0)) AS cancelled_appts,
      SUM(IF(status IN ('approved','completed') AND payment_status <> 'paid', 1, 0)) AS due_appts
    FROM appointments WHERE appt_date BETWEEN ? AND ?");
$apptAgg->execute([$from, $to]);
$apptAgg = $apptAgg->fetch();

$todayAppts = (int)$pdo->query("SELECT COUNT(*) FROM appointments
    WHERE appt_date = CURDATE() AND status NOT IN ('cancelled','rejected','no_show')")->fetchColumn();
$allDue = (int)$pdo->query("SELECT COUNT(*) FROM appointments
    WHERE status IN ('approved','completed') AND payment_status <> 'paid'")->fetchColumn();
$invAgg = $pdo->query("SELECT COUNT(*) total_items, SUM(IF(quantity <= reorder_level, 1, 0)) low_items FROM inventory")->fetch();
$newCustomers = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role='customer' AND DATE(created_at) BETWEEN ? AND ?");
$newCustomers->execute([$from, $to]);
$newCustomers = (int)$newCustomers->fetchColumn();

$stats = [
    'Appointments (period)' => (int)($apptAgg['total_appts'] ?? 0),
    'Completed' => (int)($apptAgg['completed_appts'] ?? 0),
    'Cancelled / No-Show' => (int)($apptAgg['cancelled_appts'] ?? 0),
    'Pending Approval' => (int)($apptAgg['pending_appts'] ?? 0),
    "Today's Appointments" => $todayAppts,
    'Pending Payments' => $allDue,
    'New Customers (period)' => $newCustomers,
    'Total Customers' => $custCount,
    'Active Staff' => $staffCount,
];

if ($admin) {
    $svcRev = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments
        WHERE status='completed' AND DATE(paid_at) BETWEEN ? AND ?");
    $svcRev->execute([$from, $to]);
    $svcRev = (float)$svcRev->fetchColumn();

    $saleAgg = $pdo->prepare("SELECT COUNT(*) c, COALESCE(SUM(IF(payment_status <> 'refunded', paid_amount, 0)),0) t
        FROM product_sales WHERE DATE(created_at) BETWEEN ? AND ?");
    $saleAgg->execute([$from, $to]);
    $saleAgg = $saleAgg->fetch();

    $invValue = (float)$pdo->query("SELECT COALESCE(SUM(quantity * purchase_price),0) FROM inventory")->fetchColumn();

    $stats['Service Revenue'] = price_fmt($svcRev);
    $stats['Product Sales'] = (int)$saleAgg['c'] . ' (' . price_fmt($saleAgg['t']) . ')';
    $stats['Total Collected'] = price_fmt($svcRev + (float)$saleAgg['t']);
    $stats['Inventory Value'] = price_fmt($invValue);
    $stats['Inventory / Low Stock'] = (int)($invAgg['total_items'] ?? 0) . ' / ' . (int)($invAgg['low_items'] ?? 0) . ' low';
}

function dash_buckets(string $from, string $to, string $grouping): array {
    $out = [];
    $cur = strtotime($grouping === 'month' ? date('Y-m-01', strtotime($from)) : $from);
    $end = strtotime($to);
    $step = ['day' => '+1 day', 'week' => '+1 week', 'month' => '+1 month'][$grouping];
    $fmt = ['day' => 'D j M', 'week' => '\W\k j M', 'month' => 'M Y'][$grouping];
    $guard = 0;
    while ($cur <= $end && $guard++ < 400) {
        $out[date($fmt, $cur)] = 0;
        $cur = strtotime($step, $cur);
    }
    return $out;
}
function dash_key(string $date, string $grouping): string {
    $t = strtotime($date);
    if ($grouping === 'month') return date('M Y', $t);
    if ($grouping === 'week')  return date('\W\k j M', strtotime('monday this week', $t));
    return date('D j M', $t);
}

$apptTrend = dash_buckets($from, $to, $grouping);
$q = $pdo->prepare("SELECT appt_date d, COUNT(*) c FROM appointments
                    WHERE appt_date BETWEEN ? AND ? GROUP BY appt_date");
$q->execute([$from, $to]);
foreach ($q as $r) {
    $k = dash_key($r['d'], $grouping);
    if (isset($apptTrend[$k])) $apptTrend[$k] += (int)$r['c'];
}

$statusMix = [];
$q = $pdo->prepare("SELECT status, COUNT(*) c FROM appointments WHERE appt_date BETWEEN ? AND ? GROUP BY status");
$q->execute([$from, $to]);
foreach ($q as $r) {
    $statusMix[ucfirst(str_replace('_', ' ', $r['status']))] = (int)$r['c'];
}

$peakHours = [];
$q = $pdo->prepare("SELECT HOUR(appt_time) h, COUNT(*) c FROM appointments
                    WHERE appt_date BETWEEN ? AND ? AND status NOT IN ('cancelled','rejected')
                    GROUP BY HOUR(appt_time) ORDER BY h");
$q->execute([$from, $to]);
foreach ($q as $r) {
    $peakHours[sprintf('%02d:00', (int)$r['h'])] = (int)$r['c'];
}

$todayLoad = [];
foreach ($pdo->query("SELECT su.full_name n, COUNT(a.id) c
                      FROM staff st JOIN users su ON su.id = st.user_id
                      LEFT JOIN appointments a ON a.staff_id = st.id AND a.appt_date = CURDATE()
                           AND a.status NOT IN ('cancelled','rejected','no_show')
                      WHERE st.is_active = 1 GROUP BY st.id, su.full_name ORDER BY c DESC") as $r) {
    $todayLoad[$r['n']] = (int)$r['c'];
}

$revTrend = [];
$topServices = [];
$payMix = [];
if ($admin) {
    $revTrend = dash_buckets($from, $to, $grouping);
    $q = $pdo->prepare("SELECT DATE(paid_at) d, SUM(amount) t FROM payments
                        WHERE status='completed' AND DATE(paid_at) BETWEEN ? AND ? GROUP BY DATE(paid_at)");
    $q->execute([$from, $to]);
    foreach ($q as $r) {
        $k = dash_key($r['d'], $grouping);
        if (isset($revTrend[$k])) $revTrend[$k] += (float)$r['t'];
    }
    $q = $pdo->prepare("SELECT DATE(created_at) d, SUM(paid_amount) t FROM product_sales
                        WHERE payment_status <> 'refunded' AND DATE(created_at) BETWEEN ? AND ? GROUP BY DATE(created_at)");
    $q->execute([$from, $to]);
    foreach ($q as $r) {
        $k = dash_key($r['d'], $grouping);
        if (isset($revTrend[$k])) $revTrend[$k] += (float)$r['t'];
    }

    $q = $pdo->prepare("SELECT s.name n, COUNT(*) c FROM appointments a JOIN services s ON s.id = a.service_id
                        WHERE a.status NOT IN ('cancelled','rejected') AND a.appt_date BETWEEN ? AND ?
                        GROUP BY s.id, s.name ORDER BY c DESC LIMIT 6");
    $q->execute([$from, $to]);
    foreach ($q as $r) $topServices[$r['n']] = (int)$r['c'];

    $q = $pdo->prepare("SELECT method m, SUM(amount) t FROM payments
                        WHERE status='completed' AND DATE(paid_at) BETWEEN ? AND ? GROUP BY method");
    $q->execute([$from, $to]);
    foreach ($q as $r) $payMix[ucfirst(str_replace('_', ' ', $r['m']))] = round((float)$r['t']);
}

$low = $admin ? $pdo->query('SELECT name, quantity, reorder_level FROM inventory WHERE quantity <= reorder_level ORDER BY quantity')->fetchAll() : [];
$next = $pdo->query("SELECT a.*, u.full_name cust, s.name svc, su.full_name stylist FROM appointments a
                     JOIN users u ON u.id=a.customer_id JOIN services s ON s.id=a.service_id
                     JOIN staff st ON st.id=a.staff_id JOIN users su ON su.id=st.user_id
                     WHERE a.appt_date>=CURDATE() AND a.status IN ('pending','approved')
                     ORDER BY a.appt_date, a.appt_time LIMIT 8")->fetchAll();
$due = $allDue;

a_head($admin ? 'Admin Dashboard' : 'Receptionist Dashboard', ['admin', 'receptionist']);
?>
<div class="cardx">
  <form class="dash-filter" method="get">
    <div class="dash-filter-dates">
      <label class="form-label small mb-1">From Date</label>
      <input type="date" class="form-control" name="from" value="<?= e($from) ?>" max="<?= e($today) ?>">
    </div>
    <div class="dash-filter-dates">
      <label class="form-label small mb-1">To Date</label>
      <input type="date" class="form-control" name="to" value="<?= e($to) ?>" max="<?= e($today) ?>">
    </div>
    <div class="dash-filter-actions">
      <button class="btn btn-rose">Apply Filter</button>
      <?php foreach ($presets as $key => $p): ?>
        <a class="btn btn-sm <?= $range === $key ? 'btn-rose' : 'btn-light' ?>" href="index.php?range=<?= $key ?>"><?= e($p['label']) ?></a>
      <?php endforeach; ?>
    </div>
  </form>
  <p class="small text-muted mb-0 mt-2">
    Showing <b><?= e($from) ?></b> to <b><?= e($to) ?></b> (<?= e($groupLabel) ?> grouping, <?= (int)$spanDays ?> days)
  </p>
</div>

<div class="row g-3 mb-4">
  <?php foreach ($stats as $k => $v): ?>
    <div class="col-6 col-md-4 col-xl-3"><div class="stat"><small><?= e($k) ?></small><b><?= e($v) ?></b></div></div>
  <?php endforeach; ?>
</div>
<?php if ($low): ?>
  <div class="alert alert-warning"><b>Low stock:</b> <?= e(implode(', ', array_map(fn($l) => "{$l['name']} ({$l['quantity']})", $low))) ?> &mdash; <a href="purchase.php">create purchase orders</a></div>
<?php endif; ?>
<?php if ($due): ?>
  <div class="alert alert-info"><?= $due ?> appointment(s) have pending payments. <a href="payments.php?due=1">Review</a></div>
<?php endif; ?>

<div class="row g-3 mb-3">
  <div class="col-lg-<?= $admin ? '7' : '12' ?>">
    <div class="cardx h-100 mb-0">
      <h5>Appointments trend (<?= e($groupLabel) ?>)</h5>
      <div class="chart-box"><canvas id="dash1"></canvas></div>
    </div>
  </div>
  <?php if ($admin): ?>
  <div class="col-lg-5">
    <div class="cardx h-100 mb-0">
      <h5>Collected revenue (<?= e($groupLabel) ?>)</h5>
      <div class="chart-box"><canvas id="dash2"></canvas></div>
    </div>
  </div>
  <?php endif; ?>
</div>

<div class="row g-3 mb-3">
  <div class="col-lg-4">
    <div class="cardx h-100 mb-0">
      <h5>Appointment statuses</h5>
      <div class="chart-box chart-box-sm"><canvas id="dash3"></canvas></div>
    </div>
  </div>
  <div class="col-lg-4">
    <div class="cardx h-100 mb-0">
      <h5>Peak booking hours</h5>
      <div class="chart-box chart-box-sm"><canvas id="dash6"></canvas></div>
    </div>
  </div>
  <div class="col-lg-4">
    <div class="cardx h-100 mb-0">
      <h5>Workload by stylist (today)</h5>
      <div class="chart-box chart-box-sm"><canvas id="dash4"></canvas></div>
    </div>
  </div>
</div>

<?php if ($admin): ?>
<div class="row g-3 mb-3">
  <div class="col-lg-7">
    <div class="cardx h-100 mb-0">
      <h5>Popular services</h5>
      <div class="chart-box chart-box-sm"><canvas id="dash5"></canvas></div>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="cardx h-100 mb-0">
      <h5>Revenue by payment method</h5>
      <div class="chart-box chart-box-sm"><canvas id="dash7"></canvas></div>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="cardx">
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
    <h5 class="mb-0">Upcoming appointments</h5>
    <div class="d-flex gap-2">
      <a class="btn btn-sm btn-outline-secondary" href="sales.php">Product Sales</a>
      <a class="btn btn-rose btn-sm" href="appointments.php">Manage appointments</a>
    </div>
  </div>
  <div class="table-responsive">
    <table class="t t-stack">
      <thead><tr><th>Date</th><th>Time</th><th>Customer</th><th>Service</th><th>Stylist</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($next as $a): ?>
        <tr>
          <td data-label="Date"><?= e($a['appt_date']) ?></td>
          <td data-label="Time"><?= substr($a['appt_time'], 0, 5) ?></td>
          <td data-label="Customer"><?= e($a['cust']) ?></td>
          <td data-label="Service"><?= e($a['svc']) ?></td>
          <td data-label="Stylist"><?= e($a['stylist']) ?></td>
          <td data-label="Status"><?= status_badge($a['status']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$next): ?><tr><td colspan="6">No upcoming appointments.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php if ($admin): ?>
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 mt-2">
    <h4 class="mb-0" style="font-family:'Cormorant Garamond',serif;font-weight:600;color:var(--ink);">Full Reports &amp; Analytics</h4>
    <div class="d-flex gap-2">
      <button class="btn btn-sm btn-light" type="button" data-bs-toggle="collapse" data-bs-target="#fullReports">Show / hide</button>
      <a class="btn btn-sm btn-outline-secondary" href="reports.php">Open full reports view</a>
    </div>
  </div>
  <div class="collapse" id="fullReports">
    <?php render_admin_reports($pdo); ?>
  </div>
<?php endif; ?>

<?php if (!$admin): ?>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<?php endif; ?>
<script>
(function () {
  if (!window.Chart) return;
  const P = ['#C58B91', '#E8C8C7', '#A9707A', '#292525', '#77716F', '#d9a3a8', '#8a5560', '#F5EEEA'];
  const draw = (id, type, obj, label, horizontal) => {
    const el = document.getElementById(id);
    if (!el) return;
    const labels = Object.keys(obj);
    const values = Object.values(obj);
    if (!labels.length || values.every(v => !v)) {
      const box = el.closest('.chart-box') || el;
      box.replaceWith(Object.assign(document.createElement('p'),
        { className: 'text-muted small mb-0', textContent: 'No data for this period yet.' }));
      return;
    }
    new Chart(el, {
      type: type,
      data: {
        labels: labels,
        datasets: [{
          label: label,
          data: values,
          backgroundColor: type === 'line' ? 'rgba(197,139,145,.18)' : P,
          borderColor: '#C58B91',
          borderWidth: type === 'line' ? 2 : 0,
          fill: type === 'line',
          tension: .35,
          pointBackgroundColor: '#A9707A'
        }]
      },
      options: {
        indexAxis: horizontal ? 'y' : 'x',
        maintainAspectRatio: false,
        plugins: { legend: { display: type === 'doughnut' } },
        scales: type === 'doughnut' ? {} : { y: { beginAtZero: true, ticks: { precision: 0 } } }
      }
    });
  };
  draw('dash1', 'line', <?= json_encode($apptTrend) ?>, 'Appointments');
  draw('dash3', 'doughnut', <?= json_encode($statusMix) ?>, '');
  draw('dash6', 'bar', <?= json_encode($peakHours) ?>, 'Bookings');
  draw('dash4', 'bar', <?= json_encode($todayLoad) ?>, 'Appointments today', true);
  <?php if ($admin): ?>
  draw('dash2', 'bar', <?= json_encode(array_map(fn($v) => round($v), $revTrend)) ?>, 'Collected (Rs)');
  draw('dash5', 'bar', <?= json_encode($topServices) ?>, 'Bookings', true);
  draw('dash7', 'doughnut', <?= json_encode($payMix) ?>, 'Rs');
  <?php endif; ?>

  const panel = document.getElementById('fullReports');
  if (panel) {
    panel.addEventListener('shown.bs.collapse', function () {
      panel.querySelectorAll('canvas').forEach(function (c) {
        const chart = Chart.getChart(c);
        if (chart) chart.resize();
      });
    });
  }
})();
</script>
<?php a_foot(); ?>
