# Agent policies, proposals, outbox & SMCP tool profiles

Agents (`account_type = agent`) never get ambient authority over a workbook. What an agent may do is one of **three levels**, stored in `agent_policies.level`. Humans are never restricted by this engine. Endpoint details are in [api.md](api.md), and the code is `public/includes/agent_policies.php` and `public/includes/proposals.php`.

## The 3-level matrix

Levels are ordered, and each one includes everything below it.

| Rank | Level (API / DB) | UI label | May | Canonical cells changed? |
|---|---|---|---|---|
| 1 | `read_only` | Read-only | read workbooks, tables, columns, rows and revisions; search; personal sort/filter; footers; validate formulas; export CSV; preview CSV | never |
| 2 | `propose` ★ default | Propose | everything in `read_only`, plus submit **proposals** (`cell_patch` / `row_patch`) and withdraw their own | never directly: a human accepts |
| 3 | `full_manage` | Full control | everything in `propose`, plus create, edit, trash and restore workbooks, tables, columns and rows; batch writes; import CSV; snapshots and revision restores; leases; share (with `allow_public_share`) | yes, and every change is versioned and audit-logged |

★ Every new agent is seeded with `propose` and 20 proposals/hour. An agent with no policy row at all also resolves to `propose`. Either way, it can read and suggest but is *structurally* unable to silently overwrite human data. "Disabled" is the account's `status` (the Active switch on `/admin/agents.php`), not a level.

The server enforces these rules (`403` unless stated):

| Action | Min level | Denial code |
|---|---|---|
| read, list, search, footers, validate-formula, export, preview-csv | 1 | — |
| submit a proposal | 2 | `policy.proposal_denied` |
| create / update / delete / restore workbooks, tables, columns, rows; batch-update / delete-rows; import CSV; snapshot; restore revision; acquire / renew lease; end-edit-session | 3 | `policy.write_denied` |
| share / revoke share | 2 **and** `allow_public_share` | `policy.share_denied` |
| accept / reject / undo-reject proposals | human account only | `auth.human_required` |
| users, other users' API keys, audit log, policies, webhooks | human admin only | `auth.forbidden` |

Extra settings on each policy row:

- `max_proposals_per_hour` (default **20**, range **1–1000**). At the cap, `create-proposal.php` answers `429 proposal.rate_limited` (the details carry `max_proposals_per_hour` and `window_seconds`).
- `allow_public_share` (default **false**). An agent above `read_only` still needs this to create or revoke share links.

## Per-workbook override precedence

Calling `set-agent-policy.php` with a `workbook_id` creates an **override** for that workbook. For each of the three settings, the effective value for `(agent, workbook)` resolves first-match-wins:

1. the workbook override row
2. the agent's global row (`workbook_id IS NULL`)
3. the safe fallback: `propose`, 20 per hour, no public share

**A workbook override beats the global row in both directions.** An agent that is `read_only` globally can be given `full_manage` on one workbook, and an agent that is `full_manage` globally can be pinned to `read_only` on one sensitive workbook. `create-workbook.php` and `import-csv.php` with `mode=workbook` have no workbook yet, so they are checked against the global row. Check what applies with `get-agent-policy.php?agent_user_id=…&workbook_id=…`. It returns the stored row plus `effective_level`, `effective_max_proposals_per_hour` and `effective_allow_public_share`.

```python
sheets.set_agent_policy(agent_id, "read_only")                                   # global
sheets.set_agent_policy(agent_id, "full_manage", workbook_id=scratch)            # one workbook only
sheets.get_agent_policy(agent_id, workbook_id=scratch)["effective_level"]        # "full_manage"
sheets.set_agent_policy(agent_id, "propose", max_proposals_per_hour=50, allow_public_share=False)
```

`set-agent-policy.php` is an idempotent upsert and is audit-logged (`agent_policy.set`). The Agents page edits the all-workbooks row and shows "+{n} workbook overrides". The first change to Full control needs a confirm.

## Proposals

This is the workflow for an agent below `full_manage`:

1. **Read** the row (`get-row.php` or `list-rows.php`) and note its `version`.
2. **Submit** `create-proposal.php`:
   - `cell_patch`: `workbook_id`, `table_id`, `row_id`, `base_version` (the row version you read) and `cells` (`{column_id or slug: value}`, validated like `update-row`).
   - `row_patch` with a `row_id`: the same, proposing several cells of that row at once.
   - `row_patch` **without** `row_id`: a **new row** (`base_version` is ignored).
   - An optional `rationale` (≤2000 characters) is shown on the card, clamped to 140 characters.
   - A `base_version` older than the live row is `409 proposal.stale` (with `current_version` and the live `row`). Re-read and resubmit.
   - A cell for a formula column is `422 formula.read_only`. Formula cells are computed, so propose the input columns instead.
3. A **human** reviews it in the Proposals inbox (`/admin/proposals.php`) or through the API, one proposal per action:
   - **Accept** applies the cells as the accepting human: the row version bumps, formulas recompute, the workbook version bumps, and an "Accepted {author}'s proposal" revision is cut. If the row moved on, or a target column was deleted, retyped or turned into a formula, the proposal is `stale`, and accept is `409 proposal.stale`.
   - **Edit & Accept** sends the human's own `cells` plus the live row `expected_version`. It skips the base-version guard but keeps the row lock.
   - **Reject** takes an optional `review_note`. **Undo reject** works for 15 minutes (your own rejection only).
   - The author may **withdraw** a still-pending proposal.
4. The agent learns the result from `get-proposal.php` or from the outbox (`proposal.accepted` / `proposal.rejected` / `proposal.withdrawn`).

There is deliberately no bulk accept or reject. Proposals never mark grid cells.

## Outbox

Every workbook or proposal change writes an event to `outbox_events` in the same transaction. Agents and companions **poll** `list-outbox.php?since_id=<last seen>&unacked=true`, process the events, then call `ack-outbox.php` once per event. Acks are idempotent. Events carry ids, versions, the workbook title and the actor, never cell contents. Fetch the rows (policy permitting) when you need the values.

```python
for ev in sheets.list_outbox(unacked=True, limit=50)["events"]:
    handle(ev)                 # ev["event_type"], ev["entity_type"], ev["entity_id"], ev["payload"]
    sheets.ack_outbox(ev["id"])
```

For push delivery, admins create **webhooks** (`create-webhook.php`). Deliveries are signed with `X-Sheets-Signature: sha256=<hmac>` of the raw body and sent by `php tools/dispatch-outbox.php` on a cron.

## Leases and concurrency for agents

`acquire-` and `renew-workbook-lease.php` need canonical write access (F). Any account may release its own lease, and a human admin may release anyone's. The lease is a courtesy only; correctness comes from the two optimistic locks (row `version` for cells, workbook `version` for structure). On `SheetsVersionConflictError`, re-read `live_row` / `live_workbook`, merge, and retry. As an agent, you can fall back to a proposal on the new `base_version`. `end-edit-session.php` folds your row edits into one "Edited {n} cells in {table}" revision and releases your lease.

## Companion

The companion is just another **agent account**. It polls the companion bridge (see [api.md](api.md#companion-bridge)) with `SHEETS_COMPANION_POLL_KEY` or its own `companion_bridge` key. Each polled message hands it the human's hidden bridge token, but that token works **only on the bridge** and is refused on `/api/*`. To change data, the companion calls `/api/*` with its own standard key, so the agent policy above applies, and under the default `propose` its changes become proposals. A reply's `metadata.proposal_id` shows the "± Cells sent to Proposals → Review" chip. The companion ships off (`SHEETS_COMPANION_ENABLED=0`), and its display name comes from `SHEETS_COMPANION_NAME`.

## SMCP tool profiles

The plugin ([`smcp_plugin/sheets`](../smcp_plugin/sheets/README.md)) exposes tools named `sheets__<command>`. A **profile** chooses which tools an agent is *shown*. It is a convenience layer only: the server still enforces the key's identity and policy on every request. Profiles map 1:1 onto the policy levels, plus a companion lane:

| Profile | Policy level | Tools |
|---|---|---|
| `sheets_reader` | `read_only` | `health`, `search`, `list-workbooks`, `get-workbook`, `list-revisions`, `get-revision`, `list-tables`, `get-table`, `list-columns`, `validate-formula`, `list-rows`, `get-row`, `grid-rows`, `table-footer`, `export-csv`, `list-proposals`, `get-proposal` |
| `sheets_proposer` ★ default | `propose` | reader + `create-proposal`, `withdraw-proposal` |
| `sheets_admin` | `full_manage` / human admin | everything: workbook, table, column and row writes (`batch-update-rows`, `delete-rows`), `preview-csv`, `import-csv`, snapshots, `restore-revision`, `end-edit-session`, leases, `accept-proposal`, `reject-proposal`, `undo-reject-proposal`, shares, policies, users, audit log, webhooks, outbox |
| `companion_sheets` | companion lane | proposer + `list-outbox`, `ack-outbox`. It proposes cell/row patches and never silently overwrites. |

Invariants:

- `sheets_reader ⊂ sheets_proposer ⊂ sheets_admin`, and `sheets_proposer ⊂ companion_sheets ⊂ sheets_admin`.
- Only `sheets_admin` has the proposal decision tools, and the server additionally requires a human account.
- Select the profile with `SHEETS_TOOL_PROFILE`. A tool outside the active profile is refused (`tool_not_in_profile`) before any HTTP request.
- `call_tool` never raises. Errors come back as `{"status": "error", "error_type": …}` with one of these types:
  - `version_conflict` (plus `live_row`, `live_workbook`, `current_version`, and `conflicts` for multi-row deletes)
  - `formula_read_only`
  - `policy_denied`
  - `rate_limited` (`retry_after`)
  - `authentication_error`
  - `not_found`
  - `api_error`
  - for local refusals: `invalid_arguments`, `unknown_tool`, `invalid_profile`, `configuration_error`

---

Docs license: CC BY-SA 4.0 ([LICENSE-DOCS](../LICENSE-DOCS)).
