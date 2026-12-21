<?php
require_once __DIR__ . '/../includes/outbox.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $events = sheetsListOutboxEvents($_GET);
    sheetsApiSuccess(['events' => $events], ['count' => count($events), 'last_id' => $events ? end($events)['id'] : null]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
