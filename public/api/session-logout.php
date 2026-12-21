<?php
require_once __DIR__ . '/../includes/api_auth.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $user = sheetsRequireSession();
    sheetsRequireCsrf();
    sheetsAuditLog($user['id'], 'auth.logout', 'user', $user['id']);
    sheetsLogout();
    sheetsApiSuccess(['logged_out' => true]);
} catch (SheetsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    sheetsApiError('server.error', 'Internal server error.', 500);
}
