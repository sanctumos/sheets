<?php
// Sanctum Sheets - proposals queue, THIN SHELL (P5-1). Cards and Accept / Reject land in P5-3 (§9).
require_once __DIR__ . '/../includes/layout.php';

$user = sheetsRequirePage();
$db = sheetsGetDb();
$n = sheetsPendingProposalCount($db);
$wb = isset($_GET['wb']) && ctype_digit((string)$_GET['wb']) ? (int)$_GET['wb'] : null;
sheetsRenderPlaceholderPage($user, 'proposals', 'Proposals',
    'The review screen is not built yet. ' . ($n === 0 ? 'No proposals are waiting.' : $n . ' ' . ($n === 1 ? 'proposal is' : 'proposals are') . ' waiting.'),
    ['db' => $db, 'pending' => $n, 'context' => ['workbook_id' => $wb]]);
