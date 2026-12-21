<?php
// Sanctum Sheets - SQLite connection, migrations, settings.

require_once __DIR__ . '/config.php';

/** Open a configured PDO SQLite connection (WAL, FKs on, busy timeout) and run migrations. */
function sheetsOpenDb(string $path): PDO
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
    sheetsRunMigrations($db);
    return $db;
}

function sheetsGetDb(): PDO
{
    if (isset($GLOBALS['__sheets_db']) && $GLOBALS['__sheets_db'] instanceof PDO) {
        return $GLOBALS['__sheets_db'];
    }
    return $GLOBALS['__sheets_db'] = sheetsOpenDb(SHEETS_DB_PATH);
}

function sheetsResetDb(): void
{
    unset($GLOBALS['__sheets_db']);
}

/** Apply every tools/migrations/*.sql in name order. Migrations are idempotent. */
function sheetsRunMigrations(PDO $pdo): void
{
    $files = glob(SHEETS_MIGRATIONS_DIR . '/*.sql') ?: [];
    sort($files);
    if ($files === []) {
        throw new RuntimeException('No migration files found in ' . SHEETS_MIGRATIONS_DIR);
    }
    foreach ($files as $file) {
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException('Cannot read migration: ' . $file);
        }
        $pdo->exec($sql);
    }
}

function sheetsUtcNow(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
}

function sheetsGetSetting(string $key, ?string $default = null, ?PDO $db = null): ?string
{
    $db = $db ?? sheetsGetDb();
    $stmt = $db->prepare('SELECT value FROM app_settings WHERE key = :k');
    $stmt->execute([':k' => $key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false || $row['value'] === null) {
        return $default;
    }
    return (string)$row['value'];
}

function sheetsSetSetting(string $key, ?string $value, ?PDO $db = null): void
{
    $db = $db ?? sheetsGetDb();
    $stmt = $db->prepare(
        'INSERT INTO app_settings (key, value, updated_at) VALUES (:k, :v, :t)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at'
    );
    $stmt->execute([':k' => $key, ':v' => $value, ':t' => sheetsUtcNow()]);
}
