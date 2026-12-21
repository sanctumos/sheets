<?php
// Sanctum Sheets - domain exceptions, the shared API exception mapper, and small input helpers.

require_once __DIR__ . '/api_auth.php';

class SheetsDomainException extends RuntimeException
{
    public function __construct(string $message, public string $errorCode = 'request.invalid', public array $details = [])
    {
        parent::__construct($message);
    }
}

/** 400 (or $status for the few validation failures that have a dedicated HTTP code, e.g. 413). */
class SheetsValidationException extends SheetsDomainException
{
    public function __construct(string $message, string $errorCode = 'validation.invalid', array $details = [], public int $status = 400)
    {
        parent::__construct($message, $errorCode, $details);
    }
}

class SheetsNotFoundException extends SheetsDomainException
{
    public function __construct(string $message, string $errorCode = 'not_found')
    {
        parent::__construct($message, $errorCode);
    }
}

class SheetsForbiddenException extends SheetsDomainException
{
    public function __construct(string $message, string $errorCode = 'auth.forbidden')
    {
        parent::__construct($message, $errorCode);
    }
}

/** 409. $extra is merged into the JSON envelope (e.g. the live row or workbook snapshot). */
class SheetsConflictException extends SheetsDomainException
{
    public function __construct(string $message, string $errorCode = 'conflict', public array $extra = [], array $details = [])
    {
        parent::__construct($message, $errorCode, $details);
    }
}

/** 429 (e.g. proposal.rate_limited). */
class SheetsRateLimitedException extends SheetsDomainException
{
    public function __construct(string $message, string $errorCode = 'proposal.rate_limited', array $details = [])
    {
        parent::__construct($message, $errorCode, $details);
    }
}

/** Shared API catch block: domain exceptions map to the standard envelope; SheetsApiResponse passes through. */
function sheetsApiHandleException(Throwable $e): void
{
    if ($e instanceof SheetsApiResponse) {
        throw $e;
    }
    if ($e instanceof SheetsRateLimitedException) {
        sheetsApiError($e->errorCode, $e->getMessage(), 429, $e->details);
    }
    if ($e instanceof SheetsConflictException) {
        sheetsApiError($e->errorCode, $e->getMessage(), 409, $e->details, $e->extra);
    }
    if ($e instanceof SheetsNotFoundException) {
        sheetsApiError($e->errorCode, $e->getMessage(), 404);
    }
    if ($e instanceof SheetsForbiddenException) {
        sheetsApiError($e->errorCode, $e->getMessage(), 403);
    }
    if ($e instanceof SheetsValidationException) {
        sheetsApiError($e->errorCode, $e->getMessage(), $e->status, $e->details);
    }
    if ($e instanceof PDOException && str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
        // A concurrent writer won a slug race between our check and the insert.
        sheetsApiError('conflict.duplicate', 'That value is already in use.', 409);
    }
    sheetsApiError('server.error', 'Internal server error.', 500);
}

/** Positive integer from request input or query string (first key present wins); 400 when missing. */
function sheetsApiId(array $in, string ...$keys): int
{
    foreach ($keys as $key) {
        $v = $in[$key] ?? $_GET[$key] ?? null;
        if ($v !== null && $v !== '') {
            if (!is_numeric($v) || (int)$v < 1 || (string)(int)$v !== trim((string)$v)) {
                break;
            }
            return (int)$v;
        }
    }
    throw new SheetsValidationException($keys[0] . ' is required.', 'validation.missing_' . $keys[0]);
}

/** Boolean flag from JSON (true/false) or form/query ('1', 'true', 'yes', 'on'). */
function sheetsInputBool(mixed $v): bool
{
    return is_bool($v) ? $v : filter_var($v, FILTER_VALIDATE_BOOLEAN);
}

/** Required `expected_version` (non-negative integer); 400 validation.missing_expected_version otherwise. */
function sheetsExpectedVersion(array $data): int
{
    $v = $data['expected_version'] ?? null;
    if (is_int($v) && $v >= 0) {
        return $v;
    }
    if (is_string($v) && preg_match('/^\d{1,18}$/', trim($v)) === 1) {
        return (int)trim($v);
    }
    throw new SheetsValidationException('expected_version is required.', 'validation.missing_expected_version');
}

/** Lowercase kebab slug from free text; $fallback when nothing usable remains. */
function sheetsSlugify(string $text, string $fallback = 'untitled'): string
{
    $s = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $text), '-'));
    $s = trim(substr($s, 0, 80), '-');
    return $s === '' ? $fallback : $s;
}

function sheetsValidateSlug(mixed $slug): string
{
    $slug = strtolower(trim(is_scalar($slug) ? (string)$slug : ''));
    if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1 || strlen($slug) > 80) {
        throw new SheetsValidationException('Slug must be lowercase letters, digits and single hyphens (max 80).', 'validation.invalid_slug');
    }
    return $slug;
}

/** First free slug: $base, then $base-2, $base-3 ... ($taken says whether a candidate is in use). */
function sheetsUniqueSlug(string $base, callable $taken): string
{
    $slug = $base;
    for ($n = 2; $taken($slug); $n++) {
        $suffix = '-' . $n;
        $slug = rtrim(substr($base, 0, 80 - strlen($suffix)), '-') . $suffix;
    }
    return $slug;
}

function sheetsUtcPlus(int $seconds): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify("+$seconds seconds")->format('Y-m-d\TH:i:s\Z');
}

/**
 * Run $fn in a write transaction unless one is already open (then the caller owns commit/rollback).
 * Uses BEGIN IMMEDIATE so the write lock is taken up front: concurrent writers wait on busy_timeout instead of
 * failing a read-to-write upgrade under WAL. PDO does not track raw BEGIN, so nesting is tracked here.
 */
function sheetsTransaction(PDO $db, callable $fn): mixed
{
    static $open = null;
    $open ??= new WeakMap();
    if ($db->inTransaction() || isset($open[$db])) {
        return $fn();
    }
    $db->exec('BEGIN IMMEDIATE');
    $open[$db] = true;
    try {
        $result = $fn();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    } finally {
        unset($open[$db]);
    }
}
