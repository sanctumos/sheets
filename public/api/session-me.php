<?php
require_once __DIR__ . '/../includes/api_auth.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    $user = sheetsRequireSession();
    sheetsApiSuccess(['user' => $user, 'csrf_token' => sheetsCsrfToken()]);
} catch (SheetsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    sheetsApiError('server.error', 'Internal server error.', 500);
}
