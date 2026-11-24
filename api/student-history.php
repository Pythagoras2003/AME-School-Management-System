<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();

if ($user['role_code'] !== 'TEACHER') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Student history is available only to teachers.']);
    exit;
}

$staffStmt = $pdo->prepare('SELECT id, school_id FROM staff_members WHERE user_id = :user_id AND staff_category = \'teaching\' AND status = \'active\' LIMIT 1');
$staffStmt->execute(['user_id' => (int) $user['id']]);
$teacherStaff = $staffStmt->fetch();
if (!$teacherStaff) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'No active teacher record is linked to this account. Contact your principal.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$year = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
$className = trim((string) ($_GET['class_name'] ?? ''));
$studentName = trim((string) ($_GET['student_name'] ?? ''));
$studentId = filter_var($_GET['student_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$subject = trim((string) ($_GET['subject'] ?? ''));
if (!$year || $className === '' || strlen($className) > 320 || (!$studentId && $studentName === '') || strlen($studentName) > 480 || strlen($subject) > 480) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Choose a valid year, class, and student.']);
    exit;
}

$schoolId = (int) $teacherStaff['school_id'];
$staffId = (int) $teacherStaff['id'];
$yearStmt = $pdo->prepare('SELECT id FROM academic_years WHERE school_id = :school_id AND name = :year LIMIT 1');
$yearStmt->execute(['school_id' => $schoolId, 'year' => (string) $year]);
$yearId = (int) $yearStmt->fetchColumn();
if ($yearId < 1) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'No student roster is available for this class and academic year.']);
    exit;
}

$rosterParams = [
    'school_id' => $schoolId,
    'staff_id' => $staffId,
    'year_id' => $yearId,
    'class_name' => $className,
];
$rosterStudentClause = $studentId ? ' AND student_id = :student_id' : ' AND student_name = :student_name';
if ($studentId) {
    $rosterParams['student_id'] = $studentId;
} else {
    $rosterParams['student_name'] = $studentName;
}
$rosterSubjectClause = '';
if ($subject !== '') {
    $rosterSubjectClause = ' AND subject = :subject';
    $rosterParams['subject'] = $subject;
}
$rosterCheck = $pdo->prepare('SELECT student_name FROM teacher_class_roster
    WHERE school_id = :school_id AND staff_member_id = :staff_id AND academic_year_id = :year_id
    AND class_name = :class_name' . $rosterStudentClause . $rosterSubjectClause . ' LIMIT 1');
$rosterCheck->execute($rosterParams);
$rosterStudentName = $rosterCheck->fetchColumn();
if (!$rosterStudentName) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'This student is not in your selected class.']);
    exit;
}
if ($studentId) {
    $studentName = (string) $rosterStudentName;
}

$historyParams = [
    'school_id' => $schoolId,
    'staff_id' => $staffId,
    'class_name' => $className,
];
$marksStudentClause = '';
$attendanceStudentClause = '';
$attendanceCountStudentClause = '';
if ($studentId) {
    $marksStudentClause = ' AND m.student_id = :student_id';
    $attendanceStudentClause = ' AND a.student_id = :student_id';
    $attendanceCountStudentClause = ' AND student_id = :student_id';
    $historyParams['student_id'] = $studentId;
} else {
    $marksStudentClause = ' AND m.student_name = :student_name';
    $attendanceStudentClause = ' AND a.student_name = :student_name';
    $attendanceCountStudentClause = ' AND student_name = :student_name';
    $historyParams['student_name'] = $studentName;
}
$marksSubjectClause = '';
$attendanceCountSubjectClause = '';
$attendanceSubjectClause = '';
if ($subject !== '') {
    $marksSubjectClause = ' AND m.subject = :subject';
    $attendanceCountSubjectClause = ' AND subject = :subject';
    $attendanceSubjectClause = ' AND a.subject = :subject';
    $historyParams['subject'] = $subject;
}

$marksStmt = $pdo->prepare('SELECT ay.name AS academic_year, m.term, m.subject, m.assessment_type, m.assessment_number, m.mark
    FROM teacher_student_marks m
    JOIN academic_years ay ON ay.id = m.academic_year_id AND ay.school_id = m.school_id
    WHERE m.school_id = :school_id AND m.staff_member_id = :staff_id AND m.class_name = :class_name
    ' . $marksStudentClause . $marksSubjectClause . '
    ORDER BY ay.name DESC, m.term DESC, m.submitted_at DESC LIMIT 100');
$marksStmt->execute($historyParams);

$attendanceCountStmt = $pdo->prepare('SELECT status, COUNT(*) AS total
    FROM student_attendance
    WHERE school_id = :school_id AND staff_member_id = :staff_id AND class_name = :class_name
    ' . $attendanceCountStudentClause . $attendanceCountSubjectClause . '
    GROUP BY status');
$attendanceCountStmt->execute($historyParams);
$attendanceCounts = ['present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0];
foreach ($attendanceCountStmt->fetchAll() as $row) {
    $attendanceCounts[$row['status']] = (int) $row['total'];
}

$attendanceStmt = $pdo->prepare('SELECT ay.name AS academic_year, a.term, a.subject, a.attendance_date, a.status
    FROM student_attendance a
    JOIN academic_years ay ON ay.id = a.academic_year_id AND ay.school_id = a.school_id
    WHERE a.school_id = :school_id AND a.staff_member_id = :staff_id AND a.class_name = :class_name
    ' . $attendanceStudentClause . $attendanceSubjectClause . '
    ORDER BY a.attendance_date DESC, a.term DESC LIMIT 10');
$attendanceStmt->execute($historyParams);

echo json_encode([
    'success' => true,
    'student_name' => $studentName,
    'student_id' => $studentId ?: null,
    'class_name' => $className,
    'subject' => $subject,
    'marks' => $marksStmt->fetchAll(),
    'attendance_counts' => $attendanceCounts,
    'attendance' => $attendanceStmt->fetchAll(),
]);
