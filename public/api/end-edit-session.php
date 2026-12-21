<?php
require_once __DIR__ . '/../includes/revisions.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    $in = sheetsRequestInput();
    $wbId = sheetsApiId($in, 'workbook_id');
    sheetsRequireCanonicalWrite($actor, $wbId);
    // Session end (VISUAL-SPEC §8.1 item 1): 5 minutes idle or pagehide (sent with navigator.sendBeacon, so the CSRF
    // token travels as the csrf_token form field). Cuts "Edited {n} cells in {table}" only when row writes exist
    // since the latest revision, and releases the caller's own lease.
    $out = sheetsEndEditSession($wbId, $actor['id']);
    if ($out['revision'] !== null) {
        sheetsAuditLog($actor['id'], 'workbook.session_end', 'workbook', $wbId, ['version' => $out['revision']['version']]);
    }
    sheetsApiSuccess(['revision' => $out['revision'], 'workbook' => $out['workbook']]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
