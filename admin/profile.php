<?php
require '../includes/admin_layout.php';
require_role(['admin', 'receptionist', 'stylist']);

$uid = (int)$_SESSION['user']['id'];
$role = $_SESSION['user']['role'];
$errs = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? '';

    if ($do === 'update_profile') {
        $errs = validate($_POST, [
            'full_name' => 'name',
            'phone' => 'phone',
            'address' => '?address',
        ]);
        if (!$errs) {
            $newName = trim($_POST['full_name']);
            $newPhone = trim($_POST['phone']);
            $newAddr = trim((string)($_POST['address'] ?? '')) ?: null;
            $pdo->prepare('UPDATE users SET full_name = ?, phone = ?, address = ? WHERE id = ?')
                ->execute([$newName, $newPhone, $newAddr, $uid]);
            $_SESSION['user']['name'] = $newName;
            log_activity($pdo, 'profile_updated', 'user', $uid, 'Updated profile details');
            flash('Profile updated successfully.');
            redirect_with_tab('profile.php');
        }
    } elseif ($do === 'change_password') {
        $cur = (string)($_POST['current_password'] ?? '');
        $new = (string)($_POST['new_password'] ?? '');
        $cfm = (string)($_POST['confirm_password'] ?? '');

        $uSt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $uSt->execute([$uid]);
        $hash = (string)$uSt->fetchColumn();

        if ($cur === '' || !password_verify($cur, $hash)) {
            $errs['current_password'] = 'Current password is incorrect.';
        } elseif (!rx_ok('password', $new)) {
            $errs['new_password'] = $GLOBALS['RULES']['password'][1];
        } elseif ($new !== $cfm) {
            $errs['confirm_password'] = 'New passwords do not match.';
        }

        if (!$errs) {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), $uid]);
            invalidate_user_sessions($pdo, $uid, true);
            log_activity($pdo, 'password_changed', 'user', $uid, 'User changed password (other sessions invalidated)');
            flash('Password updated successfully. All other active sessions have been signed out.');
            redirect_with_tab('profile.php');
        }
    }
}

$uSt = $pdo->prepare('SELECT id, full_name, email, phone, address, role, created_at FROM users WHERE id = ?');
$uSt->execute([$uid]);
$u = $uSt->fetch();

a_head('My Profile & Password', ['admin', 'receptionist', 'stylist']);
echo show_errs($errs);
?>
<div class="row g-4">
  <div class="col-lg-6">
    <div class="cardx">
      <h5>Account Profile</h5>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="do" value="update_profile">
        <div class="mb-2">
          <label class="form-label">Role</label>
          <input class="form-control" value="<?= e(ucfirst($u['role'] ?? $role)) ?>" disabled>
        </div>
        <div class="mb-2">
          <label class="form-label">Email Address</label>
          <input class="form-control" value="<?= e($u['email'] ?? '') ?>" disabled>
        </div>
        <div class="mb-2">
          <label class="form-label">Full Name</label>
          <input class="form-control" name="full_name" value="<?= e($_POST['full_name'] ?? ($u['full_name'] ?? '')) ?>" required <?= pat('name') ?>>
        </div>
        <div class="mb-2">
          <label class="form-label">Phone</label>
          <input class="form-control" type="tel" name="phone" value="<?= e($_POST['phone'] ?? ($u['phone'] ?? '')) ?>" required <?= pat('phone') ?>>
        </div>
        <div class="mb-3">
          <label class="form-label">Address (optional)</label>
          <input class="form-control" name="address" value="<?= e($_POST['address'] ?? ($u['address'] ?? '')) ?>" <?= pat('address') ?>>
        </div>
        <button class="btn btn-rose">Save Profile</button>
      </form>
    </div>
  </div>

  <div class="col-lg-6">
    <div class="cardx">
      <h5>Change Password</h5>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="do" value="change_password">
        <div class="mb-2">
          <label class="form-label">Current Password</label>
          <div class="password-wrap position-relative">
            <input class="form-control" type="password" name="current_password" required>
            <?= pwd_toggle_btn() ?>
          </div>
        </div>
        <div class="mb-2">
          <label class="form-label">New Password</label>
          <div class="password-wrap position-relative">
            <input class="form-control" type="password" name="new_password" required <?= pat('password') ?>>
            <?= pwd_toggle_btn() ?>
          </div>
          <div class="form-text">8–64 chars with uppercase, lowercase, and a number.</div>
        </div>
        <div class="mb-3">
          <label class="form-label">Confirm New Password</label>
          <div class="password-wrap position-relative">
            <input class="form-control" type="password" name="confirm_password" required>
            <?= pwd_toggle_btn() ?>
          </div>
        </div>
        <button class="btn btn-rose">Update Password</button>
      </form>
    </div>
  </div>
</div>
<?php a_foot(); ?>
