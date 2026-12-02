<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();

if (!in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'SECRETARY'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Report cards are available to school leadership and administration.']);
    exit;
}

function ame_report_descriptor(float $average): array
{
    if ($average >= 80) return ['grade' => 'A', 'descriptor' => 'Outstanding'];
    if ($average >= 70) return ['grade' => 'B', 'descriptor' => 'Very Good'];
    if ($average >= 60) return ['grade' => 'C', 'descriptor' => 'Good'];
    if ($average >= 50) return ['grade' => 'D', 'descriptor' => 'Satisfactory'];
    if ($average >= 40) return ['grade' => 'E', 'descriptor' => 'Basic'];
    return ['grade' => 'F', 'descriptor' => 'Needs Support'];
}

function ame_primary_report_descriptor(float $average): array
{
    if ($average >= 80) return ['grade' => 'E', 'descriptor' => 'Excellent'];
    if ($average >= 70) return ['grade' => 'VG', 'descriptor' => 'Very good'];
    if ($average >= 60) return ['grade' => 'G', 'descriptor' => 'Good'];
    if ($average >= 40) return ['grade' => 'S', 'descriptor' => 'Sufficient'];
    return ['grade' => 'NS', 'descriptor' => 'Not sufficient'];
}

function ame_report_school_scope(array $user, PDO $pdo, string $requestedCode): ?int
{
    if (!$user['is_admin']) return (int) $user['school_id'];
    if ($requestedCode === '' || $requestedCode === 'ALL') return null;
    $stmt = $pdo->prepare('SELECT id FROM schools WHERE code = :code LIMIT 1');
    $stmt->execute(['code' => $requestedCode]);
    $id = $stmt->fetchColumn();
    return $id ? (int) $id : -1;
}

$year = filter_var($_GET['year'] ?? $_POST['year'] ?? date('Y'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
$term = filter_var($_GET['term'] ?? $_POST['term'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
$schoolCode = trim((string) ($_GET['school'] ?? $_POST['school'] ?? ''));
$className = trim((string) ($_GET['class_name'] ?? $_POST['class_name'] ?? ''));
if ($className === 'ALL') $className = '';
$schoolId = ame_report_school_scope($user, $pdo, $schoolCode);
if ($user['role_code'] === 'PRINCIPAL') {
    $schoolId = (int) $user['school_id'];
}

if (!$year || !$term || $schoolId === -1 || strlen($className) > 80) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Choose a valid academic year, term, school, and class.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!ame_verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null))) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Request validation failed.']);
        exit;
    }
    if (!in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL'], true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Only an administrator or principal can approve report cards.']);
        exit;
    }
}

$params = ['year' => (string) $year, 'term' => $term];
$scope = '';
if ($schoolId !== null) {
    $scope .= ' AND e.school_id = :school_id';
    $params['school_id'] = $schoolId;
}

$classNamesStmt = $pdo->prepare('SELECT DISTINCT e.grade_or_class
    FROM enrolments e
    JOIN students st ON st.id = e.student_id AND st.school_id = e.school_id
    JOIN academic_years ay ON ay.id = e.academic_year_id AND ay.school_id = e.school_id
    WHERE ay.name = :year AND e.term = :term AND e.enrolment_status = \'enrolled\' AND st.status = \'active\'
        AND e.grade_or_class IS NOT NULL AND TRIM(e.grade_or_class) <> \'\'' . $scope . '
    ORDER BY e.grade_or_class');
$classNamesStmt->execute($params);
$classNames = array_column($classNamesStmt->fetchAll(), 'grade_or_class');

if ($className !== '') {
    $scope .= ' AND e.grade_or_class = :class_name';
    $params['class_name'] = $className;
}

$studentStmt = $pdo->prepare('SELECT st.id AS student_id, st.student_number, st.first_name, st.last_name, e.grade_or_class, e.term,
        s.id AS school_id, s.code AS school_code, s.name AS school_name, s.category AS school_category, s.postal_address,
        s.phone AS school_phone, s.email AS school_email, ay.id AS academic_year_id, ay.name AS academic_year
    FROM enrolments e
    JOIN students st ON st.id = e.student_id AND st.school_id = e.school_id
    JOIN academic_years ay ON ay.id = e.academic_year_id AND ay.school_id = e.school_id
    JOIN schools s ON s.id = e.school_id
    WHERE ay.name = :year AND e.term = :term AND e.enrolment_status = \'enrolled\' AND st.status = \'active\'' . $scope . '
    ORDER BY s.name, e.grade_or_class, st.last_name, st.first_name');
$studentStmt->execute($params);
$students = $studentStmt->fetchAll();

$attendanceParams = ['year' => (string) $year, 'term' => $term];
$attendanceScope = '';
if ($schoolId !== null) {
    $attendanceScope .= ' AND a.school_id = :school_id';
    $attendanceParams['school_id'] = $schoolId;
}
$attendanceStmt = $pdo->prepare('SELECT a.school_id, a.student_id, COUNT(DISTINCT a.attendance_date) AS days_absent
    FROM student_attendance a
    JOIN academic_years ay ON ay.id = a.academic_year_id AND ay.school_id = a.school_id
    WHERE ay.name = :year AND a.term = :term AND a.status = \'absent\'' . $attendanceScope . '
    GROUP BY a.school_id, a.student_id');
$attendanceStmt->execute($attendanceParams);
$attendanceByStudent = [];
foreach ($attendanceStmt->fetchAll() as $attendance) {
    $attendanceByStudent[$attendance['school_id'] . '|' . $attendance['student_id']] = (int) $attendance['days_absent'];
}

$markScope = ' AND ay.name = :year AND t.term = :term';
$markParams = ['year' => (string) $year, 'term' => $term];
if ($schoolId !== null) {
    $markScope .= ' AND t.school_id = :school_id';
    $markParams['school_id'] = $schoolId;
}
if ($className !== '') {
    $markScope .= ' AND t.class_name = :class_name';
    $markParams['class_name'] = $className;
}
$markStmt = $pdo->prepare('SELECT t.school_id, t.academic_year_id, t.term, t.class_name, t.subject, t.assessment_type, t.assessment_number, t.student_name, t.mark
    FROM teacher_student_marks t
    JOIN academic_years ay ON ay.id = t.academic_year_id AND ay.school_id = t.school_id
    WHERE 1 = 1' . $markScope);
$markStmt->execute($markParams);
$marks = $markStmt->fetchAll();

$marksByKey = [];
foreach ($marks as $mark) {
    $key = strtolower(trim((string) $mark['school_id'])) . '|' . strtolower(trim((string) $mark['class_name'])) . '|' . strtolower(trim((string) $mark['student_name']));
    $subject = trim((string) ($mark['subject'] ?: 'Unassigned subject'));
    $marksByKey[$key][$subject][] = [
        'mark' => (int) $mark['mark'],
        'assessment_type' => $mark['assessment_type'],
        'assessment_number' => (int) $mark['assessment_number'],
    ];
}

$reportCards = [];
foreach ($students as $student) {
    $key = (string) $student['school_id'] . '|' . strtolower(trim((string) $student['grade_or_class'])) . '|' . strtolower(trim((string) $student['first_name'] . ' ' . $student['last_name']));
    $isPrimarySchool = strtolower(trim((string) $student['school_category'])) === 'primary school';
    $subjects = [];
    $allSubjectAverages = [];
    foreach (($marksByKey[$key] ?? []) as $subject => $subjectMarks) {
        $allMarks = array_column($subjectMarks, 'mark');
        $testMarks = array_column(array_filter($subjectMarks, static fn(array $mark): bool => $mark['assessment_type'] === 'test'), 'mark');
        $examMarks = array_column(array_filter($subjectMarks, static fn(array $mark): bool => $mark['assessment_type'] === 'exam'), 'mark');
        $assessmentBuckets = [];
        foreach ($subjectMarks as $subjectMark) {
            $assessmentKey = $subjectMark['assessment_type'] . '_' . $subjectMark['assessment_number'];
            $assessmentBuckets[$assessmentKey][] = $subjectMark['mark'];
        }
        $assessmentAverages = [];
        foreach ($assessmentBuckets as $assessmentKey => $assessmentValues) {
            $assessmentAverages[$assessmentKey] = round(array_sum($assessmentValues) / count($assessmentValues), 2);
        }
        $average = round(array_sum($allMarks) / count($allMarks), 2);
        $gradeInfo = $isPrimarySchool ? ame_primary_report_descriptor($average) : ame_report_descriptor($average);
        $subjects[] = array_merge([
            'subject' => $subject,
            'average' => $average,
            'test_average' => count($testMarks) ? round(array_sum($testMarks) / count($testMarks), 2) : null,
            'exam_average' => count($examMarks) ? round(array_sum($examMarks) / count($examMarks), 2) : null,
            'assessment_marks' => $assessmentAverages,
            'assessments' => count($subjectMarks),
        ], $gradeInfo);
        $allSubjectAverages[] = $average;
    }
    usort($subjects, fn(array $a, array $b): int => strcmp($a['subject'], $b['subject']));
    $overall = count($allSubjectAverages) ? round(array_sum($allSubjectAverages) / count($allSubjectAverages), 2) : null;
    $descriptor = $overall === null
        ? ['grade' => '-', 'descriptor' => 'Pending marks']
        : ($isPrimarySchool ? ame_primary_report_descriptor($overall) : ame_report_descriptor($overall));

    $reportCards[] = [
        'student_id' => (int) $student['student_id'],
        'student_number' => $student['student_number'],
        'student_name' => trim($student['first_name'] . ' ' . $student['last_name']),
        'school_id' => (int) $student['school_id'],
        'school_code' => $student['school_code'],
        'school_name' => $student['school_name'],
        'school_category' => $student['school_category'],
        'school_emblem' => ame_school_emblem_asset($student['school_code']),
        'school_postal_address' => $student['postal_address'],
        'school_phone' => $student['school_phone'],
        'school_email' => $student['school_email'],
        'academic_year_id' => (int) $student['academic_year_id'],
        'academic_year' => $student['academic_year'],
        'term' => (int) $student['term'],
        'class_name' => $student['grade_or_class'],
        'days_absent' => $attendanceByStudent[$student['school_id'] . '|' . $student['student_id']] ?? 0,
        'subjects' => $subjects,
        'overall_average' => $overall,
        'grade' => $descriptor['grade'],
        'descriptor' => $descriptor['descriptor'],
        'promotion_status' => $overall === null ? 'pending' : ($overall >= 50 ? 'promoted' : 'requires_review'),
    ];
}

$classGroups = [];
foreach ($reportCards as $card) {
    $classGroups[$card['school_id'] . '|' . $card['class_name']][] = $card;
}
foreach ($classGroups as $cards) {
    $ranked = array_values(array_filter($cards, fn(array $card): bool => $card['overall_average'] !== null));
    usort($ranked, fn(array $a, array $b): int => $b['overall_average'] <=> $a['overall_average']);
    $rankMap = [];
    foreach ($ranked as $index => $card) $rankMap[$card['student_id']] = $index + 1;
    foreach ($reportCards as &$card) {
        if (isset($rankMap[$card['student_id']])) $card['class_rank'] = $rankMap[$card['student_id']];
        else $card['class_rank'] = null;
    }
    unset($card);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $approveAll = ($_POST['action'] ?? '') === 'approve_all';
    $approveStudentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$approveAll && !$approveStudentId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Select a student or approve the full class.']);
        exit;
    }

    try {
        $pdo->beginTransaction();
        $approved = 0;
        foreach ($reportCards as $card) {
            if (!$approveAll && $approveStudentId !== (int) $card['student_id']) continue;
            $verificationCode = hash('sha256', implode('|', [$card['school_id'], $card['student_id'], $card['academic_year_id'], $card['term'], random_bytes(16)]));
            $save = $pdo->prepare('INSERT INTO academic_report_cards (school_id, student_id, academic_year_id, term, class_name, overall_average, class_rank, grade, descriptor, promotion_status, verification_code, status, submitted_by_user_id, approved_by_user_id, approved_at)
                VALUES (:school_id, :student_id, :year_id, :term, :class_name, :overall, :rank, :grade, :descriptor, :promotion, :verification, \'approved\', :submitted_by, :approved_by, NOW())
                ON DUPLICATE KEY UPDATE overall_average = VALUES(overall_average), class_rank = VALUES(class_rank), grade = VALUES(grade), descriptor = VALUES(descriptor), promotion_status = VALUES(promotion_status), status = \'approved\', approved_by_user_id = VALUES(approved_by_user_id), approved_at = NOW(), submitted_by_user_id = VALUES(submitted_by_user_id)');
            $save->execute([
                'school_id' => $card['school_id'], 'student_id' => $card['student_id'], 'year_id' => $card['academic_year_id'], 'term' => $card['term'], 'class_name' => $card['class_name'],
                'overall' => $card['overall_average'], 'rank' => $card['class_rank'], 'grade' => $card['grade'], 'descriptor' => $card['descriptor'], 'promotion' => $card['promotion_status'],
                'verification' => $verificationCode, 'submitted_by' => (int) $user['id'], 'approved_by' => (int) $user['id'],
            ]);
            $approved++;
        }
        $pdo->commit();
        echo json_encode(['success' => true, 'approved' => $approved, 'message' => $approved . ' report card(s) approved.']);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Report cards could not be approved.']);
    }
    exit;
}

$approvedCardsStmt = $pdo->prepare('SELECT student_id, verification_code, status FROM academic_report_cards WHERE academic_year_id = :year_id AND term = :term');
foreach ($reportCards as &$card) {
    $approvedCardsStmt->execute(['year_id' => $card['academic_year_id'], 'term' => $card['term']]);
    $approvedCards = $approvedCardsStmt->fetchAll();
    foreach ($approvedCards as $approvedCard) {
        if ((int) $approvedCard['student_id'] === $card['student_id']) {
            $card['verification_code'] = $approvedCard['verification_code'];
            $card['approval_status'] = $approvedCard['status'];
            break;
        }
    }
}
unset($card);

echo json_encode(['success' => true, 'classes' => $classNames, 'report_cards' => $reportCards]);
