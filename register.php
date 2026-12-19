<?php $pageTitle='Register'; require 'includes/header.php'; $errs=[]; $v=$_POST;
if (is_logged_in()) {
  header('Location: ' . dashboard_for($_SESSION['user']['role']));
  exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
  csrf_check();
  $errs=validate($_POST,['name'=>'name','email'=>'email_real','phone'=>'phone','password'=>'password']);
  if(!$errs && ($_POST['password']!==($_POST['password2']??''))) $errs['confirm_password']='Passwords do not match';
  if(!$errs){
    $st=$pdo->prepare('SELECT id FROM users WHERE email=?');
    $st->execute([trim($_POST['email'])]);
    if($st->fetch()) {
      $errs['email']='That email is already registered';
    } else {
      $token = bin2hex(random_bytes(32));
      $tokenHash = hash('sha256', $token);
      $expires = date('Y-m-d H:i:s', time() + 3600);
      $name = trim($_POST['name']);
      $email = trim($_POST['email']);
      $phone = trim($_POST['phone']);

      $pdo->prepare("INSERT INTO users (full_name,email,phone,password_hash,role,verification_token_hash,verification_expires_at,email_verified_at) VALUES (?,?,?,?,'customer',?,?,NULL)")
          ->execute([$name, $email, $phone, password_hash($_POST['password'], PASSWORD_DEFAULT), $tokenHash, $expires]);

      $directLink = null;
      $sent = send_verification_email($email, $name, $token, $directLink);

      $_SESSION['pending_verification'] = [
        'email' => $email,
        'name' => $name,
        'direct_link' => $directLink,
        'sent' => $sent
      ];

      header('Location: verify-email.php?sent=1&email=' . urlencode($email));
      exit;
    }
  }
} ?>
<div class="auth-box">
  <h3>Create your account</h3>
  <?= show_errs($errs) ?>
  <form method="post" id="registerForm">
    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
    <div class="mb-3">
      <label class="form-label small fw-semibold">Full Name</label>
      <input class="form-control" name="name" placeholder="Your full name" value="<?= e($v['name']??'') ?>" required <?= pat('name') ?>>
      <div class="form-text small">2-60 characters (letters, spaces, dots or hyphens)</div>
    </div>
    <div class="mb-3">
      <label class="form-label small fw-semibold">Email Address</label>
      <input class="form-control<?= isset($errs['email']) ? ' is-bad' : '' ?>" type="email" id="regEmail" name="email" placeholder="e.g. name@example.com" maxlength="120" value="<?= e($v['email']??'') ?>" required <?= pat('email_real') ?>>
      <div class="form-text small">Use your real email. A verification link will be sent to it; temporary emails are not accepted.</div>
      <div id="email-msg" class="small mt-1" style="display:none"></div>
    </div>
    <div class="mb-3">
      <label class="form-label small fw-semibold">Phone Number</label>
      <input class="form-control<?= isset($errs['phone']) ? ' is-bad' : '' ?>" type="tel" id="regPhone" name="phone" inputmode="numeric" maxlength="11" minlength="11" autocomplete="tel-national" placeholder="03001234567" value="<?= e($v['phone']??'') ?>" required <?= pat('phone') ?>>
      <div class="form-text small">11-digit Pakistani mobile number only (e.g. 03001234567)</div>
      <div id="phone-msg" class="small mt-1" style="display:none"></div>
    </div>
    <div class="mb-2">
      <label class="form-label small fw-semibold">Password</label>
      <div class="password-wrap position-relative">
        <input class="form-control" type="password" id="regPassword" name="password" placeholder="Create a strong password" required <?= pat('password') ?>>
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
      <label class="form-label small fw-semibold">Confirm Password</label>
      <div class="password-wrap position-relative mb-2">
        <input class="form-control" type="password" id="regPassword2" name="password2" placeholder="Re-enter your password" required>
        <?= pwd_toggle_btn() ?>
      </div>
      <div id="match-msg" class="small" style="display:none"></div>
    </div>

    <button class="btn btn-rose w-100">Create account</button>
  </form>
  <p class="mt-3 mb-0 text-center">Already have an account? <a href="login.php">Log in</a></p>
</div>
<script>window.BLOCKED_EMAIL_DOMAINS = <?= json_encode(blocked_email_domains()) ?>;</script>
<?php require 'includes/footer.php'; ?>
