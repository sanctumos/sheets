<?php
// Sanctum Sheets - full-screen "Ask {name}" page (VISUAL-SPEC §14). 404 unless SHEETS_COMPANION_ENABLED. A centered chat
// column (max 760px), the same skin and nav, no bubble, no bottom bar (§3.2). `?ctx=` carries the §2.3 context from
// `⤢ Expand`; only the eight locked keys survive (sheetsCompanionContext) and `page` becomes `companion`. The chat boots
// from /assets/js/companion.js and talks to /companion-bridge/api/v1/*.php; this page never calls an LLM.
require_once __DIR__ . '/../includes/layout.php';

$user = sheetsRequirePage();
if (!sheetsCompanionEnabled()) {
    sheetsRenderNotFoundPage($user, 'companion');
    return;
}
$label = sheetsCompanionLabel();
$raw = isset($_GET['ctx']) && is_string($_GET['ctx']) && strlen($_GET['ctx']) < 2000 ? json_decode($_GET['ctx'], true) : null;
$ctx = is_array($raw) ? $raw : [];
$ctx['page'] = 'companion';

sheetsRenderHeader($label, 'companion', $user, ['context' => $ctx]);
?>
<div class="sheet-page sheet-companion-page">
  <div class="page-header"><div><h1 class="page-header__title"><?= sheetsE($label) ?></h1></div></div>
  <div id="sheet-companion-app" class="sheet-companion-mount" data-companion-mount data-companion-mode="page" data-companion-name="<?= sheetsE(sheetsCompanionName()) ?>"></div>
</div>
<?php sheetsRenderFooter();
