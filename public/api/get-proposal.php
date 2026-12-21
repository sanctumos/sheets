<?php
require_once __DIR__ . '/../includes/proposals.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    sheetsApiSuccess(['proposal' => sheetsGetProposal(sheetsProposalIdFromInput($_GET))]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
