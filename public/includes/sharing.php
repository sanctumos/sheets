<?php
// Sanctum Sheets - public share tokens (VISUAL-SPEC §13.1). One link per workbook, stored on the workbook row
// (workbooks.share_token UNIQUE, workbooks.share_expires_at); there is no share_links table. A workbook is shared
// while its token is set, it is not trashed and the expiry is unset or in the future.
//
// Creating again rotates the token. Share changes never bump the workbook version and never cut a revision (the
// link is not workbook content). Audit details carry only a 6-character token prefix.
// Humans may always share; agents only when allow_public_share resolves true (workbook row beats global; no row =
// denied) AND their policy level is above read_only. Otherwise 403 policy.share_denied.
//
// sheetsLookupShareToken() is the resolver the P4-2 public page will use; there is no public HTTP route here.

require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/workbooks.php';
require_once __DIR__ . '/agent_policies.php';

const SHEETS_SHARE_MAX_HOURS = 8760;

function sheetsShareUrl(string $token): string
{
    return '/share.php?token=' . $token;
}

/** ISO-8601 timestamp to canonical UTC (Y-m-d\TH:i:s\Z); 400 validation.invalid_{field} otherwise. */
function sheetsNormalizeUtc(mixed $value, string $field): string
{
    $bad = static fn(): SheetsValidationException =>
        new SheetsValidationException("$field must be an ISO-8601 timestamp.", 'validation.invalid_' . $field);
    if (!is_string($value) || trim($value) === '' || preg_match('/^\d{4}-\d{2}-\d{2}/', trim($value)) !== 1) {
        throw $bad();
    }
    try {
        $dt = new DateTimeImmutable(trim($value), new DateTimeZone('UTC'));
    } catch (Throwable) {
        throw $bad();
    }
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
}

/** True when the stored token is live (set, expiry unset or future) on a non-trashed workbook row. */
function sheetsShareIsActive(array $r): bool
{
    return $r['share_token'] !== null && $r['trashed_at'] === null
        && ($r['share_expires_at'] === null || (string)$r['share_expires_at'] > sheetsUtcNow());
}

/**
 * Share state of one raw workbook row. Off => token, url and expiry are null. An expired link keeps its stored
 * token and expiry with active=false (it is not served).
 *
 * @return array{workbook_id:int,title:string,slug:string,share_token:?string,share_url:?string,share_expires_at:?string,active:bool}
 */
function sheetsShareShape(array $r): array
{
    $token = $r['share_token'] === null ? null : (string)$r['share_token'];
    return [
        'workbook_id' => (int)$r['id'],
        'title' => (string)$r['title'],
        'slug' => (string)$r['slug'],
        'share_token' => $token,
        'share_url' => $token === null ? null : sheetsShareUrl($token),
        'share_expires_at' => $r['share_expires_at'] === null ? null : (string)$r['share_expires_at'],
        'active' => sheetsShareIsActive($r),
    ];
}

/** The share_* keys added to authenticated workbook payloads (get-workbook, list-workbooks). */
function sheetsWorkbookShareFields(array $r): array
{
    $s = sheetsShareShape($r);
    return ['share_token' => $s['share_token'], 'share_url' => $s['share_url'], 'share_expires_at' => $s['share_expires_at'], 'share_active' => $s['active']];
}

/** Humans always; agents need a level above read_only AND allow_public_share (workbook beats global). */
function sheetsCanShare(array $actor, int $workbookId, ?PDO $db = null): bool
{
    if (($actor['account_type'] ?? 'human') !== 'agent') {
        return true;
    }
    $uid = (int)$actor['id'];
    return sheetsResolveAgentPolicyLevel($uid, $workbookId, $db) !== 'read_only'
        && sheetsResolveAgentAllowPublicShare($uid, $workbookId, $db);
}

/** Raw workbook row for share changes: 404 unknown, 409 trashed (when $rejectTrashed), 403 policy.share_denied. */
function sheetsRequireShareableWorkbook(PDO $db, array $actor, int $workbookId, bool $rejectTrashed): array
{
    $row = sheetsFetchWorkbookRow($workbookId, $db) ?? throw new SheetsNotFoundException('Workbook not found.', 'workbook.not_found');
    if ($rejectTrashed && $row['trashed_at'] !== null) {
        throw new SheetsConflictException('Trashed workbooks cannot be shared.', 'workbook.trashed');
    }
    if (!sheetsCanShare($actor, $workbookId, $db)) {
        throw new SheetsForbiddenException('Your agent policy does not allow public sharing.', 'policy.share_denied');
    }
    return $row;
}

/**
 * Expiry from opts: expires_at (ISO-8601) | expires_in_hours (integer 1..8760; the modal's 7 / 30 days are 168 /
 * 720) | neither = never. A past expiry is 400 validation.invalid_expires_at.
 */
function sheetsShareExpiry(array $opts): ?string
{
    $expires = null;
    if (isset($opts['expires_at']) && $opts['expires_at'] !== '') {
        $expires = sheetsNormalizeUtc($opts['expires_at'], 'expires_at');
    } elseif (isset($opts['expires_in_hours']) && $opts['expires_in_hours'] !== '') {
        $h = $opts['expires_in_hours'];
        if (!(is_int($h) || (is_string($h) && preg_match('/^\d{1,5}$/', trim($h)) === 1)) || (int)$h < 1 || (int)$h > SHEETS_SHARE_MAX_HOURS) {
            throw new SheetsValidationException('expires_in_hours must be an integer between 1 and ' . SHEETS_SHARE_MAX_HOURS . '.', 'validation.invalid_expires_in_hours');
        }
        $expires = sheetsUtcPlus((int)$h * 3600);
    }
    if ($expires !== null && $expires <= sheetsUtcNow()) {
        throw new SheetsValidationException('Expiry must be in the future.', 'validation.invalid_expires_at');
    }
    return $expires;
}

/**
 * Enable or rotate the link (a new token every call). Opts: expires_at | expires_in_hours; none = never.
 *
 * @return array<string,mixed> sheetsShareShape() plus rotated
 */
function sheetsEnableShare(PDO $db, array $actor, int $workbookId, array $opts = []): array
{
    $row = sheetsRequireShareableWorkbook($db, $actor, $workbookId, true);
    $expires = sheetsShareExpiry($opts);
    $token = bin2hex(random_bytes(16));
    $db->prepare('UPDATE workbooks SET share_token = :tok, share_expires_at = :exp WHERE id = :id')
        ->execute([':tok' => $token, ':exp' => $expires, ':id' => $workbookId]);
    $rotated = $row['share_token'] !== null;
    sheetsAuditLog((int)$actor['id'], 'workbook.share_enable', 'workbook', $workbookId, [
        'expires_at' => $expires, 'token_prefix' => substr($token, 0, 6), 'rotated' => $rotated,
    ], null, $db);
    return sheetsShareShape(['share_token' => $token, 'share_expires_at' => $expires] + $row) + ['rotated' => $rotated];
}

/** Turn the link off. Already off is success with revoked=false. @return array{workbook_id:int,revoked:bool} */
function sheetsRevokeShare(PDO $db, array $actor, int $workbookId): array
{
    $row = sheetsRequireShareableWorkbook($db, $actor, $workbookId, false);
    $db->prepare('UPDATE workbooks SET share_token = NULL, share_expires_at = NULL WHERE id = :id')->execute([':id' => $workbookId]);
    $was = $row['share_token'] !== null;
    sheetsAuditLog((int)$actor['id'], 'workbook.share_revoke', 'workbook', $workbookId, [
        'was_shared' => $was, 'token_prefix' => $was ? substr((string)$row['share_token'], 0, 6) : null,
    ], null, $db);
    return ['workbook_id' => $workbookId, 'revoked' => $was];
}

/** Current share state of one workbook (trashed included, reported inactive). 404 when unknown. */
function sheetsGetShare(PDO $db, int $workbookId): array
{
    $row = sheetsFetchWorkbookRow($workbookId, $db) ?? throw new SheetsNotFoundException('Workbook not found.', 'workbook.not_found');
    return sheetsShareShape($row);
}

/** Active shares (token set, not trashed, expiry unset or future), newest workbook change first. */
function sheetsListShares(PDO $db): array
{
    $stmt = $db->prepare(
        'SELECT * FROM workbooks
         WHERE share_token IS NOT NULL AND trashed_at IS NULL AND (share_expires_at IS NULL OR share_expires_at > :now)
         ORDER BY updated_at DESC, id DESC'
    );
    $stmt->execute([':now' => sheetsUtcNow()]);
    return array_map('sheetsShareShape', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Share tokens are opaque URL-safe strings (sheetsEnableShare mints 32 hex chars). */
function sheetsShareTokenLooksValid(string $token): bool
{
    return preg_match('/^[A-Za-z0-9_-]{16,128}$/', $token) === 1;
}

/**
 * The live workbook row for $token, or null when the token is malformed, unknown, turned off, expired or the
 * workbook is trashed (all indistinguishable). The match is re-checked with hash_equals.
 *
 * @return array<string,mixed>|null raw workbooks row
 */
function sheetsLookupShareToken(string $token, ?PDO $db = null): ?array
{
    if (!sheetsShareTokenLooksValid($token)) {
        return null;
    }
    $db = $db ?? sheetsGetDb();
    $stmt = $db->prepare(
        'SELECT * FROM workbooks WHERE share_token = :t AND trashed_at IS NULL
           AND (share_expires_at IS NULL OR share_expires_at > :now) LIMIT 1'
    );
    $stmt->execute([':t' => $token, ':now' => sheetsUtcNow()]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return ($row === false || !hash_equals((string)$row['share_token'], $token)) ? null : $row;
}
