<?php

require_once __DIR__ . '/../config/mail.php';

function mail_is_placeholder(string $v): bool {
    return in_array(strtolower(trim($v)), [
        '', 'your-email@gmail.com', 'your-app-password', 'your-smtp-user', 'your-smtp-password',
        'your-16-char-app-password', 'changeme', 'password', 'example@gmail.com',
    ], true);
}

function mail_config_problems(): array {
    $p = [];
    if (MAIL_HOST === '') {
        $p[] = 'MAIL_HOST is empty. Create the .env file (copy .env.example) and set MAIL_HOST, e.g. smtp.gmail.com.';
        return $p;
    }
    if (MAIL_AUTH) {
        if (mail_is_placeholder(MAIL_USER)) {
            $p[] = 'MAIL_USER is missing or still the example value. Put your full SMTP / Gmail address in .env.';
        }
        if (mail_is_placeholder(MAIL_PASS)) {
            $p[] = 'MAIL_PASS is missing or still the example value. For Gmail use a 16-character App Password.';
        }
    }
    if (!filter_var(MAIL_FROM, FILTER_VALIDATE_EMAIL)) {
        $p[] = 'MAIL_FROM is not a valid email address.';
    }
    if (!extension_loaded('openssl') && MAIL_SECURE !== '') {
        $p[] = 'The PHP openssl extension is disabled. Enable extension=openssl in php.ini and restart Apache.';
    }
    return $p;
}

function mail_is_configured(): bool {
    return mail_config_problems() === [];
}

function mail_config_status(): array {
    $maskedUser = MAIL_USER;
    if (strpos($maskedUser, '@') !== false) {
        [$l, $d] = explode('@', $maskedUser, 2);
        $maskedUser = substr($l, 0, 2) . str_repeat('*', max(1, strlen($l) - 2)) . '@' . $d;
    }
    return [
        'configured' => mail_is_configured(),
        'problems'   => mail_config_problems(),
        'host'       => MAIL_HOST,
        'port'       => MAIL_PORT,
        'secure'     => MAIL_SECURE === '' ? 'none' : strtoupper(MAIL_SECURE === 'tls' ? 'STARTTLS' : 'SSL'),
        'user'       => $maskedUser,
        'from'       => MAIL_FROM,
        'verify'     => MAIL_VERIFY_PEER,
    ];
}

function mail_friendly_error(string $raw): string {
    $r = strtolower($raw);
    if (strpos($r, 'could not authenticate') !== false || strpos($r, '535') !== false || strpos($r, 'username and password not accepted') !== false) {
        return 'The SMTP server rejected the login. For Gmail: turn on 2-Step Verification and use a 16-character App Password in MAIL_PASS (your normal Gmail password will not work).';
    }
    if (strpos($r, 'certificate') !== false || strpos($r, 'ssl operation failed') !== false || strpos($r, 'unable to get local issuer') !== false) {
        return 'The secure (TLS) connection failed certificate checks. On XAMPP set openssl.cafile in php.ini to a current CA bundle, or for local testing only set MAIL_VERIFY_PEER=false in .env.';
    }
    if (strpos($r, 'connect()') !== false || strpos($r, 'failed to connect') !== false || strpos($r, 'timed out') !== false || strpos($r, 'getaddrinfo') !== false || strpos($r, 'php_network_getaddresses') !== false) {
        return 'Could not reach ' . MAIL_HOST . ':' . MAIL_PORT . '. Check your internet connection, the host/port, and that a firewall or antivirus is not blocking outgoing SMTP.';
    }
    if (strpos($r, 'starttls') !== false) {
        return 'The server refused STARTTLS. Try MAIL_PORT=465 with MAIL_SECURE=ssl, or MAIL_PORT=587 with MAIL_SECURE=tls.';
    }
    if (strpos($r, 'recipients failed') !== false || strpos($r, 'invalid address') !== false) {
        return 'The recipient address was refused by the mail server.';
    }
    if (strpos($r, 'openssl') !== false) {
        return 'PHP cannot open a secure connection. Enable extension=openssl in php.ini and restart Apache.';
    }
    return 'Email could not be sent: ' . str_replace(['<', '>'], '', $raw);
}

function mail_log(string $line): void {
    $file = __DIR__ . '/../storage/mail.log';
    if (is_file($file) && @filesize($file) > 1048576) {
        @rename($file, $file . '.old');
    }
    @file_put_contents($file, date('c') . ' | ' . $line . "\n", FILE_APPEND | LOCK_EX);
}

function mail_redact(string $line): string {
    $line = preg_replace('~^(CLIENT -> SERVER:\s*AUTH (?:PLAIN|XOAUTH2))\s+\S+~i', '$1 [hidden]', $line);
    if (preg_match('~^CLIENT -> SERVER:\s*[A-Za-z0-9+/=]{16,}\s*$~', trim($line))) {
        return 'CLIENT -> SERVER: [credentials hidden]';
    }
    return $line;
}

function mail_send($to, string $subject, string $body, bool $isHtml, &$err = null, &$debug = null, bool $capture = false): bool {
    $err = null;
    $debug = '';
    $to = trim((string)$to);

    if (!function_exists('rx_ok') || !rx_ok('email', $to)) {
        $err = 'The recipient email address is not valid.';
        mail_log('REJECTED (invalid recipient) | TO: ' . substr($to, 0, 120));
        return false;
    }
    $subject = str_replace(["\r", "\n"], ' ', $subject);
    $plain = $isHtml
        ? trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>'], ["\n", "\n", "\n", "\n\n", "\n"], $body)), ENT_QUOTES, 'UTF-8'))
        : $body;

    if (!mail_is_configured()) {
        $err = 'Email is running in Local Log Mode (SMTP not configured), so nothing was sent. ' . implode(' ', mail_config_problems());
        mail_log("LOCAL LOG | TO: $to | SUBJECT: $subject\n$plain\n----------------------------------------");
        return false;
    }

    require_once __DIR__ . '/PHPMailer/Exception.php';
    require_once __DIR__ . '/PHPMailer/PHPMailer.php';
    require_once __DIR__ . '/PHPMailer/SMTP.php';

    try {
        $m = new PHPMailer\PHPMailer\PHPMailer(true);
        $m->CharSet = 'UTF-8';
        $m->isSMTP();
        $m->Host = MAIL_HOST;
        $m->Port = MAIL_PORT;
        $m->Timeout = MAIL_TIMEOUT;
        $m->SMTPAuth = MAIL_AUTH;
        if (MAIL_AUTH) {
            $m->Username = MAIL_USER;
            $m->Password = MAIL_PASS;
        }
        if (MAIL_SECURE === 'ssl') {
            $m->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        } elseif (MAIL_SECURE === 'tls') {
            $m->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $m->SMTPSecure = '';
            $m->SMTPAutoTLS = false;
        }
        if (!MAIL_VERIFY_PEER) {
            $m->SMTPOptions = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]];
        }
        if ($capture) {
            $m->SMTPDebug = 2;
            $m->Debugoutput = function ($str, $level) use (&$debug) {
                $debug .= mail_redact(rtrim((string)$str)) . "\n";
            };
        }
        $m->setFrom(MAIL_FROM, MAIL_FROM_NAME);
        $m->addAddress($to);
        $m->Subject = $subject;
        if ($isHtml) {
            $m->isHTML(true);
            $m->Body = $body;
            $m->AltBody = $plain;
        } else {
            $m->isHTML(false);
            $m->Body = $body;
        }
        $m->send();
        mail_log("SENT | TO: $to | SUBJECT: $subject");
        return true;
    } catch (Throwable $e) {
        $raw = $e->getMessage();
        $err = mail_friendly_error($raw);
        mail_log("SMTP FAILED | TO: $to | SUBJECT: $subject | " . $raw);
        return false;
    }
}

function notify($to, $subject, $body, $isHtml = false, &$err = null) {
    $debug = null;
    return mail_send($to, (string)$subject, (string)$body, (bool)$isHtml, $err, $debug, false);
}

function email_template(string $heading, string $greeting, string $introHtml, string $btnLabel, string $link, string $noteHtml): string {
    $name = htmlspecialchars(SITE_NAME, ENT_QUOTES, 'UTF-8');
    $safeLink = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');
    $safeHeading = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');
    $safeGreeting = htmlspecialchars($greeting, ENT_QUOTES, 'UTF-8');
    $safeBtn = htmlspecialchars($btnLabel, ENT_QUOTES, 'UTF-8');
    return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $safeHeading . '</title></head>'
        . '<body style="margin:0;padding:24px;background:#faf6f5;font-family:Arial,Helvetica,sans-serif;color:#2e2624">'
        . '<div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:16px;border:1px solid #ebd9d4;overflow:hidden">'
        . '<div style="background:#b76e79;padding:30px 24px;text-align:center;color:#ffffff">'
        . '<div style="font-size:24px;font-weight:bold;letter-spacing:1px">' . $name . '</div>'
        . '<div style="margin-top:4px;font-size:12px;letter-spacing:2px;text-transform:uppercase;opacity:.9">Luxury Beauty &amp; Wellness</div></div>'
        . '<div style="padding:30px 28px;line-height:1.6">'
        . '<div style="font-size:18px;font-weight:bold;margin-bottom:12px">' . $safeGreeting . '</div>'
        . '<p style="margin:0 0 8px">' . $introHtml . '</p>'
        . '<div style="text-align:center;margin:26px 0"><a href="' . $safeLink . '" style="display:inline-block;background:#b76e79;color:#ffffff;padding:13px 32px;border-radius:999px;text-decoration:none;font-weight:bold;font-size:15px">' . $safeBtn . '</a></div>'
        . '<p style="font-size:13px;color:#6e5e5b;margin:0 0 8px">If the button does not work, copy and paste this link into your browser:</p>'
        . '<div style="background:#fdf6f7;border:1px dashed #e8c4cc;border-radius:8px;padding:12px;font-size:12px;word-break:break-all;color:#5a4b49">' . $safeLink . '</div>'
        . '<p style="font-size:12px;color:#8e7c7a;margin-top:22px">' . $noteHtml . '</p></div>'
        . '<div style="background:#faf4f3;padding:16px;text-align:center;font-size:12px;color:#8e7c7a;border-top:1px solid #ebd9d4">&copy; ' . date('Y') . ' ' . $name . '. All rights reserved.</div>'
        . '</div></body></html>';
}
