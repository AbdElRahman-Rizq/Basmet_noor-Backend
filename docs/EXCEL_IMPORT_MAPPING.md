# Excel Workbook → Domain Mapping (Gate D, D2.12)

Status: **workbook received, inspected, and mapped; parent linkage and transient names resolved (D-056/D-057); import execution still blocked by remaining client decisions**
Last updated: 2026-11-25 (D-056 transient names, D-057 optional parent linkage)

---

## 1. Source workbook status

The client workbook is now available locally at:

`XLSM_Sheets/استمارة تسجيل الموعد - v0.0.1.xlsm`

It is **not committed to Git**: it is a `.xlsm` file containing client data and is
excluded by `.gitignore` (`/XLSM_Sheets/`). The original file must not be modified.

Inspection result (read-only, no macros executed):

| Sheet | Actual worksheet name | Record shape | Header / data position |
|---|---|---|---|
| Registration | `التسجيل_المبدأي` | Single vertical label/value form | 17 mapped labels; first data row is row 8 |
| Appointments | `حجز_ومتابعة_المواعيد` | Table, multiple rows | Header row 7; 19 mapped columns; **0 data rows in the delivered template** |
| Receipt | `إيصال_الموعد` | Printable receipt | Detected and excluded; never domain data |

Additional structural facts:

- The file contains VBA/macros (`containsMacros = true`). They are detected, never executed.
- Registration sheet: 2 formula cells. `F4` has **no cached value**; it is a helper/header
  cell, not the registration row. The child-code formula on the data row has a cached value.
- Appointments sheet: 6 formula cells, all with cached values.
- The delivered workbook is a **blank template**: registration row 8 contains only the
  child-code formula; all personal fields are empty. The appointments sheet has no data rows.
- Consequently, structure/compatibility is verified against the real workbook, while
  end-to-end creation is verified with synthetic fixtures in the test suite.

The parser and importer remain **header/config-driven**; no fixed cell coordinate is
hard-coded in application code. The configuration seam is documented in §5.

---

## 2. Category definitions

| Category | Meaning |
|---|---|
| **A — Directly supported** | Maps to an existing column with no business-rule change. |
| **B — Requires transformation** | Maps to an existing column after normalization/parsing (digits, dates, lookup resolution). |
| **C — Requires an existing linked record** | Needs an existing id supplied by staff (for example `parents.id`, `children.id`, `branches.id`). Phone alone is **not** an identity key (D-044). Parent linkage is optional (D-057) but, when supplied, must reference an existing non-deleted parent. |
| **D — Not represented in the current domain** | No approved column/entity. Must not be forced into an unrelated column. |
| **E — Requires client approval** | Mapping exists or could exist, but the value policy/legal wording/branch rules are not approved. |

A field can carry more than one category (for example, an appointment date is `B`, but its
branch/status/timezone policy is `E`).

---

## 3. Field-by-field mapping

Labels below are shown as the parser reports them. Header/label matching normalizes
punctuation, zero-width characters, and whitespace, so `x / y`, `x y`, and `x: y` are
treated as the same label. Values are never echoed in diagnostics.

### 3.1 `التسجيل_المبدأي` — preliminary registration (single record)

| Actual label | Domain key | Target | Cat. | Import status | Notes |
|---|---|---|---|---|---|
| `اسم الطفل ثلاثي` | `child_name` | **none** (request-only) | B | Supported (transient) | Used only to derive the child-code prefix. Never stored, audited, logged, previewed, or returned. Must yield two A–Z letters; otherwise the row is ineligible (P-03). |
| `كود الطفل يدوي أو آلي` | `child_code` | `children.child_code` is system-generated | E | **Excluded as input** | Excel codes are never trusted or reused. The system allocates `AAAA + nextval(child_code_sequence)`. |
| `رقم الهوية الإقامة الجواز` | `identity_number` | **none** | D/E | Excluded | No document-number column exists by design. Only the staff `identity_verified` boolean is supported. |
| `عمر الطفل` | `age` | `children.age` | B | Supported | Integer 0–120; `age_recorded_at` defaults to the import date. |
| `الجنسية` | `nationality` | `children.nationality` | A/B | Supported | Trimmed/normalized; no nationality catalogue is invented. |
| `نوع الاستفسار الخدمة` | `inquiry_type` | **none** | D/E | Unsupported | No approved column. A non-empty value makes the row ineligible until a decision is made. |
| `جوال الأب ولي الأمر` | `phone` | `users.mobile` via parent | C/E | **Blocked for auto-import** | Phone is not an identity key (D-044). Parent linkage is optional (D-057); when staff link one, they select an existing `parent_id`. |
| `رقم جوال الأم` | `mother_phone` | **none** | D | Excluded | No second-contact model is approved. |
| `المدينة الحي السكني` | `neighborhood` | `children.neighborhood` | B | Supported | Single free-text column. City vs district distinction is not stored separately. |
| `مسجل الداتا الاستقبال` | `data_registrar` | `audit_logs.user_id` | C/E | Excluded | The actor is the authenticated staff user; no user is created or inferred from a name. |
| `تفاصيل المشكلة وملاحظات الاستقبال` | `initial_problem` | `children.initial_problem` | B | Supported | Required text. |
| `طبيعة ومسار التسجيل` | `registration_path` | **none** | D/E | Unsupported | No approved column; non-empty values block the row. |
| `نوع التقييم أو الجلسات` | `proposed_assessment_type` | `appointments` (assessment only) | D/E | Unsupported on registration | Cannot distinguish assessment from treatment sessions without an approved mapping. Non-empty values block the row. |
| `القسم التخصص المطلوب` | `department` | **none** | D | Unsupported | No department/specialty column exists. |
| `اليوم المحجوز` | `appointment_day` | `appointments` | D/E | Unsupported on registration | Appointment data must come from the appointments sheet. |
| `تاريخ الموعد` | `appointment_date` | `appointments.appointment_date` | B/E | Unsupported on registration | The appointments sheet is the single appointment source. |
| `ساعة الموعد` | `appointment_time` | `appointments.appointment_date` time | B/E | Unsupported on registration | Same as above. |
| *(no label in the delivered workbook)* | `parent_name` | **none** (request-only) | B | Supported (transient, D-056) | Code generation requires a transient `parent_name`. Because the delivered form has no parent-name field, staff supply it per registration row through the explicit `registration_names[]` channel, merged over any workbook value. Never persisted. See §3.4. |
| Consent fields | — | `child_consents` | E | **Requires approved input** | Paper consents are mandatory. Staff must supply the approved `consent_version` + `consent_text_snapshot`, confirm the paper consents, and select the required consent types. No legal text is invented. |

### 3.2 `حجز_ومتابعة_المواعيد` — appointment / follow-up table

Actual header row: **7**. Actual mapped columns: **19**. Data rows in delivered template: **0**.

| Actual label | Domain key | Target | Cat. | Import status | Notes |
|---|---|---|---|---|---|
| `م` | `row_index` | — | D | Ignored | Sheet row number is the diagnostic reference. |
| `كود الطفل` | `child_reference` | existing `children.id` | C/E | Requires explicit linkage | Workbook codes are not trusted or matched automatically. |
| `اسم الطفل ثلاثي` | `child_name` | — | D | Ignored | Names are not stored and cannot be used to match persisted children. |
| `رقم الهوية الإقامة الجواز` | `identity_number` | — | D | Unsupported | No document-number column. |
| `عمر الطفل` | `age` | — | D | Unsupported | The linked child already has an age; the importer does not update it. |
| `الجنسية` | `nationality` | — | D | Unsupported | Same as above. |
| `جوال الأب ولي الأمر` | `phone` | — | C/E | Unsupported | No phone-based matching (D-044). |
| `رقم جوال الأم` | `mother_phone` | — | D | Unsupported | No second-contact model. |
| `اليوم المحجوز` | `appointment_day` | — | D | Ignored | The concrete date/time columns are authoritative. |
| `تاريخ الموعد` | `appointment_date` | `appointments.appointment_date` | B/E | Supported with linkage | Excel serial/date is converted safely and combined with the time. Timezone policy remains open. |
| `ساعة الموعد` | `appointment_time` | `appointments.appointment_date` time | B/E | Supported with linkage | Same column as date; no separate time column. |
| `حالة ومسار الموعد` | `status` | `appointments.status` | E | Unsupported | No approved status vocabulary. Non-empty values block the row. |
| `تصنيف وأهمية الحالة بالألوان` | `priority` | **none** | D/E | Unsupported | No priority column. |
| `تقرير التقييم المرفق pdf` | `report_file` | `reports` | D/E | Excluded | PDF presence does not equal a valid report; use the report PDF workflow. |
| `مسجل الداتا` | `data_registrar` | `audit_logs.user_id` | C/E | Unsupported | The actor is the authenticated user. |
| `نوع التقييم الجلسات` | `appointment_type` | assessment appointments only | D | **Excluded** | Treatment sessions are not appointments. No type mapping is approved. |
| `القسم والتخصص الإكلينيكي` | `department` | **none** | D | Unsupported | No department/specialty column. |
| `تاريخ ووقت التسجيل آلي` | `recorded_at` | — | D | Unsupported | System timestamps are authoritative. |
| `ملاحظات وتفاصيل الاستقبال` | `notes` | **none** | D/E | Unsupported | No generic case-note table. |

Each appointment row additionally requires explicit staff linkage supplied with the
preview/confirmation request: an existing `child_id`, an existing `branch_id`, and an
optional existing `specialist_id`. No child, branch, specialist, or user is created or
inferred from workbook values.

### 3.3 `إيصال_الموعد` — receipt

| Field(s) | Mapping | Cat. | Import status |
|---|---|---|---|
| Entire sheet | none | D | **Excluded** |

The receipt is a print template. It is detected (to prove the workbook is the expected one)
but is never parsed into domain rows, never stored, and never turned into an appointment.
Only the assessment appointment record behind a receipt may be imported, and only through
the appointment path in §3.2.

### 3.4 Transient code-generation names (D-056)

The child code is derived only from the transient English names:
`first2(child_name) + first2(parent_name) + nextval(child_code_sequence)` (D-041, unchanged).

The delivered form has a child-name column but **no parent-name column**, and the child-name
cell is blank in the template. Staff therefore supply both names explicitly for each
registration row that needs them:

```json
"registration_names": [
  { "row": 8, "child_name": "Noura", "parent_name": "Fahad" }
]
```

Binding rules:

- `row` is the **registration-sheet row number** (not the workbook's `م` index), must be
  distinct, and must exist in the registration sheet; an unknown row fails the whole request
  with the neutral code `IMPORT_NAME_ROW_UNKNOWN`.
- Supplied names **override** any workbook value for the same row; workbook values are the
  fallback when no entry is supplied.
- Names are validated by `EnglishNameNormalizer` before any sequence value is consumed.
  An unconfirmable name marks the row ineligible (`NAME_UNCONFIRMABLE`) without allocating a
  code, so no sequence value is wasted.
- Names are **never** persisted, audited, logged, previewed, echoed in errors, or written to
  the import-session manifest. They exist only in memory.
- Confirmation re-parses the workbook and must receive `registration_names[]` again. Omitting
  it for a row that depends on supplied names makes that row ineligible
  (`IMPORT_ROWS_INELIGIBLE`) and the session is deleted.
- Top-level `child_name` / `parent_name` keys remain **prohibited**; the only channel is
  `registration_names[]`.

The name field values are limited to `row`, `child_name`, and `parent_name`; any extra key is
rejected so personal data cannot be smuggled through the request.

---

## 4. Mandatory handling summary

| Required field | Handling |
|---|---|
| **Child name** | Request-only; transient code derivation. Never persisted/audited/logged/previewed/returned. |
| **Parent name** | **Absent from the delivered workbook.** Supplied transiently per row via `registration_names[]` (D-056); used only for code derivation. |
| **Child code** | Ignored as input. Generated by `ChildCodeGenerator` only. Excel `BN-001`-style codes are never reused. |
| **Identity/document number** | Not stored. Only the `identity_verified` boolean is supported. |
| **Age** | Imported as integer + `age_recorded_at`; DOB conversion requires approval. |
| **Nationality** | Direct field, normalized. |
| **Father/guardian phone** | Never an identity key; an existing parent may optionally be linked by staff (D-057). |
| **Mother phone** | No column; excluded. |
| **City/district** | Only `children.neighborhood`; the workbook provides one combined value. |
| **Inquiry/service type** | No approved column; unsupported and blocks the row when present. |
| **Registration path** | No approved column; unsupported and blocks the row when present. |
| **Proposed assessment/session type** | Unsupported on the registration sheet; appointment data comes from the appointments sheet. |
| **Department/specialty** | No column; excluded. |
| **Appointment date/time** | `appointments.appointment_date`; branch, linkage, and timezone policy required. |
| **Priority** | No column; excluded. |
| **Workflow status** | No approved vocabulary; excluded. |
| **Intake notes** | `children.initial_problem`; other note columns are unsupported. |
| **Registered-by** | Authenticated actor + audit; no auto-created users. |
| **PDF reports/attachments** | Excluded from the importer; use the report PDF workflow. |

---

## 5. Parser configuration seam (used by D2.13+)

The importer reads `config/import.php`:

```php
'sheets' => [
    'registration' => [
        'name' => 'التسجيل_المبدأي',
        'shape' => 'single',
        'header_row' => null,       // vertical form discovered by known labels
        'field_map' => [ /* normalized label => domain key */ ],
        'required' => ['age', 'nationality', 'neighborhood', 'initial_problem'],
    ],
    'appointments' => [
        'name' => 'حجز_ومتابعة_المواعيد',
        'shape' => 'table',
        'header_row' => null,       // discovered; actual workbook header is row 7
        'field_map' => [ /* ... */ ],
        'required' => ['appointment_date'],
    ],
    'receipt' => [
        'name' => 'إيصال_الموعد',
        'shape' => 'receipt',
        'importable' => false,
    ],
],
```

Limits are configurable: maximum file size (10 MB default), rows (20,000), columns (200),
cells (500,000), and header-scan rows (30). The header row is never assumed to be row 1.
The parser scans a bounded number of rows, matches normalized known labels, supports a
vertical label/value form, and reports `HEADER_NOT_FOUND` without printing cell values.

---

## 6. Workbook compatibility

| Area | Implemented behaviour |
|---|---|
| `.xlsx` / `.xlsm` | Extension, MIME type, size, and ZIP/OOXML structure are validated. Only these two extensions are accepted. |
| OOXML reading | Custom read-only reader uses `PharData` + SimpleXML/DOM. No `PhpSpreadsheet` and no `ext-zip` requirement. |
| VBA / macros | `.xlsm` is detected via the workbook/package parts. `vbaProject.bin` is never loaded or executed. |
| Formulas | Formula cells are never evaluated. Only cached `<v>` results are read; missing cached results are listed by cell reference (e.g. registration `F4`). |
| Merged cells | Merged ranges are expanded so a title row is not mistaken for a header and merged label/value forms remain readable. |
| Arabic / Persian digits | Arabic-Indic and extended Arabic-Indic digits are normalized to ASCII; zero-width characters are removed and whitespace is collapsed. |
| Dates / times | Excel serial dates are converted using the workbook's date system (1900/1904) and the cell's date style into `Y-m-d` or `Y-m-d H:i:s`. |
| Empty / formatted rows | Fully blank and formatted-but-empty rows are skipped; they do not become domain rows. |
| Header discovery | Table headers may start below row 1; a bounded scan locates the header. Vertical label/value registration forms are also supported. |
| Unsupported structures | Missing expected sheets, unrecognised headers, oversized files/rows/columns/cells, and unsafe archives fail with neutral diagnostics. Cell values are never echoed. |
| Not supported | Multiple families/children in one registration row; automatic parent matching; treatment-session import; receipt import; macro execution; formula evaluation. |

---

## 7. Import eligibility rules (binding for D2.14/D2.15)

A row is **eligible** only when all of the following are true:

1. A sheet/row maps to one supported registration or assessment-appointment record.
2. Parent linkage is **optional** (D-057). If an `parents.id` is supplied it must reference an
   existing, non-deleted parent; no phone matching and no parent creation.
3. The three required paper consents are supplied with center-approved
   `consent_version` + `consent_text_snapshot` and a non-future `accepted_at`
   (no invented text; no digital acceptance).
4. Parsed age/nationality/neighborhood/initial_problem pass existing validation.
5. The child/parent names needed for code generation are available transiently — either from
   the workbook or from `registration_names[]` (D-056) — and produce the approved two-letter
   initials without consuming a sequence value on failure.
6. For appointments: an existing child, existing branch, valid datetime, assessment-only,
   and no unsupported status/type value.
7. No duplicate import submission for the same confirmed import session.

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

## 8. Explicit exclusions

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

## 9. Open client decisions and blockers

> The former parent-name / parent-linkage blocker is now resolved by **D-056** (transient
> staff-supplied names) and **D-057** (optional parent linkage). The import UI assessment is
> in `docs/IMPORT_UI_TECHNICAL_PROPOSAL.md` (proposal only, not approved).

| # | Decision / blocker | Blocks |
|---|---|---|
| 1 | Approved consent version + text snapshot + confirmation that paper consents exist | Every registration row |
| 2 | Branch label → existing branch mapping | Appointment rows |
| 3 | Approved appointment/case status vocabulary | Status import |
| 4 | City/district vs neighborhood meaning | Neighborhood mapping |
| 5 | Assessment appointment timezone | Appointment datetime |
| 6 | Child-level duplicate identity rule (if any) | Business duplicate prevention |
| 7 | Whether inquiry/service type maps to `initial_problem` or is dropped | Service-type field |
| 8 | Permission to import historical records at all, given paper-consent evidence | Full execution |
| 9 | Whether the delivered template's registration date/time fields should ever be used instead of the appointments sheet | Appointment source policy |
