<?php
// Sanctum Sheets - "Ask {companion}" pull bridge (separate SQLite DB). Ported from Sanctum Docs' companion bridge
// (docs* -> sheets*). VISUAL-SPEC §14.
//
// The browser (or a user's own hidden companion token) enqueues messages; the companion agent polls
// /companion-bridge/api/v1/poll.php with the dedicated poll key (or its own agent `companion_bridge` key), acks what it
// picked up and posts replies. This code never makes an outbound network call and never calls an LLM.
//
// Secrets: per-user hidden `companion_bridge` API keys live in api_keys (key_kind = 'companion_bridge', hidden from
// list-api-keys.php, created through sheetsEnsureHiddenCompanionKey). api_keys stores only a SHA-256, so the plaintext
// is kept AES-256-GCM encrypted in the companion DB under a key derived from SHEETS_COMPANION_POLL_KEY + a per-install
// secret; it is only ever returned by the poller-authenticated poll endpoint - never in HTML, session JSON or the
// user's key listing. A human's bridge token works on the bridge only (api_auth.php refuses it on /api/*).
//
// Context (§2.3): exactly page, workbook_id, workbook_version, table_id, row_id, column_id, filter_active,
// focused_proposal_id. Ids are kept only when they resolve to a live workbook (and belong to it); workbook_version
// then comes from the DB. Cell content, A1 addresses, column names and filter values never travel: the companion
// fetches by id under its own agent account and policy (default `propose`), and a change it wants becomes a proposal
// whose id rides back in the reply's `metadata.proposal_id`.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/api_auth.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/workbooks.php';

const SHEETS_COMPANION_MAX_BODY = 16384;        // bytes, user messages
const SHEETS_COMPANION_MAX_REPLY = 65536;       // bytes, companion replies
const SHEETS_COMPANION_MAX_TITLE = 200;
const SHEETS_COMPANION_RATE_MAX = 30;           // user messages ...
const SHEETS_COMPANION_RATE_WINDOW = 60;        // ... per this many seconds

/** Carries an HTTP status for the bridge endpoints (413 / 429). */
class SheetsCompanionException extends SheetsDomainException
{
    public function __construct(string $errorCode, string $message, public int $status)
    {
        parent::__construct($message, $errorCode);
    }
}

/** Endpoint catch block: bridge statuses first, then the shared Sheets mapping. */
function sheetsCompanionApiHandleException(Throwable $e): void
{
    if ($e instanceof SheetsCompanionException) {
        sheetsApiError($e->errorCode, $e->getMessage(), $e->status);
    }
    sheetsApiHandleException($e);
}

// ------------------------------------------------------------ config

function sheetsCompanionDbPath(): string
{
    return sheetsEnv('SHEETS_COMPANION_DB_PATH', SHEETS_COMPANION_DB_PATH) ?? SHEETS_COMPANION_DB_PATH;
}

/** Dedicated poll key: env/constant SHEETS_COMPANION_POLL_KEY, else app_settings.companion_poll_key; null = closed. */
function sheetsCompanionPollKey(?PDO $db = null): ?string
{
    $env = trim((string)sheetsEnv('SHEETS_COMPANION_POLL_KEY', SHEETS_COMPANION_POLL_KEY));
    if ($env !== '') {
        return $env;
    }
    $stored = sheetsGetSetting('companion_poll_key', null, $db);
    return $stored !== null && trim($stored) !== '' ? trim($stored) : null;
}

// ------------------------------------------------------------ companion DB

function sheetsCompanionEnsureSchema(PDO $db): void
{
    $db->exec(
        "CREATE TABLE IF NOT EXISTS companion_threads (
            id TEXT PRIMARY KEY,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_companion_threads_user ON companion_threads(user_id, updated_at);
        CREATE TABLE IF NOT EXISTS companion_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            thread_id TEXT NOT NULL REFERENCES companion_threads(id) ON DELETE CASCADE,
            user_id INTEGER NOT NULL,
            direction TEXT NOT NULL CHECK (direction IN ('in','out')),
            body TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','acked','replied','delivered')),
            metadata_json TEXT DEFAULT NULL,
            in_reply_to_id INTEGER DEFAULT NULL,
            created_at TEXT NOT NULL,
            acked_at TEXT DEFAULT NULL,
            replied_at TEXT DEFAULT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_companion_msgs_thread ON companion_messages(thread_id, id);
        CREATE INDEX IF NOT EXISTS idx_companion_msgs_pending ON companion_messages(direction, status, id);
        CREATE TABLE IF NOT EXISTS companion_cursors (
            consumer TEXT NOT NULL,
            cursor_name TEXT NOT NULL,
            last_id INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL,
            PRIMARY KEY (consumer, cursor_name)
        );
        CREATE TABLE IF NOT EXISTS companion_tokens (
            user_id INTEGER PRIMARY KEY,
            api_key_id INTEGER NOT NULL,
            token_ciphertext TEXT NOT NULL,
            created_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS companion_rate (
            bucket TEXT PRIMARY KEY,
            window_start INTEGER NOT NULL,
            hits INTEGER NOT NULL
        );"
    );
}

/** Open (and idempotently migrate) a companion bridge DB: WAL, FKs on, busy timeout. */
function sheetsCompanionOpenDb(string $path): PDO
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $db = new PDO('sqlite:' . $path);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec('PRAGMA foreign_keys = ON');
    sheetsCompanionEnsureSchema($db);
    return $db;
}

function sheetsCompanionDb(): PDO
{
    if (isset($GLOBALS['__sheets_companion_db']) && $GLOBALS['__sheets_companion_db'] instanceof PDO) {
        return $GLOBALS['__sheets_companion_db'];
    }
    return $GLOBALS['__sheets_companion_db'] = sheetsCompanionOpenDb(sheetsCompanionDbPath());
}

function sheetsCompanionResetDb(): void
{
    unset($GLOBALS['__sheets_companion_db']);
}

// ------------------------------------------------------------ per-user hidden bridge key

function sheetsCompanionTokenSecret(?PDO $sheetsDb = null): string
{
    $secret = sheetsGetSetting('companion_bridge_secret', null, $sheetsDb);
    if ($secret === null || $secret === '') {
        $secret = bin2hex(random_bytes(32));
        sheetsSetSetting('companion_bridge_secret', $secret, $sheetsDb);
    }
    return hash('sha256', (string)sheetsCompanionPollKey($sheetsDb) . '|' . $secret, true);
}

function sheetsCompanionEncrypt(string $plain, string $key): string
{
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . (string)$ct);
}

function sheetsCompanionDecrypt(string $blob, string $key): ?string
{
    $raw = base64_decode($blob, true);
    if ($raw === false || strlen($raw) < 29) {
        return null;
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? null : $plain;
}

/**
 * The user's hidden companion bridge key in plaintext (created or rotated on demand via
 * sheetsEnsureHiddenCompanionKey). Only for the poller-authenticated poll endpoint; never put it in a page, session
 * JSON or a user-facing listing.
 */
function sheetsCompanionUserToken(int $userId, ?PDO $sheetsDb = null, ?PDO $cdb = null): string
{
    $sheetsDb = $sheetsDb ?? sheetsGetDb();
    $cdb = $cdb ?? sheetsCompanionDb();
    $secret = sheetsCompanionTokenSecret($sheetsDb);
    $stmt = $cdb->prepare('SELECT token_ciphertext FROM companion_tokens WHERE user_id = :u');
    $stmt->execute([':u' => $userId]);
    $blob = $stmt->fetchColumn();
    if (is_string($blob)) {
        $plain = sheetsCompanionDecrypt($blob, $secret);
        if ($plain !== null) {
            $live = $sheetsDb->prepare(
                "SELECT 1 FROM api_keys WHERE key_hash = :h AND user_id = :u AND key_kind = 'companion_bridge' AND revoked_at IS NULL"
            );
            $live->execute([':h' => hash('sha256', $plain), ':u' => $userId]);
            if ($live->fetchColumn() !== false) {
                return $plain;
            }
        }
    }
    // Missing, undecryptable (poll key rotated) or revoked: revoke whatever is live, then mint a fresh hidden key.
    $sheetsDb->prepare("UPDATE api_keys SET revoked_at = :t WHERE user_id = :u AND key_kind = 'companion_bridge' AND revoked_at IS NULL")
        ->execute([':t' => sheetsUtcNow(), ':u' => $userId]);
    $key = sheetsEnsureHiddenCompanionKey($userId, $sheetsDb);
    $cdb->prepare(
        'INSERT INTO companion_tokens (user_id, api_key_id, token_ciphertext, created_at) VALUES (:u, :k, :c, :t)
         ON CONFLICT(user_id) DO UPDATE SET api_key_id = excluded.api_key_id, token_ciphertext = excluded.token_ciphertext, created_at = excluded.created_at'
    )->execute([':u' => $userId, ':k' => $key['id'], ':c' => sheetsCompanionEncrypt((string)$key['api_key'], $secret), ':t' => sheetsUtcNow()]);
    return (string)$key['api_key'];
}

// ------------------------------------------------------------ auth (fail closed)

function sheetsCompanionBearer(): ?string
{
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if ($h === '') {
        return null;
    }
    return preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $h, $m) === 1 ? $m[1] : '';
}

function sheetsCompanionRequireEnabled(): void
{
    if (!sheetsCompanionEnabled()) {
        sheetsApiError('companion.disabled', 'The companion is not enabled.', 503);
    }
}

/**
 * Human session (CSRF on writes) or that human's own hidden `companion_bridge` Bearer token.
 * A Bearer header that is present but invalid never falls back to the session. Standard keys are refused.
 *
 * @return array<string,mixed> user + auth_method
 */
function sheetsCompanionRequireUser(bool $write, ?PDO $sheetsDb = null): array
{
    sheetsCompanionRequireEnabled();
    $bearer = sheetsCompanionBearer();
    if ($bearer !== null) {
        $user = sheetsResolveApiKey($bearer, $sheetsDb);
        if ($user === null) {
            sheetsApiError('auth.invalid_api_key', 'Invalid or revoked token.', 401);
        }
        if (($user['api_key_kind'] ?? '') !== 'companion_bridge' || ($user['account_type'] ?? '') !== 'human') {
            sheetsApiError('auth.forbidden', 'A companion bridge token for a human account is required.', 403);
        }
        $user['auth_method'] = 'companion_token';
        return $user;
    }
    $user = sheetsCurrentUser($sheetsDb);
    if ($user === null) {
        sheetsApiError('auth.required', 'Authentication required.', 401);
    }
    sheetsRequireHuman($user);
    if ($write) {
        sheetsRequireCsrf();
    }
    $user['auth_method'] = 'session';
    return $user;
}

/**
 * The companion agent: the dedicated poll key, or an agent account's own `companion_bridge` key.
 *
 * @return array{kind:string,consumer:string}
 */
function sheetsCompanionRequirePoller(?PDO $sheetsDb = null): array
{
    sheetsCompanionRequireEnabled();
    $bearer = sheetsCompanionBearer();
    if ($bearer === null || $bearer === '') {
        sheetsApiError('auth.required', 'Bearer poll key required.', 401);
    }
    $poll = sheetsCompanionPollKey($sheetsDb);
    if ($poll !== null && hash_equals($poll, $bearer)) {
        return ['kind' => 'poll_key', 'consumer' => 'poll_key'];
    }
    $agent = sheetsResolveApiKey($bearer, $sheetsDb);
    if ($agent === null) {
        sheetsApiError('auth.invalid_api_key', 'Invalid poll key.', 401);
    }
    if (($agent['api_key_kind'] ?? '') !== 'companion_bridge' || ($agent['account_type'] ?? '') !== 'agent') {
        sheetsApiError('auth.forbidden', 'Only the companion agent may poll.', 403);
    }
    return ['kind' => 'agent_key', 'consumer' => 'agent:' . (int)$agent['id']];
}

// ------------------------------------------------------------ rate limit

function sheetsCompanionRateLimit(string $bucket, int $max, int $windowSeconds, PDO $cdb, ?int $now = null): void
{
    $now = $now ?? time();
    $cdb->exec('BEGIN IMMEDIATE');
    try {
        $stmt = $cdb->prepare('SELECT window_start, hits FROM companion_rate WHERE bucket = :b');
        $stmt->execute([':b' => $bucket]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $now - (int)$row['window_start'] >= $windowSeconds) {
            $cdb->prepare('INSERT OR REPLACE INTO companion_rate (bucket, window_start, hits) VALUES (:b, :w, 1)')
                ->execute([':b' => $bucket, ':w' => $now]);
            $cdb->exec('COMMIT');
            return;
        }
        if ((int)$row['hits'] >= $max) {
            $cdb->exec('COMMIT');
            throw new SheetsCompanionException('companion.rate_limited', 'Too many messages. Please slow down.', 429);
        }
        $cdb->prepare('UPDATE companion_rate SET hits = hits + 1 WHERE bucket = :b')->execute([':b' => $bucket]);
        $cdb->exec('COMMIT');
    } catch (SheetsCompanionException $e) {
        throw $e;
    } catch (Throwable $e) {
        if ($cdb->inTransaction()) {
            $cdb->exec('ROLLBACK');
        }
        throw $e;
    }
}

// ------------------------------------------------------------ context handoff (§2.3)

/**
 * Whitelist the page context to exactly the eight §2.3 keys. `workbook_id` is kept only for a live (non-trashed)
 * workbook, and `workbook_version` then comes from the DB, not the client. `table_id` must belong to that workbook,
 * `row_id` / `column_id` to that table (else null). `focused_proposal_id` must name an existing proposal (on that
 * workbook when one is set). Returns the eight keys plus the server-derived `workbook_title` - never cell content.
 *
 * @param array<string,mixed> $ctx
 * @return array{context:array<string,mixed>,workbook_title:?string}
 */
function sheetsCompanionNormalizeContext(array $ctx, ?PDO $sheetsDb = null): array
{
    $db = $sheetsDb ?? sheetsGetDb();
    $out = sheetsCompanionContext($ctx);
    $title = null;
    $wb = $out['workbook_id'] !== null ? sheetsGetWorkbook($out['workbook_id'], false, $db) : null;
    $owned = static function (string $sql, array $params) use ($db): bool {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    };
    if ($wb === null) {
        // Unknown or trashed: dropped with everything scoped to it; existence is never revealed.
        $out['workbook_id'] = $out['workbook_version'] = $out['table_id'] = $out['row_id'] = $out['column_id'] = null;
        $out['filter_active'] = false;
    } else {
        $out['workbook_version'] = (int)$wb['version'];
        $title = mb_substr((string)$wb['title'], 0, SHEETS_COMPANION_MAX_TITLE);
        if ($out['table_id'] !== null && !$owned('SELECT 1 FROM sheet_tables WHERE id = :t AND workbook_id = :w', [':t' => $out['table_id'], ':w' => $wb['id']])) {
            $out['table_id'] = null;
        }
        if ($out['table_id'] === null) {
            $out['row_id'] = $out['column_id'] = null;
        }
        if ($out['row_id'] !== null && !$owned('SELECT 1 FROM sheet_rows WHERE id = :r AND table_id = :t', [':r' => $out['row_id'], ':t' => $out['table_id']])) {
            $out['row_id'] = null;
        }
        if ($out['column_id'] !== null && !$owned('SELECT 1 FROM sheet_columns WHERE id = :c AND table_id = :t', [':c' => $out['column_id'], ':t' => $out['table_id']])) {
            $out['column_id'] = null;
        }
    }
    if ($out['focused_proposal_id'] !== null) {
        $ok = $wb === null
            ? $owned('SELECT 1 FROM proposals WHERE id = :p', [':p' => $out['focused_proposal_id']])
            : $owned('SELECT 1 FROM proposals WHERE id = :p AND workbook_id = :w', [':p' => $out['focused_proposal_id'], ':w' => $wb['id']]);
        if (!$ok) {
            $out['focused_proposal_id'] = null;
        }
    }
    return ['context' => $out, 'workbook_title' => $title];
}

// ------------------------------------------------------------ threads + messages

function sheetsCompanionThreadOwnedBy(string $threadId, int $userId, PDO $cdb): bool
{
    $stmt = $cdb->prepare('SELECT 1 FROM companion_threads WHERE id = :t AND user_id = :u');
    $stmt->execute([':t' => $threadId, ':u' => $userId]);
    return $stmt->fetchColumn() !== false;
}

/** @return array<string,mixed> */
function sheetsCompanionCreateThread(int $userId, string $title = '', ?PDO $cdb = null): array
{
    $cdb = $cdb ?? sheetsCompanionDb();
    $now = sheetsUtcNow();
    $id = bin2hex(random_bytes(16));
    $title = mb_substr(trim($title), 0, SHEETS_COMPANION_MAX_TITLE);
    $cdb->prepare('INSERT INTO companion_threads (id, user_id, title, created_at, updated_at) VALUES (:i, :u, :ti, :n, :n)')
        ->execute([':i' => $id, ':u' => $userId, ':ti' => $title, ':n' => $now]);
    return ['id' => $id, 'title' => $title, 'created_at' => $now, 'updated_at' => $now];
}

/** The user's own threads, most recently active first. @return list<array<string,mixed>> */
function sheetsCompanionListThreads(int $userId, ?PDO $cdb = null): array
{
    $cdb = $cdb ?? sheetsCompanionDb();
    $stmt = $cdb->prepare(
        'SELECT t.id, t.title, t.created_at, t.updated_at,
                (SELECT COUNT(*) FROM companion_messages m WHERE m.thread_id = t.id) AS message_count
         FROM companion_threads t WHERE t.user_id = :u ORDER BY t.updated_at DESC, t.rowid DESC'
    );
    $stmt->execute([':u' => $userId]);
    return array_map(static fn(array $r): array => [
        'id' => (string)$r['id'], 'title' => (string)$r['title'], 'message_count' => (int)$r['message_count'],
        'created_at' => (string)$r['created_at'], 'updated_at' => (string)$r['updated_at'],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Browser-safe projection: a workbook chip (id + title), and for companion replies the proposal it filed
 * (`proposal_id` from the reply metadata, rendered as "± Cells sent to Proposals → Review"). Never keys.
 *
 * @param array<string,mixed> $r
 * @return array<string,mixed>
 */
function sheetsCompanionFormatMessage(array $r): array
{
    $meta = $r['metadata_json'] !== null ? json_decode((string)$r['metadata_json'], true) : null;
    $meta = is_array($meta) ? $meta : [];
    $ctx = is_array($meta['context'] ?? null) ? $meta['context'] : null;
    $pid = $meta['proposal_id'] ?? null;
    return [
        'id' => (int)$r['id'],
        'thread_id' => (string)$r['thread_id'],
        'direction' => (string)$r['direction'],
        'body' => (string)$r['body'],
        'status' => (string)$r['status'],
        'in_reply_to_id' => $r['in_reply_to_id'] !== null ? (int)$r['in_reply_to_id'] : null,
        'workbook' => $ctx !== null && ($ctx['workbook_id'] ?? null) !== null
            ? ['id' => (int)$ctx['workbook_id'], 'title' => (string)($meta['workbook_title'] ?? '')] : null,
        'proposal' => (is_int($pid) && $pid > 0) || (is_string($pid) && ctype_digit($pid) && (int)$pid > 0)
            ? ['id' => (int)$pid] : null,
        'created_at' => (string)$r['created_at'],
    ];
}

function sheetsCompanionValidateBody(mixed $body, int $maxBytes, string $label): string
{
    if (!is_string($body) || trim($body) === '') {
        throw new SheetsValidationException($label . ' body is required.', 'companion.body_required');
    }
    $body = trim($body);
    if (strlen($body) > $maxBytes) {
        throw new SheetsCompanionException('companion.message_too_long', $label . ' is too long (max ' . intdiv($maxBytes, 1024) . ' KB).', 413);
    }
    return $body;
}

/**
 * Queue a user message for the companion. Without $threadId the user's latest thread is reused (or created).
 *
 * @param array<string,mixed> $user
 * @param array<string,mixed> $context
 * @return array{thread_id:string,message:array<string,mixed>}
 */
function sheetsCompanionSendMessage(array $user, mixed $body, array $context = [], ?string $threadId = null, ?PDO $sheetsDb = null, ?PDO $cdb = null): array
{
    $cdb = $cdb ?? sheetsCompanionDb();
    $body = sheetsCompanionValidateBody($body, SHEETS_COMPANION_MAX_BODY, 'Message');
    $userId = (int)$user['id'];
    if ($threadId !== null && $threadId !== '') {
        if (!sheetsCompanionThreadOwnedBy($threadId, $userId, $cdb)) {
            throw new SheetsNotFoundException('Thread not found.', 'companion.thread_not_found');
        }
    } else {
        $threads = sheetsCompanionListThreads($userId, $cdb);
        $threadId = $threads !== [] ? $threads[0]['id'] : sheetsCompanionCreateThread($userId, '', $cdb)['id'];
    }
    sheetsCompanionRateLimit('send:' . $userId, SHEETS_COMPANION_RATE_MAX, SHEETS_COMPANION_RATE_WINDOW, $cdb);
    $norm = sheetsCompanionNormalizeContext($context, $sheetsDb);
    $meta = ['context' => $norm['context'], 'workbook_title' => $norm['workbook_title']];
    $now = sheetsUtcNow();
    $cdb->prepare(
        "INSERT INTO companion_messages (thread_id, user_id, direction, body, status, metadata_json, created_at)
         VALUES (:t, :u, 'in', :b, 'pending', :m, :n)"
    )->execute([':t' => $threadId, ':u' => $userId, ':b' => $body, ':m' => json_encode($meta, JSON_UNESCAPED_UNICODE), ':n' => $now]);
    $id = (int)$cdb->lastInsertId();
    $cdb->prepare('UPDATE companion_threads SET updated_at = :n WHERE id = :t')->execute([':n' => $now, ':t' => $threadId]);
    $row = $cdb->query('SELECT * FROM companion_messages WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    return ['thread_id' => $threadId, 'message' => sheetsCompanionFormatMessage($row)];
}

/**
 * Messages of one of the user's own threads, oldest first. Someone else's thread is a 404 (no existence leak).
 *
 * @return list<array<string,mixed>>
 */
function sheetsCompanionListMessages(int $userId, string $threadId, int $afterId = 0, int $limit = 100, ?PDO $cdb = null): array
{
    $cdb = $cdb ?? sheetsCompanionDb();
    if (!sheetsCompanionThreadOwnedBy($threadId, $userId, $cdb)) {
        throw new SheetsNotFoundException('Thread not found.', 'companion.thread_not_found');
    }
    $stmt = $cdb->prepare('SELECT * FROM companion_messages WHERE thread_id = :t AND id > :a ORDER BY id ASC LIMIT :l');
    $stmt->bindValue(':t', $threadId);
    $stmt->bindValue(':a', max(0, $afterId), PDO::PARAM_INT);
    $stmt->bindValue(':l', max(1, min(500, $limit)), PDO::PARAM_INT);
    $stmt->execute();
    return array_map('sheetsCompanionFormatMessage', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

// ------------------------------------------------------------ companion (agent) side

function sheetsCompanionSetCursor(PDO $cdb, string $consumer, string $name, int $lastId): void
{
    $cdb->prepare(
        'INSERT INTO companion_cursors (consumer, cursor_name, last_id, updated_at) VALUES (:c, :n, :l, :t)
         ON CONFLICT(consumer, cursor_name) DO UPDATE SET last_id = MAX(last_id, excluded.last_id), updated_at = excluded.updated_at'
    )->execute([':c' => $consumer, ':n' => $name, ':l' => $lastId, ':t' => sheetsUtcNow()]);
}

function sheetsCompanionGetCursor(PDO $cdb, string $consumer, string $name): int
{
    $stmt = $cdb->prepare('SELECT last_id FROM companion_cursors WHERE consumer = :c AND cursor_name = :n');
    $stmt->execute([':c' => $consumer, ':n' => $name]);
    return (int)$stmt->fetchColumn();
}

/**
 * Un-acked inbound messages with id > $sinceId, oldest first (at-least-once: they repeat until acked).
 * Each item carries the §2.3 context (ids only) and the user's hidden bridge key - poller-authenticated callers only.
 *
 * @return array{messages:list<array<string,mixed>>,next_since_id:int}
 */
function sheetsCompanionPoll(int $sinceId = 0, int $limit = 20, string $consumer = 'poll_key', ?PDO $sheetsDb = null, ?PDO $cdb = null): array
{
    $cdb = $cdb ?? sheetsCompanionDb();
    $stmt = $cdb->prepare("SELECT * FROM companion_messages WHERE direction = 'in' AND status = 'pending' AND id > :s ORDER BY id ASC LIMIT :l");
    $stmt->bindValue(':s', max(0, $sinceId), PDO::PARAM_INT);
    $stmt->bindValue(':l', max(1, min(100, $limit)), PDO::PARAM_INT);
    $stmt->execute();
    $out = [];
    $next = max(0, $sinceId);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $next = max($next, (int)$r['id']);
        $user = sheetsGetUserById((int)$r['user_id'], $sheetsDb);
        if ($user === null || !$user['is_active']) {
            continue;
        }
        $meta = $r['metadata_json'] !== null ? json_decode((string)$r['metadata_json'], true) : null;
        $meta = is_array($meta) ? $meta : [];
        $out[] = [
            'message_id' => (int)$r['id'],
            'thread_id' => (string)$r['thread_id'],
            'user_id' => (int)$r['user_id'],
            'username' => (string)$user['username'],
            'timezone' => (string)($user['timezone'] ?? 'UTC'),
            'body' => (string)$r['body'],
            'context' => is_array($meta['context'] ?? null) ? $meta['context'] : null,
            'workbook_title' => $meta['workbook_title'] ?? null,
            'created_at' => (string)$r['created_at'],
            'api_key' => sheetsCompanionUserToken((int)$r['user_id'], $sheetsDb, $cdb),
        ];
    }
    sheetsCompanionSetCursor($cdb, $consumer, 'polled', $next);
    return ['messages' => $out, 'next_since_id' => $next];
}

/**
 * Mark polled inbound messages as acked (they stop being redelivered). Returns how many changed.
 *
 * @param list<mixed> $ids
 */
function sheetsCompanionAck(array $ids, string $consumer = 'poll_key', ?PDO $cdb = null): int
{
    $cdb = $cdb ?? sheetsCompanionDb();
    $clean = array_values(array_unique(array_filter(
        array_map(static fn($v): int => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int)$v : 0, $ids),
        static fn(int $v): bool => $v > 0
    )));
    if ($clean === [] || count($clean) > 500) {
        throw new SheetsValidationException('ids must be 1-500 positive message ids.', 'companion.invalid_ids');
    }
    $now = sheetsUtcNow();
    $upd = $cdb->prepare("UPDATE companion_messages SET status = 'acked', acked_at = :n WHERE id = :i AND direction = 'in' AND status = 'pending'");
    $count = 0;
    $top = 0;
    foreach ($clean as $id) {
        $upd->execute([':n' => $now, ':i' => $id]);
        if ($upd->rowCount() > 0) {
            $count++;
            $top = max($top, $id);
        }
    }
    sheetsCompanionSetCursor($cdb, $consumer, 'acked', $top);
    return $count;
}

/**
 * Post the companion's reply into a thread (any thread - the poller is trusted) and mark the inbound message replied.
 * Without $inReplyToId the oldest still-open inbound message of the thread is answered. `metadata.proposal_id`
 * (a proposal the companion filed under its own agent account through the Sheets proposal API) surfaces as
 * "± Cells sent to Proposals → Review".
 *
 * @param array<string,mixed> $metadata
 * @return array<string,mixed> browser-safe message
 */
function sheetsCompanionReply(string $threadId, mixed $body, ?int $inReplyToId = null, array $metadata = [], ?PDO $cdb = null): array
{
    $cdb = $cdb ?? sheetsCompanionDb();
    $body = sheetsCompanionValidateBody($body, SHEETS_COMPANION_MAX_REPLY, 'Reply');
    $stmt = $cdb->prepare('SELECT user_id FROM companion_threads WHERE id = :t');
    $stmt->execute([':t' => $threadId]);
    $userId = $stmt->fetchColumn();
    if ($userId === false) {
        throw new SheetsNotFoundException('Thread not found.', 'companion.thread_not_found');
    }
    if ($inReplyToId === null) {
        $q = $cdb->prepare("SELECT id FROM companion_messages WHERE thread_id = :t AND direction = 'in' AND status IN ('pending','acked') ORDER BY id ASC LIMIT 1");
        $q->execute([':t' => $threadId]);
        $found = $q->fetchColumn();
        $inReplyToId = $found === false ? null : (int)$found;
    } else {
        $q = $cdb->prepare("SELECT 1 FROM companion_messages WHERE id = :i AND thread_id = :t AND direction = 'in'");
        $q->execute([':i' => $inReplyToId, ':t' => $threadId]);
        if ($q->fetchColumn() === false) {
            throw new SheetsNotFoundException('Inbound message not found in this thread.', 'companion.message_not_found');
        }
    }
    $now = sheetsUtcNow();
    $cdb->exec('BEGIN IMMEDIATE');
    try {
        $cdb->prepare(
            "INSERT INTO companion_messages (thread_id, user_id, direction, body, status, metadata_json, in_reply_to_id, created_at)
             VALUES (:t, :u, 'out', :b, 'delivered', :m, :r, :n)"
        )->execute([
            ':t' => $threadId, ':u' => (int)$userId, ':b' => $body,
            ':m' => $metadata === [] ? null : json_encode($metadata, JSON_UNESCAPED_UNICODE), ':r' => $inReplyToId, ':n' => $now,
        ]);
        $id = (int)$cdb->lastInsertId();
        if ($inReplyToId !== null) {
            $cdb->prepare("UPDATE companion_messages SET status = 'replied', replied_at = :n, acked_at = COALESCE(acked_at, :n) WHERE id = :i")
                ->execute([':n' => $now, ':i' => $inReplyToId]);
        }
        $cdb->prepare('UPDATE companion_threads SET updated_at = :n WHERE id = :t')->execute([':n' => $now, ':t' => $threadId]);
        $cdb->exec('COMMIT');
    } catch (Throwable $e) {
        $cdb->exec('ROLLBACK');
        throw $e;
    }
    return sheetsCompanionFormatMessage($cdb->query('SELECT * FROM companion_messages WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC));
}

// ------------------------------------------------------------ endpoint handlers (thin files call these)

function sheetsCompanionApiHealth(): void
{
    sheetsRequireMethod('GET');
    $ok = true;
    try {
        sheetsCompanionDb()->query('SELECT 1 FROM companion_threads LIMIT 1');
    } catch (Throwable) {
        $ok = false;
    }
    sheetsJsonResponse([
        'success' => $ok, 'status' => $ok ? 'ok' : 'error', 'app' => 'sanctum-sheets-companion-bridge',
        'enabled' => sheetsCompanionEnabled(), 'db_ok' => $ok, 'time_utc' => sheetsUtcNow(),
    ], $ok ? 200 : 503);
}

function sheetsCompanionApiThreads(): void
{
    sheetsRequireMethod('GET', 'POST');
    $write = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
    $user = sheetsCompanionRequireUser($write);
    if ($write) {
        $in = sheetsRequestInput();
        sheetsApiSuccess(['thread' => sheetsCompanionCreateThread((int)$user['id'], is_string($in['title'] ?? null) ? $in['title'] : '')], [], 201);
    }
    sheetsApiSuccess(['threads' => sheetsCompanionListThreads((int)$user['id'])]);
}

function sheetsCompanionApiMessages(): void
{
    sheetsRequireMethod('GET', 'POST');
    $write = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
    $user = sheetsCompanionRequireUser($write);
    if ($write) {
        $in = sheetsRequestInput();
        $ctx = $in['context'] ?? [];
        $thread = isset($in['thread_id']) && is_string($in['thread_id']) ? $in['thread_id'] : null;
        sheetsApiSuccess(sheetsCompanionSendMessage($user, $in['body'] ?? $in['message'] ?? null, is_array($ctx) ? $ctx : [], $thread), [], 201);
    }
    $thread = (string)($_GET['thread_id'] ?? '');
    if ($thread === '') {
        sheetsApiError('companion.thread_required', 'thread_id is required.', 400);
    }
    $messages = sheetsCompanionListMessages((int)$user['id'], $thread, (int)($_GET['after_id'] ?? 0), (int)($_GET['limit'] ?? 100));
    sheetsApiSuccess(['thread_id' => $thread, 'messages' => $messages]);
}

function sheetsCompanionApiPoll(): void
{
    sheetsRequireMethod('GET');
    $poller = sheetsCompanionRequirePoller();
    $limit = (int)($_GET['limit'] ?? 20);
    sheetsApiSuccess(sheetsCompanionPoll((int)($_GET['since_id'] ?? 0), $limit > 0 ? $limit : 20, $poller['consumer']));
}

function sheetsCompanionApiAck(): void
{
    sheetsRequireMethod('POST');
    $poller = sheetsCompanionRequirePoller();
    $in = sheetsRequestInput();
    $ids = $in['ids'] ?? $in['message_ids'] ?? null;
    sheetsApiSuccess(['acked' => sheetsCompanionAck(is_array($ids) ? $ids : [], $poller['consumer'])]);
}

function sheetsCompanionApiReply(): void
{
    sheetsRequireMethod('POST');
    sheetsCompanionRequirePoller();
    $in = sheetsRequestInput();
    $thread = isset($in['thread_id']) && is_string($in['thread_id']) ? $in['thread_id'] : '';
    $replyTo = $in['in_reply_to_id'] ?? null;
    $meta = $in['metadata'] ?? [];
    sheetsApiSuccess(['message' => sheetsCompanionReply(
        $thread,
        $in['body'] ?? null,
        is_int($replyTo) || (is_string($replyTo) && ctype_digit($replyTo)) ? (int)$replyTo : null,
        is_array($meta) ? $meta : []
    )], [], 201);
}
