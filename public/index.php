<?php
// Sanctum Sheets - placeholder. No UI exists yet.
require_once __DIR__ . '/includes/security_headers.php';
sheetsSendSecurityHeaders();
if (!headers_sent()) {
    header('Content-Type: text/plain; charset=utf-8');
}
echo "Sanctum Sheets\nLocal only. No UI yet.\n";
