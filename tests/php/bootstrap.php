<?php
require_once __DIR__ . '/../../vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'SanctumSheets\\Tests\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
}, true, true);

// Isolated DB for in-process tests (set before config.php defines the constant).
$dir = sys_get_temp_dir() . '/sanctum-sheets-tests-' . getmypid();
putenv('SHEETS_DB_PATH=' . $dir . '/sheets.db');
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});
