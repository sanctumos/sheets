<?php
// Sanctum Sheets - transactional outbox, webhook CRUD and signed (HMAC-SHA256) dispatcher.
//
// Events are written in the same transaction as the change that caused them. Payloads carry ids, versions, title,
// table/row ids and the actor - never cell contents of the workbook. Delivery bookkeeping lives in `outbox_dispatch`
// (created lazily and idempotently here) because 001_initial.sql only tracks consumer acks on `outbox_events`.

require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/audit.php';

const SHEETS_OUTBOX_MAX_ATTEMPTS = 6;
const SHEETS_OUTBOX_BACKOFF_BASE_SECONDS = 30;
const SHEETS_OUTBOX_MAX_LIMIT = 200;
const SHEETS_OUTBOX_EVENTS = [
    'workbook.created', 'workbook.updated', 'workbook.trashed', 'workbook.restored',
    'proposal.submitted', 'proposal.accepted', 'proposal.rejected', 'proposal.withdrawn',
];

function sheetsOutboxEnsureSchema(PDO $db): void
{
    $db->exec(
        'CREATE TABLE IF NOT EXISTS outbox_dispatch (
            event_id INTEGER PRIMARY KEY REFERENCES outbox_events(id) ON DELETE CASCADE,
            status TEXT NOT NULL DEFAULT \'pending\' CHECK (status IN (\'pending\',\'delivered\',\'failed\',\'skipped\')),
            attempts INTEGER NOT NULL DEFAULT 0,
            next_attempt_at TEXT DEFAULT NULL,
            delivered_webhooks_json TEXT NOT NULL DEFAULT \'[]\',
            last_error TEXT DEFAULT NULL,
            updated_at TEXT NOT NULL
        )'
    );
}

/** Admin human only (403 auth.forbidden). */
function sheetsOutboxRequireAdmin(array $actor): void
{
    if (($actor['role'] ?? '') !== 'admin' || ($actor['account_type'] ?? '') !== 'human') {
        throw new SheetsForbiddenException('Administrator access required.', 'auth.forbidden');
    }
}

// ---------------------------------------------------------------- emit / list / ack

/** Insert one outbox row. Call inside the transaction of the change it describes. */
function sheetsEmitOutboxEvent(PDO $db, string $eventType, string $entityType, int $entityId, array $payload, ?int $actorId = null): int
{
    $db->prepare(
        'INSERT INTO outbox_events (event_type, entity_type, entity_id, payload_json, actor_user_id, created_at)
         VALUES (:et, :ent, :eid, :p, :a, :t)'
    )->execute([
        ':et' => $eventType, ':ent' => $entityType, ':eid' => $entityId,
        ':p' => json_encode($payload === [] ? new stdClass() : $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ':a' => $actorId, ':t' => sheetsUtcNow(),
    ]);
    return (int)$db->lastInsertId();
}

/** @return array{id:?int,username:?string} */
function sheetsOutboxActor(PDO $db, ?int $actorId): array
{
    if ($actorId === null) {
        return ['id' => null, 'username' => null];
    }
    $stmt = $db->prepare('SELECT username FROM users WHERE id = :id');
    $stmt->execute([':id' => $actorId]);
    $u = $stmt->fetchColumn();
    return ['id' => $actorId, 'username' => $u === false ? null : (string)$u];
}

/** Emit a workbook.* event. $wb is a shaped workbook; $extra adds small scalar context (e.g. change_summary). */
function sheetsEmitWorkbookEvent(PDO $db, string $eventType, array $wb, ?int $actorId, array $extra = []): int
{
    return sheetsEmitOutboxEvent($db, $eventType, 'workbook', (int)$wb['id'], [
        'workbook_id' => (int)$wb['id'],
        'version' => (int)$wb['version'],
        'title' => (string)$wb['title'],
        'slug' => (string)$wb['slug'],
    ] + $extra + ['actor' => sheetsOutboxActor($db, $actorId)], $actorId);
}

/** @return array<string,mixed> */
function sheetsShapeOutboxEvent(array $r): array
{
    $payload = json_decode((string)$r['payload_json'], true);
    return [
        'id' => (int)$r['id'],
        'event_type' => (string)$r['event_type'],
        'entity_type' => (string)$r['entity_type'],
        'entity_id' => (int)$r['entity_id'],
        'payload' => is_array($payload) ? $payload : new stdClass(),
        'actor_user_id' => $r['actor_user_id'] === null ? null : (int)$r['actor_user_id'],
        'acked_at' => $r['acked_at'],
        'acked_by_user_id' => $r['acked_by_user_id'] === null ? null : (int)$r['acked_by_user_id'],
        'created_at' => (string)$r['created_at'],
    ];
}

/**
 * Oldest first. Options: since_id (exclusive), event_type, limit (1..200, default 50), unacked (bool).
 *
 * @return list<array<string,mixed>>
 */
function sheetsListOutboxEvents(array $opts = [], ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $where = ['id > :since'];
    $params = [':since' => isset($opts['since_id']) && is_numeric($opts['since_id']) ? max(0, (int)$opts['since_id']) : 0];
    if (isset($opts['event_type']) && is_string($opts['event_type']) && $opts['event_type'] !== '') {
        $where[] = 'event_type = :et';
        $params[':et'] = $opts['event_type'];
    }
    if (isset($opts['unacked']) && sheetsInputBool($opts['unacked'])) {
        $where[] = 'acked_at IS NULL';
    }
    $limit = isset($opts['limit']) && is_numeric($opts['limit']) ? max(1, min(SHEETS_OUTBOX_MAX_LIMIT, (int)$opts['limit'])) : 50;
    $stmt = $db->prepare('SELECT * FROM outbox_events WHERE ' . implode(' AND ', $where) . ' ORDER BY id ASC LIMIT ' . $limit);
    $stmt->execute($params);
    return array_map('sheetsShapeOutboxEvent', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Idempotent: acking an acked event keeps the first ack. 404 outbox.not_found. */
function sheetsAckOutboxEvent(int $eventId, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $db->prepare('UPDATE outbox_events SET acked_at = :t, acked_by_user_id = :u WHERE id = :id AND acked_at IS NULL')
        ->execute([':t' => sheetsUtcNow(), ':u' => $userId, ':id' => $eventId]);
    $stmt = $db->prepare('SELECT * FROM outbox_events WHERE id = :id');
    $stmt->execute([':id' => $eventId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new SheetsNotFoundException('Outbox event not found.', 'outbox.not_found');
    }
    return sheetsShapeOutboxEvent($row);
}

// ---------------------------------------------------------------- webhook CRUD

/** True for loopback / private / reserved / link-local hosts (literal IPs, local names, or names resolving there). */
function sheetsWebhookIsPrivateHost(string $host): bool
{
    $host = strtolower(trim($host, '[]'));
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
        return true;
    }
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            || $host === '::1' || $host === '::' || str_starts_with($host, '::ffff:');
    }
    foreach (gethostbynamel($host) ?: [] as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }
    }
    return false;
}

/** Validates scheme and (unless SHEETS_ALLOW_LOCAL_WEBHOOKS=1) rejects loopback / private / link-local targets. */
function sheetsValidateWebhookUrl(mixed $url): string
{
    $url = is_string($url) ? trim($url) : '';
    $parts = parse_url($url);
    $parts = is_array($parts) ? $parts : [];
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if ($url === '' || strlen($url) > 2000 || !in_array($scheme, ['http', 'https'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        throw new SheetsValidationException('url must be a full http(s) URL without credentials.', 'validation.invalid_url');
    }
    if (!sheetsEnvBool('SHEETS_ALLOW_LOCAL_WEBHOOKS', false) && sheetsWebhookIsPrivateHost((string)$parts['host'])) {
        throw new SheetsValidationException('url must not point at a private, loopback or link-local address.', 'webhook.forbidden_target');
    }
    return $url;
}

/**
 * Event filter: exact names, '*', or a prefix such as 'proposal.*'. Accepts a list or a comma-separated string.
 *
 * @return list<string>
 */
function sheetsNormalizeWebhookEvents(mixed $events): array
{
    if ($events === null || $events === '' || $events === []) {
        return ['*'];
    }
    if (is_string($events)) {
        $events = preg_split('/\s*,\s*/', trim($events)) ?: [];
    }
    if (!is_array($events)) {
        throw new SheetsValidationException('events must be a list of event names.', 'validation.invalid_events');
    }
    $out = [];
    foreach ($events as $e) {
        if (!is_string($e) || preg_match('/^(\*|[a-z0-9_]+(\.[a-z0-9_]+)*(\.\*)?)$/', $e) !== 1) {
            throw new SheetsValidationException('Invalid event name.', 'validation.invalid_events');
        }
        $out[$e] = true;
    }
    return array_map('strval', array_keys($out));
}

function sheetsCleanWebhookName(mixed $v): string
{
    $name = trim(is_scalar($v) ? (string)$v : '');
    if (mb_strlen($name) > 100) {
        throw new SheetsValidationException('name is too long (max 100 characters).', 'validation.invalid_name');
    }
    return $name;
}

/** The stored secret is never part of a normal shape; pass $revealSecret only on create. */
function sheetsShapeWebhook(array $r, ?string $revealSecret = null): array
{
    $events = json_decode((string)$r['events_json'], true);
    $out = [
        'id' => (int)$r['id'],
        'name' => (string)$r['name'],
        'url' => (string)$r['url'],
        'events' => is_array($events) ? array_values($events) : ['*'],
        'is_active' => (bool)$r['is_active'],
        'last_status_code' => $r['last_status_code'] === null ? null : (int)$r['last_status_code'],
        'last_delivered_at' => $r['last_delivered_at'],
        'last_error' => $r['last_error'],
        'created_by_user_id' => (int)$r['created_by_user_id'],
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
    ];
    if ($revealSecret !== null) {
        $out['secret'] = $revealSecret;
    }
    return $out;
}

function sheetsRequireWebhookRow(PDO $db, int $id): array
{
    $stmt = $db->prepare('SELECT * FROM webhooks WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new SheetsNotFoundException('Webhook not found.', 'webhook.not_found');
    }
    return $row;
}

/** Admin human only. The server-generated secret is returned in full only here. */
function sheetsCreateWebhook(array $actor, array $input, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    sheetsOutboxRequireAdmin($actor);
    $url = sheetsValidateWebhookUrl($input['url'] ?? null);
    $events = sheetsNormalizeWebhookEvents($input['events'] ?? null);
    $name = sheetsCleanWebhookName($input['name'] ?? '');
    if ($name === '') {
        $name = (string)parse_url($url, PHP_URL_HOST);
    }
    $secret = 'whsec_' . bin2hex(random_bytes(24));
    $now = sheetsUtcNow();
    $db->prepare(
        'INSERT INTO webhooks (name, url, secret, events_json, is_active, created_by_user_id, created_at, updated_at)
         VALUES (:n, :u, :s, :e, :a, :by, :t, :t)'
    )->execute([
        ':n' => $name, ':u' => $url, ':s' => $secret, ':e' => json_encode($events),
        ':a' => array_key_exists('is_active', $input) && !sheetsInputBool($input['is_active']) ? 0 : 1,
        ':by' => (int)$actor['id'], ':t' => $now,
    ]);
    $id = (int)$db->lastInsertId();
    sheetsAuditLog((int)$actor['id'], 'webhook.create', 'webhook', $id, ['url' => $url, 'events' => $events], null, $db);
    return sheetsShapeWebhook(sheetsRequireWebhookRow($db, $id), $secret);
}

/** @return list<array<string,mixed>> */
function sheetsListWebhooks(array $actor, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    sheetsOutboxRequireAdmin($actor);
    return array_map(static fn(array $r): array => sheetsShapeWebhook($r), $db->query('SELECT * FROM webhooks ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC));
}

/** Update name / url / events / is_active. The secret never changes here. */
function sheetsUpdateWebhook(array $actor, int $id, array $input, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    sheetsOutboxRequireAdmin($actor);
    sheetsRequireWebhookRow($db, $id);
    $sets = [];
    if (array_key_exists('url', $input)) {
        $sets['url'] = sheetsValidateWebhookUrl($input['url']);
    }
    if (array_key_exists('events', $input)) {
        $sets['events_json'] = json_encode(sheetsNormalizeWebhookEvents($input['events']));
    }
    if (array_key_exists('name', $input)) {
        $name = sheetsCleanWebhookName($input['name']);
        if ($name !== '') {
            $sets['name'] = $name;
        }
    }
    if (array_key_exists('is_active', $input)) {
        $sets['is_active'] = sheetsInputBool($input['is_active']) ? 1 : 0;
    }
    if ($sets !== []) {
        $changed = array_keys($sets);
        $sets['updated_at'] = sheetsUtcNow();
        $assign = [];
        $params = [':id' => $id];
        foreach ($sets as $col => $val) {
            $assign[] = "$col = :v_$col";
            $params[":v_$col"] = $val;
        }
        $db->prepare('UPDATE webhooks SET ' . implode(', ', $assign) . ' WHERE id = :id')->execute($params);
        sheetsAuditLog((int)$actor['id'], 'webhook.update', 'webhook', $id, ['changed' => $changed], null, $db);
    }
    return sheetsShapeWebhook(sheetsRequireWebhookRow($db, $id));
}

function sheetsDeleteWebhook(array $actor, int $id, ?PDO $db = null): void
{
    $db = $db ?? sheetsGetDb();
    sheetsOutboxRequireAdmin($actor);
    $row = sheetsRequireWebhookRow($db, $id);
    $db->prepare('DELETE FROM webhooks WHERE id = :id')->execute([':id' => $id]);
    sheetsAuditLog((int)$actor['id'], 'webhook.delete', 'webhook', $id, ['url' => $row['url']], null, $db);
}

// ---------------------------------------------------------------- signing + dispatch

/** Value for the X-Sheets-Signature header: "sha256=<hex>", the HMAC-SHA256 of the raw JSON body. */
function sheetsSignWebhookPayload(string $secret, string $rawBody): string
{
    return 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
}

/**
 * Default HTTP sender. Every sender: fn(string $url, list<string> $headers, string $body, int $timeout): array{status:int,error:?string}
 *
 * @codeCoverageIgnore Real network I/O; tests inject a fake sender.
 * @param list<string> $headers "Name: value" lines
 * @return array{status:int,error:?string}
 */
function sheetsDefaultHttpSender(string $url, array $headers, string $body, int $timeout = 10): array
{
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body,
        'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0,
    ]]);
    $result = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int)$m[1];
        }
    }
    if ($result === false && $status === 0) {
        return ['status' => 0, 'error' => 'Connection failed'];
    }
    return ['status' => $status, 'error' => null];
}

/** '*' matches everything; 'proposal.*' matches every proposal.x event; otherwise an exact name. */
function sheetsWebhookMatchesEvent(array $webhook, string $eventType): bool
{
    $events = json_decode((string)$webhook['events_json'], true);
    foreach (is_array($events) ? $events : ['*'] as $pattern) {
        if (!is_string($pattern)) {
            continue;
        }
        if ($pattern === '*' || $pattern === $eventType || (str_ends_with($pattern, '.*') && str_starts_with($eventType, substr($pattern, 0, -1)))) {
            return true;
        }
    }
    return false;
}

/**
 * Send one signed delivery. Records last_status_code / last_delivered_at / last_error on the webhook.
 *
 * @return array{ok:bool,status:int,error:?string}
 */
function sheetsDeliverToWebhook(PDO $db, array $webhook, array $envelope, string $eventType, callable $sender): array
{
    $body = (string)json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    $headers = [
        'Content-Type: application/json',
        'User-Agent: SanctumSheets-Webhook/' . SHEETS_APP_VERSION,
        'X-Sheets-Event: ' . $eventType,
        'X-Sheets-Timestamp: ' . time(),
        'X-Sheets-Signature: ' . sheetsSignWebhookPayload((string)$webhook['secret'], $body),
    ];
    try {
        if (!sheetsEnvBool('SHEETS_ALLOW_LOCAL_WEBHOOKS', false) && sheetsWebhookIsPrivateHost((string)parse_url((string)$webhook['url'], PHP_URL_HOST))) {
            $res = ['status' => 0, 'error' => 'Blocked: private or loopback target'];
        } else {
            $res = $sender((string)$webhook['url'], $headers, $body, 10);
        }
    } catch (Throwable $e) {
        $res = ['status' => 0, 'error' => mb_substr($e->getMessage(), 0, 200)];
    }
    $status = (int)($res['status'] ?? 0);
    $ok = $status >= 200 && $status < 300;
    $error = $ok ? null : mb_substr((string)($res['error'] ?? ('HTTP ' . $status)), 0, 300);
    $db->prepare(
        'UPDATE webhooks SET last_status_code = :s, last_error = :e, last_delivered_at = COALESCE(:t, last_delivered_at) WHERE id = :id'
    )->execute([':s' => $status, ':e' => $error, ':t' => $ok ? sheetsUtcNow() : null, ':id' => (int)$webhook['id']]);
    return ['ok' => $ok, 'status' => $status, 'error' => $error];
}

/** Seconds to wait after the $attempt-th failed attempt (30s, 60s, 120s, ... capped at 6h). */
function sheetsOutboxBackoffSeconds(int $attempt): int
{
    return min(21600, SHEETS_OUTBOX_BACKOFF_BASE_SECONDS * (2 ** max(0, $attempt - 1)));
}

/**
 * Deliver pending outbox events to every matching active webhook. Failed deliveries are retried with exponential
 * backoff and marked `failed` after SHEETS_OUTBOX_MAX_ATTEMPTS. Webhooks that already got an event are not re-sent
 * on retry. Events with no subscriber are `skipped`.
 *
 * @return array{processed:int,delivered:int,failed:int,retried:int,skipped:int}
 */
function sheetsDispatchOutbox(PDO $db, ?callable $httpSender = null, int $limit = 50): array
{
    sheetsOutboxEnsureSchema($db);
    $sender = $httpSender ?? 'sheetsDefaultHttpSender';
    $limit = max(1, min(500, $limit));
    $now = sheetsUtcNow();
    $stmt = $db->prepare(
        'SELECT e.*, d.attempts AS d_attempts, d.delivered_webhooks_json AS d_done
         FROM outbox_events e LEFT JOIN outbox_dispatch d ON d.event_id = e.id
         WHERE d.event_id IS NULL OR (d.status = \'pending\' AND d.next_attempt_at <= :now)
         ORDER BY e.id ASC LIMIT ' . $limit
    );
    $stmt->execute([':now' => $now]);
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $hooks = $db->query('SELECT * FROM webhooks WHERE is_active = 1 ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
    $summary = ['processed' => 0, 'delivered' => 0, 'failed' => 0, 'retried' => 0, 'skipped' => 0];

    foreach ($events as $ev) {
        $summary['processed']++;
        $type = (string)$ev['event_type'];
        $payload = json_decode((string)$ev['payload_json'], true);
        $envelope = [
            'id' => (int)$ev['id'], 'event' => $type, 'entity_type' => $ev['entity_type'], 'entity_id' => (int)$ev['entity_id'],
            'actor_user_id' => $ev['actor_user_id'] === null ? null : (int)$ev['actor_user_id'],
            'created_at' => $ev['created_at'], 'data' => is_array($payload) ? $payload : new stdClass(),
        ];
        $done = json_decode((string)($ev['d_done'] ?? '[]'), true);
        $done = is_array($done) ? array_map('intval', $done) : [];
        $targets = array_values(array_filter($hooks, static fn(array $h): bool => sheetsWebhookMatchesEvent($h, $type)));
        $attempts = (int)($ev['d_attempts'] ?? 0) + 1;
        $lastError = null;
        $allOk = true;
        foreach ($targets as $h) {
            if (in_array((int)$h['id'], $done, true)) {
                continue;
            }
            $r = sheetsDeliverToWebhook($db, $h, $envelope, $type, $sender);
            if ($r['ok']) {
                $done[] = (int)$h['id'];
            } else {
                $allOk = false;
                $lastError = '#' . $h['id'] . ': ' . $r['error'];
            }
        }
        $next = null;
        if ($targets === []) {
            $status = 'skipped';
            $summary['skipped']++;
        } elseif ($allOk) {
            $status = 'delivered';
            $summary['delivered']++;
        } elseif ($attempts >= SHEETS_OUTBOX_MAX_ATTEMPTS) {
            $status = 'failed';
            $summary['failed']++;
        } else {
            $status = 'pending';
            $next = sheetsUtcPlus(sheetsOutboxBackoffSeconds($attempts));
            $summary['retried']++;
        }
        $db->prepare(
            'INSERT INTO outbox_dispatch (event_id, status, attempts, next_attempt_at, delivered_webhooks_json, last_error, updated_at)
             VALUES (:id, :s, :a, :n, :d, :e, :t)
             ON CONFLICT(event_id) DO UPDATE SET status = :s, attempts = :a, next_attempt_at = :n,
                delivered_webhooks_json = :d, last_error = :e, updated_at = :t'
        )->execute([':id' => (int)$ev['id'], ':s' => $status, ':a' => $attempts, ':n' => $next, ':d' => json_encode($done), ':e' => $lastError, ':t' => $now]);
    }
    return $summary;
}
