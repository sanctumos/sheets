<?php
// Sanctum Sheets - Proposals inbox (VISUAL-SPEC §9): one card at a time, oldest first; `?wb={id}` filters to one
// workbook. Accept / Reject / their Undo toasts and "Tell {agent} why" POST here (JSON in form fields, JSON out;
// session + CSRF) from /assets/js/proposals.js; Edit & Accept opens /admin/workbook.php?id=…&proposal={id}.
// No bulk anything (§9.4). All HTML lives in public/includes/proposals_ui.php.
require_once __DIR__ . '/../includes/proposals_ui.php';

$user = sheetsRequirePage();
$db = sheetsGetDb();

if (sheetsIsPost()) {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
    $r = sheetsProposalsPagePost($user, $_POST, sheetsVerifyCsrf(is_string($token) ? $token : null), $db);
    sheetsPageStatus($r['status']);
    if (!sheetsTestMode() && !headers_sent()) {
        header('Content-Type: application/json; charset=utf-8'); // @codeCoverageIgnore
    }
    echo json_encode($r['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return;
}

$data = sheetsProposalsPageData($_GET, $db);
sheetsRenderHeader('Proposals', 'proposals', $user, [
    'db' => $db,
    'context' => ['workbook_id' => $data['filter_wb']['id'] ?? null, 'focused_proposal_id' => $data['pending'][0]['id'] ?? null],
    'drawer' => ['workbook' => false],
]);
echo sheetsRenderProposalsPage($data, $user, $db);
sheetsRenderFooter(['scripts' => ['/assets/js/proposals.js']]);
