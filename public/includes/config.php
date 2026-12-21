<?php
// Sanctum Sheets - configuration and environment helpers.

/** Read an env var; returns $default when unset or empty. */
function sheetsEnv(string $name, ?string $default = null): ?string
{
    $v = getenv($name);
    return ($v === false || $v === '') ? $default : $v;
}

function sheetsEnvBool(string $name, bool $default = false): bool
{
    $v = sheetsEnv($name);
    if ($v === null) {
        return $default;
    }
    return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
}

function sheetsEnvInt(string $name, int $default): int
{
    $v = sheetsEnv($name);
    return ($v !== null && preg_match('/^\d+$/', $v) === 1) ? (int)$v : $default;
}

if (!defined('SHEETS_APP_VERSION')) {
    define('SHEETS_APP_VERSION', '0.1.0');
}
if (!defined('SHEETS_ROOT')) {
    define('SHEETS_ROOT', dirname(__DIR__, 2));
}
if (!defined('SHEETS_DB_PATH')) {
    define('SHEETS_DB_PATH', sheetsEnv('SHEETS_DB_PATH', SHEETS_ROOT . '/db/sheets.db'));
}
if (!defined('SHEETS_COMPANION_ENABLED')) {
    define('SHEETS_COMPANION_ENABLED', sheetsEnvBool('SHEETS_COMPANION_ENABLED', false));
}
if (!defined('SHEETS_COMPANION_NAME')) {
    define('SHEETS_COMPANION_NAME', sheetsEnv('SHEETS_COMPANION_NAME', 'Companion'));
}
// P5-4 pull bridge: the companion agent's dedicated poll key (empty = the poll path stays closed) and the bridge's
// own SQLite file, separate from the Sheets DB.
if (!defined('SHEETS_COMPANION_POLL_KEY')) {
    define('SHEETS_COMPANION_POLL_KEY', sheetsEnv('SHEETS_COMPANION_POLL_KEY', '') ?? '');
}
if (!defined('SHEETS_COMPANION_DB_PATH')) {
    define('SHEETS_COMPANION_DB_PATH', sheetsEnv('SHEETS_COMPANION_DB_PATH', SHEETS_ROOT . '/db/companion_bridge.db'));
}
if (!defined('SHEETS_MIGRATIONS_DIR')) {
    define('SHEETS_MIGRATIONS_DIR', SHEETS_ROOT . '/tools/migrations');
}
if (!defined('SHEETS_SESSION_NAME')) {
    define('SHEETS_SESSION_NAME', sheetsEnv('SHEETS_SESSION_NAME', 'sanctum_sheets_session'));
}
