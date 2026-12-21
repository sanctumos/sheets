# Sheets UX Visionboard & Teardowns (P0-1)

**Sources:** 19 browser captures parked in `captures/` (all passed pixel_check) and the NewDev YouTube corpus of 50 videos (manifest of 50 rows, 50 of 50 transcripts present, stored under `transcripts/NN_<id>.txt`). Of those 50 transcripts, 35 are usable as Sheets UX evidence and 15 are listed at the end of section 9 as unused. Architecture comes from Doc #2074. The section shape mirrors the Docs visionboard (Doc #2067).

**Capture honesty:** The captures fall into four groups, and this board treats each group differently.

- **Live product, fully loaded:** `gsheets_public_sample.png` and `gsheets_view_menu.png` (a public, view-only Google Sheets sample), `ethercalc_live_grid.png` (an empty EtherCalc sheet), `grist_crm_live.png` and `grist_pm_live.png` (Grist public templates opened in "fiddle" mode), and `grist_flare_app.png` and `grist_flare_templates.png` (the Grist home screen as a guest). Both Grist template shots have an onboarding overlay on top of part of the grid. In the PM shot the overlay hides most of the lower task grid.
- **Help pages:** `grist_col_types_grid.png`, `grist_formulas_scroll.png`, `grist_sharing.png`, and `grist_widgets.png` come from the Grist Help Center. They show documentation illustrations, not a running app.
- **Marketing mocks:** `airtable_platform.png`, `baserow_grid_mock.png`, `nocodb_database_grid.png`, `nocodb_views_tab.png`, and `seatable_home_scroll.png` are product screenshots placed on marketing pages. They show what each vendor wants a grid to look like. They do not prove how the live product behaves. Two of them (`baserow_grid_mock.png`, `nocodb_views_tab.png`) also have a cookie banner covering part of the frame.
- **Live but incomplete or cropped:** `cryptpad_sheet_wait.png` shows a live CryptPad sheet that is still "Synchronizing". The grid is a grey loading skeleton with no cell values. `onlyoffice_xlsx_grid.png` and `onlyoffice_xlsx_iframe.png` show a live ONLYOFFICE demo, but the grid body is cropped at the title row. The iframe shot is the worse crop of the two, with white space below row 1. Neither is a full anatomy shot.

One small correction to the evidence pack: the pack says the Google Sheets formula bar is empty. In `gsheets_public_sample.png` the formula bar actually shows the text "Student Name", which is the value of the selected cell A1. This board follows the capture.

---

## 1. A1 grid, formula bar, header row, sheet tab, filter view — Google Sheets (live public sample)

**What is on screen:** `gsheets_public_sample.png` shows a document titled "Example Spreadsheet" with menus File, Edit, View, Insert, Format, Data, Tools, Extensions, and Help (Insert, Format, and Extensions are greyed out because the sheet is view-only). The toolbar holds search, print, a view picker, zoom at 100%, and a "View only" pill. Below that sits the name box reading **A1** and an fx formula bar reading "Student Name". Columns A through J and rows 1 through 27 are visible. Row 1 is a bold header row (Student Name, Gender, Class Level, Home State, Major, Extracurricular Activity) with a thick divider under it, which is the frozen-header line. One bottom tab reads **Class Data**. In `gsheets_view_menu.png` the view picker is open and shows "Create group by view" (greyed out) and **"Create filter view"**.

**What works (steal this):**
- **The A1 grid itself.** Column letters across the top, row numbers down the left, and a highlighted column letter and row number for the active cell (`gsheets_public_sample.png`). The "How To Use Google Sheets" video (`xv8RXzUMTng`) explains the model in one sentence: "each cell is named by the column letter followed by the row number." The Excel anatomy video (`8tHzppXayik`) says the same thing: "every column has a column letter, and every row has a row number."
- **Name box plus formula bar on one line.** The name box tells you where you are and the bar shows what is really in the cell (`gsheets_public_sample.png`). In `xv8RXzUMTng` the bar is "where the formulas are stored for each cell. You'll be able to write formulas here as well as edit them," and a typo shows "an error symbol" that you fix by going back to the fx bar.
- **A frozen header row.** Row 1 stays put above the thick divider (`gsheets_public_sample.png`). `xv8RXzUMTng` shows the gesture: drag the grey line under the corner cell "past the header cell and release. All the cells in row one are now a header."
- **A bottom sheet tab.** One quiet tab, "Class Data", with a dropdown arrow (`gsheets_public_sample.png`). `xv8RXzUMTng` covers add with a plus icon, rename by double-click, and duplicate from the tab menu. LibreOffice Calc (`hGcBDc5bHPE`) shows the same "click here plus, I can rename this one" pattern. This is our workbook-with-tables shape.
- **Filter view as a named, personal view.** "Create filter view" lives in a small menu and works even in view-only mode (`gsheets_view_menu.png`). It does not mutate the sheet for everyone else, which matters once a sheet is shared read-only.
- **Import as a plain menu item.** `xv8RXzUMTng` walks through File → Import with three honest choices: create a new spreadsheet, replace data at the selected cell, or replace the entire spreadsheet. That is a good model for CSV import.

**Skip for v1:** Drive ("Choose the location of your file by clicking on the folder icon" in `xv8RXzUMTng`), the Sign in button, the Extensions menu, and the five anonymous presence avatars in the top right of `gsheets_public_sample.png` (presence and live cursors are out of v1). Also skip Insert → Chart, which the same video demonstrates at the end.

---

## 2. A1 grid and import — EtherCalc (live empty grid)

**What is on screen:** `ethercalc_live_grid.png` shows an empty grid with columns A through O and rows 1 through 19, with A1 selected and "A1" printed in a status line below the grid. Above the grid is a tab row (Edit, Format, Sort, Audit, Comment, Names, Clipboard) and a fat row of icon buttons for undo/redo, copy/cut/paste, delete, merge, borders, alignment, and insert/delete row and column. Next to an empty input line are fx, a link icon, and Σ, plus a "Search sheet..." box with up and down arrows. At the bottom are one tab, **Sheet1**, and four plain text actions: **Add, Import, Rename..., Delete** (Delete is greyed out).

**What works (steal this):**
- **A clean empty A1 grid that is ready to type into.** No onboarding wall, no template picker, just a selected A1 (`ethercalc_live_grid.png`).
- **Sheet actions as plain words beside the tab.** "Add / Import / Rename... / Delete" next to "Sheet1" is the simplest sheet manager in the whole capture set (`ethercalc_live_grid.png`). Import sitting next to Add makes CSV a first-class way to start a table.
- **Search inside the sheet** as a small box with next and previous arrows (`ethercalc_live_grid.png`). This lines up with FTS5 search in Doc #2074.

**Skip for v1:** The fat icon ribbon. The capture shows more than twenty unlabeled icons above the grid (`ethercalc_live_grid.png`), and most of them are formatting and merge tools that v1 does not need. The Excel "Modifying Columns, Rows, and Cells" video (`9s0OdXiuqL0`) also warns that merge "will only keep the contents of the upper left cell and discard everything else". That is a good reason to leave merge out of a typed-table product.

---

## 3. Typed tables, linked views, Raw data, history, suggestions — Grist (live templates)

**What is on screen:**
- `grist_crm_live.png` (Lightweight CRM): a left rail with pages **Contacts** and **Interactions**, and a TOOLS group with Assistant (Ctrl+K), Access Rules, **Raw data**, **Document history**, and Code view. The center shows a **CONTACTS** grid with Company, Due (date cells with a small type icon), and To-Do Items, rows 1–25, and a "+" add-column header. On the right, a **CONTACTS Card** shows the selected company as a form-like card (Company, First_Name, Last_Name, Email, Phone, Skype, Website, Address, Gmail Search, Notes, Attachments). Below it, an **INTERACTIONS** grid shows Date, colored **Type** chips (Email in orange, Phone in blue, To-Do in purple), and Notes. Each section has small sort/filter, "...", and expand icons. A "Welcome to the Lightweight CRM template" overlay covers the bottom left. The top bar has undo/redo, search, and a "Use This Template" button.
- `grist_pm_live.png` (Project Management): a **PEOPLE** list (Donatello, Leonardo, and so on) beside **ALL TASKS** with Due Date, Last Update, **Status** chips (Stuck in pink, Completed in green), Description, Attachments, Notes, Project, Department, Created At, Archive?, and a toggle column. The left rail adds Settings, Tour of this Document, Help Center, and Accessibility. A "Project Management" onboarding card covers the lower grid.
- `grist_flare_app.png` and `grist_flare_templates.png`: the home screen with "Create a document" and three buttons, **Blank document, Import file, Templates**, plus a document list with Recent / Pinned / All tabs, Workspace, and "Last edited" columns.

**What works (steal this):**
- **Typed columns with visible type hints.** Date cells and reference cells carry a small icon, and choice cells render as colored chips (`grist_crm_live.png`, `grist_pm_live.png`). Lawrence Systems (`M3tqYJ9S_J8`) and SaaS Master (`zOWZCBN6WBs`) both walk through changing a column from text to numeric, date, toggle, or choice "if you don't want them to type any letters." Doc #2074's v1 type set (text, number, date, checkbox, single-select) covers what these two templates actually use on screen: text, dates, a toggle, and choice chips.
- **Per-section filter and sort.** Every grid and card section in `grist_crm_live.png` has its own sort/filter icon in the section header, not a global ribbon.
- **Card plus grid, linked by selection.** Row 1 is selected in CONTACTS, and the card and the INTERACTIONS grid both follow it (`grist_crm_live.png`). SaaS Master (`zOWZCBN6WBs`): "If I click on any one of these, it's going to update on the right." Grist's co-CEO (`Y_Ta9tP2xqY`): "when I move the cursor to another row, you can see that on the bottom left there is a client card updating." This is the strongest single idea in the Grist teardown. P0-2 should decide whether v1 ships one record card beside the grid or saves linked views for later.
- **Raw data as the honest list of tables.** "Raw data" sits in TOOLS on both live templates (`grist_crm_live.png`, `grist_pm_live.png`). The 3-minute orientation (`56AieR9rpww`) says "these tables are the source data for the views that we just saw." The summary-tables tutorial (`wSyip0KQRbI`) opens by looking at "the raw data that underpins this entire document." For Sanctum this means one plain list of a workbook's typed tables, separate from any saved views.
- **Document history one click from the grid.** It also sits in TOOLS on both templates (`grist_crm_live.png`, `grist_pm_live.png`). `zOWZCBN6WBs` shows snapshots that you can "compare to current, compare to previous". `M3tqYJ9S_J8` shows undo/redo in the top bar plus "a snapshot process and we can open the snapshot, compare to current." `xnNn1TkS7Pc` calls the activity panel "a bit raw," which is a warning to make our revision list readable. This maps to Doc #2074 revisions.
- **Suggestions, which are our agent proposals.** The Grist sharing help page lists "Suggestions" in its table of contents (`grist_sharing.png`). The suggestions video (`INwOdBzDMrQ`) frames the problem exactly: either everyone edits and "bad data will get in, someone's going to break a formula," or you lock it down and "now you are the bottleneck." Contributors "can propose changes and document owners can accept or reject them before they become permanent." The co-CEO (`Y_Ta9tP2xqY`) calls it "a pull request for a spreadsheet." This is the human and agent proposals inbox from Doc #2074.
- **Three honest starts: Blank, Import, Template.** These are the three buttons on the home screen (`grist_flare_app.png`). Import matches CSV-in from Doc #2074.
- **Plain exports.** Lawrence Systems (`M3tqYJ9S_J8`) lists "CSV, TSV, Microsoft Excel or dsv" and the option to export only the data "that you've manipulated." v1 needs only CSV.

**Skip for v1:**
- **Assistant** (Ctrl+K in TOOLS, `grist_crm_live.png`) and the "use AI Assistant" placeholder in `grist_formulas_scroll.png`. Our companion handles this, not a second in-grid assistant.
- **Access Rules complexity.** Row- and cell-level rules are a headline Grist feature (`Y_Ta9tP2xqY`, `wSyip0KQRbI`, `AWuwNbsZICU`). Doc #2074 v1 has read-only share, not per-row security.
- **Charts and other page widgets.** See `grist_widgets.png` and the chart walkthroughs in `xnNn1TkS7Pc` and `zOWZCBN6WBs`.
- **Forms.** `xnNn1TkS7Pc` builds a public form. Forms are dropped in Doc #2074.
- **Python formulas.** `AWuwNbsZICU` calls Python "the real magic sauce" and `Y_Ta9tP2xqY` shows "multi line Python formulas the full standard library." That is out of scope for v1.
- **Code view, Automations, the onboarding overlays, and "Use This Template" forking** (`grist_crm_live.png`, `grist_pm_live.png`).
- **Forking or wrapping Grist.** Grist is a teardown here, not a dependency (Doc #2074).

The co-CEO talk (`Y_Ta9tP2xqY`) also has a product lesson worth keeping: Grist "spent about two months just adding a new add column menu" with "no new functionality" because users struggled with column types and formulas. The add-column moment deserves P0-2 design time.

---

## 4. Column types and column formulas vs A1 — Grist Help

**What is on screen:**
- `grist_col_types_grid.png` (Help: Columns & types) shows a column header menu with Filter Data, Sort A–Z / Z–A, More sort options, Rename column (Ctrl+M), and Freeze 2 columns. A second menu shows Clear values, Hide column, Clear column, and Delete column. A STUDENTS grid (First_Name, Last_Name, Full Name) has a red box around the "+" header, which opens **Add column / Add column with type / Add formula column**. The table of contents lists Text, Numeric, Integer, Toggle, Date, DateTime, Choice, Choice List, Reference, Reference List, and Attachment columns.
- `grist_formulas_scroll.png` (Help: Intro to formulas) shows a MATERIALS table where the column labels become `$Product`, `$Quantity`, `$Unit_Price`, and `$Price` while you edit a formula. The formula `$Quantity * $Unit_Price` is entered once, and after Enter the whole Price column fills with 1500, 4159.48, and 360. The help text reads: "you don't need to specify row numbers, like B1 * C1. In Grist, a single formula applies to a whole column."

**What works (steal this):**
- **The column header menu as the home for column jobs:** filter, sort, rename, freeze, hide, clear, and delete, all in one dropdown on the header (`grist_col_types_grid.png`).
- **"+" as the add-column affordance,** with a typed choice offered right away (`grist_col_types_grid.png`, and the "+" header visible in `grist_crm_live.png`).
- **Type names that a non-programmer can read.** Text, Numeric, Toggle, Date, and Choice (`grist_col_types_grid.png`) map directly onto the Doc #2074 set: text, number, checkbox, date, single-select.

**The formula fork (flag for P0-2, do not lock here):**

The Doc #2074 v1 plan currently says small formulas use "SUM/COUNT/arithmetic/**cell refs**". The captures show two different models:

1. **A1 cell formulas,** as in Google Sheets, EtherCalc, LibreOffice Calc, and Excel. Each cell owns its own formula and refers to other cells by address (`xv8RXzUMTng`: "type equals followed by sum ... Our range is from D5 to D13"; `VaIBKW0KKJA`: "Type Sum open parentheses B2B6"). Calc users then "drag that formula down" to repeat it (`hGcBDc5bHPE`). This model is familiar, and the name box plus formula bar exist to support it.
2. **Column formulas,** as in Grist. One formula per column, and it refers to other columns by name (`grist_formulas_scroll.png`). The co-CEO (`Y_Ta9tP2xqY`) explains why this fits typed tables: "Because formulas are happening over a column. The data is structured. It's not like you need to be updating formula arrays."

These two models pull in different directions. A1 references fit a free grid, but they break when rows get sorted, filtered, or inserted, unless the engine rewrites references. Column formulas fit typed tables, sort, filter, and CSV round-trips, but they make the A1 name box less meaningful for computed cells. A hybrid is also possible: column formulas for row math, plus a small set of A1-style aggregates (SUM and COUNT over a column or range) in a summary row. **P0-2 must choose one of these three and update Doc #2074 to match.** This board does not lock the choice.

**Skip for v1:** Integer vs Numeric as separate types, DateTime, Choice List, Reference / Reference List, and Attachment columns (`grist_col_types_grid.png`). Also skip conditional formatting, timestamp columns, and authorship columns, which are listed in the left nav of the same capture. These are all beyond the five v1 types.

---

## 5. Colored single-select chips, filter/sort bar, row counts — Airtable, Baserow, NocoDB, SeaTable (marketing mocks)

**All four captures in this section are marketing mocks, not live workspaces.** They show the visual language each vendor sells. They do not prove how the live product behaves.

**What is on screen:**
- `airtable_platform.png` (MARKETING): the hero text reads "Humans and agents, on the same page." A dark grid titled "High Growth SaaS Targets" has filter dropdowns (Tier, Risk level, Account executive) above columns Account name, Tier (pink chips), Last interaction, Estimated ARR, Funding (blue chips), Website, and Risk level (In review / Completed / Delayed chips). Floating cards show an agent prompt, a CSV prompt, and a "Claude MCP" chat card.
- `baserow_grid_mock.png` (MARKETING): a Tasks grid with Name, Assignee (avatar chips), Status chips (In progress, Done, Rejected, On hold), and Rating stars. The toolbar reads **Filter, Sort, Group, Share view, 2 colors, Hide fields**. The footer says **"17 rows"** next to "Summarize". A view switcher lists Grid, Gallery, Kanban, Calendar, Timeline, Form, and Survey. The top nav lists Databases, AI Agents, Applications, Dashboards, and Automations. A cookie banner covers the bottom right.
- `nocodb_database_grid.png` (MARKETING): a Deals grid with Deal, Account, colored **Stage** chips (Negotiation, Proposal, Qualified, Closed won, Lead, Closed lost), and Owner avatar chips. The footer says **"14 records"**. The caption reads: "Nine views, one set of records. Sort, filter and group three levels deep. Freeze fields, colour rows and cells. Each view keeps its own filters, sorts and hidden fields."
- `nocodb_views_tab.png` (MARKETING): view pills for Grid, Form, Gallery, Kanban, Calendar, Timeline, Gantt, List, and Map. A partial grid toolbar shows **Fields, Filter, Group, Sort, Colour** and "Search all fields". A cookie banner covers the right side.
- `seatable_home_scroll.png` (MARKETING): a Project Tracker grid with Category chips (Print, Product design, Webdesign, Brand identity), image thumbnails, green check marks, Client, Project leader, Deadline dates, Tasks tags, and Notes. The toolbar reads **Filter, Sort, Group, 1 hidden column**, Timeline, and Calendar. The site's own nav bar overlaps the top of the mock.

**What works (steal this):**
- **Colored single-select chips.** Every mock renders a choice column as small rounded colored chips (`airtable_platform.png` Tier and Risk level, `baserow_grid_mock.png` Status, `nocodb_database_grid.png` Stage, `seatable_home_scroll.png` Category). The live Grist templates do the same (`grist_crm_live.png` Type, `grist_pm_live.png` Status), so this is the one pattern confirmed by both live and mock captures. The Baserow overview (`zryHnwZ4Ovc`) also shows color "based on single select of the category field ... so that we can quickly identify" records.
- **A short filter/sort bar above the grid, written in words.** Baserow uses "Filter / Sort / Group / Share view / Hide fields" (`baserow_grid_mock.png`). NocoDB uses "Fields / Filter / Group / Sort / Colour" (`nocodb_views_tab.png`). SeaTable uses "Filter / Sort / Group / 1 hidden column" (`seatable_home_scroll.png`). v1 needs Filter and Sort. A "1 hidden column" style count is a good honesty cue. Google Sheets users get the same lesson from `wCiY2tAj2NI`, which adds header color and then the filter funnel: "once you start using filters it's hard to go back."
- **A row count in the footer.** "17 rows" (`baserow_grid_mock.png`) and "14 records" (`nocodb_database_grid.png`). This is cheap to build, and it tells you at once whether a filter is hiding data.
- **Saved views own their own filter and sort.** The NocoDB caption says "Each view keeps its own filters, sorts and hidden fields" (`nocodb_database_grid.png`). The NocoDB deep dive (`1TKuNSGANbY`) adds a warning: "Filters and sorts belong to this view only," and "A view is collaborative by default, so a filter you add here changes it for everyone." That is the same problem Google's personal filter view solves (`gsheets_view_menu.png`). P0-2 should decide whether a v1 filter is personal or shared.
- **Typed fields stop bad data.** The Baserow overview (`HvdcfSlc8I4`) puts it plainly: proper field types mean data "has structure instead of being a pile of loosely typed cells that fall apart the moment someone fat fingers an entry." The Airtable crash course (`lBsGOWV216Y`) says "the most important thing to understand with fields is the notion of field type," and lists single line text, long text, and single select first.
- **CSV import must keep types.** The NocoDB deep dive (`1TKuNSGANbY`) imports a CSV straight into typed tables. The Baserow review (`NirELhTcT6s`) shows the failure case: "our single selects, the role and the status here didn't actually import." Sanctum's CSV import needs a type-mapping step so single-select columns survive.

**Skip for v1:** Kanban, gallery, calendar, timeline, Gantt, map, list, form, and survey views (`baserow_grid_mock.png`, `nocodb_views_tab.png`, `seatable_home_scroll.png`). Also skip Group, row and cell colouring beyond chips, image and attachment cells (`seatable_home_scroll.png`), star ratings (`baserow_grid_mock.png`), the Applications / Dashboards / Automations / AI Agents product nav (`baserow_grid_mock.png`), Airtable interfaces and automations (`lybbctPqZV8`: "Key mind shift number three is about shifting away from views to interfaces"), and in-grid agent chat overlays (`airtable_platform.png`). Agents in Sanctum work through proposals, not through floating chat on the grid. Do not wrap or fork NocoDB or Baserow.

---

## 6. Share and Access as header actions — CryptPad (live, incomplete)

**This capture is live but incomplete.** The sheet never finished loading.

**What is on screen:** `cryptpad_sheet_wait.png` shows a title, "Sheet - Mon, December 21, 2026", with an edit pencil and the status **"Synchronizing"**. Below the title are File, then **Share** and **Access** as two green buttons in the center of the header, then Chat and a user count on the right. A Users panel lists one "Guest". A "This pad is not in your CryptDrive. Do you want to store it now?" dialog sits in the bottom right. The grid area is a grey loading skeleton with no column letters, no row numbers, and no cell values.

**What works (steal this):** **Share and Access as first-class header actions,** placed beside the title and not buried in a menu (`cryptpad_sheet_wait.png`). This matches the Docs visionboard lesson and Doc #2074 read-only share. Nothing else in this capture counts as evidence, because the grid never rendered.

**Skip for v1:** Chat, the Users presence panel, and the "store this pad" drive prompt (`cryptpad_sheet_wait.png`). The capture gives no evidence about CryptPad's grid, so this board makes no claim about it.

---

## 7. Formula bar yes, ribbon no — ONLYOFFICE (live demo, cropped)

**Both captures are cropped.** They show the top chrome and only the title row of the grid.

**What is on screen:** `onlyoffice_xlsx_grid.png` is a marketing page ("See it in action") with Edit DOCX / **Edit XLSX** / Edit PPTX tabs and an embedded "Demo preview." Inside the demo, the file is "Example Title.xlsx". There is a menu row (File, Home, Insert, Draw, Layout, Formula, Data, Collaboration, Protection, View, Plugins, AI Tools) and a two-row Home ribbon with font, size, bold/italic/underline, colors, borders, alignment, wrap, merge, Σ, sort, filter, number format "General", and more. Below that sit the name box **A1**, an fx bar reading **"PERSONAL BUDGET TEMPLATE"**, and column letters A–J. The grid shows only a teal merged title row. `onlyoffice_xlsx_iframe.png` shows the same chrome with a worse crop and white space below row 1.

**What works (steal this):** **Name box plus fx formula bar** as a full-width line above the column letters (`onlyoffice_xlsx_grid.png`, `onlyoffice_xlsx_iframe.png`). That is the same line as Google Sheets (`gsheets_public_sample.png`) and the line LibreOffice users check before they "click the tick" (`9HD00b96B28`).

**Anti-pattern (do not copy):** **Ribbon sprawl.** Twelve top-level menus, about forty controls in the Home ribbon alone, and a "More" overflow (`onlyoffice_xlsx_grid.png`). The Excel anatomy video (`8tHzppXayik`) describes the cost: "Whenever you click a tab, the tool buttons that you have here below change," and "If I click the View tab, the ribbon completely changes." The LibreOffice hints video (`MUXYP_7VCS0`) opens with "I personally don't like the default user interface." Sanctum Sheets is a typed table with light formulas. It is not a print-layout spreadsheet, so it does not need font pickers, merge, or a ribbon. Also skip the AI Tools, Plugins, Protection, and Collaboration menus shown in the same capture.

The cropped grid gives no evidence about ONLYOFFICE row or column chrome, so this board makes no claim about it.

---

## 8. YouTube corpus

Transcripts are stored as `transcripts/NN_<id>.txt`. Titles marked with * were not in the metadata file and are described from the transcript text.

### Usable videos (cited above)

| # | Video | Id |
|---|---|---|
| 04 | How To Use Google Sheets | [xv8RXzUMTng](https://www.youtube.com/watch?v=xv8RXzUMTng) |
| 08 | Grist: The Open Source Self-Hosted Spreadsheet with Database Superpowers (Lawrence Systems) | [M3tqYJ9S_J8](https://www.youtube.com/watch?v=M3tqYJ9S_J8) |
| 09 | Turn your spreadsheets into visual databases: Grist walkthrough* | [xnNn1TkS7Pc](https://www.youtube.com/watch?v=xnNn1TkS7Pc) |
| 10 | What is Grist? | [XyVPJ-7bDpY](https://www.youtube.com/watch?v=XyVPJ-7bDpY) |
| 11 | 3-minute Grist Orientation | [56AieR9rpww](https://www.youtube.com/watch?v=56AieR9rpww) |
| 12 | Grist summary tables tutorial: timesheet tracker* | [wSyip0KQRbI](https://www.youtube.com/watch?v=wSyip0KQRbI) |
| 13 | Grist co-CEO talk: open source spreadsheet-database hybrid* | [Y_Ta9tP2xqY](https://www.youtube.com/watch?v=Y_Ta9tP2xqY) |
| 14 | Grist Suggestions: propose, accept, reject* | [INwOdBzDMrQ](https://www.youtube.com/watch?v=INwOdBzDMrQ) |
| 15 | Grist vs Airtable Which Database Tool Is Better | [3WSNXWMip_s](https://www.youtube.com/watch?v=3WSNXWMip_s) |
| 16 | Grist vs Baserow 2026 Review | [AWuwNbsZICU](https://www.youtube.com/watch?v=AWuwNbsZICU) |
| 17 | Grist widgets, column types, history, export (SaaS Master)* | [zOWZCBN6WBs](https://www.youtube.com/watch?v=zOWZCBN6WBs) |
| 19 | Grist vs Baserow (Tutorly)* | [0UjpG9Ow7Hc](https://www.youtube.com/watch?v=0UjpG9Ow7Hc) |
| 21 | Build Your UX Research Database with Airtable | [VfwwpS4Jc98](https://www.youtube.com/watch?v=VfwwpS4Jc98) |
| 22 | Learn Airtable in 25 Minutes (Crash Course) | [lBsGOWV216Y](https://www.youtube.com/watch?v=lBsGOWV216Y) |
| 23 | Airtable mind shifts for 2026 (views, interfaces, automation)* | [lybbctPqZV8](https://www.youtube.com/watch?v=lybbctPqZV8) |
| 27 | Baserow: Your open source no-code database and Airtable alternative | [sr4C6iAAvB0](https://www.youtube.com/watch?v=sr4C6iAAvB0) |
| 28 | Baserow Review: An Open Source Alternative to Airtable | [NirELhTcT6s](https://www.youtube.com/watch?v=NirELhTcT6s) |
| 29 | Baserow vs Airtable Which Database Platform Is Better | [fqKRD50wdWw](https://www.youtube.com/watch?v=fqKRD50wdWw) |
| 30 | Baserow overview: field types, views, single-select color* | [zryHnwZ4Ovc](https://www.youtube.com/watch?v=zryHnwZ4Ovc) |
| 31 | Best Airtable Alternatives in 2026 | [RR_VfnAp69g](https://www.youtube.com/watch?v=RR_VfnAp69g) |
| 32 | Baserow overview: typed fields and views* | [HvdcfSlc8I4](https://www.youtube.com/watch?v=HvdcfSlc8I4) |
| 34 | Airtable, But Open Source (NocoDB) | [M3wk3j50DLI](https://www.youtube.com/watch?v=M3wk3j50DLI) |
| 35 | NocoDB Deep Dive: Build a Self-Hosted Database App, Step by Step | [1TKuNSGANbY](https://www.youtube.com/watch?v=1TKuNSGANbY) |
| 36 | Blueprint Bytes: NocoDB, the Open-Source Smart Spreadsheet | [X2urn5qr2P8](https://www.youtube.com/watch?v=X2urn5qr2P8) |
| 37 | Grist vs NocoDB Which No Code Database Is Better | [WJjHwkQHuao](https://www.youtube.com/watch?v=WJjHwkQHuao) |
| 38 | How to use the basic functions in LibreOffice Calc | [D6jejan0f18](https://www.youtube.com/watch?v=D6jejan0f18) |
| 39 | Five LibreOffice Calc hints* | [MUXYP_7VCS0](https://www.youtube.com/watch?v=MUXYP_7VCS0) |
| 40 | Master LibreOffice Calc BASICS in Minutes! | [9HD00b96B28](https://www.youtube.com/watch?v=9HD00b96B28) |
| 41 | Basic Formulas Every LibreOffice Calc User Should Know | [VaIBKW0KKJA](https://www.youtube.com/watch?v=VaIBKW0KKJA) |
| 42 | Five LibreOffice Calc tips (SUM, AVERAGE, VLOOKUP)* | [HwRlKyJ2Qgg](https://www.youtube.com/watch?v=HwRlKyJ2Qgg) |
| 43 | A Beginner's Guide To LibreOffice Calc | [hGcBDc5bHPE](https://www.youtube.com/watch?v=hGcBDc5bHPE) |
| 44 | Quick introduction to LibreOffice Calc* | [nl-nXjJurhQ](https://www.youtube.com/watch?v=nl-nXjJurhQ) |
| 45 | How to Design Good-Looking Spreadsheets in Google Sheets | [wCiY2tAj2NI](https://www.youtube.com/watch?v=wCiY2tAj2NI) |
| 47 | Excel Basics - The Anatomy of a Spreadsheet | [8tHzppXayik](https://www.youtube.com/watch?v=8tHzppXayik) |
| 48 | Excel: Modifying Columns, Rows, and Cells | [9s0OdXiuqL0](https://www.youtube.com/watch?v=9s0OdXiuqL0) |

Videos 15, 16, 19, 29, 31, 36, and 37 are mostly comparison commentary. They are cited only for short claims about typed grids, Python formulas, and permissions. Video 23 is cited only as a warning about Airtable's move toward interfaces and automation.

### Unused (listed, not cited as findings)

- 01 `Uecn4GQ8Sag`, 02 `nD0IyJLKio4`, 03 `3dMyB_bT2W4`: Google Sheets turned into dashboards, Apps Script, or generated HTML apps. Off v1.
- 05 `QcStemGXbIc`: course intro with no UI.
- 06 `SS33sPbBf9c`: garbled non-English transcript (303 bytes).
- 07 `_Ar2wtvaE4A`: paste-special and transpose lecture in weak English.
- 18 `9WGP09-JWuI`: garbled German and English (622 bytes).
- 20 `PPgI0k3prhY`, 24 `0vZlx7SSMdk`, 25 `AvASOX7tX9M`, 26 `lCJ8nUhMgKw`: Airtable interfaces, AI, and an applicant-tracking app build. Out of v1.
- 33 `VRuVEyOcMx0`: Indonesian NocoDB app builder.
- 46 `CzJS8CzRxBw`: dashboard storytelling.
- 49 `ivkLvCEJXBk`: Excel Online linking workbooks.
- 50 `7aoirwbpOmw`: waffle charts. Charts are out of v1.

---

## 9. Consensus, anti-patterns, and P0-2 next

**Consensus:**
- **The A1 frame is non-negotiable for "spreadsheet feel."** Every live spreadsheet capture shows column letters, row numbers, a selected A1, a name box, and a formula bar (`gsheets_public_sample.png`, `ethercalc_live_grid.png`, `onlyoffice_xlsx_grid.png`). Every beginner video starts there (`xv8RXzUMTng`, `8tHzppXayik`, `nl-nXjJurhQ`).
- **Typed columns are what separate a table from a pile of cells.** Grist (`grist_col_types_grid.png`, `zOWZCBN6WBs`), Baserow (`HvdcfSlc8I4`), Airtable (`lBsGOWV216Y`), and NocoDB (`1TKuNSGANbY`) all lead with field types. Doc #2074's five types cover what the live templates use.
- **Single-select renders as colored chips.** This is the only pattern seen in both live captures (`grist_crm_live.png`, `grist_pm_live.png`) and every marketing mock.
- **Filter and sort live close to the grid, in words, with a row count.** See the section icons in `grist_crm_live.png`, the toolbars in `baserow_grid_mock.png` and `nocodb_views_tab.png`, and the footers "17 rows" and "14 records".
- **A personal filter must not silently change the shared sheet.** See Google's "Create filter view" (`gsheets_view_menu.png`) against NocoDB's warning that a view filter "changes it for everyone" (`1TKuNSGANbY`).
- **History and undo are one click away, and change moderation beats both "everyone edits" and "one bottleneck."** Grist puts Document history in TOOLS (`grist_crm_live.png`), and Suggestions (`INwOdBzDMrQ`, `Y_Ta9tP2xqY`) is the closest existing model for Sanctum's agent proposals.
- **CSV in and CSV out are plain buttons, and import must keep types.** See EtherCalc "Import" (`ethercalc_live_grid.png`), Grist "Import file" (`grist_flare_app.png`), and the Baserow single-select import failure (`NirELhTcT6s`).
- **Share and Access belong in the header** (`cryptpad_sheet_wait.png`, `grist_sharing.png`).

**Anti-patterns to avoid:**
- Ribbon sprawl and fat icon rows (`onlyoffice_xlsx_grid.png`, `ethercalc_live_grid.png`, `8tHzppXayik`).
- Merge cells, which discard data (`9s0OdXiuqL0`).
- View-type explosions such as nine view pills (`nocodb_views_tab.png`) and seven view types (`baserow_grid_mock.png`).
- Onboarding overlays that cover the grid on first open (`grist_crm_live.png`, `grist_pm_live.png`).
- Floating agent chat on top of the grid in place of reviewable proposals (`airtable_platform.png`).
- An in-grid AI assistant competing with the companion (`grist_crm_live.png`, `grist_formulas_scroll.png`).
- Row- and cell-level access rule builders in v1 (`Y_Ta9tP2xqY`, `xnNn1TkS7Pc`).
- Charts, pivots, forms, Python formulas, presence avatars, and live cursors (`grist_widgets.png`, `Y_Ta9tP2xqY`, `xnNn1TkS7Pc`, `gsheets_public_sample.png`).
- Chasing Excel formula parity. The Calc and Excel videos use SUM, AVERAGE, COUNT, MAX, MIN, and IF (`VaIBKW0KKJA`, `D6jejan0f18`), and that is close to the full v1 need.
- A raw, hard-to-read history panel (`xnNn1TkS7Pc`).
- CSV import that silently drops single-select values (`NirELhTcT6s`).
- Wrapping or forking Grist, NocoDB, or Baserow.

**P0-2 next:** Turn this board into KISS interface decisions. Each item below names its evidence.

1. **Formula model fork.** Choose A1 cell formulas, Grist-style column formulas, or a hybrid (column formulas plus SUM and COUNT aggregates), then update Doc #2074's "cell refs" line to match (section 4, `grist_formulas_scroll.png`, `Y_Ta9tP2xqY`, `xv8RXzUMTng`).
2. **Grid chrome budget.** Decide on the name box, formula bar, frozen header row, column header menu (filter, sort, rename, hide, delete), "+" add-column with type picker, and no ribbon (sections 1, 2, 4, and 7).
3. **Table tabs.** Decide between Sheets-style bottom tabs with Add / Import / Rename / Delete and a Grist-style left list of tables (`gsheets_public_sample.png`, `ethercalc_live_grid.png`, `grist_crm_live.png`).
4. **Filter and sort scope.** Decide whether filters are personal (Google filter view) or shared (NocoDB view), and where the row count sits (section 5).
5. **Record card.** Decide whether v1 ships a single record card linked to the selected row, or the grid only (section 3).
6. **History drawer and proposals inbox.** Decide how revisions, undo, the 409 conflict message, and accept/reject proposals appear (`grist_crm_live.png`, `INwOdBzDMrQ`).
7. **CSV import flow.** Decide how the type-mapping step works so single-select and date columns survive (`NirELhTcT6s`, `1TKuNSGANbY`, `xv8RXzUMTng`).
8. **Header actions and companion placement.** Decide on Share (read-only) and Access in the header, and the companion bubble in place of an in-grid assistant (`cryptpad_sheet_wait.png`, section 3 skip list).
