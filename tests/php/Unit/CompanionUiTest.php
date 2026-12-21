<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;
use SheetsPageRedirect;

/**
 * P5-4: the companion UI (§14), rendered in-process. Default-off cases use the shipped constants; enabled cases flip
 * $GLOBALS['__sheets_companion_enabled'] / ['__sheets_companion_name'] (constants cannot be redefined).
 */
final class CompanionUiTest extends TestCase
{
    private const KEYS = ['page', 'workbook_id', 'workbook_version', 'table_id', 'row_id', 'column_id', 'filter_active', 'focused_proposal_id'];
    private const SECRET = 'CELL SECRET 9031';
    private const BUBBLE_PAGES = ['admin/index.php', 'admin/proposals.php', 'admin/agents.php', 'admin/settings.php'];

    private PDO $db;
    private string $publicDir;
    private array $admin;
    /** @var array{workbook:array,table:array,column:array,row:array} */
    private array $wb;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/proposals_ui.php';
        require_once __DIR__ . '/../../../public/includes/share_page.php';
        $GLOBALS['__sheets_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1'];
        $_GET = $_POST = [];
        unset($GLOBALS['__sheets_layout'], $GLOBALS['__sheets_page_status']);
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $this->publicDir = (string)realpath(__DIR__ . '/../../../public');
        $this->admin = sheetsCreateUser(['username' => 'mark', 'email' => 'mark@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
        $this->wb = sheetsCreateWorkbookForUi($this->admin['id'], 'Budget 2027', $this->db);
        sheetsUpdateRow($this->wb['row']['id'], ['expected_version' => 1, 'cells' => [$this->wb['column']['id'] => self::SECRET]], $this->admin['id'], $this->db);
        $_SESSION['sheets_user_id'] = $this->admin['id'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode'], $GLOBALS['__sheets_layout'], $GLOBALS['__sheets_page_status'],
            $GLOBALS['__sheets_companion_enabled'], $GLOBALS['__sheets_companion_name']);
        $_SESSION = $_SERVER = $_GET = $_POST = [];
        parent::tearDown();
    }

    private function enable(string $name = 'Zephyr'): void
    {
        $GLOBALS['__sheets_companion_enabled'] = true;
        $GLOBALS['__sheets_companion_name'] = $name;
    }

    /** @return array{0:string,1:int} html + status */
    private function page(string $file, array $get = []): array
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['QUERY_STRING'] = http_build_query($get);
        $_SERVER['REQUEST_URI'] = '/' . $file . ($get ? '?' . $_SERVER['QUERY_STRING'] : '');
        $_GET = $get;
        $_POST = [];
        unset($GLOBALS['__sheets_layout'], $GLOBALS['__sheets_page_status']);
        ob_start();
        try {
            include $this->publicDir . '/' . $file;
        } catch (SheetsPageRedirect $r) {
            ob_end_clean();
            $this->fail('unexpected redirect to ' . $r->location);
        }
        $out = (string)ob_get_clean();
        return [$out, (int)($GLOBALS['__sheets_page_status'] ?? 200)];
    }

    private function context(string $html): array
    {
        $this->assertSame(1, preg_match("/<main id=\"sheet-main\"[^>]*data-companion-context='([^']*)'/", $html, $m));
        return json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
    }

    /** @return list<array{0:string,1:string,2:?string}> [data-tab, label, aria-disabled] */
    private function drawerTabs(string $html): array
    {
        preg_match_all('#<button type="button" class="sheet-drawer__tab" role="tab" data-tab="([a-z]+)"[^>]*?(?: aria-disabled="(true)")?>([^<]*)</button>#', $html, $m, PREG_SET_ORDER);
        return array_map(static fn(array $x): array => [$x[1], html_entity_decode($x[3], ENT_QUOTES), $x[2] !== '' ? $x[2] : null], $m);
    }

    // ------------------------------------------------------------ flag + name

    public function testShippedDefaultsAreOffAndCompanion(): void
    {
        $this->assertFalse(SHEETS_COMPANION_ENABLED);
        $this->assertSame('Companion', SHEETS_COMPANION_NAME);
        $this->assertFalse(sheetsCompanionEnabled());
        $this->assertSame('Companion', sheetsCompanionName());
        $this->assertSame('Ask Companion', sheetsCompanionLabel());
        $this->assertSame('Zephyr', sheetsCompanionName('  Ask Zephyr '), 'a configured "Ask X" is reduced to X');
        $this->assertSame('Ask Zephyr', sheetsCompanionLabel('ask Zephyr'));
        $this->enable('Ask Nova');
        $this->assertTrue(sheetsCompanionEnabled());
        $this->assertSame(['Nova', 'Ask Nova'], [sheetsCompanionName(), sheetsCompanionLabel()]);
    }

    public function testDisabledRendersNoCompanionAnywhere(): void
    {
        foreach (self::BUBBLE_PAGES as $file) {
            [$html, $status] = $this->page($file);
            $this->assertSame(200, $status, $file);
            $this->assertStringNotContainsString('sheet-companion-bubble', $html, $file);
            $this->assertStringNotContainsString('Ask Companion', $html, $file);
            $this->assertStringNotContainsString('companion.js', $html, $file);
            $this->assertStringNotContainsString('sanctum-companion-shell', $html, $file);
            $this->assertStringNotContainsString('data-companion-mount', $html, $file);
            $this->assertStringNotContainsString('id="sheet-drawer"', $html, "$file: a workbook-less drawer only exists while the companion is on");
        }
        [$html] = $this->page('admin/workbook.php', ['id' => (string)$this->wb['workbook']['id']]);
        $this->assertSame([['row', 'Row', null], ['history', 'History', null], ['companion', 'Companion is off', 'true']], $this->drawerTabs($html));
        $this->assertStringContainsString('<p class="sheet-muted mb-0">Companion is off.</p>', $html);
        $this->assertStringNotContainsString('sheet-companion-bubble', $html);
        $this->assertStringNotContainsString('Ask Companion', $html);

        [$html, $status] = $this->page('admin/companion.php');
        $this->assertSame(404, $status, 'companion.php 404s while disabled');
        $this->assertStringContainsString('Not found', $html);
        $this->assertStringNotContainsString('data-companion-mount', $html);
    }

    public function testEnabledBubbleOnlyOnTheFourPagesWithConfiguredLabel(): void
    {
        $this->enable('Zephyr');
        $bubble = '<button type="button" class="sheet-companion-bubble" aria-label="Ask Zephyr" title="Ask Zephyr" aria-controls="sheet-drawer" aria-keyshortcuts="/" data-attention="0">';
        foreach (self::BUBBLE_PAGES as $file) {
            [$html, $status] = $this->page($file);
            $this->assertSame(200, $status, $file);
            $this->assertSame(1, substr_count($html, 'class="sheet-companion-bubble"'), $file);
            $this->assertStringContainsString($bubble, $html, $file);
            // The one drawer, 3 tabs, opens on the companion tab; Row and History are aria-disabled without a workbook.
            $this->assertSame(1, substr_count($html, 'id="sheet-drawer"'), $file);
            $this->assertSame([['row', 'Row', 'true'], ['history', 'History', 'true'], ['companion', 'Zephyr', null]], $this->drawerTabs($html), $file);
            $this->assertStringContainsString('data-drawer-tab="companion"', $html, $file);
            $this->assertStringContainsString('<div class="sheet-companion-mount" data-companion-mount data-companion-mode="drawer" data-companion-name="Zephyr"></div>', $html, $file);
            $this->assertStringNotContainsString('Companion is off', $html, $file);
            $this->assertStringNotContainsString('Ask Companion', $html, $file);
            // Assets: the vendored CSS + the companion.js ES module, same-origin, never inline.
            $this->assertStringContainsString('<link rel="stylesheet" href="/assets/vendor/sanctum-companion-shell/css/companion.css?v=', $html, $file);
            $this->assertStringContainsString('<script type="module" src="/assets/js/companion.js?v=', $html, $file);
            $this->assertDoesNotMatchRegularExpression('#<script>#', $html, 'no inline scripts');
            $this->assertDoesNotMatchRegularExpression('#(src|href)="(https?:)?//#', $html, 'same-origin assets only');
            $this->assertSame(self::KEYS, array_keys($this->context($html)), $file);
        }
        // Grid pages: never a bubble (the workbook's companion is the drawer's third tab).
        [$html] = $this->page('admin/workbook.php', ['id' => (string)$this->wb['workbook']['id']]);
        $this->assertStringNotContainsString('sheet-companion-bubble', $html);
        $this->assertStringContainsString('data-sheet-mode="grid"', $html);
        $this->assertSame([['row', 'Row', null], ['history', 'History', null], ['companion', 'Zephyr', null]], $this->drawerTabs($html));
        $this->assertSame(1, substr_count($html, 'id="sheet-drawer"'));
        $this->assertStringContainsString('data-companion-mode="drawer" data-companion-name="Zephyr"', $html);
        $this->assertStringContainsString('<script src="/assets/js/grid.js?v=', $html, 'classic page scripts still load');
        $this->assertStringContainsString('<script type="module" src="/assets/js/companion.js?v=', $html);
        foreach ([['admin/import.php', ['mode' => 'workbook']], ['admin/history.php', ['wb' => (string)$this->wb['workbook']['id']]]] as [$file, $get]) {
            [$html] = $this->page($file, $get);
            $this->assertStringNotContainsString('sheet-companion-bubble', $html, $file);
            $this->assertStringContainsString('data-sheet-mode="grid"', $html, $file);
        }
        // /share.php: no bubble, no companion assets.
        $token = sheetsEnableShare($this->db, $this->admin, $this->wb['workbook']['id'])['share_token'];
        $share = sheetsShareHandleRequest($this->db, ['token' => $token], 'GET', '203.0.113.9');
        $this->assertSame(200, $share['status']);
        foreach (['sheet-companion', 'companion.js', 'Zephyr', 'data-companion'] as $needle) {
            $this->assertStringNotContainsString($needle, $share['body']);
        }
    }

    public function testCompanionPageIsAColumnWithNoBubbleNoBottomBarAndOnlyTheEightKeys(): void
    {
        $this->enable('Zephyr');
        [$html, $status] = $this->page('admin/companion.php');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<title>Ask Zephyr · Sheets</title>', $html);
        $this->assertStringContainsString('<h1 class="page-header__title">Ask Zephyr</h1>', $html);
        $this->assertStringContainsString('<div id="sheet-companion-app" class="sheet-companion-mount" data-companion-mount data-companion-mode="page" data-companion-name="Zephyr"></div>', $html);
        $this->assertSame(1, substr_count($html, 'data-companion-mount'), 'only the page chat mounts here');
        $this->assertStringNotContainsString('sheet-companion-bubble', $html);
        $this->assertStringNotContainsString('id="sheet-bottom-bar"', $html);
        $this->assertStringNotContainsString('id="sheet-drawer"', $html);
        $this->assertStringContainsString('sheet-app--no-bottom-bar', $html);
        $this->assertStringContainsString('class="sheet-page sheet-companion-page"', $html);
        $this->assertStringContainsString('id="sheet-menu-sheet"', $html, 'same nav (Menu sheet still reachable)');
        $this->assertStringContainsString('class="navbar navbar-expand sheet-navbar"', $html);
        $this->assertSame(array_replace(array_fill_keys(self::KEYS, null), ['page' => 'companion', 'filter_active' => false]), $this->context($html));

        // ⤢ Expand hand-off: only the eight locked keys survive; `page` becomes companion; content never lands.
        $ctx = json_encode(['page' => 'workbook', 'workbook_id' => $this->wb['workbook']['id'], 'row_id' => $this->wb['row']['id'],
            'filter_active' => true, 'cell' => self::SECRET, 'a1' => 'B7', 'column_name' => 'Name']);
        [$html] = $this->page('admin/companion.php', ['ctx' => $ctx]);
        $decoded = $this->context($html);
        $this->assertSame(self::KEYS, array_keys($decoded));
        $this->assertSame(['companion', $this->wb['workbook']['id'], $this->wb['row']['id'], true],
            [$decoded['page'], $decoded['workbook_id'], $decoded['row_id'], $decoded['filter_active']]);
        $this->assertStringNotContainsString(self::SECRET, $html);
        $this->assertStringNotContainsString('B7', $html);
        // Garbage / oversize ctx is ignored.
        [$html] = $this->page('admin/companion.php', ['ctx' => str_repeat('x', 2100)]);
        $this->assertSame('companion', $this->context($html)['page']);
    }

    public function testContextOnEveryPageHasExactlyEightKeysAndNoCellContent(): void
    {
        $this->enable('Zephyr');
        $pages = array_merge(array_map(static fn(string $f): array => [$f, []], self::BUBBLE_PAGES), [
            ['admin/workbook.php', ['id' => (string)$this->wb['workbook']['id']]],
            ['admin/companion.php', []],
        ]);
        foreach ($pages as [$file, $get]) {
            [$html] = $this->page($file, $get);
            $ctx = $this->context($html);
            $this->assertSame(self::KEYS, array_keys($ctx), $file);
            $this->assertIsBool($ctx['filter_active'], $file);
            preg_match("/data-companion-context='([^']*)'/", $html, $m);
            $this->assertStringNotContainsString(self::SECRET, html_entity_decode($m[1], ENT_QUOTES), $file);
            $this->assertStringNotContainsString('Name', html_entity_decode($m[1], ENT_QUOTES), "$file: no column names");
        }
        [$html] = $this->page('admin/workbook.php', ['id' => (string)$this->wb['workbook']['id']]);
        $ctx = $this->context($html);
        $this->assertSame([$this->wb['workbook']['id'], $this->wb['table']['id'], $this->wb['row']['id'], $this->wb['column']['id']],
            [$ctx['workbook_id'], $ctx['table_id'], $ctx['row_id'], $ctx['column_id']]);
    }

    // ------------------------------------------------------------ no hard-coded name

    /** Literal strings and inline HTML in a PHP file (comments excluded). */
    private function phpLiterals(string $path): string
    {
        $out = '';
        foreach (token_get_all((string)file_get_contents($path)) as $t) {
            if (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
                $out .= $t[1] . "\n";
            }
        }
        return $out;
    }

    public function testMarkupCssAndJsNeverHardCodeTheName(): void
    {
        $php = array_merge(
            [$this->publicDir . '/includes/layout.php', $this->publicDir . '/includes/companion_bridge.php'],
            glob($this->publicDir . '/admin/*.php') ?: []
        );
        foreach ($php as $path) {
            $lit = str_replace('Companion is off', '', $this->phpLiterals($path));
            $this->assertDoesNotMatchRegularExpression('/\bCompanion\b/', $lit, basename($path) . ': the name only comes from config');
            $this->assertStringNotContainsString('Zephyr', $lit, basename($path));
        }
        $css = array_merge([$this->publicDir . '/assets/css/sheets.css', $this->publicDir . '/assets/vendor/sanctum-companion-shell/css/companion.css'],
            glob($this->publicDir . '/assets/skins/*.css') ?: []);
        foreach ($css as $path) {
            $code = (string)file_get_contents($path);
            $this->assertStringNotContainsString('Companion', $code, basename($path));
            $this->assertStringNotContainsString('Zephyr', $code, basename($path));
            $this->assertDoesNotMatchRegularExpression('/content:\s*"[^"]*[A-Za-z]{3,}/', $code, basename($path) . ': no label text in CSS');
        }
        foreach (glob($this->publicDir . '/assets/js/*.js') ?: [] as $path) {
            $code = (string)file_get_contents($path);
            $this->assertDoesNotMatchRegularExpression('/[\'"`][^\'"`\n]*\bCompanion\b/', $code, basename($path) . ': no name in JS strings');
            $this->assertStringNotContainsString('Zephyr', $code, basename($path));
        }
        // The companion CSS uses --sheet-* tokens only (no hard-coded colours, no --doc-*).
        $c = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents($this->publicDir . '/assets/vendor/sanctum-companion-shell/css/companion.css'));
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b/i', $c);
        $this->assertDoesNotMatchRegularExpression('/\b(rgba?|hsla?)\(/i', $c);
        $this->assertStringNotContainsString('--doc-', $c);
        preg_match_all('/var\(--([a-z0-9-]+)/', $c, $m);
        $hey = array_keys(sheetsSkinTokens('hey'));
        foreach (array_unique($m[1]) as $var) {
            $this->assertMatchesRegularExpression('/^(sheet|c)-/', $var);
            if (str_starts_with($var, 'sheet-')) {
                $this->assertContains($var, $hey, "--$var is a declared skin token");
            }
        }
        // Rendered with a non-default name, the markup carries that name and never the default.
        $this->enable('Zephyr');
        [$html] = $this->page('admin/settings.php');
        $this->assertDoesNotMatchRegularExpression('/\bCompanion\b/', $html);
        $this->assertGreaterThanOrEqual(3, substr_count($html, 'Zephyr'));
    }

    public function testBubbleCssGeometryAndGuardrails(): void
    {
        $css = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents($this->publicDir . '/assets/css/sheets.css'));
        $this->assertStringContainsString('body[data-sheet-overlay="open"] .sheet-companion-bubble', $css);
        $this->assertStringContainsString('body[data-sheet-mode="grid"] .sheet-companion-bubble', $css);
        $this->assertMatchesRegularExpression('/\.sheet-companion-bubble \{[^}]*position: fixed;[^}]*right: 16px;[^}]*bottom: calc\(16px \+ var\(--sheet-bottom-bar-h\) \+ env\(safe-area-inset-bottom\)\);[^}]*width: 56px;[^}]*height: 56px;/s', $css);
        $this->assertMatchesRegularExpression('/@media \(min-width: 768px\) \{\s*\.sheet-companion-bubble \{\s*right: 24px;\s*bottom: 24px;/', $css);
        $this->assertMatchesRegularExpression('/\.sheet-companion-bubble\[data-attention="1"\]::after \{[^}]*background: var\(--sheet-danger\);/', $css);
        $this->assertMatchesRegularExpression('/prefers-reduced-motion: reduce\)[^@]*\.sheet-companion-bubble \{\s*transition: none !important;/s', $css);
        $this->assertDoesNotMatchRegularExpression('/@keyframes/', $css, 'no pulse');
        $this->assertMatchesRegularExpression('/\.sheet-companion-page \{[^}]*max-width: 760px;/', $css);
        // HEY stamps the bubble (a button), never the drawer tabs.
        $hey = (string)file_get_contents(sheetsSkinCssPath('hey'));
        $this->assertMatchesRegularExpression('/html\[data-skin-comp="hey"\] \.sheet-companion-bubble \{\s*border: 2px solid var\(--sheet-border-strong\);\s*box-shadow: var\(--sheet-shadow-sm\);/', $hey);
        $this->assertDoesNotMatchRegularExpression('/sheet-drawer__tab[^{]*\{[^}]*box-shadow/', $hey);
    }
}
