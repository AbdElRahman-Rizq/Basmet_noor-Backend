# Excel Import UI — Technical Proposal (No Implementation)

**Status:** 🟡 **proposal only — no UI code has been added**
**Date:** 2026-11-25 (updated for D-056/D-057)
**Scope:** expose the already-implemented import API to authorized reception staff, using only the
existing project stack.

---

## 1. Current frontend and auth facts (verified)

| Item | Actual state |
|---|---|
| Server | Laravel 11, API routes under `/api/v1` (`bootstrap/app.php`) |
| Views | Only `resources/views/welcome.blade.php`; no admin/import layout |
| Assets | Vite 8 + Tailwind CSS 4 (`package.json`); no Vue/React/Livewire |
| Web routes | Only `GET /` → `welcome` |
| API auth | Sanctum bearer tokens on the `api` guard (`config/auth.php`) |
| Staff login endpoint | **Does not exist** — only `/me` and `/logout`; tokens are currently issued outside HTTP |
| Cookie/SPA mode | `EnsureFrontendRequestsAreStateful` is **not** registered in `bootstrap/app.php` |
| Import authorization | `can:create,Child` (`children.create`) on preview and confirm; inactive accounts rejected |
| Import endpoints | `POST /api/v1/imports/preview`, `POST /api/v1/imports/{token}/confirm` |

**Consequence:** a browser UI cannot be completed safely before staff authentication is decided
(P-32) and implemented. The import flow itself is ready; the *login* seam is not.

---

## 2. Blocking decisions (not UI preferences)

| # | Blocker | Why it blocks the UI |
|---|---|---|
| 1 | **Staff authentication (P-32)** — email or mobile, token or session | Browser users have no way to obtain an authorized identity |
| 2 | **Consent version/text, branch, timezone** | The UI must collect approved values; none are approved |
| 3 | **Appointment status/type vocabulary** | Non-empty unsupported values keep appointment rows ineligible |

> **Resolved since the first draft:** transient names are now supplied by staff via
> `registration_names[]` (D-056), and parent linkage is optional (D-057). The review screen can
> present an unlinked registration as importable once names are provided.

The UI can be *built* before these are fully resolved, but it cannot be *accepted* or used for real
imports. Building it now would also encode assumptions the client has not approved.

---

## 3. Options considered (no framework added)

### Option 1 — Blade view + vanilla JS calling the existing API  ✅ recommended for later
- Add one Blade page (e.g. `resources/views/imports/index.blade.php`) with Tailwind.
- Form posts `multipart/form-data` to the existing preview endpoint; render the JSON preview
  (sheets, row counts, eligible/ineligible, neutral error codes) in a table.
- Confirmation is a separate explicit POST; the UI never re-sends rows, and names must be re-entered
  (never cached) because the API does not retain them.
- **No new framework, no new backend endpoint, no schema change.**
- **Requires:** a staff session or a token. For same-origin use, enable Sanctum stateful cookie
  auth (register `EnsureFrontendRequestsAreStateful` and add the web login flow). Both are
  implementation steps after P-32, not UI architecture changes.

### Option 2 — Blade + server-side proxy controller
- A web controller calls `WorkbookPreviewService` / `WorkbookImportExecutor` directly instead of HTTP.
- Pros: no token in the browser.
- Cons: duplicates authorization/error mapping already solved in the API; creates a second entry
  path that could drift. Not preferred.

### Option 3 — Static page in `public/`
- Pros: zero build coupling.
- Cons: token must be pasted into the browser (bad secret handling), CSRF/session issues, no
  authorization integration. Rejected.

### Option 4 — Vue/React/Livewire SPA
- Would add a dependency and a new architecture. **Explicitly out of scope without approval.**

---

## 4. Proposed flow (Option 1, for approval)

1. **Login** — authorized employee authenticates (mechanism pending P-32).
2. **Upload** — `.xlsx/.xlsm`, max 10 MB; client-side check is advisory only.
3. **Linkage form** — optionally select an existing parent (linkage is optional, D-057); optionally
   confirm paper consents; enter approved consent version/text and `accepted_at`; per-row
   appointment links (existing child, branch, optional specialist). For each registration row that
   needs a code, enter the English `child_name` and `parent_name` into transient inputs (D-056);
   these are sent only as `registration_names[]`.
4. **Preview** — `POST /api/v1/imports/preview`; render:
   - sheet names and detected shapes;
   - source row numbers;
   - eligible / ineligible counts;
   - neutral error codes (`NAME_REQUIRED`, `NAME_UNCONFIRMABLE`, `IMPORT_NAME_ROW_UNKNOWN`,
     `PARENT_NOT_FOUND`, `UNSUPPORTED_FIELD`, `PAPER_CONSENT_NOT_CONFIRMED`, …);
   - unsupported fields and unmapped columns (letters only, no values);
   - workbook notices (macros detected, receipt excluded).
5. **Review** — the confirmation button stays disabled while `eligible_rows < total_rows` unless the
   backend explicitly allows partial confirmation (it currently does not).
6. **Confirm** — `POST /api/v1/imports/{token}/confirm` with the same linkage and the same
   `registration_names[]` re-entered/re-supplied; show counts only (children, appointments,
   consents) and the non-personal `import_id`.
7. **Errors** — display stable codes/messages; never render cell values or names.

### What the UI must never do
- display child or parent names returned by the server (they are never returned) or copy them into
  the preview table;
- send `child_name`/`parent_name` as top-level keys (only `registration_names[]` is accepted);
- persist entered names in `localStorage`/`sessionStorage`, URLs, analytics, or console output;
- write "reason" by bypassing the API;
- auto-retry confirmation (replay returns `404`; concurrent retry returns `409`);
- expose the stored workbook path or contents.

---

## 5. Minimal UI acceptance criteria (when approved)

- `children.create` required; inactive users rejected before the page renders.
- Preview and confirm errors surface as stable codes with Arabic/English messages.
- Confirmation is a distinct, explicit action (no auto-submit).
- No name/value ever appears in responses, the preview table, the console, or client storage.
- Replay and concurrency responses are shown as "session expired / already imported", not as success.
- Works without any new JS framework; assets built by the existing Vite setup.

---

## 6. Recommendation

1. **Do not implement the UI yet.** P-32 (staff authentication) plus the remaining consent/branch/
   timezone decisions are prerequisites for a usable, secure import screen.
2. When approved, implement **Option 1** (one Blade page + vanilla JS + Tailwind) against the
   existing API.
3. Keep the API as the single source of validation, authorization, and audit; the UI stays a thin
   client.
