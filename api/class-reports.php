<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();

function ame_class_report_audit(PDO $pdo, array $user, int $schoolId, string $action, array $metadata): void
{
    $stmt = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, outcome, metadata, occurred_at) VALUES (:school_id, :actor_id, :action_code, \'class_enrolment_report\', \'success\', :metadata, NOW())');
    $stmt->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'action_code' => $action,
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ]);
}

$staffStmt = $pdo->prepare('SELECT id, school_id, first_name, last_name, subject FROM staff_members WHERE user_id = :user_id AND staff_category = \'teaching\' AND status = \'active\' LIMIT 1');
$staffStmt->execute(['user_id' => (int) $user['id']]);
$teacherStaff = $staffStmt->fetch();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($user['role_code'] === 'TEACHER' && !$teacherStaff) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'No active teacher record is linked to this account. Contact your principal.']);
        exit;
    }
    if (!in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'TEACHER'], true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Class enrolment reports are not available to your position.']);
        exit;
    }
    $year = filter_var($_GET['year'] ?? date('Y'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
    if (!$year) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid academic year.']);
        exit;
    }
    $allSchools = false;
    $schoolId = $user['role_code'] === 'TEACHER' ? (int) $teacherStaff['school_id'] : ($user['is_admin'] ? (int) ($_GET['school_id'] ?? 0) : (int) $user['school_id']);
    if ($user['role_code'] === 'PRINCIPAL') {
        $schoolId = (int) $user['school_id'];
        $allSchools = false;
    }
    if ($user['is_admin'] && $schoolId < 1) $allSchools = true;
    if ($schoolId < 1 && !$allSchools || (!$user['is_admin'] && $schoolId !== (int) $user['school_id'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose one school within your authorized scope.']);
        exit;
    }
    $activeSubject = trim((string) ($_GET['subject'] ?? ''));
    $params = ['school_id' => $schoolId, 'year' => (string) $year];
    if ($activeSubject !== '') $params['subject'] = $activeSubject;
    $reportSchoolClause = 'r.school_id = :school_id';
    if ($allSchools) $reportSchoolClause = '1 = 1';
    $teacherClause = '';
    if ($user['role_code'] === 'TEACHER') {
        $teacherClause = ' AND r.staff_member_id = :staff_id';
        $params['staff_id'] = (int) $teacherStaff['id'];
    }
    $stmt = $pdo->prepare('SELECT r.id, r.staff_member_id, r.academic_year_id, ay.name AS academic_year, r.term, r.class_name, r.subject, r.student_count, r.submitted_at, sm.staff_number, sm.first_name, sm.last_name, sm.job_title, sm.subject AS teacher_subject
        FROM class_enrolment_reports r JOIN academic_years ay ON ay.id = r.academic_year_id AND ay.school_id = r.school_id
        JOIN staff_members sm ON sm.id = r.staff_member_id AND sm.school_id = r.school_id
        WHERE ' . $reportSchoolClause . ' AND ay.name = :year' . $teacherClause . ($activeSubject !== '' ? ' AND r.subject = :subject' : '') . ' ORDER BY r.term, sm.last_name, r.class_name');
    $stmt->execute($params);

    $marksParams = ['school_id' => $schoolId, 'year' => (string) $year];
    $marksTeacherClause = '';
    if ($user['role_code'] === 'TEACHER') {
        $marksTeacherClause = ' AND t.staff_member_id = :staff_id';
        $marksParams['staff_id'] = (int) $teacherStaff['id'];
    }
    $marksSubjectClause = $activeSubject !== '' ? ' AND t.subject = :subject' : '';
    if ($activeSubject !== '') $marksParams['subject'] = $activeSubject;
    $marksStmt = $pdo->prepare('SELECT t.id, t.school_id, t.staff_member_id, t.student_id, st.student_number, ay.name AS academic_year, t.term, t.class_name, t.subject, t.assessment_type, t.assessment_number, t.student_name, t.mark, t.submitted_at
        FROM teacher_student_marks t JOIN academic_years ay ON ay.id = t.academic_year_id AND ay.school_id = t.school_id
        LEFT JOIN students st ON st.id = t.student_id AND st.school_id = t.school_id
        WHERE ' . ($allSchools ? '1 = 1' : 't.school_id = :school_id') . ' AND ay.name = :year' . $marksTeacherClause . $marksSubjectClause . ' ORDER BY t.term, t.class_name, t.student_name');
    $marksStmt->execute($marksParams);
    $markRows = $marksStmt->fetchAll();

    $rosterParams = ['school_id' => $schoolId, 'year' => (string) $year];
    if ($activeSubject !== '') $rosterParams['subject'] = $activeSubject;
    $rosterTeacherClause = '';
    if ($user['role_code'] === 'TEACHER') {
        $rosterTeacherClause = ' AND r.staff_member_id = :staff_id';
        $rosterParams['staff_id'] = (int) $teacherStaff['id'];
    }
    $rosterStmt = $pdo->prepare('SELECT r.id, r.school_id, r.staff_member_id, r.term, r.class_name, r.subject, r.student_id, st.student_number, r.student_name, sm.first_name, sm.last_name
        FROM teacher_class_roster r JOIN staff_members sm ON sm.id = r.staff_member_id AND sm.school_id = r.school_id
        LEFT JOIN students st ON st.id = r.student_id AND st.school_id = r.school_id
        JOIN academic_years ay ON ay.id = r.academic_year_id AND ay.school_id = r.school_id
        WHERE ' . ($allSchools ? '1 = 1' : 'r.school_id = :school_id') . ' AND ay.name = :year' . $rosterTeacherClause . ($activeSubject !== '' ? ' AND r.subject = :subject' : '') . ' ORDER BY r.class_name, r.student_name');
    $rosterStmt->execute($rosterParams);
    $rosterRows = $rosterStmt->fetchAll();

    $studentTotals = [];
    $classTotals = [];
    foreach ($markRows as $markRow) {
        $studentKey = !empty($markRow['student_id'])
            ? $markRow['school_id'] . '|id:' . $markRow['student_id'] . '|' . $markRow['class_name'] . '|' . $markRow['subject']
            : $markRow['school_id'] . '|legacy:' . $markRow['class_name'] . '|' . $markRow['subject'] . '|' . $markRow['student_name'];
        if (!isset($studentTotals[$studentKey])) {
            $studentTotals[$studentKey] = ['student_id' => $markRow['student_id'], 'student_number' => $markRow['student_number'], 'class_name' => $markRow['class_name'], 'subject' => $markRow['subject'], 'student_name' => $markRow['student_name'], 'all_marks' => [], 'test_marks' => []];
        }
        $studentTotals[$studentKey]['all_marks'][] = (int) $markRow['mark'];
        if ($markRow['assessment_type'] === 'test') $studentTotals[$studentKey]['test_marks'][] = (int) $markRow['mark'];

        $classKey = $markRow['term'] . '|' . $markRow['class_name'] . '|' . $markRow['subject'];
        if (!isset($classTotals[$classKey])) $classTotals[$classKey] = ['term' => (int) $markRow['term'], 'class_name' => $markRow['class_name'], 'subject' => $markRow['subject'], 'marks' => []];
        $classTotals[$classKey]['marks'][] = (int) $markRow['mark'];
    }

    $studentAggregates = [];
    foreach ($studentTotals as $aggregate) {
        $testCount = count($aggregate['test_marks']);
        $studentAggregates[] = [
            'student_id' => $aggregate['student_id'],
            'student_number' => $aggregate['student_number'],
            'class_name' => $aggregate['class_name'],
            'subject' => $aggregate['subject'],
            'student_name' => $aggregate['student_name'],
            'test_count' => $testCount,
            'test_average' => $testCount >= 2 ? round(array_sum($aggregate['test_marks']) / $testCount, 2) : null,
            'assessment_count' => count($aggregate['all_marks']),
            'overall_average' => round(array_sum($aggregate['all_marks']) / count($aggregate['all_marks']), 2),
        ];
    }

    $classAggregates = [];
    foreach ($classTotals as $aggregate) {
        $classAggregates[] = [
            'term' => $aggregate['term'],
            'class_name' => $aggregate['class_name'],
            'subject' => $aggregate['subject'],
            'assessment_count' => count($aggregate['marks']),
            'class_average' => round(array_sum($aggregate['marks']) / count($aggregate['marks']), 2),
        ];
    }

    echo json_encode(['success' => true, 'teacher' => $teacherStaff ?: null, 'reports' => $stmt->fetchAll(), 'roster' => $rosterRows, 'student_marks' => $markRows, 'student_aggregates' => $studentAggregates, 'class_aggregates' => $classAggregates]);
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
if ($user['role_code'] !== 'TEACHER' || !$teacherStaff) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only linked teacher accounts can submit their class counts.']);
    exit;
}

$year = filter_var($_POST['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
$term = filter_var($_POST['term'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
$className = trim((string) ($_POST['class_name'] ?? ''));
$count = filter_var($_POST['student_count'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 500]]);
$studentNames = $_POST['student_names'] ?? [];
$studentNumbers = $_POST['student_numbers'] ?? [];
$rosterNames = $_POST['roster_names'] ?? [];
$rosterNumbers = $_POST['roster_student_numbers'] ?? [];
$studentMarks = $_POST['marks'] ?? [];
$assessmentType = trim((string) ($_POST['assessment_type'] ?? ''));
$assessmentNumber = filter_var($_POST['assessment_number'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
$requestedSubject = trim((string) ($_POST['active_subject'] ?? ''));
$subject = $requestedSubject !== '' ? $requestedSubject : trim((string) ($teacherStaff['subject'] ?? ''));
if ($subject === '' || !in_array($assessmentType, ['test', 'exam'], true) || !$assessmentNumber) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Your subject and a valid assessment type/number are required.']);
    exit;
}
if (is_string($studentNames)) {
    $studentNames = [$studentNames];
}
if (is_string($studentNumbers)) {
    $studentNumbers = [$studentNumbers];
}
if (is_string($rosterNames)) {
    $rosterNames = [$rosterNames];
}
if (is_string($rosterNumbers)) {
    $rosterNumbers = [$rosterNumbers];
}
if (is_string($studentMarks)) {
    $studentMarks = [$studentMarks];
}
if (!$year || !$term || $className === '' || strlen($className) > 80) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Provide a valid year, term, and class name.']);
    exit;
}

$hasStudentRows = is_array($studentNames) && !empty($studentNames);
$normalizedStudents = [];
if ($hasStudentRows) {
    foreach ($studentNames as $index => $name) {
        $cleanName = trim(preg_replace('/\s+/', ' ', (string) $name) ?? '');
        if ($cleanName === '') {
            continue;
        }
        $mark = filter_var($studentMarks[$index] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
        if ($mark === false) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Each student must have a valid mark from 0 to 100.']);
            exit;
        }
        $normalizedStudents[] = [
            'student_name' => $cleanName,
            'student_number' => trim((string) ($studentNumbers[$index] ?? '')),
            'mark' => $mark,
        ];
    }
    if (empty($normalizedStudents)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Add at least one student name and mark.']);
        exit;
    }
    $count = count($normalizedStudents);
} else {
    if ($count === false) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide a valid number of students or student names and marks.']);
        exit;
    }
}

$rosterStudents = [];
if ($hasStudentRows) {
    $rosterStudents = $normalizedStudents;
} elseif (is_array($rosterNames)) {
    foreach ($rosterNames as $index => $name) {
        $cleanName = trim(preg_replace('/\s+/', ' ', (string) $name) ?? '');
        if ($cleanName === '' || strlen($cleanName) > 120) continue;
        $rosterStudents[] = [
            'student_name' => $cleanName,
            'student_number' => trim((string) ($rosterNumbers[$index] ?? '')),
        ];
    }
}

try {
    $pdo->beginTransaction();
    $yearStmt = $pdo->prepare("INSERT INTO academic_years (school_id, name, starts_on, ends_on, status) VALUES (:school_id, :name, :starts_on, :ends_on, 'active') ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
    $yearStmt->execute(['school_id' => (int) $teacherStaff['school_id'], 'name' => (string) $year, 'starts_on' => $year . '-01-01', 'ends_on' => $year . '-12-31']);
    $academicYearId = (int) $pdo->lastInsertId();

    $save = $pdo->prepare('INSERT INTO class_enrolment_reports (school_id, staff_member_id, academic_year_id, term, class_name, subject, student_count, submitted_by_user_id) VALUES (:school_id, :staff_id, :year_id, :term, :class_name, :subject, :student_count, :user_id) ON DUPLICATE KEY UPDATE subject = VALUES(subject), student_count = VALUES(student_count), submitted_by_user_id = VALUES(submitted_by_user_id), submitted_at = CURRENT_TIMESTAMP');
    $save->execute(['school_id' => (int) $teacherStaff['school_id'], 'staff_id' => (int) $teacherStaff['id'], 'year_id' => $academicYearId, 'term' => $term, 'class_name' => $className, 'subject' => $subject, 'student_count' => $count, 'user_id' => (int) $user['id']]);

    $syncedStudentIds = [];
    $syncedStudentByNumber = [];
    $syncedStudentByName = [];
    foreach ($rosterStudents as $rosterStudent) {
        $synced = ame_sync_teacher_student(
            $pdo,
            (int) $teacherStaff['school_id'],
            (string) $rosterStudent['student_number'],
            (string) $rosterStudent['student_name'],
            $academicYearId,
            (int) $term,
            $className
        );
        $syncedStudentIds[] = $synced['student_id'];
        $syncedStudentByNumber[$synced['student_number']] = (int) $synced['student_id'];
        $normalizedName = mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) $rosterStudent['student_name']) ?? ''), 'UTF-8');
        if (!isset($syncedStudentByName[$normalizedName])) $syncedStudentByName[$normalizedName] = [];
        $syncedStudentByName[$normalizedName][(int) $synced['student_id']] = true;
        ame_save_teacher_class_roster($pdo, (int) $teacherStaff['school_id'], (int) $teacherStaff['id'], $academicYearId, (int) $term, $className, $subject, $synced['student_id'], $rosterStudent['student_name'], (int) $user['id']);
    }

    if ($hasStudentRows) {
        $deleteMark = $pdo->prepare('DELETE FROM teacher_student_marks WHERE school_id = :school_id AND staff_member_id = :staff_id AND academic_year_id = :year_id AND term = :term AND class_name = :class_name AND subject = :subject AND assessment_type = :assessment_type AND assessment_number = :assessment_number AND student_id = :student_id');
        $insertMarks = $pdo->prepare('INSERT INTO teacher_student_marks (school_id, staff_member_id, academic_year_id, term, class_name, subject, assessment_type, assessment_number, student_id, student_name, mark, submitted_by_user_id) VALUES (:school_id, :staff_id, :year_id, :term, :class_name, :subject, :assessment_type, :assessment_number, :student_id, :student_name, :mark, :user_id)');
        foreach ($normalizedStudents as $student) {
            $studentId = null;
            if ($student['student_number'] !== '') {
                if (isset($syncedStudentByNumber[$student['student_number']])) {
                    $studentId = $syncedStudentByNumber[$student['student_number']];
                } else {
                    throw new DomainException('A student number does not match a learner in this class list. Correct the number and retry.');
                }
            } else {
                $normalizedName = mb_strtolower(trim(preg_replace('/\s+/', ' ', $student['student_name']) ?? ''), 'UTF-8');
                $matchingIds = array_keys($syncedStudentByName[$normalizedName] ?? []);
                if (count($matchingIds) === 1) $studentId = (int) $matchingIds[0];
            }
            if (!$studentId) {
                throw new DomainException('Assessment rows could not be linked to unique learner records. Import the class list with student numbers and retry.');
            }
            $deleteMark->execute([
                'school_id' => (int) $teacherStaff['school_id'],
                'staff_id' => (int) $teacherStaff['id'],
                'year_id' => $academicYearId,
                'term' => $term,
                'class_name' => $className,
                'subject' => $subject,
                'assessment_type' => $assessmentType,
                'assessment_number' => $assessmentNumber,
                'student_id' => $studentId,
            ]);
            $insertMarks->execute([
                'school_id' => (int) $teacherStaff['school_id'],
                'staff_id' => (int) $teacherStaff['id'],
                'year_id' => $academicYearId,
                'term' => $term,
                'class_name' => $className,
                'subject' => $subject,
                'assessment_type' => $assessmentType,
                'assessment_number' => $assessmentNumber,
                'student_id' => $studentId,
                'student_name' => $student['student_name'],
                'mark' => $student['mark'],
                'user_id' => (int) $user['id'],
            ]);
        }
    }

    ame_class_report_audit($pdo, $user, (int) $teacherStaff['school_id'], 'class_enrolment_count_submitted', ['year' => (int) $year, 'term' => $term, 'class_name' => $className, 'student_count' => $count, 'student_rows' => $hasStudentRows ? count($normalizedStudents) : 0, 'unique_learners_synced' => count(array_unique($syncedStudentIds))]);
    $pdo->commit();
    echo json_encode(['success' => true, 'message' => $hasStudentRows ? 'Student marks saved and learners added to the school learner list.' : 'Class enrolment count saved.']);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($exception instanceof DomainException || $exception instanceof InvalidArgumentException) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
    } else {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Class record could not be saved.']);
    }
}
