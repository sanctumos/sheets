"""Unit tests for sheets_sdk with a mocked transport."""

from __future__ import annotations

import base64
import io
import json
import urllib.error
from urllib.parse import parse_qs, parse_qsl, urlparse

import pytest

import sheets_sdk
from sheets_sdk import (
    CompanionBridgeClient,
    Download,
    SheetsApiError,
    SheetsAuthError,
    SheetsClient,
    SheetsFormulaReadOnlyError,
    SheetsNotFoundError,
    SheetsPolicyDeniedError,
    SheetsRateLimitError,
    SheetsVersionConflictError,
    is_api_key,
    policy_rank,
    row_filter,
)
from sheets_sdk import client as client_mod

from conftest import FAKE_KEY


def err(code, message="boom", details=None, **extra):
    return {"success": False, "error": message,
            "error_object": {"code": code, "message": message, "details": details or {}}, **extra}


def query(fake):
    return {k: v[0] for k, v in parse_qs(urlparse(fake.last["url"]).query).items()}


def pairs(fake):
    return parse_qsl(urlparse(fake.last["url"]).query)


def path(fake):
    return urlparse(fake.last["url"]).path


# ------------------------------------------------------------------ models & plumbing


def test_models_and_exports():
    assert policy_rank("read_only") == 1 and policy_rank("full_manage") == 3 and policy_rank("nope") == 0
    assert sheets_sdk.DEFAULT_POLICY_LEVEL == "propose" and sheets_sdk.DEFAULT_MAX_PROPOSALS_PER_HOUR == 20
    assert sheets_sdk.MAX_PROPOSALS_PER_HOUR_RANGE == (1, 1000)
    assert sheets_sdk.PROPOSAL_TYPES == ("cell_patch", "row_patch")
    assert len(sheets_sdk.COMPANION_CONTEXT_KEYS) == 8
    assert "workbook.updated" in sheets_sdk.OUTBOX_EVENTS
    assert is_api_key(FAKE_KEY) and not is_api_key("sht_short") and not is_api_key(None)
    assert sheets_sdk.__version__


def test_row_filter():
    assert row_filter("done", "checked") == "done:checked"
    assert row_filter("amount", "gt", 5) == "amount:gt:5"
    assert row_filter("status", "any", ["Won", "a,b"]) == "status:any:Won,a\\,b"


def test_download_text():
    assert Download(b"\xef\xbb\xbfa,b\r\n").text == "a,b\r\n"


def test_auth_header_and_url(fake, client):
    client.health()
    assert fake.last["headers"]["X-API-Key"] == FAKE_KEY
    assert fake.last["url"] == "https://sheets.test/api/health.php"
    assert fake.last["method"] == "GET"
    assert "api_key" not in fake.last["url"]
    SheetsClient("https://sheets.test", transport=fake).health()
    assert "X-API-Key" not in fake.last["headers"] and "Authorization" not in fake.last["headers"]
    SheetsClient("https://sheets.test", FAKE_KEY, transport=fake, auth_scheme="bearer").health()
    assert fake.last["headers"]["Authorization"] == f"Bearer {FAKE_KEY}"
    with pytest.raises(ValueError):
        SheetsClient("https://sheets.test", FAKE_KEY, auth_scheme="query")


def test_query_encoding_drops_none_repeats_lists(fake, client):
    client.list_rows(7, sort="-close", filters=["status:any:Won,Lost", "amount:gt:1000"], limit=5)
    assert pairs(fake) == [("table_id", "7"), ("limit", "5"), ("sort", "-close"),
                           ("f", "status:any:Won,Lost"), ("f", "amount:gt:1000")]
    client.list_rows(7, filters="name:contains:x")
    assert pairs(fake) == [("table_id", "7"), ("f", "name:contains:x")]
    client.list_workbooks(include_trashed=True, trashed_only=False)
    assert query(fake) == {"include_trashed": "true", "trashed_only": "false"}


def test_post_sends_json_and_compacts(fake, client):
    client.create_workbook("T")
    assert fake.last["method"] == "POST" and path(fake) == "/api/create-workbook.php"
    assert fake.last["headers"]["Content-Type"] == "application/json"
    assert fake.json_body() == {"title": "T"}


def test_non_json_and_non_object_success(fake, client):
    fake.push(200, b"<html>")
    with pytest.raises(SheetsApiError) as e:
        client.health()
    assert e.value.code == "http.invalid_json"
    fake.push(200, b"[1]")
    with pytest.raises(SheetsApiError):
        client.health()


def test_default_transport_paths(monkeypatch):
    class Resp:
        status = 200
        headers = {"Content-Type": "application/json"}

        def read(self):
            return b'{"success": true}'

        def __enter__(self):
            return self

        def __exit__(self, *a):
            return False

    seen = {}

    def ok(req, timeout):
        seen["url"], seen["method"] = req.full_url, req.get_method()
        return Resp()

    monkeypatch.setattr(client_mod.urllib.request, "urlopen", ok)
    assert SheetsClient("http://h", FAKE_KEY).list_shares()["success"] is True
    assert seen == {"url": "http://h/api/list-shares.php", "method": "GET"}

    def http_error(req, timeout):
        raise urllib.error.HTTPError(req.full_url, 404, "nf", {"X": "1"},
                                     io.BytesIO(json.dumps(err("row.not_found")).encode()))

    monkeypatch.setattr(client_mod.urllib.request, "urlopen", http_error)
    with pytest.raises(SheetsNotFoundError):
        SheetsClient("http://h", FAKE_KEY).get_row(1)

    def down(req, timeout):
        raise urllib.error.URLError("refused")

    monkeypatch.setattr(client_mod.urllib.request, "urlopen", down)
    with pytest.raises(SheetsApiError) as e:
        SheetsClient("http://h", FAKE_KEY).health()
    assert e.value.code == "http.transport"


# ------------------------------------------------------------------ errors


@pytest.mark.parametrize("status,cls", [(401, SheetsAuthError), (403, SheetsPolicyDeniedError),
                                        (404, SheetsNotFoundError), (400, SheetsApiError), (500, SheetsApiError)])
def test_error_mapping(fake, client, status, cls):
    fake.push(status, err("x.code", "nope"))
    with pytest.raises(cls) as e:
        client.get_workbook(1)
    assert type(e.value) is cls
    assert e.value.status_code == status and e.value.code == "x.code" and str(e.value) == "nope"
    assert e.value.response["success"] is False


def test_policy_denied_is_auth_subclass():
    assert issubclass(SheetsPolicyDeniedError, SheetsAuthError)
    assert issubclass(SheetsFormulaReadOnlyError, SheetsApiError)


def test_non_json_error_and_empty(fake, client):
    fake.push(502, b"Bad gateway")
    with pytest.raises(SheetsApiError) as e:
        client.health()
    assert e.value.code == "http.error" and str(e.value) == "Bad gateway" and e.value.response == {}
    fake.push(500, b"")
    with pytest.raises(SheetsApiError) as e:
        client.health()
    assert str(e.value) == "HTTP 500"
    fake.push(500, {"success": False})
    with pytest.raises(SheetsApiError) as e:
        client.health()
    assert str(e.value) == "HTTP 500" and e.value.code is None


def test_row_version_conflict(fake, client):
    live = {"id": 1, "version": 5, "cells": {}}
    fake.push(409, err("row.version_conflict", "changed", {"expected_version": 3, "current_version": 5},
                       row=live, current_version=5))
    with pytest.raises(SheetsVersionConflictError) as e:
        client.update_row(1, 3, {"amount": 1})
    assert e.value.live_row == live and e.value.live == live and e.value.live_workbook is None
    assert e.value.current_version == 5 and e.value.expected_version == 3 and e.value.conflicts == []


def test_workbook_version_conflict(fake, client):
    fake.push(409, err("workbook.version_conflict", "c", {"expected_version": 1},
                       workbook={"id": 2, "version": 6}))
    with pytest.raises(SheetsVersionConflictError) as e:
        client.update_workbook(2, 1, title="x")
    assert e.value.live_workbook["id"] == 2 and e.value.current_version == 6 and e.value.live_row is None


def test_proposal_stale_and_multi_row_conflict(fake, client):
    fake.push(409, err("proposal.stale", "stale", {"base_version": 1, "current_version": 9}))
    with pytest.raises(SheetsVersionConflictError) as e:
        client.accept_proposal(1)
    assert e.value.current_version == 9 and e.value.expected_version == 1 and e.value.live is None
    fake.push(409, err("row.version_conflict", "2 rows", rows=[{"id": 1, "version": 2}, "junk"]))
    with pytest.raises(SheetsVersionConflictError) as e:
        client.delete_rows(3, [{"row_id": 1, "expected_version": 1}])
    assert e.value.conflicts == [{"id": 1, "version": 2}] and e.value.current_version is None
    assert e.value.expected_version is None


def test_other_409_is_plain_api_error(fake, client):
    fake.push(409, err("lease.held", "held", lease={"active": True}))
    with pytest.raises(SheetsApiError) as e:
        client.acquire_lease(1)
    assert not isinstance(e.value, SheetsVersionConflictError)
    assert e.value.code == "lease.held" and e.value.response["lease"]["active"] is True


def test_formula_read_only(fake, client):
    fake.push(422, err("formula.read_only", "computed", {"column_id": 4, "column_slug": "total"}))
    with pytest.raises(SheetsFormulaReadOnlyError) as e:
        client.update_row(1, 1, {"total": 3})
    assert e.value.status_code == 422 and e.value.details["column_slug"] == "total"
    fake.push(422, err("validation.other", "x"))
    with pytest.raises(SheetsApiError) as e2:
        client.update_row(1, 1, {"total": 3})
    assert not isinstance(e2.value, SheetsFormulaReadOnlyError)


def test_rate_limit_retry_after(fake, client):
    fake.push(429, err("rate_limit.exceeded", "slow", {"retry_after": 99}), headers={"retry-after": "12"})
    with pytest.raises(SheetsRateLimitError) as e:
        client.share_workbook(1)
    assert e.value.retry_after == 12
    fake.push(429, err("rate_limit.exceeded", "slow", {"retry_after": 7}))
    with pytest.raises(SheetsRateLimitError) as e:
        client.export_csv(1)
    assert e.value.retry_after == 7
    fake.push(429, err("proposal.rate_limited", "cap", {"max_proposals_per_hour": 20}))
    with pytest.raises(SheetsRateLimitError) as e:
        client.create_proposal(1, 2, {"a": 1}, row_id=3, base_version=1)
    assert e.value.retry_after is None and e.value.code == "proposal.rate_limited"
    fake.push(429, err("x", "x"), headers={"Retry-After": "soon"})
    with pytest.raises(SheetsRateLimitError) as e:
        client.health()
    assert e.value.retry_after is None


# ------------------------------------------------------------------ endpoints: routes & params

ROUTES = [
    (lambda c: c.list_users("agent", True), "GET", "/api/list-users.php",
     {"account_type": "agent", "include_disabled": "true"}),
    (lambda c: c.create_user("u", "u@x", "pw", "member", "agent", display_name="U"), "POST", "/api/create-user.php",
     {"username": "u", "email": "u@x", "password": "pw", "role": "member", "account_type": "agent",
      "display_name": "U"}),
    (lambda c: c.update_user(3, display_name="D"), "POST", "/api/update-user.php", {"user_id": 3, "display_name": "D"}),
    (lambda c: c.create_api_key("k", 3, ["a"]), "POST", "/api/create-api-key.php",
     {"name": "k", "user_id": 3, "scopes": ["a"]}),
    (lambda c: c.list_api_keys(all_keys=True), "GET", "/api/list-api-keys.php", {"all": "1"}),
    (lambda c: c.revoke_api_key(4), "POST", "/api/revoke-api-key.php", {"key_id": 4}),
    (lambda c: c.list_audit_logs(1, "row.update", "row", 2, 10, 5), "GET", "/api/list-audit-logs.php",
     {"actor_user_id": "1", "action": "row.update", "entity_type": "row", "entity_id": "2", "limit": "10",
      "offset": "5"}),
    (lambda c: c.get_workbook(1, include_rows=True), "GET", "/api/get-workbook.php", {"id": "1", "include_rows": "true"}),
    (lambda c: c.update_workbook(1, 2, title="T"), "POST", "/api/update-workbook.php",
     {"id": 1, "expected_version": 2, "title": "T"}),
    (lambda c: c.delete_workbook(1), "POST", "/api/delete-workbook.php", {"id": 1}),
    (lambda c: c.restore_workbook(1), "POST", "/api/restore-workbook.php", {"id": 1}),
    (lambda c: c.snapshot_workbook(1, "cp", 3), "POST", "/api/snapshot-workbook.php",
     {"workbook_id": 1, "change_summary": "cp", "expected_version": 3}),
    (lambda c: c.end_edit_session(1), "POST", "/api/end-edit-session.php", {"workbook_id": 1}),
    (lambda c: c.list_revisions(1, 5, 0), "GET", "/api/list-workbook-revisions.php",
     {"workbook_id": "1", "limit": "5", "offset": "0"}),
    (lambda c: c.get_revision(1, 2), "GET", "/api/get-workbook-revision.php", {"workbook_id": "1", "version": "2"}),
    (lambda c: c.restore_revision(1, 2, 5), "POST", "/api/restore-workbook-revision.php",
     {"workbook_id": 1, "version": 2, "expected_version": 5}),
    (lambda c: c.acquire_lease(1, force=True), "POST", "/api/acquire-workbook-lease.php", {"id": 1, "force": True}),
    (lambda c: c.acquire_lease(1), "POST", "/api/acquire-workbook-lease.php", {"id": 1}),
    (lambda c: c.renew_lease(1), "POST", "/api/renew-workbook-lease.php", {"id": 1}),
    (lambda c: c.release_lease(1), "POST", "/api/release-workbook-lease.php", {"id": 1}),
    (lambda c: c.list_tables(1), "GET", "/api/list-tables.php", {"workbook_id": "1"}),
    (lambda c: c.create_table(1, "T", 2, slug="t"), "POST", "/api/create-table.php",
     {"workbook_id": 1, "name": "T", "slug": "t", "expected_version": 2}),
    (lambda c: c.update_table(3, 2, sort_order=1), "POST", "/api/update-table.php",
     {"id": 3, "expected_version": 2, "sort_order": 1}),
    (lambda c: c.delete_table(3, 2), "POST", "/api/delete-table.php", {"id": 3, "expected_version": 2}),
    (lambda c: c.list_columns(3), "GET", "/api/list-columns.php", {"table_id": "3"}),
    (lambda c: c.create_column(3, "Total", 2, "number", footer="sum", formula="= [A] * 2"), "POST",
     "/api/create-column.php",
     {"table_id": 3, "name": "Total", "col_type": "number", "footer": "sum", "formula": "= [A] * 2",
      "expected_version": 2}),
    (lambda c: c.update_column(4, 2, formula=""), "POST", "/api/update-column.php",
     {"id": 4, "expected_version": 2, "formula": ""}),
    (lambda c: c.delete_column(4, 2), "POST", "/api/delete-column.php", {"id": 4, "expected_version": 2}),
    (lambda c: c.validate_formula(3, "= [A]", column_id=4), "POST", "/api/validate-formula.php",
     {"table_id": 3, "formula": "= [A]", "column_id": 4}),
    (lambda c: c.get_row(9), "GET", "/api/get-row.php", {"id": "9"}),
    (lambda c: c.create_row(3), "POST", "/api/create-row.php", {"table_id": 3}),
    (lambda c: c.create_row(3, {"name": "x"}), "POST", "/api/create-row.php", {"table_id": 3, "cells": {"name": "x"}}),
    (lambda c: c.update_row(9, 1, {"7": "v"}), "POST", "/api/update-row.php",
     {"id": 9, "expected_version": 1, "cells": {"7": "v"}}),
    (lambda c: c.delete_row(9, 1), "POST", "/api/delete-row.php", {"id": 9, "expected_version": 1}),
    (lambda c: c.batch_update_rows(3, [{"row_id": 9, "expected_version": 1, "cells": {}}], operation="clear"),
     "POST", "/api/batch-update-rows.php",
     {"table_id": 3, "operation": "clear", "updates": [{"row_id": 9, "expected_version": 1, "cells": {}}]}),
    (lambda c: c.delete_rows(3, [{"row_id": 9, "expected_version": 1}], dry_run=True), "POST", "/api/delete-rows.php",
     {"table_id": 3, "rows": [{"row_id": 9, "expected_version": 1}], "dry_run": True}),
    (lambda c: c.search("acme", workbook_id=1, limit=2), "GET", "/api/search.php",
     {"q": "acme", "workbook_id": "1", "limit": "2"}),
    (lambda c: c.create_proposal(1, 2, {"a": 1}, row_id=3, base_version=4, rationale="r"), "POST",
     "/api/create-proposal.php",
     {"proposal_type": "cell_patch", "workbook_id": 1, "table_id": 2, "row_id": 3, "base_version": 4,
      "cells": {"a": 1}, "rationale": "r"}),
    (lambda c: c.create_proposal(1, 2, {"a": 1}, proposal_type="row_patch"), "POST", "/api/create-proposal.php",
     {"proposal_type": "row_patch", "workbook_id": 1, "table_id": 2, "cells": {"a": 1}}),
    (lambda c: c.list_proposals(1, "pending", 5, 10, 0), "GET", "/api/list-proposals.php",
     {"workbook_id": "1", "status": "pending", "created_by_user_id": "5", "limit": "10", "offset": "0"}),
    (lambda c: c.get_proposal(5), "GET", "/api/get-proposal.php", {"id": "5"}),
    (lambda c: c.accept_proposal(5), "POST", "/api/accept-proposal.php", {"id": 5}),
    (lambda c: c.accept_proposal(5, cells={"a": 2}, expected_version=3), "POST", "/api/accept-proposal.php",
     {"id": 5, "cells": {"a": 2}, "expected_version": 3}),
    (lambda c: c.reject_proposal(5, "no"), "POST", "/api/reject-proposal.php", {"id": 5, "review_note": "no"}),
    (lambda c: c.undo_reject_proposal(5), "POST", "/api/undo-reject-proposal.php", {"id": 5}),
    (lambda c: c.withdraw_proposal(5), "POST", "/api/withdraw-proposal.php", {"id": 5}),
    (lambda c: c.list_agent_policies(7), "GET", "/api/list-agent-policies.php", {"agent_user_id": "7"}),
    (lambda c: c.get_agent_policy(7, 1), "GET", "/api/get-agent-policy.php", {"agent_user_id": "7", "workbook_id": "1"}),
    (lambda c: c.set_agent_policy(7, "full_manage", 1, 50, True), "POST", "/api/set-agent-policy.php",
     {"agent_user_id": 7, "level": "full_manage", "workbook_id": 1, "max_proposals_per_hour": 50,
      "allow_public_share": True}),
    (lambda c: c.list_outbox(3, "workbook.updated", True, 10), "GET", "/api/list-outbox.php",
     {"since_id": "3", "event_type": "workbook.updated", "unacked": "true", "limit": "10"}),
    (lambda c: c.ack_outbox(3), "POST", "/api/ack-outbox.php", {"event_id": 3}),
    (lambda c: c.list_webhooks(), "GET", "/api/list-webhooks.php", {}),
    (lambda c: c.create_webhook("https://h", ["*"], "n", True), "POST", "/api/create-webhook.php",
     {"url": "https://h", "events": ["*"], "name": "n", "is_active": True}),
    (lambda c: c.update_webhook(2, is_active=False), "POST", "/api/update-webhook.php", {"id": 2, "is_active": False}),
    (lambda c: c.delete_webhook(2), "POST", "/api/delete-webhook.php", {"id": 2}),
    (lambda c: c.share_workbook(1, expires_in_hours=24), "POST", "/api/share-workbook.php",
     {"workbook_id": 1, "expires_in_hours": 24}),
    (lambda c: c.revoke_share(1), "POST", "/api/revoke-share.php", {"workbook_id": 1}),
    (lambda c: c.get_share(1), "GET", "/api/get-share.php", {"workbook_id": "1"}),
    (lambda c: c.list_shares(), "GET", "/api/list-shares.php", {}),
]


@pytest.mark.parametrize("call,method,route,expected", ROUTES)
def test_routes(fake, client, call, method, route, expected):
    call(client)
    assert fake.last["method"] == method and path(fake) == route
    if method == "GET":
        assert query(fake) == expected
    else:
        assert fake.json_body() == expected


def test_grid_rows_and_footer(fake, client):
    client.grid_rows(3, row_ids=[1, 2], locate=1, count_column=5)
    assert pairs(fake) == [("table_id", "3"), ("row_id", "1,2"), ("locate", "1"), ("count_column", "5")]
    client.grid_rows(3, limit=10, offset=20, sort="name", filters=("a:checked",))
    assert pairs(fake) == [("table_id", "3"), ("limit", "10"), ("offset", "20"), ("sort", "name"), ("f", "a:checked")]
    client.table_footer(3, filters=["a:checked", "b:empty"])
    assert path(fake) == "/api/table-footer.php" and pairs(fake)[1:] == [("f", "a:checked"), ("f", "b:empty")]


def test_get_table_resolves_from_workbook(fake, client):
    fake.push(200, {"success": True, "workbook": {"id": 1}, "tables": [{"id": 4, "name": "A"}, {"id": 5}]})
    out = client.get_table(1, 5)
    assert out["table"] == {"id": 5} and out["workbook"] == {"id": 1}
    fake.push(200, {"success": True, "workbook": {"id": 1}, "tables": []})
    with pytest.raises(SheetsNotFoundError):
        client.get_table(1, 5)


# ------------------------------------------------------------------ CSV


def test_csv_json_text_and_base64(fake, client):
    client.preview_csv("a,b\n1,2\n", filename="x.csv", delimiter=",", first_row_is_column_names=False)
    assert path(fake) == "/api/preview-csv.php"
    assert fake.json_body() == {"csv": "a,b\n1,2\n", "filename": "x.csv", "delimiter": ",",
                                "first_row_is_column_names": False}
    raw = "Zoë".encode("windows-1252")
    client.import_csv(raw, mode="table", workbook_id=1, expected_version=2, encoding="windows-1252",
                      columns=[{"index": 0, "name": "N", "type": "text"}])
    body = fake.json_body()
    assert path(fake) == "/api/import-csv.php" and base64.b64decode(body["csv_base64"]) == raw
    assert body["mode"] == "table" and body["expected_version"] == 2 and "csv" not in body


def test_csv_multipart_file(fake, client, tmp_path):
    p = tmp_path / "deals.csv"
    p.write_bytes(b"a,b\n1,2\n")
    client.import_csv(file=p, mode="append", table_id=4, expected_version=3, first_row_is_column_names=True,
                      columns=[{"index": 0, "skip": True}])
    ctype = fake.last["headers"]["Content-Type"]
    assert ctype.startswith("multipart/form-data; boundary=sheets-sdk-")
    body = fake.last["body"]
    assert b'name="file"; filename="deals.csv"' in body and b"a,b\n1,2\n" in body
    assert b'name="mode"\r\n\r\nappend' in body and b'name="table_id"\r\n\r\n4' in body
    assert b'name="first_row_is_column_names"\r\n\r\ntrue' in body
    assert b'name="columns"\r\n\r\n[{"index": 0, "skip": true}]' in body
    client.preview_csv(file=str(p), filename='we"ird.csv')
    assert b'filename="we_ird.csv"' in fake.last["body"]


def test_csv_requires_exactly_one_source(client, tmp_path):
    with pytest.raises(ValueError):
        client.preview_csv()
    with pytest.raises(ValueError):
        client.import_csv("a", file=tmp_path / "x.csv")


def test_export_csv_download(fake, client):
    fake.push(200, b"\xef\xbb\xbfName\r\nAcme\r\n",
              headers={"Content-Type": "text/csv; charset=utf-8",
                       "Content-Disposition": 'attachment; filename="deals.csv"'})
    dl = client.export_csv(3, view="shown", sort="-name", filters=["name:contains:a"], hide=["qty", "total"])
    assert pairs(fake) == [("table_id", "3"), ("view", "shown"), ("sort", "-name"), ("f", "name:contains:a"),
                           ("hide", "qty,total")]
    assert isinstance(dl, Download) and dl.filename == "deals.csv" and dl.text == "Name\r\nAcme\r\n"
    fake.push(200, b"x")
    dl = client.export_csv(3, hide="qty")
    assert dl.filename is None and dl.content_type == "text/csv" and query(fake)["hide"] == "qty"


def test_encode_multipart_plain():
    body, ctype = client_mod.encode_multipart({"a": 1, "b": False, "c": {"k": 1}}, {})
    assert b'name="a"\r\n\r\n1' in body and b'name="b"\r\n\r\nfalse' in body and b'{"k": 1}' in body
    assert ctype.startswith("multipart/form-data")


# ------------------------------------------------------------------ companion bridge


def test_companion_bridge_routes(fake, client):
    bridge = client.companion("poll-token")
    assert isinstance(bridge, CompanionBridgeClient)
    bridge.health()
    assert fake.last["url"] == "https://sheets.test/companion-bridge/api/v1/health.php"
    assert fake.last["headers"]["Authorization"] == "Bearer poll-token" and "X-API-Key" not in fake.last["headers"]
    bridge.poll(since_id=4, limit=10)
    assert path(fake).endswith("/poll.php") and query(fake) == {"since_id": "4", "limit": "10"}
    bridge.ack([1, 2])
    assert path(fake).endswith("/ack.php") and fake.json_body() == {"ids": [1, 2]}
    bridge.reply("t1", "hi", in_reply_to_id=3, metadata={"proposal_id": 9})
    assert fake.json_body() == {"thread_id": "t1", "body": "hi", "in_reply_to_id": 3, "metadata": {"proposal_id": 9}}
    bridge.list_threads()
    assert fake.last["method"] == "GET" and path(fake).endswith("/threads.php")
    bridge.create_thread("T")
    assert fake.last["method"] == "POST" and fake.json_body() == {"title": "T"}
    bridge.list_messages("t1", after_id=2, limit=5)
    assert query(fake) == {"thread_id": "t1", "after_id": "2", "limit": "5"}
    bridge.send_message("hello", thread_id="t1", context={"page": "home"})
    assert fake.json_body() == {"body": "hello", "thread_id": "t1", "context": {"page": "home"}}
    assert client.companion().api_key == FAKE_KEY


def test_companion_disabled_is_api_error(fake, client):
    fake.push(503, err("companion.disabled", "off"))
    with pytest.raises(SheetsApiError) as e:
        client.companion("k").poll()
    assert e.value.status_code == 503 and e.value.code == "companion.disabled"
