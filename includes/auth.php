<?php
require_once __DIR__ . '/db.php';

function e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function csrf_token(){ return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }
function csrf_check(){
    $sent = (string)($_POST['csrf'] ?? '');
    if ($sent === '' || !hash_equals((string)($_SESSION['csrf'] ?? ''), $sent)) {
        http_response_code(419);
        if (ob_get_level() > 0) { ob_clean(); }
        $back = e($_SERVER['HTTP_REFERER'] ?? (BASE_URL . '/index.php'));
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
           . '<title>Page expired</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"></head>'
           . '<body class="d-flex align-items-center justify-content-center" style="min-height:100vh;background:#faf6f5;font-family:system-ui,sans-serif">'
           . '<div class="text-center p-4 bg-white rounded-4 shadow-sm" style="max-width:420px;width:92%">'
           . '<h4 style="color:#8C5663">This page has expired</h4>'
           . '<p class="text-muted small">Your session timed out or the form was sent twice. Please go back, refresh the page and try again.</p>'
           . '<a class="btn btn-sm text-white" style="background:#C58B91" href="' . $back . '">&larr; Go back</a></div></body></html>';
        exit;
    }
}

function price_fmt($n){
    $f = round((float)$n, 2);
    return 'Rs ' . (abs($f - round($f)) > 0.001 ? number_format($f, 2) : number_format($f, 0));
}

if (!function_exists('flash')) {
    function flash($m, $type = 'success'){
        $_SESSION['flash'] = $m;
        $_SESSION['flash_type'] = $type;
    }
}

function render_pagination(int $page, int $totalPages, array $extraParams = []): string {
    if ($totalPages <= 1) return '';
    $params = $_GET;
    unset($params['page']);
    $params = array_merge($params, $extraParams);
    $buildUrl = function(int $p) use ($params): string {
        $q = array_merge($params, ['page' => $p]);
        return '?' . http_build_query($q);
    };
    $html = '<nav aria-label="Page navigation" class="mt-3"><ul class="pagination pagination-sm justify-content-end mb-0 flex-wrap">';
    $prevDis = $page <= 1 ? ' disabled' : '';
    $html .= '<li class="page-item'.$prevDis.'"><a class="page-link" href="'.e($buildUrl(max(1, $page - 1))).'">&laquo; Prev</a></li>';
    $start = max(1, $page - 2);
    $end = min($totalPages, $page + 2);
    if ($start > 1) {
        $html .= '<li class="page-item"><a class="page-link" href="'.e($buildUrl(1)).'">1</a></li>';
        if ($start > 2) $html .= '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
    }
    for ($i = $start; $i <= $end; $i++) {
        $active = $i === $page ? ' active' : '';
        $html .= '<li class="page-item'.$active.'"><a class="page-link" href="'.e($buildUrl($i)).'">'.$i.'</a></li>';
    }
    if ($end < $totalPages) {
        if ($end < $totalPages - 1) $html .= '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
        $html .= '<li class="page-item"><a class="page-link" href="'.e($buildUrl($totalPages)).'">'.$totalPages.'</a></li>';
    }
    $nextDis = $page >= $totalPages ? ' disabled' : '';
    $html .= '<li class="page-item'.$nextDis.'"><a class="page-link" href="'.e($buildUrl(min($totalPages, $page + 1))).'">Next &raquo;</a></li>';
    $html .= '</ul></nav>';
    return $html;
}

function img($file, $alt = '', $cls = '') {
    return '<span class="ph '.e($cls).'"><img src="'.BASE_URL.'/assets/img/'.e($file).'" alt="'.e($alt).'" loading="lazy" onerror="this.remove()"></span>';
}

require_once __DIR__ . '/validate.php';

function pwd_toggle_btn(){
    return '<button type="button" class="btn-toggle-pwd" onclick="togglePwd(this)" aria-label="Show password" aria-pressed="false">'
        . '<svg class="eye-open" xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>'
        . '<svg class="eye-closed d-none" xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l18 18"/></svg>'
        . '</button>';
}

function dashboard_for($role){
    return match($role) {
        'customer' => BASE_URL . '/dashboard.php',
        'stylist' => BASE_URL . '/admin/stylist.php',
        'admin', 'receptionist' => BASE_URL . '/admin/index.php',
        default => BASE_URL . '/index.php'
    };
}

function client_ip(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

function is_local_request(): bool {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return in_array($ip, ['127.0.0.1', '::1'], true);
}

function redirect_to(string $url): void {
    header('Location: ' . $url);
    exit;
}

function redirect_with_tab(string $url): void {
    redirect_to($url);
}

function safe_local_path(?string $url, string $fallback): string {
    $url = trim((string)$url);
    if ($url === '' || $url[0] !== '/' || strpos($url, '//') === 0 || strpos($url, '\\') !== false
        || preg_match('/[\x00-\x1F\x7F]/', $url) || strpos($url, '://') !== false) {
        return $fallback;
    }
    if (BASE_URL !== '' && strpos($url, BASE_URL . '/') !== 0) {
        return $fallback;
    }
    foreach (['login.php', 'register.php', 'logout.php', 'verify-email.php', 'reset-password.php', 'forgot-password.php'] as $blocked) {
        if (strpos($url, $blocked) !== false) {
            return $fallback;
        }
    }
    return $url;
}

function check_login_rate_limit(PDO $pdo, string $email, string $ip): ?string {
    $emailKey = strtolower(trim($email));
    try {
        $st = $pdo->prepare('SELECT attempts, first_attempt_at, locked_until FROM login_attempts WHERE email = ? AND ip_address = ? LIMIT 1');
        $st->execute([$emailKey, $ip]);
        $row = $st->fetch();
        if ($row && !empty($row['locked_until'])) {
            $rem = strtotime($row['locked_until']) - time();
            if ($rem > 0) {
                $mins = max(1, (int)ceil($rem / 60));
                return "Too many failed login attempts. Please try again in {$mins} minute(s).";
            }
        }
    } catch (Throwable $e) {

    }
    return null;
}

function record_login_failure(PDO $pdo, string $email, string $ip): void {
    $emailKey = strtolower(trim($email));
    $maxAttempts = 5;
    $windowSec = 900;
    try {
        $st = $pdo->prepare('SELECT id, attempts, first_attempt_at, locked_until FROM login_attempts WHERE email = ? AND ip_address = ? LIMIT 1');
        $st->execute([$emailKey, $ip]);
        $row = $st->fetch();
        $now = date('Y-m-d H:i:s');
        if (!$row) {
            $pdo->prepare('INSERT INTO login_attempts (email, ip_address, attempts, first_attempt_at, locked_until) VALUES (?, ?, 1, ?, NULL)')
                ->execute([$emailKey, $ip, $now]);
            return;
        }
        $expiredWindow = (time() - strtotime($row['first_attempt_at'])) > $windowSec && (empty($row['locked_until']) || strtotime($row['locked_until']) <= time());
        $attempts = $expiredWindow ? 1 : ((int)$row['attempts'] + 1);
        $firstAt = $expiredWindow ? $now : $row['first_attempt_at'];
        $lockedUntil = $attempts >= $maxAttempts ? date('Y-m-d H:i:s', time() + $windowSec) : null;
        $pdo->prepare('UPDATE login_attempts SET attempts = ?, first_attempt_at = ?, locked_until = ? WHERE id = ?')
            ->execute([$attempts, $firstAt, $lockedUntil, $row['id']]);
    } catch (Throwable $e) {

    }
}

function clear_login_failures(PDO $pdo, string $email, string $ip): void {
    try {
        $pdo->prepare('DELETE FROM login_attempts WHERE email = ? AND ip_address = ?')
            ->execute([strtolower(trim($email)), $ip]);
    } catch (Throwable $e) {
    }
}

function check_auth_request_limit(PDO $pdo, string $action, string $email, string $ip): ?string {
    $emailKey = strtolower(trim($email));
    try {
        $st = $pdo->prepare('SELECT locked_until FROM auth_request_limits WHERE action_name=? AND email=? AND ip_address=? LIMIT 1');
        $st->execute([$action, $emailKey, $ip]);
        $row = $st->fetch();
        if ($row && !empty($row['locked_until'])) {
            $remaining = strtotime($row['locked_until']) - time();
            if ($remaining > 0) {
                $minutes = max(1, (int)ceil($remaining / 60));
                return "Too many requests. Please try again in {$minutes} minute(s).";
            }
        }
    } catch (Throwable $e) {
    }
    return null;
}

function record_auth_request(PDO $pdo, string $action, string $email, string $ip): void {
    $emailKey = strtolower(trim($email));
    try {
        $st = $pdo->prepare('SELECT id, attempts, first_attempt_at, locked_until FROM auth_request_limits WHERE action_name=? AND email=? AND ip_address=? LIMIT 1');
        $st->execute([$action, $emailKey, $ip]);
        $row = $st->fetch();
        $now = date('Y-m-d H:i:s');
        if (!$row) {
            $pdo->prepare('INSERT INTO auth_request_limits (action_name,email,ip_address,attempts,first_attempt_at,locked_until) VALUES (?, ?, ?, 1, ?, NULL)')
                ->execute([$action, $emailKey, $ip, $now]);
            return;
        }
        $expired = (time() - strtotime($row['first_attempt_at'])) > 3600;
        $attempts = $expired ? 1 : ((int)$row['attempts'] + 1);
        $firstAt = $expired ? $now : $row['first_attempt_at'];
        $lockedUntil = $attempts >= 5 ? date('Y-m-d H:i:s', time() + 900) : null;
        $pdo->prepare('UPDATE auth_request_limits SET attempts=?, first_attempt_at=?, locked_until=? WHERE id=?')
            ->execute([$attempts, $firstAt, $lockedUntil, (int)$row['id']]);
    } catch (Throwable $e) {
    }
}

function log_activity(PDO $pdo, string $action, ?string $entityType = null, ?int $entityId = null, string $details = ''): void {
    try {
        $u = current_user();
        $pdo->prepare(
            'INSERT INTO activity_logs (user_id, user_role, action, entity_type, entity_id, details, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $u ? (int)$u['id'] : null,
            $u ? (string)$u['role'] : null,
            substr($action, 0, 80),
            $entityType ? substr($entityType, 0, 50) : null,
            $entityId,
            $details !== '' ? substr($details, 0, 500) : null,
            client_ip(),
        ]);
    } catch (Throwable $e) {

    }
}

function create_notification(PDO $pdo, ?int $userId, ?string $roleTarget, string $title, string $message, string $category = 'general', ?string $link = null): void {
    try {
        $pdo->prepare(
            'INSERT INTO notifications (user_id, role_target, title, message, category, link) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $userId,
            $roleTarget,
            substr($title, 0, 150),
            substr($message, 0, 500),
            substr($category, 0, 40),
            $link ? substr($link, 0, 255) : null,
        ]);
    } catch (Throwable $e) {
    }
}

function invalidate_user_sessions(PDO $pdo, int $userId, $keepCurrent = false): int {
    $newVer = 1;
    try {
        $pdo->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = ?')->execute([$userId]);
        $st = $pdo->prepare('SELECT session_version FROM users WHERE id = ?');
        $st->execute([$userId]);
        $v = $st->fetchColumn();
        if ($v !== false) {
            $newVer = (int)$v;
        }
    } catch (Throwable $e) {
    }
    if ($keepCurrent && (int)($_SESSION['user']['id'] ?? 0) === $userId && isset($_SESSION['auth'])) {
        $_SESSION['auth']['session_version'] = $newVer;
    }
    return $newVer;
}

function fetch_user_session_state(int $userId): ?array {
    global $pdo;
    if (!($pdo instanceof PDO) || $userId <= 0) {
        return null;
    }
    try {
        $st = $pdo->prepare('SELECT role, session_version FROM users WHERE id = ? LIMIT 1');
        $st->execute([$userId]);
        $r = $st->fetch();
        return $r ?: null;
    } catch (Throwable $e) {
        return ['role' => null, 'session_version' => 1];
    }
}

function auth_clear(): void {
    unset($_SESSION['user'], $_SESSION['auth']);
    $GLOBALS['AUTH_USER'] = null;
}

function login_user(array $user): void {
    session_regenerate_id(true);
    unset($_SESSION['csrf']);

    $id = (int)$user['id'];
    $ver = isset($user['session_version'])
        ? (int)$user['session_version']
        : (int)(fetch_user_session_state($id)['session_version'] ?? 1);

    $_SESSION['user'] = [
        'id'    => $id,
        'name'  => (string)($user['full_name'] ?? $user['name'] ?? ''),
        'email' => (string)($user['email'] ?? ''),
        'role'  => (string)($user['role'] ?? 'customer'),
    ];
    $_SESSION['auth'] = [
        'session_version' => $ver,
        'login_at'        => time(),
        'last_active'     => time(),
    ];
    $GLOBALS['AUTH_USER'] = $_SESSION['user'];
}

function logout_user(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'] ?? 'Lax',
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    $GLOBALS['AUTH_USER'] = null;
}

function auth_boot(): void {
    $GLOBALS['AUTH_USER'] = null;
    if (PHP_SAPI === 'cli' || empty($_SESSION['user']['id'])) {
        return;
    }

    $auth = $_SESSION['auth'] ?? [];
    $now = time();
    $notice = null;

    if (($now - (int)($auth['last_active'] ?? 0)) > SESSION_IDLE_SECONDS
        || ($now - (int)($auth['login_at'] ?? 0)) > SESSION_ABSOLUTE_SECONDS) {
        $notice = 'session_expired';
    } else {
        $state = fetch_user_session_state((int)$_SESSION['user']['id']);
        if ($state === null || (int)($state['session_version'] ?? 1) !== (int)($auth['session_version'] ?? 0)) {
            $notice = 'session_invalid';
        } elseif (!empty($state['role'])) {
            $_SESSION['user']['role'] = (string)$state['role'];
        }
    }

    if ($notice !== null) {
        auth_clear();
        $_SESSION['auth_notice'] = $notice;
        return;
    }

    $_SESSION['auth']['last_active'] = $now;
    $GLOBALS['AUTH_USER'] = $_SESSION['user'];
}

function is_logged_in(): bool {
    return !empty($GLOBALS['AUTH_USER']['id']);
}

function current_user(): ?array {
    return $GLOBALS['AUTH_USER'] ?? null;
}

function send_no_cache_headers(): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
}

function require_role(array $roles): void {
    send_no_cache_headers();

    if (!is_logged_in()) {
        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
                  || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);
        if ($isAjax) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'login_required', 'login_url' => BASE_URL . '/login.php']);
            exit;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $_SESSION['redirect_after_login'] = (string)($_SERVER['REQUEST_URI'] ?? '');
        }
        $notice = $_SESSION['auth_notice'] ?? 'login_required';
        unset($_SESSION['auth_notice']);
        redirect_to(BASE_URL . '/login.php?notice=' . urlencode($notice));
    }

    $role = (string)($_SESSION['user']['role'] ?? '');
    if (!in_array($role, $roles, true)) {
        flash('You do not have permission to open that page.', 'warning');
        redirect_to(dashboard_for($role));
    }
}

function render_tab_navigation_script(): void {
}

function auto_generate_purchase_orders(PDO $pdo, string $source = 'auto'): int {
    try {
        $rows = $pdo->query(
            "SELECT i.id, i.name, i.quantity, i.reorder_level, i.purchase_price
             FROM inventory i
             WHERE i.quantity <= i.reorder_level
               AND NOT EXISTS (
                 SELECT 1 FROM purchase_orders p
                 WHERE p.item_id = i.id AND p.status IN ('pending','approved','ordered')
               )"
        )->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return 0;
        }
        $ins = $pdo->prepare("INSERT INTO purchase_orders (item_id, qty, unit_cost, status, note) VALUES (?, ?, ?, 'pending', ?)");
        $created = [];
        foreach ($rows as $r) {
            $qty = max((int)$r['reorder_level'] * 2 - (int)$r['quantity'], 1);
            $ins->execute([(int)$r['id'], $qty, (float)$r['purchase_price'], 'Auto-generated low-stock reorder']);
            $created[] = $r['name'] . ' x' . $qty;
        }
        $n = count($created);
        create_notification($pdo, null, 'admin', 'Purchase Order(s) Auto-Generated', $n . ' pending purchase order(s) created for low stock: ' . implode(', ', $created), 'inventory', 'purchase.php');
        log_activity($pdo, 'po_auto_generate', 'purchase_order', null, "Auto-generated {$n} pending purchase order(s) [{$source}]");
        return $n;
    } catch (Throwable $e) {
        return 0;
    }
}

auth_boot();
