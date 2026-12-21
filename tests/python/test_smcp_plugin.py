"""Unit tests for the Sheets SMCP plugin (mocked transport)."""

from __future__ import annotations

import base64
import inspect
import json
import subprocess
import sys
from pathlib import Path
from urllib.parse import parse_qsl, urlparse

import pytest

from sheets_sdk import SheetsClient
from smcp_plugin.sheets import plugin, tool_profiles
from smcp_plugin.sheets.plugin import ToolError, call_tool, describe, get_tools

from conftest import FAKE_KEY

REPO_ROOT = Path(__file__).resolve().parents[2]


def err(code, message="boom", details=None, **extra):
    return {"success": False, "error": message,
            "error_object": {"code": code, "message": message, "details": details or {}}, **extra}


def path(fake):
    return urlparse(fake.last["url"]).path


def pairs(fake):
    return parse_qsl(urlparse(fake.last["url"]).query)


def names(profile):
    return {t["name"] for t in get_tools(profile)}


# ------------------------------------------------------------------ profiles


def test_profile_hierarchy():
    p = tool_profiles.PROFILES
    assert p["sheets_reader"] < p["sheets_proposer"] < p["sheets_admin"]
    assert p["companion_sheets"] > p["sheets_proposer"] and p["companion_sheets"] < p["sheets_admin"]
    assert tool_profiles.DEFAULT_PROFILE == "sheets_proposer"
    assert tool_profiles.POLICY_LEVEL_PROFILE == {"read_only": "sheets_reader", "propose": "sheets_proposer",
                                                  "full_manage": "sheets_admin"}
    assert set(tool_profiles.POLICY_LEVEL_PROFILE.values()) == set(tool_profiles.PRIVILEGE_CHAIN)


def test_only_admin_decides_proposals():
    for prof, tools in tool_profiles.PROFILES.items():
        has = tool_profiles.DECISION_TOOLS & tools
        assert (has == tool_profiles.DECISION_TOOLS) if prof == "sheets_admin" else not has, prof


def test_every_tool_is_in_a_profile_and_vice_versa():
    table = {t.full_name for t in plugin.TOOLS}
    in_profiles = set().union(*tool_profiles.PROFILES.values())
    assert table == in_profiles
    assert len(table) == len(plugin.TOOLS)
    assert all(n.startswith("sheets__") for n in table)


def test_reader_and_proposer_have_no_canonical_writes():
    reader, proposer, companion = names("sheets_reader"), names("sheets_proposer"), names("companion_sheets")
    for must in ("search", "get-workbook", "list-rows", "export-csv", "list-proposals", "health"):
        assert "sheets__" + must in reader
    for banned in ("create-workbook", "update-row", "batch-update-rows", "import-csv", "share-workbook",
                   "accept-proposal", "set-agent-policy", "create-proposal", "list-outbox"):
        assert "sheets__" + banned not in reader
    assert {"sheets__create-proposal", "sheets__withdraw-proposal"} <= proposer
    for banned in ("update-row", "create-row", "import-csv", "accept-proposal", "acquire-lease"):
        assert "sheets__" + banned not in proposer and "sheets__" + banned not in companion
    assert {"sheets__list-outbox", "sheets__ack-outbox"} <= companion


def test_every_tool_maps_to_a_client_method_with_matching_params():
    for t in plugin.TOOLS:
        if t.handler:
            continue
        method = getattr(SheetsClient, t.method or t.name.replace("-", "_"))
        sig = inspect.signature(method)
        accepts_kwargs = any(p.kind is p.VAR_KEYWORD for p in sig.parameters.values())
        for p in t.params:
            assert p.name in sig.parameters or accepts_kwargs, (t.name, p.name)


def test_manifest_matches_profiles():
    manifest = json.loads((REPO_ROOT / "smcp_plugin" / "sheets" / "manifest.json").read_text())
    assert manifest["tool_prefix"] == "sheets__" and manifest["default_profile"] == "sheets_proposer"
    assert {k: set(v) for k, v in manifest["profiles"].items()} == {
        k: set(v) for k, v in tool_profiles.PROFILES.items()}
    assert manifest["requires"]["packages"] == []


def test_normalize_and_allowed():
    assert tool_profiles.normalize_profile(None) == "sheets_proposer"
    assert tool_profiles.normalize_profile(" SHEETS_READER ") == "sheets_reader"
    with pytest.raises(ValueError):
        tool_profiles.normalize_profile("root")
    assert tool_profiles.tool_allowed("sheets__search", "sheets_reader")
    assert not tool_profiles.tool_allowed("sheets__update-row", "sheets_reader")


# ------------------------------------------------------------------ schemas & describe


def test_schema_shape():
    tools = {t["name"]: t for t in get_tools("sheets_admin")}
    upd = tools["sheets__update-row"]["inputSchema"]
    assert upd["required"] == ["row_id", "expected_version", "cells"] and upd["additionalProperties"] is False
    assert upd["properties"]["cells"]["type"] == "object"
    batch = tools["sheets__batch-update-rows"]["inputSchema"]["properties"]
    assert batch["updates"]["items"] == {"type": "object"} and "enum" in batch["operation"]
    grid = tools["sheets__grid-rows"]["inputSchema"]["properties"]
    assert grid["row_ids"]["items"] == {"type": "integer"}
    assert "required" not in tools["sheets__list-shares"]["inputSchema"]


def test_describe_and_env_profile(monkeypatch):
    d = describe()
    assert d["plugin"] == "sheets" and d["profile"] == "sheets_proposer" and d["tool_count"] == len(d["tools"])
    monkeypatch.setenv("SHEETS_TOOL_PROFILE", "sheets_reader")
    assert describe()["profile"] == "sheets_reader"
    monkeypatch.setenv("SHEETS_TOOL_PROFILE", "bogus")
    with pytest.raises(ToolError):
        describe()


# ------------------------------------------------------------------ call_tool


def test_call_success_and_status_rename(fake, client):
    fake.push(200, {"status": "ok", "db_ok": True})
    out = call_tool("health", {}, "sheets_reader", client=client)
    assert out == {"status": "success", "response_status": "ok", "db_ok": True}


def test_profile_refusal_happens_before_http(fake, client):
    out = call_tool("sheets__update-row", {"row_id": 1, "expected_version": 1, "cells": {"a": 1}},
                    "sheets_proposer", client=client)
    assert out["error_type"] == "tool_not_in_profile" and fake.calls == []
    out = call_tool("sheets__accept-proposal", {"proposal_id": 1}, "companion_sheets", client=client)
    assert out["error_type"] == "tool_not_in_profile" and fake.calls == []


def test_call_errors_never_raise(fake, client):
    assert call_tool("sheets__nope", {}, client=client)["error_type"] == "unknown_tool"
    assert call_tool("", {}, client=client)["error_type"] == "unknown_tool"
    assert call_tool("search", {}, "bad-profile", client=client)["error_type"] == "invalid_profile"
    assert call_tool("search", {}, client=client)["error_type"] == "invalid_arguments"  # q missing
    assert "Unknown argument" in call_tool("search", {"q": "x", "zzz": 1}, client=client)["error"]
    assert call_tool("search", {"q": 5}, client=client)["error_type"] == "invalid_arguments"
    assert call_tool("list-proposals", {"status": "maybe"}, client=client)["error_type"] == "invalid_arguments"
    assert call_tool("search", "not-a-dict", client=client)["error_type"] == "invalid_arguments"  # type: ignore[arg-type]
    assert fake.calls == []


def test_argument_coercion(fake, client):
    out = call_tool("list-rows", {"table-id": "7", "filters": "a:checked,b:empty", "limit": None}, client=client)
    assert out["status"] == "success"
    assert pairs(fake) == [("table_id", "7"), ("f", "a:checked"), ("f", "b:empty")]
    call_tool("list-outbox", {"unacked": "yes", "since_id": "3"}, "companion_sheets", client=client)
    assert ("unacked", "true") in pairs(fake) and ("since_id", "3") in pairs(fake)
    call_tool("list-outbox", {"unacked": "0"}, "companion_sheets", client=client)
    assert ("unacked", "false") in pairs(fake)
    call_tool("grid-rows", {"table_id": 1, "row_ids": ["4", 5]}, client=client)
    assert ("row_id", "4,5") in pairs(fake)
    call_tool("create-proposal", {"workbook_id": 1, "table_id": 2, "cells": '{"amount": 3}', "row_id": 4,
                                  "base_version": 1}, client=client)
    assert fake.json_body()["cells"] == {"amount": 3}
    bad = call_tool("create-proposal", {"workbook_id": 1, "table_id": 2, "cells": "{nope"}, client=client)
    assert bad["error_type"] == "invalid_arguments" and "JSON" in bad["error"]


def test_version_conflict_shape(fake, client):
    fake.push(409, err("row.version_conflict", "changed", {"expected_version": 1, "current_version": 4},
                       row={"id": 9, "version": 4}, current_version=4))
    out = call_tool("update-row", {"row_id": 9, "expected_version": 1, "cells": {"a": 1}}, "sheets_admin",
                    client=client)
    assert out["status"] == "error" and out["error_type"] == "version_conflict"
    assert out["current_version"] == 4 and out["live_row"]["id"] == 9 and out["live_workbook"] is None
    assert out["http_status"] == 409 and out["code"] == "row.version_conflict" and "hint" in out
    fake.push(409, err("workbook.version_conflict", "c", workbook={"id": 1, "version": 3}))
    out = call_tool("update-workbook", {"workbook_id": 1, "expected_version": 2, "title": "x"}, "sheets_admin",
                    client=client)
    assert out["live_workbook"]["version"] == 3 and out["current_version"] == 3
    fake.push(409, err("row.version_conflict", "n", rows=[{"id": 1}]))
    out = call_tool("delete-rows", {"table_id": 1, "rows": [{"row_id": 1, "expected_version": 1}]}, "sheets_admin",
                    client=client)
    assert out["conflicts"] == [{"id": 1}]


@pytest.mark.parametrize("status,code,etype", [
    (401, "auth.invalid_api_key", "authentication_error"),
    (403, "policy.write_denied", "policy_denied"),
    (404, "row.not_found", "not_found"),
    (422, "formula.read_only", "formula_read_only"),
    (429, "proposal.rate_limited", "rate_limited"),
    (400, "validation.invalid_cells", "api_error"),
])
def test_api_error_types(fake, client, status, code, etype):
    fake.push(status, err(code, "x", {"k": 1}), headers={"Retry-After": "5"})
    out = call_tool("get-row", {"row_id": 1}, client=client)
    assert out["status"] == "error" and out["error_type"] == etype and out["code"] == code
    assert out["details"] == {"k": 1}
    if etype == "rate_limited":
        assert out["retry_after"] == 5


def test_export_csv_tool(fake, client):
    fake.push(200, b"\xef\xbb\xbfName\r\nZo\xc3\xab\r\n", headers={"Content-Type": "text/csv; charset=utf-8",
                                                                   "Content-Disposition": 'attachment; filename="t.csv"'})
    out = call_tool("export-csv", {"table_id": 3, "view": "shown", "hide": ["qty"]}, "sheets_reader", client=client)
    assert out["status"] == "success" and out["content_text"] == "Name\r\nZoë\r\n" and out["filename"] == "t.csv"
    assert ("hide", "qty") in pairs(fake)
    fake.push(200, b"\xff\xfe\x00bad", headers={"Content-Type": "text/csv"})
    out = call_tool("export-csv", {"table_id": 3}, "sheets_reader", client=client)
    assert base64.b64decode(out["content_base64"]) == b"\xff\xfe\x00bad"


def test_csv_tools(fake, client, tmp_path):
    out = call_tool("preview-csv", {"csv": "a\n1\n"}, "sheets_admin", client=client)
    assert out["status"] == "success" and fake.json_body() == {"csv": "a\n1\n"}
    raw = b"a\n\xe9\n"
    call_tool("import-csv", {"csv_base64": base64.b64encode(raw).decode(), "mode": "workbook", "title": "T"},
              "sheets_admin", client=client)
    body = fake.json_body()
    assert base64.b64decode(body["csv_base64"]) == raw and body["title"] == "T"
    p = tmp_path / "x.csv"
    p.write_text("a\n1\n")
    call_tool("import-csv", {"path": str(p), "mode": "append", "table_id": 2, "expected_version": 1},
              "sheets_admin", client=client)
    assert fake.last["headers"]["Content-Type"].startswith("multipart/form-data")
    assert call_tool("import-csv", {}, "sheets_admin", client=client)["error_type"] == "invalid_arguments"
    assert call_tool("import-csv", {"csv": "a", "path": "b"}, "sheets_admin", client=client)["error_type"] \
        == "invalid_arguments"
    bad = call_tool("import-csv", {"csv_base64": "!!!"}, "sheets_admin", client=client)
    assert bad["error_type"] == "invalid_arguments" and "base64" in bad["error"]
    missing = call_tool("import-csv", {"path": str(tmp_path / "nope.csv")}, "sheets_admin", client=client)
    assert missing["error_type"] == "invalid_arguments" and "FileNotFoundError" in missing["error"]


def test_get_table_tool(fake, client):
    fake.push(200, {"success": True, "workbook": {"id": 1}, "tables": [{"id": 2}]})
    out = call_tool("get-table", {"workbook_id": 1, "table_id": 2}, "sheets_reader", client=client)
    assert out["table"] == {"id": 2}


# ------------------------------------------------------------------ configuration


def test_missing_api_key(monkeypatch):
    for v in plugin.API_KEY_ENV_VARS:
        monkeypatch.delenv(v, raising=False)
    out = call_tool("search", {"q": "x"})
    assert out["error_type"] == "configuration_error"


def test_env_client(monkeypatch, fake):
    monkeypatch.setenv("SHEETS_BASE_URL", "https://alias.test")
    monkeypatch.delenv("SHEETS_API_BASE_URL", raising=False)
    monkeypatch.setenv("SHEETS_API_KEY", FAKE_KEY)
    monkeypatch.delenv("SHEETS_SMCP_API_KEY", raising=False)
    c = plugin.make_client(transport=fake)
    assert c.base_url == "https://alias.test" and c.api_key == FAKE_KEY
    monkeypatch.setenv("SHEETS_API_BASE_URL", "https://primary.test/")
    assert plugin.make_client().base_url == "https://primary.test"
    monkeypatch.delenv("SHEETS_API_BASE_URL")
    monkeypatch.delenv("SHEETS_BASE_URL")
    assert plugin.make_client().base_url == plugin.DEFAULT_BASE_URL

    captured = {}
    real = plugin.make_client

    def fake_make(**kw):
        captured["called"] = True
        return real(transport=fake)

    monkeypatch.setattr(plugin, "make_client", fake_make)
    out = call_tool("search", {"q": "acme"})
    assert out["status"] == "success" and captured["called"] and fake.last["headers"]["X-API-Key"] == FAKE_KEY


# ------------------------------------------------------------------ CLI


def test_cli_describe_and_call(capsys, monkeypatch):
    assert plugin.main(["--describe", "--profile", "sheets_reader"]) == 0
    assert json.loads(capsys.readouterr().out)["profile"] == "sheets_reader"
    assert plugin.main([]) == 0
    capsys.readouterr()
    assert plugin.main(["--profile", "nope", "--describe"]) == 1
    assert json.loads(capsys.readouterr().out)["error_type"] == "invalid_profile"
    assert plugin.main(["call", "search", "{bad"]) == 1
    assert json.loads(capsys.readouterr().out)["error_type"] == "invalid_arguments"
    assert plugin.main(["call", "search", "[1]"]) == 1
    capsys.readouterr()
    for v in plugin.API_KEY_ENV_VARS:
        monkeypatch.delenv(v, raising=False)
    assert plugin.main(["call", "search", '{"q": "x"}']) == 1
    assert json.loads(capsys.readouterr().out)["error_type"] == "configuration_error"
    monkeypatch.setattr(plugin, "call_tool", lambda *a, **k: {"status": "success"})
    assert plugin.main(["call", "health"]) == 0
    with pytest.raises(SystemExit):
        plugin.main(["call"])


def test_cli_module_subprocess():
    out = subprocess.run([sys.executable, "-m", "smcp_plugin.sheets.plugin", "--describe"], cwd=REPO_ROOT,
                         capture_output=True, text=True, timeout=60, check=True)
    d = json.loads(out.stdout)
    assert d["profile"] in tool_profiles.PROFILES and d["tools"]
