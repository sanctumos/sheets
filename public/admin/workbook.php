<?php
// Sanctum Sheets - workbook page, THIN SHELL (P5-1). The §5 grid, toolbar, drawer and record card land in P5-2.
// This page only proves the route: the shell with data-sheet-mode="grid", the §2.3 context (ids and the version, never
// content), the workbook title, and for a trashed workbook the muted "In Trash · Restore" banner (§4.3).
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/workbooks.php';

$user = sheetsRequirePage();
$db = sheetsGetDb();
$id = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$wb = $id > 0 ? sheetsGetWorkbook($id, true, $db) : null;
if ($wb === null) {
    sheetsRenderNotFoundPage($user, 'workbook', 'That workbook does not exist.');
    return;
}
$tables = sheetsListTables($wb['id'], $db);
$trashed = $wb['trashed_at'] !== null;

sheetsRenderHeader($wb['title'], 'workbook', $user, [
    'db' => $db,
    'context' => ['workbook_id' => $wb['id'], 'workbook_version' => $wb['version'], 'table_id' => $tables[0]['id'] ?? null],
]);
?>
<section id="sheet-workbook" class="sheet-page" data-workbook-id="<?= (int)$wb['id'] ?>" data-version="<?= (int)$wb['version'] ?>">
  <nav aria-label="Breadcrumb"><ol class="breadcrumb sheet-breadcrumb"><li class="breadcrumb-item"><a href="/admin/index.php">Sheets</a></li><li class="breadcrumb-item active" aria-current="page"><?= sheetsE($wb['title']) ?></li></ol></nav>
  <h1 id="sheet-title" class="sheet-workbook-title"><?= sheetsE($wb['title']) ?></h1>
<?php if ($trashed): ?>
  <div id="sheet-trash-banner" class="sheet-banner" role="status">
    <span>In Trash</span> <span aria-hidden="true">·</span>
    <form method="post" action="/admin/index.php" class="sheet-inline-form">
      <?= sheetsCsrfField() ?>
      <input type="hidden" name="action" value="restore_workbook">
      <input type="hidden" name="workbook_id" value="<?= (int)$wb['id'] ?>">
      <input type="hidden" name="return" value="workbook">
      <button type="submit" class="btn btn-link btn-sm p-0 align-baseline">Restore</button>
    </form>
  </div>
<?php endif; ?>
  <p class="sheet-empty" data-placeholder="workbook">The grid editor is not built yet. This workbook has <?= count($tables) ?> <?= count($tables) === 1 ? 'table' : 'tables' ?>.</p>
</section>
<?php sheetsRenderFooter();
