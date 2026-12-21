<?php
// Sanctum Sheets - Agents (VISUAL-SPEC §11, L25, L10): one row per agent account with the Active switch, last
// activity, the 3-segment level control `Read-only · Propose · Full control` (enum read_only | propose | full_manage)
// and its exact sentence, `Scope ▾` (max_proposals_per_hour, allow_public_share) and an explicit, audit-logged
// `Save policy`. The screen edits the all-workbooks policy (workbook_id IS NULL); per-workbook overrides stay API-only.
require_once __DIR__ . '/../includes/proposals_ui.php';

$user = sheetsRequirePage();
$db = sheetsGetDb();

if (sheetsIsPost()) {
    sheetsRedirect(sheetsAgentsPagePost($user, $_POST, $db), 303);
    return;
}

$rows = sheetsAgentRows($db);
$canEdit = ($user['role'] ?? '') === 'admin';

sheetsRenderHeader('Agents', 'agents', $user, ['db' => $db, 'drawer' => ['workbook' => false]]);
?>
<div class="sheet-page sheet-agents-page" id="sheet-agents" data-full-confirm="<?= sheetsE(SHEETS_FULL_CONTROL_CONFIRM) ?>">
  <div class="page-header">
    <div>
      <h1 class="page-header__title">Agents</h1>
      <p class="page-header__subtitle sheet-muted">What each agent account may do across all workbooks.</p>
    </div>
  </div>
<?php if ($rows === []): ?>
  <p class="sheet-empty" data-empty="agents">No agent accounts yet. New agents start at Propose.</p>
<?php else: ?>
  <div class="sheet-agent-list">
<?php foreach ($rows as $r) { echo sheetsRenderAgentRow($r, $canEdit); } ?>
  </div>
<?php endif; ?>
</div>
<?php sheetsRenderFooter(['scripts' => ['/assets/js/agents.js']]);
