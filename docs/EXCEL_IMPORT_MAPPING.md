# Excel Workbook → Domain Mapping (Gate D, D2.12)

Status: **design complete, workbook inspection still required**
Last updated: D2.12 (Gate D batch)

---

## 1. Source workbook status

The client workbook (`.xlsx`/`.xlsm`) is **not present in this repository or workspace**.
No spreadsheet files exist under the project tree, and neither handoff document embeds
the workbook. The three sheet names below are the only confirmed structural facts:

| Sheet | Confirmed purpose | Record shape |
|---|---|---|
| `التسجيل_المبدأي` | Preliminary registration form | Single record |
| `حجز_ومتابعة_المواعيد` | Appointment and case follow-up table | Multiple records (rows) |
| `إيصال_الموعد` | Appointment receipt / print template | Printable receipt — **never domain data** |

Still requiring inspection before fixed coordinates can be committed:

- exact header labels and their spelling;
- header row index and data start row per sheet;
- merged-cell ranges (especially in `التسجيل_المبدأي` and `إيصال_الموعد`);
- dropdown / data-validation values;
- formula cells and their cached results;
- Arabic vs English digits in each column;
- date/time serial formats and display formats;
- which columns are formatted but empty;
- whether rows contain multiple children or multiple families.

The parser and importer are therefore **header/config-driven**, not coordinate-hard-coded.
The configuration seam is documented in §5.

---

## 2. Category definitions

| Category | Meaning |
|---|---|
| **A — Directly supported** | Maps to an existing column with no business-rule change. |
| **B — Requires transformation** | Maps to an existing column after normalization/parsing (digits, dates, lookup resolution). |
| **C — Requires existing parent matching** | Needs an existing `parents.id`; phone alone is **not** an identity key (D-044). |
| **D — Not represented in the current domain** | No approved column/entity. Must not be forced into an unrelated column. |
| **E — Requires client approval** | Mapping exists or could exist, but the value policy/legal wording/branch rules are not approved. |

A field can carry more than one category (for example, an appointment date is `B`, but its
branch/status policy is `E`).

---

## 3. Field-by-field mapping

### 3.1 `التسجيل_المبدأي` — preliminary registration (single record)

| Workbook field | Target table.column | Model / relationship | Existing workflow | Cat. | Import status | Notes |
|---|---|---|---|---|---|---|
| Child name | **none** (request-only) | `Child` has no name column | `RegisterChildAction` → `ChildCodeGenerator` | B | Transient only | Used only to derive the four-letter prefix. Never stored, audited, logged, previewed, or returned (DATABASE_DESIGN §9.4). |
| Child code (e.g. `BN-001`) | `children.child_code` is system-generated | `Child` | `ChildCodeGenerator` | E | **Excluded as input** | Excel codes are never trusted or reused. The system allocates `AAAA + nextval(child_code_sequence)`. |
| Identity / document number | **none** | — | `children.identity_verified` (boolean only) | D/E | Excluded | No document number column exists by design. Only staff confirmation `identity_verified` is supported, and only as a boolean. |
| Age | `children.age` | `Child` | `RegisterChildAction` | B | Supported | Integer 0–120. Derived from age or date of birth if the workbook supplies DOB. |
| Date of birth (if present) | `children.age` + `children.age_recorded_at` | `Child` | `RegisterChildAction` | B/E | Requires decision | Schema stores age at a recorded date, not DOB (D-046). Conversion rule must be confirmed. |
| Age recorded at | `children.age_recorded_at` | `Child` | `RegisterChildAction` | B | Supported | Defaults to the import date when absent. |
| Nationality | `children.nationality` | `Child` | `RegisterChildAction` | A/B | Supported | Trim/normalize whitespace and digits; no invented nationality catalogue. |
| City / district / neighborhood | `children.neighborhood` | `Child` | `RegisterChildAction` | B/E | Partially supported | Only one free-text `neighborhood` column exists. Whether the workbook column means city or district requires confirmation; do not concatenate silently. |
| Initial problem / intake notes | `children.initial_problem` | `Child` | `RegisterChildAction` | B | Supported | Required text. If the workbook splits notes across columns, concatenation policy requires approval. |
| Knowledge source / registration path | `children.knowledge_source_id` | `Child::knowledgeSource()` | Lookup by `knowledge_sources.name` | B/E | Partially supported | Import only when the workbook value matches an **active** lookup. No lookup auto-creation. Unmatched values are reported. |
| Identity verified | `children.identity_verified` | `Child` | `RegisterChildAction` | A/E | Requires decision | Boolean only. The workbook must not imply verification that staff did not perform. |
| Father / guardian phone | `users.mobile` via `parents.user_id` | `ParentProfile::user()` | — | C/E | **Blocked for auto-import** | Phone is not an identity key (D-044). No parent account may be created from a phone. Requires explicit staff-selected `parent_id`. |
| Mother phone | **none** | — | — | D | Excluded | No column and no approved second-contact model. |
| Parent name | **none** (request-only) | — | `ChildCodeGenerator` | E | Transient only | Needed for the parent initials. P-04 still governs whether a parent name may ever be stored (`users.name`). |
| Branch preference | no child column; `cases.branch_id` / `appointments.branch_id` | `CaseFile`, `Appointment` | Case/appointment creation | E | Requires decision | A child has no branch column. Branch must be resolved per case/appointment, not per child. |
| Consent fields | `child_consents` | `Child::consents()` | `RegisterChildAction` | E | **Requires approved input** | Paper consents are mandatory for registration. The workbook must not invent consent versions/texts. Staff must supply the approved version + text snapshot and confirm paper consent. If absent, the row is ineligible. |
| Registered-by / staff name | `audit_logs.user_id` | `AuditLog` | `AuditLogger` | C/E | Requires mapping | The actor is the authenticated staff user. No user is auto-created from a name in the workbook. |

### 3.2 `حجز_ومتابعة_المواعيد` — appointment / follow-up table (multiple rows)

| Workbook field | Target table.column | Model / relationship | Existing workflow | Cat. | Import status | Notes |
|---|---|---|---|---|---|---|
| Child reference (name/code) | existing `children.id` | `Appointment::child()` | Child lookup | C/E | Requires matching | Names cannot be used to search persisted data (not stored). A prior import/mapping or explicit child ID is required. |
| Guardian phone | see §3.1 | — | — | C/E | Blocked | No phone-based matching. |
| Appointment date | `appointments.appointment_date` | `Appointment` | Assessment appointment creation | B/E | Partially supported | Convert Excel serial/date safely; combine with time. Timezone policy needs approval. |
| Appointment time | `appointments.appointment_date` (time component) | `Appointment` | Assessment appointment creation | B/E | Partially supported | Same column as date. No separate time column. |
| Branch | `appointments.branch_id` | `Appointment::branch()` | Assessment appointment creation | C/E | Requires mapping | Branch is NOT NULL. Workbook branch labels must map to an existing branch; no auto-creation. |
| Department / specialty | **none** (D-16 removed `specialty`; `specialists` has no specialty) | — | — | D | Excluded | Cannot be stored as a specialist or department filter. |
| Specialist | `appointments.specialist_id` (nullable) | `Appointment::specialist()` | — | C/E | Requires mapping | Only if a real existing specialist is explicitly matched. No inference from department. |
| Assessment vs treatment session | `appointments` supports **assessment appointments only** | — | Assessment appointment creation | D | **Excluded** | Treatment sessions are represented by `reports`, not appointments. Never create treatment appointments from this sheet. |
| Case / follow-up status | `appointments.status` (nullable, 20 chars) / `cases.status` (nullable, 30 chars) | `Appointment`, `CaseFile` | — | E | Requires decision | No approved status vocabulary exists. Do not guess values. |
| Priority | **none** | — | — | D/E | Excluded | No priority column on child, case, or appointment. |
| Workflow status | **none** on `children` | — | — | E | Excluded | The current schema has no child workflow status. `cases.status`/`appointments.status` values are undecided. |
| Follow-up notes | `reports`? `initial_assessments.notes`? `children.initial_problem`? | — | — | D/E | Excluded | There is no generic case-note table. Mapping a follow-up note into a clinical table requires approval. |
| Session/report PDF | `reports.file_path` etc. | `Report` | Report upload pipeline | D/E | Excluded | PDF existence does not equal a valid report (requires case, specialist, session date, checksum, PDF validation). Must use the report workflow, not the workbook importer. |
| Registered-by / scheduler | `appointments.scheduled_by_user_id` | `Appointment::scheduledBy()` | — | C/E | Requires mapping | Must be an existing active user; no creation from a workbook name. |

### 3.3 `إيصال_الموعد` — receipt

| Field(s) | Mapping | Cat. | Import status |
|---|---|---|---|
| Entire sheet | none | D | **Excluded** |

The receipt is a print template. It is detected (to prove the workbook is the expected one)
but is never parsed into domain rows, never stored, and never turned into an appointment.
Only the assessment appointment record behind a receipt may be imported, and only through
the appointment path in §3.2.

---

## 4. Mandatory handling summary

| Required field | Handling |
|---|---|
| **Child name** | Request-only; transient code derivation. Never persisted/audited/logged/previewed/returned. |
| **Child code** | Ignored as input. Generated by `ChildCodeGenerator` only. Excel `BN-001` is never reused. |
| **Identity/document number** | Not stored. Only the `identity_verified` boolean is supported. |
| **Age** | Imported as integer + `age_recorded_at`; DOB conversion requires approval. |
| **Nationality** | Direct field, normalized. |
| **Father/guardian phone** | Never an identity key; requires an existing parent selected by staff. |
| **Mother phone** | No column; excluded. |
| **City/district** | Only `children.neighborhood`; exact mapping requires approval. |
| **Inquiry/service type** | No approved column; excluded unless mapped to `initial_problem` by decision. |
| **Registration path** | `knowledge_source_id` by exact active lookup name; no auto-creation. |
| **Assessment/session type** | Assessment appointments only; treatment sessions excluded. |
| **Department/specialty** | No column; excluded. |
| **Appointment date/time** | `appointments.appointment_date`; branch and timezone policy required. |
| **Priority** | No column; excluded. |
| **Workflow status** | No approved vocabulary; excluded. |
| **Intake notes** | `children.initial_problem` when it is the registration complaint; otherwise requires decision. |
| **Registered-by** | Authenticated actor + audit; no auto-created users. |
| **PDF reports/attachments** | Excluded from the importer; use the report PDF workflow. |

---

## 5. Parser configuration seam (used by D2.13+)

Until the real workbook is available, the importer reads a configuration array:

```php
'sheets' => [
    'registration' => [
        'name' => 'التسجيل_المبدأي',
        'shape' => 'single',
        'header_row' => null,       // discover by known labels
        'field_map' => [ /* normalized header => domain key */ ],
        'required' => ['age', 'nationality', 'neighborhood', 'initial_problem'],
    ],
    'appointments' => [
        'name' => 'حجز_ومتابعة_المواعيد',
        'shape' => 'table',
        'header_row' => 1,          // overridden after inspection
        'field_map' => [ /* ... */ ],
    ],
    'receipt' => [
        'name' => 'إيصال_الموعد',
        'shape' => 'receipt',
        'importable' => false,
    ],
],
```

The header row is never assumed to be row 1. The parser scans a bounded number of rows,
matches normalized known labels, and reports `HEADER_NOT_FOUND` without printing cell values.

---

## 6. Import eligibility rules (binding for D2.14/D2.15)

A row is **eligible** only when all of the following are true:

1. A sheet/row maps to one supported registration or assessment-appointment record.
2. An **existing** `parents.id` is explicitly supplied for that row (no phone matching,
   no parent creation).
3. The three required paper consents are supplied with center-approved
   `consent_version` + `consent_text_snapshot` and a non-future `accepted_at`
   (no invented text; no digital acceptance).
4. Parsed age/nationality/neighborhood/initial_problem pass existing validation.
5. For appointments: an existing child, existing branch, valid datetime, assessment-only,
   and an approved status value (or null if import policy allows null).
6. No duplicate import submission for the same confirmed import session.

Rows failing any condition are reported as **ineligible** with neutral references such as:

```text
Sheet: التسجيل_المبدأي, Row: 8, Field: nationality, Error: Unsupported value
```

No submitted value is included when it may contain personal data.

### Known duplicate-registration limitation

There is **no approved child-level identity key** (no document number and no name column).
Duplicate protection is therefore limited to:

- unique `children.child_code`;
- unique global `sequence_number`;
- unique `(child_id, consent_type_id)` per consent;
- import-session idempotency (one execution per confirmed session).

A business-level "same child" rule requires a client decision and is **not invented here**.

---

## 7. Explicit exclusions

The importer must not:

- create parent accounts or infer a parent from a phone number;
- store raw workbook rows, names, or receipt contents in any table/JSON/queue;
- execute macros or evaluate formulas (cached values only);
- import treatment-session appointments;
- import receipt data as domain data;
- write unsupported values into unrelated columns;
- create lookups, branches, specialists, users, or consent texts;
- reuse the workbook's `BN-001`-style codes as system codes.

---

## 8. Open client decisions

| # | Decision needed | Blocks |
|---|---|---|
| 1 | Actual workbook and exact coordinates/labels | Fixed mapping and end-to-end workbook import |
| 2 | Parent linkage per row (which existing parent) | Every registration row |
| 3 | Approved consent version + text snapshot + confirmation that paper consents exist | Every registration row |
| 4 | Branch label → existing branch mapping | Appointment rows |
| 5 | Approved appointment/case status vocabulary | Status import |
| 6 | City/district vs neighborhood meaning | Neighborhood mapping |
| 7 | Assessment appointment timezone | Appointment datetime |
| 8 | Child-level duplicate identity rule (if any) | Business duplicate prevention |
| 9 | Whether inquiry/service type maps to `initial_problem` or is dropped | Service-type field |
| 10 | Permission to import historical records at all, given paper-consent evidence | Full execution |
