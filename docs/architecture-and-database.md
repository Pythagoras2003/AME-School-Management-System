# AME-SMS Architecture and Database Design

**Status:** Draft for review  
**Basis:** AME School Management System System Layout and Architecture, version 1.0, 13 November 2026  
**Purpose:** Establish the first architecture and logical data-model proposal before implementation. This is not yet a production schema or a final technology selection.

**Reporting reference:** The June 2026 AME School Board report was reviewed to identify useful report categories. Its personal contact details are not part of this design. The examples below are candidate system capabilities and still require stakeholder prioritisation.

## 1. Design goals

- Manage multiple schools in one centrally administered web application.
- Give the System Administrator system-level administration and cross-school oversight, including consolidated all-schools reporting.
- Restrict every other user to the permissions of their assigned role and the school or schools explicitly assigned to them.
- Support academic years and enrolments, with high-level counts of passed, failed, and dropout students by school and academic year.
- Exclude individual student report cards and detailed student performance reports by term or year.
- Keep modules understandable and independently testable without prematurely splitting the system into separately deployed services.
- Preserve traceability for important changes and administrative actions.

## 2. Proposed application architecture

Start with a **modular monolith**: one web application and one relational database, organised into modules with explicit service boundaries. This keeps initial deployment and operations manageable while leaving room to separate a module later if scale or operational needs justify it. The exact framework, database engine, mapping library, and hosting plan remain open until compatibility with the chosen Hostinger product is checked.

```mermaid
flowchart TD
    Browser[User browser]
    Web[Web application and presentation]
    Auth[Authentication and access policy]
    Modules[Application modules]
    DataAccess[School-scoped data access]
    DB[(Relational database)]
    Files[Private document storage]
    Audit[Audit event writer]

    Browser --> Web
    Web --> Auth
    Auth --> Modules
    Modules --> DataAccess
    DataAccess --> DB
    Modules --> Files
    Modules --> Audit
    Audit --> DB
```

### Application modules

- **Identity and access:** accounts, roles, permissions, school assignment, authentication, and authorization.
- **School registry:** school profiles and administrative geography.
- **Students and staff:** institution-owned records, including academic-year enrolments and annual outcome statuses/counts; detailed individual student performance reports are excluded.
- **Finance:** institution-owned financial records, visible system-wide to the System Administrator and available to Bursar/Principal users only within their assigned school and authorized role permissions.
- **Facilities:** basic school buildings, rooms, and service availability.
- **Infrastructure projects:** project budgets, funding status, milestones, completion, and expenditure tracking where approved.
- **School initiatives:** optional high-level tracking for programmes such as bursaries, ECCD integration, alumni engagement, and capacity building, subject to confirmed scope.
- **Documents:** metadata in the database; file bytes in non-public storage, served only after authorization.
- **Mapping and reports:** structured school-wide term reports submitted by principals and reviewed by the System Administrator, with school-scoped supporting documents; learner report cards remain a separate workflow. Cross-school views and financial reports remain subject to role and school scope.
- **Audit:** append-oriented events for security-sensitive and important business actions.

### Request and authorization path

1. Authenticate the user and obtain their identity and active role assignment from trusted server-side state.
2. Resolve the requested action against the permission policy; do not rely on hidden menu items or client-provided role values.
3. For institution-based users, derive the school scope from their assignment. Do not trust a submitted `school_id` as proof of access.
4. Apply the school scope in the data-access operation itself for reads, updates, deletes, downloads, exports, and reports.
5. Apply the System Administrator's system-level administration and cross-school oversight permissions, including all-schools reports. Record important administrative actions in the audit log so changes and reviews remain traceable.

The same policy must cover indirect paths such as file downloads, exports, search, report totals, audit history, and related-record lookups. Negative tests must prove that a non-administrator assigned to School A cannot access School B by changing an identifier in a request, while administrator tests prove authorized cross-school oversight and reporting are available.

## 3. Logical database model

The following ERD is intentionally logical. Names and fields are proposals; detailed workflows and role permissions may change them before migrations are written.

```mermaid
erDiagram
    REGION ||--o{ CONSTITUENCY : contains
    SCHOOL ||--o{ USER_ASSIGNMENT : has
    USER ||--o{ USER_ASSIGNMENT : receives
    ROLE ||--o{ USER_ASSIGNMENT : grants
    ROLE ||--o{ ROLE_PERMISSION : includes
    PERMISSION ||--o{ ROLE_PERMISSION : defines
    REGION ||--o{ SCHOOL : groups
    CONSTITUENCY ||--o{ SCHOOL : groups
    SCHOOL ||--o{ STUDENT : registers
    SCHOOL ||--o{ ACADEMIC_YEAR : defines
    STUDENT ||--o{ ENROLMENT : has
    ACADEMIC_YEAR ||--o{ ENROLMENT : covers
    SCHOOL ||--o{ ENROLMENT : scopes
    SCHOOL ||--o{ STAFF_MEMBER : employs
    SCHOOL ||--o{ FINANCIAL_TRANSACTION : owns
    SCHOOL ||--o{ FACILITY : contains
    SCHOOL ||--o{ INFRASTRUCTURE_PROJECT : plans
    INFRASTRUCTURE_PROJECT ||--o{ PROJECT_MILESTONE : tracks
    SCHOOL ||--o{ SCHOOL_INITIATIVE : operates
    SCHOOL ||--o{ DOCUMENT : owns
    SCHOOL ||--o{ AUDIT_EVENT : scopes
    USER ||--o{ AUDIT_EVENT : performs

    REGION {
        bigint id PK
        string code UK
        string name
        boolean active
    }
    CONSTITUENCY {
        bigint id PK
        bigint region_id FK
        string code
        string name
        boolean active
    }
    SCHOOL {
        bigint id PK
        string code UK
        string name
        bigint region_id FK
        bigint constituency_id FK
        string status
        decimal latitude
        decimal longitude
    }
    USER {
        bigint id PK
        string email UK
        string password_hash
        string status
    }
    ROLE {
        bigint id PK
        string code UK
        string name
    }
    PERMISSION {
        bigint id PK
        string code UK
        string description
    }
    USER_ASSIGNMENT {
        bigint id PK
        bigint user_id FK
        bigint school_id FK
        bigint role_id FK
        datetime active_from
        datetime active_to
    }
    ROLE_PERMISSION {
        bigint role_id PK, FK
        bigint permission_id PK, FK
    }
    STUDENT {
        bigint id PK
        bigint school_id FK
        string student_number
        string status
    }
    ACADEMIC_YEAR {
        bigint id PK
        bigint school_id FK
        string name
        date starts_on
        date ends_on
    }
    ENROLMENT {
        bigint id PK
        bigint school_id FK
        bigint student_id FK
        bigint academic_year_id FK
        string grade_or_class
        string enrolment_status
        string outcome_status
    }
    STAFF_MEMBER {
        bigint id PK
        bigint school_id FK
        string staff_number
        string status
    }
    FINANCIAL_TRANSACTION {
        bigint id PK
        bigint school_id FK
        string transaction_type
        decimal amount
        date transaction_date
    }
    INFRASTRUCTURE_PROJECT {
        bigint id PK
        bigint school_id FK
        string name
        decimal estimated_budget
        decimal actual_expenditure
        string status
        string funding_status
        date planned_start
        date planned_end
    }
    PROJECT_MILESTONE {
        bigint id PK
        bigint infrastructure_project_id FK
        string name
        string status
        date target_date
        date completed_date
    }
    SCHOOL_INITIATIVE {
        bigint id PK
        bigint school_id FK
        string initiative_type
        string name
        string status
        date starts_on
        date ends_on
    }
    FACILITY {
        bigint id PK
        bigint school_id FK
        string facility_type
        string name
        string status
    }
    DOCUMENT {
        bigint id PK
        bigint school_id FK
        bigint uploaded_by_user_id FK
        string storage_key UK
        string original_filename
        string media_type
    }
    USER ||--o{ USER_ASSIGNMENT : holds
    USER ||--o{ DOCUMENT : uploads
```

The diagram shows the main ownership relationships, not every operational entity. Academic years and enrolments are included. `outcome_status` supports high-level counts such as passed, failed, and dropout by school and academic year; it is not a storage location for marks or detailed report-card data. Individual term/year student performance reports are excluded. The infrastructure-project and initiative entities are candidates based on the Board report and need stakeholder confirmation. Budgets, receipts, suppliers, approvals, buildings/rooms, and explicit document-to-record links need workflow decisions before detailed schema design.

## 4. Proposed relational design rules

- Use a generated internal primary key for each record and a human-readable unique `school.code` for school references.
- Every school-owned business table includes a non-null `school_id`; the System Administrator's cross-school oversight is an authorization capability, not a null-school shortcut for ordinary data.
- Use foreign keys. For school-owned parent/child records, consider composite uniqueness and foreign keys such as `(school_id, id)` so a child cannot reference a parent belonging to a different school.
- Add uniqueness constraints for school codes, role codes, permission codes, and school-local identifiers such as `(school_id, student_number)` and `(school_id, staff_number)`.
- Enforce `constituency.region_id` and `school.region_id` / `school.constituency_id` consistency, either with suitable relational constraints or validated domain logic.
- Store passwords only as strong password hashes produced by a maintained authentication framework; never store plaintext passwords.
- Use explicit status/deactivation fields for accounts and schools. Avoid hard deletion of records needed for audit or historical reporting.
- Keep uploaded file bytes outside the public web root (or in private object storage). Store an opaque storage key and metadata; authorize every download against the linked record's school and role.
- Avoid a generic polymorphic document link unless the database's referential-integrity tradeoff is accepted. Prefer explicit association tables or a common secured record table after workflows are known.
- Keep audit events append-oriented; restrict update/delete rights and record actor, action, timestamp, target, school scope, and safe change metadata. Do not put passwords, tokens, or unnecessary sensitive personal data in audit payloads.
- Index school-scoped access paths, for example `(school_id, status)` and school-local identifiers. Choose additional indexes from real query patterns.
- Derive report aggregates from authoritative school-scoped records where possible. If annual snapshots are needed for historical Board reports, define their period, approval, and correction rules before storing duplicate totals.

## 5. Initial database entity groups

| Group | Proposed entities | Design notes |
| --- | --- | --- |
| Geography and registry | `regions`, `constituencies`, `schools` | School code and required profile fields need stakeholder approval. Coordinates must allow unknown/unverified state and validate latitude/longitude ranges. |
| Identity and authorization | `users`, `roles`, `permissions`, `role_permissions`, `user_assignments` | System Administrator has system-level administration and cross-school oversight. Other users receive explicit role permissions within assigned school scope. Secretary permissions remain undecided. |
| Student records | `students`, `academic_years`, `enrolments` | Track enrolment and annual outcomes needed for high-level counts. Do not store detailed marks or produce individual term/year report cards. |
| Staff records | `staff_members` plus later employment/qualification/leave entities | The initial registry fields and employment lifecycle need confirmation. |
| Finance | `financial_transactions` plus later budget, supplier, receipt, and approval entities | Define accounting periods, transaction states, approvals, and retention before detailed tables. Always school-scope and permission-check. |
| Facilities | `facilities` and later building/room entities | Keep to the agreed basic registry; maintenance/project workflows are out of scope unless confirmed. |
| Infrastructure projects | `infrastructure_projects`, `project_milestones` | Candidate based on the Board report: track planned/actual cost, funding status, dates, milestone progress, and completion. Confirm whether project-level financials belong in the finance module or project module. |
| School initiatives | `school_initiatives` | Candidate for high-level programmes such as ECCD, bursaries, alumni engagement, and capacity building. Confirm whether these require workflow tracking or should remain narrative report content. |
| Documents | `documents` and explicit association tables | File categories, limits, retention, versioning, and attached record types remain open. |
| Audit | `audit_events` | Define event catalogue and retention; protect records from unauthorized alteration or deletion. |

## 6. Decisions required to finalise this design

1. **MVP workflows:** Which workflows must be usable in the first release? The existing brief lists modules but does not prioritise them.
2. **School profile:** Confirm mandatory school fields, school-code format, categories, statuses, and region/constituency reference lists.
3. **Roles and permissions:** Confirm per-module actions for System Administrator, Bursar, Principal, Secretary, and future roles. Confirm whether users can hold multiple school assignments. The System Administrator has system-level administration and cross-school oversight; other roles remain school-scoped.
4. **Student scope:** Confirm academic-year structure, enrolment statuses, outcome categories, and which aggregate counts are required. Keep school-wide narrative reports separate from individual learner report cards.
5. **Finance model:** Confirm income, budget-versus-actual, expenditure, balance, currencies, transaction types, approvals, and which non-administrator roles may access each report.
6. **Infrastructure reporting:** Confirm project fields, funding statuses, milestone tracking, progress/completion measures, and how project expenditure relates to finance records.
7. **School and Board reports:** Confirm whether to include staff counts, facilities/condition summaries, initiatives, challenges, and recommendations; distinguish structured metrics from narrative report content.
8. **Documents and privacy:** Confirm attachment types, limits, retention, and personal-data handling requirements. Do not expose personal contact details in general reports.
9. **Technology and hosting:** Select framework/database and verify database, PHP/runtime, storage, backup, SSL, and deployment support against the actual Hostinger plan.
10. **Operations and security:** Confirm MFA needs, session policy, backup frequency, recovery expectations, and audit retention.

## 7. Design review checklist

- [ ] Stakeholder confirms the architecture boundaries and deployment assumptions.
- [ ] Stakeholder confirms the school registry fields and administrative hierarchy.
- [ ] Role-permission matrix is approved, including System Administrator scope, Secretary access, and financial permissions.
- [ ] Academic-year/enrolment fields and annual outcome categories are confirmed; school-wide narratives remain separate from individual learner report cards.
- [ ] School and consolidated report categories are confirmed, including finance visibility and infrastructure project progress.
- [ ] MVP workflows are selected and acceptance criteria are captured.
- [ ] Detailed ERD, constraints, indexes, and migration plan are updated from those decisions.
- [ ] Technology and Hostinger compatibility are verified before implementation starts.
- [ ] School-isolation tests are specified for reads, writes, reports, exports, and document downloads.

## 8. Implemented learner intervention pilot

The local build includes an operational learner watchlist, which is a triage aid—not a diagnosis or an automated decision. Staff should verify alerts with the learner and family before deciding on support. The watchlist supports year/term selection and uses these transparent points:

- Attendance below 75%: 2 points; below 85%: 1 point.
- Assessment average below 40: 2 points; below 50: 1 point.
- Change between the two latest recorded assessment averages of -20 points or worse: 2 points; -10 points or worse: 1 point.
- At least one open support case: 1 point; an overdue open follow-up adds 1 point.
- Total score 3 or more: **Action Needed**; 2: **At Risk**; 1: **Watch**; 0: **Stable**.

Missing assessment or attendance records are shown as data gaps and do not add risk points. Summary counts include learners with data gaps, and are scoped to the records visible to the current user. Watchlist counts are per class/subject and may count one learner more than once. Fee arrears are not included because financial records are not linked to individual learners.

Marks, attendance, and support cases now carry a stable `student_id` with school-scoped foreign keys. New attendance and case entries require a linked, active learner; teachers can record attendance or open a case only for learners in their own class roster. Legacy records are backfilled only when the learner match is unambiguous. Ambiguous records remain unlinked for authorized staff to correct; they are not automatically merged based on a name alone. Mark entry requires enough identifying information to link each assessment row uniquely.

Teachers create and maintain support cases for concerns they identify. A case records the concern, intervention type, action tried/planned, owner, follow-up date, status, and outcome. Principals and other authorized school staff can oversee cases within their school; system administrators retain authorized cross-school oversight. Case creation and updates are written to the audit log. Staff should record only information needed to coordinate support and avoid confidential counseling details.

The learner register includes a data-quality panel for blank student numbers, possible same-name matches, and unlinked historical rows. Same-name matches are review prompts, not proof of duplicate identity; the system never merges learners automatically. CSV/TXT imports support quoted delimiters and run a row-level preflight for missing names, repeated numbers, and possible matches to existing learners. Identity numbers and names must agree before an existing learner can be matched; imports do not overwrite stored learner names or reactivate inactive records. Missing numbers generate a school-local `STU-{year}-{sequence}` value, skipping values already present or reserved by that import. Existing numbers are not automatically changed. A principal can correct a number with a reason; the change is audited and keeps the learner's internal `student_id` and linked history unchanged. Student-number uniqueness remains scoped to a school.

Support cases with a follow-up date appear in the in-app watchlist as overdue or due within seven days. This is a page-load reminder, not an SMS/email notification. New cases capture available mark and attendance baselines. Authorized staff can record a follow-up review with an outcome and note; each review preserves the baseline and the assessment average/attendance rate recorded after the case was opened. Comparisons are directional only: unavailable measures remain blank, and staff must consider context before deciding whether support was effective.

The controlled document repository stores PDFs and JPEG/PNG/WebP images outside the public web root, validates file signatures and MIME types, limits uploads to 10 MB and images to 12 megapixels, and records a SHA-256 checksum. Images are resized and recompressed in the browser and server when the optimized result is smaller; PDFs remain unchanged. Document titles, comma-separated tags, categories, and optional expiry dates are searchable/visible in the repository. Expired and next-30-day items are flagged, and principals/system administrators (plus bursars for financial documents) can set or revoke an audited verification badge. OCR and text-in-PDF search are deferred until local OCR/PDF tools are approved and available; document contents are not sent to an external service.

## 9. Structured school term reports

Each school has one narrative report per academic year and term. Principals can save drafts, attach school-scoped evidence from the private School Report repository, and submit reports for AME review. The System Administrator can review across schools, approve a submission, or request changes with a note; returned reports can be edited and resubmitted. Report sections cover achievements, academic progress, spirituality/community, food security and learner wellbeing, infrastructure, staff developments, challenges, requested support, and next-term plans, with optional learner and staff counts. Saves, submissions, and reviews are audited.

## 10. Guardian portal and offline boundary

The guardian role is provisioned by a principal or System Administrator after identity checks. The principal's or System Administrator's verified link creation is the approval and activates access immediately; there is no separate pending-approval queue. Staff can create a guardian login or add school-verified learner links to an existing guardian account; each school independently authorizes its own links. Revoking a link immediately removes that learner's records, notices, meetings, and message history from the guardian API.

New guardian accounts receive a one-time temporary password when created. Linking an existing account does not generate another password; an authorized principal or System Administrator can issue a new one from User Accounts by resetting that guardian's password.

Guardian accounts are restricted to the guardian portal. Direct access to staff reporting, school-profile, and document-repository APIs is denied even when the request is otherwise authenticated.

The portal returns only records for active links: attendance joined by stable `student_id`, approved report cards, parent/guardian meetings, school notices with acknowledgment, meeting attendance responses, and guardian-to-school messages with staff replies. A guardian can explain a recent attendance entry marked absent; the explanation is linked to that exact class/subject record and the portal explicitly avoids presenting it as a full-day absence. School staff see and can reply to the explanation in Guardian Management. This is an in-app follow-up, not an SMS/email alert. Legacy attendance without a learner ID, internal support/counseling notes, financial records, staff-only meetings, and cross-school records without an explicit link are excluded. The learner charge ledger is restricted to authorized school finance staff; guardian financial statements are not exposed.

Low-connectivity support caches only a generic offline page and its local stylesheet. Authenticated HTML and API responses are marked `no-store`; the service worker never caches learner or financial data. Guardian pages still clear rendered family records and unsent drafts when offline, and do not queue guardian messages or acknowledgments. Teachers must request browser enrollment, and a principal or System Administrator must approve it before offline attendance can be enabled. This is an application-level allowlist, not external MDM attestation; a verified approval is cached locally for at most seven days, and the server checks the approved device credential on every queued sync. Revoking a device blocks future syncs. The attendance roster and pending submission are encrypted with AES-GCM in IndexedDB, scoped to the signed-in user and school, and expire after seven days; successful sync removes the pending submission. Signing in as another account clears the local database. The API uses idempotent sync identifiers and compares the stored attendance snapshot before applying a queued update; conflicts are retained for staff review and are never silently overwritten.

## 11. Learner charge schedules and receipts

The learner finance ledger is available only to principals, bursars, and System Administrators. No tuition schedule is seeded or enabled. System Administrators can create a draft annual per-learner schedule only for Hillside AME High School (`AME-HS-01`) or Mantambe AME High School (`AME-HS-02`), with a required AME approval reference; approving the draft creates the learner balances. School principals and bursars record payments against those balances. Each payment creates an immutable income transaction, a learner-linked receipt entry, and an audit event. Cross-school reads are restricted to System Administrators.

Primary-school construction contributions use a separate schedule type and separate financial category. They are presented as optional contribution targets, not required fees. No categories, amounts, or schedules are preconfigured; only AME-approved details should be entered. The legacy generic `School Fees` receipt path is rejected for these high schools and primary schools so their learner-linked categories are not silently mixed with general receipts. Learner charge and payment tables retain school-scoped foreign keys to both the schedule and learner.

## 12. School issue follow-up

School staff can report water, sanitation, infrastructure, teaching-resource, safety, utility, and other operational issues within their assigned school. Principals and System Administrators assign an active same-school staff owner, record the next action and due date, and move the issue through open, in-progress, resolved, and closed states. System Administrators can review across schools; other roles remain school-scoped. Creation and follow-up changes are recorded in the audit log. Reports should stay factual and must not contain confidential learner or staff details.

## 13. Staff action reminders

The authenticated staff header provides a read-only action-reminder centre. It brings together open school issues and learner-support follow-ups due within seven days, school reports awaiting AME review or returned for changes, and guardian messages awaiting a school reply. Teachers see only support cases they created or were assigned; non-administrators remain limited to their assigned school. The System Administrator can view guardian-message reminders but cannot reply from this centre. Reminders are calculated from current records and do not have a separate read/dismiss state; no SMS or email is sent.

Run the focused access-scope and due-date regression checks with `php tests/action-reminders.php`.
