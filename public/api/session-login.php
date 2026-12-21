<?php
require_once __DIR__ . '/../includes/api_auth.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $in = sheetsRequestInput();
    $login = trim((string)($in['username'] ?? $in['email'] ?? ''));
    $password = (string)($in['password'] ?? '');
    if ($login === '' || $password === '') {
        sheetsApiError('validation.missing_fields', 'username (or email) and password are required.', 400);
    }
    $user = sheetsLogin($login, $password);
    if ($user === null) {
        sheetsAuditLog(null, 'auth.login_failed', 'user', null, ['login' => mb_substr($login, 0, 100)]);
        sheetsApiError('auth.invalid_credentials', 'Invalid username or password.', 401);
    }
    sheetsAuditLog($user['id'], 'auth.login', 'user', $user['id']);
    sheetsApiSuccess(['user' => $user, 'csrf_token' => sheetsCsrfToken()]);
} catch (SheetsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    sheetsApiError('server.error', 'Internal server error.', 500);
}
