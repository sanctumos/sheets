<?php
require_once __DIR__ . '/../includes/outbox.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    sheetsApiSuccess(['webhook' => sheetsCreateWebhook($actor, sheetsRequestInput())], [], 201);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
