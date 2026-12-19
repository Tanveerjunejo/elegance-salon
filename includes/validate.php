<?php

$RULES = [
 'name'     => ['[A-Za-z][A-Za-z .\-]{1,59}', 'Name: 2-60 letters, spaces, dots or hyphens only'],
 'email'    => ['[A-Za-z0-9]+(?:[._%+\-][A-Za-z0-9]+)*@[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?)*\.[A-Za-z]{2,}', 'Enter a valid email address (e.g. name@example.com)'],
 'email_real' => ['[A-Za-z0-9]+(?:[._%+\-][A-Za-z0-9]+)*@[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?)*\.[A-Za-z]{2,}', 'Enter a valid, real email address (e.g. name@gmail.com). Temporary emails are not allowed'],
 'phone'    => ['03[0-9]{9}', 'Phone number must be exactly 11 digits starting with 03 (e.g. 03001234567)'],

 'contact_phone' => ['(?:\+92[ \-]?3[0-9]{2}[ \-]?[0-9]{7}|03[0-9]{2}[ \-]?[0-9]{7}|0[2-9][0-9]{1,2}[ \-]?[0-9]{6,8})', 'Enter a valid number, e.g. 03001234567, +92 300 1234567 or 021-12345678'],
 'password' => ['(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9]).{8,64}', 'Password: 8-64 characters with at least one uppercase letter, one lowercase letter, and one number'],

 'title'    => ['[A-Za-z0-9][A-Za-z0-9 .,&\(\)\/\-]{1,99}', 'Use 2-100 characters: letters, numbers and . , & ( ) / -'],
 'address'  => ['[A-Za-z0-9 .,#\/\-]{5,150}', 'Address: 5-150 characters (letters, numbers and . , # / -)'],
 'text'     => ['[^<>]{1,500}', 'Up to 500 characters; < and > are not allowed'],
 'message'  => ['[^<>]{10,1000}', 'Message must be 10-1000 characters; < and > are not allowed'],
 'longtext' => ['[^<>]{10,5000}', 'Between 10 and 5000 characters; < and > are not allowed'],
 'price'    => ['[0-9]{1,7}(?:\.[0-9]{1,2})?', 'Enter an amount like 1500 or 1500.50'],
 'int'      => ['[0-9]{1,6}', 'Enter a whole number'],
 'qty'      => ['[1-9][0-9]{0,3}', 'Enter a quantity from 1 to 9999'],
 'minutes'  => ['[1-9][0-9]{0,2}', 'Enter minutes from 1 to 999'],
 'percent'  => ['(?:100(?:\.0{1,2})?|[0-9]{1,2}(?:\.[0-9]{1,2})?)', 'Enter a percentage from 0 to 100'],
 'date'     => ['[0-9]{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01])', 'Use date format YYYY-MM-DD'],
 'time'     => ['(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?', 'Use time format HH:MM (24 hour)'],
 'txref'    => ['[A-Za-z0-9][A-Za-z0-9_\-]{5,39}', 'Transaction / IBFT reference: 6-40 letters, numbers, - or _'],
 'url'      => ['https?:\/\/[A-Za-z0-9.\-]+(?::[0-9]{2,5})?(?:\/[^\s<>"\']*)?', 'Enter a full web address starting with http:// or https://'],
 'image'    => ['[A-Za-z0-9_\-]+\.(?:jpg|jpeg|png|webp)', 'Image must be jpg, png or webp with a simple file name'],
];
require_once __DIR__ . '/email_check.php';
function pat($k){ global $RULES; return 'pattern="'.htmlspecialchars($RULES[$k][0],ENT_QUOTES).'" title="'.htmlspecialchars($RULES[$k][1],ENT_QUOTES).'"'; }

function pat_ta($k){ global $RULES; return 'data-pattern="'.htmlspecialchars($RULES[$k][0],ENT_QUOTES).'" data-msg="'.htmlspecialchars($RULES[$k][1],ENT_QUOTES).'"'; }
function rx_ok($k,$v){
  global $RULES;
  $v = (string)$v;
  if (!preg_match('~^(?:'.$RULES[$k][0].')$~u', $v)) return false;
  if ($k === 'email' || $k === 'email_real') {
    if (strlen($v) > 120 || filter_var($v, FILTER_VALIDATE_EMAIL) === false) return false;
    $at = strpos($v, '@');
    if ($at === false || $at > 64) return false;
  }
  if ($k === 'email_real' && email_real_problem($v) !== '') return false;
  if ($k === 'date') {
    [$yy, $mm, $dd] = array_map('intval', explode('-', $v));
    if (!checkdate($mm, $dd, $yy)) return false;
  }
  if ($k === 'url' && strlen($v) > 255) return false;
  return true;
}

function validate(array $data, array $map): array {
  global $RULES; $errs = [];
  foreach ($map as $f => $rule) {
    $opt = $rule[0] === '?'; $rule = ltrim($rule, '?'); $v = trim((string)($data[$f] ?? ''));
    if ($v === '') { if (!$opt) $errs[$f] = 'Required'; continue; }
    if (!rx_ok($rule, $v)) {
      $errs[$f] = $RULES[$rule][1];
      if ($rule === 'email_real' && preg_match('~^'.$RULES['email'][0].'$~u', $v)) { $why = email_real_problem($v); if ($why !== '') $errs[$f] = $why; }
    }
  }
  return $errs;
}
function show_errs(array $e){
  if(!$e) return '';
  $h='<div class="alert alert-danger"><ul class="mb-0">';
  foreach($e as $f=>$m) {
    $val = (is_string($m) && strpos($m, '<') !== false && strpos($m, '>') !== false) ? $m : e($m);
    $h.='<li><b>'.e(ucwords(str_replace('_',' ',$f))).':</b> '.$val.'</li>';
  }
  return $h.'</ul></div>';
}
function save_image($key, &$err){
  $err = null;
  if (empty($_FILES[$key]['name']) || ($_FILES[$key]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
  if (($_FILES[$key]['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) { $err = 'Image upload failed'; return null; }
  $tmp = $_FILES[$key]['tmp_name'] ?? '';
  if ($tmp === '' || !is_uploaded_file($tmp)) { $err = 'Invalid upload'; return null; }
  $n = preg_replace('~[^A-Za-z0-9_.\-]~','_',basename($_FILES[$key]['name']));
  if (!rx_ok('image',$n)) { $err='Image must be jpg, png or webp with a simple file name'; return null; }
  if (($_FILES[$key]['size'] ?? 0) > 3*1024*1024 || !@getimagesize($tmp)) { $err='Image must be a real picture under 3 MB'; return null; }
  if (function_exists('finfo_open')) {
    $fi = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $fi ? finfo_file($fi, $tmp) : '';
    if ($fi) finfo_close($fi);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
      $err = 'Uploaded file MIME type must be JPEG, PNG, or WebP';
      return null;
    }
  }
  $uploadDir = __DIR__.'/../assets/img/uploads/';
  if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);
  $n = time().'_'.bin2hex(random_bytes(3)).'_'.$n;
  if (!move_uploaded_file($tmp, $uploadDir.$n)) { $err = 'Could not store uploaded image'; return null; }
  return 'uploads/'.$n;
}

function app_url($path = '') {
  $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
  $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
  $base = defined('BASE_URL') ? BASE_URL : '/elegance-salon';
  return rtrim($protocol . '://' . $host . $base, '/') . '/' . ltrim($path, '/');
}

require_once __DIR__ . '/mailer.php';

function send_verification_email($email, $name, $token, &$directLink = null) {
  $directLink = app_url('verify-email.php?token=' . urlencode($token));
  $html = email_template(
    'Verify Your Email',
    'Welcome, ' . $name . '!',
    'Thank you for creating an account with <strong>' . htmlspecialchars(SITE_NAME, ENT_QUOTES, 'UTF-8') . '</strong>. Please confirm your email address to activate your account. This link is valid for 1 hour.',
    'Verify Email Address',
    $directLink,
    'If you did not register for an account at ' . htmlspecialchars(SITE_NAME, ENT_QUOTES, 'UTF-8') . ', you can safely ignore this email.'
  );
  return notify($email, 'Verify Your Email Address - ' . SITE_NAME, $html, true);
}

function send_password_reset_email($email, $name, $token, &$directLink = null) {
  $directLink = app_url('reset-password.php?token=' . urlencode($token));
  $html = email_template(
    'Reset Your Password',
    'Hello, ' . $name . '!',
    'We received a request to reset the password of your <strong>' . htmlspecialchars(SITE_NAME, ENT_QUOTES, 'UTF-8') . '</strong> account. Click the button below to choose a new password. This link expires in 1 hour and can be used only once.',
    'Reset Password',
    $directLink,
    'If you did not request a password reset, you can safely ignore this email. Your password will not change.'
  );
  return notify($email, 'Reset Your Password - ' . SITE_NAME, $html, true);
}
