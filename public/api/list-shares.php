<?php
require_once __DIR__ . '/../includes/sharing.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $items = sheetsListShares(sheetsGetDb());
    sheetsApiSuccess(['shares' => $items], ['count' => count($items)]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
