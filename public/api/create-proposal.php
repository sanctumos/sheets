<?php
require_once __DIR__ . '/../includes/proposals.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $p = sheetsSubmitProposal($actor, sheetsRequestInput());
    sheetsAuditLog($actor['id'], 'proposal.submit', 'proposal', $p['id'], [
        'workbook_id' => $p['workbook_id'], 'table_id' => $p['table_id'], 'row_id' => $p['row_id'],
        'proposal_type' => $p['proposal_type'], 'base_version' => $p['base_version'], 'cell_count' => count($p['cells']),
    ]);
    sheetsApiSuccess(['proposal' => $p], [], 201);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
