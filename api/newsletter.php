<?php
require_once __DIR__ . '/../includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect_to(BASE_URL . '/index.php');
}

csrf_check();

$return = (string)($_POST['return'] ?? 'index.php');
if (!preg_match('~^[a-z0-9\-]{1,40}\.php$~', $return)) {
    $return = 'index.php';
}

$status = 'invalid';
$email = trim((string)($_POST['email'] ?? ''));

if (trim((string)($_POST['website'] ?? '')) !== '') {
    $status = 'ok';
} elseif (rx_ok('email', $email)) {
    $last = (int)($_SESSION['last_newsletter_ts'] ?? 0);
    if (time() - $last < 5) {
        $status = 'slow';
    } else {
        $ins = $pdo->prepare('INSERT IGNORE INTO newsletter (email) VALUES (?)');
        $ins->execute([$email]);
        $status = $ins->rowCount() > 0 ? 'ok' : 'exists';
        $_SESSION['last_newsletter_ts'] = time();
    }
}

redirect_to(BASE_URL . '/' . $return . '?nl=' . $status . '#newsletter');
