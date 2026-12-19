<?php
require '../includes/admin_layout.php';
require_role(['admin']);

$errs = [];
$edit = null;
$assigned = [];
$id = (int)($_GET['edit'] ?? 0);
$services = $pdo->query("SELECT s.id, s.name, c.name cat FROM services s JOIN categories c ON c.id=s.category_id WHERE c.gender='women' ORDER BY c.name, s.name")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $sid = (int)($_POST['id'] ?? 0);
    $do = $_POST['do'] ?? 'save';

    if ($do === 'delete') {
        try {
            $pdo->prepare('DELETE u FROM users u JOIN staff s ON s.user_id=u.id WHERE s.id=?')->execute([$sid]);
            log_activity($pdo, 'staff_delete', 'staff', $sid, "Deleted staff #{$sid}");
            flash('Staff deleted.');
        } catch (PDOException $e) {
            flash('Cannot delete: staff has appointments. Use Deactivate instead to preserve historical records.', 'warning');
        }
        redirect_with_tab('staff.php');
    } elseif ($do === 'toggle_active') {
        $newState = (int)($_POST['is_active'] ?? 1) ? 1 : 0;
        $pdo->prepare('UPDATE staff SET is_active = ? WHERE id = ?')->execute([$newState, $sid]);
        log_activity($pdo, 'staff_status', 'staff', $sid, $newState ? "Activated staff #{$sid}" : "Deactivated staff #{$sid}");
        flash($newState ? 'Staff member activated.' : 'Staff member deactivated (hidden from new bookings).');
        redirect_with_tab('staff.php');
    }

    $map = [
        'full_name' => 'name',
        'email' => 'email',
        'phone' => 'phone',
        'title' => 'title',
        'commission_pct' => 'percent',
        'work_start' => 'time',
        'work_end' => 'time',
        'break_start' => '?time',
        'break_end' => '?time',
        'bio' => '?text',
    ];
    if (!$sid || trim($_POST['password'] ?? '') !== '') {
        $map['password'] = 'password';
    }
    $errs = validate($_POST, $map);
    if (!$errs && $_POST['work_end'] <= $_POST['work_start']) {
        $errs['work_end'] = 'End time must be after start time';
    }
    $bStart = trim((string)($_POST['break_start'] ?? ''));
    $bEnd = trim((string)($_POST['break_end'] ?? ''));
    if (!$errs && (($bStart !== '' && $bEnd === '') || ($bStart === '' && $bEnd !== ''))) {
        $errs['break_end'] = 'Provide both break start and break end times, or leave both blank.';
    } elseif (!$errs && $bStart !== '' && $bEnd <= $bStart) {
        $errs['break_end'] = 'Break end time must be after break start time.';
    }

    $photo = null;
    $ierr = null;
    if (!$errs) {
        $photo = save_image('photo', $ierr);
        if ($ierr) {
            $errs['photo'] = $ierr;
        }
    }

    $isActive = isset($_POST['is_active']) ? 1 : 0;

    if (!$errs) {
        try {
            $pdo->beginTransaction();
            if ($sid) {
                $uidSt = $pdo->prepare('SELECT user_id FROM staff WHERE id=?');
                $uidSt->execute([$sid]);
                $uid = $uidSt->fetchColumn();
                $pdo->prepare('UPDATE users SET full_name=?, email=?, phone=? WHERE id=?')
                    ->execute([trim($_POST['full_name']), trim($_POST['email']), trim($_POST['phone']), $uid]);
                if (!empty($_POST['password'])) {
                    $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')
                        ->execute([password_hash($_POST['password'], PASSWORD_DEFAULT), $uid]);
                }
                $pdo->prepare('UPDATE staff SET title=?, commission_pct=?, work_start=?, work_end=?, break_start=?, break_end=?, is_active=? WHERE id=?')
                    ->execute([
                        trim($_POST['title']),
                        $_POST['commission_pct'],
                        $_POST['work_start'],
                        $_POST['work_end'],
                        $bStart !== '' ? $bStart : null,
                        $bEnd !== '' ? $bEnd : null,
                        $isActive,
                        $sid,
                    ]);
            } else {
                $pdo->prepare("INSERT INTO users (full_name, email, phone, password_hash, role, email_verified_at) VALUES (?, ?, ?, ?, 'stylist', NOW())")
                    ->execute([trim($_POST['full_name']), trim($_POST['email']), trim($_POST['phone']), password_hash($_POST['password'], PASSWORD_DEFAULT)]);
                $pdo->prepare('INSERT INTO staff (user_id, title, commission_pct, work_start, work_end, break_start, break_end, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([
                        $pdo->lastInsertId(),
                        trim($_POST['title']),
                        $_POST['commission_pct'],
                        $_POST['work_start'],
                        $_POST['work_end'],
                        $bStart !== '' ? $bStart : null,
                        $bEnd !== '' ? $bEnd : null,
                        $isActive,
                    ]);
                $sid = (int)$pdo->lastInsertId();
            }
            $pdo->prepare('UPDATE staff SET bio=? WHERE id=?')->execute([trim($_POST['bio'] ?? ''), $sid]);
            if ($photo) {
                $pdo->prepare('UPDATE staff SET photo=? WHERE id=?')->execute([$photo, $sid]);
            }
            $pdo->prepare('DELETE FROM staff_services WHERE staff_id=?')->execute([$sid]);
            $ssIns = $pdo->prepare('INSERT IGNORE INTO staff_services VALUES (?, ?)');
            foreach (array_map('intval', $_POST['svc'] ?? []) as $s) {
                $ssIns->execute([$sid, $s]);
            }
            $pdo->commit();
            log_activity($pdo, 'staff_save', 'staff', $sid, 'Saved staff profile: ' . trim($_POST['full_name']));
            flash('Staff saved.');
            redirect_with_tab('staff.php');
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errs['save'] = $e->getCode() == 23000 ? 'That email is already registered.' : 'Could not save.';
        }
    }
    $id = $sid;
    $edit = $_POST;
    $assigned = array_map('intval', $_POST['svc'] ?? []);
}

if ($id && !$edit) {
    $st = $pdo->prepare('SELECT s.*, u.full_name, u.email, u.phone FROM staff s JOIN users u ON u.id=s.user_id WHERE s.id=?');
    $st->execute([$id]);
    $edit = $st->fetch();
    $asSt = $pdo->prepare('SELECT service_id FROM staff_services WHERE staff_id=?');
    $asSt->execute([$id]);
    $assigned = array_map('intval', $asSt->fetchAll(PDO::FETCH_COLUMN));
}

$rows = $pdo->query(
    "SELECT s.*, u.full_name, u.email, u.phone,
            (SELECT GROUP_CONCAT(sv.name SEPARATOR ', ') FROM staff_services ss JOIN services sv ON sv.id=ss.service_id WHERE ss.staff_id=s.id) svcs
     FROM staff s
     JOIN users u ON u.id=s.user_id
     ORDER BY s.is_active DESC, u.full_name"
)->fetchAll();

a_head('Staff Management', ['admin']);
$f = fn($k, $d = '') => e($edit[$k] ?? $d);
$openStaffModal = $edit || $errs;
?>
<div class="cardx">
  <div class="crud-toolbar">
    <h5 class="mb-0">Staff members</h5>
    <button type="button" class="btn btn-rose crud-add-btn" data-bs-toggle="modal" data-bs-target="#staffModal">+ Add new</button>
  </div>
  <div class="table-responsive">
    <table class="t t-stack">
      <thead>
        <tr><th>Name</th><th>Contact</th><th>Hours / Break</th><th>Comm.</th><th>Status</th><th>Services</th><th class="text-end">Actions</th></tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td data-label="Name"><b><?= e($r['full_name']) ?></b><br><small><?= e($r['title']) ?></small></td>
            <td data-label="Contact"><?= e($r['email']) ?><br><?= e($r['phone']) ?></td>
            <td data-label="Hours / Break">
              <?= substr($r['work_start'], 0, 5) ?>-<?= substr($r['work_end'], 0, 5) ?>
              <?php if (!empty($r['break_start']) && !empty($r['break_end'])): ?>
                <br><small class="text-muted">Break: <?= substr($r['break_start'], 0, 5) ?>-<?= substr($r['break_end'], 0, 5) ?></small>
              <?php endif; ?>
            </td>
            <td data-label="Comm."><?= e($r['commission_pct']) ?>%</td>
            <td data-label="Status"><?= (int)($r['is_active'] ?? 1) ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>' ?></td>
            <td data-label="Services"><small><?= e($r['svcs']) ?></small></td>
            <td data-label="Actions" class="text-end crud-actions">
              <a class="btn btn-sm btn-light" href="staff.php?edit=<?= (int)$r['id'] ?>">Edit</a>
              <form method="post" class="d-inline">
                <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="do" value="toggle_active">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <input type="hidden" name="is_active" value="<?= (int)($r['is_active'] ?? 1) ? 0 : 1 ?>">
                <button class="btn btn-sm btn-outline-secondary"><?= (int)($r['is_active'] ?? 1) ? 'Deactivate' : 'Activate' ?></button>
              </form>
              <form method="post" class="d-inline" onsubmit="return confirm('Delete this staff member?')">
                <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="do" value="delete">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <button class="btn btn-sm btn-outline-danger">Delete</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="7" class="text-muted">No staff members yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="modal fade" id="staffModal" tabindex="-1" aria-labelledby="staffModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="staffModalLabel"><?= $id ? 'Edit staff' : 'Add staff' ?></h5>
        <a class="btn-close" href="staff.php" aria-label="Close"></a>
      </div>
      <form method="post" enctype="multipart/form-data">
        <div class="modal-body">
          <?= show_errs($errs) ?>
          <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
          <input type="hidden" name="id" value="<?= $id ?>">
          <div class="mb-2"><label class="form-label">Full name</label><input class="form-control" name="full_name" value="<?= $f('full_name') ?>" required <?= pat('name') ?>></div>
          <div class="mb-2"><label class="form-label">Email (login)</label><input class="form-control" type="email" name="email" maxlength="120" value="<?= $f('email') ?>" required <?= pat('email') ?>></div>
          <div class="mb-2"><label class="form-label">Phone</label><input class="form-control" type="tel" name="phone" inputmode="numeric" maxlength="11" minlength="11" placeholder="03001234567" value="<?= $f('phone') ?>" required <?= pat('phone') ?>></div>
          <div class="mb-2"><label class="form-label">Password <?= $id ? '(blank = keep)' : '' ?></label><div class="password-wrap position-relative"><input class="form-control" type="password" name="password" <?= $id ? '' : 'required' ?> <?= pat('password') ?>><?= pwd_toggle_btn() ?></div></div>
          <div class="mb-2"><label class="form-label">Designation</label><input class="form-control" name="title" value="<?= $f('title') ?>" required <?= pat('title') ?>></div>
          <div class="row g-2 mb-2">
            <div class="col-12 col-sm-4"><label class="form-label">Commission %</label><input class="form-control" name="commission_pct" value="<?= $f('commission_pct', '10') ?>" required <?= pat('percent') ?>></div>
            <div class="col-6 col-sm-4"><label class="form-label">Starts</label><input class="form-control" type="time" name="work_start" value="<?= substr($f('work_start', '10:00'), 0, 5) ?>" required></div>
            <div class="col-6 col-sm-4"><label class="form-label">Ends</label><input class="form-control" type="time" name="work_end" value="<?= substr($f('work_end', '19:00'), 0, 5) ?>" required></div>
          </div>
          <div class="row g-2 mb-2">
            <div class="col-6"><label class="form-label">Daily Break From</label><input class="form-control" type="time" name="break_start" value="<?= !empty($edit['break_start']) ? substr($f('break_start'), 0, 5) : '' ?>"></div>
            <div class="col-6"><label class="form-label">Daily Break To</label><input class="form-control" type="time" name="break_end" value="<?= !empty($edit['break_end']) ? substr($f('break_end'), 0, 5) : '' ?>"></div>
          </div>
          <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" name="is_active" id="staffActive" <?= (!$edit && !$_POST) || !empty($edit['is_active']) ? 'checked' : '' ?>>
            <label class="form-check-label" for="staffActive">Active (accepting bookings)</label>
          </div>
          <div class="mb-2"><label class="form-label">Short bio (shown on Team page)</label><textarea class="form-control" name="bio" rows="2" maxlength="500" <?= pat_ta('text') ?>><?= $f('bio') ?></textarea></div>
          <div class="mb-2"><label class="form-label">Photo (jpg/png/webp)</label><input class="form-control" type="file" name="photo" accept=".jpg,.jpeg,.png,.webp"></div>
          <label class="form-label">Assigned services</label>
          <div class="border rounded p-2" style="max-height:180px;overflow:auto">
            <?php foreach ($services as $s): ?>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="svc[]" value="<?= (int)$s['id'] ?>" id="s<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $assigned, true) ? 'checked' : '' ?>>
                <label class="form-check-label" for="s<?= (int)$s['id'] ?>"><?= e($s['name']) ?> <small class="text-muted">(<?= e($s['cat']) ?>)</small></label>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="modal-footer">
          <a class="btn btn-light" href="staff.php">Cancel</a>
          <button class="btn btn-rose">Save</button>
        </div>
      </form>
    </div>
  </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var el = document.getElementById('staffModal');
  if (!el || typeof bootstrap === 'undefined') return;
  <?php if ($openStaffModal): ?>
  new bootstrap.Modal(el).show();
  <?php endif; ?>
  el.addEventListener('hidden.bs.modal', function () {
    if (window.location.search.indexOf('edit=') !== -1) {
      window.location.href = 'staff.php';
    }
  });
});
</script>
<?php a_foot(); ?>
