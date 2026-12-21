<?php
require_once __DIR__ . '/../includes/outbox.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    $actor = sheetsRequireApiAuth();
    $hooks = sheetsListWebhooks($actor);
    sheetsApiSuccess(['webhooks' => $hooks], ['count' => count($hooks)]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
