<?php
require_once __DIR__ . '/../includes/api_auth.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $targetId = isset($in['user_id']) ? (int)$in['user_id'] : $actor['id'];
    $isAdmin = $actor['role'] === 'admin' && $actor['account_type'] === 'human';
    if (!$isAdmin && $targetId !== $actor['id']) {
        sheetsApiError('auth.forbidden', 'You may only update your own account.', 403);
    }
    $adminOnly = ['email', 'role', 'status', 'must_change_password'];
    $allowed = $isAdmin
        ? array_merge($adminOnly, ['display_name', 'password', 'timezone', 'skin_slug'])
        : ['display_name', 'timezone', 'skin_slug'];
    if (!$isAdmin && array_intersect_key($in, array_flip(array_merge($adminOnly, ['password'])))) {
        sheetsApiError('auth.forbidden', 'Only display_name, timezone and skin_slug can be changed on your own account.', 403);
    }
    $fields = array_intersect_key($in, array_flip($allowed));
    if (!$fields) {
        sheetsApiError('validation.no_changes', 'No updatable fields supplied.', 400);
    }
    if ($targetId === $actor['id'] && $isAdmin
        && ((isset($fields['role']) && $fields['role'] !== 'admin')
            || (isset($fields['status']) && $fields['status'] !== 'active'))) {
        sheetsApiError('validation.self_lockout', 'You cannot demote or disable your own admin account.', 400);
    }
    try {
        $updated = sheetsUpdateUser($targetId, $fields);
    } catch (InvalidArgumentException $e) {
        $exists = str_contains($e->getMessage(), 'already exists');
        sheetsApiError($exists ? 'user.exists' : 'validation.invalid', $e->getMessage(), $exists ? 409 : 400);
    }
    if ($updated === null) {
        sheetsApiError('user.not_found', 'User not found.', 404);
    }
    sheetsAuditLog($actor['id'], 'user.update', 'user', $targetId, ['fields' => array_keys($fields)]);
    sheetsApiSuccess(['user' => $updated]);
} catch (SheetsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    sheetsApiError('server.error', 'Internal server error.', 500);
}
