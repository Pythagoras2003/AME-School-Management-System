CREATE TABLE IF NOT EXISTS regions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(32) NOT NULL,
    name VARCHAR(150) NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_regions_code (code),
    UNIQUE KEY uq_regions_name (name)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS constituencies (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    region_id BIGINT UNSIGNED NOT NULL,
    code VARCHAR(32) NOT NULL,
    name VARCHAR(150) NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_constituencies_region_code (region_id, code),
    UNIQUE KEY uq_constituencies_region_name (region_id, name),
    UNIQUE KEY uq_constituencies_id_region (id, region_id),
    CONSTRAINT fk_constituencies_region
        FOREIGN KEY (region_id) REFERENCES regions (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS schools (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    region_id BIGINT UNSIGNED NOT NULL,
    constituency_id BIGINT UNSIGNED NULL,
    code VARCHAR(40) NOT NULL,
    name VARCHAR(200) NOT NULL,
    category VARCHAR(80) NULL,
    postal_address VARCHAR(500) NULL,
    phone VARCHAR(40) NULL,
    email VARCHAR(254) NULL,
    fax_cell_phone VARCHAR(160) NULL,
    head_teacher_name VARCHAR(160) NULL,
    head_teacher_phone VARCHAR(40) NULL,
    head_teacher_email VARCHAR(254) NULL,
    deputy_head_name VARCHAR(240) NULL,
    deputy_head_phone VARCHAR(40) NULL,
    senior_leader_name VARCHAR(160) NULL,
    senior_leader_phone VARCHAR(40) NULL,
    latitude DECIMAL(10, 7) NULL,
    longitude DECIMAL(10, 7) NULL,
    location_verified BOOLEAN NOT NULL DEFAULT FALSE,
    status ENUM('active', 'inactive', 'pending', 'disputed') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_schools_code (code),
    UNIQUE KEY uq_schools_id_region (id, region_id),
    KEY idx_schools_region_status (region_id, status),
    KEY idx_schools_constituency_status (constituency_id, status),
    CONSTRAINT fk_schools_region
        FOREIGN KEY (region_id) REFERENCES regions (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_schools_constituency_region
        FOREIGN KEY (constituency_id, region_id) REFERENCES constituencies (id, region_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_schools_latitude CHECK (latitude IS NULL OR latitude BETWEEN -90 AND 90),
    CONSTRAINT chk_schools_longitude CHECK (longitude IS NULL OR longitude BETWEEN -180 AND 180),
    CONSTRAINT chk_schools_coordinates_pair CHECK ((latitude IS NULL) = (longitude IS NULL)),
    CONSTRAINT chk_schools_verified_location CHECK (location_verified = FALSE OR latitude IS NOT NULL)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(254) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    status ENUM('active', 'inactive', 'locked') NOT NULL DEFAULT 'active',
    must_change_password BOOLEAN NOT NULL DEFAULT FALSE,
    last_login_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_status (status)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS principal_notes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    principal_user_id BIGINT UNSIGNED NOT NULL,
    school_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(160) NOT NULL DEFAULT '',
    content TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_principal_notes_owner_updated (principal_user_id, updated_at),
    CONSTRAINT fk_principal_notes_user
        FOREIGN KEY (principal_user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_principal_notes_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS roles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(60) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(500) NULL,
    is_system_role BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_roles_code (code)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS permissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(120) NOT NULL,
    description VARCHAR(500) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_permissions_code (code)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS role_permissions (
    role_id BIGINT UNSIGNED NOT NULL,
    permission_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (role_id, permission_id),
    CONSTRAINT fk_role_permissions_role
        FOREIGN KEY (role_id) REFERENCES roles (id)
        ON UPDATE RESTRICT ON DELETE CASCADE,
    CONSTRAINT fk_role_permissions_permission
        FOREIGN KEY (permission_id) REFERENCES permissions (id)
        ON UPDATE RESTRICT ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_assignments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    school_id BIGINT UNSIGNED NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    active_from DATE NULL,
    active_to DATE NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_assignments_scope (user_id, role_id, school_id),
    KEY idx_user_assignments_school_role (school_id, role_id, is_active),
    KEY idx_user_assignments_user_active (user_id, is_active),
    CONSTRAINT fk_user_assignments_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_user_assignments_role
        FOREIGN KEY (role_id) REFERENCES roles (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_user_assignments_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_user_assignments_dates CHECK (active_to IS NULL OR active_from IS NULL OR active_to >= active_from)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS academic_years (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(40) NOT NULL,
    starts_on DATE NOT NULL,
    ends_on DATE NOT NULL,
    status ENUM('planned', 'active', 'completed', 'archived') NOT NULL DEFAULT 'planned',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_academic_years_school_name (school_id, name),
    UNIQUE KEY uq_academic_years_id_school (id, school_id),
    KEY idx_academic_years_school_status (school_id, status),
    CONSTRAINT fk_academic_years_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_academic_years_dates CHECK (ends_on >= starts_on)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS school_term_reports (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS students (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    student_number VARCHAR(60) NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    date_of_birth DATE NULL,
    status ENUM('active', 'transferred', 'graduated', 'withdrawn', 'deceased') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_students_school_number (school_id, student_number),
    UNIQUE KEY uq_students_id_school (id, school_id),
    KEY idx_students_school_status (school_id, status),
    CONSTRAINT fk_students_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS enrolments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    term TINYINT UNSIGNED NOT NULL DEFAULT 1,
    grade_or_class VARCHAR(80) NULL,
    enrolment_status ENUM('enrolled', 'transferred', 'withdrawn', 'completed') NOT NULL DEFAULT 'enrolled',
    outcome_status ENUM('passed', 'failed', 'dropout', 'other', 'not_recorded') NOT NULL DEFAULT 'not_recorded',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_enrolments_student_year_term (student_id, academic_year_id, term),
    KEY idx_enrolments_school_year_outcome (school_id, academic_year_id, outcome_status),
    KEY idx_enrolments_school_year_status (school_id, academic_year_id, enrolment_status),
    CONSTRAINT fk_enrolments_student_school
        FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_enrolments_year_school
        FOREIGN KEY (academic_year_id, school_id) REFERENCES academic_years (id, school_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_enrolments_dropout_status CHECK (outcome_status <> 'dropout' OR enrolment_status = 'withdrawn')
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS staff_members (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    staff_number VARCHAR(60) NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    staff_category ENUM('teaching', 'non_teaching', 'other') NOT NULL DEFAULT 'teaching',
    job_title VARCHAR(120) NULL,
    subject VARCHAR(120) NULL,
    qualification VARCHAR(200) NULL,
    phone VARCHAR(40) NULL,
    phone_secondary VARCHAR(40) NULL,
    contact_email VARCHAR(254) NULL,
    status ENUM('active', 'on_leave', 'transferred', 'inactive') NOT NULL DEFAULT 'active',
    contract_type ENUM('temporary', 'permanent') NULL,
    contract_start_date DATE NULL,
    contract_duration_months SMALLINT UNSIGNED NULL,
    contract_end_date DATE NULL,
    retirement_date DATE NULL,
    employment_history TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_staff_members_school_number (school_id, staff_number),
    UNIQUE KEY uq_staff_members_id_school (id, school_id),
    UNIQUE KEY uq_staff_members_user (user_id),
    KEY idx_staff_members_school_status (school_id, status),
    CONSTRAINT fk_staff_members_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_staff_members_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS class_enrolment_reports (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS teacher_class_roster (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS student_attendance (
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
    UNIQUE KEY uq_student_attendance_id_school (id, school_id),
    KEY idx_student_attendance_student_period (student_id, school_id, academic_year_id, term, attendance_date),
    KEY idx_student_attendance_school_date (school_id, attendance_date),
    CONSTRAINT fk_student_attendance_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_student_attendance_student_school FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_student_attendance_staff FOREIGN KEY (staff_member_id, school_id) REFERENCES staff_members (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_student_attendance_year FOREIGN KEY (academic_year_id, school_id) REFERENCES academic_years (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_student_attendance_submitter FOREIGN KEY (submitted_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_student_attendance_term CHECK (term BETWEEN 1 AND 3)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS learner_support_notes (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS learner_support_case_reviews (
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
    KEY idx_support_case_reviews_student (student_id, school_id, reviewed_at),
    CONSTRAINT fk_support_case_reviews_school FOREIGN KEY (school_id) REFERENCES schools (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_support_case_reviews_case_school FOREIGN KEY (learner_support_note_id, school_id) REFERENCES learner_support_notes (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_support_case_reviews_student_school FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_support_case_reviews_reviewer FOREIGN KEY (reviewer_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS disciplinary_cases (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS teacher_timetable_entries (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS teacher_planner_tasks (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS teacher_student_marks (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS financial_transactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    transaction_type ENUM('income', 'expenditure') NOT NULL,
    category VARCHAR(100) NOT NULL,
    description VARCHAR(500) NOT NULL,
    amount DECIMAL(14, 2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'SZL',
    transaction_date DATE NOT NULL,
    reference_number VARCHAR(100) NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_financial_transactions_school_date (school_id, transaction_date),
    KEY idx_financial_transactions_school_type_date (school_id, transaction_type, transaction_date),
    CONSTRAINT fk_financial_transactions_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_financial_transactions_creator
        FOREIGN KEY (created_by_user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE SET NULL,
    CONSTRAINT chk_financial_transactions_amount CHECK (amount >= 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS school_charge_schedules (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS learner_charges (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS learner_charge_payments (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS school_budgets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NULL,
    name VARCHAR(160) NOT NULL,
    budget_type ENUM('income', 'expenditure') NOT NULL,
    category VARCHAR(100) NOT NULL,
    budgeted_amount DECIMAL(14, 2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'SZL',
    status ENUM('draft', 'approved', 'closed') NOT NULL DEFAULT 'draft',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_school_budgets_school_status (school_id, status),
    CONSTRAINT fk_school_budgets_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_school_budgets_year_school
        FOREIGN KEY (academic_year_id, school_id) REFERENCES academic_years (id, school_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_school_budgets_amount CHECK (budgeted_amount >= 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS facilities (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    facility_type VARCHAR(100) NOT NULL,
    name VARCHAR(160) NOT NULL,
    condition_status ENUM('good', 'fair', 'poor', 'unusable', 'unknown') NOT NULL DEFAULT 'unknown',
    notes VARCHAR(1000) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_facilities_school_type (school_id, facility_type),
    CONSTRAINT fk_facilities_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS school_issues (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS offline_attendance_sync_requests (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS managed_attendance_devices (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS facility_maintenance (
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
    CONSTRAINT fk_facility_maintenance_facility
        FOREIGN KEY (facility_id) REFERENCES facilities (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_facility_maintenance_user
        FOREIGN KEY (recorded_by_user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE SET NULL,
    CONSTRAINT chk_facility_maintenance_cost CHECK (cost IS NULL OR cost >= 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS facility_photos (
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
    CONSTRAINT fk_facility_photos_facility
        FOREIGN KEY (facility_id) REFERENCES facilities (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_facility_photos_user
        FOREIGN KEY (uploaded_by_user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS school_services (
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
    CONSTRAINT fk_school_services_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_school_services_creator
        FOREIGN KEY (created_by_user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE SET NULL,
    CONSTRAINT chk_school_services_latitude CHECK (latitude BETWEEN -90 AND 90),
    CONSTRAINT chk_school_services_longitude CHECK (longitude BETWEEN -180 AND 180)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS infrastructure_projects (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(200) NOT NULL,
    description TEXT NULL,
    estimated_budget DECIMAL(14, 2) NULL,
    actual_expenditure DECIMAL(14, 2) NOT NULL DEFAULT 0,
    currency CHAR(3) NOT NULL DEFAULT 'SZL',
    status ENUM('proposed', 'planning', 'in_progress', 'on_hold', 'completed', 'cancelled') NOT NULL DEFAULT 'proposed',
    funding_status ENUM('not_assessed', 'seeking', 'partially_secured', 'secured') NOT NULL DEFAULT 'not_assessed',
    planned_start DATE NULL,
    planned_end DATE NULL,
    actual_start DATE NULL,
    actual_end DATE NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_infrastructure_projects_school_status (school_id, status),
    CONSTRAINT fk_infrastructure_projects_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_infrastructure_projects_estimated CHECK (estimated_budget IS NULL OR estimated_budget >= 0),
    CONSTRAINT chk_infrastructure_projects_actual CHECK (actual_expenditure >= 0),
    CONSTRAINT chk_infrastructure_projects_dates CHECK (planned_end IS NULL OR planned_start IS NULL OR planned_end >= planned_start)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS project_milestones (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    infrastructure_project_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(200) NOT NULL,
    status ENUM('pending', 'in_progress', 'completed', 'blocked') NOT NULL DEFAULT 'pending',
    target_date DATE NULL,
    completed_date DATE NULL,
    notes VARCHAR(1000) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_project_milestones_project_status (infrastructure_project_id, status),
    CONSTRAINT fk_project_milestones_project
        FOREIGN KEY (infrastructure_project_id) REFERENCES infrastructure_projects (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS school_initiatives (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    initiative_type VARCHAR(100) NOT NULL,
    name VARCHAR(200) NOT NULL,
    description TEXT NULL,
    status ENUM('proposed', 'planned', 'active', 'completed', 'on_hold', 'cancelled') NOT NULL DEFAULT 'proposed',
    starts_on DATE NULL,
    ends_on DATE NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_school_initiatives_school_status (school_id, status),
    CONSTRAINT fk_school_initiatives_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_school_initiatives_dates CHECK (ends_on IS NULL OR starts_on IS NULL OR ends_on >= starts_on)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS documents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    uploaded_by_user_id BIGINT UNSIGNED NULL,
    category VARCHAR(100) NOT NULL,
    storage_key VARCHAR(500) NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    title VARCHAR(255) NULL,
    tags VARCHAR(500) NULL,
    expires_on DATE NULL,
    verification_status ENUM('unverified', 'verified') NOT NULL DEFAULT 'unverified',
    verified_by_user_id BIGINT UNSIGNED NULL,
    verified_at DATETIME NULL,
    media_type VARCHAR(150) NOT NULL,
    file_size_bytes BIGINT UNSIGNED NOT NULL,
    checksum_sha256 CHAR(64) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_documents_id_school (id, school_id),
    UNIQUE KEY uq_documents_storage_key (storage_key),
    KEY idx_documents_school_category (school_id, category),
    KEY idx_documents_expiry (school_id, expires_on),
    CONSTRAINT fk_documents_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_documents_uploader
        FOREIGN KEY (uploaded_by_user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE SET NULL,
    CONSTRAINT fk_documents_verifier
        FOREIGN KEY (verified_by_user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS school_term_report_documents (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS academic_report_cards (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS audit_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    action_code VARCHAR(120) NOT NULL,
    entity_type VARCHAR(120) NOT NULL,
    entity_id VARCHAR(100) NULL,
    outcome ENUM('success', 'denied', 'failure') NOT NULL DEFAULT 'success',
    metadata JSON NULL,
    ip_address VARBINARY(16) NULL,
    occurred_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY idx_audit_events_school_time (school_id, occurred_at),
    KEY idx_audit_events_actor_time (actor_user_id, occurred_at),
    KEY idx_audit_events_entity (entity_type, entity_id),
    CONSTRAINT fk_audit_events_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_audit_events_actor
        FOREIGN KEY (actor_user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS school_meetings (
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
    CONSTRAINT fk_school_meetings_school
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_school_meetings_creator
        FOREIGN KEY (created_by_user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE SET NULL,
    CONSTRAINT chk_school_meetings_term CHECK (term IS NULL OR term BETWEEN 1 AND 3)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS school_meeting_notifications (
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
    CONSTRAINT fk_school_meeting_notifications_meeting
        FOREIGN KEY (meeting_id) REFERENCES school_meetings (id)
        ON UPDATE RESTRICT ON DELETE CASCADE,
    CONSTRAINT fk_school_meeting_notifications_recipient
        FOREIGN KEY (recipient_user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guardian_student_links (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS school_notices (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guardian_notice_acknowledgements (
    notice_id BIGINT UNSIGNED NOT NULL,
    guardian_user_id BIGINT UNSIGNED NOT NULL,
    acknowledged_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (notice_id, guardian_user_id),
    KEY idx_guardian_notice_ack_user (guardian_user_id, acknowledged_at),
    CONSTRAINT fk_guardian_notice_ack_notice FOREIGN KEY (notice_id) REFERENCES school_notices (id) ON UPDATE RESTRICT ON DELETE CASCADE,
    CONSTRAINT fk_guardian_notice_ack_guardian FOREIGN KEY (guardian_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guardian_meeting_responses (
    meeting_id BIGINT UNSIGNED NOT NULL,
    guardian_user_id BIGINT UNSIGNED NOT NULL,
    response ENUM('attending', 'not_attending') NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (meeting_id, guardian_user_id),
    KEY idx_guardian_meeting_response_guardian (guardian_user_id, updated_at),
    CONSTRAINT fk_guardian_meeting_response_meeting FOREIGN KEY (meeting_id) REFERENCES school_meetings (id) ON UPDATE RESTRICT ON DELETE CASCADE,
    CONSTRAINT fk_guardian_meeting_response_guardian FOREIGN KEY (guardian_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guardian_messages (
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
    guardian_reply_read_at DATETIME NULL,
    status ENUM('open', 'replied', 'closed') NOT NULL DEFAULT 'open',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_guardian_message_attendance (guardian_user_id, attendance_id),
    KEY idx_guardian_messages_school_status (school_id, status, created_at),
    KEY idx_guardian_messages_guardian (guardian_user_id, created_at),
    KEY idx_guardian_messages_guardian_reply_read (guardian_user_id, guardian_reply_read_at),
    KEY idx_guardian_messages_attendance (attendance_id, school_id),
    CONSTRAINT fk_guardian_messages_guardian FOREIGN KEY (guardian_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_guardian_messages_student_school FOREIGN KEY (student_id, school_id) REFERENCES students (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_guardian_messages_attendance_school FOREIGN KEY (attendance_id, school_id) REFERENCES student_attendance (id, school_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_guardian_messages_replier FOREIGN KEY (replied_by_user_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL
) ENGINE=InnoDB;

INSERT INTO roles (code, name, description, is_system_role)
VALUES
    ('SYSTEM_ADMIN', 'System Administrator', 'System-level administration and cross-school oversight.', TRUE),
    ('BURSAR', 'Bursar', 'Financial functions within assigned school scope, as permitted.', TRUE),
    ('PRINCIPAL', 'Principal', 'School leadership functions within assigned school scope, as permitted.', TRUE),
    ('SECRETARY', 'Secretary', 'School-based functions to be defined in the permissions matrix.', TRUE),
    ('TEACHER', 'Teacher', 'Class-level learner count reporting within assigned school scope.', TRUE),
    ('GUARDIAN', 'Guardian', 'Read linked learners and communicate with their school.', TRUE)
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    description = VALUES(description),
    is_system_role = VALUES(is_system_role);

INSERT INTO permissions (code, description)
VALUES
    ('schools.view', 'View school registry records.'),
    ('schools.manage', 'Create and manage school registry records.'),
    ('users.view', 'View user accounts and assignments.'),
    ('users.manage', 'Create and manage user accounts, roles, and assignments.'),
    ('students.view', 'View basic student and enrolment records within assigned scope.'),
    ('students.manage', 'Manage basic student and enrolment records within assigned scope.'),
    ('students.outcomes.view', 'View aggregate student outcome counts by school and academic year.'),
    ('staff.view', 'View staff records within assigned scope.'),
    ('staff.manage', 'Manage staff records within assigned scope.'),
    ('finance.view', 'View financial information within authorized scope.'),
    ('finance.manage', 'Manage financial records within authorized scope.'),
    ('facilities.view', 'View school facilities within assigned scope.'),
    ('facilities.manage', 'Manage school facilities within assigned scope.'),
    ('projects.view', 'View infrastructure projects and progress within assigned scope.'),
    ('projects.manage', 'Manage infrastructure projects within assigned scope.'),
    ('reports.school.view', 'View reports for assigned school scope.'),
    ('reports.all_schools.view', 'View consolidated reports across all schools.'),
    ('documents.view', 'View and download authorized documents.'),
    ('documents.manage', 'Upload and manage authorized documents.'),
    ('audit.view', 'View audit events within authorized scope.'),
    ('system.configure', 'Manage system-wide configuration and access policy.')
ON DUPLICATE KEY UPDATE
    description = VALUES(description);

INSERT INTO role_permissions (role_id, permission_id)
SELECT roles.id, permissions.id
FROM roles
CROSS JOIN permissions
WHERE roles.code = 'SYSTEM_ADMIN'
ON DUPLICATE KEY UPDATE
    role_id = VALUES(role_id);