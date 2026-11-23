# NEXT AGENT — START HERE

**Project:** Basmat Nour ERP/CRM (بصمة نور)
**Date prepared:** 2026-11-24
**Branch:** `master`

---

## 1. Current Git HEAD

- Last verified code/test commit: **`167c4a9`** (`test: strengthen workbook parser edge-case coverage`).
- The commit that contains this handoff file is the latest `docs:` commit on `master`.
- Verify the exact tip with:

```bash
git log --oneline -8
git status
```

Do not trust hashes in older handoff documents; always confirm with Git.

---

## 2. Completed commits (this continuation)

| Commit | Message |
|---|---|
| `14d766e` | `feat: align Excel import with actual client workbook` |
| `274f747` | `docs: complete Excel import mapping and compatibility` |
| `ff0a4a3` | `test: verify preview of the delivered client workbook` |
| `393cf7b` | `docs: add Excel import final audit` |
| `167c4a9` | `test: strengthen workbook parser edge-case coverage` |
| latest `docs:` commit | Client decision document, UI proposal, mapping/audit/handoff updates |

No commit was amended, rebased, reset, or force-pushed.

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

## 4. Implemented functionality

### Excel import (API only)

| Layer | Component |
|---|---|
| File validation | `app/Import/Excel/WorkbookParser.php` — extension, MIME, size, ZIP/OOXML |
| OOXML reader | `app/Import/Excel/XlsxReader.php` — `PharData` + XML; no macros, no formula evaluation |
| Config | `config/import.php` — real sheet names, label maps, limits |
| Preview | `app/Import/WorkbookPreviewService.php` — eligibility + neutral errors |
| Session storage | `app/Import/ImportSessionStore.php` — private disk, TTL, lock, replay protection |
| Execution | `app/Import/WorkbookImportExecutor.php` — one transaction |
| Registration reuse | `app/Children/RegisterChildAction.php` + consent validation |
| Code generation | `app/Support/ChildCodeGenerator.php` — sequence only |

Endpoints (both require `children.create`, active user):

```text
POST /api/v1/imports/preview
POST /api/v1/imports/{token}/confirm
```

### Frontend

- Only `resources/views/welcome.blade.php` + Vite/Tailwind. **No import UI.**
- UI proposal (no code): `docs/IMPORT_UI_TECHNICAL_PROPOSAL.md`.
- Staff authentication endpoint **does not exist** (P-32), so a browser UI cannot be used yet.

### Documentation produced

- `docs/EXCEL_IMPORT_MAPPING.md` — real workbook mapping, compatibility, eligibility.
- `docs/EXCEL_IMPORT_FINAL_AUDIT.md` — implementation/security/test audit + §14 continuation.
- `docs/CLIENT_DECISIONS_EXCEL_IMPORT.md` — **client decision required** (parent name).
- `docs/IMPORT_UI_TECHNICAL_PROPOSAL.md` — UI options; no selection.

---

## 5. Test results (verified 2026-11-24)

Environment: Docker `app` container, PostgreSQL 17, database forced to `basma_noor_test`.

| Scope | Result |
|---|---|
| `tests/Feature/Import` | **47 passed / 332 assertions** |
| `WorkbookParserTest` | 24 passed / 104 assertions |
| `WorkbookPreviewTest` | 9 passed / 104 assertions |
| `WorkbookImportTest` | 6 passed / 75 assertions |
| `WorkbookImportSecurityTest` | 8 passed / 49 assertions |
| Full suite | **367 passed / 2,372 assertions** |
| Pint | **PASS — 202 files** |
| `TestingEnvironmentTest` | 1 passed / 2 assertions (`current_database() = basma_noor_test`) |

Commands:

```bash
docker compose exec -T app php artisan test tests/Feature/Import
docker compose exec -T app php artisan test
docker compose exec -T app ./vendor/bin/pint --test
docker compose exec -T app php artisan test tests/Feature/TestingEnvironmentTest.php
```

The previously reported `277 failures / 352 tests` remains **not reproducible**; no recorded command
or environment proves its cause. The suite is green from the committed tree.

---

## 6. Remaining technical tasks (safe, no client decision needed)

1. Keep parser coverage current; no known uncovered parser behaviour remains after this pass.
2. If the client supplies a **filled** workbook, re-run the real-workbook preview test and add a
   value-free structural fixture test (never commit real data).
3. Optional: add a test asserting the confirm request rejects `parent_name`/`child_name`
   (currently covered indirectly); confirm before duplicating coverage.
4. UI implementation only after approval — see `docs/IMPORT_UI_TECHNICAL_PROPOSAL.md`.

Do **not** start unrelated Gate D tasks.

---

## 7. Pending client decisions (blocking)

| # | Decision | Blocks |
|---|---|---|
| 1 | **Parent-name source** (A–G in `docs/CLIENT_DECISIONS_EXCEL_IMPORT.md`) | Every registration row |
| 2 | **Parent linkage** per row (existing `parent_id`) | Every registration row |
| 3 | Approved consent `version` + `text_snapshot`; paper-consent confirmation | Every registration row |
| 4 | Branch mapping for appointment rows | Appointment rows |
| 5 | Appointment status/type vocabulary (assessment only) | Status/type fields |
| 6 | Assessment timezone policy | Appointment datetime |
| 7 | Child-level duplicate identity rule (if any) | Business duplicate prevention |
| 8 | Inquiry/service type and registration path mapping | Those fields |
| 9 | Permission to import historical records | Full execution |

Also open: P-01 (parent login), P-03 (code edge cases), P-04 (parent-name storage), P-29, P-32
(staff auth), and the import UI architecture.

---

## 8. Exact recommended next action

**Do not code the parent-name solution.** Wait for the client to answer
`docs/CLIENT_DECISIONS_EXCEL_IMPORT.md` §7, then:

1. Record the chosen alternative in `docs/DECISIONS.md` as a new ADR (with the client's own wording).
2. Implement only that alternative, with privacy regression tests:
   - no name in DB/audit/log/response;
   - code format unchanged (`^[A-Z]{4}[0-9]+$`);
   - ineligible rows remain blocked.
3. Re-run: import tests → full suite → Pint → `TestingEnvironmentTest`.
4. Confirm `git status` shows no schema/migration changes and the workbook is untouched.
5. Update `docs/EXCEL_IMPORT_MAPPING.md`, `docs/EXCEL_IMPORT_FINAL_AUDIT.md`, this file, and commit
   as one logical task.

Until then, the only safe work is documentation, tests, and parser/security verification that does
not touch schema, parent/child relationships, code generation, privacy rules, or consent behaviour.
