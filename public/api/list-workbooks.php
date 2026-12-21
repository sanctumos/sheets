<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $list = sheetsListWorkbooks([
        'include_trashed' => sheetsInputBool($_GET['include_trashed'] ?? false),
        'trashed_only' => sheetsInputBool($_GET['trashed_only'] ?? false),
        'limit' => $_GET['limit'] ?? null,
        'offset' => $_GET['offset'] ?? null,
        'include_share' => true,
    ]);
    sheetsApiSuccess(['workbooks' => $list], ['count' => count($list)]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
