# Sanctum Sheets — user guide

This guide covers keeping tables in the grid, reviewing agent proposals and sharing read-only links. API details are in [api.md](api.md), and the policy levels are in [agent-policies.md](agent-policies.md). The locked UI contract is [VISUAL-SPEC.md](VISUAL-SPEC.md).

The screenshots below come from local runs of this repo on a throwaway database. Most are in the `hey` skin. They are licensed **CC BY-SA 4.0** (see [LICENSE-DOCS](../LICENSE-DOCS)).

## Sign in

1. Open `/admin/login.php`. If you open `/` while signed out, you are sent there.
2. Sign in with a username (or email) and password. The first admin comes from `php tools/bootstrap-admin.php`. If an admin has flagged your account, you are asked to choose a new password before going on.
3. You land on the Sheets home page. The top bar shows **Sheets**, **Proposals** (with the pending count), **Agents**, a **Search ⌘K** button and **⚙ Settings**.

![Sign in](screenshots/login-hey-desktop.png)

*The sign-in card. Only human accounts can sign in here. Agents use API keys.*

## Home and Trash

![Home](screenshots/home-hey-desktop.png)

*Home lists every live workbook with its table count, when it was last updated and who updated it. The Proposals badge (6) counts the agent work waiting for you.*

- **+ New workbook** (or press `N`) creates *Untitled workbook* with one table, `Table 1`, one text column, `Name`, and one empty row, and opens it ready to type. Click the title to rename it.
- **Import CSV** starts a new workbook from a file (see [Import CSV](#import-csv)).
- Click a title to open the workbook.

![A brand-new workbook](screenshots/new-workbook-hey-desktop.png)

*A new workbook, renamed and with "Hello" typed into A1. It has one `Name` column, one row and one `Table 1` tab.*

**Trash.** Use **⋯ → Move to Trash** on a workbook. You get an Undo toast, and a **Trash** section appears on Home. It is only there while something is in it.

![Home with Trash](screenshots/home-trash-hey-desktop.png)

*After Move to Trash: the "Moved … to Trash. Undo" toast, and the Trash list with **Restore** and **Delete forever**.*

**Restore** brings the workbook back. If its address was taken in the meantime, it gets `-2`, `-3` and so on. **Delete forever** removes it for good.

## The grid (always editable)

![Workbook grid](screenshots/grid-hey-desktop.png)

*The Q4 pipeline workbook, Deals table. Cell C4 is selected, so the name box shows `C4` and the `fx` bar shows its raw value `1000`.*

There is **no Edit button**. The grid is always editable. Click a cell and type.

- **Header:** `Sheets / {title}`, the save state (`Saved` · `Saving…` · `⚠ Not saved`), then `⧉` (opens the drawer), **Share**, **⋯** and **+ Row**.
- **⋯** holds *Name this version…*, *History*, *Duplicate workbook* and *Move to Trash*.
- **Proposals banner:** "8 proposals for this workbook → Review" appears only while agents have pending work on this workbook.
- **Toolbar:** `↶ ↷` undo / redo, the **name box** (type `C7` or a column name and press Enter to jump there), the **`fx` bar** and, on the right, **Filter · Sort** in words.
- **Columns** show a letter, a type glyph (`Aa` Text · `#` Number · `📅` Date · `☑` Checkbox · `◉` Select · `=` formula) and a `▾` menu: sort, filter, rename, change type, options, footer, hide, move, delete. **+** at the right end adds a column.
- **Typing** a character replaces the cell. `Enter` or `F2` edits it and keeps the value. `Enter` saves and moves down, and `Tab` saves and moves right. `Esc` cancels.
- Every committed cell saves straight away. If someone else changed that row first, you get a banner with **Use theirs** / **Keep mine** instead of a silent overwrite.
- **Copy / cut / paste / clear** work on rectangles. Paste goes right and down, up to 1,000 rows, and never writes into formula cells. A paste or clear that changes more than 20 existing cells saves a version first.
- **Undo** (`⌘/Ctrl+Z` or `↶`) covers your own cell edits on this page, up to 100 steps.

**Formulas.** A column can have one formula written with column names, for example `= [Amount] * [Probability]` (the **Weighted** column above). The three patterns are math `= [Price] * [Qty]`, join `= [First] & " " & [Last]` and check `= IF([Spent] > [Budget], "Over", "OK")`. Formula cells are read-only and are recalculated on the server. A1 addresses never appear inside a formula.

**Footer.** Pick an aggregate per column from the header `▾ → Footer` (Sum, Count, Average, Min, Max). The footer above reads `11 rows` and `Sum 30,500`.

**Tables.** Tabs along the bottom (Deals · Contacts) switch tables. **+** adds a table, and each tab's `▾` has Rename, Move, Import CSV into this table, Export CSV and Delete table.

## Filter, Sort and Hide (personal)

![Personal view](screenshots/grid-view-hey-desktop.png)

*Filtered to `Stage: Won` with one column hidden. The toolbar reads `Filter · Sort · 1 hidden`, the footer reads `2 of 11 rows · Clear filter` and `Sum · 2 rows 16,300`.*

Filter, Sort and hidden columns belong to **you**. They are kept in the page URL and in your browser, and they are **never saved to the workbook**, never shown to anyone else and never applied to a share link. Copy the URL if you want to hand someone your view.

- **Filter** allows one condition per column, and the conditions combine with AND. Active filters show as chips with `✕` and **Clear all**.
- **Sort** uses one key. With no sort, rows appear in the order they were added.
- **Hide** comes from a column's `▾`. Click **{n} hidden** to bring columns back. The first column can't be hidden.
- If you edit a row so that it no longer matches the filter, it stays where it is (marked `≠ filter`) until you reload or change the view.

## Search ⌘K

![Search](screenshots/search-hey-desktop.png)

*Search for "Cobalt": a **Rows** hit in Q4 pipeline / Deals with the match highlighted, then **Actions** (New workbook "Cobalt", Import CSV, Go to Proposals).*

Press `⌘K` / `Ctrl+K` anywhere, or click **Search**. It finds workbook titles and row values (full-text). Use `↑/↓` to move and `Enter` to open: a row hit opens the workbook on that row's cell. `⌘/Ctrl+Enter` creates a workbook with the typed title.

## The drawer: Row · History · Companion is off

Click `⧉`, click the `⤢` beside a row number, or press `Shift+Enter`. The drawer has exactly three tabs.

![Drawer, Row tab](screenshots/drawer-row-hey-desktop.png)

*The **Row** tab is the record card for "Cobalt expansion" (Row 2 of 11 in this view). It shows every field as a typed input: Stage as chip radios, Close as a date, and Weighted read-only with its formula `= [Amount] * [Probability]`. It has `‹ ›` row navigation and **Delete row**. The third tab reads *Companion is off*.*

Field edits save one by one, just like grid edits. The card follows your grid selection.

![Drawer, History tab](screenshots/drawer-history-hey-desktop.png)

*The **History** tab: versions newest first (v13 … v2), each with who, when and its summary in quotes ("Edited 42 cells in Deals", "Before adding formula column Weighted"). The newest has a `Current` badge.*

The third tab is the companion. It ships turned off, so it reads **Companion is off** and can't be selected. See [Companion (optional)](#companion-optional).

## History

Sheets saves a version at meaningful points, not on every keystroke:

- when you stop editing (5 minutes idle, or when you leave the page)
- before risky changes such as import, column delete, type change, formula change, big paste and restore
- after structural changes
- when a proposal is accepted
- when you use **⋯ → Name this version…**

Open **⋯ → History** for the drawer list, or the full page:

![History page](screenshots/history-hey-desktop.png)

*`/admin/history.php`: pick version **A** and **B** and click **Compare**. Here v1 → v13 shows "10 rows added · 1 cell changed · 5 columns added · 1 table added · 1 table renamed". The diff is grouped by table, rows are named by their first-column value (Birch & Co, Cobalt expansion), and old/new values appear as − before / + after.*

**Restore as v{n}** restores the **whole workbook** to version A as a *new* version. Nothing is lost, because a version of the current state is saved first.

## Import CSV

![Import CSV](screenshots/import-hey-desktop.png)

*One screen: the file (`vendors-hey-desktop.csv`), the workbook title, the delimiter and encoding, **First row is column names**, then a preview with an editable name, a type (Select / Number …) and **Skip** for each column. The primary button says how many rows: **Import 3 rows**.*

- You can start from Home **Import CSV** (a new workbook), from a tab's **+ → Import CSV as new table**, or from a tab's **▾ → Import CSV into this table** (append by matching column names).
- The file can be CSV or TSV with up to 10,000 data rows. Bigger files are refused whole.
- Types are guessed for you, and you can change them. Values that don't fit a type are left blank and counted. They are never silently changed.
- Cells starting with `=` import as text, never as formulas.
- A version is saved before every import, so you can always restore.

## Export

Use a tab's **▾ → Export CSV** (on a phone: **Menu → Export CSV**). It downloads **every row and every column** of that table, whatever your personal view. While a filter is on, **Export {n} shown rows** downloads just your view. Files are UTF-8 CSV that opens cleanly in Excel. Text that starts with `=`, `+`, `-` or `@` is escaped so it can't run as a formula elsewhere.

## Proposals and Edit & Accept

Agents never silently change your data. Their suggestions wait in **Proposals**.

![Proposals inbox](screenshots/proposals-hey-desktop.png)

*"8 waiting". Each `± Cells` card shows the agent (Scout, with an `Agent` chip), `based on row v1`, a link to the target row ("Q4 pipeline / Deals · Deal hey-desktop"), the agent's note ("Updated quote (hey-desktop)") and a Column · − old · + new diff (Amount 1000 → 5000). Each card has **Accept**, **Edit & Accept** and **Reject**. The hint along the bottom reads `J / K move between cards · A Accept · E Edit & Accept · R Reject`. "Decided in the last 7 days" is collapsed below.*

- **Accept** applies the change as you and saves a version. You get an Undo toast.
- **Reject** is immediate. Its toast offers **Undo** for 15 minutes and lets you tell the agent why.
- If the row changed after the agent looked at it, the card is marked stale (`▲ …`). **Accept** is then disabled, but **Edit & Accept** still works.
- You decide one card at a time. There are no bulk actions.
- The workbook's proposals banner links to the same inbox, filtered to that workbook.

**Edit & Accept** opens the workbook with the proposal loaded into the record card as an unsaved draft:

![Edit & Accept on mobile](screenshots/edit-accept-brutalist-mobile.png)

*Edit & Accept (brutalist skin, phone). The banner reads "Reviewing Scout's proposal — **Save & Accept** keeps your edits; **Discard** returns it to Proposals." The Amount field is marked `proposed` (5005). Change any field, then **Save & Accept** or **Discard**.*

## Agents

![Agents](screenshots/agents-hey-desktop.png)

*Agent "Scout": the **Active** switch, last activity, and the three-level control **Read-only · Propose · Full control** with its sentence ("Can propose cell and row changes; nothing ships without a human yes."), then **Scope ▾** and **Save policy**.*

- **Read-only:** the agent can read, search and export.
- **Propose** (the default for new agents): the agent can also send proposals. Nothing changes until a human accepts.
- **Full control:** the agent writes directly. Every change is versioned and audit-logged. You must confirm the first time you grant it.
- **Scope ▾** sets the proposals-per-hour cap (default 20) and *May create share links* (off by default).
- Only admins can change policies, and changes save when you click **Save policy**. Agent accounts and their API keys are created by an admin through the API ([api.md](api.md)).

## Settings

**⚙ Settings** has three tabs: Appearance, Share Links and Webhooks. You can also sign out from here.

![Settings, Appearance](screenshots/settings-hey-desktop.png)

*Appearance: four skin cards (HEY Bold, Ledger & Ink, Brutalist Signal, Obsidian Focus), each with a mini grid preview. "Use the site default (HEY Bold)" is selected. Below that, admins get **Site default skin**, which is used for sign-in and for anyone without their own skin.*

The four skins only change the look. Every feature is the same in each:

| ledger | brutalist | obsidian |
|---|---|---|
| ![ledger](screenshots/grid-ledger-desktop.png) | ![brutalist](screenshots/grid-brutalist-desktop.png) | ![obsidian](screenshots/grid-obsidian-desktop.png) |

![Settings, Share Links](screenshots/settings-share-hey-desktop.png)

*Share Links: your active share links, with copy and turn off. Here there are none yet ("Create one from a workbook's **Share** button"). Admins also get **Public page accent**, the link and button colour on `/share.php`, which must have at least 4.5:1 contrast on white (the default `#0047ff` is 6.28:1).*

![Settings, Webhooks](screenshots/settings-webhooks-hey-desktop.png)

*Webhooks (admins): no endpoints yet. The add form has an optional name, a URL, event checkboxes (`workbook.created/updated/trashed/restored`, `proposal.submitted/accepted/rejected/withdrawn`), an **Active** switch, and **Save**. After an endpoint is saved, Sheets shows the signing secret once, then **Send test** and a last-delivery status.*

## Share

Click **Share** on a workbook.

![Share modal](screenshots/share-modal-hey-desktop.png)

*The Share modal for "Q4 pipeline" after a link was created. It says three things: anyone with the link sees the current version of every table; everyone with the link sees **every column** (hiding a column only hides it for you); proposals and history are never shared. Below that are the link with **Copy link**, "Expires: Never" and **Turn off link**.*

Before you create the link, choose an expiry: **Never**, **7 days** or **30 days**. Each workbook has at most one link. **Turn off link** kills it at once, and the old URL then shows a plain "not found" page.

![Public share page](screenshots/share-public-hey-desktop.png)

*The public page: a workbook title, "Updated 2026-12-21", table tabs (Deals · Contacts), every column in stored row order, the footer Sum, **Download CSV** and "Shared with Sanctum Sheets".*

The public page is **skinless**. It uses a neutral light style whatever skin you use, and it shows no app chrome. Visitors can click column headers to sort for themselves, and nothing they do is saved. Your personal filters, sorts and hidden columns are never applied to it. Search engines are told not to index it.

## Companion (optional)

The companion **ships turned off**. Out of the box there is no chat bubble, the drawer's third tab reads *Companion is off*, and `/admin/companion.php` doesn't exist. Nothing else in Sheets depends on it.

An operator can turn it on with `SHEETS_COMPANION_ENABLED=1` and give it a name with `SHEETS_COMPANION_NAME` (the default is `Companion`; the shots below use "Zephyr"). It then looks like this:

![Companion bubble on Home](screenshots/companion-home-hey-desktop.png)

*With the companion on, a round ✦ bubble sits at the bottom right of Home, Proposals, Agents and Settings. It never appears on the grid, import or history pages.*

![Companion in the drawer](screenshots/companion-drawer-hey-desktop.png)

*The bubble (or `/`) opens the drawer on the companion's tab, "Zephyr", with **New conversation**, **⤢ Expand** and a message box. On a workbook, this is the drawer's third tab.*

![Companion full page](screenshots/companion-page-hey-desktop.png)

*`⤢ Expand` opens `/admin/companion.php`, a centered "Ask Zephyr" chat column in the same skin.*

The server never calls an AI service itself. A companion process that you run separately picks up messages and replies. It only sees ids and versions of what you're looking at, never cell contents from your screen. It can only change data through its own agent account. By default that account can only **propose**, so its changes land in Proposals for you to accept.

## Mobile

Below 768px wide, Sheets uses a 48px header and a bottom bar: **Back · Search · New · Menu** (on a workbook: **Back · Search · Row · Menu**).

| Home | Grid |
|---|---|
| ![Mobile home](screenshots/home-hey-mobile.png) | ![Mobile grid](screenshots/grid-hey-mobile.png) |

*Left: Home on a phone. Right: a workbook on a phone. Tables are picked from a select (`Deals`) in the header, Filter · Sort sit above the grid, and the grid scrolls inside its own box.*

- Tap a cell to select it, and tap it again to open the **record card**. On a phone the card is the editor (see the Edit & Accept shot above).
- **Menu** holds Filter & sort, Hidden columns, Undo last edit / Redo, Share, History, and the table actions (Rename, Import CSV into this table, Export CSV, Delete table). On Home it holds the main navigation and Sign out.

## Keyboard

| Where | Keys |
|---|---|
| Anywhere | `⌘/Ctrl+K` search · `N` new workbook (Home) · `G S` Sheets · `G P` Proposals · `/` companion (only when it is turned on) |
| Grid | arrows / `Tab` move · type to replace · `Enter` / `F2` edit · `Esc` cancel · `⌘/Ctrl+C X V` · `Delete` clear · `⌘/Ctrl+Z` undo · `⌘/Ctrl+Shift+Z` or `Ctrl+Y` redo · `Shift+Enter` record card · `⌘/Ctrl+Enter` new row |
| Proposals | `J` / `K` move · `A` Accept · `E` Edit & Accept · `R` Reject |

Single-letter shortcuts are off while you are typing or while the grid has focus. In the grid, letters go into the cells.
