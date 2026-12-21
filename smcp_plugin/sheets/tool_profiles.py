"""Sheets SMCP tool exposure profiles.

Profiles decide which tools an agent is *shown*. They are aligned 1:1 with the three ``agent_policies`` levels
(``docs/agent-policies.md``) plus a companion lane, and are a convenience/safety layer only: the Sheets server still
enforces API-key identity and the agent policy on every request.

    sheets_reader     <- read_only    (read workbooks/tables/rows, search, export; no writes, no proposals)
    sheets_proposer   <- propose      (default: reader + create/withdraw proposals; never edits canonical rows)
    sheets_admin      <- full_manage / human admin
    companion_sheets     proposer lane + outbox polling (a companion that proposes cell/row patches, never overwrites)
"""

from __future__ import annotations

from typing import Dict, FrozenSet, Optional

PREFIX = "sheets__"


def _t(*names: str) -> FrozenSet[str]:
    return frozenset(PREFIX + n for n in names)


READER_TOOLS: FrozenSet[str] = _t(
    "health", "search",
    "list-workbooks", "get-workbook", "list-revisions", "get-revision",
    "list-tables", "get-table", "list-columns", "validate-formula",
    "list-rows", "get-row", "grid-rows", "table-footer", "export-csv",
    "list-proposals", "get-proposal",
)

PROPOSER_EXTRA: FrozenSet[str] = _t("create-proposal", "withdraw-proposal")

COMPANION_EXTRA: FrozenSet[str] = _t("list-outbox", "ack-outbox")

ADMIN_EXTRA: FrozenSet[str] = _t(
    # canonical workbook mutation & lifecycle
    "create-workbook", "update-workbook", "delete-workbook", "restore-workbook", "snapshot-workbook",
    "restore-revision", "end-edit-session",
    # leases
    "acquire-lease", "renew-lease", "release-lease",
    # structure
    "create-table", "update-table", "delete-table", "create-column", "update-column", "delete-column",
    # rows
    "create-row", "update-row", "delete-row", "batch-update-rows", "delete-rows",
    # CSV import
    "preview-csv", "import-csv",
    # proposal decisions (the server additionally requires a human account)
    "accept-proposal", "reject-proposal", "undo-reject-proposal",
    # sharing
    "share-workbook", "revoke-share", "get-share", "list-shares",
    # policies, users, audit, webhooks
    "list-agent-policies", "get-agent-policy", "set-agent-policy", "list-users", "list-audit-logs",
    "list-webhooks", "create-webhook", "update-webhook", "delete-webhook",
)

_READER = READER_TOOLS
_PROPOSER = _READER | PROPOSER_EXTRA
_ADMIN = _PROPOSER | COMPANION_EXTRA | ADMIN_EXTRA

PROFILES: Dict[str, FrozenSet[str]] = {
    "sheets_reader": _READER,
    "sheets_proposer": _PROPOSER,
    "sheets_admin": _ADMIN,
    "companion_sheets": _PROPOSER | COMPANION_EXTRA,
}

#: ``agent_policies.level`` -> the profile that matches it.
POLICY_LEVEL_PROFILE: Dict[str, str] = {
    "read_only": "sheets_reader",
    "propose": "sheets_proposer",
    "full_manage": "sheets_admin",
}

#: Ordered least -> most privileged (the companion lane sits beside, not inside, this chain).
PRIVILEGE_CHAIN = ("sheets_reader", "sheets_proposer", "sheets_admin")

#: Tools that decide proposals: only ``sheets_admin`` has them (and the server requires a human account).
DECISION_TOOLS: FrozenSet[str] = _t("accept-proposal", "reject-proposal", "undo-reject-proposal")

DEFAULT_PROFILE = "sheets_proposer"
PROFILE_ENV_VAR = "SHEETS_TOOL_PROFILE"


def normalize_profile(name: Optional[str]) -> str:
    """Lower-cased known profile name (default ``sheets_proposer``); ``ValueError`` for an unknown one."""
    key = (name or DEFAULT_PROFILE).strip().lower()
    if key not in PROFILES:
        raise ValueError(f"Unknown profile {name!r}; use one of: {', '.join(PROFILES)}")
    return key


def tool_allowed(tool_name: str, profile: Optional[str]) -> bool:
    return tool_name in PROFILES[normalize_profile(profile)]
