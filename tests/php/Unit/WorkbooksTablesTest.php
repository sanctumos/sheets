<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;

final class WorkbooksTablesTest extends TestCase
{
    private PDO $db;
    private array $alice;
    private array $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__sheets_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $_GET = [];
        $_POST = [];
        require_once __DIR__ . '/../../../public/includes/workbooks.php';
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $this->alice = sheetsCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
        $this->bob = sheetsCreateUser(['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'password-123'], $this->db);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode']);
        $_SESSION = [];
        $_SERVER = [];
        $_GET = [];
        $_POST = [];
        parent::tearDown();
    }

    private function wb(string $title = 'Deals', array $extra = []): array
    {
        return sheetsCreateWorkbook(['title' => $title] + $extra, $this->alice['id'], $this->db);
    }

    /** @template T of \Throwable @param class-string<T> $class @return T */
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

    private function revisionCount(int $wbId): int
    {
        $s = $this->db->prepare('SELECT COUNT(*) FROM sheet_revisions WHERE workbook_id = :w');
        $s->execute([':w' => $wbId]);
        return (int)$s->fetchColumn();
    }

    private function agent(string $name, ?string $globalLevel): array
    {
        $a = sheetsCreateUser(['username' => $name, 'email' => "$name@example.com", 'account_type' => 'agent'], $this->db);
        if ($globalLevel === null) {
            $this->db->prepare('DELETE FROM agent_policies WHERE agent_user_id = :u')->execute([':u' => $a['id']]);
        } else {
            $this->db->prepare('UPDATE agent_policies SET level = :l WHERE agent_user_id = :u AND workbook_id IS NULL')
                ->execute([':l' => $globalLevel, ':u' => $a['id']]);
        }
        return $a;
    }

    // ------------------------------------------------------------ workbooks

    public function testCreateWorkbookWritesVersionOneAndAnImmutableRevision(): void
    {
        $wb = $this->wb('Q1 Deals');
        $this->assertSame(1, $wb['version']);
        $this->assertSame('q1-deals', $wb['slug']);
        $this->assertSame('Q1 Deals', $wb['title']);
        $this->assertFalse($wb['lease']['active']);
        $this->assertNull($wb['trashed_at']);
        $this->assertSame([], sheetsListTables($wb['id'], $this->db), 'a new workbook starts empty (no auto-seeded table)');

        $rev = sheetsGetRevision($wb['id'], 1, true, $this->db);
        $this->assertSame('Created', $rev['change_summary']);
        $this->assertSame($this->alice['id'], $rev['created_by']);
        $this->assertSame(SHEETS_SNAPSHOT_FORMAT, $rev['snapshot']['format']);
        $this->assertSame(['id' => $wb['id'], 'slug' => 'q1-deals', 'title' => 'Q1 Deals', 'version' => 1], $rev['snapshot']['workbook']);
        $this->assertSame([], $rev['snapshot']['tables']);

        $this->throws(\PDOException::class, fn () => $this->db->exec("UPDATE sheet_revisions SET title = 'x'"));
        $custom = $this->wb('Other', ['change_summary' => 'Imported']);
        $this->assertSame('Imported', sheetsGetRevision($custom['id'], 1, false, $this->db)['change_summary']);
    }

    public function testWorkbookTitleAndSlugRules(): void
    {
        $a = $this->wb('Budget');
        $b = $this->wb('Budget');
        $this->assertSame('budget-2', $b['slug']);
        $this->assertSame('budget-3', $this->wb('Budget!!')['slug']);
        $this->assertSame('workbook', $this->wb('***')['slug']);
        $this->assertSame('custom', $this->wb('X', ['slug' => 'Custom'])['slug']);
        $this->assertSame('workbook.slug_exists', $this->code(fn () => $this->wb('Y', ['slug' => 'budget'])));
        $this->assertSame('validation.invalid_slug', $this->code(fn () => $this->wb('Y', ['slug' => 'bad slug'])));
        $this->assertSame('validation.invalid_title', $this->code(fn () => $this->wb('   ')));
        $this->assertSame('validation.invalid_title', $this->code(fn () => $this->wb(str_repeat('t', 301))));
        $this->assertSame(300, mb_strlen($this->wb(str_repeat('é', 300))['title']));
        $this->assertSame('validation.invalid_title', $this->code(fn () => sheetsCreateWorkbook(['title' => ['x']], 1, $this->db)));
        $this->assertNotSame($a['id'], $b['id']);
    }

    public function testUpdateWorkbookIsAStructuralWriteUnderTheWorkbookLock(): void
    {
        $wb = $this->wb('Deals');
        $e = $this->throws(\SheetsValidationException::class, fn () => sheetsUpdateWorkbook($wb['id'], ['title' => 'New'], $this->bob['id'], $this->db));
        $this->assertSame('validation.missing_expected_version', $e->errorCode);
        $this->assertSame('validation.missing_expected_version', $this->code(fn () => sheetsUpdateWorkbook($wb['id'], [], 1, $this->db)));
        $this->assertSame('validation.no_changes', $this->code(fn () => sheetsUpdateWorkbook($wb['id'], ['expected_version' => 1], 1, $this->db)));

        $up = sheetsUpdateWorkbook($wb['id'], ['title' => 'New Deals', 'slug' => 'new-deals', 'expected_version' => '1'], $this->bob['id'], $this->db);
        $this->assertSame(2, $up['version']);
        $this->assertSame('new-deals', $up['slug']);
        $this->assertSame($this->bob['id'], $up['updated_by_user_id']);
        $this->assertSame(2, $this->revisionCount($wb['id']));
        $this->assertSame('New Deals', sheetsGetRevision($wb['id'], 2, true, $this->db)['snapshot']['workbook']['title']);

        sheetsCreateTable($wb['id'], ['name' => 'People', 'expected_version' => 2], 1, $this->db);
        $c = $this->throws(\SheetsConflictException::class, fn () => sheetsUpdateWorkbook($wb['id'], ['title' => 'Stale', 'expected_version' => 2], 1, $this->db));
        $this->assertSame('workbook.version_conflict', $c->errorCode);
        $this->assertSame(3, $c->extra['current_version']);
        $this->assertSame('New Deals', $c->extra['workbook']['title'], 'live snapshot, not the stale write');
        $this->assertSame('People', $c->extra['workbook']['tables'][0]['name']);
        $this->assertSame(['expected_version' => 2, 'current_version' => 3], $c->details);

        $this->wb('Taken', ['slug' => 'taken']);
        $this->assertSame('workbook.slug_exists', $this->code(fn () => sheetsUpdateWorkbook($wb['id'], ['slug' => 'taken', 'expected_version' => 3], 1, $this->db)));
        $this->assertSame(3, sheetsRequireWorkbook($wb['id'], false, $this->db)['version'], 'failed write rolled back the bump');
        $this->assertSame('Only title', sheetsUpdateWorkbook($wb['id'], ['title' => 'Only title', 'expected_version' => 3], 1, $this->db)['title']);
        $this->assertSame('workbook.not_found', $this->code(fn () => sheetsUpdateWorkbook(999, ['title' => 'x', 'expected_version' => 1], 1, $this->db)));
    }

    public function testListGetTrashAndRestoreWorkbooks(): void
    {
        $a = $this->wb('Alpha');
        $b = $this->wb('Beta');
        sheetsCreateTable($a['id'], ['name' => 'T', 'expected_version' => 1], 1, $this->db);
        $byTitle = array_column(sheetsListWorkbooks([], $this->db), null, 'title');
        $this->assertCount(2, $byTitle);
        $this->assertSame([1, 0], [$byTitle['Alpha']['table_count'], $byTitle['Beta']['table_count']]);
        $this->assertCount(1, sheetsListWorkbooks(['limit' => 1, 'offset' => 1], $this->db));

        sheetsAcquireLease($a['id'], $this->bob['id'], false, $this->db);
        $this->assertSame('workbook.version_conflict', $this->code(fn () => sheetsTrashWorkbook($a['id'], 1, 1, $this->db)));
        $trashed = sheetsTrashWorkbook($a['id'], $this->alice['id'], 2, $this->db);
        $this->assertNotNull($trashed['trashed_at']);
        $this->assertFalse($trashed['lease']['active'], 'trash clears the lease');
        $this->assertNull($this->db->query("SELECT locked_by FROM workbooks WHERE id = {$a['id']}")->fetchColumn());
        $this->assertSame(2, $trashed['version'], 'trash does not bump version');

        $this->assertNull(sheetsGetWorkbook($a['id'], false, $this->db));
        $this->assertSame('workbook.not_found', $this->code(fn () => sheetsRequireWorkbook($a['id'], false, $this->db)));
        $this->assertSame(['Beta'], array_column(sheetsListWorkbooks([], $this->db), 'title'));
        $this->assertCount(2, sheetsListWorkbooks(['include_trashed' => true], $this->db));
        $this->assertSame(['Alpha'], array_column(sheetsListWorkbooks(['trashed_only' => true], $this->db), 'title'));
        $this->assertSame('workbook.trashed', $this->code(fn () => sheetsTrashWorkbook($a['id'], 1, null, $this->db)));
        $this->assertSame('workbook.trashed', $this->code(fn () => sheetsUpdateWorkbook($a['id'], ['title' => 'x', 'expected_version' => 2], 1, $this->db)));
        $this->assertSame('workbook.trashed', $this->code(fn () => sheetsCreateRow((int)sheetsListTables($a['id'], $this->db)[0]['id'], [], 1, $this->db)));
        $this->assertSame('workbook.not_found', $this->code(fn () => sheetsAcquireLease($a['id'], 1, false, $this->db)));

        $restored = sheetsRestoreWorkbook($a['id'], $this->bob['id'], $this->db);
        $this->assertNull($restored['trashed_at']);
        $this->assertSame(2, $restored['version']);
        $this->assertSame('workbook.not_trashed', $this->code(fn () => sheetsRestoreWorkbook($a['id'], 1, $this->db)));
        $this->assertSame('workbook.not_found', $this->code(fn () => sheetsRestoreWorkbook(999, 1, $this->db)));
        $this->assertSame('workbook.not_found', $this->code(fn () => sheetsTrashWorkbook(999, 1, null, $this->db)));

        $this->assertTrue(sheetsWorkbookSlugTaken('alpha', null, $this->db));
        $this->assertFalse(sheetsWorkbookSlugTaken('alpha', $a['id'], $this->db));

        $full = sheetsGetWorkbookStructure($a['id'], true, false, $this->db);
        $this->assertSame('T', $full['tables'][0]['name']);
        $this->assertSame([], $full['tables'][0]['rows']);
        $this->assertSame([], $full['tables'][0]['columns']);
        $this->assertArrayNotHasKey('rows', sheetsGetWorkbookStructure($a['id'], false, false, $this->db)['tables'][0]);
    }

    public function testRestoreWorkbookWithATakenSlugBecomesDashTwo(): void
    {
        // VISUAL-SPEC §4.3: Restore appends -2, -3 ... when a live workbook already uses the slug. The shipped schema
        // keeps slugs globally UNIQUE, so rebuild `workbooks` without that constraint to reach the collision.
        $db = $this->memDb();
        $db->exec('PRAGMA foreign_keys = OFF');
        $sql = (string)$db->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'workbooks'")->fetchColumn();
        $db->exec('DROP TABLE workbooks');
        $db->exec(str_replace('slug TEXT NOT NULL UNIQUE', 'slug TEXT NOT NULL', $sql));
        $db->exec("INSERT INTO users (id, username, email, display_name, password_hash, created_at, updated_at) VALUES (1, 'u', 'u@example.com', 'U', 'x', 't', 't')");
        $db->exec("INSERT INTO workbooks (id, slug, title, version, created_by_user_id, updated_by_user_id, created_at, updated_at, trashed_at) VALUES
                   (1, 'dup', 'A', 1, 1, 1, 't', 't', '2026-01-01T00:00:00Z'), (2, 'dup', 'B', 1, 1, 1, 't', 't', NULL),
                   (3, 'dup-2', 'C', 1, 1, 1, 't', 't', NULL), (4, 'free', 'D', 1, 1, 1, 't', 't', '2026-01-01T00:00:00Z'),
                   (5, 'solo', 'E', 1, 1, 1, 't', 't', '2026-01-01T00:00:00Z'), (6, 'solo', 'F', 1, 1, 1, 't', 't', NULL)");
        $this->assertSame('solo-2', sheetsRestoreWorkbook(5, 1, $db)['slug'], 'one collision -> -2');
        $restored = sheetsRestoreWorkbook(1, 1, $db);
        $this->assertSame('dup-3', $restored['slug'], 'dup and dup-2 are taken');
        $this->assertNull($restored['trashed_at']);
        $this->assertSame(1, $restored['version'], 'restore never bumps the version');
        $this->assertSame('free', sheetsRestoreWorkbook(4, 1, $db)['slug'], 'a free slug is kept');
    }

    // ------------------------------------------------------------ lease

    public function testSoftLeaseAcquireRenewReleaseAndExpiry(): void
    {
        $wb = $this->wb('Lease');
        $l = sheetsAcquireLease($wb['id'], $this->bob['id'], false, $this->db);
        $this->assertTrue($l['lease']['active']);
        $this->assertSame($this->bob['id'], $l['lease']['locked_by']);
        $ttl = strtotime($l['lease']['lock_expires_at']) - time();
        $this->assertGreaterThanOrEqual(295, $ttl);
        $this->assertLessThanOrEqual(301, $ttl);
        $this->assertTrue(sheetsAcquireLease($wb['id'], $this->bob['id'], false, $this->db)['lease']['active'], 're-acquire by holder');

        $c = $this->throws(\SheetsConflictException::class, fn () => sheetsAcquireLease($wb['id'], $this->alice['id'], false, $this->db));
        $this->assertSame('lease.held', $c->errorCode);
        $this->assertSame($this->bob['id'], $c->extra['lease']['locked_by']);
        $this->assertSame('lease.not_held', $this->code(fn () => sheetsRenewLease($wb['id'], $this->alice['id'], $this->db)));
        $this->assertSame('lease.held', $this->code(fn () => sheetsReleaseLease($wb['id'], $this->alice['id'], false, $this->db)));

        // The lease never blocks a save that carries the correct expected_version.
        $t = sheetsCreateTable($wb['id'], ['name' => 'T', 'expected_version' => 1], $this->alice['id'], $this->db);
        $this->assertSame(2, $t['workbook']['version']);
        $this->assertTrue($t['workbook']['lease']['active'], 'structural save leaves the lease alone');

        $this->assertSame($this->bob['id'], sheetsRenewLease($wb['id'], $this->bob['id'], $this->db)['lease']['locked_by']);
        $forced = sheetsAcquireLease($wb['id'], $this->alice['id'], true, $this->db);
        $this->assertSame($this->alice['id'], $forced['lease']['locked_by']);
        $this->assertFalse(sheetsReleaseLease($wb['id'], $this->bob['id'], true, $this->db)['lease']['active'], 'admin may release');
        $this->assertFalse(sheetsReleaseLease($wb['id'], $this->bob['id'], false, $this->db)['lease']['active'], 'idempotent');

        // Expired lease = no lease.
        sheetsAcquireLease($wb['id'], $this->bob['id'], false, $this->db);
        $this->db->exec("UPDATE workbooks SET lock_expires_at = '2000-01-01T00:00:00Z'");
        $expired = sheetsRequireWorkbook($wb['id'], false, $this->db);
        $this->assertSame(['active' => false, 'locked_by' => null, 'lock_expires_at' => null], $expired['lease']);
        $this->assertSame('lease.not_held', $this->code(fn () => sheetsRenewLease($wb['id'], $this->bob['id'], $this->db)));
        $this->assertSame($this->alice['id'], sheetsAcquireLease($wb['id'], $this->alice['id'], false, $this->db)['lease']['locked_by']);
    }

    // ------------------------------------------------------------ tables

    public function testTablesCreateUpdateListDelete(): void
    {
        $wb = $this->wb('Book');
        $this->assertSame('validation.missing_expected_version', $this->code(fn () => sheetsCreateTable($wb['id'], ['name' => 'A'], 1, $this->db)));
        $this->assertSame('validation.invalid_name', $this->code(fn () => sheetsCreateTable($wb['id'], ['name' => ' ', 'expected_version' => 1], 1, $this->db)));
        $this->assertSame('validation.invalid_name', $this->code(fn () => sheetsCreateTable($wb['id'], ['name' => str_repeat('n', 201), 'expected_version' => 1], 1, $this->db)));

        $a = sheetsCreateTable($wb['id'], ['name' => 'People', 'expected_version' => 1], 1, $this->db);
        $this->assertSame('people', $a['table']['slug']);
        $this->assertSame(1, $a['table']['sort_order']);
        $this->assertSame(2, $a['workbook']['version']);
        $this->assertSame(2, $a['revision']['version']);
        $this->assertSame('Added table "People"', $a['revision']['change_summary']);
        $b = sheetsCreateTable($wb['id'], ['name' => 'People', 'expected_version' => 2], 1, $this->db);
        $this->assertSame('people-2', $b['table']['slug']);
        $this->assertSame(2, $b['table']['sort_order']);
        $this->assertSame('table.slug_exists', $this->code(fn () => sheetsCreateTable($wb['id'], ['name' => 'X', 'slug' => 'people', 'expected_version' => 3], 1, $this->db)));
        $this->assertSame('workbook.version_conflict', $this->code(fn () => sheetsCreateTable($wb['id'], ['name' => 'X', 'expected_version' => 2], 1, $this->db)));
        $this->assertSame('table', sheetsCreateTable($wb['id'], ['name' => '!!', 'expected_version' => 3], 1, $this->db)['table']['slug']);

        // Same slug in another workbook is fine.
        $other = $this->wb('Other');
        $this->assertSame('people', sheetsCreateTable($other['id'], ['name' => 'People', 'expected_version' => 1], 1, $this->db)['table']['slug']);

        $up = sheetsUpdateTable($a['table']['id'], ['name' => 'Contacts', 'slug' => 'contacts', 'sort_order' => '9', 'expected_version' => 4], 1, $this->db);
        $this->assertSame(['Contacts', 'contacts', 9], [$up['table']['name'], $up['table']['slug'], $up['table']['sort_order']]);
        $this->assertSame(5, $up['workbook']['version']);
        $this->assertSame(['people-2', 'table', 'contacts'], array_column(sheetsListTables($wb['id'], $this->db), 'slug'));
        $this->assertSame('validation.invalid_sort_order', $this->code(fn () => sheetsUpdateTable($a['table']['id'], ['sort_order' => 'x', 'expected_version' => 5], 1, $this->db)));
        $this->assertSame('validation.no_changes', $this->code(fn () => sheetsUpdateTable($a['table']['id'], ['expected_version' => 5], 1, $this->db)));
        $this->assertSame('validation.missing_expected_version', $this->code(fn () => sheetsUpdateTable($a['table']['id'], [], 1, $this->db)));
        $this->assertSame('table.slug_exists', $this->code(fn () => sheetsUpdateTable($a['table']['id'], ['slug' => 'people-2', 'expected_version' => 5], 1, $this->db)));
        $this->assertSame('table.not_found', $this->code(fn () => sheetsUpdateTable(999, ['name' => 'x', 'expected_version' => 5], 1, $this->db)));

        // Delete cascades columns, rows, cells.
        $tid = $a['table']['id'];
        sheetsCreateColumn($tid, ['name' => 'Name', 'expected_version' => 5], 1, $this->db);
        sheetsCreateRow($tid, ['cells' => ['name' => 'Ada']], 1, $this->db);
        sheetsCreateRow($tid, [], 1, $this->db);
        $list = array_column(sheetsListTables($wb['id'], $this->db), null, 'id');
        $this->assertSame([1, 2], [$list[$tid]['column_count'], $list[$tid]['row_count']]);
        $this->assertSame('validation.missing_expected_version', $this->code(fn () => sheetsDeleteTable($tid, [], 1, $this->db)));
        $del = sheetsDeleteTable($tid, ['expected_version' => 6], 1, $this->db);
        $this->assertSame(2, $del['deleted_rows']);
        // B5: the two row creates since v6 make the delete cut "Before deleting table Contacts" (v7) first.
        $this->assertSame(7, $del['revision_before']['version']);
        $this->assertSame('Before deleting table Contacts', $del['revision_before']['change_summary']);
        $this->assertSame(8, $del['workbook']['version']);
        foreach (['sheet_rows', 'sheet_columns', 'sheet_cells'] as $t) {
            $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM $t WHERE " . ($t === 'sheet_cells' ? 'row_id NOT IN (SELECT id FROM sheet_rows)' : "table_id = $tid"))->fetchColumn(), $t);
        }
        $this->assertNull(sheetsGetTable($tid, $this->db));
        $this->assertSame(8, $this->revisionCount($wb['id']));
    }

    // ------------------------------------------------------------ columns

    public function testColumnTypesOptionsAndFormula(): void
    {
        $wb = $this->wb('Cols');
        $tid = sheetsCreateTable($wb['id'], ['name' => 'T', 'expected_version' => 1], 1, $this->db)['table']['id'];
        $v = 2;
        $mk = function (array $d) use ($tid, &$v): array {
            $out = sheetsCreateColumn($tid, $d + ['expected_version' => $v], 1, $this->db);
            $v = $out['workbook']['version'];
            return $out['column'];
        };
        $name = $mk(['name' => 'Name']);
        $this->assertSame(['text', 'name', 1, [], null], [$name['col_type'], $name['slug'], $name['sort_order'], $name['options'], $name['formula']]);
        $amount = $mk(['name' => 'Amount', 'col_type' => 'number', 'options' => [['label' => 'ignored', 'slot' => 1]]]);
        $this->assertSame([], $amount['options'], 'non-select types store []');
        $total = $mk(['name' => 'Total', 'col_type' => 'number', 'formula' => '=sum([amount])*2+1']);
        $this->assertSame("= SUM([#{$amount['id']}]) * 2 + 1", $total['formula'], 'parsed and stored with id-keyed refs');
        $status = $mk(['name' => 'Status', 'col_type' => 'single_select', 'options_json' => '[{"label":"Open","slot":1},{"label":" Won ","slot":6}]']);
        $this->assertSame([['label' => 'Open', 'slot' => 1], ['label' => 'Won', 'slot' => 6]], $status['options']);
        $this->assertSame(4, $status['sort_order']);
        $this->assertSame('name-2', $mk(['name' => 'Name', 'formula' => ''])['slug']);
        $this->assertSame('column', $mk(['name' => '%%'])['slug']);
        $this->assertSame(['name', 'amount', 'total', 'status', 'name-2', 'column'], array_column(sheetsListColumns($tid, $this->db), 'slug'));

        $bad = fn (array $d): string => $this->code(fn () => sheetsCreateColumn($tid, $d + ['expected_version' => $v], 1, $this->db));
        $this->assertSame('validation.invalid_col_type', $bad(['name' => 'X', 'col_type' => 'formula']));
        $this->assertSame('validation.invalid_col_type', $bad(['name' => 'X', 'col_type' => 3]));
        $this->assertSame('validation.invalid_formula', $bad(['name' => 'X', 'formula' => str_repeat('=', 2001)]));
        $this->assertSame('validation.invalid_formula', $bad(['name' => 'X', 'formula' => ['=1']]));
        $this->assertSame('column.slug_exists', $bad(['name' => 'X', 'slug' => 'name']));
        foreach ([
            null, [], '[]', 'not json', [['label' => 'A']], [['label' => 'A', 'slot' => 0]], [['label' => 'A', 'slot' => 7]],
            [['label' => 'A', 'slot' => '1']], [['label' => '', 'slot' => 1]], [['label' => 'A', 'slot' => 1], ['label' => 'A', 'slot' => 2]],
            ['x' => ['label' => 'A', 'slot' => 1]], ['A'], [['label' => str_repeat('l', 101), 'slot' => 1]],
            array_fill(0, 101, ['label' => 'A', 'slot' => 1]),
        ] as $i => $opts) {
            $this->assertSame('validation.invalid_options', $bad(['name' => 'S', 'col_type' => 'single_select', 'options' => $opts]), "case $i");
        }
        $this->assertSame(6, count(sheetsListColumns($tid, $this->db)), 'failed creates wrote nothing');
        $this->assertSame('table.not_found', $this->code(fn () => sheetsCreateColumn(999, ['name' => 'x', 'expected_version' => 1], 1, $this->db)));
    }

    public function testAddingAColumnBackfillsEmptyCellsOnExistingRows(): void
    {
        $wb = $this->wb('Fill');
        $tid = sheetsCreateTable($wb['id'], ['name' => 'T', 'expected_version' => 1], 1, $this->db)['table']['id'];
        $first = sheetsCreateColumn($tid, ['name' => 'A', 'expected_version' => 2], 1, $this->db)['column'];
        $r1 = sheetsCreateRow($tid, ['cells' => ['a' => 'one']], 1, $this->db);
        $r2 = sheetsCreateRow($tid, [], 1, $this->db);
        $out = sheetsCreateColumn($tid, ['name' => 'B', 'col_type' => 'checkbox', 'expected_version' => 3], 1, $this->db);
        $this->assertSame(2, $out['backfilled_rows']);
        $b = $out['column']['id'];
        $this->assertSame([$first['id'] => 'one', $b => ''], sheetsRequireRow($r1['id'], $this->db)['cells']);
        $this->assertSame([$first['id'] => '', $b => ''], sheetsRequireRow($r2['id'], $this->db)['cells']);
        $this->assertSame(1, sheetsRequireRow($r1['id'], $this->db)['version'], 'backfill does not bump row versions');
    }

    public function testUpdateColumnRevalidatesCellsOnTypeOrOptionChange(): void
    {
        $wb = $this->wb('Types');
        $tid = sheetsCreateTable($wb['id'], ['name' => 'T', 'expected_version' => 1], 1, $this->db)['table']['id'];
        $col = sheetsCreateColumn($tid, ['name' => 'Val', 'expected_version' => 2], 1, $this->db)['column'];
        $ok = sheetsCreateRow($tid, ['cells' => [$col['id'] => ' 42 ']], 1, $this->db);
        $bad = sheetsCreateRow($tid, ['cells' => [$col['id'] => 'forty']], 1, $this->db);
        $empty = sheetsCreateRow($tid, [], 1, $this->db);

        $c = $this->throws(\SheetsConflictException::class, fn () => sheetsUpdateColumn($col['id'], ['col_type' => 'number', 'expected_version' => 3], 1, $this->db));
        $this->assertSame('column.incompatible_values', $c->errorCode);
        $this->assertSame(1, $c->details['invalid_count']);
        $this->assertSame('text', sheetsRequireColumn($col['id'], $this->db)['col_type'], 'rolled back');

        $out = sheetsUpdateColumn($col['id'], ['col_type' => 'number', 'name' => 'Amount', 'clear_invalid' => true, 'expected_version' => 3], 1, $this->db);
        $this->assertSame(1, $out['cleared_cells']);
        $this->assertSame(['name', 'col_type', 'options'], $out['changed']);
        $this->assertSame('number', $out['column']['col_type']);
        // B5: rows were written since v3, so the type change cut "Before changing Val to Number" (v4) first.
        $this->assertSame('Before changing Val to Number', $out['revision_before']['change_summary']);
        $this->assertSame(4, $out['revision_before']['version']);
        $this->assertSame(5, $out['workbook']['version']);
        $this->assertSame('42', sheetsRequireRow($ok['id'], $this->db)['cells'][$col['id']], 'normalised (trimmed)');
        $this->assertSame(2, sheetsRequireRow($ok['id'], $this->db)['version']);
        $this->assertSame('', sheetsRequireRow($bad['id'], $this->db)['cells'][$col['id']]);
        $this->assertSame(2, sheetsRequireRow($bad['id'], $this->db)['version']);
        $this->assertSame(1, sheetsRequireRow($empty['id'], $this->db)['version']);

        // Switch to single_select: options required; removing an in-use option is incompatible.
        $this->assertSame('validation.invalid_options', $this->code(fn () => sheetsUpdateColumn($col['id'], ['col_type' => 'single_select', 'expected_version' => 5], 1, $this->db)));
        $sel = sheetsUpdateColumn($col['id'], ['col_type' => 'single_select', 'options' => [['label' => '42', 'slot' => 2], ['label' => 'Other', 'slot' => 3]], 'expected_version' => 5], 1, $this->db);
        $this->assertSame(0, $sel['cleared_cells']);
        $this->assertSame('column.incompatible_values', $this->code(fn () => sheetsUpdateColumn($col['id'], ['options' => [['label' => 'Other', 'slot' => 3]], 'expected_version' => 6], 1, $this->db)));
        $back = sheetsUpdateColumn($col['id'], ['col_type' => 'text', 'expected_version' => 6], 1, $this->db);
        $this->assertSame([], $back['column']['options'], 'leaving single_select drops options');

        $r = sheetsUpdateColumn($col['id'], ['slug' => 'amt', 'formula' => '=1+1', 'sort_order' => 3, 'expected_version' => 7], 1, $this->db);
        $this->assertSame(['amt', '= 1 + 1', 3], [$r['column']['slug'], $r['column']['formula'], $r['column']['sort_order']]);
        $this->assertSame(['slug', 'formula', 'sort_order'], $r['changed']);
        $this->assertNull(sheetsUpdateColumn($col['id'], ['formula' => null, 'expected_version' => 8], 1, $this->db)['column']['formula']);
        sheetsCreateColumn($tid, ['name' => 'Other', 'expected_version' => 9], 1, $this->db);
        $this->assertSame('column.slug_exists', $this->code(fn () => sheetsUpdateColumn($col['id'], ['slug' => 'other', 'expected_version' => 10], 1, $this->db)));
        $this->assertSame('validation.invalid_sort_order', $this->code(fn () => sheetsUpdateColumn($col['id'], ['sort_order' => 1.5, 'expected_version' => 10], 1, $this->db)));
        $this->assertSame('validation.no_changes', $this->code(fn () => sheetsUpdateColumn($col['id'], ['expected_version' => 10], 1, $this->db)));
        $this->assertSame('validation.missing_expected_version', $this->code(fn () => sheetsUpdateColumn($col['id'], ['name' => 'x'], 1, $this->db)));
        $this->assertSame('column.not_found', $this->code(fn () => sheetsUpdateColumn(999, ['name' => 'x', 'expected_version' => 10], 1, $this->db)));
    }

    public function testDeleteColumnDeletesItsCells(): void
    {
        $wb = $this->wb('Del');
        $tid = sheetsCreateTable($wb['id'], ['name' => 'T', 'expected_version' => 1], 1, $this->db)['table']['id'];
        $a = sheetsCreateColumn($tid, ['name' => 'A', 'expected_version' => 2], 1, $this->db)['column'];
        $b = sheetsCreateColumn($tid, ['name' => 'B', 'expected_version' => 3], 1, $this->db)['column'];
        $row = sheetsCreateRow($tid, ['cells' => ['a' => 'x', 'b' => 'y']], 1, $this->db);
        $this->assertSame('validation.missing_expected_version', $this->code(fn () => sheetsDeleteColumn($a['id'], [], 1, $this->db)));
        $out = sheetsDeleteColumn($a['id'], ['expected_version' => 4], 1, $this->db);
        // B5: the row written since v4 makes the delete cut "Before deleting column A" (v5) first.
        $this->assertSame('Before deleting column A', $out['revision_before']['change_summary']);
        $this->assertSame(6, $out['workbook']['version']);
        $this->assertSame($a['id'], $out['column']['id']);
        $this->assertSame([$b['id'] => 'y'], sheetsRequireRow($row['id'], $this->db)['cells']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM sheet_cells WHERE column_id = {$a['id']}")->fetchColumn());
        $this->assertSame('column.not_found', $this->code(fn () => sheetsDeleteColumn($a['id'], ['expected_version' => 6], 1, $this->db)));
    }

    // ------------------------------------------------------------ policy, helpers, error mapping

    public function testAgentPolicyResolution(): void
    {
        $wb = $this->wb('Pol');
        $this->assertTrue(sheetsCanWriteCanonical($this->bob, $wb['id'], $this->db), 'humans are unconstrained');
        $this->assertTrue(sheetsCanWriteCanonical(['id' => 1], null, $this->db), 'missing account_type = human');

        $missing = $this->agent('nopol', null);
        $this->assertSame('propose', sheetsResolveAgentPolicyLevel($missing['id'], $wb['id'], $this->db));
        $this->assertFalse(sheetsCanWriteCanonical($missing, null, $this->db));

        $prop = $this->agent('prop', 'propose');
        $this->assertSame('policy.write_denied', $this->code(fn () => sheetsRequireCanonicalWrite($prop, $wb['id'], $this->db)));
        $ro = $this->agent('ro', 'read_only');
        $this->assertFalse(sheetsCanWriteCanonical($ro, $wb['id'], $this->db));

        $full = $this->agent('full', 'full_manage');
        sheetsRequireCanonicalWrite($full, $wb['id'], $this->db);
        $this->assertSame('full_manage', sheetsResolveAgentPolicyLevel($full['id'], null, $this->db));

        // Workbook override beats global, both ways.
        $now = sheetsUtcNow();
        $ins = $this->db->prepare('INSERT INTO agent_policies (agent_user_id, workbook_id, level, created_at, updated_at) VALUES (:u, :w, :l, :t, :t)');
        $ins->execute([':u' => $full['id'], ':w' => $wb['id'], ':l' => 'read_only', ':t' => $now]);
        $ins->execute([':u' => $prop['id'], ':w' => $wb['id'], ':l' => 'full_manage', ':t' => $now]);
        $this->assertFalse(sheetsCanWriteCanonical($full, $wb['id'], $this->db));
        $this->assertTrue(sheetsCanWriteCanonical($full, null, $this->db));
        $this->assertTrue(sheetsCanWriteCanonical($prop, $wb['id'], $this->db));
        $other = $this->wb('Other');
        $this->assertFalse(sheetsCanWriteCanonical($prop, $other['id'], $this->db), 'override is per workbook');
        $this->assertSame('propose', sheetsResolveAgentPolicyLevel($missing['id']), 'default db handle');
    }

    public function testApiHandleExceptionMapsDomainErrors(): void
    {
        $cap = function (\Throwable $e): \SheetsApiResponse {
            try {
                sheetsApiHandleException($e);
            } catch (\SheetsApiResponse $r) {
                return $r;
            }
            $this->fail('no response');
        };
        $r = $cap(new \SheetsConflictException('Stale', 'row.version_conflict', ['row' => ['id' => 1]], ['expected_version' => 1]));
        $this->assertSame([409, 'row.version_conflict', ['id' => 1], ['expected_version' => 1]], [$r->status, $r->body['error_object']['code'], $r->body['row'], $r->body['error_object']['details']]);
        $this->assertFalse($r->body['success']);
        $this->assertSame([404, 'x.not_found'], [$cap(new \SheetsNotFoundException('Nope', 'x.not_found'))->status, $cap(new \SheetsNotFoundException('Nope', 'x.not_found'))->body['error_object']['code']]);
        $this->assertSame('not_found', $cap(new \SheetsNotFoundException('Nope'))->body['error_object']['code']);
        $this->assertSame(403, $cap(new \SheetsForbiddenException('No'))->status);
        $this->assertSame('auth.forbidden', $cap(new \SheetsForbiddenException('No'))->body['error_object']['code']);
        $this->assertSame(400, $cap(new \SheetsValidationException('Bad'))->status);
        $this->assertSame('validation.invalid', $cap(new \SheetsValidationException('Bad'))->body['error_object']['code']);
        $this->assertSame(413, $cap(new \SheetsValidationException('Big', 'revision.snapshot_too_large', [], 413))->status);
        $this->assertSame('conflict', (new \SheetsConflictException('c'))->errorCode);
        $this->assertSame('request.invalid', (new \SheetsDomainException('d'))->errorCode);
        $u = $cap(new \PDOException('SQLSTATE[23000]: UNIQUE constraint failed: workbooks.slug'));
        $this->assertSame([409, 'conflict.duplicate'], [$u->status, $u->body['error_object']['code']]);
        $s = $cap(new \RuntimeException('secret internals'));
        $this->assertSame([500, 'server.error'], [$s->status, $s->body['error_object']['code']]);
        $this->assertStringNotContainsString('secret', json_encode($s->body));
        $pass = new \SheetsApiResponse(200, ['ok' => true]);
        $this->assertSame($pass, $cap($pass));
    }

    public function testInputHelpers(): void
    {
        $this->assertSame(5, sheetsApiId(['id' => '5'], 'id'));
        $this->assertSame(7, sheetsApiId(['workbook_id' => 7], 'id', 'workbook_id'));
        $_GET['id'] = '9';
        $this->assertSame(9, sheetsApiId([], 'id'));
        $_GET = [];
        foreach ([[], ['id' => '0'], ['id' => 'abc'], ['id' => '1.5'], ['id' => '']] as $in) {
            $this->assertSame('validation.missing_id', $this->code(fn () => sheetsApiId($in, 'id')));
        }
        $this->assertSame(3, sheetsExpectedVersion(['expected_version' => 3]));
        $this->assertSame(4, sheetsExpectedVersion(['expected_version' => ' 4 ']));
        $this->assertSame(0, sheetsExpectedVersion(['expected_version' => 0]));
        foreach ([[], ['expected_version' => -1], ['expected_version' => 'x'], ['expected_version' => 1.0], ['expected_version' => true]] as $in) {
            $this->assertSame('validation.missing_expected_version', $this->code(fn () => sheetsExpectedVersion($in)));
        }
        $this->assertTrue(sheetsInputBool(true));
        $this->assertTrue(sheetsInputBool('1'));
        $this->assertTrue(sheetsInputBool('yes'));
        $this->assertFalse(sheetsInputBool('0'));
        $this->assertFalse(sheetsInputBool(null));
        $this->assertSame('hello-world', sheetsSlugify('  Hello, World! '));
        $this->assertSame('fallback', sheetsSlugify('---', 'fallback'));
        $this->assertSame(80, strlen(sheetsSlugify(str_repeat('a', 100))));
        $long = str_repeat('a', 80);
        $this->assertSame(str_repeat('a', 78) . '-2', sheetsUniqueSlug($long, static fn (string $s): bool => $s === $long));
        $this->assertSame('validation.invalid_slug', $this->code(fn () => sheetsValidateSlug(['x'])));
        $this->assertSame('validation.invalid_slug', $this->code(fn () => sheetsValidateSlug(str_repeat('a', 81))));
        $this->assertSame('ok-slug', sheetsValidateSlug(' OK-slug '));
        $this->assertGreaterThan(sheetsUtcNow(), sheetsUtcPlus(10));
        $this->throws(\InvalidArgumentException::class, fn () => sheetsEntityWorkbookId('cell', 1, false, $this->db));
        $this->assertSame('table.not_found', $this->code(fn () => sheetsEntityWorkbookId('table', 999, false, $this->db)));
    }

    public function testTransactionHelperNestsAndRollsBack(): void
    {
        $count = fn (): int => (int)$this->db->query('SELECT COUNT(*) FROM app_settings')->fetchColumn();
        $this->throws(\RuntimeException::class, fn () => sheetsTransaction($this->db, function () {
            sheetsSetSetting('a', '1', $this->db);
            sheetsTransaction($this->db, fn () => sheetsSetSetting('b', '2', $this->db));
            throw new \RuntimeException('boom');
        }));
        $this->assertSame(0, $count());
        $this->assertSame('ok', sheetsTransaction($this->db, function () {
            sheetsSetSetting('a', '1', $this->db);
            return sheetsTransaction($this->db, fn () => 'ok');
        }));
        $this->assertSame(1, $count());
        // An outer PDO transaction owns commit/rollback.
        $this->db->beginTransaction();
        sheetsTransaction($this->db, fn () => sheetsSetSetting('c', '3', $this->db));
        $this->db->rollBack();
        $this->assertSame(1, $count());
    }
}
