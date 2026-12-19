<?php

require_once __DIR__ . '/../config/google.php';

function google_http_request(string $method, string $url, array $headers = [], ?string $body = null): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'code' => 0, 'data' => null, 'raw' => 'PHP cURL extension missing'];
    }
    $ch = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => $headers,
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'code' => $code, 'data' => null, 'raw' => $err];
    }
    $data = json_decode($raw, true);
    return [
        'ok' => $code >= 200 && $code < 300,
        'code' => $code,
        'data' => is_array($data) ? $data : null,
        'raw' => $raw,
    ];
}

function google_build_auth_url(string $state): string
{
    $params = [
        'client_id' => GOOGLE_CLIENT_ID,
        'redirect_uri' => google_redirect_uri(),
        'response_type' => 'code',
        'scope' => 'https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/userinfo.email',
        'access_type' => 'offline',
        'prompt' => 'consent',
        'include_granted_scopes' => 'true',
        'state' => $state,
    ];
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
}

function google_exchange_auth_code(string $code): array
{
    return google_http_request(
        'POST',
        'https://oauth2.googleapis.com/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'code' => $code,
            'client_id' => GOOGLE_CLIENT_ID,
            'client_secret' => GOOGLE_CLIENT_SECRET,
            'redirect_uri' => google_redirect_uri(),
            'grant_type' => 'authorization_code',
        ])
    );
}

function google_fetch_account_email(string $accessToken): ?string
{
    $res = google_http_request(
        'GET',
        'https://www.googleapis.com/oauth2/v2/userinfo',
        ['Authorization: Bearer ' . $accessToken]
    );
    return ($res['ok'] && !empty($res['data']['email'])) ? (string)$res['data']['email'] : null;
}

function google_save_user_tokens(PDO $pdo, int $userId, array $tokenData, ?string $email = null): void
{
    $expiresIn = max(60, (int)($tokenData['expires_in'] ?? 3600));
    $expiresAt = date('Y-m-d H:i:s', time() + $expiresIn);
    $accessToken = (string)$tokenData['access_token'];
    $refreshToken = isset($tokenData['refresh_token']) ? (string)$tokenData['refresh_token'] : null;

    $st = $pdo->prepare(
        'INSERT INTO google_tokens (user_id, google_email, access_token, refresh_token, token_expires_at, sync_enabled)
         VALUES (?, ?, ?, ?, ?, 1)
         ON DUPLICATE KEY UPDATE
           google_email = COALESCE(VALUES(google_email), google_email),
           access_token = VALUES(access_token),
           refresh_token = COALESCE(VALUES(refresh_token), refresh_token),
           token_expires_at = VALUES(token_expires_at),
           sync_enabled = 1'
    );
    $st->execute([$userId, $email, $accessToken, $refreshToken, $expiresAt]);
}

function google_get_valid_access_token(PDO $pdo, int $userId): ?string
{
    if (!google_is_configured()) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM google_tokens WHERE user_id = ? AND sync_enabled = 1');
    $st->execute([$userId]);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }

    if (strtotime($row['token_expires_at']) > time() + 60) {
        return $row['access_token'];
    }

    if (empty($row['refresh_token'])) {
        return null;
    }

    $res = google_http_request(
        'POST',
        'https://oauth2.googleapis.com/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'client_id' => GOOGLE_CLIENT_ID,
            'client_secret' => GOOGLE_CLIENT_SECRET,
            'refresh_token' => $row['refresh_token'],
            'grant_type' => 'refresh_token',
        ])
    );

    if (!$res['ok'] || empty($res['data']['access_token'])) {
        return null;
    }

    $newToken = (string)$res['data']['access_token'];
    $expiresAt = date('Y-m-d H:i:s', time() + max(60, (int)($res['data']['expires_in'] ?? 3600)));
    $pdo->prepare('UPDATE google_tokens SET access_token = ?, token_expires_at = ? WHERE user_id = ?')
        ->execute([$newToken, $expiresAt, $userId]);

    return $newToken;
}

function google_disconnect_user(PDO $pdo, int $userId): void
{
    $st = $pdo->prepare('SELECT access_token, refresh_token FROM google_tokens WHERE user_id = ?');
    $st->execute([$userId]);
    if ($row = $st->fetch()) {
        $tok = $row['refresh_token'] ?: $row['access_token'];
        if ($tok) {
            google_http_request(
                'POST',
                'https://oauth2.googleapis.com/revoke',
                ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query(['token' => $tok])
            );
        }
    }
    $pdo->prepare('DELETE FROM google_tokens WHERE user_id = ?')->execute([$userId]);
}

function google_connection_info(PDO $pdo, int $userId): ?array
{
    try {
        $st = $pdo->prepare('SELECT user_id, google_email, calendar_id, sync_enabled, token_expires_at, updated_at FROM google_tokens WHERE user_id = ?');
        $st->execute([$userId]);
        $row = $st->fetch();
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function google_sync_appointment(PDO $pdo, int $appointmentId): array
{
    if (!google_is_configured()) {
        return ['synced' => 0, 'skipped' => 'Google OAuth credentials not configured'];
    }

    $st = $pdo->prepare(
        "SELECT a.*, s.name svc_name, s.duration_min svc_dur,
                c.full_name cust_name, c.email cust_email, c.phone cust_phone,
                st.user_id stylist_user_id, su.full_name stylist_name
         FROM appointments a
         JOIN services s ON s.id = a.service_id
         JOIN users c ON c.id = a.customer_id
         JOIN staff st ON st.id = a.staff_id
         JOIN users su ON su.id = st.user_id
         WHERE a.id = ?"
    );
    $st->execute([$appointmentId]);
    $a = $st->fetch();
    if (!$a) {
        return ['synced' => 0, 'error' => 'Appointment not found'];
    }

    $duration = (int)($a['duration_min'] ?: $a['svc_dur'] ?: 60);
    $startDt = new DateTime($a['appt_date'] . ' ' . $a['appt_time'], new DateTimeZone(GOOGLE_TIMEZONE));
    $endDt = (clone $startDt)->modify("+{$duration} minutes");
    $isCancelled = in_array($a['status'], ['cancelled', 'rejected'], true);

    $adminUsers = $pdo->query("SELECT gt.user_id FROM google_tokens gt JOIN users u ON u.id = gt.user_id WHERE gt.sync_enabled = 1 AND u.role = 'admin'")->fetchAll(PDO::FETCH_COLUMN);
    $targetUserIds = array_unique(array_map('intval', array_merge([(int)$a['customer_id'], (int)$a['stylist_user_id']], $adminUsers)));

    $existingSt = $pdo->prepare('SELECT user_id, google_event_id, sync_status FROM google_calendar_events WHERE appointment_id = ?');
    $existingSt->execute([$appointmentId]);
    $existingMap = [];
    foreach ($existingSt->fetchAll() as $er) {
        $existingMap[(int)$er['user_id']] = $er;
    }

    foreach ($existingMap as $prevUserId => $prevRow) {
        if (!in_array($prevUserId, $targetUserIds, true) && $prevRow['sync_status'] !== 'cancelled') {
            $tok = google_get_valid_access_token($pdo, $prevUserId);
            if ($tok) {
                $pCalSt = $pdo->prepare('SELECT calendar_id FROM google_tokens WHERE user_id = ?');
                $pCalSt->execute([$prevUserId]);
                $calId = (string)($pCalSt->fetchColumn() ?: 'primary');
                google_http_request(
                    'DELETE',
                    'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode($calId) . '/events/' . rawurlencode($prevRow['google_event_id']),
                    ['Authorization: Bearer ' . $tok]
                );
                $pdo->prepare("UPDATE google_calendar_events SET sync_status = 'cancelled', last_error = NULL WHERE appointment_id = ? AND user_id = ?")
                    ->execute([$appointmentId, $prevUserId]);
            }
        }
    }

    $results = [];
    $upsert = $pdo->prepare(
        'INSERT INTO google_calendar_events (appointment_id, user_id, google_event_id, sync_status, last_error)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE google_event_id = VALUES(google_event_id), sync_status = VALUES(sync_status), last_error = VALUES(last_error)'
    );

    foreach ($targetUserIds as $uid) {
        $token = google_get_valid_access_token($pdo, $uid);
        if (!$token) {
            continue;
        }
        $calRes = $pdo->prepare('SELECT calendar_id FROM google_tokens WHERE user_id = ?');
        $calRes->execute([$uid]);
        $calendarId = (string)($calRes->fetchColumn() ?: 'primary');
        $existingEventId = $existingMap[$uid]['google_event_id'] ?? null;

        if ($isCancelled) {
            if ($existingEventId) {
                $res = google_http_request(
                    'DELETE',
                    'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode($calendarId) . '/events/' . rawurlencode($existingEventId),
                    ['Authorization: Bearer ' . $token]
                );
                if ($res['ok'] || $res['code'] === 404 || $res['code'] === 410) {
                    $upsert->execute([$appointmentId, $uid, $existingEventId, 'cancelled', null]);
                    $results[$uid] = 'cancelled';
                } else {
                    $upsert->execute([$appointmentId, $uid, $existingEventId, 'error', substr($res['raw'], 0, 250)]);
                    $results[$uid] = 'error';
                }
            }
            continue;
        }

        $payload = json_encode([
            'summary' => $a['svc_name'] . ' - Elegance Salon (' . ucfirst($a['status']) . ')',
            'location' => get_setting($pdo, 'salon_address', 'Shop 12, DHA, Karachi'),
            'description' => "Appointment #{$a['id']}\nService: {$a['svc_name']} ({$duration} min)\nStylist: {$a['stylist_name']}\nCustomer: {$a['cust_name']} ({$a['cust_phone']})\nStatus: " . ucfirst($a['status']) . ($a['notes'] ? "\nNotes: {$a['notes']}" : ''),
            'start' => ['dateTime' => $startDt->format(DateTime::RFC3339), 'timeZone' => GOOGLE_TIMEZONE],
            'end' => ['dateTime' => $endDt->format(DateTime::RFC3339), 'timeZone' => GOOGLE_TIMEZONE],
        ]);

        if ($existingEventId) {
            $res = google_http_request(
                'PATCH',
                'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode($calendarId) . '/events/' . rawurlencode($existingEventId),
                ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
                $payload
            );
            if ($res['code'] === 404 || $res['code'] === 410) {
                $existingEventId = null;
            }
        }

        if (!$existingEventId) {
            $res = google_http_request(
                'POST',
                'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode($calendarId) . '/events',
                ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
                $payload
            );
        }

        if (!empty($res['ok']) && !empty($res['data']['id'])) {
            $upsert->execute([$appointmentId, $uid, (string)$res['data']['id'], 'synced', null]);
            $results[$uid] = 'synced';
        } else {
            $err = substr((string)($res['raw'] ?? 'Unknown Google Calendar API error'), 0, 250);
            $upsert->execute([$appointmentId, $uid, $existingEventId ?: '', 'error', $err]);
            $results[$uid] = 'error';
        }
    }

    return ['synced' => count(array_filter($results, fn($v) => $v !== 'error')), 'details' => $results];
}
