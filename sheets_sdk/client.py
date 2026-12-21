"""Standard-library HTTP client for the Sanctum Sheets API (``public/api/*.php``).

Every JSON method returns the decoded envelope (``{"success": true, <payload keys>, "data": {...}, "meta": {...}}``).
:meth:`SheetsClient.export_csv` is the one binary endpoint and returns a :class:`~sheets_sdk.models.Download`.
No third-party packages are required.
"""

from __future__ import annotations

import base64
import json
import os
import urllib.error
import urllib.parse
import urllib.request
import uuid
from typing import Any, Callable, Dict, Iterable, List, Mapping, Optional, Sequence, Tuple, Union

from .exceptions import (
    SheetsApiError,
    SheetsAuthError,
    SheetsFormulaReadOnlyError,
    SheetsNotFoundError,
    SheetsPolicyDeniedError,
    SheetsRateLimitError,
    SheetsVersionConflictError,
)
from .models import JSON, Download

#: transport(method, url, headers, body, timeout) -> (status, response_headers, response_body)
Transport = Callable[[str, str, Dict[str, str], Optional[bytes], float], Tuple[int, Dict[str, str], bytes]]

VERSION_CONFLICT_CODES = ("row.version_conflict", "workbook.version_conflict", "proposal.stale")

PathLike = Union[str, "os.PathLike[str]"]
CsvSource = Union[str, bytes, bytearray]


def _default_transport(method: str, url: str, headers: Dict[str, str], body: Optional[bytes], timeout: float):
    req = urllib.request.Request(url, data=body, method=method, headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:  # noqa: S310 - caller-provided http(s) base_url
            return resp.status, dict(resp.headers.items()), resp.read()
    except urllib.error.HTTPError as exc:
        return exc.code, dict(exc.headers.items()), exc.read()
    except (urllib.error.URLError, OSError, ValueError) as exc:
        raise SheetsApiError(f"Request failed: {exc}", code="http.transport") from exc


def _compact(**fields: Any) -> JSON:
    """Drop ``None`` values so the server applies its own defaults."""
    return {k: v for k, v in fields.items() if v is not None}


def _query_value(value: Any) -> str:
    if isinstance(value, bool):
        return "true" if value else "false"
    return str(value)


def _query_pairs(params: Optional[Mapping[str, Any]]) -> List[Tuple[str, str]]:
    """Lists/tuples become *repeated* keys (``f=a&f=b``), which is what ``list-rows`` / ``table-footer`` expect."""
    out: List[Tuple[str, str]] = []
    for key, value in (params or {}).items():
        if value is None:
            continue
        if isinstance(value, (list, tuple)):
            out.extend((key, _query_value(v)) for v in value if v is not None)
        else:
            out.append((key, _query_value(value)))
    return out


def _filters(filters: Union[None, str, Iterable[str]]) -> Optional[List[str]]:
    if filters is None:
        return None
    return [filters] if isinstance(filters, str) else list(filters)


def _csv_list(value: Union[None, str, Iterable[Any]]) -> Optional[str]:
    if value is None or isinstance(value, str):
        return value
    return ",".join(str(v) for v in value)


def _header(headers: Mapping[str, str], name: str) -> Optional[str]:
    lname = name.lower()
    for key, value in headers.items():
        if key.lower() == lname:
            return value
    return None


def _int_or_none(value: Any) -> Optional[int]:
    try:
        return int(value) if value is not None else None
    except (TypeError, ValueError):
        return None


def raise_for_error(status: int, headers: Mapping[str, str], raw: bytes) -> None:
    """Map an error response onto the SDK exception hierarchy."""
    try:
        body = json.loads(raw.decode("utf-8")) if raw else None
    except (ValueError, UnicodeDecodeError):
        body = None
    if not isinstance(body, dict):
        text = raw.decode("utf-8", "replace").strip()[:200] if raw else ""
        raise SheetsApiError(text or f"HTTP {status}", status_code=status, code="http.error")
    obj = body.get("error_object") if isinstance(body.get("error_object"), dict) else {}
    message = str(body.get("error") or obj.get("message") or f"HTTP {status}")
    code = obj.get("code")
    details = obj.get("details") if isinstance(obj.get("details"), dict) else {}
    common: Dict[str, Any] = dict(status_code=status, code=code, details=details, response=body)
    if status == 401:
        raise SheetsAuthError(message, **common)
    if status == 403:
        raise SheetsPolicyDeniedError(message, **common)
    if status == 404:
        raise SheetsNotFoundError(message, **common)
    if status == 409 and code in VERSION_CONFLICT_CODES:
        raise SheetsVersionConflictError(message, **common)
    if status == 422 and code == "formula.read_only":
        raise SheetsFormulaReadOnlyError(message, **common)
    if status == 429:
        retry = _header(headers, "Retry-After")
        if retry is None:
            retry = details.get("retry_after")
        raise SheetsRateLimitError(message, retry_after=_int_or_none(retry), **common)
    raise SheetsApiError(message, **common)


def encode_multipart(
    fields: Mapping[str, Any], files: Mapping[str, Tuple[str, bytes, str]]
) -> Tuple[bytes, str]:
    """Build a ``multipart/form-data`` body. ``files`` maps field -> (filename, bytes, content_type)."""
    boundary = "sheets-sdk-" + uuid.uuid4().hex
    out: List[bytes] = []
    for name, value in fields.items():
        if isinstance(value, bool):
            value = "true" if value else "false"
        elif isinstance(value, (list, dict)):
            value = json.dumps(value)
        out.append(
            f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode("utf-8")
        )
    for name, (filename, content, ctype) in files.items():
        safe = filename.replace('"', "_").replace("\r", "").replace("\n", "")
        out.append(
            (
                f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"; filename="{safe}"\r\n'
                f"Content-Type: {ctype}\r\n\r\n"
            ).encode("utf-8")
            + content
            + b"\r\n"
        )
    out.append(f"--{boundary}--\r\n".encode("utf-8"))
    return b"".join(out), f"multipart/form-data; boundary={boundary}"


class _Base:
    """Shared transport plumbing."""

    def __init__(
        self,
        base_url: str,
        api_key: Optional[str] = None,
        timeout: float = 30.0,
        transport: Optional[Transport] = None,
        auth_scheme: str = "x-api-key",
    ) -> None:
        if auth_scheme not in ("x-api-key", "bearer"):
            raise ValueError("auth_scheme must be 'x-api-key' or 'bearer'")
        self.base_url = base_url.rstrip("/")
        self.api_key = api_key
        self.timeout = timeout
        self.auth_scheme = auth_scheme
        self._transport: Transport = transport or _default_transport

    def _auth_headers(self) -> Dict[str, str]:
        if not self.api_key:
            return {}
        if self.auth_scheme == "bearer":
            return {"Authorization": f"Bearer {self.api_key}"}
        return {"X-API-Key": self.api_key}

    def _url(self, path: str, params: Optional[Mapping[str, Any]] = None) -> str:
        url = f"{self.base_url}/{path.lstrip('/')}"
        query = _query_pairs(params)
        return url + ("?" + urllib.parse.urlencode(query) if query else "")

    def _send(
        self,
        method: str,
        path: str,
        params: Optional[Mapping[str, Any]] = None,
        data: Optional[Mapping[str, Any]] = None,
        raw_body: Optional[bytes] = None,
        content_type: Optional[str] = None,
    ) -> Tuple[int, Dict[str, str], bytes]:
        headers = {"Accept": "application/json", **self._auth_headers()}
        body = raw_body
        if data is not None:
            body = json.dumps(data).encode("utf-8")
            content_type = "application/json"
        if content_type:
            headers["Content-Type"] = content_type
        status, resp_headers, payload = self._transport(method, self._url(path, params), headers, body, self.timeout)
        if status >= 400:
            raise_for_error(status, resp_headers, payload)
        return status, resp_headers, payload

    def _request(self, method: str, path: str, params=None, data=None, **kw: Any) -> JSON:
        status, _headers, payload = self._send(method, path, params, data, **kw)
        try:
            body = json.loads(payload.decode("utf-8"))
        except (ValueError, UnicodeDecodeError):
            raise SheetsApiError("Response was not valid JSON", status_code=status, code="http.invalid_json") from None
        if not isinstance(body, dict):
            raise SheetsApiError("Unexpected JSON response shape", status_code=status, code="http.invalid_json")
        return body

    def _get(self, path: str, **params: Any) -> JSON:
        return self._request("GET", path, params=params)

    def _post(self, path: str, **fields: Any) -> JSON:
        return self._request("POST", path, data=_compact(**fields))


class SheetsClient(_Base):
    """Client for a Sanctum Sheets server.

    Args:
        base_url: Server root, e.g. ``http://127.0.0.1:8080`` (the SDK appends ``/api/<endpoint>.php``).
        api_key: An ``sht_…`` key, sent as ``X-API-Key`` (or ``Authorization: Bearer`` with ``auth_scheme="bearer"``).
            Keys are never put in the query string (the server rejects that).
        timeout: Per-request timeout in seconds.
        transport: Optional callable replacing the urllib transport (used by tests).
        auth_scheme: ``"x-api-key"`` (default) or ``"bearer"``.
    """

    def _aget(self, endpoint: str, **params: Any) -> JSON:
        return self._get(f"api/{endpoint}", **params)

    def _apost(self, endpoint: str, **fields: Any) -> JSON:
        return self._post(f"api/{endpoint}", **fields)

    # ------------------------------------------------------------------ health

    def health(self) -> JSON:
        """GET health.php (no auth). Not enveloped: ``{"status": "ok", "db_ok": true, "fts5_ok": true, ...}``."""
        return self._aget("health.php")

    # ------------------------------------------------------------------ users, keys, audit

    def list_users(self, account_type: Optional[str] = None, include_disabled: Optional[bool] = None) -> JSON:
        """Admin only. ``account_type``: ``human`` | ``agent``."""
        return self._aget("list-users.php", account_type=account_type, include_disabled=include_disabled)

    def create_user(self, username: str, email: str, password: Optional[str] = None, role: Optional[str] = None,
                    account_type: Optional[str] = None, **extra: Any) -> JSON:
        """Admin only. New agents are seeded with the ``propose`` policy (20 proposals/hour)."""
        return self._apost("create-user.php", username=username, email=email, password=password, role=role,
                           account_type=account_type, **extra)

    def update_user(self, user_id: Optional[int] = None, **fields: Any) -> JSON:
        """Update yourself (``display_name``, ``timezone``, ``skin_slug``) or, as admin, any user."""
        return self._apost("update-user.php", user_id=user_id, **fields)

    def create_api_key(self, name: str, user_id: Optional[int] = None, scopes: Optional[List[str]] = None) -> JSON:
        """The plaintext ``sht_…`` key is returned once in ``api_key.api_key``."""
        return self._apost("create-api-key.php", name=name, user_id=user_id, scopes=scopes)

    def list_api_keys(self, user_id: Optional[int] = None, all_keys: bool = False) -> JSON:
        """Your keys (admins: ``user_id`` or ``all_keys``). Hidden companion-bridge keys are never listed."""
        return self._aget("list-api-keys.php", user_id=user_id, all=1 if all_keys else None)

    def revoke_api_key(self, key_id: int) -> JSON:
        return self._apost("revoke-api-key.php", key_id=key_id)

    def list_audit_logs(self, actor_user_id: Optional[int] = None, action: Optional[str] = None,
                        entity_type: Optional[str] = None, entity_id: Optional[int] = None,
                        limit: Optional[int] = None, offset: Optional[int] = None) -> JSON:
        """Admin only."""
        return self._aget("list-audit-logs.php", actor_user_id=actor_user_id, action=action,
                          entity_type=entity_type, entity_id=entity_id, limit=limit, offset=offset)

    # ------------------------------------------------------------------ workbooks

    def list_workbooks(self, include_trashed: Optional[bool] = None, trashed_only: Optional[bool] = None,
                       limit: Optional[int] = None, offset: Optional[int] = None) -> JSON:
        return self._aget("list-workbooks.php", include_trashed=include_trashed, trashed_only=trashed_only,
                          limit=limit, offset=offset)

    def get_workbook(self, workbook_id: int, include_rows: Optional[bool] = None,
                     include_trashed: Optional[bool] = None) -> JSON:
        """``{workbook, tables}`` (tables carry their columns; ``include_rows`` adds rows)."""
        return self._aget("get-workbook.php", id=workbook_id, include_rows=include_rows,
                          include_trashed=include_trashed)

    def create_workbook(self, title: str, slug: Optional[str] = None, change_summary: Optional[str] = None) -> JSON:
        """An empty workbook (no tables) at version 1. A derived slug gets ``-2``…; an explicit collision is 409."""
        return self._apost("create-workbook.php", title=title, slug=slug, change_summary=change_summary)

    def update_workbook(self, workbook_id: int, expected_version: int, **fields: Any) -> JSON:
        """Rename / re-slug under the workbook lock. Fields: ``title``, ``slug``, ``change_summary``."""
        return self._apost("update-workbook.php", id=workbook_id, expected_version=expected_version, **fields)

    def delete_workbook(self, workbook_id: int, expected_version: Optional[int] = None) -> JSON:
        """Moves the workbook to the trash (reversible with :meth:`restore_workbook`)."""
        return self._apost("delete-workbook.php", id=workbook_id, expected_version=expected_version)

    def restore_workbook(self, workbook_id: int) -> JSON:
        """A taken slug restores as ``{slug}-2``, ``-3``…"""
        return self._apost("restore-workbook.php", id=workbook_id)

    def snapshot_workbook(self, workbook_id: int, change_summary: Optional[str] = None,
                          expected_version: Optional[int] = None) -> JSON:
        """"Name this version": bumps the workbook version and cuts a revision."""
        return self._apost("snapshot-workbook.php", workbook_id=workbook_id, change_summary=change_summary,
                           expected_version=expected_version)

    def end_edit_session(self, workbook_id: int) -> JSON:
        """Cut "Edited {n} cells in {table}" when row writes exist since the latest revision; release your lease."""
        return self._apost("end-edit-session.php", workbook_id=workbook_id)

    # ------------------------------------------------------------------ revisions

    def list_revisions(self, workbook_id: int, limit: Optional[int] = None, offset: Optional[int] = None) -> JSON:
        return self._aget("list-workbook-revisions.php", workbook_id=workbook_id, limit=limit, offset=offset)

    def get_revision(self, workbook_id: int, version: int) -> JSON:
        """One revision with its snapshot."""
        return self._aget("get-workbook-revision.php", workbook_id=workbook_id, version=version)

    def restore_revision(self, workbook_id: int, version: int, expected_version: int,
                         change_summary: Optional[str] = None) -> JSON:
        """Restoring writes a *new* version with the old content; surviving rows get ``version + 1``."""
        return self._apost("restore-workbook-revision.php", workbook_id=workbook_id, version=version,
                           expected_version=expected_version, change_summary=change_summary)

    # ------------------------------------------------------------------ soft edit lease

    def acquire_lease(self, workbook_id: int, force: bool = False) -> JSON:
        """Take the 5-minute edit lease; 409 ``lease.held`` when someone else holds it, unless ``force``."""
        return self._apost("acquire-workbook-lease.php", id=workbook_id, force=True if force else None)

    def renew_lease(self, workbook_id: int) -> JSON:
        """409 ``lease.not_held`` when you hold no active lease."""
        return self._apost("renew-workbook-lease.php", id=workbook_id)

    def release_lease(self, workbook_id: int) -> JSON:
        return self._apost("release-workbook-lease.php", id=workbook_id)

    # ------------------------------------------------------------------ tables

    def list_tables(self, workbook_id: int) -> JSON:
        return self._aget("list-tables.php", workbook_id=workbook_id)

    def get_table(self, workbook_id: int, table_id: int) -> JSON:
        """One table with its columns, resolved from :meth:`get_workbook` (there is no single-table endpoint)."""
        wb = self.get_workbook(workbook_id)
        for table in wb.get("tables") or []:
            if int(table.get("id", -1)) == int(table_id):
                return {"success": True, "table": table, "workbook": wb.get("workbook"), "data": {"table": table}}
        raise SheetsNotFoundError("Table not found.", status_code=404, code="table.not_found")

    def create_table(self, workbook_id: int, name: str, expected_version: int, slug: Optional[str] = None) -> JSON:
        return self._apost("create-table.php", workbook_id=workbook_id, name=name, slug=slug,
                           expected_version=expected_version)

    def update_table(self, table_id: int, expected_version: int, **fields: Any) -> JSON:
        """Fields: ``name``, ``slug``, ``sort_order``."""
        return self._apost("update-table.php", id=table_id, expected_version=expected_version, **fields)

    def delete_table(self, table_id: int, expected_version: int) -> JSON:
        """Deletes the table, its columns, rows and cells (a "Before …" revision is cut first when needed)."""
        return self._apost("delete-table.php", id=table_id, expected_version=expected_version)

    # ------------------------------------------------------------------ columns & formulas

    def list_columns(self, table_id: int) -> JSON:
        return self._aget("list-columns.php", table_id=table_id)

    def create_column(self, table_id: int, name: str, expected_version: int, col_type: Optional[str] = None,
                      slug: Optional[str] = None, options: Optional[List[str]] = None, footer: Optional[str] = None,
                      formula: Optional[str] = None) -> JSON:
        """``col_type``: text|number|date|checkbox|single_select. ``formula`` uses ``[Column name]`` references
        (no A1 addresses); it is stored id-keyed and its cells become read-only."""
        return self._apost("create-column.php", table_id=table_id, name=name, slug=slug, col_type=col_type,
                           options=options, footer=footer, formula=formula, expected_version=expected_version)

    def update_column(self, column_id: int, expected_version: int, **fields: Any) -> JSON:
        """Fields: ``name``, ``slug``, ``col_type``, ``options``, ``footer``, ``formula`` (``None`` is dropped; pass
        ``formula=""`` to clear), ``sort_order``, ``clear_invalid``."""
        return self._apost("update-column.php", id=column_id, expected_version=expected_version, **fields)

    def delete_column(self, column_id: int, expected_version: int) -> JSON:
        return self._apost("delete-column.php", id=column_id, expected_version=expected_version)

    def validate_formula(self, table_id: int, formula: str, column_id: Optional[int] = None,
                         name: Optional[str] = None, col_type: Optional[str] = None) -> JSON:
        """Dry run (never writes): ``{valid, formula, display, references}`` or ``{valid: false, error}``."""
        return self._apost("validate-formula.php", table_id=table_id, formula=formula, column_id=column_id,
                           name=name, col_type=col_type)

    # ------------------------------------------------------------------ rows

    def list_rows(self, table_id: int, limit: Optional[int] = None, offset: Optional[int] = None,
                  sort: Optional[str] = None, filters: Union[None, str, Iterable[str]] = None) -> JSON:
        """Personal view (never persisted): ``sort="[-]slug"`` and ``filters=["slug:op:value", …]`` (sent as repeated
        ``f=``; build them with :func:`sheets_sdk.row_filter`). ``meta`` has ``total`` and ``matched``."""
        return self._aget("list-rows.php", table_id=table_id, limit=limit, offset=offset, sort=sort,
                          f=_filters(filters))

    def get_row(self, row_id: int) -> JSON:
        return self._aget("get-row.php", id=row_id)

    def create_row(self, table_id: int, cells: Optional[Mapping[str, Any]] = None) -> JSON:
        """Append a row at version 1. ``cells`` maps column id or slug -> value."""
        return self._apost("create-row.php", table_id=table_id, cells=dict(cells) if cells else None)

    def update_row(self, row_id: int, expected_version: int, cells: Mapping[str, Any]) -> JSON:
        """Patch cells under the row lock: a stale ``expected_version`` raises :class:`SheetsVersionConflictError`
        (with ``live_row``); a formula column raises :class:`SheetsFormulaReadOnlyError`."""
        return self._apost("update-row.php", id=row_id, expected_version=expected_version, cells=dict(cells))

    def delete_row(self, row_id: int, expected_version: int) -> JSON:
        return self._apost("delete-row.php", id=row_id, expected_version=expected_version)

    def batch_update_rows(self, table_id: int, updates: Optional[Sequence[Mapping[str, Any]]] = None,
                          creates: Optional[Sequence[Mapping[str, Any]]] = None,
                          operation: Optional[str] = None) -> JSON:
        """One transaction (≤1,000 rows): ``updates=[{row_id, expected_version, cells}]``, ``creates=[{cells}]``
        (paste only). Stale rows are skipped and returned in ``conflicts``; a formula target is a 422 for the batch."""
        return self._apost("batch-update-rows.php", table_id=table_id, operation=operation,
                           updates=[dict(u) for u in updates] if updates is not None else None,
                           creates=[dict(c) for c in creates] if creates is not None else None)

    def delete_rows(self, table_id: int, rows: Sequence[Mapping[str, Any]], dry_run: Optional[bool] = None) -> JSON:
        """All-or-nothing: ``rows=[{row_id, expected_version}]``. ``dry_run`` only counts."""
        return self._apost("delete-rows.php", table_id=table_id, rows=[dict(r) for r in rows], dry_run=dry_run)

    def grid_rows(self, table_id: int, limit: Optional[int] = None, offset: Optional[int] = None,
                  sort: Optional[str] = None, filters: Union[None, str, Iterable[str]] = None,
                  row_ids: Optional[Iterable[int]] = None, locate: Optional[int] = None,
                  count_column: Optional[int] = None) -> JSON:
        """The grid's window: list-rows semantics or explicit ``row_ids``, plus read-time formula ``errors``."""
        return self._aget("grid-rows.php", table_id=table_id, limit=limit, offset=offset, sort=sort,
                          f=_filters(filters), row_id=_csv_list(row_ids), locate=locate, count_column=count_column)

    def table_footer(self, table_id: int, filters: Union[None, str, Iterable[str]] = None) -> JSON:
        """Per-column footer aggregates over the rows matching ``filters`` (same wire format as :meth:`list_rows`)."""
        return self._aget("table-footer.php", table_id=table_id, f=_filters(filters))

    # ------------------------------------------------------------------ search

    def search(self, q: str, workbook_id: Optional[int] = None, limit: Optional[int] = None,
               offset: Optional[int] = None) -> JSON:
        """FTS5 over live workbooks and rows: ``{workbooks, rows}`` with ``meta.total_*``."""
        return self._aget("search.php", q=q, workbook_id=workbook_id, limit=limit, offset=offset)

    # ------------------------------------------------------------------ CSV

    def _csv(self, endpoint: str, csv: Optional[CsvSource], file: Optional[PathLike], fields: JSON) -> JSON:
        if (csv is None) == (file is None):
            raise ValueError("provide exactly one of csv (str or bytes) or file (a path)")
        fields = _compact(**fields)
        if file is not None:
            path = os.fspath(file)
            with open(path, "rb") as fh:
                content = fh.read()
            fields.setdefault("filename", os.path.basename(path))
            body, header = encode_multipart(fields, {"file": (fields["filename"], content, "text/csv")})
            return self._request("POST", f"api/{endpoint}", raw_body=body, content_type=header)
        if isinstance(csv, (bytes, bytearray)):
            fields["csv_base64"] = base64.b64encode(bytes(csv)).decode("ascii")
        else:
            fields["csv"] = csv
        return self._request("POST", f"api/{endpoint}", data=fields)

    def preview_csv(self, csv: Optional[CsvSource] = None, file: Optional[PathLike] = None,
                    filename: Optional[str] = None, delimiter: Optional[str] = None, encoding: Optional[str] = None,
                    first_row_is_column_names: Optional[bool] = None, date_order: Optional[str] = None,
                    columns: Optional[List[Mapping[str, Any]]] = None) -> JSON:
        """Read-only detection + mapping + first 20 rows. ``csv`` str is sent as ``csv``, bytes as ``csv_base64``;
        ``file`` is a multipart upload."""
        return self._csv("preview-csv.php", csv, file, dict(
            filename=filename, delimiter=delimiter, encoding=encoding,
            first_row_is_column_names=first_row_is_column_names, date_order=date_order, columns=columns))

    def import_csv(self, csv: Optional[CsvSource] = None, file: Optional[PathLike] = None, mode: str = "workbook",
                   title: Optional[str] = None, workbook_id: Optional[int] = None, table_id: Optional[int] = None,
                   expected_version: Optional[int] = None, table_name: Optional[str] = None,
                   filename: Optional[str] = None, delimiter: Optional[str] = None, encoding: Optional[str] = None,
                   first_row_is_column_names: Optional[bool] = None, date_order: Optional[str] = None,
                   columns: Optional[List[Mapping[str, Any]]] = None) -> JSON:
        """``mode``: ``workbook`` (+ ``title``) · ``table`` (+ ``workbook_id``) · ``append`` (+ ``table_id``); the
        last two need the workbook ``expected_version``. Over 10,000 rows is ``413 csv.too_many_rows``."""
        return self._csv("import-csv.php", csv, file, dict(
            mode=mode, title=title, workbook_id=workbook_id, table_id=table_id, expected_version=expected_version,
            table_name=table_name, filename=filename, delimiter=delimiter, encoding=encoding,
            first_row_is_column_names=first_row_is_column_names, date_order=date_order, columns=columns))

    def export_csv(self, table_id: int, view: Optional[str] = None, sort: Optional[str] = None,
                   filters: Union[None, str, Iterable[str]] = None,
                   hide: Union[None, str, Iterable[str]] = None) -> Download:
        """UTF-8-BOM, CRLF, RFC 4180 CSV. ``view="shown"`` applies ``sort`` / ``filters`` / ``hide`` (slugs)."""
        _status, headers, payload = self._send("GET", "api/export-csv.php", params=dict(
            table_id=table_id, view=view, sort=sort, f=_filters(filters), hide=_csv_list(hide)))
        disp = _header(headers, "Content-Disposition") or ""
        name = disp.split('filename="', 1)[1].split('"', 1)[0] if 'filename="' in disp else None
        return Download(content=payload, content_type=_header(headers, "Content-Type") or "text/csv", filename=name)

    # ------------------------------------------------------------------ proposals

    def create_proposal(self, workbook_id: int, table_id: int, cells: Mapping[str, Any],
                        proposal_type: str = "cell_patch", row_id: Optional[int] = None,
                        base_version: Optional[int] = None, rationale: Optional[str] = None) -> JSON:
        """Propose ``cells`` for a human to accept or reject; never changes the canonical row.

        ``cell_patch`` needs ``row_id`` + ``base_version`` (the row version you read). ``row_patch`` without ``row_id``
        proposes a new row. A stale base raises :class:`SheetsVersionConflictError` (``proposal.stale``)."""
        return self._apost("create-proposal.php", proposal_type=proposal_type, workbook_id=workbook_id,
                           table_id=table_id, row_id=row_id, base_version=base_version, cells=dict(cells),
                           rationale=rationale)

    def list_proposals(self, workbook_id: Optional[int] = None, status: Optional[str] = None,
                       created_by_user_id: Optional[int] = None, limit: Optional[int] = None,
                       offset: Optional[int] = None) -> JSON:
        return self._aget("list-proposals.php", workbook_id=workbook_id, status=status,
                          created_by_user_id=created_by_user_id, limit=limit, offset=offset)

    def get_proposal(self, proposal_id: int) -> JSON:
        return self._aget("get-proposal.php", id=proposal_id)

    def accept_proposal(self, proposal_id: int, cells: Optional[Mapping[str, Any]] = None,
                        expected_version: Optional[int] = None) -> JSON:
        """Human only. Passing ``cells`` (+ the live row ``expected_version``) is Edit & Accept."""
        return self._apost("accept-proposal.php", id=proposal_id, cells=dict(cells) if cells is not None else None,
                           expected_version=expected_version)

    def reject_proposal(self, proposal_id: int, review_note: Optional[str] = None) -> JSON:
        """Human only."""
        return self._apost("reject-proposal.php", id=proposal_id, review_note=review_note)

    def undo_reject_proposal(self, proposal_id: int) -> JSON:
        """Your own rejection, within 15 minutes."""
        return self._apost("undo-reject-proposal.php", id=proposal_id)

    def withdraw_proposal(self, proposal_id: int) -> JSON:
        """Only the author of a still-pending proposal."""
        return self._apost("withdraw-proposal.php", id=proposal_id)

    # ------------------------------------------------------------------ agent policies

    def list_agent_policies(self, agent_user_id: Optional[int] = None) -> JSON:
        """Admin only."""
        return self._aget("list-agent-policies.php", agent_user_id=agent_user_id)

    def get_agent_policy(self, agent_user_id: int, workbook_id: Optional[int] = None) -> JSON:
        """Admin only. The stored row (may be ``None``) plus the ``effective_*`` values."""
        return self._aget("get-agent-policy.php", agent_user_id=agent_user_id, workbook_id=workbook_id)

    def set_agent_policy(self, agent_user_id: int, level: str, workbook_id: Optional[int] = None,
                         max_proposals_per_hour: Optional[int] = None,
                         allow_public_share: Optional[bool] = None) -> JSON:
        """Admin only (idempotent upsert). ``workbook_id`` is a per-workbook override that beats the global row."""
        return self._apost("set-agent-policy.php", agent_user_id=agent_user_id, level=level, workbook_id=workbook_id,
                           max_proposals_per_hour=max_proposals_per_hour, allow_public_share=allow_public_share)

    # ------------------------------------------------------------------ outbox & webhooks

    def list_outbox(self, since_id: Optional[int] = None, event_type: Optional[str] = None,
                    unacked: Optional[bool] = None, limit: Optional[int] = None) -> JSON:
        return self._aget("list-outbox.php", since_id=since_id, event_type=event_type, unacked=unacked, limit=limit)

    def ack_outbox(self, event_id: int) -> JSON:
        """One event per request; idempotent."""
        return self._apost("ack-outbox.php", event_id=event_id)

    def list_webhooks(self) -> JSON:
        return self._aget("list-webhooks.php")

    def create_webhook(self, url: str, events: Optional[List[str]] = None, name: Optional[str] = None,
                       is_active: Optional[bool] = None) -> JSON:
        """Admin only. The signing secret is returned once."""
        return self._apost("create-webhook.php", url=url, events=events, name=name, is_active=is_active)

    def update_webhook(self, webhook_id: int, **fields: Any) -> JSON:
        """Fields: ``url``, ``events``, ``name``, ``is_active``."""
        return self._apost("update-webhook.php", id=webhook_id, **fields)

    def delete_webhook(self, webhook_id: int) -> JSON:
        return self._apost("delete-webhook.php", id=webhook_id)

    # ------------------------------------------------------------------ sharing

    def share_workbook(self, workbook_id: int, expires_in_hours: Optional[int] = None,
                       expires_at: Optional[str] = None) -> JSON:
        """Create or rotate the workbook's single public share token (agents need ``allow_public_share``)."""
        return self._apost("share-workbook.php", workbook_id=workbook_id, expires_in_hours=expires_in_hours,
                           expires_at=expires_at)

    def revoke_share(self, workbook_id: int) -> JSON:
        return self._apost("revoke-share.php", workbook_id=workbook_id)

    def get_share(self, workbook_id: int) -> JSON:
        return self._aget("get-share.php", workbook_id=workbook_id)

    def list_shares(self) -> JSON:
        return self._aget("list-shares.php")

    # ------------------------------------------------------------------ companion bridge

    def companion(self, token: Optional[str] = None) -> "CompanionBridgeClient":
        """A :class:`CompanionBridgeClient` on the same server, using ``token`` (default: this client's key)."""
        return CompanionBridgeClient(self.base_url, token or self.api_key, self.timeout, self._transport)


class CompanionBridgeClient(_Base):
    """Client for ``/companion-bridge/api/v1`` (the pull bridge; ships **off**: every route but ``health`` answers
    ``503 companion.disabled`` until ``SHEETS_COMPANION_ENABLED=1``).

    Authenticates with ``Authorization: Bearer <token>``. The *poller* side (``poll`` / ``ack`` / ``reply``) uses
    ``SHEETS_COMPANION_POLL_KEY`` or the companion agent's own ``companion_bridge`` key; the *user* side (``threads`` /
    ``messages``) uses a human's hidden companion-bridge token, which is refused (403) on ``/api/*``. The server never
    calls out or runs an LLM: the companion polls, then writes only under its own agent account.
    """

    PREFIX = "companion-bridge/api/v1"

    def __init__(self, base_url: str, api_key: Optional[str] = None, timeout: float = 30.0,
                 transport: Optional[Transport] = None) -> None:
        super().__init__(base_url, api_key, timeout, transport, auth_scheme="bearer")

    def _v1(self, name: str) -> str:
        return f"{self.PREFIX}/{name}.php"

    def health(self) -> JSON:
        """``{status, enabled, db_ok, time_utc}`` (no auth, answers even while the companion is off)."""
        return self._get(self._v1("health"))

    def poll(self, since_id: int = 0, limit: Optional[int] = None) -> JSON:
        """Un-acked inbound messages (poller side): ``{messages, next_since_id}``. Each message carries the eight
        context keys and the user's hidden bridge ``api_key`` (usable on the bridge only)."""
        return self._get(self._v1("poll"), since_id=since_id, limit=limit)

    def ack(self, ids: Sequence[int]) -> JSON:
        return self._request("POST", self._v1("ack"), data={"ids": list(ids)})

    def reply(self, thread_id: str, body: str, in_reply_to_id: Optional[int] = None,
              metadata: Optional[Dict[str, Any]] = None) -> JSON:
        """``metadata={"proposal_id": n}`` shows the "± Cells sent to Proposals → Review" chip."""
        return self._post(self._v1("reply"), thread_id=thread_id, body=body, in_reply_to_id=in_reply_to_id,
                          metadata=metadata)

    def list_threads(self) -> JSON:
        """User side."""
        return self._get(self._v1("threads"))

    def create_thread(self, title: str = "") -> JSON:
        return self._post(self._v1("threads"), title=title)

    def list_messages(self, thread_id: str, after_id: int = 0, limit: Optional[int] = None) -> JSON:
        return self._get(self._v1("messages"), thread_id=thread_id, after_id=after_id, limit=limit)

    def send_message(self, body: str, thread_id: Optional[str] = None,
                     context: Optional[Dict[str, Any]] = None) -> JSON:
        """``context`` keeps only the eight §2.3 keys; the server re-validates every id against the DB."""
        return self._post(self._v1("messages"), body=body, thread_id=thread_id, context=context)
