<?php
require_once __DIR__ . '/../config/config.php';

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    die('Database connection failed.');
}

function get_all_settings(PDO $pdo, bool $refresh = false): array
{
    if ($refresh) {
        unset($GLOBALS['_ELEGANCE_SETTINGS_CACHE']);
    }
    if (isset($GLOBALS['_ELEGANCE_SETTINGS_CACHE']) && is_array($GLOBALS['_ELEGANCE_SETTINGS_CACHE'])) {
        return $GLOBALS['_ELEGANCE_SETTINGS_CACHE'];
    }
    $cache = [];
    try {
        foreach ($pdo->query('SELECT setting_key, setting_value FROM settings') as $row) {
            $cache[$row['setting_key']] = $row['setting_value'];
        }
    } catch (Throwable $e) {

    }
    $GLOBALS['_ELEGANCE_SETTINGS_CACHE'] = $cache;
    return $cache;
}

function get_setting(PDO $pdo, string $key, string $default = ''): string
{
    $all = get_all_settings($pdo);
    if (!array_key_exists($key, $all) || $all[$key] === '') {
        return $default;
    }
    return (string)$all[$key];
}

function set_setting(PDO $pdo, string $key, string $value): void
{
    $st = $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $st->execute([$key, $value]);
    if (isset($GLOBALS['_ELEGANCE_SETTINGS_CACHE']) && is_array($GLOBALS['_ELEGANCE_SETTINGS_CACHE'])) {
        $GLOBALS['_ELEGANCE_SETTINGS_CACHE'][$key] = $value;
    }
}

function ensure_default_data(PDO $pdo): void
{

    try {
        $verificationHash = $pdo->query("SHOW COLUMNS FROM users LIKE 'verification_token_hash'")->fetchAll();
        if (empty($verificationHash)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN verification_token_hash CHAR(64) NULL");
        }
        $verificationExpires = $pdo->query("SHOW COLUMNS FROM users LIKE 'verification_expires_at'")->fetchAll();
        if (empty($verificationExpires)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN verification_expires_at DATETIME NULL");
        }
        $usedAt = $pdo->query("SHOW COLUMNS FROM password_resets LIKE 'used_at'")->fetchAll();
        if (empty($usedAt)) {
            $pdo->exec("ALTER TABLE password_resets ADD COLUMN used_at DATETIME NULL");
        }

        $staffRemCol = $pdo->query("SHOW COLUMNS FROM appointments LIKE 'staff_reminder_status'")->fetchAll();
        if (empty($staffRemCol)) {
            $pdo->exec("ALTER TABLE appointments
                ADD COLUMN staff_reminder_status ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
                ADD COLUMN staff_reminder_sent_at DATETIME NULL,
                ADD COLUMN staff_reminder_error VARCHAR(255) NULL");
        }
        $pdo->exec("UPDATE settings SET setting_value = '+92 3058418880'
            WHERE setting_key = 'dev_org_phone'
              AND (setting_value IS NULL OR setting_value = '' OR setting_value = '+92 300 0000000')");
        $pdo->exec("CREATE TABLE IF NOT EXISTS auth_request_limits (
            id INT AUTO_INCREMENT PRIMARY KEY,
            action_name VARCHAR(30) NOT NULL,
            email VARCHAR(120) NOT NULL,
            ip_address VARCHAR(45) NOT NULL,
            attempts INT NOT NULL DEFAULT 1,
            first_attempt_at DATETIME NOT NULL,
            locked_until DATETIME NULL,
            UNIQUE KEY uq_auth_action_email_ip (action_name, email, ip_address),
            INDEX idx_auth_locked (locked_until)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {

    }

    $flagFile = __DIR__ . '/../storage/.seeded_v2';
    if (is_file($flagFile)) {
        return;
    }
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM users LIKE 'email_verified_at'")->fetchAll();
        if (empty($cols)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN email_verified_at TIMESTAMP NULL");
        }
        $cols2 = $pdo->query("SHOW COLUMNS FROM users LIKE 'verification_token'")->fetchAll();
        if (empty($cols2)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN verification_token VARCHAR(100) NULL");
        }
        $cols3 = $pdo->query("SHOW COLUMNS FROM users LIKE 'verification_token_hash'")->fetchAll();
        if (empty($cols3)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN verification_token_hash CHAR(64) NULL");
        }
        $cols4 = $pdo->query("SHOW COLUMNS FROM users LIKE 'verification_expires_at'")->fetchAll();
        if (empty($cols4)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN verification_expires_at DATETIME NULL");
        }
        $resetCols = $pdo->query("SHOW COLUMNS FROM password_resets LIKE 'used_at'")->fetchAll();
        if (empty($resetCols)) {
            $pdo->exec("ALTER TABLE password_resets ADD COLUMN used_at DATETIME NULL");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS auth_request_limits (
            id INT AUTO_INCREMENT PRIMARY KEY,
            action_name VARCHAR(30) NOT NULL,
            email VARCHAR(120) NOT NULL,
            ip_address VARCHAR(45) NOT NULL,
            attempts INT NOT NULL DEFAULT 1,
            first_attempt_at DATETIME NOT NULL,
            locked_until DATETIME NULL,
            UNIQUE KEY uq_auth_action_email_ip (action_name, email, ip_address),
            INDEX idx_auth_locked (locked_until)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pw = '$2y$10$HjegrS3N3IakFnqnwQfpCu1m6S2y6ZK0Y1DgHACGUK56q17zzrCK6';
        $demos = [
            ['Salon Admin', 'tanveerhussainjunejo93+admin@gmail.com', '03001234501', 'admin'],
            ['Reema Receptionist', 'tanveerhussainjunejo93+reception@gmail.com', '03001234502', 'receptionist'],
            ['Demo Customer', 'tanveerhussainjunejo93+customer@gmail.com', '03001234503', 'customer'],
            ['Test User', 'testuser@example.com', '03001234504', 'customer'],
            ['Ayesha Khan', 'tanveerhussainjunejo93+ayesha@gmail.com', '03001234511', 'stylist'],
            ['Sana Malik', 'tanveerhussainjunejo93+sana@gmail.com', '03001234512', 'stylist'],
            ['Hira Raza', 'tanveerhussainjunejo93+hira@gmail.com', '03001234513', 'stylist'],
            ['Mehwish Ali', 'tanveerhussainjunejo93+mehwish@gmail.com', '03001234514', 'stylist'],
        ];

        $sel = $pdo->prepare('SELECT id, password_hash, email_verified_at FROM users WHERE email = ?');
        $ins = $pdo->prepare('INSERT INTO users (full_name, email, phone, password_hash, role, email_verified_at) VALUES (?, ?, ?, ?, ?, NOW())');
        foreach ($demos as $d) {
            $sel->execute([$d[1]]);
            $u = $sel->fetch();
            if (!$u) {
                $ins->execute([$d[0], $d[1], $d[2], $pw, $d[3]]);
            } else {
                $updates = [];
                $params = [];
                if (!password_verify('Pass@1234', $u['password_hash'])) {
                    $updates[] = 'password_hash = ?';
                    $params[] = $pw;
                }
                if (empty($u['email_verified_at'])) {
                    $updates[] = 'email_verified_at = NOW()';
                }
                if (!empty($updates)) {
                    $params[] = $u['id'];
                    $pdo->prepare('UPDATE users SET ' . implode(', ', $updates) . ' WHERE id = ?')->execute($params);
                }
            }
        }

        if ((int)$pdo->query("SELECT COUNT(*) FROM staff")->fetchColumn() === 0) {
            $staff = [
                ['Ayesha Khan', 'tanveerhussainjunejo93+ayesha@gmail.com', '03001234511', 'Senior Hair Stylist', 15, [1, 2, 3, 4]],
                ['Sana Malik', 'tanveerhussainjunejo93+sana@gmail.com', '03001234512', 'Skin Care Specialist', 12, [5, 6, 7, 8, 11, 12]],
                ['Hira Raza', 'tanveerhussainjunejo93+hira@gmail.com', '03001234513', 'Bridal Makeup Artist', 20, [10, 3, 7, 8, 15, 16]],
                ['Mehwish Ali', 'tanveerhussainjunejo93+mehwish@gmail.com', '03001234514', 'Spa Therapist', 12, [9, 13, 14]],
            ];
            $uidSt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
            $st = $pdo->prepare('INSERT INTO staff (user_id, title, commission_pct, bio, photo) VALUES (?, ?, ?, ?, ?)');
            $ss = $pdo->prepare('INSERT IGNORE INTO staff_services VALUES (?, ?)');
            $sc = $pdo->prepare('INSERT INTO staff_schedules (staff_id, weekday, shift, start_time, end_time) VALUES (?, ?, ?, ?, ?)');
            $bios = [
                '12 years in cutting, colour and bridal styling.',
                'Certified skin therapist for facials and acne care.',
                'Known for long-lasting, natural-looking bridal makeup.',
                'Specialist in deep-tissue and aromatherapy massage.',
            ];
            $photos = ['ayesha-khan.png', 'sana-malik.png', 'hira-raza.png', 'mehwish-ali.jpg'];

            foreach ($staff as $k => $s) {
                $uidSt->execute([$s[1]]);
                $uid = $uidSt->fetchColumn();
                if ($uid) {
                    $st->execute([$uid, $s[3], $s[4], $bios[$k], $photos[$k]]);
                    $sid = (int)$pdo->lastInsertId();
                    foreach ($s[5] as $svc) {
                        $ss->execute([$sid, $svc]);
                    }
                    for ($d = 1; $d <= 6; $d++) {
                        $sc->execute([$sid, $d, 'Regular', '10:00', '19:00']);
                    }
                }
            }
        }
        @file_put_contents($flagFile, date('c'));
    } catch (Exception $e) {

    }
}
ensure_default_data($pdo);
