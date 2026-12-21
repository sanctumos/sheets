<?php
require_once __DIR__ . '/../includes/api_auth.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    $user = sheetsRequireApiAuth();
    sheetsRequireAdmin($user);
    $logs = sheetsListAuditLogs([
        'actor_user_id' => $_GET['actor_user_id'] ?? null,
        'action' => $_GET['action'] ?? null,
        'entity_type' => $_GET['entity_type'] ?? null,
        'entity_id' => $_GET['entity_id'] ?? null,
        'limit' => $_GET['limit'] ?? null,
        'offset' => $_GET['offset'] ?? null,
    ]);
    sheetsApiSuccess(['audit_logs' => $logs], ['count' => count($logs)]);
} catch (SheetsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    sheetsApiError('server.error', 'Internal server error.', 500);
}
