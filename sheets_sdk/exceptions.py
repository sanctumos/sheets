"""Exceptions raised by the Sanctum Sheets SDK.

The Sheets API answers errors with::

    {"success": false, "error": "<message>",
     "error_object": {"code": "row.not_found", "message": "...", "details": {...}}}

409 conflicts additionally carry their context at the top level of the body: ``row.version_conflict`` sends the live
``row`` and ``current_version``, ``workbook.version_conflict`` the live ``workbook`` (with tables and columns) and
``current_version``, ``proposal.stale`` the ``current_version`` and live ``row`` (and, on accept, the ``proposal``).
A multi-row ``delete-rows.php`` conflict lists the stale ``rows`` instead.
"""

from __future__ import annotations

from typing import Any, Dict, List, Optional


class SheetsApiError(Exception):
    """Base class for every SDK error (also raised for transport failures and statuses without a dedicated type)."""

    def __init__(
        self,
        message: str = "",
        status_code: Optional[int] = None,
        code: Optional[str] = None,
        details: Optional[Dict[str, Any]] = None,
        response: Optional[Dict[str, Any]] = None,
    ) -> None:
        super().__init__(message)
        self.message = message
        self.status_code = status_code
        self.code = code
        self.details: Dict[str, Any] = details if isinstance(details, dict) else {}
        #: Full decoded JSON error body (``{}`` when the body was not JSON).
        self.response: Dict[str, Any] = response if isinstance(response, dict) else {}

    def __str__(self) -> str:
        return self.message or super().__str__()


class SheetsAuthError(SheetsApiError):
    """401: missing, invalid or revoked API key / session."""


class SheetsPolicyDeniedError(SheetsAuthError):
    """403: forbidden (agent policy ``policy.*`` codes, admin- or human-only endpoints, a human companion token on
    ``/api/*``)."""


class SheetsNotFoundError(SheetsApiError):
    """404."""


class SheetsFormulaReadOnlyError(SheetsApiError):
    """422 ``formula.read_only``: a cell write targeted a formula column (its cells are computed).

    ``details`` carries ``column_id`` and ``column_slug``.
    """


class SheetsVersionConflictError(SheetsApiError):
    """409 ``row.version_conflict``, ``workbook.version_conflict`` or ``proposal.stale``: the optimistic lock failed.

    ``live_row`` / ``live_workbook`` hold the current server copy when the server sent it; ``conflicts`` lists the stale
    rows of a multi-row delete.
    """

    @property
    def live_row(self) -> Optional[Dict[str, Any]]:
        row = self.response.get("row")
        return row if isinstance(row, dict) else None

    @property
    def live_workbook(self) -> Optional[Dict[str, Any]]:
        wb = self.response.get("workbook")
        return wb if isinstance(wb, dict) else None

    @property
    def live(self) -> Optional[Dict[str, Any]]:
        """The live row, else the live workbook."""
        return self.live_row or self.live_workbook

    @property
    def conflicts(self) -> List[Dict[str, Any]]:
        rows = self.response.get("rows")
        return [r for r in rows if isinstance(r, dict)] if isinstance(rows, list) else []

    @property
    def current_version(self) -> Optional[int]:
        version = self.response.get("current_version", self.details.get("current_version"))
        if version is None:
            version = (self.live or {}).get("version")
        return int(version) if version is not None else None

    @property
    def expected_version(self) -> Optional[int]:
        value = self.details.get("expected_version", self.details.get("base_version"))
        return int(value) if value is not None else None


class SheetsRateLimitError(SheetsApiError):
    """429: ``retry_after`` is the number of seconds to wait (from ``Retry-After``), when known."""

    def __init__(self, *args: Any, retry_after: Optional[int] = None, **kwargs: Any) -> None:
        super().__init__(*args, **kwargs)
        self.retry_after: Optional[int] = retry_after
