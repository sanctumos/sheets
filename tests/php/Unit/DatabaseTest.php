<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use PDOException;
use SanctumSheets\Tests\TestCase;

final class DatabaseTest extends TestCase
{
    private const TABLES = [
        'users', 'api_keys', 'workbooks', 'sheet_tables', 'sheet_columns', 'sheet_rows', 'sheet_cells',
        'sheet_revisions', 'sheets_fts', 'agent_policies', 'proposals', 'outbox_events', 'webhooks',
        'audit_logs', 'app_settings',
    ];
    private const T = '2026-01-01T00:00:00Z';

    /** @return array{0:PDO,1:int,2:int} db, workbook id, table id */
    private function seed(): array
    {
        $db = $this->tempDb();
        $t = self::T;
        $db->exec("INSERT INTO users (username,email,password_hash,created_at,updated_at) VALUES ('a','a@example.test','x','$t','$t')");
        $db->exec("INSERT INTO workbooks (slug,title,created_by_user_id,updated_by_user_id,created_at,updated_at) VALUES ('wb','WB',1,1,'$t','$t')");
        $db->exec("INSERT INTO sheet_tables (workbook_id,slug,name,created_at,updated_at) VALUES (1,'t','T','$t','$t')");
        return [$db, 1, 1];
    }

    private function col(PDO $db, string $slug, string $type = 'text'): void
    {
        $t = self::T;
        $db->exec("INSERT INTO sheet_columns (table_id,slug,name,col_type,created_at,updated_at) VALUES (1,'$slug','$slug','$type','$t','$t')");
    }

    private function fails(callable $fn): void
    {
        try {
            $fn();
        } catch (PDOException) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail('expected PDOException');
    }

    public function testAllTablesExist(): void
    {
        $db = $this->tempDb();
        $names = $db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (self::TABLES as $t) {
            $this->assertContains($t, $names, $t);
        }
        foreach (['charts', 'pivots', 'forms', 'attachments'] as $t) {
            $this->assertNotContains($t, $names);
        }
    }

    public function testMigrationsIdempotent(): void
    {
        [$db] = $this->seed();
        sheetsRunMigrations($db);
        sheetsRunMigrations($db);
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM workbooks')->fetchColumn());
        $again = sheetsOpenDb($this->tmpDir . '/test.db');
        $this->assertSame(1, (int)$again->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    public function testWalAndForeignKeysAndBusyTimeout(): void
    {
        [$db] = $this->seed();
        $this->assertSame('wal', strtolower((string)$db->query('PRAGMA journal_mode')->fetchColumn()));
        $this->assertSame(1, (int)$db->query('PRAGMA foreign_keys')->fetchColumn());
        $this->assertSame(5000, (int)$db->query('PRAGMA busy_timeout')->fetchColumn());
        $this->fails(fn () => $db->exec("INSERT INTO sheet_tables (workbook_id,slug,name,created_at,updated_at) VALUES (999,'s','n','x','x')"));
    }

    public function testFtsMatch(): void
    {
        $db = $this->tempDb();
        $db->exec("INSERT INTO sheets_fts (workbook_id,table_id,row_id,workbook_title,table_name,cell_text) VALUES (1,1,1,'Budget','Q1','quartz roadmap')");
        $db->exec("INSERT INTO sheets_fts (workbook_id,table_id,row_id,workbook_title,table_name,cell_text) VALUES (2,2,2,'Other','Misc','nothing')");
        $ids = $db->query("SELECT workbook_id FROM sheets_fts WHERE sheets_fts MATCH 'quartz'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['1'], array_map('strval', $ids));
        // ids are UNINDEXED: not searchable
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM sheets_fts WHERE sheets_fts MATCH 'row_id:2'")->fetchColumn());
    }

    public function testWorkbookUniqueness(): void
    {
        [$db] = $this->seed();
        $t = self::T;
        $ins = fn (string $slug, ?string $tok) => $db->exec(
            "INSERT INTO workbooks (slug,title,share_token,created_by_user_id,updated_by_user_id,created_at,updated_at)
             VALUES ('$slug','x'," . ($tok === null ? 'NULL' : "'$tok'") . ",1,1,'$t','$t')"
        );
        $ins('a', 'tok');
        $ins('b', null);
        $ins('c', null);
        $this->fails(fn () => $ins('wb', null));
        $this->fails(fn () => $ins('d', 'tok'));
    }

    public function testTableColumnCellUniqueness(): void
    {
        [$db] = $this->seed();
        $t = self::T;
        $this->fails(fn () => $db->exec("INSERT INTO sheet_tables (workbook_id,slug,name,created_at,updated_at) VALUES (1,'t','dup','$t','$t')"));
        $this->col($db, 'c1');
        $this->fails(fn () => $this->col($db, 'c1'));
        $db->exec("INSERT INTO sheet_rows (table_id,created_at,updated_at) VALUES (1,'$t','$t')");
        $db->exec("INSERT INTO sheet_cells (row_id,column_id,created_at,updated_at) VALUES (1,1,'$t','$t')");
        $this->assertSame('', $db->query('SELECT value_text FROM sheet_cells')->fetchColumn());
        $this->assertSame(1, (int)$db->query('SELECT version FROM sheet_rows')->fetchColumn());
        $this->fails(fn () => $db->exec("INSERT INTO sheet_cells (row_id,column_id,created_at,updated_at) VALUES (1,1,'$t','$t')"));
    }

    public function testColTypeCheck(): void
    {
        [$db] = $this->seed();
        foreach (['text', 'number', 'date', 'checkbox', 'single_select'] as $ty) {
            $this->col($db, "ok_$ty", $ty);
        }
        $this->assertSame('[]', $db->query("SELECT options_json FROM sheet_columns WHERE slug='ok_text'")->fetchColumn());
        $this->assertNull($db->query("SELECT formula FROM sheet_columns WHERE slug='ok_text'")->fetchColumn() ?: null);
        $this->fails(fn () => $this->col($db, 'bad', 'pivot'));
    }

    public function testRevisionUniqueAndImmutable(): void
    {
        [$db] = $this->seed();
        $t = self::T;
        $ins = "INSERT INTO sheet_revisions (workbook_id,version,title,created_by,created_at) VALUES (1,1,'t',1,'$t')";
        $db->exec($ins);
        $this->fails(fn () => $db->exec($ins));
        $this->fails(fn () => $db->exec("UPDATE sheet_revisions SET title='z'"));
    }

    public function testCascadeDeleteWorkbook(): void
    {
        [$db] = $this->seed();
        $t = self::T;
        $this->col($db, 'c1');
        $db->exec("INSERT INTO sheet_rows (table_id,created_at,updated_at) VALUES (1,'$t','$t')");
        $db->exec("INSERT INTO sheet_cells (row_id,column_id,value_text,created_at,updated_at) VALUES (1,1,'v','$t','$t')");
        $db->exec('DELETE FROM workbooks WHERE id = 1');
        foreach (['sheet_tables', 'sheet_columns', 'sheet_rows', 'sheet_cells'] as $tb) {
            $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM $tb")->fetchColumn(), $tb);
        }
    }

    public function testAgentPolicyAndProposalDefaults(): void
    {
        [$db] = $this->seed();
        $t = self::T;
        $db->exec("INSERT INTO agent_policies (agent_user_id,created_at,updated_at) VALUES (1,'$t','$t')");
        $this->assertSame('propose', $db->query('SELECT level FROM agent_policies')->fetchColumn());
        $this->fails(fn () => $db->exec("INSERT INTO agent_policies (agent_user_id,level,created_at,updated_at) VALUES (1,'full_manage','$t','$t')"));
        $this->fails(fn () => $db->exec("INSERT INTO agent_policies (agent_user_id,level,created_at,updated_at) VALUES (1,'bogus','$t','$t')"));
        $db->exec("INSERT INTO proposals (workbook_id,base_version,created_by_user_id,created_at,updated_at) VALUES (1,1,1,'$t','$t')");
        $this->assertSame('pending', $db->query('SELECT status FROM proposals')->fetchColumn());
    }

    public function testSettingsRoundTrip(): void
    {
        $db = $this->tempDb();
        $this->assertSame('d', sheetsGetSetting('k', 'd', $db));
        sheetsSetSetting('k', 'v1', $db);
        sheetsSetSetting('k', 'v2', $db);
        $this->assertSame('v2', sheetsGetSetting('k', null, $db));
        sheetsSetSetting('n', null, $db);
        $this->assertSame('d', sheetsGetSetting('n', 'd', $db));
    }

    public function testGetDbSingletonAndReset(): void
    {
        $a = sheetsGetDb();
        $this->assertSame($a, sheetsGetDb());
        sheetsResetDb();
        $this->assertNotSame($a, sheetsGetDb());
    }

    public function testUtcNowFormat(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', sheetsUtcNow());
    }

    public function testMigrationFileExists(): void
    {
        $this->assertFileExists(SHEETS_MIGRATIONS_DIR . '/001_initial.sql');
    }
}
