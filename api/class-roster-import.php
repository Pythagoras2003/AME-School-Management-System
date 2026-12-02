<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/class-roster-import.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();

if ($user['role_code'] === 'SYSTEM_ADMIN') {
    $pdo->prepare("INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, outcome, metadata, occurred_at)
        VALUES (NULL, :actor_id, 'student_enrolment_write_denied', 'teacher_class_roster', 'denied', :metadata, NOW())")
        ->execute([
            'actor_id' => (int) $user['id'],
            'metadata' => json_encode(['requested_action' => 'import_class_list', 'reason' => 'system_admin_cannot_create_learners'], JSON_THROW_ON_ERROR),
        ]);
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'System administrators cannot import class lists that add learners. A teacher or school principal must do this.']);
    exit;
}

if (!in_array($user['role_code'], ['TEACHER', 'PRINCIPAL'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This import is available only to teachers and school administrators.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

if (!ame_verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null))) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Request validation failed.']);
    exit;
}

$year = filter_var($_POST['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
$term = filter_var($_POST['term'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
$className = trim((string) ($_POST['class_name'] ?? ''));
$rows = json_decode((string) ($_POST['roster_json'] ?? ''), true);

if (!$year || !$term || !is_array($rows) || count($rows) < 1 || count($rows) > 1000) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Provide year, term, and between 1 and 1000 students.']);
    exit;
}

try {
    $className = ame_class_roster_import_class($rows, $className);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $error->getMessage()]);
    exit;
}

if ($user['role_code'] === 'TEACHER') {
    $staffStmt = $pdo->prepare('SELECT id, school_id, subject FROM staff_members WHERE user_id = :user_id AND staff_category = \'teaching\' AND status = \'active\' LIMIT 1');
    $staffStmt->execute(['user_id' => (int) $user['id']]);
    $staff = $staffStmt->fetch();
    if (!$staff) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'No active teacher record is linked to this account.']);
        exit;
    }
    $staffId = (int) $staff['id'];
    $schoolId = (int) $staff['school_id'];
    $requestedSubject = trim((string) ($_POST['active_subject'] ?? ''));
    $subject = $requestedSubject !== '' ? $requestedSubject : trim((string) ($staff['subject'] ?? ''));
} else {
    $staffId = filter_var($_POST['staff_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $schoolId = $user['is_admin'] ? (int) ($_POST['school_id'] ?? 0) : (int) $user['school_id'];
    if (!$staffId || $schoolId < 1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Select a valid teacher and school.']);
        exit;
    }
    $staffCheck = $pdo->prepare('SELECT id, school_id, subject FROM staff_members WHERE id = :id AND school_id = :school_id AND staff_category = \'teaching\' LIMIT 1');
    $staffCheck->execute(['id' => $staffId, 'school_id' => $schoolId]);
    $staff = $staffCheck->fetch();
    if (!$staff) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Teacher record not found in your school scope.']);
        exit;
    }
    $requestedSubject = trim((string) ($_POST['active_subject'] ?? ''));
    $subject = $requestedSubject !== '' ? $requestedSubject : trim((string) ($staff['subject'] ?? ''));
}

$normalized = [];
$duplicates = [];
foreach ($rows as $row) {
    if (!is_array($row)) continue;
    $studentNumber = trim((string) ($row['student_number'] ?? ''));
    $firstName = trim((string) ($row['first_name'] ?? ''));
    $lastName = trim((string) ($row['last_name'] ?? ''));
    $studentName = trim(preg_replace('/\s+/', ' ', (string) ($row['student_name'] ?? trim($firstName . ' ' . $lastName))) ?? '');
    if ($studentName === '' || strlen($studentName) > 120) continue;
    $key = $studentNumber !== ''
        ? 'number:' . mb_strtolower($studentNumber, 'UTF-8')
        : 'name:' . mb_strtolower(preg_replace('/\s+/', ' ', $studentName) ?? $studentName, 'UTF-8');
    if (isset($normalized[$key])) {
        $duplicates[] = $studentName;
        continue;
    }
    $normalized[$key] = [
        'student_number' => $studentNumber,
        'student_name' => $studentName,
        'first_name' => $firstName,
        'last_name' => $lastName,
    ];
}

if (!$normalized) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'No valid student names were found.']);
    exit;
}

try {
    $pdo->beginTransaction();
    $yearStmt = $pdo->prepare("INSERT INTO academic_years (school_id, name, starts_on, ends_on, status) VALUES (:school_id, :name, :starts_on, :ends_on, 'active') ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
    $yearStmt->execute(['school_id' => $schoolId, 'name' => (string) $year, 'starts_on' => $year . '-01-01', 'ends_on' => $year . '-12-31']);
    $academicYearId = (int) $pdo->lastInsertId();

    $saveReport = $pdo->prepare('INSERT INTO class_enrolment_reports (school_id, staff_member_id, academic_year_id, term, class_name, subject, student_count, submitted_by_user_id)
        VALUES (:school_id, :staff_id, :year_id, :term, :class_name, :subject, :student_count, :user_id)
        ON DUPLICATE KEY UPDATE subject = VALUES(subject), student_count = VALUES(student_count), submitted_by_user_id = VALUES(submitted_by_user_id), submitted_at = CURRENT_TIMESTAMP');
    $saveReport->execute(['school_id' => $schoolId, 'staff_id' => $staffId, 'year_id' => $academicYearId, 'term' => $term, 'class_name' => $className, 'subject' => $subject ?: null, 'student_count' => count($normalized), 'user_id' => (int) $user['id']]);

    $studentIds = [];
    foreach ($normalized as $student) {
        $synced = ame_sync_teacher_student(
            $pdo,
            $schoolId,
            $student['student_number'],
            $student['student_name'],
            $academicYearId,
            (int) $term,
            $className,
            $student['first_name'],
            $student['last_name']
        );
        $studentIds[] = $synced['student_id'];
        ame_save_teacher_class_roster($pdo, $schoolId, $staffId, $academicYearId, (int) $term, $className, $subject ?: null, $synced['student_id'], $student['student_name'], (int) $user['id']);
    }

    $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
        VALUES (:school_id, :actor_id, \'class_roster_imported\', \'teacher_class_roster\', :entity_id, \'success\', :metadata, NOW())')
        ->execute(['school_id' => $schoolId, 'actor_id' => (int) $user['id'], 'entity_id' => $className, 'metadata' => json_encode(['year' => $year, 'term' => $term, 'class_name' => $className, 'student_count' => count($normalized), 'unique_learners_synced' => count(array_unique($studentIds)), 'duplicates_skipped' => count($duplicates)], JSON_THROW_ON_ERROR)]);

    $pdo->commit();
    echo json_encode(['success' => true, 'count' => count($normalized), 'duplicates' => $duplicates, 'message' => count($normalized) . ' students imported into ' . $className . ' and added to the school learner list.']);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($error instanceof DomainException || $error instanceof InvalidArgumentException) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => $error->getMessage()]);
    } else {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Class list could not be imported.']);
    }
}
