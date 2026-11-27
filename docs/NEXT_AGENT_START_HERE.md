# NEXT AGENT — START HERE

**Project:** Basmat Nour ERP/CRM (بصمة نور)
**Date prepared:** 2026-11-27 (Batch 2)
**Branch:** `master`

---

## 1. Current Git HEAD

- Latest code/test commit: **`4a5ff86`** (`test: prove child code allocation under real concurrency`).
- Batch 2 commits: `0889fe5` (assignment), `1beaaa9` (assignment gate), `4a5ff86` (concurrency test).
- Batch 1 commits: `fe64cb4` (docs/tests), `37d4fc1` (children list/show), `fae4840` (case creation).
- The commit that contains this handoff file is the latest `docs:` commit on `master`.
- Verify the exact tip with:

```bash
git log --oneline -8
git status
```

Do not trust hashes in older handoff documents; always confirm with Git.

---

## 2. Completed commits

### D-056/D-057 continuation (2026-11-25)

| Commit | Message |
|---|---|
| `548597a` | `docs: record transient import names and optional parent linkage decisions` |
| `ad2571b` | `feat: allow children without a linked parent account` |
| `c01fbba` | `feat: make parent linkage optional in child registration` |
| `73465bd` | `feat: support import without a parent using transient staff names` |
| `a7a6c0c` | `style: normalize migration exception reference` |
| latest `docs:` commit | Database/ERD/roadmap/mapping/UI/handoff synchronization |

No commit was amended, rebased, reset, or force-pushed.

### Batch 1 (2026-11-26)

| Commit | Message |
|---|---|
| `fe64cb4` | `docs: sync P-13 status and assert no implicit parent` |
| `37d4fc1` | `feat: add admin children list and show endpoints` |
| `fae4840` | `feat: create unassigned cases` |

One commit per task; no schema change and no migration in this batch.

### Batch 2 (2026-11-27)

| Commit | Message |
|---|---|
| `0889fe5` | `feat: assign a specialist to an unassigned case` |
| `1beaaa9` | `feat: require an assigned specialist before clinical work` |
| `4a5ff86` | `test: prove child code allocation under real concurrency` |

One commit per task; no schema change and no migration in this batch.

---

## 3. Uncommitted changes

After the latest `docs:` commit, the working tree is **clean** (`git status` empty).

The client workbook remains **untracked and ignored**:

```text
.gitignore: /XLSM_Sheets/
XLSM_Sheets/استمارة تسجيل الموعد - v0.0.1.xlsm
```

Never add, modify, or commit it.

---

## 4. What changed in this continuation

Two client decisions were approved and implemented.

### D-056 — transient English names for code generation

- Authorized staff supply `child_name` and `parent_name` per registration row as
  **request-only** code-generation inputs.
- Import uses an explicit, validated channel:

```json
"registration_names": [
  { "row": 8, "child_name": "Noura", "parent_name": "Fahad" }
]
```

- `row` is the **registration-sheet row number**, must be distinct, and must exist;
  an unknown row returns `422 IMPORT_NAME_ROW_UNKNOWN` and deletes the session.
- Request names **override** workbook values; workbook values are the fallback.
- Names are validated by `EnglishNameNormalizer` before `nextval`, so invalid names
  (`NAME_UNCONFIRMABLE`) never consume a sequence value.
- Names are never persisted, audited, logged, returned, or stored in the session manifest.
- Confirmation re-parses the workbook and must receive `registration_names[]` again;
  omission makes dependent rows ineligible (`IMPORT_ROWS_INELIGIBLE`) and deletes the session.
- Top-level `child_name` / `parent_name` remain **prohibited**.
- D-041 is unchanged: `first2(child_name) + first2(parent_name) + nextval(child_code_sequence)`.
  No manual initials, no fallback, no P-03 change.

### D-057 — optional parent linkage

- New migration `2026_11_25_000001_make_children_parent_id_nullable.php`:
  `ALTER TABLE children ALTER COLUMN parent_id DROP NOT NULL`.
- Existing rows untouched; the FK and its `RESTRICT` delete behaviour are unchanged.
- `down()` refuses to restore `NOT NULL` while unlinked children exist.
- `RegisterChildRequest.parent_id` is `sometimes|nullable|uuid` + exists (non-deleted).
- `RegisterChildAction` resolves a parent only when supplied; otherwise stores `NULL`.
- No parent account is created implicitly; no phone-based identity (D-044).
- Linking an existing parent to one or many children is supported at the DB level only;
  there is no endpoint for it yet.
- D-050 consent rules are unchanged: all three paper consents with
  `consent_version` + `consent_text_snapshot`, `accepted_by_user_id = NULL`,
  `recorded_by_user_id = actor`.

### Batch 1 — admin reads and case creation (2026-11-26)

- `GET /api/v1/children` and `GET /api/v1/children/{child}` require
  `children.view_all` (`ChildPolicy::viewAny/view`). Admin scope only;
  `children.view_own` stays unused until parent authentication exists.
- List payload is an exact allowlist (id, child_code, age, nationality,
  neighborhood, knowledge_source_id, identity_verified, created_at); detail
  adds age_recorded_at, initial_problem, parent_id, updated_at. No names.
- Pagination: `per_page` defaults to 15, capped at 50; `meta` carries
  current_page/last_page/per_page/total.
- `POST /api/v1/cases` requires `cases.create` (`CaseFilePolicy`). The case is
  created unassigned (`specialist_id`, `assigned_at`, `assigned_by_user_id`,
  `status` = NULL) with one `created` audit row in the same transaction.
- Out of scope and untouched: assignment, status workflow, case update,
  case list/show, soft delete (T-3.13 remains unstarted).
- Docs drift fixed: Gate D status, P-13/T-3.13, PENDING, DATABASE_DESIGN,
  GATE_D_EXECUTION_PLAN. T-3.9 stays open (parallel HTTP test remains).

### Batch 2 — assignment, gate, and concurrency (2026-11-27)

- Seeder fact verified: `RolePermissionSeeder::DEFAULTS['CO_ADMIN']` already
  contains `cases.assign_specialist`. `SeedersTest` asserts CO_ADMIN has it
  (32 permissions), the other roles do not, and an explicit deny overrides it.
  Only stale prose was corrected (no seeder/test change).
- `POST /api/v1/cases/{case}/assign-specialist` (T-3.13 / D2.10) requires
  `cases.assign_specialist` (`CaseFilePolicy::assignSpecialist`). Body is only
  `specialist_id`; `assigned_at`/`assigned_by_user_id` are prohibited.
- Only the **first** assignment is allowed. The action locks the case row,
  rejects an already-assigned case with `422 CASE_ALREADY_ASSIGNED`, verifies
  the target is a non-deleted `specialists` row whose user is an active,
  non-deleted `SPECIALIST` (`422 SPECIALIST_NOT_ELIGIBLE` otherwise), then
  writes `specialist_id` + `assigned_at` + `assigned_by_user_id` and exactly one
  `case.assigned` audit row (old/new triple, no personal data) in one transaction.
  Unknown/soft-deleted cases are 404; unknown/soft-deleted specialists are 422
  `VALIDATION_ERROR`. Reassignment is not implemented (undecided, D-054).
- `CaseFile::requireAssigned()` (T-3.14 / D-024) throws `CASE_NOT_ASSIGNED`
  (422 via `ApiExceptionRenderer`) when `specialist_id` is NULL. `status` is
  never consulted. **Every future plan, goal, progress, report, and homework
  action MUST call it before touching case data** (DATABASE_DESIGN.md §6).
- T-3.9 replaced its sequential-only evidence with a real concurrency test:
  50 independent PHP processes, each on its own Postgres connection, generate
  a code and insert a child row in `basma_noor_test`; all 50 `child_code` and
  `sequence_number` values are distinct with no lost sequence updates. The
  original sequential 50-code test remains. HTTP was not used because the
  container runs PHP's built-in single-threaded server; this limitation is in
  the test docblock. Probe cleanup runs on its own connection so committed rows
  never leak into later tests.

---

## 5. Implemented functionality

### Excel import (API only)

| Layer | Component |
|---|---|
| File validation | `app/Import/Excel/WorkbookParser.php` — extension, MIME, size, ZIP/OOXML |
| OOXML reader | `app/Import/Excel/XlsxReader.php` — `PharData` + XML; no macros, no formula evaluation |
| Config | `config/import.php` — real sheet names, label maps, limits |
| Preview | `app/Import/WorkbookPreviewService.php` — eligibility, transient names, neutral errors |
| Session storage | `app/Import/ImportSessionStore.php` — private disk, TTL, lock, replay protection |
| Execution | `app/Import/WorkbookImportExecutor.php` — one transaction |
| Registration reuse | `app/Children/RegisterChildAction.php` + consent validation |
| Code generation | `app/Support/ChildCodeGenerator.php` — sequence only |

Endpoints (both require `children.create`, active user):

```text
POST /api/v1/imports/preview
POST /api/v1/imports/{token}/confirm
```

Direct registration endpoint:

```text
POST /api/v1/children    # parent_id optional (D-057)
```

Admin children reads (T-3.10 admin scope):

```text
GET /api/v1/children          # children.view_all, per_page 15..50
GET /api/v1/children/{child}  # children.view_all
```

Case creation (T-3.12 create only):

```text
POST /api/v1/cases            # cases.create; always unassigned
```

Case assignment (T-3.13 first assignment only):

```text
POST /api/v1/cases/{case}/assign-specialist   # cases.assign_specialist
```

Clinical gate (no endpoint yet; called from every future clinical action):

```php
$case->requireAssigned();   // 422 CASE_NOT_ASSIGNED when specialist_id is NULL
```

### Frontend

- Only `resources/views/welcome.blade.php` + Vite/Tailwind. **No import UI.**
- UI proposal (no code): `docs/IMPORT_UI_TECHNICAL_PROPOSAL.md`.
- Staff authentication endpoint **does not exist** (P-32), so a browser UI cannot be used yet.

### Documentation

- `docs/DECISIONS.md` — D-056/D-057 recorded.
- `docs/PENDING_REQUIREMENTS.md` — Gate D decision rows and parent-linkage notes updated.
- `docs/EXCEL_IMPORT_MAPPING.md` — §3.4 transient-names channel, §7 eligibility, §9 blockers.
- `docs/DATABASE_DESIGN.md` + `ERD.txt` — nullable `children.parent_id`, stale `full_name` rows removed.
- `docs/SECURITY_INVARIANTS_TRACEABILITY.md` — I-PRIV-3 and I-PARENT-1 added.
- `docs/PROJECT_ROADMAP.md` — Gate D status updated.
- `GATE_D_EXECUTION_PLAN.md` + `docs/PENDING_REQUIREMENTS.md` + `docs/DATABASE_DESIGN.md` — P-13 status synced to D-054; T-3.9 was still open then (closed in Batch 2).
- Batch 2: `docs/DECISIONS.md` D-054 stale seeder note corrected;
  `docs/PENDING_REQUIREMENTS.md` D-054 row synced; roadmap/handoff updated.
- `docs/CLIENT_DECISIONS_EXCEL_IMPORT.md` — decision outcome recorded; alternatives kept as history.
- `docs/IMPORT_UI_TECHNICAL_PROPOSAL.md` — blockers/flow updated.
- `docs/EXCEL_IMPORT_FINAL_AUDIT.md` — §15 continuation added.

---

## 6. Test results (verified 2026-11-27)

Environment: Docker `app` container, PostgreSQL 17, database forced to `basma_noor_test`.

| Scope | Result |
|---|---|
| Full suite | **422 passed / 2,882 assertions** |
| `tests/Feature/Children` | **38 passed / 433 assertions** (incl. the new 50-process concurrency test) |
| `tests/Feature/Cases/AssignSpecialistTest.php` | **17 passed / 104 assertions** |
| `tests/Feature/Cases/CaseAssignmentGateTest.php` | **4 passed / 15 assertions** |
| `tests/Feature/Cases/CreateCaseTest.php` | 14 passed / 113 assertions (unchanged) |
| `tests/Feature/Import` | **54 passed / 389 assertions** (unchanged) |
| `ChildRegistrationTest` | 21 passed (unlinked-child assertions unchanged) |
| Database schema suite | `MigrationsTest`, `FreshInstallTest`, `SchemaScenariosTest` all pass |
| Pint | **PASS — 222 files** |
| `TestingEnvironmentTest` | passes (`current_database() = basma_noor_test`) |

Commands:

```bash
docker compose exec -T app php artisan test
docker compose exec -T app php artisan test tests/Feature/Import
docker compose exec -T app ./vendor/bin/pint --test
docker compose exec -T app php artisan test tests/Feature/TestingEnvironmentTest.php
```

Baseline before Batch 2 was 400 passed / 2,608 assertions; Pint 213 files.
Batch 1 baseline was 377 passed / 2,440 assertions; Pint 203 files.
The development database still shows `2026_11_25_000001_make_children_parent_id_nullable` as **Pending** (never migrated in Batch 2).

---

## 7. Remaining blockers (client decisions)

| # | Decision | Blocks |
|---|---|---|
| 1 | Approved consent `version` + `text_snapshot`; paper-consent confirmation | Registration rows |
| 2 | Branch mapping for appointment rows | Appointment rows |
| 3 | Appointment status/type vocabulary (assessment only) | Status/type fields |
| 4 | Assessment timezone policy | Appointment datetime |
| 5 | Child-level duplicate identity rule (if any) | Business duplicate prevention |
| 6 | Inquiry/service type mapping | Service-type field |
| 7 | Permission to import historical records | Full execution |
| 8 | Import UI architecture + staff authentication (P-32) | Any browser UI |
| 9 | Parent account creation / email verification / login (P-01/P-29/P-32) | Parent onboarding — **not in scope now** |

Known limitation: the delivered workbook is a **blank template**, so a real-data
end-to-end import cannot be executed yet.

Also open: P-03 (code edge cases), P-04 (whether to store the parent name at all).

---

## 8. Exact recommended next action

**Batch 2 closed** T-3.13 (first assignment), T-3.14 (assignment gate), and
T-3.9 (real concurrency evidence). The next unblocked Gate D step is **D2.8b**
(administrative case update — branch only) or the start of a clinical module,
provided every such action calls `CaseFile::requireAssigned()` first.
Reassignment, case listing, and a status workflow remain out of scope until
explicitly approved (D-054 / P-05). Parent account creation/linking remains
blocked by P-01/P-29/P-32/P-04.

1. Obtain the consent version/text, branch mapping, appointment vocabulary, and timezone
   policy from the client.
2. Add tests for the 12-point privacy/authorization matrix if any point is still only
   indirectly covered (see `SECURITY_INVARIANTS_TRACEABILITY.md`).
3. When a **filled** workbook is supplied, run a real-data import in a safe environment and
   add a value-free structural fixture test (never commit real data).
4. Decide whether an import UI is required; if yes, resolve P-32 first and follow
   `docs/IMPORT_UI_TECHNICAL_PROPOSAL.md`.

Do **not**:
- build parent account creation, email verification, invitations, login, or notifications;
- change the child-code format, consent rules, D-044, D-050, or unrelated roles/permissions;
- implement reassignment, case update/listing, or a status workflow without explicit approval (D-054 / P-05);
- add a clinical action that skips `$case->requireAssigned()` (D-024);
- edit historical migrations.
