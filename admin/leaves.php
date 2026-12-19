<?php
require '../includes/admin_layout.php';
require_role(['admin', 'receptionist', 'stylist']);

$role = $_SESSION['user']['role'];
$uid = (int)$_SESSION['user']['id'];
$isMgr = in_array($role, ['admin', 'receptionist'], true);

$myStaffId = 0;
if ($role === 'stylist') {
    $q = $pdo->prepare('SELECT id FROM staff WHERE user_id = ?');
    $q->execute([$uid]);
    $myStaffId = (int)$q->fetchColumn();
    if ($myStaffId <= 0) {
        die('No staff profile linked.');
    }
}

$errs = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? 'create';

    if ($do === 'create') {
        $staffId = $isMgr ? (int)($_POST['staff_id'] ?? 0) : $myStaffId;
        $errs = validate($_POST, ['leave_date' => 'date', 'start_time' => '?time', 'end_time' => '?time', 'reason' => '?text']);
        $type = $_POST['type'] ?? 'leave';
        if (!in_array($type, ['leave', 'break', 'blocked'], true)) {
            $errs['type'] = 'Invalid type.';
        }
        $stTime = trim((string)($_POST['start_time'] ?? ''));
        $enTime = trim((string)($_POST['end_time'] ?? ''));
        if (!$errs && (($stTime !== '' && $enTime === '') || ($stTime === '' && $enTime !== ''))) {
            $errs['end_time'] = 'Provide both start and end times, or leave both blank for a full day.';
        } elseif (!$errs && $stTime !== '' && $enTime <= $stTime) {
            $errs['end_time'] = 'End time must be after start time.';
        }
        if (!$errs && $staffId <= 0) {
            $errs['staff_id'] = 'Select a staff member.';
        }

        if (!$errs) {
            $status = $isMgr ? 'approved' : 'pending';
            $pdo->prepare('INSERT INTO staff_leaves (staff_id, leave_date, start_time, end_time, type, reason, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([
                    $staffId,
                    trim($_POST['leave_date']),
                    $stTime !== '' ? $stTime . ':00' : null,
                    $enTime !== '' ? $enTime . ':00' : null,
                    $type,
                    trim((string)($_POST['reason'] ?? '')) ?: null,
                    $status,
                    $uid,
                ]);
            $lid = (int)$pdo->lastInsertId();
            if (!$isMgr) {
                create_notification($pdo, null, 'admin', 'Leave Request Submitted', $_SESSION['user']['name'] . ' requested ' . $type . ' on ' . trim($_POST['leave_date']), 'staff', 'leaves.php');
            }
            log_activity($pdo, 'staff_leave_created', 'staff_leave', $lid, "Created {$type} on " . trim($_POST['leave_date']) . " ({$status})");
            flash($isMgr ? 'Leave / blocked time saved and active.' : 'Leave request submitted for approval.');
            redirect_with_tab('leaves.php');
        }
    } elseif ($do === 'moderate' && $isMgr) {
        $lid = (int)($_POST['id'] ?? 0);
        $nst = $_POST['status'] ?? '';
        if (in_array($nst, ['approved', 'rejected'], true)) {
            $pdo->prepare('UPDATE staff_leaves SET status = ? WHERE id = ?')->execute([$nst, $lid]);
            log_activity($pdo, 'staff_leave_moderate', 'staff_leave', $lid, "Marked leave #{$lid} as {$nst}");
            flash("Request #{$lid} marked {$nst}.");
        }
        redirect_with_tab('leaves.php');
    } elseif ($do === 'delete') {
        $lid = (int)($_POST['id'] ?? 0);
        if ($isMgr) {
            $pdo->prepare('DELETE FROM staff_leaves WHERE id = ?')->execute([$lid]);
        } else {
            $pdo->prepare("DELETE FROM staff_leaves WHERE id = ? AND staff_id = ? AND status = 'pending'")->execute([$lid, $myStaffId]);
        }
        flash('Entry removed.');
        redirect_with_tab('leaves.php');
    }
}

$staffList = $pdo->query('SELECT s.id, u.full_name, s.title FROM staff s JOIN users u ON u.id = s.user_id ORDER BY u.full_name')->fetchAll();
$where = $isMgr ? '' : ' WHERE l.staff_id = ' . (int)$myStaffId;
$leaves = $pdo->query(
    "SELECT l.*, u.full_name staff_name, s.title staff_title
     FROM staff_leaves l
     JOIN staff s ON s.id = l.staff_id
     JOIN users u ON u.id = s.user_id"
    . $where .
    " ORDER BY l.leave_date DESC, l.id DESC LIMIT 50"
)->fetchAll();

a_head('Staff Leaves & Blocked Time', ['admin', 'receptionist', 'stylist']);
echo show_errs($errs);
?>
<div class="row g-4">
  <div class="col-xl-4">
    <div class="cardx">
      <h5><?= $isMgr ? 'Add Leave / Break / Blocked Slot' : 'Request Leave / Break' ?></h5>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="do" value="create">
        <?php if ($isMgr): ?>
          <div class="mb-2">
            <label class="form-label">Staff Member</label>
            <select class="form-select" name="staff_id" required>
              <option value="">Choose staff</option>
              <?php foreach ($staffList as $s): ?>
                <option value="<?= (int)$s['id'] ?>"><?= e($s['full_name']) ?> (<?= e($s['title']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
        <?php endif; ?>
        <div class="row g-2 mb-2">
          <div class="col-6">
            <label class="form-label">Date</label>
            <input class="form-control" type="date" name="leave_date" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="col-6">
            <label class="form-label">Type</label>
            <select class="form-select" name="type">
              <option value="leave">Leave</option>
              <option value="break">Break</option>
              <option value="blocked">Blocked Time</option>
            </select>
          </div>
        </div>
        <div class="row g-2 mb-2">
          <div class="col-6">
            <label class="form-label">From (blank = full day)</label>
            <input class="form-control" type="time" name="start_time">
          </div>
          <div class="col-6">
            <label class="form-label">To (blank = full day)</label>
            <input class="form-control" type="time" name="end_time">
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label">Reason / Note</label>
          <input class="form-control" name="reason" maxlength="255" placeholder="Optional reason" <?= pat('text') ?>>
        </div>
        <button class="btn btn-rose"><?= $isMgr ? 'Save & Apply Block' : 'Submit Request' ?></button>
      </form>
    </div>
  </div>

  <div class="col-xl-8">
    <div class="cardx">
      <h5>Scheduled Leaves, Breaks &amp; Blocked Windows</h5>
      <div class="table-responsive">
        <table class="t">
          <tr><th>Date</th><th>Staff</th><th>Window</th><th>Type</th><th>Reason</th><th>Status</th><th>Actions</th></tr>
          <?php foreach ($leaves as $l):
              $sBadge = $l['status'] === 'approved' ? 'success' : ($l['status'] === 'rejected' ? 'danger' : 'warning text-dark');
          ?>
            <tr>
              <td><?= e($l['leave_date']) ?></td>
              <td><?= e($l['staff_name']) ?></td>
              <td><?= ($l['start_time'] && $l['end_time']) ? substr($l['start_time'], 0, 5) . ' - ' . substr($l['end_time'], 0, 5) : '<span class="text-muted">Full day</span>' ?></td>
              <td><span class="badge bg-light text-dark border text-capitalize"><?= e($l['type']) ?></span></td>
              <td><small><?= e($l['reason'] ?: '-') ?></small></td>
              <td><span class="badge bg-<?= $sBadge ?> text-capitalize"><?= e($l['status']) ?></span></td>
              <td class="text-nowrap">
                <?php if ($isMgr && $l['status'] === 'pending'): ?>
                  <form method="post" class="d-inline">
                    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="do" value="moderate">
                    <input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
                    <button name="status" value="approved" class="btn btn-sm btn-success">Approve</button>
                    <button name="status" value="rejected" class="btn btn-sm btn-outline-secondary">Reject</button>
                  </form>
                <?php endif; ?>
                <?php if ($isMgr || $l['status'] === 'pending'): ?>
                  <form method="post" class="d-inline" onsubmit="return confirm('Remove this entry?')">
                    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="do" value="delete">
                    <input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger">Remove</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$leaves): ?><tr><td colspan="7" class="text-muted">No leaves or blocked windows recorded.</td></tr><?php endif; ?>
        </table>
      </div>
    </div>
  </div>
</div>
<?php a_foot(); ?>
