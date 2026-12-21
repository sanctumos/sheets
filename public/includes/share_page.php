<?php
// Sanctum Sheets - the public, neutral, read-only share page (/share.php). Contract: docs/VISUAL-SPEC.md §13.2, L11.
//
//   GET /share.php?token=<token>[&t=<table_slug>]               the current version of one table, rendered
//   GET /share.php?token=<token>[&t=<table_slug>]&format=csv    that table as CSV (same bytes as admin Export CSV)
//
// Unknown, malformed, expired, turned-off and trashed tokens all get the same 404 (status, headers and body).
// A missing or unknown `t` uses the first table (sort_order). The page never carries the admin skin, row ids,
// versions, authors, lease state, proposals, history, formulas or formula error messages.
//
// Built as a pure request -> response function (sheetsShareHandleRequest) so every branch is unit-testable;
// public/share.php only emits the result.

require_once __DIR__ . '/sharing.php';
require_once __DIR__ . '/tables.php';
require_once __DIR__ . '/query.php';
require_once __DIR__ . '/formula.php';
require_once __DIR__ . '/csv.php';
require_once __DIR__ . '/rate_limit.php';

const SHEETS_SHARE_DEFAULT_ACCENT = '#0047ff';
const SHEETS_SHARE_UNAVAILABLE = "This link isn't available. It may have expired or been turned off.";
const SHEETS_SHARE_ROW_CAP = 1000;
const SHEETS_SHARE_ASSET_VERSION = '1';
const SHEETS_SHARE_FOOTER_LABELS = ['sum' => 'Sum', 'count' => 'Count', 'average' => 'Average', 'min' => 'Min', 'max' => 'Max'];

/** app_settings.share_accent when it is #rrggbb (lower-cased), else #0047ff. P5 owns the Settings save guard. */
function sheetsShareAccent(?PDO $db = null): string
{
    try {
        $v = strtolower(trim((string)sheetsGetSetting('share_accent', null, $db)));
    } catch (Throwable) {
        return SHEETS_SHARE_DEFAULT_ACCENT;
    }
    return preg_match('/^#[0-9a-f]{6}$/', $v) === 1 ? $v : SHEETS_SHARE_DEFAULT_ACCENT;
}

/**
 * Headers on every /share.php response (HTML, CSV and errors). They replace the default
 * Referrer-Policy: same-origin of security_headers.php.
 *
 * @return array<string,string>
 */
function sheetsShareBaseHeaders(): array
{
    return [
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        // Same-origin only. The accent on <html style> needs inline styles; inline scripts are never allowed.
        'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
            . "img-src 'self' data:; connect-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
    ];
}

function sheetsShareEsc(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** ISO YYYY-MM-DD from a stored UTC timestamp (§5.16: dates are ISO everywhere); '' when unparsable. */
function sheetsShareIsoDate(?string $utc): string
{
    if ($utc === null || trim($utc) === '') {
        return '';
    }
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->format('Y-m-d');
    } catch (Throwable) {
        return '';
    }
}

/** Relative share URL for one table (never a row id). */
function sheetsShareHref(string $token, ?string $tableSlug = null, ?string $format = null): string
{
    $q = ['token' => $token];
    if ($tableSlug !== null) {
        $q['t'] = $tableSlug;
    }
    if ($format !== null) {
        $q['format'] = $format;
    }
    return 'share.php?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
}

/**
 * The neutral page shell: vendored Bootstrap CSS + share.css, share.js only on table pages. Never data-skin-comp.
 */
function sheetsShareShell(string $accent, string $title, string $main, bool $withScript = false): string
{
    $v = SHEETS_SHARE_ASSET_VERSION;
    return "<!doctype html>\n"
        . '<html lang="en" data-bs-theme="light" style="--share-accent:' . sheetsShareEsc($accent) . '">' . "\n"
        . "<head>\n"
        . '<meta charset="utf-8">' . "\n"
        . '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
        . '<meta name="robots" content="noindex">' . "\n"
        . '<meta name="referrer" content="no-referrer">' . "\n"
        . '<link rel="icon" href="data:,">' . "\n"
        . '<title>' . sheetsShareEsc($title) . "</title>\n"
        . '<link rel="stylesheet" href="assets/vendor/bootstrap/5.3.3/bootstrap.min.css">' . "\n"
        . '<link rel="stylesheet" href="assets/share.css?v=' . $v . '">' . "\n"
        . ($withScript ? '<script src="assets/js/share.js?v=' . $v . '" defer></script>' . "\n" : '')
        . "</head>\n"
        . '<body class="share-page">' . "\n"
        . '<main class="share-shell">' . "\n" . $main . "\n</main>\n"
        . "</body>\n</html>\n";
}

/** Message card (404 / 405 / 429 / 503): no skin, no detail. */
function sheetsShareMessageHtml(string $accent, string $heading, string $message): string
{
    return sheetsShareShell($accent, $heading, '<article class="share-card share-card--message">' . "\n"
        . '<h1 class="share-title">' . sheetsShareEsc($heading) . "</h1>\n"
        . '<p class="share-message">' . htmlspecialchars($message, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</p>\n</article>");
}

/** The single 404 body for every unavailable token. */
function sheetsShareUnavailableHtml(string $accent): string
{
    return sheetsShareMessageHtml($accent, 'Link unavailable', SHEETS_SHARE_UNAVAILABLE);
}

/** Number of fractional digits in a stored decimal string (the precision the client keeps). */
function sheetsShareDecimals(string $v): int
{
    $dot = strpos($v, '.');
    return $dot === false ? 0 : strlen($v) - $dot - 1;
}

/** Inner HTML of one number value: the stored string, tagged for client-side locale grouping. */
function sheetsShareNumberHtml(string $v): string
{
    $v = trim($v);
    if (!sheetsQueryIsNumber($v)) {
        return sheetsShareEsc($v);
    }
    return '<span class="share-num" data-share-num="' . sheetsShareEsc($v) . '">' . sheetsShareEsc($v) . '</span>';
}

/**
 * One cell as HTML (§5.16, §13.2). Formula columns are already stored values (errors stored empty).
 *
 * @param array<string,int> $slots single_select label => slot
 * @return array{html:string, sort:string, class:string}
 */
function sheetsShareCell(array $column, string $v, array $slots): array
{
    $type = (string)$column['col_type'];
    if ($type === 'checkbox') {
        $on = $v === '1';
        return [
            'html' => $on ? '<span aria-hidden="true">✓</span><span class="visually-hidden">Yes</span>' : '<span class="visually-hidden">No</span>',
            'sort' => $on ? '1' : '0',
            'class' => 'share-cell-check',
        ];
    }
    if ($v === '') {
        return ['html' => '', 'sort' => '', 'class' => $type === 'number' ? 'share-cell-num' : ''];
    }
    return match ($type) {
        'number' => ['html' => sheetsShareNumberHtml($v), 'sort' => trim($v), 'class' => 'share-cell-num'],
        'single_select' => [
            'html' => '<span class="share-chip' . (isset($slots[$v]) ? ' share-chip--' . $slots[$v] : '') . '">' . sheetsShareEsc($v) . '</span>',
            'sort' => $v,
            'class' => '',
        ],
        'date' => ['html' => sheetsShareEsc($v), 'sort' => $v, 'class' => 'share-cell-date'],
        default => ['html' => sheetsShareEsc($v), 'sort' => $v, 'class' => 'share-cell-text'],
    };
}

/** Footer cell for one column (§6.7 values; no personal filter, no error markers on the public page). */
function sheetsShareFooterCell(array $column, ?array $footer): string
{
    if ($footer === null) {
        return '<td></td>';
    }
    $agg = (string)$footer['aggregate'];
    $label = $column['col_type'] === 'checkbox' && $agg === 'count' ? 'Checked' : SHEETS_SHARE_FOOTER_LABELS[$agg];
    $value = $footer['value'];
    $valueHtml = match (true) {
        $value === null => '',
        $agg === 'count' => sheetsShareNumberHtml((string)$value),
        $column['col_type'] === 'number' => sheetsShareNumberHtml((string)$value),
        default => sheetsShareEsc((string)$value),
    };
    return '<td class="share-foot-cell' . ($column['col_type'] === 'number' ? ' share-cell-num' : '') . '">'
        . '<span class="share-foot-label">' . $label . '</span> <span class="share-foot-value">' . $valueHtml . '</span></td>';
}

/**
 * The read-only table: muted row numbers, every column in table order, at most 1,000 rows in stored order, sort
 * buttons on each header, and a footer row when any column has an aggregate.
 */
function sheetsShareTableHtml(PDO $db, array $table, string $csvHref): string
{
    $columns = sheetsListColumns((int)$table['id'], $db);
    $q = sheetsQueryRows((int)$table['id'], ['limit' => SHEETS_SHARE_ROW_CAP], $db);
    $rows = $q['rows'];
    $total = (int)$q['total'];

    $out = '';
    if ($total > count($rows)) {
        $out .= '<p class="share-cap">Showing ' . number_format(count($rows)) . ' of ' . number_format($total) . ' rows · '
            . '<a href="' . sheetsShareEsc($csvHref) . '" download>Download CSV</a></p>' . "\n";
    }
    if ($columns === []) {
        return $out . '<p class="share-empty">This table has no columns yet.</p>';
    }

    $head = '<th scope="col" class="share-rownum"><span class="visually-hidden">Row</span></th>';
    foreach ($columns as $i => $c) {
        $head .= '<th scope="col" data-share-type="' . sheetsShareEsc((string)$c['col_type']) . '"'
            . ($c['col_type'] === 'number' ? ' class="share-cell-num"' : '') . '>'
            . '<button type="button" class="share-sort" data-share-col="' . $i . '">'
            . '<span class="share-sort-label">' . sheetsShareEsc((string)$c['name']) . '</span>'
            . '<span class="share-sort-icon" aria-hidden="true"></span></button></th>';
    }

    $slotsByCol = [];
    foreach ($columns as $c) {
        $slots = [];
        if ($c['col_type'] === 'single_select') {
            foreach ($c['options'] as $o) {
                if (is_array($o) && isset($o['label'], $o['slot']) && (int)$o['slot'] >= 1 && (int)$o['slot'] <= 6) {
                    $slots[(string)$o['label']] = (int)$o['slot'];
                }
            }
        }
        $slotsByCol[$c['id']] = $slots;
    }

    $body = '';
    foreach ($rows as $n => $r) {
        $tr = '<tr data-share-i="' . $n . '"><td class="share-rownum">' . ($n + 1) . '</td>';
        foreach ($columns as $c) {
            $cell = sheetsShareCell($c, (string)($r['cells'][$c['id']] ?? ''), $slotsByCol[$c['id']]);
            $tr .= '<td' . ($cell['class'] !== '' ? ' class="' . $cell['class'] . '"' : '')
                . ' data-share-sort="' . sheetsShareEsc($cell['sort']) . '">' . $cell['html'] . '</td>';
        }
        $body .= $tr . "</tr>\n";
    }

    $foot = '';
    $footers = array_column(sheetsTableFooter((int)$table['id'], [], $db)['footers'], null, 'column_id');
    if ($footers !== []) {
        $foot = '<tfoot><tr><td class="share-rownum"></td>';
        foreach ($columns as $c) {
            $foot .= sheetsShareFooterCell($c, $footers[$c['id']] ?? null);
        }
        $foot .= "</tr></tfoot>\n";
    }

    return $out . '<div class="share-table-scroll" tabindex="0" role="region" aria-label="' . sheetsShareEsc((string)$table['name']) . '">' . "\n"
        . '<table class="share-table">' . "\n"
        . '<thead><tr>' . $head . "</tr></thead>\n"
        . "<tbody>\n" . $body . "</tbody>\n"
        . $foot
        . "</table>\n</div>";
}

/**
 * The rendered page for a live share: title, Updated, table tabs (links), the active table, footer.
 *
 * @param list<array<string,mixed>> $tables
 */
function sheetsSharePageHtml(PDO $db, array $wb, array $tables, ?array $active, string $token, string $requestedSlug, string $accent): string
{
    $title = trim((string)$wb['title']) !== '' ? (string)$wb['title'] : 'Untitled';
    $updated = sheetsShareIsoDate($wb['updated_at'] ?? null);

    $tabs = '';
    if ($tables !== []) {
        $tabs = '<div class="share-tabs">';
        foreach ($tables as $t) {
            $isActive = $active !== null && $t['id'] === $active['id'];
            $tabs .= '<a class="share-tab' . ($isActive ? ' is-active' : '') . '" href="' . sheetsShareEsc(sheetsShareHref($token, (string)$t['slug'])) . '"'
                . ($isActive ? ' aria-current="page"' : '') . '>' . sheetsShareEsc((string)$t['name']) . '</a>';
        }
        $tabs .= "</div>\n";
    }

    $main = '';
    $footer = '';
    $canonical = '';
    if ($active !== null) {
        $csvHref = sheetsShareHref($token, (string)$active['slug'], 'csv');
        $main = sheetsShareTableHtml($db, $active, $csvHref);
        $footer = '<footer class="share-footer">'
            . '<a class="share-download" href="' . sheetsShareEsc($csvHref) . '" download>Download CSV</a>'
            . '<span class="share-credit">Shared with Sanctum Sheets</span>'
            . "</footer>\n";
        if ($requestedSlug !== (string)$active['slug']) {
            $canonical = ' data-share-canonical="' . sheetsShareEsc(sheetsShareHref($token, (string)$active['slug'])) . '"';
        }
    } else {
        $main = '<p class="share-empty">This workbook has no tables yet.</p>';
        $footer = '<footer class="share-footer"><span class="share-credit">Shared with Sanctum Sheets</span></footer>' . "\n";
    }

    $article = '<article class="share-card"' . $canonical . '>' . "\n"
        . '<header class="share-header">' . "\n"
        . '<h1 class="share-title">' . sheetsShareEsc($title) . "</h1>\n"
        . ($updated !== '' ? '<p class="share-updated">Updated <time datetime="' . sheetsShareEsc((string)$wb['updated_at']) . '">' . sheetsShareEsc($updated) . "</time></p>\n" : '')
        . "</header>\n"
        . $tabs
        . $main . "\n"
        . $footer
        . '</article>';

    return sheetsShareShell($accent, $title, $article, $active !== null);
}

/**
 * Handle one /share.php request.
 *
 * @param array<string,mixed> $query $_GET
 * @return array{status:int, headers:array<string,string>, body:string}
 */
function sheetsShareHandleRequest(?PDO $db, array $query, string $method, string $ip): array
{
    $accent = $db === null ? SHEETS_SHARE_DEFAULT_ACCENT : sheetsShareAccent($db);
    $base = sheetsShareBaseHeaders();
    $html = static fn(int $status, string $body, array $extra = []): array => [
        'status' => $status,
        'headers' => $base + $extra + ['Content-Type' => 'text/html; charset=utf-8'],
        'body' => $body,
    ];
    $unavailable = static fn(): array => $html(404, sheetsShareUnavailableHtml($accent));
    $down = static fn(): array => $html(503, sheetsShareMessageHtml($accent, 'Temporarily unavailable', 'Please try again in a moment.'));

    $method = strtoupper($method);
    if ($method !== 'GET' && $method !== 'HEAD') {
        return $html(405, sheetsShareMessageHtml($accent, 'Method not allowed', 'This page can only be read.'), ['Allow' => 'GET, HEAD']);
    }
    if ($db === null) {
        return $down();
    }

    $str = static fn(string $k): string => isset($query[$k]) && is_string($query[$k]) ? $query[$k] : '';
    $token = $str('token');
    $slug = $str('t');
    $format = strtolower($str('format'));

    try {
        sheetsRequireIpMinuteLimit($db, 'share_html', $ip);
        $wb = $token === '' ? null : sheetsLookupShareToken($token, $db);
        if ($wb === null || ($format !== '' && $format !== 'csv')) {
            return $unavailable();
        }
        $tables = sheetsListTables((int)$wb['id'], $db);
        $active = null;
        foreach ($tables as $t) {
            if ($t['slug'] === $slug) {
                $active = $t;
                break;
            }
        }
        $active ??= $tables[0] ?? null;

        if ($format === 'csv') {
            if ($active === null) {
                return $unavailable();
            }
            $csv = sheetsExportCsv((int)$active['id'], ['view' => 'all'], $db);
            return [
                'status' => 200,
                'headers' => $base + [
                    'Content-Type' => 'text/csv; charset=utf-8',
                    'Content-Disposition' => 'attachment; filename="' . $csv['filename'] . '"',
                    'Content-Length' => (string)strlen($csv['body']),
                ],
                'body' => $csv['body'],
            ];
        }
        return $html(200, sheetsSharePageHtml($db, $wb, $tables, $active, $token, $slug, $accent));
    } catch (SheetsRateLimitExceededException $e) {
        return $html(429, sheetsShareMessageHtml($accent, 'Too many requests', 'Please wait a moment and try again.'), ['Retry-After' => (string)$e->retryAfter]);
    } catch (SheetsNotFoundException | SheetsConflictException) {
        return $unavailable(); // the workbook or table vanished mid-request
    } catch (Throwable) {
        return $down();
    }
}
