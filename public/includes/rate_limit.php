<?php
// Sanctum Sheets - SQLite sliding-window rate limiter (ported from Sanctum Docs). Table `rate_limits` holds one row
// per accepted hit and is created lazily (CREATE ... IF NOT EXISTS) on first use, so no migration is needed.
// Denied hits are never recorded. Per-user hourly buckets: share 60 · export 30 · import 20 · preview 60.
// Public per-IP per-minute bucket: share_html 120 (/share.php page, CSV download and 404s alike).
// Caps are overridable by $GLOBALS['__sheets_rate_limits'][$name] (test hook) or env SHEETS_RATE_LIMIT_<NAME>.

require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/database.php';

const SHEETS_RATE_LIMIT_DEFAULTS = ['share' => 60, 'export' => 30, 'import' => 20, 'preview' => 60, 'share_html' => 120];

/** 429 rate_limit.exceeded carrying Retry-After. */
class SheetsRateLimitExceededException extends SheetsRateLimitedException
{
    public function __construct(public int $retryAfter, public int $resetAt)
    {
        parent::__construct('Too many requests. Please try again later.', 'rate_limit.exceeded', ['retry_after' => $retryAfter, 'reset_at' => $resetAt]);
    }
}

function sheetsEnsureRateLimitTable(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS rate_limits (
        id INTEGER PRIMARY KEY AUTOINCREMENT, bucket_key TEXT NOT NULL, hit_at INTEGER NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_rate_limits_bucket_hit ON rate_limits(bucket_key, hit_at)');
}

/** Per-hour cap for a named bucket: globals hook, else env SHEETS_RATE_LIMIT_<NAME>, else $default (min 1). */
function sheetsRateLimitMax(string $name, ?int $default = null): int
{
    $g = $GLOBALS['__sheets_rate_limits'][$name] ?? null;
    if (is_int($g) && $g >= 1) {
        return $g;
    }
    $default ??= SHEETS_RATE_LIMIT_DEFAULTS[$name] ?? 60;
    return max(1, sheetsEnvInt('SHEETS_RATE_LIMIT_' . strtoupper($name), $default));
}

/**
 * Consume one hit from $bucketKey if fewer than $maxHits were accepted in the last $windowSeconds.
 *
 * @return array{allowed:bool,limit:int,remaining:int,retry_after:int,reset_at:int}
 */
function sheetsCheckRateLimit(PDO $db, string $bucketKey, int $maxHits, int $windowSeconds, ?int $nowTs = null): array
{
    if ($bucketKey === '' || $maxHits < 1 || $windowSeconds < 1) {
        throw new InvalidArgumentException('Invalid rate limit parameters.');
    }
    sheetsEnsureRateLimitTable($db);
    $now = $nowTs ?? time();
    [$allowed, $count, $oldest] = sheetsTransaction($db, static function () use ($db, $bucketKey, $maxHits, $windowSeconds, $now): array {
        $db->prepare('DELETE FROM rate_limits WHERE bucket_key = :k AND hit_at <= :cut')
            ->execute([':k' => $bucketKey, ':cut' => $now - $windowSeconds]);
        $db->prepare('DELETE FROM rate_limits WHERE hit_at <= :cut')->execute([':cut' => $now - 86400]);
        $stmt = $db->prepare('SELECT COUNT(*), MIN(hit_at) FROM rate_limits WHERE bucket_key = :k');
        $stmt->execute([':k' => $bucketKey]);
        [$count, $oldest] = $stmt->fetch(PDO::FETCH_NUM);
        $count = (int)$count;
        $allowed = $count < $maxHits;
        if ($allowed) {
            $db->prepare('INSERT INTO rate_limits (bucket_key, hit_at) VALUES (:k, :t)')->execute([':k' => $bucketKey, ':t' => $now]);
            $oldest = $oldest === null ? $now : (int)$oldest;
            $count++;
        }
        return [$allowed, $count, (int)$oldest];
    });
    $resetAt = $oldest + $windowSeconds;
    return [
        'allowed' => $allowed,
        'limit' => $maxHits,
        'remaining' => max(0, $maxHits - $count),
        'retry_after' => $allowed ? 0 : max(1, $resetAt - $now),
        'reset_at' => $resetAt,
    ];
}

/** Like sheetsCheckRateLimit() but throws SheetsRateLimitExceededException (429 + Retry-After) when denied. */
function sheetsRequireRateLimit(PDO $db, string $bucketKey, int $maxHits, int $windowSeconds, ?int $nowTs = null): array
{
    $r = sheetsCheckRateLimit($db, $bucketKey, $maxHits, $windowSeconds, $nowTs);
    if (!$r['allowed']) {
        throw new SheetsRateLimitExceededException($r['retry_after'], $r['reset_at']);
    }
    return $r;
}

/** Hourly per-user bucket, e.g. sheetsRequireUserHourlyLimit($db, 'export', $uid). */
function sheetsRequireUserHourlyLimit(PDO $db, string $name, int $userId, ?int $default = null, ?int $nowTs = null): array
{
    return sheetsRequireRateLimit($db, $name . ':' . $userId, sheetsRateLimitMax($name, $default), 3600, $nowTs);
}

/** Per-minute bucket keyed by client IP, e.g. sheetsRequireIpMinuteLimit($db, 'share_html', $ip). */
function sheetsRequireIpMinuteLimit(PDO $db, string $name, string $ip, ?int $default = null, ?int $nowTs = null): array
{
    return sheetsRequireRateLimit($db, $name . ':' . ($ip !== '' ? $ip : 'unknown'), sheetsRateLimitMax($name, $default), 60, $nowTs);
}

/** sheetsApiHandleException() plus the Retry-After header on 429 rate_limit.exceeded. */
function sheetsApiHandleExceptionRl(Throwable $e): void
{
    if ($e instanceof SheetsRateLimitExceededException) {
        sheetsJsonResponse([
            'success' => false,
            'error' => $e->getMessage(),
            'error_object' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details],
        ], 429, ['Retry-After' => (string)$e->retryAfter]);
    }
    sheetsApiHandleException($e);
}
