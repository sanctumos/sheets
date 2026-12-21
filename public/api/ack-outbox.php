<?php
require_once __DIR__ . '/../includes/outbox.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    if (is_array($in['event_id'] ?? null) || is_array($in['id'] ?? null)) {
        throw new SheetsValidationException('Ack one event per request.', 'validation.missing_event_id');
    }
    $id = sheetsApiId($in, 'event_id', 'id');
    sheetsApiSuccess(['event' => sheetsAckOutboxEvent($id, (int)$actor['id'])]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
