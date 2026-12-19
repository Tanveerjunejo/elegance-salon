<?php
require '../includes/auth.php';
require_role(['admin']);

$backupDir = dirname(__DIR__) . '/storage/backups';
if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0755, true);
}

if (($_GET['action'] ?? '') === 'download' && !empty($_GET['file'])) {
    $fname = basename((string)$_GET['file']);
    if (!preg_match('/^elegance_salon_[0-9_]+\.sql$/', $fname)) {
        http_response_code(400);
        die('Invalid backup filename.');
    }
    $path = $backupDir . '/' . $fname;
    if (!is_file($path)) {
        http_response_code(404);
        die('Backup file not found.');
    }
    if (ob_get_level() > 0) {
        ob_clean();
    }
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

require '../includes/admin_layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? '';

    if ($do === 'create_backup') {
        $fname = 'elegance_salon_' . date('Ymd_His') . '.sql';
        $fpath = $backupDir . '/' . $fname;
        $notes = trim((string)($_POST['notes'] ?? 'Manual admin backup'));

        try {
            $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_COLUMN);
            $fh = fopen($fpath, 'w');
            if (!$fh) {
                throw new RuntimeException('Unable to write backup file in storage/backups.');
            }
            fwrite($fh, "-- Elegance Salon Database Backup\n-- Generated: " . date('c') . "\n-- Database: " . DB_NAME . "\n\nSET FOREIGN_KEY_CHECKS=0;\n\n");

            foreach ($tables as $tbl) {
                $safeTbl = '`' . str_replace('`', '``', $tbl) . '`';
                $createRow = $pdo->query("SHOW CREATE TABLE {$safeTbl}")->fetch(PDO::FETCH_NUM);
                fwrite($fh, "DROP TABLE IF EXISTS {$safeTbl};\n" . ($createRow[1] ?? '') . ";\n\n");

                $rows = $pdo->query("SELECT * FROM {$safeTbl}");
                while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                    $cols = array_map(fn($c) => '`' . str_replace('`', '``', $c) . '`', array_keys($row));
                    $vals = array_map(function ($v) use ($pdo) {
                        return $v === null ? 'NULL' : $pdo->quote((string)$v);
                    }, array_values($row));
                    fwrite($fh, "INSERT INTO {$safeTbl} (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ");\n");
                }
                fwrite($fh, "\n");
            }
            fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
            fclose($fh);

            $size = (int)filesize($fpath);
            $pdo->prepare('INSERT INTO backup_logs (filename, file_size, tables_count, created_by, notes) VALUES (?, ?, ?, ?, ?)')
                ->execute([$fname, $size, count($tables), (int)$_SESSION['user']['id'], substr($notes, 0, 255)]);
            log_activity($pdo, 'backup_created', 'backup', (int)$pdo->lastInsertId(), "Created {$fname} (" . number_format($size / 1024, 1) . " KB)");
            flash("Database backup created: {$fname} (" . number_format($size / 1024, 1) . " KB).");
        } catch (Throwable $e) {
            flash('Backup failed: ' . $e->getMessage(), 'danger');
        }
        redirect_with_tab('backups.php');
    } elseif ($do === 'delete_backup') {
        $bid = (int)($_POST['id'] ?? 0);
        $st = $pdo->prepare('SELECT filename FROM backup_logs WHERE id = ?');
        $st->execute([$bid]);
        if ($fn = $st->fetchColumn()) {
            $base = basename($fn);
            $p = $backupDir . '/' . $base;
            if (is_file($p)) {
                @unlink($p);
            }
            $pdo->prepare('DELETE FROM backup_logs WHERE id = ?')->execute([$bid]);
            log_activity($pdo, 'backup_deleted', 'backup', $bid, "Deleted {$base}");
            flash('Backup removed.');
        }
        redirect_with_tab('backups.php');
    }
}

$backups = $pdo->query(
    'SELECT b.*, u.full_name creator
     FROM backup_logs b
     LEFT JOIN users u ON u.id = b.created_by
     ORDER BY b.created_at DESC, b.id DESC
     LIMIT 30'
)->fetchAll();

$actionFilter = trim((string)($_GET['action_filter'] ?? ''));
$lw = [];
$lp = [];
if ($actionFilter !== '' && preg_match('/^[a-z0-9_]{2,80}$/', $actionFilter)) {
    $lw[] = 'a.action = ?';
    $lp[] = $actionFilter;
}
$lWhere = $lw ? ' WHERE ' . implode(' AND ', $lw) : '';

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$cntSt = $pdo->prepare('SELECT COUNT(*) FROM activity_logs a' . $lWhere);
$cntSt->execute($lp);
$totalLogs = (int)$cntSt->fetchColumn();
$totalPages = max(1, (int)ceil($totalLogs / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$logSt = $pdo->prepare(
    'SELECT a.*, u.full_name actor_name
     FROM activity_logs a
     LEFT JOIN users u ON u.id = a.user_id'
    . $lWhere .
    ' ORDER BY a.created_at DESC, a.id DESC LIMIT ? OFFSET ?'
);
foreach ($lp as $i => $v) {
    $logSt->bindValue($i + 1, $v);
}
$logSt->bindValue(count($lp) + 1, $perPage, PDO::PARAM_INT);
$logSt->bindValue(count($lp) + 2, $offset, PDO::PARAM_INT);
$logSt->execute();
$logs = $logSt->fetchAll();

$actions = $pdo->query('SELECT DISTINCT action FROM activity_logs ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);

a_head('Activity Logs & Backups', ['admin']);
?>
<div class="row g-4">
  <div class="col-lg-5">
    <div class="cardx">
      <h5>Database Backup Management</h5>
      <p class="small text-muted">Create an on-demand SQL snapshot stored securely inside <code>storage/backups/</code>.</p>
      <form method="post" class="row g-2 mb-3">
        <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="do" value="create_backup">
        <div class="col-12">
          <input class="form-control" name="notes" placeholder="Backup note (optional, e.g. Before semester demo)" maxlength="255" <?= pat('text') ?>>
        </div>
        <div class="col-12">
          <button class="btn btn-rose">Create SQL Backup Now</button>
        </div>
      </form>

      <div class="table-responsive">
        <table class="t">
          <tr><th>Backup File</th><th>Size</th><th>Tables</th><th>Actions</th></tr>
          <?php foreach ($backups as $b): ?>
            <tr>
              <td>
                <small><strong><?= e($b['filename']) ?></strong></small><br>
                <small class="text-muted"><?= e($b['created_at']) ?> &middot; <?= e($b['creator'] ?: 'System') ?></small>
                <?php if (!empty($b['notes'])): ?><br><small class="text-muted"><?= e($b['notes']) ?></small><?php endif; ?>
              </td>
              <td><small><?= number_format(((int)$b['file_size']) / 1024, 1) ?> KB</small></td>
              <td><?= (int)$b['tables_count'] ?></td>
              <td class="text-nowrap">
                <a class="btn btn-sm btn-light" href="backups.php?action=download&file=<?= urlencode($b['filename']) ?>" download>Download</a>
                <form method="post" class="d-inline" onsubmit="return confirm('Delete this backup file?')">
                  <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                  <input type="hidden" name="do" value="delete_backup">
                  <input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger">Delete</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$backups): ?>
            <tr><td colspan="4" class="text-muted">No backups created yet.</td></tr>
          <?php endif; ?>
        </table>
      </div>
    </div>
  </div>

  <div class="col-lg-7">
    <div class="cardx">
      <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <h5 class="mb-0">Admin &amp; Staff Activity Logs</h5>
        <form method="get" class="d-flex gap-2">
          <select class="form-select form-select-sm" name="action_filter">
            <option value="">All actions</option>
            <?php foreach ($actions as $act): ?>
              <option value="<?= e($act) ?>" <?= $actionFilter === $act ? 'selected' : '' ?>><?= e($act) ?></option>
            <?php endforeach; ?>
          </select>
          <button class="btn btn-sm btn-rose">Filter</button>
        </form>
      </div>
      <div class="table-responsive">
        <table class="t">
          <tr><th>Time</th><th>User</th><th>Action</th><th>Details</th><th>IP</th></tr>
          <?php foreach ($logs as $l): ?>
            <tr>
              <td><small><?= e($l['created_at']) ?></small></td>
              <td><small><?= e($l['actor_name'] ?: 'Guest') ?><?= $l['user_role'] ? ' (' . e($l['user_role']) . ')' : '' ?></small></td>
              <td><span class="badge bg-light text-dark border"><?= e($l['action']) ?></span></td>
              <td><small><?= e($l['details']) ?></small></td>
              <td><small class="text-muted"><?= e($l['ip_address']) ?></small></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$logs): ?>
            <tr><td colspan="5" class="text-muted">No activity logged yet.</td></tr>
          <?php endif; ?>
        </table>
      </div>
      <?= render_pagination($page, $totalPages) ?>
    </div>
  </div>
</div>
<?php a_foot(); ?>
