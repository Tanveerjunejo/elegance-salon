<?php
require '../includes/admin_layout.php';
require_role(['admin']);
$errs = [];
$uid = (int)$_SESSION['user']['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? '';

    if ($do === 'auto') {
        $n = auto_generate_purchase_orders($pdo, 'manual');
        flash("$n pending purchase order(s) generated.");
    } elseif ($do === 'po_status') {
        $id = (int)($_POST['id'] ?? 0);
        $target = $_POST['new_status'] ?? '';
        if (!in_array($target, ['approved', 'ordered', 'cancelled'], true)) {
            $errs['status'] = 'Invalid PO status transition.';
        } else {
            try {
                $pdo->beginTransaction();
                $p = $pdo->prepare('SELECT id, status FROM purchase_orders WHERE id = ? FOR UPDATE');
                $p->execute([$id]);
                $poRow = $p->fetch();
                if (!$poRow || $poRow['status'] === 'received' || $poRow['status'] === 'cancelled') {
                    $pdo->rollBack();
                    flash('Cannot change status of a received or cancelled purchase order.', 'warning');
                } else {
                    if ($target === 'approved') {
                        $pdo->prepare("UPDATE purchase_orders SET status = 'approved', approved_by = ?, approved_at = NOW() WHERE id = ?")->execute([$uid, $id]);
                    } else {
                        $pdo->prepare('UPDATE purchase_orders SET status = ? WHERE id = ?')->execute([$target, $id]);
                    }
                    $pdo->commit();
                    log_activity($pdo, 'po_status', 'purchase_order', $id, "PO #{$id} marked {$target}");
                    flash("Purchase order #{$id} marked {$target}.");
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errs['status'] = 'Could not update purchase order.';
            }
        }
    } elseif ($do === 'receive') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $pdo->beginTransaction();
            $p = $pdo->prepare("SELECT p.item_id, p.qty, i.quantity AS cur_qty, i.name FROM purchase_orders p JOIN inventory i ON i.id = p.item_id WHERE p.id = ? AND p.status IN ('approved','ordered') FOR UPDATE");
            $p->execute([$id]);
            if ($r = $p->fetch()) {
                $before = (int)$r['cur_qty'];
                $after = $before + (int)$r['qty'];
                $pdo->prepare("UPDATE purchase_orders SET status = 'received', received_at = NOW(), received_by = ? WHERE id = ?")
                    ->execute([$uid, $id]);
                $pdo->prepare('UPDATE inventory SET quantity = quantity + ? WHERE id = ?')
                    ->execute([(int)$r['qty'], (int)$r['item_id']]);
                $pdo->prepare('INSERT INTO inventory_history (item_id, change_qty, qty_before, qty_after, action_type, ref_id, note, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([(int)$r['item_id'], (int)$r['qty'], $before, $after, 'purchase_received', $id, "Received PO #{$id}", $uid]);
                $pdo->commit();
                log_activity($pdo, 'po_received', 'purchase_order', $id, "Received {$r['qty']} x {$r['name']}");
                flash("Stock received for {$r['name']} (+{$r['qty']}).");
            } else {
                $pdo->rollBack();
                flash('Purchase order was already received, cancelled, or requires approval/ordering first.', 'warning');
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errs['receive'] = 'Could not receive purchase order.';
        }
    } elseif ($do === 'po') {
        $errs = validate($_POST, ['item_id' => 'int', 'qty' => 'int', 'unit_cost' => 'price']);
        if (!$errs && (int)$_POST['qty'] < 1) {
            $errs['qty'] = 'Quantity must be at least 1';
        }
        $initStatus = in_array($_POST['status'] ?? 'ordered', ['pending', 'ordered'], true) ? $_POST['status'] : 'ordered';
        if (!$errs) {
            $pdo->prepare('INSERT INTO purchase_orders (item_id, qty, unit_cost, status, note) VALUES (?, ?, ?, ?, ?)')
                ->execute([(int)$_POST['item_id'], (int)$_POST['qty'], (float)$_POST['unit_cost'], $initStatus, trim((string)($_POST['note'] ?? '')) ?: null]);
            $poId = (int)$pdo->lastInsertId();
            log_activity($pdo, 'po_created', 'purchase_order', $poId, "Created PO #{$poId} ({$initStatus}) for item #" . (int)$_POST['item_id']);
            flash("Purchase order #{$poId} created ({$initStatus}).");
        }
    } elseif ($do === 'use') {
        $errs = validate($_POST, ['item_id' => 'int', 'qty' => 'int', 'note' => '?text']);
        if (!$errs) {
            $itemId = (int)$_POST['item_id'];
            $useQty = (int)$_POST['qty'];
            try {
                $pdo->beginTransaction();
                $q = $pdo->prepare('SELECT name, quantity, reorder_level FROM inventory WHERE id = ? FOR UPDATE');
                $q->execute([$itemId]);
                $invRow = $q->fetch();
                if (!$invRow || $useQty < 1 || $useQty > (int)$invRow['quantity']) {
                    $pdo->rollBack();
                    $errs['qty'] = 'Quantity must be between 1 and the stock on hand (' . (int)($invRow['quantity'] ?? 0) . ').';
                } else {
                    $before = (int)$invRow['quantity'];
                    $after = $before - $useQty;
                    $note = trim((string)($_POST['note'] ?? ''));
                    $pdo->prepare('UPDATE inventory SET quantity = quantity - ? WHERE id = ?')->execute([$useQty, $itemId]);
                    $pdo->prepare('INSERT INTO stock_usage (item_id, qty, note) VALUES (?, ?, ?)')->execute([$itemId, $useQty, $note]);
                    $usageId = (int)$pdo->lastInsertId();
                    $pdo->prepare('INSERT INTO inventory_history (item_id, change_qty, qty_before, qty_after, action_type, ref_id, note, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                        ->execute([$itemId, -$useQty, $before, $after, 'stock_usage', $usageId, $note !== '' ? $note : 'Salon usage', $uid]);
                    $pdo->commit();

                    log_activity($pdo, 'stock_usage', 'inventory', $itemId, "Used {$useQty} x {$invRow['name']} ({$before} -> {$after})");
                    if ($after <= (int)$invRow['reorder_level']) {
                        create_notification($pdo, null, 'admin', 'Low Stock Alert: ' . $invRow['name'], "{$invRow['name']} dropped to {$after} (reorder level: {$invRow['reorder_level']}).", 'inventory', 'purchase.php');
                    }
                    auto_generate_purchase_orders($pdo, 'stock_usage');
                    flash('Stock usage recorded.');
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errs['qty'] = 'Could not record stock usage.';
            }
        }
    }

    if (!$errs) {
        redirect_with_tab('purchase.php');
    }
}

$items = $pdo->query('SELECT id, name, quantity, purchase_price, reorder_level FROM inventory ORDER BY name')->fetchAll();
$pos = $pdo->query("SELECT p.*, i.name, sp.name supplier FROM purchase_orders p JOIN inventory i ON i.id = p.item_id JOIN suppliers sp ON sp.id = i.supplier_id ORDER BY FIELD(p.status,'pending','approved','ordered','received','cancelled'), p.created_at DESC LIMIT 50")->fetchAll();
$use = $pdo->query('SELECT s.*, i.name FROM stock_usage s JOIN inventory i ON i.id = s.item_id ORDER BY s.used_at DESC LIMIT 15')->fetchAll();
$hist = $pdo->query("SELECT h.*, i.name item_name, u.full_name actor FROM inventory_history h JOIN inventory i ON i.id = h.item_id LEFT JOIN users u ON u.id = h.user_id ORDER BY h.created_at DESC, h.id DESC LIMIT 30")->fetchAll();

$opts = function () use ($items) {
    $h = '';
    foreach ($items as $i) {
        $h .= '<option value="' . (int)$i['id'] . '">' . e($i['name']) . ' (stock ' . (int)$i['quantity'] . ')</option>';
    }
    return $h;
};

a_head('Purchase Orders & Stock Usage', ['admin']);
echo show_errs($errs);
?>
<div class="cardx">
  <h5 class="section-title"><span class="section-step">1</span> Purchase orders</h5>
      <form method="post" class="mb-3">
        <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="do" value="auto">
        <button class="btn btn-rose">Auto-generate for low stock</button>
      </form>
      <form method="post" class="row g-2 mb-3">
        <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="do" value="po">
        <div class="col-12 col-xl-7"><label class="form-label small mb-1">Item</label><select class="form-select" name="item_id"><?= $opts() ?></select></div>
        <div class="col-6 col-xl-5"><label class="form-label small mb-1">Qty</label><input class="form-control" name="qty" placeholder="Qty" required <?= pat('int') ?>></div>
        <div class="col-6 col-sm-6"><label class="form-label small mb-1">Unit cost</label><input class="form-control" name="unit_cost" placeholder="Unit cost" required <?= pat('price') ?>></div>
        <div class="col-12 col-sm-6">
          <label class="form-label small mb-1">Status</label>
          <select class="form-select" name="status">
            <option value="ordered">Ordered</option>
            <option value="pending">Pending</option>
          </select>
        </div>
        <div class="col-12"><button class="btn btn-outline-secondary">Create manual order</button></div>
      </form>
      <div class="table-responsive">
        <table class="t t-stack">
          <thead><tr><th>Item</th><th>Supplier</th><th>Qty</th><th>Cost</th><th>Status &amp; Actions</th></tr></thead>
          <tbody>
          <?php foreach ($pos as $p):
              $pBadge = match ($p['status']) {
                  'pending' => 'warning text-dark',
                  'approved' => 'info text-dark',
                  'ordered' => 'primary',
                  'received' => 'success',
                  default => 'secondary',
              };
          ?>
            <tr>
              <td data-label="Item"><?= e($p['name']) ?></td>
              <td data-label="Supplier"><?= e($p['supplier']) ?></td>
              <td data-label="Qty"><?= (int)$p['qty'] ?></td>
              <td data-label="Cost"><?= price_fmt($p['qty'] * $p['unit_cost']) ?></td>
              <td data-label="Status &amp; Actions" class="po-actions">
                <span class="badge bg-<?= $pBadge ?> text-capitalize mb-1"><?= e($p['status']) ?></span>
                <?php if (!empty($p['received_at'])): ?><br><small class="text-muted"><?= e(substr($p['received_at'], 0, 16)) ?></small><?php endif; ?>
                <div class="d-flex gap-1 flex-wrap mt-1">
                  <?php if ($p['status'] === 'pending'): ?>
                    <form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= csrf_token() ?>"><input type="hidden" name="do" value="po_status"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button name="new_status" value="approved" class="btn btn-sm btn-outline-info">Approve</button></form>
                    <form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= csrf_token() ?>"><input type="hidden" name="do" value="po_status"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button name="new_status" value="ordered" class="btn btn-sm btn-outline-primary">Order</button></form>
                  <?php elseif ($p['status'] === 'approved'): ?>
                    <form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= csrf_token() ?>"><input type="hidden" name="do" value="po_status"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button name="new_status" value="ordered" class="btn btn-sm btn-outline-primary">Order</button></form>
                  <?php endif; ?>
                  <?php if (in_array($p['status'], ['approved', 'ordered'], true)): ?>
                    <form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= csrf_token() ?>"><input type="hidden" name="do" value="receive"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn btn-sm btn-success">Receive</button></form>
                  <?php endif; ?>
                  <?php if (in_array($p['status'], ['pending', 'approved', 'ordered'], true)): ?>
                    <form method="post" class="d-inline" onsubmit="return confirm('Cancel this purchase order?')"><input type="hidden" name="csrf" value="<?= csrf_token() ?>"><input type="hidden" name="do" value="po_status"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button name="new_status" value="cancelled" class="btn btn-sm btn-outline-danger">Cancel</button></form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$pos): ?><tr><td colspan="5" class="text-muted">No purchase orders yet.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
</div>

<div class="cardx">
  <h5 class="section-title"><span class="section-step">2</span> Record stock usage</h5>
      <form method="post" class="row g-2 mb-3">
        <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="do" value="use">
        <div class="col-12"><label class="form-label small mb-1">Item</label><select class="form-select" name="item_id"><?= $opts() ?></select></div>
        <div class="col-12 col-sm-4"><label class="form-label small mb-1">Qty</label><input class="form-control" name="qty" placeholder="Qty" required <?= pat('int') ?>></div>
        <div class="col-12 col-sm-8"><label class="form-label small mb-1">Note (optional)</label><input class="form-control" name="note" placeholder="Note (optional)" maxlength="255" <?= pat('text') ?>></div>
        <div class="col-12"><button class="btn btn-rose">Record usage</button></div>
      </form>
      <div class="table-responsive">
        <table class="t t-stack">
          <thead><tr><th>When</th><th>Item</th><th>Qty</th><th>Note</th></tr></thead>
          <tbody>
          <?php foreach ($use as $u): ?>
            <tr>
              <td data-label="When"><small><?= e($u['used_at']) ?></small></td>
              <td data-label="Item"><?= e($u['name']) ?></td>
              <td data-label="Qty"><?= (int)$u['qty'] ?></td>
              <td data-label="Note"><?= e($u['note']) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$use): ?><tr><td colspan="4" class="text-muted">No stock usage recorded yet.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
</div>

<div class="cardx">
  <h5 class="section-title"><span class="section-step">3</span> Inventory Movement History</h5>
  <div class="table-responsive">
    <table class="t t-stack">
      <thead><tr><th>When</th><th>Item</th><th>Type</th><th>Change</th><th>Stock (Before &rarr; After)</th><th>By</th><th>Note</th></tr></thead>
      <tbody>
      <?php foreach ($hist as $h):
          $chg = (int)$h['change_qty'];
      ?>
        <tr>
          <td data-label="When"><small><?= e($h['created_at']) ?></small></td>
          <td data-label="Item"><?= e($h['item_name']) ?></td>
          <td data-label="Type"><span class="badge bg-light text-dark border"><?= e(str_replace('_', ' ', $h['action_type'])) ?></span></td>
          <td data-label="Change"><strong class="<?= $chg >= 0 ? 'text-success' : 'text-danger' ?>"><?= $chg >= 0 ? '+' . $chg : $chg ?></strong></td>
          <td data-label="Stock"><?= (int)$h['qty_before'] ?> &rarr; <strong><?= (int)$h['qty_after'] ?></strong></td>
          <td data-label="By"><small><?= e($h['actor'] ?: 'System') ?></small></td>
          <td data-label="Note"><small class="text-muted"><?= e($h['note']) ?></small></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$hist): ?><tr><td colspan="7" class="text-muted">No inventory movements logged yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php a_foot(); ?>
