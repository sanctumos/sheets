<?php
// Sanctum Sheets - idempotent initial admin bootstrap (CLI only).
// Usage: php tools/bootstrap-admin.php --username=U --email=E --password=P | --pass-file=/path
// Env fallbacks: SHEETS_ADMIN_USERNAME, SHEETS_ADMIN_EMAIL, SHEETS_ADMIN_PASSWORD

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../public/includes/database.php';

$opts = getopt('', ['username:', 'email:', 'password:', 'pass-file:']);

$username = $opts['username'] ?? sheetsEnv('SHEETS_ADMIN_USERNAME');
$email = $opts['email'] ?? sheetsEnv('SHEETS_ADMIN_EMAIL');
$password = $opts['password'] ?? null;
if ($password === null && isset($opts['pass-file'])) {
    $content = is_file($opts['pass-file']) ? file_get_contents($opts['pass-file']) : false;
    if ($content === false) {
        fwrite(STDERR, "Cannot read pass file\n");
        exit(1);
    }
    $password = rtrim($content, "\r\n");
}
$password = $password ?? sheetsEnv('SHEETS_ADMIN_PASSWORD');

if (!$username || !$email || !$password) {
    fwrite(STDERR, "Missing required credentials: --username, --email, --password (or env / --pass-file)\n");
    exit(1);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Invalid email\n");
    exit(1);
}

$db = sheetsGetDb();
$now = sheetsUtcNow();
$hash = password_hash($password, PASSWORD_DEFAULT);

$db->beginTransaction();
try {
    $stmt = $db->prepare('SELECT id FROM users WHERE username = :u OR email = :e ORDER BY (username = :u) DESC LIMIT 1');
    $stmt->execute([':u' => $username, ':e' => $email]);
    $uid = $stmt->fetchColumn();
    if ($uid === false) {
        $db->prepare(
            "INSERT INTO users (username, email, display_name, password_hash, role, account_type, status, created_at, updated_at)
             VALUES (:u, :e, :u, :h, 'admin', 'human', 'active', :t, :t)"
        )->execute([':u' => $username, ':e' => $email, ':h' => $hash, ':t' => $now]);
        $uid = (int)$db->lastInsertId();
        $action = 'created';
    } else {
        $uid = (int)$uid;
        $db->prepare(
            "UPDATE users SET username = :u, email = :e, password_hash = :h, role = 'admin', account_type = 'human',
             status = 'active', updated_at = :t WHERE id = :id"
        )->execute([':u' => $username, ':e' => $email, ':h' => $hash, ':t' => $now, ':id' => $uid]);
        $action = 'updated';
    }

    $defaults = [
        'default_skin_slug' => 'hey',
        'companion_name' => SHEETS_COMPANION_NAME,
    ];
    foreach ($defaults as $k => $v) {
        $db->prepare('INSERT OR IGNORE INTO app_settings (key, value, updated_at) VALUES (:k, :v, :t)')
            ->execute([':k' => $k, ':v' => $v, ':t' => $now]);
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, 'Bootstrap failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "Admin user {$action}: {$username} (id {$uid})\n";
exit(0);
