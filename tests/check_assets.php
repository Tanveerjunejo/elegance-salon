<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI only.');
}
$base = rtrim(getenv('TEST_BASE_URL') ?: 'http://localhost/elegance-salon-fixed%20(2)/elegance-salon', '/');
$pages = ['/index.php','/about.php','/services.php','/pricing.php','/team.php','/gallery.php','/video-gallery.php','/blog.php','/faq.php','/contact.php','/feedback.php','/login.php','/register.php'];
$broken = [];
$checked = [];
foreach ($pages as $p) {
    $html = @file_get_contents($base . $p);
    if ($html === false) {
        $broken[] = "PAGE FAIL: $p";
        continue;
    }
    if (strpos($html, 'name="viewport"') === false) {
        $broken[] = "NO VIEWPORT: $p";
    }
    preg_match_all('/(?:src|href)="([^"]+)"/i', $html, $m);
    foreach ($m[1] as $u) {
        if (strpos($u, 'http') === 0 || strpos($u, '#') === 0 || strpos($u, 'mailto:') === 0 || strpos($u, 'javascript:') === 0) {
            continue;
        }

        if ($u[0] === '/') {
            $parts = parse_url($base);
            $origin = ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? 'localhost')
                . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $full = $origin . $u;
        } else {
            $full = $base . '/' . ltrim($u, '/');
        }
        $pathOnly = strtok($full, '?');
        if (isset($checked[$pathOnly])) {
            continue;
        }
        $ch = curl_init($pathOnly);
        curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $checked[$pathOnly] = $code;
        if ($code >= 400) {
            $broken[] = "HTTP $code: $pathOnly (from $p)";
        }
    }
}
echo 'Checked local assets/links: ' . count($checked) . "\n";
echo 'Broken links/issues: ' . count($broken) . "\n";
foreach ($broken as $b) {
    echo $b . "\n";
}
exit(count($broken) === 0 ? 0 : 1);
