<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use InvalidArgumentException;
use PDO;
use SanctumSheets\Tests\TestCase;
use SheetsPageRedirect;

/** P5-1: skins + resolution chain, the §16.5–16.6 contrast audit, the admin shell, auth pages, Home/Trash, Settings, thin shells. */
final class AdminShellSkinTest extends TestCase
{
    private const SKINS = ['hey', 'ledger', 'brutalist', 'obsidian'];

    /** VISUAL-SPEC §16.1–16.4, verbatim (hey, ledger, brutalist, obsidian). */
    private const SPEC_TOKENS = [
        'sheet-bg-app' => ['#e9edf3', '#faf6ef', '#d8d8d6', '#0a0b0f'],
        'sheet-bg-surface' => ['#ffffff', '#fffdf8', '#ececea', '#14161c'],
        'sheet-bg-soft' => ['#ffffff', '#f5f0e6', '#cfcfcf', '#101218'],
        'sheet-bg-elevated' => ['#ffffff', '#fffdf8', '#f2f2f0', '#1a1d24'],
        'sheet-bg-input' => ['#ffffff', '#ffffff', '#ffffff', '#0d1117'],
        'sheet-border-subtle' => ['#000000', 'rgba(26,24,20,.14)', '#000000', 'rgba(242,235,227,.10)'],
        'sheet-border-strong' => ['#000000', 'rgba(26,24,20,.28)', '#000000', 'rgba(242,235,227,.20)'],
        'sheet-text-primary' => ['#000000', '#1a1814', '#000000', '#f2ebe3'],
        'sheet-text-secondary' => ['#111111', '#3d3830', '#111111', '#cfc5b8'],
        'sheet-text-muted' => ['#444444', '#6b6458', '#333333', '#8f877c'],
        'sheet-accent' => ['#0047ff', '#1a1814', '#000000', '#e8a838'],
        'sheet-accent-soft' => ['#e8f0ff', '#efe9dc', '#c8c8c6', 'rgba(232,168,56,.12)'],
        'sheet-accent-hover' => ['#0036cc', '#000000', '#000000', '#f0b84a'],
        'sheet-on-accent' => ['#ffffff', '#fffdf8', '#ffffff', '#0a0b0f'],
        'sheet-shadow-sm' => ['2px 2px 0 rgba(0,0,0,.12)', '0 1px 2px rgba(26,24,20,.08), 0 5px 14px rgba(26,24,20,.05)', 'none', '0 1px 2px rgba(0,0,0,.55), 0 7px 18px rgba(0,0,0,.28)'],
        'sheet-shadow-md' => ['3px 3px 0 rgba(0,0,0,.14)', '0 2px 4px rgba(26,24,20,.1), 0 8px 20px rgba(26,24,20,.06)', 'none', '0 12px 32px rgba(0,0,0,.55)'],
        'sheet-radius' => ['12px', '0', '0', '10px'],
        'sheet-radius-sm' => ['8px', '0', '0', '8px'],
        'sheet-control-border' => ['#000000', '#8a8173', '#000000', '#7a7268'],
        'sheet-focus-ring' => ['0 0 0 3px #e8f0ff, 0 0 0 5px #0047ff', '0 0 0 2px #1a1814', 'none', '0 0 0 2px #e8a838'],
        'sheet-focus-outline' => ['none', 'none', '3px solid #000000', 'none'],
        'sheet-link' => ['#0047ff', '#2b4c7e', '#0033cc', '#8fb3e8'],
        'sheet-row-selected-bg' => ['#e8f0ff', '#efe9dc', '#c8c8c6', '#231f18'],
        'sheet-mark-bg' => ['#fff1a8', '#f1e2a6', '#ffe500', '#544224'],
        'sheet-code-bg' => ['#f3f5f8', '#f5f0e6', '#dcdcda', '#0d1117'],
        'sheet-ok' => ['#0a7a3d', '#2f5d3a', '#006b2e', '#6fcf8e'],
        'sheet-warn' => ['#8a5300', '#7a5600', '#8a3d00', '#e0be7a'],
        'sheet-danger' => ['#c8102e', '#9b1c1c', '#b00000', '#ff6b6b'],
        'sheet-proposal-rail' => ['#0047ff', '#2b4c7e', '#000000', '#e8a838'],
        'sheet-diff-add-bg' => ['#e6f4ea', '#e9efe1', '#c9e8d2', '#16291e'],
        'sheet-diff-add-fg' => ['#0a5c2e', '#2f5d3a', '#004d21', '#8fe0a8'],
        'sheet-diff-del-bg' => ['#fde8ea', '#f5e4e1', '#f2c9c9', '#2e1719'],
        'sheet-diff-del-fg' => ['#a10e25', '#8a1a1a', '#8f0000', '#ff9a9a'],
        'sheet-grid-font' => ['"IBM Plex Sans", system-ui, sans-serif', '"IBM Plex Sans", system-ui, sans-serif', '"IBM Plex Mono", ui-monospace, monospace', '"Source Sans 3", system-ui, sans-serif'],
        'sheet-grid-size' => ['.875rem', '.875rem', '.8125rem', '.875rem'],
        'sheet-grid-line' => ['#858585', '#8a8173', '#666664', '#7a7268'],
        'sheet-header-bg' => ['#f3f5f8', '#f5f0e6', '#dcdcda', '#1a1d24'],
        'sheet-cell-active' => ['#0047ff', '#1a1814', '#000000', '#e8a838'],
        'sheet-opt-1' => ['#0047ff', '#2b4c7e', '#0033cc', '#8fb3e8'],
        'sheet-opt-2' => ['#d1242f', '#7a2840', '#d40000', '#e8949a'],
        'sheet-opt-3' => ['#16804f', '#4a6b3a', '#007a33', '#8fcfa6'],
        'sheet-opt-4' => ['#b35c00', '#8a6200', '#b34700', '#e0be7a'],
        'sheet-opt-5' => ['#6e3ad6', '#6b3a5e', '#7a00cc', '#b9a2e3'],
        'sheet-opt-6' => ['#00777a', '#4a5866', '#006b75', '#86c9c4'],
        'sheet-opt-fill-pct' => ['14%', '12%', '18%', '24%'],
    ];

    /** §16.2–16.3: identical in every skin. */
    private const ALL_SKIN_TOKENS = [
        'sheet-mono' => '"IBM Plex Mono", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
        'sheet-gutter-bg' => 'var(--sheet-header-bg)',
        'sheet-range-bg' => 'var(--sheet-row-selected-bg)',
        'sheet-row-h' => '32px', 'sheet-header-h' => '36px', 'sheet-col-w' => '160px', 'sheet-gutter-w' => '48px',
        'sheet-toolbar-h' => '40px', 'sheet-footer-h' => '32px', 'sheet-tabs-h' => '40px', 'sheet-drawer-w' => '420px',
        'sheet-bottom-bar-h' => '56px',
    ];

    /** §16.5 text + UI tables, every ratio as published (hey, ledger, brutalist, obsidian). */
    private const SPEC_CONTRAST = [
        'text-primary / bg-surface' => [21.00, 17.44, 17.75, 15.30],
        'text-primary / bg-app' => [17.87, 16.45, 14.71, 16.64],
        'text-primary / bg-soft' => [21.00, 15.61, 13.48, 15.84],
        'text-primary / bg-elevated' => [21.00, 17.44, 18.73, 14.27],
        'text-primary / bg-input' => [21.00, 17.73, 21.00, 16.01],
        'text-primary / header-bg' => [19.23, 15.61, 15.29, 14.27],
        'text-primary / range-bg' => [18.34, 14.65, 12.53, 13.87],
        'text-primary / mark-bg' => [18.40, 13.65, 16.46, 8.14],
        'text-secondary / bg-surface' => [18.88, 11.43, 15.96, 10.62],
        'text-secondary / bg-soft' => [18.88, 10.23, 12.12, 10.99],
        'text-muted / bg-surface' => [9.74, 5.76, 10.68, 5.10],
        'text-muted / bg-app' => [8.29, 5.43, 8.85, 5.55],
        'text-muted / bg-elevated' => [9.74, 5.76, 11.27, 4.76],
        'text-muted / bg-input' => [9.74, 5.85, 12.63, 5.34],
        'text-muted / header-bg' => [8.92, 5.15, 9.20, 4.76],
        'text-muted / range-bg' => [8.51, 4.84, 7.54, 4.63],
        'link / bg-surface' => [6.28, 8.47, 7.57, 8.42],
        'link / bg-elevated' => [6.28, 8.47, 7.99, 7.86],
        'on-accent / accent' => [6.28, 17.44, 21.00, 9.45],
        'ok / bg-surface' => [5.43, 7.52, 5.65, 9.47],
        'warn / bg-surface' => [6.33, 6.54, 6.46, 10.17],
        'warn / range-bg' => [5.53, 5.50, 4.56, 9.23],
        'warn / bg-soft' => [6.33, 5.85, 4.90, 10.53],
        'danger / bg-surface' => [5.88, 8.02, 6.24, 6.52],
        'diff-add-fg / diff-add-bg' => [7.16, 6.51, 7.66, 9.78],
        'diff-del-fg / diff-del-bg' => [6.87, 7.61, 6.45, 8.25],
        'grid-line / bg-surface' => [3.69, 3.78, 4.86, 3.82],
        'grid-line / header-bg' => [3.38, 3.38, 4.19, 3.56],
        'grid-line / range-bg' => [3.22, 3.17, 3.43, 3.46],
        'cell-active / bg-surface' => [6.28, 17.44, 17.75, 8.69],
        'cell-active / range-bg' => [5.48, 14.65, 12.53, 7.88],
        'cell-active / header-bg' => [5.75, 15.61, 15.29, 8.10],
        'control-border / bg-surface' => [21.00, 3.78, 17.75, 3.82],
        'control-border / bg-input' => [21.00, 3.84, 21.00, 4.00],
        'control-border / bg-soft' => [21.00, 3.38, 13.48, 3.95],
        'control-border / bg-elevated' => [21.00, 3.78, 18.73, 3.56],
        'focus-ring / bg-surface' => [6.28, 17.44, 17.75, 8.69],
        'accent / bg-surface' => [6.28, 17.44, 17.75, 8.69],
        'accent / header-bg' => [5.75, 15.61, 15.29, 8.10],
        'accent / bg-elevated' => [6.28, 17.44, 18.73, 8.10],
        'proposal-rail / bg-surface' => [6.28, 8.47, 17.75, 8.69],
        'diff-add-fg / bg-surface' => [8.13, 7.52, 8.52, 11.54],
        'diff-del-fg / bg-surface' => [8.06, 9.21, 8.19, 8.90],
    ];

    /** §16.5 option chips: [tint hex, text/tint, border/surface, border/range] per skin and slot. */
    private const SPEC_CHIPS = [
        'hey' => [['#dbe5ff', 16.66, 6.28, 5.48], ['#f9e0e2', 16.79, 5.24, 4.58], ['#deede6', 17.36, 4.96, 4.33], ['#f4e8db', 17.41, 4.72, 4.12], ['#ebe3f9', 16.89, 6.48, 5.66], ['#dbecec', 17.22, 5.36, 4.68]],
        'ledger' => [['#e6e8e9', 14.42, 8.47, 7.12], ['#efe3e2', 14.14, 9.37, 7.87], ['#e9ebe1', 14.72, 5.98, 5.02], ['#f1eada', 14.79, 5.40, 4.54], ['#ede6e6', 14.40, 8.64, 7.26], ['#e9e9e6', 14.57, 7.18, 6.03]],
        'brutalist' => [['#c2cbe5', 12.97, 7.57, 5.34], ['#e8c2c0', 12.91, 4.67, 3.30], ['#c2d7c9', 13.86, 4.63, 3.27], ['#e2cec0', 13.82, 4.65, 3.28], ['#d7c2e5', 12.74, 6.58, 4.64], ['#c2d5d5', 13.77, 5.28, 3.73]],
        'obsidian' => [['#323c4d', 9.41, 8.42, 7.64], ['#47343a', 9.76, 7.87, 7.13], ['#32423d', 8.96, 10.03, 9.09], ['#453e33', 8.93, 10.17, 9.23], ['#3c384c', 9.54, 8.04, 7.29], ['#2f4144', 9.06, 9.61, 8.72]],
    ];

    /** §16.6. */
    private const SPEC_SHARE = [
        '--share-text / --share-surface' => 18.47, '--share-text / --share-bg' => 17.23,
        '--share-muted / --share-surface' => 6.00, '--share-muted / --share-bg' => 5.59,
        '--share-accent / --share-surface' => 6.28, '--share-accent / --share-bg' => 5.86,
        '--share-text / --share-chip-1' => 14.65, '--share-text / --share-chip-2' => 14.76, '--share-text / --share-chip-3' => 15.27,
        '--share-text / --share-chip-4' => 15.31, '--share-text / --share-chip-5' => 14.85, '--share-text / --share-chip-6' => 15.15,
        '--share-chip-rail-1 / --share-surface' => 6.28, '--share-chip-rail-2 / --share-surface' => 5.24, '--share-chip-rail-3 / --share-surface' => 4.96,
        '--share-chip-rail-4 / --share-surface' => 4.72, '--share-chip-rail-5 / --share-surface' => 6.48, '--share-chip-rail-6 / --share-surface' => 5.36,
    ];

    private const CONTEXT_KEYS = ['page', 'workbook_id', 'workbook_version', 'table_id', 'row_id', 'column_id', 'filter_active', 'focused_proposal_id'];

    private PDO $db;
    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/layout.php';
        require_once __DIR__ . '/../../../public/includes/workbooks.php';
        require_once __DIR__ . '/../../../public/includes/proposals.php';
        require_once __DIR__ . '/../../../public/includes/share_page.php';
        $GLOBALS['__sheets_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1'];
        $_GET = $_POST = [];
        unset($GLOBALS['__sheets_layout'], $GLOBALS['__sheets_page_status'], $GLOBALS['__sheets_http_sender']);
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $this->publicDir = (string)realpath(__DIR__ . '/../../../public');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode'], $GLOBALS['__sheets_layout'], $GLOBALS['__sheets_page_status'], $GLOBALS['__sheets_http_sender']);
        $_SESSION = [];
        $_SERVER = [];
        $_GET = $_POST = [];
        parent::tearDown();
    }

    // ------------------------------------------------------------ helpers

    private function user(string $name = 'alice', array $extra = []): array
    {
        return sheetsCreateUser(array_merge(['username' => $name, 'email' => "$name@example.com", 'password' => 'password-123', 'display_name' => ucfirst($name)], $extra), $this->db);
    }

    private function admin(string $name = 'root', array $extra = []): array
    {
        return $this->user($name, ['role' => 'admin'] + $extra);
    }

    private function agent(string $name = 'scout'): array
    {
        return sheetsCreateUser(['username' => $name, 'email' => "$name@example.com", 'account_type' => 'agent', 'display_name' => ucfirst($name)], $this->db);
    }

    private function render(callable $fn): string
    {
        ob_start();
        try {
            $fn();
        } finally {
            $out = (string)ob_get_clean();
        }
        return $out;
    }

    /** @return array{0:string,1:?SheetsPageRedirect} */
    private function page(string $file, string $method = 'GET', array $get = [], array $post = []): array
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/' . $file . ($get ? '?' . http_build_query($get) : '');
        $_GET = $get;
        $_POST = $post;
        unset($GLOBALS['__sheets_layout'], $GLOBALS['__sheets_page_status']);
        $redirect = null;
        ob_start();
        try {
            include $this->publicDir . '/' . $file;
        } catch (SheetsPageRedirect $r) {
            $redirect = $r;
        } finally {
            $out = (string)ob_get_clean();
        }
        return [$out, $redirect];
    }

    /** POST with a valid CSRF token. */
    private function post(string $file, array $post, array $get = []): array
    {
        return $this->page($file, 'POST', $get, $post + ['csrf_token' => sheetsCsrfToken()]);
    }

    private function signIn(array $user): void
    {
        $_SESSION['sheets_user_id'] = $user['id'];
        unset($_SESSION['sheets_flash']);
    }

    private function contextFrom(string $html): array
    {
        $this->assertSame(1, preg_match("/<main id=\"sheet-main\"[^>]*data-companion-context='([^']*)'/", $html, $m));
        $ctx = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertIsArray($ctx);
        return $ctx;
    }

    /** @return list<string> */
    private function flashes(): array
    {
        return array_column(is_array($_SESSION['sheets_flash'] ?? null) ? $_SESSION['sheets_flash'] : [], 'message');
    }

    private function trashed(array $user, string $title): array
    {
        $wb = sheetsCreateWorkbook(['title' => $title], $user['id'], $this->db);
        return sheetsTrashWorkbook($wb['id'], $user['id'], null, $this->db);
    }

    private function pendingProposal(array $owner): array
    {
        $made = sheetsCreateWorkbookForUi($owner['id'], 'Pipeline', $this->db);
        return sheetsSubmitProposal($this->agent('bot' . $made['workbook']['id']), [
            'proposal_type' => 'cell_patch', 'workbook_id' => $made['workbook']['id'], 'table_id' => $made['table']['id'],
            'row_id' => $made['row']['id'], 'base_version' => $made['row']['version'], 'cells' => ['name' => 'Acme'],
        ], $this->db) + ['workbook_id' => $made['workbook']['id']];
    }

    // ------------------------------------------------------------ catalog & resolver (§2.1)

    public function testCatalogHasTheFourSkinsWithSelfHostedFonts(): void
    {
        $cat = sheetsSkinCatalog();
        $this->assertSame(self::SKINS, array_keys($cat));
        foreach ($cat as $slug => $meta) {
            $this->assertSame('/assets/fonts/' . $slug . '.css?v=' . SHEETS_SKIN_ASSET_VERSION, $meta['fonts_href']);
            $css = (string)file_get_contents($this->publicDir . '/assets/fonts/' . $slug . '.css');
            $this->assertDoesNotMatchRegularExpression('#https?://#', $css, "$slug fonts are self-hosted");
            preg_match_all('#url\("(/assets/fonts/[^"]+)"\)#', $css, $m);
            $this->assertNotEmpty($m[1]);
            foreach ($m[1] as $url) {
                $this->assertFileExists($this->publicDir . $url);
            }
            $this->assertStringContainsString('"IBM Plex Mono"', $css, "$slug loads IBM Plex Mono for --sheet-mono");
        }
        // L13 / §16.3: ledger also loads IBM Plex Sans (its grid font); brutalist's grid is Plex Mono; obsidian Source Sans 3.
        $this->assertStringContainsString('"IBM Plex Sans"', (string)file_get_contents($this->publicDir . '/assets/fonts/ledger.css'));
        $this->assertStringContainsString('"Source Sans 3"', (string)file_get_contents($this->publicDir . '/assets/fonts/obsidian.css'));
        foreach (['barlow-condensed', 'crimson-pro', 'fraunces', 'ibm-plex-mono', 'ibm-plex-sans', 'source-sans-3', 'teko'] as $family) {
            $this->assertFileExists($this->publicDir . "/assets/fonts/licenses/$family-OFL.txt");
        }
        $this->assertSame('dark', sheetsSkinBootstrapTheme('obsidian'));
        foreach (['hey', 'ledger', 'brutalist'] as $s) {
            $this->assertSame('light', sheetsSkinBootstrapTheme($s));
        }
        $this->assertSame('hey', sheetsSkinNormalizeSlug(' HEY '));
        $this->assertNull(sheetsSkinNormalizeSlug('neon'));
        $this->assertNull(sheetsSkinNormalizeSlug(7));
        $this->assertSame('HEY Bold', sheetsSkinLabel('nope'), 'unknown slug gives the default skin');
        $this->assertSame('/assets/skins/obsidian.css?v=' . SHEETS_SKIN_ASSET_VERSION, sheetsSkinStylesheetHref('obsidian'));
    }

    public function testResolutionChainAndPreviewIsAdminOnly(): void
    {
        $admin = $this->admin();
        $member = $this->user('bob');
        $this->assertSame('hey', sheetsResolveSkin(null, [], $this->db), 'nothing set -> hey');
        sheetsSetSetting('default_skin_slug', 'ledger', $this->db);
        $this->assertSame('ledger', sheetsResolveSkin(null, [], $this->db), 'site default');
        $this->assertSame('ledger', sheetsResolveSkin($member, ['preview_skin' => 'obsidian'], $this->db), 'members cannot preview');
        $this->assertSame('obsidian', sheetsResolveSkin($admin, ['preview_skin' => 'obsidian'], $this->db), 'admins preview');
        $this->assertSame('ledger', sheetsResolveSkin($admin, ['preview_skin' => 'neon'], $this->db), 'unknown preview falls through');
        $this->assertSame('brutalist', sheetsResolveSkin(['skin_slug' => 'brutalist'] + $member, [], $this->db), 'own skin beats default');
        $this->assertSame('ledger', sheetsResolveSkin(['skin_slug' => 'neon'] + $member, [], $this->db), 'unknown own skin falls through');
        sheetsSetSetting('default_skin_slug', 'neon', $this->db);
        $this->assertSame('hey', sheetsResolveSkin(null, [], $this->db), 'unknown default falls through to hey');
        $agentAdminish = ['role' => 'admin', 'account_type' => 'agent', 'status' => 'active'];
        $this->assertFalse(sheetsUserIsAdmin($agentAdminish));
        $this->assertFalse(sheetsUserIsAdmin(['status' => 'disabled'] + $admin));
        $_GET = ['preview_skin' => 'brutalist'];
        $this->assertSame('brutalist', sheetsResolveSkin($admin), 'defaults to $_GET');
        $broken = new PDO('sqlite::memory:');
        $this->assertSame('hey', sheetsGetDefaultSkin($broken), 'unreadable settings -> hey');
    }

    public function testDefaultAndUserSkinPersistence(): void
    {
        $u = $this->user();
        $this->assertSame('obsidian', sheetsSaveUserSkin($u['id'], 'Obsidian', $this->db));
        $this->assertSame('obsidian', sheetsGetUserById($u['id'], $this->db)['skin_slug']);
        $this->assertNull(sheetsSaveUserSkin($u['id'], '', $this->db));
        $this->assertNull(sheetsGetUserById($u['id'], $this->db)['skin_slug']);
        $this->assertSame('brutalist', sheetsSetDefaultSkin('brutalist', $this->db));
        $this->assertSame('brutalist', sheetsGetDefaultSkin($this->db));
        foreach ([fn () => sheetsSaveUserSkin($u['id'], 'neon', $this->db), fn () => sheetsSaveUserSkin(999, 'hey', $this->db), fn () => sheetsSetDefaultSkin('neon', $this->db)] as $bad) {
            try {
                $bad();
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------ tokens + component CSS (§16)

    public function testEverySkinDeclaresEverySpecTokenVerbatim(): void
    {
        $norm = static fn(string $v): string => strtolower((string)preg_replace('/\s+/', '', $v));
        foreach (self::SKINS as $i => $slug) {
            $tokens = sheetsSkinTokens($slug);
            foreach (self::SPEC_TOKENS as $name => $values) {
                $this->assertArrayHasKey($name, $tokens, "$slug declares --$name");
                $this->assertSame($norm($values[$i]), $norm($tokens[$name]), "$slug --$name");
            }
            foreach (self::ALL_SKIN_TOKENS as $name => $value) {
                $this->assertSame($norm($value), $norm($tokens[$name] ?? ''), "$slug --$name");
            }
            $css = (string)file_get_contents(sheetsSkinCssPath($slug));
            $this->assertStringContainsString('html[data-skin-comp="' . $slug . '"]', $css);
            $this->assertStringNotContainsString('--doc-', $css);
            $this->assertDoesNotMatchRegularExpression('#https?://#', $css, 'no CDN in skins');
            $this->assertMatchesRegularExpression('/@media \(max-width: 767\.98px\)[^}]*--sheet-row-h: 44px/s', $css, '44px rows below 768px');
        }
        $this->assertSame('#231f18', sheetsSkinTokens('obsidian')['sheet-row-selected-bg'], 'the §16.5 contrast fix');
        $this->assertSame([], sheetsSkinTokens('hey', $this->tmpDir), 'missing skin file -> no tokens');
    }

    public function testComponentCssUsesOnlySheetTokensAndHonoursGuardrails(): void
    {
        $css = (string)file_get_contents($this->publicDir . '/assets/css/sheets.css');
        $code = (string)preg_replace('#/\*.*?\*/#s', '', $css);
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b/i', $code, 'no hex colours in component CSS');
        $this->assertDoesNotMatchRegularExpression('/\b(rgba?|hsla?)\(/i', $code, 'no rgb()/hsl() colours');
        $this->assertDoesNotMatchRegularExpression('/:\s*(white|black|red|blue|gold|green|gray|grey)\b/i', $code, 'no named colours');
        $this->assertStringNotContainsString('--doc-', $code);
        preg_match_all('/var\(--([a-z0-9-]+)/', $code, $m);
        $declaredHere = array_keys(sheetsParseCssTokens($code, 'sheet'));
        $hey = array_keys(sheetsSkinTokens('hey'));
        foreach (array_unique($m[1]) as $var) {
            $this->assertMatchesRegularExpression('/^(sheet|bs)-/', $var, "--$var is a --sheet-* token (or a Bootstrap bridge)");
            if (str_starts_with($var, 'sheet-')) {
                $this->assertTrue(in_array($var, $hey, true) || in_array($var, $declaredHere, true), "--$var is declared");
            }
        }
        // §2.2 bubble rule, §16.7 reduced motion, §3.1 rule 5 cmdk width; no animation anywhere.
        $this->assertStringContainsString('body[data-sheet-overlay="open"] .sheet-companion-bubble', $code);
        $this->assertStringContainsString('body[data-sheet-mode="grid"] .sheet-companion-bubble', $code);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $code);
        $this->assertStringContainsString('width: min(640px, calc(100vw - 32px))', $code);
        $this->assertDoesNotMatchRegularExpression('/@keyframes/', $css);
        $this->assertStringNotContainsString(SHEETS_COMPANION_NAME, $css);
        // Brutalist display type and uppercase only on .page-header__title (never the grid or the Home table).
        $brutal = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents(sheetsSkinCssPath('brutalist')));
        preg_match_all('/([^{}]+)\{[^}]*text-transform:\s*uppercase/', $brutal, $up);
        $this->assertSame(['html[data-skin-comp="brutalist"] .page-header__title'], array_map('trim', $up[1]));
        preg_match_all('/([^{}]+)\{[^}]*Impact/', $brutal, $display);
        $this->assertSame(['html[data-skin-comp="brutalist"] .page-header__title'], array_map('trim', $display[1]));
        // HEY stamp frames never on rows, cells, headers, chips or tabs.
        $hey = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents(sheetsSkinCssPath('hey')));
        preg_match_all('/([^{}]+)\{[^}]*box-shadow:\s*var\(--sheet-shadow/', $hey, $stamp);
        foreach (explode(',', implode(',', $stamp[1])) as $sel) {
            $this->assertDoesNotMatchRegularExpression('/\b(tr|td|th|sheet-opt|sheet-tab|sheet-cell|sheet-row)\b/', $sel, "stamp on $sel");
        }
        // Ledger's serif never reaches the table/grid sample (L13).
        $this->assertStringContainsString('html[data-skin-comp="ledger"] .sheet-table', (string)file_get_contents(sheetsSkinCssPath('ledger')));
    }

    // ------------------------------------------------------------ contrast (§16.5–16.6)

    public function testContrastAuditReproducesEverySpecRow(): void
    {
        $audit = sheetsContrastAudit();
        foreach (self::SKINS as $i => $slug) {
            $rows = array_column($audit[$slug], null, 'pair');
            foreach (self::SPEC_CONTRAST as $pair => $ratios) {
                $this->assertArrayHasKey($pair, $rows, "$slug $pair");
                $this->assertEqualsWithDelta($ratios[$i], $rows[$pair]['ratio'], 0.011, "$slug $pair");
                $this->assertTrue($rows[$pair]['ok'], "$slug $pair passes");
            }
            $surface = sheetsCompositeOver(sheetsSkinTokens($slug)['sheet-bg-surface'], '#ffffff');
            $pct = (float)sheetsSkinTokens($slug)['sheet-opt-fill-pct'];
            foreach (self::SPEC_CHIPS[$slug] as $k => [$tint, $text, $border, $range]) {
                $slot = $k + 1;
                $this->assertSame($tint, sheetsMixHex(sheetsSkinTokens($slug)["sheet-opt-$slot"], $pct, $surface), "$slug opt-$slot tint");
                $this->assertEqualsWithDelta($text, $rows["text-primary / opt-$slot tint"]['ratio'], 0.011, "$slug chip $slot text");
                $this->assertEqualsWithDelta($border, $rows["opt-$slot / bg-surface"]['ratio'], 0.011, "$slug chip $slot border");
                $this->assertEqualsWithDelta($range, $rows["opt-$slot / range-bg"]['ratio'], 0.011, "$slug chip $slot range");
            }
        }
        $share = array_column($audit['share'], null, 'pair');
        foreach (self::SPEC_SHARE as $pair => $ratio) {
            $this->assertEqualsWithDelta($ratio, $share[$pair]['ratio'], 0.011, $pair);
        }
        $this->assertSame([], sheetsContrastAuditFailures());
    }

    public function testContrastAuditFailsBelowTargetAndOnBrokenTokens(): void
    {
        $dir = $this->tmpDir . '/skins';
        mkdir($dir);
        foreach (self::SKINS as $slug) {
            copy(sheetsSkinCssPath($slug), "$dir/$slug.css");
        }
        // Obsidian with the pre-fix Docs value fails text-muted / range-bg (4.13, §16.5).
        file_put_contents("$dir/obsidian.css", str_replace('--sheet-row-selected-bg: #231f18', '--sheet-row-selected-bg: #2d281f', (string)file_get_contents("$dir/obsidian.css")));
        // Hey loses its surface token entirely.
        file_put_contents("$dir/hey.css", str_replace('--sheet-bg-surface: #ffffff;', '', (string)file_get_contents("$dir/hey.css")));
        // Brutalist's focus outline has no colour.
        file_put_contents("$dir/brutalist.css", str_replace('--sheet-focus-outline: 3px solid #000000', '--sheet-focus-outline: 3px solid', (string)file_get_contents("$dir/brutalist.css")));
        $share = $this->tmpDir . '/share.css';
        file_put_contents($share, ':root { --share-text: #cccccc; --share-surface: #ffffff; }');
        $fails = sheetsContrastAuditFailures($dir, $share);
        $pairs = array_map(static fn(array $f): string => $f['skin'] . ': ' . $f['pair'], $fails);
        $this->assertContains('obsidian: text-muted / range-bg', $pairs);
        $this->assertContains('hey: tokens: missing --sheet-bg-surface', $pairs);
        $this->assertContains('brutalist: tokens: --sheet-focus-ring / --sheet-focus-outline has no colour', $pairs);
        $this->assertContains('share: --share-text / --share-surface', $pairs);
        $this->assertContains('share: --share-muted / --share-bg', $pairs, 'missing share tokens fail');
        $row = array_values(array_filter($fails, static fn(array $f): bool => $f['pair'] === 'text-muted / range-bg' && $f['skin'] === 'obsidian'))[0];
        $this->assertEqualsWithDelta(4.13, $row['ratio'], 0.011);
    }

    public function testColourHelpers(): void
    {
        $this->assertSame('#aabbcc', sheetsNormalizeHex('ABC'));
        $this->assertSame('#0047ff', sheetsNormalizeHex(' #0047FF '));
        $this->assertNull(sheetsNormalizeHex('#12345'));
        $this->assertEqualsWithDelta(21.0, sheetsContrastRatio('#000', '#fff'), 0.001);
        $this->assertEqualsWithDelta(sheetsContrastRatio('#0047ff', '#ffffff'), sheetsContrastRatio('#ffffff', '#0047ff'), 1e-9);
        $this->assertSame('#ededec', sheetsCompositeOver('rgba(26,24,20,.08)', '#ffffff'));
        $this->assertSame('#1a1814', sheetsCompositeOver('rgb(26,24,20)', '#ffffff'));
        $this->assertSame('#dbe5ff', sheetsMixHex('#0047ff', 14, '#ffffff'));
        $this->assertSame('#e8a838', sheetsFocusRingColor('0 0 0 2px #e8a838'));
        $this->assertSame('#0047ff', sheetsFocusRingColor('0 0 0 3px #e8f0ff, 0 0 0 5px #0047ff'));
        $this->assertNull(sheetsFocusRingColor('none'));
        $this->assertSame('#c8c8c6', sheetsResolveToken(['sheet-a' => 'var(--sheet-b)', 'sheet-b' => '#c8c8c6'], 'sheet-a'));
        $this->assertNull(sheetsResolveToken(['sheet-a' => 'var(--sheet-a)'], 'sheet-a'), 'loops are cut');
        $this->assertNull(sheetsResolveToken([], 'sheet-a'));
        foreach ([fn () => sheetsCompositeOver('hsl(1,2%,3%)', '#ffffff'), fn () => sheetsContrastRatio('nope', '#fff'), fn () => sheetsCompositeOver('rgba(1,2,3,.5)', 'nope')] as $bad) {
            try {
                $bad();
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testShareAccentValidationUsesTheContrastFunction(): void
    {
        $this->assertSame('#0047ff', sheetsValidateShareAccent('#0047FF'));
        $this->assertSame('#1a1814', sheetsValidateShareAccent('1a1814'));
        foreach (['#ffff00' => '4.5:1', 'blue' => 'hex colour', '#e8a838' => '2.'] as $bad => $msg) {
            try {
                sheetsValidateShareAccent($bad);
                $this->fail("$bad should be rejected");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($msg, $e->getMessage());
            }
        }
        $this->assertSame('#2b4c7e', sheetsSetShareAccent('#2B4C7E', $this->db));
        $this->assertSame('#2b4c7e', sheetsShareAccent($this->db), 'the share page reads the saved accent');
    }

    public function testContrastCheckCli(): void
    {
        $tool = __DIR__ . '/../../../tools/contrast-check.php';
        [$code, $out] = $this->runPhp($tool);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('0 below target', $out);
        $this->assertStringContainsString('PASS', $out);
        $this->assertStringContainsString('Lowest text 4.56:1 (brutalist: warn / range-bg)', $out);
        $this->assertStringContainsString('lowest UI 3.17:1 (ledger: grid-line / range-bg)', $out);

        $dir = $this->tmpDir . '/bad';
        mkdir($dir);
        foreach (self::SKINS as $slug) {
            copy(sheetsSkinCssPath($slug), "$dir/$slug.css");
        }
        file_put_contents("$dir/ledger.css", str_replace('--sheet-grid-line: #8a8173', '--sheet-grid-line: #c8c0b0', (string)file_get_contents("$dir/ledger.css")));
        [$code, $out] = $this->runPhp($tool, ['--skins-dir=' . $dir, '--quiet']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('FAIL', $out);
        $this->assertStringContainsString('[ledger]', $out);
        [$code] = $this->runPhp($tool, ['--skins-dir=' . $this->tmpDir . '/missing']);
        $this->assertSame(2, $code);
        [$code] = $this->runPhp($tool, ['--share-css=' . $this->tmpDir . '/missing.css']);
        $this->assertSame(2, $code);
        [$code, $out] = $this->runPhp($tool, ['--help']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Usage', $out);
    }

    // ------------------------------------------------------------ context, nav, helpers (§2)

    public function testCompanionContextHasExactlyTheSpecKeys(): void
    {
        $ctx = sheetsCompanionContext(['page' => 'workbook', 'workbook_id' => '7', 'workbook_version' => 42, 'table_id' => 19, 'row_id' => 311,
            'column_id' => 88, 'filter_active' => true, 'focused_proposal_id' => null, 'cell' => 'secret', 'a1' => 'C7', 'name' => 'Amount']);
        $this->assertSame(self::CONTEXT_KEYS, array_keys($ctx));
        $this->assertSame(['page' => 'workbook', 'workbook_id' => 7, 'workbook_version' => 42, 'table_id' => 19, 'row_id' => 311, 'column_id' => 88,
            'filter_active' => true, 'focused_proposal_id' => null], $ctx);
        $empty = sheetsCompanionContext(['page' => 'login', 'workbook_id' => '0', 'filter_active' => 'yes', 'row_id' => -3]);
        $this->assertSame(self::CONTEXT_KEYS, array_keys($empty));
        $this->assertNull($empty['page']);
        $this->assertNull($empty['workbook_id']);
        $this->assertNull($empty['row_id']);
        $this->assertFalse($empty['filter_active'], 'filter_active is a strict boolean');
        $this->assertStringNotContainsString('secret', sheetsCompanionContextAttr(['cell' => 'secret']));
    }

    public function testNavItemsBadgeAndHelpers(): void
    {
        $this->assertSame(['Sheets', 'Proposals', 'Agents', 'Settings'], array_column(sheetsNavItems(), 'label'));
        foreach (['sheets', 'workbook', 'import', 'history'] as $p) {
            $this->assertSame('sheets', sheetsNavKeyForPage($p));
        }
        $this->assertSame('settings', sheetsNavKeyForPage('settings'));
        $this->assertNull(sheetsNavKeyForPage('login'));
        $this->assertStringContainsString(' hidden>', sheetsProposalsBadge(0));
        $this->assertStringNotContainsString('>0<', sheetsProposalsBadge(0), 'never renders "0"');
        $this->assertStringNotContainsString('>0<', sheetsProposalsBadge(-4));
        $this->assertStringContainsString('aria-label="3 pending">3</span>', sheetsProposalsBadge(3));
        $now = strtotime('2026-12-21T12:00:00Z');
        $this->assertSame('just now', sheetsRelativeTime('2026-12-21T11:59:30Z', $now));
        $this->assertSame('5 min ago', sheetsRelativeTime('2026-12-21T11:55:00Z', $now));
        $this->assertSame('3 h ago', sheetsRelativeTime('2026-12-21T09:00:00Z', $now));
        $this->assertSame('2 d ago', sheetsRelativeTime('2026-12-19T12:00:00Z', $now));
        $this->assertSame('2026-03-04', sheetsRelativeTime('2026-03-04T10:00:00Z', $now));
        $this->assertSame('—', sheetsRelativeTime(null));
        $this->assertSame('—', sheetsRelativeTime('not a date'));
        $this->assertSame('2026-03-04', sheetsShortDate('2026-03-04T23:00:00Z'));
        $this->assertSame('—', sheetsShortDate(''));
        $this->assertSame('—', sheetsTimeTag(null));
        $this->assertStringContainsString('datetime="2026-03-04T10:00:00Z"', sheetsTimeTag('2026-03-04T10:00:00Z'));
        $this->assertSame('/admin/index.php', sheetsSafeNextPath('//evil.example'));
        $this->assertSame('/admin/index.php', sheetsSafeNextPath("/x\r\nLocation: y"));
        $this->assertSame('/admin/index.php', sheetsSafeNextPath(['x']));
        $this->assertSame('/admin/settings.php?tab=share', sheetsSafeNextPath('/admin/settings.php?tab=share'));
        $this->assertSame([], sheetsUserLabels([0, -1], $this->db));
        $this->assertSame(0, sheetsPendingProposalCount(new PDO('sqlite::memory:')), 'unreadable -> 0');
    }

    public function testHeaderAttributesNavAndChrome(): void
    {
        $u = $this->admin('mark', ['skin_slug' => 'ledger']);
        $this->pendingProposal($u);
        $this->signIn($u);
        [$html] = $this->page('admin/index.php');
        $this->assertStringContainsString('<html lang="en" data-bs-theme="light" data-skin-comp="ledger">', $html);
        $this->assertStringContainsString('<body class="sheet-app" data-sheet-overlay="closed" data-sheet-mode="none" data-sheet-page="sheets">', $html);
        $this->assertSame(['page' => 'sheets', 'workbook_id' => null, 'workbook_version' => null, 'table_id' => null, 'row_id' => null, 'column_id' => null,
            'filter_active' => false, 'focused_proposal_id' => null], $this->contextFrom($html));
        // Nav: exactly Sheets · Proposals · Agents, a Search button, then Settings. No other nav items.
        preg_match_all('/data-nav="([a-z]+)"/', $html, $nav);
        $this->assertSame(['sheets', 'proposals', 'agents', 'settings'], $nav[1]);
        $this->assertMatchesRegularExpression('#<button type="button" class="btn[^"]*sheet-search-btn" id="sheet-search-btn" data-bs-toggle="modal" data-bs-target="\#cmdk-modal"[^>]*>Search <kbd[^>]*>⌘K</kbd></button>#u', $html);
        foreach (['Tables', 'History', 'Import', 'Trash', 'Recent', 'Shared'] as $forbidden) {
            $this->assertDoesNotMatchRegularExpression('/data-nav="[^"]*"[^>]*><span class="sheet-nav-label">' . $forbidden . '/', $html);
        }
        $this->assertStringContainsString('aria-label="1 pending">1</span>', $html, 'badge shows the pending count');
        $this->assertMatchesRegularExpression('/data-nav="sheets"[^>]*aria-current|aria-current="page" data-nav="sheets"/', $html);
        // Mobile chrome: bottom bar (Back disabled on Home, New submits the new-workbook form), Menu sheet, cmdk shell.
        $this->assertStringContainsString('<nav id="sheet-bottom-bar"', $html);
        $this->assertStringContainsString('<a data-bb="back" role="link" aria-disabled="true">', $html);
        $this->assertStringContainsString('<button type="submit" form="sheet-new-form" data-bb="new">', $html);
        $this->assertStringContainsString('data-bb="menu"', $html);
        $this->assertStringContainsString('data-pending-dot="1"', $html);
        $this->assertStringContainsString('id="sheet-menu-sheet"', $html);
        $this->assertStringContainsString('data-menu-skin>Skin: <a href="/admin/settings.php?tab=appearance">Ledger &amp; Ink</a>', $html);
        $this->assertStringContainsString('id="cmdk-modal"', $html);
        $this->assertStringContainsString('id="cmdk-input"', $html);
        $this->assertStringContainsString('id="sheet-toast" class="sheet-toast-stack" aria-live="polite"', $html);
        // Assets: the active skin's fonts only, Bootstrap bundle + shell.js, same-origin, no inline script, no bubble.
        $this->assertStringContainsString('href="/assets/fonts/ledger.css?v=', $html);
        $this->assertStringNotContainsString('/assets/fonts/hey.css', $html);
        $this->assertStringContainsString('<script src="/assets/vendor/bootstrap/5.3.3/bootstrap.bundle.min.js"></script>', $html);
        $this->assertStringContainsString('<script src="/assets/js/shell.js?v=', $html);
        $this->assertDoesNotMatchRegularExpression('#<script>#', $html, 'no inline scripts');
        $this->assertDoesNotMatchRegularExpression('#(src|href)="(https?:)?//#', $html, 'same-origin assets only');
        $this->assertStringNotContainsString('sheet-companion-bubble', $html);
        $this->assertStringNotContainsString(SHEETS_COMPANION_NAME, $html, 'no companion name in markup');

        // Obsidian via ?preview_skin= (admin): dark theme.
        [$html] = $this->page('admin/settings.php', 'GET', ['preview_skin' => 'obsidian']);
        $this->assertStringContainsString('<html lang="en" data-bs-theme="dark" data-skin-comp="obsidian">', $html);
        $this->assertSame('ledger', sheetsGetUserById($u['id'], $this->db)['skin_slug'], 'preview is never persisted');
    }

    public function testGridModeShellPagesAndPlaceholders(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $made = sheetsCreateWorkbookForUi($u['id'], null, $this->db);
        $wbId = $made['workbook']['id'];
        $cases = [
            ['admin/workbook.php', ['id' => $wbId], 'workbook', 'grid'],
            ['admin/import.php', ['mode' => 'workbook'], 'import', 'grid'],
            ['admin/history.php', ['wb' => $wbId], 'history', 'grid'],
            ['admin/proposals.php', [], 'proposals', 'none'],
            ['admin/agents.php', [], 'agents', 'none'],
            ['admin/settings.php', [], 'settings', 'none'],
        ];
        foreach ($cases as [$file, $get, $page, $mode]) {
            [$html, $redirect] = $this->page($file, 'GET', $get);
            $this->assertNull($redirect, $file);
            $this->assertStringContainsString('data-sheet-mode="' . $mode . '" data-sheet-page="' . $page . '"', $html, $file);
            $ctx = $this->contextFrom($html);
            $this->assertSame(self::CONTEXT_KEYS, array_keys($ctx), $file);
            $this->assertSame($page, $ctx['page'], $file);
            if ($page === 'workbook') {
                $this->assertStringContainsString('id="sheet-grid"', $html, 'the P5-2 grid lives on the workbook page only');
            } else {
                $this->assertStringNotContainsString('id="sheet-grid"', $html, 'no grid off the workbook page');
            }
            // No proposals exist here, so no page renders a proposal card (P5-3 cards are `article.sheet-proposal`).
            $this->assertStringNotContainsString('<article class="sheet-proposal"', $html, 'no proposal cards without proposals');
        }
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => $wbId]);
        // P5-2: A1 (first row, first column) is selected on load, so the context names its row and column.
        $firstRow = $this->db->query('SELECT id FROM sheet_rows WHERE table_id = ' . (int)$made['table']['id'] . ' ORDER BY sort_order, id LIMIT 1')->fetchColumn();
        $firstCol = $this->db->query('SELECT id FROM sheet_columns WHERE table_id = ' . (int)$made['table']['id'] . ' ORDER BY sort_order, id LIMIT 1')->fetchColumn();
        $this->assertSame(['page' => 'workbook', 'workbook_id' => $wbId, 'workbook_version' => 1, 'table_id' => $made['table']['id'],
            'row_id' => $firstRow === false ? null : (int)$firstRow, 'column_id' => $firstRow === false || $firstCol === false ? null : (int)$firstCol,
            'filter_active' => false, 'focused_proposal_id' => null], $this->contextFrom($html));
        $this->assertStringContainsString('<section id="sheet-workbook" class="sheet-page" data-workbook-id="' . $wbId . '" data-version="1">', $html);
        $this->assertStringContainsString('<h1 id="sheet-title" class="sheet-workbook-title">Untitled workbook</h1>', $html);
        $this->assertStringNotContainsString('sheet-trash-banner', $html);
        // §3.2: on the workbook page ＋ is labelled `Row` (appends a row and opens the record card).
        $this->assertMatchesRegularExpression('#<button type="button" data-bb="new" data-action="add-row">.*?Row</span></button>#s', $html);
        $this->assertStringContainsString('<a data-bb="back" href="/admin/index.php">', $html);
        [$html] = $this->page('admin/history.php', 'GET', ['wb' => $wbId]);
        $this->assertStringNotContainsString('data-bb="new"', $html, '＋ is hidden off Home and the workbook page');
        $this->assertSame($wbId, $this->contextFrom($html)['workbook_id']);
        [$html] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('data-proposals-count>0 waiting</p>', $html);
        $this->assertStringContainsString('No proposals waiting. Agents\' suggested changes show up here.', $html);

        // Trashed workbook: the muted "In Trash · Restore" banner.
        sheetsTrashWorkbook($wbId, $u['id'], null, $this->db);
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => $wbId]);
        $this->assertMatchesRegularExpression('#<div id="sheet-trash-banner" class="sheet-banner" role="status">\s*<span>In Trash</span>#', $html);
        $this->assertStringContainsString('<button type="submit" class="btn btn-link btn-sm p-0 align-baseline">Restore</button>', $html);
        [, $r] = $this->post('admin/index.php', ['action' => 'restore_workbook', 'workbook_id' => $wbId, 'return' => 'workbook']);
        $this->assertSame('/admin/workbook.php?id=' . $wbId, $r->location);

        // Unknown workbook -> 404 inside the shell.
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => 999]);
        $this->assertSame(404, $GLOBALS['__sheets_page_status']);
        $this->assertStringContainsString('That workbook does not exist.', $html);
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => 'x']);
        $this->assertSame(404, $GLOBALS['__sheets_page_status']);

        // Pending proposal counts (proposals on trashed workbooks are hidden).
        $p = $this->pendingProposal($u);
        [$html] = $this->page('admin/proposals.php', 'GET', ['wb' => $p['workbook_id']]);
        $this->assertStringContainsString('data-proposals-count>1 waiting</p>', $html);
        $this->assertSame($p['workbook_id'], $this->contextFrom($html)['workbook_id']);
        $this->pendingProposal($u);
        [$html] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('data-proposals-count>2 waiting</p>', $html);
        sheetsTrashWorkbook($p['workbook_id'], $u['id'], null, $this->db);
        $this->assertSame(1, sheetsPendingProposalCount($this->db));
    }

    // ------------------------------------------------------------ auth pages

    public function testUnauthenticatedAdminPagesRedirectToLogin(): void
    {
        foreach (['admin/index.php', 'admin/settings.php', 'admin/workbook.php', 'admin/import.php', 'admin/history.php', 'admin/proposals.php', 'admin/agents.php'] as $file) {
            [, $r] = $this->page($file, 'GET', ['tab' => 'share']);
            $this->assertNotNull($r, $file);
            $this->assertSame('/admin/login.php?next=' . rawurlencode('/' . $file . '?tab=share'), $r->location, $file);
        }
        // An agent session is never accepted by the admin pages.
        $this->signIn($this->agent());
        [, $r] = $this->page('admin/index.php');
        $this->assertStringStartsWith('/admin/login.php?next=', $r->location);
        [, $r] = $this->page('admin/logout.php');
        $this->assertNull($r, 'agents see the logout confirm (they hold a session)');
        $_SESSION = [];
        [, $r] = $this->page('admin/logout.php');
        $this->assertSame('/admin/login.php', $r->location);
    }

    public function testLoginPageCsrfSuccessFailureAndAgentRefusal(): void
    {
        sheetsSetSetting('default_skin_slug', 'brutalist', $this->db);
        $u = $this->user('mark');
        [$html, $r] = $this->page('admin/login.php');
        $this->assertNull($r);
        $this->assertStringContainsString('data-skin-comp="brutalist"', $html, 'sign-in uses the site default skin');
        $this->assertStringContainsString('name="csrf_token"', $html);
        $this->assertStringNotContainsString('id="sheet-bottom-bar"', $html);
        $this->assertStringNotContainsString('id="cmdk-modal"', $html);
        $this->assertSame(self::CONTEXT_KEYS, array_keys($this->contextFrom($html)));

        [$html] = $this->page('admin/login.php', 'POST', [], ['csrf_token' => 'forged', 'username' => 'mark', 'password' => 'password-123']);
        $this->assertSame(403, $GLOBALS['__sheets_page_status']);
        $this->assertStringContainsString('Your session expired', $html);
        $this->assertArrayNotHasKey('sheets_user_id', $_SESSION);

        [$html] = $this->post('admin/login.php', ['username' => '', 'password' => '']);
        $this->assertSame(400, $GLOBALS['__sheets_page_status']);
        [$html] = $this->post('admin/login.php', ['username' => 'mark', 'password' => 'wrong-password']);
        $this->assertSame(401, $GLOBALS['__sheets_page_status']);
        $this->assertStringContainsString('Invalid username or password.', $html);
        $this->assertStringContainsString('value="mark"', $html);

        $agent = $this->agent();
        $this->db->prepare('UPDATE users SET password_hash = :h WHERE id = :id')->execute([':h' => password_hash('agent-pass-123', PASSWORD_DEFAULT), ':id' => $agent['id']]);
        $this->post('admin/login.php', ['username' => 'scout', 'password' => 'agent-pass-123']);
        $this->assertSame(401, $GLOBALS['__sheets_page_status'], 'agents cannot use the HTML login');
        $this->assertArrayNotHasKey('sheets_user_id', $_SESSION);

        [, $r] = $this->post('admin/login.php', ['username' => 'mark', 'password' => 'password-123', 'next' => '/admin/settings.php?tab=share']);
        $this->assertSame(303, $r->status);
        $this->assertSame('/admin/settings.php?tab=share', $r->location);
        $this->assertSame($u['id'], $_SESSION['sheets_user_id']);
        $actions = $this->db->query("SELECT action FROM audit_logs WHERE action LIKE 'auth.%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['auth.login_failed', 'auth.login_failed', 'auth.login'], $actions);

        // Signed in -> the login page bounces to next; an agent session is signed out first.
        [, $r] = $this->page('admin/login.php', 'GET', ['next' => '//evil.example']);
        $this->assertSame('/admin/index.php', $r->location, 'no open redirect');
        $_SESSION['sheets_user_id'] = $agent['id'];
        [$html, $r] = $this->page('admin/login.php');
        $this->assertNull($r);
        $this->assertArrayNotHasKey('sheets_user_id', $_SESSION);
    }

    public function testMustChangePasswordForcesTheChangeStep(): void
    {
        $u = $this->user('newbie', ['must_change_password' => true]);
        [, $r] = $this->post('admin/login.php', ['username' => 'newbie', 'password' => 'password-123']);
        $this->assertSame('/admin/login.php?step=change-password&next=' . rawurlencode('/admin/index.php'), $r->location);
        [, $r] = $this->page('admin/index.php');
        $this->assertStringStartsWith('/admin/login.php?step=change-password&next=', $r->location, 'the shell is blocked');
        [$html] = $this->page('admin/login.php', 'GET', ['step' => 'change-password']);
        $this->assertStringContainsString('Choose a new password', $html);
        $this->post('admin/login.php', ['new_password' => 'brand-new-pass', 'confirm_password' => 'other-pass-123']);
        $this->assertSame(400, $GLOBALS['__sheets_page_status']);
        [$html] = $this->post('admin/login.php', ['new_password' => 'password-123', 'confirm_password' => 'password-123']);
        $this->assertStringContainsString('different from your current one', $html);
        [$html] = $this->post('admin/login.php', ['new_password' => 'short', 'confirm_password' => 'short']);
        $this->assertStringContainsString('at least 8 characters', $html);
        [, $r] = $this->post('admin/login.php', ['new_password' => 'brand-new-pass', 'confirm_password' => 'brand-new-pass']);
        $this->assertSame('/admin/index.php', $r->location);
        $this->assertFalse(sheetsGetUserById($u['id'], $this->db)['must_change_password']);
        $this->assertNotNull(sheetsVerifyPassword('newbie', 'brand-new-pass', $this->db));
        $this->assertContains('Password changed.', $this->flashes());
        [, $r] = $this->page('admin/index.php');
        $this->assertNull($r);
    }

    public function testLogoutRequiresPostAndCsrf(): void
    {
        $u = $this->user();
        $this->signIn($u);
        [$html, $r] = $this->page('admin/logout.php');
        $this->assertNull($r, 'a GET never signs out');
        $this->assertStringContainsString('Sign out?', $html);
        $this->assertSame($u['id'], $_SESSION['sheets_user_id']);
        [$html] = $this->page('admin/logout.php', 'POST', [], ['csrf_token' => 'forged']);
        $this->assertSame(403, $GLOBALS['__sheets_page_status']);
        $this->assertSame($u['id'], $_SESSION['sheets_user_id']);
        [, $r] = $this->post('admin/logout.php', []);
        $this->assertSame('/admin/login.php?signed_out=1', $r->location);
        $this->assertArrayNotHasKey('sheets_user_id', $_SESSION);
        [$html] = $this->page('admin/login.php', 'GET', ['signed_out' => '1']);
        $this->assertStringContainsString('You have been signed out.', $html);
    }

    // ------------------------------------------------------------ Home (§4)

    public function testHomeListsLiveWorkbooksAndTrashOnlyWhenNonEmpty(): void
    {
        $u = $this->user('mark');
        $this->signIn($u);
        [$html] = $this->page('admin/index.php');
        $this->assertStringContainsString('<h1 class="page-header__title">Sheets</h1>', $html);
        $this->assertStringContainsString('<p class="sheet-empty" data-empty="home">No workbooks yet.</p>', $html);
        $this->assertSame(2, substr_count($html, 'data-import-csv'), 'the two buttons repeat under the empty state');
        $this->assertStringNotContainsString('id="sheet-trash"', $html, 'no Trash section when empty');

        $older = sheetsCreateWorkbook(['title' => 'Older <b>book</b>'], $u['id'], $this->db);
        $this->db->exec("UPDATE workbooks SET updated_at = '2026-01-01T00:00:00Z' WHERE id = " . $older['id']);
        $newer = sheetsCreateWorkbookForUi($u['id'], 'Newer', $this->db)['workbook'];
        $bot = $this->agent();
        $this->db->prepare('UPDATE workbooks SET updated_by_user_id = :b WHERE id = :id')->execute([':b' => $bot['id'], ':id' => $older['id']]);
        $gone = $this->trashed($u, 'Gone');
        sheetsEnableShare($this->db, $u, $newer['id']);
        $this->pendingProposal($u);
        [$html] = $this->page('admin/index.php');
        $this->assertStringContainsString('<section id="sheet-home"', $html);
        $this->assertStringContainsString('<a class="btn btn-outline-secondary" href="/admin/import.php?mode=workbook" data-import-csv>Import CSV</a>', $html);
        $this->assertStringContainsString('<button type="submit" form="sheet-new-form" class="btn btn-primary" data-new-workbook aria-keyshortcuts="N">+ New workbook</button>', $html);
        $this->assertMatchesRegularExpression('#<th scope="col">Title</th>\s*<th[^>]*>Tables</th>\s*<th[^>]*>Updated</th>\s*<th[^>]*>By</th>#', $html);
        preg_match_all('/<tr class="sheet-wb-row" data-workbook-id="(\d+)"/', $html, $rows);
        $this->assertCount(3, $rows[1]);
        $this->assertSame((string)$older['id'], end($rows[1]), 'updated_at desc: the oldest last');
        $this->assertNotContains((string)$gone['id'], $rows[1], 'trashed workbooks are not in the table');
        $this->assertStringContainsString('<a class="sheet-row-link" href="/admin/workbook.php?id=' . $older['id'] . '">Older &lt;b&gt;book&lt;/b&gt;</a>', $html);
        $this->assertStringContainsString('<span class="sheet-by">Scout</span> <span class="sheet-agent-chip">Agent</span>', $html);
        $this->assertStringContainsString('<td class="sheet-col-num">1</td>', $html, 'Newer has one table');
        $this->assertStringContainsString('<td class="sheet-col-num">0</td>', $html, 'Older (API) has none');
        // No lease, proposal counts or share state on Home (outside the nav badge).
        $section = substr($html, (int)strpos($html, '<section id="sheet-home"'));
        $section = substr($section, 0, (int)strpos($section, '</section>'));
        foreach (['share', 'lease', 'editing', 'proposal'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $section);
        }
        // Trash: title · trashed date · Restore · Delete forever (confirm).
        $this->assertStringContainsString('<section id="sheet-trash"', $html);
        $this->assertStringContainsString('Trash (1)', $html);
        $this->assertStringContainsString('<tr class="sheet-trash-row" data-workbook-id="' . $gone['id'] . '">', $html);
        $this->assertMatchesRegularExpression('#data-confirm="Delete “Gone” forever\?[^"]*" data-confirm-label="Delete forever"#u', $html);
    }

    public function testRestoreAndDeleteForeverFromTrash(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $a = $this->trashed($u, 'Alpha');
        $b = $this->trashed($u, 'Beta');
        $this->db->exec("UPDATE workbooks SET trashed_at = '2026-01-01T00:00:00Z' WHERE id = " . $a['id']);
        [$html] = $this->page('admin/index.php');
        preg_match_all('/sheet-trash-row" data-workbook-id="(\d+)"/', $html, $m);
        $this->assertSame([(string)$b['id'], (string)$a['id']], $m[1], 'trashed_at desc');

        [, $r] = $this->post('admin/index.php', ['action' => 'restore_workbook', 'workbook_id' => $a['id']]);
        $this->assertSame('/admin/index.php', $r->location);
        $this->assertNull(sheetsRequireWorkbook($a['id'], true, $this->db)['trashed_at']);
        $this->assertContains('Restored “Alpha”.', $this->flashes());

        [, $r] = $this->post('admin/index.php', ['action' => 'delete_workbook', 'workbook_id' => $b['id']]);
        $this->assertNull(sheetsGetWorkbook($b['id'], true, $this->db), 'deleted forever');
        $this->assertContains('Deleted “Beta” forever.', $this->flashes());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'workbook.delete_forever'")->fetchColumn());
        // A live workbook cannot be deleted forever; a bad CSRF token changes nothing.
        unset($_SESSION['sheets_flash']);
        $this->post('admin/index.php', ['action' => 'delete_workbook', 'workbook_id' => $a['id']]);
        $this->assertNotNull(sheetsGetWorkbook($a['id'], true, $this->db));
        $this->assertContains('Move the workbook to Trash before deleting it forever.', $this->flashes());
        unset($_SESSION['sheets_flash']);
        $this->page('admin/index.php', 'POST', [], ['action' => 'new_workbook', 'csrf_token' => 'forged']);
        $this->assertContains('Your session expired. Please try again.', $this->flashes());
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM workbooks')->fetchColumn());
        unset($_SESSION['sheets_flash']);
        $this->post('admin/index.php', ['action' => 'bogus']);
        $this->assertContains('Unknown action.', $this->flashes());
        [$html] = $this->page('admin/index.php');
        $this->assertStringNotContainsString('id="sheet-trash"', $html, 'Trash disappears once empty');
        $this->assertStringContainsString('Unknown action.', $html, 'danger flashes render inline');
    }

    public function testPurgeWorkbookDomainRules(): void
    {
        $u = $this->user();
        $made = sheetsCreateWorkbookForUi($u['id'], 'Doomed', $this->db);
        $id = $made['workbook']['id'];
        try {
            sheetsPurgeWorkbook($id, $this->db);
            $this->fail('live workbooks cannot be purged');
        } catch (\SheetsConflictException $e) {
            $this->assertSame('workbook.not_trashed', $e->errorCode);
        }
        sheetsTrashWorkbook($id, $u['id'], null, $this->db);
        $before = sheetsPurgeWorkbook($id, $this->db);
        $this->assertSame('Doomed', $before['title']);
        foreach (['workbooks WHERE id', 'sheet_tables WHERE workbook_id', 'sheet_revisions WHERE workbook_id'] as $where) {
            $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM $where = $id")->fetchColumn(), $where);
        }
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM sheets_fts WHERE workbook_id = $id")->fetchColumn());
        $this->expectException(\SheetsNotFoundException::class);
        sheetsPurgeWorkbook($id, $this->db);
    }

    public function testNewWorkbookUiPathCreatesTheDefaultStructureButTheApiStaysEmpty(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $events = (int)$this->db->query('SELECT COUNT(*) FROM outbox_events')->fetchColumn();
        [, $r] = $this->post('admin/index.php', ['action' => 'new_workbook']);
        $wb = sheetsListWorkbooks([], $this->db)[0];
        $this->assertSame('/admin/workbook.php?id=' . $wb['id'] . '&new=1', $r->location, 'opens the workbook page');
        $this->assertSame('Untitled workbook', $wb['title']);
        $this->assertSame(1, $wb['version']);
        $full = sheetsGetWorkbookStructure($wb['id'], true, false, $this->db);
        $this->assertCount(1, $full['tables']);
        $this->assertSame('Table 1', $full['tables'][0]['name']);
        $this->assertSame('table-1', $full['tables'][0]['slug']);
        $this->assertSame([['Name', 'text', null]], array_map(static fn(array $c): array => [$c['name'], $c['col_type'], $c['formula']], $full['tables'][0]['columns']));
        $this->assertCount(1, $full['tables'][0]['rows'], 'one empty row');
        $this->assertSame([$full['tables'][0]['columns'][0]['id'] => ''], $full['tables'][0]['rows'][0]['cells'], 'the row is empty');
        $this->assertSame([1], array_map('intval', $this->db->query('SELECT version FROM sheet_revisions WHERE workbook_id = ' . $wb['id'])->fetchAll(PDO::FETCH_COLUMN)), 'exactly one revision, v1');
        $snap = json_decode((string)$this->db->query('SELECT snapshot_json FROM sheet_revisions WHERE workbook_id = ' . $wb['id'])->fetchColumn(), true);
        $this->assertStringContainsString('Table 1', json_encode($snap));
        $this->assertSame($events + 1, (int)$this->db->query('SELECT COUNT(*) FROM outbox_events')->fetchColumn(), 'one workbook.created event');
        $this->assertSame('workbook.created', $this->db->query('SELECT event_type FROM outbox_events ORDER BY id DESC LIMIT 1')->fetchColumn());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'workbook.create'")->fetchColumn());

        // Titled from the search query; slugs stay unique.
        $this->post('admin/index.php', ['action' => 'new_workbook', 'title' => 'Q4 pipeline']);
        $this->assertSame('Q4 pipeline', sheetsListWorkbooks([], $this->db)[0]['title']);
        $again = sheetsCreateWorkbookForUi($u['id'], null, $this->db);
        $this->assertSame('untitled-workbook-2', $again['workbook']['slug']);
        $this->assertSame([$again['column']['id'] => ''], $again['row']['cells']);
        $this->assertSame(1, $again['row']['version']);

        // The JSON API path (agents) still creates an EMPTY workbook (§0.4 B10).
        $api = sheetsCreateWorkbook(['title' => 'From API'], $u['id'], $this->db);
        $this->assertSame([], sheetsListTables($api['id'], $this->db));
    }

    // ------------------------------------------------------------ Settings (§12)

    public function testSettingsTabsAppearanceAndSkinSaves(): void
    {
        $admin = $this->admin('mark');
        $this->signIn($admin);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'nonsense']);
        preg_match_all('#<a class="nav-link[^"]*" href="(/admin/settings\.php\?tab=[a-z]+)"[^>]*>([^<]+)</a>#', $html, $tabs);
        $this->assertSame(['Appearance', 'Share Links', 'Webhooks'], $tabs[2]);
        $this->assertStringContainsString('href="/admin/settings.php?tab=appearance" aria-current="page"', $html, 'unknown tab -> Appearance');
        foreach (self::SKINS as $slug) {
            $this->assertStringContainsString('data-skin-card="' . $slug . '"', $html);
            $this->assertMatchesRegularExpression('~data-skin-preview="' . $slug . '" style="[^"]*--sheet-bg-surface:#[0-9a-f]{6}~', $html);
        }
        // The mini-preview: header letters, two rows, a chip, a number, the active outline, footer Sum, + and − diffs.
        foreach (['sheet-pv-letter', 'sheet-opt" data-slot="1"', 'sheet-pv-cell--active', '<span class="sheet-pv-label">Sum</span>', 'data-op="add"', 'data-op="del"', 'sheet-pv-num'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertSame(4 * 4, substr_count($html, 'class="sheet-pv-row'), 'header, two rows and the footer per card');
        $this->assertStringContainsString('id="settings-site-default"', $html, 'admins see the site default');
        $this->assertStringContainsString('data-sign-out>Sign out</button>', $html);

        [, $r] = $this->post('admin/settings.php', ['action' => 'save_skin', 'skin_slug' => 'brutalist']);
        $this->assertSame('/admin/settings.php?tab=appearance', $r->location);
        $this->assertSame('brutalist', sheetsGetUserById($admin['id'], $this->db)['skin_slug']);
        [$html] = $this->page('admin/settings.php');
        $this->assertStringContainsString('data-skin-comp="brutalist"', $html, 'the saved skin is applied');
        $this->assertStringContainsString('Skin set to Brutalist Signal.', $html, 'success toast');
        $this->post('admin/settings.php', ['action' => 'save_skin', 'skin_slug' => '']);
        $this->assertNull(sheetsGetUserById($admin['id'], $this->db)['skin_slug']);
        $this->post('admin/settings.php', ['action' => 'save_default_skin', 'default_skin_slug' => 'obsidian']);
        $this->assertSame('obsidian', sheetsGetDefaultSkin($this->db));
        [$html] = $this->page('admin/settings.php');
        $this->assertStringContainsString('data-bs-theme="dark" data-skin-comp="obsidian"', $html);
        unset($_SESSION['sheets_flash']);
        $this->post('admin/settings.php', ['action' => 'save_skin', 'skin_slug' => 'neon']);
        $this->assertContains('Unknown skin.', $this->flashes());

        // Members: own skin only.
        $member = $this->user('bob');
        $this->signIn($member);
        [$html] = $this->page('admin/settings.php');
        $this->assertStringNotContainsString('id="settings-site-default"', $html);
        $this->post('admin/settings.php', ['action' => 'save_default_skin', 'default_skin_slug' => 'hey']);
        $this->assertSame('obsidian', sheetsGetDefaultSkin($this->db));
        $this->assertContains('Only administrators can change this setting.', $this->flashes());
        unset($_SESSION['sheets_flash']);
        [, $r] = $this->page('admin/settings.php', 'POST', ['tab' => 'share'], ['action' => 'revoke_share', 'csrf_token' => 'forged']);
        $this->assertSame('/admin/settings.php?tab=share', $r->location);
        $this->assertContains('Your session expired. Please try again.', $this->flashes());
    }

    public function testSettingsShareLinksCopyTurnOffAndAccent(): void
    {
        $admin = $this->admin('mark');
        $this->signIn($admin);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringContainsString('data-empty="share"', $html);
        $wb = sheetsCreateWorkbookForUi($admin['id'], 'Shared book', $this->db)['workbook'];
        $share = sheetsEnableShare($this->db, $admin, $wb['id'], ['expires_in_hours' => 168]);
        $never = sheetsCreateWorkbookForUi($admin['id'], 'Forever', $this->db)['workbook'];
        sheetsEnableShare($this->db, $admin, $never['id']);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringContainsString('<tr data-share-workbook-id="' . $wb['id'] . '">', $html);
        $this->assertStringContainsString('data-copy-link="' . $share['share_url'] . '">Copy link</button>', $html);
        $this->assertStringContainsString('<td class="sheet-col-date">Never</td>', $html);
        $this->assertMatchesRegularExpression('#data-confirm="Turn off this share link\?[^"]*" data-confirm-label="Turn off"#', $html);
        $this->assertStringContainsString('value="#0047ff"', $html, 'default accent');
        $this->assertStringContainsString('6.28:1 on white', $html);

        [, $r] = $this->post('admin/settings.php', ['action' => 'revoke_share', 'workbook_id' => $wb['id']]);
        $this->assertSame('/admin/settings.php?tab=share', $r->location);
        $this->assertFalse(sheetsGetShare($this->db, $wb['id'])['active']);
        $this->assertContains('Share link turned off.', $this->flashes());
        unset($_SESSION['sheets_flash']);
        $this->post('admin/settings.php', ['action' => 'revoke_share', 'workbook_id' => $wb['id']]);
        $this->assertContains('That link was already off.', $this->flashes());

        // Accent below 4.5:1 is rejected with an inline error; nothing is saved.
        [, $r] = $this->post('admin/settings.php', ['action' => 'save_share_accent', 'share_accent' => '#ffcc00']);
        $this->assertSame('/admin/settings.php?tab=share', $r->location);
        $this->assertSame('#0047ff', sheetsShareAccent($this->db));
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringContainsString('aria-invalid="true"', $html);
        $this->assertMatchesRegularExpression('#<div class="sheet-field-error mt-1" id="share_accent_error" role="alert">Accent \#ffcc00 has 1\.\d\d:1 contrast against white; at least 4\.5:1 is required\.</div>#', $html);
        $this->assertStringContainsString('value="#ffcc00"', $html, 'the rejected value is kept');
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringNotContainsString('share_accent_error', $html, 'the error shows once');
        // Accepted.
        $this->post('admin/settings.php', ['action' => 'save_share_accent', 'share_accent' => '#2B4C7E']);
        $this->assertSame('#2b4c7e', sheetsShareAccent($this->db));
        $this->assertContains('Public page accent saved.', $this->flashes());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'settings.update'")->fetchColumn());

        $member = $this->user('bob');
        $this->signIn($member);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringContainsString('Only administrators can change it.', $html);
        $this->post('admin/settings.php', ['action' => 'save_share_accent', 'share_accent' => '#000000']);
        $this->assertSame('#2b4c7e', sheetsShareAccent($this->db));
    }

    public function testSettingsWebhooksCreateSecretOnceToggleTestDelete(): void
    {
        $admin = $this->admin('mark');
        $this->signIn($admin);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringContainsString('data-empty="webhooks"', $html);
        foreach (SHEETS_OUTBOX_EVENTS as $ev) {
            $this->assertStringContainsString('value="' . $ev . '"', $html, "event $ev is offered");
        }
        [, $r] = $this->post('admin/settings.php', ['action' => 'create_webhook', 'name' => 'CRM', 'url' => 'https://hooks.example.com/sheets',
            'events' => ['workbook.created', 'proposal.submitted'], 'is_active' => '1']);
        $this->assertSame('/admin/settings.php?tab=webhooks', $r->location);
        $row = $this->db->query('SELECT * FROM webhooks')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('["workbook.created","proposal.submitted"]', $row['events_json']);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringContainsString('id="webhook-secret"', $html);
        $this->assertStringContainsString($row['secret'], $html, 'secret shown once');
        $this->assertStringContainsString('<span class="sheet-status-pill" data-state="none"', $html);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringNotContainsString($row['secret'], $html, '... and never again');
        $this->assertStringNotContainsString('id="webhook-secret"', $html);

        $this->post('admin/settings.php', ['action' => 'toggle_webhook', 'webhook_id' => $row['id']]);
        $this->assertSame(0, (int)$this->db->query('SELECT is_active FROM webhooks')->fetchColumn());
        $this->assertContains('Webhook paused.', $this->flashes());
        $this->post('admin/settings.php', ['action' => 'toggle_webhook', 'webhook_id' => $row['id'], 'is_active' => '1']);
        $this->assertSame(1, (int)$this->db->query('SELECT is_active FROM webhooks')->fetchColumn());

        $sent = [];
        $GLOBALS['__sheets_http_sender'] = static function (string $url, array $headers, string $body) use (&$sent): array {
            $sent[] = [$url, $headers, $body];
            return ['status' => 204];
        };
        unset($_SESSION['sheets_flash']);
        $this->post('admin/settings.php', ['action' => 'test_webhook', 'webhook_id' => $row['id']]);
        $this->assertCount(1, $sent);
        $this->assertSame('webhook.test', json_decode($sent[0][2], true)['event']);
        $this->assertContains('X-Sheets-Event: webhook.test', $sent[0][1]);
        $this->assertContains('Test delivered (HTTP 204).', $this->flashes());
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertMatchesRegularExpression('#data-state="ok"[^>]*>\s*\d{4}-\d{2}-\d{2} · 204#u', $html);
        $GLOBALS['__sheets_http_sender'] = static fn(): array => ['status' => 500, 'error' => 'HTTP 500'];
        unset($_SESSION['sheets_flash']);
        $this->post('admin/settings.php', ['action' => 'test_webhook', 'webhook_id' => $row['id']]);
        $this->assertContains('Test failed: HTTP 500.', $this->flashes());
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringContainsString('data-state="error"', $html);

        $this->post('admin/settings.php', ['action' => 'delete_webhook', 'webhook_id' => $row['id']]);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM webhooks')->fetchColumn());
        unset($_SESSION['sheets_flash']);
        $this->post('admin/settings.php', ['action' => 'create_webhook', 'url' => 'ftp://nope']);
        $this->assertNotSame([], $this->flashes(), 'invalid URL is reported');
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM webhooks')->fetchColumn());
        $this->post('admin/settings.php', ['action' => 'create_webhook', 'url' => 'https://all.example.com/x']);
        $this->assertSame('["*"]', $this->db->query('SELECT events_json FROM webhooks')->fetchColumn(), 'no events ticked -> all');

        $this->signIn($this->user('bob'));
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringContainsString('Only administrators can manage webhooks.', $html);
        $this->assertStringNotContainsString('id="webhook-create"', $html);
    }

    public function testSharePageStaysSkinless(): void
    {
        $u = $this->admin('mark', ['skin_slug' => 'obsidian']);
        sheetsSetSetting('default_skin_slug', 'brutalist', $this->db);
        $made = sheetsCreateWorkbookForUi($u['id'], 'Public', $this->db);
        $share = sheetsEnableShare($this->db, $u, $made['workbook']['id']);
        $this->signIn($u);
        $res = sheetsShareHandleRequest($this->db, ['token' => $share['share_token'], 'preview_skin' => 'obsidian'], 'GET', '127.0.0.1');
        $this->assertSame(200, $res['status']);
        $this->assertStringNotContainsString('data-skin-comp', $res['body']);
        $this->assertStringNotContainsString('/assets/skins/', $res['body']);
        $this->assertStringNotContainsString('/assets/fonts/', $res['body']);
        $this->assertStringNotContainsString('sheets.css', $res['body']);
        $this->assertStringContainsString('<html lang="en" data-bs-theme="light" style="--share-accent:#0047ff">', $res['body']);
    }
}
