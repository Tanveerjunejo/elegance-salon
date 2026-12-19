<?php
$pageTitle = 'Verify Email';
require 'includes/header.php';

$action = $_GET['action'] ?? '';
$token = $_GET['token'] ?? '';
$emailParam = trim($_GET['email'] ?? '');
$isSent = isset($_GET['sent']);
$isVerified = false;
$isInvalid = false;
$resendMsg = '';
$resendErr = '';
$pending = $_SESSION['pending_verification'] ?? null;
$directLink = null;

if (!empty($token)) {
    $tokenHash = hash('sha256', $token);
    $st = $pdo->prepare('SELECT id, full_name, email, email_verified_at FROM users WHERE verification_token_hash = ? AND verification_expires_at > NOW() LIMIT 1');
    $st->execute([$tokenHash]);
    $u = $st->fetch();

    if ($u) {
        $pdo->prepare('UPDATE users SET email_verified_at = NOW(), verification_token = NULL, verification_token_hash = NULL, verification_expires_at = NULL WHERE id = ?')->execute([$u['id']]);
        $isVerified = true;
        $verifiedUser = $u;
        unset($_SESSION['pending_verification']);
    } else {
        $isInvalid = true;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['resend_email'])) {
    csrf_check();
    $resendEmail = trim($_POST['resend_email']);
    if (!rx_ok('email', $resendEmail)) {
        $resendErr = 'Please enter a valid email address.';
    } else {
        $st = $pdo->prepare('SELECT id, full_name, email, email_verified_at FROM users WHERE email = ? LIMIT 1');
        $st->execute([$resendEmail]);
        $u = $st->fetch();

        if ($u) {
            if (!empty($u['email_verified_at'])) {
                $resendMsg = 'Your email address is already verified! You can log in directly.';
            } else {
                $lockMsg = check_auth_request_limit($pdo, 'email_verify', strtolower($resendEmail), client_ip());
                if ($lockMsg !== null) {
                    $resendErr = $lockMsg;
                    $emailParam = '';
                } else {
                $newToken = bin2hex(random_bytes(32));
                $newHash = hash('sha256', $newToken);
                $expires = date('Y-m-d H:i:s', time() + 3600);
                $pdo->prepare('UPDATE users SET verification_token=NULL, verification_token_hash=?, verification_expires_at=? WHERE id=?')
                    ->execute([$newHash, $expires, $u['id']]);
                record_auth_request($pdo, 'email_verify', $resendEmail, client_ip());
                $dLink = null;
                $sent = send_verification_email($u['email'], $u['full_name'], $newToken, $dLink);
                $directLink = $dLink;
                $_SESSION['pending_verification'] = [
                    'email' => $u['email'],
                    'name' => $u['full_name'],
                    'direct_link' => $dLink,
                    'sent' => $sent
                ];
                if ($sent) {
                    $resendMsg = 'A fresh verification email has been sent to ' . htmlspecialchars($u['email'], ENT_QUOTES, 'UTF-8') . '. Please check your inbox.';
                } else {
                    $resendErr = 'We could not send the verification email right now. Please try again in a few minutes or contact the salon.';
                }
                $emailParam = $u['email'];
                $isSent = true;
                }
            }
        } else {
            $resendMsg = 'If that email is registered and not yet verified, a new verification link has been sent.';
        }
    }
}

if ($pending && (!empty($pending['email']) && (empty($emailParam) || $pending['email'] === $emailParam))) {
    $directLink = $pending['direct_link'] ?? null;
}
?>

<div class="auth-box text-center" style="max-width: 520px;">
  <?php if ($isVerified): ?>
    <div class="mb-4">
      <div style="width: 72px; height: 72px; margin: 0 auto; background: #eaf7ed; color: #2e7d32; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 36px; border: 2px solid #c8e6c9;">
        &#10003;
      </div>
    </div>
    <h3 class="mb-2">Email Verified Successfully!</h3>
    <p class="text-muted mb-4">
      Thank you, <b><?= e($verifiedUser['full_name']) ?></b>! Your email (<?= e($verifiedUser['email']) ?>) has been verified. Your account is now fully active.
    </p>
    <a href="login.php?verified=1" class="btn btn-rose w-100 py-2">Continue to Log In &rarr;</a>

  <?php elseif ($isInvalid): ?>
    <div class="mb-3">
      <div style="width: 72px; height: 72px; margin: 0 auto; background: #fdf2f2; color: #c62828; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 32px; border: 2px solid #ffcdd2;">
        &#10005;
      </div>
    </div>
    <h3 class="mb-2">Invalid or Expired Link</h3>
    <p class="text-muted small mb-4">
      This verification link is invalid or has already been used. If you have not verified your account yet, request a new link below.
    </p>

    <form method="post" class="text-start mt-3">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <label class="form-label small fw-semibold">Enter your registered email address</label>
      <div class="input-group mb-3">
        <input class="form-control" type="email" name="resend_email" placeholder="name@example.com" value="<?= e($emailParam) ?>" required <?= pat('email') ?>>
        <button class="btn btn-rose">Resend Link</button>
      </div>
    </form>
    <p class="mt-3 mb-0 small text-center"><a href="login.php">&larr; Return to Log In</a></p>

  <?php else: ?>
    <div class="mb-3">
      <div style="width: 72px; height: 72px; margin: 0 auto; background: #fdf6f7; color: #b76e79; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 32px; border: 2px solid #ebd9d4;">
        <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path>
          <polyline points="22,6 12,13 2,6"></polyline>
        </svg>
      </div>
    </div>

    <h3 class="mb-2">Verify your email address</h3>

    <?php if ($resendMsg): ?>
      <div class="alert alert-success text-start small mb-3"><?= e($resendMsg) ?></div>
    <?php elseif ($resendErr): ?>
      <div class="alert alert-danger text-start small mb-3"><?= e($resendErr) ?></div>
    <?php elseif (mail_is_configured() && !empty($pending) && array_key_exists('sent', $pending) && !$pending['sent']): ?>
      <div class="alert alert-danger text-start small mb-3">We could not send the verification email right now. Please try the resend option below in a few minutes.</div>
    <?php endif; ?>

    <p class="text-muted small mb-3">
      <?= mail_is_configured() ? 'We sent a verification link to:' : 'Account created for:' ?>
      <br>
      <strong class="text-dark fs-6"><?= e($emailParam ?: ($pending['email'] ?? 'your email address')) ?></strong>
    </p>
    <p class="text-muted small mb-4">
      <?= mail_is_configured() ? 'Please check your inbox (and Spam/Junk folder) and click the link to activate your account.' : 'Email sending is not set up on this server yet, so no email was sent.' ?>
    </p>

    <?php if ($directLink && !mail_is_configured() && is_local_request()): ?>
      <div class="alert alert-warning text-start small mb-4" style="background: #fffdf5; border-color: #fce7aa;">
        <div class="fw-semibold text-dark mb-1">
          💡 Local Development Notice (No SMTP Server Configured)
        </div>
        <div class="text-muted mb-2">
          SMTP is not set up in <code>.env</code> yet, so emails are only written to <code>storage/mail.log</code>. For quick local testing you can use the button below (shown on this computer only):
        </div>
        <a href="<?= e($directLink) ?>" class="btn btn-sm btn-outline-dark fw-semibold w-100">
          Verify Account Now (Local Direct Link) &rarr;
        </a>
      </div>
    <?php endif; ?>

    <div class="card p-3 bg-light border-0 text-start rounded-3 mb-3">
      <div class="small fw-semibold mb-2">Didn't receive the email?</div>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
        <div class="input-group">
          <input class="form-control form-control-sm" type="email" name="resend_email" placeholder="Your email address" value="<?= e($emailParam ?: ($pending['email'] ?? '')) ?>" required <?= pat('email') ?>>
          <button class="btn btn-sm btn-rose">Resend Email</button>
        </div>
      </form>
    </div>

    <p class="mb-0 small text-center">
      Already verified? <a href="login.php">Log in to your account</a>
    </p>
  <?php endif; ?>
</div>

<?php require 'includes/footer.php'; ?>
