#!/usr/bin/env python3
"""Sheets SMCP plugin: MCP tools (``sheets__<command>``) on top of :class:`sheets_sdk.SheetsClient`.

* :func:`get_tools` lists tool definitions (MCP ``name`` / ``description`` / ``inputSchema``) for a profile.
* :func:`call_tool` dispatches one tool and *always* returns a JSON-serialisable dict:
  ``{"status": "success", ...API payload}`` or ``{"status": "error", "error": "<human readable>", "error_type": ...}``.
* The active profile comes from ``profile=``, else the ``SHEETS_TOOL_PROFILE`` env var, else ``sheets_proposer``.

Configuration (env): ``SHEETS_API_BASE_URL`` (or ``SHEETS_BASE_URL``), ``SHEETS_SMCP_API_KEY`` (or
``SHEETS_API_KEY``), ``SHEETS_TOOL_PROFILE``.

CLI::

    python -m smcp_plugin.sheets.plugin --describe [--profile sheets_reader]
    python -m smcp_plugin.sheets.plugin call sheets__search '{"q": "pipeline"}'
"""

from __future__ import annotations

import argparse
import base64
import binascii
import json
import os
import sys
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional, Tuple

_ROOT = Path(__file__).resolve().parents[2]
if str(_ROOT) not in sys.path:  # allow running the file directly
    sys.path.insert(0, str(_ROOT))

from sheets_sdk import (  # noqa: E402
    COLUMN_TYPES,
    FOOTER_AGGREGATES,
    POLICY_LEVELS,
    PROPOSAL_STATUSES,
    PROPOSAL_TYPES,
    BATCH_OPERATIONS,
    SheetsApiError,
    SheetsAuthError,
    SheetsClient,
    SheetsFormulaReadOnlyError,
    SheetsNotFoundError,
    SheetsPolicyDeniedError,
    SheetsRateLimitError,
    SheetsVersionConflictError,
)

from . import __version__ as PLUGIN_VERSION  # noqa: E402
from . import tool_profiles  # noqa: E402

DEFAULT_BASE_URL = "http://127.0.0.1:8080"
API_KEY_ENV_VARS = ("SHEETS_SMCP_API_KEY", "SHEETS_API_KEY")
BASE_URL_ENV_VARS = ("SHEETS_API_BASE_URL", "SHEETS_BASE_URL")
PREFIX = tool_profiles.PREFIX

Json = Dict[str, Any]


class ToolError(Exception):
    """Bad tool call (unknown tool, hidden by profile, bad arguments, missing configuration)."""

    def __init__(self, message: str, error_type: str = "invalid_arguments") -> None:
        super().__init__(message)
        self.error_type = error_type


# --------------------------------------------------------------------------- tool table


@dataclass(frozen=True)
class Param:
    name: str
    type: str = "string"  # string | integer | boolean | array | object
    required: bool = False
    description: str = ""
    enum: Optional[Tuple[str, ...]] = None
    items: str = "string"  # array item type

    def schema(self) -> Json:
        prop: Json = {"type": self.type}
        if self.type == "array":
            prop["items"] = {"type": self.items}
        if self.description:
            prop["description"] = self.description
        if self.enum:
            prop["enum"] = list(self.enum)
        return prop


@dataclass(frozen=True)
class Tool:
    name: str  # without prefix
    description: str
    params: Tuple[Param, ...] = ()
    method: Optional[str] = None  # SheetsClient method; default = name with '-' -> '_'
    handler: Optional[Callable[[SheetsClient, Json], Json]] = field(default=None, compare=False)

    @property
    def full_name(self) -> str:
        return PREFIX + self.name

    def schema(self) -> Json:
        schema: Json = {"type": "object", "properties": {p.name: p.schema() for p in self.params},
                        "additionalProperties": False}
        required = [p.name for p in self.params if p.required]
        if required:
            schema["required"] = required
        return schema


def _p(name: str, type: str = "string", required: bool = False, description: str = "", enum=None,
       items: str = "string") -> Param:
    return Param(name, type, required, description, tuple(enum) if enum else None, items)


WB_ID = _p("workbook_id", "integer", True, "Workbook id")
TABLE_ID = _p("table_id", "integer", True, "Table id")
ROW_ID = _p("row_id", "integer", True, "Row id")
COLUMN_ID = _p("column_id", "integer", True, "Column id")
PROPOSAL_ID = _p("proposal_id", "integer", True, "Proposal id")
LIMIT = _p("limit", "integer", description="Max rows")
OFFSET = _p("offset", "integer", description="Rows to skip")
WB_VERSION = _p("expected_version", "integer", True, "Workbook version you last read (optimistic lock)")
ROW_VERSION = _p("expected_version", "integer", True, "Row version you last read (optimistic lock)")
CELLS = _p("cells", "object", True, "{column_id or column_slug: value}")
SORT = _p("sort", description="Personal sort: [-]column_slug (never persisted)")
FILTERS = _p("filters", "array", description="Personal filters, each slug:op[:value] (sent as repeated f=)")
CSV_SOURCE = (
    _p("csv", description="CSV text"), _p("csv_base64", description="CSV bytes, base64 (binary-safe)"),
    _p("path", description="Local CSV file path (multipart upload)"), _p("filename"),
    _p("delimiter", enum=(",", ";", "tab")), _p("encoding", enum=("utf-8", "utf-8-bom", "windows-1252")),
    _p("first_row_is_column_names", "boolean"), _p("date_order", enum=("mdy", "dmy")),
    _p("columns", "array", description="[{index, name, type, skip}]", items="object"),
)


def _download(dl: Any) -> Json:
    out: Json = {"success": True, "content_type": dl.content_type, "filename": dl.filename, "size": len(dl.content)}
    try:
        out["content_text"] = dl.content.decode("utf-8-sig")
    except UnicodeDecodeError:
        out["content_base64"] = base64.b64encode(dl.content).decode("ascii")
    return out


def _export_csv(c: SheetsClient, a: Json) -> Json:
    return _download(c.export_csv(**a))


def _csv_call(method: str) -> Callable[[SheetsClient, Json], Json]:
    def run(c: SheetsClient, a: Json) -> Json:
        a = dict(a)
        sources = [k for k in ("csv", "csv_base64", "path") if k in a]
        if len(sources) != 1:
            raise ToolError("provide exactly one of csv, csv_base64 or path")
        if "csv_base64" in a:
            try:
                a["csv"] = base64.b64decode(a.pop("csv_base64"), validate=True)
            except (binascii.Error, ValueError):
                raise ToolError("csv_base64 is not valid base64") from None
        if "path" in a:
            a["file"] = a.pop("path")
        return getattr(c, method)(**a)

    return run


TOOLS: Tuple[Tool, ...] = (
    # ---- reader
    Tool("health", "Server health (no auth)."),
    Tool("search", "Full-text (FTS5) search over live workbook titles and row values; returns hits, not tables.",
         (_p("q", required=True, description="Query"), _p("workbook_id", "integer"), LIMIT, OFFSET)),
    Tool("list-workbooks", "List workbooks (metadata, version, share state).",
         (_p("include_trashed", "boolean"), _p("trashed_only", "boolean"), LIMIT, OFFSET)),
    Tool("get-workbook", "Read one workbook with its tables and columns (include_rows=true adds rows).",
         (WB_ID, _p("include_rows", "boolean"), _p("include_trashed", "boolean"))),
    Tool("list-revisions", "Revision history of a workbook.", (WB_ID, LIMIT, OFFSET)),
    Tool("get-revision", "One workbook revision with its snapshot.", (WB_ID, _p("version", "integer", True))),
    Tool("list-tables", "List a workbook's tables (with column and row counts).", (WB_ID,)),
    Tool("get-table", "One table with its columns.", (WB_ID, TABLE_ID)),
    Tool("list-columns", "List a table's columns (type, options, footer, formula).", (TABLE_ID,)),
    Tool("validate-formula", "Dry-run a column formula ([Column name] references, no A1 addresses). Never writes.",
         (TABLE_ID, _p("formula", required=True), _p("column_id", "integer"), _p("name"),
          _p("col_type", enum=COLUMN_TYPES))),
    Tool("list-rows", "List a table's rows with an optional personal sort/filter (never persisted).",
         (TABLE_ID, SORT, FILTERS, LIMIT, OFFSET)),
    Tool("get-row", "One row (id, version, cells).", (ROW_ID,)),
    Tool("grid-rows", "The grid window: list-rows semantics or explicit row_ids, plus formula errors.",
         (TABLE_ID, SORT, FILTERS, LIMIT, OFFSET, _p("row_ids", "array", items="integer"),
          _p("locate", "integer"), _p("count_column", "integer"))),
    Tool("table-footer", "Footer aggregates per column over the rows matching the filters.", (TABLE_ID, FILTERS)),
    Tool("export-csv", "Export a table as CSV (inline text). view=shown applies sort/filters/hide.",
         (TABLE_ID, _p("view", enum=("all", "shown")), SORT, FILTERS,
          _p("hide", "array", description="Column slugs to leave out (view=shown)")), handler=_export_csv),
    Tool("list-proposals", "List proposals (stale flag included).",
         (_p("workbook_id", "integer"), _p("status", enum=PROPOSAL_STATUSES), _p("created_by_user_id", "integer"),
          LIMIT, OFFSET)),
    Tool("get-proposal", "One proposal.", (PROPOSAL_ID,)),
    # ---- proposer
    Tool("create-proposal", "Propose cell values for a human to accept or reject. cell_patch needs row_id + "
                            "base_version (the row version you read); row_patch without row_id proposes a new row. "
                            "Never changes the canonical row.",
         (WB_ID, TABLE_ID, CELLS, _p("proposal_type", enum=PROPOSAL_TYPES), _p("row_id", "integer"),
          _p("base_version", "integer", description="Row version the proposal is based on"), _p("rationale"))),
    Tool("withdraw-proposal", "Withdraw your own pending proposal.", (PROPOSAL_ID,)),
    # ---- companion lane / outbox
    Tool("list-outbox", "Poll the change-event outbox.",
         (_p("since_id", "integer"), _p("event_type"), _p("unacked", "boolean"), LIMIT)),
    Tool("ack-outbox", "Acknowledge one outbox event.", (_p("event_id", "integer", True),)),
    # ---- admin: workbooks
    Tool("create-workbook", "Create an empty workbook (version 1).",
         (_p("title", required=True), _p("slug"), _p("change_summary"))),
    Tool("update-workbook", "Rename / re-slug a workbook (workbook lock).",
         (WB_ID, WB_VERSION, _p("title"), _p("slug"), _p("change_summary"))),
    Tool("delete-workbook", "Move a workbook to the trash (reversible).",
         (WB_ID, _p("expected_version", "integer"))),
    Tool("restore-workbook", "Restore a trashed workbook.", (WB_ID,)),
    Tool("snapshot-workbook", "Name this version: bump the workbook version and cut a revision.",
         (WB_ID, _p("change_summary"), _p("expected_version", "integer"))),
    Tool("restore-revision", "Restore an earlier revision (creates a new version).",
         (WB_ID, _p("version", "integer", True), WB_VERSION, _p("change_summary"))),
    Tool("end-edit-session", "End your edit session: cut an 'Edited n cells' revision if needed, release lease.",
         (WB_ID,)),
    Tool("acquire-lease", "Take the soft edit lease on a workbook (force=true to take over).",
         (WB_ID, _p("force", "boolean"))),
    Tool("renew-lease", "Extend your edit lease.", (WB_ID,)),
    Tool("release-lease", "Release your edit lease.", (WB_ID,)),
    # ---- admin: structure
    Tool("create-table", "Add a table to a workbook.", (WB_ID, _p("name", required=True), WB_VERSION, _p("slug"))),
    Tool("update-table", "Rename / re-slug / re-order a table.",
         (TABLE_ID, WB_VERSION, _p("name"), _p("slug"), _p("sort_order", "integer"))),
    Tool("delete-table", "Delete a table with its columns and rows.", (TABLE_ID, WB_VERSION)),
    Tool("create-column", "Add a column (formula columns are computed and read-only).",
         (TABLE_ID, _p("name", required=True), WB_VERSION, _p("col_type", enum=COLUMN_TYPES), _p("slug"),
          _p("options", "array"), _p("footer", enum=FOOTER_AGGREGATES), _p("formula"))),
    Tool("update-column", "Change a column (name, slug, type, options, footer, formula, order).",
         (COLUMN_ID, WB_VERSION, _p("name"), _p("slug"), _p("col_type", enum=COLUMN_TYPES), _p("options", "array"),
          _p("footer"), _p("formula"), _p("sort_order", "integer"), _p("clear_invalid", "boolean"))),
    Tool("delete-column", "Delete a column and its cells.", (COLUMN_ID, WB_VERSION)),
    # ---- admin: rows
    Tool("create-row", "Append a row (cells optional).", (TABLE_ID, _p("cells", "object"))),
    Tool("update-row", "Write cells under the row lock (409 version_conflict on a stale expected_version).",
         (ROW_ID, ROW_VERSION, CELLS)),
    Tool("delete-row", "Delete one row.", (ROW_ID, ROW_VERSION)),
    Tool("batch-update-rows", "Write many rows in one transaction (updates [{row_id, expected_version, cells}], "
                              "creates [{cells}]); stale rows come back in conflicts.",
         (TABLE_ID, _p("updates", "array", items="object"), _p("creates", "array", items="object"),
          _p("operation", enum=BATCH_OPERATIONS))),
    Tool("delete-rows", "Delete rows all-or-nothing (rows [{row_id, expected_version}]; dry_run counts).",
         (TABLE_ID, _p("rows", "array", True, items="object"), _p("dry_run", "boolean"))),
    # ---- admin: CSV
    Tool("preview-csv", "Preview a CSV import (detection, mapping, first 20 rows). Never writes.", CSV_SOURCE,
         handler=_csv_call("preview_csv")),
    Tool("import-csv", "Import a CSV as a new workbook, a new table, or appended rows.",
         CSV_SOURCE + (_p("mode", enum=("workbook", "table", "append")), _p("title"), _p("workbook_id", "integer"),
                       _p("table_id", "integer"), _p("expected_version", "integer"), _p("table_name")),
         handler=_csv_call("import_csv")),
    # ---- admin: proposal decisions
    Tool("accept-proposal", "Accept a proposal (human accounts only); cells + expected_version = Edit & Accept.",
         (PROPOSAL_ID, _p("cells", "object"), _p("expected_version", "integer"))),
    Tool("reject-proposal", "Reject a proposal (human accounts only).", (PROPOSAL_ID, _p("review_note"))),
    Tool("undo-reject-proposal", "Undo your own rejection (within 15 minutes).", (PROPOSAL_ID,)),
    # ---- admin: sharing
    Tool("share-workbook", "Create or rotate the workbook's public share link.",
         (WB_ID, _p("expires_in_hours", "integer"), _p("expires_at"))),
    Tool("revoke-share", "Turn off a workbook's share link.", (WB_ID,)),
    Tool("get-share", "A workbook's share link state.", (WB_ID,)),
    Tool("list-shares", "List active share links."),
    # ---- admin: policies, users, audit, webhooks
    Tool("list-agent-policies", "List agent policies (admin only).", (_p("agent_user_id", "integer"),)),
    Tool("get-agent-policy", "One agent's policy row and effective values (admin only).",
         (_p("agent_user_id", "integer", True), _p("workbook_id", "integer"))),
    Tool("set-agent-policy", "Set an agent's policy (admin only; workbook_id = per-workbook override).",
         (_p("agent_user_id", "integer", True), _p("level", required=True, enum=POLICY_LEVELS),
          _p("workbook_id", "integer"), _p("max_proposals_per_hour", "integer"), _p("allow_public_share", "boolean"))),
    Tool("list-users", "List users (admin only).",
         (_p("account_type", enum=("human", "agent")), _p("include_disabled", "boolean"))),
    Tool("list-audit-logs", "Audit log (admin only).",
         (_p("actor_user_id", "integer"), _p("action"), _p("entity_type"), _p("entity_id", "integer"), LIMIT,
          OFFSET)),
    Tool("list-webhooks", "List webhooks (admin only)."),
    Tool("create-webhook", "Create a webhook (secret shown once).",
         (_p("url", required=True), _p("events", "array"), _p("name"), _p("is_active", "boolean"))),
    Tool("update-webhook", "Update a webhook.",
         (_p("webhook_id", "integer", True), _p("url"), _p("events", "array"), _p("name"),
          _p("is_active", "boolean"))),
    Tool("delete-webhook", "Delete a webhook.", (_p("webhook_id", "integer", True),)),
)

TOOLS_BY_NAME: Dict[str, Tool] = {t.full_name: t for t in TOOLS}

# --------------------------------------------------------------------------- config


def resolve_profile(profile: Optional[str] = None) -> str:
    try:
        return tool_profiles.normalize_profile(profile or os.environ.get(tool_profiles.PROFILE_ENV_VAR))
    except ValueError as exc:
        raise ToolError(str(exc), "invalid_profile") from None


def _env(names: Tuple[str, ...]) -> Optional[str]:
    for n in names:
        v = os.environ.get(n, "").strip()
        if v:
            return v
    return None


def make_client(api_key: Optional[str] = None, base_url: Optional[str] = None, **kw: Any) -> SheetsClient:
    key = api_key or _env(API_KEY_ENV_VARS)
    return SheetsClient(base_url or _env(BASE_URL_ENV_VARS) or DEFAULT_BASE_URL, key, **kw)


# --------------------------------------------------------------------------- public API


def get_tools(profile: Optional[str] = None) -> List[Json]:
    """MCP tool definitions visible under ``profile`` (default: ``SHEETS_TOOL_PROFILE`` or ``sheets_proposer``)."""
    allowed = tool_profiles.PROFILES[resolve_profile(profile)]
    return [
        {"name": t.full_name, "description": t.description, "inputSchema": t.schema()}
        for t in TOOLS if t.full_name in allowed
    ]


def describe(profile: Optional[str] = None) -> Json:
    prof = resolve_profile(profile)
    tools = get_tools(prof)
    return {"plugin": "sheets", "version": PLUGIN_VERSION, "profile": prof, "tool_count": len(tools), "tools": tools}


_TYPE_CHECK: Dict[str, Callable[[Any], bool]] = {
    "string": lambda v: isinstance(v, str),
    "integer": lambda v: isinstance(v, int) and not isinstance(v, bool),
    "boolean": lambda v: isinstance(v, bool),
    "array": lambda v: isinstance(v, list),
    "object": lambda v: isinstance(v, dict),
}


def _coerce(param: Param, value: Any) -> Any:
    t = param.type
    if t == "integer" and isinstance(value, str) and value.strip().lstrip("-").isdigit():
        value = int(value)
    elif t == "boolean" and isinstance(value, str) and value.strip().lower() in ("true", "1", "yes", "false", "0", "no"):
        value = value.strip().lower() in ("true", "1", "yes")
    elif t in ("array", "object") and isinstance(value, str) and value.strip()[:1] in ("[", "{"):
        try:
            value = json.loads(value)
        except ValueError:
            raise ToolError(f"{param.name} is not valid JSON") from None
    elif t == "array" and isinstance(value, str):
        value = [v.strip() for v in value.split(",") if v.strip()]
    if t == "array" and param.items == "integer" and isinstance(value, list):
        value = [int(v) if isinstance(v, str) and v.strip().isdigit() else v for v in value]
    if not _TYPE_CHECK[t](value):
        raise ToolError(f"{param.name} must be of type {t}")
    if param.enum and value not in param.enum:
        raise ToolError(f"{param.name} must be one of: {', '.join(param.enum)}")
    return value


def _validate(tool: Tool, arguments: Json) -> Json:
    if not isinstance(arguments, dict):
        raise ToolError("arguments must be a JSON object")
    known = {p.name: p for p in tool.params}
    clean: Json = {}
    for key, value in arguments.items():
        key = key.replace("-", "_")
        if key not in known:
            raise ToolError(f"Unknown argument {key!r} for {tool.full_name}. Allowed: {', '.join(known) or 'none'}")
        if value is None:
            continue
        clean[key] = _coerce(known[key], value)
    missing = [p.name for p in tool.params if p.required and p.name not in clean]
    if missing:
        raise ToolError(f"Missing required argument(s) for {tool.full_name}: {', '.join(missing)}")
    return clean


def _api_error(exc: SheetsApiError) -> Json:
    out: Json = {"status": "error", "error": str(exc), "error_type": "api_error",
                 "http_status": exc.status_code, "code": exc.code}
    if exc.details:
        out["details"] = exc.details
    if isinstance(exc, SheetsVersionConflictError):
        out.update(error_type="version_conflict", current_version=exc.current_version,
                   live_row=exc.live_row, live_workbook=exc.live_workbook,
                   hint="Re-read the row/workbook (live_row / live_workbook), merge, and retry with the new "
                        "expected_version, or submit a proposal with the new base_version.")
        if exc.conflicts:
            out["conflicts"] = exc.conflicts
    elif isinstance(exc, SheetsFormulaReadOnlyError):
        out.update(error_type="formula_read_only",
                   hint="Formula columns are computed; write the input columns instead.")
    elif isinstance(exc, SheetsRateLimitError):
        out.update(error_type="rate_limited", retry_after=exc.retry_after)
    elif isinstance(exc, SheetsPolicyDeniedError):
        out.update(error_type="policy_denied",
                   hint="Your agent policy does not allow this. Use sheets__create-proposal instead.")
    elif isinstance(exc, SheetsAuthError):
        out.update(error_type="authentication_error")
    elif isinstance(exc, SheetsNotFoundError):
        out.update(error_type="not_found")
    return out


def call_tool(name: str, arguments: Optional[Json] = None, profile: Optional[str] = None,
              client: Optional[SheetsClient] = None) -> Json:
    """Dispatch one tool call. Never raises: failures come back as ``{"status": "error", ...}``."""
    try:
        prof = resolve_profile(profile)
        if not isinstance(name, str) or not name:
            raise ToolError("Tool name is required.", "unknown_tool")
        if not name.startswith(PREFIX):
            name = PREFIX + name
        tool = TOOLS_BY_NAME.get(name)
        if tool is None:
            raise ToolError(f"Unknown tool {name!r}.", "unknown_tool")
        if name not in tool_profiles.PROFILES[prof]:
            raise ToolError(f"Tool {name} is not available in profile {prof}.", "tool_not_in_profile")
        args = _validate(tool, arguments or {})
        if client is None:
            if tool.name != "health" and not _env(API_KEY_ENV_VARS):
                raise ToolError("No API key configured: set SHEETS_SMCP_API_KEY (or SHEETS_API_KEY).",
                                "configuration_error")
            client = make_client()
        if tool.handler:
            body = tool.handler(client, args)
        else:
            body = getattr(client, tool.method or tool.name.replace("-", "_"))(**args)
        out: Json = {"status": "success"}
        for k, v in body.items():
            out["response_status" if k == "status" else k] = v
        return out
    except ToolError as exc:
        return {"status": "error", "error": str(exc), "error_type": exc.error_type}
    except SheetsApiError as exc:
        return _api_error(exc)
    except (OSError, ValueError, TypeError) as exc:
        return {"status": "error", "error": f"{type(exc).__name__}: {exc}", "error_type": "invalid_arguments"}


# --------------------------------------------------------------------------- CLI


def main(argv: Optional[List[str]] = None) -> int:
    ap = argparse.ArgumentParser(description="Sanctum Sheets SMCP plugin")
    ap.add_argument("--profile", help=f"Tool profile (default: ${tool_profiles.PROFILE_ENV_VAR} or sheets_proposer)")
    ap.add_argument("--describe", action="store_true", help="Print the tool schema for the profile")
    ap.add_argument("command", nargs="?", choices=["call"], help="call <tool> [json-args]")
    ap.add_argument("rest", nargs="*")
    ns = ap.parse_args(argv)
    if ns.describe or not ns.command:
        try:
            print(json.dumps(describe(ns.profile), indent=2))
        except ToolError as exc:
            print(json.dumps({"status": "error", "error": str(exc), "error_type": exc.error_type}))
            return 1
        return 0
    if not ns.rest:
        ap.error("call requires a tool name")
    try:
        arguments = json.loads(ns.rest[1]) if len(ns.rest) > 1 else {}
    except ValueError:
        arguments = None
    if not isinstance(arguments, dict):
        print(json.dumps({"status": "error", "error": "arguments must be a JSON object",
                          "error_type": "invalid_arguments"}))
        return 1
    result = call_tool(ns.rest[0], arguments, ns.profile)
    print(json.dumps(result))
    return 0 if result.get("status") == "success" else 1


if __name__ == "__main__":  # pragma: no cover
    sys.exit(main())
