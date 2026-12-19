<?php
$pageTitle = 'Reset Password';
require 'includes/header.php';

$token = trim($_GET['token'] ?? $_POST['token'] ?? '');
$errs = [];
$resetRecord = null;

if ($token !== '') {
    try {
        $tokenHash = hash('sha256', $token);
        $st = $pdo->prepare('SELECT * FROM password_resets WHERE token = ? AND used_at IS NULL AND expires_at > NOW() ORDER BY id DESC LIMIT 1');
        $st->execute([$tokenHash]);
        $resetRecord = $st->fetch();
    } catch (Exception $e) {
        $resetRecord = null;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$resetRecord) {
        $errs['token'] = 'This password reset link is invalid or has expired. Please request a new one.';
    } else {
        $errs = validate($_POST, ['password' => 'password']);
        if (!$errs && ($_POST['password'] !== ($_POST['password2'] ?? ''))) {
            $errs['confirm_password'] = 'Passwords do not match.';
        }
        if (!$errs) {
            $newHash = password_hash($_POST['password'], PASSWORD_DEFAULT);
            $pdo->beginTransaction();
            $claim = $pdo->prepare('UPDATE password_resets SET used_at=NOW() WHERE id=? AND used_at IS NULL AND expires_at > NOW()');
            $claim->execute([(int)$resetRecord['id']]);
            if ($claim->rowCount() !== 1) {
                $pdo->rollBack();
                $errs['token'] = 'This password reset link is invalid or has already been used.';
            } else {
                $pdo->prepare('UPDATE users SET password_hash=? WHERE email=?')->execute([$newHash, $resetRecord['email']]);
                $uSt = $pdo->prepare('SELECT id FROM users WHERE email=? LIMIT 1');
                $uSt->execute([$resetRecord['email']]);
                if ($uidReset = $uSt->fetchColumn()) {
                    invalidate_user_sessions($pdo, (int)$uidReset);
                    log_activity($pdo, 'password_reset', 'user', (int)$uidReset, 'Password reset completed & existing sessions invalidated');
                }
                $pdo->prepare('DELETE FROM password_resets WHERE email=? AND id<>?')->execute([$resetRecord['email'], (int)$resetRecord['id']]);
                $pdo->commit();
                header('Location: login.php?reset=1');
                exit;
            }
        }
    }
}
?>
<div class="auth-box">
  <h3>Create New Password</h3>
  <?php if (!$resetRecord && $_SERVER['REQUEST_METHOD'] !== 'POST'): ?>
    <div class="alert alert-danger">
      This password reset link is invalid, has expired, or has already been used.
    </div>
    <p class="mt-3 text-center"><a href="forgot-password.php" class="btn btn-rose btn-sm">Request a New Link</a></p>
  <?php else: ?>
    <p class="text-muted small mb-3">Resetting password for <b><?= e($resetRecord['email'] ?? '') ?></b>.</p>
    <?= show_errs($errs) ?>
    <form method="post" id="resetForm">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="token" value="<?= e($token) ?>">

      <div class="mb-2">
        <label class="form-label small fw-semibold">New Password</label>
        <div class="password-wrap position-relative">
          <input class="form-control" type="password" id="resetPassword" name="password" placeholder="Enter new password" required <?= pat('password') ?>>
          <?= pwd_toggle_btn() ?>
        </div>
      </div>

      <div class="pwd-rules mb-3" id="pwdRules">
        <div class="fw-semibold mb-1">Password Requirements:</div>
        <ul class="mb-0">
          <li id="rule-len">At least 8 characters</li>
          <li id="rule-upper">At least one uppercase letter (A-Z)</li>
          <li id="rule-lower">At least one lowercase letter (a-z)</li>
          <li id="rule-num">At least one number (0-9)</li>
        </ul>
      </div>

      <div class="mb-3">
        <label class="form-label small fw-semibold">Confirm New Password</label>
        <div class="password-wrap position-relative mb-2">
          <input class="form-control" type="password" id="resetPassword2" name="password2" placeholder="Re-type new password" required>
          <?= pwd_toggle_btn() ?>
        </div>
        <div id="match-msg" class="small" style="display:none"></div>
      </div>

      <button class="btn btn-rose w-100">Update Password</button>
    </form>
  <?php endif; ?>
  <p class="mt-3 mb-0 text-center"><a href="login.php" class="small text-muted">&larr; Back to Log in</a></p>
</div>
<?php require 'includes/footer.php'; ?>
