<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/agent_policies.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    $actor = sheetsRequireApiAuth();
    sheetsRequireAdmin($actor);
    $agentId = isset($_GET['agent_user_id']) && $_GET['agent_user_id'] !== '' ? sheetsApiId($_GET, 'agent_user_id') : null;
    $policies = sheetsListAgentPolicies($agentId);
    sheetsApiSuccess(['policies' => $policies], ['count' => count($policies)]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
