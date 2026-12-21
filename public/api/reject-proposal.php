<?php
require_once __DIR__ . '/../includes/proposals.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $id = sheetsProposalIdFromInput($in);
    $p = sheetsRejectProposal($actor, $id, $in['review_note'] ?? null);
    sheetsAuditLog($actor['id'], 'proposal.reject', 'proposal', $id, ['workbook_id' => $p['workbook_id'], 'has_note' => $p['review_note'] !== '']);
    sheetsApiSuccess(['proposal' => $p]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
