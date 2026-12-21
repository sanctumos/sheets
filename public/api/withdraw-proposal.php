<?php
require_once __DIR__ . '/../includes/proposals.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $id = sheetsProposalIdFromInput(sheetsRequestInput());
    $p = sheetsWithdrawProposal($actor, $id);
    sheetsAuditLog($actor['id'], 'proposal.withdraw', 'proposal', $id, ['workbook_id' => $p['workbook_id']]);
    sheetsApiSuccess(['proposal' => $p]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
