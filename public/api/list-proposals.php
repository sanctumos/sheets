<?php
require_once __DIR__ . '/../includes/proposals.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $proposals = sheetsListProposals($_GET);
    sheetsApiSuccess(['proposals' => $proposals], ['count' => count($proposals)]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
