<?php
require '../includes/admin_layout.php';

 require 'modules.php';

$m = $_GET['m'] ?? ''; if (!isset($MODS[$m])) { http_response_code(404); die('Unknown module'); }
$M = $MODS[$m]; $role = $_SESSION['user']['role'] ?? '';
require_role(array_merge($M['roles'], $M['ro'] ?? [])); $canWrite = in_array($role, $M['roles']);
$errs = []; $edit = null; $vals = [];
function opts_of($f){ global $pdo; if (isset($f['opts'])) return $f['opts']; if (isset($f['sql'])) { $o = $f['opt']??false ? [''=>$f['blank']??'-'] : []; foreach ($pdo->query($f['sql'])->fetchAll(PDO::FETCH_NUM) as $r) $o[$r[0]] = $r[1]; return $o; } return []; }
if ($_SERVER['REQUEST_METHOD']==='POST' && $canWrite) {
  csrf_check(); $id = (int)($_POST['id'] ?? 0);
  if (($_POST['do'] ?? '') === 'delete') {
    if ($m==='users' && $id==$_SESSION['user']['id']) {
      flash('You cannot delete your own account.', 'warning');
    } elseif (in_array($m, ['customers', 'users'], true)) {
      $chkAppt = $pdo->prepare('SELECT COUNT(*) FROM appointments WHERE customer_id=?');
      $chkAppt->execute([$id]);
      $chkStaff = $pdo->prepare('SELECT COUNT(*) FROM staff WHERE user_id=?');
      $chkStaff->execute([$id]);
      if ((int)$chkAppt->fetchColumn() > 0 || (int)$chkStaff->fetchColumn() > 0) {
        flash('Cannot delete: this user has existing appointments or staff records.', 'warning');
        redirect_with_tab("crud.php?m=$m");
      }
      try {
        $pdo->prepare("DELETE FROM {$M['table']} WHERE id=?".(isset($M['where'])?" AND {$M['where']}":''))->execute([$id]);
        log_activity($pdo, 'crud_delete', $m, $id, "Deleted {$m} #{$id}");
        flash('Deleted.');
      } catch (PDOException $e) {
        flash('Cannot delete: this record is in use elsewhere.', 'danger');
      }
    } else {
      try {
        $pdo->prepare("DELETE FROM {$M['table']} WHERE id=?".(isset($M['where'])?" AND {$M['where']}":''))->execute([$id]);
        log_activity($pdo, 'crud_delete', $m, $id, "Deleted {$m} #{$id}");
        flash('Deleted.');
      } catch (PDOException $e) {
        flash('Cannot delete: this record is in use elsewhere.', 'danger');
      }
    }
    redirect_with_tab("crud.php?m=$m");
  }
  $cols = []; $params = [];
  foreach ($M['fields'] as $f) {
    [$col,$label,$type] = $f; $v = trim((string)($_POST[$col] ?? '')); $vals[$col] = $v;
    if ($type==='select') { $o = opts_of($f); if ($v==='' && ($f['opt']??false)) { $cols[$col]=null; continue; } if (!array_key_exists($v,$o)) $errs[$col]='Choose a valid option'; else $cols[$col]=$v; }
    elseif ($type==='checkbox') $cols[$col] = isset($_POST[$col]) ? 1 : 0;
    elseif ($type==='file') {
      $ierr = null;
      $savedImg = save_image($col, $ierr);
      if ($ierr) { $errs[$col] = $ierr; }
      elseif ($savedImg) { $cols[$col] = $savedImg; }
    }
    elseif ($type==='password') {
      if ($v==='' && $id) continue; if (!rx_ok('password',$v)) $errs[$col]=$RULES['password'][1]; else $cols['password_hash']=password_hash($v,PASSWORD_DEFAULT);
    } else { $e = validate($_POST,[$col=>$f['rule']]); if ($e) $errs += $e; else $cols[$col] = ($v===''?null:$v); }
  }
  if (isset($M['check'])) $errs += $M['check']($_POST);
  if (!$errs) {
    $cols += $M['defaults'] ?? [];
    if (!$id && in_array($m, ['customers', 'users'], true)) {
      $cols['email_verified_at'] = date('Y-m-d H:i:s');
    }
    try {
      $whereCond = isset($M['where']) ? " AND {$M['where']}" : '';
      $oldInvQty = null;
      if ($id && $m === 'inventory') {
        $qOld = $pdo->prepare('SELECT quantity FROM inventory WHERE id=?');
        $qOld->execute([$id]);
        $oldInvQty = $qOld->fetchColumn();
      }
      if ($id) {
        $set = implode(',',array_map(fn($c)=>"$c=?",array_keys($cols)));
        $up = $pdo->prepare("UPDATE {$M['table']} SET $set WHERE id=?{$whereCond}");
        $up->execute([...array_values($cols),$id]);
        if ($up->rowCount() === 0) {
          $chk = $pdo->prepare("SELECT 1 FROM {$M['table']} WHERE id=?{$whereCond}");
          $chk->execute([$id]);
          if (!$chk->fetchColumn()) {
            http_response_code(403);
            die('Not allowed to modify this record.');
          }
        }
        $savedId = $id;
      } else {
        $pdo->prepare("INSERT INTO {$M['table']} (".implode(',',array_keys($cols)).") VALUES (".implode(',',array_fill(0,count($cols),'?')).")")->execute(array_values($cols));
        $savedId = (int)$pdo->lastInsertId();
      }
      if ($m === 'inventory') {
        $newQty = (int)($cols['quantity'] ?? 0);
        if (!$id && $newQty > 0) {
          $pdo->prepare('INSERT INTO inventory_history (item_id, change_qty, qty_before, qty_after, action_type, note, user_id) VALUES (?, ?, 0, ?, ?, ?, ?)')
              ->execute([$savedId, $newQty, $newQty, 'initial', 'Initial stock entry', (int)$_SESSION['user']['id']]);
        } elseif ($id && $oldInvQty !== false && (int)$oldInvQty !== $newQty) {
          $delta = $newQty - (int)$oldInvQty;
          $pdo->prepare('INSERT INTO inventory_history (item_id, change_qty, qty_before, qty_after, action_type, note, user_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
              ->execute([$savedId, $delta, (int)$oldInvQty, $newQty, 'manual_adjustment', 'Manual inventory adjustment', (int)$_SESSION['user']['id']]);
        }
        auto_generate_purchase_orders($pdo, 'inventory_edit');
      }
      log_activity($pdo, $id ? 'crud_update' : 'crud_create', $m, $savedId, ($id ? 'Updated ' : 'Created ') . $m . " #{$savedId}");
      flash('Saved.'); redirect_with_tab("crud.php?m=$m");
    } catch (PDOException $e) { $errs['save'] = $e->getCode()==23000 ? 'That value already exists or links to a missing record (e.g. duplicate email).' : 'Could not save.'; }
  }
  if ($id) { $st=$pdo->prepare("SELECT * FROM {$M['table']} WHERE id=?".(isset($M['where'])?" AND {$M['where']}":'')); $st->execute([$id]); $edit=$st->fetch(); }
}
if (!$edit && isset($_GET['edit']) && $canWrite) { $st=$pdo->prepare("SELECT * FROM {$M['table']} WHERE id=?".(isset($M['where'])?" AND {$M['where']}":'')); $st->execute([(int)$_GET['edit']]); $edit=$st->fetch(); }
$q = trim($_GET['q'] ?? ''); $w = []; $p = [];
if (!empty($M['where'])) $w[] = $M['where'];
if ($q!=='') { $w[] = '('.implode(' OR ',array_map(fn($c)=>"$c LIKE ?",$M['search'])).')'; $p = array_fill(0,count($M['search']),"%$q%"); }
$whereClause = $w ? ' WHERE '.implode(' AND ',$w) : '';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$cntSt = $pdo->prepare("SELECT COUNT(*) FROM {$M['from']}{$whereClause}");
$cntSt->execute($p);
$totalRows = (int)$cntSt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;
$st = $pdo->prepare("SELECT {$M['select']} FROM {$M['from']}{$whereClause} ORDER BY {$M['order']} LIMIT ? OFFSET ?");
foreach ($p as $i => $val) $st->bindValue($i + 1, $val);
$st->bindValue(count($p) + 1, $perPage, PDO::PARAM_INT);
$st->bindValue(count($p) + 2, $offset, PDO::PARAM_INT);
$st->execute();
$rows = $st->fetchAll();
a_head($M['title'], array_merge($M['roles'], $M['ro'] ?? []));
?>
<?php

$openModal = $canWrite && ($edit || $errs);
?>
<div class="cardx">
  <div class="crud-toolbar">
    <form class="crud-search" method="get">
      <input type="hidden" name="m" value="<?= $m ?>">
      <input class="form-control" name="q" placeholder="Search..." value="<?= e($q) ?>" maxlength="60">
      <button class="btn btn-rose">Search</button>
      <?php if ($q !== ''): ?><a class="btn btn-light" href="crud.php?m=<?= $m ?>">Clear</a><?php endif; ?>
    </form>
    <?php if ($canWrite): ?>
      <button type="button" class="btn btn-rose crud-add-btn" data-bs-toggle="modal" data-bs-target="#crudModal">+ Add new</button>
    <?php endif; ?>
  </div>

  <div class="table-responsive">
    <table class="t t-stack">
      <thead><tr>
        <?php foreach ($M['list'] as $l): ?><th><?= $l ?></th><?php endforeach; ?>
        <?php if ($canWrite || !empty($M['links'])): ?><th class="text-end">Actions</th><?php endif; ?>
      </tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <?php foreach ($M['list'] as $c => $l): $x = $r[$c]; ?>
            <td data-label="<?= e($l) ?>" style="<?= $c === 'email' ? 'word-break:break-word' : ($c === 'joined' ? 'white-space:nowrap' : '') ?>">
              <?= $x === 'LOW' ? '<span class="badge bg-danger">LOW</span>' : ($x === 'OK' ? '<span class="badge bg-success">OK</span>' : e($x)) ?>
            </td>
          <?php endforeach; ?>
          <?php if ($canWrite || !empty($M['links'])): ?>
          <td data-label="Actions" class="text-end crud-actions">
            <?php foreach ($M['links'] ?? [] as $lk): ?>
              <a class="btn btn-sm btn-light" href="<?= str_replace('{id}', $r['id'], $lk[1]) ?>"><?= $lk[0] ?></a>
            <?php endforeach; ?>
            <?php if ($canWrite): ?>
              <a class="btn btn-sm btn-light" href="crud.php?m=<?= $m ?>&amp;edit=<?= $r['id'] ?>#crudModal">Edit</a>
              <form method="post" class="d-inline" onsubmit="return confirm('Delete this record?')">
                <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="do" value="delete">
                <input type="hidden" name="id" value="<?= $r['id'] ?>">
                <button class="btn btn-sm btn-outline-danger">Delete</button>
              </form>
            <?php endif; ?>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; if (!$rows) echo '<tr><td colspan="9" class="text-muted">Nothing found.</td></tr>'; ?>
      </tbody>
    </table>
  </div>
  <?= render_pagination($page, $totalPages) ?>
</div>

<?php if ($canWrite): ?>
<div class="modal fade" id="crudModal" tabindex="-1" aria-labelledby="crudModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="crudModalLabel"><?= $edit ? 'Edit ' . e(rtrim($M['title'], 's')) : 'Add new' ?></h5>
        <a class="btn-close" href="crud.php?m=<?= $m ?>" aria-label="Close"></a>
      </div>
      <form method="post" enctype="multipart/form-data">
        <div class="modal-body">
          <?= show_errs($errs) ?>
          <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
          <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
          <?php foreach ($M['fields'] as $f): [$col, $label, $type] = $f;
            $cur = $vals[$col] ?? ($edit[$col] ?? '');
            if ($type === 'password') $cur = '';
            $req = !empty($f['rule']) && $f['rule'][0] !== '?' && !($type === 'password' && $edit); ?>
            <div class="mb-3">
              <label class="form-label"><?= e($label) ?></label>
              <?php if ($type === 'select'): ?>
                <select class="form-select <?= isset($errs[$col]) ? 'is-bad' : '' ?>" name="<?= $col ?>">
                  <?php foreach (opts_of($f) as $k => $l): ?><option value="<?= e($k) ?>" <?= (string)$cur === (string)$k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
                </select>
              <?php elseif ($type === 'textarea'): ?>
                <?php $taRule = !empty($f['rule']) ? ltrim($f['rule'], '?') : ''; ?>
                <textarea class="form-control" rows="3" name="<?= $col ?>" maxlength="5000" <?= $req ? 'required' : '' ?> <?= $taRule ? pat_ta($taRule) : '' ?>><?= e($cur) ?></textarea>
              <?php elseif ($type === 'checkbox'): ?>
                <div class="form-check"><input class="form-check-input" type="checkbox" name="<?= $col ?>" <?= (!$edit && !$_POST) || $cur ? 'checked' : '' ?>></div>
              <?php elseif ($type === 'file'): ?>
                <input class="form-control" type="file" name="<?= $col ?>" accept=".jpg,.jpeg,.png,.webp">
                <?= !empty($edit[$col]) ? '<small>Current: ' . e($edit[$col]) . '</small>' : '' ?>
              <?php elseif ($type === 'password'): ?>
                <div class="password-wrap position-relative">
                  <input class="form-control <?= isset($errs[$col]) ? 'is-bad' : '' ?>" type="password" name="<?= $col ?>" value="<?= e($cur) ?>" <?= $req ? 'required' : '' ?> <?= !empty($f['rule']) ? pat(ltrim($f['rule'], '?')) : '' ?>>
                  <?= pwd_toggle_btn() ?>
                </div>
              <?php else: ?>
                <?php $ruleKey = !empty($f['rule']) ? ltrim($f['rule'], '?') : '';
                  $inputType = $type === 'date' ? 'date' : (in_array($ruleKey, ['email', 'email_real'], true) ? 'email' : ($ruleKey === 'phone' ? 'tel' : 'text'));
                  $extraAttrs = $ruleKey === 'phone' ? 'inputmode="numeric" maxlength="11" minlength="11" placeholder="03001234567"' : (in_array($ruleKey, ['email', 'email_real'], true) ? 'maxlength="120"' : ''); ?>
                <input class="form-control <?= isset($errs[$col]) ? 'is-bad' : '' ?>" type="<?= $inputType ?>" name="<?= $col ?>" value="<?= e($cur) ?>" <?= $req ? 'required' : '' ?> <?= $extraAttrs ?> <?= $ruleKey ? pat($ruleKey) : '' ?>>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="modal-footer">
          <a class="btn btn-light" href="crud.php?m=<?= $m ?>">Cancel</a>
          <button class="btn btn-rose">Save</button>
        </div>
      </form>
    </div>
  </div>
</div>
<script>
// Runs on DOMContentLoaded so the Bootstrap bundle loaded by a_foot() is available.
document.addEventListener('DOMContentLoaded', function () {
  var el = document.getElementById('crudModal');
  if (!el || typeof bootstrap === 'undefined') return;
  // Editing and failed validation both reload the page, so re-open the dialog automatically.
  <?php if ($openModal): ?>
  new bootstrap.Modal(el).show();
  <?php endif; ?>
  // Closing the dialog must drop ?edit= from the URL, otherwise it re-opens on refresh.
  el.addEventListener('hidden.bs.modal', function () {
    if (window.location.search.indexOf('edit=') !== -1) {
      window.location.href = 'crud.php?m=<?= rawurlencode($m) ?>';
    }
  });
});
</script>
<?php endif; ?>
<?php a_foot(); ?>
