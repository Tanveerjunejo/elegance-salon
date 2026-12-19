<?php

function render_admin_reports(PDO $pdo, bool $showControls = false, ?string $from = null, ?string $to = null, string $period = 'monthly'): void
{
    $fromDate = ($from && rx_ok('date', $from)) ? $from : date('Y-m-d', strtotime('-6 months'));
    $toDate = ($to && rx_ok('date', $to)) ? $to : date('Y-m-d');
    if ($fromDate > $toDate) {
        [$fromDate, $toDate] = [$toDate, $fromDate];
    }
    if (!in_array($period, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
        $period = 'monthly';
    }

    $revExpr = match ($period) {
        'daily' => "DATE_FORMAT(dt, '%d %b %Y')",
        'weekly' => "CONCAT(YEAR(dt), '-W', LPAD(WEEK(dt, 1), 2, '0'))",
        'yearly' => "DATE_FORMAT(dt, '%Y')",
        default => "DATE_FORMAT(dt, '%b %Y')",
    };
    $revOrd = match ($period) {
        'daily' => "DATE(dt)",
        'weekly' => "YEARWEEK(dt, 1)",
        'yearly' => "YEAR(dt)",
        default => "YEAR(dt), MONTH(dt)",
    };

    $paySt = $pdo->prepare(
        "SELECT {$revExpr} AS grp, SUM(amt) AS total
         FROM (
           SELECT paid_at AS dt, amount AS amt FROM payments WHERE status = 'completed' AND DATE(paid_at) BETWEEN ? AND ?
           UNION ALL
           SELECT paid_at AS dt, amount AS amt FROM product_sale_payments WHERE status = 'completed' AND DATE(paid_at) BETWEEN ? AND ?
         ) u
         GROUP BY grp, {$revOrd}
         ORDER BY {$revOrd}"
    );
    $paySt->execute([$fromDate, $toDate, $fromDate, $toDate]);
    $rev = $paySt->fetchAll(PDO::FETCH_KEY_PAIR);

    $topSt = $pdo->prepare(
        "SELECT s.name, COUNT(*) cnt
         FROM appointments a
         JOIN services s ON s.id=a.service_id
         WHERE a.status NOT IN ('cancelled','rejected','no_show') AND a.appt_date BETWEEN ? AND ?
         GROUP BY s.id
         ORDER BY cnt DESC
         LIMIT 8"
    );
    $topSt->execute([$fromDate, $toDate]);
    $top = $topSt->fetchAll(PDO::FETCH_KEY_PAIR);

    $peakSt = $pdo->prepare(
        "SELECT CONCAT(LPAD(HOUR(appt_time),2,'0'),':00') h, COUNT(*) cnt
         FROM appointments
         WHERE status NOT IN ('cancelled','rejected','no_show') AND appt_date BETWEEN ? AND ?
         GROUP BY HOUR(appt_time)
         ORDER BY 1"
    );
    $peakSt->execute([$fromDate, $toDate]);
    $peak = $peakSt->fetchAll(PDO::FETCH_KEY_PAIR);

    $statSt = $pdo->prepare("SELECT status, COUNT(*) FROM appointments WHERE appt_date BETWEEN ? AND ? GROUP BY status");
    $statSt->execute([$fromDate, $toDate]);
    $stat = $statSt->fetchAll(PDO::FETCH_KEY_PAIR);

    $usageSt = $pdo->prepare(
        "SELECT DATE_FORMAT(used_at,'%b %Y') m, SUM(qty) qty
         FROM stock_usage
         WHERE DATE(used_at) BETWEEN ? AND ?
         GROUP BY YEAR(used_at), MONTH(used_at), m
         ORDER BY YEAR(used_at), MONTH(used_at)"
    );
    $usageSt->execute([$fromDate, $toDate]);
    $usage = $usageSt->fetchAll(PDO::FETCH_KEY_PAIR);

    $perfSt = $pdo->prepare(
        "SELECT u.full_name, s.commission_pct,
                COUNT(a.id) jobs,
                SUM(IF(a.payment_status = 'paid', 1, 0)) paid_jobs,
                COALESCE(SUM(IF(a.payment_status = 'paid', a.price - a.discount, 0)), 0) rev,
                COALESCE(SUM(IF(a.payment_status = 'paid', (a.price - a.discount) * s.commission_pct / 100, 0)), 0) comm
         FROM staff s
         JOIN users u ON u.id = s.user_id
         LEFT JOIN appointments a ON a.staff_id = s.id AND a.status = 'completed' AND a.appt_date BETWEEN ? AND ?
         GROUP BY s.id
         ORDER BY rev DESC"
    );
    $perfSt->execute([$fromDate, $toDate]);
    $perf = $perfSt->fetchAll();

    $inv = $pdo->query("SELECT name, sku, quantity, reorder_level, purchase_price, selling_price FROM inventory ORDER BY quantity - reorder_level")->fetchAll();
    $invValue = 0.0;
    foreach ($inv as $iv) {
        $invValue += ((int)$iv['quantity'] * (float)$iv['purchase_price']);
    }

    $pmSt = $pdo->prepare(
        "SELECT method, SUM(amt) FROM (
           SELECT method, amount AS amt FROM payments WHERE status = 'completed' AND DATE(paid_at) BETWEEN ? AND ?
           UNION ALL
           SELECT method, amount AS amt FROM product_sale_payments WHERE status = 'completed' AND DATE(paid_at) BETWEEN ? AND ?
         ) m GROUP BY method"
    );
    $pmSt->execute([$fromDate, $toDate, $fromDate, $toDate]);
    $payByMethod = $pmSt->fetchAll(PDO::FETCH_KEY_PAIR);

    $svcSalesSt = $pdo->prepare(
        "SELECT
           COALESCE(SUM(IF(status='completed', amount, 0)), 0) AS collected,
           COALESCE(SUM(IF(status='pending', amount, 0)), 0) AS pending_amt,
           COALESCE(SUM(IF(status='refunded', amount, 0)), 0) AS refunded_amt
         FROM payments
         WHERE DATE(paid_at) BETWEEN ? AND ?"
    );
    $svcSalesSt->execute([$fromDate, $toDate]);
    $svcSales = $svcSalesSt->fetch();

    $prodSalesSt = $pdo->prepare(
        "SELECT
           COUNT(*) AS total_orders,
           COALESCE(SUM(IF(payment_status <> 'refunded', total_amount, 0)), 0) AS billed,
           COALESCE(SUM(IF(payment_status <> 'refunded', paid_amount, 0)), 0) AS collected,
           COALESCE(SUM(IF(payment_status <> 'refunded', tax_amount, 0)), 0) AS tax_total
         FROM product_sales
         WHERE DATE(created_at) BETWEEN ? AND ?"
    );
    $prodSalesSt->execute([$fromDate, $toDate]);
    $prodSales = $prodSalesSt->fetch();

    $apptAggSt = $pdo->prepare(
        "SELECT
           COUNT(*) AS total_appts,
           SUM(IF(status='completed', 1, 0)) AS completed_appts,
           SUM(IF(status IN ('cancelled','rejected','no_show'), 1, 0)) AS cancelled_appts,
           COALESCE(SUM(IF(status IN ('approved','completed'), GREATEST(0, price - discount), 0)), 0) AS net_sales,
           COALESCE(SUM(IF(status IN ('approved','completed'), tax_amount, 0)), 0) AS tax_total
         FROM appointments
         WHERE appt_date BETWEEN ? AND ?"
    );
    $apptAggSt->execute([$fromDate, $toDate]);
    $apptAgg = $apptAggSt->fetch();

    $totalCollected = (float)($svcSales['collected'] ?? 0) + (float)($prodSales['collected'] ?? 0);

    $usageTopSt = $pdo->prepare(
        "SELECT i.name, SUM(su.qty) total_used, COUNT(*) entries
         FROM stock_usage su
         JOIN inventory i ON i.id = su.item_id
         WHERE DATE(su.used_at) BETWEEN ? AND ?
         GROUP BY i.id
         ORDER BY total_used DESC"
    );
    $usageTopSt->execute([$fromDate, $toDate]);
    $usageTop = $usageTopSt->fetchAll();

    $topCustSt = $pdo->prepare(
        "SELECT u.full_name, u.phone, COUNT(a.id) visits,
                COALESCE(SUM(IF(a.status IN ('approved','completed'), GREATEST(0, a.price - a.discount) + a.tax_amount, 0)), 0) billed
         FROM users u
         JOIN appointments a ON a.customer_id = u.id
         WHERE a.appt_date BETWEEN ? AND ?
         GROUP BY u.id
         ORDER BY visits DESC, billed DESC
         LIMIT 8"
    );
    $topCustSt->execute([$fromDate, $toDate]);
    $topCustomers = $topCustSt->fetchAll();

    $poSummary = $pdo->query("SELECT status, COUNT(*) cnt, COALESCE(SUM(qty * unit_cost), 0) val FROM purchase_orders GROUP BY status")->fetchAll();
    ?>

    <?php if ($showControls): ?>
    <div class="cardx noprint">
      <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
        <form method="get" class="row g-2 align-items-end">
          <div class="col-auto">
            <label class="form-label small mb-1">From Date</label>
            <input type="date" class="form-control form-control-sm" name="from" value="<?= e($fromDate) ?>" required>
          </div>
          <div class="col-auto">
            <label class="form-label small mb-1">To Date</label>
            <input type="date" class="form-control form-control-sm" name="to" value="<?= e($toDate) ?>" required>
          </div>
          <div class="col-auto">
            <label class="form-label small mb-1">Grouping</label>
            <select class="form-select form-select-sm" name="period">
              <?php foreach (['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'yearly' => 'Yearly'] as $pk => $pl): ?>
                <option value="<?= $pk ?>" <?= $period === $pk ? 'selected' : '' ?>><?= $pl ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-auto">
            <button class="btn btn-sm btn-rose">Apply Filter</button>
          </div>
          <div class="col-auto d-flex gap-1 flex-wrap">
            <a class="btn btn-sm btn-light" href="?from=<?= date('Y-m-01') ?>&to=<?= date('Y-m-d') ?>&period=daily">This Month</a>
            <a class="btn btn-sm btn-light" href="?from=<?= date('Y-m-d', strtotime('-30 days')) ?>&to=<?= date('Y-m-d') ?>&period=daily">30 Days</a>
            <a class="btn btn-sm btn-light" href="?from=<?= date('Y-m-d', strtotime('-6 months')) ?>&to=<?= date('Y-m-d') ?>&period=monthly">6 Months</a>
            <a class="btn btn-sm btn-light" href="?from=2020-01-01&to=<?= date('Y-m-d') ?>&period=yearly">All Time</a>
          </div>
        </form>
        <div class="d-flex gap-2 flex-wrap">
          <div class="dropdown">
            <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">Export CSV</button>
            <ul class="dropdown-menu dropdown-menu-end">
              <li><a class="dropdown-item" href="reports.php?export=csv&type=appointments&from=<?= e($fromDate) ?>&to=<?= e($toDate) ?>">Appointments Report (.csv)</a></li>
              <li><a class="dropdown-item" href="reports.php?export=csv&type=payments&from=<?= e($fromDate) ?>&to=<?= e($toDate) ?>">Service Payments (.csv)</a></li>
              <li><a class="dropdown-item" href="reports.php?export=csv&type=product_sales&from=<?= e($fromDate) ?>&to=<?= e($toDate) ?>">Product Sales (.csv)</a></li>
              <li><a class="dropdown-item" href="reports.php?export=csv&type=staff&from=<?= e($fromDate) ?>&to=<?= e($toDate) ?>">Staff Performance &amp; Commissions (.csv)</a></li>
              <li><a class="dropdown-item" href="reports.php?export=csv&type=inventory&from=<?= e($fromDate) ?>&to=<?= e($toDate) ?>">Inventory Levels (.csv)</a></li>
              <li><a class="dropdown-item" href="reports.php?export=csv&type=usage&from=<?= e($fromDate) ?>&to=<?= e($toDate) ?>">Inventory Usage (.csv)</a></li>
              <li><a class="dropdown-item" href="reports.php?export=csv&type=purchase_orders&from=<?= e($fromDate) ?>&to=<?= e($toDate) ?>">Purchase Orders (.csv)</a></li>
            </ul>
          </div>
          <button type="button" class="btn btn-sm btn-outline-dark" onclick="window.print()">Print</button>
          <button type="button" class="btn btn-sm btn-rose" id="exportReportPdf">Export PDF</button>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <div id="reportPrintable">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <small class="text-muted">Reporting Period: <strong><?= e($fromDate) ?></strong> to <strong><?= e($toDate) ?></strong> (<?= e(ucfirst($period)) ?>)</small>
    </div>

    <div class="row g-3 mb-4">
      <div class="col-6 col-md-4 col-xl-2"><div class="stat"><small>Appointments</small><b><?= (int)($apptAgg['total_appts'] ?? 0) ?></b></div></div>
      <div class="col-6 col-md-4 col-xl-2"><div class="stat"><small>Completed / Cancelled</small><b><?= (int)($apptAgg['completed_appts'] ?? 0) ?> / <?= (int)($apptAgg['cancelled_appts'] ?? 0) ?></b></div></div>
      <div class="col-6 col-md-4 col-xl-2"><div class="stat"><small>Service Revenue</small><b><?= price_fmt($svcSales['collected'] ?? 0) ?></b></div></div>
      <div class="col-6 col-md-4 col-xl-2"><div class="stat"><small>Product Sales (<?= (int)($prodSales['total_orders'] ?? 0) ?>)</small><b><?= price_fmt($prodSales['collected'] ?? 0) ?></b></div></div>
      <div class="col-6 col-md-4 col-xl-2"><div class="stat"><small>Total Collected</small><b><?= price_fmt($totalCollected) ?></b></div></div>
      <div class="col-6 col-md-4 col-xl-2"><div class="stat"><small>Inventory Value</small><b><?= price_fmt($invValue) ?></b></div></div>
    </div>

    <div class="row g-4 mb-4">
      <div class="col-lg-6"><div class="cardx h-100 mb-0"><h5>Collected revenue trend (<?= e($period) ?>)</h5><canvas id="c1"></canvas></div></div>
      <div class="col-lg-6"><div class="cardx h-100 mb-0"><h5>Popular services</h5><canvas id="c2"></canvas></div></div>
      <div class="col-lg-6"><div class="cardx h-100 mb-0"><h5>Peak booking hours</h5><canvas id="c3"></canvas></div></div>
      <div class="col-lg-3"><div class="cardx h-100 mb-0"><h5>Appointment statuses</h5><canvas id="c4"></canvas></div></div>
      <div class="col-lg-3"><div class="cardx h-100 mb-0"><h5>Inventory usage trend</h5><canvas id="c5"></canvas></div></div>
    </div>

    <div class="cardx">
      <h5>Completed Revenue by Payment Method (Services + Products)</h5>
      <div class="d-flex flex-wrap gap-3">
        <?php foreach ($payByMethod as $m => $amt): ?>
          <div class="border rounded px-3 py-2">
            <small class="text-muted text-uppercase"><?= e(str_replace('_', ' ', $m)) ?></small><br>
            <strong><?= price_fmt($amt) ?></strong>
          </div>
        <?php endforeach; ?>
        <div class="border rounded px-3 py-2">
          <small class="text-muted text-uppercase">Pending Verification</small><br>
          <strong><?= price_fmt($svcSales['pending_amt'] ?? 0) ?></strong>
        </div>
        <div class="border rounded px-3 py-2">
          <small class="text-muted text-uppercase">Refunded Services</small><br>
          <strong><?= price_fmt($svcSales['refunded_amt'] ?? 0) ?></strong>
        </div>
        <div class="border rounded px-3 py-2">
          <small class="text-muted text-uppercase">Tax Billed (Svc + Prod)</small><br>
          <strong><?= price_fmt((float)($apptAgg['tax_total'] ?? 0) + (float)($prodSales['tax_total'] ?? 0)) ?></strong>
        </div>
      </div>
    </div>

    <div class="cardx">
      <h5>Staff performance &amp; verified commission (paid completed appointments only)</h5>
      <div class="table-responsive">
        <table class="t">
          <tr><th>Staff</th><th>Completed (Paid / Total)</th><th>Verified Revenue</th><th>Rate</th><th>Commission</th></tr>
          <?php foreach ($perf as $p): ?>
            <tr>
              <td><?= e($p['full_name']) ?></td>
              <td><?= (int)$p['paid_jobs'] ?> / <?= (int)$p['jobs'] ?></td>
              <td><?= price_fmt($p['rev']) ?></td>
              <td><?= e($p['commission_pct']) ?>%</td>
              <td><?= price_fmt($p['comm']) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$perf): ?><tr><td colspan="5" class="text-muted">No staff records found.</td></tr><?php endif; ?>
        </table>
      </div>
    </div>

    <div class="row g-4 mb-4">
      <div class="col-lg-6">
        <div class="cardx h-100 mb-0">
          <h5>Top Customers in Period</h5>
          <div class="table-responsive">
            <table class="t">
              <tr><th>Customer</th><th>Phone</th><th>Visits</th><th>Billed Total</th></tr>
              <?php foreach ($topCustomers as $tc): ?>
                <tr>
                  <td><?= e($tc['full_name']) ?></td>
                  <td><small><?= e($tc['phone'] ?: '-') ?></small></td>
                  <td><?= (int)$tc['visits'] ?></td>
                  <td><?= price_fmt($tc['billed']) ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$topCustomers): ?><tr><td colspan="4" class="text-muted">No customer bookings in period.</td></tr><?php endif; ?>
            </table>
          </div>
        </div>
      </div>
      <div class="col-lg-6">
        <div class="cardx h-100 mb-0">
          <h5>Purchase Orders Summary</h5>
          <div class="table-responsive">
            <table class="t">
              <tr><th>Status</th><th>Orders</th><th>Total Cost</th></tr>
              <?php foreach ($poSummary as $po): ?>
                <tr>
                  <td class="text-capitalize"><?= e($po['status']) ?></td>
                  <td><?= (int)$po['cnt'] ?></td>
                  <td><?= price_fmt($po['val']) ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$poSummary): ?><tr><td colspan="3" class="text-muted">No purchase orders recorded.</td></tr><?php endif; ?>
            </table>
          </div>
        </div>
      </div>
    </div>

    <div class="row g-4">
      <div class="col-lg-7">
        <div class="cardx h-100 mb-0">
          <h5>Inventory levels</h5>
          <div class="table-responsive">
            <table class="t">
              <tr><th>Item</th><th>Qty</th><th>Reorder at</th><th>Stock value</th><th>Status</th></tr>
              <?php foreach ($inv as $i): ?>
                <tr>
                  <td><?= e($i['name']) ?><?= !empty($i['sku']) ? ' <small class="text-muted">[' . e($i['sku']) . ']</small>' : '' ?></td>
                  <td><?= (int)$i['quantity'] ?></td>
                  <td><?= (int)$i['reorder_level'] ?></td>
                  <td><?= price_fmt($i['quantity'] * $i['purchase_price']) ?></td>
                  <td><?= $i['quantity'] <= $i['reorder_level'] ? '<span class="badge bg-danger">LOW</span>' : '<span class="badge bg-success">OK</span>' ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$inv): ?><tr><td colspan="5" class="text-muted">No inventory items found.</td></tr><?php endif; ?>
            </table>
          </div>
        </div>
      </div>
      <div class="col-lg-5">
        <div class="cardx h-100 mb-0">
          <h5>Inventory usage summary</h5>
          <div class="table-responsive">
            <table class="t">
              <tr><th>Item</th><th>Units Used</th><th>Entries</th></tr>
              <?php foreach ($usageTop as $ut): ?>
                <tr>
                  <td><?= e($ut['name']) ?></td>
                  <td><strong><?= (int)$ut['total_used'] ?></strong></td>
                  <td><?= (int)$ut['entries'] ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$usageTop): ?><tr><td colspan="3" class="text-muted">No usage logged in this period.</td></tr><?php endif; ?>
            </table>
          </div>
        </div>
      </div>
    </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
    <script>
    (function(){
      if (!window.Chart) return;
      const P=['#C58B91','#E8C8C7','#A9707A','#292525','#77716F','#F5EEEA','#d9a3a8','#8a5560'];
      const mk=(id,type,obj,label)=>{
        const el=document.getElementById(id);
        if(!el) return;
        new Chart(el,{
          type,
          data:{labels:Object.keys(obj),datasets:[{label,data:Object.values(obj),backgroundColor:type==='line'?'#C58B91':P,borderColor:'#C58B91',tension:.3}]},
          options:{plugins:{legend:{display:['doughnut'].includes(type)}}}
        });
      };
      mk('c1','line',<?= json_encode($rev) ?>,'Revenue (Rs)');
      mk('c2','bar',<?= json_encode($top) ?>,'Bookings');
      mk('c3','bar',<?= json_encode($peak) ?>,'Bookings');
      mk('c4','doughnut',<?= json_encode($stat) ?>,'');
      mk('c5','bar',<?= json_encode($usage) ?>,'Units used');
    })();
    </script>
    <?php if ($showControls): ?>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
    <script>
    document.getElementById('exportReportPdf')?.addEventListener('click', function() {
      if (!window.html2pdf) { window.print(); return; }
      const el = document.getElementById('reportPrintable');
      html2pdf().set({
        margin: [8, 8, 8, 8],
        filename: 'elegance-report-<?= e($fromDate) ?>-to-<?= e($toDate) ?>.pdf',
        image: { type: 'jpeg', quality: 0.96 },
        html2canvas: { scale: 2, useCORS: true },
        jsPDF: { unit: 'mm', format: 'a4', orientation: 'landscape' }
      }).from(el).save();
    });
    </script>
    <?php endif; ?>
    <?php
}
