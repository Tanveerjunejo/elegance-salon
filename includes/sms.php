<?php

require_once __DIR__ . '/../config/sms.php';

function normalize_phone_e164(string $phone): string
{
    $clean = preg_replace('/[^\d+]/', '', trim($phone));
    if ($clean === '') {
        return '';
    }
    if (strpos($clean, '00') === 0) {
        $clean = '+' . substr($clean, 2);
    }
    if (preg_match('/^0(3\d{9})$/', $clean, $m)) {
        return '+92' . $m[1];
    }
    if (preg_match('/^92(3\d{9})$/', $clean, $m)) {
        return '+92' . $m[1];
    }
    return $clean;
}

function sms_gateway_status(): array
{
    $provider = SMS_PROVIDER;
    if ($provider === 'twilio') {
        $ready = TWILIO_ACCOUNT_SID !== '' && TWILIO_AUTH_TOKEN !== '' && TWILIO_FROM_NUMBER !== '';
        return ['configured' => $ready, 'provider' => 'twilio', 'reason' => $ready ? 'Ready' : 'Missing TWILIO_ACCOUNT_SID, TWILIO_AUTH_TOKEN, or TWILIO_FROM_NUMBER'];
    }
    if ($provider === 'vonage') {
        $ready = VONAGE_API_KEY !== '' && VONAGE_API_SECRET !== '';
        return ['configured' => $ready, 'provider' => 'vonage', 'reason' => $ready ? 'Ready' : 'Missing VONAGE_API_KEY or VONAGE_API_SECRET'];
    }
    if ($provider === 'custom_http') {
        $ready = SMS_GATEWAY_URL !== '' && SMS_API_KEY !== '';
        return ['configured' => $ready, 'provider' => 'custom_http', 'reason' => $ready ? 'Ready' : 'Missing SMS_GATEWAY_URL or SMS_API_KEY'];
    }
    return ['configured' => false, 'provider' => $provider ?: 'none', 'reason' => 'SMS_PROVIDER not set in .env / environment'];
}

function send_sms(
    PDO $pdo,
    string $toPhone,
    string $message,
    string $eventType = 'general',
    ?int $appointmentId = null,
    ?int $userId = null
): array {
    $normalized = normalize_phone_e164($toPhone);
    $gw = sms_gateway_status();
    $provider = $gw['provider'];
    $status = 'failed';
    $httpCode = null;
    $providerMsgId = null;
    $responseBody = '';

    if ($normalized === '' || !preg_match('/^\+?[1-9]\d{7,14}$/', $normalized)) {
        $responseBody = 'Invalid or missing recipient phone number';
        $status = 'failed';
    } elseif (!$gw['configured']) {
        $status = 'not_configured';
        $responseBody = $gw['reason'];
        @file_put_contents(
            __DIR__ . '/../storage/sms.log',
            date('c') . " | NOT CONFIGURED ($provider) | TO: $normalized | EVENT: $eventType | $message\n",
            FILE_APPEND
        );
    } elseif (!function_exists('curl_init')) {
        $status = 'failed';
        $responseBody = 'PHP cURL extension is not enabled';
    } else {
        if ($provider === 'twilio') {
            $url = 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode(TWILIO_ACCOUNT_SID) . '/Messages.json';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query([
                    'From' => TWILIO_FROM_NUMBER,
                    'To' => $normalized,
                    'Body' => $message,
                ]),
                CURLOPT_USERPWD => TWILIO_ACCOUNT_SID . ':' . TWILIO_AUTH_TOKEN,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $raw = curl_exec($ch);
            $curlErr = curl_error($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($raw === false) {
                $status = 'failed';
                $responseBody = 'cURL error: ' . $curlErr;
            } else {
                $json = json_decode($raw, true);
                $responseBody = $raw;
                if ($httpCode >= 200 && $httpCode < 300 && !empty($json['sid'])) {
                    $providerMsgId = (string)$json['sid'];
                    $twilioStatus = strtolower((string)($json['status'] ?? 'sent'));
                    $status = in_array($twilioStatus, ['queued', 'sent', 'delivered'], true) ? $twilioStatus : 'sent';
                } else {
                    $status = 'failed';
                }
            }
        } elseif ($provider === 'vonage') {
            $ch = curl_init('https://rest.nexmo.com/sms/json');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query([
                    'api_key' => VONAGE_API_KEY,
                    'api_secret' => VONAGE_API_SECRET,
                    'from' => SMS_SENDER_ID,
                    'to' => ltrim($normalized, '+'),
                    'text' => $message,
                ]),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $raw = curl_exec($ch);
            $curlErr = curl_error($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($raw === false) {
                $status = 'failed';
                $responseBody = 'cURL error: ' . $curlErr;
            } else {
                $json = json_decode($raw, true);
                $responseBody = $raw;
                $first = $json['messages'][0] ?? [];
                if ($httpCode >= 200 && $httpCode < 300 && ($first['status'] ?? '') === '0') {
                    $status = 'sent';
                    $providerMsgId = $first['message-id'] ?? null;
                } else {
                    $status = 'failed';
                }
            }
        } elseif ($provider === 'custom_http') {
            $payload = [
                'to' => $normalized,
                'message' => $message,
                'sender' => SMS_SENDER_ID,
                'api_key' => SMS_API_KEY,
            ];
            $url = SMS_GATEWAY_URL;
            $ch = curl_init();
            if (SMS_HTTP_METHOD === 'GET') {
                $sep = strpos($url, '?') === false ? '?' : '&';
                $url .= $sep . http_build_query($payload);
                curl_setopt($ch, CURLOPT_HTTPGET, true);
            } else {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . SMS_API_KEY,
                    'X-API-Key: ' . SMS_API_KEY,
                ]);
            }
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $raw = curl_exec($ch);
            $curlErr = curl_error($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($raw === false) {
                $status = 'failed';
                $responseBody = 'cURL error: ' . $curlErr;
            } else {
                $responseBody = $raw;
                $json = json_decode($raw, true);
                if ($httpCode >= 200 && $httpCode < 300) {
                    $status = 'sent';
                    $providerMsgId = $json['message_id'] ?? $json['id'] ?? $json['sid'] ?? null;
                } else {
                    $status = 'failed';
                }
            }
        }
    }

    try {
        $st = $pdo->prepare(
            'INSERT INTO sms_logs (appointment_id, user_id, recipient_phone, event_type, message, provider, provider_message_id, status, http_code, provider_response)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $appointmentId,
            $userId,
            $normalized !== '' ? $normalized : $toPhone,
            $eventType,
            $message,
            $provider,
            $providerMsgId,
            $status,
            $httpCode,
            substr($responseBody, 0, 2000),
        ]);
    } catch (Throwable $e) {

    }

    return [
        'ok' => in_array($status, ['queued', 'sent', 'delivered'], true),
        'status' => $status,
        'provider' => $provider,
        'message_id' => $providerMsgId,
        'error' => in_array($status, ['queued', 'sent', 'delivered'], true) ? null : $responseBody,
    ];
}

function send_appointment_sms(PDO $pdo, int $appointmentId, string $eventType): ?array
{
    $st = $pdo->prepare(
        "SELECT a.id, a.customer_id, a.appt_date, a.appt_time, a.status,
                u.full_name cust_name, u.phone cust_phone,
                s.name svc_name, su.full_name stylist_name
         FROM appointments a
         JOIN users u ON u.id = a.customer_id
         JOIN services s ON s.id = a.service_id
         JOIN staff t ON t.id = a.staff_id
         JOIN users su ON su.id = t.user_id
         WHERE a.id = ?"
    );
    $st->execute([$appointmentId]);
    $a = $st->fetch();
    if (!$a || empty($a['cust_phone'])) {
        return null;
    }

    $dateFmt = date('d M Y', strtotime($a['appt_date']));
    $timeFmt = substr($a['appt_time'], 0, 5);
    $ref = '#' . $a['id'];
    $name = explode(' ', trim($a['cust_name']))[0];

    $msg = match ($eventType) {
        'booking_received' => "Elegance Salon: Hi {$name}, your request for {$a['svc_name']} on {$dateFmt} at {$timeFmt} with {$a['stylist_name']} is received (Ref {$ref}). We will confirm shortly.",
        'confirmation'     => "Elegance Salon: Confirmed! Hi {$name}, your {$a['svc_name']} appointment ({$ref}) is scheduled for {$dateFmt} at {$timeFmt} with {$a['stylist_name']}.",
        'rescheduled'      => "Elegance Salon: Hi {$name}, your {$a['svc_name']} appointment ({$ref}) has been rescheduled to {$dateFmt} at {$timeFmt} with {$a['stylist_name']}.",
        'cancelled'        => "Elegance Salon: Hi {$name}, your {$a['svc_name']} appointment ({$ref}) on {$dateFmt} at {$timeFmt} has been cancelled.",
        'rejected'         => "Elegance Salon: Hi {$name}, sorry your {$a['svc_name']} request ({$ref}) on {$dateFmt} at {$timeFmt} could not be confirmed. Please choose another slot.",
        'reminder'         => "Elegance Salon Reminder: Hi {$name}, we look forward to seeing you tomorrow ({$dateFmt}) at {$timeFmt} for {$a['svc_name']} with {$a['stylist_name']} ({$ref}).",
        'completed'        => "Elegance Salon: Thank you for visiting, {$name}! Your {$a['svc_name']} appointment ({$ref}) is complete.",
        default            => "Elegance Salon: Update on appointment {$ref} ({$a['svc_name']}) on {$dateFmt} at {$timeFmt}: status is {$a['status']}.",
    };

    return send_sms($pdo, (string)$a['cust_phone'], $msg, $eventType, (int)$a['id'], (int)$a['customer_id']);
}
