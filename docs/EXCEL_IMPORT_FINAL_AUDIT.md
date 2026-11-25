# Excel Import — Final Audit (Gate D, D2.12–D2.17)

Date: 2026-11-23
Auditor: continuation agent
Scope: verify and finish the existing Excel workbook import without changing approved
business decisions, database schema, migrations, or privacy rules.

---

## 1. Actual repository starting state

| Item | Finding |
|---|---|
| Branch | `master` |
| HEAD at audit start | `9127fb1 Gate D: D2.17 documentation and final traceability` |
| Commits present | D2.1–D2.17, including `c9c39e0` (D2.15), `dd0660e` (D2.16), `9127fb1` (D2.17) |
| Uncommitted changes | `.gitignore`, `app/Import/Excel/WorkbookParser.php`, `app/Import/WorkbookPreviewService.php`, `config/import.php`, `tests/Feature/Import/WorkbookParserTest.php` |
| Untracked | `XLSM_Sheets/` (actual client workbook) |
| Generated reports | D2.15–D2.17 commits existed and their tests passed |

The reported hashes `c9c39e0`, `dd0660e`, and `9127fb1` are real in this repository.
The earlier checkpoint that placed HEAD at `276ca9e` was stale.

The uncommitted changes were genuine real-workbook alignment work, not abandoned edits.
They were reviewed, tested, preserved, and committed as `14d766e` (see §11).

---

## 2. Actual client workbook

Path:

`XLSM_Sheets/استمارة تسجيل الموعد - v0.0.1.xlsm`

| Property | Finding |
|---|---|
| Size | 206,746 bytes |
| Type | Macro-enabled OOXML (`.xlsm`) |
| Macros | Present; never loaded or executed |
| Sheets | `التسجيل_المبدأي`, `حجز_ومتابعة_المواعيد`, `إيصال_الموعد` |
| Registration shape | Vertical label/value form; first data row is row 8; 17 mapped labels |
| Appointment shape | Table; header row 7; 19 mapped columns |
| Appointment data rows | **0** in the delivered template |
| Receipt | Print template; detected and excluded |
| Formula cells | Registration: 2 (one without cached value, `F4`); Appointments: 6 (all cached) |
| Delivered content | Near-blank template: registration row 8 contains only the child-code formula |
| Git status | Untracked and ignored via `/XLSM_Sheets/` to prevent committing client data |

**Important:** because the delivered workbook is blank, end-to-end creation is verified with
synthetic fixtures; the real workbook verifies structure, macros safety, header discovery,
receipt exclusion, and ineligibility reporting.

---

## 3. Implementation architecture

| Layer | Component | Responsibility |
|---|---|---|
| File validation | `WorkbookParser` | Extension, MIME, size, ZIP/OOXML structure, sheet discovery, header detection |
| OOXML reader | `XlsxReader` | Read-only ZIP/XML parsing via `PharData` + SimpleXML/DOM; no `ext-zip`, no `PhpSpreadsheet` |
| Configuration | `config/import.php` | Sheet names, label maps, limits, private disk, preview TTL |
| Preview | `WorkbookPreviewService` | Parse, validate, build neutral preview, produce in-memory eligible records |
| Session store | `ImportSessionStore` | Private token directory, manifest, TTL, flock, ownership, cleanup |
| Preview API | `PreviewWorkbookImportController` | Upload → private storage → preview response |
| Confirmation API | `ConfirmWorkbookImportController` | Explicit confirmation → re-parse under lock → transactional execute |
| Execution | `WorkbookImportExecutor` | One DB transaction for all registrations and assessment appointments |
| Registration reuse | `RegisterChildAction` + `ConsentInputValidator` | Existing child workflow and consent rules |
| Error envelope | `ApiExceptionRenderer` | Maps import/parse/domain exceptions to neutral API errors |
| Authorization | `can:create,Child` | Existing `children.create` permission; no new permission added |

No database staging table, no new domain entity, no schema change, and no migration was added.

### API endpoints

| Method | Path | Success | Key failure codes |
|---|---|---|---|
| `POST` | `/api/v1/imports/preview` | `200` preview with token, eligibility, neutral errors | `UNSUPPORTED_FILE_TYPE`, `HEADER_NOT_FOUND`, `FILE_TOO_LARGE`, `IMPORT_STORAGE_FAILED` |
| `POST` | `/api/v1/imports/{token}/confirm` | `201` counts only + non-personal `import_id` | `IMPORT_ROWS_INELIGIBLE`, `IMPORT_SESSION_NOT_FOUND`, `IMPORT_SESSION_EXPIRED`, `IMPORT_SESSION_BUSY`, `IMPORT_SESSION_CONFLICT` |

Both endpoints require an authenticated, active user with `children.create`.

---

## 4. Workbook mapping summary

Full detail: `docs/EXCEL_IMPORT_MAPPING.md`.

### Supported

- Registration: `child_name` (transient code derivation only), `age`, `nationality`,
  `neighborhood`, `initial_problem`.
- Appointment: `appointment_date`, `appointment_time` (combined into one timestamp),
  with explicit existing `child_id` and `branch_id` linkage.
- Knowledge source by exact active lookup name.
- Identity-verified boolean, when explicitly supplied.

### Excluded or blocked

- Workbook child code (`BN-...`): never used; system sequence only.
- Identity/document number, guardian phone, mother phone, registrar name, department,
  priority, status vocabulary, report PDF, generic notes.
- Inquiry/service type and registration path: no approved column; non-empty values block the row.
- Appointment type/status/priority/department/notes: unsupported; non-empty values block the row.
- Treatment-session appointments: never imported.
- Receipt sheet: never imported.
- Parent creation or phone-based matching: forbidden.
- Digital consent acceptance: forbidden (D-050).

### Real-workbook status update (2026-11-25)

The delivered registration form has **no parent-name field**. This was resolved by client
decision **D-056**: authorized staff supply the transient English `child_name`/`parent_name`
per registration row through the explicit `registration_names[]` channel. Names are used only
for code generation, are never persisted/audited/logged/returned or retained in the session
manifest, and must be re-supplied at confirmation. **D-057** additionally makes parent linkage
optional (`parent_id = NULL` allowed). Neither decision changes D-041 (code format), D-044
(no phone identity), or D-050 (paper consents).

Registration rows are therefore no longer blocked on the name source or parent linkage. Other
blockers (consent text/version, branch mapping, status/type vocabulary, timezone) remain.

---

## 5. UI status

No import UI exists. The repository contains only:

- `resources/views/welcome.blade.php`
- Vite/Tailwind asset scaffolding
- an API-only Laravel application

No Vue/React/Livewire application exists in the repository. Per the handoff instruction not
to introduce a frontend architecture arbitrarily, no UI was added. The import is usable via
the documented authenticated JSON API. A UI requires a separate architecture decision.

---

## 6. Security and privacy verification

| Invariant | Evidence |
|---|---|
| Child/parent names never persisted | No name columns; `ChildNamePrivacyTest`; import tests assert DB/audit/response contain no names |
| Names never returned in preview | Preview rows carry field keys and neutral messages only |
| Names never audited | Import audit stores counts + `import_id` only; `AuditLogger` redacts names |
| No raw workbook/staging table | Private disk only; manifest stores token/user/extension/timestamps/status/counts/import_id |
| Private storage | `imports` disk outside `public/`, `serve => false`; no public URL |
| Cleanup | Deleted on success, failure, expiry; parse failure test asserts empty disk |
| Confirmation lock | Non-blocking `flock` on manifest; concurrent execution returns `409` |
| Replay protection | Session deleted after success; repeat confirmation returns `404` and creates nothing |
| Ownership isolation | Another user receives `404`, cannot confirm or delete the owner's session |
| Atomic rollback | One DB transaction; failure leaves no child, consent, appointment, or audit row |
| Sequence integrity | PostgreSQL `nextval` only; Excel codes ignored |
| Macro safety | `.xlsm` detected; VBA never loaded or executed |
| Formula safety | Cached values only; no evaluation; missing cache reported by cell reference |
| Permissions | Existing `children.create` gates preview and confirmation; inactive accounts rejected |
| Database isolation | `phpunit.xml` forces `basma_noor_test`; `TestingEnvironmentTest` asserts the current DB is `basma_noor_test` |

No schema change, migration change, new role/permission, invented consent text, automatic
parent creation, or unsupported clinical import was introduced.

---

## 7. Test results (exact, current tree)

Environment: Docker `app` container, PHP/Laravel test runner, PostgreSQL 17.
Database: `basma_noor_test` (forced by `phpunit.xml` and asserted by a test).

| Test file | Result |
|---|---|
| `tests/Feature/Children/ChildRegistrationTest.php` | 20 passed (140 assertions) |
| `tests/Feature/Privacy/ChildNamePrivacyTest.php` | 7 passed (83 assertions) |
| `tests/Feature/Import/WorkbookParserTest.php` | 17 passed (81 assertions) |
| `tests/Feature/Import/WorkbookPreviewTest.php` | 9 passed (104 assertions) |
| `tests/Feature/Import/WorkbookImportTest.php` | 6 passed (75 assertions) |
| `tests/Feature/Import/WorkbookImportSecurityTest.php` | 8 passed (49 assertions) |
| **Import directory total** | **40 passed (309 assertions)** |
| **Full suite** | **360 passed (2,349 assertions), 182.15s, 0 failures** |

Commands used:

```bash
docker compose exec -T app php artisan test tests/Feature/Import
docker compose exec -T app php artisan test
```

### Previous failure report

The reported `277 failures / 352 tests` was **not reproducible**. The full suite passes from
the committed tree. The exact prior command and environment are not recorded, so the root
cause cannot be proven; the most likely causes are a non-testing environment/database
selection or a stale container/database state. Both the database selection and the full
suite were re-verified in this audit.

---

## 8. Pint

```bash
docker compose exec -T app ./vendor/bin/pint --test
```

Result: **PASS — 202 files**.

---

## 9. Database isolation evidence

- `phpunit.xml` forces `DB_CONNECTION=pgsql`, `DB_DATABASE=basma_noor_test`, `DB_URL=""`.
- `tests/Feature/TestingEnvironmentTest.php`:
  - asserts configured database is `basma_noor_test`;
  - asserts `current_database()` is `basma_noor_test`.
- Result: 1 passed (2 assertions).
- No command was run against the development database `basma_noor`.

---

## 10. Documentation

Updated:

- `docs/EXCEL_IMPORT_MAPPING.md` — replaced the obsolete "workbook absent" status with
  the inspected real structure, actual labels, supported/excluded fields, compatibility
  matrix, eligibility rules, and the parent-name blocker.
- `docs/PROJECT_ROADMAP.md` — Gate D note now records that the workbook was received and
  inspected.
- `docs/SECURITY_INVARIANTS_TRACEABILITY.md` — corrected test-class references and the
  replay/macro wording.
- This audit report.

No roadmap item was marked complete without evidence. D2.12–D2.17 remain `[x]` based on the
existing implementation and the verification above.

---

## 11. Commits created in this continuation

| Commit | Message | Content |
|---|---|---|
| `14d766e` | `feat: align Excel import with actual client workbook` | Real-label maps, vertical-form parsing, preview field classifications, real-workbook parser regression test, `.gitignore` protection for `XLSM_Sheets/` |
| `274f747` | `docs: complete Excel import mapping and compatibility` | Rewritten mapping/compatibility documentation and roadmap note |
| `ff0a4a3` | `test: verify preview of the delivered client workbook` | API-level real-workbook preview regression test |
| *(this commit)* | `docs: add Excel import final audit` | Audit report and traceability corrections |

No commit was amended, rebased, reset, or rewritten. The client workbook was not committed.

---

## 12. Remaining blockers and known limitations

1. ~~**Parent name missing from the delivered registration form**~~ — resolved by **D-056**
   (transient staff-supplied names via `registration_names[]`).
2. ~~**Parent linkage per row**~~ — resolved by **D-057** (linkage optional; `parent_id = NULL`
   allowed; existing-parent resolution still validated when supplied).
3. **Consent evidence** — center-approved version/text and paper-consent confirmation must be
   supplied; no text is invented.
4. **Branch mapping** — appointment rows require an explicit existing branch.
5. **Appointment status/type vocabulary** — no approved values; non-empty workbook values block rows.
6. **Timezone policy** — assessment appointment timezone is undecided.
7. **Child duplicate identity** — no approved child-level identity key; only code/sequence/consent
   uniqueness and session idempotency are enforced.
8. **Inquiry/service type and registration path** — unsupported until a decision is made.
9. **Delivered workbook is a blank template** — no real-data end-to-end run is possible with it.
10. **Import UI** — absent by design; requires a frontend architecture decision.
11. **Parent onboarding/authentication (P-01/P-29/P-32) and P-04 parent-name storage** remain open.

---

## 13. Recommended next atomic tasks

1. ~~Obtain client decisions for the parent-name source and parent linkage~~ — done in
   **D-056/D-057**; implementation and tests are in `WorkbookPreviewService`,
   `RegisterChildAction`, and the import/database suites.
2. Obtain approved consent version/text and branch/status/timezone policies.
3. Run a real-data import in a safe environment once a filled workbook and decisions exist.
4. Decide whether an import UI is required; if yes, choose the frontend architecture first.

---

## 14. Continuation (2026-11-24) — decision document and safe verification only

This section records work done after the audit above. No schema, migration, parent/child
relationship, child-code rule, privacy rule, consent behaviour, or client data was changed.

### 14.1 Added

| Item | Content |
|---|---|
| `docs/CLIENT_DECISIONS_EXCEL_IMPORT.md` | Client-facing decision document. Explains why a parent name is required, separates the two decisions (parent linkage vs parent-name source), and lists alternatives A–G with privacy / existing-record / workflow impact. **No alternative selected.** |
| `docs/IMPORT_UI_TECHNICAL_PROPOSAL.md` | UI proposal using only Blade + Vite/Tailwind + vanilla JS against the existing API. Records that staff authentication (P-32) does not exist, so no UI can be used yet. No UI code added. |
| Parser tests | 7 new regression tests (24 total in `WorkbookParserTest`). |

### 14.2 New parser coverage (safe, no behaviour change)

- Extended Arabic-Indic (Persian) digits and the Arabic decimal separator (`۱٫۵` → `1.5`).
- The workbook-declared 1904 date system (`45000.5` → `2027-03-16 12:00:00`).
- Row / column / cell limits raise `WORKBOOK_TOO_LARGE` with neutral sheet/limit details.
- A duplicated header label maps only its first column; the duplicate is reported as unmapped.
- A vertical registration form with merged value cells and vertically merged label cells.

`WorkbookParserTest`: **24 passed / 104 assertions**.

### 14.3 Why no business change was made

The parent-name source changes child-code generation and parent identity. Those are client
decisions (P-03 / P-04 / P-01). Recorded in `CLIENT_DECISIONS_EXCEL_IMPORT.md`; nothing was
implemented or assumed.

### 14.4 Commit

| Commit | Message |
|---|---|
| `167c4a9` | `test: strengthen workbook parser edge-case coverage` |

Remaining blockers are unchanged from §12, with parent linkage and parent-name source still the
first two.

---

## 15. Continuation (2026-11-25) — D-056/D-057 implementation

The client approved both decisions, so the previously safe-only stance was replaced with an
implemented, tested change.

### 15.1 Schema

- New forward-only migration `2026_11_25_000001_make_children_parent_id_nullable.php`:
  `ALTER TABLE children ALTER COLUMN parent_id DROP NOT NULL`.
- The `children.parent_id` FK and its `RESTRICT` delete behaviour are unchanged.
- `down()` refuses to restore `NOT NULL` while unlinked children exist.
- Existing rows are untouched; no historical migration was edited.

### 15.2 Registration

- `RegisterChildRequest.parent_id` is `sometimes|nullable|uuid` + exists (non-deleted).
- `RegisterChildAction` resolves the parent only when supplied; otherwise stores `NULL`.
- No parent account is ever created implicitly.
- D-041 code generation, consent rules (D-050), and audit redaction are unchanged.

### 15.3 Import

- Preview and confirm accept `registration_names: [{row, child_name, parent_name}]`;
  the `registration_names.*` shape allows exactly those three keys.
- `row` must be a distinct integer that exists in the registration sheet; otherwise
  `422 IMPORT_NAME_ROW_UNKNOWN` and the session is deleted.
- Supplied names override workbook values; workbook values are the fallback.
- Names are normalized/validated before `nextval`; invalid names mark the row
  `NAME_UNCONFIRMABLE` without consuming a sequence value.
- `PARENT_LINKAGE_REQUIRED` was removed; a missing `parent_id` is no longer an error.
- Names are never written to the session manifest and must be re-supplied at confirm.
- Top-level `child_name`/`parent_name` remain prohibited.

### 15.4 Tests added/updated

| Area | Coverage |
|---|---|
| Database | migration count/last-migration, unlinked child, linked-parent hard delete still `RESTRICT` |
| Direct registration | unlinked child, omitted `parent_id`, declined-parent errors unchanged |
| Preview | unlinked import with transient names, unknown name row, no sequence consumption on invalid names |
| Execution | unlinked import, override precedence, re-supply requirement |
| Privacy | `PrivacyScanner` checks DB, audit, logs, session manifest, and cleanup for transient names |
| Schema scenarios | 16b unlinked child, 16c FK `RESTRICT` preserved |

### 15.5 Residual blockers

Unchanged: approved consent version/text, branch mapping, appointment status/type vocabulary,
timezone policy, child-level duplicate identity, inquiry/service-type mapping, permission to
import historical records, and the import UI (with staff authentication still absent).
