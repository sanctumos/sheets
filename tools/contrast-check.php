<?php
// Sanctum Sheets - WCAG 2.x contrast audit (VISUAL-SPEC §16.5–16.6). PHP CLI only, no Node.
//
// Parses the four skin stylesheets (public/assets/skins/*.css, --sheet-*) and public/assets/share.css (--share-*),
// recomputes every §16.5–16.6 row with the same function the share-accent guard uses, prints a table and exits:
//   0  every row meets its target (text >= 4.5:1, UI >= 3:1)
//   1  at least one row is below target (or a skin's tokens could not be read)
//   2  usage error
//
// Usage: php tools/contrast-check.php [--skins-dir=DIR] [--share-css=FILE] [--quiet]

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(2);
}

require_once __DIR__ . '/../public/includes/skin.php';

$opts = getopt('', ['skins-dir:', 'share-css:', 'quiet', 'help']);
if ($opts === false || isset($opts['help'])) {
    fwrite(STDOUT, "Usage: php tools/contrast-check.php [--skins-dir=DIR] [--share-css=FILE] [--quiet]\n");
    exit(isset($opts['help']) ? 0 : 2);
}
$skinDir = isset($opts['skins-dir']) ? (string)$opts['skins-dir'] : null;
$shareCss = isset($opts['share-css']) ? (string)$opts['share-css'] : null;
if ($skinDir !== null && !is_dir($skinDir)) {
    fwrite(STDERR, "No such skins dir: $skinDir\n");
    exit(2);
}
if ($shareCss !== null && !is_file($shareCss)) {
    fwrite(STDERR, "No such share stylesheet: $shareCss\n");
    exit(2);
}
$quiet = isset($opts['quiet']);

$audit = sheetsContrastAudit($skinDir, $shareCss);
$total = 0;
$failed = 0;
$minimum = ['text' => [INF, ''], 'ui' => [INF, '']];
foreach ($audit as $skin => $rows) {
    if (!$quiet) {
        fwrite(STDOUT, "\n== $skin\n");
    }
    foreach ($rows as $r) {
        $total++;
        if (!$r['ok']) {
            $failed++;
        }
        if (isset($minimum[$r['kind']]) && $r['ratio'] < $minimum[$r['kind']][0]) {
            $minimum[$r['kind']] = [$r['ratio'], "$skin: {$r['pair']}"];
        }
        if (!$quiet || !$r['ok']) {
            fwrite(STDOUT, sprintf(
                "  %-4s %-36s %7s / %-7s %6.2f:1  (min %.1f)%s\n",
                $r['ok'] ? 'ok' : 'FAIL',
                $r['pair'],
                $r['fg'],
                $r['bg'],
                $r['ratio'],
                $r['min'],
                $quiet ? "  [$skin]" : ''
            ));
        }
    }
}

fwrite(STDOUT, sprintf(
    "\n%d rows, %d below target. Lowest text %.2f:1 (%s); lowest UI %.2f:1 (%s).\n",
    $total,
    $failed,
    is_finite($minimum['text'][0]) ? $minimum['text'][0] : 0,
    $minimum['text'][1],
    is_finite($minimum['ui'][0]) ? $minimum['ui'][0] : 0,
    $minimum['ui'][1]
));
fwrite(STDOUT, $failed === 0 ? "PASS\n" : "FAIL\n");
exit($failed === 0 ? 0 : 1);
