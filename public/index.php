<?php
// Sanctum Sheets - site root. Browsers go to Home when signed in, else to the sign-in page. The JSON API lives under
// /api/ (health: /api/health.php) and is unaffected. The short body is for clients that ignore Location.
require_once __DIR__ . '/includes/security_headers.php';
require_once __DIR__ . '/includes/auth.php';

try {
    $user = sheetsCurrentUser();
} catch (Throwable) {
    $user = null;
}
$target = $user !== null && $user['account_type'] === 'human' ? '/admin/index.php' : '/admin/login.php';
if (!headers_sent()) {
    sheetsSendSecurityHeaders(true);
    header('Content-Type: text/plain; charset=utf-8');
    header('Location: ' . $target, true, 302);
}
echo "Sanctum Sheets\nContinue to $target\n";
