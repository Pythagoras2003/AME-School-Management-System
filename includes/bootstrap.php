<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';

header('Cache-Control: no-store, private');
header('Pragma: no-cache');

function ame_school_emblem_asset(string $schoolCode): ?string
{
    $schoolEmblems = [
        'AME-HS-01' => 'assets/brand/hillside-ame-high.png',
        'AME-HS-02' => 'assets/brand/mantambe-ame-high.png',
        'AME-PR-02' => 'assets/brand/hillside-ame-primary.png',
        'AME-PR-03' => 'assets/brand/hhohho-ame-primary.png',
        'AME-PR-04' => 'assets/brand/mantambe-ame-primary.png',
        'AME-PR-05' => 'assets/brand/mponono-ame-primary.png',
        'AME-PR-06' => 'assets/brand/mavovokati-ame-primary.png',
        'AME-PR-07' => 'assets/brand/latsamela-ame-primary.png',
        'AME-PR-08' => 'assets/brand/chibidze-ame-primary.png',
    ];

    return $schoolEmblems[$schoolCode] ?? null;
}

function ame_initialize_database(): void
{
    $config = ame_db_config();
    $databaseIdentifier = '`' . $config['name'] . '`';
    if ($config['user'] === 'root') {
        $root = null;
        try {
            $root = @new mysqli($config['host'], $config['user'], $config['password'], 'mysql', $config['port'] ?? 0);
            if ($root && !$root->connect_errno) {
                $root->query("CREATE DATABASE IF NOT EXISTS {$databaseIdentifier} CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
                $root->close();
            }
        } catch (mysqli_sql_exception $exception) {
            if ($root instanceof mysqli) $root->close();
        }
    }

    $db = @new mysqli($config['host'], $config['user'], $config['password'], $config['name'], $config['port'] ?? 0);
    if (!$db || $db->connect_errno) {
        return;
    }

    $db->set_charset('utf8mb4');
    $exists = $db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'schools' LIMIT 1");
    if ($exists && $exists->num_rows === 0) {
        $schemaPath = __DIR__ . '/../database/schema.sql';
        if (is_file($schemaPath)) {
            $sql = file_get_contents($schemaPath);
            if ($sql !== false && $db->multi_query($sql)) {
                do {
                    $db->store_result();
                } while ($db->next_result());
            }
        }
    }

    $db->close();
    ame_ensure_school_directory_schema();
    ame_ensure_staff_account_directory();
    ame_ensure_reporting_schema();
    ame_ensure_financial_transaction_description_schema();
    ame_ensure_account_security_schema();
    ame_ensure_staff_reporting_schema();
    ame_ensure_school_meeting_schema();
    ame_ensure_school_meeting_notification_schema();
    ame_ensure_school_assets_schema();
    ame_ensure_document_metadata_schema();
    ame_ensure_school_term_report_schema();
    ame_ensure_guardian_portal_schema();
    ame_ensure_school_operations_schema();
    ame_ensure_guardian_attendance_followup_schema();
    ame_ensure_phase4_workflow_schema();
    ame_ensure_principal_notes_schema();
    ame_ensure_teacher_planner_schema();
}

function ame_ensure_principal_notes_schema(): void
{
    ame_db()->exec("CREATE TABLE IF NOT EXISTS principal_notes (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        principal_user_id BIGINT UNSIGNED NOT NULL,
        school_id BIGINT UNSIGNED NOT NULL,
        title VARCHAR(160) NOT NULL DEFAULT '',
        content TEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_principal_notes_owner_updated (principal_user_id, updated_at),
        CONSTRAINT fk_principal_notes_user FOREIGN KEY (principal_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_principal_notes_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT
    ) ENGINE=InnoDB");
}

function ame_ensure_teacher_planner_schema(): void
{
    ame_db()->exec("CREATE TABLE IF NOT EXISTS teacher_planner_tasks (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        staff_member_id BIGINT UNSIGNED NOT NULL,
        created_by_user_id BIGINT UNSIGNED NOT NULL,
        title VARCHAR(160) NOT NULL,
        description TEXT NULL,
        due_date DATE NOT NULL,
        due_time TIME NULL,
        status ENUM('open', 'completed') NOT NULL DEFAULT 'open',
        completed_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_teacher_planner_tasks_owner_due (school_id, staff_member_id, due_date, status),
        CONSTRAINT fk_teacher_planner_tasks_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_teacher_planner_tasks_staff_school FOREIGN KEY (staff_member_id, school_id) REFERENCES staff_members (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_teacher_planner_tasks_creator FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT
    ) ENGINE=InnoDB");
}

function ame_ensure_guardian_portal_schema(): void
{
    $pdo = ame_db();
    $pdo->exec("INSERT INTO roles (code, name, description, is_system_role)
        VALUES ('GUARDIAN', 'Guardian', 'Read linked learners and communicate with their school.', 1)
        ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), is_system_role = VALUES(is_system_role)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS guardian_student_links (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        guardian_user_id BIGINT UNSIGNED NOT NULL,
        student_id BIGINT UNSIGNED NOT NULL,
        school_id BIGINT UNSIGNED NOT NULL,
        status ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
        linked_by_user_id BIGINT UNSIGNED NOT NULL,
        linked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        revoked_by_user_id BIGINT UNSIGNED NULL,
        revoked_at DATETIME NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_guardian_student_link (guardian_user_id, student_id, school_id),
        KEY idx_guardian_links_school_status (school_id, status),
        KEY idx_guardian_links_guardian_status (guardian_user_id, status),
        CONSTRAINT fk_guardian_links_guardian FOREIGN KEY (guardian_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_guardian_links_student_school FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_guardian_links_linked_by FOREIGN KEY (linked_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_guardian_links_revoked_by FOREIGN KEY (revoked_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS school_notices (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        title VARCHAR(160) NOT NULL,
        body TEXT NOT NULL,
        expires_on DATE NULL,
        status ENUM('published', 'withdrawn') NOT NULL DEFAULT 'published',
        created_by_user_id BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_school_notices_school_status (school_id, status, created_at),
        CONSTRAINT fk_school_notices_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_school_notices_creator FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS guardian_notice_acknowledgements (
        notice_id BIGINT UNSIGNED NOT NULL,
        guardian_user_id BIGINT UNSIGNED NOT NULL,
        acknowledged_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (notice_id, guardian_user_id),
        KEY idx_guardian_notice_ack_user (guardian_user_id, acknowledged_at),
        CONSTRAINT fk_guardian_notice_ack_notice FOREIGN KEY (notice_id) REFERENCES school_notices (id) ON UPDATE RESTRICT ON DELETE CASCADE,
        CONSTRAINT fk_guardian_notice_ack_guardian FOREIGN KEY (guardian_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS guardian_meeting_responses (
        meeting_id BIGINT UNSIGNED NOT NULL,
        guardian_user_id BIGINT UNSIGNED NOT NULL,
        response ENUM('attending', 'not_attending') NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (meeting_id, guardian_user_id),
        KEY idx_guardian_meeting_response_guardian (guardian_user_id, updated_at),
        CONSTRAINT fk_guardian_meeting_response_meeting FOREIGN KEY (meeting_id) REFERENCES school_meetings (id) ON UPDATE RESTRICT ON DELETE CASCADE,
        CONSTRAINT fk_guardian_meeting_response_guardian FOREIGN KEY (guardian_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS guardian_messages (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        guardian_user_id BIGINT UNSIGNED NOT NULL,
        student_id BIGINT UNSIGNED NOT NULL,
        school_id BIGINT UNSIGNED NOT NULL,
        attendance_id BIGINT UNSIGNED NULL,
        message_type ENUM('general', 'absence_explanation') NOT NULL DEFAULT 'general',
        subject VARCHAR(160) NOT NULL,
        body TEXT NOT NULL,
        staff_reply TEXT NULL,
        replied_by_user_id BIGINT UNSIGNED NULL,
        replied_at DATETIME NULL,
        status ENUM('open', 'replied', 'closed') NOT NULL DEFAULT 'open',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_guardian_message_attendance (guardian_user_id, attendance_id),
        KEY idx_guardian_messages_school_status (school_id, status, created_at),
        KEY idx_guardian_messages_guardian (guardian_user_id, created_at),
        KEY idx_guardian_messages_attendance (attendance_id, school_id),
        CONSTRAINT fk_guardian_messages_guardian FOREIGN KEY (guardian_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_guardian_messages_student_school FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_guardian_messages_replier FOREIGN KEY (replied_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL
    ) ENGINE=InnoDB");
}

function ame_ensure_school_operations_schema(): void
{
    $pdo = ame_db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS disciplinary_cases (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        student_id BIGINT UNSIGNED NOT NULL,
        reporting_staff_member_id BIGINT UNSIGNED NOT NULL,
        reported_by_user_id BIGINT UNSIGNED NOT NULL,
        academic_year_id BIGINT UNSIGNED NOT NULL,
        term TINYINT UNSIGNED NOT NULL,
        class_name VARCHAR(80) NOT NULL,
        incident_date DATE NOT NULL,
        incident_type ENUM('bullying', 'fighting', 'disruption', 'property_damage', 'substance_use', 'attendance', 'other') NOT NULL,
        description VARCHAR(2000) NOT NULL,
        action_taken VARCHAR(1000) NULL,
        status ENUM('reported', 'under_review', 'resolved') NOT NULL DEFAULT 'reported',
        reviewed_by_user_id BIGINT UNSIGNED NULL,
        reviewed_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_disciplinary_cases_id_school (id, school_id),
        KEY idx_disciplinary_cases_school_period (school_id, academic_year_id, term, created_at),
        KEY idx_disciplinary_cases_student (student_id, school_id, incident_date),
        KEY idx_disciplinary_cases_reporter (reporting_staff_member_id, school_id, created_at),
        CONSTRAINT fk_disciplinary_cases_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_disciplinary_cases_student_school FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_disciplinary_cases_staff_school FOREIGN KEY (reporting_staff_member_id, school_id) REFERENCES staff_members (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_disciplinary_cases_year_school FOREIGN KEY (academic_year_id, school_id) REFERENCES academic_years (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_disciplinary_cases_reporter FOREIGN KEY (reported_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_disciplinary_cases_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL,
        CONSTRAINT chk_disciplinary_cases_term CHECK (term BETWEEN 1 AND 3)
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS teacher_timetable_entries (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        staff_member_id BIGINT UNSIGNED NOT NULL,
        academic_year_id BIGINT UNSIGNED NOT NULL,
        term TINYINT UNSIGNED NOT NULL,
        day_of_week TINYINT UNSIGNED NOT NULL,
        starts_at TIME NOT NULL,
        ends_at TIME NOT NULL,
        subject VARCHAR(120) NOT NULL,
        class_name VARCHAR(80) NOT NULL,
        room VARCHAR(80) NULL,
        created_by_user_id BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_timetable_staff_period (staff_member_id, academic_year_id, term, day_of_week, starts_at),
        KEY idx_timetable_school_period (school_id, academic_year_id, term, day_of_week, starts_at),
        CONSTRAINT fk_timetable_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_timetable_staff_school FOREIGN KEY (staff_member_id, school_id) REFERENCES staff_members (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_timetable_year_school FOREIGN KEY (academic_year_id, school_id) REFERENCES academic_years (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_timetable_creator FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT chk_timetable_term CHECK (term BETWEEN 1 AND 3),
        CONSTRAINT chk_timetable_day CHECK (day_of_week BETWEEN 1 AND 6),
        CONSTRAINT chk_timetable_time CHECK (ends_at > starts_at)
    ) ENGINE=InnoDB");
}

function ame_ensure_document_metadata_schema(): void
{
    $pdo = ame_db();
    $columns = [
        'title' => 'VARCHAR(255) NULL AFTER original_filename',
        'tags' => 'VARCHAR(500) NULL AFTER title',
        'expires_on' => 'DATE NULL AFTER tags',
        'verification_status' => "ENUM('unverified', 'verified') NOT NULL DEFAULT 'unverified' AFTER expires_on",
        'verified_by_user_id' => 'BIGINT UNSIGNED NULL AFTER verification_status',
        'verified_at' => 'DATETIME NULL AFTER verified_by_user_id',
    ];
    foreach ($columns as $name => $definition) {
        $check = $pdo->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'documents' AND column_name = :column_name LIMIT 1");
        $check->execute(['column_name' => $name]);
        if (!$check->fetchColumn()) {
            $pdo->exec('ALTER TABLE documents ADD COLUMN ' . $name . ' ' . $definition);
        }
    }

    $expiryIndex = $pdo->query("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'documents' AND index_name = 'idx_documents_expiry' LIMIT 1")->fetchColumn();
    if (!$expiryIndex) {
        $pdo->exec('ALTER TABLE documents ADD KEY idx_documents_expiry (school_id, expires_on)');
    }
    $verifierForeignKey = $pdo->query("SELECT 1 FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'documents' AND constraint_name = 'fk_documents_verifier' AND constraint_type = 'FOREIGN KEY' LIMIT 1")->fetchColumn();
    if (!$verifierForeignKey) {
        $pdo->exec('ALTER TABLE documents ADD CONSTRAINT fk_documents_verifier FOREIGN KEY (verified_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL');
    }
}

function ame_ensure_school_term_report_schema(): void
{
    $pdo = ame_db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS school_term_reports (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        academic_year_id BIGINT UNSIGNED NOT NULL,
        term TINYINT UNSIGNED NOT NULL,
        enrolled_learners SMALLINT UNSIGNED NULL,
        teaching_staff SMALLINT UNSIGNED NULL,
        non_teaching_staff SMALLINT UNSIGNED NULL,
        achievements TEXT NULL,
        academic_update TEXT NULL,
        spirituality_community_update TEXT NULL,
        food_security_update TEXT NULL,
        infrastructure_update TEXT NULL,
        staff_developments TEXT NULL,
        challenges TEXT NULL,
        support_requested TEXT NULL,
        next_term_plans TEXT NULL,
        status ENUM('draft', 'submitted', 'changes_requested', 'approved') NOT NULL DEFAULT 'draft',
        submitted_by_user_id BIGINT UNSIGNED NULL,
        submitted_at DATETIME NULL,
        review_note VARCHAR(2000) NULL,
        reviewed_by_user_id BIGINT UNSIGNED NULL,
        reviewed_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_school_term_reports_period (school_id, academic_year_id, term),
        UNIQUE KEY uq_school_term_reports_id_school (id, school_id),
        KEY idx_school_term_reports_status (status, academic_year_id, term),
        CONSTRAINT fk_school_term_reports_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_school_term_reports_year_school FOREIGN KEY (academic_year_id, school_id) REFERENCES academic_years (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_school_term_reports_submitter FOREIGN KEY (submitted_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL,
        CONSTRAINT fk_school_term_reports_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL,
        CONSTRAINT chk_school_term_reports_term CHECK (term BETWEEN 1 AND 3)
    ) ENGINE=InnoDB");

    $documentIndex = $pdo->query("SELECT 1 FROM information_schema.statistics
        WHERE table_schema = DATABASE() AND table_name = 'documents' AND index_name = 'uq_documents_id_school' LIMIT 1")->fetchColumn();
    if (!$documentIndex) $pdo->exec('ALTER TABLE documents ADD UNIQUE KEY uq_documents_id_school (id, school_id)');

    $pdo->exec("CREATE TABLE IF NOT EXISTS school_term_report_documents (
        report_id BIGINT UNSIGNED NOT NULL,
        school_id BIGINT UNSIGNED NOT NULL,
        document_id BIGINT UNSIGNED NOT NULL,
        linked_by_user_id BIGINT UNSIGNED NULL,
        linked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (report_id, document_id),
        KEY idx_school_term_report_documents_school (school_id, report_id),
        CONSTRAINT fk_school_term_report_documents_report FOREIGN KEY (report_id, school_id) REFERENCES school_term_reports (id, school_id) ON UPDATE RESTRICT ON DELETE CASCADE,
        CONSTRAINT fk_school_term_report_documents_document FOREIGN KEY (document_id, school_id) REFERENCES documents (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_school_term_report_documents_linker FOREIGN KEY (linked_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL
    ) ENGINE=InnoDB");
}

function ame_ensure_guardian_attendance_followup_schema(): void
{
    $pdo = ame_db();
    $attendanceIndex = $pdo->query("SELECT 1 FROM information_schema.statistics
        WHERE table_schema = DATABASE() AND table_name = 'student_attendance' AND index_name = 'uq_student_attendance_id_school' LIMIT 1")->fetchColumn();
    if (!$attendanceIndex) $pdo->exec('ALTER TABLE student_attendance ADD UNIQUE KEY uq_student_attendance_id_school (id, school_id)');

    $columns = [
        'attendance_id' => 'BIGINT UNSIGNED NULL AFTER school_id',
        'message_type' => "ENUM('general', 'absence_explanation') NOT NULL DEFAULT 'general' AFTER attendance_id",
        'guardian_reply_read_at' => 'DATETIME NULL AFTER replied_at',
    ];
    foreach ($columns as $name => $definition) {
        $check = $pdo->prepare("SELECT 1 FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = 'guardian_messages' AND column_name = :column_name LIMIT 1");
        $check->execute(['column_name' => $name]);
        if (!$check->fetchColumn()) $pdo->exec('ALTER TABLE guardian_messages ADD COLUMN ' . $name . ' ' . $definition);
    }

    $indexes = [
        'uq_guardian_message_attendance' => 'UNIQUE KEY uq_guardian_message_attendance (guardian_user_id, attendance_id)',
        'idx_guardian_messages_guardian_reply_read' => 'KEY idx_guardian_messages_guardian_reply_read (guardian_user_id, guardian_reply_read_at)',
        'idx_guardian_messages_attendance' => 'KEY idx_guardian_messages_attendance (attendance_id, school_id)',
    ];
    foreach ($indexes as $name => $definition) {
        $check = $pdo->prepare("SELECT 1 FROM information_schema.statistics
            WHERE table_schema = DATABASE() AND table_name = 'guardian_messages' AND index_name = :index_name LIMIT 1");
        $check->execute(['index_name' => $name]);
        if (!$check->fetchColumn()) $pdo->exec('ALTER TABLE guardian_messages ADD ' . $definition);
    }

    $foreignKey = $pdo->query("SELECT 1 FROM information_schema.table_constraints
        WHERE constraint_schema = DATABASE() AND table_name = 'guardian_messages'
          AND constraint_name = 'fk_guardian_messages_attendance_school' AND constraint_type = 'FOREIGN KEY' LIMIT 1")->fetchColumn();
    if (!$foreignKey) {
        $pdo->exec('ALTER TABLE guardian_messages ADD CONSTRAINT fk_guardian_messages_attendance_school
            FOREIGN KEY (attendance_id, school_id) REFERENCES student_attendance (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT');
    }
}

function ame_ensure_school_directory_schema(): void
{
    $pdo = ame_db();
    $columns = [
        'fax_cell_phone' => 'VARCHAR(160) NULL AFTER email',
        'head_teacher_name' => 'VARCHAR(160) NULL AFTER fax_cell_phone',
        'head_teacher_phone' => 'VARCHAR(40) NULL AFTER head_teacher_name',
        'head_teacher_email' => 'VARCHAR(254) NULL AFTER head_teacher_phone',
        'deputy_head_name' => 'VARCHAR(240) NULL AFTER head_teacher_email',
        'deputy_head_phone' => 'VARCHAR(40) NULL AFTER deputy_head_name',
        'senior_leader_name' => 'VARCHAR(160) NULL AFTER deputy_head_phone',
        'senior_leader_phone' => 'VARCHAR(40) NULL AFTER senior_leader_name',
    ];
    $columnCheck = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = \'schools\' AND column_name = :column_name LIMIT 1');
    foreach ($columns as $name => $definition) {
        $columnCheck->execute(['column_name' => $name]);
        if (!$columnCheck->fetchColumn()) {
            $pdo->exec('ALTER TABLE schools ADD COLUMN ' . $name . ' ' . $definition);
        }
    }

    $schoolContacts = [
        ['code' => 'AME-PR-08', 'phone' => '2225 0279', 'fax_cell_phone' => '7605 2735', 'head_teacher_name' => 'Mrs Msibi', 'senior_leader_name' => 'B. Thwala', 'senior_leader_phone' => '7669 4547'],
        ['code' => 'AME-PR-03', 'phone' => '2431 7038', 'fax_cell_phone' => '7623 5044', 'head_teacher_name' => 'Mrs Mazibuko', 'deputy_head_name' => 'Rev Nonhlanhla Nxumalo-Dlamini'],
        ['code' => 'AME-PR-02', 'fax_cell_phone' => '7603 7787, 7612 9387', 'head_teacher_name' => 'Mrs Phyllis Dlamini', 'deputy_head_name' => 'Mr Simelane / Mrs Makhubu'],
        ['code' => 'AME-HS-01', 'phone' => '2505 5567', 'fax_cell_phone' => '7812 9712, 7607 2849', 'head_teacher_name' => 'Mr Lunch Simelane', 'deputy_head_name' => 'Ndlangamandla / Mwelase'],
        ['code' => 'AME-PR-07', 'fax_cell_phone' => '7658 7294', 'head_teacher_name' => 'Rev Africa Makhanya'],
        ['code' => 'AME-HS-02', 'fax_cell_phone' => '7604 4126', 'head_teacher_name' => 'Mr Gift Mndzebele'],
        ['code' => 'AME-PR-04', 'postal_address' => 'P.O. Box 1, Hluthi', 'email' => 'mantambeprimary@gmail.com', 'fax_cell_phone' => '7673 3807', 'deputy_head_name' => 'Rev Peggy Nxumalo'],
        ['code' => 'AME-PR-06', 'fax_cell_phone' => '7663 9880', 'head_teacher_name' => 'Nduduzo Nsibandze'],
        ['code' => 'AME-PR-05', 'fax_cell_phone' => '7605 6542', 'head_teacher_name' => 'Mrs Felicity Mamba'],
    ];
    $update = $pdo->prepare('UPDATE schools SET
        postal_address = COALESCE(NULLIF(postal_address, \'\'), :postal_address),
        email = COALESCE(NULLIF(email, \'\'), :email),
        phone = COALESCE(NULLIF(:phone, \'\'), NULLIF(phone, \'\')),
        fax_cell_phone = COALESCE(NULLIF(fax_cell_phone, \'\'), :fax_cell_phone),
        head_teacher_name = COALESCE(NULLIF(head_teacher_name, \'\'), :head_teacher_name),
        head_teacher_phone = COALESCE(NULLIF(head_teacher_phone, \'\'), :head_teacher_phone),
        deputy_head_name = COALESCE(NULLIF(deputy_head_name, \'\'), :deputy_head_name),
        deputy_head_phone = COALESCE(NULLIF(deputy_head_phone, \'\'), :deputy_head_phone),
        senior_leader_name = COALESCE(NULLIF(senior_leader_name, \'\'), :senior_leader_name),
        senior_leader_phone = COALESCE(NULLIF(senior_leader_phone, \'\'), :senior_leader_phone)
        WHERE code = :code');
    foreach ($schoolContacts as $contact) {
        $update->execute([
            'code' => $contact['code'],
            'postal_address' => $contact['postal_address'] ?? null,
            'email' => $contact['email'] ?? null,
            'phone' => $contact['phone'] ?? null,
            'fax_cell_phone' => $contact['fax_cell_phone'] ?? null,
            'head_teacher_name' => $contact['head_teacher_name'] ?? null,
            'head_teacher_phone' => $contact['head_teacher_phone'] ?? null,
            'deputy_head_name' => $contact['deputy_head_name'] ?? null,
            'deputy_head_phone' => $contact['deputy_head_phone'] ?? null,
            'senior_leader_name' => $contact['senior_leader_name'] ?? null,
            'senior_leader_phone' => $contact['senior_leader_phone'] ?? null,
        ]);
    }

    ame_ensure_mantambe_school_locations();
}

function ame_ensure_mantambe_school_locations(): void
{
    $pdo = ame_db();
    $schoolCount = $pdo->query("SELECT COUNT(*) FROM schools WHERE code IN ('AME-HS-02', 'AME-PR-04')")->fetchColumn();
    if ((int) $schoolCount === 0) {
        return;
    }

    $pdo->beginTransaction();
    try {
        $regionId = $pdo->query("SELECT id FROM regions WHERE code = 'SHI' LIMIT 1")->fetchColumn();
        if ($regionId === false) {
            throw new RuntimeException('The Shiselweni region is required to update Mantambe school locations.');
        }

        $constituencyName = 'Siselweni 1 Inkhundla';
        $constituencyLookup = $pdo->prepare('SELECT id FROM constituencies WHERE region_id = :region_id AND name = :name LIMIT 1');
        $constituencyLookup->execute(['region_id' => (int) $regionId, 'name' => $constituencyName]);
        $constituencyId = $constituencyLookup->fetchColumn();
        if ($constituencyId === false) {
            $insertConstituency = $pdo->prepare('INSERT INTO constituencies (region_id, code, name)
                VALUES (:region_id, :code, :name)
                ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)');
            $insertConstituency->execute([
                'region_id' => (int) $regionId,
                'code' => 'SHI-SIS-1',
                'name' => $constituencyName,
            ]);
            $constituencyLookup->execute(['region_id' => (int) $regionId, 'name' => $constituencyName]);
            $constituencyId = $constituencyLookup->fetchColumn();
        }
        if ($constituencyId === false) {
            throw new RuntimeException('Could not create the Siselweni 1 constituency for Mantambe schools.');
        }

        $updateSchools = $pdo->prepare("UPDATE schools
            SET region_id = :region_id, constituency_id = :constituency_id
            WHERE code IN ('AME-HS-02', 'AME-PR-04')
              AND (region_id <> :current_region_id OR constituency_id IS NULL OR constituency_id <> :current_constituency_id)");
        $updateSchools->execute([
            'region_id' => (int) $regionId,
            'constituency_id' => (int) $constituencyId,
            'current_region_id' => (int) $regionId,
            'current_constituency_id' => (int) $constituencyId,
        ]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function ame_ensure_staff_account_directory(): void
{
    $pdo = ame_db();
    $phoneColumn = $pdo->prepare('SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = \'staff_members\' AND column_name = \'phone_secondary\' LIMIT 1');
    $phoneColumn->execute();
    if (!$phoneColumn->fetchColumn()) {
        $pdo->exec('ALTER TABLE staff_members ADD COLUMN phone_secondary VARCHAR(40) NULL AFTER phone');
    }

    $accounts = $pdo->query("SELECT ua.school_id, u.id AS user_id, u.first_name, u.last_name, u.email, u.status,
            r.code AS role_code, r.name AS role_name, s.code AS school_code
        FROM user_assignments ua
        JOIN users u ON u.id = ua.user_id
        JOIN roles r ON r.id = ua.role_id
        JOIN schools s ON s.id = ua.school_id
        WHERE ua.is_active = 1 AND r.code IN ('PRINCIPAL', 'SECRETARY', 'BURSAR', 'TEACHER')
        ORDER BY s.name, u.id");
    $linkedCheck = $pdo->prepare('SELECT 1 FROM staff_members WHERE user_id = :user_id LIMIT 1');
    $matchingStaff = $pdo->prepare('SELECT id FROM staff_members
        WHERE school_id = :school_id AND user_id IS NULL
            AND LOWER(TRIM(first_name)) = LOWER(TRIM(:first_name))
            AND LOWER(TRIM(last_name)) = LOWER(TRIM(:last_name))
        ORDER BY (staff_category = :preferred_category) DESC, id
        LIMIT 1');
    $linkStaff = $pdo->prepare('UPDATE staff_members SET user_id = :user_id,
            staff_category = :staff_category,
            job_title = COALESCE(NULLIF(job_title, \'\'), :job_title),
            contact_email = COALESCE(NULLIF(contact_email, \'\'), :email)
        WHERE id = :staff_id AND school_id = :school_id AND user_id IS NULL');
    $staffNumberCheck = $pdo->prepare('SELECT 1 FROM staff_members
        WHERE school_id = :school_id AND staff_number = :staff_number LIMIT 1');
    $insertStaff = $pdo->prepare('INSERT INTO staff_members
        (school_id, user_id, staff_number, first_name, last_name, staff_category, job_title, contact_email, status)
        VALUES (:school_id, :user_id, :staff_number, :first_name, :last_name, :staff_category, :job_title, :email, :status)');

    foreach ($accounts->fetchAll() as $account) {
        $userId = (int) $account['user_id'];
        $schoolId = (int) $account['school_id'];
        $linkedCheck->execute(['user_id' => $userId]);
        if ($linkedCheck->fetchColumn()) {
            continue;
        }

        $staffCategory = $account['role_code'] === 'TEACHER' ? 'teaching' : 'non_teaching';
        $matchingStaff->execute([
            'school_id' => $schoolId,
            'first_name' => $account['first_name'],
            'last_name' => $account['last_name'],
            'preferred_category' => $staffCategory,
        ]);
        $staffId = $matchingStaff->fetchColumn();
        if ($staffId) {
            $linkStaff->execute([
                'user_id' => $userId,
                'staff_category' => $staffCategory,
                'job_title' => $account['role_name'],
                'email' => $account['email'],
                'staff_id' => (int) $staffId,
                'school_id' => $schoolId,
            ]);
            continue;
        }

        $staffNumber = 'ACCOUNT-' . $userId;
        $suffix = 1;
        do {
            $staffNumberCheck->execute(['school_id' => $schoolId, 'staff_number' => $staffNumber]);
            if (!$staffNumberCheck->fetchColumn()) {
                break;
            }
            $staffNumber = 'ACCOUNT-' . $userId . '-' . (++$suffix);
        } while (true);

        $insertStaff->execute([
            'school_id' => $schoolId,
            'user_id' => $userId,
            'staff_number' => $staffNumber,
            'first_name' => $account['first_name'],
            'last_name' => $account['last_name'],
            'staff_category' => $staffCategory,
            'job_title' => $account['role_name'],
            'email' => $account['email'],
            'status' => $account['status'] === 'active' ? 'active' : 'inactive',
        ]);
    }
}

function ame_ensure_school_assets_schema(): void
{
    $pdo = ame_db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS facility_maintenance (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        facility_id BIGINT UNSIGNED NOT NULL,
        maintenance_date DATE NOT NULL,
        description VARCHAR(1000) NOT NULL,
        status ENUM('planned', 'in_progress', 'completed') NOT NULL DEFAULT 'completed',
        cost DECIMAL(12, 2) NULL,
        recorded_by_user_id BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_facility_maintenance_facility_date (facility_id, maintenance_date),
        CONSTRAINT fk_facility_maintenance_facility FOREIGN KEY (facility_id) REFERENCES facilities (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_facility_maintenance_user FOREIGN KEY (recorded_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL,
        CONSTRAINT chk_facility_maintenance_cost CHECK (cost IS NULL OR cost >= 0)
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS facility_photos (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        facility_id BIGINT UNSIGNED NOT NULL,
        uploaded_by_user_id BIGINT UNSIGNED NULL,
        storage_key VARCHAR(100) NOT NULL,
        original_filename VARCHAR(255) NOT NULL,
        media_type VARCHAR(40) NOT NULL,
        file_size_bytes INT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_facility_photos_facility (facility_id, created_at),
        CONSTRAINT fk_facility_photos_facility FOREIGN KEY (facility_id) REFERENCES facilities (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_facility_photos_user FOREIGN KEY (uploaded_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS school_services (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        service_type ENUM('clinic', 'police') NOT NULL,
        name VARCHAR(160) NOT NULL,
        phone VARCHAR(40) NULL,
        address VARCHAR(500) NULL,
        latitude DECIMAL(10, 7) NOT NULL,
        longitude DECIMAL(10, 7) NOT NULL,
        created_by_user_id BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_school_services_type (service_type, school_id),
        CONSTRAINT fk_school_services_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_school_services_creator FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL,
        CONSTRAINT chk_school_services_latitude CHECK (latitude BETWEEN -90 AND 90),
        CONSTRAINT chk_school_services_longitude CHECK (longitude BETWEEN -180 AND 180)
    ) ENGINE=InnoDB");
}

function ame_ensure_school_meeting_schema(): void
{
    ame_db()->exec("CREATE TABLE IF NOT EXISTS school_meetings (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        title VARCHAR(160) NOT NULL,
        meeting_type VARCHAR(80) NOT NULL,
        term TINYINT UNSIGNED NULL,
        starts_at DATETIME NOT NULL,
        ends_at DATETIME NULL,
        venue VARCHAR(200) NOT NULL,
        agenda TEXT NULL,
        created_by_user_id BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_school_meetings_school_start (school_id, starts_at),
        CONSTRAINT fk_school_meetings_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_school_meetings_creator FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $termColumn = ame_db()->prepare('SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = \'school_meetings\' AND column_name = \'term\' LIMIT 1');
    $termColumn->execute();
    if (!$termColumn->fetchColumn()) {
        ame_db()->exec('ALTER TABLE school_meetings ADD COLUMN term TINYINT UNSIGNED NULL AFTER meeting_type');
    }
}

function ame_ensure_school_meeting_notification_schema(): void
{
    ame_db()->exec("CREATE TABLE IF NOT EXISTS school_meeting_notifications (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        meeting_id BIGINT UNSIGNED NOT NULL,
        recipient_user_id BIGINT UNSIGNED NOT NULL,
        notification_type ENUM('daily_8am', 'daily_10am', 'meeting_start') NOT NULL,
        reminder_date DATE NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_school_meeting_notification (meeting_id, recipient_user_id, notification_type, reminder_date),
        KEY idx_school_meeting_notifications_recipient_date (recipient_user_id, reminder_date, created_at),
        KEY idx_school_meeting_notifications_date (reminder_date),
        CONSTRAINT fk_school_meeting_notifications_meeting FOREIGN KEY (meeting_id) REFERENCES school_meetings (id) ON UPDATE RESTRICT ON DELETE CASCADE,
        CONSTRAINT fk_school_meeting_notifications_recipient FOREIGN KEY (recipient_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT
    ) ENGINE=InnoDB");
}

function ame_ensure_staff_reporting_schema(): void
{
    $pdo = ame_db();
    $columns = [
        'user_id' => 'BIGINT UNSIGNED NULL AFTER school_id',
        'subject' => 'VARCHAR(120) NULL AFTER job_title',
        'qualification' => 'VARCHAR(200) NULL AFTER subject',
        'phone' => 'VARCHAR(40) NULL AFTER qualification',
        'contact_email' => 'VARCHAR(254) NULL AFTER phone',
        'additional_subjects' => 'JSON NULL AFTER qualification',
        'contract_type' => "ENUM('temporary', 'permanent') NULL AFTER status",
        'contract_start_date' => 'DATE NULL AFTER contract_type',
        'contract_duration_months' => 'SMALLINT UNSIGNED NULL AFTER contract_start_date',
        'contract_end_date' => 'DATE NULL AFTER contract_duration_months',
        'retirement_date' => 'DATE NULL AFTER contract_end_date',
        'employment_history' => 'TEXT NULL AFTER retirement_date',
    ];
    foreach ($columns as $name => $definition) {
        $check = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = \'staff_members\' AND column_name = :column_name LIMIT 1');
        $check->execute(['column_name' => $name]);
        if (!$check->fetchColumn()) {
            $pdo->exec('ALTER TABLE staff_members ADD COLUMN ' . $name . ' ' . $definition);
        }
    }

    $indexes = [
        'uq_staff_members_user' => 'UNIQUE KEY uq_staff_members_user (user_id)',
        'uq_staff_members_id_school' => 'UNIQUE KEY uq_staff_members_id_school (id, school_id)',
    ];
    foreach ($indexes as $name => $definition) {
        $check = $pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = \'staff_members\' AND index_name = :index_name LIMIT 1');
        $check->execute(['index_name' => $name]);
        if (!$check->fetchColumn()) $pdo->exec('ALTER TABLE staff_members ADD ' . $definition);
    }

    $pdo->exec("INSERT INTO roles (code, name, description, is_system_role) VALUES ('TEACHER', 'Teacher', 'Class-level learner count reporting within assigned school scope.', 1) ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description)");

    $pdo->exec("CREATE TABLE IF NOT EXISTS class_enrolment_reports (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        staff_member_id BIGINT UNSIGNED NOT NULL,
        academic_year_id BIGINT UNSIGNED NOT NULL,
        term TINYINT UNSIGNED NOT NULL,
        class_name VARCHAR(80) NOT NULL,
        subject VARCHAR(120) NULL,
        student_count SMALLINT UNSIGNED NOT NULL,
        submitted_by_user_id BIGINT UNSIGNED NOT NULL,
        submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_class_report_teacher_class_period (staff_member_id, academic_year_id, term, class_name),
        KEY idx_class_reports_school_period (school_id, academic_year_id, term),
        CONSTRAINT fk_class_reports_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_class_reports_staff_school FOREIGN KEY (staff_member_id, school_id) REFERENCES staff_members (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_class_reports_year_school FOREIGN KEY (academic_year_id, school_id) REFERENCES academic_years (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_class_reports_submitter FOREIGN KEY (submitted_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT chk_class_reports_term CHECK (term BETWEEN 1 AND 3),
        CONSTRAINT chk_class_reports_count CHECK (student_count <= 500)
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS teacher_class_roster (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        staff_member_id BIGINT UNSIGNED NOT NULL,
        academic_year_id BIGINT UNSIGNED NOT NULL,
        term TINYINT UNSIGNED NOT NULL,
        class_name VARCHAR(80) NOT NULL,
        subject VARCHAR(120) NULL,
        student_id BIGINT UNSIGNED NULL,
        student_name VARCHAR(120) NOT NULL,
        submitted_by_user_id BIGINT UNSIGNED NOT NULL,
        submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_teacher_class_roster_student_period (staff_member_id, academic_year_id, term, class_name, subject, student_id),
        KEY idx_teacher_class_roster_school (school_id, academic_year_id, term, class_name),
        KEY idx_teacher_class_roster_student_school (student_id, school_id),
        CONSTRAINT fk_teacher_roster_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_teacher_roster_staff FOREIGN KEY (staff_member_id, school_id) REFERENCES staff_members (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_teacher_roster_year FOREIGN KEY (academic_year_id, school_id) REFERENCES academic_years (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_teacher_roster_student_school FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_teacher_roster_submitter FOREIGN KEY (submitted_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT chk_teacher_roster_term CHECK (term BETWEEN 1 AND 3)
    ) ENGINE=InnoDB");

    $rosterColumns = $pdo->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'teacher_class_roster' AND column_name = 'student_id' LIMIT 1");
    $rosterColumns->execute();
    if (!$rosterColumns->fetchColumn()) {
        $pdo->exec('ALTER TABLE teacher_class_roster ADD COLUMN student_id BIGINT UNSIGNED NULL AFTER subject');
    }
    $rosterIndexes = $pdo->prepare("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'teacher_class_roster' AND index_name = 'uq_teacher_class_roster' LIMIT 1");
    $rosterIndexes->execute();
    if ($rosterIndexes->fetchColumn()) {
        $pdo->exec('ALTER TABLE teacher_class_roster DROP INDEX uq_teacher_class_roster');
    }
    $rosterIndexes = $pdo->prepare("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'teacher_class_roster' AND index_name = 'uq_teacher_class_roster_student' LIMIT 1");
    $rosterIndexes->execute();
    if ($rosterIndexes->fetchColumn()) {
        $pdo->exec('ALTER TABLE teacher_class_roster DROP INDEX uq_teacher_class_roster_student');
    }
    $rosterIndexes = $pdo->prepare("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'teacher_class_roster' AND index_name = 'idx_teacher_class_roster_student_school' LIMIT 1");
    $rosterIndexes->execute();
    if (!$rosterIndexes->fetchColumn()) {
        $pdo->exec('ALTER TABLE teacher_class_roster ADD KEY idx_teacher_class_roster_student_school (student_id, school_id)');
    }
    $rosterIndexes = $pdo->prepare("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'teacher_class_roster' AND index_name = 'idx_teacher_class_roster_student_period' LIMIT 1");
    $rosterIndexes->execute();
    if (!$rosterIndexes->fetchColumn()) {
        $pdo->exec('ALTER TABLE teacher_class_roster ADD KEY idx_teacher_class_roster_student_period (staff_member_id, academic_year_id, term, class_name, subject, student_id)');
    }
    $rosterForeignKeys = $pdo->prepare("SELECT 1 FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'teacher_class_roster' AND constraint_name = 'fk_teacher_roster_student_school' AND constraint_type = 'FOREIGN KEY' LIMIT 1");
    $rosterForeignKeys->execute();
    if (!$rosterForeignKeys->fetchColumn()) {
        $pdo->exec('ALTER TABLE teacher_class_roster ADD CONSTRAINT fk_teacher_roster_student_school FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT');
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS academic_report_cards (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        student_id BIGINT UNSIGNED NOT NULL,
        academic_year_id BIGINT UNSIGNED NOT NULL,
        term TINYINT UNSIGNED NOT NULL,
        class_name VARCHAR(80) NOT NULL,
        overall_average DECIMAL(5,2) NULL,
        class_rank SMALLINT UNSIGNED NULL,
        grade CHAR(2) NULL,
        descriptor VARCHAR(80) NULL,
        promotion_status ENUM('pending', 'promoted', 'requires_review') NOT NULL DEFAULT 'pending',
        verification_code CHAR(64) NOT NULL,
        status ENUM('draft', 'submitted', 'approved', 'returned') NOT NULL DEFAULT 'draft',
        submitted_by_user_id BIGINT UNSIGNED NULL,
        approved_by_user_id BIGINT UNSIGNED NULL,
        approved_at TIMESTAMP NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_academic_report_card (student_id, academic_year_id, term),
        UNIQUE KEY uq_academic_report_verification (verification_code),
        KEY idx_academic_report_school_term (school_id, academic_year_id, term),
        CONSTRAINT fk_academic_report_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_academic_report_student_school FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_academic_report_year_school FOREIGN KEY (academic_year_id, school_id) REFERENCES academic_years (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_academic_report_submitter FOREIGN KEY (submitted_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL,
        CONSTRAINT fk_academic_report_approver FOREIGN KEY (approved_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL,
        CONSTRAINT chk_academic_report_term CHECK (term BETWEEN 1 AND 3),
        CONSTRAINT chk_academic_report_average CHECK (overall_average IS NULL OR (overall_average BETWEEN 0 AND 100))
    ) ENGINE=InnoDB");

    $pdo->exec("CREATE TABLE IF NOT EXISTS student_attendance (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        staff_member_id BIGINT UNSIGNED NOT NULL,
        academic_year_id BIGINT UNSIGNED NOT NULL,
        term TINYINT UNSIGNED NOT NULL,
        class_name VARCHAR(80) NOT NULL,
        subject VARCHAR(120) NULL,
        student_id BIGINT UNSIGNED NULL,
        student_name VARCHAR(120) NOT NULL,
        attendance_date DATE NOT NULL,
        status ENUM('present', 'absent', 'late', 'excused') NOT NULL,
        note VARCHAR(500) NULL,
        submitted_by_user_id BIGINT UNSIGNED NOT NULL,
        submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_student_attendance_student_period (student_id, school_id, academic_year_id, term, attendance_date),
        KEY idx_student_attendance_school_date (school_id, attendance_date),
        CONSTRAINT fk_student_attendance_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_student_attendance_student_school FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_student_attendance_staff FOREIGN KEY (staff_member_id, school_id) REFERENCES staff_members (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_student_attendance_year FOREIGN KEY (academic_year_id, school_id) REFERENCES academic_years (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_student_attendance_submitter FOREIGN KEY (submitted_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT chk_student_attendance_term CHECK (term BETWEEN 1 AND 3)
    ) ENGINE=InnoDB");

    $pdo->exec("CREATE TABLE IF NOT EXISTS learner_support_notes (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        staff_member_id BIGINT UNSIGNED NULL,
        academic_year_id BIGINT UNSIGNED NOT NULL,
        term TINYINT UNSIGNED NOT NULL,
        class_name VARCHAR(80) NOT NULL,
        subject VARCHAR(120) NULL,
        student_id BIGINT UNSIGNED NULL,
        student_name VARCHAR(120) NOT NULL,
        note_type ENUM('academic', 'behaviour', 'welfare', 'attendance', 'other') NOT NULL DEFAULT 'academic',
        note VARCHAR(1000) NOT NULL,
        intervention_type ENUM('remedial_lesson', 'parent_meeting', 'counseling_referral', 'bursary_referral', 'attendance_plan', 'other') NOT NULL DEFAULT 'other',
        action_taken VARCHAR(1000) NULL,
        assigned_to_staff_member_id BIGINT UNSIGNED NULL,
        follow_up_date DATE NULL,
        status ENUM('open', 'in_progress', 'resolved') NOT NULL DEFAULT 'open',
        outcome ENUM('pending', 'improved', 'no_change', 'declined', 'referred') NOT NULL DEFAULT 'pending',
        baseline_mark_average DECIMAL(5,2) NULL,
        baseline_attendance_rate DECIMAL(5,2) NULL,
        baseline_captured_at DATETIME NULL,
        submitted_by_user_id BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_support_notes_id_school (id, school_id),
        KEY idx_support_notes_school_student (school_id, student_name),
        KEY idx_support_notes_student (student_id, school_id, status),
        KEY idx_support_notes_follow_up (school_id, follow_up_date, status),
        KEY idx_support_notes_assignee (assigned_to_staff_member_id, school_id, status),
        CONSTRAINT fk_support_notes_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_support_notes_student_school FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_support_notes_staff FOREIGN KEY (staff_member_id, school_id) REFERENCES staff_members (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_support_notes_assignee_school FOREIGN KEY (assigned_to_staff_member_id, school_id) REFERENCES staff_members (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_support_notes_year FOREIGN KEY (academic_year_id, school_id) REFERENCES academic_years (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_support_notes_submitter FOREIGN KEY (submitted_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT chk_support_notes_term CHECK (term BETWEEN 1 AND 3)
    ) ENGINE=InnoDB");

    $pdo->exec("CREATE TABLE IF NOT EXISTS learner_support_case_reviews (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        learner_support_note_id BIGINT UNSIGNED NOT NULL,
        student_id BIGINT UNSIGNED NULL,
        reviewer_user_id BIGINT UNSIGNED NOT NULL,
        status_after ENUM('open', 'in_progress', 'resolved') NOT NULL,
        outcome ENUM('pending', 'improved', 'no_change', 'declined', 'referred') NOT NULL,
        review_note VARCHAR(1000) NOT NULL,
        baseline_mark_average DECIMAL(5,2) NULL,
        review_mark_average DECIMAL(5,2) NULL,
        baseline_attendance_rate DECIMAL(5,2) NULL,
        review_attendance_rate DECIMAL(5,2) NULL,
        reviewed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_support_case_reviews_note (learner_support_note_id, school_id, reviewed_at),
        KEY idx_support_case_reviews_student (student_id, school_id, reviewed_at)
    ) ENGINE=InnoDB");

    $pdo->exec("CREATE TABLE IF NOT EXISTS teacher_student_marks (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        staff_member_id BIGINT UNSIGNED NOT NULL,
        academic_year_id BIGINT UNSIGNED NOT NULL,
        term TINYINT UNSIGNED NOT NULL,
        class_name VARCHAR(80) NOT NULL,
        subject VARCHAR(120) NULL,
        assessment_type ENUM('test', 'exam') NOT NULL DEFAULT 'test',
        assessment_number TINYINT UNSIGNED NOT NULL DEFAULT 1,
        student_id BIGINT UNSIGNED NULL,
        student_name VARCHAR(120) NOT NULL,
        mark SMALLINT UNSIGNED NOT NULL,
        submitted_by_user_id BIGINT UNSIGNED NOT NULL,
        submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_teacher_student_marks_student_period (student_id, school_id, academic_year_id, term, class_name, subject),
        KEY idx_teacher_student_marks_school_year_term (school_id, academic_year_id, term),
        CONSTRAINT fk_teacher_marks_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_teacher_marks_student_school FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_teacher_marks_staff_school FOREIGN KEY (staff_member_id, school_id) REFERENCES staff_members (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_teacher_marks_year_school FOREIGN KEY (academic_year_id, school_id) REFERENCES academic_years (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_teacher_marks_submitter FOREIGN KEY (submitted_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT chk_teacher_marks_term CHECK (term BETWEEN 1 AND 3),
        CONSTRAINT chk_teacher_marks_value CHECK (mark BETWEEN 0 AND 100)
    ) ENGINE=InnoDB");

    $learnerRecordColumns = [
        'student_attendance' => [
            'student_id' => 'BIGINT UNSIGNED NULL AFTER subject',
        ],
        'teacher_student_marks' => [
            'student_id' => 'BIGINT UNSIGNED NULL AFTER student_name',
        ],
        'learner_support_notes' => [
            'student_id' => 'BIGINT UNSIGNED NULL AFTER subject',
            'intervention_type' => "ENUM('remedial_lesson', 'parent_meeting', 'counseling_referral', 'bursary_referral', 'attendance_plan', 'other') NOT NULL DEFAULT 'other' AFTER note",
            'action_taken' => 'VARCHAR(1000) NULL AFTER intervention_type',
            'assigned_to_staff_member_id' => 'BIGINT UNSIGNED NULL AFTER action_taken',
            'outcome' => "ENUM('pending', 'improved', 'no_change', 'declined', 'referred') NOT NULL DEFAULT 'pending' AFTER status",
            'baseline_mark_average' => 'DECIMAL(5,2) NULL AFTER outcome',
            'baseline_attendance_rate' => 'DECIMAL(5,2) NULL AFTER baseline_mark_average',
            'baseline_captured_at' => 'DATETIME NULL AFTER baseline_attendance_rate',
        ],
    ];
    foreach ($learnerRecordColumns as $table => $columns) {
        foreach ($columns as $name => $definition) {
            $exists = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :table_name AND column_name = :column_name LIMIT 1');
            $exists->execute(['table_name' => $table, 'column_name' => $name]);
            if (!$exists->fetchColumn()) {
                $pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $name . ' ' . $definition);
            }
        }
    }

    $reportSubject = $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'class_enrolment_reports' AND column_name = 'subject' LIMIT 1")->fetchColumn();
    if (!$reportSubject) $pdo->exec('ALTER TABLE class_enrolment_reports ADD COLUMN subject VARCHAR(120) NULL AFTER class_name');

    $markColumns = [
        'subject' => 'VARCHAR(120) NULL AFTER class_name',
        'assessment_type' => "ENUM('test', 'exam') NOT NULL DEFAULT 'test' AFTER subject",
        'assessment_number' => 'TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER assessment_type',
    ];
    foreach ($markColumns as $name => $definition) {
        $exists = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = \'teacher_student_marks\' AND column_name = :name LIMIT 1');
        $exists->execute(['name' => $name]);
        if (!$exists->fetchColumn()) $pdo->exec('ALTER TABLE teacher_student_marks ADD COLUMN ' . $name . ' ' . $definition);
    }

    $oldMarksIndex = $pdo->query("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'teacher_student_marks' AND index_name = 'uq_teacher_student_marks' LIMIT 1")->fetchColumn();
    if ($oldMarksIndex) $pdo->exec('ALTER TABLE teacher_student_marks DROP INDEX uq_teacher_student_marks');
    $assessmentIndex = $pdo->query("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'teacher_student_marks' AND index_name = 'uq_teacher_student_marks_assessment' LIMIT 1")->fetchColumn();
    if ($assessmentIndex) $pdo->exec('ALTER TABLE teacher_student_marks DROP INDEX uq_teacher_student_marks_assessment');
    $attendanceIndex = $pdo->query("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'student_attendance' AND index_name = 'uq_student_attendance' LIMIT 1")->fetchColumn();
    if ($attendanceIndex) $pdo->exec('ALTER TABLE student_attendance DROP INDEX uq_student_attendance');

    $learnerIndexes = [
        'teacher_student_marks' => [
            'idx_teacher_student_marks_student_period' => 'KEY idx_teacher_student_marks_student_period (student_id, school_id, academic_year_id, term, class_name, subject)',
        ],
        'student_attendance' => [
            'idx_student_attendance_student_period' => 'KEY idx_student_attendance_student_period (student_id, school_id, academic_year_id, term, attendance_date)',
        ],
        'learner_support_notes' => [
            'uq_support_notes_id_school' => 'UNIQUE KEY uq_support_notes_id_school (id, school_id)',
            'idx_support_notes_student' => 'KEY idx_support_notes_student (student_id, school_id, status)',
            'idx_support_notes_assignee' => 'KEY idx_support_notes_assignee (assigned_to_staff_member_id, school_id, status)',
        ],
    ];
    foreach ($learnerIndexes as $table => $indexes) {
        foreach ($indexes as $name => $definition) {
            $exists = $pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = :table_name AND index_name = :index_name LIMIT 1');
            $exists->execute(['table_name' => $table, 'index_name' => $name]);
            if (!$exists->fetchColumn()) {
                $pdo->exec('ALTER TABLE ' . $table . ' ADD ' . $definition);
            }
        }
    }

    $learnerForeignKeys = [
        'student_attendance' => ['fk_student_attendance_student_school' => 'FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT'],
        'teacher_student_marks' => ['fk_teacher_marks_student_school' => 'FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT'],
        'learner_support_notes' => [
            'fk_support_notes_student_school' => 'FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT',
            'fk_support_notes_assignee_school' => 'FOREIGN KEY (assigned_to_staff_member_id, school_id) REFERENCES staff_members (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT',
        ],
        'learner_support_case_reviews' => [
            'fk_support_case_reviews_school' => 'FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT',
            'fk_support_case_reviews_case_school' => 'FOREIGN KEY (learner_support_note_id, school_id) REFERENCES learner_support_notes (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT',
            'fk_support_case_reviews_student_school' => 'FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT',
            'fk_support_case_reviews_reviewer' => 'FOREIGN KEY (reviewer_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT',
        ],
    ];
    foreach ($learnerForeignKeys as $table => $foreignKeys) {
        foreach ($foreignKeys as $name => $definition) {
            $exists = $pdo->prepare('SELECT 1 FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = :table_name AND constraint_name = :constraint_name AND constraint_type = \'FOREIGN KEY\' LIMIT 1');
            $exists->execute(['table_name' => $table, 'constraint_name' => $name]);
            if (!$exists->fetchColumn()) {
                $pdo->exec('ALTER TABLE ' . $table . ' ADD CONSTRAINT ' . $name . ' ' . $definition);
            }
        }
    }

    $pdo->exec("UPDATE teacher_student_marks t JOIN staff_members sm ON sm.id = t.staff_member_id AND sm.school_id = t.school_id SET t.subject = sm.subject WHERE t.subject IS NULL AND sm.subject IS NOT NULL");

    $pdo->exec("INSERT INTO teacher_class_roster (school_id, staff_member_id, academic_year_id, term, class_name, subject, student_id, student_name, submitted_by_user_id)
        SELECT DISTINCT t.school_id, t.staff_member_id, t.academic_year_id, t.term, t.class_name, COALESCE(t.subject, sm.subject), matched.student_id, t.student_name, t.submitted_by_user_id
        FROM teacher_student_marks t
        JOIN staff_members sm ON sm.id = t.staff_member_id AND sm.school_id = t.school_id
        LEFT JOIN (
            SELECT school_id, LOWER(TRIM(CONCAT(first_name, ' ', last_name))) AS full_name, MIN(id) AS student_id
            FROM students
            GROUP BY school_id, LOWER(TRIM(CONCAT(first_name, ' ', last_name)))
            HAVING COUNT(*) = 1
        ) matched ON matched.school_id = t.school_id AND matched.full_name = LOWER(TRIM(t.student_name))
        WHERE NOT EXISTS (
            SELECT 1 FROM teacher_class_roster existing
            WHERE existing.staff_member_id = t.staff_member_id
              AND existing.academic_year_id = t.academic_year_id
              AND existing.term = t.term
              AND existing.class_name = t.class_name
              AND COALESCE(existing.subject, '') = COALESCE(t.subject, sm.subject, '')
              AND existing.student_name = t.student_name
        )");
    $pdo->exec("UPDATE teacher_class_roster r
        JOIN (
            SELECT school_id, LOWER(TRIM(CONCAT(first_name, ' ', last_name))) AS full_name, MIN(id) AS student_id
            FROM students
            GROUP BY school_id, LOWER(TRIM(CONCAT(first_name, ' ', last_name)))
            HAVING COUNT(*) = 1
        ) matched ON matched.school_id = r.school_id AND matched.full_name = LOWER(TRIM(r.student_name))
        SET r.student_id = matched.student_id
        WHERE r.student_id IS NULL");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ame_schema_migrations (
        migration_key VARCHAR(120) NOT NULL,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (migration_key)
    ) ENGINE=InnoDB");
    $learnerLinkMigration = '2026_11_learner_record_links_and_support_workflow';
    $migrationCheck = $pdo->prepare('SELECT 1 FROM ame_schema_migrations WHERE migration_key = :migration_key LIMIT 1');
    $migrationCheck->execute(['migration_key' => $learnerLinkMigration]);
    if (!$migrationCheck->fetchColumn()) {
        $pdo->exec("UPDATE teacher_student_marks m
            JOIN (
                SELECT school_id, staff_member_id, academic_year_id, term, class_name, COALESCE(subject, '') AS subject_key,
                    LOWER(TRIM(student_name)) AS normalized_name, MIN(student_id) AS student_id
                FROM teacher_class_roster
                WHERE student_id IS NOT NULL
                GROUP BY school_id, staff_member_id, academic_year_id, term, class_name, COALESCE(subject, ''), LOWER(TRIM(student_name))
                HAVING COUNT(DISTINCT student_id) = 1
            ) linked ON linked.school_id = m.school_id AND linked.staff_member_id = m.staff_member_id
                AND linked.academic_year_id = m.academic_year_id AND linked.term = m.term
                AND linked.class_name = m.class_name AND linked.subject_key = COALESCE(m.subject, '')
                AND linked.normalized_name = LOWER(TRIM(m.student_name))
            SET m.student_id = linked.student_id
            WHERE m.student_id IS NULL");
        $pdo->exec("UPDATE student_attendance a
            JOIN (
                SELECT school_id, staff_member_id, academic_year_id, term, class_name, COALESCE(subject, '') AS subject_key,
                    LOWER(TRIM(student_name)) AS normalized_name, MIN(student_id) AS student_id
                FROM teacher_class_roster
                WHERE student_id IS NOT NULL
                GROUP BY school_id, staff_member_id, academic_year_id, term, class_name, COALESCE(subject, ''), LOWER(TRIM(student_name))
                HAVING COUNT(DISTINCT student_id) = 1
            ) linked ON linked.school_id = a.school_id AND linked.staff_member_id = a.staff_member_id
                AND linked.academic_year_id = a.academic_year_id AND linked.term = a.term
                AND linked.class_name = a.class_name AND linked.subject_key = COALESCE(a.subject, '')
                AND linked.normalized_name = LOWER(TRIM(a.student_name))
            SET a.student_id = linked.student_id
            WHERE a.student_id IS NULL");
        $pdo->exec("UPDATE learner_support_notes n
            JOIN (
                SELECT school_id, LOWER(TRIM(CONCAT(first_name, ' ', last_name))) AS full_name, MIN(id) AS student_id
                FROM students
                GROUP BY school_id, LOWER(TRIM(CONCAT(first_name, ' ', last_name)))
                HAVING COUNT(*) = 1
            ) linked ON linked.school_id = n.school_id AND linked.full_name = LOWER(TRIM(n.student_name))
            SET n.student_id = linked.student_id
            WHERE n.student_id IS NULL");
        $pdo->exec("UPDATE learner_support_notes
            SET assigned_to_staff_member_id = staff_member_id
            WHERE assigned_to_staff_member_id IS NULL AND staff_member_id IS NOT NULL");
        $migrationInsert = $pdo->prepare('INSERT IGNORE INTO ame_schema_migrations (migration_key) VALUES (:migration_key)');
        $migrationInsert->execute(['migration_key' => $learnerLinkMigration]);
    }
}

function ame_sync_teacher_student(
    PDO $pdo,
    int $schoolId,
    string $studentNumber,
    string $studentName,
    int $academicYearId,
    int $term,
    string $className,
    ?string $firstName = null,
    ?string $lastName = null
): array {
    $studentNumber = trim($studentNumber);
    $studentName = trim(preg_replace('/\s+/', ' ', $studentName) ?? '');
    $firstName = trim((string) $firstName);
    $lastName = trim((string) $lastName);

    if ($studentName === '' || strlen($studentName) > 120) {
        throw new InvalidArgumentException('Enter a valid student name.');
    }

    if ($studentNumber === '') {
        $findByName = $pdo->prepare("SELECT id, student_number, status FROM students WHERE school_id = :school_id AND LOWER(TRIM(CONCAT(first_name, ' ', last_name))) = LOWER(:student_name) ORDER BY id LIMIT 2");
        $findByName->execute(['school_id' => $schoolId, 'student_name' => $studentName]);
        $matches = $findByName->fetchAll();
        if (count($matches) !== 1 || $matches[0]['status'] !== 'active') {
            throw new DomainException(count($matches) > 1
                ? 'More than one learner has this exact name. Enter the student number to identify the right learner.'
                : 'No single active learner matches this exact name. Enter the student number to add or identify the learner.');
        }
        $studentId = (int) $matches[0]['id'];
        $studentNumber = (string) $matches[0]['student_number'];
    } else {
        if (strlen($studentNumber) > 60) {
            throw new InvalidArgumentException('Student number must be 60 characters or fewer.');
        }
        if (($firstName === '') !== ($lastName === '')) {
            throw new InvalidArgumentException('Provide a first and last name for the learner.');
        }

        $findByNumber = $pdo->prepare('SELECT id FROM students WHERE school_id = :school_id AND student_number = :student_number LIMIT 1');
        $findByNumber->execute(['school_id' => $schoolId, 'student_number' => $studentNumber]);
        $studentId = (int) $findByNumber->fetchColumn();
        if ($studentId > 0) {
            if ($firstName !== '' && $lastName !== '') {
                if (strlen($firstName) > 100 || strlen($lastName) > 100) {
                    throw new InvalidArgumentException('First and last names must be 100 characters or fewer.');
                }
                $updateStudent = $pdo->prepare("UPDATE students SET first_name = :first_name, last_name = :last_name, status = 'active' WHERE id = :id AND school_id = :school_id");
                $updateStudent->execute(['first_name' => $firstName, 'last_name' => $lastName, 'id' => $studentId, 'school_id' => $schoolId]);
            } else {
                $pdo->prepare("UPDATE students SET status = 'active' WHERE id = :id AND school_id = :school_id")->execute(['id' => $studentId, 'school_id' => $schoolId]);
            }
        } else {
            if ($firstName === '' && $lastName === '') {
                $nameParts = preg_split('/\s+/', $studentName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $lastName = array_pop($nameParts) ?: '';
                $firstName = implode(' ', $nameParts);
            }
            if ($firstName === '' || $lastName === '' || strlen($firstName) > 100 || strlen($lastName) > 100) {
                throw new InvalidArgumentException('Provide a first and last name for the learner.');
            }
            $insertStudent = $pdo->prepare("INSERT INTO students (school_id, student_number, first_name, last_name, status) VALUES (:school_id, :student_number, :first_name, :last_name, 'active')");
            $insertStudent->execute(['school_id' => $schoolId, 'student_number' => $studentNumber, 'first_name' => $firstName, 'last_name' => $lastName]);
            $studentId = (int) $pdo->lastInsertId();
        }
    }

    $enrolment = $pdo->prepare("INSERT INTO enrolments (school_id, student_id, academic_year_id, term, grade_or_class, enrolment_status)
        VALUES (:school_id, :student_id, :year_id, :term, :class_name, 'enrolled')
        ON DUPLICATE KEY UPDATE grade_or_class = VALUES(grade_or_class), enrolment_status = 'enrolled'");
    $enrolment->execute([
        'school_id' => $schoolId,
        'student_id' => $studentId,
        'year_id' => $academicYearId,
        'term' => $term,
        'class_name' => $className,
    ]);

    return ['student_id' => $studentId, 'student_number' => $studentNumber];
}

function ame_save_teacher_class_roster(
    PDO $pdo,
    int $schoolId,
    int $staffId,
    int $academicYearId,
    int $term,
    string $className,
    ?string $subject,
    int $studentId,
    string $studentName,
    int $userId
): void {
    $find = $pdo->prepare('SELECT id FROM teacher_class_roster
        WHERE school_id = :school_id AND staff_member_id = :staff_id AND academic_year_id = :year_id
          AND term = :term AND class_name = :class_name AND subject <=> :subject AND student_id = :student_id
        ORDER BY id LIMIT 1');
    $find->execute([
        'school_id' => $schoolId,
        'staff_id' => $staffId,
        'year_id' => $academicYearId,
        'term' => $term,
        'class_name' => $className,
        'subject' => $subject,
        'student_id' => $studentId,
    ]);
    $rosterId = (int) $find->fetchColumn();
    if ($rosterId > 0) {
        $update = $pdo->prepare('UPDATE teacher_class_roster SET student_name = :student_name, submitted_by_user_id = :user_id, submitted_at = CURRENT_TIMESTAMP WHERE id = :id');
        $update->execute(['student_name' => $studentName, 'user_id' => $userId, 'id' => $rosterId]);
        return;
    }
    $findStudentByName = $pdo->prepare("SELECT id FROM students
        WHERE school_id = ? AND LOWER(TRIM(CONCAT(first_name, ' ', last_name))) = LOWER(TRIM(?))
        ORDER BY id LIMIT 2");
    $findStudentByName->execute([$schoolId, $studentName]);
    $nameMatches = $findStudentByName->fetchAll(PDO::FETCH_COLUMN);
    if (count($nameMatches) === 1 && (int) $nameMatches[0] === $studentId) {
        $findLegacy = $pdo->prepare('SELECT id FROM teacher_class_roster
            WHERE school_id = :school_id AND staff_member_id = :staff_id AND academic_year_id = :year_id
              AND term = :term AND class_name = :class_name AND subject <=> :subject AND student_id IS NULL
              AND LOWER(TRIM(student_name)) = LOWER(TRIM(:student_name))
            ORDER BY id LIMIT 2');
        $findLegacy->execute([
            'school_id' => $schoolId,
            'staff_id' => $staffId,
            'year_id' => $academicYearId,
            'term' => $term,
            'class_name' => $className,
            'subject' => $subject,
            'student_name' => $studentName,
        ]);
        $legacyRosterIds = $findLegacy->fetchAll(PDO::FETCH_COLUMN);
        if (count($legacyRosterIds) === 1) {
            $update = $pdo->prepare('UPDATE teacher_class_roster
                SET student_id = :student_id, student_name = :student_name, submitted_by_user_id = :user_id, submitted_at = CURRENT_TIMESTAMP
                WHERE id = :id AND school_id = :school_id');
            $update->execute([
                'student_id' => $studentId,
                'student_name' => $studentName,
                'user_id' => $userId,
                'id' => (int) $legacyRosterIds[0],
                'school_id' => $schoolId,
            ]);
            return;
        }
    }
    $insert = $pdo->prepare('INSERT INTO teacher_class_roster (school_id, staff_member_id, academic_year_id, term, class_name, subject, student_id, student_name, submitted_by_user_id)
        VALUES (:school_id, :staff_id, :year_id, :term, :class_name, :subject, :student_id, :student_name, :user_id)');
    $insert->execute([
        'school_id' => $schoolId,
        'staff_id' => $staffId,
        'year_id' => $academicYearId,
        'term' => $term,
        'class_name' => $className,
        'subject' => $subject,
        'student_id' => $studentId,
        'student_name' => $studentName,
        'user_id' => $userId,
    ]);
}

function ame_ensure_account_security_schema(): void
{
    $pdo = ame_db();
    $column = $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'must_change_password' LIMIT 1")->fetchColumn();
    if (!$column) {
        $pdo->exec('ALTER TABLE users ADD COLUMN must_change_password BOOLEAN NOT NULL DEFAULT FALSE AFTER status');
    }
}

function ame_ensure_financial_transaction_description_schema(): void
{
    $pdo = ame_db();
    $nullable = $pdo->query("SELECT is_nullable FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'financial_transactions' AND column_name = 'description' LIMIT 1")->fetchColumn();
    if ($nullable !== 'YES') {
        return;
    }

    $pdo->exec("UPDATE financial_transactions SET description = 'Description not recorded' WHERE description IS NULL OR TRIM(description) = ''");
    $pdo->exec('ALTER TABLE financial_transactions MODIFY description VARCHAR(500) NOT NULL');
}

function ame_ensure_phase4_workflow_schema(): void
{
    $pdo = ame_db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS school_charge_schedules (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        academic_year_id BIGINT UNSIGNED NOT NULL,
        charge_type ENUM('approved_non_tuition', 'construction_contribution') NOT NULL,
        name VARCHAR(160) NOT NULL,
        amount DECIMAL(14, 2) NOT NULL,
        approval_reference VARCHAR(160) NOT NULL,
        status ENUM('draft', 'approved', 'closed') NOT NULL DEFAULT 'draft',
        created_by_user_id BIGINT UNSIGNED NOT NULL,
        approved_by_user_id BIGINT UNSIGNED NULL,
        approved_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_school_charge_schedules_id_school (id, school_id),
        UNIQUE KEY uq_school_charge_schedules_name (school_id, academic_year_id, charge_type, name),
        KEY idx_school_charge_schedules_year_status (school_id, academic_year_id, status),
        CONSTRAINT fk_school_charge_schedules_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_school_charge_schedules_year FOREIGN KEY (academic_year_id, school_id) REFERENCES academic_years (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_school_charge_schedules_creator FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_school_charge_schedules_approver FOREIGN KEY (approved_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT chk_school_charge_schedules_amount CHECK (amount > 0)
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS learner_charges (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        schedule_id BIGINT UNSIGNED NOT NULL,
        student_id BIGINT UNSIGNED NOT NULL,
        amount_due DECIMAL(14, 2) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_learner_charges_schedule_student (schedule_id, student_id),
        UNIQUE KEY uq_learner_charges_id_school (id, school_id),
        KEY idx_learner_charges_student (school_id, student_id),
        CONSTRAINT fk_learner_charges_schedule FOREIGN KEY (schedule_id, school_id) REFERENCES school_charge_schedules (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_learner_charges_student FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT chk_learner_charges_amount CHECK (amount_due > 0)
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS learner_charge_payments (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        learner_charge_id BIGINT UNSIGNED NOT NULL,
        financial_transaction_id BIGINT UNSIGNED NOT NULL,
        amount DECIMAL(14, 2) NOT NULL,
        payment_channel VARCHAR(80) NOT NULL,
        recorded_by_user_id BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_learner_charge_payments_transaction (financial_transaction_id),
        KEY idx_learner_charge_payments_charge (learner_charge_id, school_id, created_at),
        CONSTRAINT fk_learner_charge_payments_charge FOREIGN KEY (learner_charge_id, school_id) REFERENCES learner_charges (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_learner_charge_payments_transaction FOREIGN KEY (financial_transaction_id) REFERENCES financial_transactions (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_learner_charge_payments_recorder FOREIGN KEY (recorded_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT chk_learner_charge_payments_amount CHECK (amount > 0)
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS school_issues (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        school_id BIGINT UNSIGNED NOT NULL,
        category ENUM('water', 'sanitation', 'infrastructure', 'teaching_resources', 'safety', 'utilities', 'other') NOT NULL,
        title VARCHAR(160) NOT NULL,
        description VARCHAR(2000) NOT NULL,
        priority ENUM('low', 'normal', 'high', 'urgent') NOT NULL DEFAULT 'normal',
        next_action VARCHAR(1000) NULL,
        owner_staff_member_id BIGINT UNSIGNED NULL,
        due_date DATE NULL,
        status ENUM('open', 'in_progress', 'resolved', 'closed') NOT NULL DEFAULT 'open',
        reported_by_user_id BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_school_issues_id_school (id, school_id),
        KEY idx_school_issues_status_due (school_id, status, due_date),
        KEY idx_school_issues_owner (owner_staff_member_id, school_id, status),
        CONSTRAINT fk_school_issues_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_school_issues_owner FOREIGN KEY (owner_staff_member_id, school_id) REFERENCES staff_members (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_school_issues_reporter FOREIGN KEY (reported_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT
    ) ENGINE=InnoDB");
    $priorityColumn = $pdo->query("SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'school_issues' AND column_name = 'priority' LIMIT 1")->fetchColumn();
    if (!$priorityColumn) {
        $pdo->exec("ALTER TABLE school_issues
            ADD COLUMN priority ENUM('low', 'normal', 'high', 'urgent') NOT NULL DEFAULT 'normal' AFTER description");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS offline_attendance_sync_requests (
        request_id CHAR(36) NOT NULL,
        school_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        payload_hash CHAR(64) NOT NULL,
        response_json JSON NOT NULL,
        expires_at DATETIME NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (request_id),
        KEY idx_offline_attendance_expiry (expires_at),
        KEY idx_offline_attendance_user (user_id, school_id, created_at),
        CONSTRAINT fk_offline_attendance_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_offline_attendance_user FOREIGN KEY (user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS managed_attendance_devices (
        device_id CHAR(36) NOT NULL,
        school_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        device_label VARCHAR(120) NOT NULL,
        device_token_hash CHAR(64) NOT NULL,
        status ENUM('pending', 'approved', 'revoked') NOT NULL DEFAULT 'pending',
        requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        approved_by_user_id BIGINT UNSIGNED NULL,
        approved_at DATETIME NULL,
        last_seen_at DATETIME NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (device_id),
        UNIQUE KEY uq_managed_attendance_device_token (device_token_hash),
        KEY idx_managed_attendance_devices_school_status (school_id, status, requested_at),
        KEY idx_managed_attendance_devices_user (user_id, school_id, status),
        CONSTRAINT fk_managed_attendance_devices_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_managed_attendance_devices_user FOREIGN KEY (user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT fk_managed_attendance_devices_approver FOREIGN KEY (approved_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT
    ) ENGINE=InnoDB");
}

function ame_ensure_reporting_schema(): void
{
    $pdo = ame_db();
    $column = $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'enrolments' AND column_name = 'term' LIMIT 1")->fetchColumn();
    if (!$column) {
        $pdo->exec('ALTER TABLE enrolments ADD COLUMN term TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER academic_year_id');
    }

    $oldIndex = $pdo->query("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'enrolments' AND index_name = 'uq_enrolments_student_year' LIMIT 1")->fetchColumn();
    if ($oldIndex) {
        $pdo->exec('ALTER TABLE enrolments DROP INDEX uq_enrolments_student_year');
    }

    $termIndex = $pdo->query("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'enrolments' AND index_name = 'uq_enrolments_student_year_term' LIMIT 1")->fetchColumn();
    if (!$termIndex) {
        $pdo->exec('ALTER TABLE enrolments ADD UNIQUE KEY uq_enrolments_student_year_term (student_id, academic_year_id, term)');
    }
}

function ame_dashboard_data(): array
{
    ame_initialize_database();
    $pdo = ame_db();

    $schools = [];
    $mapLocations = [];
    $documents = [];
    $auditEvents = [];

    $legacyCoordinates = [
        'AME-HS-01' => [-26.3167, 31.1333, -26.4803111, 31.3506031],
        'AME-PR-02' => [-26.3215, 31.1378, -26.481408, 31.3504427],
        'AME-PR-04' => [-26.4737, 31.4360, -27.2575204, 31.4370517],
        'AME-PR-05' => [-27.0067, 31.4957, -26.71132, 30.90407],
        'AME-PR-06' => [-27.1927, 31.6407, -26.8255675, 31.120143],
        'AME-PR-07' => [-27.1939, 31.6817, -26.8408125, 31.4792656],
    ];
    $migration = $pdo->prepare('UPDATE schools SET latitude = :new_latitude, longitude = :new_longitude, location_verified = 1 WHERE code = :code AND latitude = :old_latitude AND longitude = :old_longitude');
    foreach ($legacyCoordinates as $code => [$oldLatitude, $oldLongitude, $latitude, $longitude]) {
        $migration->execute([
            'code' => $code,
            'old_latitude' => $oldLatitude,
            'old_longitude' => $oldLongitude,
            'new_latitude' => $latitude,
            'new_longitude' => $longitude,
        ]);
    }

    $schoolRows = $pdo->query(
        "SELECT s.id, s.code, s.name, s.category, s.status, s.latitude, s.longitude, s.location_verified,
                r.name AS region_name, c.name AS constituency_name
         FROM schools s
         LEFT JOIN regions r ON r.id = s.region_id
         LEFT JOIN constituencies c ON c.id = s.constituency_id
         WHERE s.status = 'active'
         ORDER BY s.name"
    )->fetchAll();

    $studentCounts = [];
    foreach ($pdo->query("SELECT school_id, COUNT(*) AS total FROM students WHERE status = 'active' GROUP BY school_id")->fetchAll() as $row) {
        $studentCounts[(int) $row['school_id']] = (int) $row['total'];
    }
    $staffCounts = [];
    foreach ($pdo->query("SELECT school_id, COUNT(*) AS total FROM staff_members WHERE status = 'active' AND staff_category = 'teaching' GROUP BY school_id")->fetchAll() as $row) {
        $staffCounts[(int) $row['school_id']] = (int) $row['total'];
    }
    $classroomCounts = [];
    foreach ($pdo->query("SELECT school_id, COUNT(*) AS total FROM facilities WHERE LOWER(facility_type) LIKE '%classroom%' GROUP BY school_id")->fetchAll() as $row) {
        $classroomCounts[(int) $row['school_id']] = (int) $row['total'];
    }

    foreach ($schoolRows as $row) {
        $schoolId = (int) $row['id'];
        $enrolment = $studentCounts[$schoolId] ?? 0;
        $teachers = $staffCounts[$schoolId] ?? 0;
        $classrooms = $classroomCounts[$schoolId] ?? 0;
        $ratio = $teachers > 0 ? sprintf('%d:1', (int) round($enrolment / $teachers)) : 'N/A';
        $category = trim((string) ($row['category'] ?? ''));
        $schools[] = [
            'id' => strtolower(str_replace(['-', ' '], '_', $row['code'])),
            'code' => $row['code'],
            'name' => $row['name'],
            'region' => $row['region_name'] ?: 'Region not recorded',
            'inkhundla' => $row['constituency_name'] ?: 'Inkhundla not recorded',
            'level' => str_contains(strtolower($category), 'high') ? 'High' : 'Primary',
            'setting' => $category !== '' ? $category : 'Campus',
            'enrolment' => $enrolment,
            'teachers' => $teachers,
            'classrooms' => $classrooms,
            'ratio' => $ratio,
            'lat' => $row['latitude'] !== null ? (float) $row['latitude'] : null,
            'lng' => $row['longitude'] !== null ? (float) $row['longitude'] : null,
            'locationVerified' => (bool) $row['location_verified'],
            'status' => 'Active',
            'landStatus' => 'Registered school record',
            'infraNote' => 'No profile notes recorded.',
            'levyExpected' => 0,
            'levyCollected' => 0,
        ];
    }

    $coordinateRows = $pdo->query('SELECT code, latitude, longitude FROM schools WHERE latitude IS NOT NULL AND longitude IS NOT NULL')->fetchAll();
    $coordinatesByCode = [];
    foreach ($coordinateRows as $coordinateRow) {
        $coordinatesByCode[$coordinateRow['code']] = [(float) $coordinateRow['latitude'], (float) $coordinateRow['longitude']];
    }
    foreach ($schools as &$school) {
        if (isset($coordinatesByCode[$school['code']])) {
            [$school['lat'], $school['lng']] = $coordinatesByCode[$school['code']];
        }
    }
    unset($school);

    $levyYear = (int) date('Y');
    $levyReceiptsQuery = $pdo->prepare(
        "SELECT s.code, COALESCE(SUM(ft.amount), 0) AS collected
         FROM financial_transactions ft
         INNER JOIN schools s ON s.id = ft.school_id
         WHERE ft.transaction_type = 'income'
           AND ft.category = 'School Levy'
           AND ft.transaction_date >= :year_start
           AND ft.transaction_date < :next_year_start
         GROUP BY s.code"
    );
    $levyReceiptsQuery->execute([
        'year_start' => sprintf('%04d-01-01', $levyYear),
        'next_year_start' => sprintf('%04d-01-01', $levyYear + 1),
    ]);
    $levyReceiptsBySchool = [];
    foreach ($levyReceiptsQuery->fetchAll() as $receiptRow) {
        $levyReceiptsBySchool[$receiptRow['code']] = (float) $receiptRow['collected'];
    }
    foreach ($schools as &$school) {
        $school['levyCollected'] = $levyReceiptsBySchool[$school['code']] ?? 0;
    }
    unset($school);

    $mapLocations = [];
    if (isset($coordinatesByCode['AME-HS-02'])) {
        $mapLocations[] = [
            'id' => 'mantambe_high',
            'code' => 'AME-HS-02',
            'name' => 'Mantambe AME High School',
            'region' => 'Shiselweni',
            'inkhundla' => 'Siselweni 1 Inkhundla',
            'level' => 'High',
            'lat' => $coordinatesByCode['AME-HS-02'][0],
            'lng' => $coordinatesByCode['AME-HS-02'][1],
            'locationOnly' => true,
            'infraNote' => 'Location pin recorded; school profile details are pending.',
        ];
    }

    $documentRows = $pdo->query(
        "SELECT COALESCE(NULLIF(title, ''), original_filename) AS title,
                category, original_filename, created_at
         FROM documents
         WHERE category <> 'Teacher Records'
         ORDER BY created_at DESC
         LIMIT 20"
    )->fetchAll();
    foreach ($documentRows as $row) {
        $documents[] = [
            'title' => $row['title'] ?: $row['original_filename'],
            'meta' => 'Uploaded ' . substr((string) $row['created_at'], 0, 10),
            'category' => $row['category'] ?: 'General',
            'restrictedFinance' => strtolower((string) ($row['category'] ?? '')) === 'financial',
        ];
    }

    $auditQuery = $pdo->query("SELECT action_code, entity_type, entity_id, metadata, occurred_at FROM audit_events ORDER BY occurred_at DESC LIMIT 5");
    if ($auditQuery) {
        foreach ($auditQuery as $row) {
            $metadata = json_decode($row['metadata'] ?? '{}', true);
            $message = $row['action_code'] === 'levy_recorded' ? ('Recorded levy receipt for ' . ($metadata['category'] ?? 'school fee')) : ($row['entity_type'] . ' action recorded');
            $auditEvents[] = [
                'time' => $row['occurred_at'],
                'actor' => 'System Administrator',
                'scope' => 'All Schools',
                'module' => ucfirst(str_replace('_', ' ', $row['entity_type'])),
                'detail' => $message,
            ];
        }
    }


    return [
        'schools' => $schools,
        'mapLocations' => $mapLocations,
        'documents' => $documents,
        'auditEvents' => $auditEvents,
    ];
}

ame_initialize_database();
