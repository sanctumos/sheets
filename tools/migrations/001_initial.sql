-- Sanctum Sheets - initial schema (idempotent).

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    email TEXT NOT NULL UNIQUE,
    display_name TEXT NOT NULL DEFAULT '',
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'member' CHECK (role IN ('admin','member')),
    account_type TEXT NOT NULL DEFAULT 'human' CHECK (account_type IN ('human','agent')),
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','disabled')),
    must_change_password INTEGER NOT NULL DEFAULT 0,
    timezone TEXT NOT NULL DEFAULT 'UTC',
    skin_slug TEXT DEFAULT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS api_keys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    key_prefix TEXT NOT NULL,
    key_hash TEXT NOT NULL UNIQUE,
    key_kind TEXT NOT NULL DEFAULT 'standard' CHECK (key_kind IN ('standard','companion_bridge')),
    scopes_json TEXT NOT NULL DEFAULT '[]',
    last_used_at TEXT DEFAULT NULL,
    revoked_at TEXT DEFAULT NULL,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_api_keys_user ON api_keys(user_id);

CREATE TABLE IF NOT EXISTS workbooks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    title TEXT NOT NULL,
    version INTEGER NOT NULL DEFAULT 1,
    locked_by INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL,
    lock_expires_at TEXT DEFAULT NULL,
    share_token TEXT DEFAULT NULL UNIQUE,
    share_expires_at TEXT DEFAULT NULL,
    created_by_user_id INTEGER NOT NULL REFERENCES users(id),
    updated_by_user_id INTEGER NOT NULL REFERENCES users(id),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    trashed_at TEXT DEFAULT NULL
);
CREATE INDEX IF NOT EXISTS idx_workbooks_updated ON workbooks(updated_at);

CREATE TABLE IF NOT EXISTS sheet_tables (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workbook_id INTEGER NOT NULL REFERENCES workbooks(id) ON DELETE CASCADE,
    slug TEXT NOT NULL,
    name TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (workbook_id, slug)
);

CREATE TABLE IF NOT EXISTS sheet_columns (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    table_id INTEGER NOT NULL REFERENCES sheet_tables(id) ON DELETE CASCADE,
    slug TEXT NOT NULL,
    name TEXT NOT NULL,
    col_type TEXT NOT NULL DEFAULT 'text'
        CHECK (col_type IN ('text','number','date','checkbox','single_select')),
    options_json TEXT NOT NULL DEFAULT '[]',
    sort_order INTEGER NOT NULL DEFAULT 0,
    formula TEXT DEFAULT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (table_id, slug)
);

CREATE TABLE IF NOT EXISTS sheet_rows (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    table_id INTEGER NOT NULL REFERENCES sheet_tables(id) ON DELETE CASCADE,
    sort_order INTEGER NOT NULL DEFAULT 0,
    version INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_sheet_rows_table ON sheet_rows(table_id, sort_order);

CREATE TABLE IF NOT EXISTS sheet_cells (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    row_id INTEGER NOT NULL REFERENCES sheet_rows(id) ON DELETE CASCADE,
    column_id INTEGER NOT NULL REFERENCES sheet_columns(id) ON DELETE CASCADE,
    value_text TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (row_id, column_id)
);
CREATE INDEX IF NOT EXISTS idx_sheet_cells_column ON sheet_cells(column_id);

CREATE TABLE IF NOT EXISTS sheet_revisions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workbook_id INTEGER NOT NULL REFERENCES workbooks(id) ON DELETE CASCADE,
    version INTEGER NOT NULL,
    title TEXT NOT NULL,
    snapshot_json TEXT NOT NULL DEFAULT '{}',
    change_summary TEXT NOT NULL DEFAULT '',
    created_by INTEGER NOT NULL REFERENCES users(id),
    created_at TEXT NOT NULL,
    UNIQUE (workbook_id, version)
);

-- Revisions are immutable snapshots.
CREATE TRIGGER IF NOT EXISTS trg_sheet_revisions_no_update
BEFORE UPDATE ON sheet_revisions
BEGIN
    SELECT RAISE(ABORT, 'sheet_revisions are immutable');
END;

CREATE VIRTUAL TABLE IF NOT EXISTS sheets_fts USING fts5(
    workbook_id UNINDEXED,
    table_id UNINDEXED,
    row_id UNINDEXED,
    workbook_title,
    table_name,
    cell_text,
    tokenize = 'unicode61 remove_diacritics 2'
);

CREATE TABLE IF NOT EXISTS agent_policies (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    agent_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    workbook_id INTEGER DEFAULT NULL REFERENCES workbooks(id) ON DELETE CASCADE,
    level TEXT NOT NULL DEFAULT 'propose'
        CHECK (level IN ('read_only','propose','full_manage')),
    max_proposals_per_hour INTEGER NOT NULL DEFAULT 60,
    allow_public_share INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_agent_policies_agent_workbook
    ON agent_policies(agent_user_id, COALESCE(workbook_id, 0));

CREATE TABLE IF NOT EXISTS proposals (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    proposal_type TEXT NOT NULL DEFAULT 'cell_patch' CHECK (proposal_type IN ('cell_patch','row_patch')),
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','accepted','rejected','withdrawn')),
    workbook_id INTEGER NOT NULL REFERENCES workbooks(id) ON DELETE CASCADE,
    table_id INTEGER DEFAULT NULL REFERENCES sheet_tables(id) ON DELETE CASCADE,
    row_id INTEGER DEFAULT NULL REFERENCES sheet_rows(id) ON DELETE CASCADE,
    base_version INTEGER NOT NULL,
    patch_json TEXT NOT NULL DEFAULT '{}',
    rationale TEXT NOT NULL DEFAULT '',
    created_by_user_id INTEGER NOT NULL REFERENCES users(id),
    reviewed_by_user_id INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL,
    review_note TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    reviewed_at TEXT DEFAULT NULL
);
CREATE INDEX IF NOT EXISTS idx_proposals_workbook_status ON proposals(workbook_id, status);

CREATE TABLE IF NOT EXISTS outbox_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_type TEXT NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id INTEGER NOT NULL,
    payload_json TEXT NOT NULL DEFAULT '{}',
    actor_user_id INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL,
    acked_at TEXT DEFAULT NULL,
    acked_by_user_id INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_outbox_unacked ON outbox_events(acked_at, id);

CREATE TABLE IF NOT EXISTS webhooks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    url TEXT NOT NULL,
    secret TEXT NOT NULL,
    events_json TEXT NOT NULL DEFAULT '["*"]',
    is_active INTEGER NOT NULL DEFAULT 1,
    last_status_code INTEGER DEFAULT NULL,
    last_delivered_at TEXT DEFAULT NULL,
    last_error TEXT DEFAULT NULL,
    created_by_user_id INTEGER NOT NULL REFERENCES users(id),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    actor_user_id INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL,
    action TEXT NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id INTEGER DEFAULT NULL,
    details_json TEXT NOT NULL DEFAULT '{}',
    ip_address TEXT DEFAULT NULL,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_audit_entity ON audit_logs(entity_type, entity_id);

CREATE TABLE IF NOT EXISTS app_settings (
    key TEXT PRIMARY KEY,
    value TEXT,
    updated_at TEXT NOT NULL
);
