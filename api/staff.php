<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();
$canManage = in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'SECRETARY'], true);
if (!$canManage && $user['role_code'] !== 'TEACHER') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Staff records are not available to your position.']);
    exit;
}

function ame_staff_scope(array $user, PDO $pdo, string $requestedSchool = ''): ?int
{
    if (!$user['is_admin']) return (int) $user['school_id'];
    if ($requestedSchool === '' || $requestedSchool === 'ALL') return null;
    if (ctype_digit($requestedSchool)) return (int) $requestedSchool;
    $stmt = $pdo->prepare('SELECT id FROM schools WHERE code = :code LIMIT 1');
    $stmt->execute(['code' => $requestedSchool]);
    $id = $stmt->fetchColumn();
    return $id ? (int) $id : -1;
}

function ame_staff_audit(PDO $pdo, array $user, int $schoolId, string $action, array $metadata): void
{
    $stmt = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, outcome, metadata, occurred_at) VALUES (:school_id, :actor_id, :action_code, \'staff_member\', \'success\', :metadata, NOW())');
    $stmt->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'action_code' => $action,
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $schoolId = $user['role_code'] === 'TEACHER' ? (int) $user['school_id'] : ame_staff_scope($user, $pdo, trim((string) ($_GET['school'] ?? '')));
    if ($schoolId === -1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'School not found.']);
        exit;
    }
    $sql = 'SELECT sm.id, sm.school_id, sm.user_id, s.code AS school_code, s.name AS school_name, sm.staff_number, sm.first_name, sm.last_name, sm.staff_category, sm.job_title, sm.subject, sm.additional_subjects, sm.qualification, sm.phone, sm.phone_secondary, COALESCE(NULLIF(sm.contact_email, \'\'), u.email) AS contact_email, sm.status, sm.contract_type, sm.contract_start_date, sm.contract_duration_months, sm.contract_end_date, sm.retirement_date, sm.employment_history, CASE WHEN sm.user_id IS NOT NULL AND sm.staff_number LIKE \'ACCOUNT-%\' THEN 1 ELSE 0 END AS account_only
            FROM staff_members sm JOIN schools s ON s.id = sm.school_id LEFT JOIN users u ON u.id = sm.user_id';
    $params = [];
    if ($user['role_code'] === 'TEACHER') {
        $sql .= ' WHERE sm.user_id = :user_id';
        $params['user_id'] = (int) $user['id'];
    } elseif ($schoolId !== null) {
        $sql .= ' WHERE sm.school_id = :school_id';
        $params['school_id'] = $schoolId;
    }
    $sql .= ' ORDER BY s.name, sm.last_name, sm.first_name';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $staff = $stmt->fetchAll();

    $accountSql = "SELECT -CAST(u.id AS SIGNED) AS id, ua.school_id, u.id AS user_id, s.code AS school_code, s.name AS school_name,
                          CONCAT('ACCOUNT-', u.id) AS staff_number, u.first_name, u.last_name,
                          CASE r.code WHEN 'TEACHER' THEN 'teaching' ELSE 'non_teaching' END AS staff_category,
                          r.name AS job_title, NULL AS subject, NULL AS additional_subjects, NULL AS qualification,
                          NULL AS phone, NULL AS phone_secondary, u.email AS contact_email,
                          CASE WHEN u.status = 'active' THEN 'active' ELSE 'inactive' END AS status,
                          NULL AS contract_type, NULL AS contract_start_date, NULL AS contract_duration_months,
                          NULL AS contract_end_date, NULL AS retirement_date, 1 AS account_only
                          ,NULL AS employment_history
                   FROM user_assignments ua
                   JOIN users u ON u.id = ua.user_id
                   JOIN roles r ON r.id = ua.role_id
                   JOIN schools s ON s.id = ua.school_id
                   WHERE ua.is_active = 1 AND r.code IN ('PRINCIPAL', 'SECRETARY', 'BURSAR', 'TEACHER')
                     AND NOT EXISTS (SELECT 1 FROM staff_members linked WHERE linked.user_id = u.id)
                     AND NOT EXISTS (SELECT 1 FROM staff_members same_person
                         WHERE same_person.school_id = ua.school_id
                           AND LOWER(TRIM(same_person.first_name)) = LOWER(TRIM(u.first_name))
                           AND LOWER(TRIM(same_person.last_name)) = LOWER(TRIM(u.last_name)))";
    $accountParams = [];
    if ($user['role_code'] === 'TEACHER') {
        $accountSql .= ' AND u.id = :user_id';
        $accountParams['user_id'] = (int) $user['id'];
    } elseif ($schoolId !== null) {
        $accountSql .= ' AND ua.school_id = :school_id';
        $accountParams['school_id'] = $schoolId;
    }
    $accountStmt = $pdo->prepare($accountSql);
    $accountStmt->execute($accountParams);
    $staff = array_merge($staff, $accountStmt->fetchAll());
    usort($staff, static function (array $a, array $b): int {
        return [$a['school_name'], $a['last_name'], $a['first_name']] <=> [$b['school_name'], $b['last_name'], $b['first_name']];
    });
    echo json_encode(['success' => true, 'staff' => $staff]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}
if (!ame_verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null))) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Request validation failed. Refresh and retry.']);
    exit;
}

$action = (string) ($_POST['action'] ?? '');
$isTeacher = $user['role_code'] === 'TEACHER';
if ($action === 'update_details' && !$user['is_admin']) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only administrators can edit staff directory details.']);
    exit;
}
if ($action === 'update_subjects' && $isTeacher) {
    $raw = trim((string) ($_POST['additional_subjects'] ?? ''));
    $subjects = array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), static fn(string $subject): bool => $subject !== '' && strlen($subject) <= 120)));
    if (count($subjects) > 20) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'A teacher can add up to 20 additional subjects.']);
        exit;
    }
    $update = $pdo->prepare('UPDATE staff_members SET additional_subjects = :subjects WHERE user_id = :user_id AND staff_category = \'teaching\' AND status = \'active\'');
    $update->execute(['subjects' => json_encode($subjects, JSON_UNESCAPED_UNICODE), 'user_id' => (int) $user['id']]);
    ame_staff_audit($pdo, $user, (int) $user['school_id'], 'teacher_subjects_updated', ['subjects' => $subjects]);
    echo json_encode(['success' => true, 'subjects' => $subjects, 'message' => 'Other subjects updated.']);
    exit;
}
if ($isTeacher) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Teacher accounts cannot edit staff or contract records.']);
    exit;
}
$isSchoolLeader = in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL'], true);
if ($action === 'update_contract' && !$isSchoolLeader) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only principals and administrators can update teacher contracts.']);
    exit;
}
$schoolId = $user['is_admin'] ? (int) ($_POST['school_id'] ?? 0) : (int) $user['school_id'];
if ($user['is_admin'] && $schoolId < 1 && $action === 'update_contract') {
    $staffIdForScope = filter_var($_POST['staff_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($staffIdForScope) {
        $scopeStmt = $pdo->prepare('SELECT school_id FROM staff_members WHERE id = :id AND staff_category = \'teaching\' LIMIT 1');
        $scopeStmt->execute(['id' => $staffIdForScope]);
        $resolvedSchoolId = $scopeStmt->fetchColumn();
        if ($resolvedSchoolId) $schoolId = (int) $resolvedSchoolId;
    }
}
if ($schoolId < 1 || (!$user['is_admin'] && $schoolId !== (int) $user['school_id'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Select a valid school.']);
    exit;
}
$schoolCheck = $pdo->prepare("SELECT id FROM schools WHERE id = :id AND status = 'active' LIMIT 1");
$schoolCheck->execute(['id' => $schoolId]);
if (!$schoolCheck->fetchColumn()) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'School not found or inactive.']);
    exit;
}

$allowedCategories = ['teaching', 'non_teaching', 'other'];
$allowedStatuses = ['active', 'on_leave', 'transferred', 'inactive'];
if ($action === 'update_details') {
    $staffId = filter_var($_POST['staff_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $staffNumber = trim((string) ($_POST['staff_number'] ?? ''));
    $firstName = trim((string) ($_POST['first_name'] ?? ''));
    $lastName = trim((string) ($_POST['last_name'] ?? ''));
    $jobTitle = trim((string) ($_POST['job_title'] ?? ''));
    $subject = trim((string) ($_POST['subject'] ?? ''));
    $additionalSubjectsRaw = trim((string) ($_POST['additional_subjects'] ?? ''));
    $additionalSubjects = array_values(array_unique(array_filter(array_map('trim', explode(',', $additionalSubjectsRaw)))));
    $qualification = trim((string) ($_POST['qualification'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $phoneSecondary = trim((string) ($_POST['phone_secondary'] ?? ''));
    $contactEmail = strtolower(trim((string) ($_POST['contact_email'] ?? '')));
    $employmentHistory = trim((string) ($_POST['employment_history'] ?? ''));
    $status = trim((string) ($_POST['status'] ?? ''));

    $invalidSubject = count($additionalSubjects) > 20;
    foreach ($additionalSubjects as $additionalSubject) {
        if ($additionalSubject === '' || strlen($additionalSubject) > 120 || preg_match('/[\x00-\x1F\x7F]/', $additionalSubject) === 1) {
            $invalidSubject = true;
            break;
        }
    }
    if (
        !$staffId
        || $staffNumber === ''
        || strlen($staffNumber) > 60
        || $firstName === ''
        || $lastName === ''
        || strlen($firstName) > 100
        || strlen($lastName) > 100
        || strlen($jobTitle) > 120
        || strlen($subject) > 120
        || $invalidSubject
        || strlen($qualification) > 200
        || strlen($phone) > 40
        || strlen($phoneSecondary) > 40
        || preg_match('/[\x00-\x1F\x7F]/', $phone) === 1
        || preg_match('/[\x00-\x1F\x7F]/', $phoneSecondary) === 1
        || strlen($contactEmail) > 254
        || ($contactEmail !== '' && !filter_var($contactEmail, FILTER_VALIDATE_EMAIL))
        || strlen($employmentHistory) > 4000
        || !in_array($status, $allowedStatuses, true)
    ) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide valid staff details and contact information.']);
        exit;
    }

    $staffCheck = $pdo->prepare('SELECT user_id FROM staff_members WHERE id = :staff_id AND school_id = :school_id LIMIT 1');
    $staffCheck->execute(['staff_id' => $staffId, 'school_id' => $schoolId]);
    $staffRow = $staffCheck->fetch();
    if (!$staffRow) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Staff record not found in the selected school.']);
        exit;
    }
    $numberCheck = $pdo->prepare('SELECT 1 FROM staff_members WHERE school_id = :school_id AND staff_number = :staff_number AND id <> :staff_id LIMIT 1');
    $numberCheck->execute(['school_id' => $schoolId, 'staff_number' => $staffNumber, 'staff_id' => $staffId]);
    if ($numberCheck->fetchColumn()) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'That staff number is already used by another staff member at this school.']);
        exit;
    }

    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare('UPDATE staff_members SET staff_number = :staff_number, first_name = :first_name, last_name = :last_name,
            job_title = :job_title, subject = :subject, additional_subjects = :additional_subjects, qualification = :qualification,
            phone = :phone, phone_secondary = :phone_secondary, contact_email = :contact_email, employment_history = :employment_history,
            status = :status
            WHERE id = :staff_id AND school_id = :school_id');
        $update->execute([
            'staff_number' => $staffNumber,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'job_title' => $jobTitle !== '' ? $jobTitle : null,
            'subject' => $subject !== '' ? $subject : null,
            'additional_subjects' => json_encode($additionalSubjects, JSON_UNESCAPED_UNICODE),
            'qualification' => $qualification !== '' ? $qualification : null,
            'phone' => $phone !== '' ? $phone : null,
            'phone_secondary' => $phoneSecondary !== '' ? $phoneSecondary : null,
            'contact_email' => $contactEmail !== '' ? $contactEmail : null,
            'employment_history' => $employmentHistory !== '' ? $employmentHistory : null,
            'status' => $status,
            'staff_id' => $staffId,
            'school_id' => $schoolId,
        ]);
        if ($staffRow['user_id'] !== null) {
            $pdo->prepare('UPDATE users SET first_name = :first_name, last_name = :last_name WHERE id = :user_id')->execute([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'user_id' => (int) $staffRow['user_id'],
            ]);
        }
        ame_staff_audit($pdo, $user, $schoolId, 'staff_member_updated', [
            'staff_id' => (int) $staffId,
            'staff_number' => $staffNumber,
        ]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Staff details updated.']);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Staff details could not be updated: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Staff details could not be updated. No changes were saved.']);
    }
    exit;
}

if ($action === 'update_contract') {
    $staffId = filter_var($_POST['staff_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $staffCheck = $pdo->prepare('SELECT id FROM staff_members WHERE id = :id AND school_id = :school_id AND staff_category = \'teaching\' LIMIT 1');
    $staffCheck->execute(['id' => $staffId, 'school_id' => $schoolId]);
    if (!$staffId || !$staffCheck->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Teacher record not found in your school scope.']);
        exit;
    }
    $contractType = (string) ($_POST['contract_type'] ?? '');
    $startDate = trim((string) ($_POST['contract_start_date'] ?? ''));
    $jobTitle = trim((string) ($_POST['job_title'] ?? ''));
    $subject = trim((string) ($_POST['subject'] ?? ''));
    $additionalSubjects = [];
    if (is_string($_POST['additional_subjects'] ?? null)) {
        $additionalSubjects = array_values(array_filter(array_map('trim', explode(',', (string) $_POST['additional_subjects']))));
    }
    $qualification = trim((string) ($_POST['qualification'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $contactEmail = strtolower(trim((string) ($_POST['contact_email'] ?? '')));
    $employmentHistory = trim((string) ($_POST['employment_history'] ?? ''));
    $duration = null;
    $endDate = null;
    $retirementDate = null;
    $parsedStart = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
    if (!$parsedStart || $parsedStart->format('Y-m-d') !== $startDate || !in_array($contractType, ['temporary', 'permanent'], true) || $jobTitle === '' || strlen($jobTitle) > 120 || $subject === '' || strlen($subject) > 120 || $qualification === '' || strlen($qualification) > 200 || strlen($phone) > 40 || preg_match('/[\x00-\x1F\x7F]/', $phone) === 1 || ($contactEmail !== '' && !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) || strlen($employmentHistory) > 4000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide a valid subject, qualification, job title, start date, and contract type.']);
        exit;
    }
    if ($contractType === 'temporary') {
        $duration = filter_var($_POST['contract_duration_months'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 600]]);
        if (!$duration) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Temporary contracts require duration in months.']);
            exit;
        }
        $endDate = $parsedStart->modify('+' . $duration . ' months')->format('Y-m-d');
    } else {
        $retirementDate = trim((string) ($_POST['retirement_date'] ?? ''));
        $parsedRetirement = DateTimeImmutable::createFromFormat('!Y-m-d', $retirementDate);
        if (!$parsedRetirement || $parsedRetirement->format('Y-m-d') !== $retirementDate || $parsedRetirement < $parsedStart) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Permanent contracts require a valid retirement date on or after the contract start date.']);
            exit;
        }
    }
    $update = $pdo->prepare('UPDATE staff_members SET contract_type = :contract_type, contract_start_date = :start_date, contract_duration_months = :duration, contract_end_date = :end_date, retirement_date = :retirement_date, job_title = :job_title, subject = :subject, additional_subjects = :additional_subjects, qualification = :qualification, phone = :phone, contact_email = :contact_email, employment_history = :employment_history WHERE id = :id AND school_id = :school_id');
    $update->execute(['contract_type' => $contractType, 'start_date' => $startDate, 'duration' => $duration, 'end_date' => $endDate, 'retirement_date' => $retirementDate, 'job_title' => $jobTitle, 'subject' => $subject, 'additional_subjects' => json_encode($additionalSubjects, JSON_UNESCAPED_UNICODE), 'qualification' => $qualification, 'phone' => $phone !== '' ? $phone : null, 'contact_email' => $contactEmail !== '' ? $contactEmail : null, 'employment_history' => $employmentHistory !== '' ? $employmentHistory : null, 'id' => $staffId, 'school_id' => $schoolId]);
    ame_staff_audit($pdo, $user, $schoolId, 'teacher_contract_updated', ['staff_id' => (int) $staffId, 'contract_type' => $contractType]);
    echo json_encode(['success' => true, 'message' => 'Teacher details updated.']);
    exit;
}

if ($action === 'create') {
    $rows = [[
        'staff_number' => trim((string) ($_POST['staff_number'] ?? '')),
        'first_name' => trim((string) ($_POST['first_name'] ?? '')),
        'last_name' => trim((string) ($_POST['last_name'] ?? '')),
        'staff_category' => trim((string) ($_POST['staff_category'] ?? 'teaching')),
        'job_title' => trim((string) ($_POST['job_title'] ?? '')),
        'subject' => trim((string) ($_POST['subject'] ?? '')),
        'additional_subjects' => trim((string) ($_POST['additional_subjects'] ?? '')),
        'qualification' => trim((string) ($_POST['qualification'] ?? '')),
        'phone' => trim((string) ($_POST['phone'] ?? '')),
        'phone_secondary' => trim((string) ($_POST['phone_secondary'] ?? '')),
        'contact_email' => strtolower(trim((string) ($_POST['contact_email'] ?? ''))),
        'employment_history' => trim((string) ($_POST['employment_history'] ?? '')),
        'status' => trim((string) ($_POST['status'] ?? 'active')),
    ]];
} elseif ($action === 'import') {
    $raw = (string) ($_POST['staff_json'] ?? '');
    $rows = json_decode($raw, true);
    if (!is_array($rows) || count($rows) < 1 || count($rows) > 500) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Import must contain between 1 and 500 staff rows.']);
        exit;
    }
} else {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unknown staff action.']);
    exit;
}

$normalized = [];
$numbers = [];
foreach ($rows as $index => $row) {
    if (!is_array($row)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Staff row ' . ($index + 1) . ' is malformed.']);
        exit;
    }
    $staffNumber = trim((string) ($row['staff_number'] ?? ''));
    $firstName = trim((string) ($row['first_name'] ?? ''));
    $lastName = trim((string) ($row['last_name'] ?? ''));
    $category = trim((string) ($row['staff_category'] ?? 'teaching'));
    $jobTitle = trim((string) ($row['job_title'] ?? ''));
    $subject = trim((string) ($row['subject'] ?? ''));
    $additionalSubjectsInput = $row['additional_subjects'] ?? '';
    $additionalSubjects = is_array($additionalSubjectsInput)
        ? array_values(array_unique(array_filter(array_map('trim', $additionalSubjectsInput))))
        : array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $additionalSubjectsInput)))));
    $qualification = trim((string) ($row['qualification'] ?? ''));
    $phone = trim((string) ($row['phone'] ?? ''));
    $phoneSecondary = trim((string) ($row['phone_secondary'] ?? ''));
    $contactEmail = strtolower(trim((string) ($row['contact_email'] ?? '')));
    $employmentHistory = trim((string) ($row['employment_history'] ?? ''));
    $status = trim((string) ($row['status'] ?? 'active'));
    $invalidAdditionalSubjects = count($additionalSubjects) > 20;
    foreach ($additionalSubjects as $additionalSubject) {
        if ($additionalSubject === '' || strlen($additionalSubject) > 120 || preg_match('/[\x00-\x1F\x7F]/', $additionalSubject) === 1) {
            $invalidAdditionalSubjects = true;
            break;
        }
    }
    if ($staffNumber === '' || strlen($staffNumber) > 60 || $firstName === '' || $lastName === '' || strlen($firstName) > 100 || strlen($lastName) > 100 || !in_array($category, $allowedCategories, true) || !in_array($status, $allowedStatuses, true) || strlen($jobTitle) > 120 || strlen($subject) > 120 || $invalidAdditionalSubjects || strlen($qualification) > 200 || strlen($phone) > 40 || strlen($phoneSecondary) > 40 || preg_match('/[\x00-\x1F\x7F]/', $phone) === 1 || preg_match('/[\x00-\x1F\x7F]/', $phoneSecondary) === 1 || strlen($contactEmail) > 254 || ($contactEmail !== '' && !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) || strlen($employmentHistory) > 4000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Staff row ' . ($index + 1) . ' has an invalid number, name, category, job title, or status.']);
        exit;
    }
    if (in_array($staffNumber, $numbers, true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Duplicate staff number in this upload: ' . $staffNumber]);
        exit;
    }
    $numbers[] = $staffNumber;
    $normalized[] = [
        'staff_number' => $staffNumber,
        'first_name' => $firstName,
        'last_name' => $lastName,
        'staff_category' => $category,
        'job_title' => $jobTitle === '' ? null : $jobTitle,
        'subject' => $subject === '' ? null : $subject,
        'additional_subjects' => json_encode($additionalSubjects, JSON_UNESCAPED_UNICODE),
        'qualification' => $qualification === '' ? null : $qualification,
        'phone' => $phone === '' ? null : $phone,
        'phone_secondary' => $phoneSecondary === '' ? null : $phoneSecondary,
        'contact_email' => $contactEmail === '' ? null : $contactEmail,
        'employment_history' => $employmentHistory === '' ? null : $employmentHistory,
        'status' => $status,
    ];
}

try {
    $pdo->beginTransaction();
    $insert = $pdo->prepare('INSERT INTO staff_members (school_id, staff_number, first_name, last_name, staff_category, job_title, subject, additional_subjects, qualification, phone, phone_secondary, contact_email, employment_history, status) VALUES (:school_id, :staff_number, :first_name, :last_name, :staff_category, :job_title, :subject, :additional_subjects, :qualification, :phone, :phone_secondary, :contact_email, :employment_history, :status)');
    foreach ($normalized as $row) {
        $insert->execute(['school_id' => $schoolId] + $row);
    }
    ame_staff_audit($pdo, $user, $schoolId, $action === 'import' ? 'staff_roster_imported' : 'staff_member_created', ['count' => count($normalized), 'staff_numbers' => $numbers]);
    $pdo->commit();
    echo json_encode(['success' => true, 'count' => count($normalized), 'message' => count($normalized) . ' staff record(s) saved.']);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => 'Staff could not be saved. Check that staff numbers are unique within the school.']);
}
