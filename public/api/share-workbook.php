<?php
require_once __DIR__ . '/../includes/sharing.php';
require_once __DIR__ . '/../includes/rate_limit.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $db = sheetsGetDb();
    $in = sheetsRequestInput();
    $wbId = sheetsApiId($in, 'workbook_id');
    sheetsRequireUserHourlyLimit($db, 'share', (int)$actor['id']);
    // Creates the link, or rotates it (new token) when one exists.
    $share = sheetsEnableShare($db, $actor, $wbId, [
        'expires_at' => $in['expires_at'] ?? null,
        'expires_in_hours' => $in['expires_in_hours'] ?? null,
    ]);
    sheetsApiSuccess(['share' => $share]);
} catch (Throwable $e) {
    sheetsApiHandleExceptionRl($e);
}
