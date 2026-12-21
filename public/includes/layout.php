<?php
// Sanctum Sheets - shared admin page shell: head, top nav, mobile 48px header + bottom bar + Menu sheet, the
// #cmdk-modal shell, the confirm modal, the toast, the auth guard and flash messages.
// Contract: docs/VISUAL-SPEC.md §1 (routes), §2 (attributes, overlay, context, nav), §3 (geometry), §12 (Settings
// tabs), §15 (search) and §16 (skins). Ported from Sanctum Docs' layout.php (docs* -> sheets*, --doc-* ->
// --sheet-*, data-doc-* -> data-sheet-*). No folders or rail: Sheets has one canvas (§3). P5-2 adds the workbook
// page's pieces: the single 3-tab #sheet-drawer (§10), the bottom bar's `＋ Row`, the workbook Menu-sheet items
// (§3.2) and the proposals banner (§5.1). P5-4 adds the flagged companion (§14): the bubble on Home / Proposals /
// Agents / Settings, the drawer's third tab mounting the chat, the companion page and the module script loader.

require_once __DIR__ . '/security_headers.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/skin.php';

const SHEETS_UI_ASSET_VERSION = '1';
const SHEETS_BOOTSTRAP_CSS_HREF = '/assets/vendor/bootstrap/5.3.3/bootstrap.min.css';
const SHEETS_BOOTSTRAP_JS_SRC = '/assets/vendor/bootstrap/5.3.3/bootstrap.bundle.min.js';

/** `page` values allowed in data-companion-context (§2.3). */
const SHEETS_CONTEXT_PAGES = ['sheets', 'workbook', 'import', 'history', 'proposals', 'agents', 'settings', 'companion'];
/** Pages whose main job is a wide table: body[data-sheet-mode="grid"] (§2.2). */
const SHEETS_GRID_PAGES = ['workbook', 'import', 'history'];
/** The only pages that carry the companion bubble (§14): never grid pages, /share.php or companion.php. */
const SHEETS_BUBBLE_PAGES = ['sheets', 'proposals', 'agents', 'settings'];

/** Thrown instead of header()+exit when sheetsTestMode() is on. */
class SheetsPageRedirect extends RuntimeException
{
    public function __construct(public string $location, public int $status = 302)
    {
        parent::__construct('Redirect ' . $status . ' ' . $location);
    }
}

function sheetsE(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function sheetsRedirect(string $location, int $status = 302): void
{
    if (sheetsTestMode()) {
        throw new SheetsPageRedirect($location, $status);
    }
    header('Location: ' . $location, true, $status); // @codeCoverageIgnore
    exit(); // @codeCoverageIgnore
}

/** HTTP status for the current page (recorded for tests, where http_response_code() is a no-op). */
function sheetsPageStatus(int $status): void
{
    $GLOBALS['__sheets_page_status'] = $status;
    if (!sheetsTestMode() && !headers_sent()) {
        http_response_code($status); // @codeCoverageIgnore
    }
}

/** Only same-origin absolute paths are allowed as post-login destinations (no open redirects). */
function sheetsSafeNextPath(mixed $next, string $fallback = '/admin/index.php'): string
{
    if (!is_string($next) || $next === '' || $next[0] !== '/' || str_starts_with($next, '//')
        || preg_match('/[\\\\\x00-\x1f\x7f]/', $next) === 1) {
        return $fallback;
    }
    return $next;
}

/** Security headers for HTML admin pages (never cached). */
function sheetsSendPageHeaders(): void
{
    if (sheetsTestMode() || headers_sent()) {
        return;
    }
    sheetsSendSecurityHeaders(true); // @codeCoverageIgnore
    header('Content-Type: text/html; charset=utf-8'); // @codeCoverageIgnore
}

/**
 * Require a signed-in human session for an /admin/* page. Unauthenticated (or agent) sessions go to
 * /admin/login.php?next=<current path>; accounts flagged must_change_password go to the change-password step.
 */
function sheetsRequirePage(?PDO $db = null): array
{
    sheetsSendPageHeaders();
    $user = sheetsCurrentUser($db);
    $next = rawurlencode(sheetsSafeNextPath($_SERVER['REQUEST_URI'] ?? null));
    if ($user === null || $user['account_type'] !== 'human') {
        sheetsRedirect('/admin/login.php?next=' . $next);
    }
    if (!empty($user['must_change_password'])) {
        sheetsRedirect('/admin/login.php?step=change-password&next=' . $next);
    }
    return $user;
}

function sheetsIsPost(): bool
{
    return strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
}

/** CSRF check for an HTML form post. */
function sheetsPostCsrfOk(): bool
{
    $token = $_POST['csrf_token'] ?? null;
    return sheetsVerifyCsrf(is_string($token) ? $token : null);
}

function sheetsCsrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . sheetsE(sheetsCsrfToken()) . '">';
}

// ------------------------------------------------------------ flash messages / toast

/**
 * Queue a message for the next page view. `success`/`info` render as the toast (#sheet-toast, one at a time, 8s);
 * `danger`/`warning` render as an inline alert. $undo = ['action' => url, 'fields' => [name => value]] adds an
 * `Undo` button (a CSRF-protected POST) to the toast.
 */
function sheetsFlash(string $type, string $message, ?array $undo = null): void
{
    sheetsStartSession();
    $_SESSION['sheets_flash'][] = ['type' => $type, 'message' => $message, 'undo' => $undo];
}

/** @return list<array{type:string,message:string,undo:?array}> */
function sheetsTakeFlashes(): array
{
    sheetsStartSession();
    $out = [];
    foreach (is_array($_SESSION['sheets_flash'] ?? null) ? $_SESSION['sheets_flash'] : [] as $f) {
        if (is_array($f) && isset($f['message'])) {
            $out[] = ['type' => (string)($f['type'] ?? 'info'), 'message' => (string)$f['message'], 'undo' => is_array($f['undo'] ?? null) ? $f['undo'] : null];
        }
    }
    unset($_SESSION['sheets_flash']);
    return $out;
}

// ------------------------------------------------------------ companion (§14) - flagged, name from config only

/** SHEETS_COMPANION_ENABLED (shipped false). Tests flip $GLOBALS['__sheets_companion_enabled'] instead of the constant. */
function sheetsCompanionEnabled(): bool
{
    return (bool)($GLOBALS['__sheets_companion_enabled'] ?? SHEETS_COMPANION_ENABLED);
}

/** Bare companion name from SHEETS_COMPANION_NAME; a configured `Ask X` is reduced to `X`. Never hard-coded in markup. */
function sheetsCompanionName(?string $configured = null): string
{
    $name = trim($configured ?? (string)($GLOBALS['__sheets_companion_name'] ?? SHEETS_COMPANION_NAME));
    return trim((string)preg_replace('/^ask\s+/i', '', $name));
}

/** Visible label / aria-label: `Ask {name}`. */
function sheetsCompanionLabel(?string $configured = null): string
{
    return trim('Ask ' . sheetsCompanionName($configured));
}

// ------------------------------------------------------------ nav + context (§2.3, §2.4)

/** @return list<array{key:string,label:string,href:string}> Exactly 3 items + Settings, in order (§2.4). */
function sheetsNavItems(): array
{
    return [
        ['key' => 'sheets', 'label' => 'Sheets', 'href' => '/admin/index.php'],
        ['key' => 'proposals', 'label' => 'Proposals', 'href' => '/admin/proposals.php'],
        ['key' => 'agents', 'label' => 'Agents', 'href' => '/admin/agents.php'],
        ['key' => 'settings', 'label' => 'Settings', 'href' => '/admin/settings.php'],
    ];
}

/** `Sheets` is active on index.php, workbook.php, import.php and history.php (§2.4). */
function sheetsNavKeyForPage(string $page): ?string
{
    return match ($page) {
        'sheets', 'workbook', 'import', 'history' => 'sheets',
        'proposals', 'agents', 'settings' => $page,
        default => null,
    };
}

/**
 * Companion context with exactly the §2.3 keys (absent concepts are null, never omitted; filter_active is a bool).
 * Only ids, versions and a flag: never cell content, row numbers, A1 addresses, column names or filter values.
 *
 * @param array<string,mixed> $ctx
 * @return array{page:?string,workbook_id:?int,workbook_version:?int,table_id:?int,row_id:?int,column_id:?int,filter_active:bool,focused_proposal_id:?int}
 */
function sheetsCompanionContext(array $ctx): array
{
    $id = static fn($v) => (is_int($v) && $v > 0) || (is_string($v) && preg_match('/^[1-9]\d*$/', $v) === 1) ? (int)$v : null;
    return [
        'page' => in_array($ctx['page'] ?? null, SHEETS_CONTEXT_PAGES, true) ? $ctx['page'] : null,
        'workbook_id' => $id($ctx['workbook_id'] ?? null),
        'workbook_version' => $id($ctx['workbook_version'] ?? null),
        'table_id' => $id($ctx['table_id'] ?? null),
        'row_id' => $id($ctx['row_id'] ?? null),
        'column_id' => $id($ctx['column_id'] ?? null),
        'filter_active' => ($ctx['filter_active'] ?? false) === true,
        'focused_proposal_id' => $id($ctx['focused_proposal_id'] ?? null),
    ];
}

/** The attribute-safe JSON for `main#sheet-main[data-companion-context]` (§2.3). */
function sheetsCompanionContextAttr(array $ctx): string
{
    return htmlspecialchars((string)json_encode(sheetsCompanionContext($ctx), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
}

/** Pending proposals on live workbooks (trashed ones are hidden, §4.3) for the nav badge; 0 when unreadable. */
function sheetsPendingProposalCount(?PDO $db = null): int
{
    try {
        return (int)($db ?? sheetsGetDb())->query(
            "SELECT COUNT(*) FROM proposals p JOIN workbooks w ON w.id = p.workbook_id WHERE p.status = 'pending' AND w.trashed_at IS NULL"
        )->fetchColumn();
    } catch (Throwable) {
        return 0;
    }
}

/** Proposals pending badge: hidden at 0 and never renders "0" (§2.4). */
function sheetsProposalsBadge(int $pending): string
{
    $pending = max(0, $pending);
    return '<span class="badge rounded-pill sheet-nav-badge" data-proposals-badge'
        . ($pending > 0 ? ' aria-label="' . $pending . ' pending"' : ' hidden') . '>'
        . ($pending > 0 ? $pending : '') . '</span>';
}

// ------------------------------------------------------------ small formatting helpers

/** `just now` · `12 min ago` · `3 h ago` · `4 d ago` · `2026-03-04` (ISO dates, §5.16). */
function sheetsRelativeTime(?string $iso, ?int $now = null): string
{
    $ts = $iso === null || $iso === '' ? false : strtotime($iso);
    if ($ts === false) {
        return '—';
    }
    $diff = max(0, ($now ?? time()) - $ts);
    return match (true) {
        $diff < 60 => 'just now',
        $diff < 3600 => intdiv($diff, 60) . ' min ago',
        $diff < 86400 => intdiv($diff, 3600) . ' h ago',
        $diff < 7 * 86400 => intdiv($diff, 86400) . ' d ago',
        default => gmdate('Y-m-d', $ts),
    };
}

/** ISO `YYYY-MM-DD` (§5.16), or `—`. */
function sheetsShortDate(?string $iso): string
{
    $ts = $iso === null || $iso === '' ? false : strtotime($iso);
    return $ts === false ? '—' : gmdate('Y-m-d', $ts);
}

/** `<time>` with the relative label and the exact UTC timestamp in `title`. */
function sheetsTimeTag(?string $iso): string
{
    if ($iso === null || $iso === '') {
        return '—';
    }
    return '<time datetime="' . sheetsE($iso) . '" title="' . sheetsE($iso) . '">' . sheetsE(sheetsRelativeTime($iso)) . '</time>';
}

/** The `Agent` chip: the only provenance mark on Home (§4.1). */
function sheetsAgentChip(): string
{
    return '<span class="sheet-agent-chip">Agent</span>';
}

/** Display names + account types for a set of user ids. @return array<int, array{name:string,agent:bool}> */
function sheetsUserLabels(array $ids, PDO $db): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
    if ($ids === []) {
        return [];
    }
    $stmt = $db->prepare('SELECT id, display_name, username, account_type FROM users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $stmt->execute($ids);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['id']] = ['name' => (string)($r['display_name'] !== '' ? $r['display_name'] : $r['username']), 'agent' => $r['account_type'] === 'agent'];
    }
    return $out;
}

// ------------------------------------------------------------ render: head + navbar

/**
 * Emit the document head, the top navbar and open `<main id="sheet-main">`.
 *
 * Options: skin (forced slug), context (array, §2.3), db (PDO), query (array, defaults to $_GET),
 * show_nav (bool, default true when there is a user), body_class (string), pending (int; default from the DB),
 * back_href / back_disabled (bottom bar `‹ Back`), new_workbook (bool: the bottom bar shows `＋ New`, Home only),
 * new_row (bool: the bottom bar shows `＋ Row`, workbook page only), menu_workbook (bool: the Menu sheet starts with the
 * workbook items), drawer (array|null: render the one #sheet-drawer, §10; keys workbook (bool), trashed (bool); a
 * workbook-less drawer exists only while the companion is enabled, since its only live tab is the companion).
 * The bottom bar is never rendered on companion.php (§3.2).
 */
function sheetsRenderHeader(string $pageTitle, string $page, array $user, array $options = []): void
{
    $db = $options['db'] ?? null;
    $hasUser = isset($user['id']);
    $skin = sheetsSkinNormalizeSlug($options['skin'] ?? null)
        ?? sheetsResolveSkin($hasUser ? $user : null, $options['query'] ?? null, $db);
    $meta = sheetsSkinMeta($skin);
    $showNav = ($options['show_nav'] ?? true) && $hasUser;
    $bottomBar = $showNav && $page !== 'companion';
    $ctx = sheetsCompanionContext(($options['context'] ?? []) + ['page' => $page]);
    $pending = $showNav ? max(0, (int)($options['pending'] ?? sheetsPendingProposalCount($db))) : 0;
    $mode = in_array($page, SHEETS_GRID_PAGES, true) ? 'grid' : 'none';
    $title = trim($pageTitle) === '' ? 'Sanctum Sheets' : $pageTitle . ' · Sheets';
    $bodyClass = trim('sheet-app ' . ($showNav ? '' : 'sheet-app--bare ') . ($showNav && !$bottomBar ? 'sheet-app--no-bottom-bar ' : '')
        . (string)($options['body_class'] ?? ''));

    $GLOBALS['__sheets_layout'] = [
        'page' => $page, 'title' => $pageTitle, 'user' => $hasUser ? $user : null, 'skin' => $skin,
        'context' => $ctx, 'pending' => $pending, 'show_nav' => $showNav, 'bottom_bar' => $bottomBar,
        'back_href' => (string)($options['back_href'] ?? '/admin/index.php'),
        'back_disabled' => (bool)($options['back_disabled'] ?? false),
        'new_workbook' => (bool)($options['new_workbook'] ?? false),
        'new_row' => (bool)($options['new_row'] ?? false),
        'menu_workbook' => (bool)($options['menu_workbook'] ?? false),
        'drawer' => is_array($options['drawer'] ?? null) ? $options['drawer'] : null,
    ];

    echo "<!DOCTYPE html>\n";
    echo '<html lang="en" data-bs-theme="' . sheetsE($meta['theme']) . '" data-skin-comp="' . sheetsE($skin) . "\">\n<head>\n";
    echo "<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1, viewport-fit=cover\">\n";
    echo '<meta name="csrf-token" content="' . sheetsE(sheetsCsrfToken()) . "\">\n";
    echo '<title>' . sheetsE($title) . "</title>\n";
    echo "<link rel=\"icon\" href=\"data:,\">\n";
    echo '<link rel="stylesheet" href="' . SHEETS_BOOTSTRAP_CSS_HREF . "\">\n";
    // Self-hosted fonts for the active skin only (plus IBM Plex Mono, and IBM Plex Sans for ledger) - §16.3.
    echo '<link rel="stylesheet" href="' . sheetsE($meta['fonts_href']) . "\">\n";
    echo '<link rel="stylesheet" href="/assets/css/sheets.css?v=' . SHEETS_UI_ASSET_VERSION . "\">\n";
    echo '<link rel="stylesheet" href="' . sheetsE(sheetsSkinStylesheetHref($skin)) . "\">\n";
    if (sheetsCompanionEnabled() && $showNav) {
        // Vendored chat styles, remapped onto the --sheet-* tokens (no hard-coded colours).
        echo '<link rel="stylesheet" href="/assets/vendor/sanctum-companion-shell/css/companion.css?v=' . SHEETS_UI_ASSET_VERSION . "\">\n";
    }
    echo "</head>\n";
    echo '<body class="' . sheetsE($bodyClass) . '" data-sheet-overlay="closed" data-sheet-mode="' . $mode . '" data-sheet-page="' . sheetsE($page) . "\">\n";
    echo "<a class=\"visually-hidden-focusable sheet-skip-link\" href=\"#sheet-main\">Skip to content</a>\n";
    if ($showNav) {
        sheetsRenderNavbar($page, $pageTitle, $pending);
    }
    echo '<main id="sheet-main" class="sheet-main" data-companion-context=\'' . sheetsCompanionContextAttr($ctx) . "'>\n";
    sheetsRenderFlashAlerts();
}

/**
 * `[▦ Sheets]   Sheets · Proposals (n) · Agents   [ Search ⌘K ]   ⚙ Settings` (§2.4). Exactly three items plus
 * Settings; Search is a button. Below 768px only the brand glyph and page title show (48px header); navigation moves
 * to the bottom bar's Menu sheet.
 */
function sheetsRenderNavbar(string $page, string $pageTitle, int $pending): void
{
    $active = sheetsNavKeyForPage($page);
    $items = sheetsNavItems();
    $settings = array_pop($items);
    $link = static function (array $item, string $prefix = '', string $suffix = '') use ($active): string {
        $on = $item['key'] === $active;
        return '<a class="nav-link' . ($on ? ' active' : '') . '" href="' . $item['href'] . '"'
            . ($on ? ' aria-current="page"' : '') . ' data-nav="' . $item['key'] . '">'
            . $prefix . '<span class="sheet-nav-label">' . sheetsE($item['label']) . '</span>' . $suffix . '</a>';
    };

    echo "<nav class=\"navbar navbar-expand sheet-navbar\" aria-label=\"Main\">\n<div class=\"container-fluid\">\n";
    echo "<a class=\"navbar-brand sheet-brand\" href=\"/admin/index.php\"><span class=\"sheet-brand__mark\" aria-hidden=\"true\">▦</span><span class=\"sheet-brand__name\"> Sheets</span></a>\n";
    echo '<span class="sheet-navbar__title" aria-hidden="true">' . sheetsE($pageTitle) . "</span>\n";
    echo "<div class=\"sheet-navbar__nav\">\n<ul class=\"navbar-nav sheet-nav-main\">\n";
    foreach ($items as $item) {
        $badge = $item['key'] === 'proposals' ? ' ' . sheetsProposalsBadge($pending) : '';
        echo '<li class="nav-item">' . $link($item, '', $badge) . "</li>\n";
    }
    echo "</ul>\n";
    echo "<button type=\"button\" class=\"btn btn-outline-secondary btn-sm sheet-search-btn\" id=\"sheet-search-btn\" data-bs-toggle=\"modal\" data-bs-target=\"#cmdk-modal\" aria-keyshortcuts=\"Meta+K Control+K\">"
        . "Search <kbd class=\"sheet-kbd\">⌘K</kbd></button>\n";
    echo "<ul class=\"navbar-nav sheet-nav-end\">\n";
    echo '<li class="nav-item">' . $link($settings, '<span aria-hidden="true">⚙</span> ') . "</li>\n";
    echo "</ul>\n</div>\n</div>\n</nav>\n";
}

/** `danger` / `warning` flashes as inline alerts at the top of <main>; the rest wait for the toast. */
function sheetsRenderFlashAlerts(): void
{
    $toasts = [];
    $alerts = '';
    foreach (sheetsTakeFlashes() as $f) {
        if (in_array($f['type'], ['danger', 'warning'], true)) {
            $alerts .= '<div class="alert alert-' . $f['type'] . ' sheet-alert" role="alert">' . sheetsE($f['message']) . "</div>\n";
        } else {
            $toasts[] = $f;
        }
    }
    $GLOBALS['__sheets_layout']['toasts'] = $toasts;
    if ($alerts !== '') {
        echo "<div class=\"sheet-page sheet-flashes\">\n" . $alerts . "</div>\n";
    }
}

// ------------------------------------------------------------ Settings tabs (§12)

/** @return list<array{key:string,label:string,href:string}> Real links; no Import/Export tab. */
function sheetsSettingsTabs(): array
{
    return [
        ['key' => 'appearance', 'label' => 'Appearance', 'href' => '/admin/settings.php?tab=appearance'],
        ['key' => 'share', 'label' => 'Share Links', 'href' => '/admin/settings.php?tab=share'],
        ['key' => 'webhooks', 'label' => 'Webhooks', 'href' => '/admin/settings.php?tab=webhooks'],
    ];
}

function sheetsRenderSettingsTabs(string $active): void
{
    echo "<nav aria-label=\"Settings\"><ul class=\"nav nav-tabs sheet-settings-tabs\">\n";
    foreach (sheetsSettingsTabs() as $tab) {
        $on = $tab['key'] === $active;
        echo '<li class="nav-item"><a class="nav-link' . ($on ? ' active' : '') . '" href="' . sheetsE($tab['href']) . '"'
            . ($on ? ' aria-current="page"' : '') . ' data-tab="' . sheetsE($tab['key']) . '">' . sheetsE($tab['label']) . "</a></li>\n";
    }
    echo "</ul></nav>\n";
}

// ------------------------------------------------------------ mobile bottom bar + Menu sheet (§3.2)

/**
 * `‹ Back · ⌕ Search · ＋ New · ☰ Menu`; hidden ≥ 768px by CSS. `Back` is aria-disabled on Home. `＋ New` shows only on
 * Home, where it submits the same form as `+ New workbook` (#sheet-new-form); on the workbook page it is labelled `Row`.
 */
function sheetsRenderBottomBar(int $pending, string $backHref, bool $backDisabled, bool $newWorkbook, bool $newRow = false): void
{
    $item = static fn(string $icon, string $label): string => '<span class="sheet-bb__icon" aria-hidden="true">' . $icon
        . '</span><span class="sheet-bb__label">' . $label . '</span>';
    echo "<nav id=\"sheet-bottom-bar\" aria-label=\"Quick actions\">\n";
    echo $backDisabled
        ? '<a data-bb="back" role="link" aria-disabled="true">' . $item('‹', 'Back') . "</a>\n"
        : '<a data-bb="back" href="' . sheetsE($backHref) . '">' . $item('‹', 'Back') . "</a>\n";
    echo '<button type="button" data-bb="search" data-bs-toggle="modal" data-bs-target="#cmdk-modal">' . $item('⌕', 'Search') . "</button>\n";
    if ($newWorkbook) {
        echo '<button type="submit" form="sheet-new-form" data-bb="new">' . $item('＋', 'New') . "</button>\n";
    } elseif ($newRow) {
        // Workbook page (§3.2): appends a row and opens the record card on it (grid.js).
        echo '<button type="button" data-bb="new" data-action="add-row">' . $item('＋', 'Row') . "</button>\n";
    }
    echo '<button type="button" data-bb="menu" data-bs-toggle="offcanvas" data-bs-target="#sheet-menu-sheet" aria-controls="sheet-menu-sheet"'
        . ' data-pending-dot="' . ($pending > 0 ? '1' : '0') . '"' . ($pending > 0 ? ' aria-label="Menu, ' . $pending . ' proposals pending"' : '') . '>'
        . $item('☰', 'Menu') . "</button>\n";
    echo "</nav>\n";
}

/** The Menu sheet: `Sheets · Proposals (n) · Agents · Settings` · the skin name · Sign out. */
function sheetsRenderMenuSheet(string $page, int $pending, string $skin, bool $workbookItems = false): void
{
    $active = sheetsNavKeyForPage($page);
    echo "<div class=\"offcanvas offcanvas-bottom sheet-menu-sheet\" tabindex=\"-1\" id=\"sheet-menu-sheet\" aria-labelledby=\"sheet-menu-sheet-title\">\n";
    echo "<div class=\"offcanvas-header\"><h2 class=\"offcanvas-title h6\" id=\"sheet-menu-sheet-title\">Menu</h2>"
        . "<button type=\"button\" class=\"btn-close\" data-bs-dismiss=\"offcanvas\" aria-label=\"Close\"></button></div>\n";
    echo "<div class=\"offcanvas-body pt-0\">\n";
    if ($workbookItems) {
        // §3.2: the workbook page's items first; then the table `▾` actions that move here below 768px (§5.11).
        echo "<ul class=\"nav flex-column sheet-menu-workbook\">\n";
        foreach (sheetsMenuWorkbookItems() as [$action, $label]) {
            echo $action === '-' ? "<li><hr class=\"my-1\"></li>\n"
                : '<li class="nav-item"><button type="button" class="nav-link" data-menu-action="' . $action . '" data-bs-dismiss="offcanvas">' . sheetsE($label) . "</button></li>\n";
        }
        echo "</ul>\n<hr>\n";
    }
    echo "<ul class=\"nav flex-column\">\n";
    foreach (sheetsNavItems() as $item) {
        $on = $item['key'] === $active;
        $badge = $item['key'] === 'proposals' ? ' ' . sheetsProposalsBadge($pending) : '';
        echo '<li class="nav-item"><a class="nav-link" href="' . $item['href'] . '"' . ($on ? ' aria-current="page"' : '')
            . ' data-menu-nav="' . $item['key'] . '">' . sheetsE($item['label']) . $badge . "</a></li>\n";
    }
    echo "</ul>\n<hr>\n";
    echo '<p class="sheet-muted mb-2" data-menu-skin>Skin: <a href="/admin/settings.php?tab=appearance">' . sheetsE(sheetsSkinLabel($skin)) . "</a></p>\n";
    echo '<form method="post" action="/admin/logout.php" class="m-0">' . sheetsCsrfField()
        . "<button type=\"submit\" class=\"btn btn-outline-secondary w-100\" data-sign-out>Sign out</button></form>\n";
    echo "</div>\n</div>\n";
}

/** Workbook Menu-sheet items (§3.2, §5.11): [action, label]; `-` is a divider. grid.js handles data-menu-action. */
function sheetsMenuWorkbookItems(): array
{
    return [
        ['filter', 'Filter & sort…'], ['hidden', 'Hidden columns…'], ['undo', 'Undo last edit'], ['redo', 'Redo'],
        ['share', 'Share'], ['history', 'History'], ['-', ''],
        ['table-rename', 'Rename table…'], ['table-import', 'Import CSV into this table'], ['table-export', 'Export CSV'],
        ['table-delete', 'Delete table'],
    ];
}

/**
 * `#sheet-proposals-banner` (§5.1): "{n} proposal(s) for this workbook → Review", muted, linking to
 * proposals.php?wb={id}; empty string while n = 0. The proposals page itself is P5-3.
 */
function sheetsProposalsBanner(int $workbookId, int $pending): string
{
    if ($pending < 1) {
        return '';
    }
    return '<a id="sheet-proposals-banner" class="sheet-proposals-banner" href="/admin/proposals.php?wb=' . $workbookId . '">'
        . $pending . ' ' . ($pending === 1 ? 'proposal' : 'proposals') . ' for this workbook <span aria-hidden="true">→</span> Review</a>';
}

/**
 * The ONE shared right drawer (§10): `#sheet-drawer.offcanvas.offcanvas-end[data-drawer-tab]` with exactly three tabs,
 * `Row · History · {SHEETS_COMPANION_NAME}`. It always overlays (no backdrop, the grid stays usable so the record card
 * follows the selection). While the companion is disabled the third tab is aria-disabled and reads "Companion is off";
 * when enabled its label is the configured name and its panel mounts the chat (companion.js). The name itself only
 * ever comes from config. Without a workbook, Row and History are aria-disabled and the drawer opens on the companion
 * tab.
 *
 * @param array{workbook?:bool, trashed?:bool} $opts
 */
function sheetsRenderDrawer(array $opts): void
{
    $hasWb = (bool)($opts['workbook'] ?? true);
    $companionOn = sheetsCompanionEnabled();
    $tabs = [
        ['row', 'Row', $hasWb],
        ['history', 'History', $hasWb],
        ['companion', $companionOn ? sheetsCompanionName() : 'Companion is off', $companionOn],
    ];
    $first = $hasWb ? 'row' : 'companion';
    echo '<div class="offcanvas offcanvas-end sheet-drawer" id="sheet-drawer" tabindex="-1" data-bs-backdrop="false" data-bs-scroll="true"'
        . ' data-drawer-tab="' . $first . '" aria-labelledby="sheet-drawer-title">' . "\n";
    echo '<div class="offcanvas-header sheet-drawer__header"><h2 class="visually-hidden" id="sheet-drawer-title">'
        . ($hasWb ? 'Row and history' : sheetsE($companionOn ? sheetsCompanionLabel() : 'Drawer')) . "</h2>\n";
    echo "<div class=\"sheet-drawer__tabs\" role=\"tablist\" aria-label=\"Drawer\">\n";
    foreach ($tabs as [$key, $label, $enabled]) {
        $on = $key === $first;
        echo '<button type="button" class="sheet-drawer__tab" role="tab" data-tab="' . $key . '" id="sheet-drawer-tab-' . $key . '"'
            . ' aria-controls="sheet-drawer-panel-' . $key . '" aria-selected="' . ($on ? 'true' : 'false') . '" tabindex="' . ($on ? '0' : '-1') . '"'
            . ($enabled ? '' : ' aria-disabled="true"') . '>' . sheetsE($label) . "</button>\n";
    }
    echo "</div>\n<button type=\"button\" class=\"btn-close\" data-bs-dismiss=\"offcanvas\" aria-label=\"Close drawer\"></button></div>\n";
    echo "<div class=\"offcanvas-body sheet-drawer__body\">\n";
    echo '<section class="sheet-drawer__panel" role="tabpanel" id="sheet-drawer-panel-row" aria-labelledby="sheet-drawer-tab-row" data-panel="row"' . ($first === 'row' ? '' : ' hidden') . '>'
        . ($hasWb ? '<p class="sheet-muted" data-card-empty>Select a row to see all of its fields.</p>' : '') . "</section>\n";
    echo '<section class="sheet-drawer__panel" role="tabpanel" id="sheet-drawer-panel-history" aria-labelledby="sheet-drawer-tab-history" data-panel="history" hidden>'
        . ($hasWb ? '<div data-history-list></div><div data-history-diff></div>' : '') . "</section>\n";
    echo '<section class="sheet-drawer__panel sheet-drawer__panel--companion" role="tabpanel" id="sheet-drawer-panel-companion" aria-labelledby="sheet-drawer-tab-companion" data-panel="companion"' . ($first === 'companion' ? '' : ' hidden') . '>'
        . ($companionOn
            ? '<div class="sheet-companion-mount" data-companion-mount data-companion-mode="drawer" data-companion-name="' . sheetsE(sheetsCompanionName()) . '"></div>'
            : '<p class="sheet-muted mb-0">Companion is off.</p>')
        . "</section>\n";
    echo "</div>\n</div>\n";
}

/**
 * `#cmdk-modal` (§15): one Bootstrap modal (it sets overlay state), full-screen below 768px,
 * `width: min(640px, calc(100vw - 32px))`. shell.js fills it from GET /api/search.php (debounced 120ms) with
 * workbook-title hits, then the three actions. `listbox` / `option` ARIA with `aria-activedescendant`.
 */
function sheetsRenderCmdk(): void
{
    echo "<div class=\"modal fade\" id=\"cmdk-modal\" tabindex=\"-1\" aria-labelledby=\"cmdk-title\" aria-hidden=\"true\">\n"
        . "<div class=\"modal-dialog modal-fullscreen-md-down\"><div class=\"modal-content\">\n"
        . "<div class=\"modal-header\"><h2 class=\"modal-title visually-hidden\" id=\"cmdk-title\">Search</h2>\n"
        . "<input type=\"search\" class=\"form-control\" id=\"cmdk-input\" placeholder=\"Search workbooks…\" autocomplete=\"off\" role=\"combobox\" aria-expanded=\"false\" aria-controls=\"cmdk-results\" aria-autocomplete=\"list\" aria-label=\"Search workbooks\">\n"
        . "<button type=\"button\" class=\"btn-close ms-2\" data-bs-dismiss=\"modal\" aria-label=\"Close\"></button></div>\n"
        . "<div class=\"modal-body\">\n"
        . "<div id=\"cmdk-results\" role=\"listbox\" aria-label=\"Results\"></div>\n"
        . "<p class=\"sheet-muted mb-0\" id=\"cmdk-hint\">↑/↓ move · Enter opens · ⌘/Ctrl+Enter creates a workbook.</p></div>\n"
        . "</div></div>\n</div>\n";
}

/** Shared confirm modal: forms with `data-confirm` open it before submitting. */
function sheetsRenderConfirmModal(): void
{
    echo "<div class=\"modal fade\" id=\"sheet-confirm-modal\" tabindex=\"-1\" aria-labelledby=\"sheet-confirm-title\" aria-hidden=\"true\">\n"
        . "<div class=\"modal-dialog modal-dialog-centered\"><div class=\"modal-content\">\n"
        . "<div class=\"modal-header\"><h2 class=\"modal-title h5\" id=\"sheet-confirm-title\">Are you sure?</h2>\n"
        . "<button type=\"button\" class=\"btn-close\" data-bs-dismiss=\"modal\" aria-label=\"Close\"></button></div>\n"
        . "<div class=\"modal-body\"><p class=\"mb-0\" id=\"sheet-confirm-text\"></p></div>\n"
        . "<div class=\"modal-footer\"><button type=\"button\" class=\"btn btn-outline-secondary\" data-bs-dismiss=\"modal\">Cancel</button>\n"
        . "<button type=\"button\" class=\"btn btn-danger\" id=\"sheet-confirm-go\">Confirm</button></div>\n"
        . "</div></div>\n</div>\n";
}

/** `#sheet-toast` (aria-live polite): one message at a time, 8s, optional Undo. */
function sheetsRenderToast(array $toasts): void
{
    echo "<div id=\"sheet-toast\" class=\"sheet-toast-stack\" aria-live=\"polite\" aria-atomic=\"true\">\n";
    $t = $toasts === [] ? null : end($toasts);
    if ($t !== null) {
        echo '<div class="sheet-toast" role="status" data-toast><span class="sheet-toast__msg">' . sheetsE($t['message']) . '</span>';
        if (is_array($t['undo']) && isset($t['undo']['action'])) {
            echo '<form method="post" action="' . sheetsE((string)$t['undo']['action']) . '" class="d-inline m-0">' . sheetsCsrfField();
            foreach ((array)($t['undo']['fields'] ?? []) as $name => $value) {
                echo '<input type="hidden" name="' . sheetsE((string)$name) . '" value="' . sheetsE((string)$value) . '">';
            }
            echo '<button type="submit" class="btn btn-link btn-sm sheet-toast__undo">Undo</button></form>';
        }
        echo '<button type="button" class="btn-close btn-sm ms-1" aria-label="Dismiss" data-toast-close></button>' . "</div>\n";
    }
    echo "</div>\n";
}

/**
 * Companion bubble (§14): `button.sheet-companion-bubble`, only when the companion is enabled and only on Home,
 * Proposals, Agents and Settings. The label comes from SHEETS_COMPANION_NAME; CSS alone hides it while an overlay is
 * open or on grid pages (§2.2). companion.js opens the drawer on the companion tab and clears `data-attention`.
 */
function sheetsRenderCompanionBubble(string $page): string
{
    if (!sheetsCompanionEnabled() || !in_array($page, SHEETS_BUBBLE_PAGES, true)) {
        return '';
    }
    $label = sheetsCompanionLabel();
    return '<button type="button" class="sheet-companion-bubble" aria-label="' . sheetsE($label) . '" title="' . sheetsE($label) . '"'
        . ' aria-controls="sheet-drawer" aria-keyshortcuts="/" data-attention="0"><span class="sheet-companion-bubble__glyph" aria-hidden="true">✦</span></button>' . "\n";
}

/**
 * Same-origin `<script>` tags for /assets/js/<name>.js (classic) and ES modules (`module:` prefix, e.g.
 * `module:/assets/js/companion.js`). Anything else is dropped: never inline, never cross-origin.
 *
 * @param list<mixed> $scripts
 */
function sheetsScriptTags(array $scripts): string
{
    $out = '';
    foreach ($scripts as $src) {
        if (!is_string($src)) {
            continue;
        }
        $module = str_starts_with($src, 'module:');
        $path = $module ? substr($src, 7) : $src;
        if (preg_match('#^/assets/js/[a-z0-9-]+\.js$#', $path) !== 1) {
            continue;
        }
        $out .= '<script' . ($module ? ' type="module"' : '') . ' src="' . sheetsE($path) . '?v=' . SHEETS_UI_ASSET_VERSION . "\"></script>\n";
    }
    return $out;
}

/**
 * Close `<main>`, then render the toast, the bottom bar + Menu sheet and the #cmdk-modal shell (signed-in pages),
 * the drawer, the companion bubble (flagged), the confirm modal and the scripts (Bootstrap bundle, then
 * assets/js/shell.js, the page scripts, and the companion.js module while the companion is enabled). No inline script.
 *
 * Options: chrome (bool, default true), scripts (list of `/assets/js/<name>.js` loaded after shell.js; prefix
 * `module:` for an ES module).
 */
function sheetsRenderFooter(array $options = []): void
{
    $state = $GLOBALS['__sheets_layout'] ?? [];
    $chrome = ($options['chrome'] ?? true) && !empty($state['show_nav']);
    $pending = (int)($state['pending'] ?? 0);
    $page = (string)($state['page'] ?? '');
    $companion = $chrome && sheetsCompanionEnabled();
    echo "</main>\n";
    sheetsRenderToast(is_array($state['toasts'] ?? null) ? $state['toasts'] : []);
    if ($chrome) {
        if ($state['bottom_bar'] ?? true) {
            sheetsRenderBottomBar($pending, (string)$state['back_href'], (bool)$state['back_disabled'], (bool)$state['new_workbook'], (bool)($state['new_row'] ?? false));
        }
        sheetsRenderMenuSheet($page, $pending, (string)$state['skin'], (bool)($state['menu_workbook'] ?? false));
        sheetsRenderCmdk();
        $drawer = $state['drawer'] ?? null;
        // A workbook-less drawer's only live tab is the companion, so it exists only while the companion is on (§10).
        if (is_array($drawer) && (($drawer['workbook'] ?? true) || $companion)) {
            sheetsRenderDrawer($drawer);
        }
        echo sheetsRenderCompanionBubble($page);
    }
    sheetsRenderConfirmModal();
    echo '<script src="' . SHEETS_BOOTSTRAP_JS_SRC . "\"></script>\n";
    echo '<script src="/assets/js/shell.js?v=' . SHEETS_UI_ASSET_VERSION . "\"></script>\n";
    $scripts = (array)($options['scripts'] ?? []);
    if ($companion) {
        $scripts[] = 'module:/assets/js/companion.js';
    }
    echo sheetsScriptTags($scripts);
    echo "</body>\n</html>\n";
}

/** Render a 404 inside the shell (signed-in pages). */
function sheetsRenderNotFoundPage(array $user, string $page, string $message = 'That page does not exist.'): void
{
    sheetsPageStatus(404);
    sheetsRenderHeader('Not found', $page, $user);
    echo "<div class=\"sheet-page\"><div class=\"page-header\"><div><h1 class=\"page-header__title\">Not found</h1>\n"
        . '<p class="page-header__subtitle">' . sheetsE($message) . "</p></div></div>\n"
        . "<p><a href=\"/admin/index.php\">Back to Sheets</a></p></div>\n";
    sheetsRenderFooter();
}

/**
 * A thin page (§1 routes whose real screen lands in a later slice): the shell, the right `page` context, an h1 and one
 * honest sentence. $extra is trusted HTML placed under the sentence.
 */
function sheetsRenderPlaceholderPage(array $user, string $page, string $title, string $sentence, array $options = [], string $extra = ''): void
{
    sheetsRenderHeader($title, $page, $user, $options);
    echo "<div class=\"sheet-page\">\n<div class=\"page-header\"><div><h1 class=\"page-header__title\">" . sheetsE($title) . "</h1></div></div>\n"
        . '<p class="sheet-empty" data-placeholder="' . sheetsE($page) . '">' . sheetsE($sentence) . "</p>\n" . $extra . "</div>\n";
    sheetsRenderFooter();
}
