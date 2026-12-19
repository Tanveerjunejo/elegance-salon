<?php
require '../includes/admin_layout.php';
require_role(['admin', 'receptionist', 'stylist']);

$role = $_SESSION['user']['role'];
$uid = (int)$_SESSION['user']['id'];
$isManager = in_array($role, ['admin', 'receptionist'], true);

$myStaffId = 0;
if ($role === 'stylist') {
    $q = $pdo->prepare('SELECT id FROM staff WHERE user_id = ?');
    $q->execute([$uid]);
    $myStaffId = (int)$q->fetchColumn();
    if ($myStaffId <= 0) {
        die('No staff profile linked to this account.');
    }
}

$errs = [];
$edit = null;
$editId = $isManager ? (int)($_GET['edit'] ?? 0) : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? '';

    if ($do === 'save' && $isManager) {
        $tid = (int)($_POST['id'] ?? 0);
        $errs = validate($_POST, [
            'staff_id' => 'int',
            'title' => 'text',
            'description' => '?text',
            'due_date' => '?date',
        ]);
        if (!$errs && (mb_strlen(trim($_POST['title'])) < 2 || mb_strlen(trim($_POST['title'])) > 150)) {
            $errs['title'] = 'Task title must be between 2 and 150 characters';
        }
        $priority = $_POST['priority'] ?? 'medium';
        if (!in_array($priority, ['low', 'medium', 'high'], true)) {
            $errs['priority'] = 'Choose a valid priority';
        }
        $status = $_POST['status'] ?? 'pending';
        if (!in_array($status, ['pending', 'in_progress', 'completed', 'cancelled'], true)) {
            $errs['status'] = 'Choose a valid status';
        }
        $staffId = (int)($_POST['staff_id'] ?? 0);
        if (!$errs) {
            $stChk = $pdo->prepare('SELECT s.id, u.id AS uid, u.email, u.full_name FROM staff s JOIN users u ON u.id = s.user_id WHERE s.id = ?');
            $stChk->execute([$staffId]);
            $stf = $stChk->fetch();
            if (!$stf) {
                $errs['staff_id'] = 'Selected staff member was not found.';
            } else {
                $title = trim($_POST['title']);
                $desc = trim((string)($_POST['description'] ?? ''));
                $dueDate = trim((string)($_POST['due_date'] ?? '')) ?: null;
                $completedAt = $status === 'completed' ? date('Y-m-d H:i:s') : null;

                if ($tid > 0) {
                    $pdo->prepare(
                        'UPDATE staff_tasks SET staff_id = ?, title = ?, description = ?, priority = ?, due_date = ?, status = ?, completed_at = ? WHERE id = ?'
                    )->execute([$staffId, $title, $desc !== '' ? $desc : null, $priority, $dueDate, $status, $completedAt, $tid]);
                    log_activity($pdo, 'task_updated', 'staff_task', $tid, "Updated task '{$title}' ({$status})");
                    flash('Task updated.');
                } else {
                    $pdo->prepare(
                        'INSERT INTO staff_tasks (staff_id, assigned_by, title, description, priority, due_date, status, completed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    )->execute([$staffId, $uid, $title, $desc !== '' ? $desc : null, $priority, $dueDate, $status, $completedAt]);
                    $newTid = (int)$pdo->lastInsertId();
                    notify(
                        $stf['email'],
                        'New task assigned - ' . SITE_NAME,
                        "Hello {$stf['full_name']}, a new task has been assigned to you: \"{$title}\" (Priority: {$priority}" . ($dueDate ? ", Due: {$dueDate}" : '') . ")."
                    );
                    create_notification($pdo, (int)$stf['uid'], 'stylist', 'New Task Assigned', "{$title}" . ($dueDate ? " (Due: {$dueDate})" : ''), 'task', 'tasks.php');
                    log_activity($pdo, 'task_created', 'staff_task', $newTid, "Assigned '{$title}' to {$stf['full_name']}");
                    flash('Task created and assigned.');
                }
                redirect_with_tab('tasks.php');
            }
        }
        $editId = $tid;
        $edit = $_POST;
    } elseif ($do === 'status') {
        $tid = (int)($_POST['id'] ?? 0);
        $newStatus = $_POST['status'] ?? '';
        $allowed = $isManager ? ['pending', 'in_progress', 'completed', 'cancelled'] : ['pending', 'in_progress', 'completed'];
        if (!in_array($newStatus, $allowed, true)) {
            flash('Invalid task status.', 'danger');
        } else {
            $whereStaff = $isManager ? '' : ' AND staff_id = ?';
            $params = [$newStatus, $newStatus === 'completed' ? date('Y-m-d H:i:s') : null, $tid];
            if (!$isManager) {
                $params[] = $myStaffId;
            }
            $up = $pdo->prepare("UPDATE staff_tasks SET status = ?, completed_at = ? WHERE id = ?{$whereStaff}");
            $up->execute($params);
            if ($up->rowCount() > 0) {
                log_activity($pdo, 'task_status', 'staff_task', $tid, "Task #{$tid} marked {$newStatus}");
                if (!$isManager && $newStatus === 'completed') {
                    create_notification($pdo, null, 'admin', 'Staff Task Completed', $_SESSION['user']['name'] . " completed task #{$tid}.", 'task', 'tasks.php');
                }
                flash('Task status updated to ' . str_replace('_', ' ', $newStatus) . '.');
            }
        }
        redirect_with_tab('tasks.php');
    } elseif ($do === 'delete' && $isManager) {
        $tid = (int)($_POST['id'] ?? 0);
        $pdo->prepare('DELETE FROM staff_tasks WHERE id = ?')->execute([$tid]);
        log_activity($pdo, 'task_deleted', 'staff_task', $tid, "Deleted task #{$tid}");
        flash('Task deleted.');
        redirect_with_tab('tasks.php');
    }
}

if ($isManager && $editId > 0 && !$edit) {
    $st = $pdo->prepare('SELECT * FROM staff_tasks WHERE id = ?');
    $st->execute([$editId]);
    $edit = $st->fetch();
}

$fStaff = $isManager ? (int)($_GET['staff_id'] ?? 0) : $myStaffId;
$fStatus = $_GET['status'] ?? '';
$fPriority = $_GET['priority'] ?? '';

$w = [];
$p = [];
if ($fStaff > 0) {
    $w[] = 't.staff_id = ?';
    $p[] = $fStaff;
}
if (in_array($fStatus, ['pending', 'in_progress', 'completed', 'cancelled'], true)) {
    $w[] = 't.status = ?';
    $p[] = $fStatus;
}
if (in_array($fPriority, ['low', 'medium', 'high'], true)) {
    $w[] = 't.priority = ?';
    $p[] = $fPriority;
}
$whereSql = $w ? ' WHERE ' . implode(' AND ', $w) : '';

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 15;
$cntSt = $pdo->prepare('SELECT COUNT(*) FROM staff_tasks t' . $whereSql);
$cntSt->execute($p);
$totalRows = (int)$cntSt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$sql = "SELECT t.*, u.full_name AS staff_name, s.title AS staff_title, ab.full_name AS assigned_by_name
        FROM staff_tasks t
        JOIN staff s ON s.id = t.staff_id
        JOIN users u ON u.id = s.user_id
        LEFT JOIN users ab ON ab.id = t.assigned_by"
        . $whereSql .
        " ORDER BY FIELD(t.status,'pending','in_progress','completed','cancelled'), t.due_date IS NULL, t.due_date ASC, t.id DESC
          LIMIT ? OFFSET ?";
$st = $pdo->prepare($sql);
foreach ($p as $i => $val) {
    $st->bindValue($i + 1, $val);
}
$st->bindValue(count($p) + 1, $perPage, PDO::PARAM_INT);
$st->bindValue(count($p) + 2, $offset, PDO::PARAM_INT);
$st->execute();
$tasks = $st->fetchAll();

$staffList = $pdo->query('SELECT s.id, u.full_name, s.title FROM staff s JOIN users u ON u.id = s.user_id ORDER BY u.full_name')->fetchAll();

a_head($isManager ? 'Staff Task Management' : 'My Tasks', ['admin', 'receptionist', 'stylist']);
$fVal = fn($k, $d = '') => e($edit[$k] ?? $d);
?>
<div class="row g-4">
  <?php if ($isManager): ?>
  <div class="col-xl-4">
    <div class="cardx">
      <h5><?= $edit ? 'Edit Task' : 'Assign New Task' ?></h5>
      <?= show_errs($errs) ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="do" value="save">
        <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">

        <div class="mb-2">
          <label class="form-label">Assign To</label>
          <select class="form-select" name="staff_id" required>
            <option value="">Select staff member</option>
            <?php foreach ($staffList as $s): ?>
              <option value="<?= (int)$s['id'] ?>" <?= (string)($edit['staff_id'] ?? '') === (string)$s['id'] ? 'selected' : '' ?>>
                <?= e($s['full_name']) ?> (<?= e($s['title']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="mb-2">
          <label class="form-label">Task Title</label>
          <input class="form-control" name="title" value="<?= $fVal('title') ?>" placeholder="e.g. Restock facial cabin supplies" required maxlength="150" <?= pat('text') ?>>
        </div>

        <div class="mb-2">
          <label class="form-label">Description (optional)</label>
          <textarea class="form-control" name="description" rows="3" maxlength="500" <?= pat_ta('text') ?>><?= $fVal('description') ?></textarea>
        </div>

        <div class="row g-2 mb-3">
          <div class="col-4">
            <label class="form-label">Priority</label>
            <select class="form-select" name="priority">
              <?php foreach (['low' => 'Low', 'medium' => 'Medium', 'high' => 'High'] as $pk => $pl): ?>
                <option value="<?= $pk ?>" <?= ($edit['priority'] ?? 'medium') === $pk ? 'selected' : '' ?>><?= $pl ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-4">
            <label class="form-label">Due Date</label>
            <input class="form-control" type="date" name="due_date" value="<?= $fVal('due_date', date('Y-m-d')) ?>">
          </div>
          <div class="col-4">
            <label class="form-label">Status</label>
            <select class="form-select" name="status">
              <?php foreach (['pending' => 'Pending', 'in_progress' => 'In Progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $sk => $sl): ?>
                <option value="<?= $sk ?>" <?= ($edit['status'] ?? 'pending') === $sk ? 'selected' : '' ?>><?= $sl ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <button class="btn btn-rose"><?= $edit ? 'Update Task' : 'Assign Task' ?></button>
        <?php if ($edit): ?><a class="btn btn-light" href="tasks.php">Cancel</a><?php endif; ?>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <div class="<?= $isManager ? 'col-xl-8' : 'col-12' ?>">
    <div class="cardx">
      <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <form method="get" class="d-flex gap-2 flex-wrap">
          <?php if ($isManager): ?>
          <select class="form-select form-select-sm" name="staff_id" style="width:auto">
            <option value="0">All staff</option>
            <?php foreach ($staffList as $s): ?>
              <option value="<?= (int)$s['id'] ?>" <?= $fStaff === (int)$s['id'] ? 'selected' : '' ?>><?= e($s['full_name']) ?></option>
            <?php endforeach; ?>
          </select>
          <?php endif; ?>
          <select class="form-select form-select-sm" name="status" style="width:auto">
            <option value="">All statuses</option>
            <?php foreach (['pending' => 'Pending', 'in_progress' => 'In Progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $sk => $sl): ?>
              <option value="<?= $sk ?>" <?= $fStatus === $sk ? 'selected' : '' ?>><?= $sl ?></option>
            <?php endforeach; ?>
          </select>
          <select class="form-select form-select-sm" name="priority" style="width:auto">
            <option value="">All priorities</option>
            <?php foreach (['high' => 'High', 'medium' => 'Medium', 'low' => 'Low'] as $pk => $pl): ?>
              <option value="<?= $pk ?>" <?= $fPriority === $pk ? 'selected' : '' ?>><?= $pl ?></option>
            <?php endforeach; ?>
          </select>
          <button class="btn btn-sm btn-rose">Filter</button>
        </form>
        <small class="text-muted">Total tasks: <?= $totalRows ?></small>
      </div>

      <div class="table-responsive">
        <table class="t">
          <tr>
            <th>Task</th>
            <?php if ($isManager): ?><th>Assigned To</th><?php endif; ?>
            <th>Priority</th>
            <th>Due Date</th>
            <th>Status</th>
            <th>Actions</th>
          </tr>
          <?php foreach ($tasks as $t):
              $pBadge = match ($t['priority']) {
                  'high' => 'danger',
                  'low' => 'secondary',
                  default => 'info text-dark',
              };
              $sBadge = match ($t['status']) {
                  'completed' => 'success',
                  'in_progress' => 'primary',
                  'cancelled' => 'secondary',
                  default => 'warning text-dark',
              };
              $isOverdue = !empty($t['due_date']) && $t['due_date'] < date('Y-m-d') && in_array($t['status'], ['pending', 'in_progress'], true);
          ?>
          <tr>
            <td>
              <strong><?= e($t['title']) ?></strong>
              <?php if (!empty($t['description'])): ?><br><small class="text-muted"><?= e($t['description']) ?></small><?php endif; ?>
              <?php if (!empty($t['completed_at'])): ?><br><small class="text-success">Completed: <?= e($t['completed_at']) ?></small><?php endif; ?>
            </td>
            <?php if ($isManager): ?>
            <td><?= e($t['staff_name']) ?><br><small class="text-muted"><?= e($t['staff_title']) ?></small></td>
            <?php endif; ?>
            <td><span class="badge bg-<?= $pBadge ?> text-capitalize"><?= e($t['priority']) ?></span></td>
            <td>
              <?= $t['due_date'] ? e($t['due_date']) : '<span class="text-muted">-</span>' ?>
              <?php if ($isOverdue): ?><br><span class="badge bg-danger">Overdue</span><?php endif; ?>
            </td>
            <td><span class="badge bg-<?= $sBadge ?>"><?= e(ucwords(str_replace('_', ' ', $t['status']))) ?></span></td>
            <td>
              <div class="d-flex gap-1 flex-wrap">
                <?php if ($t['status'] === 'pending'): ?>
                  <form method="post" class="d-inline">
                    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="do" value="status">
                    <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                    <button name="status" value="in_progress" class="btn btn-sm btn-outline-primary">Start</button>
                  </form>
                <?php endif; ?>
                <?php if (in_array($t['status'], ['pending', 'in_progress'], true)): ?>
                  <form method="post" class="d-inline">
                    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="do" value="status">
                    <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                    <button name="status" value="completed" class="btn btn-sm btn-success">Complete</button>
                  </form>
                <?php endif; ?>
                <?php if ($isManager): ?>
                  <a class="btn btn-sm btn-light" href="tasks.php?edit=<?= (int)$t['id'] ?>">Edit</a>
                  <form method="post" class="d-inline" onsubmit="return confirm('Delete this task?')">
                    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="do" value="delete">
                    <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger">Delete</button>
                  </form>
                <?php endif; ?>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$tasks): ?>
            <tr><td colspan="<?= $isManager ? 6 : 5 ?>" class="text-muted">No tasks found.</td></tr>
          <?php endif; ?>
        </table>
      </div>
      <?= render_pagination($page, $totalPages) ?>
    </div>
  </div>
</div>
<?php a_foot(); ?>
