<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/agent_policies.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    $actor = sheetsRequireApiAuth();
    sheetsRequireAdmin($actor);
    $agentId = sheetsApiId($_GET, 'agent_user_id');
    $workbookId = isset($_GET['workbook_id']) && $_GET['workbook_id'] !== '' ? sheetsApiId($_GET, 'workbook_id') : null;
    $user = sheetsGetUserById($agentId);
    if ($user === null) {
        throw new SheetsNotFoundException('Agent user not found.', 'user.not_found');
    }
    if ($user['account_type'] !== 'agent') {
        throw new SheetsValidationException('Policies apply to agent accounts only.', 'validation.not_agent');
    }
    if ($workbookId !== null) {
        sheetsRequireWorkbook($workbookId, true);
    }
    sheetsApiSuccess([
        'policy' => sheetsGetPolicyRow($agentId, $workbookId),
        'effective_level' => sheetsResolveAgentPolicyLevel($agentId, $workbookId),
        'effective_max_proposals_per_hour' => sheetsResolveAgentMaxProposalsPerHour($agentId, $workbookId),
        'effective_allow_public_share' => sheetsResolveAgentAllowPublicShare($agentId, $workbookId),
    ]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
