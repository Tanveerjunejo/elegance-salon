<?php
require '../includes/admin_layout.php';
require_once '../includes/appointments_helper.php';
require_role(['admin', 'receptionist']);

$uid = (int)$_SESSION['user']['id'];
$errs = [];
$taxRate = (float)get_setting($pdo, 'tax_rate', '13.00');
$taxLabel = get_setting($pdo, 'tax_label', 'Sales Tax (GST)');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? 'create_sale';

    if ($do === 'create_sale') {
        $saleToken = trim((string)($_POST['sale_token'] ?? ''));
        $customerId = (int)($_POST['customer_id'] ?? 0);
        $custName = trim((string)($_POST['customer_name'] ?? ''));
        $custPhone = trim((string)($_POST['customer_phone'] ?? ''));
        $discount = (float)($_POST['discount'] ?? 0);
        $paidAmount = (float)($_POST['paid_amount'] ?? 0);
        $method = $_POST['method'] ?? 'cash';
        $txRef = trim((string)($_POST['transaction_ref'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));

        $itemIds = array_map('intval', (array)($_POST['item_id'] ?? []));
        $qtys = array_map('intval', (array)($_POST['qty'] ?? []));

        $errs = validate($_POST, [
            'customer_name'   => '?name',
            'customer_phone'  => '?phone',
            'discount'        => '?price',
            'paid_amount'     => '?price',
            'transaction_ref' => '?txref',
            'notes'           => '?text',
        ]);
        foreach ((array)($_POST['qty'] ?? []) as $rawQty) {
            if (!is_string($rawQty) || !rx_ok('qty', trim($rawQty))) {
                $errs['qty'] = $RULES['qty'][1];
                break;
            }
        }
        foreach ((array)($_POST['item_id'] ?? []) as $rawItem) {
            if (!is_string($rawItem) || !rx_ok('int', trim($rawItem))) {
                $errs['item_id'] = 'Choose a valid product for every row.';
                break;
            }
        }

        $cart = [];
        foreach ($itemIds as $idx => $iid) {
            $q = $qtys[$idx] ?? 0;
            if ($iid > 0 && $q > 0) {
                $cart[$iid] = ($cart[$iid] ?? 0) + $q;
            }
        }

        if (empty($cart)) {
            $errs['items'] = 'Select at least one product with a valid quantity.';
        }
        if ($discount < 0) {
            $errs['discount'] = 'Discount cannot be negative.';
        }
        if ($paidAmount < 0) {
            $errs['paid_amount'] = 'Paid amount cannot be negative.';
        }
        if (!in_array($method, ['cash', 'card', 'online_transfer'], true)) {
            $errs['method'] = 'Choose cash, card, or online bank transfer.';
        }
        if ($method === 'online_transfer' && $paidAmount > 0 && $txRef === '') {
            $errs['transaction_ref'] = 'Transaction reference / IBFT ID is required for Online Bank Transfer.';
        }

        if (!$errs && $customerId > 0) {
            $cSt = $pdo->prepare("SELECT full_name, phone FROM users WHERE id = ? AND role = 'customer'");
            $cSt->execute([$customerId]);
            if ($cRow = $cSt->fetch()) {
                $custName = $cRow['full_name'];
                if ($custPhone === '') {
                    $custPhone = (string)($cRow['phone'] ?? '');
                }
            } else {
                $errs['customer_id'] = 'Selected customer not found.';
            }
        } elseif (!$errs && $custName === '') {
            $custName = 'Walk-in Customer';
        }

        if (!$errs) {
            try {
                $pdo->beginTransaction();

                if ($saleToken !== '') {
                    $tokSt = $pdo->prepare('SELECT id, invoice_no FROM product_sales WHERE sale_token = ? LIMIT 1');
                    $tokSt->execute([$saleToken]);
                    if ($existingSale = $tokSt->fetch()) {
                        $pdo->rollBack();
                        flash("Sale {$existingSale['invoice_no']} was already recorded.", 'info');
                        redirect_with_tab('sales.php');
                    }
                }

                if ($method === 'online_transfer' && $txRef !== '') {
                    $dupRef = $pdo->prepare("SELECT id FROM product_sale_payments WHERE method = 'online_transfer' AND transaction_ref = ? AND status IN ('pending','completed') LIMIT 1");
                    $dupRef->execute([$txRef]);
                    if ($dupRef->fetchColumn()) {
                        $pdo->rollBack();
                        $errs['transaction_ref'] = 'This Transaction Reference / IBFT ID has already been used for another product sale.';
                    }
                }

                if (!$errs) {
                    $subtotal = 0.0;
                    $resolvedLines = [];
                    $invLockSt = $pdo->prepare('SELECT id, name, quantity, reorder_level, selling_price FROM inventory WHERE id = ? FOR UPDATE');

                    foreach ($cart as $iid => $q) {
                        $invLockSt->execute([$iid]);
                        $inv = $invLockSt->fetch();
                        if (!$inv) {
                            throw new RuntimeException("Product #{$iid} not found.");
                        }
                        if ((float)$inv['selling_price'] <= 0) {
                            throw new RuntimeException("{$inv['name']} does not have a selling price configured.");
                        }
                        if ($q > (int)$inv['quantity']) {
                            throw new RuntimeException("Insufficient stock for {$inv['name']}: requested {$q}, available {$inv['quantity']}.");
                        }
                        $unit = (float)$inv['selling_price'];
                        $lineTotal = round($unit * $q, 2);
                        $subtotal += $lineTotal;
                        $resolvedLines[] = [
                            'item_id' => $iid,
                            'name' => $inv['name'],
                            'qty' => $q,
                            'before' => (int)$inv['quantity'],
                            'after' => (int)$inv['quantity'] - $q,
                            'reorder' => (int)$inv['reorder_level'],
                            'unit_price' => $unit,
                            'line_total' => $lineTotal,
                        ];
                    }

                    if ($discount > $subtotal) {
                        throw new RuntimeException('Discount cannot exceed subtotal (' . price_fmt($subtotal) . ').');
                    }

                    $totals = compute_invoice_totals($subtotal, $discount, $taxRate);
                    if ($paidAmount > $totals['total'] + 0.01) {
                        throw new RuntimeException('Paid amount exceeds grand total (' . price_fmt($totals['total']) . ').');
                    }

                    $payStatus = $paidAmount >= $totals['total'] - 0.01 ? 'paid' : ($paidAmount > 0 ? 'partial' : 'unpaid');
                    $tempInv = 'PS-TMP-' . bin2hex(random_bytes(6));

                    $insSale = $pdo->prepare(
                        'INSERT INTO product_sales (invoice_no, sale_token, customer_id, customer_name, customer_phone, subtotal, discount, tax_pct, tax_amount, total_amount, paid_amount, payment_method, payment_status, transaction_ref, notes, sold_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $insSale->execute([
                        $tempInv,
                        $saleToken !== '' ? $saleToken : null,
                        $customerId > 0 ? $customerId : null,
                        substr($custName, 0, 100),
                        $custPhone !== '' ? substr($custPhone, 0, 30) : null,
                        $totals['subtotal'],
                        $totals['discount'],
                        $totals['tax_pct'],
                        $totals['tax_amount'],
                        $totals['total'],
                        round($paidAmount, 2),
                        $method,
                        $payStatus,
                        $txRef !== '' ? $txRef : null,
                        $notes !== '' ? substr($notes, 0, 255) : null,
                        $uid,
                    ]);
                    $saleId = (int)$pdo->lastInsertId();
                    $invoiceNo = 'PS-' . str_pad((string)$saleId, 5, '0', STR_PAD_LEFT);
                    $pdo->prepare('UPDATE product_sales SET invoice_no = ? WHERE id = ?')->execute([$invoiceNo, $saleId]);

                    $insLine = $pdo->prepare('INSERT INTO product_sale_items (sale_id, item_id, product_name, qty, unit_price, line_total) VALUES (?, ?, ?, ?, ?, ?)');
                    $updStock = $pdo->prepare('UPDATE inventory SET quantity = quantity - ? WHERE id = ?');
                    $insHist = $pdo->prepare('INSERT INTO inventory_history (item_id, change_qty, qty_before, qty_after, action_type, ref_id, note, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');

                    $lowAlerts = [];
                    foreach ($resolvedLines as $ln) {
                        $insLine->execute([$saleId, $ln['item_id'], $ln['name'], $ln['qty'], $ln['unit_price'], $ln['line_total']]);
                        $updStock->execute([$ln['qty'], $ln['item_id']]);
                        $insHist->execute([$ln['item_id'], -$ln['qty'], $ln['before'], $ln['after'], 'product_sale', $saleId, "Sold via {$invoiceNo}", $uid]);
                        if ($ln['after'] <= $ln['reorder']) {
                            $lowAlerts[] = "{$ln['name']} ({$ln['after']} left)";
                        }
                    }

                    if ($paidAmount > 0) {
                        $pdo->prepare("INSERT INTO product_sale_payments (sale_id, amount, method, status, transaction_ref, notes, received_by) VALUES (?, ?, ?, 'completed', ?, ?, ?)")
                            ->execute([$saleId, round($paidAmount, 2), $method, $txRef !== '' ? $txRef : null, $notes !== '' ? substr($notes, 0, 255) : null, $uid]);
                    }

                    $pdo->commit();
                    foreach ($lowAlerts as $la) {
                        create_notification($pdo, null, 'admin', 'Low Stock After Sale', $la, 'inventory', 'purchase.php');
                    }
                    auto_generate_purchase_orders($pdo, 'product_sale');
                    log_activity($pdo, 'product_sale_created', 'product_sale', $saleId, "{$invoiceNo} to {$custName}: " . price_fmt($totals['total']) . " ({$payStatus})");
                    flash("Product sale {$invoiceNo} recorded (" . price_fmt($totals['total']) . ", {$payStatus}).");
                    redirect_with_tab('sales.php');
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errs['sale'] = $e instanceof RuntimeException ? $e->getMessage() : 'Could not complete product sale.';
            }
        }
    } elseif ($do === 'collect_balance') {
        $saleId = (int)($_POST['sale_id'] ?? 0);
        $amt = (float)($_POST['amount'] ?? 0);
        $method = $_POST['method'] ?? 'cash';
        $txRef = trim((string)($_POST['transaction_ref'] ?? ''));

        $errs = validate($_POST, ['amount' => 'price', 'transaction_ref' => '?txref']);
        if ($errs) {

        } elseif ($amt <= 0) {
            $errs['amount'] = 'Payment amount must be greater than zero.';
        } elseif (!in_array($method, ['cash', 'card', 'online_transfer'], true)) {
            $errs['method'] = 'Invalid payment method.';
        } elseif ($method === 'online_transfer' && $txRef === '') {
            $errs['transaction_ref'] = 'Transaction reference is required for Online Bank Transfer.';
        }

        if (!$errs) {
            try {
                $pdo->beginTransaction();
                $sSt = $pdo->prepare('SELECT * FROM product_sales WHERE id = ? FOR UPDATE');
                $sSt->execute([$saleId]);
                $sale = $sSt->fetch();
                if (!$sale || $sale['payment_status'] === 'refunded') {
                    throw new RuntimeException('Sale not found or already refunded.');
                }
                $due = max(0.0, round((float)$sale['total_amount'] - (float)$sale['paid_amount'], 2));
                if ($amt > $due + 0.01) {
                    throw new RuntimeException('Amount exceeds balance due (' . price_fmt($due) . ').');
                }
                $newPaid = round((float)$sale['paid_amount'] + $amt, 2);
                $newStatus = $newPaid >= (float)$sale['total_amount'] - 0.01 ? 'paid' : 'partial';
                $pdo->prepare("INSERT INTO product_sale_payments (sale_id, amount, method, status, transaction_ref, received_by) VALUES (?, ?, ?, 'completed', ?, ?)")
                    ->execute([$saleId, $amt, $method, $txRef !== '' ? $txRef : null, $uid]);
                $pdo->prepare('UPDATE product_sales SET paid_amount = ?, payment_status = ? WHERE id = ?')
                    ->execute([$newPaid, $newStatus, $saleId]);
                $pdo->commit();
                log_activity($pdo, 'product_sale_payment', 'product_sale', $saleId, "Collected " . price_fmt($amt) . " on {$sale['invoice_no']}");
                flash("Payment recorded for {$sale['invoice_no']} ({$newStatus}).");
                redirect_with_tab('sales.php');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errs['payment'] = $e instanceof RuntimeException ? $e->getMessage() : 'Could not record balance payment.';
            }
        }
    } elseif ($do === 'refund_sale') {
        $saleId = (int)($_POST['sale_id'] ?? 0);
        try {
            $pdo->beginTransaction();
            $sSt = $pdo->prepare('SELECT * FROM product_sales WHERE id = ? FOR UPDATE');
            $sSt->execute([$saleId]);
            $sale = $sSt->fetch();
            if (!$sale || $sale['payment_status'] === 'refunded') {
                throw new RuntimeException('Sale not found or already refunded.');
            }
            $itSt = $pdo->prepare('SELECT item_id, qty, product_name FROM product_sale_items WHERE sale_id = ?');
            $itSt->execute([$saleId]);
            $itemsSold = $itSt->fetchAll();

            $invLock = $pdo->prepare('SELECT quantity FROM inventory WHERE id = ? FOR UPDATE');
            $updInv = $pdo->prepare('UPDATE inventory SET quantity = quantity + ? WHERE id = ?');
            $insHist = $pdo->prepare('INSERT INTO inventory_history (item_id, change_qty, qty_before, qty_after, action_type, ref_id, note, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');

            foreach ($itemsSold as $it) {
                $invLock->execute([(int)$it['item_id']]);
                $curQ = (int)$invLock->fetchColumn();
                $afterQ = $curQ + (int)$it['qty'];
                $updInv->execute([(int)$it['qty'], (int)$it['item_id']]);
                $insHist->execute([(int)$it['item_id'], (int)$it['qty'], $curQ, $afterQ, 'sale_refund', $saleId, "Refunded {$sale['invoice_no']}", $uid]);
            }

            $pdo->prepare("UPDATE product_sales SET payment_status = 'refunded' WHERE id = ?")->execute([$saleId]);
            $pdo->prepare("UPDATE product_sale_payments SET status = 'refunded' WHERE sale_id = ?")->execute([$saleId]);
            $pdo->commit();
            log_activity($pdo, 'product_sale_refund', 'product_sale', $saleId, "Refunded {$sale['invoice_no']} and restored stock");
            flash("Sale {$sale['invoice_no']} refunded and stock restored.");
            redirect_with_tab('sales.php');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errs['refund'] = $e instanceof RuntimeException ? $e->getMessage() : 'Could not process refund.';
        }
    }
}

$sellable = $pdo->query('SELECT id, sku, name, quantity, selling_price FROM inventory WHERE selling_price > 0 ORDER BY name')->fetchAll();
$custs = $pdo->query("SELECT id, full_name, phone FROM users WHERE role = 'customer' ORDER BY full_name")->fetchAll();

$q = trim((string)($_GET['q'] ?? ''));
$w = [];
$p = [];
if ($q !== '') {
    $w[] = '(ps.invoice_no LIKE ? OR ps.customer_name LIKE ? OR ps.customer_phone LIKE ?)';
    $p = ["%$q%", "%$q%", "%$q%"];
}
$whereSql = $w ? ' WHERE ' . implode(' AND ', $w) : '';

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 15;
$cntSt = $pdo->prepare('SELECT COUNT(*) FROM product_sales ps' . $whereSql);
$cntSt->execute($p);
$totalRows = (int)$cntSt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$salesSt = $pdo->prepare(
    "SELECT ps.*, u.full_name seller_name,
            (SELECT GROUP_CONCAT(CONCAT(psi.product_name, ' x', psi.qty) SEPARATOR ', ') FROM product_sale_items psi WHERE psi.sale_id = ps.id) items_summary
     FROM product_sales ps
     LEFT JOIN users u ON u.id = ps.sold_by"
    . $whereSql .
    " ORDER BY ps.created_at DESC, ps.id DESC LIMIT ? OFFSET ?"
);
foreach ($p as $i => $val) {
    $salesSt->bindValue($i + 1, $val);
}
$salesSt->bindValue(count($p) + 1, $perPage, PDO::PARAM_INT);
$salesSt->bindValue(count($p) + 2, $offset, PDO::PARAM_INT);
$salesSt->execute();
$sales = $salesSt->fetchAll();

$newSaleToken = bin2hex(random_bytes(16));
a_head('Product Sales & POS', ['admin', 'receptionist']);
echo show_errs($errs);
?>
<div class="row g-4">
  <div class="col-xl-5">
    <div class="cardx">
      <h5>New Product Sale</h5>
      <form method="post" id="posForm">
        <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="do" value="create_sale">
        <input type="hidden" name="sale_token" value="<?= e($newSaleToken) ?>">

        <div class="mb-2">
          <label class="form-label">Registered Customer (or leave Walk-in)</label>
          <select class="form-select" name="customer_id" id="posCustomer">
            <option value="0">-- Walk-in Customer --</option>
            <?php foreach ($custs as $c): ?>
              <option value="<?= (int)$c['id'] ?>" data-name="<?= e($c['full_name']) ?>" data-phone="<?= e($c['phone']) ?>">
                <?= e($c['full_name']) ?> (<?= e($c['phone']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="row g-2 mb-3" id="walkinFields">
          <div class="col-6">
            <label class="form-label">Customer Name</label>
            <input class="form-control" name="customer_name" id="posCustName" value="Walk-in Customer" maxlength="60" required <?= pat('name') ?>>
          </div>
          <div class="col-6">
            <label class="form-label">Phone (optional)</label>
            <input class="form-control" name="customer_phone" id="posCustPhone" placeholder="03001234567" maxlength="11" inputmode="numeric" <?= pat('phone') ?>>
          </div>
        </div>

        <div class="mb-2">
          <div class="d-flex justify-content-between align-items-center mb-1">
            <label class="form-label mb-0">Products</label>
            <input type="search" class="form-control form-control-sm" id="posProdFilter" placeholder="Filter products..." style="max-width:170px;">
          </div>
          <div id="posCartRows" class="d-flex flex-column gap-2">
            <div class="row g-2 align-items-center pos-line">
              <div class="col-8">
                <select class="form-select form-select-sm pos-item" name="item_id[]" required>
                  <option value="">Select product</option>
                  <?php foreach ($sellable as $it): ?>
                    <option value="<?= (int)$it['id'] ?>" data-price="<?= (float)$it['selling_price'] ?>" data-stock="<?= (int)$it['quantity'] ?>" <?= (int)$it['quantity'] <= 0 ? 'disabled' : '' ?>>
                      <?= e($it['name']) ?><?= !empty($it['sku']) ? ' [' . e($it['sku']) . ']' : '' ?> &mdash; <?= price_fmt($it['selling_price']) ?> (Stock: <?= (int)$it['quantity'] ?>)
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-3">
                <input type="number" class="form-control form-control-sm pos-qty" name="qty[]" value="1" min="1" max="9999" step="1" required>
              </div>
              <div class="col-1 text-end">
                <button type="button" class="btn btn-sm btn-outline-danger pos-remove" title="Remove">&times;</button>
              </div>
            </div>
          </div>
          <button type="button" class="btn btn-sm btn-light mt-2" id="posAddLine">+ Add Another Product</button>
        </div>

        <div class="border rounded p-2 bg-light small my-3">
          <div class="d-flex justify-content-between"><span>Subtotal:</span><strong id="posSub">Rs 0</strong></div>
          <div class="d-flex justify-content-between"><span><?= e($taxLabel) ?> (<?= e(number_format($taxRate, 2)) ?>%):</span><span id="posTax">Rs 0</span></div>
          <div class="d-flex justify-content-between border-top pt-1 mt-1"><span>Grand Total:</span><strong id="posGrand">Rs 0</strong></div>
        </div>

        <div class="row g-2 mb-2">
          <div class="col-4">
            <label class="form-label">Discount (Rs)</label>
            <input class="form-control" name="discount" id="posDisc" value="0" required <?= pat('price') ?>>
          </div>
          <div class="col-4">
            <label class="form-label">Paid Now (Rs)</label>
            <input class="form-control" name="paid_amount" id="posPaid" value="0" required <?= pat('price') ?>>
          </div>
          <div class="col-4">
            <label class="form-label">Method</label>
            <select class="form-select" name="method" id="posMethod">
              <option value="cash">Cash</option>
              <option value="card">Card</option>
              <option value="online_transfer">Online Transfer</option>
            </select>
          </div>
        </div>

        <div class="row g-2 mb-3">
          <div class="col-6">
            <input class="form-control" name="transaction_ref" id="posTxRef" placeholder="Txn Ref / IBFT ID (if transfer)" maxlength="40" <?= pat('txref') ?>>
          </div>
          <div class="col-6">
            <input class="form-control" name="notes" placeholder="Notes (optional)" maxlength="255" <?= pat('text') ?>>
          </div>
        </div>

        <button class="btn btn-rose w-100">Complete Sale &amp; Generate Invoice</button>
      </form>
    </div>
  </div>

  <div class="col-xl-7">
    <div class="cardx">
      <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <h5 class="mb-0">Product Sales History</h5>
        <form method="get" class="d-flex gap-2">
          <input class="form-control form-control-sm" name="q" placeholder="Search invoice / customer..." value="<?= e($q) ?>">
          <button class="btn btn-sm btn-rose">Search</button>
        </form>
      </div>

      <div class="table-responsive">
        <table class="t">
          <tr><th>Invoice</th><th>Customer</th><th>Items</th><th>Total</th><th>Paid / Due</th><th>Status</th><th>Actions</th></tr>
          <?php foreach ($sales as $s):
              $due = max(0.0, round((float)$s['total_amount'] - (float)$s['paid_amount'], 2));
              $stBadge = match ($s['payment_status']) {
                  'paid' => 'success',
                  'partial' => 'info text-dark',
                  'refunded' => 'secondary',
                  default => 'warning text-dark',
              };
          ?>
            <tr>
              <td>
                <strong><?= e($s['invoice_no']) ?></strong><br>
                <small class="text-muted"><?= e(substr($s['created_at'], 0, 16)) ?></small>
              </td>
              <td>
                <?= e($s['customer_name']) ?>
                <?php if (!empty($s['customer_phone'])): ?><br><small class="text-muted"><?= e($s['customer_phone']) ?></small><?php endif; ?>
              </td>
              <td><small><?= e($s['items_summary']) ?></small></td>
              <td>
                <strong><?= price_fmt($s['total_amount']) ?></strong><br>
                <small class="text-muted">Sub <?= price_fmt($s['subtotal']) ?><?= $s['discount'] > 0 ? ' -' . price_fmt($s['discount']) : '' ?></small>
              </td>
              <td>
                <?= price_fmt($s['paid_amount']) ?>
                <?php if ($due > 0.01 && $s['payment_status'] !== 'refunded'): ?><br><small class="text-danger">Due: <?= price_fmt($due) ?></small><?php endif; ?>
              </td>
              <td><span class="badge bg-<?= $stBadge ?> text-capitalize"><?= e($s['payment_status']) ?></span></td>
              <td class="text-nowrap">
                <a class="btn btn-sm btn-light" target="_blank" href="invoice.php?sale_id=<?= (int)$s['id'] ?>">Invoice</a>
                <?php if ($due > 0.01 && $s['payment_status'] !== 'refunded'): ?>
                  <details class="d-inline">
                    <summary class="btn btn-sm btn-rose">Pay Due</summary>
                    <form method="post" class="border rounded p-2 mt-1 bg-light" style="min-width:210px">
                      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                      <input type="hidden" name="do" value="collect_balance">
                      <input type="hidden" name="sale_id" value="<?= (int)$s['id'] ?>">
                      <input class="form-control form-control-sm mb-1" name="amount" value="<?= $due ?>" required <?= pat('price') ?>>
                      <select class="form-select form-select-sm mb-1" name="method">
                        <option value="cash">Cash</option>
                        <option value="card">Card</option>
                        <option value="online_transfer">Online Transfer</option>
                      </select>
                      <input class="form-control form-control-sm mb-1" name="transaction_ref" placeholder="Txn Ref (if transfer)" maxlength="40" <?= pat('txref') ?>>
                      <button class="btn btn-sm btn-rose w-100">Collect</button>
                    </form>
                  </details>
                <?php endif; ?>
                <?php if ($s['payment_status'] !== 'refunded'): ?>
                  <form method="post" class="d-inline" onsubmit="return confirm('Refund this sale and restore product stock?')">
                    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="do" value="refund_sale">
                    <input type="hidden" name="sale_id" value="<?= (int)$s['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger">Refund</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$sales): ?><tr><td colspan="7" class="text-muted">No product sales recorded yet.</td></tr><?php endif; ?>
        </table>
      </div>
      <?= render_pagination($page, $totalPages) ?>
    </div>
  </div>
</div>

<script>
(function(){
  const taxRate = <?= json_encode($taxRate) ?>;
  const custSel = document.getElementById('posCustomer');
  const custName = document.getElementById('posCustName');
  const custPhone = document.getElementById('posCustPhone');
  const rowsWrap = document.getElementById('posCartRows');
  const addBtn = document.getElementById('posAddLine');
  const discInp = document.getElementById('posDisc');
  const paidInp = document.getElementById('posPaid');
  const methodSel = document.getElementById('posMethod');
  const txRefInp = document.getElementById('posTxRef');
  const filterInp = document.getElementById('posProdFilter');
  let paidEditedManually = false;

  if (paidInp) {
    paidInp.addEventListener('input', () => { paidEditedManually = true; });
  }

  if (custSel) {
    custSel.addEventListener('change', () => {
      const opt = custSel.options[custSel.selectedIndex];
      if (custSel.value !== '0' && opt) {
        custName.value = opt.dataset.name || 'Customer';
        custPhone.value = opt.dataset.phone || '';
      } else {
        custName.value = 'Walk-in Customer';
        custPhone.value = '';
      }
    });
  }

  function recalc() {
    let sub = 0;
    rowsWrap.querySelectorAll('.pos-line').forEach(row => {
      const sel = row.querySelector('.pos-item');
      const qtyInp = row.querySelector('.pos-qty');
      const opt = sel && sel.options[sel.selectedIndex];
      const price = opt && opt.dataset.price ? parseFloat(opt.dataset.price) : 0;
      const stock = opt && opt.dataset.stock ? parseInt(opt.dataset.stock, 10) : 9999;
      if (qtyInp && stock > 0) {
        qtyInp.max = stock;
      }
      const q = qtyInp ? Math.max(0, parseInt(qtyInp.value || '0', 10)) : 0;
      sub += price * q;
    });
    sub = Math.round(sub * 100) / 100;
    let disc = Math.max(0, Math.min(sub, parseFloat(discInp.value || '0') || 0));
    const taxable = Math.max(0, sub - disc);
    const tax = Math.round(taxable * (taxRate / 100) * 100) / 100;
    const grand = Math.round((taxable + tax) * 100) / 100;
    const fmt = v => 'Rs ' + v.toLocaleString(undefined, {maximumFractionDigits: 2});
    document.getElementById('posSub').textContent = fmt(sub);
    document.getElementById('posTax').textContent = fmt(tax);
    document.getElementById('posGrand').textContent = fmt(grand);
    if (!paidEditedManually) {
      paidInp.value = grand.toFixed(2);
    }
  }

  function bindRow(row) {
    row.querySelector('.pos-item')?.addEventListener('change', recalc);
    row.querySelector('.pos-qty')?.addEventListener('input', recalc);
    row.querySelector('.pos-remove')?.addEventListener('click', () => {
      if (rowsWrap.querySelectorAll('.pos-line').length > 1) {
        row.remove();
        recalc();
      }
    });
  }

  rowsWrap.querySelectorAll('.pos-line').forEach(bindRow);
  addBtn?.addEventListener('click', () => {
    const first = rowsWrap.querySelector('.pos-line');
    if (!first) return;
    const clone = first.cloneNode(true);
    clone.querySelector('.pos-item').selectedIndex = 0;
    clone.querySelector('.pos-qty').value = 1;
    rowsWrap.appendChild(clone);
    bindRow(clone);
    recalc();
  });

  discInp?.addEventListener('input', recalc);
  methodSel?.addEventListener('change', () => {
    if (txRefInp) txRefInp.required = methodSel.value === 'online_transfer' && parseFloat(paidInp.value || '0') > 0;
  });

  if (filterInp) {
    filterInp.addEventListener('input', () => {
      const q = filterInp.value.trim().toLowerCase();
      rowsWrap.querySelectorAll('.pos-item option').forEach(opt => {
        if (!opt.value) return;
        opt.hidden = q !== '' && opt.textContent.toLowerCase().indexOf(q) === -1;
      });
    });
  }
  recalc();
})();
</script>
<?php a_foot(); ?>
