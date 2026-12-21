<?php
// Sanctum Sheets - skin catalog, resolver, WCAG contrast maths, the §16.5–16.6 audit and the share-accent guard.
// Contract: docs/VISUAL-SPEC.md §2.1 (resolution chain), §12 (Appearance, share accent) and §16 (--sheet-* tokens,
// contrast, guardrails). Same slugs/labels as Docs, Notes, Calendar, Tasks, CRM and Invoicing.
// Ported from Sanctum Docs' skin.php (docs* -> sheets*, --doc-* -> --sheet-*).
//
// One WCAG 2.x formula: sheetsContrastRatio(). The Settings accent validator and tools/contrast-check.php both go
// through it.

require_once __DIR__ . '/auth.php';

const SHEETS_DEFAULT_SKIN = 'hey';
const SHEETS_MIN_TEXT_CONTRAST = 4.5;
const SHEETS_MIN_UI_CONTRAST = 3.0;
const SHEETS_SKIN_ASSET_VERSION = '1';
/** Option chip slots (§16.4). */
const SHEETS_OPTION_SLOTS = [1, 2, 3, 4, 5, 6];

/**
 * Skin catalog keyed by slug (display order). Fonts are self-hosted (assets/fonts/<slug>.css) and admin-only.
 * Each fonts file carries the skin's faces plus IBM Plex Mono (--sheet-mono); ledger's also carries IBM Plex Sans
 * (its grid font, L13).
 *
 * @return array<string, array{slug:string,label:string,description:string,theme:string,navbar:string,fonts_href:string}>
 */
function sheetsSkinCatalog(): array
{
    $fonts = static fn(string $slug): string => '/assets/fonts/' . $slug . '.css?v=' . SHEETS_SKIN_ASSET_VERSION;
    return [
        'hey' => [
            'slug' => 'hey', 'label' => 'HEY Bold', 'description' => 'High contrast, stamp-framed cards, electric blue accent.',
            'theme' => 'light', 'navbar' => 'navbar-light', 'fonts_href' => $fonts('hey'),
        ],
        'ledger' => [
            'slug' => 'ledger', 'label' => 'Ledger & Ink', 'description' => 'Cream paper, editorial serif titles, muted inks.',
            'theme' => 'light', 'navbar' => 'navbar-light', 'fonts_href' => $fonts('ledger'),
        ],
        'brutalist' => [
            'slug' => 'brutalist', 'label' => 'Brutalist Signal', 'description' => 'Concrete gray, zero radius, monospace grid, big headings.',
            'theme' => 'light', 'navbar' => 'navbar-light', 'fonts_href' => $fonts('brutalist'),
        ],
        'obsidian' => [
            'slug' => 'obsidian', 'label' => 'Obsidian Focus', 'description' => 'OLED dark, warm cream type, gold accent.',
            'theme' => 'dark', 'navbar' => '', 'fonts_href' => $fonts('obsidian'),
        ],
    ];
}

/** @return list<string> */
function sheetsSkinSlugs(): array
{
    return array_keys(sheetsSkinCatalog());
}

/** Lower-cased known slug, or null for anything unknown/empty. */
function sheetsSkinNormalizeSlug(mixed $slug): ?string
{
    if (!is_string($slug)) {
        return null;
    }
    $s = strtolower(trim($slug));
    return in_array($s, sheetsSkinSlugs(), true) ? $s : null;
}

/** Catalog entry for a slug (unknown slugs give the default skin's entry). */
function sheetsSkinMeta(mixed $slug): array
{
    return sheetsSkinCatalog()[sheetsSkinNormalizeSlug($slug) ?? SHEETS_DEFAULT_SKIN];
}

function sheetsSkinLabel(mixed $slug): string
{
    return sheetsSkinMeta($slug)['label'];
}

/** `dark` for obsidian, `light` for the other three (§2.1). */
function sheetsSkinBootstrapTheme(mixed $slug): string
{
    return sheetsSkinMeta($slug)['theme'];
}

/** Active human admin (the only accounts that may use `?preview_skin=` or set site-wide settings). */
function sheetsUserIsAdmin(?array $user): bool
{
    return $user !== null
        && ($user['role'] ?? '') === 'admin'
        && ($user['account_type'] ?? '') === 'human'
        && ($user['status'] ?? 'active') === 'active';
}

/**
 * Resolution chain (§2.1): `?preview_skin=` (admins only, never persisted) -> users.skin_slug
 * -> app_settings['default_skin_slug'] -> `hey`. Unknown slugs fall through to the next step.
 *
 * @param array<string,mixed>|null $query defaults to $_GET
 */
function sheetsResolveSkin(?array $user = null, ?array $query = null, ?PDO $db = null): string
{
    $query = $query ?? $_GET;
    if (sheetsUserIsAdmin($user)) {
        $preview = sheetsSkinNormalizeSlug($query['preview_skin'] ?? null);
        if ($preview !== null) {
            return $preview;
        }
    }
    $own = sheetsSkinNormalizeSlug($user['skin_slug'] ?? null);
    if ($own !== null) {
        return $own;
    }
    return sheetsGetDefaultSkin($db);
}

/** The site default skin; `hey` when unset, unknown or the DB is unreadable. */
function sheetsGetDefaultSkin(?PDO $db = null): string
{
    try {
        $stored = sheetsGetSetting('default_skin_slug', null, $db);
    } catch (Throwable) {
        $stored = null;
    }
    return sheetsSkinNormalizeSlug($stored) ?? SHEETS_DEFAULT_SKIN;
}

/** @throws InvalidArgumentException for an unknown slug */
function sheetsSetDefaultSkin(string $slug, ?PDO $db = null): string
{
    $normalized = sheetsSkinNormalizeSlug($slug) ?? throw new InvalidArgumentException('Unknown skin.');
    sheetsSetSetting('default_skin_slug', $normalized, $db);
    return $normalized;
}

/**
 * Save a user's own skin (users.skin_slug). Empty/null clears it (falls back to the site default).
 *
 * @throws InvalidArgumentException for an unknown slug or missing user
 */
function sheetsSaveUserSkin(int $userId, ?string $slug, ?PDO $db = null): ?string
{
    $normalized = null;
    if ($slug !== null && trim($slug) !== '') {
        $normalized = sheetsSkinNormalizeSlug($slug) ?? throw new InvalidArgumentException('Unknown skin.');
    }
    if (sheetsUpdateUser($userId, ['skin_slug' => $normalized], $db) === null) {
        throw new InvalidArgumentException('User not found.');
    }
    return $normalized;
}

function sheetsSkinStylesheetHref(mixed $slug): string
{
    return '/assets/skins/' . sheetsSkinMeta($slug)['slug'] . '.css?v=' . SHEETS_SKIN_ASSET_VERSION;
}

function sheetsSkinCssPath(mixed $slug, ?string $skinDir = null): string
{
    return ($skinDir ?? dirname(__DIR__) . '/assets/skins') . '/' . sheetsSkinMeta($slug)['slug'] . '.css';
}

/**
 * `--sheet-*` custom properties declared in a skin stylesheet (first declaration wins, so the 44px mobile row
 * override never counts). The skin file is the single source of truth: Settings previews and the contrast audit never
 * drift from what the browser renders.
 *
 * @return array<string,string> token name (without leading dashes) => value
 */
function sheetsSkinTokens(mixed $slug, ?string $skinDir = null): array
{
    $path = sheetsSkinCssPath($slug, $skinDir);
    return sheetsParseCssTokens(is_file($path) ? (string)file_get_contents($path) : '', 'sheet');
}

/** @return array<string,string> */
function sheetsParseCssTokens(string $css, string $prefix = 'sheet'): array
{
    $css = (string)preg_replace('#/\*.*?\*/#s', '', $css);
    preg_match_all('/--(' . preg_quote($prefix, '/') . '-[a-z0-9-]+)\s*:\s*([^;}]+)/i', $css, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $hit) {
        $name = strtolower($hit[1]);
        if (!isset($out[$name])) {
            $out[$name] = trim($hit[2]);
        }
    }
    return $out;
}

// ------------------------------------------------------------ colour maths (WCAG 2.x, §16.5)

/** `#abc` / `#aabbcc` (any case, optional #) -> `#aabbcc`; null when invalid. */
function sheetsNormalizeHex(string $hex): ?string
{
    $h = ltrim(strtolower(trim($hex)), '#');
    if (preg_match('/^[0-9a-f]{3}$/', $h) === 1) {
        $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
    }
    return preg_match('/^[0-9a-f]{6}$/', $h) === 1 ? '#' . $h : null;
}

/** @return array{0:int,1:int,2:int} */
function sheetsHexRgb(string $hex): array
{
    $h = sheetsNormalizeHex($hex) ?? throw new InvalidArgumentException('Invalid hex colour: ' . $hex);
    return [(int)hexdec(substr($h, 1, 2)), (int)hexdec(substr($h, 3, 2)), (int)hexdec(substr($h, 5, 2))];
}

/** WCAG 2.x relative luminance of a hex colour. */
function sheetsRelativeLuminance(string $hex): float
{
    $lin = static function (int $c): float {
        $s = $c / 255;
        return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
    };
    [$r, $g, $b] = sheetsHexRgb($hex);
    return 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);
}

/**
 * WCAG contrast ratio (1..21) between two hex colours. Order does not matter. The single formula behind the audit
 * and the share-accent guard.
 *
 * @throws InvalidArgumentException for invalid hex
 */
function sheetsContrastRatio(string $hexA, string $hexB): float
{
    $a = sheetsRelativeLuminance($hexA);
    $b = sheetsRelativeLuminance($hexB);
    return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
}

/**
 * Composite a CSS colour (`#hex` or `rgba(r,g,b,a)`) over an opaque hex background; returns `#rrggbb`.
 *
 * @throws InvalidArgumentException for unsupported colours
 */
function sheetsCompositeOver(string $color, string $bgHex): string
{
    $color = trim($color);
    if (preg_match('/^rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)\s*(?:,\s*([\d.]+)\s*)?\)$/i', $color, $m) === 1) {
        $alpha = isset($m[4]) && $m[4] !== '' ? max(0.0, min(1.0, (float)$m[4])) : 1.0;
        $bg = sheetsHexRgb($bgHex);
        $out = '#';
        for ($i = 0; $i < 3; $i++) {
            $out .= sprintf('%02x', max(0, min(255, (int)round((float)$m[$i + 1] * $alpha + $bg[$i] * (1 - $alpha)))));
        }
        return $out;
    }
    return sheetsNormalizeHex($color) ?? throw new InvalidArgumentException('Unsupported colour: ' . $color);
}

/**
 * `color-mix(in srgb, $hex $pct, $bgHex)` rounded to hex (§16.5: chip tints are measured rounded).
 *
 * @param float $pct 0..100
 */
function sheetsMixHex(string $hex, float $pct, string $bgHex): string
{
    $p = max(0.0, min(100.0, $pct)) / 100;
    $a = sheetsHexRgb($hex);
    $b = sheetsHexRgb($bgHex);
    $out = '#';
    for ($i = 0; $i < 3; $i++) {
        $out .= sprintf('%02x', (int)round($a[$i] * $p + $b[$i] * (1 - $p)));
    }
    return $out;
}

/** The colour of a focus declaration (`0 0 0 2px #e8a838`, `3px solid #000000`): its last hex, or null. */
function sheetsFocusRingColor(string $ring): ?string
{
    if (preg_match_all('/#[0-9a-f]{3,6}\b/i', $ring, $m) === 0) {
        return null;
    }
    return sheetsNormalizeHex((string)end($m[0]));
}

/**
 * Resolve `var(--sheet-x)` chains inside a token map (one level of nesting is all §16.3 uses; loops are cut).
 *
 * @param array<string,string> $t
 */
function sheetsResolveToken(array $t, string $name, int $depth = 0): ?string
{
    $v = $t[$name] ?? null;
    if ($v === null || $depth > 8) {
        return null;
    }
    if (preg_match('/^var\(\s*--([a-z0-9-]+)\s*\)$/i', trim($v), $m) === 1) {
        return sheetsResolveToken($t, strtolower($m[1]), $depth + 1);
    }
    return $v;
}

/**
 * Recompute every §16.5 row (text, option chips, UI) for one skin from its stylesheet tokens. Translucent tokens are
 * composited over `--sheet-bg-surface`; chip tints are `color-mix(in srgb, slot pct, surface)` rounded to hex.
 *
 * @param array<string,string> $t tokens from sheetsSkinTokens()
 * @return list<array{kind:string,pair:string,fg:string,bg:string,ratio:float,min:float,ok:bool}>
 * @throws InvalidArgumentException when a required token is missing or not a colour
 */
function sheetsSkinContrastRows(array $t): array
{
    $tok = static function (string $name) use ($t): string {
        $v = sheetsResolveToken($t, "sheet-$name");
        if ($v === null || $v === '') {
            throw new InvalidArgumentException('missing --sheet-' . $name);
        }
        return $v;
    };
    $surface = sheetsCompositeOver($tok('bg-surface'), '#ffffff');
    $c = static fn(string $name): string => sheetsCompositeOver($tok($name), $surface);
    $rows = [];
    $add = static function (string $kind, string $pair, string $fg, string $bg, float $min) use (&$rows): void {
        $ratio = sheetsContrastRatio($fg, $bg);
        $rows[] = ['kind' => $kind, 'pair' => $pair, 'fg' => $fg, 'bg' => $bg, 'ratio' => round($ratio, 2), 'min' => $min, 'ok' => $ratio >= $min];
    };
    $text = static fn(string $fg, string $bg) => $add('text', "$fg / $bg", $c($fg), $c($bg), SHEETS_MIN_TEXT_CONTRAST);
    $ui = static fn(string $fg, string $bg) => $add('ui', "$fg / $bg", $c($fg), $c($bg), SHEETS_MIN_UI_CONTRAST);

    // Text (>= 4.5:1), in §16.5 table order.
    foreach (['bg-surface', 'bg-app', 'bg-soft', 'bg-elevated', 'bg-input', 'header-bg', 'range-bg', 'mark-bg'] as $bg) {
        $text('text-primary', $bg);
    }
    $text('text-secondary', 'bg-surface');
    $text('text-secondary', 'bg-soft');
    foreach (['bg-surface', 'bg-app', 'bg-elevated', 'bg-input', 'header-bg', 'range-bg'] as $bg) {
        $text('text-muted', $bg);
    }
    $text('link', 'bg-surface');
    $text('link', 'bg-elevated');
    $text('on-accent', 'accent');
    $text('ok', 'bg-surface');
    $text('warn', 'bg-surface');
    $text('warn', 'range-bg');
    $text('warn', 'bg-soft');
    $text('danger', 'bg-surface');
    $text('diff-add-fg', 'diff-add-bg');
    $text('diff-del-fg', 'diff-del-bg');

    // Option chips: text on the rounded tint (>= 4.5), the slot border on surface and on range-bg (>= 3).
    $pct = (float)rtrim($tok('opt-fill-pct'), '% ');
    foreach (SHEETS_OPTION_SLOTS as $slot) {
        $hex = $c("opt-$slot");
        $tint = sheetsMixHex($hex, $pct, $surface);
        $add('chip', "text-primary / opt-$slot tint", $c('text-primary'), $tint, SHEETS_MIN_TEXT_CONTRAST);
        $add('ui', "opt-$slot / bg-surface", $hex, $surface, SHEETS_MIN_UI_CONTRAST);
        $add('ui', "opt-$slot / range-bg", $hex, $c('range-bg'), SHEETS_MIN_UI_CONTRAST);
    }

    // UI components (>= 3:1).
    foreach (['bg-surface', 'header-bg', 'range-bg'] as $bg) {
        $ui('grid-line', $bg);
    }
    foreach (['bg-surface', 'range-bg', 'header-bg'] as $bg) {
        $ui('cell-active', $bg);
    }
    foreach (['bg-surface', 'bg-input', 'bg-soft', 'bg-elevated'] as $bg) {
        $ui('control-border', $bg);
    }
    $outline = $t['sheet-focus-outline'] ?? '';
    $ring = sheetsFocusRingColor($outline !== '' && $outline !== 'none' ? $outline : ($t['sheet-focus-ring'] ?? ''))
        ?? throw new InvalidArgumentException('--sheet-focus-ring / --sheet-focus-outline has no colour');
    $add('ui', 'focus-ring / bg-surface', $ring, $surface, SHEETS_MIN_UI_CONTRAST);
    $ui('accent', 'bg-surface');
    $ui('accent', 'header-bg');
    $ui('accent', 'bg-elevated');
    $ui('proposal-rail', 'bg-surface');
    $ui('warn', 'bg-surface');
    $ui('diff-add-fg', 'bg-surface');
    $ui('diff-del-fg', 'bg-surface');
    return $rows;
}

/**
 * The §16.6 `/share.php` rows from `--share-*` tokens in share.css (first declaration wins, so print overrides further
 * down never count).
 *
 * @param array<string,string> $s tokens from sheetsParseCssTokens($css, 'share')
 * @return list<array{kind:string,pair:string,fg:string,bg:string,ratio:float,min:float,ok:bool}>
 */
function sheetsShareContrastRows(array $s): array
{
    $pairs = [
        ['share-text', 'share-surface', SHEETS_MIN_TEXT_CONTRAST], ['share-text', 'share-bg', SHEETS_MIN_TEXT_CONTRAST],
        ['share-muted', 'share-surface', SHEETS_MIN_TEXT_CONTRAST], ['share-muted', 'share-bg', SHEETS_MIN_TEXT_CONTRAST],
        ['share-accent', 'share-surface', SHEETS_MIN_TEXT_CONTRAST], ['share-accent', 'share-bg', SHEETS_MIN_TEXT_CONTRAST],
    ];
    foreach (SHEETS_OPTION_SLOTS as $slot) {
        $pairs[] = ['share-text', "share-chip-$slot", SHEETS_MIN_TEXT_CONTRAST];
    }
    foreach (SHEETS_OPTION_SLOTS as $slot) {
        $pairs[] = ["share-chip-rail-$slot", 'share-surface', SHEETS_MIN_UI_CONTRAST];
    }
    $rows = [];
    foreach ($pairs as [$fg, $bg, $min]) {
        $a = sheetsNormalizeHex($s[$fg] ?? '');
        $b = sheetsNormalizeHex($s[$bg] ?? '');
        $ratio = $a !== null && $b !== null ? sheetsContrastRatio($a, $b) : 0.0;
        $rows[] = ['kind' => $min === SHEETS_MIN_TEXT_CONTRAST ? 'text' : 'ui', 'pair' => "--$fg / --$bg", 'fg' => (string)$a, 'bg' => (string)$b,
            'ratio' => round($ratio, 2), 'min' => $min, 'ok' => $ratio >= $min];
    }
    return $rows;
}

/**
 * Full §16.5–16.6 audit: every row for the four skins plus `/share.php`.
 *
 * @return array<string, list<array{kind:string,pair:string,fg:string,bg:string,ratio:float,min:float,ok:bool}>>
 *         keyed by skin slug and `share`; a skin whose tokens cannot be read gets a single failing `tokens` row.
 */
function sheetsContrastAudit(?string $skinDir = null, ?string $shareCss = null): array
{
    $out = [];
    foreach (sheetsSkinSlugs() as $slug) {
        try {
            $out[$slug] = sheetsSkinContrastRows(sheetsSkinTokens($slug, $skinDir));
        } catch (InvalidArgumentException $e) {
            $out[$slug] = [['kind' => 'tokens', 'pair' => 'tokens: ' . $e->getMessage(), 'fg' => '', 'bg' => '',
                'ratio' => 0.0, 'min' => SHEETS_MIN_TEXT_CONTRAST, 'ok' => false]];
        }
    }
    $shareCss = $shareCss ?? dirname(__DIR__) . '/assets/share.css';
    $out['share'] = sheetsShareContrastRows(sheetsParseCssTokens(is_file($shareCss) ? (string)file_get_contents($shareCss) : '', 'share'));
    return $out;
}

/** @return list<array{skin:string,pair:string,ratio:float,min:float}> failing rows only (empty = pass). */
function sheetsContrastAuditFailures(?string $skinDir = null, ?string $shareCss = null): array
{
    $fails = [];
    foreach (sheetsContrastAudit($skinDir, $shareCss) as $skin => $rows) {
        foreach ($rows as $r) {
            if (!$r['ok']) {
                $fails[] = ['skin' => $skin, 'pair' => $r['pair'], 'ratio' => $r['ratio'], 'min' => $r['min']];
            }
        }
    }
    return $fails;
}

// ------------------------------------------------------------ public share accent (§12, §16.5)

/**
 * Validate a `--share-accent` candidate: a hex colour with at least 4.5:1 against #ffffff (the same
 * sheetsContrastRatio() the audit uses).
 *
 * @throws InvalidArgumentException for invalid hex or contrast below 4.5:1
 */
function sheetsValidateShareAccent(string $hex): string
{
    $normalized = sheetsNormalizeHex($hex) ?? throw new InvalidArgumentException('Accent must be a hex colour like #0047ff.');
    $ratio = sheetsContrastRatio($normalized, '#ffffff');
    if ($ratio < SHEETS_MIN_TEXT_CONTRAST) {
        throw new InvalidArgumentException(sprintf(
            'Accent %s has %.2f:1 contrast against white; at least 4.5:1 is required.',
            $normalized,
            floor($ratio * 100) / 100
        ));
    }
    return $normalized;
}

/** @throws InvalidArgumentException see sheetsValidateShareAccent() */
function sheetsSetShareAccent(string $hex, ?PDO $db = null): string
{
    $normalized = sheetsValidateShareAccent($hex);
    sheetsSetSetting('share_accent', $normalized, $db);
    return $normalized;
}
