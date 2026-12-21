"""End-to-end: the Python SDK against a real ephemeral ``php -S`` Sanctum Sheets server (temp SQLite DB)."""

from __future__ import annotations

import contextlib
import json
import os
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Dict, Iterator

import pytest

from sheets_sdk import (
    SheetsApiError,
    SheetsAuthError,
    SheetsClient,
    SheetsFormulaReadOnlyError,
    SheetsNotFoundError,
    SheetsPolicyDeniedError,
    SheetsRateLimitError,
    SheetsVersionConflictError,
    is_api_key,
    row_filter,
)
from smcp_plugin.sheets import plugin

REPO_ROOT = Path(__file__).resolve().parents[2]
PUBLIC = REPO_ROOT / "public"
POLL_KEY = "pytest-poll-key-not-a-secret"

pytestmark = pytest.mark.skipif(
    shutil.which("php") is None or not (PUBLIC / "index.php").exists(),
    reason="php or the repository checkout is not available",
)

_MINT = r"""
require_once %(root)r . '/public/includes/database.php';
require_once %(root)r . '/public/includes/auth.php';
$u = (int)sheetsGetDb()->query("SELECT id FROM users WHERE username = 'admin'")->fetchColumn();
$k = sheetsCreateApiKey($u, 'pytest', []);
echo json_encode(['id' => $u, 'key' => $k['api_key']]);
"""

_MINT_BRIDGE = r"""
require_once %(root)r . '/public/includes/companion_bridge.php';
echo json_encode(['token' => sheetsCompanionUserToken(%(user)d)]);
"""

_MINT_AGENT_BRIDGE = r"""
require_once %(root)r . '/public/includes/auth.php';
echo json_encode(['token' => sheetsCreateApiKey(%(user)d, 'bridge', [], 'companion_bridge')['api_key']]);
"""


def _free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


def _php(code: str, env: Dict[str, str]) -> Dict[str, str]:
    out = subprocess.run(["php", "-r", code], env=env, check=True, capture_output=True, timeout=60, text=True)
    return json.loads(out.stdout.strip().splitlines()[-1])


@contextlib.contextmanager
def php_server(companion: bool = True) -> Iterator[Dict[str, object]]:
    """Start ``php -S 127.0.0.1:<port> -t public``; ALWAYS terminate/kill it and remove the temp dir."""
    workdir = Path(tempfile.mkdtemp(prefix="sanctum-sheets-pytest-"))
    env = dict(os.environ)
    env.update({
        "SHEETS_DB_PATH": str(workdir / "db" / "sheets.db"),
        "SHEETS_COMPANION_DB_PATH": str(workdir / "db" / "companion.db"),
        "SHEETS_COMPANION_ENABLED": "1" if companion else "0",
        "SHEETS_COMPANION_POLL_KEY": POLL_KEY if companion else "",
    })
    proc = None
    log = None
    try:
        (workdir / "db").mkdir()
        subprocess.run(
            ["php", str(REPO_ROOT / "tools" / "bootstrap-admin.php"), "--username=admin",
             "--email=admin@example.test", "--password=correct-horse-battery"],
            env=env, check=True, capture_output=True, timeout=60,
        )
        info = _php(_MINT % {"root": str(REPO_ROOT)}, env)
        port = _free_port()
        log = open(workdir / "php-server.log", "wb")
        proc = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env,
                                stdout=log, stderr=subprocess.STDOUT)
        base = f"http://127.0.0.1:{port}"
        deadline = time.time() + 20
        while time.time() < deadline:
            if proc.poll() is not None:
                raise RuntimeError("php -S exited early: " + (workdir / "php-server.log").read_text())
            try:
                with urllib.request.urlopen(base + "/api/health.php", timeout=1):
                    break
            except OSError:
                time.sleep(0.1)
        else:
            raise RuntimeError("php -S did not become ready")
        yield {"base_url": base, "admin_key": info["key"], "admin_id": int(info["id"]), "env": env}
    finally:
        if proc is not None:
            proc.terminate()
            try:
                proc.wait(timeout=5)
            except subprocess.TimeoutExpired:
                proc.kill()
                proc.wait(timeout=5)
        if log is not None:
            log.close()
        shutil.rmtree(workdir, ignore_errors=True)


@pytest.fixture(scope="module")
def server() -> Iterator[Dict[str, object]]:
    with php_server() as s:
        yield s


@pytest.fixture(scope="module")
def admin(server) -> SheetsClient:
    return SheetsClient(str(server["base_url"]), str(server["admin_key"]))


@pytest.fixture(scope="module")
def agent(server, admin) -> SheetsClient:
    user = admin.create_user("agent-one", "agent1@example.test", password="agent-password-123",
                             role="member", account_type="agent")["user"]
    key = admin.create_api_key("agent key", user_id=user["id"])["api_key"]["api_key"]
    client = SheetsClient(str(server["base_url"]), key)
    client.agent_user_id = user["id"]  # type: ignore[attr-defined]
    return client


def _setup_table(admin: SheetsClient, title: str):
    wb = admin.create_workbook(title)["workbook"]
    t = admin.create_table(wb["id"], "Deals", wb["version"])
    table, v = t["table"], t["workbook"]["version"]
    cols = {}
    for name, typ in (("Name", "text"), ("Amount", "number"), ("Qty", "number")):
        out = admin.create_column(table["id"], name, v, col_type=typ)
        cols[name], v = out["column"], out["workbook"]["version"]
    out = admin.create_column(table["id"], "Total", v, col_type="number", formula="= [Amount] * [Qty]", footer="sum")
    cols["Total"], v = out["column"], out["workbook"]["version"]
    return wb, table, cols, v


def test_health_and_auth(server, admin):
    h = admin.health()
    assert h["status"] == "ok" and h["db_ok"] is True and h["fts5_ok"] is True and "success" not in h
    assert is_api_key(server["admin_key"])
    with pytest.raises(SheetsAuthError) as e:
        SheetsClient(str(server["base_url"]), "sht_" + "f" * 48).list_workbooks()
    assert e.value.status_code == 401
    bearer = SheetsClient(str(server["base_url"]), str(server["admin_key"]), auth_scheme="bearer")
    assert bearer.list_workbooks()["success"] is True
    # Keys in the query string stay rejected.
    with pytest.raises(urllib.error.HTTPError) as http:
        urllib.request.urlopen(f"{server['base_url']}/api/list-workbooks.php?api_key={server['admin_key']}")
    assert http.value.code == 400
    assert json.loads(http.value.read())["error_object"]["code"] == "auth.query_key_rejected"


def test_workbook_table_column_row_lifecycle(admin):
    wb, table, cols, v = _setup_table(admin, "Pipeline")
    assert admin.get_table(wb["id"], table["id"])["table"]["id"] == table["id"]
    with pytest.raises(SheetsNotFoundError):
        admin.get_table(wb["id"], 999999)
    assert len(admin.list_columns(table["id"])["columns"]) == 4
    assert admin.list_tables(wb["id"])["tables"][0]["id"] == table["id"]

    ok = admin.validate_formula(table["id"], "= [Amount] + 1", name="Plus")
    assert ok["valid"] is True and ok["formula"].startswith("=")
    bad = admin.validate_formula(table["id"], "= C7 * 2", name="Bad")
    assert bad["valid"] is False and bad["error"]["code"]

    r1 = admin.create_row(table["id"], {"name": "Acme", "amount": "10", "qty": "3"})["row"]
    admin.create_row(table["id"], {"name": "Beta", "amount": "5", "qty": "2"})
    admin.create_row(table["id"], {"name": "Gamma", "amount": "100", "qty": "1"})
    assert r1["version"] == 1
    got = admin.get_row(r1["id"])["row"]
    assert got["cells"][str(cols["Total"]["id"])] in ("30", 30, "30.0")

    r1b = admin.update_row(r1["id"], 1, {"amount": "11"})["row"]
    assert r1b["version"] == 2
    with pytest.raises(SheetsVersionConflictError) as conflict:
        admin.update_row(r1["id"], 1, {"amount": "12"})
    assert conflict.value.code == "row.version_conflict"
    assert conflict.value.current_version == 2 and conflict.value.live_row["id"] == r1["id"]
    assert conflict.value.expected_version == 1
    with pytest.raises(SheetsFormulaReadOnlyError) as ro:
        admin.update_row(r1["id"], 2, {"total": "1"})
    assert ro.value.status_code == 422 and ro.value.code == "formula.read_only"

    listed = admin.list_rows(table["id"], sort="-amount", filters=[row_filter("amount", "gt", 6)])
    assert [r["id"] for r in listed["rows"]][0] != r1["id"]
    assert listed["meta"]["matched"] == 2 and listed["meta"]["total"] == 3
    foot = admin.table_footer(table["id"], filters=row_filter("name", "contains", "a"))
    assert "footers" in foot and foot["meta"]["total"] == 3
    grid = admin.grid_rows(table["id"], row_ids=[r1["id"]], locate=r1["id"])
    assert grid["rows"][0]["id"] == r1["id"]
    assert admin.search("Gamma")["rows"]

    batch = admin.batch_update_rows(table["id"], updates=[{"row_id": r1["id"], "expected_version": 1,
                                                           "cells": {"qty": "9"}}], operation="edit")
    assert batch["conflicts"] and batch["conflicts"][0]["row_id"] == r1["id"]
    batch = admin.batch_update_rows(table["id"], updates=[{"row_id": r1["id"], "expected_version": 2,
                                                           "cells": {"qty": "9"}}],
                                    creates=[{"cells": {"name": "Delta"}}], operation="paste")
    assert batch["rows"][0]["version"] == 3 and batch["created"]

    dry = admin.delete_rows(table["id"], [{"row_id": r1["id"], "expected_version": 3}], dry_run=True)
    assert dry["dry_run"] is True and dry["deleted"] == 0
    with pytest.raises(SheetsVersionConflictError) as stale:
        admin.delete_rows(table["id"], [{"row_id": r1["id"], "expected_version": 1}])
    assert stale.value.conflicts and stale.value.conflicts[0]["id"] == r1["id"]
    gone = admin.create_row(table["id"], {"name": "Temp"})["row"]
    assert admin.delete_row(gone["id"], 1)["deleted"] is True

    csv = admin.export_csv(table["id"])
    assert csv.content.startswith(b"\xef\xbb\xbf") and csv.content_type.startswith("text/csv")
    assert "Acme" in csv.text and csv.filename.endswith(".csv")
    shown = admin.export_csv(table["id"], view="shown", sort="name", filters=["amount:gt:50"], hide=["qty"])
    assert "Gamma" in shown.text and "Acme" not in shown.text

    # Structure writes under the workbook lock.
    v = admin.get_workbook(wb["id"])["workbook"]["version"]
    with pytest.raises(SheetsVersionConflictError) as wconf:
        admin.update_workbook(wb["id"], v - 1, title="Stale")
    assert wconf.value.code == "workbook.version_conflict" and wconf.value.live_workbook["id"] == wb["id"]
    assert wconf.value.current_version == v
    v = admin.update_workbook(wb["id"], v, title="Pipeline 2026")["workbook"]["version"]
    up = admin.update_column(cols["Qty"]["id"], v, name="Quantity")
    v = up["workbook"]["version"]
    v = admin.update_table(table["id"], v, name="Deals 2026")["workbook"]["version"]
    t2 = admin.create_table(wb["id"], "Scratch", v)
    v = t2["workbook"]["version"]
    extra = admin.create_column(t2["table"]["id"], "Note", v)
    v = admin.delete_column(extra["column"]["id"], extra["workbook"]["version"])["workbook"]["version"]
    v = admin.delete_table(t2["table"]["id"], v)["workbook"]["version"]

    snap = admin.snapshot_workbook(wb["id"], change_summary="Checkpoint")
    assert snap["revision"]["version"] == snap["workbook"]["version"]
    revs = admin.list_revisions(wb["id"], limit=5)["revisions"]
    assert revs and admin.get_revision(wb["id"], 1)["revision"]["version"] == 1
    restored = admin.restore_revision(wb["id"], snap["revision"]["version"], snap["workbook"]["version"])
    assert restored["workbook"]["version"] == snap["workbook"]["version"] + 1

    lease = admin.acquire_lease(wb["id"])["lease"]
    assert lease["active"]
    assert admin.renew_lease(wb["id"])["lease"]["active"]
    assert not admin.release_lease(wb["id"])["lease"]["active"]
    with pytest.raises(SheetsApiError) as nl:
        admin.renew_lease(wb["id"])
    assert nl.value.code == "lease.not_held"
    assert "workbook" in admin.end_edit_session(wb["id"])

    share = admin.share_workbook(wb["id"], expires_in_hours=24)["share"]
    assert share
    assert admin.get_share(wb["id"])["share"]
    assert admin.list_shares()["meta"]["count"] >= 1
    assert admin.revoke_share(wb["id"])["success"]

    assert admin.delete_workbook(wb["id"])["workbook"]["id"] == wb["id"]
    with pytest.raises(SheetsNotFoundError):
        admin.get_workbook(wb["id"])
    assert admin.list_workbooks(trashed_only=True)["workbooks"]
    assert admin.restore_workbook(wb["id"])["workbook"]["id"] == wb["id"]


def test_csv_preview_and_import(admin, tmp_path):
    preview = admin.preview_csv("name,amount\nA,1\nB,2\n", filename="p.csv")["preview"]
    assert preview
    imp = admin.import_csv("name,amount\nA,1\nB,2\n", mode="workbook", title="Imported", filename="a.csv")
    assert imp["imported_rows"] == 2 and imp["workbook"]["title"] == "Imported"
    wb = imp["workbook"]
    raw = "name,city\nZoë,Köln\n".encode("windows-1252")
    imp2 = admin.import_csv(raw, mode="table", workbook_id=wb["id"], expected_version=wb["version"],
                            encoding="windows-1252", filename="w.csv")
    assert imp2["imported_rows"] == 1
    path = tmp_path / "upload.csv"
    path.write_text("name,amount\nC,3\n", encoding="utf-8")
    imp3 = admin.import_csv(file=path, mode="append", table_id=imp["table"]["id"],
                            expected_version=imp2["workbook"]["version"])
    assert imp3["imported_rows"] == 1
    assert admin.preview_csv(file=path, first_row_is_column_names=True)["preview"]


def test_agent_policy_and_proposal_flow(admin, agent):
    aid = agent.agent_user_id  # type: ignore[attr-defined]
    wb, table, cols, _v = _setup_table(admin, "Agent workbook")
    row = admin.create_row(table["id"], {"name": "Acme", "amount": "10"})["row"]

    pol = admin.get_agent_policy(aid)
    assert pol["effective_level"] == "propose"
    assert pol["effective_max_proposals_per_hour"] == 20 and pol["effective_allow_public_share"] is False

    # default propose: reads OK, canonical writes denied, proposals allowed
    assert agent.list_rows(table["id"])["rows"]
    with pytest.raises(SheetsPolicyDeniedError) as denied:
        agent.update_row(row["id"], row["version"], {"amount": "99"})
    assert denied.value.code == "policy.write_denied"
    with pytest.raises(SheetsPolicyDeniedError):
        agent.share_workbook(wb["id"])

    prop = agent.create_proposal(wb["id"], table["id"], {"amount": "20"}, row_id=row["id"],
                                 base_version=row["version"], rationale="update")["proposal"]
    assert prop["status"] == "pending" and prop["proposal_type"] == "cell_patch"
    with pytest.raises(SheetsFormulaReadOnlyError):
        agent.create_proposal(wb["id"], table["id"], {"total": "1"}, row_id=row["id"], base_version=row["version"])
    with pytest.raises(SheetsVersionConflictError) as stale:
        agent.create_proposal(wb["id"], table["id"], {"amount": "21"}, row_id=row["id"], base_version=0)
    assert stale.value.code == "proposal.stale" and stale.value.current_version == row["version"]
    with pytest.raises(SheetsPolicyDeniedError) as human:
        agent.accept_proposal(prop["id"])
    assert human.value.code == "auth.human_required"
    assert any(p["id"] == prop["id"] for p in admin.list_proposals(workbook_id=wb["id"], status="pending")["proposals"])
    assert agent.get_proposal(prop["id"])["proposal"]["id"] == prop["id"]
    accepted = admin.accept_proposal(prop["id"])
    assert accepted["proposal"]["status"] == "accepted" and accepted["row"]["version"] == row["version"] + 1

    live = accepted["row"]
    p2 = agent.create_proposal(wb["id"], table["id"], {"amount": "30"}, row_id=live["id"],
                               base_version=live["version"])["proposal"]
    edited = admin.accept_proposal(p2["id"], cells={"amount": "31"}, expected_version=live["version"])
    assert edited["row"]["version"] == live["version"] + 1

    new_row = agent.create_proposal(wb["id"], table["id"], {"name": "New"}, proposal_type="row_patch")["proposal"]
    assert admin.reject_proposal(new_row["id"], review_note="no")["proposal"]["status"] == "rejected"
    assert admin.undo_reject_proposal(new_row["id"])["proposal"]["status"] == "pending"
    assert agent.withdraw_proposal(new_row["id"])["proposal"]["status"] == "withdrawn"

    # read_only globally, but a per-workbook override beats the global row
    admin.set_agent_policy(aid, "read_only")
    with pytest.raises(SheetsPolicyDeniedError) as ro:
        agent.create_proposal(wb["id"], table["id"], {"amount": "1"}, row_id=live["id"],
                              base_version=edited["row"]["version"])
    assert ro.value.code == "policy.proposal_denied"
    admin.set_agent_policy(aid, "full_manage", workbook_id=wb["id"], max_proposals_per_hour=1)
    assert admin.get_agent_policy(aid, workbook_id=wb["id"])["effective_level"] == "full_manage"
    assert agent.update_row(live["id"], edited["row"]["version"], {"amount": "40"})["row"]["id"] == live["id"]
    # the hourly cap (1 on the override; 3 already this hour) -> 429
    with pytest.raises(SheetsRateLimitError) as rl:
        agent.create_proposal(wb["id"], table["id"], {"name": "Cap"}, proposal_type="row_patch")
    assert rl.value.code == "proposal.rate_limited" and rl.value.status_code == 429
    assert len(admin.list_agent_policies(agent_user_id=aid)["policies"]) == 2
    admin.set_agent_policy(aid, "propose")
    admin.set_agent_policy(aid, "propose", workbook_id=wb["id"], max_proposals_per_hour=20)


def test_admin_only_endpoints(admin, agent):
    with pytest.raises(SheetsPolicyDeniedError):
        agent.list_users()
    assert admin.list_users(account_type="agent")["users"]
    assert admin.list_audit_logs(limit=3)["audit_logs"]
    keys = admin.list_api_keys()["api_keys"]
    assert keys
    extra = admin.create_api_key("temp")["api_key"]
    assert admin.revoke_api_key(extra["id"])["revoked"] is True
    assert admin.update_user(display_name="Admin Person")["user"]["display_name"] == "Admin Person"


def test_webhooks_and_outbox_ack(admin):
    wh = admin.create_webhook("https://hooks.example.test/x", events=["workbook.created"], name="x")["webhook"]
    assert admin.list_webhooks()["webhooks"]
    assert admin.update_webhook(wh["id"], is_active=False)["webhook"]["is_active"] is False
    assert admin.delete_webhook(wh["id"])["deleted"] is True
    events = admin.list_outbox(limit=5, unacked=True)["events"]
    assert events
    assert admin.ack_outbox(events[0]["id"])["event"]["id"] == events[0]["id"]


def test_plugin_against_live_server(admin, agent):
    wb, table, _cols, _v = _setup_table(admin, "Plugin workbook")
    row = admin.create_row(table["id"], {"name": "Row"})["row"]
    out = plugin.call_tool("sheets__list-rows", {"table_id": table["id"], "filters": ["name:contains:ro"]},
                           "sheets_reader", client=agent)
    assert out["status"] == "success" and out["meta"]["matched"] == 1
    denied = plugin.call_tool("sheets__update-row", {"row_id": row["id"], "expected_version": 1,
                                                     "cells": {"name": "x"}}, "sheets_admin", client=agent)
    assert denied["error_type"] == "policy_denied"
    conflict = plugin.call_tool("sheets__update-row", {"row_id": row["id"], "expected_version": 9,
                                                       "cells": {"name": "x"}}, "sheets_admin", client=admin)
    assert conflict["error_type"] == "version_conflict" and conflict["current_version"] == 1
    assert conflict["live_row"]["id"] == row["id"]
    ro = plugin.call_tool("sheets__update-row", {"row_id": row["id"], "expected_version": 1,
                                                 "cells": {"total": "3"}}, "sheets_admin", client=admin)
    assert ro["error_type"] == "formula_read_only"
    prop = plugin.call_tool("sheets__create-proposal", {"workbook_id": wb["id"], "table_id": table["id"],
                                                        "row_id": row["id"], "base_version": 1,
                                                        "cells": {"name": "Proposed"}},
                            "companion_sheets", client=agent)
    assert prop["status"] == "success" and prop["proposal"]["status"] == "pending"
    csv = plugin.call_tool("sheets__export-csv", {"table_id": table["id"]}, "sheets_reader", client=agent)
    assert "Row" in csv["content_text"]


def test_companion_bridge_roundtrip(server, admin, agent):
    env = server["env"]  # type: ignore[index]
    root = str(REPO_ROOT)
    bridge = admin.companion(POLL_KEY)
    h = bridge.health()
    assert h["enabled"] is True and h["db_ok"] is True

    human_token = _php(_MINT_BRIDGE % {"root": root, "user": server["admin_id"]}, env)["token"]
    user_side = admin.companion(human_token)
    # The human companion token is refused on /api/* (403): the companion never writes as the human.
    with pytest.raises(SheetsPolicyDeniedError):
        SheetsClient(str(server["base_url"]), human_token).list_workbooks()

    wb, table, _cols, wb_version = _setup_table(admin, "Companion workbook")
    thread = user_side.create_thread("Help")["thread"]
    ctx = {"page": "workbook", "workbook_id": wb["id"], "workbook_version": 1, "table_id": table["id"],
           "row_id": None, "column_id": None, "filter_active": False, "focused_proposal_id": None,
           "cell_value": "must be dropped"}
    sent = user_side.send_message("Sum the deals?", thread_id=thread["id"], context=ctx)
    assert sent["success"] is True
    assert user_side.list_threads()["threads"]

    polled = bridge.poll(since_id=0)
    msg = polled["messages"][-1]
    assert set(msg["context"]) == {"page", "workbook_id", "workbook_version", "table_id", "row_id", "column_id",
                                   "filter_active", "focused_proposal_id"}
    assert msg["context"]["workbook_version"] == wb_version  # from the DB, not the client's 1
    assert "cell_value" not in msg["context"]
    assert polled["next_since_id"] >= msg["message_id"]
    assert bridge.ack([msg["message_id"]])["acked"] == 1

    # The companion agent's own bridge key also polls; its standard key files the proposal.
    agent_token = _php(_MINT_AGENT_BRIDGE % {"root": root, "user": agent.agent_user_id}, env)["token"]  # type: ignore[attr-defined]
    assert "messages" in agent.companion(agent_token).poll()
    reply = bridge.reply(msg["thread_id"], "Done.", in_reply_to_id=msg["message_id"], metadata={"proposal_id": 1})
    assert reply["message"]["body"] == "Done."
    msgs = user_side.list_messages(msg["thread_id"])["messages"]
    assert len(msgs) == 2

    with pytest.raises(SheetsAuthError):
        admin.companion("wrong-poll-key").poll()
    with pytest.raises(SheetsPolicyDeniedError):
        admin.companion(str(server["admin_key"])).poll()  # a standard key is not a poller


def test_companion_ships_off():
    with php_server(companion=False) as s:
        off = SheetsClient(str(s["base_url"]), str(s["admin_key"])).companion(POLL_KEY)
        assert off.health()["enabled"] is False
        with pytest.raises(SheetsApiError) as e:
            off.poll()
        assert e.value.status_code == 503 and e.value.code == "companion.disabled"
