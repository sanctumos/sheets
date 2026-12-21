<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/agent_policies.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('POST');
    $actor = sheetsRequireApiAuth();
    sheetsRequireAdmin($actor);
    $in = sheetsRequestInput();
    $agentId = sheetsApiId($in, 'agent_user_id');
    $workbookId = null;
    if (isset($in['workbook_id']) && $in['workbook_id'] !== '') {
        $workbookId = sheetsApiId($in, 'workbook_id');
    }
    $level = is_string($in['level'] ?? null) ? $in['level'] : '';
    $share = null;
    if (array_key_exists('allow_public_share', $in)) {
        $share = filter_var($in['allow_public_share'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($share === null) {
            throw new SheetsValidationException('allow_public_share must be a boolean.', 'validation.invalid_allow_public_share');
        }
    }
    $max = null;
    if (array_key_exists('max_proposals_per_hour', $in)) {
        $v = $in['max_proposals_per_hour'];
        if (!is_int($v) && !(is_string($v) && preg_match('/^\d{1,9}$/', $v) === 1)) {
            throw new SheetsValidationException('max_proposals_per_hour must be an integer from 1 to 1000.', 'validation.invalid_max_proposals_per_hour');
        }
        $max = (int)$v;
    }
    $policy = sheetsSetAgentPolicy($agentId, $workbookId, $level, null, $share, $max);
    sheetsAuditLog($actor['id'], 'agent_policy.set', 'agent_policy', $policy['id'], [
        'agent_user_id' => $agentId, 'workbook_id' => $workbookId, 'level' => $policy['level'],
        'allow_public_share' => $policy['allow_public_share'], 'max_proposals_per_hour' => $policy['max_proposals_per_hour'],
    ]);
    sheetsApiSuccess(['policy' => $policy]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
