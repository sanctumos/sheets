<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;

final class SharePageTest extends TestCase
{
    private const UNAVAILABLE = "This link isn't available. It may have expired or been turned off.";

    private PDO $db;
    private array $alice;
    private array $wb;
    private int $deals;
    private int $notes;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__sheets_test_mode'] = true;
        require_once __DIR__ . '/../../../public/includes/share_page.php';
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $GLOBALS['__sheets_rate_limits'] = ['share_html' => 10000];
        $this->alice = sheetsCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'password-123'], $this->db);

        // Workbook "Pipeline": table "Deals" (sort_order 1) then "Notes".
        $this->wb = sheetsCreateWorkbook(['title' => 'Pipeline <Q3>'], $this->alice['id'], $this->db);
        $this->deals = sheetsCreateTable($this->wb['id'], ['name' => 'Deals', 'expected_version' => 1], $this->alice['id'], $this->db)['table']['id'];
        $v = 2;
        foreach ([
            ['name' => 'Name'],
            ['name' => 'Amount', 'col_type' => 'number', 'footer' => 'sum'],
            ['name' => 'Stage', 'col_type' => 'single_select', 'options' => [['label' => 'Lead', 'slot' => 1], ['label' => 'Won', 'slot' => 4]]],
            ['name' => 'Done', 'col_type' => 'checkbox', 'footer' => 'count'],
            ['name' => 'Close', 'col_type' => 'date', 'footer' => 'max'],
            ['name' => 'Ratio', 'col_type' => 'number', 'formula' => '= 10 / [Amount]'],
        ] as $def) {
            $v = sheetsCreateColumn($this->deals, $def + ['expected_version' => $v], $this->alice['id'], $this->db)['workbook']['version'];
        }
        foreach ([
            ['name' => 'Zed', 'amount' => '12000.50', 'stage' => 'Won', 'done' => '1', 'close' => '2026-03-04'],
            ['name' => '<script>alert(1)</script>', 'amount' => '0', 'stage' => 'Lead', 'done' => '0', 'close' => ''],
            ['name' => 'Alpha', 'amount' => '5', 'stage' => '', 'done' => '', 'close' => '2026-01-02'],
        ] as $r) {
            sheetsCreateRow($this->deals, ['cells' => $r], $this->alice['id'], $this->db);
        }
        $this->notes = sheetsCreateTable($this->wb['id'], ['name' => 'Notes', 'expected_version' => $v], $this->alice['id'], $this->db)['table']['id'];
        $v = sheetsRequireWorkbook($this->wb['id'], false, $this->db)['version'];
        sheetsCreateColumn($this->notes, ['name' => 'Body', 'expected_version' => $v], $this->alice['id'], $this->db);
        sheetsCreateRow($this->notes, ['cells' => ['body' => 'Second table text']], $this->alice['id'], $this->db);
        $this->token = sheetsEnableShare($this->db, $this->alice, $this->wb['id'])['share_token'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode'], $GLOBALS['__sheets_rate_limits']);
        parent::tearDown();
    }

    private function get(array $query, string $method = 'GET', string $ip = '203.0.113.7'): array
    {
        return sheetsShareHandleRequest($this->db, $query, $method, $ip);
    }

    /** @return list<list<string>> tbody rows as cell text (row-number column included) */
    private function bodyRows(string $html): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8">' . $html);
        $xp = new \DOMXPath($doc);
        $out = [];
        foreach ($xp->query('//table/tbody/tr') as $tr) {
            $cells = [];
            foreach ($xp->query('./td', $tr) as $td) {
                $cells[] = $td->textContent;
            }
            $out[] = $cells;
        }
        return $out;
    }

    private function assertShareHeaders(array $res): void
    {
        $h = $res['headers'];
        $this->assertSame('noindex, nofollow', $h['X-Robots-Tag']);
        $this->assertSame('no-referrer', $h['Referrer-Policy']);
        $this->assertSame('private, no-store', $h['Cache-Control']);
    }

    public function testLiveTokenRendersEveryColumnInStoredOrder(): void
    {
        $res = $this->get(['token' => $this->token]);
        $this->assertSame(200, $res['status']);
        $this->assertShareHeaders($res);
        $this->assertSame('text/html; charset=utf-8', $res['headers']['Content-Type']);
        $html = $res['body'];

        $this->assertStringContainsString('<html lang="en" data-bs-theme="light" style="--share-accent:#0047ff">', $html);
        $this->assertStringContainsString('<meta name="robots" content="noindex">', $html);
        $this->assertStringNotContainsString('data-skin-comp', $html);
        $this->assertStringNotContainsString('skins/', $html);
        $this->assertStringContainsString('assets/vendor/bootstrap/5.3.3/bootstrap.min.css', $html);
        $this->assertStringContainsString('assets/share.css', $html);
        $this->assertStringContainsString('assets/js/share.js', $html);
        $this->assertStringContainsString('<h1 class="share-title">Pipeline &lt;Q3&gt;</h1>', $html);
        $this->assertStringContainsString('<title>Pipeline &lt;Q3&gt;</title>', $html);
        $this->assertMatchesRegularExpression('/Updated <time datetime="[^"]+">\d{4}-\d{2}-\d{2}<\/time>/', $html);

        foreach (['Name', 'Amount', 'Stage', 'Done', 'Close', 'Ratio'] as $col) {
            $this->assertStringContainsString('<span class="share-sort-label">' . $col . '</span>', $html);
        }
        $this->assertSame(6, substr_count($html, '<button type="button" class="share-sort"'));
        $rows = $this->bodyRows($html);
        $this->assertCount(3, $rows);
        $this->assertSame(['1', '2', '3'], array_column($rows, 0), 'muted row numbers in stored order');
        $this->assertSame(['Zed', '<script>alert(1)</script>', 'Alpha'], array_column($rows, 1));

        // Number: stored value in the DOM for client-side grouping.
        $this->assertStringContainsString('<span class="share-num" data-share-num="12000.50">12000.50</span>', $html);
        // Checkbox: ✓ with hidden Yes; unchecked and empty = hidden No.
        $this->assertSame('✓Yes', $rows[0][4]);
        $this->assertSame('No', $rows[1][4]);
        $this->assertSame('No', $rows[2][4]);
        $this->assertStringContainsString('<span aria-hidden="true">✓</span><span class="visually-hidden">Yes</span>', $html);
        // Select chips by slot; an empty select is empty.
        $this->assertStringContainsString('<span class="share-chip share-chip--4">Won</span>', $html);
        $this->assertStringContainsString('<span class="share-chip share-chip--1">Lead</span>', $html);
        $this->assertSame('', $rows[2][3]);
        // Dates ISO.
        $this->assertSame('2026-03-04', $rows[0][5]);
        // Formula: stored values; the 10 / 0 error row is empty and no formula or error text leaks.
        $this->assertSame('0.00083329861256', $rows[0][6]);
        $this->assertSame('', $rows[1][6]);
        $this->assertSame('2', $rows[2][6]);
        $this->assertStringNotContainsString('[Amount]', $html);
        $this->assertStringNotContainsString('⚠', $html);
        $this->assertStringNotContainsString('Division', $html);

        // XSS: escaped, never raw.
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);

        // Tabs as links, the first table active; footer; no row ids, versions, authors, nav or proposals.
        $this->assertStringContainsString('<a class="share-tab is-active" href="share.php?token=' . $this->token . '&amp;t=deals" aria-current="page">Deals</a>', $html);
        $this->assertStringContainsString('<a class="share-tab" href="share.php?token=' . $this->token . '&amp;t=notes">Notes</a>', $html);
        $this->assertStringContainsString('<a class="share-download" href="share.php?token=' . $this->token . '&amp;t=deals&amp;format=csv" download>Download CSV</a>', $html);
        $this->assertStringContainsString('<span class="share-credit">Shared with Sanctum Sheets</span>', $html);
        $this->assertStringNotContainsString('row_id', $html);
        $this->assertStringNotContainsString('alice', $html);
        $this->assertStringNotContainsString('<nav', $html);
        $this->assertStringNotContainsString('share-cap', $html);
        $this->assertStringContainsString('data-share-canonical', $html, 'a missing t is rewritten client-side');

        // Footer aggregates over every stored row.
        $this->assertStringContainsString('<span class="share-foot-label">Sum</span> <span class="share-foot-value"><span class="share-num" data-share-num="12005.5">12005.5</span>', $html);
        $this->assertStringContainsString('<span class="share-foot-label">Checked</span> <span class="share-foot-value"><span class="share-num" data-share-num="1">1</span>', $html);
        $this->assertStringContainsString('<span class="share-foot-label">Max</span> <span class="share-foot-value">2026-03-04</span>', $html);
    }

    public function testTableParamSelectsTableAndUnknownFallsBackToFirst(): void
    {
        $html = $this->get(['token' => $this->token, 't' => 'notes'])['body'];
        $this->assertSame([['1', 'Second table text']], $this->bodyRows($html));
        $this->assertStringContainsString('aria-current="page">Notes</a>', $html);
        $this->assertStringNotContainsString('data-share-canonical', $html);
        $this->assertStringNotContainsString('share-foot-label', $html, 'no aggregate, no footer row');

        foreach (['nope', '', 'NOTES'] as $t) {
            $res = $this->get(['token' => $this->token, 't' => $t]);
            $this->assertSame(200, $res['status']);
            $this->assertStringContainsString('aria-current="page">Deals</a>', $res['body']);
            $this->assertStringContainsString('data-share-canonical="share.php?token=' . $this->token . '&amp;t=deals"', $res['body']);
        }
        $res = $this->get(['token' => $this->token, 't' => ['x']]);
        $this->assertStringContainsString('aria-current="page">Deals</a>', $res['body'], 'array t is ignored');

        // Another workbook's table slug never leaks across tokens.
        $other = sheetsCreateWorkbook(['title' => 'Secret'], $this->alice['id'], $this->db);
        $sid = sheetsCreateTable($other['id'], ['name' => 'Payroll', 'expected_version' => 1], $this->alice['id'], $this->db)['table']['id'];
        sheetsCreateColumn($sid, ['name' => 'Salary', 'expected_version' => 2], $this->alice['id'], $this->db);
        $html = $this->get(['token' => $this->token, 't' => 'payroll'])['body'];
        $this->assertStringNotContainsString('Payroll', $html);
        $this->assertStringNotContainsString('Salary', $html);
    }

    public function testRowCapRendersOneThousandWithShowingLine(): void
    {
        $tid = sheetsCreateTable($this->wb['id'], ['name' => 'Big', 'expected_version' => sheetsRequireWorkbook($this->wb['id'], false, $this->db)['version']], $this->alice['id'], $this->db)['table']['id'];
        sheetsCreateColumn($tid, ['name' => 'N', 'col_type' => 'number', 'expected_version' => sheetsRequireWorkbook($this->wb['id'], false, $this->db)['version']], $this->alice['id'], $this->db);
        $this->db->beginTransaction();
        $now = sheetsUtcNow();
        $colId = (int)$this->db->query("SELECT id FROM sheet_columns WHERE table_id = $tid")->fetchColumn();
        $ins = $this->db->prepare('INSERT INTO sheet_rows (table_id, sort_order, version, created_at, updated_at) VALUES (:t, :s, 1, :n, :n)');
        $cell = $this->db->prepare('INSERT INTO sheet_cells (row_id, column_id, value_text, created_at, updated_at) VALUES (:r, :c, :v, :n, :n)');
        for ($i = 1; $i <= 1001; $i++) {
            $ins->execute([':t' => $tid, ':s' => $i, ':n' => $now]);
            $cell->execute([':r' => (int)$this->db->lastInsertId(), ':c' => $colId, ':v' => (string)$i, ':n' => $now]);
        }
        $this->db->commit();

        $html = $this->get(['token' => $this->token, 't' => 'big'])['body'];
        $rows = $this->bodyRows($html);
        $this->assertCount(1000, $rows);
        $this->assertSame(['1', '1'], $rows[0]);
        $this->assertSame(['1000', '1000'], $rows[999]);
        $this->assertStringContainsString(
            '<p class="share-cap">Showing 1,000 of 1,001 rows · <a href="share.php?token=' . $this->token . '&amp;t=big&amp;format=csv" download>Download CSV</a></p>',
            $html
        );
        $csv = $this->get(['token' => $this->token, 't' => 'big', 'format' => 'csv']);
        $this->assertSame(1002, substr_count($csv['body'], "\r\n"), 'the CSV carries every row');
    }

    public function testIdenticalNotFoundForEveryUnavailableToken(): void
    {
        $expired = sheetsCreateWorkbook(['title' => 'Expired'], $this->alice['id'], $this->db);
        $expiredTok = sheetsEnableShare($this->db, $this->alice, $expired['id'], ['expires_in_hours' => 1])['share_token'];
        $this->db->prepare('UPDATE workbooks SET share_expires_at = :e WHERE id = :id')->execute([':e' => '2020-01-01T00:00:00Z', ':id' => $expired['id']]);

        $revoked = sheetsCreateWorkbook(['title' => 'Revoked'], $this->alice['id'], $this->db);
        $revokedTok = sheetsEnableShare($this->db, $this->alice, $revoked['id'])['share_token'];
        sheetsRevokeShare($this->db, $this->alice, $revoked['id']);

        $trashed = sheetsCreateWorkbook(['title' => 'Trashed'], $this->alice['id'], $this->db);
        $trashedTok = sheetsEnableShare($this->db, $this->alice, $trashed['id'])['share_token'];
        sheetsTrashWorkbook($trashed['id'], $this->alice['id'], null, $this->db);

        $cases = [
            'unknown' => ['token' => str_repeat('a', 32)],
            'expired' => ['token' => $expiredTok],
            'revoked' => ['token' => $revokedTok],
            'trashed' => ['token' => $trashedTok],
            'trashed csv' => ['token' => $trashedTok, 'format' => 'csv'],
            'malformed' => ['token' => 'bad token!'],
            'short' => ['token' => 'abc'],
            'missing' => [],
            'array' => ['token' => [$this->token]],
            'bad format' => ['token' => $this->token, 'format' => 'xlsx'],
        ];
        $first = null;
        foreach ($cases as $name => $q) {
            $res = $this->get($q);
            $this->assertSame(404, $res['status'], $name);
            $this->assertShareHeaders($res);
            $this->assertStringContainsString(self::UNAVAILABLE, $res['body'], $name);
            $this->assertStringContainsString('<meta name="robots" content="noindex">', $res['body']);
            $this->assertStringNotContainsString('data-skin-comp', $res['body']);
            $first ??= $res;
            $this->assertSame($first['body'], $res['body'], "$name body identical");
            $this->assertSame($first['headers'], $res['headers'], "$name headers identical");
        }
        $this->assertStringNotContainsString('Expired', $first['body']);
        $this->assertStringNotContainsString('share.js', $first['body']);
    }

    public function testCsvMatchesAdminExport(): void
    {
        // A guarded value, to prove the injection guard is the shipped one.
        sheetsCreateRow($this->deals, ['cells' => ['name' => '=HYPERLINK("x")', 'amount' => '-3']], $this->alice['id'], $this->db);
        $res = $this->get(['token' => $this->token, 'format' => 'csv']);
        $admin = sheetsExportCsv($this->deals, ['view' => 'all'], $this->db);
        $this->assertSame(200, $res['status']);
        $this->assertShareHeaders($res);
        $this->assertSame('text/csv; charset=utf-8', $res['headers']['Content-Type']);
        $this->assertSame('attachment; filename="pipeline-q3-deals.csv"', $res['headers']['Content-Disposition']);
        $this->assertSame($admin['body'], $res['body']);
        $this->assertSame((string)strlen($admin['body']), $res['headers']['Content-Length']);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $res['body']);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"x\"\")\",-3", $res['body']);

        $notes = $this->get(['token' => $this->token, 't' => 'notes', 'format' => 'CSV']);
        $this->assertSame('attachment; filename="pipeline-q3-notes.csv"', $notes['headers']['Content-Disposition']);
        $this->assertSame(sheetsExportCsv($this->notes, [], $this->db)['body'], $notes['body']);
        $unknown = $this->get(['token' => $this->token, 't' => 'nope', 'format' => 'csv']);
        $this->assertSame('attachment; filename="pipeline-q3-deals.csv"', $unknown['headers']['Content-Disposition'], 'unknown t -> first table');
    }

    public function testAccentSettingValidAndInvalid(): void
    {
        sheetsSetSetting('share_accent', '#1A7F37', $this->db);
        $this->assertStringContainsString('<html lang="en" data-bs-theme="light" style="--share-accent:#1a7f37">', $this->get(['token' => $this->token])['body']);
        $this->assertStringContainsString('style="--share-accent:#1a7f37"', $this->get(['token' => 'nope'])['body'], '404 uses the accent too');
        foreach (['red', '#fff', '#12345g', '"><script>', '#0047ff;color:red', ''] as $bad) {
            sheetsSetSetting('share_accent', $bad, $this->db);
            $this->assertSame('#0047ff', sheetsShareAccent($this->db), $bad);
        }
        sheetsSetSetting('share_accent', null, $this->db);
        $this->assertSame('#0047ff', sheetsShareAccent($this->db));
        $broken = new PDO('sqlite::memory:');
        $this->assertSame('#0047ff', sheetsShareAccent($broken), 'no settings table -> default');
    }

    public function testMethodsDbFailureAndRateLimit(): void
    {
        $res = $this->get(['token' => $this->token], 'POST');
        $this->assertSame(405, $res['status']);
        $this->assertSame('GET, HEAD', $res['headers']['Allow']);
        $this->assertShareHeaders($res);
        $this->assertSame(200, $this->get(['token' => $this->token], 'head')['status']);

        $down = sheetsShareHandleRequest(null, ['token' => $this->token], 'GET', '1.2.3.4');
        $this->assertSame(503, $down['status']);
        $this->assertShareHeaders($down);
        $this->assertStringContainsString('Please try again in a moment.', $down['body']);
        $this->assertStringNotContainsString('data-skin-comp', $down['body']);

        // A broken DB mid-request is 503, never an error message.
        $broken = new PDO('sqlite::memory:');
        $broken->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $res = sheetsShareHandleRequest($broken, ['token' => $this->token], 'GET', '1.2.3.4');
        $this->assertSame(503, $res['status']);
        $this->assertStringNotContainsString('SQLSTATE', $res['body']);

        $GLOBALS['__sheets_rate_limits'] = ['share_html' => 2];
        $this->assertSame(200, $this->get(['token' => $this->token], 'GET', '198.51.100.1')['status']);
        $this->assertSame(404, $this->get(['token' => 'nope'], 'GET', '198.51.100.1')['status']);
        $limited = $this->get(['token' => $this->token], 'GET', '198.51.100.1');
        $this->assertSame(429, $limited['status']);
        $this->assertShareHeaders($limited);
        $this->assertGreaterThanOrEqual(1, (int)$limited['headers']['Retry-After']);
        $this->assertSame(200, $this->get(['token' => $this->token], 'GET', '198.51.100.2')['status'], 'per IP');
        // No REMOTE_ADDR shares one "unknown" bucket.
        $this->get(['token' => $this->token], 'GET', '');
        $this->get(['token' => $this->token], 'GET', '');
        $this->assertSame(429, $this->get(['token' => $this->token], 'GET', '')['status']);
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM rate_limits WHERE bucket_key = 'share_html:unknown'")->fetchColumn());
    }

    public function testEmptyWorkbookAndEmptyTable(): void
    {
        $empty = sheetsCreateWorkbook(['title' => 'Empty'], $this->alice['id'], $this->db);
        $tok = sheetsEnableShare($this->db, $this->alice, $empty['id'])['share_token'];
        $this->db->exec("UPDATE workbooks SET title = '' WHERE id = " . (int)$empty['id']);
        $res = $this->get(['token' => $tok]);
        $this->assertSame(200, $res['status']);
        $this->assertStringContainsString('<h1 class="share-title">Untitled</h1>', $res['body']);
        $this->assertStringContainsString('This workbook has no tables yet.', $res['body']);
        $this->assertStringNotContainsString('share.js', $res['body']);
        $this->assertStringNotContainsString('Download CSV', $res['body']);
        $this->assertSame(404, $this->get(['token' => $tok, 'format' => 'csv'])['status']);

        sheetsCreateTable($empty['id'], ['name' => 'Blank', 'expected_version' => 1], $this->alice['id'], $this->db);
        $res = $this->get(['token' => $tok]);
        $this->assertStringContainsString('This table has no columns yet.', $res['body']);
        $this->assertStringContainsString('Download CSV', $res['body']);
    }

    public function testCellAndFooterHelpers(): void
    {
        $this->assertSame('', sheetsShareIsoDate(null));
        $this->assertSame('', sheetsShareIsoDate('not a date at all'));
        $this->assertSame('2026-12-18', sheetsShareIsoDate('2026-12-18T23:10:00Z'));
        $this->assertSame(2, sheetsShareDecimals('1.50'));
        $this->assertSame(0, sheetsShareDecimals('7'));
        $this->assertSame('abc', sheetsShareNumberHtml('abc'), 'a non-number is plain escaped text');
        $chip = sheetsShareCell(['col_type' => 'single_select'], 'Orphan', []);
        $this->assertSame('<span class="share-chip">Orphan</span>', $chip['html'], 'an unknown label gets a neutral chip');
        $this->assertSame('a &amp; b', sheetsShareCell(['col_type' => 'text'], 'a & b', [])['html']);
        $this->assertSame('', sheetsShareCell(['col_type' => 'number'], '', [])['html']);
        $this->assertSame('<td></td>', sheetsShareFooterCell(['col_type' => 'text'], null));
        $this->assertStringContainsString('<span class="share-foot-label">Min</span> <span class="share-foot-value"></span>',
            sheetsShareFooterCell(['col_type' => 'number'], ['aggregate' => 'min', 'value' => null]));
        $this->assertStringContainsString('<span class="share-foot-label">Count</span>',
            sheetsShareFooterCell(['col_type' => 'text'], ['aggregate' => 'count', 'value' => 3]));
        $this->assertSame('share.php?token=abc&t=x%20y&format=csv', sheetsShareHref('abc', 'x y', 'csv'));
        $this->assertSame('#0047ff', SHEETS_SHARE_DEFAULT_ACCENT);
    }
}
