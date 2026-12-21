"""Python SDK for the Sanctum Sheets API (standard library only)."""

from .client import CompanionBridgeClient, SheetsClient
from .exceptions import (
    SheetsApiError,
    SheetsAuthError,
    SheetsFormulaReadOnlyError,
    SheetsNotFoundError,
    SheetsPolicyDeniedError,
    SheetsRateLimitError,
    SheetsVersionConflictError,
)
from .models import (
    BATCH_OPERATIONS,
    COLUMN_TYPES,
    COMPANION_CONTEXT_KEYS,
    DEFAULT_MAX_PROPOSALS_PER_HOUR,
    DEFAULT_POLICY_LEVEL,
    FOOTER_AGGREGATES,
    MAX_PROPOSALS_PER_HOUR_RANGE,
    OUTBOX_EVENTS,
    POLICY_LEVELS,
    PROPOSAL_STATUSES,
    PROPOSAL_TYPES,
    SHEETS_API_KEY_PATTERN,
    Download,
    is_api_key,
    policy_rank,
    row_filter,
)

__version__ = "0.1.0"

__all__ = [
    "SheetsClient", "CompanionBridgeClient", "Download",
    "SheetsApiError", "SheetsAuthError", "SheetsPolicyDeniedError", "SheetsNotFoundError",
    "SheetsVersionConflictError", "SheetsFormulaReadOnlyError", "SheetsRateLimitError",
    "POLICY_LEVELS", "DEFAULT_POLICY_LEVEL", "DEFAULT_MAX_PROPOSALS_PER_HOUR", "MAX_PROPOSALS_PER_HOUR_RANGE",
    "PROPOSAL_TYPES", "PROPOSAL_STATUSES", "COLUMN_TYPES", "FOOTER_AGGREGATES", "BATCH_OPERATIONS",
    "OUTBOX_EVENTS", "COMPANION_CONTEXT_KEYS", "SHEETS_API_KEY_PATTERN",
    "is_api_key", "policy_rank", "row_filter", "__version__",
]
