<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('Pragma: no-cache');

$user = ame_require_api_user();
if ($user['role_code'] !== 'GUARDIAN') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Guardian portal access is required.']);
    exit;
}

$pdo = ame_db();
$guardianId = (int) $user['id'];

function ame_guardian_portal_audit(PDO $pdo, int $guardianId, int $schoolId, string $action, string $entityType, string $entityId, array $metadata = []): void
{
    $audit = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
        VALUES (:school_id, :actor_id, :action_code, :entity_type, :entity_id, \'success\', :metadata, NOW())');
    $audit->execute([
        'school_id' => $schoolId,
        'actor_id' => $guardianId,
        'action_code' => $action,
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (in_array($_GET['action'] ?? '', ['message_count', 'notification_counts'], true)) {
        $unreadReplies = $pdo->prepare("SELECT COUNT(*)
            FROM guardian_messages m
            JOIN schools sc ON sc.id = m.school_id AND sc.status = 'active'
            JOIN students st ON st.id = m.student_id AND st.school_id = m.school_id
            WHERE m.guardian_user_id = :guardian_id
              AND m.staff_reply IS NOT NULL AND m.guardian_reply_read_at IS NULL
              AND EXISTS (SELECT 1 FROM guardian_student_links l WHERE l.guardian_user_id = m.guardian_user_id
                  AND l.student_id = m.student_id AND l.school_id = m.school_id AND l.status = 'active'
                  AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
                      WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                        AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                        AND (ua.active_to IS NULL OR ua.active_to >= CURDATE())))");
        $unreadReplies->execute(['guardian_id' => $guardianId]);
        $pendingMeetings = $pdo->prepare("SELECT COUNT(*)
            FROM school_meetings m
            JOIN schools sc ON sc.id = m.school_id AND sc.status = 'active'
            LEFT JOIN guardian_meeting_responses r ON r.meeting_id = m.id AND r.guardian_user_id = :response_guardian_id
            WHERE m.meeting_type = 'Parent / guardian' AND m.starts_at >= NOW() AND r.meeting_id IS NULL
              AND EXISTS (SELECT 1 FROM guardian_student_links l WHERE l.guardian_user_id = :meeting_guardian_id
                  AND l.school_id = m.school_id AND l.status = 'active'
                  AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
                      WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                        AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                        AND (ua.active_to IS NULL OR ua.active_to >= CURDATE())))");
        $pendingMeetings->execute(['response_guardian_id' => $guardianId, 'meeting_guardian_id' => $guardianId]);
        $unreadNotices = $pdo->prepare("SELECT COUNT(*)
            FROM school_notices n
            JOIN schools sc ON sc.id = n.school_id AND sc.status = 'active'
            WHERE n.status = 'published' AND (n.expires_on IS NULL OR n.expires_on >= CURDATE())
              AND NOT EXISTS (SELECT 1 FROM guardian_notice_acknowledgements a
                  WHERE a.notice_id = n.id AND a.guardian_user_id = :guardian_id)
              AND EXISTS (SELECT 1 FROM guardian_student_links l WHERE l.guardian_user_id = :linked_guardian_id
                  AND l.school_id = n.school_id AND l.status = 'active'
                  AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
                      WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                        AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                        AND (ua.active_to IS NULL OR ua.active_to >= CURDATE())))");
        $unreadNotices->execute(['guardian_id' => $guardianId, 'linked_guardian_id' => $guardianId]);
        echo json_encode([
            'success' => true,
            'unread_reply_count' => (int) $unreadReplies->fetchColumn(),
            'pending_meeting_count' => (int) $pendingMeetings->fetchColumn(),
            'unread_notice_count' => (int) $unreadNotices->fetchColumn(),
        ]);
        exit;
    }

    $studentsStmt = $pdo->prepare("SELECT s.id AS student_id, s.school_id, s.student_number, s.first_name, s.last_name, s.status AS student_status, sc.name AS school_name
        FROM guardian_student_links l
        JOIN students s ON s.id = l.student_id AND s.school_id = l.school_id
        JOIN schools sc ON sc.id = l.school_id
        WHERE l.guardian_user_id = :guardian_id AND l.status = 'active' AND sc.status = 'active'
          AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
              WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                AND (ua.active_to IS NULL OR ua.active_to >= CURDATE()))
        ORDER BY sc.name, s.last_name, s.first_name");
    $studentsStmt->execute(['guardian_id' => $guardianId]);
    $students = $studentsStmt->fetchAll();
    $studentIds = array_map('intval', array_column($students, 'student_id'));
    $studentScopes = [];
    foreach ($students as $student) $studentScopes[(int) $student['student_id']] = (int) $student['school_id'];

    $attendanceByStudent = [];
    $attendanceRecent = [];
    $reportsByStudent = [];
    $disciplinaryCases = [];
    $marks = implode(',', array_fill(0, count($studentIds), '?'));
    if ($studentIds) {
        $attendanceStmt = $pdo->prepare("SELECT student_id, school_id,
                COUNT(*) AS recorded_count,
                SUM(status = 'present') AS present_count,
                SUM(status = 'absent') AS absent_count,
                SUM(status = 'late') AS late_count,
                SUM(status = 'excused') AS excused_count
            FROM student_attendance
            WHERE student_id IN ({$marks}) AND attendance_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
            GROUP BY student_id, school_id");
        $attendanceStmt->execute($studentIds);
        foreach ($attendanceStmt->fetchAll() as $row) {
            $studentId = (int) $row['student_id'];
            if (($studentScopes[$studentId] ?? 0) !== (int) $row['school_id']) continue;
            $attendanceByStudent[$studentId] = [
                'recorded_count' => (int) $row['recorded_count'],
                'present_count' => (int) $row['present_count'],
                'absent_count' => (int) $row['absent_count'],
                'late_count' => (int) $row['late_count'],
                'excused_count' => (int) $row['excused_count'],
            ];
        }
        $recentStmt = $pdo->prepare("SELECT a.id AS attendance_id, a.student_id, a.school_id, a.attendance_date, a.status,
                a.class_name, a.subject, m.status AS explanation_status, m.staff_reply AS explanation_reply
            FROM student_attendance a
            LEFT JOIN guardian_messages m ON m.attendance_id = a.id AND m.school_id = a.school_id
                AND m.guardian_user_id = ? AND m.message_type = 'absence_explanation'
            WHERE a.student_id IN ({$marks}) AND a.attendance_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
            ORDER BY a.attendance_date DESC, a.id DESC LIMIT 100");
        $recentStmt->execute(array_merge([$guardianId], $studentIds));
        foreach ($recentStmt->fetchAll() as $row) {
            $studentId = (int) $row['student_id'];
            if (($studentScopes[$studentId] ?? 0) !== (int) $row['school_id']) continue;
            $attendanceRecent[$studentId][] = [
                'id' => (int) $row['attendance_id'],
                'date' => $row['attendance_date'],
                'status' => $row['status'],
                'class_name' => $row['class_name'],
                'subject' => $row['subject'],
                'explanation_status' => $row['explanation_status'],
                'explanation_reply' => $row['explanation_reply'],
            ];
        }
        $reportsStmt = $pdo->prepare("SELECT r.student_id, r.school_id, ay.name AS academic_year, r.term,
                r.overall_average, r.grade, r.descriptor, r.promotion_status, r.approved_at
            FROM academic_report_cards r
            JOIN academic_years ay ON ay.id = r.academic_year_id AND ay.school_id = r.school_id
            WHERE r.student_id IN ({$marks}) AND r.status = 'approved'
            ORDER BY ay.ends_on DESC, r.term DESC");
        $reportsStmt->execute($studentIds);
        foreach ($reportsStmt->fetchAll() as $row) {
            $studentId = (int) $row['student_id'];
            if (($studentScopes[$studentId] ?? 0) !== (int) $row['school_id']) continue;
            $reportsByStudent[$studentId][] = [
                'academic_year' => $row['academic_year'],
                'term' => (int) $row['term'],
                'overall_average' => $row['overall_average'] === null ? null : (float) $row['overall_average'],
                'grade' => $row['grade'],
                'descriptor' => $row['descriptor'],
                'promotion_status' => $row['promotion_status'],
                'approved_at' => $row['approved_at'],
            ];
        }
        $disciplinaryStmt = $pdo->prepare("SELECT dc.id, dc.student_id, dc.school_id, sc.name AS school_name,
                CONCAT(st.first_name, ' ', st.last_name) AS student_name,
                CONCAT(reporter.first_name, ' ', reporter.last_name) AS teacher_name,
                ay.name AS academic_year, dc.term, dc.class_name, dc.incident_date, dc.incident_type,
                dc.description, dc.action_taken, dc.status, dc.created_at
            FROM disciplinary_cases dc
            JOIN students st ON st.id = dc.student_id AND st.school_id = dc.school_id
            JOIN schools sc ON sc.id = dc.school_id AND sc.status = 'active'
            JOIN academic_years ay ON ay.id = dc.academic_year_id AND ay.school_id = dc.school_id
            JOIN users reporter ON reporter.id = dc.reported_by_user_id
            WHERE dc.student_id IN ({$marks})
              AND EXISTS (SELECT 1 FROM guardian_student_links l
                  WHERE l.guardian_user_id = ? AND l.student_id = dc.student_id
                    AND l.school_id = dc.school_id AND l.status = 'active'
                    AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
                        WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                          AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                          AND (ua.active_to IS NULL OR ua.active_to >= CURDATE())))
            ORDER BY dc.incident_date DESC, dc.id DESC");
        $disciplinaryStmt->execute(array_merge($studentIds, [$guardianId]));
        $disciplinaryCases = $disciplinaryStmt->fetchAll();
    }

    foreach ($students as &$student) {
        $studentId = (int) $student['student_id'];
        $student['attendance_90_days'] = $attendanceByStudent[$studentId] ?? [
            'recorded_count' => 0, 'present_count' => 0, 'absent_count' => 0, 'late_count' => 0, 'excused_count' => 0,
        ];
        $student['recent_attendance'] = $attendanceRecent[$studentId] ?? [];
        $student['report_cards'] = $reportsByStudent[$studentId] ?? [];
    }
    unset($student);

    $meetings = $pdo->prepare("SELECT m.id, m.school_id, s.name AS school_name, m.title, m.starts_at, m.ends_at, m.venue,
            r.response AS guardian_response
        FROM school_meetings m
        JOIN schools s ON s.id = m.school_id AND s.status = 'active'
        LEFT JOIN guardian_meeting_responses r ON r.meeting_id = m.id AND r.guardian_user_id = :response_guardian_id
        WHERE m.meeting_type = 'Parent / guardian' AND m.starts_at >= NOW()
          AND EXISTS (SELECT 1 FROM guardian_student_links l
              WHERE l.guardian_user_id = :linked_guardian_id AND l.school_id = m.school_id AND l.status = 'active'
                AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
                    WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                      AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                      AND (ua.active_to IS NULL OR ua.active_to >= CURDATE())))
        ORDER BY m.starts_at LIMIT 30");
    $meetings->execute(['response_guardian_id' => $guardianId, 'linked_guardian_id' => $guardianId]);
    $notices = $pdo->prepare("SELECT n.id, n.school_id, s.name AS school_name, n.title, n.body, n.expires_on, n.created_at,
            a.acknowledged_at
        FROM school_notices n
        JOIN schools s ON s.id = n.school_id AND s.status = 'active'
        LEFT JOIN guardian_notice_acknowledgements a ON a.notice_id = n.id AND a.guardian_user_id = :ack_guardian_id
        WHERE n.status = 'published' AND (n.expires_on IS NULL OR n.expires_on >= CURDATE())
          AND EXISTS (SELECT 1 FROM guardian_student_links l
              WHERE l.guardian_user_id = :linked_guardian_id AND l.school_id = n.school_id AND l.status = 'active'
                AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
                    WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                      AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                      AND (ua.active_to IS NULL OR ua.active_to >= CURDATE())))
        ORDER BY n.created_at DESC LIMIT 50");
    $notices->execute(['ack_guardian_id' => $guardianId, 'linked_guardian_id' => $guardianId]);
    $messages = $pdo->prepare("SELECT m.id, m.student_id, m.school_id, s.name AS school_name,
            st.first_name AS student_first_name, st.last_name AS student_last_name,
            m.subject, m.body, m.staff_reply, m.status, m.message_type, m.attendance_id, m.created_at, m.replied_at,
            m.guardian_reply_read_at
        FROM guardian_messages m
        JOIN schools s ON s.id = m.school_id AND s.status = 'active'
        JOIN students st ON st.id = m.student_id AND st.school_id = m.school_id
        WHERE m.guardian_user_id = :guardian_id
          AND EXISTS (SELECT 1 FROM guardian_student_links l WHERE l.guardian_user_id = m.guardian_user_id
              AND l.student_id = m.student_id AND l.school_id = m.school_id AND l.status = 'active'
              AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
                  WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                    AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                    AND (ua.active_to IS NULL OR ua.active_to >= CURDATE())))
        ORDER BY m.created_at DESC LIMIT 50");
    $messages->execute(['guardian_id' => $guardianId]);
    echo json_encode([
        'success' => true,
        'guardian_name' => trim($user['first_name'] . ' ' . $user['last_name']),
        'students' => $students,
        'meetings' => $meetings->fetchAll(),
        'notices' => $notices->fetchAll(),
        'disciplinary_cases' => $disciplinaryCases,
        'messages' => $messages->fetchAll(),
    ]);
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

$action = trim((string) ($_POST['action'] ?? ''));
try {
    $pdo->beginTransaction();
    if ($action === 'acknowledge_notice') {
        $noticeId = filter_var($_POST['notice_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$noticeId) throw new DomainException('Select a valid notice.');
        $notice = $pdo->prepare("SELECT n.id, n.school_id FROM school_notices n
            WHERE n.id = :id AND n.status = 'published' AND (n.expires_on IS NULL OR n.expires_on >= CURDATE())
              AND EXISTS (SELECT 1 FROM guardian_student_links l WHERE l.guardian_user_id = :guardian_id
                  AND l.school_id = n.school_id AND l.status = 'active'
                  AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
                      WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                        AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                        AND (ua.active_to IS NULL OR ua.active_to >= CURDATE()))) LIMIT 1");
        $notice->execute(['id' => (int) $noticeId, 'guardian_id' => $guardianId]);
        $row = $notice->fetch();
        if (!$row) throw new DomainException('Notice not found in your linked school.');
        $ack = $pdo->prepare('INSERT INTO guardian_notice_acknowledgements (notice_id, guardian_user_id, acknowledged_at)
            VALUES (:notice_id, :guardian_id, NOW())
            ON DUPLICATE KEY UPDATE acknowledged_at = VALUES(acknowledged_at)');
        $ack->execute(['notice_id' => (int) $noticeId, 'guardian_id' => $guardianId]);
        ame_guardian_portal_audit($pdo, $guardianId, (int) $row['school_id'], 'guardian_notice_acknowledged', 'school_notice', (string) $noticeId);
        $message = 'Notice acknowledged.';
    } elseif ($action === 'mark_reply_read') {
        $messageId = filter_var($_POST['message_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$messageId) throw new DomainException('Select a valid school reply.');
        $messageCheck = $pdo->prepare("SELECT m.id, m.school_id FROM guardian_messages m
            JOIN schools sc ON sc.id = m.school_id AND sc.status = 'active'
            JOIN students st ON st.id = m.student_id AND st.school_id = m.school_id
            WHERE m.id = :message_id AND m.guardian_user_id = :guardian_id
              AND m.staff_reply IS NOT NULL
              AND EXISTS (SELECT 1 FROM guardian_student_links l WHERE l.guardian_user_id = m.guardian_user_id
                  AND l.student_id = m.student_id AND l.school_id = m.school_id AND l.status = 'active'
                  AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
                      WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                        AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                        AND (ua.active_to IS NULL OR ua.active_to >= CURDATE()))) LIMIT 1");
        $messageCheck->execute(['message_id' => (int) $messageId, 'guardian_id' => $guardianId]);
        $row = $messageCheck->fetch();
        if (!$row) throw new DomainException('School reply not found in your active guardian links.');
        $markRead = $pdo->prepare("UPDATE guardian_messages SET guardian_reply_read_at = NOW()
            WHERE id = :message_id AND guardian_user_id = :guardian_id AND guardian_reply_read_at IS NULL");
        $markRead->execute(['message_id' => (int) $messageId, 'guardian_id' => $guardianId]);
        $message = 'School reply marked as read.';
    } elseif ($action === 'meeting_response') {
        $meetingId = filter_var($_POST['meeting_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $response = trim((string) ($_POST['response'] ?? ''));
        if (!$meetingId || !in_array($response, ['attending', 'not_attending'], true)) throw new DomainException('Choose a valid meeting response.');
        $meeting = $pdo->prepare("SELECT m.id, m.school_id FROM school_meetings m
            WHERE m.id = :id AND m.meeting_type = 'Parent / guardian' AND m.starts_at >= NOW()
              AND EXISTS (SELECT 1 FROM guardian_student_links l WHERE l.guardian_user_id = :guardian_id
                  AND l.school_id = m.school_id AND l.status = 'active'
                  AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
                      WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                        AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                        AND (ua.active_to IS NULL OR ua.active_to >= CURDATE()))) LIMIT 1");
        $meeting->execute(['id' => (int) $meetingId, 'guardian_id' => $guardianId]);
        $row = $meeting->fetch();
        if (!$row) throw new DomainException('Meeting not found in your linked school.');
        $save = $pdo->prepare('INSERT INTO guardian_meeting_responses (meeting_id, guardian_user_id, response)
            VALUES (:meeting_id, :guardian_id, :response)
            ON DUPLICATE KEY UPDATE response = VALUES(response)');
        $save->execute(['meeting_id' => (int) $meetingId, 'guardian_id' => $guardianId, 'response' => $response]);
        ame_guardian_portal_audit($pdo, $guardianId, (int) $row['school_id'], 'guardian_meeting_response_saved', 'school_meeting', (string) $meetingId, ['response' => $response]);
        $message = 'Meeting response saved.';
    } elseif ($action === 'send_message') {
        $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $subject = trim((string) ($_POST['subject'] ?? ''));
        $body = trim((string) ($_POST['body'] ?? ''));
        if (!$studentId || $subject === '' || $body === '' || mb_strlen($subject, 'UTF-8') > 160 || mb_strlen($body, 'UTF-8') > 2000) {
            throw new DomainException('Enter a subject and message of no more than 2,000 characters.');
        }
        $rateLimit = $pdo->prepare('SELECT COUNT(*) FROM guardian_messages WHERE guardian_user_id = :guardian_id AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)');
        $rateLimit->execute(['guardian_id' => $guardianId]);
        if ((int) $rateLimit->fetchColumn() >= 10) throw new DomainException('You have reached the hourly message limit. Please try again later.');
        $link = $pdo->prepare("SELECT l.school_id FROM guardian_student_links l
            JOIN students s ON s.id = l.student_id AND s.school_id = l.school_id
            JOIN schools sc ON sc.id = l.school_id AND sc.status = 'active'
            WHERE l.guardian_user_id = :guardian_id AND l.student_id = :student_id
              AND l.status = 'active' AND s.status = 'active'
              AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
                  WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                    AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                    AND (ua.active_to IS NULL OR ua.active_to >= CURDATE())) LIMIT 1");
        $link->execute(['guardian_id' => $guardianId, 'student_id' => (int) $studentId]);
        $schoolId = $link->fetchColumn();
        if (!$schoolId) throw new DomainException('Learner not found in your active guardian links.');
        $insert = $pdo->prepare("INSERT INTO guardian_messages (guardian_user_id, student_id, school_id, subject, body, status)
            VALUES (:guardian_id, :student_id, :school_id, :subject, :body, 'open')");
        $insert->execute(['guardian_id' => $guardianId, 'student_id' => (int) $studentId, 'school_id' => (int) $schoolId, 'subject' => $subject, 'body' => $body]);
        $messageId = (int) $pdo->lastInsertId();
        ame_guardian_portal_audit($pdo, $guardianId, (int) $schoolId, 'guardian_message_sent', 'guardian_message', (string) $messageId);
        $message = 'Your message was sent to the school.';
    } elseif ($action === 'send_attendance_explanation') {
        $attendanceId = filter_var($_POST['attendance_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $body = trim((string) ($_POST['body'] ?? ''));
        if (!$attendanceId || $body === '' || mb_strlen($body, 'UTF-8') > 2000) {
            throw new DomainException('Enter an explanation of no more than 2,000 characters for a recent recorded absence.');
        }
        $rateLimit = $pdo->prepare('SELECT COUNT(*) FROM guardian_messages WHERE guardian_user_id = :guardian_id AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)');
        $rateLimit->execute(['guardian_id' => $guardianId]);
        if ((int) $rateLimit->fetchColumn() >= 10) throw new DomainException('You have reached the hourly message limit. Please try again later.');
        $attendance = $pdo->prepare("SELECT a.id, a.student_id, a.school_id, a.attendance_date
            FROM student_attendance a
            JOIN guardian_student_links l ON l.student_id = a.student_id AND l.school_id = a.school_id
                AND l.guardian_user_id = :guardian_id AND l.status = 'active'
            JOIN students s ON s.id = a.student_id AND s.school_id = a.school_id AND s.status = 'active'
            JOIN schools sc ON sc.id = a.school_id AND sc.status = 'active'
            WHERE a.id = :attendance_id AND a.status = 'absent'
                AND a.attendance_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND CURDATE()
                AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
                    WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                      AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                      AND (ua.active_to IS NULL OR ua.active_to >= CURDATE()))
            LIMIT 1");
        $attendance->execute(['guardian_id' => $guardianId, 'attendance_id' => (int) $attendanceId]);
        $record = $attendance->fetch();
        if (!$record) throw new DomainException('That recent recorded absence is no longer available for an explanation.');
        $existing = $pdo->prepare("SELECT id FROM guardian_messages
            WHERE guardian_user_id = :guardian_id AND attendance_id = :attendance_id AND message_type = 'absence_explanation' LIMIT 1");
        $existing->execute(['guardian_id' => $guardianId, 'attendance_id' => (int) $attendanceId]);
        if ($existing->fetchColumn()) throw new DomainException('An explanation has already been sent for this attendance entry.');
        $subject = 'Attendance entry explanation · ' . $record['attendance_date'];
        $insert = $pdo->prepare("INSERT INTO guardian_messages
            (guardian_user_id, student_id, school_id, attendance_id, message_type, subject, body, status)
            VALUES (:guardian_id, :student_id, :school_id, :attendance_id, 'absence_explanation', :subject, :body, 'open')");
        $insert->execute([
            'guardian_id' => $guardianId,
            'student_id' => (int) $record['student_id'],
            'school_id' => (int) $record['school_id'],
            'attendance_id' => (int) $attendanceId,
            'subject' => $subject,
            'body' => $body,
        ]);
        $messageId = (int) $pdo->lastInsertId();
        ame_guardian_portal_audit($pdo, $guardianId, (int) $record['school_id'], 'guardian_attendance_explanation_sent', 'guardian_message', (string) $messageId, ['attendance_id' => (int) $attendanceId]);
        $message = 'Your explanation was sent to the school for this attendance entry.';
    } else {
        throw new DomainException('Unknown guardian portal action.');
    }
    $pdo->commit();
    echo json_encode(['success' => true, 'message' => $message]);
} catch (DomainException $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if (isset($exception->errorInfo[0]) && $exception->errorInfo[0] === '23000' && $action === 'send_attendance_explanation') {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'An explanation has already been sent for this attendance entry.']);
        exit;
    }
    error_log('Guardian portal database action failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Your request could not be completed. Please retry or contact the school.']);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Guardian portal action failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Your request could not be completed. Please retry or contact the school.']);
}
