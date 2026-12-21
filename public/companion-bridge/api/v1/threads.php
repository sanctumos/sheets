<?php
// Sanctum Sheets - companion bridge v1: threads (VISUAL-SPEC §14; pull bridge, never an outbound call or an LLM)
require_once __DIR__ . '/../../../includes/companion_bridge.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsCompanionApiThreads();
} catch (Throwable $e) {
    sheetsCompanionApiHandleException($e);
}
