<?php
require_once __DIR__ . '/../includes/proposals.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $id = sheetsProposalIdFromInput($in);
    // Edit & Accept (§9.3): `cells` (+ expected_version = live row version) are the human's values instead of the proposal's.
    $edited = array_key_exists('cells', $in) ? ['cells' => $in['cells'], 'expected_version' => $in['expected_version'] ?? null] : null;
    $r = sheetsAcceptProposal($actor, $id, $edited);
    sheetsAuditLog($actor['id'], 'proposal.accept', 'proposal', $id, [
        'workbook_id' => $r['workbook']['id'], 'version' => $r['workbook']['version'], 'row_id' => $r['row']['id'],
        'row_version' => $r['row']['version'], 'edited' => $edited !== null,
    ]);
    sheetsApiSuccess($r);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
