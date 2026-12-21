<?php
// Sanctum Sheets - companion bridge v1: poll (VISUAL-SPEC §14; pull bridge, never an outbound call or an LLM)
require_once __DIR__ . '/../../../includes/companion_bridge.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsCompanionApiPoll();
} catch (Throwable $e) {
    sheetsCompanionApiHandleException($e);
}
