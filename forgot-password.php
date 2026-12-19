<?php
$pageTitle = 'Forgot Password';
require 'includes/header.php';
$errs = [];
$success = false;
$devResetUrl = '';

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS password_resets (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(120) NOT NULL,
        token VARCHAR(100) NOT NULL,
        expires_at DATETIME NOT NULL,
        used_at DATETIME NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_token (token),
        INDEX idx_email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Exception $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $errs = validate($_POST, ['email' => 'email']);
    if (!$errs) {
        $email = trim($_POST['email']);
        $lockMsg = check_auth_request_limit($pdo, 'password_reset', strtolower($email), client_ip());
        if ($lockMsg !== null) {
            $success = true;
            $errs = [];
        } else {
        record_auth_request($pdo, 'password_reset', $email, client_ip());
        $st = $pdo->prepare('SELECT id, full_name, email FROM users WHERE email=?');
        $st->execute([$email]);
        $u = $st->fetch();

        if ($u) {
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $expires = date('Y-m-d H:i:s', time() + 3600);

            $pdo->prepare('DELETE FROM password_resets WHERE email=?')->execute([$u['email']]);

            $pdo->prepare('INSERT INTO password_resets (email, token, expires_at) VALUES (?, ?, ?)')
                ->execute([$u['email'], $tokenHash, $expires]);

            $directLink = null;
            $sent = send_password_reset_email($u['email'], $u['full_name'], $token, $directLink);

            if (!$sent && !mail_is_configured() && is_local_request()) {
                $devResetUrl = $directLink;
            }
            $success = true;
        } else {
            $success = true;
        }
        }
    }
}
?>
<div class="auth-box">
  <h3>Forgot Password</h3>
  <p class="text-muted small mb-4">Enter your registered email address to receive a secure link to reset your password.</p>

  <?php if ($success): ?>
    <div class="alert alert-success">
      If an account exists for that email address, a password reset link has been sent.
    </div>
    <?php if ($devResetUrl): ?>
      <div class="alert alert-warning small">
        <strong>Direct Reset Link (Local Testing):</strong><br>
        <span class="text-muted">SMTP is not set up in <code>.env</code> yet, so no email was sent:</span><br>
        <a href="<?= e($devResetUrl) ?>" class="alert-link fw-semibold text-break mt-1 d-inline-block">Click here to reset your password &rarr;</a>
      </div>
    <?php endif; ?>
    <p class="mt-4 mb-0 text-center"><a href="login.php" class="btn btn-rose btn-sm">Return to Log in</a></p>
  <?php else: ?>
    <?= show_errs($errs) ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <div class="mb-3">
        <label class="form-label small fw-semibold">Email Address</label>
        <input class="form-control" type="email" name="email" placeholder="e.g. name@example.com" value="<?= e($_POST['email'] ?? '') ?>" required <?= pat('email') ?>>
      </div>
      <button class="btn btn-rose w-100">Send Reset Link</button>
    </form>
    <p class="mt-3 mb-0 text-center"><a href="login.php" class="small text-muted">&larr; Back to Log in</a></p>
  <?php endif; ?>
</div>
<?php require 'includes/footer.php'; ?>
