<?php
require_once __DIR__ . '/includes/auth.php';

$pageTitle = 'Log in';
$errs = [];

if (is_logged_in()) {
    redirect_to(dashboard_for($_SESSION['user']['role']));
}

$notice = (string)($_GET['notice'] ?? '');
if (!empty($_SESSION['auth_notice']) && $notice === '') {
    $notice = (string)$_SESSION['auth_notice'];
}
unset($_SESSION['auth_notice']);

$target = safe_local_path((string)($_POST['target'] ?? $_GET['target'] ?? ''), '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $errs = validate($_POST, ['email' => 'email']);
    $password = (string)($_POST['password'] ?? '');
    if ($password === '') {
        $errs['password'] = 'Password is required';
    } elseif (strlen($password) > 200) {
        $errs['password'] = 'Password is too long';
    }

    if (!$errs) {
        $loginEmail = trim($_POST['email']);
        $ip = client_ip();
        $lockMsg = check_login_rate_limit($pdo, $loginEmail, $ip);
        if ($lockMsg !== null) {
            $errs['login'] = $lockMsg;
        } else {
            $st = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
            $st->execute([$loginEmail]);
            $u = $st->fetch();

            $hash = $u['password_hash'] ?? '$2y$10$abcdefghijklmnopqrstuuJ4v1M3Nq0xk0m0m0m0m0m0m0m0m0m0m';
            $passOk = password_verify($password, $hash) && $u;

            if ($passOk) {
                if ($u['role'] === 'customer' && empty($u['email_verified_at'])) {
                    $verifyResendUrl = 'verify-email.php?sent=1&email=' . urlencode($u['email']);
                    $errs = ['login' => 'Your email is not verified yet. <a href="' . e($verifyResendUrl) . '" class="alert-link text-decoration-underline fw-semibold">Click here to verify or resend the link &rarr;</a>'];
                } else {
                    clear_login_failures($pdo, $loginEmail, $ip);
                    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                            ->execute([password_hash($password, PASSWORD_DEFAULT), (int)$u['id']]);
                    }
                    login_user($u);
                    log_activity($pdo, 'login_success', 'user', (int)$u['id'], 'Logged in as ' . $u['role']);

                    $dest = safe_local_path((string)($_SESSION['redirect_after_login'] ?? ''), '');
                    unset($_SESSION['redirect_after_login']);
                    if ($dest === '') {
                        $dest = $target;
                    }

                    if ($dest === '' || (strpos($dest, '/admin/') !== false && $u['role'] === 'customer')) {
                        $dest = dashboard_for($u['role']);
                    }
                    redirect_to($dest);
                }
            } else {
                record_login_failure($pdo, $loginEmail, $ip);
                log_activity($pdo, 'login_failed', 'user', null, 'Failed login for ' . $loginEmail);
                $errs = ['login' => 'Email or password is incorrect.'];
            }
        }
    }
}

require 'includes/header.php';
?>
<div class="auth-box">
  <h3>Welcome back</h3>
  <p class="text-muted small mb-3">Log in to book appointments and manage your visits.</p>

  <?php if ($notice === 'login_required'): ?>
    <div class="alert alert-info small">Please log in to continue.</div>
  <?php elseif ($notice === 'session_expired'): ?>
    <div class="alert alert-warning small">You were signed out after a period of inactivity. Please log in again.</div>
  <?php elseif ($notice === 'session_invalid'): ?>
    <div class="alert alert-warning small">Your account details changed, so you were signed out for safety. Please log in again.</div>
  <?php endif; ?>

  <?php if (isset($_GET['verified'])): ?>
    <div class="alert alert-success small">Your email address has been verified. You can log in now.</div>
  <?php endif; ?>
  <?php if (isset($_GET['registered'])): ?>
    <div class="alert alert-success small">Account created! Please verify your email to continue.</div>
  <?php endif; ?>
  <?php if (isset($_GET['reset'])): ?>
    <div class="alert alert-success small">Password updated. Please log in with your new password.</div>
  <?php endif; ?>
  <?php if (isset($_GET['logged_out'])): ?>
    <div class="alert alert-info small">You have been logged out successfully.</div>
  <?php endif; ?>

  <?= show_errs($errs) ?>

  <form method="post" id="loginForm" autocomplete="on">
    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
    <input type="hidden" name="target" value="<?= e($target) ?>">

    <div class="mb-3">
      <label class="form-label small fw-semibold" for="loginEmail">Email address</label>
      <input class="form-control" type="email" id="loginEmail" name="email" placeholder="name@example.com" maxlength="120" autocomplete="username" value="<?= e($_POST['email'] ?? '') ?>" required <?= pat('email') ?>>
    </div>
    <div class="mb-2">
      <label class="form-label small fw-semibold" for="loginPassword">Password</label>
      <div class="password-wrap position-relative">
        <input class="form-control" type="password" id="loginPassword" name="password" placeholder="Your password" maxlength="200" autocomplete="current-password" required>
        <?= pwd_toggle_btn() ?>
      </div>
    </div>
    <div class="d-flex justify-content-end mb-3">
      <a href="forgot-password.php" class="small text-muted text-decoration-none">Forgot password?</a>
    </div>
    <button class="btn btn-rose w-100">Log in</button>
  </form>
  <p class="mt-3 mb-0 text-center">New here? <a href="register.php">Create an account</a></p>
</div>

<?php require 'includes/footer.php'; ?>
