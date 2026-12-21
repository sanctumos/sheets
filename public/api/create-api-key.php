<?php
require_once __DIR__ . '/../includes/api_auth.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $targetId = isset($in['user_id']) ? (int)$in['user_id'] : $actor['id'];
    if ($targetId !== $actor['id']) {
        sheetsRequireAdmin($actor);
    } elseif (!($actor['role'] === 'admin' && $actor['account_type'] === 'human')) {
        sheetsRequireHuman($actor);
    }
    $name = trim((string)($in['name'] ?? ''));
    $scopes = $in['scopes'] ?? [];
    if ($name === '' || mb_strlen($name) > 100) {
        sheetsApiError('validation.invalid_name', 'name is required (max 100 characters).', 400);
    }
    if (!is_array($scopes)) {
        sheetsApiError('validation.invalid_scopes', 'scopes must be an array of strings.', 400);
    }
    if (sheetsGetUserById($targetId) === null) {
        sheetsApiError('user.not_found', 'User not found.', 404);
    }
    $key = sheetsCreateApiKey($targetId, $name, $scopes);
    sheetsAuditLog($actor['id'], 'api_key.create', 'api_key', $key['id'], [
        'user_id' => $targetId, 'name' => $name, 'key_prefix' => $key['key_prefix'],
    ]);
    sheetsApiSuccess(['api_key' => $key], ['note' => 'Store this key now; it cannot be shown again.'], 201);
} catch (SheetsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    sheetsApiError('server.error', 'Internal server error.', 500);
}
