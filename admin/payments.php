<?php
require '../includes/admin_layout.php';
require_once '../includes/appointments_helper.php';
require_role(['admin', 'receptionist']);

$errs = [];
$taxRateDefault = (float)get_setting($pdo, 'tax_rate', '13.00');
$taxLabel = get_setting($pdo, 'tax_label', 'Sales Tax (GST)');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? 'pay';

    if ($do === 'pay') {
        $id = (int)($_POST['id'] ?? 0);
        $errs = validate($_POST, ['amount' => 'price', 'discount' => '?price', 'transaction_ref' => '?title', 'bank_name' => '?title', 'notes' => '?text']);
        $method = $_POST['method'] ?? '';
        $payStatus = $_POST['pay_status'] ?? 'completed';
        if (!in_array($method, ['cash', 'card', 'online_transfer'], true)) {
            $errs['method'] = 'Choose cash, card, or online bank transfer';
        }
        if (!in_array($payStatus, ['completed', 'pending'], true)) {
            $errs['pay_status'] = 'Invalid initial payment status';
        }
        $txRef = trim((string)($_POST['transaction_ref'] ?? ''));
        $bankName = trim((string)($_POST['bank_name'] ?? ''));
        if ($method === 'online_transfer' && $txRef === '') {
            $errs['transaction_ref'] = 'Transaction reference / IBFT ID is required for Online Bank Transfer';
        }

        if (!$errs) {
            try {
                $pdo->beginTransaction();
                $aSt = $pdo->prepare("SELECT id, price, discount, tax_pct, tax_amount, status FROM appointments WHERE id = ? AND status IN ('approved','completed') FOR UPDATE");
                $aSt->execute([$id]);
                $a = $aSt->fetch();
                if (!$a) {
                    $pdo->rollBack();
                    $errs['id'] = 'Appointment not found or not payable (must be approved or completed).';
                } else {
                    $paidSt = $pdo->prepare("SELECT COALESCE(SUM(IF(status='completed', amount, 0)), 0) paid_ok, COALESCE(SUM(IF(status='pending', amount, 0)), 0) paid_pend FROM payments WHERE appointment_id = ? FOR UPDATE");
                    $paidSt->execute([$id]);
                    $pRow = $paidSt->fetch();
                    $paidCompleted = (float)$pRow['paid_ok'];
                    $paidPending = (float)$pRow['paid_pend'];

                    if ($method === 'online_transfer' && $txRef !== '') {
                        $dupTx = $pdo->prepare("SELECT id FROM payments WHERE method = 'online_transfer' AND transaction_ref = ? AND status IN ('pending','completed') LIMIT 1");
                        $dupTx->execute([$txRef]);
                        if ($dupTx->fetchColumn()) {
                            $pdo->rollBack();
                            $errs['transaction_ref'] = 'This Transaction Reference / IBFT ID has already been recorded.';
                        }
                    }

                    if (!$errs) {
                    $disc = ($_POST['discount'] ?? '') !== '' ? (float)$_POST['discount'] : (float)$a['discount'];
                    $amt = (float)$_POST['amount'];
                    $taxPct = (float)$a['tax_pct'];
                    $totals = compute_invoice_totals((float)$a['price'], $disc, $taxPct);
                    $remaining = max(0.0, round($totals['total'] - $paidCompleted - $paidPending, 2));

                    if ($disc > (float)$a['price']) {
                        $pdo->rollBack();
                        $errs['discount'] = 'Discount cannot exceed the service price.';
                    } elseif ($amt <= 0) {
                        $pdo->rollBack();
                        $errs['amount'] = 'Amount must be greater than zero.';
                    } elseif ($amt > $remaining + 0.01) {
                        $pdo->rollBack();
                        $errs['amount'] = 'Amount exceeds remaining balance due (' . price_fmt($remaining) . ').';
                    } else {
                        $pdo->prepare('UPDATE appointments SET discount = ?, tax_amount = ? WHERE id = ?')
                            ->execute([$totals['discount'], $totals['tax_amount'], $id]);
                        $pdo->prepare('INSERT INTO payments (appointment_id, amount, method, status, transaction_ref, bank_name, notes, received_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                            ->execute([
                                $id,
                                $amt,
                                $method,
                                $payStatus,
                                $txRef !== '' ? $txRef : null,
                                $bankName !== '' ? $bankName : null,
                                trim((string)($_POST['notes'] ?? '')) ?: null,
                                (int)$_SESSION['user']['id'],
                            ]);
                        $newPayId = (int)$pdo->lastInsertId();
                        recalculate_appointment_payment_status($pdo, $id);
                        $pdo->commit();
                        log_activity($pdo, 'payment_recorded', 'payment', $newPayId, "Appt #{$id}: " . price_fmt($amt) . " via {$method} ({$payStatus})");
                        flash('Payment of ' . price_fmt($amt) . ' recorded (' . str_replace('_', ' ', $method) . ' - ' . $payStatus . ').');
                        redirect_with_tab('payments.php');
                    }
                    }
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errs['payment'] = 'Could not record payment.';
            }
        }
    } elseif ($do === 'update_payment_status') {
        $pid = (int)($_POST['payment_id'] ?? 0);
        $newPStatus = $_POST['new_status'] ?? '';
        $corrNote = trim((string)($_POST['correction_note'] ?? ''));
        if (!in_array($newPStatus, ['completed', 'pending', 'failed', 'refunded'], true)) {
            $errs['status'] = 'Invalid payment status';
        } else {
            try {
                $pdo->beginTransaction();
                $pSt = $pdo->prepare('SELECT id, appointment_id, amount, status, notes FROM payments WHERE id = ? FOR UPDATE');
                $pSt->execute([$pid]);
                $pRow = $pSt->fetch();
                if ($pRow) {
                    $updatedNote = $pRow['notes'];
                    if ($corrNote !== '') {
                        $updatedNote = trim(($updatedNote ? $updatedNote . ' | ' : '') . '[' . strtoupper($newPStatus) . ': ' . $corrNote . ']');
                    }
                    $pdo->prepare('UPDATE payments SET status = ?, notes = ? WHERE id = ?')->execute([$newPStatus, $updatedNote ? substr($updatedNote, 0, 255) : null, $pid]);
                    recalculate_appointment_payment_status($pdo, (int)$pRow['appointment_id']);
                }
                $pdo->commit();
                log_activity($pdo, 'payment_status', 'payment', $pid, "Payment #{$pid} marked {$newPStatus}");
                flash('Payment #' . $pid . ' status updated to ' . $newPStatus . '.');
                redirect_with_tab('payments.php');
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errs['status'] = 'Could not update payment status.';
            }
        }
    }
}

$dueOnly = !empty($_GET['due']);
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 15;

$baseSubquery = "
    SELECT a.id, a.appt_date, a.status, a.payment_status, a.price, a.discount, a.tax_pct, a.tax_amount,
           u.full_name cust, s.name svc,
           COALESCE(p.paid_ok, 0) paid,
           COALESCE(p.paid_pend, 0) pending_amt
    FROM appointments a
    JOIN users u ON u.id = a.customer_id
    JOIN services s ON s.id = a.service_id
    LEFT JOIN (
        SELECT appointment_id,
               SUM(IF(status='completed', amount, 0)) AS paid_ok,
               SUM(IF(status='pending', amount, 0)) AS paid_pend
        FROM payments
        GROUP BY appointment_id
    ) p ON p.appointment_id = a.id
    WHERE a.status IN ('approved', 'completed')
";

$whereDue = $dueOnly ? ' WHERE GREATEST(0, (x.price - x.discount) + x.tax_amount) - x.paid > 0.01' : '';
$totalRows = (int)$pdo->query("SELECT COUNT(*) FROM ({$baseSubquery}) x" . $whereDue)->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$st = $pdo->prepare("SELECT * FROM ({$baseSubquery}) x" . $whereDue . " ORDER BY x.appt_date DESC, x.id DESC LIMIT ? OFFSET ?");
$st->bindValue(1, $perPage, PDO::PARAM_INT);
$st->bindValue(2, $offset, PDO::PARAM_INT);
$st->execute();
$rows = $st->fetchAll();

$hMethod = $_GET['h_method'] ?? '';
$hStatus = $_GET['h_status'] ?? '';
$hWhere = [];
$hParams = [];
if (in_array($hMethod, ['cash', 'card', 'online_transfer'], true)) {
    $hWhere[] = 'p.method = ?';
    $hParams[] = $hMethod;
}
if (in_array($hStatus, ['completed', 'pending', 'failed', 'refunded'], true)) {
    $hWhere[] = 'p.status = ?';
    $hParams[] = $hStatus;
}
$hWhereSql = $hWhere ? ' WHERE ' . implode(' AND ', $hWhere) : '';

$hPage = max(1, (int)($_GET['hpage'] ?? 1));
$hPerPage = 15;
$hCntSt = $pdo->prepare("SELECT COUNT(*) FROM payments p" . $hWhereSql);
$hCntSt->execute($hParams);
$hTotal = (int)$hCntSt->fetchColumn();
$hTotalPages = max(1, (int)ceil($hTotal / $hPerPage));
$hPage = min($hPage, $hTotalPages);
$hOffset = ($hPage - 1) * $hPerPage;

$hSt = $pdo->prepare(
    "SELECT p.*, a.appt_date, s.name svc, u.full_name cust, rec.full_name received_name
     FROM payments p
     JOIN appointments a ON a.id = p.appointment_id
     JOIN users u ON u.id = a.customer_id
     JOIN services s ON s.id = a.service_id
     LEFT JOIN users rec ON rec.id = p.received_by"
    . $hWhereSql .
    " ORDER BY p.paid_at DESC, p.id DESC LIMIT ? OFFSET ?"
);
foreach ($hParams as $i => $val) {
    $hSt->bindValue($i + 1, $val);
}
$hSt->bindValue(count($hParams) + 1, $hPerPage, PDO::PARAM_INT);
$hSt->bindValue(count($hParams) + 2, $hOffset, PDO::PARAM_INT);
$hSt->execute();
$hist = $hSt->fetchAll();

a_head('Payments & Invoices', ['admin', 'receptionist']);
echo show_errs($errs);
?>
<div class="cardx">
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
      <h5 class="mb-0">Appointments Billing</h5>
      <small class="text-muted">Default configured tax: <?= e(number_format($taxRateDefault, 2)) ?>% (<?= e($taxLabel) ?>) <?php if ($_SESSION['user']['role'] === 'admin'): ?>&middot; <a href="settings.php">Change tax rate</a><?php endif; ?></small>
    </div>
    <a class="btn btn-sm btn-light" href="payments.php?due=<?= $dueOnly ? 0 : 1 ?>"><?= $dueOnly ? 'Show all' : 'Show pending due only' ?></a>
  </div>

  <div class="table-responsive">
    <table class="t">
      <tr>
        <th>#</th>
        <th>Date</th>
        <th>Customer &amp; Service</th>
        <th>Breakdown</th>
        <th>Paid</th>
        <th>Due</th>
        <th>Record Payment</th>
      </tr>
      <?php foreach ($rows as $r):
          $totals = compute_invoice_totals((float)$r['price'], (float)$r['discount'], (float)$r['tax_pct']);
          $due = max(0, round($totals['total'] - (float)$r['paid'], 2));
          $availForNew = max(0, round($totals['total'] - (float)$r['paid'] - (float)$r['pending_amt'], 2));
      ?>
      <tr>
        <td><?= (int)$r['id'] ?></td>
        <td><?= e($r['appt_date']) ?></td>
        <td><strong><?= e($r['cust']) ?></strong><br><small class="text-muted"><?= e($r['svc']) ?></small></td>
        <td>
          <strong><?= price_fmt($totals['total']) ?></strong>
          <div class="small text-muted">
            Sub: <?= price_fmt($totals['subtotal']) ?>
            <?php if ($totals['discount'] > 0): ?> &middot; Disc: -<?= price_fmt($totals['discount']) ?><?php endif; ?>
            <?php if ($totals['tax_amount'] > 0): ?> &middot; Tax (<?= e(number_format($totals['tax_pct'], 2)) ?>%): <?= price_fmt($totals['tax_amount']) ?><?php endif; ?>
          </div>
        </td>
        <td>
          <?= price_fmt($r['paid']) ?>
          <?php if ((float)$r['pending_amt'] > 0): ?>
            <br><small class="text-info">Pending: <?= price_fmt($r['pending_amt']) ?></small>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($due > 0.01): ?>
            <span class="badge bg-warning text-dark"><?= price_fmt($due) ?></span>
          <?php else: ?>
            <span class="badge bg-success">Paid</span>
          <?php endif; ?>
        </td>
        <td>
          <div class="d-flex gap-1 flex-wrap align-items-start">
            <?php if ($availForNew > 0.01): ?>
              <details>
                <summary class="btn btn-sm btn-rose">Pay <?= price_fmt($availForNew) ?></summary>
                <form method="post" class="border rounded p-2 mt-1 bg-light" style="min-width:270px">
                  <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                  <input type="hidden" name="do" value="pay">
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <div class="row g-1">
                    <div class="col-6">
                      <label class="small text-muted">Amount</label>
                      <input class="form-control form-control-sm" name="amount" value="<?= $availForNew ?>" required <?= pat('price') ?>>
                    </div>
                    <div class="col-6">
                      <label class="small text-muted">Discount</label>
                      <input class="form-control form-control-sm" name="discount" placeholder="0" value="<?= $r['discount'] > 0 ? $r['discount'] : '' ?>" <?= pat('price') ?>>
                    </div>
                    <div class="col-6">
                      <label class="small text-muted">Method</label>
                      <select class="form-select form-select-sm pay-method" name="method">
                        <option value="cash">Cash</option>
                        <option value="card">Card</option>
                        <option value="online_transfer">Online Bank Transfer</option>
                      </select>
                    </div>
                    <div class="col-6">
                      <label class="small text-muted">Status</label>
                      <select class="form-select form-select-sm" name="pay_status">
                        <option value="completed">Completed</option>
                        <option value="pending">Pending Verification</option>
                      </select>
                    </div>
                    <div class="col-6">
                      <input class="form-control form-control-sm tx-ref" name="transaction_ref" placeholder="Txn Ref / IBFT ID" maxlength="100">
                    </div>
                    <div class="col-6">
                      <input class="form-control form-control-sm" name="bank_name" placeholder="Bank (optional)" maxlength="100">
                    </div>
                    <div class="col-12">
                      <input class="form-control form-control-sm" name="notes" placeholder="Note (optional)" maxlength="255">
                    </div>
                    <div class="col-12">
                      <button class="btn btn-sm btn-rose w-100">Submit Payment</button>
                    </div>
                  </div>
                </form>
              </details>
            <?php endif; ?>
            <a class="btn btn-sm btn-light" target="_blank" href="invoice.php?id=<?= (int)$r['id'] ?>">Invoice</a>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?>
        <tr><td colspan="7" class="text-muted">No payable appointments found.</td></tr>
      <?php endif; ?>
    </table>
  </div>
  <?= render_pagination($page, $totalPages) ?>
</div>

<div class="cardx">
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <h5 class="mb-0">Payment History</h5>
    <form method="get" class="d-flex gap-2 flex-wrap">
      <?php if ($dueOnly): ?><input type="hidden" name="due" value="1"><?php endif; ?>
      <select class="form-select form-select-sm" name="h_method" style="width:auto">
        <option value="">All methods</option>
        <option value="cash" <?= $hMethod === 'cash' ? 'selected' : '' ?>>Cash</option>
        <option value="card" <?= $hMethod === 'card' ? 'selected' : '' ?>>Card</option>
        <option value="online_transfer" <?= $hMethod === 'online_transfer' ? 'selected' : '' ?>>Online Bank Transfer</option>
      </select>
      <select class="form-select form-select-sm" name="h_status" style="width:auto">
        <option value="">All statuses</option>
        <?php foreach (['completed', 'pending', 'failed', 'refunded'] as $ps): ?>
          <option value="<?= $ps ?>" <?= $hStatus === $ps ? 'selected' : '' ?>><?= ucfirst($ps) ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-sm btn-rose">Filter</button>
    </form>
  </div>

  <div class="table-responsive">
    <table class="t">
      <tr>
        <th>Pay #</th>
        <th>Date</th>
        <th>Appt</th>
        <th>Customer</th>
        <th>Amount</th>
        <th>Method</th>
        <th>Reference / Bank</th>
        <th>Received By</th>
        <th>Status</th>
        <th>Actions</th>
      </tr>
      <?php foreach ($hist as $h):
          $mLabel = match ($h['method']) {
              'online_transfer' => 'Online Bank Transfer',
              'card' => 'Card',
              default => 'Cash',
          };
          $stBadge = match ($h['status']) {
              'completed' => 'success',
              'pending' => 'warning text-dark',
              'refunded' => 'info text-dark',
              default => 'danger',
          };
      ?>
      <tr>
        <td>#<?= (int)$h['id'] ?></td>
        <td><?= e($h['paid_at']) ?></td>
        <td><a target="_blank" href="invoice.php?id=<?= (int)$h['appointment_id'] ?>">#<?= (int)$h['appointment_id'] ?></a></td>
        <td><?= e($h['cust']) ?><br><small class="text-muted"><?= e($h['svc']) ?></small></td>
        <td><strong><?= price_fmt($h['amount']) ?></strong></td>
        <td><?= e($mLabel) ?></td>
        <td>
          <?= $h['transaction_ref'] ? e($h['transaction_ref']) : '<span class="text-muted">-</span>' ?>
          <?= $h['bank_name'] ? '<br><small class="text-muted">' . e($h['bank_name']) . '</small>' : '' ?>
          <?= $h['notes'] ? '<br><small class="text-muted">' . e($h['notes']) . '</small>' : '' ?>
        </td>
        <td><small><?= e($h['received_name'] ?: '-') ?></small></td>
        <td><span class="badge bg-<?= $stBadge ?> text-capitalize"><?= e($h['status']) ?></span></td>
        <td>
          <form method="post" class="d-flex gap-1 flex-wrap">
            <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="do" value="update_payment_status">
            <input type="hidden" name="payment_id" value="<?= (int)$h['id'] ?>">
            <?php if ($h['status'] === 'pending'): ?>
              <button name="new_status" value="completed" class="btn btn-sm btn-success">Verify</button>
              <button name="new_status" value="failed" class="btn btn-sm btn-outline-danger">Reject</button>
            <?php elseif ($h['status'] === 'completed'): ?>
              <button name="new_status" value="refunded" class="btn btn-sm btn-outline-secondary" onclick="return confirm('Mark payment as refunded?')">Refund</button>
            <?php endif; ?>
            <a class="btn btn-sm btn-light" target="_blank" href="invoice.php?id=<?= (int)$h['appointment_id'] ?>">Receipt</a>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$hist): ?>
        <tr><td colspan="10" class="text-muted">No payment records found.</td></tr>
      <?php endif; ?>
    </table>
  </div>
  <?php

  if ($hTotalPages > 1) {
      $qsBase = $_GET;
      unset($qsBase['hpage']);
      echo '<nav aria-label="Payment history pagination" class="mt-3"><ul class="pagination pagination-sm justify-content-end mb-0">';
      for ($i = 1; $i <= $hTotalPages; $i++) {
          $url = '?' . http_build_query(array_merge($qsBase, ['hpage' => $i]));
          echo '<li class="page-item' . ($i === $hPage ? ' active' : '') . '"><a class="page-link" href="' . e($url) . '">' . $i . '</a></li>';
      }
      echo '</ul></nav>';
  }
  ?>
</div>

<script>
document.querySelectorAll('.pay-method').forEach(sel => {
  const toggleRef = () => {
    const form = sel.closest('form');
    const ref = form.querySelector('.tx-ref');
    if (!ref) return;
    ref.required = sel.value === 'online_transfer';
    ref.placeholder = sel.value === 'online_transfer' ? 'Txn Ref / IBFT ID *' : 'Ref (optional)';
  };
  sel.addEventListener('change', toggleRef);
  toggleRef();
});
</script>
<?php a_foot(); ?>
