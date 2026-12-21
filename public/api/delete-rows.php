<?php
require_once __DIR__ . '/../includes/grid.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $tableId = sheetsApiId($in, 'table_id');
    $wbId = sheetsEntityWorkbookId('table', $tableId, true);
    sheetsRequireCanonicalWrite($actor, $wbId);
    // Whole-row delete (VISUAL-SPEC §5.5): n > 1 cuts a revision first; dry_run counts for the confirm sentence.
    $out = sheetsDeleteRows($tableId, $in, $actor['id']);
    if (!$out['dry_run']) {
        sheetsAuditLog($actor['id'], 'rows.delete', 'table', $tableId, [
            'workbook_id' => $wbId, 'rows' => $out['deleted'], 'discarded_proposals' => $out['pending_proposals'],
            'revision_before' => $out['revision_before']['version'] ?? null,
        ]);
    }
    sheetsApiSuccess($out);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
