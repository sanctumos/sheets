"""Constants and small shapes for Sanctum Sheets payloads (responses stay plain ``dict``s)."""

from __future__ import annotations

import re
from dataclasses import dataclass
from typing import Any, Dict, Optional, Tuple

JSON = Dict[str, Any]

#: Agent policy levels, least -> most permissive. ``propose`` is the default for every agent.
POLICY_LEVELS: Tuple[str, ...] = ("read_only", "propose", "full_manage")
DEFAULT_POLICY_LEVEL = "propose"
DEFAULT_MAX_PROPOSALS_PER_HOUR = 20
MAX_PROPOSALS_PER_HOUR_RANGE: Tuple[int, int] = (1, 1000)

PROPOSAL_TYPES: Tuple[str, ...] = ("cell_patch", "row_patch")
PROPOSAL_STATUSES: Tuple[str, ...] = ("pending", "accepted", "rejected", "withdrawn")
COLUMN_TYPES: Tuple[str, ...] = ("text", "number", "date", "checkbox", "single_select")
FOOTER_AGGREGATES: Tuple[str, ...] = ("sum", "count", "average", "min", "max")
BATCH_OPERATIONS: Tuple[str, ...] = ("edit", "paste", "cut", "clear", "undo", "redo")
OUTBOX_EVENTS: Tuple[str, ...] = (
    "workbook.created",
    "workbook.updated",
    "workbook.trashed",
    "workbook.restored",
    "proposal.submitted",
    "proposal.accepted",
    "proposal.rejected",
    "proposal.withdrawn",
)

#: The eight companion context keys (VISUAL-SPEC §2.3). Never cell content, A1 addresses, column names or filter values.
COMPANION_CONTEXT_KEYS: Tuple[str, ...] = (
    "page",
    "workbook_id",
    "workbook_version",
    "table_id",
    "row_id",
    "column_id",
    "filter_active",
    "focused_proposal_id",
)

#: ``sht_`` + 48 lowercase hex characters.
SHEETS_API_KEY_PATTERN = re.compile(r"^sht_[0-9a-f]{48}$")


def is_api_key(value: Any) -> bool:
    """True when ``value`` looks like a Sheets API key (the server still decides whether it is valid)."""
    return isinstance(value, str) and SHEETS_API_KEY_PATTERN.match(value) is not None


def policy_rank(level: str) -> int:
    """1..3 for a valid level, 0 otherwise."""
    return POLICY_LEVELS.index(level) + 1 if level in POLICY_LEVELS else 0


def row_filter(slug: str, op: str, value: Any = None) -> str:
    """Build one ``f=slug:op[:value]`` personal-view condition (``value`` lists are comma-joined, commas escaped)."""
    if value is None:
        return f"{slug}:{op}"
    if isinstance(value, (list, tuple)):
        value = ",".join(str(v).replace(",", "\\,") for v in value)
    return f"{slug}:{op}:{value}"


@dataclass
class Download:
    """A binary response (CSV export)."""

    content: bytes
    content_type: str = "application/octet-stream"
    filename: Optional[str] = None

    @property
    def text(self) -> str:
        """The body as text (a UTF-8 BOM is stripped)."""
        return self.content.decode("utf-8-sig", "replace")
