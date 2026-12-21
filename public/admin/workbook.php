<?php
// Sanctum Sheets - the workbook page (VISUAL-SPEC §5): one table's always-editable grid with the other tables as tabs.
//
// Named exception §0.3: the grid is editable the moment it loads. There is NO Edit button, no mode switch and no
// Done. The lease is taken silently by grid.js on the first committed edit and shows only as "{name} is editing" to
// other users (§5.13). A trashed workbook renders read-only (§4.3).
//
// The server renders the chrome and the first window (200 rows, §5.15) of the current personal view (sort / f / hide
// from the URL, §5.9; never persisted), so the page works and is testable without JS; grid.js takes over from the
// JSON data island (#sheet-grid-data) for windowing, editing, selection, paste, undo, filters and the drawer.
//
// POST (PRG, CSRF): trash (⋯ → Move to Trash, Undo toast), duplicate (⋯ → Duplicate workbook), name_version
// (⋯ → Name this version…, a note up to 200 characters).
//
// Edit & Accept (§5.12, §9.3): `?proposal={id}` opens that pending proposal's table and row with the record card
// prefilled as an UNSAVED draft (grid.js); its primary reads `Save & Accept`, Discard returns to Proposals.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/grid.php';
require_once __DIR__ . '/../includes/sharing.php';
require_once __DIR__ . '/../includes/proposals_ui.php';

$user = sheetsRequirePage();
$db = sheetsGetDb();

// ------------------------------------------------------------------ POST actions
if (sheetsIsPost()) {
    $id = (int)($_POST['id'] ?? 0);
    $back = '/admin/workbook.php?id=' . $id;
    if (!sheetsPostCsrfOk()) {
        sheetsFlash('danger', 'Your session expired. Please try again.');
        sheetsRedirect($id > 0 ? $back : '/admin/index.php', 303);
    }
    $ret = sheetsSafeNextPath($_POST['return'] ?? null, $back);
    try {
        sheetsRequireCanonicalWrite($user, $id, $db);
        switch ((string)($_POST['action'] ?? '')) {
            case 'trash':
                $wb = sheetsTrashWorkbook($id, $user['id'], null, $db);
                sheetsAuditLog($user['id'], 'workbook.trash', 'workbook', $id, ['via' => 'admin'], null, $db);
                sheetsFlash('success', 'Moved “' . $wb['title'] . '” to Trash.', ['action' => '/admin/index.php', 'fields' => ['action' => 'restore_workbook', 'workbook_id' => $id]]);
                $ret = '/admin/index.php';
                break;
            case 'duplicate':
                $copy = sheetsDuplicateWorkbook($id, $user['id'], $db);
                sheetsAuditLog($user['id'], 'workbook.duplicate', 'workbook', $copy['id'], ['from' => $id, 'via' => 'admin'], null, $db);
                sheetsFlash('success', 'Duplicated as “' . $copy['title'] . '”.');
                $ret = '/admin/workbook.php?id=' . $copy['id'];
                break;
            case 'name_version':
                $note = trim((string)($_POST['note'] ?? ''));
                if ($note === '' || mb_strlen($note) > 200) {
                    throw new SheetsValidationException('Name the version in 1 to 200 characters.', 'validation.invalid_note');
                }
                $out = sheetsSnapshotWorkbook($id, ['change_summary' => $note], $user['id'], $db);
                sheetsAuditLog($user['id'], 'workbook.snapshot', 'workbook', $id, ['version' => $out['revision']['version'], 'via' => 'admin'], null, $db);
                sheetsFlash('success', 'Saved v' . $out['revision']['version'] . ' “' . $note . '”.');
                break;
            default:
                throw new InvalidArgumentException('Unknown action.');
        }
    } catch (SheetsDomainException | InvalidArgumentException $e) {
        sheetsFlash('danger', $e->getMessage());
    }
    sheetsRedirect($ret, 303);
}

// ------------------------------------------------------------------ view data
$id = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$wb = $id > 0 ? sheetsGetWorkbook($id, true, $db) : null;
if ($wb === null) {
    sheetsRenderNotFoundPage($user, 'workbook', 'That workbook does not exist.');
    return;
}
$trashed = $wb['trashed_at'] !== null;
$tables = sheetsListTables($wb['id'], $db);
$slug = is_string($_GET['t'] ?? null) ? strtolower($_GET['t']) : '';
$table = null;
foreach ($tables as $t) {
    if ($t['slug'] === $slug) {
        $table = $t;
    }
}
// Edit & Accept: the proposal's table (and row) win over `t` / `row`.
$review = null;
if (isset($_GET['proposal'])) {
    $review = $trashed ? null : sheetsEditAcceptReview($_GET['proposal'], $wb['id'], $db);
    if ($review === null) {
        sheetsFlash('warning', 'That proposal is no longer waiting for review.');
    }
}
foreach ($tables as $t) {
    if ($review !== null && $t['id'] === $review['table_id']) {
        $table = $t;
    }
}
// A search hit (§15) links by row id (never a row number): open that row's table.
$jumpRowId = $review !== null ? $review['row_id'] : (isset($_GET['row']) && ctype_digit((string)$_GET['row']) ? (int)$_GET['row'] : null);
$jumpRow = $jumpRowId !== null ? sheetsGetRow($jumpRowId, $db) : null;
foreach ($tables as $t) {
    if ($jumpRow !== null && $t['id'] === $jumpRow['table_id']) {
        $table = $t;
    }
}
$jumpRow = $table !== null && $jumpRow !== null && $jumpRow['table_id'] === $table['id'] ? $jumpRow : null;
$table ??= $tables[0] ?? null; // a missing or unknown `t` opens the first table (grid.js rewrites the URL, §1)
$columns = $table === null ? [] : sheetsListColumns($table['id'], $db);
$view = sheetsGridView($columns, (string)($_SERVER['QUERY_STRING'] ?? ''));
$visible = array_values(array_filter($columns, static fn(array $c): bool => !in_array($c['slug'], $view['hide'], true)));
$window = $table === null ? ['rows' => [], 'errors' => [], 'total' => 0, 'matched' => 0]
    : sheetsGridWindow($table['id'], ['limit' => SHEETS_QUERY_DEFAULT_LIMIT, 'offset' => 0, 'sort' => $view['sort'], 'f' => $view['f']], $db);
$filterActive = $view['f'] !== [];
$sortInfo = null;
if ($view['sort'] !== null) {
    $desc = str_starts_with($view['sort'], '-');
    $sortInfo = ['column' => strtolower(ltrim($view['sort'], '-')), 'direction' => $desc ? 'desc' : 'asc'];
}
$isNew = ($_GET['new'] ?? '') === '1' && !$trashed;
$pendingHere = $trashed ? 0 : sheetsPendingProposalsForWorkbook($wb['id'], $db);
$leaseName = sheetsLeaseLineName($wb, $user['id'], $db);
$share = sheetsGetShare($db, $wb['id']);
$humans = sheetsListUsers([], $db);
$people = [];
foreach ($humans as $h) {
    $people[(string)$h['id']] = (string)($h['display_name'] !== '' ? $h['display_name'] : $h['username']);
}
$firstRow = $window['rows'][0] ?? null;
$firstCol = $visible[0] ?? null;

// The JSON data island for grid.js (ids, names and values the page already shows; never in the companion context).
$data = [
    'workbook' => ['id' => $wb['id'], 'version' => $wb['version'], 'title' => $wb['title'], 'slug' => $wb['slug'], 'trashed' => $trashed],
    'user' => ['id' => $user['id']],
    'table' => $table === null ? null : ['id' => $table['id'], 'slug' => $table['slug'], 'name' => $table['name']],
    'tables' => array_map(static fn(array $t): array => ['id' => $t['id'], 'slug' => $t['slug'], 'name' => $t['name'], 'row_count' => $t['row_count'], 'pending' => sheetsPendingProposalsForTable($t['id'], $db)], $tables),
    'columns' => array_map(static fn(array $c): array => $c + ['formula_display' => $c['formula'] === null ? null : sheetsFormulaDisplay($c['formula'], $columns)], $columns),
    'view' => ['sort' => $view['sort'], 'f' => $view['f'], 'hide' => $view['hide'], 'dropped' => $view['dropped']],
    'rows' => $window['rows'],
    'errors' => (object)$window['errors'],
    'total' => $window['total'],
    'matched' => $window['matched'],
    'people' => (object)$people,
    'lease' => ['active' => $wb['lease']['active'], 'locked_by' => $wb['lease']['locked_by']],
    'new' => $isNew,
    'jump' => $jumpRow === null ? null : ['row_id' => $jumpRow['id'], 'column_id' => isset($_GET['col']) && ctype_digit((string)$_GET['col']) ? (int)$_GET['col'] : null],
    'limits' => ['window' => SHEETS_QUERY_DEFAULT_LIMIT, 'paste_rows' => SHEETS_PASTE_MAX_ROWS, 'large_change' => SHEETS_LARGE_CHANGE_CELLS, 'undo_depth' => 100],
    'share' => ['active' => $share['share_active'] ?? false, 'url' => $share['share_url'] ?? null, 'expires_at' => $share['share_expires_at'] ?? null],
    'pending_proposals' => $pendingHere,
    'review' => $review,
];
$json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

sheetsRenderHeader($wb['title'], 'workbook', $user, [
    'db' => $db,
    'context' => ['workbook_id' => $wb['id'], 'workbook_version' => $wb['version'], 'table_id' => $table['id'] ?? null,
        'row_id' => $review['row_id'] ?? $firstRow['id'] ?? null, 'column_id' => $firstCol['id'] ?? null, 'filter_active' => $filterActive,
        'focused_proposal_id' => $review['id'] ?? null],
    'new_row' => !$trashed && $table !== null,
    'menu_workbook' => true,
    'drawer' => ['workbook' => true, 'trashed' => $trashed],
]);
$tableUrl = static fn(array $t): string => '/admin/workbook.php?id=' . $wb['id'] . '&t=' . rawurlencode($t['slug']);
$hiddenCount = count($columns) - count($visible);
?>
<section id="sheet-workbook" class="sheet-page" data-workbook-id="<?= (int)$wb['id'] ?>" data-version="<?= (int)$wb['version'] ?>">
  <header class="sheet-wb-header">
    <div class="sheet-wb-titlebar">
      <a class="sheet-wb-crumb" href="/admin/index.php">Sheets</a><span class="sheet-wb-crumb-sep" aria-hidden="true">/</span>
      <h1 id="sheet-title" class="sheet-workbook-title"<?= $isNew ? ' hidden' : '' ?>><?= sheetsE($wb['title']) ?></h1>
<?php if (!$trashed): ?>
      <form id="sheet-title-form" class="sheet-title-form"<?= $isNew ? '' : ' hidden' ?>>
        <label class="visually-hidden" for="sheet-title-input">Workbook title</label>
        <input id="sheet-title-input" class="form-control form-control-sm sheet-title-input" value="<?= sheetsE($wb['title']) ?>" maxlength="300" autocomplete="off" spellcheck="false"<?= $isNew ? ' autofocus data-new="1"' : '' ?>>
      </form>
<?php endif; ?>
      <span id="sheet-save-state" class="sheet-save-state" role="status" aria-live="polite">Saved</span>
      <span id="sheet-lease-line" class="sheet-lease-line"<?= $leaseName === null ? ' hidden' : '' ?>><?= $leaseName === null ? '' : sheetsE($leaseName) . ' is editing' ?></span>
<?php if ($table !== null): ?>
      <label class="visually-hidden" for="sheet-table-select">Table</label>
      <select id="sheet-table-select" class="form-select form-select-sm sheet-table-select">
<?php foreach ($tables as $t): ?>
        <option value="<?= sheetsE($tableUrl($t)) ?>"<?= $t['id'] === $table['id'] ? ' selected' : '' ?>><?= sheetsE($t['name']) ?></option>
<?php endforeach; ?>
<?php if (!$trashed): ?>
        <option value="new-table">New table</option>
<?php endif; ?>
      </select>
<?php endif; ?>
    </div>
    <div class="sheet-wb-actions">
      <button type="button" class="btn btn-sm btn-outline-secondary sheet-icon-btn" id="sheet-drawer-btn" aria-controls="sheet-drawer" aria-label="Open the row and history drawer" title="Row and history">⧉</button>
<?php if (!$trashed): ?>
      <button type="button" class="btn btn-sm btn-outline-secondary" id="sheet-share-btn" data-bs-toggle="modal" data-bs-target="#sheet-share-modal">Share</button>
<?php endif; ?>
      <div class="dropdown">
        <button type="button" class="btn btn-sm btn-outline-secondary sheet-icon-btn" id="sheet-more-btn" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More workbook actions">⋯</button>
        <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="sheet-more-btn">
<?php if (!$trashed): ?>
          <li><button type="button" class="dropdown-item" data-wb-action="name-version" data-bs-toggle="modal" data-bs-target="#sheet-name-version-modal">Name this version…</button></li>
<?php endif; ?>
          <li><button type="button" class="dropdown-item" data-wb-action="history">History</button></li>
<?php if (!$trashed): ?>
          <li><form method="post" action="/admin/workbook.php" class="m-0"><?= sheetsCsrfField() ?><input type="hidden" name="action" value="duplicate"><input type="hidden" name="id" value="<?= (int)$wb['id'] ?>"><button type="submit" class="dropdown-item" data-wb-action="duplicate">Duplicate workbook</button></form></li>
          <li><hr class="dropdown-divider"></li>
          <li><form method="post" action="/admin/workbook.php" class="m-0"><?= sheetsCsrfField() ?><input type="hidden" name="action" value="trash"><input type="hidden" name="id" value="<?= (int)$wb['id'] ?>"><button type="submit" class="dropdown-item sheet-danger-link" data-wb-action="trash">Move to Trash</button></form></li>
<?php endif; ?>
        </ul>
      </div>
<?php if (!$trashed && $table !== null): ?>
      <button type="button" class="btn btn-sm btn-primary" id="sheet-add-row" data-action="add-row" aria-keyshortcuts="Control+Enter Meta+Enter">+ Row</button>
<?php endif; ?>
    </div>
  </header>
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
  <?= sheetsProposalsBanner($wb['id'], $pendingHere) . "\n" ?>
  <div id="sheet-conflict-banner" class="sheet-conflict-banner" role="alert" data-row-id="" hidden></div>
  <div id="sheet-structure-banner" class="sheet-conflict-banner" role="alert" hidden></div>
<?php if ($table === null): ?>
  <div class="sheet-empty-wb">
    <p class="sheet-empty" data-empty="workbook">This workbook has no tables yet.</p>
<?php if (!$trashed): ?>
    <button type="button" class="btn btn-primary" data-action="new-table">New table</button>
    <a class="btn btn-outline-secondary" href="/admin/import.php?mode=table&amp;wb=<?= (int)$wb['id'] ?>">Import CSV as new table</a>
<?php endif; ?>
  </div>
<?php else: ?>
  <div id="sheet-toolbar" class="sheet-toolbar" role="toolbar" aria-label="Grid" aria-controls="sheet-grid">
    <button type="button" class="sheet-tb-btn" id="sheet-undo" aria-label="Undo cell edit" title="Undo cell edit (⌘Z / Ctrl+Z)" aria-keyshortcuts="Meta+Z Control+Z" disabled>↶</button>
    <button type="button" class="sheet-tb-btn" id="sheet-redo" aria-label="Redo cell edit" title="Redo cell edit (⌘⇧Z / Ctrl+Shift+Z / Ctrl+Y)" aria-keyshortcuts="Meta+Shift+Z Control+Shift+Z Control+Y" disabled>↷</button>
    <input id="sheet-namebox" class="sheet-namebox" aria-label="Cell address" autocomplete="off" spellcheck="false" value="<?= $firstRow !== null && $firstCol !== null ? 'A1' : '' ?>">
    <span class="sheet-fx-label" aria-hidden="true">fx</span>
    <div class="sheet-fx-wrap">
      <input id="sheet-fx" class="sheet-fx-input" aria-label="Cell value" autocomplete="off" spellcheck="false"<?= $trashed ? ' readonly' : '' ?>>
      <output class="sheet-fx-output" aria-label="Formula" hidden></output>
      <button type="button" class="btn btn-link btn-sm sheet-fx-edit" hidden>Edit formula</button>
    </div>
    <div class="sheet-tb-view" data-tb="view">
      <button type="button" class="sheet-tb-word" id="sheet-filter-btn" aria-haspopup="dialog">Filter</button><span aria-hidden="true">·</span>
      <button type="button" class="sheet-tb-word" id="sheet-sort-btn" aria-haspopup="dialog">Sort</button><span aria-hidden="true"<?= $hiddenCount > 0 ? '' : ' hidden' ?> data-hidden-sep>·</span>
      <button type="button" class="sheet-tb-word" id="sheet-hidden-btn" aria-haspopup="dialog"<?= $hiddenCount > 0 ? '' : ' hidden' ?>><?= $hiddenCount ?> hidden</button>
    </div>
    <div class="sheet-tb-view" data-tb="rows" hidden>
      <button type="button" class="sheet-tb-word sheet-danger-link" id="sheet-delete-rows">Delete rows</button><span aria-hidden="true">·</span>
      <button type="button" class="sheet-tb-word" id="sheet-delete-cancel">Cancel</button>
    </div>
  </div>
<?php if ($filterActive): ?>
  <div id="sheet-filter-chips" class="sheet-filter-chips" aria-label="Active filters"></div>
<?php endif; ?>
  <div id="sheet-grid-scroll" class="sheet-grid-scroll">
    <table id="sheet-grid" class="sheet-grid" role="grid" data-table-id="<?= (int)$table['id'] ?>" aria-rowcount="<?= (int)$window['matched'] + 1 ?>" aria-colcount="<?= count($visible) + 1 ?>" aria-multiselectable="true"<?= $trashed ? ' aria-readonly="true"' : '' ?> aria-label="<?= sheetsE($table['name']) ?>">
      <thead><tr role="row" aria-rowindex="1">
        <th class="sheet-gutter sheet-corner" scope="col"><span class="visually-hidden">Row</span></th>
<?php foreach ($visible as $i => $c): ?>
        <?= sheetsGridHeaderCellHtml($c, $i, $sortInfo) . "\n" ?>
<?php endforeach; ?>
        <th class="sheet-col-add"><?php if (!$trashed): ?><button type="button" class="sheet-col-add__btn" id="sheet-col-add-btn" aria-label="Add column" aria-haspopup="dialog">+</button><?php endif; ?></th>
      </tr></thead>
      <tbody>
<?php foreach ($window['rows'] as $i => $r): ?>
        <?= sheetsGridRowHtml($r, $i, $visible, $window['errors'][$r['id']] ?? [], $trashed, $i === 0 && $firstCol !== null ? $firstCol['id'] : null) . "\n" ?>
<?php endforeach; ?>
<?php if (!$trashed): ?>
        <tr class="sheet-row-add"><th class="sheet-gutter" scope="row"><button type="button" class="sheet-row-add__btn" data-action="add-row" aria-label="Add row" tabindex="-1">+</button></th><td colspan="<?= count($visible) + 1 ?>" aria-hidden="true"></td></tr>
<?php endif; ?>
      </tbody>
    </table>
  </div>
  <div id="sheet-footer" class="sheet-footer">
    <span id="sheet-rowcount" class="sheet-rowcount"><?php if ($filterActive): ?><?= number_format($window['matched']) ?> of <?= number_format($window['total']) ?> rows · <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-action="clear-filter">Clear filter</button><?php else: ?><?= number_format($window['total']) ?> <?= $window['total'] === 1 ? 'row' : 'rows' ?><?php endif; ?></span>
    <div class="sheet-footer__aggs" data-footer-aggs></div>
  </div>
  <nav id="sheet-tabs" class="sheet-tabs" role="tablist" aria-label="Tables">
<?php foreach ($tables as $t): $on = $t['id'] === $table['id']; ?>
    <span class="sheet-tab-wrap<?= $on ? ' is-active' : '' ?>"><a class="sheet-tab" role="tab" href="<?= sheetsE($tableUrl($t)) ?>" data-table-id="<?= (int)$t['id'] ?>" aria-selected="<?= $on ? 'true' : 'false' ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= sheetsE($t['name']) ?></a><?php if (!$trashed): ?><button type="button" class="sheet-tab__menu" data-table-id="<?= (int)$t['id'] ?>" aria-label="<?= sheetsE($t['name']) ?> table menu" aria-haspopup="menu">▾</button><?php endif; ?></span>
<?php endforeach; ?>
<?php if (!$trashed): ?>
    <button type="button" class="sheet-tab-add" id="sheet-tab-add" aria-label="Add a table" aria-haspopup="menu">+</button>
<?php endif; ?>
  </nav>
<?php endif; ?>
</section>
<script type="application/json" id="sheet-grid-data"><?= $json ?></script>
<?php if (!$trashed): ?>
<div class="modal fade" id="sheet-share-modal" tabindex="-1" aria-labelledby="sheet-share-title" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header"><h2 class="modal-title h5" id="sheet-share-title">Share “<?= sheetsE($wb['title']) ?>”</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <ol class="sheet-share-facts" data-share-facts>
        <li>Anyone with the link sees the current version of every table.</li>
        <li>Everyone with the link sees <strong>every column</strong>. <span class="sheet-muted">Hiding a column only hides it for you.</span></li>
        <li>Proposals and history are never shared.</li>
      </ol>
      <div data-share-off<?= !empty($share['share_active']) ? ' hidden' : '' ?>>
        <fieldset class="sheet-share-expiry">
          <legend class="sheet-share-expiry__legend">Link expires</legend>
          <div class="btn-group" role="group">
            <input type="radio" class="btn-check" name="share_expiry" id="share-exp-never" value="" checked><label class="btn btn-sm btn-outline-secondary" for="share-exp-never">Never</label>
            <input type="radio" class="btn-check" name="share_expiry" id="share-exp-7" value="168"><label class="btn btn-sm btn-outline-secondary" for="share-exp-7">7 days</label>
            <input type="radio" class="btn-check" name="share_expiry" id="share-exp-30" value="720"><label class="btn btn-sm btn-outline-secondary" for="share-exp-30">30 days</label>
          </div>
        </fieldset>
        <button type="button" class="btn btn-primary" id="sheet-share-create">Create link</button>
      </div>
      <div data-share-on<?= empty($share['share_active']) ? ' hidden' : '' ?>>
        <label class="form-label" for="sheet-share-url">Link</label>
        <div class="sheet-share-url-row">
          <input id="sheet-share-url" class="form-control form-control-sm" readonly value="<?= sheetsE((string)($share['share_url'] ?? '')) ?>">
          <button type="button" class="btn btn-sm btn-primary" id="sheet-share-copy">Copy link</button>
        </div>
        <p class="sheet-muted mt-2 mb-2" id="sheet-share-expires">Expires: <?= empty($share['share_expires_at']) ? 'Never' : sheetsE(sheetsShortDate($share['share_expires_at'])) ?></p>
        <button type="button" class="btn btn-link btn-sm p-0 sheet-danger-link" id="sheet-share-off">Turn off link</button>
        <span class="sheet-share-confirm" data-share-confirm hidden>Turn off the link? People who have it lose access. <button type="button" class="btn btn-sm btn-danger" id="sheet-share-off-go">Turn off</button> <button type="button" class="btn btn-sm btn-outline-secondary" id="sheet-share-off-cancel">Cancel</button></span>
      </div>
      <p class="sheet-share-error" role="alert" hidden></p>
    </div>
  </div></div>
</div>
<div class="modal fade" id="sheet-name-version-modal" tabindex="-1" aria-labelledby="sheet-name-version-title" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <form method="post" action="/admin/workbook.php">
      <?= sheetsCsrfField() ?>
      <input type="hidden" name="action" value="name_version"><input type="hidden" name="id" value="<?= (int)$wb['id'] ?>">
      <input type="hidden" name="return" value="" data-return-here>
      <div class="modal-header"><h2 class="modal-title h5" id="sheet-name-version-title">Name this version</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body"><label class="form-label" for="sheet-version-note">Note</label><input class="form-control" id="sheet-version-note" name="note" maxlength="200" required placeholder="e.g. Before the Q4 cleanup"></div>
      <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save version</button></div>
    </form>
  </div></div>
</div>
<?php endif; ?>
<div id="sheet-popover" class="sheet-popover" role="dialog" aria-modal="false" hidden></div>
<?php sheetsRenderFooter(['scripts' => ['/assets/js/grid.js', '/assets/js/grid-panels.js']]);
