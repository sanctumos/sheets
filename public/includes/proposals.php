<?php
// Sanctum Sheets - proposals inbox (VISUAL-SPEC §9). Agents (and humans) submit `cell_patch` / `row_patch` proposals
// against ONE row (or one new row); a human accepts (applied as that human, then the workbook version is bumped and a
// revision "Accepted {author}'s proposal" is cut), rejects, or the author withdraws. One proposal per action - there is
// deliberately no bulk create/accept/reject (§9.4).
//
// Types: cell_patch (row_id required) -> "± Cells"; row_patch with row_id -> "± Row"; row_patch without row_id ->
// "＋ Row" (base_version stored as 0).
//
// patch_json: {"cells": {"<column_id>": "<stored text>"}, "columns": {"<column_id>": {"slug","name","col_type"}}}
// The column snapshot taken at submit lets `stale` detect deleted / retyped / now-formula columns without a schema
// change. After a ＋ Row accept, "applied_row_id" records the created row. A1 addresses are never stored.

require_once __DIR__ . '/workbooks.php';
require_once __DIR__ . '/outbox.php';

const SHEETS_PROPOSAL_TYPES = ['cell_patch', 'row_patch'];
const SHEETS_PROPOSAL_STATUSES = ['pending', 'accepted', 'rejected', 'withdrawn'];
const SHEETS_PROPOSAL_MAX_TEXT = 2000;
const SHEETS_PROPOSAL_RATE_WINDOW_SECONDS = 3600;
/** Minutes after a rejection during which its reviewer may undo it. */
const SHEETS_PROPOSAL_UNDO_MINUTES = 15;

// ---------------------------------------------------------------- input helpers

/** 400 proposal.bulk_not_supported when a request tries to act on more than one proposal. */
function sheetsRejectBulkProposalInput(array $in): void
{
    $bulk = ($in !== [] && array_is_list($in));
    foreach (['proposals', 'ids', 'proposal_ids', 'rows'] as $k) {
        $bulk = $bulk || array_key_exists($k, $in);
    }
    foreach (['id', 'proposal_id'] as $k) {
        $bulk = $bulk || (isset($in[$k]) && is_array($in[$k]));
    }
    if ($bulk) {
        throw new SheetsValidationException('One proposal per request; there is no bulk proposal endpoint.', 'proposal.bulk_not_supported');
    }
}

/** The single proposal id of a decide/withdraw request (id or proposal_id). */
function sheetsProposalIdFromInput(array $in): int
{
    sheetsRejectBulkProposalInput($in);
    return sheetsApiId($in, 'id', 'proposal_id');
}

function sheetsProposalCleanText(mixed $v, string $field): string
{
    if ($v === null) {
        return '';
    }
    if (!is_string($v) || mb_strlen(trim($v)) > SHEETS_PROPOSAL_MAX_TEXT) {
        throw new SheetsValidationException("$field must be a string of at most " . SHEETS_PROPOSAL_MAX_TEXT . ' characters.', 'validation.invalid_' . $field);
    }
    return trim($v);
}

/** Optional positive id from $in[$key]; null when absent / null / ''. */
function sheetsProposalOptionalId(array $in, string $key): ?int
{
    $v = $in[$key] ?? null;
    if ($v === null || $v === '') {
        return null;
    }
    if (is_int($v) && $v > 0) {
        return $v;
    }
    if (is_string($v) && preg_match('/^[1-9]\d{0,17}$/', trim($v)) === 1) {
        return (int)trim($v);
    }
    throw new SheetsValidationException("$key must be a positive integer.", 'validation.invalid_' . $key);
}

// ---------------------------------------------------------------- policy / rate limit

function sheetsProposalsCreatedLastHour(int $userId, PDO $db): int
{
    $since = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->modify('-' . SHEETS_PROPOSAL_RATE_WINDOW_SECONDS . ' seconds')->format('Y-m-d\TH:i:s\Z');
    $stmt = $db->prepare('SELECT COUNT(*) FROM proposals WHERE created_by_user_id = :u AND created_at >= :s');
    $stmt->execute([':u' => $userId, ':s' => $since]);
    return (int)$stmt->fetchColumn();
}

/** Agents only: read_only -> 403 policy.proposal_denied; at/over the hourly cap -> 429 proposal.rate_limited. */
function sheetsRequireProposalAllowed(array $actor, int $workbookId, PDO $db): void
{
    if (($actor['account_type'] ?? 'human') !== 'agent') {
        return;
    }
    $userId = (int)$actor['id'];
    if (sheetsResolveAgentPolicyLevel($userId, $workbookId, $db) === 'read_only') {
        throw new SheetsForbiddenException('Your agent policy does not allow submitting proposals.', 'policy.proposal_denied');
    }
    $limit = sheetsResolveAgentMaxProposalsPerHour($userId, $workbookId, $db);
    if (sheetsProposalsCreatedLastHour($userId, $db) >= $limit) {
        throw new SheetsRateLimitedException(
            "Proposal limit reached ($limit per hour); try again later.",
            'proposal.rate_limited',
            ['max_proposals_per_hour' => $limit, 'window_seconds' => SHEETS_PROPOSAL_RATE_WINDOW_SECONDS]
        );
    }
}

function sheetsRequireHumanActor(array $actor): void
{
    if (($actor['account_type'] ?? '') !== 'human') {
        throw new SheetsForbiddenException('This action requires a human account.', 'auth.human_required');
    }
}

// ---------------------------------------------------------------- shaping / fetching

const SHEETS_PROPOSAL_SELECT =
    'SELECT p.*, w.title AS workbook_title, w.trashed_at AS workbook_trashed_at, t.name AS table_name,
            r.version AS live_version,
            au.username AS author_username, au.account_type AS author_account_type, ru.username AS reviewer_username
     FROM proposals p
     JOIN workbooks w ON w.id = p.workbook_id
     LEFT JOIN sheet_tables t ON t.id = p.table_id
     LEFT JOIN sheet_rows r ON r.id = p.row_id
     JOIN users au ON au.id = p.created_by_user_id
     LEFT JOIN users ru ON ru.id = p.reviewed_by_user_id';

/** @return array{cells: array<int,string>, columns: array<int,array{slug:string,name:string,col_type:string}>, applied_row_id: ?int} */
function sheetsDecodeProposalPatch(string $json): array
{
    $d = json_decode($json, true);
    $d = is_array($d) ? $d : [];
    $cells = [];
    foreach (is_array($d['cells'] ?? null) ? $d['cells'] : [] as $k => $v) {
        $cells[(int)$k] = (string)$v;
    }
    $columns = [];
    foreach (is_array($d['columns'] ?? null) ? $d['columns'] : [] as $k => $c) {
        $columns[(int)$k] = [
            'slug' => (string)($c['slug'] ?? ''), 'name' => (string)($c['name'] ?? ''), 'col_type' => (string)($c['col_type'] ?? ''),
        ];
    }
    $applied = $d['applied_row_id'] ?? null;
    return ['cells' => $cells, 'columns' => $columns, 'applied_row_id' => is_int($applied) ? $applied : null];
}

/**
 * Stale reasons for a proposal against the live table: the row version moved (existing rows only), or a target
 * column was deleted, changed col_type, or became a formula column.
 *
 * @param array<int,array<string,mixed>> $liveColumns column_id => shaped column
 * @return list<array<string,mixed>>
 */
function sheetsProposalStaleReasons(array $row, array $patch, array $liveColumns): array
{
    $reasons = [];
    if ($row['row_id'] !== null && (int)$row['live_version'] !== (int)$row['base_version']) {
        $reasons[] = ['code' => 'row_changed', 'base_version' => (int)$row['base_version'], 'live_version' => (int)$row['live_version']];
    }
    foreach (array_keys($patch['cells']) as $colId) {
        $was = $patch['columns'][$colId] ?? ['slug' => '', 'name' => '', 'col_type' => ''];
        $live = $liveColumns[$colId] ?? null;
        if ($live === null) {
            $reasons[] = ['code' => 'column_deleted', 'column_id' => $colId, 'name' => $was['name']];
        } elseif ($live['col_type'] !== $was['col_type']) {
            $reasons[] = ['code' => 'column_type_changed', 'column_id' => $colId, 'name' => $live['name'], 'from' => $was['col_type'], 'to' => $live['col_type']];
        } elseif ($live['formula'] !== null) {
            $reasons[] = ['code' => 'column_now_formula', 'column_id' => $colId, 'name' => $live['name']];
        }
    }
    return $reasons;
}

/** @return array<string,mixed> */
function sheetsShapeProposal(array $r, PDO $db): array
{
    $patch = sheetsDecodeProposalPatch((string)$r['patch_json']);
    $rowId = $r['row_id'] === null ? null : (int)$r['row_id'];
    $pending = $r['status'] === 'pending';
    $reasons = [];
    $current = null;
    if ($pending && $r['table_id'] !== null) {
        $liveColumns = array_column(sheetsListColumns((int)$r['table_id'], $db), null, 'id');
        $reasons = sheetsProposalStaleReasons($r, $patch, $liveColumns);
    }
    if ($rowId !== null) {
        $cells = sheetsLoadRowCells([$rowId], $db)[$rowId];
        $current = [];
        foreach (array_keys($patch['cells']) as $colId) {
            $current[$colId] = $cells[$colId] ?? null;
        }
    }
    return [
        'id' => (int)$r['id'],
        'proposal_type' => (string)$r['proposal_type'],
        'kind' => $r['proposal_type'] === 'cell_patch' ? 'cells' : ($rowId === null ? 'new_row' : 'row'),
        'status' => (string)$r['status'],
        'workbook_id' => (int)$r['workbook_id'],
        'workbook_title' => (string)$r['workbook_title'],
        'workbook_trashed' => $r['workbook_trashed_at'] !== null,
        'table_id' => $r['table_id'] === null ? null : (int)$r['table_id'],
        'table_name' => $r['table_name'],
        'row_id' => $rowId,
        'base_version' => (int)$r['base_version'],
        'live_version' => $r['live_version'] === null ? null : (int)$r['live_version'],
        'stale' => $reasons !== [],
        'stale_reasons' => $reasons,
        'cells' => $patch['cells'],
        'columns' => $patch['columns'],
        'current_cells' => $current,
        'applied_row_id' => $patch['applied_row_id'],
        'rationale' => (string)$r['rationale'],
        'created_by_user_id' => (int)$r['created_by_user_id'],
        'author' => ['id' => (int)$r['created_by_user_id'], 'username' => (string)$r['author_username'], 'account_type' => (string)$r['author_account_type']],
        'author_username' => (string)$r['author_username'],
        'author_account_type' => (string)$r['author_account_type'],
        'reviewed_by_user_id' => $r['reviewed_by_user_id'] === null ? null : (int)$r['reviewed_by_user_id'],
        'reviewer_username' => $r['reviewer_username'],
        'review_note' => (string)$r['review_note'],
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
        'reviewed_at' => $r['reviewed_at'],
    ];
}

function sheetsFetchProposalRow(int $id, PDO $db): ?array
{
    $stmt = $db->prepare(SHEETS_PROPOSAL_SELECT . ' WHERE p.id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function sheetsRequireProposalRow(int $id, PDO $db): array
{
    return sheetsFetchProposalRow($id, $db) ?? throw new SheetsNotFoundException('Proposal not found.', 'proposal.not_found');
}

/** One proposal, including ones on a trashed workbook (flagged `workbook_trashed`). 404 proposal.not_found. */
function sheetsGetProposal(int $id, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    return sheetsShapeProposal(sheetsRequireProposalRow($id, $db), $db);
}

/**
 * Review queue. Pending first, oldest first; then decided ones, most recently decided first. Proposals on trashed
 * workbooks are hidden (never deleted). Filters: workbook_id (alias wb), status, created_by_user_id, limit (1..200,
 * default 50), offset.
 *
 * @return list<array<string,mixed>>
 */
function sheetsListProposals(array $filters = [], ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $where = ['w.trashed_at IS NULL'];
    $params = [];
    $wb = $filters['workbook_id'] ?? $filters['wb'] ?? null;
    if ($wb !== null && $wb !== '') {
        if (!is_numeric($wb) || (int)$wb < 1) {
            throw new SheetsValidationException('workbook_id must be a positive integer.', 'validation.invalid_workbook_id');
        }
        $where[] = 'p.workbook_id = :w';
        $params[':w'] = (int)$wb;
    }
    if (isset($filters['status']) && $filters['status'] !== '') {
        if (!in_array($filters['status'], SHEETS_PROPOSAL_STATUSES, true)) {
            throw new SheetsValidationException('status must be one of: ' . implode(', ', SHEETS_PROPOSAL_STATUSES) . '.', 'validation.invalid_status');
        }
        $where[] = 'p.status = :s';
        $params[':s'] = $filters['status'];
    }
    if (isset($filters['created_by_user_id']) && is_numeric($filters['created_by_user_id'])) {
        $where[] = 'p.created_by_user_id = :u';
        $params[':u'] = (int)$filters['created_by_user_id'];
    }
    $limit = isset($filters['limit']) && is_numeric($filters['limit']) ? max(1, min(200, (int)$filters['limit'])) : 50;
    $offset = isset($filters['offset']) && is_numeric($filters['offset']) ? max(0, (int)$filters['offset']) : 0;
    $stmt = $db->prepare(
        SHEETS_PROPOSAL_SELECT . ' WHERE ' . implode(' AND ', $where)
        . " ORDER BY (p.status = 'pending') DESC,
                     CASE WHEN p.status = 'pending' THEN p.created_at END ASC,
                     CASE WHEN p.status != 'pending' THEN COALESCE(p.reviewed_at, p.updated_at) END DESC,
                     p.id ASC
            LIMIT $limit OFFSET $offset"
    );
    $stmt->execute($params);
    return array_map(static fn(array $r): array => sheetsShapeProposal($r, $db), $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** proposal.* outbox event: ids, type, status, versions and actor only (never cell values). */
function sheetsEmitProposalEvent(PDO $db, string $eventType, array $p, ?int $actorId, array $extra = []): int
{
    return sheetsEmitOutboxEvent($db, $eventType, 'proposal', (int)$p['id'], [
        'proposal_id' => (int)$p['id'],
        'proposal_type' => $p['proposal_type'],
        'status' => $p['status'],
        'workbook_id' => (int)$p['workbook_id'],
        'title' => (string)$p['workbook_title'],
        'table_id' => $p['table_id'],
        'row_id' => $p['row_id'],
        'base_version' => (int)$p['base_version'],
        'created_by_user_id' => (int)$p['created_by_user_id'],
    ] + $extra + ['actor' => sheetsOutboxActor($db, $actorId)], $actorId);
}

// ---------------------------------------------------------------- submit

/**
 * Submit one proposal. Fields: proposal_type (cell_patch|row_patch), workbook_id (alias wb), table_id, row_id
 * (required for cell_patch; omit/null on row_patch for a new row), base_version (the row's version; ignored and
 * stored as 0 for a new row), cells (alias patch: {column_id|column_slug: value}, same addressing and validation as
 * update-row), rationale (optional, max 2000).
 *
 * Errors: 400 validation / bulk, 403 policy.proposal_denied, 404 workbook/table/row, 409 workbook.trashed,
 * 409 proposal.stale (with current_version and row), 422 formula.read_only, 429 proposal.rate_limited.
 */
function sheetsSubmitProposal(array $actor, array $in, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    sheetsRejectBulkProposalInput($in);
    $type = $in['proposal_type'] ?? null;
    if (!is_string($type) || !in_array($type, SHEETS_PROPOSAL_TYPES, true)) {
        throw new SheetsValidationException('proposal_type must be one of: ' . implode(', ', SHEETS_PROPOSAL_TYPES) . '.', 'validation.invalid_proposal_type');
    }
    $workbookId = sheetsApiId($in, 'workbook_id', 'wb');
    $tableId = sheetsApiId($in, 'table_id');
    $rowId = sheetsProposalOptionalId($in, 'row_id');
    if ($type === 'cell_patch' && $rowId === null) {
        throw new SheetsValidationException('row_id is required for a cell_patch proposal.', 'validation.missing_row_id');
    }
    $cells = $in['cells'] ?? $in['patch'] ?? null;
    if (!is_array($cells) || $cells === []) {
        throw new SheetsValidationException('cells must be a non-empty object of {column_id or column_slug: value}.', 'validation.invalid_cells');
    }
    $rationale = sheetsProposalCleanText($in['rationale'] ?? null, 'rationale');
    $base = 0;
    if ($rowId !== null) {
        $bv = $in['base_version'] ?? null;
        if (is_string($bv) && preg_match('/^\d{1,18}$/', trim($bv)) === 1) {
            $bv = (int)trim($bv);
        }
        if (!is_int($bv) || $bv < 0) {
            throw new SheetsValidationException('base_version (the row version you read) is required.', 'validation.missing_base_version');
        }
        $base = $bv;
    }
    $userId = (int)$actor['id'];

    return sheetsTransaction($db, function () use ($db, $actor, $userId, $type, $workbookId, $tableId, $rowId, $cells, $rationale, $base): array {
        sheetsRequireWritableWorkbook($workbookId, $db);
        sheetsRequireProposalAllowed($actor, $workbookId, $db);
        $table = sheetsGetTable($tableId, $db);
        if ($table === null || $table['workbook_id'] !== $workbookId) {
            throw new SheetsNotFoundException('Table not found.', 'table.not_found');
        }
        $row = $rowId === null ? null : sheetsGetRow($rowId, $db);
        if ($rowId !== null && ($row === null || $row['table_id'] !== $tableId)) {
            throw new SheetsNotFoundException('Row not found.', 'row.not_found');
        }
        $patch = sheetsResolveCellPatch($tableId, $cells, $db);
        if ($row !== null && $row['version'] !== $base) {
            throw new SheetsConflictException(
                'The row changed since base_version; reload it and resubmit.',
                'proposal.stale',
                ['current_version' => $row['version'], 'row' => $row],
                ['base_version' => $base, 'current_version' => $row['version']]
            );
        }
        $byId = array_column(sheetsListColumns($tableId, $db), null, 'id');
        $columns = [];
        $stored = [];
        foreach ($patch as $colId => $value) {
            $stored[(string)$colId] = $value;
            $columns[(string)$colId] = ['slug' => $byId[$colId]['slug'], 'name' => $byId[$colId]['name'], 'col_type' => $byId[$colId]['col_type']];
        }
        $now = sheetsUtcNow();
        $db->prepare(
            "INSERT INTO proposals (proposal_type, status, workbook_id, table_id, row_id, base_version, patch_json, rationale, created_by_user_id, created_at, updated_at)
             VALUES (:ty, 'pending', :w, :t, :r, :v, :p, :ra, :u, :n, :n)"
        )->execute([
            ':ty' => $type, ':w' => $workbookId, ':t' => $tableId, ':r' => $rowId, ':v' => $base,
            ':p' => json_encode(['cells' => (object)$stored, 'columns' => (object)$columns], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ':ra' => $rationale, ':u' => $userId, ':n' => $now,
        ]);
        $p = sheetsGetProposal((int)$db->lastInsertId(), $db);
        sheetsEmitProposalEvent($db, 'proposal.submitted', $p, $userId);
        return $p;
    });
}

// ---------------------------------------------------------------- decisions

function sheetsRequirePendingProposalRow(int $id, PDO $db): array
{
    $row = sheetsRequireProposalRow($id, $db);
    if ($row['status'] !== 'pending') {
        throw new SheetsConflictException('Proposal is no longer pending.', 'proposal.not_pending', ['status' => $row['status']]);
    }
    return $row;
}

/** Move a pending proposal to a final status and emit its event (inside the caller's transaction, or its own). */
function sheetsFinishProposal(int $id, string $status, string $event, int $actorId, string $note, PDO $db, array $extra = []): array
{
    return sheetsTransaction($db, function () use ($id, $status, $event, $actorId, $note, $db, $extra): array {
        $now = sheetsUtcNow();
        $stmt = $db->prepare(
            "UPDATE proposals SET status = :s, reviewed_by_user_id = :u, review_note = :n, reviewed_at = :t, updated_at = :t
             WHERE id = :id AND status = 'pending'"
        );
        $stmt->execute([':s' => $status, ':u' => $actorId, ':n' => $note, ':t' => $now, ':id' => $id]);
        if ($stmt->rowCount() !== 1) {
            throw new SheetsConflictException('Proposal is no longer pending.', 'proposal.not_pending');
        }
        $p = sheetsGetProposal($id, $db);
        sheetsEmitProposalEvent($db, $event, $p, $actorId, $extra);
        return $p;
    });
}

/**
 * Accept one pending proposal (human only). Plain accept rechecks staleness (409 proposal.stale) and applies the
 * proposed cells. Edit & Accept ($edited = ['cells' => ..., 'expected_version' => live row version]) applies the
 * human's cells instead; the base_version guard is skipped but the row lock applies (409 row.version_conflict).
 * The write is made as the accepting human (row version bump, formula recompute, FTS), then the workbook version is
 * bumped and a revision "Accepted {author}'s proposal" is cut. The workbook lease never blocks this.
 *
 * @return array{proposal: array, row: array, workbook: array, revision: array}
 */
function sheetsAcceptProposal(array $actor, int $id, ?array $edited = null, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    sheetsRequireHumanActor($actor);
    $humanId = (int)$actor['id'];
    return sheetsTransaction($db, function () use ($db, $id, $edited, $humanId): array {
        $r = sheetsRequirePendingProposalRow($id, $db);
        $workbookId = (int)$r['workbook_id'];
        sheetsRequireWritableWorkbook($workbookId, $db);
        $p = sheetsShapeProposal($r, $db);
        if ($edited === null) {
            if ($p['stale']) {
                throw new SheetsConflictException(
                    'This proposal is stale: the row or its columns changed since it was made.',
                    'proposal.stale',
                    ['current_version' => $p['live_version'], 'stale_reasons' => $p['stale_reasons'], 'proposal' => $p]
                        + ($p['row_id'] !== null ? ['row' => sheetsRequireRow($p['row_id'], $db)] : []),
                    ['base_version' => $p['base_version'], 'current_version' => $p['live_version']]
                );
            }
            $cells = $p['cells'];
            $expected = $p['live_version'];
        } else {
            $cells = $edited['cells'] ?? null;
            if (!is_array($cells) || $cells === []) {
                throw new SheetsValidationException('cells must be a non-empty object of {column_id or column_slug: value}.', 'validation.invalid_cells');
            }
            $expected = $p['row_id'] !== null ? sheetsExpectedVersion($edited) : null;
        }
        if ($p['row_id'] !== null) {
            $row = sheetsUpdateRow($p['row_id'], ['expected_version' => $expected, 'cells' => $cells], $humanId, $db);
        } else {
            $row = sheetsCreateRow((int)$p['table_id'], ['cells' => $cells], $humanId, $db);
            $patch = json_decode((string)$r['patch_json'], true);
            $patch['applied_row_id'] = $row['id'];
            $db->prepare('UPDATE proposals SET patch_json = :p WHERE id = :id')
                ->execute([':p' => json_encode($patch, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ':id' => $id]);
        }
        $db->prepare('UPDATE workbooks SET version = version + 1, updated_by_user_id = :u, updated_at = :n WHERE id = :id')
            ->execute([':u' => $humanId, ':n' => sheetsUtcNow(), ':id' => $workbookId]);
        $revision = sheetsCutRevision($workbookId, "Accepted {$p['author_username']}'s proposal", $humanId, $db);
        $proposal = sheetsFinishProposal($id, 'accepted', 'proposal.accepted', $humanId, '', $db, [
            'applied_row_id' => $row['id'], 'row_version' => $row['version'], 'workbook_version' => $revision['version'], 'edited' => $edited !== null,
        ]);
        return ['proposal' => $proposal, 'row' => $row, 'workbook' => sheetsRequireWorkbook($workbookId, false, $db), 'revision' => $revision];
    });
}

/** Reject one pending proposal (human only) with an optional review_note (max 2000). */
function sheetsRejectProposal(array $actor, int $id, mixed $reviewNote = null, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    sheetsRequireHumanActor($actor);
    $note = sheetsProposalCleanText($reviewNote, 'review_note');
    return sheetsTransaction($db, function () use ($db, $actor, $id, $note): array {
        $r = sheetsRequirePendingProposalRow($id, $db);
        sheetsRequireWritableWorkbook((int)$r['workbook_id'], $db);
        return sheetsFinishProposal($id, 'rejected', 'proposal.rejected', (int)$actor['id'], $note, $db);
    });
}

/** Only the author of a still-pending proposal may withdraw it (403 proposal.not_author). */
function sheetsWithdrawProposal(array $actor, int $id, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    return sheetsTransaction($db, function () use ($db, $actor, $id): array {
        $r = sheetsRequirePendingProposalRow($id, $db);
        if ((int)$r['created_by_user_id'] !== (int)$actor['id']) {
            throw new SheetsForbiddenException('Only the author can withdraw a proposal.', 'proposal.not_author');
        }
        return sheetsFinishProposal($id, 'withdrawn', 'proposal.withdrawn', (int)$actor['id'], '', $db);
    });
}

/**
 * Undo a rejection (Reject's Undo toast, §9.3): back to `pending`, reviewer / note / reviewed_at cleared. Only the
 * human who rejected it, within SHEETS_PROPOSAL_UNDO_MINUTES, on a live workbook. One proposal per call. No outbox
 * event: the rejection already went out and agents read the current status from get-proposal.
 */
function sheetsUndoRejectProposal(array $actor, int $id, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    sheetsRequireHumanActor($actor);
    return sheetsTransaction($db, function () use ($db, $actor, $id): array {
        sheetsRequireOwnRecentRejection($actor, $id, 'It is too late to undo this rejection.', $db);
        $db->prepare(
            "UPDATE proposals SET status = 'pending', reviewed_by_user_id = NULL, review_note = '', reviewed_at = NULL, updated_at = :t
             WHERE id = :id AND status = 'rejected'"
        )->execute([':t' => sheetsUtcNow(), ':id' => $id]);
        return sheetsGetProposal($id, $db);
    });
}

/**
 * The guard shared by Undo and "Tell {agent} why": the proposal is `rejected`, by this human, within
 * SHEETS_PROPOSAL_UNDO_MINUTES, on a live workbook. 409 proposal.not_rejected_by_you / proposal.undo_expired.
 */
function sheetsRequireOwnRecentRejection(array $actor, int $id, string $lateMessage, PDO $db): array
{
    $r = sheetsRequireProposalRow($id, $db);
    if ($r['status'] !== 'rejected' || (int)$r['reviewed_by_user_id'] !== (int)$actor['id']) {
        throw new SheetsConflictException('Only your own rejection can be undone.', 'proposal.not_rejected_by_you');
    }
    $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->modify('-' . SHEETS_PROPOSAL_UNDO_MINUTES . ' minutes')->format('Y-m-d\TH:i:s\Z');
    if ((string)$r['reviewed_at'] < $cutoff) {
        throw new SheetsConflictException($lateMessage, 'proposal.undo_expired');
    }
    sheetsRequireWritableWorkbook((int)$r['workbook_id'], $db);
    return $r;
}

/**
 * "Tell {agent} why" (§9.3, Reject's Undo toast): set the review_note on the reviewer's OWN recent rejection (same
 * guard as Undo). Max 2000 characters; '' clears it. No outbox event (agents read it from get-proposal).
 */
function sheetsSetProposalReviewNote(array $actor, int $id, mixed $note, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    sheetsRequireHumanActor($actor);
    $note = sheetsProposalCleanText($note, 'review_note');
    return sheetsTransaction($db, function () use ($db, $actor, $id, $note): array {
        sheetsRequireOwnRecentRejection($actor, $id, 'It is too late to add a note to this rejection.', $db);
        $db->prepare("UPDATE proposals SET review_note = :n, updated_at = :t WHERE id = :id AND status = 'rejected'")
            ->execute([':n' => $note, ':t' => sheetsUtcNow(), ':id' => $id]);
        return sheetsGetProposal($id, $db);
    });
}
