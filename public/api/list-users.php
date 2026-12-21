<?php
require_once __DIR__ . '/../includes/api_auth.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    $user = sheetsRequireApiAuth();
    sheetsRequireAdmin($user);
    $type = isset($_GET['account_type']) ? (string)$_GET['account_type'] : '';
    if ($type !== '' && !in_array($type, ['human', 'agent'], true)) {
        sheetsApiError('validation.invalid_account_type', 'account_type must be human or agent.', 400);
    }
    $users = sheetsListUsers([
        'account_type' => $type,
        'include_disabled' => filter_var($_GET['include_disabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
    ]);
    sheetsApiSuccess(['users' => $users], ['count' => count($users)]);
} catch (SheetsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    sheetsApiError('server.error', 'Internal server error.', 500);
}
