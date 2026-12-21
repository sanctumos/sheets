<?php
// Sanctum Sheets - immutable workbook revisions (full snapshot_json), explicit snapshots, restore-as-new-version.
//
// sheet_revisions is insert-only (a trigger aborts any UPDATE). A revision is cut on workbook create, on every
// structural write, on snapshot-workbook and on restore. Row/cell writes do not cut revisions themselves; instead
// (VISUAL-SPEC §8.1, follow-up B5) risky operations cut a "Before {operation}" revision first when row writes exist
// since the latest revision (sheetsCutBeforeRisky), and editing sessions end with an "Edited {n} cells in {table}"
// revision (sheetsEndEditSession).

require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/workbooks.php';

const SHEETS_SNAPSHOT_FORMAT = 'sanctum-sheets.workbook-snapshot/1';
const SHEETS_SNAPSHOT_MAX_BYTES = 8 * 1024 * 1024;

/**
 * Full workbook content: tables (sort order), columns (type, options, footer, stored formula, sort order), rows (sort
 * order, version) and cell values keyed by column id.
 */
function sheetsBuildWorkbookSnapshot(int $workbookId, PDO $db): array
{
    $wb = sheetsRequireWorkbook($workbookId, true, $db);
    $tables = [];
    foreach (sheetsListTables($workbookId, $db) as $t) {
        $columns = array_map(static fn(array $c): array => [
            'id' => $c['id'], 'slug' => $c['slug'], 'name' => $c['name'], 'col_type' => $c['col_type'],
            'options' => $c['options'], 'footer' => $c['footer'], 'formula' => $c['formula'], 'sort_order' => $c['sort_order'],
        ], sheetsListColumns($t['id'], $db));
        $rows = array_map(static fn(array $r): array => [
            'id' => $r['id'], 'sort_order' => $r['sort_order'], 'version' => $r['version'], 'cells' => $r['cells'],
        ], sheetsListRows($t['id'], ['limit' => PHP_INT_MAX], $db));
        $tables[] = ['id' => $t['id'], 'slug' => $t['slug'], 'name' => $t['name'], 'sort_order' => $t['sort_order'], 'columns' => $columns, 'rows' => $rows];
    }
    return [
        'format' => SHEETS_SNAPSHOT_FORMAT,
        'workbook' => ['id' => $wb['id'], 'slug' => $wb['slug'], 'title' => $wb['title'], 'version' => $wb['version']],
        'tables' => $tables,
    ];
}

/** JSON-encode a snapshot; 413 revision.snapshot_too_large instead of ever storing a truncated blob. */
function sheetsEncodeSnapshot(array $snapshot, int $maxBytes = SHEETS_SNAPSHOT_MAX_BYTES): string
{
    $json = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (strlen($json) > $maxBytes) {
        throw new SheetsValidationException(
            'Workbook snapshot is too large to store as a revision.',
            'revision.snapshot_too_large',
            ['bytes' => strlen($json), 'max_bytes' => $maxBytes],
            413
        );
    }
    return $json;
}

function sheetsShapeRevision(array $r, bool $includeSnapshot = false): array
{
    $out = [
        'id' => (int)$r['id'],
        'workbook_id' => (int)$r['workbook_id'],
        'version' => (int)$r['version'],
        'title' => (string)$r['title'],
        'change_summary' => (string)$r['change_summary'],
        'created_by' => (int)$r['created_by'],
        'created_at' => (string)$r['created_at'],
        'snapshot_bytes' => (int)($r['snapshot_bytes'] ?? strlen((string)($r['snapshot_json'] ?? ''))),
    ];
    if ($includeSnapshot) {
        $snap = json_decode((string)$r['snapshot_json'], true);
        $out['snapshot'] = is_array($snap) ? $snap : [];
    }
    return $out;
}

/** Append an immutable revision of the workbook as it is now (its current version). Insert-only. */
function sheetsCutRevision(int $workbookId, string $changeSummary, int $userId, PDO $db): array
{
    $snapshot = sheetsBuildWorkbookSnapshot($workbookId, $db);
    $json = sheetsEncodeSnapshot($snapshot);
    $db->prepare(
        'INSERT INTO sheet_revisions (workbook_id, version, title, snapshot_json, change_summary, created_by, created_at)
         VALUES (:w, :v, :t, :s, :c, :u, :n)'
    )->execute([
        ':w' => $workbookId, ':v' => $snapshot['workbook']['version'], ':t' => $snapshot['workbook']['title'], ':s' => $json,
        ':c' => mb_substr(trim($changeSummary), 0, 500), ':u' => $userId, ':n' => sheetsUtcNow(),
    ]);
    return sheetsGetRevision($workbookId, $snapshot['workbook']['version'], false, $db);
}

// ---------------------------------------------------------------- B5: before-risky and session-end cuts (§8.1)

/** The latest revision's snapshot (decoded), or null when the workbook has none. */
function sheetsLatestRevisionSnapshot(int $workbookId, PDO $db): ?array
{
    $stmt = $db->prepare('SELECT snapshot_json FROM sheet_revisions WHERE workbook_id = :w ORDER BY version DESC LIMIT 1');
    $stmt->execute([':w' => $workbookId]);
    $json = $stmt->fetchColumn();
    $snap = $json === false ? null : json_decode((string)$json, true);
    return is_array($snap) ? $snap : null;
}

/**
 * True when the live tables differ from the latest revision (§8.1: "row writes exist since the latest revision").
 * Row writes never bump the workbook version but always bump a row's version (or add / remove a row), so comparing
 * the snapshot bodies is exact; timestamps are only second-resolution and are not used.
 */
function sheetsRowWritesSinceRevision(int $workbookId, PDO $db, ?array $live = null): bool
{
    $latest = sheetsLatestRevisionSnapshot($workbookId, $db);
    if ($latest === null) {
        return true;
    }
    $live ??= sheetsBuildWorkbookSnapshot($workbookId, $db);
    $enc = static fn(mixed $v): string => (string)json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $enc($latest['tables'] ?? null) !== $enc($live['tables']);
}

/**
 * B5 / §8.1 item 2: before a risky operation, cut a revision "Before {operation}" IF row writes exist since the
 * latest revision (otherwise the latest revision already is the "before" and nothing is cut). Runs inside the
 * caller's transaction.
 *
 * $claimed = false (paste / clear / multi-row delete): the workbook version is bumped, then the revision is cut at
 * that new version. $claimed = true (inside sheetsStructuralWrite, which already bumped the version): the revision is
 * cut at the claimed version, then the version is bumped again so the caller's after-change revision gets its own
 * number. 413 revision.snapshot_too_large carries the §8.2 refusal sentence: a risky operation is never performed
 * without its revision.
 */
function sheetsCutBeforeRisky(int $workbookId, string $operation, int $userId, PDO $db, bool $claimed = false): ?array
{
    if (!$claimed) {
        sheetsRequireWritableWorkbook($workbookId, $db);
    }
    $live = sheetsBuildWorkbookSnapshot($workbookId, $db);
    if (!sheetsRowWritesSinceRevision($workbookId, $db, $live)) {
        return null;
    }
    $bump = $db->prepare('UPDATE workbooks SET version = version + 1, updated_by_user_id = :u, updated_at = :n WHERE id = :id');
    if (!$claimed) {
        $bump->execute([':u' => $userId, ':n' => sheetsUtcNow(), ':id' => $workbookId]);
    }
    try {
        $rev = sheetsCutRevision($workbookId, 'Before ' . $operation, $userId, $db);
    } catch (SheetsValidationException $e) {
        if ($e->errorCode !== 'revision.snapshot_too_large') {
            throw $e; // @codeCoverageIgnore
        }
        throw new SheetsValidationException(
            "This table is too big to save a version of before $operation. Export CSV first, or split the table.",
            'revision.snapshot_too_large', $e->details, 413
        );
    }
    if ($claimed) {
        $bump->execute([':u' => $userId, ':n' => sheetsUtcNow(), ':id' => $workbookId]);
    }
    return $rev;
}

/**
 * Cells that differ between two snapshots, per table name (rows matched by id; an added or removed row counts its
 * non-empty cells). Used for the session-end summary "Edited {n} cells in {table}".
 *
 * @return array<string,int> table name => changed cells (tables with 0 omitted), in the new snapshot's table order
 */
function sheetsCountChangedCells(array $old, array $new): array
{
    $oldTables = [];
    foreach (is_array($old['tables'] ?? null) ? $old['tables'] : [] as $t) {
        $oldTables[(int)$t['id']] = $t;
    }
    $rowsById = static function (array $t): array {
        $out = [];
        foreach (is_array($t['rows'] ?? null) ? $t['rows'] : [] as $r) {
            $out[(int)$r['id']] = array_map('strval', is_array($r['cells'] ?? null) ? $r['cells'] : []);
        }
        return $out;
    };
    $nonEmpty = static fn(array $cells): int => count(array_filter($cells, static fn(string $v): bool => $v !== ''));
    $out = [];
    foreach (is_array($new['tables'] ?? null) ? $new['tables'] : [] as $t) {
        $newRows = $rowsById($t);
        $oldRows = isset($oldTables[(int)$t['id']]) ? $rowsById($oldTables[(int)$t['id']]) : [];
        $n = 0;
        foreach ($newRows as $id => $cells) {
            if (!isset($oldRows[$id])) {
                $n += $nonEmpty($cells);
                continue;
            }
            foreach ($cells + $oldRows[$id] as $colId => $_) {
                if (($cells[$colId] ?? '') !== ($oldRows[$id][$colId] ?? '')) {
                    $n++;
                }
            }
        }
        foreach (array_diff_key($oldRows, $newRows) as $cells) {
            $n += $nonEmpty($cells);
        }
        if ($n > 0) {
            $out[(string)$t['name']] = $n;
        }
    }
    return $out;
}

/**
 * §8.1 item 1: the session-end cut (5 minutes idle, or pagehide). When the workbook has row writes newer than its
 * latest revision, bump the version and cut "Edited {n} cells in {table}" (or "…in {n} tables"); otherwise do
 * nothing. Also releases the caller's own lease (the session is over). Never cuts on a trashed workbook.
 *
 * @return array{revision: ?array, workbook: array}
 */
function sheetsEndEditSession(int $workbookId, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    return sheetsTransaction($db, function () use ($db, $workbookId, $userId): array {
        $wb = sheetsRequireWritableWorkbook($workbookId, $db);
        if ($wb['lease']['active'] && $wb['lease']['locked_by'] === $userId) {
            $db->prepare('UPDATE workbooks SET locked_by = NULL, lock_expires_at = NULL WHERE id = :id')->execute([':id' => $workbookId]);
        }
        $live = sheetsBuildWorkbookSnapshot($workbookId, $db);
        if (!sheetsRowWritesSinceRevision($workbookId, $db, $live)) {
            return ['revision' => null, 'workbook' => sheetsRequireWorkbook($workbookId, false, $db)];
        }
        $counts = sheetsCountChangedCells(sheetsLatestRevisionSnapshot($workbookId, $db) ?? [], $live);
        $cells = array_sum($counts);
        $where = count($counts) === 1 ? 'in ' . array_key_first($counts) : 'in ' . count($counts) . ' tables';
        $summary = $counts === [] ? 'Edited rows' : 'Edited ' . $cells . ($cells === 1 ? ' cell ' : ' cells ') . $where;
        $db->prepare('UPDATE workbooks SET version = version + 1, updated_by_user_id = :u, updated_at = :n WHERE id = :id')
            ->execute([':u' => $userId, ':n' => sheetsUtcNow(), ':id' => $workbookId]);
        $rev = sheetsCutRevision($workbookId, $summary, $userId, $db);
        return ['revision' => $rev, 'workbook' => sheetsRequireWorkbook($workbookId, false, $db)];
    });
}

/**
 * Newest version first, metadata only (no snapshot body).
 *
 * @return list<array<string,mixed>>
 */
function sheetsListRevisions(int $workbookId, int $limit = 50, int $offset = 0, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $limit = max(1, min(200, $limit));
    $offset = max(0, $offset);
    $stmt = $db->prepare(
        'SELECT id, workbook_id, version, title, change_summary, created_by, created_at, length(CAST(snapshot_json AS BLOB)) AS snapshot_bytes
         FROM sheet_revisions WHERE workbook_id = :w ORDER BY version DESC LIMIT ' . $limit . ' OFFSET ' . $offset
    );
    $stmt->execute([':w' => $workbookId]);
    return array_map('sheetsShapeRevision', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function sheetsGetRevision(int $workbookId, int $version, bool $includeSnapshot = true, ?PDO $db = null): ?array
{
    $stmt = ($db ?? sheetsGetDb())->prepare('SELECT * FROM sheet_revisions WHERE workbook_id = :w AND version = :v');
    $stmt->execute([':w' => $workbookId, ':v' => $version]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : sheetsShapeRevision($row, $includeSnapshot);
}

function sheetsRequireRevision(int $workbookId, int $version, ?PDO $db = null): array
{
    return sheetsGetRevision($workbookId, $version, true, $db)
        ?? throw new SheetsNotFoundException("Revision $version not found.", 'revision.not_found');
}

/**
 * Explicit "name this version": bumps the workbook version and cuts a revision with an optional change_summary.
 * expected_version is optional here; when given it is enforced like any structural write.
 *
 * @return array{workbook: array, revision: array}
 */
function sheetsSnapshotWorkbook(int $workbookId, array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    if (!isset($data['expected_version']) || $data['expected_version'] === '') {
        $data['expected_version'] = sheetsRequireWritableWorkbook($workbookId, $db)['version'];
    }
    $summary = isset($data['change_summary']) && is_string($data['change_summary']) && trim($data['change_summary']) !== ''
        ? $data['change_summary'] : 'Snapshot';
    $out = sheetsStructuralWrite($workbookId, $data, $userId, $db, $summary, static fn() => null);
    return ['workbook' => $out['workbook'], 'revision' => $out['revision']];
}

/**
 * Replace the live workbook contents with revision $version and record the result as a NEW revision (history is
 * never rewritten). Requires expected_version (workbook). Ids of tables/columns/rows that still exist are kept;
 * surviving rows get version + 1 so any client holding a pre-restore row version gets a 409, never a silent
 * overwrite. Rows/tables/columns not in the snapshot are deleted; ones that were deleted since are re-created.
 *
 * @return array{workbook: array, revision: array}
 */
function sheetsRestoreRevision(int $workbookId, int $version, array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    sheetsExpectedVersion($data);
    $rev = sheetsRequireRevision($workbookId, $version, $db);
    $snapshot = $rev['snapshot'];
    if (($snapshot['format'] ?? null) !== SHEETS_SNAPSHOT_FORMAT || !is_array($snapshot['tables'] ?? null)) {
        throw new SheetsValidationException('Revision snapshot is not in a restorable format.', 'revision.invalid_snapshot');
    }
    $out = sheetsStructuralWrite($workbookId, $data, $userId, $db, "Restored from version $version",
        static function (array $wb) use ($db, $snapshot): void {
            sheetsApplySnapshot($wb, $snapshot, $db);
        }, "restoring v$version");
    return ['workbook' => $out['workbook'], 'revision' => $out['revision'], 'revision_before' => $out['revision_before']];
}

/** True when $id is unused in $table (so a snapshot id can be re-inserted verbatim). */
function sheetsIdFree(PDO $db, string $table, int $id): bool
{
    $stmt = $db->prepare("SELECT 1 FROM $table WHERE id = :id");
    $stmt->execute([':id' => $id]);
    return $stmt->fetchColumn() === false;
}

/** Upsert the workbook's tables/columns/rows/cells to match $snapshot (inside the caller's transaction). */
function sheetsApplySnapshot(array $wb, array $snapshot, PDO $db): void
{
    $now = sheetsUtcNow();
    $wid = $wb['id'];
    $snapWb = is_array($snapshot['workbook'] ?? null) ? $snapshot['workbook'] : [];
    $title = is_string($snapWb['title'] ?? null) && trim($snapWb['title']) !== '' ? $snapWb['title'] : $wb['title'];
    $slug = is_string($snapWb['slug'] ?? null) && $snapWb['slug'] !== '' && !sheetsWorkbookSlugTaken($snapWb['slug'], $wid, $db)
        ? $snapWb['slug'] : $wb['slug'];
    $db->prepare('UPDATE workbooks SET title = :t, slug = :s WHERE id = :id')->execute([':t' => $title, ':s' => $slug, ':id' => $wid]);

    // Tables: drop the ones not in the snapshot, park survivors on temp slugs so slug swaps cannot collide.
    $existing = array_column(sheetsListTables($wid, $db), null, 'id');
    $snapTables = array_values(array_filter($snapshot['tables'], 'is_array'));
    $keep = array_map(static fn(array $t): int => (int)($t['id'] ?? 0), $snapTables);
    foreach (array_diff(array_keys($existing), $keep) as $gone) {
        $db->prepare('DELETE FROM sheet_cells WHERE row_id IN (SELECT id FROM sheet_rows WHERE table_id = :t)')->execute([':t' => $gone]);
        $db->prepare('DELETE FROM sheet_rows WHERE table_id = :t')->execute([':t' => $gone]);
        $db->prepare('DELETE FROM sheet_columns WHERE table_id = :t')->execute([':t' => $gone]);
        $db->prepare('DELETE FROM sheet_tables WHERE id = :t')->execute([':t' => $gone]);
    }
    $db->prepare("UPDATE sheet_tables SET slug = '~restore-' || id WHERE workbook_id = :w")->execute([':w' => $wid]);

    foreach ($snapTables as $t) {
        $snapId = (int)($t['id'] ?? 0);
        $params = [':w' => $wid, ':s' => (string)$t['slug'], ':n' => (string)$t['name'], ':o' => (int)$t['sort_order'], ':now' => $now];
        if (isset($existing[$snapId])) {
            $db->prepare('UPDATE sheet_tables SET slug = :s, name = :n, sort_order = :o, updated_at = :now WHERE id = :id AND workbook_id = :w')
                ->execute($params + [':id' => $snapId]);
            $tableId = $snapId;
        } else {
            $explicit = $snapId > 0 && sheetsIdFree($db, 'sheet_tables', $snapId);
            $db->prepare(
                'INSERT INTO sheet_tables (' . ($explicit ? 'id, ' : '') . 'workbook_id, slug, name, sort_order, created_at, updated_at)
                 VALUES (' . ($explicit ? ':id, ' : '') . ':w, :s, :n, :o, :now, :now)'
            )->execute($params + ($explicit ? [':id' => $snapId] : []));
            $tableId = (int)$db->lastInsertId();
        }
        sheetsApplySnapshotTable($tableId, $t, $now, $db);
    }
}

/** Columns, rows and cells of one table (see sheetsApplySnapshot). */
function sheetsApplySnapshotTable(int $tableId, array $t, string $now, PDO $db): void
{
    $snapCols = array_values(array_filter(is_array($t['columns'] ?? null) ? $t['columns'] : [], 'is_array'));
    $snapRows = array_values(array_filter(is_array($t['rows'] ?? null) ? $t['rows'] : [], 'is_array'));

    $existingCols = array_column(sheetsListColumns($tableId, $db), null, 'id');
    $keepCols = array_map(static fn(array $c): int => (int)($c['id'] ?? 0), $snapCols);
    foreach (array_diff(array_keys($existingCols), $keepCols) as $gone) {
        $db->prepare('DELETE FROM sheet_cells WHERE column_id = :c')->execute([':c' => $gone]);
        $db->prepare('DELETE FROM sheet_columns WHERE id = :c')->execute([':c' => $gone]);
    }
    $db->prepare("UPDATE sheet_columns SET slug = '~restore-' || id WHERE table_id = :t")->execute([':t' => $tableId]);
    $colMap = []; // snapshot column id => live column id
    foreach ($snapCols as $c) {
        $snapId = (int)($c['id'] ?? 0);
        $type = in_array($c['col_type'] ?? null, SHEETS_COLUMN_TYPES, true) ? $c['col_type'] : 'text';
        $params = [
            ':t' => $tableId, ':s' => (string)$c['slug'], ':n' => (string)$c['name'], ':ty' => $type,
            ':op' => sheetsEncodeColumnOptions(
                is_array($c['options'] ?? null) ? $c['options'] : [],
                in_array($c['footer'] ?? null, SHEETS_FOOTER_AGGREGATES, true) ? $c['footer'] : null
            ),
            ':f' => isset($c['formula']) && is_string($c['formula']) ? $c['formula'] : null,
            ':o' => (int)($c['sort_order'] ?? 0), ':now' => $now,
        ];
        if (isset($existingCols[$snapId])) {
            $db->prepare(
                'UPDATE sheet_columns SET slug = :s, name = :n, col_type = :ty, options_json = :op, formula = :f, sort_order = :o, updated_at = :now
                 WHERE id = :id AND table_id = :t'
            )->execute($params + [':id' => $snapId]);
            $colMap[$snapId] = $snapId;
        } else {
            $explicit = $snapId > 0 && sheetsIdFree($db, 'sheet_columns', $snapId);
            $db->prepare(
                'INSERT INTO sheet_columns (' . ($explicit ? 'id, ' : '') . 'table_id, slug, name, col_type, options_json, formula, sort_order, created_at, updated_at)
                 VALUES (' . ($explicit ? ':id, ' : '') . ':t, :s, :n, :ty, :op, :f, :o, :now, :now)'
            )->execute($params + ($explicit ? [':id' => $snapId] : []));
            $colMap[$snapId] = (int)$db->lastInsertId();
        }
    }

    $existingRows = $db->prepare('SELECT id FROM sheet_rows WHERE table_id = :t');
    $existingRows->execute([':t' => $tableId]);
    $existingRowIds = array_map('intval', $existingRows->fetchAll(PDO::FETCH_COLUMN));
    $keepRows = array_map(static fn(array $r): int => (int)($r['id'] ?? 0), $snapRows);
    foreach (array_diff($existingRowIds, $keepRows) as $gone) {
        $db->prepare('DELETE FROM sheet_cells WHERE row_id = :r')->execute([':r' => $gone]);
        $db->prepare('DELETE FROM sheet_rows WHERE id = :r')->execute([':r' => $gone]);
    }
    $existingRowIds = array_flip($existingRowIds);
    foreach ($snapRows as $r) {
        $snapId = (int)($r['id'] ?? 0);
        if (isset($existingRowIds[$snapId])) {
            $db->prepare('UPDATE sheet_rows SET sort_order = :o, version = version + 1, updated_at = :now WHERE id = :id')
                ->execute([':o' => (int)($r['sort_order'] ?? 0), ':now' => $now, ':id' => $snapId]);
            $rowId = $snapId;
        } else {
            $explicit = $snapId > 0 && sheetsIdFree($db, 'sheet_rows', $snapId);
            $db->prepare(
                'INSERT INTO sheet_rows (' . ($explicit ? 'id, ' : '') . 'table_id, sort_order, version, created_at, updated_at)
                 VALUES (' . ($explicit ? ':id, ' : '') . ':t, :o, 1, :now, :now)'
            )->execute([':t' => $tableId, ':o' => (int)($r['sort_order'] ?? 0), ':now' => $now] + ($explicit ? [':id' => $snapId] : []));
            $rowId = (int)$db->lastInsertId();
        }
        $cells = is_array($r['cells'] ?? null) ? $r['cells'] : [];
        $patch = [];
        foreach ($colMap as $snapColId => $liveColId) {
            $v = $cells[$snapColId] ?? '';
            $patch[$liveColId] = is_scalar($v) ? (string)$v : '';
        }
        sheetsWriteCells($rowId, $patch, $db);
    }
}
