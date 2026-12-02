<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();

class AttendanceConflictException extends RuntimeException
{
}

if (!in_array($user['role_code'], ['TEACHER', 'PRINCIPAL', 'SECRETARY', 'SYSTEM_ADMIN'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Attendance and learner support are not available to this position.']);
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

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $year = filter_var($_GET['year'] ?? date('Y'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
    $term = filter_var($_GET['term'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
    $className = trim((string) ($_GET['class_name'] ?? ''));
    $subject = trim((string) ($_GET['subject'] ?? ($teacherStaff['subject'] ?? '')));
    $date = trim((string) ($_GET['date'] ?? date('Y-m-d')));
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$year || !$term || $className === '' || !$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid year, term, class, and attendance date.']);
        exit;
    }

    $schoolId = $teacherStaff ? (int) $teacherStaff['school_id'] : ($user['is_admin'] ? (int) ($_GET['school_id'] ?? 0) : (int) $user['school_id']);
    if ($user['role_code'] === 'PRINCIPAL') {
        $schoolId = (int) $user['school_id'];
    }
    if ($schoolId < 1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid school.']);
        exit;
    }

    $yearStmt = $pdo->prepare('SELECT id FROM academic_years WHERE school_id = :school_id AND name = :year LIMIT 1');
    $yearStmt->execute(['school_id' => $schoolId, 'year' => (string) $year]);
    $yearId = (int) $yearStmt->fetchColumn();

    $params = ['school_id' => $schoolId, 'year_id' => $yearId, 'term' => $term, 'class_name' => $className];
    $subjectClause = '';
    if ($subject !== '') {
        $subjectClause = ' AND r.subject = :subject';
        $params['subject'] = $subject;
    }
    $rosterTeacherClause = '';
    if ($teacherStaff) {
        $rosterTeacherClause = ' AND r.staff_member_id = :staff_id';
        $params['staff_id'] = (int) $teacherStaff['id'];
    }
    $rosterStmt = $pdo->prepare('SELECT r.student_id, st.student_number, r.student_name
        FROM teacher_class_roster r
        LEFT JOIN students st ON st.id = r.student_id AND st.school_id = r.school_id
        WHERE r.school_id = :school_id AND r.academic_year_id = :year_id AND r.term = :term AND r.class_name = :class_name' . $subjectClause . $rosterTeacherClause . '
        ORDER BY r.student_name');
    $rosterStmt->execute($params);

    $attendanceParams = ['school_id' => $schoolId, 'year_id' => $yearId, 'term' => $term, 'class_name' => $className, 'date' => $date];
    $attendanceSubjectClause = '';
    if ($subject !== '') {
        $attendanceSubjectClause = ' AND a.subject = :subject';
        $attendanceParams['subject'] = $subject;
    }
    $attendanceTeacherClause = '';
    if ($teacherStaff) {
        $attendanceTeacherClause = ' AND a.staff_member_id = :staff_id';
        $attendanceParams['staff_id'] = (int) $teacherStaff['id'];
    }
    $attendanceStmt = $pdo->prepare('SELECT a.student_id, a.student_name, a.status, a.note, a.updated_at
        FROM student_attendance a
        WHERE a.school_id = :school_id AND a.academic_year_id = :year_id AND a.term = :term AND a.class_name = :class_name AND a.attendance_date = :date' . $attendanceSubjectClause . $attendanceTeacherClause);
    $attendanceStmt->execute($attendanceParams);
    $attendance = [];
    foreach ($attendanceStmt->fetchAll() as $row) {
        $key = $row['student_id'] !== null ? 'id:' . (int) $row['student_id'] : 'name:' . $row['student_name'];
        $attendance[$key] = $row;
    }

    $notesParams = ['school_id' => $schoolId, 'year_id' => $yearId, 'term' => $term, 'class_name' => $className];
    $notesSubjectClause = '';
    if ($subject !== '') {
        $notesSubjectClause = ' AND n.subject = :subject';
        $notesParams['subject'] = $subject;
    }
    $notesTeacherClause = '';
    if ($teacherStaff) {
        $notesTeacherClause = ' AND (n.staff_member_id = :staff_id OR n.assigned_to_staff_member_id = :assigned_staff_id)';
        $notesParams['staff_id'] = (int) $teacherStaff['id'];
        $notesParams['assigned_staff_id'] = (int) $teacherStaff['id'];
    }
    $notesStmt = $pdo->prepare('SELECT n.id, n.student_id, n.student_name, n.note_type, n.note, n.intervention_type, n.action_taken, n.assigned_to_staff_member_id, n.follow_up_date, n.status, n.outcome, n.created_at
        FROM learner_support_notes n
        WHERE n.school_id = :school_id AND n.academic_year_id = :year_id AND n.term = :term AND n.class_name = :class_name' . $notesSubjectClause . $notesTeacherClause . ' ORDER BY n.created_at DESC');
    $notesStmt->execute($notesParams);

    echo json_encode(['success' => true, 'roster' => $rosterStmt->fetchAll(), 'attendance' => $attendance, 'notes' => $notesStmt->fetchAll()]);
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

$action = (string) ($_POST['action'] ?? 'save_attendance');
if ($action === 'review_support_note') {
    $noteId = filter_var($_POST['note_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $statusAfter = trim((string) ($_POST['status_after'] ?? ''));
    $outcome = trim((string) ($_POST['outcome'] ?? ''));
    $reviewNote = trim((string) ($_POST['review_note'] ?? ''));
    if (!$noteId || !in_array($statusAfter, ['open', 'in_progress', 'resolved'], true)
        || !in_array($outcome, ['pending', 'improved', 'no_change', 'declined', 'referred'], true)
        || $reviewNote === '' || strlen($reviewNote) > 1000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide a valid case, status, outcome, and review note of 1000 characters or fewer.']);
        exit;
    }

    $noteStmt = $pdo->prepare('SELECT id, school_id, staff_member_id, assigned_to_staff_member_id, academic_year_id,
            term, class_name, subject, student_id, created_at, status, baseline_mark_average, baseline_attendance_rate
        FROM learner_support_notes WHERE id = :id LIMIT 1');
    $noteStmt->execute(['id' => $noteId]);
    $supportNote = $noteStmt->fetch();
    $canReviewNote = $supportNote && (
        $user['is_admin']
        || ((int) $supportNote['school_id'] === (int) $user['school_id']
            && ($user['role_code'] !== 'TEACHER'
                || in_array((int) ($teacherStaff['id'] ?? 0), [
                    (int) ($supportNote['staff_member_id'] ?? 0),
                    (int) ($supportNote['assigned_to_staff_member_id'] ?? 0),
                ], true)))
    );
    if (!$canReviewNote) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Support case not found in your authorized scope.']);
        exit;
    }
    if ($supportNote['status'] === 'resolved') {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'Resolved cases cannot receive another follow-up review.']);
        exit;
    }

    try {
        $pdo->beginTransaction();
        $caseLock = $pdo->prepare('SELECT status FROM learner_support_notes WHERE id = :id AND school_id = :school_id LIMIT 1 FOR UPDATE');
        $caseLock->execute(['id' => $noteId, 'school_id' => (int) $supportNote['school_id']]);
        $lockedStatus = $caseLock->fetchColumn();
        if (!in_array($lockedStatus, ['open', 'in_progress'], true)) {
            throw new DomainException('The support case changed before this review was saved. Refresh and retry.');
        }
        $reviewMarkAverage = null;
        $reviewAttendanceRate = null;
        if ($supportNote['student_id'] !== null) {
            $reviewMarkStmt = $pdo->prepare('SELECT ROUND(AVG(mark), 2) FROM teacher_student_marks
                WHERE school_id = :school_id AND student_id = :student_id AND academic_year_id = :year_id
                  AND term = :term AND class_name = :class_name AND subject <=> :subject AND submitted_at > :created_at');
            $reviewMarkStmt->execute([
                'school_id' => (int) $supportNote['school_id'],
                'student_id' => (int) $supportNote['student_id'],
                'year_id' => (int) $supportNote['academic_year_id'],
                'term' => (int) $supportNote['term'],
                'class_name' => $supportNote['class_name'],
                'subject' => $supportNote['subject'],
                'created_at' => $supportNote['created_at'],
            ]);
            $reviewMarkAverage = $reviewMarkStmt->fetchColumn();

            $reviewAttendanceStmt = $pdo->prepare('SELECT ROUND(AVG(status = \'present\') * 100, 2) FROM student_attendance
                WHERE school_id = :school_id AND student_id = :student_id AND academic_year_id = :year_id
                  AND term = :term AND class_name = :class_name AND subject <=> :subject AND submitted_at > :created_at');
            $reviewAttendanceStmt->execute([
                'school_id' => (int) $supportNote['school_id'],
                'student_id' => (int) $supportNote['student_id'],
                'year_id' => (int) $supportNote['academic_year_id'],
                'term' => (int) $supportNote['term'],
                'class_name' => $supportNote['class_name'],
                'subject' => $supportNote['subject'],
                'created_at' => $supportNote['created_at'],
            ]);
            $reviewAttendanceRate = $reviewAttendanceStmt->fetchColumn();
        }
        $reviewInsert = $pdo->prepare('INSERT INTO learner_support_case_reviews
            (school_id, learner_support_note_id, student_id, reviewer_user_id, status_after, outcome, review_note,
             baseline_mark_average, review_mark_average, baseline_attendance_rate, review_attendance_rate)
            VALUES
            (:school_id, :note_id, :student_id, :reviewer_id, :status_after, :outcome, :review_note,
             :baseline_mark_average, :review_mark_average, :baseline_attendance_rate, :review_attendance_rate)');
        $reviewInsert->execute([
            'school_id' => (int) $supportNote['school_id'],
            'note_id' => $noteId,
            'student_id' => $supportNote['student_id'] === null ? null : (int) $supportNote['student_id'],
            'reviewer_id' => (int) $user['id'],
            'status_after' => $statusAfter,
            'outcome' => $outcome,
            'review_note' => $reviewNote,
            'baseline_mark_average' => $supportNote['baseline_mark_average'],
            'review_mark_average' => $reviewMarkAverage,
            'baseline_attendance_rate' => $supportNote['baseline_attendance_rate'],
            'review_attendance_rate' => $reviewAttendanceRate,
        ]);
        $reviewId = (int) $pdo->lastInsertId();
        $update = $pdo->prepare('UPDATE learner_support_notes
            SET status = :status, outcome = :outcome
            WHERE id = :id AND school_id = :school_id AND status IN (\'open\', \'in_progress\')');
        $update->execute([
            'status' => $statusAfter,
            'outcome' => $outcome,
            'id' => $noteId,
            'school_id' => (int) $supportNote['school_id'],
        ]);
        $audit = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
            VALUES (:school_id, :actor_id, \'learner_support_case_reviewed\', \'learner_support_note\', :entity_id, \'success\', :metadata, NOW())');
        $audit->execute([
            'school_id' => (int) $supportNote['school_id'],
            'actor_id' => (int) $user['id'],
            'entity_id' => (string) $noteId,
            'metadata' => json_encode([
                'review_id' => $reviewId,
                'status_after' => $statusAfter,
                'outcome' => $outcome,
                'baseline_mark_average' => $supportNote['baseline_mark_average'],
                'review_mark_average' => $reviewMarkAverage,
                'baseline_attendance_rate' => $supportNote['baseline_attendance_rate'],
                'review_attendance_rate' => $reviewAttendanceRate,
            ], JSON_THROW_ON_ERROR),
        ]);
        $pdo->commit();
        echo json_encode([
            'success' => true,
            'message' => 'Follow-up review recorded.',
            'review' => [
                'reviewed_at' => date('Y-m-d H:i:s'),
                'baseline_mark_average' => $supportNote['baseline_mark_average'],
                'review_mark_average' => $reviewMarkAverage,
                'baseline_attendance_rate' => $supportNote['baseline_attendance_rate'],
                'review_attendance_rate' => $reviewAttendanceRate,
            ],
        ]);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Learner support case review failed: ' . $error->getMessage());
        if ($error instanceof DomainException) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => $error->getMessage()]);
            exit;
        }
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Follow-up review could not be saved.']);
    }
    exit;
}

if ($action === 'update_support_note') {
    $noteId = filter_var($_POST['note_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $status = trim((string) ($_POST['status'] ?? ''));
    if (!$noteId || !in_array($status, ['open', 'in_progress', 'resolved'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid support case and status.']);
        exit;
    }

    $noteStmt = $pdo->prepare('SELECT id, school_id, staff_member_id, assigned_to_staff_member_id, status, outcome, intervention_type, action_taken, follow_up_date
        FROM learner_support_notes WHERE id = :id LIMIT 1');
    $noteStmt->execute(['id' => $noteId]);
    $supportNote = $noteStmt->fetch();
    $canUpdateNote = $supportNote && (
        $user['is_admin']
        || ((int) $supportNote['school_id'] === (int) $user['school_id']
            && ($user['role_code'] !== 'TEACHER'
                || in_array((int) ($teacherStaff['id'] ?? 0), [
                    (int) ($supportNote['staff_member_id'] ?? 0),
                    (int) ($supportNote['assigned_to_staff_member_id'] ?? 0),
                ], true)))
    );
    if (!$canUpdateNote) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Support case not found in your authorized scope.']);
        exit;
    }

    $outcome = trim((string) ($_POST['outcome'] ?? $supportNote['outcome']));
    $interventionType = trim((string) ($_POST['intervention_type'] ?? $supportNote['intervention_type']));
    $actionTaken = trim((string) ($_POST['action_taken'] ?? $supportNote['action_taken']));
    $followUp = trim((string) ($_POST['follow_up_date'] ?? $supportNote['follow_up_date']));
    $assignedInput = trim((string) ($_POST['assigned_to_staff_member_id'] ?? ($supportNote['assigned_to_staff_member_id'] ?? '')));
    $assignedStaffId = $assignedInput === '' ? null : filter_var($assignedInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $parsedFollowUp = $followUp === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $followUp);
    if (!in_array($outcome, ['pending', 'improved', 'no_change', 'declined', 'referred'], true)
        || !in_array($interventionType, ['remedial_lesson', 'parent_meeting', 'counseling_referral', 'bursary_referral', 'attendance_plan', 'other'], true)
        || strlen($actionTaken) > 1000
        || ($assignedInput !== '' && $assignedStaffId === false)
        || ($followUp !== '' && (!$parsedFollowUp || $parsedFollowUp->format('Y-m-d') !== $followUp))) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide valid case owner, intervention, action, outcome, and follow-up details.']);
        exit;
    }
    if ($assignedStaffId !== null) {
        $assignedCheck = $pdo->prepare("SELECT id FROM staff_members
            WHERE id = :id AND school_id = :school_id AND status = 'active' LIMIT 1");
        $assignedCheck->execute(['id' => $assignedStaffId, 'school_id' => (int) $supportNote['school_id']]);
        if (!$assignedCheck->fetchColumn()) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Choose an active case owner from the learner’s school.']);
            exit;
        }
    }

    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare('UPDATE learner_support_notes
            SET status = :status, outcome = :outcome, intervention_type = :intervention_type,
                action_taken = :action_taken, assigned_to_staff_member_id = :assigned_to_staff_member_id,
                follow_up_date = :follow_up_date
            WHERE id = :id AND school_id = :school_id');
        $update->execute([
            'status' => $status,
            'outcome' => $outcome,
            'intervention_type' => $interventionType,
            'action_taken' => $actionTaken === '' ? null : $actionTaken,
            'assigned_to_staff_member_id' => $assignedStaffId,
            'follow_up_date' => $followUp === '' ? null : $followUp,
            'id' => $noteId,
            'school_id' => (int) $supportNote['school_id'],
        ]);
        $audit = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
            VALUES (:school_id, :actor_id, \'learner_support_status_updated\', \'learner_support_note\', :entity_id, \'success\', :metadata, NOW())');
        $audit->execute([
            'school_id' => (int) $supportNote['school_id'],
            'actor_id' => (int) $user['id'],
            'entity_id' => (string) $noteId,
            'metadata' => json_encode([
                'status_from' => $supportNote['status'],
                'status_to' => $status,
                'outcome_from' => $supportNote['outcome'],
                'outcome_to' => $outcome,
                'assigned_to_staff_member_id' => $assignedStaffId,
                'action_taken_updated' => $actionTaken !== (string) ($supportNote['action_taken'] ?? ''),
            ], JSON_THROW_ON_ERROR),
        ]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Learner support case updated.']);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Learner support case update failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Learner support case could not be updated.']);
    }
    exit;
}

if ($action === 'save_attendance') {
    if ($user['role_code'] !== 'TEACHER' || !$teacherStaff) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Only teachers can record class attendance.']);
        exit;
    }
    $year = filter_var($_POST['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
    $term = filter_var($_POST['term'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
    $className = trim((string) ($_POST['class_name'] ?? ''));
    $subject = trim((string) ($_POST['subject'] ?? $teacherStaff['subject']));
    $date = trim((string) ($_POST['date'] ?? date('Y-m-d')));
    $rows = json_decode((string) ($_POST['attendance_json'] ?? ''), true);
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$year || !$term || $className === '' || !$parsedDate || $parsedDate->format('Y-m-d') !== $date || !is_array($rows) || count($rows) < 1 || count($rows) > 1000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide valid attendance details and at least one learner row.']);
        exit;
    }

    $requestId = trim((string) ($_POST['offline_request_id'] ?? ''));
    if ($requestId !== '' && preg_match('/^[a-f0-9-]{36}$/iD', $requestId) !== 1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'The offline sync identifier is invalid.']);
        exit;
    }
    $offlineSync = ($_POST['offline_sync'] ?? '') === '1';
    if ($offlineSync) {
        $deviceId = trim((string) ($_POST['offline_device_id'] ?? ''));
        $deviceToken = trim((string) ($_POST['offline_device_token'] ?? ''));
        if ($requestId === '' || preg_match('/^[a-f0-9-]{36}$/iD', $deviceId) !== 1
            || preg_match('/^[a-f0-9]{64}$/iD', $deviceToken) !== 1) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'An approved device credential is required to sync offline attendance.']);
            exit;
        }
        $deviceStmt = $pdo->prepare("SELECT device_token_hash FROM managed_attendance_devices
            WHERE device_id = :device_id AND school_id = :school_id AND user_id = :user_id AND status = 'approved'
            LIMIT 1");
        $deviceStmt->execute([
            'device_id' => $deviceId,
            'school_id' => (int) $teacherStaff['school_id'],
            'user_id' => (int) $user['id'],
        ]);
        $deviceTokenHash = $deviceStmt->fetchColumn();
        if (!$deviceTokenHash || !hash_equals($deviceTokenHash, hash('sha256', $deviceToken))) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'This browser is not approved for offline attendance. Contact your principal or AME administrator.']);
            exit;
        }
        $pdo->prepare('UPDATE managed_attendance_devices SET last_seen_at = NOW()
            WHERE device_id = :device_id AND school_id = :school_id AND user_id = :user_id AND status = \'approved\'')
            ->execute([
                'device_id' => $deviceId,
                'school_id' => (int) $teacherStaff['school_id'],
                'user_id' => (int) $user['id'],
            ]);
    }
    $requestHash = hash('sha256', json_encode([
        'year' => (int) $year,
        'term' => (int) $term,
        'class_name' => $className,
        'subject' => $subject,
        'date' => $date,
        'rows' => $rows,
    ], JSON_THROW_ON_ERROR));
    if ($requestId !== '') {
        $pdo->prepare('DELETE FROM offline_attendance_sync_requests WHERE expires_at < NOW()')->execute();
        $requestStmt = $pdo->prepare('SELECT school_id, user_id, payload_hash, response_json
            FROM offline_attendance_sync_requests WHERE request_id = :request_id LIMIT 1');
        $requestStmt->execute(['request_id' => $requestId]);
        $savedRequest = $requestStmt->fetch();
        if ($savedRequest) {
            if ((int) $savedRequest['school_id'] !== (int) $teacherStaff['school_id']
                || (int) $savedRequest['user_id'] !== (int) $user['id']
                || !hash_equals($savedRequest['payload_hash'], $requestHash)) {
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'This offline sync identifier has already been used for a different submission.']);
                exit;
            }
            echo $savedRequest['response_json'];
            exit;
        }
    }

    try {
        $pdo->beginTransaction();
        $yearStmt = $pdo->prepare("INSERT INTO academic_years (school_id, name, starts_on, ends_on, status) VALUES (:school_id, :name, :starts_on, :ends_on, 'active') ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
        $yearStmt->execute(['school_id' => (int) $teacherStaff['school_id'], 'name' => (string) $year, 'starts_on' => $year . '-01-01', 'ends_on' => $year . '-12-31']);
        $yearId = (int) $pdo->lastInsertId();

        $rosterCheck = $pdo->prepare('SELECT CONCAT(st.first_name, \' \', st.last_name) AS student_name
            FROM teacher_class_roster r
            JOIN students st ON st.id = r.student_id AND st.school_id = r.school_id
            WHERE r.school_id = :school_id AND r.staff_member_id = :staff_id AND r.academic_year_id = :year_id
              AND r.term = :term AND r.class_name = :class_name AND r.subject <=> :subject
              AND r.student_id = :student_id AND st.status = \'active\' LIMIT 1');
        $existingCheck = $pdo->prepare('SELECT status, note, updated_at FROM student_attendance
            WHERE school_id = :school_id AND staff_member_id = :staff_id AND academic_year_id = :year_id
              AND term = :term AND class_name = :class_name AND subject <=> :subject
              AND student_id = :student_id AND attendance_date = :attendance_date LIMIT 1');
        $updateAttendance = $pdo->prepare('UPDATE student_attendance
            SET status = :status, note = :note, student_name = :student_name, submitted_by_user_id = :user_id, submitted_at = CURRENT_TIMESTAMP
            WHERE school_id = :school_id AND staff_member_id = :staff_id AND academic_year_id = :year_id
              AND term = :term AND class_name = :class_name AND subject <=> :subject
              AND student_id = :student_id AND attendance_date = :attendance_date');
        $insertAttendance = $pdo->prepare('INSERT INTO student_attendance (school_id, staff_member_id, academic_year_id, term, class_name, subject, student_id, student_name, attendance_date, status, note, submitted_by_user_id)
            VALUES (:school_id, :staff_id, :year_id, :term, :class_name, :subject, :student_id, :student_name, :attendance_date, :status, :note, :user_id)');
        $saved = 0;
        $seenStudentIds = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException('Each attendance row must identify a learner.');
            }
            $studentId = filter_var($row['student_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $status = trim((string) ($row['status'] ?? ''));
            $note = trim((string) ($row['note'] ?? ''));
            if (!$studentId || !in_array($status, ['present', 'absent', 'late', 'excused'], true) || strlen($note) > 500) {
                throw new InvalidArgumentException('Each attendance row must have a linked learner, valid status, and note of 500 characters or fewer.');
            }
            if (isset($seenStudentIds[$studentId])) {
                throw new InvalidArgumentException('A learner appears more than once in this attendance submission.');
            }
            $seenStudentIds[$studentId] = true;
            $rosterCheck->execute([
                'school_id' => (int) $teacherStaff['school_id'],
                'staff_id' => (int) $teacherStaff['id'],
                'year_id' => $yearId,
                'term' => $term,
                'class_name' => $className,
                'subject' => $subject ?: null,
                'student_id' => $studentId,
            ]);
            $studentName = $rosterCheck->fetchColumn();
            if (!$studentName) {
                throw new DomainException('A learner is not in your selected class list. Refresh and retry.');
            }
            $baseVersionProvided = array_key_exists('base_updated_at', $row);
            $baseUpdatedAt = $row['base_updated_at'] ?? null;
            $baseStatus = $row['base_status'] ?? null;
            $baseNote = $row['base_note'] ?? null;
            if ($baseVersionProvided && (
                ($baseUpdatedAt !== null && (!is_string($baseUpdatedAt) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $baseUpdatedAt) !== 1))
                || ($baseStatus !== null && !in_array($baseStatus, ['present', 'absent', 'late', 'excused'], true))
                || ($baseNote !== null && (!is_string($baseNote) || strlen($baseNote) > 500))
            )) {
                throw new InvalidArgumentException('The attendance snapshot is invalid. Reload the class list and retry.');
            }
            $attendanceData = [
                'school_id' => (int) $teacherStaff['school_id'],
                'staff_id' => (int) $teacherStaff['id'],
                'year_id' => $yearId,
                'term' => $term,
                'class_name' => $className,
                'subject' => $subject ?: null,
                'student_id' => $studentId,
                'student_name' => $studentName,
                'attendance_date' => $date,
                'status' => $status,
                'note' => $note === '' ? null : $note,
                'user_id' => (int) $user['id'],
            ];
            $existingCheck->execute([
                'school_id' => $attendanceData['school_id'],
                'staff_id' => $attendanceData['staff_id'],
                'year_id' => $attendanceData['year_id'],
                'term' => $attendanceData['term'],
                'class_name' => $attendanceData['class_name'],
                'subject' => $attendanceData['subject'],
                'student_id' => $attendanceData['student_id'],
                'attendance_date' => $attendanceData['attendance_date'],
            ]);
            $existingAttendance = $existingCheck->fetch();
            if ($baseVersionProvided) {
                $hasSnapshot = $baseUpdatedAt !== null;
                $hasExisting = (bool) $existingAttendance;
                if ($hasSnapshot !== $hasExisting || ($hasSnapshot && (
                    ($existingAttendance['updated_at'] !== $baseUpdatedAt
                        && ($existingAttendance['status'] !== $baseStatus || (string) ($existingAttendance['note'] ?? '') !== (string) ($baseNote ?? '')))
                    || $existingAttendance['status'] !== $baseStatus
                    || (string) ($existingAttendance['note'] ?? '') !== (string) ($baseNote ?? '')
                ))) {
                    throw new AttendanceConflictException('Attendance changed after this class list was loaded. Reload the class list, review the latest entries, and submit again.');
                }
            }
            if ($existingAttendance) {
                $updateAttendance->execute($attendanceData);
            } else {
                $insertAttendance->execute($attendanceData);
            }
            $saved++;
        }
        $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at) VALUES (:school_id, :actor_id, \'class_attendance_saved\', \'student_attendance\', :entity_id, \'success\', :metadata, NOW())')->execute(['school_id' => (int) $teacherStaff['school_id'], 'actor_id' => (int) $user['id'], 'entity_id' => $className . '|' . $date, 'metadata' => json_encode(['year' => $year, 'term' => $term, 'class_name' => $className, 'subject' => $subject, 'date' => $date, 'student_count' => $saved], JSON_THROW_ON_ERROR)]);
        $response = ['success' => true, 'saved' => $saved, 'message' => $saved . ' attendance record(s) saved.'];
        if ($requestId !== '') {
            $requestInsert = $pdo->prepare('INSERT INTO offline_attendance_sync_requests
                (request_id, school_id, user_id, payload_hash, response_json, expires_at)
                VALUES (:request_id, :school_id, :user_id, :payload_hash, :response_json, DATE_ADD(NOW(), INTERVAL 7 DAY))');
            $requestInsert->execute([
                'request_id' => $requestId,
                'school_id' => (int) $teacherStaff['school_id'],
                'user_id' => (int) $user['id'],
                'payload_hash' => $requestHash,
                'response_json' => json_encode($response, JSON_THROW_ON_ERROR),
            ]);
        }
        $pdo->commit();
        echo json_encode($response);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Class attendance save failed: ' . $error->getMessage());
        if ($error instanceof AttendanceConflictException) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => $error->getMessage()]);
            exit;
        }
        if ($error instanceof InvalidArgumentException || $error instanceof DomainException) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => $error->getMessage()]);
            exit;
        }
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Attendance could not be saved.']);
    }
    exit;
}

if ($action === 'save_support_note') {
    $year = filter_var($_POST['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
    $term = filter_var($_POST['term'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
    $className = trim((string) ($_POST['class_name'] ?? ''));
    $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $noteType = trim((string) ($_POST['note_type'] ?? 'academic'));
    $note = trim((string) ($_POST['note'] ?? ''));
    $interventionType = trim((string) ($_POST['intervention_type'] ?? 'other'));
    $actionTaken = trim((string) ($_POST['action_taken'] ?? ''));
    $followUp = trim((string) ($_POST['follow_up_date'] ?? ''));
    $subject = trim((string) ($_POST['subject'] ?? ($teacherStaff['subject'] ?? '')));
    if (!$year || !$term || $className === '' || strlen($className) > 80 || !$studentId
        || $note === '' || strlen($note) > 1000 || strlen($actionTaken) > 1000
        || !in_array($noteType, ['academic', 'behaviour', 'welfare', 'attendance', 'other'], true)
        || !in_array($interventionType, ['remedial_lesson', 'parent_meeting', 'counseling_referral', 'bursary_referral', 'attendance_plan', 'other'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Select a linked learner and provide valid case and support details.']);
        exit;
    }
    $schoolId = $teacherStaff ? (int) $teacherStaff['school_id'] : ($user['is_admin'] ? (int) ($_POST['school_id'] ?? 0) : (int) $user['school_id']);
    if ($user['role_code'] === 'PRINCIPAL') {
        $schoolId = (int) $user['school_id'];
    }
    $staffId = $teacherStaff ? (int) $teacherStaff['id'] : null;
    $assignedInput = trim((string) ($_POST['assigned_to_staff_member_id'] ?? ($staffId ?? '')));
    $assignedStaffId = $assignedInput === '' ? null : filter_var($assignedInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($schoolId < 1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid school.']);
        exit;
    }
    if ($assignedInput !== '' && $assignedStaffId === false) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid case owner.']);
        exit;
    }

    $followUpDate = null;
    if ($followUp !== '') {
        $parsedFollowUp = DateTimeImmutable::createFromFormat('!Y-m-d', $followUp);
        if (!$parsedFollowUp || $parsedFollowUp->format('Y-m-d') !== $followUp) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Choose a valid follow-up date.']);
            exit;
        }
        $followUpDate = $followUp;
    }

    try {
        $pdo->beginTransaction();
        $yearStmt = $pdo->prepare("INSERT INTO academic_years (school_id, name, starts_on, ends_on, status) VALUES (:school_id, :name, :starts_on, :ends_on, 'active') ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
        $yearStmt->execute(['school_id' => $schoolId, 'name' => (string) $year, 'starts_on' => $year . '-01-01', 'ends_on' => $year . '-12-31']);
        $yearId = (int) $pdo->lastInsertId();

        $studentStmt = $pdo->prepare("SELECT id, CONCAT(first_name, ' ', last_name) AS student_name
            FROM students WHERE id = :student_id AND school_id = :school_id AND status = 'active' LIMIT 1");
        $studentStmt->execute(['student_id' => $studentId, 'school_id' => $schoolId]);
        $student = $studentStmt->fetch();
        if (!$student) {
            throw new DomainException('The selected learner is not active in this school.');
        }
        if ($teacherStaff) {
            $rosterStmt = $pdo->prepare('SELECT 1 FROM teacher_class_roster
                WHERE school_id = :school_id AND staff_member_id = :staff_id AND academic_year_id = :year_id
                  AND term = :term AND class_name = :class_name AND subject <=> :subject AND student_id = :student_id
                LIMIT 1');
            $rosterStmt->execute([
                'school_id' => $schoolId,
                'staff_id' => $staffId,
                'year_id' => $yearId,
                'term' => $term,
                'class_name' => $className,
                'subject' => $subject !== '' ? $subject : null,
                'student_id' => $studentId,
            ]);
            if (!$rosterStmt->fetchColumn()) {
                throw new DomainException('The selected learner is not in your class roster for this term.');
            }
        }
        $baselineMarkStmt = $pdo->prepare('SELECT ROUND(AVG(mark), 2) FROM teacher_student_marks
            WHERE school_id = :school_id AND student_id = :student_id AND academic_year_id = :year_id
              AND term = :term AND class_name = :class_name AND subject <=> :subject');
        $baselineMarkStmt->execute([
            'school_id' => $schoolId,
            'student_id' => $studentId,
            'year_id' => $yearId,
            'term' => $term,
            'class_name' => $className,
            'subject' => $subject !== '' ? $subject : null,
        ]);
        $baselineMarkAverage = $baselineMarkStmt->fetchColumn();
        $baselineAttendanceStmt = $pdo->prepare('SELECT ROUND(AVG(status = \'present\') * 100, 2) FROM student_attendance
            WHERE school_id = :school_id AND student_id = :student_id AND academic_year_id = :year_id
              AND term = :term AND class_name = :class_name AND subject <=> :subject');
        $baselineAttendanceStmt->execute([
            'school_id' => $schoolId,
            'student_id' => $studentId,
            'year_id' => $yearId,
            'term' => $term,
            'class_name' => $className,
            'subject' => $subject !== '' ? $subject : null,
        ]);
        $baselineAttendanceRate = $baselineAttendanceStmt->fetchColumn();
        if ($assignedStaffId !== null) {
            $assignedCheck = $pdo->prepare("SELECT id FROM staff_members
                WHERE id = :id AND school_id = :school_id AND status = 'active' LIMIT 1");
            $assignedCheck->execute(['id' => $assignedStaffId, 'school_id' => $schoolId]);
            if (!$assignedCheck->fetchColumn()) {
                throw new DomainException('Choose an active case owner from the learner’s school.');
            }
        }
        $save = $pdo->prepare('INSERT INTO learner_support_notes
            (school_id, staff_member_id, academic_year_id, term, class_name, subject, student_id, student_name,
             note_type, note, intervention_type, action_taken, assigned_to_staff_member_id, follow_up_date, status, outcome,
             baseline_mark_average, baseline_attendance_rate, baseline_captured_at, submitted_by_user_id)
            VALUES
            (:school_id, :staff_id, :year_id, :term, :class_name, :subject, :student_id, :student_name,
             :note_type, :note, :intervention_type, :action_taken, :assigned_staff_id, :follow_up_date, \'open\', \'pending\',
             :baseline_mark_average, :baseline_attendance_rate, CURRENT_TIMESTAMP, :user_id)');
        $save->execute([
            'school_id' => $schoolId,
            'staff_id' => $staffId,
            'year_id' => $yearId,
            'term' => $term,
            'class_name' => $className,
            'subject' => $subject ?: null,
            'student_id' => $studentId,
            'student_name' => $student['student_name'],
            'note_type' => $noteType,
            'note' => $note,
            'intervention_type' => $interventionType,
            'action_taken' => $actionTaken !== '' ? $actionTaken : null,
            'assigned_staff_id' => $assignedStaffId,
            'follow_up_date' => $followUpDate,
            'baseline_mark_average' => $baselineMarkAverage,
            'baseline_attendance_rate' => $baselineAttendanceRate,
            'user_id' => (int) $user['id'],
        ]);
        $noteId = (int) $pdo->lastInsertId();
        $audit = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
            VALUES (:school_id, :actor_id, \'learner_support_case_created\', \'learner_support_note\', :entity_id, \'success\', :metadata, NOW())');
        $audit->execute([
            'school_id' => $schoolId,
            'actor_id' => (int) $user['id'],
            'entity_id' => (string) $noteId,
            'metadata' => json_encode([
                'student_id' => $studentId,
                'note_type' => $noteType,
                'intervention_type' => $interventionType,
                'assigned_to_staff_member_id' => $assignedStaffId,
                'follow_up_date' => $followUpDate,
            ], JSON_THROW_ON_ERROR),
        ]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Learner support case opened and assigned.']);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Learner support case creation failed: ' . $error->getMessage());
        if ($error instanceof DomainException) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => $error->getMessage()]);
            exit;
        }
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Learner support case could not be saved.']);
    }
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Unknown attendance action.']);
