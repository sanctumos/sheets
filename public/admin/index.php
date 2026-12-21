<?php
// Sanctum Sheets - Home (VISUAL-SPEC §4): h1 Sheets · `Import CSV` (outline) · `+ New workbook` (primary) · the
// workbook table (Title · Tables · Updated · By, updated_at desc, whole row links) · `Trash (n)` only when non-empty.
// No lease, proposal counts or share state here. Writes are CSRF-protected POST + redirect through the same helpers
// the JSON API uses.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/workbooks.php';

$user = sheetsRequirePage();
$db = sheetsGetDb();

// ------------------------------------------------------------------ POST actions (PRG)
if (sheetsIsPost()) {
    $action = (string)($_POST['action'] ?? '');
    $back = '/admin/index.php';
    if (!sheetsPostCsrfOk()) {
        sheetsFlash('danger', 'Your session expired. Please try again.');
        sheetsRedirect($back, 303);
    }
    $id = (int)($_POST['workbook_id'] ?? 0);
    try {
        switch ($action) {
            case 'new_workbook':
                // §4.2: Untitled workbook + Table 1 + Text column Name + one empty row, one transaction, v1.
                sheetsRequireCanonicalWrite($user, null, $db);
                $title = trim((string)($_POST['title'] ?? ''));
                $made = sheetsCreateWorkbookForUi($user['id'], $title === '' ? null : $title, $db);
                $wb = $made['workbook'];
                sheetsAuditLog($user['id'], 'workbook.create', 'workbook', $wb['id'], ['slug' => $wb['slug'], 'version' => $wb['version'], 'via' => 'admin'], null, $db);
                $back = '/admin/workbook.php?id=' . $wb['id'] . '&new=1';
                break;

            case 'restore_workbook':
                sheetsRequireCanonicalWrite($user, $id, $db);
                $before = sheetsRequireWorkbook($id, true, $db);
                $wb = sheetsRestoreWorkbook($id, $user['id'], $db);
                sheetsAuditLog($user['id'], 'workbook.restore', 'workbook', $id, ['slug' => $wb['slug'], 'version' => $wb['version'], 'via' => 'admin'], null, $db);
                sheetsFlash('success', $wb['slug'] !== $before['slug'] ? 'Restored as ' . $wb['slug'] : 'Restored “' . $wb['title'] . '”.');
                if (($_POST['return'] ?? '') === 'workbook') {
                    $back = '/admin/workbook.php?id=' . $id;
                }
                break;

            case 'delete_workbook':
                sheetsRequireCanonicalWrite($user, $id, $db);
                $wb = sheetsPurgeWorkbook($id, $db);
                sheetsAuditLog($user['id'], 'workbook.delete_forever', 'workbook', $id, ['slug' => $wb['slug'], 'via' => 'admin'], null, $db);
                sheetsFlash('success', 'Deleted “' . $wb['title'] . '” forever.');
                break;

            default:
                throw new InvalidArgumentException('Unknown action.');
        }
    } catch (SheetsDomainException | InvalidArgumentException $e) {
        sheetsFlash('danger', $e->getMessage());
    }
    sheetsRedirect($back, 303);
}

// ------------------------------------------------------------------ view data
$workbooks = sheetsListWorkbooks(['limit' => 500], $db);
$trash = sheetsListWorkbooks(['trashed_only' => true, 'limit' => 500], $db);
usort($trash, static fn(array $a, array $b): int => [(string)$b['trashed_at'], $b['id']] <=> [(string)$a['trashed_at'], $a['id']]);
$people = sheetsUserLabels(array_column($workbooks, 'updated_by_user_id'), $db);

sheetsRenderHeader('Sheets', 'sheets', $user, [
    'db' => $db,
    'context' => ['page' => 'sheets'],
    'back_disabled' => true,
    'new_workbook' => true,
    'drawer' => ['workbook' => false],
]);

$actions = static fn(string $extraClass = ''): string => '<div class="page-header__actions' . $extraClass . '">'
    . '<a class="btn btn-outline-secondary" href="/admin/import.php?mode=workbook" data-import-csv>Import CSV</a>'
    . '<button type="submit" form="sheet-new-form" class="btn btn-primary" data-new-workbook aria-keyshortcuts="N">+ New workbook</button>'
    . '</div>';
?>
<div class="sheet-page">
<form id="sheet-new-form" method="post" action="/admin/index.php" hidden>
  <?= sheetsCsrfField() ?>
  <input type="hidden" name="action" value="new_workbook">
</form>
<div class="page-header">
  <div><h1 class="page-header__title">Sheets</h1></div>
  <?= $actions() ?>
</div>

<section id="sheet-home" class="sheet-section" aria-label="Workbooks">
<?php if ($workbooks === []): ?>
  <p class="sheet-empty" data-empty="home">No workbooks yet.</p>
  <?= $actions(' page-header__actions--start') ?>
<?php else: ?>
  <div class="sheet-table-wrap">
    <table class="table sheet-table sheet-home-table">
      <thead><tr>
        <th scope="col">Title</th>
        <th scope="col" class="sheet-col-num">Tables</th>
        <th scope="col" class="sheet-col-date">Updated</th>
        <th scope="col" class="sheet-col-by">By</th>
      </tr></thead>
      <tbody>
      <?php foreach ($workbooks as $w):
          $by = $people[$w['updated_by_user_id']] ?? ['name' => '—', 'agent' => false];
      ?>
        <tr class="sheet-wb-row" data-workbook-id="<?= (int)$w['id'] ?>">
          <td class="sheet-col-title"><a class="sheet-row-link" href="/admin/workbook.php?id=<?= (int)$w['id'] ?>"><?= sheetsE($w['title']) ?></a></td>
          <td class="sheet-col-num"><?= (int)$w['table_count'] ?></td>
          <td class="sheet-col-date"><?= sheetsTimeTag($w['updated_at']) ?></td>
          <td class="sheet-col-by"><span class="sheet-by"><?= sheetsE($by['name']) ?></span><?= $by['agent'] ? ' ' . sheetsAgentChip() : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
</section>

<?php if ($trash !== []): ?>
<section id="sheet-trash" class="sheet-section" aria-labelledby="sheet-trash-title">
  <h2 class="sheet-section-title" id="sheet-trash-title">Trash (<?= count($trash) ?>)</h2>
  <div class="sheet-table-wrap">
    <table class="table sheet-table">
      <thead><tr>
        <th scope="col">Title</th>
        <th scope="col" class="sheet-col-date">Trashed</th>
        <th scope="col" class="sheet-col-actions"><span class="visually-hidden">Actions</span></th>
      </tr></thead>
      <tbody>
      <?php foreach ($trash as $t): ?>
        <tr class="sheet-trash-row" data-workbook-id="<?= (int)$t['id'] ?>">
          <td class="sheet-col-title"><a href="/admin/workbook.php?id=<?= (int)$t['id'] ?>"><?= sheetsE($t['title']) ?></a></td>
          <td class="sheet-col-date"><time datetime="<?= sheetsE((string)$t['trashed_at']) ?>"><?= sheetsE(sheetsShortDate($t['trashed_at'])) ?></time></td>
          <td class="sheet-col-actions">
            <form method="post" action="/admin/index.php" class="sheet-inline-form">
              <?= sheetsCsrfField() ?>
              <input type="hidden" name="action" value="restore_workbook">
              <input type="hidden" name="workbook_id" value="<?= (int)$t['id'] ?>">
              <button type="submit" class="btn btn-sm btn-outline-secondary">Restore</button>
            </form>
            <form method="post" action="/admin/index.php" class="sheet-inline-form"
                  data-confirm="Delete “<?= sheetsE($t['title']) ?>” forever? Its tables, rows and history are removed and cannot be restored." data-confirm-label="Delete forever">
              <?= sheetsCsrfField() ?>
              <input type="hidden" name="action" value="delete_workbook">
              <input type="hidden" name="workbook_id" value="<?= (int)$t['id'] ?>">
              <button type="submit" class="btn btn-sm btn-link sheet-danger-link">Delete forever</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>
</div>
<?php sheetsRenderFooter();
