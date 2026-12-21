<?php
require_once __DIR__ . '/../includes/outbox.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    sheetsOutboxRequireAdmin($actor);
    $id = sheetsApiId(sheetsRequestInput(), 'id', 'webhook_id');
    sheetsDeleteWebhook($actor, $id);
    sheetsApiSuccess(['deleted' => true, 'id' => $id]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
