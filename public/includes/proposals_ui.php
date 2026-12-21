<?php
// Sanctum Sheets - Proposals inbox and Agents HTML (P5-3). Contract: docs/VISUAL-SPEC.md §2.5, §5.12, §8.4, §9, §11,
// §16.7, §17. Shape ported from Sanctum Docs' proposals_ui.php; the cards are Sheets' `± Cells` / `± Row` / `＋ Row`.
//
// /admin/proposals.php decides ONE card at a time (Accept · Edit & Accept · Reject); there is no bulk anything (§9.4):
// every POST below names exactly one proposal id. The page POSTs (session + CSRF, JSON out) wrap the shipped helpers:
//   accept      → sheetsAcceptProposal (optionally with the record card's edited cells: Edit & Accept, §5.12). A
//                 "Before accepting {agent}'s proposal" revision is cut first ONLY when row writes exist since the
//                 latest revision (the §8.1 item 2 rule), so the Undo toast always has a pre-accept revision to restore.
//   undo_accept → sheetsRestoreRevision of that pre-accept revision (a new version; history is never rewritten).
//   reject      → sheetsRejectProposal; undo_reject → sheetsUndoRejectProposal; note → sheetsSetProposalReviewNote.
// /admin/agents.php edits each agent's all-workbooks policy (workbook_id IS NULL) with an explicit `Save policy`.
//
// No proposal markers ever go on grid cells (§9.2): provenance lives on these cards and History rows only.

require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/proposals.php';
require_once __DIR__ . '/agent_policies.php';
require_once __DIR__ . '/history.php';
require_once __DIR__ . '/grid.php';

/** Diff lines shown before `Show all {n}` (§9.2). */
const SHEETS_PROPOSAL_CLAMP_LINES = 12;
/** One-line rationale, at most this many characters; the full text sits in `title` (§9.2). */
const SHEETS_PROPOSAL_RATIONALE_CHARS = 140;
/** `Decided in the last 7 days` (§9.1). */
const SHEETS_PROPOSAL_DECIDED_DAYS = 7;
/** Cards rendered per page view (the API's list maximum); the header count is always the true total. */
const SHEETS_PROPOSAL_PAGE_LIMIT = 200;

/** Policy levels in UI order (§11): enum => [label, sentence]. Labels and sentences are exact. */
const SHEETS_POLICY_UI = [
    'read_only' => ['Read-only', 'Can read every workbook, change nothing.'],
    'propose' => ['Propose', 'Can propose cell and row changes; nothing ships without a human yes.'],
    'full_manage' => ['Full control', 'Can create, edit and save directly.'],
];

/** The first-time Full control confirm (§11), exact. */
const SHEETS_FULL_CONTROL_CONFIRM = 'This agent will change your tables without asking. A version is saved before its first change, so you can restore.';

// ------------------------------------------------------------------ small pieces

/** `± Cells` (cell_patch) · `± Row` (row_patch on a row) · `＋ Row` (row_patch, new row). */
function sheetsProposalTypeLabel(array $p): string
{
    if ($p['proposal_type'] === 'cell_patch') {
        return '± Cells';
    }
    return $p['row_id'] === null ? '＋ Row' : '± Row';
}

/** The author's display name (display name, else username). @param array<int,array{name:string,agent:bool}> $people */
function sheetsProposalAgentName(array $p, array $people): string
{
    return $people[(int)$p['created_by_user_id']]['name'] ?? (string)$p['author_username'];
}

/** One line of at most 140 characters (`…` when cut); whitespace collapsed. */
function sheetsProposalRationaleLine(string $rationale): string
{
    $line = trim((string)preg_replace('/\s+/u', ' ', $rationale));
    if (mb_strlen($line) <= SHEETS_PROPOSAL_RATIONALE_CHARS) {
        return $line;
    }
    return rtrim(mb_substr($line, 0, SHEETS_PROPOSAL_RATIONALE_CHARS - 1)) . '…';
}

/** `▲` sentences for the stale guard (§9.3), from sheetsProposalStaleReasons. @return list<string> */
function sheetsProposalStaleTexts(array $p): array
{
    $out = [];
    foreach ($p['stale_reasons'] as $r) {
        $out[] = match ($r['code']) {
            'row_changed' => 'Row changed since this proposal (v' . $r['base_version'] . ' → v' . $r['live_version'] . ')',
            'column_deleted' => 'Column ' . $r['name'] . ' was deleted',
            'column_type_changed' => 'Column ' . $r['name'] . ' changed type',
            default => 'Column ' . $r['name'] . ' is now a formula',
        };
    }
    return $out;
}

/**
 * Live table facts a card needs: the table's columns (id => column, table order), the table slug and the target
 * row's live cells (null for a new row).
 *
 * @return array{columns:array<int,array>, slug:string, cells:?array<int,string>}
 */
function sheetsProposalLiveTable(array $p, PDO $db): array
{
    $columns = [];
    $slug = '';
    if ($p['table_id'] !== null) {
        foreach (sheetsListColumns((int)$p['table_id'], $db) as $c) {
            $columns[(int)$c['id']] = $c;
        }
        $slug = (string)(sheetsGetTable((int)$p['table_id'], $db)['slug'] ?? '');
    }
    $cells = $p['row_id'] === null ? null : (sheetsLoadRowCells([(int)$p['row_id']], $db)[(int)$p['row_id']] ?? []);
    return ['columns' => $columns, 'slug' => $slug, 'cells' => $cells];
}

/** The row's name: its first-column value (lowest sort_order), or `(blank)` (§9.2, L9). */
function sheetsProposalRowName(array $columns, ?array $cells): string
{
    $first = $columns === [] ? null : reset($columns);
    if ($first === null || $cells === null) {
        return SHEETS_HISTORY_BLANK;
    }
    $name = trim(sheetsHistoryCellText($first, $cells[(int)$first['id']] ?? ''));
    return $name === '' ? SHEETS_HISTORY_BLANK : $name;
}

/**
 * The card's diff: `Column · − old · + new` as `table.sheet-diff` rows in the §8.4 colours. Existing rows compare the
 * live value with the proposed one (`chg`); a new row lists its values as `+` lines (`add`). Lines past 12 are
 * rendered `hidden data-clamped` behind `Show all {n}`.
 */
function sheetsProposalDiffHtml(array $p, array $live): string
{
    $lines = [];
    foreach ($p['cells'] as $colId => $value) {
        $col = $live['columns'][$colId] ?? null;
        $snap = $p['columns'][$colId] ?? ['name' => 'Column ' . $colId, 'col_type' => 'text'];
        $shape = $col ?? $snap;
        $lines[] = [
            'column' => (string)($col['name'] ?? $snap['name']),
            'op' => $live['cells'] === null ? 'add' : 'chg',
            'before' => $live['cells'] === null ? null : sheetsHistoryCellText($shape, $live['cells'][$colId] ?? ''),
            'after' => sheetsHistoryCellText($shape, $value),
        ];
    }
    $n = count($lines);
    $html = '<div class="sheet-proposal__diff"><table class="table sheet-diff sheet-diff--proposal" data-lines="' . $n . '">'
        . '<thead><tr><th scope="col" class="sheet-diff__col">Column</th>'
        . '<th scope="col" class="sheet-diff__del-h"><span aria-hidden="true">−</span> old</th>'
        . '<th scope="col" class="sheet-diff__add-h"><span aria-hidden="true">+</span> new</th></tr></thead><tbody>';
    foreach ($lines as $i => $l) {
        $html .= '<tr class="sheet-diff__row" data-op="' . $l['op'] . '" data-kind="cell"' . ($i >= SHEETS_PROPOSAL_CLAMP_LINES ? ' hidden data-clamped="1"' : '') . '>'
            . '<td class="sheet-diff__col">' . sheetsE($l['column']) . '</td>'
            . '<td class="sheet-diff__del">' . sheetsHistoryDiffCellHtml($l['before'], 'del') . '</td>'
            . '<td class="sheet-diff__add">' . sheetsHistoryDiffCellHtml($l['after'], 'add') . '</td></tr>';
    }
    $html .= '</tbody></table>';
    if ($n > SHEETS_PROPOSAL_CLAMP_LINES) {
        $html .= '<button type="button" class="btn btn-link btn-sm sheet-proposal__more" data-show-all aria-expanded="false">Show all ' . $n . '</button>';
    }
    return $html . '</div>';
}

/** `/admin/workbook.php?id=…` with the target row selected (`row=`), or the table for a new row. */
function sheetsProposalTargetHref(array $p, array $live): string
{
    $href = '/admin/workbook.php?id=' . (int)$p['workbook_id'];
    if ($p['row_id'] !== null) {
        return $href . '&row=' . (int)$p['row_id'];
    }
    return $live['slug'] !== '' ? $href . '&t=' . rawurlencode($live['slug']) : $href;
}

// ------------------------------------------------------------------ the card (§9.2)

/**
 * `article.sheet-proposal[data-proposal-id][data-proposal-type][data-workbook-id][data-row-id][data-base-version]
 * [data-stale]` (§2.5). Actions, one card at a time: **Accept** (primary; disabled while stale) · Edit & Accept
 * (outline; always enabled) · Reject (text). A live lease by another human adds a muted line and disables nothing.
 * Only pending proposals render; anything else returns ''.
 *
 * @param array<int,array{name:string,agent:bool}> $people
 */
function sheetsRenderProposalCard(array $p, array $viewer, array $people, PDO $db): string
{
    if ($p['status'] !== 'pending') {
        return '';
    }
    $id = (int)$p['id'];
    $wbId = (int)$p['workbook_id'];
    $isNew = $p['row_id'] === null;
    $live = sheetsProposalLiveTable($p, $db);
    $agent = sheetsProposalAgentName($p, $people);
    $isAgent = $people[(int)$p['created_by_user_id']]['agent'] ?? ($p['author_account_type'] === 'agent');
    $stale = sheetsProposalStaleTexts($p);
    $staleWhy = implode(' · ', $stale);
    $wb = sheetsGetWorkbook($wbId, true, $db);
    $holder = $wb === null ? null : sheetsLeaseLineName($wb, (int)$viewer['id'], $db);
    $label = sheetsProposalTypeLabel($p);
    $target = '→ ' . (string)$p['workbook_title'] . ' / ' . (string)$p['table_name'] . ' · '
        . ($isNew ? 'new row' : '“' . sheetsProposalRowName($live['columns'], $live['cells']) . '”');

    $html = '<article class="sheet-proposal" tabindex="0" data-proposal-id="' . $id . '" data-proposal-type="' . sheetsE($p['proposal_type']) . '"'
        . ' data-kind="' . sheetsE($p['kind']) . '" data-workbook-id="' . $wbId . '" data-table-id="' . (int)$p['table_id'] . '"'
        . ' data-row-id="' . ($isNew ? '' : (int)$p['row_id']) . '" data-base-version="' . (int)$p['base_version'] . '"'
        . ' data-stale="' . ($stale === [] ? '0' : '1') . '" data-agent="' . sheetsE($agent) . '"'
        . ' aria-labelledby="sheet-proposal-' . $id . '-target" aria-keyshortcuts="A E R">' . "\n";
    $html .= '<header class="sheet-proposal__head"><span class="sheet-proposal__meta">'
        . '<span class="sheet-proposal__type">' . $label . '</span> · <span class="sheet-proposal__agent">' . sheetsE($agent) . '</span>'
        . ($isAgent ? sheetsAgentChip() : '') . ' · ' . sheetsTimeTag((string)$p['created_at']) . '</span>'
        . ($isNew ? '' : '<span class="sheet-proposal__base">based on row v' . (int)$p['base_version'] . '</span>') . "</header>\n";
    $html .= '<h2 class="sheet-proposal__target" id="sheet-proposal-' . $id . '-target"><a href="' . sheetsE(sheetsProposalTargetHref($p, $live)) . '">'
        . sheetsE($target) . "</a></h2>\n";
    $rationale = trim((string)$p['rationale']);
    if ($rationale !== '') {
        $html .= '<p class="sheet-proposal__rationale" title="' . sheetsE($rationale) . '">“' . sheetsE(sheetsProposalRationaleLine($rationale)) . "”</p>\n";
    }
    $html .= '<p class="sheet-proposal__stale" data-stale-line' . ($stale === [] ? ' hidden' : '') . '><span aria-hidden="true">▲</span> <span data-stale-text>'
        . sheetsE($staleWhy) . "</span></p>\n";
    if ($holder !== null) {
        $html .= '<p class="sheet-proposal__lease" data-lease-line>' . sheetsE($holder) . " is editing this workbook</p>\n";
    }
    $html .= sheetsProposalDiffHtml($p, $live) . "\n";
    $html .= '<div class="sheet-proposal__actions" role="group" aria-label="Decide this proposal">'
        . '<button type="button" class="btn btn-primary btn-sm" data-proposal-action="accept" aria-keyshortcuts="A"'
        . ($stale === [] ? ' title="Accept (A)"' : ' disabled title="' . sheetsE($staleWhy . '. Use Edit & Accept to review it against the current row.') . '"') . '>Accept</button>'
        . '<a class="btn btn-outline-secondary btn-sm" data-proposal-action="edit" aria-keyshortcuts="E" title="Edit &amp; Accept (E)"'
        . ' href="/admin/workbook.php?id=' . $wbId . '&amp;proposal=' . $id . '">Edit &amp; Accept</a>'
        . '<button type="button" class="btn btn-link btn-sm sheet-proposal__reject" data-proposal-action="reject" aria-keyshortcuts="R" title="Reject (R)">Reject</button>'
        . '<span class="sheet-proposal__error" data-proposal-error role="alert" hidden></span>'
        . "</div>\n</article>\n";
    return $html;
}

/** A read-only line in `Decided in the last 7 days` (no actions). */
function sheetsRenderDecidedProposal(array $p, array $people): string
{
    $agent = sheetsProposalAgentName($p, $people);
    $isAgent = $people[(int)$p['created_by_user_id']]['agent'] ?? ($p['author_account_type'] === 'agent');
    $when = $p['reviewed_at'] ?? $p['updated_at'];
    $note = trim((string)$p['review_note']);
    return '<li class="sheet-proposal-decided" data-proposal-id="' . (int)$p['id'] . '" data-status="' . sheetsE($p['status']) . '">'
        . '<span class="sheet-proposal-decided__status">' . sheetsE(ucfirst((string)$p['status'])) . '</span> '
        . '<span class="sheet-proposal-decided__what">' . sheetsProposalTypeLabel($p) . ' · ' . sheetsE($agent) . ($isAgent ? sheetsAgentChip() : '')
        . ' → <a href="/admin/workbook.php?id=' . (int)$p['workbook_id'] . '">' . sheetsE((string)$p['workbook_title']) . '</a> / ' . sheetsE((string)$p['table_name']) . '</span> '
        . '<span class="sheet-muted">' . sheetsTimeTag((string)$when) . '</span>'
        . ($note !== '' ? ' <span class="sheet-proposal-decided__note">“' . sheetsE($note) . '”</span>' : '')
        . "</li>\n";
}

// ------------------------------------------------------------------ the page (§9.1)

/** Pending proposals on live workbooks (optionally one workbook): the header's true count. */
function sheetsProposalPendingTotal(?int $workbookId, PDO $db): int
{
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM proposals p JOIN workbooks w ON w.id = p.workbook_id
         WHERE p.status = 'pending' AND w.trashed_at IS NULL" . ($workbookId === null ? '' : ' AND p.workbook_id = :w')
    );
    $stmt->execute($workbookId === null ? [] : [':w' => $workbookId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Data for /admin/proposals.php: pending oldest first (a queue), the `?wb=` filter (an unknown or trashed workbook
 * is ignored), and those decided in the last 7 days, newest decision first.
 *
 * @return array{filter_wb:?array,pending:list<array>,total:int,decided:list<array>,people:array<int,array{name:string,agent:bool}>}
 */
function sheetsProposalsPageData(array $query, PDO $db): array
{
    $raw = $query['wb'] ?? null;
    $wbId = (is_int($raw) || (is_string($raw) && ctype_digit($raw))) && (int)$raw > 0 ? (int)$raw : null;
    $filter = $wbId === null ? null : sheetsGetWorkbook($wbId, false, $db);
    $scope = $filter === null ? [] : ['workbook_id' => $filter['id']];
    $pending = sheetsListProposals(['status' => 'pending', 'limit' => SHEETS_PROPOSAL_PAGE_LIMIT] + $scope, $db);
    $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-' . SHEETS_PROPOSAL_DECIDED_DAYS . ' days')->format('Y-m-d\TH:i:s\Z');
    $decided = [];
    foreach (['accepted', 'rejected', 'withdrawn'] as $status) {
        foreach (sheetsListProposals(['status' => $status, 'limit' => SHEETS_PROPOSAL_PAGE_LIMIT] + $scope, $db) as $p) {
            if ((string)($p['reviewed_at'] ?? $p['updated_at']) >= $cutoff) {
                $decided[] = $p;
            }
        }
    }
    usort($decided, static fn(array $a, array $b): int => strcmp((string)($b['reviewed_at'] ?? $b['updated_at']), (string)($a['reviewed_at'] ?? $a['updated_at'])) ?: $b['id'] <=> $a['id']);
    $people = sheetsUserLabels(array_merge(array_column($pending, 'created_by_user_id'), array_column($decided, 'created_by_user_id')), $db);
    return ['filter_wb' => $filter, 'pending' => $pending, 'total' => sheetsProposalPendingTotal($filter['id'] ?? null, $db), 'decided' => $decided, 'people' => $people];
}

/** The whole single column: header + muted count, the filter line, cards or the empty state, the decided section. */
function sheetsRenderProposalsPage(array $data, array $viewer, PDO $db): string
{
    $n = (int)$data['total'];
    $html = '<div class="sheet-page sheet-proposals-page" id="sheet-proposals">' . "\n"
        . '<div class="page-header"><div><h1 class="page-header__title">Proposals</h1>'
        . '<p class="page-header__subtitle sheet-muted" data-proposals-count>' . $n . ' waiting</p></div></div>' . "\n";
    if ($data['filter_wb'] !== null) {
        $html .= '<p class="sheet-muted sheet-proposals-filter" data-proposals-filter="' . (int)$data['filter_wb']['id'] . '">Showing proposals for “'
            . sheetsE((string)$data['filter_wb']['title']) . '” · <a href="/admin/proposals.php">Show all</a></p>' . "\n";
    }
    $html .= '<p class="sheet-empty sheet-proposals-empty" data-empty="proposals"' . ($n === 0 ? '' : ' hidden') . '>No proposals waiting. Agents\' suggested changes show up here. '
        . '<a href="/admin/agents.php">Agents</a></p>' . "\n";
    $html .= '<div class="sheet-proposal-queue" id="sheet-proposal-queue" aria-label="Pending proposals, oldest first" aria-keyshortcuts="J K A E R">' . "\n";
    foreach ($data['pending'] as $p) {
        $html .= sheetsRenderProposalCard($p, $viewer, $data['people'], $db);
    }
    $html .= "</div>\n";
    if ($n > count($data['pending'])) {
        $html .= '<p class="sheet-muted small" data-proposals-more>Showing the oldest ' . count($data['pending']) . ' of ' . $n . '. Decide these to see more.</p>' . "\n";
    }
    if ($n > 0) {
        $html .= '<p class="sheet-muted small sheet-proposals-keys" data-proposals-keys>J / K move between cards · A Accept · E Edit &amp; Accept · R Reject</p>' . "\n";
    }
    $html .= '<details class="sheet-proposals-decided" id="sheet-proposals-decided"><summary>Decided in the last 7 days (' . count($data['decided']) . ')</summary>' . "\n";
    if ($data['decided'] === []) {
        $html .= '<p class="sheet-empty">Nothing decided in the last 7 days.</p>' . "\n";
    } else {
        $html .= '<ul class="sheet-proposals-decided__list">' . "\n";
        foreach ($data['decided'] as $p) {
            $html .= sheetsRenderDecidedProposal($p, $data['people']);
        }
        $html .= "</ul>\n";
    }
    return $html . "</details>\n</div>\n";
}

/** One freshly rendered pending card, or '' (decided / unknown / trashed workbook). */
function sheetsProposalCardHtml(int $id, array $viewer, PDO $db): string
{
    $row = sheetsFetchProposalRow($id, $db);
    if ($row === null || $row['status'] !== 'pending' || $row['workbook_trashed_at'] !== null) {
        return '';
    }
    $p = sheetsShapeProposal($row, $db);
    return sheetsRenderProposalCard($p, $viewer, sheetsUserLabels([(int)$p['created_by_user_id']], $db), $db);
}

// ------------------------------------------------------------------ page POST (JSON)

/**
 * Accept one proposal from the UI (Accept, or Edit & Accept's `Save & Accept` with $edited cells): cut the pre-accept
 * revision when row writes exist since the latest one (§8.1 item 2 rule), then accept as the human. Returns the API
 * shape plus `undo_version`: the revision the Undo toast restores.
 *
 * @return array{proposal:array,row:array,workbook:array,revision:array,undo_version:?int}
 */
function sheetsAcceptProposalForUi(array $user, int $id, ?array $edited, PDO $db): array
{
    sheetsRequireHumanActor($user);
    return sheetsTransaction($db, function () use ($user, $id, $edited, $db): array {
        $r = sheetsRequirePendingProposalRow($id, $db);
        $wbId = (int)$r['workbook_id'];
        sheetsRequireWritableWorkbook($wbId, $db);
        // Same author naming as the accept revision ("Accepted {author}'s proposal", sheetsAcceptProposal).
        $before = sheetsCutBeforeRisky($wbId, 'accepting ' . $r['author_username'] . "'s proposal", (int)$user['id'], $db);
        $stmt = $db->prepare('SELECT MAX(version) FROM sheet_revisions WHERE workbook_id = :w');
        $stmt->execute([':w' => $wbId]);
        $undo = $before['version'] ?? (int)$stmt->fetchColumn();
        $out = sheetsAcceptProposal($user, $id, $edited, $db);
        return $out + ['undo_version' => $undo];
    });
}

/** `cells_json` from the record card: a JSON object {column_id: value}; anything else is a 400. */
function sheetsProposalEditedCells(array $in): ?array
{
    if (!array_key_exists('cells_json', $in)) {
        return null;
    }
    $cells = is_string($in['cells_json']) ? json_decode($in['cells_json'], true) : null;
    if (!is_array($cells) || $cells === [] || array_is_list($cells)) {
        throw new SheetsValidationException('cells must be a non-empty object of {column_id: value}.', 'validation.invalid_cells');
    }
    return ['cells' => $cells, 'expected_version' => $in['expected_version'] ?? null];
}

/**
 * proposals.php POST (session + CSRF; JSON out). Exactly one proposal per request (bulk input → 400):
 *   action=accept&id=N[&cells_json=…&expected_version=V]   Accept / Save & Accept → {proposal, row, workbook, summary, undo_version}
 *   action=undo_accept&workbook_id=W&version=V&expected_version=E → restores the pre-accept revision
 *   action=reject&id=N            → {proposal_id, agent}
 *   action=undo_reject&id=N       → {html}: the card again
 *   action=note&id=N&review_note=… "Tell {agent} why"
 * A 409 on accept / reject carries `html`: the card re-rendered in place (stale → Accept disabled), or '' when gone.
 *
 * @return array{status:int,body:array<string,mixed>}
 */
function sheetsProposalsPagePost(array $user, array $in, bool $csrfOk, PDO $db): array
{
    if (!$csrfOk) {
        return ['status' => 403, 'body' => ['success' => false, 'error' => 'Your session expired. Reload the page.', 'code' => 'auth.csrf_invalid']];
    }
    $action = (string)($in['action'] ?? '');
    if (!in_array($action, ['accept', 'undo_accept', 'reject', 'undo_reject', 'note'], true)) {
        return ['status' => 400, 'body' => ['success' => false, 'error' => 'Unknown action.', 'code' => 'validation.unknown_action']];
    }
    $id = 0;
    try {
        if ($action !== 'undo_accept') {
            $id = sheetsProposalIdFromInput(array_intersect_key($in, array_flip(['id', 'proposal_id', 'ids', 'proposal_ids', 'proposals', 'rows'])));
        }
        switch ($action) {
            case 'accept':
                $edited = sheetsProposalEditedCells($in);
                $r = sheetsAcceptProposalForUi($user, $id, $edited, $db);
                sheetsAuditLog((int)$user['id'], 'proposal.accept', 'proposal', $id, [
                    'workbook_id' => $r['workbook']['id'], 'version' => $r['workbook']['version'], 'row_id' => $r['row']['id'],
                    'row_version' => $r['row']['version'], 'edited' => $edited !== null, 'via' => 'admin',
                ], null, $db);
                return ['status' => 200, 'body' => ['success' => true, 'proposal_id' => $id, 'workbook' => $r['workbook'], 'row' => $r['row'],
                    'summary' => $r['revision']['change_summary'], 'undo_version' => $r['undo_version']]];
            case 'undo_accept':
                $wbId = sheetsApiId($in, 'workbook_id');
                $version = sheetsApiId($in, 'version');
                sheetsRequireWorkbook($wbId, false, $db);
                $out = sheetsRestoreRevision($wbId, $version, ['expected_version' => $in['expected_version'] ?? null], (int)$user['id'], $db);
                sheetsAuditLog((int)$user['id'], 'workbook.revision_restore', 'workbook', $wbId, ['restored_version' => $version, 'version' => $out['workbook']['version'], 'via' => 'proposal_undo'], null, $db);
                return ['status' => 200, 'body' => ['success' => true, 'workbook' => $out['workbook']]];
            case 'reject':
                $p = sheetsRejectProposal($user, $id, null, $db);
                sheetsAuditLog((int)$user['id'], 'proposal.reject', 'proposal', $id, ['workbook_id' => $p['workbook_id'], 'has_note' => false, 'via' => 'admin'], null, $db);
                return ['status' => 200, 'body' => ['success' => true, 'proposal_id' => $id, 'agent' => sheetsProposalAgentName($p, sheetsUserLabels([(int)$p['created_by_user_id']], $db))]];
            case 'undo_reject':
                $p = sheetsUndoRejectProposal($user, $id, $db);
                sheetsAuditLog((int)$user['id'], 'proposal.undo_reject', 'proposal', $id, ['workbook_id' => $p['workbook_id'], 'via' => 'admin'], null, $db);
                return ['status' => 200, 'body' => ['success' => true, 'proposal_id' => $id, 'html' => sheetsProposalCardHtml($id, $user, $db)]];
            default: // 'note'
                $p = sheetsSetProposalReviewNote($user, $id, $in['review_note'] ?? '', $db);
                sheetsAuditLog((int)$user['id'], 'proposal.review_note', 'proposal', $id, ['workbook_id' => $p['workbook_id'], 'has_note' => $p['review_note'] !== '', 'via' => 'admin'], null, $db);
                return ['status' => 200, 'body' => ['success' => true, 'proposal_id' => $id]];
        }
    } catch (SheetsDomainException $e) {
        $status = sheetsDomainExceptionStatus($e);
        $body = ['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode];
        if ($status === 409 && $id > 0 && in_array($action, ['accept', 'reject'], true)) {
            $body['html'] = sheetsProposalCardHtml($id, $user, $db);
            $body['details'] = $e->details;
        }
        return ['status' => $status, 'body' => $body];
    }
}

/** The HTTP status the API envelope uses for a domain exception (sheetsApiHandleException's mapping). */
function sheetsDomainExceptionStatus(SheetsDomainException $e): int
{
    return match (true) {
        $e instanceof SheetsRateLimitedException => 429,
        $e instanceof SheetsConflictException => 409,
        $e instanceof SheetsNotFoundException => 404,
        $e instanceof SheetsForbiddenException => 403,
        $e instanceof SheetsValidationException => $e->status,
        default => 400,
    };
}

// ------------------------------------------------------------------ Edit & Accept (workbook.php?…&proposal={id}, §5.12)

/**
 * The pending proposal a reviewer opened with Edit & Accept, shaped for the record card's draft, or null when it is
 * not a pending proposal on this (live) workbook. `row` is the live target row (null for `＋ Row`).
 *
 * @return array{id:int,agent:string,kind:string,label:string,table_id:int,row_id:?int,row:?array,cells:array<string,string>,stale:list<string>,back:string}|null
 */
function sheetsEditAcceptReview(mixed $proposalId, int $workbookId, PDO $db): ?array
{
    if (!is_string($proposalId) || !ctype_digit($proposalId)) {
        return null;
    }
    $row = sheetsFetchProposalRow((int)$proposalId, $db);
    if ($row === null || $row['status'] !== 'pending' || (int)$row['workbook_id'] !== $workbookId || $row['workbook_trashed_at'] !== null || $row['table_id'] === null) {
        return null;
    }
    $p = sheetsShapeProposal($row, $db);
    $cells = [];
    foreach ($p['cells'] as $colId => $v) {
        $cells[(string)$colId] = $v;
    }
    return [
        'id' => (int)$p['id'],
        'agent' => sheetsProposalAgentName($p, sheetsUserLabels([(int)$p['created_by_user_id']], $db)),
        'kind' => (string)$p['kind'],
        'label' => sheetsProposalTypeLabel($p),
        'table_id' => (int)$p['table_id'],
        'row_id' => $p['row_id'],
        'row' => $p['row_id'] === null ? null : sheetsGetRow((int)$p['row_id'], $db),
        'cells' => $cells,
        'stale' => sheetsProposalStaleTexts($p),
        'back' => '/admin/proposals.php?wb=' . $workbookId,
    ];
}

// ------------------------------------------------------------------ Agents (§11)

/**
 * Last activity of an agent account: the most recent `api_keys.last_used_at` for that agent, or its newest
 * proposal when that is later (an agent cannot act without a key, so the key is the primary signal).
 */
function sheetsAgentLastActivity(int $agentId, PDO $db): ?string
{
    $stmt = $db->prepare(
        'SELECT MAX(t) FROM (
            SELECT MAX(last_used_at) AS t FROM api_keys WHERE user_id = :u
            UNION ALL SELECT MAX(created_at) FROM proposals WHERE created_by_user_id = :u
        )'
    );
    $stmt->execute([':u' => $agentId]);
    $t = $stmt->fetchColumn();
    return is_string($t) && $t !== '' ? $t : null;
}

/** Has this agent ever been given Full control (a stored full_manage policy, or an audit entry)? Drives the first-time confirm. */
function sheetsAgentEverFullControl(int $agentId, PDO $db): bool
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM agent_policies WHERE agent_user_id = :u AND level = 'full_manage'");
    $stmt->execute([':u' => $agentId]);
    if ((int)$stmt->fetchColumn() > 0) {
        return true;
    }
    $stmt = $db->prepare("SELECT details_json FROM audit_logs WHERE action = 'agent_policy.set'");
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
        $d = json_decode((string)$json, true);
        if (is_array($d) && (int)($d['agent_user_id'] ?? 0) === $agentId && ($d['level'] ?? null) === 'full_manage') {
            return true;
        }
    }
    return false;
}

/**
 * One row per agent account (active and disabled): the all-workbooks policy (defaults when none is stored: propose,
 * 20 per hour, no share links), the count of per-workbook overrides, last activity.
 *
 * @return list<array{agent:array,level:string,max_proposals_per_hour:int,allow_public_share:bool,overrides:int,last_activity:?string,ever_full:bool}>
 */
function sheetsAgentRows(PDO $db): array
{
    $rows = [];
    foreach (sheetsListUsers(['account_type' => 'agent', 'include_disabled' => true], $db) as $a) {
        $global = null;
        $overrides = 0;
        foreach (sheetsListAgentPolicies((int)$a['id'], $db) as $pol) {
            if ($pol['workbook_id'] === null) {
                $global = $pol;
            } else {
                $overrides++;
            }
        }
        $rows[] = [
            'agent' => $a,
            'level' => $global['level'] ?? SHEETS_POLICY_DEFAULT,
            'max_proposals_per_hour' => (int)($global['max_proposals_per_hour'] ?? SHEETS_POLICY_DEFAULT_MAX_PROPOSALS),
            'allow_public_share' => (bool)($global['allow_public_share'] ?? false),
            'overrides' => $overrides,
            'last_activity' => sheetsAgentLastActivity((int)$a['id'], $db),
            'ever_full' => sheetsAgentEverFullControl((int)$a['id'], $db),
        ];
    }
    return $rows;
}

/**
 * `article.sheet-agent[data-agent-id][data-level]`: one CSRF form with the Active switch, the name + `Agent` chip,
 * last activity, the 3-segment level control (a vertical radio list below 768px, by CSS) with the exact sentence,
 * `Scope ▾` and `Save policy`. Non-admins see it read-only.
 */
function sheetsRenderAgentRow(array $r, bool $canEdit): string
{
    $a = $r['agent'];
    $id = (int)$a['id'];
    $name = $a['display_name'] !== '' ? $a['display_name'] : $a['username'];
    $dis = $canEdit ? '' : ' disabled';
    $level = isset(SHEETS_POLICY_UI[$r['level']]) ? $r['level'] : SHEETS_POLICY_DEFAULT;
    $html = '<article class="sheet-agent" data-agent-id="' . $id . '" data-level="' . sheetsE($level) . '" data-ever-full="' . ($r['ever_full'] ? '1' : '0') . '"'
        . ' aria-labelledby="sheet-agent-' . $id . '-name">' . "\n"
        . '<form method="post" action="/admin/agents.php" class="sheet-agent__form" data-agent-form>' . sheetsCsrfField()
        . '<input type="hidden" name="action" value="save_policy"><input type="hidden" name="agent_user_id" value="' . $id . '">'
        . '<input type="hidden" name="confirm_full" value="0" data-confirm-full>' . "\n";
    $html .= '<header class="sheet-agent__head">'
        . '<div class="form-check form-switch sheet-agent__active"><input class="form-check-input" type="checkbox" role="switch" name="active" value="1" id="agent-active-' . $id . '"'
        . ($a['is_active'] ? ' checked' : '') . $dis . '><label class="form-check-label" for="agent-active-' . $id . '">Active</label></div>'
        . '<h2 class="sheet-agent__name" id="sheet-agent-' . $id . '-name">' . sheetsE($name) . sheetsAgentChip() . '</h2>'
        . '<span class="sheet-agent__activity sheet-muted" data-last-activity>' . ($r['last_activity'] !== null ? 'Last active ' . sheetsTimeTag($r['last_activity']) : 'No activity yet') . '</span>'
        . "</header>\n";
    $html .= '<fieldset class="sheet-policy"' . $dis . '><legend class="visually-hidden">What ' . sheetsE($name) . ' may do</legend>'
        . '<div class="sheet-policy__levels" role="radiogroup" aria-label="Policy for ' . sheetsE($name) . '">';
    foreach (SHEETS_POLICY_UI as $lv => [$label, $sentence]) {
        $rid = 'agent-' . $id . '-' . $lv;
        $html .= '<div class="sheet-policy__opt" data-level-opt="' . $lv . '">'
            . '<input type="radio" class="btn-check sheet-policy__radio" name="level" id="' . $rid . '" value="' . $lv . '"' . ($level === $lv ? ' checked' : '') . ' data-sentence="' . sheetsE($sentence) . '" autocomplete="off">'
            . '<label class="sheet-policy__label" for="' . $rid . '"><span class="sheet-policy__name">' . sheetsE($label) . '</span>'
            . '<span class="sheet-policy__opt-sentence">' . sheetsE($sentence) . '</span></label></div>';
    }
    $html .= '</div><p class="sheet-policy__sentence" data-policy-sentence aria-live="polite">' . sheetsE(SHEETS_POLICY_UI[$level][1]) . "</p></fieldset>\n";
    $html .= '<details class="sheet-agent__scope"><summary>Scope <span aria-hidden="true">▾</span></summary><div class="sheet-agent__scope-body">'
        . '<div class="sheet-agent__field"><label class="form-label" for="agent-max-' . $id . '">Max proposals per hour</label>'
        . '<input type="number" class="form-control form-control-sm" id="agent-max-' . $id . '" name="max_proposals_per_hour" min="' . SHEETS_POLICY_MIN_MAX_PROPOSALS . '" max="' . SHEETS_POLICY_MAX_MAX_PROPOSALS . '" step="1" inputmode="numeric" required value="' . (int)$r['max_proposals_per_hour'] . '"' . $dis . '></div>'
        . '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="allow_public_share" value="1" id="agent-share-' . $id . '"'
        . ($r['allow_public_share'] ? ' checked' : '') . $dis . '><label class="form-check-label" for="agent-share-' . $id . '">May create share links</label></div>'
        . '<p class="sheet-muted small mb-0">Applies to all workbooks.</p>'
        . "</div></details>\n";
    if ($r['overrides'] > 0) {
        $html .= '<p class="sheet-muted small sheet-agent__overrides" data-overrides="' . $r['overrides'] . '">+' . $r['overrides'] . ' workbook override' . ($r['overrides'] === 1 ? '' : 's') . "</p>\n";
    }
    $html .= '<div class="sheet-agent__actions">' . ($canEdit
            ? '<button type="submit" class="btn btn-primary btn-sm" data-save-policy>Save policy</button>'
            : '<span class="sheet-muted small">Only admins can change policies.</span>')
        . "</div>\n</form>\n</article>\n";
    return $html;
}

/**
 * agents.php POST `save_policy` (PRG): the all-workbooks policy (level, max_proposals_per_hour, allow_public_share)
 * plus the Active switch (users.status via sheetsUpdateUser). Admin only; audit-logged. Choosing Full control for the
 * first time needs confirm_full=1 (set by the confirm modal). Returns the redirect target.
 */
function sheetsAgentsPagePost(array $user, array $post, PDO $db): string
{
    $back = '/admin/agents.php';
    if (!sheetsVerifyCsrf(is_string($post['csrf_token'] ?? null) ? $post['csrf_token'] : null)) {
        sheetsFlash('danger', 'Your session expired. Please try again.');
        return $back;
    }
    if (($user['role'] ?? '') !== 'admin') {
        sheetsFlash('danger', 'Only admins can change agent policies.');
        return $back;
    }
    if (($post['action'] ?? '') !== 'save_policy') {
        sheetsFlash('danger', 'Unknown action.');
        return $back;
    }
    $agentId = isset($post['agent_user_id']) && ctype_digit((string)$post['agent_user_id']) ? (int)$post['agent_user_id'] : 0;
    $level = is_string($post['level'] ?? null) ? $post['level'] : '';
    $maxRaw = trim((string)($post['max_proposals_per_hour'] ?? ''));
    try {
        $agent = sheetsGetUserById($agentId, $db);
        if ($agent === null || $agent['account_type'] !== 'agent') {
            throw new SheetsNotFoundException('That agent does not exist.', 'user.not_found');
        }
        if (preg_match('/^\d{1,9}$/', $maxRaw) !== 1) {
            throw new SheetsValidationException('Max proposals per hour must be a whole number from 1 to 1,000.', 'validation.invalid_max_proposals_per_hour');
        }
        if ($level === 'full_manage' && ($post['confirm_full'] ?? '') !== '1' && !sheetsAgentEverFullControl($agentId, $db)) {
            throw new SheetsValidationException('Confirm Full control before saving: ' . SHEETS_FULL_CONTROL_CONFIRM, 'policy.full_control_unconfirmed');
        }
        $policy = sheetsTransaction($db, function () use ($db, $user, $agent, $agentId, $level, $maxRaw, $post): array {
            $policy = sheetsSetAgentPolicy($agentId, null, $level, $db, ($post['allow_public_share'] ?? '') === '1', (int)$maxRaw);
            sheetsAuditLog((int)$user['id'], 'agent_policy.set', 'agent_policy', $policy['id'], [
                'agent_user_id' => $agentId, 'workbook_id' => null, 'level' => $policy['level'],
                'allow_public_share' => $policy['allow_public_share'], 'max_proposals_per_hour' => $policy['max_proposals_per_hour'], 'via' => 'admin',
            ], null, $db);
            $status = ($post['active'] ?? '') === '1' ? 'active' : 'disabled';
            if ($status !== $agent['status']) {
                sheetsUpdateUser($agentId, ['status' => $status], $db);
                sheetsAuditLog((int)$user['id'], 'user.update', 'user', $agentId, ['fields' => ['status'], 'status' => $status, 'via' => 'admin'], null, $db);
            }
            return $policy;
        });
        $name = $agent['display_name'] !== '' ? $agent['display_name'] : $agent['username'];
        sheetsFlash('success', 'Saved ' . $name . '’s policy: ' . SHEETS_POLICY_UI[$policy['level']][0] . '.');
    } catch (SheetsDomainException $e) {
        sheetsFlash('danger', $e->getMessage());
    }
    return $back;
}
