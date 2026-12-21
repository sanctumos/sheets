<?php
require_once __DIR__ . '/../includes/outbox.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    sheetsOutboxRequireAdmin($actor);
    sheetsApiSuccess(['webhook' => sheetsUpdateWebhook($actor, sheetsApiId($in, 'id', 'webhook_id'), $in)]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
