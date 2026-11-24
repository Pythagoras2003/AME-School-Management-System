# AME School Management System

## Project baseline

This plan is based on `AME_School_Management_System_System_Layout_and_Architecture.docx`, version 1.0, dated 13 November 2026. That document is the requirements baseline; this plan does not treat its preliminary architecture as a final technical specification.

### Confirmed direction

- Web-based platform for managing multiple schools.
- System Administrator has cross-school access; other users are restricted to their assigned school.
- The System Administrator has system-level administration and cross-school oversight.
- Other users receive role-based permissions and are limited to their assigned school; financial information is limited to authorized roles.
- Planned modules include the school registry, accounts and access control, finance, student and staff administration, basic facilities and infrastructure-project tracking, school mapping, school and network reports, document management, and audit logging.
- Student academic years and enrolments are included. Reporting is high-level: school-level counts such as passed, failed, and dropout students by academic year, not individual student report cards or detailed term/year performance reports.
- Hostinger is the intended hosting provider, but the product and deployment configuration are not selected.
- Institution-level data access must be enforced in application and data-access logic, not only in the interface.

### Decisions still required

- School profile fields, identifiers, administrative divisions, categories, and statuses.
- Role-by-module permissions for non-administrator users, especially Secretary permissions.
- Minimum viable release scope and the first user workflow to demonstrate.
- Student enrolment and annual outcome-counting rules, plus finance, staff, infrastructure-project, initiative, document, and reporting workflows needed for the first release.
- Frontend/backend stack, database, mapping library, Hostinger plan, domain, and deployment approach.
- Authentication/session policies and production hosting configuration. The encrypted local backup and isolated-restore defaults are documented in [`docs/operations-and-recovery.md`](docs/operations-and-recovery.md); off-host storage still needs to be configured.

## Delivery stages

| Stage | Outcome | Exit evidence |
| --- | --- | --- |
| 1. Architecture and database design | Produce and review the system architecture and logical data model for high-level school oversight. | Architecture diagram, draft ERD, access-control approach, and open-decision list. |
| 2. Requirements and design approval | Confirm MVP workflows, school fields, role permissions, and refine the draft schema. | Approved MVP, school profile, permissions checklist, and schema decisions. |
| 3. Technical foundation | Select a stack and hosting configuration; finalise authentication, migrations, audit, and deployment design. | Stack/hosting decision and implementation-ready technical design. |
| 4. Core platform | Deliver sign-in, user/role administration, school registry, and enforced school-level access. | Demonstration and tests for role and school isolation. |
| 5. Operational modules | Add agreed student, staff, finance, and facilities workflows in prioritised increments. | Demonstrable module workflows with access tests. |
| 6. Reporting and supporting features | Add mapping, reports, controlled documents, and audit review according to agreed priorities. | Demonstration against approved report and document requirements. |
| 7. Release readiness | Complete broader testing, backup/recovery checks, deployment, and handover. | Deployment checklist, test evidence, and user handover. |

## Week 1: architecture and database design

The first week is for reviewing the proposed architecture and logical data model in [`docs/architecture-and-database.md`](docs/architecture-and-database.md). The design is a draft based on the current system brief; it must be confirmed against stakeholder workflows before implementation. No production data or secrets should be added to this repository.

### Work items

- Review the architecture boundaries and confirm the proposed single-application, modular design.
- Review the school, user/access, and audit data model and its school-isolation rules.
- Identify fields and workflows that need stakeholder decisions before the schema can be finalised.
- Record the intended MVP and non-administrator role permissions as the next design inputs; explicitly resolve Secretary access.

### Week 1 acceptance checks

- Architecture and draft ERD are reviewed, with corrections recorded.
- Administrator authority, school scoping for other users, and non-administrator permissions are understood and accepted for detailed design.
- Open decisions have an owner and target date; schema items depending on them are not treated as final.

## Weekly reporting and GitHub

Publish one report per week using [`docs/weekly-report-template.md`](docs/weekly-report-template.md). Link the report to the relevant GitHub issue, pull request, commit, test run, or demo where available. Keep student, staff, financial, credential, and other sensitive data out of screenshots, sample data, issues, and commits.

Until repository visibility and contents are reviewed, use a private GitHub repository. Do not commit passwords, API keys, database dumps, real personal records, or production configuration files. GitHub publishing is not yet configured for this local project.

## Local database

The initial MySQL schema is in [`database/schema.sql`](database/schema.sql). It creates core school/access/student-outcome/finance/facilities/infrastructure/document/audit tables, starter roles, permissions, and the System Administrator role-permission assignments in the currently selected database.

On the local WAMP MySQL instance, apply or reapply the idempotent schema with:

```powershell
C:\wamp64\bin\mysql\mysql9.1.0\bin\mysql.exe --protocol=TCP --host=127.0.0.1 --user=root --database=ame_school_management --execute="source C:/wamp64/www/AME/database/schema.sql"
```

The schema was applied and verified locally. The database is configured with `AME_DB_HOST`, `AME_DB_NAME`, `AME_DB_USER`, `AME_DB_PASSWORD`, and optionally `AME_DB_PORT`; local defaults remain available for WAMP development. Production credentials must be provided outside this repository.

Backup scheduling and restore procedures are documented in [`docs/operations-and-recovery.md`](docs/operations-and-recovery.md).