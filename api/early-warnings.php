<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();

if (!in_array($user['role_code'], ['TEACHER', 'PRINCIPAL', 'SECRETARY', 'SYSTEM_ADMIN'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Early-warning records are not available to this position.']);
    exit;
}

$teacherStaff = null;
if ($user['role_code'] === 'TEACHER') {
    $staffStmt = $pdo->prepare('SELECT id, school_id, subject, additional_subjects FROM staff_members WHERE user_id = :user_id AND staff_category = \'teaching\' AND status = \'active\' LIMIT 1');
    $staffStmt->execute(['user_id' => (int) $user['id']]);
    $teacherStaff = $staffStmt->fetch();
    if (!$teacherStaff) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'No active teacher record is linked to this account.']);
        exit;
    }
}

function ame_early_warning_student_key(array $row): string
{
    $identity = !empty($row['student_id'])
        ? 'id:' . (int) $row['student_id']
        : 'name:' . mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) $row['student_name']) ?? ''), 'UTF-8');
    return (int) $row['school_id'] . '|' . $identity . '|'
        . trim((string) $row['class_name']) . '|' . trim((string) $row['subject']);
}

$year = filter_var($_GET['year'] ?? date('Y'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
$term = filter_var($_GET['term'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
if (!$year || !$term) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Choose a valid year and term.']);
    exit;
}

$schoolId = $teacherStaff ? (int) $teacherStaff['school_id'] : ($user['is_admin'] ? (int) ($_GET['school_id'] ?? 0) : (int) $user['school_id']);
if ($user['role_code'] === 'PRINCIPAL') {
    $schoolId = (int) $user['school_id'];
}
if ($schoolId < 1 && !$user['is_admin']) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Choose a valid school.']);
    exit;
}

$subject = trim((string) ($_GET['subject'] ?? ''));
$params = ['year' => (string) $year, 'term' => $term];
$scope = '';
if ($schoolId > 0) {
    $scope .= ' AND school_id = :school_id';
    $params['school_id'] = $schoolId;
}

$yearStmt = $pdo->prepare('SELECT id, school_id FROM academic_years WHERE name = :year' . ($schoolId > 0 ? ' AND school_id = :school_id' : ''));
$yearParams = ['year' => (string) $year];
if ($schoolId > 0) $yearParams['school_id'] = $schoolId;
$yearStmt->execute($yearParams);
$yearRows = $yearStmt->fetchAll();
$yearIds = [];
foreach ($yearRows as $row) $yearIds[(int) $row['school_id']] = (int) $row['id'];

$today = date('Y-m-d');
$dueSoonThrough = (new DateTimeImmutable('today'))->modify('+7 days')->format('Y-m-d');
$followUpSchoolClause = $schoolId > 0
    ? 'n.school_id = ?'
    : "n.school_id IN (SELECT id FROM schools WHERE status = 'active')";
$followUpScopeParams = $schoolId > 0 ? [$schoolId] : [];
$followUpTeacherClause = '';
if ($teacherStaff) {
    $followUpTeacherClause = ' AND (n.staff_member_id = ? OR n.assigned_to_staff_member_id = ?)';
    $followUpScopeParams[] = (int) $teacherStaff['id'];
    $followUpScopeParams[] = (int) $teacherStaff['id'];
}
$followUpCountStmt = $pdo->prepare("SELECT
        COALESCE(SUM(n.follow_up_date < ?), 0) AS overdue,
        COALESCE(SUM(n.follow_up_date >= ?), 0) AS due_soon
    FROM learner_support_notes n
    WHERE n.status IN ('open', 'in_progress') AND n.follow_up_date IS NOT NULL AND n.follow_up_date <= ?
      AND " . $followUpSchoolClause . $followUpTeacherClause);
$followUpCountStmt->execute(array_merge([$today, $today, $dueSoonThrough], $followUpScopeParams));
$followUpCounts = $followUpCountStmt->fetch() ?: ['overdue' => 0, 'due_soon' => 0];
$followUpStmt = $pdo->prepare("SELECT n.id, n.school_id, n.student_id,
        COALESCE(CONCAT(st.first_name, ' ', st.last_name), n.student_name) AS student_name,
        st.student_number, n.class_name, n.subject, n.status, n.outcome, n.intervention_type, n.follow_up_date,
        CONCAT(COALESCE(owner.first_name, ''), ' ', COALESCE(owner.last_name, '')) AS owner_name,
        sc.name AS school_name
    FROM learner_support_notes n
    LEFT JOIN students st ON st.id = n.student_id AND st.school_id = n.school_id
    LEFT JOIN staff_members owner ON owner.id = n.assigned_to_staff_member_id AND owner.school_id = n.school_id
    JOIN schools sc ON sc.id = n.school_id
    WHERE n.status IN ('open', 'in_progress') AND n.follow_up_date IS NOT NULL AND n.follow_up_date <= ?
      AND " . $followUpSchoolClause . $followUpTeacherClause . "
    ORDER BY n.follow_up_date, sc.name, n.class_name, student_name LIMIT 100");
$followUpStmt->execute(array_merge([$dueSoonThrough], $followUpScopeParams));
$followUpReminders = array_map(static function (array $row) use ($today): array {
    $row['id'] = (int) $row['id'];
    $row['school_id'] = (int) $row['school_id'];
    $row['student_id'] = $row['student_id'] === null ? null : (int) $row['student_id'];
    $row['follow_up_status'] = $row['follow_up_date'] < $today ? 'overdue' : 'due_soon';
    return $row;
}, $followUpStmt->fetchAll());

if (!$yearIds) {
    echo json_encode([
        'success' => true,
        'warnings' => [],
        'staff_options' => [],
        'follow_up_reminders' => $followUpReminders,
        'summary' => [
            'action_needed' => 0, 'at_risk' => 0, 'watch' => 0, 'stable' => 0, 'data_incomplete' => 0,
            'follow_up_overdue' => (int) $followUpCounts['overdue'],
            'follow_up_due_soon' => (int) $followUpCounts['due_soon'],
            'total' => 0,
        ],
    ]);
    exit;
}

$yearIdPlaceholders = implode(',', array_fill(0, count($yearIds), '?'));
$markParams = array_values($yearIds);
$markParams[] = $term;
$markSubjectClause = '';
if ($subject !== '') {
    $markSubjectClause = ' AND m.subject = ?';
    $markParams[] = $subject;
}
$markTeacherClause = '';
if ($teacherStaff) {
    $markTeacherClause = ' AND m.staff_member_id = ?';
    $markParams[] = (int) $teacherStaff['id'];
}
$markStmt = $pdo->prepare('SELECT m.school_id, m.staff_member_id, m.student_id, m.term, m.class_name, m.subject,
    COALESCE(CONCAT(st.first_name, \' \', st.last_name), m.student_name) AS student_name, st.student_number,
    m.mark, m.assessment_type, m.assessment_number, m.submitted_at
    FROM teacher_student_marks m
    LEFT JOIN students st ON st.id = m.student_id AND st.school_id = m.school_id
    WHERE academic_year_id IN (' . $yearIdPlaceholders . ') AND term = ?' . $markSubjectClause . $markTeacherClause);
$markStmt->execute($markParams);

$attendanceParams = array_values($yearIds);
$attendanceParams[] = $term;
$attendanceSubjectClause = '';
if ($subject !== '') {
    $attendanceSubjectClause = ' AND a.subject = ?';
    $attendanceParams[] = $subject;
}
$attendanceTeacherClause = '';
if ($teacherStaff) {
    $attendanceTeacherClause = ' AND a.staff_member_id = ?';
    $attendanceParams[] = (int) $teacherStaff['id'];
}
$attendanceStmt = $pdo->prepare('SELECT a.school_id, a.staff_member_id, a.student_id, a.term, a.class_name, a.subject,
    COALESCE(CONCAT(st.first_name, \' \', st.last_name), a.student_name) AS student_name, st.student_number, a.status
    FROM student_attendance a
    LEFT JOIN students st ON st.id = a.student_id AND st.school_id = a.school_id
    WHERE a.academic_year_id IN (' . $yearIdPlaceholders . ') AND a.term = ?' . $attendanceSubjectClause . $attendanceTeacherClause);
$attendanceStmt->execute($attendanceParams);

$supportParams = array_values($yearIds);
$supportParams[] = $term;
$supportSubjectClause = '';
if ($subject !== '') {
    $supportSubjectClause = ' AND n.subject = ?';
    $supportParams[] = $subject;
}
$supportTeacherClause = '';
if ($teacherStaff) {
    $supportTeacherClause = ' AND (n.staff_member_id = ? OR n.assigned_to_staff_member_id = ?)';
    $supportParams[] = (int) $teacherStaff['id'];
    $supportParams[] = (int) $teacherStaff['id'];
}
$supportStmt = $pdo->prepare('SELECT n.id, n.school_id, n.staff_member_id, n.student_id, n.term, n.class_name, n.subject,
    COALESCE(CONCAT(st.first_name, \' \', st.last_name), n.student_name) AS student_name,
    n.note_type, n.note, n.intervention_type, n.action_taken, n.assigned_to_staff_member_id, n.follow_up_date, n.status, n.outcome,
    n.baseline_mark_average, n.baseline_attendance_rate, n.baseline_captured_at
    FROM learner_support_notes n
    LEFT JOIN students st ON st.id = n.student_id AND st.school_id = n.school_id
    WHERE n.academic_year_id IN (' . $yearIdPlaceholders . ') AND n.term = ? AND n.status IN (\'open\', \'in_progress\')' . $supportSubjectClause . $supportTeacherClause);
$supportStmt->execute($supportParams);
$supportRows = $supportStmt->fetchAll();
$reviewHistory = [];
if ($supportRows) {
    $supportNoteIds = array_values(array_unique(array_map(static function (array $row): int {
        return (int) $row['id'];
    }, $supportRows)));
    $reviewPlaceholders = implode(',', array_fill(0, count($supportNoteIds), '?'));
    $reviewStmt = $pdo->prepare('SELECT learner_support_note_id, outcome, status_after, review_note,
            baseline_mark_average, review_mark_average, baseline_attendance_rate, review_attendance_rate, reviewed_at
        FROM learner_support_case_reviews
        WHERE learner_support_note_id IN (' . $reviewPlaceholders . ')
        ORDER BY reviewed_at DESC');
    $reviewStmt->execute($supportNoteIds);
    foreach ($reviewStmt->fetchAll() as $review) {
        $noteId = (int) $review['learner_support_note_id'];
        if (!isset($reviewHistory[$noteId])) $reviewHistory[$noteId] = [];
        $reviewHistory[$noteId][] = [
            'outcome' => $review['outcome'],
            'status_after' => $review['status_after'],
            'review_note' => $review['review_note'],
            'baseline_mark_average' => $review['baseline_mark_average'],
            'review_mark_average' => $review['review_mark_average'],
            'baseline_attendance_rate' => $review['baseline_attendance_rate'],
            'review_attendance_rate' => $review['review_attendance_rate'],
            'reviewed_at' => $review['reviewed_at'],
        ];
    }
}

$rosterParams = array_values($yearIds);
$rosterParams[] = $term;
$rosterSubjectClause = '';
if ($subject !== '') {
    $rosterSubjectClause = ' AND r.subject = ?';
    $rosterParams[] = $subject;
}
$rosterTeacherClause = '';
if ($teacherStaff) {
    $rosterTeacherClause = ' AND r.staff_member_id = ?';
    $rosterParams[] = (int) $teacherStaff['id'];
}
$rosterStmt = $pdo->prepare('SELECT r.school_id, r.staff_member_id, r.student_id, r.term, r.class_name, r.subject,
    COALESCE(CONCAT(st.first_name, \' \', st.last_name), r.student_name) AS student_name, st.student_number
    FROM teacher_class_roster r
    LEFT JOIN students st ON st.id = r.student_id AND st.school_id = r.school_id
    WHERE r.academic_year_id IN (' . $yearIdPlaceholders . ') AND r.term = ?' . $rosterSubjectClause . $rosterTeacherClause);
$rosterStmt->execute($rosterParams);

$students = [];
foreach ($rosterStmt->fetchAll() as $row) {
    $key = ame_early_warning_student_key($row);
    if (!isset($students[$key])) {
        $students[$key] = [
            'school_id' => (int) $row['school_id'],
            'student_id' => $row['student_id'] === null ? null : (int) $row['student_id'],
            'student_number' => $row['student_number'],
            'staff_member_id' => (int) $row['staff_member_id'],
            'term' => (int) $row['term'],
            'class_name' => $row['class_name'],
            'subject' => $row['subject'],
            'student_name' => $row['student_name'],
            'marks' => [],
            'attendance' => [],
            'support' => [],
        ];
    }
}

foreach ($markStmt->fetchAll() as $row) {
    $key = ame_early_warning_student_key($row);
    if (!isset($students[$key])) {
        $students[$key] = [
            'school_id' => (int) $row['school_id'],
            'student_id' => $row['student_id'] === null ? null : (int) $row['student_id'],
            'student_number' => $row['student_number'],
            'staff_member_id' => (int) $row['staff_member_id'],
            'term' => (int) $row['term'],
            'class_name' => $row['class_name'],
            'subject' => $row['subject'],
            'student_name' => $row['student_name'],
            'marks' => [],
            'attendance' => [],
            'support' => [],
        ];
    }
    $students[$key]['marks'][] = [
        'mark' => (int) $row['mark'],
        'assessment_type' => $row['assessment_type'],
        'assessment_number' => (int) $row['assessment_number'],
        'submitted_at' => $row['submitted_at'],
    ];
}

foreach ($attendanceStmt->fetchAll() as $row) {
    $key = ame_early_warning_student_key($row);
    if (!isset($students[$key])) {
        $students[$key] = [
            'school_id' => (int) $row['school_id'],
            'student_id' => $row['student_id'] === null ? null : (int) $row['student_id'],
            'student_number' => $row['student_number'],
            'staff_member_id' => (int) $row['staff_member_id'],
            'term' => (int) $row['term'],
            'class_name' => $row['class_name'],
            'subject' => $row['subject'],
            'student_name' => $row['student_name'],
            'marks' => [],
            'attendance' => [],
            'support' => [],
        ];
    }
    $students[$key]['attendance'][] = $row['status'];
}

foreach ($supportRows as $row) {
    $key = ame_early_warning_student_key($row);
    if (!isset($students[$key])) {
        $students[$key] = [
            'school_id' => (int) $row['school_id'],
            'student_id' => $row['student_id'] === null ? null : (int) $row['student_id'],
            'student_number' => null,
            'staff_member_id' => $row['staff_member_id'] === null ? null : (int) $row['staff_member_id'],
            'term' => (int) $row['term'],
            'class_name' => $row['class_name'],
            'subject' => $row['subject'],
            'student_name' => $row['student_name'],
            'marks' => [],
            'attendance' => [],
            'support' => [],
        ];
    }
    $followUpStatus = 'none';
    if ($row['follow_up_date'] !== null) {
        $followUpStatus = $row['follow_up_date'] < $today
            ? 'overdue'
            : ($row['follow_up_date'] <= $dueSoonThrough ? 'due_soon' : 'scheduled');
    }
    $students[$key]['support'][] = [
        'id' => (int) $row['id'],
        'note_type' => $row['note_type'],
        'note' => $row['note'],
        'intervention_type' => $row['intervention_type'],
        'action_taken' => $row['action_taken'],
        'assigned_to_staff_member_id' => $row['assigned_to_staff_member_id'] === null ? null : (int) $row['assigned_to_staff_member_id'],
        'follow_up_date' => $row['follow_up_date'],
        'follow_up_status' => $followUpStatus,
        'status' => $row['status'],
        'outcome' => $row['outcome'],
        'baseline_mark_average' => $row['baseline_mark_average'],
        'baseline_attendance_rate' => $row['baseline_attendance_rate'],
        'baseline_captured_at' => $row['baseline_captured_at'],
        'reviews' => $reviewHistory[(int) $row['id']] ?? [],
    ];
}

$warnings = [];
$summary = [
    'action_needed' => 0, 'at_risk' => 0, 'watch' => 0, 'stable' => 0, 'data_incomplete' => 0,
    'follow_up_overdue' => (int) $followUpCounts['overdue'],
    'follow_up_due_soon' => (int) $followUpCounts['due_soon'],
    'total' => 0,
];
foreach ($students as $student) {
    $summary['total']++;
    $reasons = [];
    $dataGaps = [];
    $markAverage = null;
    $markTrend = null;
    $assessmentAverages = [];
    if ($student['marks']) {
        $markValues = array_column($student['marks'], 'mark');
        $markAverage = round(array_sum($markValues) / count($markValues), 1);
        foreach ($student['marks'] as $mark) {
            $assessmentKey = $mark['assessment_type'] . '|' . $mark['assessment_number'];
            if (!isset($assessmentAverages[$assessmentKey])) {
                $assessmentAverages[$assessmentKey] = ['marks' => [], 'submitted_at' => $mark['submitted_at'], 'number' => $mark['assessment_number'], 'type' => $mark['assessment_type']];
            }
            $assessmentAverages[$assessmentKey]['marks'][] = $mark['mark'];
            if ($mark['submitted_at'] > $assessmentAverages[$assessmentKey]['submitted_at']) {
                $assessmentAverages[$assessmentKey]['submitted_at'] = $mark['submitted_at'];
            }
        }
        $assessmentAverages = array_values($assessmentAverages);
        usort($assessmentAverages, static function (array $a, array $b): int {
            return strcmp($a['submitted_at'], $b['submitted_at'])
                ?: ($a['number'] <=> $b['number'])
                ?: strcmp($a['type'], $b['type']);
        });
        if (count($assessmentAverages) >= 2) {
            $previous = $assessmentAverages[count($assessmentAverages) - 2];
            $latest = $assessmentAverages[count($assessmentAverages) - 1];
            $markTrend = round(
                (array_sum($latest['marks']) / count($latest['marks']))
                - (array_sum($previous['marks']) / count($previous['marks'])),
                1
            );
            if ($markTrend <= -20) $reasons[] = 'Assessment average dropped ' . abs($markTrend) . ' points';
            elseif ($markTrend <= -10) $reasons[] = 'Assessment average is declining (' . abs($markTrend) . ' points)';
        }
        if ($markAverage < 40) $reasons[] = 'Very low academic average';
        elseif ($markAverage < 50) $reasons[] = 'Below expected academic average';
    } else {
        $dataGaps[] = 'No assessments recorded';
    }

    $attendanceRate = null;
    if ($student['attendance']) {
        $present = count(array_filter($student['attendance'], fn(string $status): bool => $status === 'present'));
        $attendanceRate = round(($present / count($student['attendance'])) * 100, 1);
        if ($attendanceRate < 75) $reasons[] = 'Chronic low attendance';
        elseif ($attendanceRate < 85) $reasons[] = 'Attendance needs follow-up';
    } else {
        $dataGaps[] = 'No attendance recorded';
    }
    if ($dataGaps) $reasons = array_merge($reasons, $dataGaps);

    $overdueSupport = count(array_filter($student['support'], static function (array $support) use ($today): bool {
        return $support['follow_up_date'] !== null && $support['follow_up_date'] < $today;
    }));
    if ($overdueSupport > 0) $reasons[] = $overdueSupport . ' overdue support follow-up(s)';
    if ($student['support']) $reasons[] = count($student['support']) . ' open learner support record(s)';

    $riskScore = 0;
    if ($attendanceRate !== null) {
        if ($attendanceRate < 75) $riskScore += 2;
        elseif ($attendanceRate < 85) $riskScore++;
    }
    if ($markAverage !== null) {
        if ($markAverage < 40) $riskScore += 2;
        elseif ($markAverage < 50) $riskScore++;
    }
    if ($markTrend !== null) {
        if ($markTrend <= -20) $riskScore += 2;
        elseif ($markTrend <= -10) $riskScore++;
    }
    if ($student['support']) $riskScore++;
    if ($overdueSupport > 0) $riskScore++;
    $risk = $riskScore >= 3 ? 'action_needed' : ($riskScore >= 2 ? 'at_risk' : ($riskScore === 1 ? 'watch' : 'stable'));
    $summary[$risk]++;
    if ($dataGaps) $summary['data_incomplete']++;

    if ($risk !== 'stable' || $dataGaps) {
        $warnings[] = [
            'school_id' => $student['school_id'],
            'student_id' => $student['student_id'],
            'student_number' => $student['student_number'],
            'staff_member_id' => $student['staff_member_id'],
            'term' => $student['term'],
            'class_name' => $student['class_name'],
            'subject' => $student['subject'],
            'student_name' => $student['student_name'],
            'mark_average' => $markAverage,
            'mark_trend' => $markTrend,
            'attendance_rate' => $attendanceRate,
            'open_support_records' => count($student['support']),
            'support_cases' => $student['support'],
            'risk' => $risk,
            'data_incomplete' => (bool) $dataGaps,
            'data_gaps' => $dataGaps,
            'reasons' => $reasons,
        ];
    }
}

usort($warnings, function(array $a, array $b): int {
    $rank = ['action_needed' => 0, 'at_risk' => 1, 'watch' => 2, 'stable' => 3];
    return ($rank[$a['risk']] <=> $rank[$b['risk']]) ?: strcmp($a['student_name'], $b['student_name']);
});

$staffSchoolPlaceholders = implode(',', array_fill(0, count($yearIds), '?'));
$staffStmt = $pdo->prepare("SELECT id, school_id, first_name, last_name
    FROM staff_members
    WHERE school_id IN ($staffSchoolPlaceholders) AND status = 'active'
    ORDER BY school_id, last_name, first_name");
$staffStmt->execute(array_keys($yearIds));
$staffOptions = array_map(static function (array $staff): array {
    return [
        'id' => (int) $staff['id'],
        'school_id' => (int) $staff['school_id'],
        'name' => trim($staff['first_name'] . ' ' . $staff['last_name']),
    ];
}, $staffStmt->fetchAll());

echo json_encode(['success' => true, 'warnings' => $warnings, 'staff_options' => $staffOptions, 'follow_up_reminders' => $followUpReminders, 'summary' => $summary]);
