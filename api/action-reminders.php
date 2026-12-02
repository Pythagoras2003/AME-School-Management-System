<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/action-reminders.php';
require_once __DIR__ . '/../includes/guardian-message-access.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('Pragma: no-cache');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$user = ame_require_api_user();
$sections = ame_action_reminder_sections_for_role((string) $user['role_code']);
if ($sections === null) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Action reminders are not available to this position.']);
    exit;
}

$isAdmin = !empty($user['is_admin']);
$schoolId = $isAdmin ? null : (int) ($user['school_id'] ?? 0);
if (!$isAdmin && $schoolId < 1) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This account is not assigned to a school.']);
    exit;
}

$pdo = ame_db();
$timezone = new DateTimeZone('Africa/Mbabane');
$today = new DateTimeImmutable('today', $timezone);
$throughDate = $today->modify('+7 days')->format('Y-m-d');
$counts = [
    'issues' => 0,
    'support' => 0,
    'term_reports' => 0,
    'guardian_messages' => 0,
    'meetings' => 0,
];
$items = [];
$hasMore = false;
$itemLimit = 6;

if (in_array('issues', $sections, true)) {
    $scope = ame_action_reminder_school_scope('i', $schoolId);
    $where = " WHERE i.status IN ('open', 'in_progress')
        AND i.due_date IS NOT NULL AND i.due_date <= :issue_through_date" . $scope['sql'];
    $params = array_merge(['issue_through_date' => $throughDate], $scope['params']);

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM school_issues i' . $where);
    $countStmt->execute($params);
    $counts['issues'] = (int) $countStmt->fetchColumn();

    $issuesStmt = $pdo->prepare('SELECT i.title, i.due_date, i.priority, s.name AS school_name
        FROM school_issues i
        JOIN schools s ON s.id = i.school_id' . $where . '
        ORDER BY i.due_date, FIELD(i.priority, \'urgent\', \'high\', \'normal\', \'low\'), i.id
        LIMIT ' . $itemLimit);
    $issuesStmt->execute($params);
    $issues = $issuesStmt->fetchAll();
    $hasMore = $hasMore || $counts['issues'] > count($issues);
    foreach ($issues as $issue) {
        $due = ame_action_reminder_due_status((string) $issue['due_date'], $today);
        $items[] = [
            'type' => 'issue',
            'target' => 'issues',
            'title' => (string) $issue['title'],
            'detail' => $due['detail'],
            'school_name' => (string) $issue['school_name'],
            'severity' => $due['status'] === 'overdue' || in_array($issue['priority'], ['urgent', 'high'], true) ? 'high' : 'normal',
            'action_label' => 'Review issue',
        ];
    }
}

if (in_array('support', $sections, true)) {
    $teacherStaffId = null;
    if ($user['role_code'] === 'TEACHER') {
        $teacherStmt = $pdo->prepare("SELECT id FROM staff_members
            WHERE user_id = :user_id AND school_id = :school_id
              AND staff_category = 'teaching' AND status = 'active'
            LIMIT 1");
        $teacherStmt->execute([
            'user_id' => (int) $user['id'],
            'school_id' => $schoolId,
        ]);
        $teacherStaffId = $teacherStmt->fetchColumn();
        if (!$teacherStaffId) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'No active teacher record is linked to this account.']);
            exit;
        }
        $teacherStaffId = (int) $teacherStaffId;
    }

    $scope = ame_action_reminder_school_scope('n', $schoolId);
    $teacherScope = ame_action_reminder_teacher_scope($teacherStaffId);
    $where = " WHERE n.status IN ('open', 'in_progress')
        AND n.follow_up_date IS NOT NULL AND n.follow_up_date <= :support_through_date"
        . $scope['sql'] . $teacherScope['sql'];
    $params = array_merge(
        ['support_through_date' => $throughDate],
        $scope['params'],
        $teacherScope['params']
    );

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM learner_support_notes n' . $where);
    $countStmt->execute($params);
    $counts['support'] = (int) $countStmt->fetchColumn();

    $supportStmt = $pdo->prepare('SELECT n.follow_up_date, s.name AS school_name
        FROM learner_support_notes n
        JOIN schools s ON s.id = n.school_id' . $where . '
        ORDER BY n.follow_up_date, n.id
        LIMIT ' . $itemLimit);
    $supportStmt->execute($params);
    $supportItems = $supportStmt->fetchAll();
    $hasMore = $hasMore || $counts['support'] > count($supportItems);
    foreach ($supportItems as $supportItem) {
        $due = ame_action_reminder_due_status((string) $supportItem['follow_up_date'], $today);
        $items[] = [
            'type' => 'support',
            'target' => 'support',
            'title' => 'Learner support follow-up',
            'detail' => $due['detail'],
            'school_name' => (string) $supportItem['school_name'],
            'severity' => $due['status'] === 'overdue' ? 'high' : 'normal',
            'action_label' => 'Review follow-up',
        ];
    }
}

if (in_array('term_reports', $sections, true)) {
    $reportStatus = $user['role_code'] === 'SYSTEM_ADMIN' ? 'submitted' : 'changes_requested';
    $scope = ame_action_reminder_school_scope('r', $schoolId);
    $where = ' WHERE r.status = :report_status' . $scope['sql'];
    $params = array_merge(['report_status' => $reportStatus], $scope['params']);

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM school_term_reports r' . $where);
    $countStmt->execute($params);
    $counts['term_reports'] = (int) $countStmt->fetchColumn();

    $reportsStmt = $pdo->prepare('SELECT s.name AS school_name, ay.name AS academic_year, r.term
        FROM school_term_reports r
        JOIN schools s ON s.id = r.school_id
        JOIN academic_years ay ON ay.id = r.academic_year_id AND ay.school_id = r.school_id' . $where . '
        ORDER BY r.updated_at, s.name
        LIMIT ' . $itemLimit);
    $reportsStmt->execute($params);
    $reports = $reportsStmt->fetchAll();
    $hasMore = $hasMore || $counts['term_reports'] > count($reports);
    foreach ($reports as $report) {
        $isAwaitingReview = $reportStatus === 'submitted';
        $items[] = [
            'type' => 'term_report',
            'target' => 'reports',
            'title' => $isAwaitingReview ? 'School report awaiting review' : 'School report changes requested',
            'detail' => 'Academic year ' . $report['academic_year'] . ' | Term ' . (int) $report['term'],
            'school_name' => (string) $report['school_name'],
            'severity' => $isAwaitingReview ? 'normal' : 'high',
            'action_label' => $isAwaitingReview ? 'Review report' : 'Open report',
        ];
    }
}

if (in_array('guardian_messages', $sections, true)) {
    $scope = ame_action_reminder_school_scope('m', $schoolId);
    $teacherMessageScope = '';
    $messageParams = $scope['params'];
    if ($user['role_code'] === 'TEACHER') {
        $teacherMessageScope = ame_guardian_message_teacher_scope_sql();
        $messageParams['teacher_staff_id'] = $teacherStaffId;
    }
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM guardian_messages m
        WHERE m.status = 'open'" . $scope['sql'] . $teacherMessageScope);
    $countStmt->execute($messageParams);
    $counts['guardian_messages'] = (int) $countStmt->fetchColumn();
    if ($counts['guardian_messages'] > 0) {
        $isReadOnly = $user['role_code'] === 'SYSTEM_ADMIN';
        $items[] = [
            'type' => 'guardian_messages',
            'target' => 'guardian',
            'title' => $counts['guardian_messages'] . ' guardian message' . ($counts['guardian_messages'] === 1 ? '' : 's') . ' awaiting a school reply',
            'detail' => $isReadOnly ? 'View only' : 'Needs a school response',
            'school_name' => '',
            'severity' => 'normal',
            'action_label' => $isReadOnly ? 'View messages' : 'Open messages',
        ];
    }
}

if (in_array('meetings', $sections, true)) {
    $scope = ame_action_reminder_school_scope('sm', $schoolId);
    $meetingWhere = ' WHERE mn.recipient_user_id = :recipient_user_id
        AND mn.reminder_date = :reminder_date
        AND sm.meeting_type = \'Staff\'' . $scope['sql'];
    $meetingParams = array_merge([
        'recipient_user_id' => (int) $user['id'],
        'reminder_date' => $today->format('Y-m-d'),
    ], $scope['params']);

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM school_meeting_notifications mn
        JOIN school_meetings sm ON sm.id = mn.meeting_id
        JOIN schools s ON s.id = sm.school_id AND s.status = \'active\'' . $meetingWhere);
    $countStmt->execute($meetingParams);
    $counts['meetings'] = (int) $countStmt->fetchColumn();

    $meetingsStmt = $pdo->prepare('SELECT mn.id, mn.notification_type, sm.title, sm.starts_at, sm.venue, s.name AS school_name
        FROM school_meeting_notifications mn
        JOIN school_meetings sm ON sm.id = mn.meeting_id
        JOIN schools s ON s.id = sm.school_id AND s.status = \'active\'' . $meetingWhere . '
        ORDER BY mn.created_at DESC, mn.id DESC
        LIMIT ' . $itemLimit);
    $meetingsStmt->execute($meetingParams);
    $meetings = $meetingsStmt->fetchAll();
    $hasMore = $hasMore || $counts['meetings'] > count($meetings);
    foreach ($meetings as $meeting) {
        $startsAt = new DateTimeImmutable((string) $meeting['starts_at'], $timezone);
        $titlePrefix = $meeting['notification_type'] === 'daily_8am'
            ? '8:00 AM reminder'
            : ($meeting['notification_type'] === 'daily_10am' ? '10:00 AM reminder' : 'Meeting starting now');
        $items[] = [
            'type' => 'meeting',
            'target' => 'meetings',
            'title' => $titlePrefix . ': ' . (string) $meeting['title'],
            'detail' => $startsAt->format('D, j M Y \a\t H:i') . ' | ' . (string) $meeting['venue'],
            'school_name' => (string) $meeting['school_name'],
            'severity' => 'normal',
            'action_label' => 'View meeting',
        ];
    }
}

echo json_encode([
    'success' => true,
    'counts' => $counts,
    'total_count' => array_sum($counts),
    'has_more' => $hasMore,
    'items' => $items,
], JSON_UNESCAPED_UNICODE);
