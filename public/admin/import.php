<?php
// Sanctum Sheets - CSV import mapping screen (VISUAL-SPEC §7.1–7.3, L22). One screen, one job, one primary
// `Import {n} rows`; no wizard, no second step, no XLSX/ODS, no "Replace this table".
//
// GET  /admin/import.php?mode=workbook|table|append[&wb={id}&t={table_slug}]
//      Missing/unknown mode -> workbook. table needs wb; append needs wb + t (slug within that workbook). Unknown
//      targets -> 404 in the shell; a trashed workbook -> an inline danger alert and no form.
//      assets/js/import.js reads the file client-side (base64, so Windows-1252 bytes survive) and previews it through
//      POST /api/preview-csv.php (read-only), re-running on every control change.
// POST action=import (same-page PRG, CSRF): the same field names as sheetsImportCsv() (csv.php). table/append get
//      expected_version = the workbook's version read now. Success -> toast "Imported {n} rows · {m} values left
//      blank" + Undo, 303 to the workbook on the imported table. A domain error -> danger flash, 303 back here.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/csv.php';

$user = sheetsRequirePage();
$db = sheetsGetDb();

/** `/admin/import.php?...` for a mode and target (the PRG "back" URL). */
$importUrl = static function (string $mode, ?int $wbId = null, ?string $tableSlug = null): string {
    $q = ['mode' => $mode];
    if ($mode !== 'workbook' && $wbId !== null) {
        $q['wb'] = $wbId;
    }
    if ($mode === 'append' && $tableSlug !== null) {
        $q['t'] = $tableSlug;
    }
    return '/admin/import.php?' . http_build_query($q);
};
$positiveId = static fn(mixed $v): ?int => is_string($v) && preg_match('/^[1-9]\d{0,17}$/', $v) === 1 ? (int)$v : (is_int($v) && $v > 0 ? $v : null);
$plural = static fn(int $n, string $one, string $many): string => number_format($n) . ' ' . ($n === 1 ? $one : $many);

// ------------------------------------------------------------------ POST action=import (PRG)
if (sheetsIsPost()) {
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($_POST === [] && $contentLength > 0) {
        // The body exceeded post_max_size, so PHP dropped every field (including the CSRF token).
        sheetsFlash('danger', 'This file is too large to import.');
        sheetsRedirect('/admin/import.php', 303);
    }
    $str = static fn(string $k): string => is_string($_POST[$k] ?? null) ? (string)$_POST[$k] : '';
    $mode = in_array($str('mode'), SHEETS_CSV_MODES, true) ? $str('mode') : 'workbook';
    $wbId = $mode === 'workbook' ? null : $positiveId($str('workbook_id'));
    $tableId = $mode === 'append' ? $positiveId($str('table_id')) : null;
    $tableSlug = null;
    if ($wbId !== null && $tableId !== null) {
        foreach (sheetsListTables($wbId, $db) as $t) {
            if ($t['id'] === $tableId) {
                $tableSlug = $t['slug'];
            }
        }
    }
    $back = $importUrl($mode, $wbId, $tableSlug);
    if (!sheetsPostCsrfOk()) {
        sheetsFlash('danger', 'Your session expired. Please try again.');
        sheetsRedirect($back, 303);
    }
    try {
        if ($str('action') !== 'import') {
            throw new SheetsValidationException('Unknown action.', 'validation.unknown_action');
        }
        if ($mode !== 'workbook' && $wbId === null) {
            throw new SheetsNotFoundException('That workbook does not exist.', 'workbook.not_found');
        }
        if ($mode === 'append' && $tableId === null) {
            throw new SheetsNotFoundException('Table not found.', 'table.not_found');
        }
        sheetsRequireCanonicalWrite($user, $wbId, $db);

        $in = ['mode' => $mode];
        foreach (['csv_base64', 'filename', 'delimiter', 'encoding', 'first_row_is_column_names', 'date_order', 'title', 'table_name'] as $k) {
            if (array_key_exists($k, $_POST)) {
                $in[$k] = $str($k);
            }
        }
        $columnsJson = trim($str('columns'));
        if ($columnsJson !== '') {
            $columns = json_decode($columnsJson, true);
            if (!is_array($columns)) {
                throw new SheetsValidationException('Invalid columns: expected a list of {index, name, type, skip}.', 'validation.invalid_columns');
            }
            $in['columns'] = $columns;
        }
        if ($mode === 'workbook' && trim($in['title'] ?? '') === '') {
            // Default title: the file name without its extension (§7.1).
            $in['title'] = trim((string)preg_replace('/\.(csv|tsv|txt)$/i', '', sheetsCsvFilename($in['filename'] ?? null)));
        }
        if ($wbId !== null) {
            $in['workbook_id'] = $wbId;
            // Optimistic concurrency: the version as it is right now, read at POST time.
            $in['expected_version'] = sheetsRequireWorkbook($wbId, true, $db)['version'];
        }
        if ($tableId !== null) {
            $in['table_id'] = $tableId;
        }

        $out = sheetsImportCsv($in, $user, $db);
        $newWbId = (int)$out['workbook']['id'];
        sheetsAuditLog($user['id'], 'workbook.import_csv', 'workbook', $newWbId, [
            'mode' => $out['mode'], 'filename' => $out['filename'], 'table_id' => $out['table']['id'],
            'imported_rows' => $out['imported_rows'], 'blank_values' => $out['blank_values'],
            'version' => $out['workbook']['version'], 'via' => 'admin',
        ], null, $db);

        $rows = (int)$out['imported_rows'];
        $blank = (int)$out['blank_values'];
        $message = 'Imported ' . $plural($rows, 'row', 'rows') . ($blank > 0 ? ' · ' . $plural($blank, 'value', 'values') . ' left blank' : '');
        $undo = $mode === 'workbook'
            ? ['action' => '/admin/workbook.php', 'fields' => ['action' => 'trash', 'id' => $newWbId]]
            : ['action' => '/admin/history.php', 'fields' => ['action' => 'restore', 'wb' => $newWbId, 'version' => (int)$out['revision_before'], 'return' => 'workbook']];
        sheetsFlash('success', $message, $undo);
        sheetsRedirect('/admin/workbook.php?' . http_build_query(['id' => $newWbId, 't' => $out['table']['slug']]), 303);
    } catch (SheetsDomainException $e) {
        sheetsFlash('danger', $e->getMessage());
    }
    sheetsRedirect($back, 303);
}

// ------------------------------------------------------------------ GET: resolve the target
$mode = is_string($_GET['mode'] ?? null) && in_array($_GET['mode'], SHEETS_CSV_MODES, true) ? $_GET['mode'] : 'workbook';
$wb = null;
$table = null;
if ($mode !== 'workbook') {
    $wbId = $positiveId($_GET['wb'] ?? null);
    $wb = $wbId === null ? null : sheetsGetWorkbook($wbId, true, $db);
    if ($wb === null) {
        sheetsRenderNotFoundPage($user, 'import', 'That workbook does not exist.');
        return;
    }
}
$trashed = $wb !== null && $wb['trashed_at'] !== null;
if ($mode === 'append' && !$trashed) {
    $slug = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
    foreach (sheetsListTables($wb['id'], $db) as $t) {
        if ($slug !== '' && $t['slug'] === $slug) {
            $table = $t;
        }
    }
    if ($table === null) {
        sheetsRenderNotFoundPage($user, 'import', 'That table does not exist.');
        return;
    }
}

$backHref = $wb === null ? '/admin/index.php'
    : '/admin/workbook.php?' . http_build_query(['id' => $wb['id']] + ($table !== null ? ['t' => $table['slug']] : []));
$subtitle = match (true) {
    $mode === 'workbook' => 'A new workbook from a CSV or TSV file.',
    $table !== null => 'New rows at the end of “' . $table['name'] . '” in “' . $wb['title'] . '”.',
    default => 'A new table in “' . $wb['title'] . '”.',
};

sheetsRenderHeader('Import CSV', 'import', $user, [
    'db' => $db,
    'context' => ['workbook_id' => $wb['id'] ?? null, 'table_id' => $table['id'] ?? null],
    'back_href' => $backHref,
]);
$types = ['text' => 'Text', 'number' => 'Number', 'date' => 'Date', 'checkbox' => 'Checkbox', 'single_select' => 'Select'];
?>
<div class="sheet-page sheet-import">
<nav aria-label="Breadcrumb"><ol class="breadcrumb sheet-breadcrumb">
  <li class="breadcrumb-item"><a href="/admin/index.php">Sheets</a></li>
<?php if ($wb !== null): ?>
  <li class="breadcrumb-item"><a href="/admin/workbook.php?id=<?= (int)$wb['id'] ?>"><?= sheetsE($wb['title']) ?></a></li>
<?php endif; ?>
  <li class="breadcrumb-item active" aria-current="page">Import CSV</li>
</ol></nav>
<?php if ($trashed): ?>
<div class="page-header"><div><h1 class="page-header__title">Import CSV</h1></div></div>
<div class="alert alert-danger sheet-alert" role="alert" data-import-trashed>“<?= sheetsE($wb['title']) ?>” is in Trash. Restore it before importing into it.</div>
<p><a href="/admin/index.php">Back to Sheets</a></p>
<?php else: ?>
<form id="sheet-import" class="sheet-import__form" data-mode="<?= sheetsE($mode) ?>" method="post" action="/admin/import.php" novalidate
      data-preview-url="/api/preview-csv.php"<?= $wb !== null ? ' data-workbook-id="' . (int)$wb['id'] . '"' : '' ?><?= $table !== null ? ' data-table-id="' . (int)$table['id'] . '"' : '' ?>>
  <?= sheetsCsrfField() ?>
  <input type="hidden" name="action" value="import">
  <input type="hidden" name="mode" value="<?= sheetsE($mode) ?>">
<?php if ($wb !== null): ?>
  <input type="hidden" name="workbook_id" value="<?= (int)$wb['id'] ?>">
<?php endif; ?>
<?php if ($table !== null): ?>
  <input type="hidden" name="table_id" value="<?= (int)$table['id'] ?>">
<?php endif; ?>
  <input type="hidden" name="csv_base64" value="" data-import-field="csv_base64">
  <input type="hidden" name="filename" value="" data-import-field="filename">
  <input type="hidden" name="columns" value="" data-import-field="columns">

  <div class="page-header sheet-import__header">
    <div>
      <h1 class="page-header__title">Import CSV</h1>
      <p class="page-header__subtitle"><?= sheetsE($subtitle) ?></p>
    </div>
    <div class="page-header__actions sheet-import__actions">
      <a class="btn btn-outline-secondary" href="<?= sheetsE($backHref) ?>">Cancel</a>
      <button type="submit" class="btn btn-primary" id="sheet-import-submit" disabled>Import <span data-import-count>0</span> rows</button>
    </div>
  </div>

  <section class="sheet-import__file sheet-section" aria-label="File">
    <label class="sheet-import-drop" id="sheet-import-drop" for="sheet-import-file">
      <span class="sheet-import-drop__text">Choose a CSV or TSV file, or drop it here.</span>
      <input type="file" class="form-control" id="sheet-import-file" accept=".csv,.tsv,.txt,text/csv,text/tab-separated-values">
    </label>
    <p class="sheet-import__filename" id="sheet-import-filename" hidden></p>

    <div class="sheet-import-opts">
<?php if ($mode === 'workbook'): ?>
      <div class="sheet-import-opt sheet-import-opt--wide">
        <label class="form-label" for="sheet-import-title">Workbook title</label>
        <input type="text" class="form-control" id="sheet-import-title" name="title" maxlength="200" autocomplete="off" data-import-name-default>
      </div>
<?php elseif ($mode === 'table'): ?>
      <div class="sheet-import-opt sheet-import-opt--wide">
        <label class="form-label" for="sheet-import-table-name">Table name</label>
        <input type="text" class="form-control" id="sheet-import-table-name" name="table_name" maxlength="100" autocomplete="off" data-import-name-default>
      </div>
<?php endif; ?>
      <div class="sheet-import-opt">
        <label class="form-label" for="sheet-import-delimiter">Delimiter</label>
        <select class="form-select" id="sheet-import-delimiter" name="delimiter" disabled>
          <option value=",">,</option>
          <option value=";">;</option>
          <option value="tab">Tab</option>
        </select>
      </div>
      <div class="sheet-import-opt">
        <label class="form-label" for="sheet-import-encoding">Encoding</label>
        <select class="form-select" id="sheet-import-encoding" name="encoding" disabled>
          <option value="utf-8">UTF-8</option>
          <option value="utf-8-bom">UTF-8 with BOM</option>
          <option value="windows-1252">Windows-1252</option>
        </select>
        <p class="sheet-muted sheet-import-opt__note" id="sheet-import-encoding-note" hidden><?= sheetsE(SHEETS_CSV_WINDOWS_1252_NOTE) ?></p>
      </div>
      <div class="sheet-import-opt sheet-import-opt--check">
        <input type="hidden" name="first_row_is_column_names" value="0">
        <div class="form-check form-switch">
          <input class="form-check-input" type="checkbox" role="switch" id="sheet-import-header" name="first_row_is_column_names" value="1" checked>
          <label class="form-check-label" for="sheet-import-header">First row is column names</label>
        </div>
      </div>
    </div>
  </section>

  <fieldset class="sheet-import-dates" id="sheet-import-dates" hidden disabled>
    <legend class="sheet-import-dates__legend">Dates are:</legend>
    <div class="btn-group" role="group" aria-label="Date order">
      <input type="radio" class="btn-check" name="date_order" id="sheet-import-mdy" value="mdy" autocomplete="off">
      <label class="btn btn-outline-secondary" for="sheet-import-mdy">Month first</label>
      <input type="radio" class="btn-check" name="date_order" id="sheet-import-dmy" value="dmy" autocomplete="off">
      <label class="btn btn-outline-secondary" for="sheet-import-dmy">Day first</label>
    </div>
  </fieldset>

  <div class="alert alert-danger sheet-alert sheet-import__error" id="sheet-import-error" role="alert" hidden></div>
  <p class="sheet-muted sheet-import__summary" id="sheet-import-summary" aria-live="polite"></p>

  <div class="sheet-import-preview" id="sheet-import-preview" hidden>
    <table class="sheet-import-table" id="sheet-import-table">
      <thead><tr></tr></thead>
      <tbody></tbody>
    </table>
  </div>
</form>

<template id="sheet-import-col-tpl">
  <div class="sheet-import-col" data-index="">
    <label class="visually-hidden" data-col-label="name">Column name</label>
    <input type="text" class="form-control form-control-sm sheet-import-col__name" maxlength="100" autocomplete="off" data-col="name">
    <p class="sheet-import-col__fixed" data-col="fixed-name" hidden></p>
    <div class="sheet-import-col__row">
      <label class="visually-hidden" data-col-label="type">Type</label>
      <select class="form-select form-select-sm sheet-import-col__type" data-col="type">
<?php foreach ($types as $value => $label): ?>
        <option value="<?= sheetsE($value) ?>"><?= sheetsE($label) ?></option>
<?php endforeach; ?>
      </select>
      <span class="sheet-import-col__fixed-type" data-col="fixed-type" hidden></span>
      <div class="form-check sheet-import-col__skip">
        <input class="form-check-input" type="checkbox" data-col="skip">
        <label class="form-check-label" data-col-label="skip">Skip</label>
      </div>
    </div>
    <p class="sheet-import-col__issue" data-col="issue" hidden></p>
  </div>
</template>
<?php endif; ?>
</div>
<?php sheetsRenderFooter(['scripts' => ['/assets/js/import.js']]);
