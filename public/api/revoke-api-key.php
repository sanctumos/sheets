<?php
require_once __DIR__ . '/../includes/api_auth.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $keyId = (int)($in['key_id'] ?? $in['id'] ?? 0);
    $row = null;
    if ($keyId > 0) {
        $stmt = sheetsGetDb()->prepare("SELECT user_id FROM api_keys WHERE id = :id AND key_kind = 'standard'");
        $stmt->execute([':id' => $keyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if ($row === false || $row === null) {
        sheetsApiError('api_key.not_found', 'API key not found.', 404);
    }
    $isAdmin = $actor['role'] === 'admin' && $actor['account_type'] === 'human';
    if ((int)$row['user_id'] !== $actor['id'] && !$isAdmin) {
        sheetsApiError('auth.forbidden', 'You may only revoke your own API keys.', 403);
    }
    if (!sheetsRevokeApiKey($keyId, $actor['id'])) {
        sheetsApiError('api_key.already_revoked', 'API key is already revoked.', 409);
    }
    sheetsAuditLog($actor['id'], 'api_key.revoke', 'api_key', $keyId, ['user_id' => (int)$row['user_id']]);
    sheetsApiSuccess(['revoked' => true, 'key_id' => $keyId]);
} catch (SheetsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    sheetsApiError('server.error', 'Internal server error.', 500);
}
