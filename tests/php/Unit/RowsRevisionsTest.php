<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use SanctumSheets\Tests\TestCase;

final class RowsRevisionsTest extends TestCase
{
    private PDO $db;
    private array $alice;
    private array $bob;
    private array $wb;
    private int $tid;
    /** @var array<string,array> slug => column */
    private array $cols = [];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__sheets_test_mode'] = true;
        $_GET = [];
        require_once __DIR__ . '/../../../public/includes/workbooks.php';
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $this->alice = sheetsCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'password-123'], $this->db);
        $this->bob = sheetsCreateUser(['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'password-123'], $this->db);

        // Workbook "Pipeline" with table "Deals" and one column of every type.
        $this->wb = sheetsCreateWorkbook(['title' => 'Pipeline'], $this->alice['id'], $this->db);
        $this->tid = sheetsCreateTable($this->wb['id'], ['name' => 'Deals', 'expected_version' => 1], $this->alice['id'], $this->db)['table']['id'];
        $v = 2;
        foreach ([
            ['name' => 'Name'],
            ['name' => 'Amount', 'col_type' => 'number'],
            ['name' => 'Close', 'col_type' => 'date'],
            ['name' => 'Done', 'col_type' => 'checkbox'],
            ['name' => 'Stage', 'col_type' => 'single_select', 'options' => [['label' => 'Lead', 'slot' => 1], ['label' => 'Won', 'slot' => 4]]],
            ['name' => 'Double', 'col_type' => 'number', 'formula' => '= [Amount] * 2'],
        ] as $def) {
            $out = sheetsCreateColumn($this->tid, $def + ['expected_version' => $v], $this->alice['id'], $this->db);
            $v = $out['workbook']['version'];
            $this->cols[$out['column']['slug']] = $out['column'];
        }
        $this->wb = sheetsRequireWorkbook($this->wb['id'], false, $this->db);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode']);
        $_GET = [];
        parent::tearDown();
    }

    private function throws(string $class, callable $fn): \Throwable
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e, $e->getMessage());
            return $e;
        }
        $this->fail("expected $class");
    }

    private function code(callable $fn): string
    {
        return $this->throws(\SheetsDomainException::class, $fn)->errorCode;
    }

    private function row(array $cells = [], ?int $user = null): array
    {
        return sheetsCreateRow($this->tid, ['cells' => $cells], $user ?? $this->alice['id'], $this->db);
    }

    private function wbVersion(): int
    {
        return sheetsRequireWorkbook($this->wb['id'], true, $this->db)['version'];
    }

    private function match(string $q): array
    {
        $s = $this->db->prepare('SELECT workbook_id, table_id, row_id FROM sheets_fts WHERE sheets_fts MATCH :q ORDER BY rowid');
        $s->execute([':q' => $q]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    // ------------------------------------------------------------ typed cells

    public static function validCells(): array
    {
        return [
            'text any' => ['name', "  multi\nline  ", "  multi\nline  "],
            'text int' => ['name', 12, '12'],
            'text max' => ['name', str_repeat('x', 10000), str_repeat('x', 10000)],
            'null empty' => ['amount', null, ''],
            'number empty' => ['amount', '', ''],
            'number neg int' => ['amount', '-12', '-12'],
            'number decimal' => ['amount', '3.5', '3.5'],
            'number trimmed' => ['amount', ' +7 ', '+7'],
            'number json int' => ['amount', 42, '42'],
            'number json float' => ['amount', 3.25, '3.25'],
            'number json float whole' => ['amount', 2.0, '2'],
            'number leading dot' => ['amount', '.5', '.5'],
            'date' => ['close', '2026-02-28', '2026-02-28'],
            'date leap' => ['close', '2028-02-29', '2028-02-29'],
            'date empty' => ['close', ' ', ''],
            'checkbox 1' => ['done', '1', '1'],
            'checkbox 0' => ['done', 0, '0'],
            'checkbox true' => ['done', true, '1'],
            'checkbox false' => ['done', false, '0'],
            'checkbox empty' => ['done', '', ''],
            'select' => ['stage', 'Won', 'Won'],
            'select empty' => ['stage', '', ''],
        ];
    }

    #[DataProvider('validCells')]
    public function testValidCellValuesAreStoredNormalised(string $slug, mixed $in, string $stored): void
    {
        $this->assertSame($stored, sheetsNormalizeCellValue($this->cols[$slug], $in));
        $r = $this->row([$slug => $in]);
        $this->assertSame($stored, $r['cells'][$this->cols[$slug]['id']]);
    }

    public static function invalidCells(): array
    {
        return [
            'text too long' => ['name', str_repeat('x', 10001)],
            'text array' => ['name', ['a']],
            'number letters' => ['amount', '12abc'],
            'number word' => ['amount', 'ten'],
            'number exponent' => ['amount', '1e5'],
            'number two dots' => ['amount', '1.2.3'],
            'number inf' => ['amount', INF],
            'number nan' => ['amount', NAN],
            'number bool' => ['amount', true],
            'number huge string' => ['amount', str_repeat('9', 65)],
            'date slashes' => ['close', '02/28/2026'],
            'date impossible' => ['close', '2026-02-30'],
            'date with time' => ['close', '2026-02-28T10:00'],
            'checkbox yes' => ['done', 'yes'],
            'checkbox 2' => ['done', 2],
            'select unknown' => ['stage', 'Lost'],
            'select case' => ['stage', 'won'],
            'select multi' => ['stage', 'Lead,Won'],
        ];
    }

    #[DataProvider('invalidCells')]
    public function testInvalidCellValuesAreRejected(string $slug, mixed $in): void
    {
        $e = $this->throws(\SheetsValidationException::class, fn () => $this->row([$slug => $in]));
        $this->assertSame('validation.invalid_cell', $e->errorCode);
        $this->assertSame($this->cols[$slug]['id'], $e->details['column_id']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM sheet_rows')->fetchColumn(), 'nothing written');
    }

    // ------------------------------------------------------------ rows

    public function testCreateRowAppendsWithEmptyCellsForEveryColumn(): void
    {
        $before = $this->wbVersion();
        $r1 = $this->row();
        $this->assertSame(1, $r1['version']);
        $this->assertSame(1, $r1['sort_order']);
        $this->assertSame(array_replace(array_fill_keys(array_column($this->cols, 'id'), ''), [$this->cols['double']['id'] => '0']), $r1['cells'], 'formula cell evaluated (empty Number is 0)');
        $r2 = $this->row(['name' => 'Acme', (string)$this->cols['amount']['id'] => '10'], $this->bob['id']);
        $this->assertSame(2, $r2['sort_order']);
        $this->assertSame('Acme', $r2['cells'][$this->cols['name']['id']]);
        $this->assertSame('10', $r2['cells'][$this->cols['amount']['id']]);
        $this->assertSame('20', $r2['cells'][$this->cols['double']['id']], 'formula column is evaluated and stored');

        $wb = sheetsRequireWorkbook($this->wb['id'], false, $this->db);
        $this->assertSame($before, $wb['version'], 'row writes never bump the workbook version');
        $this->assertSame($this->bob['id'], $wb['updated_by_user_id']);

        $this->assertSame('validation.unknown_column', $this->code(fn () => $this->row(['nope' => 'x'])));
        $this->assertSame('validation.unknown_column', $this->code(fn () => $this->row([99999 => 'x'])));
        $this->assertSame('validation.invalid_cells', $this->code(fn () => sheetsCreateRow($this->tid, ['cells' => 'x'], 1, $this->db)));
        $this->assertSame('table.not_found', $this->code(fn () => sheetsCreateRow(999, [], 1, $this->db)));

        $this->assertSame([$r1['id'], $r2['id']], array_column(sheetsListRows($this->tid, [], $this->db), 'id'));
        $this->assertSame([$r2['id']], array_column(sheetsListRows($this->tid, ['limit' => '1', 'offset' => '1'], $this->db), 'id'));
        $this->assertSame([$r1['id'], $r2['id']], array_column(sheetsListRows($this->tid, ['limit' => 99999], $this->db), 'id'));
        $this->assertNull(sheetsGetRow(999, $this->db));
        $this->assertSame('row.not_found', $this->code(fn () => sheetsRequireRow(999, $this->db)));
        $this->assertSame(0, $this->revisionCountSince($before), 'row writes do not cut revisions');
    }

    private function revisionCountSince(int $version): int
    {
        $s = $this->db->prepare('SELECT COUNT(*) FROM sheet_revisions WHERE workbook_id = :w AND version > :v');
        $s->execute([':w' => $this->wb['id'], ':v' => $version]);
        return (int)$s->fetchColumn();
    }

    public function testRowOptimisticLock(): void
    {
        $r = $this->row(['name' => 'Acme']);
        $wbBefore = sheetsRequireWorkbook($this->wb['id'], false, $this->db);
        $name = $this->cols['name']['id'];

        $this->assertSame('validation.missing_expected_version', $this->code(fn () => sheetsUpdateRow($r['id'], ['cells' => ['name' => 'X']], 1, $this->db)));
        $this->assertSame('validation.invalid_cells', $this->code(fn () => sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => []], 1, $this->db)));
        $this->assertSame('validation.invalid_cells', $this->code(fn () => sheetsUpdateRow($r['id'], ['expected_version' => 1], 1, $this->db)));

        $saved = sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => ['name' => 'Acme Corp', 'amount' => 5, 'done' => true]], $this->bob['id'], $this->db);
        $this->assertSame(2, $saved['version'], 'success bumps the row version');
        $this->assertSame('Acme Corp', $saved['cells'][$name]);
        $this->assertSame('1', $saved['cells'][$this->cols['done']['id']]);
        $wbAfter = sheetsRequireWorkbook($this->wb['id'], false, $this->db);
        $this->assertSame($wbBefore['version'], $wbAfter['version'], 'workbook version unchanged');
        $this->assertSame($this->bob['id'], $wbAfter['updated_by_user_id']);

        // Stale save: 409 with the live row; nothing overwritten.
        $c = $this->throws(\SheetsConflictException::class, fn () => sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => ['name' => 'Stale']], 1, $this->db));
        $this->assertSame('row.version_conflict', $c->errorCode);
        $this->assertSame(2, $c->extra['current_version']);
        $this->assertSame($r['id'], $c->extra['row']['id']);
        $this->assertSame(2, $c->extra['row']['version']);
        $this->assertSame('Acme Corp', $c->extra['row']['cells'][$name]);
        $this->assertSame(['expected_version' => 1, 'current_version' => 2], $c->details);
        $this->assertSame('Acme Corp', sheetsRequireRow($r['id'], $this->db)['cells'][$name]);

        // Invalid cell on a correct version: 400 and the version bump is rolled back.
        $this->assertSame('validation.invalid_cell', $this->code(fn () => sheetsUpdateRow($r['id'], ['expected_version' => 2, 'cells' => ['amount' => 'abc']], 1, $this->db)));
        $this->assertSame(2, sheetsRequireRow($r['id'], $this->db)['version']);
        $this->assertSame('row.not_found', $this->code(fn () => sheetsUpdateRow(999, ['expected_version' => 1, 'cells' => ['name' => 'x']], 1, $this->db)));
    }

    public function testTwoPeopleSavingDifferentRowsBothSucceed(): void
    {
        $a = $this->row(['name' => 'A']);
        $b = $this->row(['name' => 'B']);
        $wbv = $this->wbVersion();
        $sa = sheetsUpdateRow($a['id'], ['expected_version' => 1, 'cells' => ['name' => 'A2']], $this->alice['id'], $this->db);
        $sb = sheetsUpdateRow($b['id'], ['expected_version' => 1, 'cells' => ['name' => 'B2']], $this->bob['id'], $this->db);
        $this->assertSame([2, 2], [$sa['version'], $sb['version']]);
        $this->assertSame($wbv, $this->wbVersion());
        // A structural change elsewhere does not invalidate row versions either.
        sheetsUpdateTable($this->tid, ['name' => 'Deals 2', 'expected_version' => $wbv], 1, $this->db);
        $this->assertSame(3, sheetsUpdateRow($a['id'], ['expected_version' => 2, 'cells' => ['name' => 'A3']], 1, $this->db)['version']);
    }

    public function testLeaseNeverBlocksACorrectRowSave(): void
    {
        $r = $this->row();
        sheetsAcquireLease($this->wb['id'], $this->bob['id'], false, $this->db);
        $saved = sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => ['name' => 'mine']], $this->alice['id'], $this->db);
        $this->assertSame(2, $saved['version']);
        $this->assertTrue(sheetsRequireWorkbook($this->wb['id'], false, $this->db)['lease']['active']);
    }

    public function testDeleteRowRequiresTheRowVersion(): void
    {
        $r = $this->row(['name' => 'Gone']);
        $this->assertSame('validation.missing_expected_version', $this->code(fn () => sheetsDeleteRow($r['id'], [], 1, $this->db)));
        $this->assertSame('row.version_conflict', $this->code(fn () => sheetsDeleteRow($r['id'], ['expected_version' => 5], 1, $this->db)));
        $del = sheetsDeleteRow($r['id'], ['expected_version' => 1], $this->bob['id'], $this->db);
        $this->assertSame($r['id'], $del['id']);
        $this->assertNull(sheetsGetRow($r['id'], $this->db));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM sheet_cells WHERE row_id = {$r['id']}")->fetchColumn());
        $this->assertSame([], $this->match('Gone'));
        $this->assertSame('row.not_found', $this->code(fn () => sheetsDeleteRow($r['id'], ['expected_version' => 1], 1, $this->db)));

        $r2 = $this->row();
        sheetsTrashWorkbook($this->wb['id'], 1, null, $this->db);
        $this->assertSame('workbook.trashed', $this->code(fn () => sheetsDeleteRow($r2['id'], ['expected_version' => 1], 1, $this->db)));
        $this->assertSame('workbook.trashed', $this->code(fn () => sheetsUpdateRow($r2['id'], ['expected_version' => 1, 'cells' => ['name' => 'x']], 1, $this->db)));
        $this->assertSame(1, sheetsRequireRow($r2['id'], $this->db)['version'], 'trashed write rolled back');
        $this->assertSame('row.not_found', $this->code(fn () => sheetsEntityWorkbookId('row', $r2['id'], false, $this->db)));
        $this->assertSame($this->wb['id'], sheetsEntityWorkbookId('row', $r2['id'], true, $this->db));
        $this->assertSame($this->wb['id'], sheetsEntityWorkbookId('column', $this->cols['name']['id'], true, $this->db));
    }

    // ------------------------------------------------------------ FTS

    public function testFtsTracksCellSavesTrashAndRestore(): void
    {
        $r = $this->row(['name' => 'Initech']);
        $this->assertSame([['workbook_id' => $this->wb['id'], 'table_id' => $this->tid, 'row_id' => $r['id']]], $this->match('Initech'));
        sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => ['name' => 'Globex quarterly renewal', 'stage' => 'Won']], 1, $this->db);
        $this->assertSame([], $this->match('Initech'), 'old text gone');
        $hit = $this->match('cell_text:quarterly');
        $this->assertCount(1, $hit);
        $this->assertSame($r['id'], $hit[0]['row_id']);
        $this->assertCount(1, $this->match('cell_text:Won'));
        sheetsUpdateRow($r['id'], ['expected_version' => 2, 'cells' => ['done' => true]], 1, $this->db);
        $this->assertSame([], $this->match('cell_text:1'), 'checkbox flags are not indexed as text');

        // Workbook entry + table entry + row entry all carry the title.
        $this->assertCount(3, $this->match('workbook_title:pipeline'));
        $this->assertCount(2, $this->match('table_name:deals'));

        sheetsTrashWorkbook($this->wb['id'], 1, null, $this->db);
        $this->assertSame([], $this->match('pipeline'));
        $this->assertSame([], $this->match('quarterly'));
        sheetsRestoreWorkbook($this->wb['id'], 1, $this->db);
        $this->assertCount(1, $this->match('quarterly'));

        sheetsUpdateWorkbook($this->wb['id'], ['title' => 'Funnel', 'expected_version' => $this->wbVersion()], 1, $this->db);
        $this->assertSame([], $this->match('workbook_title:pipeline'));
        $this->assertCount(3, $this->match('workbook_title:funnel'));
        sheetsFtsSyncWorkbook(99999, $this->db);
        sheetsFtsSyncRow(99999, $this->db);
        $this->assertCount(3, $this->match('funnel'));
    }

    // ------------------------------------------------------------ revisions

    public function testSnapshotAndRestoreAsANewVersion(): void
    {
        $acme = $this->row(['name' => 'Acme', 'amount' => '10.5', 'close' => '2026-03-01', 'done' => '1', 'stage' => 'Won']);
        $beta = $this->row(['name' => 'Beta']);
        $v = $this->wbVersion();

        $this->assertSame('workbook.version_conflict', $this->code(fn () => sheetsSnapshotWorkbook($this->wb['id'], ['expected_version' => $v - 1], 1, $this->db)));
        $snap = sheetsSnapshotWorkbook($this->wb['id'], ['change_summary' => 'Before cleanup'], $this->bob['id'], $this->db);
        $this->assertSame($v + 1, $snap['workbook']['version']);
        $this->assertSame($v + 1, $snap['revision']['version']);
        $this->assertSame('Before cleanup', $snap['revision']['change_summary']);
        $this->assertSame($this->bob['id'], $snap['revision']['created_by']);
        $this->assertGreaterThan(100, $snap['revision']['snapshot_bytes']);
        $this->assertSame('Snapshot', sheetsSnapshotWorkbook($this->wb['id'], ['expected_version' => $v + 1, 'change_summary' => ' '], 1, $this->db)['revision']['change_summary']);
        $snapV = $v + 1;

        $body = sheetsRequireRevision($this->wb['id'], $snapV, $this->db)['snapshot'];
        $t = $body['tables'][0];
        $this->assertSame(['Deals', 'deals', 1], [$t['name'], $t['slug'], $t['sort_order']]);
        $byslug = array_column($t['columns'], null, 'slug');
        $this->assertSame("= [#{$this->cols['amount']['id']}] * 2", $byslug['double']['formula']);
        $this->assertSame([['label' => 'Lead', 'slot' => 1], ['label' => 'Won', 'slot' => 4]], $byslug['stage']['options']);
        $this->assertSame('Won', $t['rows'][0]['cells'][$this->cols['stage']['id']]);
        $this->assertSame([1, 2], array_column($t['rows'], 'sort_order'));

        // Mess things up: edit a cell, delete a row, rename/retype/delete columns, add a table, rename the workbook.
        $w = $this->wbVersion();
        $acme2 = sheetsUpdateRow($acme['id'], ['expected_version' => 1, 'cells' => ['name' => 'Acme EDITED']], 1, $this->db);
        sheetsDeleteRow($beta['id'], ['expected_version' => 1], 1, $this->db);
        $this->assertSame('column.slug_exists', $this->code(fn () => sheetsUpdateColumn($this->cols['name']['id'], ['slug' => 'close', 'expected_version' => $w], 1, $this->db)));
        $w = sheetsUpdateColumn($this->cols['close']['id'], ['slug' => 'tmp', 'expected_version' => $w], 1, $this->db)['workbook']['version'];
        $w = sheetsUpdateColumn($this->cols['name']['id'], ['name' => 'Company', 'slug' => 'close', 'expected_version' => $w], 1, $this->db)['workbook']['version'];
        $w = sheetsUpdateColumn($this->cols['double']['id'], ['formula' => '=0', 'col_type' => 'text', 'expected_version' => $w], 1, $this->db)['workbook']['version'];
        $w = sheetsDeleteColumn($this->cols['stage']['id'], ['expected_version' => $w], 1, $this->db)['workbook']['version'];
        $late = sheetsCreateColumn($this->tid, ['name' => 'Late', 'expected_version' => $w], 1, $this->db);
        $w = $late['workbook']['version'];
        $lateRow = $this->row(['late' => 'added after snapshot']);
        $extra = sheetsCreateTable($this->wb['id'], ['name' => 'Extra', 'expected_version' => $w], 1, $this->db);
        $w = sheetsCreateColumn($extra['table']['id'], ['name' => 'E', 'expected_version' => $extra['workbook']['version']], 1, $this->db)['workbook']['version'];
        sheetsCreateRow($extra['table']['id'], ['cells' => ['e' => 'zzzextra']], 1, $this->db);
        $w = sheetsUpdateWorkbook($this->wb['id'], ['title' => 'Renamed', 'slug' => 'renamed', 'expected_version' => $w], 1, $this->db)['version'];
        $revsBefore = count(sheetsListRevisions($this->wb['id'], 200, 0, $this->db));

        // Restore needs expected_version; stale is a 409; unknown version a 404.
        $this->assertSame('validation.missing_expected_version', $this->code(fn () => sheetsRestoreRevision($this->wb['id'], $snapV, [], 1, $this->db)));
        $this->assertSame('workbook.version_conflict', $this->code(fn () => sheetsRestoreRevision($this->wb['id'], $snapV, ['expected_version' => $w - 1], 1, $this->db)));
        $this->assertSame('revision.not_found', $this->code(fn () => sheetsRestoreRevision($this->wb['id'], 999, ['expected_version' => $w], 1, $this->db)));

        $out = sheetsRestoreRevision($this->wb['id'], $snapV, ['expected_version' => $w], $this->bob['id'], $this->db);
        $this->assertSame($w + 1, $out['workbook']['version'], 'restore is a NEW version');
        $this->assertSame("Restored from version $snapV", $out['revision']['change_summary']);
        $this->assertSame($revsBefore + 1, count(sheetsListRevisions($this->wb['id'], 200, 0, $this->db)), 'history is appended, not rewritten');
        $this->assertSame('Before cleanup', sheetsGetRevision($this->wb['id'], $snapV, false, $this->db)['change_summary']);
        $this->assertSame(['Pipeline', 'pipeline'], [$out['workbook']['title'], $out['workbook']['slug']]);

        // Live content equals the snapshot (ids kept where they survived).
        $live = sheetsBuildWorkbookSnapshot($this->wb['id'], $this->db);
        $this->assertCount(1, $live['tables']);
        $lt = $live['tables'][0];
        $this->assertSame($this->tid, $lt['id']);
        $this->assertSame($t['columns'], $lt['columns']);
        $this->assertSame([$acme['id'], $beta['id']], array_column($lt['rows'], 'id'), 'deleted row re-created with its id');
        $this->assertSame(array_column($t['rows'], 'cells'), array_column($lt['rows'], 'cells'));
        $this->assertSame(array_column($t['rows'], 'sort_order'), array_column($lt['rows'], 'sort_order'));
        $this->assertSame($acme2['version'] + 1, $lt['rows'][0]['version'], 'surviving row version moves forward');
        $this->assertSame(1, $lt['rows'][1]['version']);
        $this->assertNull(sheetsGetColumn($late['column']['id'], $this->db), 'column added after the snapshot is removed');
        $this->assertNull(sheetsGetRow($lateRow['id'], $this->db), 'row added after the snapshot is removed');
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM sheet_cells WHERE column_id = {$late['column']['id']} OR row_id = {$lateRow['id']}")->fetchColumn());
        $this->assertSame([], $this->match('zzzextra'), 'FTS rebuilt after restore');
        $this->assertSame([], $this->match('snapshot'));
        $this->assertCount(1, $this->match('Acme'));

        // A client holding the pre-restore row version gets a 409, never a silent overwrite.
        $this->assertSame('row.version_conflict', $this->code(fn () => sheetsUpdateRow($acme['id'], ['expected_version' => $acme2['version'], 'cells' => ['name' => 'x']], 1, $this->db)));

        $list = sheetsListRevisions($this->wb['id'], 2, 0, $this->db);
        $this->assertSame([$w + 1, $w], array_column($list, 'version'));
        $this->assertArrayNotHasKey('snapshot', $list[0]);
        $this->assertGreaterThan(0, $list[0]['snapshot_bytes']);
        $this->assertSame([$w - 1], array_column(sheetsListRevisions($this->wb['id'], 1, 2, $this->db), 'version'));
        $this->assertNull(sheetsGetRevision($this->wb['id'], 999, true, $this->db));
        $this->throws(\PDOException::class, fn () => $this->db->exec('UPDATE sheet_revisions SET change_summary = 1'));
    }

    public function testRestoreRecreatesDeletedTablesAndRemapsTakenIds(): void
    {
        $r = $this->row(['name' => 'Keep']);
        $v = $this->wbVersion();
        $snapV = sheetsSnapshotWorkbook($this->wb['id'], [], 1, $this->db)['workbook']['version'];
        $v = sheetsDeleteTable($this->tid, ['expected_version' => $snapV], 1, $this->db)['workbook']['version'];
        $this->assertSame([], sheetsListTables($this->wb['id'], $this->db));

        // Occupy the old ids in another workbook so restore must allocate new ones (defensive path).
        $other = sheetsCreateWorkbook(['title' => 'Other'], 1, $this->db);
        $now = sheetsUtcNow();
        $this->db->exec("INSERT INTO sheet_tables (id, workbook_id, slug, name, created_at, updated_at) VALUES ({$this->tid}, {$other['id']}, 'squat', 'Squat', '$now', '$now')");
        $this->db->exec("INSERT INTO sheet_columns (id, table_id, slug, name, created_at, updated_at) VALUES ({$this->cols['name']['id']}, {$this->tid}, 'sq', 'Sq', '$now', '$now')");
        $this->db->exec("INSERT INTO sheet_rows (id, table_id, created_at, updated_at) VALUES ({$r['id']}, {$this->tid}, '$now', '$now')");

        $out = sheetsRestoreRevision($this->wb['id'], $snapV, ['expected_version' => $v], 1, $this->db);
        $tables = sheetsListTables($this->wb['id'], $this->db);
        $this->assertCount(1, $tables);
        $this->assertNotSame($this->tid, $tables[0]['id']);
        $cols = array_column(sheetsListColumns($tables[0]['id'], $this->db), null, 'slug');
        $this->assertNotSame($this->cols['name']['id'], $cols['name']['id']);
        $this->assertSame($this->cols['amount']['id'], $cols['amount']['id'], 'free ids are reused verbatim');
        $rows = sheetsListRows($tables[0]['id'], [], $this->db);
        $this->assertSame('Keep', $rows[0]['cells'][$cols['name']['id']]);
        $this->assertNotSame($r['id'], $rows[0]['id']);
        $this->assertSame(1, $rows[0]['version']);
        $this->assertSame($v + 1, $out['workbook']['version']);
    }

    public function testRestoreKeepsCurrentSlugWhenSnapshotSlugIsTakenAndRejectsBadSnapshots(): void
    {
        $v = sheetsUpdateWorkbook($this->wb['id'], ['slug' => 'moved', 'expected_version' => $this->wbVersion()], 1, $this->db)['version'];
        sheetsCreateWorkbook(['title' => 'Squatter', 'slug' => 'pipeline'], 1, $this->db);
        $out = sheetsRestoreRevision($this->wb['id'], 1, ['expected_version' => $v], 1, $this->db);
        $this->assertSame(['moved', 'Pipeline'], [$out['workbook']['slug'], $out['workbook']['title']]);
        $this->assertSame([], sheetsListTables($this->wb['id'], $this->db), 'v1 was empty');

        $this->db->prepare("INSERT INTO sheet_revisions (workbook_id, version, title, snapshot_json, created_by, created_at) VALUES (:w, 500, 't', '{\"format\":\"other\"}', 1, 'x')")
            ->execute([':w' => $this->wb['id']]);
        $this->db->prepare("INSERT INTO sheet_revisions (workbook_id, version, title, snapshot_json, created_by, created_at) VALUES (:w, 501, 't', 'not json', 1, 'x')")
            ->execute([':w' => $this->wb['id']]);
        $this->assertSame('revision.invalid_snapshot', $this->code(fn () => sheetsRestoreRevision($this->wb['id'], 500, ['expected_version' => $v + 1], 1, $this->db)));
        $this->assertSame([], sheetsRequireRevision($this->wb['id'], 501, $this->db)['snapshot']);

        // Tolerates sparse snapshot entries (missing optional keys, unknown type, non-scalar cells).
        $snap = [
            'format' => SHEETS_SNAPSHOT_FORMAT,
            'workbook' => ['title' => ''],
            'tables' => [['slug' => 'loose', 'name' => 'Loose', 'sort_order' => 1,
                'columns' => [['slug' => 'c', 'name' => 'C', 'col_type' => 'weird', 'options' => 'x']],
                'rows' => [['cells' => ['1' => ['nested']]], 'junk']], 'junk'],
        ];
        $this->db->prepare("INSERT INTO sheet_revisions (workbook_id, version, title, snapshot_json, created_by, created_at) VALUES (:w, 502, 't', :s, 1, 'x')")
            ->execute([':w' => $this->wb['id'], ':s' => json_encode($snap)]);
        sheetsRestoreRevision($this->wb['id'], 502, ['expected_version' => $v + 1], 1, $this->db);
        $t = sheetsListTables($this->wb['id'], $this->db)[0];
        $c = sheetsListColumns($t['id'], $this->db)[0];
        $this->assertSame(['loose', 'text', []], [$t['slug'], $c['col_type'], $c['options']]);
        $this->assertSame([$c['id'] => ''], sheetsListRows($t['id'], [], $this->db)[0]['cells']);
        $this->assertSame('Pipeline', sheetsRequireWorkbook($this->wb['id'], false, $this->db)['title'], 'blank snapshot title keeps the current one');
    }

    public function testSnapshotLargerThanEightMiBIsRejectedWith413(): void
    {
        $this->assertSame('{"a":1}', sheetsEncodeSnapshot(['a' => 1]));
        $e = $this->throws(\SheetsValidationException::class, fn () => sheetsEncodeSnapshot(['a' => str_repeat('x', 20)], 10));
        $this->assertSame([413, 'revision.snapshot_too_large'], [$e->status, $e->errorCode]);

        // ~9 MiB of real cell text inserted directly (row writes never cut revisions, so this is reachable).
        $r = $this->row();
        $big = str_repeat('y', 10000);
        $now = sheetsUtcNow();
        $this->db->exec('BEGIN');
        $insRow = $this->db->prepare("INSERT INTO sheet_rows (table_id, sort_order, version, created_at, updated_at) VALUES (:t, 1, 1, '$now', '$now')");
        $insCell = $this->db->prepare("INSERT INTO sheet_cells (row_id, column_id, value_text, created_at, updated_at) VALUES (:r, :c, :v, '$now', '$now')");
        for ($i = 0; $i < 900; $i++) {
            $insRow->execute([':t' => $this->tid]);
            $insCell->execute([':r' => $this->db->lastInsertId(), ':c' => $this->cols['name']['id'], ':v' => $big]);
        }
        $this->db->exec('COMMIT');
        $v = $this->wbVersion();
        $revs = count(sheetsListRevisions($this->wb['id'], 200, 0, $this->db));
        $e = $this->throws(\SheetsValidationException::class, fn () => sheetsSnapshotWorkbook($this->wb['id'], [], 1, $this->db));
        $this->assertSame(413, $e->status);
        $this->assertSame('revision.snapshot_too_large', $e->errorCode);
        $this->assertGreaterThan(SHEETS_SNAPSHOT_MAX_BYTES, $e->details['bytes']);
        $this->assertSame($v, $this->wbVersion(), 'whole write rolled back');
        $this->assertSame($revs, count(sheetsListRevisions($this->wb['id'], 200, 0, $this->db)), 'no truncated blob written');
        $this->assertSame('revision.snapshot_too_large', $this->code(fn () => sheetsCreateTable($this->wb['id'], ['name' => 'X', 'expected_version' => $v], 1, $this->db)));
        // Row writes still work: they do not cut revisions.
        $this->assertSame(2, sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => ['name' => 'ok']], 1, $this->db)['version']);
    }

    public function testGetWorkbookStructureWithRowsAndShapes(): void
    {
        $this->row(['name' => 'One']);
        $s = sheetsGetWorkbookStructure($this->wb['id'], true, false, $this->db);
        $this->assertSame('Deals', $s['tables'][0]['name']);
        $this->assertSame(6, $s['tables'][0]['column_count']);
        $this->assertSame(1, $s['tables'][0]['row_count']);
        $this->assertCount(6, $s['tables'][0]['columns']);
        $this->assertSame('One', $s['tables'][0]['rows'][0]['cells'][$this->cols['name']['id']]);
        $this->assertSame('workbook.not_found', $this->code(fn () => sheetsGetWorkbookStructure(999, false, false, $this->db)));
        $this->assertSame($this->tid, sheetsRequireTable($this->tid)['id'], 'default db handle');
        $this->assertSame($this->cols['name']['id'], sheetsRequireColumn($this->cols['name']['id'])['id']);
        $this->assertCount(1, sheetsListRows($this->tid));
        $this->assertCount(1, sheetsListTables($this->wb['id']));
        $this->assertSame('Pipeline', sheetsRequireWorkbook($this->wb['id'])['title']);
        $this->assertNotEmpty(sheetsListWorkbooks());
        $this->assertNotEmpty(sheetsListRevisions($this->wb['id']));
        $this->assertNotNull(sheetsGetRevision($this->wb['id'], 1));
    }
}
