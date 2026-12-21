<?php
require_once __DIR__ . '/../includes/api_auth.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    sheetsRequireAdmin($actor);
    $in = sheetsRequestInput();
    try {
        $new = sheetsCreateUser($in);
    } catch (InvalidArgumentException $e) {
        $exists = str_contains($e->getMessage(), 'already exists');
        sheetsApiError($exists ? 'user.exists' : 'validation.invalid', $e->getMessage(), $exists ? 409 : 400);
    }
    sheetsAuditLog($actor['id'], 'user.create', 'user', $new['id'], [
        'username' => $new['username'], 'role' => $new['role'], 'account_type' => $new['account_type'],
    ]);
    sheetsApiSuccess(['user' => $new], [], 201);
} catch (SheetsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    sheetsApiError('server.error', 'Internal server error.', 500);
}
