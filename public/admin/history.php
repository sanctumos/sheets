<?php
// Sanctum Sheets - revision History (VISUAL-SPEC §8.3, §8.4; L8, L9).
//
//   GET  ?wb={id}[&a={v}&b={v}]          the compare screen: revisions table with A/B radios, the unclamped
//                                         table.sheet-diff grouped by table, primary `Restore as v{n+1}` for A.
//   GET  ?wb={id}&fragment=list           HTML fragment for the drawer's History tab list (no shell).
//   GET  ?wb={id}&fragment=diff&a={v}     HTML fragment: summary line, diff v{a} → current clamped at 24 lines,
//                                         `⤢ Full diff`, and `Restore as v{n+1}` (btn-outline, no confirm).
//   POST action=restore (wb, version, expected_version?, return=workbook|history) → PRG with an Undo toast.
//
// "Current" is always the LIVE workbook (see sheetsHistorySnapshot). Restore is whole-workbook only; there is no
// per-table restore and no confirm (the pre-restore revision + Undo make it safe).
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/history.php';
require_once __DIR__ . '/../includes/agent_policies.php';

$user = sheetsRequirePage();
$db = sheetsGetDb();
$digits = static function (mixed $v): ?int {
    $s = is_int($v) ? (string)$v : (is_string($v) ? $v : '');
    return $s !== '' && ctype_digit($s) && strlen($s) < 18 ? (int)$s : null;
};

// ------------------------------------------------------------------ POST restore (PRG)
if (sheetsIsPost()) {
    $wbId = $digits($_POST['wb'] ?? null) ?? 0;
    $return = ($_POST['return'] ?? '') === 'workbook' ? 'workbook' : 'history';
    $back = $return === 'workbook' ? '/admin/workbook.php?id=' . $wbId : '/admin/history.php?wb=' . $wbId;
    if (!sheetsPostCsrfOk()) {
        sheetsFlash('danger', 'Your session expired. Please try again.');
        sheetsRedirect($back, 303);
        return;
    }
    try {
        if (($_POST['action'] ?? '') !== 'restore') {
            throw new InvalidArgumentException('Unknown action.');
        }
        $version = $digits($_POST['version'] ?? null) ?? throw new InvalidArgumentException('Choose a version to restore.');
        sheetsRequireCanonicalWrite($user, $wbId, $db);
        $before = sheetsRequireWorkbook($wbId, true, $db)['version'];
        $expected = $digits($_POST['expected_version'] ?? null) ?? $before;
        $out = sheetsRestoreRevision($wbId, $version, ['expected_version' => $expected], $user['id'], $db);
        $newVersion = (int)$out['workbook']['version'];
        // The pre-restore state: the "Before restore" revision when one was cut, else the revision whose version
        // equals the workbook version before the restore.
        $revBefore = is_array($out['revision_before'] ?? null) ? $out['revision_before'] : null;
        $undoVersion = (int)($revBefore['version'] ?? $before);
        sheetsAuditLog($user['id'], 'workbook.revision_restore', 'workbook', $wbId, [
            'restored_version' => $version, 'version' => $newVersion, 'via' => 'admin',
        ], null, $db);
        sheetsFlash('success', "Restored v$version as v$newVersion", [
            'action' => '/admin/history.php',
            'fields' => ['action' => 'restore', 'wb' => $wbId, 'version' => $undoVersion, 'expected_version' => $newVersion, 'return' => $return],
        ]);
    } catch (SheetsDomainException | InvalidArgumentException $e) {
        sheetsFlash('danger', $e->getMessage());
    }
    sheetsRedirect($back, 303);
    return;
}

// ------------------------------------------------------------------ GET
$wbId = $digits($_GET['wb'] ?? null);
$wb = $wbId !== null ? sheetsGetWorkbook($wbId, true, $db) : null;
$fragment = is_string($_GET['fragment'] ?? null) ? $_GET['fragment'] : null;

/** Fragment 404: a short muted sentence, no shell. */
$fragmentMissing = static function (string $msg): void {
    sheetsPageStatus(404);
    echo '<p class="sheet-empty" data-history-error>' . sheetsE($msg) . "</p>\n";
};

if ($wb === null) {
    if ($fragment !== null) {
        $fragmentMissing('That workbook does not exist.');
        return;
    }
    sheetsRenderNotFoundPage($user, 'history', 'That workbook does not exist.');
    return;
}

$current = (int)$wb['version'];
$trashed = $wb['trashed_at'] !== null;
$revisions = sheetsListRevisions($wb['id'], 200, 0, $db);
$people = sheetsUserLabels(array_column($revisions, 'created_by'), $db);
$who = static function (array $rev) use ($people, $user): array {
    if ((int)$rev['created_by'] === (int)$user['id']) {
        return ['name' => 'You', 'agent' => false];
    }
    return $people[(int)$rev['created_by']] ?? ['name' => '—', 'agent' => false];
};
$currentBadge = '<span class="badge sheet-badge-current">Current</span>';

/**
 * `Restore as v{n+1}` form (whole workbook; no confirm). When cell edits exist since the latest revision, restoring
 * first cuts a "Before restoring v{x}" revision (B5), so the restored version is one higher: the label says so.
 */
$restoreAs = $current + 1 + (sheetsRowWritesSinceRevision((int)$wb['id'], $db) ? 1 : 0);
$restoreForm = static function (int $version, string $return, string $btnClass) use ($wb, $current, $restoreAs): string {
    return '<form method="post" action="/admin/history.php" class="sheet-inline-form sheet-history-restore">' . sheetsCsrfField()
        . '<input type="hidden" name="action" value="restore">'
        . '<input type="hidden" name="wb" value="' . (int)$wb['id'] . '">'
        . '<input type="hidden" name="version" value="' . $version . '">'
        . '<input type="hidden" name="expected_version" value="' . $current . '">'
        . '<input type="hidden" name="return" value="' . sheetsE($return) . '">'
        . '<button type="submit" class="btn ' . $btnClass . '" data-restore-version="' . $version . '">Restore as v' . $restoreAs . '</button></form>';
};

$fullHref = static fn(int $a): string => '/admin/history.php?wb=' . (int)$wb['id'] . '&a=' . $a . '&b=' . $current;

// ------------------------------------------------------------------ fragment: drawer list (§8.3)
if ($fragment === 'list') {
    echo '<ol class="sheet-history-list" data-workbook-id="' . (int)$wb['id'] . '" data-current-version="' . $current . '">' . "\n";
    foreach ($revisions as $rev) {
        $v = (int)$rev['version'];
        $by = $who($rev);
        $isCurrent = $v === $current;
        $summary = trim((string)$rev['change_summary']);
        echo '<li class="sheet-history-item"><a class="sheet-history-item__link" href="' . sheetsE($fullHref($v)) . '" data-version="' . $v . '"'
            . ($isCurrent ? ' data-current="1" aria-current="true"' : '') . '>'
            . '<span class="sheet-history-item__meta">v' . $v . ' · ' . sheetsE($by['name']) . ' · ' . sheetsTimeTag($rev['created_at']) . '</span>'
            . ($by['agent'] ? sheetsAgentChip() : '')
            . ($isCurrent ? ' ' . $currentBadge : '')
            . ($summary !== '' ? '<span class="sheet-history-item__summary sheet-muted">“' . sheetsE($summary) . '”</span>' : '')
            . "</a></li>\n";
    }
    echo "</ol>\n";
    return;
}

// ------------------------------------------------------------------ fragment: drawer diff (§8.3)
if ($fragment === 'diff') {
    $a = $digits($_GET['a'] ?? null);
    try {
        $cmp = $a === null ? null : sheetsHistoryCompare($wb['id'], $a, $current, $db);
    } catch (SheetsNotFoundException) {
        $cmp = null;
    }
    if ($cmp === null) {
        $fragmentMissing('That version does not exist.');
        return;
    }
    echo '<div class="sheet-history-diff" data-workbook-id="' . (int)$wb['id'] . '" data-a="' . $a . '" data-b="' . $current . '">' . "\n";
    echo '<p class="sheet-diff-summary" data-diff-summary>' . sheetsE($cmp['summary_text']) . "</p>\n";
    $table = sheetsRenderDiffTable($cmp['diff'], SHEETS_HISTORY_DRAWER_CLAMP);
    if ($table !== '') {
        echo '<div class="sheet-diff-wrap">' . $table . "</div>\n";
    }
    echo '<div class="sheet-history-actions">'
        . '<a class="sheet-diff-full" href="' . sheetsE($fullHref($a)) . '" data-full-diff><span aria-hidden="true">⤢</span> Full diff</a>'
        . ($a !== $current && !$trashed ? $restoreForm($a, 'workbook', 'btn-outline-secondary btn-sm') : '')
        . "</div>\n</div>\n";
    return;
}

// ------------------------------------------------------------------ the compare page (§8.4)
$versions = array_map(static fn(array $r): int => (int)$r['version'], $revisions);
$known = array_flip($versions);
$known[$current] = true;
$b = $digits($_GET['b'] ?? null) ?? $current;
$a = $digits($_GET['a'] ?? null);
if ($a === null) {
    $older = array_values(array_filter($versions, static fn(int $v): bool => $v < $b));
    $a = $older === [] ? $b : max($older);
}
$cmp = null;
if (isset($known[$a]) && isset($known[$b])) {
    try {
        $cmp = sheetsHistoryCompare($wb['id'], $a, $b, $db);
    } catch (SheetsNotFoundException) { // @codeCoverageIgnore
        $cmp = null; // @codeCoverageIgnore
    }
}
if ($cmp === null) {
    sheetsRenderNotFoundPage($user, 'history', 'That version does not exist.');
    return;
}

sheetsRenderHeader('History', 'history', $user, [
    'db' => $db,
    'context' => ['workbook_id' => $wb['id'], 'workbook_version' => $current],
    'back_href' => '/admin/workbook.php?id=' . (int)$wb['id'],
]);
$showRestore = $a !== $current && !$trashed;
?>
<div class="sheet-page sheet-history" data-workbook-id="<?= (int)$wb['id'] ?>" data-version="<?= $current ?>">
  <nav aria-label="Breadcrumb"><ol class="breadcrumb sheet-breadcrumb">
    <li class="breadcrumb-item"><a href="/admin/index.php">Sheets</a></li>
    <li class="breadcrumb-item"><a href="/admin/workbook.php?id=<?= (int)$wb['id'] ?>"><?= sheetsE($wb['title']) ?></a></li>
    <li class="breadcrumb-item active" aria-current="page">History</li>
  </ol></nav>
  <div class="page-header">
    <div class="sheet-wrap">
      <h1 class="page-header__title">History</h1>
      <p class="page-header__subtitle"><?= sheetsE($wb['title']) ?><?= $trashed ? ' · In Trash (read-only)' : '' ?></p>
    </div>
<?php if ($showRestore): ?>
    <div class="page-header__actions"><?= $restoreForm($a, 'history', 'btn-primary') ?></div>
<?php endif; ?>
  </div>

  <form method="get" action="/admin/history.php" id="sheet-history-pick" class="sheet-section">
    <input type="hidden" name="wb" value="<?= (int)$wb['id'] ?>">
    <div class="sheet-table-wrap sheet-history-table-wrap">
      <table class="table sheet-table sheet-history-table">
        <thead><tr>
          <th scope="col" class="sheet-history-col-pick">A</th>
          <th scope="col" class="sheet-history-col-pick">B</th>
          <th scope="col" class="sheet-history-col-v">#</th>
          <th scope="col" class="sheet-history-col-who">Who</th>
          <th scope="col" class="sheet-history-col-when">When</th>
          <th scope="col">Summary</th>
          <th scope="col" class="sheet-history-col-current">Current</th>
        </tr></thead>
        <tbody>
<?php foreach ($revisions as $rev):
    $v = (int)$rev['version'];
    $by = $who($rev);
?>
          <tr class="sheet-history-row" data-version="<?= $v ?>"<?= $v === $current ? ' data-current="1"' : '' ?>>
            <td class="sheet-history-col-pick"><input class="form-check-input" type="radio" name="a" value="<?= $v ?>" aria-label="Compare from v<?= $v ?>"<?= $v === $a ? ' checked' : '' ?>></td>
            <td class="sheet-history-col-pick"><input class="form-check-input" type="radio" name="b" value="<?= $v ?>" aria-label="Compare to v<?= $v ?>"<?= $v === $b ? ' checked' : '' ?>></td>
            <td class="sheet-history-col-v">v<?= $v ?></td>
            <td class="sheet-history-col-who"><span class="sheet-by"><?= sheetsE($by['name']) ?></span><?= $by['agent'] ? ' ' . sheetsAgentChip() : '' ?></td>
            <td class="sheet-history-col-when"><?= sheetsTimeTag($rev['created_at']) ?></td>
            <td class="sheet-history-col-summary"><?= sheetsE((string)$rev['change_summary']) ?></td>
            <td class="sheet-history-col-current"><?= $v === $current ? $currentBadge : '' ?></td>
          </tr>
<?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="sheet-history-pick-actions">
      <button type="submit" class="btn btn-outline-secondary btn-sm" data-history-compare>Compare</button>
    </div>
  </form>

  <section class="sheet-section sheet-history-diff" aria-labelledby="sheet-history-diff-title" data-a="<?= $a ?>" data-b="<?= $b ?>">
    <h2 class="sheet-section-title" id="sheet-history-diff-title">v<?= $a ?> → v<?= $b ?><?= $b === $current ? ' (current)' : '' ?></h2>
    <p class="sheet-diff-summary" data-diff-summary><?= sheetsE($cmp['summary_text']) ?></p>
<?php $table = sheetsRenderDiffTable($cmp['diff']); if ($table !== ''): ?>
    <div class="sheet-diff-wrap sheet-diff-wrap--full"><?= $table ?></div>
<?php endif; ?>
  </section>
</div>
<?php
sheetsRenderFooter(['scripts' => ['/assets/js/history.js']]);
