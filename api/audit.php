<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();

if (!in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'SECRETARY', 'BURSAR'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Your position cannot view audit activity.']);
    exit;
}

$limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
if ($limit === false) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Audit event limit must be between 1 and 200.']);
    exit;
}

$sql = 'SELECT ae.id, ae.school_id, ae.actor_user_id, ae.action_code, ae.entity_type, ae.entity_id, ae.outcome, ae.metadata, ae.occurred_at,
               u.first_name, u.last_name, r.name AS role_name, s.name AS school_name
        FROM audit_events ae
        LEFT JOIN users u ON u.id = ae.actor_user_id
        LEFT JOIN roles r ON r.id = (
            SELECT ua.role_id
            FROM user_assignments ua
            WHERE ua.user_id = ae.actor_user_id AND ua.is_active = 1
            ORDER BY CASE
                WHEN ua.school_id = ae.school_id THEN 0
                WHEN ua.school_id IS NULL THEN 1
                ELSE 2
            END, ua.id DESC
            LIMIT 1
        )
        LEFT JOIN schools s ON s.id = ae.school_id';
$params = [];
if (!$user['is_admin']) {
    $sql .= ' WHERE ae.school_id = :school_id';
    $params['school_id'] = (int) $user['school_id'];
}
$sql .= ' ORDER BY ae.occurred_at DESC, ae.id DESC LIMIT :limit';
$stmt = $pdo->prepare($sql);
foreach ($params as $key => $value) $stmt->bindValue($key, $value, PDO::PARAM_INT);
$stmt->bindValue('limit', $limit, PDO::PARAM_INT);
$stmt->execute();

$events = [];
foreach ($stmt->fetchAll() as $row) {
    $metadata = json_decode((string) ($row['metadata'] ?? '{}'), true);
    $actor = trim((string) (($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')));
    $metadata = is_array($metadata) ? $metadata : [];
    $action = (string) $row['action_code'];
    $detail = '';

    if (in_array($action, ['fee_receipt_recorded', 'levy_recorded'], true)) {
        $amount = isset($metadata['amount']) ? 'E' . number_format((float) $metadata['amount'], 2) : '';
        $category = trim((string) ($metadata['category'] ?? ''));
        $detail = 'Recorded a school levy receipt' . ($amount !== '' ? ' of ' . $amount : '') . ($category !== '' ? ' for ' . $category : '') . '.';
    } elseif ($action === 'school_expenditure_recorded') {
        $amount = isset($metadata['amount']) ? 'E' . number_format((float) $metadata['amount'], 2) : '';
        $description = trim((string) ($metadata['description'] ?? ''));
        $detail = 'Recorded school expenditure' . ($amount !== '' ? ' of ' . $amount : '');
        $detail .= $description !== '' ? ': ' . $description . '.' : '.';
    } elseif ($action === 'staff_member_created' || $action === 'staff_member_updated') {
        $name = trim((string) ($metadata['name'] ?? ''));
        $detail = ($action === 'staff_member_created' ? 'Added ' : 'Updated ') . ($name !== '' ? 'staff member ' . $name : 'a staff record') . '.';
    } elseif ($action === 'student_created' || $action === 'student_updated') {
        $name = trim((string) ($metadata['student_name'] ?? $metadata['name'] ?? ''));
        if ($action === 'student_created') {
            $detail = $name !== '' ? 'Added learner ' . $name . '.' : 'Added a new learner record.';
        } else {
            $detail = $name !== '' ? 'Updated learner information for ' . $name . '.' : 'Updated learner information.';
        }
    } elseif ($action === 'class_attendance_saved') {
        $className = trim((string) ($metadata['class_name'] ?? ''));
        $count = isset($metadata['student_count']) ? (int) $metadata['student_count'] : 0;
        $detail = 'Saved class attendance' . ($className !== '' ? ' for ' . $className : '') . ($count > 0 ? ' for ' . $count . ' learners' : '') . '.';
    } elseif ($action === 'class_roster_imported') {
        $className = trim((string) ($metadata['class_name'] ?? ''));
        $count = isset($metadata['student_count']) ? (int) $metadata['student_count'] : 0;
        $detail = 'Imported a class list' . ($className !== '' ? ' for ' . $className : '') . ($count > 0 ? ' with ' . $count . ' learners' : '') . '.';
    } elseif ($action === 'document_uploaded') {
        $detail = 'Uploaded a school document.';
    } elseif ($action === 'document_verified') {
        $detail = 'Verified a school document.';
    } elseif ($action === 'document_verification_revoked') {
        $detail = 'Removed verification from a school document.';
    } elseif ($action === 'meeting_scheduled') {
        $title = trim((string) ($metadata['title'] ?? ''));
        $detail = $title !== '' ? 'Scheduled a meeting: ' . $title . '.' : 'Scheduled a meeting.';
    } elseif ($action === 'school_location_updated') {
        $detail = 'Updated the school location.';
    } elseif ($action === 'school_location_submitted') {
        $detail = 'Submitted school coordinates for administrator verification.';
    } elseif ($action === 'password_changed') {
        $detail = 'Changed a user password.';
    } elseif ($action === 'learner_support_case_created') {
        $detail = 'Opened a learner support case.';
    } elseif ($action === 'learner_support_status_updated') {
        $detail = 'Updated a learner support case.';
    } elseif ($action === 'learner_support_case_reviewed') {
        $detail = 'Reviewed a learner support case.';
    } elseif ($action === 'disciplinary_case_reported') {
        $detail = 'Submitted a disciplinary case report for principal and guardian review.';
    } elseif ($action === 'disciplinary_case_status_updated') {
        $detail = 'Updated the review status of a disciplinary case.';
    } elseif ($action === 'teacher_timetable_entry_created') {
        $detail = 'Added a teacher timetable period.';
    } elseif ($action === 'teacher_timetable_entry_updated') {
        $detail = 'Updated a teacher timetable period.';
    } elseif ($action === 'teacher_timetable_entry_deleted') {
        $detail = 'Removed a teacher timetable period.';
    } else {
        $messages = [
            'user_created' => 'Created a user account.',
            'user_updated' => 'Updated a user account.',
            'user_deactivated' => 'Deactivated a user account.',
            'facility_created' => 'Added a school facility.',
            'facility_updated' => 'Updated a school facility.',
            'guardian_linked' => 'Linked a guardian to a learner.',
            'guardian_link_revoked' => 'Removed a guardian link.',
        ];
        $detail = $messages[$action] ?? 'Completed a recorded system update.';
    }
    $moduleLabels = [
        'staff_member' => 'Staff',
        'student' => 'Learners',
        'student_attendance' => 'Attendance',
        'teacher_class_roster' => 'Class lists',
        'class_enrolment_report' => 'Class reports',
        'document' => 'Documents',
        'school_meeting' => 'Meetings',
        'school_location' => 'School location',
        'financial_transaction' => 'Finance',
        'facility' => 'Facilities',
        'learner_support_note' => 'Learner support',
        'disciplinary_case' => 'Disciplinary cases',
        'teacher_timetable_entry' => 'Teacher timetables',
        'guardian' => 'Guardians',
        'user' => 'User accounts',
    ];
    $module = $moduleLabels[(string) $row['entity_type']] ?? 'School system';
    $events[] = [
        'id' => (int) $row['id'],
        'time' => $row['occurred_at'],
        'actor' => $actor !== '' ? $actor : 'System',
        'role' => $row['role_name'] ?: 'System',
        'scope' => $row['school_name'] ?: 'All Schools',
        'module' => $module,
        'action' => $row['action_code'],
        'outcome' => $row['outcome'],
        'detail' => $detail,
    ];
}

echo json_encode(['success' => true, 'events' => $events]);
