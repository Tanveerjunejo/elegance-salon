<?php
require '../includes/admin_layout.php';
require_role(['admin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    $do = $_POST['do'] ?? 'delete';

    if (in_array($do, ['approve', 'reject', 'pending'], true)) {
        $newStatus = $do === 'approve' ? 'approved' : ($do === 'reject' ? 'rejected' : 'pending');
        $pdo->prepare('UPDATE feedback SET status = ? WHERE id = ?')->execute([$newStatus, $id]);
        log_activity($pdo, 'feedback_moderate', 'feedback', $id, "Marked feedback #{$id} as {$newStatus}");
        flash("Feedback #{$id} marked {$newStatus}.");
    } else {
        $pdo->prepare('DELETE FROM feedback WHERE id = ?')->execute([$id]);
        log_activity($pdo, 'feedback_delete', 'feedback', $id, "Deleted feedback #{$id}");
        flash('Deleted.');
    }
    redirect_with_tab('feedback.php');
}

$statusFilter = $_GET['status'] ?? '';
$typeFilter = $_GET['type'] ?? '';
$w = [];
$p = [];
if (in_array($statusFilter, ['pending', 'approved', 'rejected'], true)) {
    $w[] = 'status = ?';
    $p[] = $statusFilter;
}
if (in_array($typeFilter, ['feedback', 'contact'], true)) {
    $w[] = 'type = ?';
    $p[] = $typeFilter;
}
$whereSql = $w ? ' WHERE ' . implode(' AND ', $w) : '';

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$cntSt = $pdo->prepare('SELECT COUNT(*) FROM feedback' . $whereSql);
$cntSt->execute($p);
$totalRows = (int)$cntSt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$st = $pdo->prepare('SELECT * FROM feedback' . $whereSql . ' ORDER BY FIELD(status,"pending","approved","rejected"), created_at DESC LIMIT ? OFFSET ?');
foreach ($p as $i => $v) {
    $st->bindValue($i + 1, $v);
}
$st->bindValue(count($p) + 1, $perPage, PDO::PARAM_INT);
$st->bindValue(count($p) + 2, $offset, PDO::PARAM_INT);
$st->execute();
$rows = $st->fetchAll();

$news = (int)$pdo->query('SELECT COUNT(*) FROM newsletter')->fetchColumn();
$pendingCnt = (int)$pdo->query("SELECT COUNT(*) FROM feedback WHERE status = 'pending'")->fetchColumn();

a_head('Feedback & Messages', ['admin']);
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <p class="small mb-0">
    Newsletter subscribers: <b><?= $news ?></b> &middot;
    Pending moderation: <b class="text-danger"><?= $pendingCnt ?></b>
  </p>
  <form method="get" class="d-flex gap-2 flex-wrap">
    <select class="form-select form-select-sm" name="type" style="width:auto">
      <option value="">All types</option>
      <option value="feedback" <?= $typeFilter === 'feedback' ? 'selected' : '' ?>>Reviews (Feedback)</option>
      <option value="contact" <?= $typeFilter === 'contact' ? 'selected' : '' ?>>Contact Messages</option>
    </select>
    <select class="form-select form-select-sm" name="status" style="width:auto">
      <option value="">All statuses</option>
      <?php foreach (['pending', 'approved', 'rejected'] as $stOpt): ?>
        <option value="<?= $stOpt ?>" <?= $statusFilter === $stOpt ? 'selected' : '' ?>><?= ucfirst($stOpt) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-sm btn-rose">Filter</button>
  </form>
</div>

<div class="cardx">
  <div class="table-responsive">
    <table class="t">
      <tr><th>Date</th><th>Type</th><th>Sender</th><th>Rating</th><th>Message</th><th>Status</th><th>Actions</th></tr>
      <?php foreach ($rows as $r):
          $sBadge = match ($r['status'] ?? 'pending') {
              'approved' => 'success',
              'rejected' => 'secondary',
              default => 'warning text-dark',
          };
      ?>
        <tr>
          <td><small><?= e($r['created_at']) ?></small></td>
          <td><span class="badge bg-light text-dark border text-capitalize"><?= e($r['type'] ?? 'feedback') ?></span></td>
          <td>
            <?= e($r['name']) ?>
            <?php if (!empty($r['email'])): ?><br><small class="text-muted"><?= e($r['email']) ?></small><?php endif; ?>
          </td>
          <td><?= $r['rating'] ? '<span style="color:var(--rose)">' . str_repeat('★', (int)$r['rating']) . '</span>' : '-' ?></td>
          <td><small><?= nl2br(e($r['message'])) ?></small></td>
          <td><span class="badge bg-<?= $sBadge ?> text-capitalize"><?= e($r['status'] ?? 'pending') ?></span></td>
          <td class="text-nowrap">
            <?php if (($r['status'] ?? 'pending') !== 'approved'): ?>
              <form method="post" class="d-inline">
                <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <input type="hidden" name="do" value="approve">
                <button class="btn btn-sm btn-success">Approve</button>
              </form>
            <?php endif; ?>
            <?php if (($r['status'] ?? 'pending') !== 'rejected'): ?>
              <form method="post" class="d-inline">
                <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <input type="hidden" name="do" value="reject">
                <button class="btn btn-sm btn-outline-secondary">Reject</button>
              </form>
            <?php endif; ?>
            <form method="post" class="d-inline" onsubmit="return confirm('Delete this entry?')">
              <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <input type="hidden" name="do" value="delete">
              <button class="btn btn-sm btn-outline-danger">Delete</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="7" class="text-muted">No feedback or messages found.</td></tr><?php endif; ?>
    </table>
  </div>
  <?= render_pagination($page, $totalPages) ?>
</div>
<?php a_foot(); ?>
