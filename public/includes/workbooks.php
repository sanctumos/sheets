<?php
// Sanctum Sheets - workbooks: CRUD, workbook-level optimistic locking for structural writes, trash,
// soft edit lease, sheets_fts maintenance and workbook.* outbox events (every structural write emits
// workbook.updated). Tables/columns/rows live in tables.php; revisions in revisions.php.

require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/agent_policies.php';
require_once __DIR__ . '/tables.php';
require_once __DIR__ . '/revisions.php';
require_once __DIR__ . '/outbox.php';
require_once __DIR__ . '/sharing.php';

const SHEETS_LEASE_TTL_SECONDS = 300;
const SHEETS_MAX_TITLE_LENGTH = 300;

// ---------------------------------------------------------------- shaping / lookup

function sheetsLeaseActive(array $row): bool
{
    return $row['locked_by'] !== null && $row['lock_expires_at'] !== null && (string)$row['lock_expires_at'] > sheetsUtcNow();
}

/** Public workbook shape. An expired lease is reported as no lease. */
function sheetsShapeWorkbook(array $r): array
{
    $active = sheetsLeaseActive($r);
    return [
        'id' => (int)$r['id'],
        'slug' => (string)$r['slug'],
        'title' => (string)$r['title'],
        'version' => (int)$r['version'],
        'lease' => [
            'active' => $active,
            'locked_by' => $active ? (int)$r['locked_by'] : null,
            'lock_expires_at' => $active ? (string)$r['lock_expires_at'] : null,
        ],
        'created_by_user_id' => (int)$r['created_by_user_id'],
        'updated_by_user_id' => (int)$r['updated_by_user_id'],
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
        'trashed_at' => $r['trashed_at'],
    ];
}

function sheetsFetchWorkbookRow(int $id, PDO $db): ?array
{
    $stmt = $db->prepare('SELECT * FROM workbooks WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function sheetsGetWorkbook(int $id, bool $includeTrashed = false, ?PDO $db = null): ?array
{
    $row = sheetsFetchWorkbookRow($id, $db ?? sheetsGetDb());
    if ($row === null || (!$includeTrashed && $row['trashed_at'] !== null)) {
        return null;
    }
    return sheetsShapeWorkbook($row);
}

function sheetsRequireWorkbook(int $id, bool $includeTrashed = false, ?PDO $db = null): array
{
    return sheetsGetWorkbook($id, $includeTrashed, $db) ?? throw new SheetsNotFoundException('Workbook not found.', 'workbook.not_found');
}

/** 404 when missing, 409 workbook.trashed when in the trash. */
function sheetsRequireWritableWorkbook(int $id, PDO $db): array
{
    $wb = sheetsRequireWorkbook($id, true, $db);
    if ($wb['trashed_at'] !== null) {
        throw new SheetsConflictException('Workbook is in the trash; restore it first.', 'workbook.trashed', ['workbook' => $wb]);
    }
    return $wb;
}

/**
 * Workbook plus its tables (each with columns, and rows when $includeRows). Used by get-workbook and as the
 * live snapshot attached to workbook.version_conflict.
 */
function sheetsGetWorkbookStructure(int $id, bool $includeRows = false, bool $includeTrashed = false, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $wb = sheetsRequireWorkbook($id, $includeTrashed, $db);
    $tables = sheetsListTables($id, $db);
    foreach ($tables as &$t) {
        $t['columns'] = sheetsListColumns($t['id'], $db);
        if ($includeRows) {
            $t['rows'] = sheetsListRows($t['id'], ['limit' => PHP_INT_MAX], $db);
        }
    }
    unset($t);
    return $wb + ['tables' => $tables];
}

// ---------------------------------------------------------------- validation

function sheetsCleanTitle(mixed $v): string
{
    $title = trim(is_scalar($v) ? (string)$v : '');
    if ($title === '') {
        throw new SheetsValidationException('title is required.', 'validation.invalid_title');
    }
    if (mb_strlen($title) > SHEETS_MAX_TITLE_LENGTH) {
        throw new SheetsValidationException('title is too long (max ' . SHEETS_MAX_TITLE_LENGTH . ' characters).', 'validation.invalid_title');
    }
    return $title;
}

/** Workbook slugs are globally unique (trashed workbooks keep theirs). */
function sheetsWorkbookSlugTaken(string $slug, ?int $exceptId, PDO $db): bool
{
    $stmt = $db->prepare('SELECT 1 FROM workbooks WHERE slug = :s AND id != :x');
    $stmt->execute([':s' => $slug, ':x' => $exceptId ?? 0]);
    return $stmt->fetchColumn() !== false;
}

// ---------------------------------------------------------------- write plumbing

/** 409 workbook.version_conflict carrying the live workbook (with tables and columns). */
function sheetsWorkbookConflict(int $id, int $expected, PDO $db): SheetsConflictException
{
    $live = sheetsGetWorkbookStructure($id, false, true, $db);
    return new SheetsConflictException(
        'Workbook has been changed since you loaded it.',
        'workbook.version_conflict',
        ['workbook' => $live, 'current_version' => $live['version']],
        ['expected_version' => $expected, 'current_version' => $live['version']]
    );
}

/**
 * Run a structural write under the workbook optimistic lock. Requires $data['expected_version'] to equal the
 * workbook version. The version bump is the first statement so SQLite takes the write lock before anything is
 * read. After $fn runs, a revision with the full snapshot is cut and the workbook's FTS rows are rebuilt.
 *
 * $beforeOperation (B5, VISUAL-SPEC §8.1 item 2) marks a risky write ("deleting column Notes"): when row writes
 * exist since the latest revision, a "Before {operation}" revision of the pre-change state is cut first, in the same
 * transaction (see sheetsCutBeforeRisky), and returned as revision_before.
 *
 * @return array{workbook: array, result: mixed, revision: array, revision_before: ?array}
 */
function sheetsStructuralWrite(int $workbookId, array $data, int $userId, PDO $db, string $summary, callable $fn, ?string $beforeOperation = null): array
{
    $expected = sheetsExpectedVersion($data);
    return sheetsTransaction($db, function () use ($workbookId, $expected, $userId, $db, $summary, $fn, $beforeOperation): array {
        $stmt = $db->prepare(
            'UPDATE workbooks SET version = version + 1, updated_by_user_id = :u, updated_at = :n
             WHERE id = :id AND version = :v AND trashed_at IS NULL'
        );
        $stmt->execute([':u' => $userId, ':n' => sheetsUtcNow(), ':id' => $workbookId, ':v' => $expected]);
        if ($stmt->rowCount() !== 1) {
            sheetsRequireWritableWorkbook($workbookId, $db);
            throw sheetsWorkbookConflict($workbookId, $expected, $db);
        }
        $before = $beforeOperation === null ? null : sheetsCutBeforeRisky($workbookId, $beforeOperation, $userId, $db, true);
        $result = $fn(sheetsRequireWorkbook($workbookId, false, $db));
        $revision = sheetsCutRevision($workbookId, $summary, $userId, $db);
        sheetsFtsSyncWorkbook($workbookId, $db);
        $wb = sheetsRequireWorkbook($workbookId, false, $db);
        sheetsEmitWorkbookEvent($db, 'workbook.updated', $wb, $userId, ['change_summary' => $revision['change_summary']]);
        return ['workbook' => $wb, 'result' => $result, 'revision' => $revision, 'revision_before' => $before];
    });
}

/**
 * Record a row-level change on the workbook (updated_at / updated_by) WITHOUT bumping its version, so two people
 * editing different rows never conflict. Throws 404 / 409 workbook.trashed when the workbook is not writable.
 */
function sheetsTouchWorkbook(int $workbookId, int $userId, PDO $db): void
{
    $stmt = $db->prepare('UPDATE workbooks SET updated_by_user_id = :u, updated_at = :n WHERE id = :id AND trashed_at IS NULL');
    $stmt->execute([':u' => $userId, ':n' => sheetsUtcNow(), ':id' => $workbookId]);
    if ($stmt->rowCount() !== 1) {
        sheetsRequireWritableWorkbook($workbookId, $db);
    }
}

// ---------------------------------------------------------------- CRUD

/**
 * Create a workbook at version 1 plus its first revision. Fields: title (required), slug (default from title; a
 * derived slug gets -2, -3... on collision, an explicit one is a 409). The workbook starts empty (no tables).
 */
function sheetsCreateWorkbook(array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $title = sheetsCleanTitle($data['title'] ?? '');
    $explicit = isset($data['slug']) && $data['slug'] !== '';
    $slug = $explicit ? sheetsValidateSlug($data['slug']) : sheetsSlugify($title, 'workbook');
    return sheetsTransaction($db, function () use ($db, $title, $slug, $explicit, $userId, $data): array {
        if ($explicit && sheetsWorkbookSlugTaken($slug, null, $db)) {
            throw new SheetsConflictException('A workbook with this slug already exists.', 'workbook.slug_exists');
        }
        $slug = sheetsUniqueSlug($slug, static fn(string $s): bool => sheetsWorkbookSlugTaken($s, null, $db));
        $now = sheetsUtcNow();
        $db->prepare(
            'INSERT INTO workbooks (slug, title, version, created_by_user_id, updated_by_user_id, created_at, updated_at)
             VALUES (:s, :t, 1, :u, :u, :n, :n)'
        )->execute([':s' => $slug, ':t' => $title, ':u' => $userId, ':n' => $now]);
        $id = (int)$db->lastInsertId();
        $summary = isset($data['change_summary']) && is_string($data['change_summary']) && trim($data['change_summary']) !== ''
            ? $data['change_summary'] : 'Created';
        sheetsCutRevision($id, $summary, $userId, $db);
        sheetsFtsSyncWorkbook($id, $db);
        $wb = sheetsRequireWorkbook($id, false, $db);
        sheetsEmitWorkbookEvent($db, 'workbook.created', $wb, $userId);
        return $wb;
    });
}

/** Structural update of title and/or slug. Requires expected_version (workbook). */
function sheetsUpdateWorkbook(int $id, array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $hasTitle = array_key_exists('title', $data);
    $hasSlug = array_key_exists('slug', $data) && $data['slug'] !== '' && $data['slug'] !== null;
    if (!$hasTitle && !$hasSlug) {
        sheetsExpectedVersion($data);
        throw new SheetsValidationException('Nothing to update (title, slug).', 'validation.no_changes');
    }
    $title = $hasTitle ? sheetsCleanTitle($data['title']) : null;
    $slug = $hasSlug ? sheetsValidateSlug($data['slug']) : null;
    $out = sheetsStructuralWrite($id, $data, $userId, $db, (string)($data['change_summary'] ?? 'Updated workbook'), function (array $wb) use ($db, $id, $title, $slug): void {
        if ($slug !== null && $slug !== $wb['slug'] && sheetsWorkbookSlugTaken($slug, $id, $db)) {
            throw new SheetsConflictException('A workbook with this slug already exists.', 'workbook.slug_exists');
        }
        $db->prepare('UPDATE workbooks SET title = :t, slug = :s WHERE id = :id')
            ->execute([':t' => $title ?? $wb['title'], ':s' => $slug ?? $wb['slug'], ':id' => $id]);
    });
    return $out['workbook'];
}

/**
 * include_share adds share_token / share_url / share_expires_at / share_active (authenticated list-workbooks only).
 *
 * @param array{include_trashed?:mixed,trashed_only?:mixed,limit?:mixed,offset?:mixed,include_share?:mixed} $filters
 * @return list<array<string,mixed>>
 */
function sheetsListWorkbooks(array $filters = [], ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $where = '';
    if (!empty($filters['trashed_only'])) {
        $where = ' WHERE w.trashed_at IS NOT NULL';
    } elseif (empty($filters['include_trashed'])) {
        $where = ' WHERE w.trashed_at IS NULL';
    }
    $limit = isset($filters['limit']) && is_numeric($filters['limit']) ? max(1, min(500, (int)$filters['limit'])) : 100;
    $offset = isset($filters['offset']) && is_numeric($filters['offset']) ? max(0, (int)$filters['offset']) : 0;
    $stmt = $db->query(
        'SELECT w.*, (SELECT COUNT(*) FROM sheet_tables t WHERE t.workbook_id = w.id) AS table_count FROM workbooks w'
        . $where . ' ORDER BY w.updated_at DESC, w.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
    );
    $share = !empty($filters['include_share']);
    return array_map(
        static fn(array $r): array => sheetsShapeWorkbook($r) + ['table_count' => (int)$r['table_count']]
            + ($share ? sheetsWorkbookShareFields($r) : []),
        $stmt->fetchAll(PDO::FETCH_ASSOC)
    );
}

/**
 * Soft delete: set trashed_at, clear the lease, drop the workbook from FTS. Version is unchanged.
 * When $expectedVersion is given it is enforced (409 workbook.version_conflict).
 */
function sheetsTrashWorkbook(int $id, int $userId, ?int $expectedVersion = null, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    return sheetsTransaction($db, function () use ($db, $id, $userId, $expectedVersion): array {
        $stmt = $db->prepare(
            'UPDATE workbooks SET trashed_at = :t, locked_by = NULL, lock_expires_at = NULL, updated_by_user_id = :u, updated_at = :t
             WHERE id = :id AND trashed_at IS NULL AND (:v IS NULL OR version = :v)'
        );
        $stmt->execute([':t' => sheetsUtcNow(), ':u' => $userId, ':id' => $id, ':v' => $expectedVersion]);
        if ($stmt->rowCount() !== 1) {
            sheetsRequireWritableWorkbook($id, $db);
            throw sheetsWorkbookConflict($id, (int)$expectedVersion, $db);
        }
        sheetsFtsSyncWorkbook($id, $db);
        $wb = sheetsRequireWorkbook($id, true, $db);
        sheetsEmitWorkbookEvent($db, 'workbook.trashed', $wb, $userId);
        return $wb;
    });
}

/**
 * Clear trashed_at. VISUAL-SPEC §4.3: when another workbook already uses the slug, the workbook is restored as
 * {slug}-2, {slug}-3 ... (the returned shape carries the new slug). Version is unchanged. The JSON restore API and
 * the Home `Restore` button share this one behaviour.
 */
function sheetsRestoreWorkbook(int $id, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    return sheetsTransaction($db, function () use ($db, $id, $userId): array {
        $wb = sheetsRequireWorkbook($id, true, $db);
        if ($wb['trashed_at'] === null) {
            throw new SheetsConflictException('Workbook is not in the trash.', 'workbook.not_trashed', ['workbook' => $wb]);
        }
        $slug = sheetsUniqueSlug($wb['slug'], static fn(string $s): bool => sheetsWorkbookSlugTaken($s, $id, $db));
        $db->prepare('UPDATE workbooks SET trashed_at = NULL, slug = :s, updated_by_user_id = :u, updated_at = :n WHERE id = :id')
            ->execute([':s' => $slug, ':u' => $userId, ':n' => sheetsUtcNow(), ':id' => $id]);
        sheetsFtsSyncWorkbook($id, $db);
        $wb = sheetsRequireWorkbook($id, false, $db);
        sheetsEmitWorkbookEvent($db, 'workbook.restored', $wb, $userId);
        return $wb;
    });
}

/**
 * `Delete forever` (VISUAL-SPEC §4.1): permanently remove a workbook that is already in the trash. Tables, columns,
 * rows, cells, revisions, proposals and per-workbook policies go with it (ON DELETE CASCADE). A live workbook is a
 * 409 workbook.not_trashed: it must be moved to Trash first. No outbox event (there is no workbook.deleted event).
 *
 * @return array the workbook as it was just before deletion
 */
function sheetsPurgeWorkbook(int $id, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    return sheetsTransaction($db, function () use ($db, $id): array {
        $wb = sheetsRequireWorkbook($id, true, $db);
        if ($wb['trashed_at'] === null) {
            throw new SheetsConflictException('Move the workbook to Trash before deleting it forever.', 'workbook.not_trashed', ['workbook' => $wb]);
        }
        $db->prepare('DELETE FROM sheets_fts WHERE workbook_id = CAST(:w AS INTEGER)')->execute([':w' => $id]);
        $db->prepare('DELETE FROM workbooks WHERE id = :id')->execute([':id' => $id]);
        return $wb;
    });
}

// ---------------------------------------------------------------- admin UI default structure (§4.2, B10)

const SHEETS_UI_DEFAULT_WORKBOOK_TITLE = 'Untitled workbook';
const SHEETS_UI_DEFAULT_TABLE = 'Table 1';
const SHEETS_UI_DEFAULT_COLUMN = 'Name';

/**
 * `+ New workbook` (VISUAL-SPEC §4.2, §0.4 B10): a workbook titled `Untitled workbook` (or $title) holding one
 * table `Table 1` with one Text column `Name` and one empty row, created in ONE transaction with ONE revision (v1).
 * This is the admin UI path only: the JSON create-workbook API (sheetsCreateWorkbook) still creates an empty
 * workbook for agents.
 *
 * @return array{workbook: array, table: array, column: array, row: array}
 */
function sheetsCreateWorkbookForUi(int $userId, ?string $title = null, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $title = sheetsCleanTitle($title === null || trim($title) === '' ? SHEETS_UI_DEFAULT_WORKBOOK_TITLE : $title);
    return sheetsTransaction($db, function () use ($db, $title, $userId): array {
        $slug = sheetsUniqueSlug(sheetsSlugify($title, 'workbook'), static fn(string $s): bool => sheetsWorkbookSlugTaken($s, null, $db));
        $now = sheetsUtcNow();
        $db->prepare(
            'INSERT INTO workbooks (slug, title, version, created_by_user_id, updated_by_user_id, created_at, updated_at)
             VALUES (:s, :t, 1, :u, :u, :n, :n)'
        )->execute([':s' => $slug, ':t' => $title, ':u' => $userId, ':n' => $now]);
        $wbId = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO sheet_tables (workbook_id, slug, name, sort_order, created_at, updated_at) VALUES (:w, :s, :n, 1, :t, :t)')
            ->execute([':w' => $wbId, ':s' => sheetsSlugify(SHEETS_UI_DEFAULT_TABLE, 'table'), ':n' => SHEETS_UI_DEFAULT_TABLE, ':t' => $now]);
        $tableId = (int)$db->lastInsertId();
        $db->prepare(
            "INSERT INTO sheet_columns (table_id, slug, name, col_type, options_json, sort_order, formula, created_at, updated_at)
             VALUES (:t, :s, :n, 'text', :o, 1, NULL, :now, :now)"
        )->execute([':t' => $tableId, ':s' => sheetsSlugify(SHEETS_UI_DEFAULT_COLUMN, 'column'), ':n' => SHEETS_UI_DEFAULT_COLUMN,
            ':o' => sheetsEncodeColumnOptions([], null), ':now' => $now]);
        $columnId = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO sheet_rows (table_id, sort_order, version, created_at, updated_at) VALUES (:t, 1, 1, :n, :n)')
            ->execute([':t' => $tableId, ':n' => $now]);
        $rowId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO sheet_cells (row_id, column_id, value_text, created_at, updated_at) VALUES (:r, :c, '', :n, :n)")
            ->execute([':r' => $rowId, ':c' => $columnId, ':n' => $now]);
        sheetsCutRevision($wbId, 'Created', $userId, $db);
        sheetsFtsSyncWorkbook($wbId, $db);
        $wb = sheetsRequireWorkbook($wbId, false, $db);
        sheetsEmitWorkbookEvent($db, 'workbook.created', $wb, $userId);
        return [
            'workbook' => $wb,
            'table' => sheetsRequireTable($tableId, $db),
            'column' => sheetsRequireColumn($columnId, $db),
            'row' => sheetsRequireRow($rowId, $db),
        ];
    });
}

// ---------------------------------------------------------------- soft lease (courtesy only)

/**
 * Take (or re-take) the lease for SHEETS_LEASE_TTL_SECONDS. 409 lease.held when someone else's lease is active,
 * unless $force. The lease never blocks a save that carries the correct expected_version.
 */
function sheetsAcquireLease(int $id, int $userId, bool $force = false, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $wb = sheetsRequireWorkbook($id, false, $db);
    if (!$force && $wb['lease']['active'] && $wb['lease']['locked_by'] !== $userId) {
        throw new SheetsConflictException('Another user is editing this workbook.', 'lease.held', ['lease' => $wb['lease']]);
    }
    return sheetsSetLease($id, $userId, $db);
}

/** Extend the caller's active lease from now. 409 lease.not_held when the caller holds no active lease. */
function sheetsRenewLease(int $id, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $wb = sheetsRequireWorkbook($id, false, $db);
    if (!$wb['lease']['active'] || $wb['lease']['locked_by'] !== $userId) {
        throw new SheetsConflictException('You do not hold an active lease on this workbook.', 'lease.not_held', ['lease' => $wb['lease']]);
    }
    return sheetsSetLease($id, $userId, $db);
}

/** Idempotent when no lease is active. Only the holder (or an admin) may release someone's active lease. */
function sheetsReleaseLease(int $id, int $userId, bool $isAdmin = false, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $wb = sheetsRequireWorkbook($id, false, $db);
    if ($wb['lease']['active'] && $wb['lease']['locked_by'] !== $userId && !$isAdmin) {
        throw new SheetsConflictException('Another user holds the lease.', 'lease.held', ['lease' => $wb['lease']]);
    }
    $db->prepare('UPDATE workbooks SET locked_by = NULL, lock_expires_at = NULL WHERE id = :id')->execute([':id' => $id]);
    return sheetsRequireWorkbook($id, false, $db);
}

function sheetsSetLease(int $id, int $userId, PDO $db): array
{
    $db->prepare('UPDATE workbooks SET locked_by = :u, lock_expires_at = :e WHERE id = :id')
        ->execute([':u' => $userId, ':e' => sheetsUtcPlus(SHEETS_LEASE_TTL_SECONDS), ':id' => $id]);
    return sheetsRequireWorkbook($id, false, $db);
}

// ---------------------------------------------------------------- FTS
//
// sheets_fts holds one entry per live workbook (table_id/row_id NULL, title only), one per table (row_id NULL,
// title + table name) and one per row (title + table name + the row's searchable cell text). Trashed workbooks
// have no entries. Ids are stored as integers via CAST so equality lookups are type-stable.

const SHEETS_FTS_ROW_SQL = "SELECT r.id AS row_id, t.id AS table_id, t.name AS table_name,
        COALESCE((SELECT group_concat(c.value_text, ' ') FROM (
            SELECT sc.value_text FROM sheet_cells sc JOIN sheet_columns col ON col.id = sc.column_id
            WHERE sc.row_id = r.id AND sc.value_text != '' AND col.col_type != 'checkbox'
            ORDER BY col.sort_order, col.id) c), '') AS cell_text
    FROM sheet_rows r JOIN sheet_tables t ON t.id = r.table_id";

function sheetsFtsInsert(PDO $db, int $workbookId, ?int $tableId, ?int $rowId, string $title, string $tableName, string $cellText): void
{
    $db->prepare(
        'INSERT INTO sheets_fts (workbook_id, table_id, row_id, workbook_title, table_name, cell_text)
         VALUES (CAST(:w AS INTEGER), CAST(:t AS INTEGER), CAST(:r AS INTEGER), :wt, :tn, :ct)'
    )->execute([':w' => $workbookId, ':t' => $tableId, ':r' => $rowId, ':wt' => $title, ':tn' => $tableName, ':ct' => $cellText]);
}

/** Rebuild every FTS entry of one workbook (removes them all when it is trashed or gone). */
function sheetsFtsSyncWorkbook(int $workbookId, PDO $db): void
{
    $db->prepare('DELETE FROM sheets_fts WHERE workbook_id = CAST(:w AS INTEGER)')->execute([':w' => $workbookId]);
    $wb = sheetsFetchWorkbookRow($workbookId, $db);
    if ($wb === null || $wb['trashed_at'] !== null) {
        return;
    }
    $title = (string)$wb['title'];
    sheetsFtsInsert($db, $workbookId, null, null, $title, '', '');
    $tables = $db->prepare('SELECT id, name FROM sheet_tables WHERE workbook_id = :w ORDER BY sort_order, id');
    $tables->execute([':w' => $workbookId]);
    foreach ($tables->fetchAll(PDO::FETCH_ASSOC) as $t) {
        sheetsFtsInsert($db, $workbookId, (int)$t['id'], null, $title, (string)$t['name'], '');
    }
    $rows = $db->prepare(SHEETS_FTS_ROW_SQL . ' WHERE t.workbook_id = :w ORDER BY t.sort_order, r.sort_order, r.id');
    $rows->execute([':w' => $workbookId]);
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        sheetsFtsInsert($db, $workbookId, (int)$r['table_id'], (int)$r['row_id'], $title, (string)$r['table_name'], (string)$r['cell_text']);
    }
}

/** Refresh the FTS entry of one row (removed when the row is gone or its workbook is trashed). */
function sheetsFtsSyncRow(int $rowId, PDO $db): void
{
    $db->prepare('DELETE FROM sheets_fts WHERE row_id = CAST(:r AS INTEGER)')->execute([':r' => $rowId]);
    $stmt = $db->prepare(
        'SELECT x.*, w.id AS workbook_id, w.title, w.trashed_at FROM (' . SHEETS_FTS_ROW_SQL . ' WHERE r.id = :r) x
         JOIN sheet_tables t2 ON t2.id = x.table_id JOIN workbooks w ON w.id = t2.workbook_id'
    );
    $stmt->execute([':r' => $rowId]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($r !== false && $r['trashed_at'] === null) {
        sheetsFtsInsert($db, (int)$r['workbook_id'], (int)$r['table_id'], $rowId, (string)$r['title'], (string)$r['table_name'], (string)$r['cell_text']);
    }
}
