<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$actor = ame_require_api_user();
$pdo = ame_db();
$isPrincipal = $actor['role_code'] === 'PRINCIPAL';
if (!$actor['is_admin'] && !$isPrincipal) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only administrators and principals can manage accounts.']);
    exit;
}
$schoolScope = $actor['is_admin'] ? null : (int) $actor['school_id'];
$managedRoles = $actor['is_admin'] ? ['PRINCIPAL', 'SECRETARY', 'BURSAR', 'TEACHER', 'GUARDIAN'] : ['SECRETARY', 'BURSAR', 'TEACHER', 'GUARDIAN'];
$createRoles = $actor['is_admin'] ? ['PRINCIPAL', 'SECRETARY', 'BURSAR', 'TEACHER'] : ['SECRETARY', 'BURSAR', 'TEACHER'];

function ame_users_temporary_password(): string
{
    return 'AME-' . strtoupper(bin2hex(random_bytes(5))) . '!';
}

function ame_users_audit(PDO $pdo, array $actor, ?int $schoolId, string $action, int $targetUserId, array $metadata = []): void
{
    $audit = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at) VALUES (:school_id, :actor_id, :action_code, \'user\', :entity_id, \'success\', :metadata, NOW())');
    $audit->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $actor['id'],
        'action_code' => $action,
        'entity_id' => (string) $targetUserId,
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ]);
}

function ame_users_teacher_contract(PDO $pdo, int $userId, int $schoolId, array $input): void
{
    $staffNumber = trim((string) ($input['staff_number'] ?? ''));
    $contractType = (string) ($input['contract_type'] ?? '');
    $contractStart = trim((string) ($input['contract_start_date'] ?? ''));
    $jobTitle = trim((string) ($input['job_title'] ?? 'Teacher'));
    $subject = trim((string) ($input['subject'] ?? ''));
    $phone = trim((string) ($input['phone'] ?? ''));
    $contactEmail = strtolower(trim((string) ($input['contact_email'] ?? $input['email'] ?? '')));
    $employmentHistory = trim((string) ($input['employment_history'] ?? ''));
    $additionalSubjects = [];
    if (is_string($input['additional_subjects'] ?? null)) {
        $additionalSubjects = array_values(array_filter(array_map('trim', explode(',', (string) $input['additional_subjects']))));
    }
    $qualification = trim((string) ($input['qualification'] ?? ''));
    if ($staffNumber === '' || !in_array($contractType, ['temporary', 'permanent'], true) || $contractStart === '' || $jobTitle === '' || strlen($jobTitle) > 120 || $subject === '' || strlen($subject) > 120 || $qualification === '' || strlen($qualification) > 200 || strlen($phone) > 40 || ($contactEmail !== '' && !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) || strlen($employmentHistory) > 4000) {
        throw new RuntimeException('Teacher staff number, subject, qualification, contract type, start date, and job title are required.');
    }
    $startDate = DateTimeImmutable::createFromFormat('!Y-m-d', $contractStart);
    if (!$startDate || $startDate->format('Y-m-d') !== $contractStart) {
        throw new RuntimeException('Enter a valid contract start date.');
    }
    $duration = null;
    $endDate = null;
    $retirementDate = null;
    if ($contractType === 'temporary') {
        $duration = filter_var($input['contract_duration_months'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 600]]);
        if (!$duration) throw new RuntimeException('Temporary contracts require a duration in months.');
        $endDate = $startDate->modify('+' . $duration . ' months')->format('Y-m-d');
    } else {
        $retirement = trim((string) ($input['retirement_date'] ?? ''));
        $parsedRetirement = DateTimeImmutable::createFromFormat('!Y-m-d', $retirement);
        if (!$parsedRetirement || $parsedRetirement->format('Y-m-d') !== $retirement || $parsedRetirement < $startDate) {
            throw new RuntimeException('Permanent contracts require a valid retirement date on or after the contract start date.');
        }
        $retirementDate = $retirement;
    }

    $existing = $pdo->prepare('SELECT id, user_id FROM staff_members WHERE school_id = :school_id AND staff_number = :staff_number LIMIT 1');
    $existing->execute(['school_id' => $schoolId, 'staff_number' => $staffNumber]);
    $staffRow = $existing->fetch();
    if ($staffRow) {
        if ($staffRow['user_id'] !== null) throw new RuntimeException('Staff number is already linked to a login.');
        $staff = $pdo->prepare('UPDATE staff_members SET user_id = :user_id, first_name = :first_name, last_name = :last_name, staff_category = \'teaching\', job_title = :job_title, subject = :subject, additional_subjects = :additional_subjects, qualification = :qualification, phone = :phone, contact_email = :contact_email, employment_history = :employment_history, status = \'active\', contract_type = :contract_type, contract_start_date = :contract_start, contract_duration_months = :duration, contract_end_date = :end_date, retirement_date = :retirement_date WHERE id = :staff_id AND school_id = :school_id');
        $staff->execute([
            'user_id' => $userId,
            'first_name' => trim((string) ($input['first_name'] ?? '')),
            'last_name' => trim((string) ($input['last_name'] ?? '')),
            'job_title' => $jobTitle,
            'subject' => $subject,
            'additional_subjects' => json_encode($additionalSubjects, JSON_UNESCAPED_UNICODE),
            'qualification' => $qualification,
            'phone' => $phone !== '' ? $phone : null,
            'contact_email' => $contactEmail !== '' ? $contactEmail : null,
            'employment_history' => $employmentHistory !== '' ? $employmentHistory : null,
            'contract_type' => $contractType,
            'contract_start' => $contractStart,
            'duration' => $duration,
            'end_date' => $endDate,
            'retirement_date' => $retirementDate,
            'staff_id' => (int) $staffRow['id'],
            'school_id' => $schoolId,
        ]);
    } else {
        $staff = $pdo->prepare('INSERT INTO staff_members (school_id, user_id, staff_number, first_name, last_name, staff_category, job_title, subject, additional_subjects, qualification, phone, contact_email, status, contract_type, contract_start_date, contract_duration_months, contract_end_date, retirement_date, employment_history)
            VALUES (:school_id, :user_id, :staff_number, :first_name, :last_name, \'teaching\', :job_title, :subject, :additional_subjects, :qualification, :phone, :contact_email, \'active\', :contract_type, :contract_start, :duration, :end_date, :retirement_date, :employment_history)');
        $staff->execute([
            'school_id' => $schoolId,
            'user_id' => $userId,
            'staff_number' => $staffNumber,
            'first_name' => trim((string) ($input['first_name'] ?? '')),
            'last_name' => trim((string) ($input['last_name'] ?? '')),
            'job_title' => $jobTitle,
            'subject' => $subject,
            'additional_subjects' => json_encode($additionalSubjects, JSON_UNESCAPED_UNICODE),
            'qualification' => $qualification,
            'phone' => $phone !== '' ? $phone : null,
            'contact_email' => $contactEmail !== '' ? $contactEmail : null,
            'contract_type' => $contractType,
            'contract_start' => $contractStart,
            'duration' => $duration,
            'end_date' => $endDate,
            'retirement_date' => $retirementDate,
            'employment_history' => $employmentHistory !== '' ? $employmentHistory : null,
        ]);
    }
}

function ame_users_sync_staff_account(PDO $pdo, int $userId, int $schoolId, string $roleCode, string $firstName, string $lastName, string $email, string $phone, string $phoneSecondary): void
{
    $jobTitle = [
        'PRINCIPAL' => 'Principal',
        'SECRETARY' => 'Secretary',
        'BURSAR' => 'Bursar',
    ][$roleCode] ?? 'School staff';
    $existing = $pdo->prepare("SELECT id FROM staff_members
        WHERE school_id = :school_id AND user_id IS NULL AND staff_category = 'non_teaching'
            AND LOWER(TRIM(first_name)) = LOWER(:first_name)
            AND LOWER(TRIM(last_name)) = LOWER(:last_name)
        ORDER BY id LIMIT 1 FOR UPDATE");
    $existing->execute(['school_id' => $schoolId, 'first_name' => $firstName, 'last_name' => $lastName]);
    $staffId = $existing->fetchColumn();
    if ($staffId) {
        $update = $pdo->prepare("UPDATE staff_members SET user_id = :user_id, job_title = COALESCE(NULLIF(job_title, ''), :job_title), contact_email = COALESCE(NULLIF(:contact_email, ''), contact_email), phone = COALESCE(NULLIF(:phone, ''), phone), phone_secondary = COALESCE(NULLIF(:phone_secondary, ''), phone_secondary), status = 'active'
            WHERE id = :staff_id AND school_id = :school_id AND user_id IS NULL");
        $update->execute(['user_id' => $userId, 'job_title' => $jobTitle, 'contact_email' => $email, 'phone' => $phone, 'phone_secondary' => $phoneSecondary, 'staff_id' => (int) $staffId, 'school_id' => $schoolId]);
        return;
    }

    $staffNumber = 'ACCOUNT-' . $userId;
    $numberCheck = $pdo->prepare('SELECT 1 FROM staff_members WHERE school_id = :school_id AND staff_number = :staff_number LIMIT 1');
    $numberCheck->execute(['school_id' => $schoolId, 'staff_number' => $staffNumber]);
    if ($numberCheck->fetchColumn()) $staffNumber .= '-' . strtoupper(bin2hex(random_bytes(3)));
    $insert = $pdo->prepare("INSERT INTO staff_members (school_id, user_id, staff_number, first_name, last_name, staff_category, job_title, phone, phone_secondary, contact_email, status)
        VALUES (:school_id, :user_id, :staff_number, :first_name, :last_name, 'non_teaching', :job_title, :phone, :phone_secondary, :contact_email, 'active')");
    $insert->execute([
        'school_id' => $schoolId,
        'user_id' => $userId,
        'staff_number' => $staffNumber,
        'first_name' => $firstName,
        'last_name' => $lastName,
        'job_title' => $jobTitle,
        'phone' => $phone !== '' ? $phone : null,
        'phone_secondary' => $phoneSecondary !== '' ? $phoneSecondary : null,
        'contact_email' => $email,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $roleMarks = implode(',', array_fill(0, count($managedRoles), '?'));
    $sql = 'SELECT u.id, u.first_name, u.last_name, u.email, u.status, u.must_change_password, u.last_login_at, r.code AS role_code, r.name AS role_name, s.id AS school_id, s.code AS school_code, s.name AS school_name,
                   CASE r.code
                       WHEN \'TEACHER\' THEN \'Academic staff\'
                       WHEN \'SECRETARY\' THEN \'Non-academic staff\'
                       WHEN \'BURSAR\' THEN \'Non-academic staff\'
                       WHEN \'PRINCIPAL\' THEN \'School leadership\'
                       WHEN \'GUARDIAN\' THEN \'Family access\'
                       ELSE \'School staff\'
                   END AS account_type
            FROM user_assignments ua JOIN users u ON u.id = ua.user_id JOIN roles r ON r.id = ua.role_id LEFT JOIN schools s ON s.id = ua.school_id
            WHERE ua.is_active = 1 AND r.code IN (' . $roleMarks . ')';
    $params = $managedRoles;
    if ($schoolScope !== null) {
        $sql .= ' AND ua.school_id = ?';
        $params[] = $schoolScope;
    }
    $sql .= ' ORDER BY s.name, u.last_name, u.first_name';
    $accountsStmt = $pdo->prepare($sql);
    $accountsStmt->execute($params);
    $schools = $actor['is_admin'] ? $pdo->query("SELECT id, code, name FROM schools WHERE status = 'active' ORDER BY name")->fetchAll() : [];
    $createRoleMarks = implode(',', array_fill(0, count($createRoles), '?'));
    $rolesStmt = $pdo->prepare('SELECT code, name FROM roles WHERE code IN (' . $createRoleMarks . ') ORDER BY name');
    $rolesStmt->execute($createRoles);

    $staffSql = 'SELECT sm.id, sm.school_id, sm.user_id, sm.staff_number, sm.first_name, sm.last_name, sm.staff_category, sm.job_title, sm.subject, sm.status, s.code AS school_code, s.name AS school_name
                 FROM staff_members sm JOIN schools s ON s.id = sm.school_id';
    $staffParams = [];
    if ($schoolScope !== null) {
        $staffSql .= ' WHERE sm.school_id = :school_id';
        $staffParams['school_id'] = $schoolScope;
    }
    $staffSql .= ' ORDER BY s.name, sm.staff_category, sm.last_name, sm.first_name';
    $staffStmt = $pdo->prepare($staffSql);
    $staffStmt->execute($staffParams);
    echo json_encode(['success' => true, 'accounts' => $accountsStmt->fetchAll(), 'staff_records' => $staffStmt->fetchAll(), 'schools' => $schools, 'roles' => $rolesStmt->fetchAll()]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

if (!ame_verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null))) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Your request expired. Refresh and try again.']);
    exit;
}

$action = (string) ($_POST['action'] ?? 'create');
if ($action === 'reset_password') {
    $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$targetId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Select a valid account.']);
        exit;
    }
    $roleMarks = implode(',', array_fill(0, count($managedRoles), '?'));
    $sql = 'SELECT ua.school_id FROM user_assignments ua JOIN roles r ON r.id = ua.role_id WHERE ua.user_id = ? AND ua.is_active = 1 AND r.code IN (' . $roleMarks . ')';
    $params = array_merge([(int) $targetId], $managedRoles);
    if ($schoolScope !== null) {
        $sql .= ' AND ua.school_id = ?';
        $params[] = $schoolScope;
    }
    $sql .= ' LIMIT 1';
    $targetStmt = $pdo->prepare($sql);
    $targetStmt->execute($params);
    $target = $targetStmt->fetch();
    if (!$target) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Account is outside your management scope.']);
        exit;
    }
    $temporaryPassword = ame_users_temporary_password();
    $pdo->prepare('UPDATE users SET password_hash = :password_hash, must_change_password = 1 WHERE id = :id')->execute([
        'password_hash' => password_hash($temporaryPassword, PASSWORD_DEFAULT),
        'id' => (int) $targetId,
    ]);
    ame_users_audit($pdo, $actor, $target['school_id'] === null ? null : (int) $target['school_id'], 'user_password_reset', (int) $targetId);
    echo json_encode(['success' => true, 'temporaryPassword' => $temporaryPassword, 'message' => 'Password reset. Share this temporary password securely; it is displayed once.']);
    exit;
}

if ($action !== 'create') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unknown account action.']);
    exit;
}

$firstName = trim((string) ($_POST['first_name'] ?? ''));
$lastName = trim((string) ($_POST['last_name'] ?? ''));
$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$roleCode = strtoupper(trim((string) ($_POST['role_code'] ?? '')));
$phone = trim((string) ($_POST['phone'] ?? ''));
$phoneSecondary = $roleCode === 'PRINCIPAL' ? trim((string) ($_POST['phone_secondary'] ?? '')) : '';
$schoolId = $actor['is_admin'] ? (int) ($_POST['school_id'] ?? 0) : (int) $actor['school_id'];

if (!in_array($roleCode, ['TEACHER', 'SECRETARY', 'BURSAR', 'PRINCIPAL'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Only Teacher, Secretary, Bursar, and Principal accounts can be created; other non-academic personnel are record-only.']);
    exit;
}

if ($firstName === '' || $lastName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || ($roleCode === 'PRINCIPAL' && $phone === '') || strlen($phone) > 40 || preg_match('/[\x00-\x1F\x7F]/', $phone) === 1 || strlen($phoneSecondary) > 40 || preg_match('/[\x00-\x1F\x7F]/', $phoneSecondary) === 1 || !in_array($roleCode, $createRoles, true) || $schoolId < 1 || ($schoolScope !== null && $schoolId !== $schoolScope)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Provide a valid name, email, school, and contact number. A primary phone is required for principals.']);
    exit;
}

$schoolCheck = $pdo->prepare("SELECT id FROM schools WHERE id = :id AND status = 'active' LIMIT 1");
$schoolCheck->execute(['id' => $schoolId]);
if (!$schoolCheck->fetchColumn()) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'School not found or inactive.']);
    exit;
}

$temporaryPassword = ame_users_temporary_password();
try {
    $pdo->beginTransaction();
    $insertUser = $pdo->prepare("INSERT INTO users (email, password_hash, first_name, last_name, status, must_change_password) VALUES (:email, :password_hash, :first_name, :last_name, 'active', 1)");
    $insertUser->execute([
        'email' => $email,
        'password_hash' => password_hash($temporaryPassword, PASSWORD_DEFAULT),
        'first_name' => $firstName,
        'last_name' => $lastName,
    ]);
    $userId = (int) $pdo->lastInsertId();

    $assignment = $pdo->prepare('INSERT INTO user_assignments (user_id, role_id, school_id, is_active) SELECT :user_id, r.id, :school_id, 1 FROM roles r WHERE r.code = :role_code');
    $assignment->execute(['user_id' => $userId, 'school_id' => $schoolId, 'role_code' => $roleCode]);
    if ($assignment->rowCount() !== 1) {
        throw new RuntimeException('School or role assignment is unavailable.');
    }

    if ($roleCode === 'TEACHER') {
        ame_users_teacher_contract($pdo, $userId, $schoolId, $_POST + ['first_name' => $firstName, 'last_name' => $lastName, 'email' => $email]);
    } else {
        ame_users_sync_staff_account($pdo, $userId, $schoolId, $roleCode, $firstName, $lastName, $email, $phone, $phoneSecondary);
    }

    ame_users_audit($pdo, $actor, $schoolId, 'user_account_created', $userId, ['role_code' => $roleCode]);
    $pdo->commit();
    echo json_encode(['success' => true, 'temporaryPassword' => $temporaryPassword, 'message' => 'Account created. Share this temporary password securely; it is displayed once.']);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => 'Account could not be created. Check that the email is not already registered.']);
}
