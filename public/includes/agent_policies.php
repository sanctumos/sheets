<?php
// Sanctum Sheets - agent policy lookup (read-only). Levels: read_only | propose | full_manage.
// Resolution for (agent, workbook): workbook row beats the global row (workbook_id NULL); no row = propose.
// Humans are never constrained by agent_policies. Only full_manage may write canonical content.
// P3-1 adds shape/get/set/list and resolution of max_proposals_per_hour and allow_public_share.

require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/workbooks.php';

const SHEETS_POLICY_LEVELS = ['read_only', 'propose', 'full_manage'];
const SHEETS_POLICY_DEFAULT = 'propose';
const SHEETS_POLICY_DEFAULT_MAX_PROPOSALS = 20;
const SHEETS_POLICY_MIN_MAX_PROPOSALS = 1;
const SHEETS_POLICY_MAX_MAX_PROPOSALS = 1000;

/** Stored level for (agent, workbook|null), or null when no row exists. */
function sheetsPolicyLevelRow(int $agentUserId, ?int $workbookId, PDO $db): ?string
{
    $stmt = $db->prepare(
        'SELECT level FROM agent_policies WHERE agent_user_id = :u AND '
        . ($workbookId === null ? 'workbook_id IS NULL' : 'workbook_id = :w')
    );
    $stmt->execute($workbookId === null ? [':u' => $agentUserId] : [':u' => $agentUserId, ':w' => $workbookId]);
    $v = $stmt->fetchColumn();
    return $v === false ? null : (string)$v;
}

/** Effective level: workbook override, else global, else 'propose'. */
function sheetsResolveAgentPolicyLevel(int $agentUserId, ?int $workbookId = null, ?PDO $db = null): string
{
    $db = $db ?? sheetsGetDb();
    return ($workbookId !== null ? sheetsPolicyLevelRow($agentUserId, $workbookId, $db) : null)
        ?? sheetsPolicyLevelRow($agentUserId, null, $db)
        ?? SHEETS_POLICY_DEFAULT;
}

/** Humans always; agents only when the resolved policy is full_manage. $workbookId null = global policy. */
function sheetsCanWriteCanonical(array $user, ?int $workbookId = null, ?PDO $db = null): bool
{
    if (($user['account_type'] ?? 'human') !== 'agent') {
        return true;
    }
    return sheetsResolveAgentPolicyLevel((int)$user['id'], $workbookId, $db) === 'full_manage';
}

function sheetsRequireCanonicalWrite(array $user, ?int $workbookId = null, ?PDO $db = null): void
{
    if (!sheetsCanWriteCanonical($user, $workbookId, $db)) {
        throw new SheetsForbiddenException('Your agent policy does not allow changing canonical workbooks.', 'policy.write_denied');
    }
}

/** @return array<string,mixed> */
function sheetsShapePolicy(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'agent_user_id' => (int)$r['agent_user_id'],
        'workbook_id' => $r['workbook_id'] === null ? null : (int)$r['workbook_id'],
        'level' => (string)$r['level'],
        'max_proposals_per_hour' => (int)$r['max_proposals_per_hour'],
        'allow_public_share' => (bool)$r['allow_public_share'],
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
    ];
}

/** Exact stored policy for (agent, workbook|null), or null. */
function sheetsGetPolicyRow(int $agentUserId, ?int $workbookId, ?PDO $db = null): ?array
{
    $db = $db ?? sheetsGetDb();
    $stmt = $db->prepare(
        'SELECT * FROM agent_policies WHERE agent_user_id = :u AND '
        . ($workbookId === null ? 'workbook_id IS NULL' : 'workbook_id = :w')
    );
    $stmt->execute($workbookId === null ? [':u' => $agentUserId] : [':u' => $agentUserId, ':w' => $workbookId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : sheetsShapePolicy($row);
}

/** Workbook row first, then global row, else null. */
function sheetsResolvePolicyRow(int $agentUserId, ?int $workbookId, PDO $db): ?array
{
    return ($workbookId !== null ? sheetsGetPolicyRow($agentUserId, $workbookId, $db) : null)
        ?? sheetsGetPolicyRow($agentUserId, null, $db);
}

/** Effective max proposals per hour: workbook override, else global, else 20. */
function sheetsResolveAgentMaxProposalsPerHour(int $agentUserId, ?int $workbookId = null, ?PDO $db = null): int
{
    $db = $db ?? sheetsGetDb();
    return sheetsResolvePolicyRow($agentUserId, $workbookId, $db)['max_proposals_per_hour'] ?? SHEETS_POLICY_DEFAULT_MAX_PROPOSALS;
}

/** Effective allow_public_share: workbook row beats global row; no row = denied. */
function sheetsResolveAgentAllowPublicShare(int $agentUserId, ?int $workbookId = null, ?PDO $db = null): bool
{
    $db = $db ?? sheetsGetDb();
    return sheetsResolvePolicyRow($agentUserId, $workbookId, $db)['allow_public_share'] ?? false;
}

/**
 * Create or update a policy (idempotent upsert). Omitted optional fields keep their stored value on update;
 * on insert max_proposals_per_hour defaults to 20 and allow_public_share to false.
 *
 * @throws SheetsValidationException invalid level / max / target not an agent
 * @throws SheetsNotFoundException unknown user or workbook
 */
function sheetsSetAgentPolicy(
    int $agentUserId,
    ?int $workbookId,
    string $level,
    ?PDO $db = null,
    ?bool $allowPublicShare = null,
    ?int $maxProposalsPerHour = null
): array {
    $db = $db ?? sheetsGetDb();
    if (!in_array($level, SHEETS_POLICY_LEVELS, true)) {
        throw new SheetsValidationException('level must be one of: ' . implode(', ', SHEETS_POLICY_LEVELS) . '.', 'validation.invalid_level');
    }
    $user = sheetsGetUserById($agentUserId, $db);
    if ($user === null) {
        throw new SheetsNotFoundException('Agent user not found.', 'user.not_found');
    }
    if (($user['account_type'] ?? '') !== 'agent') {
        throw new SheetsValidationException('Policies can only be set for agent accounts.', 'validation.not_agent');
    }
    if ($workbookId !== null) {
        sheetsRequireWorkbook($workbookId, true, $db);
    }
    if ($maxProposalsPerHour !== null
        && ($maxProposalsPerHour < SHEETS_POLICY_MIN_MAX_PROPOSALS || $maxProposalsPerHour > SHEETS_POLICY_MAX_MAX_PROPOSALS)) {
        throw new SheetsValidationException(
            'max_proposals_per_hour must be an integer from ' . SHEETS_POLICY_MIN_MAX_PROPOSALS . ' to ' . SHEETS_POLICY_MAX_MAX_PROPOSALS . '.',
            'validation.invalid_max_proposals_per_hour'
        );
    }
    $now = sheetsUtcNow();
    $existing = sheetsGetPolicyRow($agentUserId, $workbookId, $db);
    if ($existing === null) {
        $db->prepare(
            'INSERT INTO agent_policies (agent_user_id, workbook_id, level, max_proposals_per_hour, allow_public_share, created_at, updated_at)
             VALUES (:u, :w, :l, :m, :s, :t, :t)'
        )->execute([
            ':u' => $agentUserId, ':w' => $workbookId, ':l' => $level, ':t' => $now,
            ':m' => $maxProposalsPerHour ?? SHEETS_POLICY_DEFAULT_MAX_PROPOSALS, ':s' => $allowPublicShare === true ? 1 : 0,
        ]);
    } else {
        $db->prepare('UPDATE agent_policies SET level = :l, max_proposals_per_hour = :m, allow_public_share = :s, updated_at = :t WHERE id = :id')
            ->execute([
                ':l' => $level, ':t' => $now, ':id' => $existing['id'],
                ':m' => $maxProposalsPerHour ?? $existing['max_proposals_per_hour'],
                ':s' => ($allowPublicShare ?? $existing['allow_public_share']) ? 1 : 0,
            ]);
    }
    return sheetsGetPolicyRow($agentUserId, $workbookId, $db);
}

/** @return list<array<string,mixed>> */
function sheetsListAgentPolicies(?int $agentUserId = null, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $stmt = $db->prepare(
        'SELECT * FROM agent_policies' . ($agentUserId !== null ? ' WHERE agent_user_id = :u' : '')
        . ' ORDER BY agent_user_id, COALESCE(workbook_id, 0)'
    );
    $stmt->execute($agentUserId !== null ? [':u' => $agentUserId] : []);
    return array_map('sheetsShapePolicy', $stmt->fetchAll(PDO::FETCH_ASSOC));
}
