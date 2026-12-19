<?php
require_once __DIR__ . '/includes/auth.php';

if (is_logged_in()) {
    log_activity($pdo, 'logout', 'user', (int)$_SESSION['user']['id'], 'User logged out');
}
logout_user();
send_no_cache_headers();
redirect_to(BASE_URL . '/login.php?logged_out=1');
