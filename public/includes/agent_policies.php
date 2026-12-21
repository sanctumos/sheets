<?php
// Sanctum Sheets - agent policy lookup (read-only). Levels: read_only | propose | full_manage.
// Resolution for (agent, workbook): workbook row beats the global row (workbook_id NULL); no row = propose.
// Humans are never constrained by agent_policies. Only full_manage may write canonical content.
// Managing policies (get/set APIs) is a later slice.

require_once __DIR__ . '/domain.php';

const SHEETS_POLICY_DEFAULT = 'propose';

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
