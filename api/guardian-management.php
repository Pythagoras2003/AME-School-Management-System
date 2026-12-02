<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/guardian-message-access.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('Pragma: no-cache');

$actor = ame_require_api_user();
if (!$actor['is_admin'] && !in_array($actor['role_code'], ['PRINCIPAL', 'TEACHER'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This position cannot access guardian messages.']);
    exit;
}

$pdo = ame_db();
$isTeacher = $actor['role_code'] === 'TEACHER';
$teacherStaffId = $isTeacher ? ame_guardian_message_teacher_staff_id($pdo, $actor) : null;
if ($isTeacher && $teacherStaffId === null) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'No active teacher record is linked to this account.']);
    exit;
}

function ame_guardian_manager_school_id(array $actor, PDO $pdo, $requestedSchoolId): ?int
{
    if (!$actor['is_admin']) {
        $schoolId = (int) $actor['school_id'];
    } else {
        if ($requestedSchoolId === null || $requestedSchoolId === '') return null;
        $schoolId = filter_var($requestedSchoolId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$schoolId) return -1;
    }
    $check = $pdo->prepare("SELECT id FROM schools WHERE id = :id AND status = 'active' LIMIT 1");
    $check->execute(['id' => (int) $schoolId]);
    return $check->fetchColumn() ? (int) $schoolId : -1;
}

function ame_guardian_manager_audit(PDO $pdo, array $actor, int $schoolId, string $action, string $entityType, string $entityId, array $metadata = []): void
{
    $audit = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
        VALUES (:school_id, :actor_id, :action_code, :entity_type, :entity_id, \'success\', :metadata, NOW())');
    $audit->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $actor['id'],
        'action_code' => $action,
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (($_GET['action'] ?? '') === 'message_count') {
        $countSchoolId = ame_guardian_manager_school_id($actor, $pdo, $_GET['school_id'] ?? null);
        if ($countSchoolId === -1) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'School not found in your authorized scope.']);
            exit;
        }
        $countSql = "SELECT COUNT(*) FROM guardian_messages m WHERE m.status = 'open'";
        $countParams = [];
        if ($countSchoolId !== null) {
            $countSql .= ' AND m.school_id = :school_id';
            $countParams['school_id'] = $countSchoolId;
        }
        if ($isTeacher) {
            $countSql .= ame_guardian_message_teacher_scope_sql();
            $countParams['teacher_staff_id'] = $teacherStaffId;
        }
        $countStmt = $pdo->prepare($countSql);
        $countStmt->execute($countParams);
        echo json_encode(['success' => true, 'school_id' => $countSchoolId, 'message_count' => (int) $countStmt->fetchColumn()]);
        exit;
    }

    $schools = $actor['is_admin']
        ? $pdo->query("SELECT id, code, name FROM schools WHERE status = 'active' ORDER BY name")->fetchAll()
        : [];
    $schoolId = ame_guardian_manager_school_id($actor, $pdo, $_GET['school_id'] ?? null);
    if ($schoolId === -1) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'School not found in your authorized scope.']);
        exit;
    }
    if ($schoolId === null) {
        echo json_encode(['success' => true, 'schools' => $schools, 'school_id' => null]);
        exit;
    }

    if ($isTeacher) {
        $studentRows = $linkRows = $noticeRows = $meetingResponseRows = [];
    } else {
        $students = $pdo->prepare("SELECT id, student_number, first_name, last_name
            FROM students WHERE school_id = :school_id AND status = 'active'
            ORDER BY last_name, first_name, student_number");
        $students->execute(['school_id' => $schoolId]);
        $studentRows = $students->fetchAll();
        $links = $pdo->prepare('SELECT l.id, l.status, l.linked_at, l.revoked_at,
                u.id AS guardian_user_id, u.first_name AS guardian_first_name, u.last_name AS guardian_last_name, u.email AS guardian_email,
                s.id AS student_id, s.student_number, s.first_name AS student_first_name, s.last_name AS student_last_name
            FROM guardian_student_links l
            JOIN users u ON u.id = l.guardian_user_id
            JOIN students s ON s.id = l.student_id AND s.school_id = l.school_id
            WHERE l.school_id = :school_id
            ORDER BY u.last_name, u.first_name, s.last_name, s.first_name');
        $links->execute(['school_id' => $schoolId]);
        $linkRows = $links->fetchAll();
        $notices = $pdo->prepare('SELECT n.id, n.title, n.body, n.expires_on, n.status, n.created_at,
            (SELECT COUNT(DISTINCT a.guardian_user_id) FROM guardian_notice_acknowledgements a
                JOIN guardian_student_links l ON l.guardian_user_id = a.guardian_user_id AND l.school_id = n.school_id AND l.status = \'active\'
                JOIN users u ON u.id = l.guardian_user_id AND u.status = \'active\'
                JOIN user_assignments ua ON ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                JOIN roles guardian_role ON guardian_role.id = ua.role_id AND guardian_role.code = \'GUARDIAN\'
                WHERE a.notice_id = n.id AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                    AND (ua.active_to IS NULL OR ua.active_to >= CURDATE())) AS acknowledgement_count,
            (SELECT COUNT(DISTINCT l.guardian_user_id) FROM guardian_student_links l
                JOIN users u ON u.id = l.guardian_user_id AND u.status = \'active\'
                JOIN user_assignments ua ON ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                JOIN roles guardian_role ON guardian_role.id = ua.role_id AND guardian_role.code = \'GUARDIAN\'
                WHERE l.school_id = n.school_id AND l.status = \'active\'
                    AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                    AND (ua.active_to IS NULL OR ua.active_to >= CURDATE())) AS recipient_count
        FROM school_notices n WHERE n.school_id = :school_id
        ORDER BY n.created_at DESC, n.id DESC LIMIT 50');
        $notices->execute(['school_id' => $schoolId]);
        $noticeRows = $notices->fetchAll();
        $meetingResponses = $pdo->prepare("SELECT m.title, m.starts_at, g.first_name AS guardian_first_name,
                g.last_name AS guardian_last_name, g.email AS guardian_email, r.response, r.updated_at
            FROM guardian_meeting_responses r
            JOIN school_meetings m ON m.id = r.meeting_id
            JOIN users g ON g.id = r.guardian_user_id
            WHERE m.school_id = :school_id AND m.meeting_type = 'Parent / guardian' AND m.starts_at >= NOW()
            ORDER BY m.starts_at, g.last_name, g.first_name");
        $meetingResponses->execute(['school_id' => $schoolId]);
        $meetingResponseRows = $meetingResponses->fetchAll();
    }

    $messageSql = 'SELECT m.id, m.subject, m.body, m.staff_reply, m.status, m.message_type, m.created_at, m.replied_at,
            g.first_name AS guardian_first_name, g.last_name AS guardian_last_name, g.email AS guardian_email,
            s.id AS student_id, s.student_number, s.first_name AS student_first_name, s.last_name AS student_last_name,
            a.attendance_date, a.class_name AS attendance_class, a.subject AS attendance_subject, a.status AS attendance_status
        FROM guardian_messages m
        JOIN users g ON g.id = m.guardian_user_id
        JOIN students s ON s.id = m.student_id AND s.school_id = m.school_id
        LEFT JOIN student_attendance a ON a.id = m.attendance_id AND a.school_id = m.school_id
        WHERE m.school_id = :school_id';
    $messageParams = ['school_id' => $schoolId];
    if ($isTeacher) {
        $messageSql .= ame_guardian_message_teacher_scope_sql();
        $messageParams['teacher_staff_id'] = $teacherStaffId;
    }
    $messageSql .= ' ORDER BY CASE WHEN m.status = \'open\' THEN 0 ELSE 1 END, m.created_at DESC LIMIT 100';
    $messages = $pdo->prepare($messageSql);
    $messages->execute($messageParams);
    $messageCountSql = "SELECT COUNT(*) FROM guardian_messages m WHERE m.school_id = :school_id AND m.status = 'open'";
    $messageCountParams = ['school_id' => $schoolId];
    if ($isTeacher) {
        $messageCountSql .= ame_guardian_message_teacher_scope_sql();
        $messageCountParams['teacher_staff_id'] = $teacherStaffId;
    }
    $messageCount = $pdo->prepare($messageCountSql);
    $messageCount->execute($messageCountParams);
    echo json_encode([
        'success' => true,
        'schools' => $schools,
        'school_id' => $schoolId,
        'students' => $studentRows,
        'links' => $linkRows,
        'notices' => $noticeRows,
        'meeting_responses' => $meetingResponseRows,
        'messages' => $messages->fetchAll(),
        'message_count' => (int) $messageCount->fetchColumn(),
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
if ($isTeacher && $action !== 'reply_message') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Teachers may only reply to guardian messages for their current learners.']);
    exit;
}
if ($action === 'reply_message' && $actor['is_admin']) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'System Administrators may view guardian messages but only principals can reply.']);
    exit;
}

$schoolId = ame_guardian_manager_school_id($actor, $pdo, $_POST['school_id'] ?? null);
if (!$schoolId || $schoolId < 1) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Select an authorized active school.']);
    exit;
}

if ($action === 'link_guardian') {
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $firstName = trim((string) ($_POST['first_name'] ?? ''));
    $lastName = trim((string) ($_POST['last_name'] ?? ''));
    $studentIdsInput = $_POST['student_ids'] ?? [];
    if (!is_array($studentIdsInput) || !$studentIdsInput || count($studentIdsInput) > 50 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Enter a valid guardian email and select at least one learner.']);
        exit;
    }
    $studentIds = [];
    foreach ($studentIdsInput as $studentIdInput) {
        $studentId = filter_var($studentIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$studentId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'One or more selected learners are invalid.']);
            exit;
        }
        $studentIds[] = (int) $studentId;
    }
    $studentIds = array_values(array_unique($studentIds));
    if ($firstName === '' || $lastName === '' || mb_strlen($firstName, 'UTF-8') > 100 || mb_strlen($lastName, 'UTF-8') > 100) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Enter the guardian\'s first and last name.']);
        exit;
    }

    $placeholders = implode(',', array_fill(0, count($studentIds), '?'));
    $studentCheck = $pdo->prepare("SELECT id FROM students WHERE school_id = ? AND status = 'active' AND id IN ({$placeholders})");
    $studentCheck->execute(array_merge([$schoolId], $studentIds));
    if (count($studentCheck->fetchAll(PDO::FETCH_COLUMN)) !== count($studentIds)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Every selected learner must be active in the selected school.']);
        exit;
    }

    $temporaryPassword = null;
    try {
        $pdo->beginTransaction();
        $userLookup = $pdo->prepare('SELECT id, first_name, last_name, status FROM users WHERE email = :email LIMIT 1 FOR UPDATE');
        $userLookup->execute(['email' => $email]);
        $existingUser = $userLookup->fetch();
        if ($existingUser) {
            if ($existingUser['status'] !== 'active') throw new DomainException('This email belongs to an inactive or locked account. An administrator must review it first.');
            $roleCheck = $pdo->prepare('SELECT DISTINCT r.code FROM user_assignments ua JOIN roles r ON r.id = ua.role_id WHERE ua.user_id = :user_id');
            $roleCheck->execute(['user_id' => (int) $existingUser['id']]);
            $roles = $roleCheck->fetchAll(PDO::FETCH_COLUMN);
            if (!$roles || array_diff($roles, ['GUARDIAN'])) {
                throw new DomainException('This email already belongs to a non-guardian account. Use a separate guardian login.');
            }
            if (mb_strtolower(trim((string) $existingUser['first_name']), 'UTF-8') !== mb_strtolower($firstName, 'UTF-8')
                || mb_strtolower(trim((string) $existingUser['last_name']), 'UTF-8') !== mb_strtolower($lastName, 'UTF-8')) {
                throw new DomainException('The name does not match the existing guardian account. Verify the identity or use the correct account details.');
            }
            $guardianUserId = (int) $existingUser['id'];
        } else {
            $temporaryPassword = 'AME-' . strtoupper(bin2hex(random_bytes(5))) . '!';
            $createUser = $pdo->prepare("INSERT INTO users (email, password_hash, first_name, last_name, status, must_change_password)
                VALUES (:email, :password_hash, :first_name, :last_name, 'active', 1)");
            $createUser->execute([
                'email' => $email,
                'password_hash' => password_hash($temporaryPassword, PASSWORD_DEFAULT),
                'first_name' => $firstName,
                'last_name' => $lastName,
            ]);
            $guardianUserId = (int) $pdo->lastInsertId();
        }

        $roleId = $pdo->query("SELECT id FROM roles WHERE code = 'GUARDIAN' LIMIT 1")->fetchColumn();
        if (!$roleId) throw new DomainException('Guardian role is not available. Refresh the application and retry.');
        $assignment = $pdo->prepare('INSERT INTO user_assignments (user_id, role_id, school_id, is_active, active_from, active_to)
            VALUES (:user_id, :role_id, :school_id, 1, NULL, NULL)
            ON DUPLICATE KEY UPDATE is_active = 1, active_from = NULL, active_to = NULL');
        $assignment->execute(['user_id' => $guardianUserId, 'role_id' => (int) $roleId, 'school_id' => $schoolId]);
        $link = $pdo->prepare("INSERT INTO guardian_student_links
                (guardian_user_id, student_id, school_id, status, linked_by_user_id, linked_at, revoked_by_user_id, revoked_at)
            VALUES (:guardian_id, :student_id, :school_id, 'active', :actor_id, NOW(), NULL, NULL)
            ON DUPLICATE KEY UPDATE status = 'active', linked_by_user_id = VALUES(linked_by_user_id), linked_at = NOW(), revoked_by_user_id = NULL, revoked_at = NULL");
        foreach ($studentIds as $studentId) {
            $link->execute(['guardian_id' => $guardianUserId, 'student_id' => $studentId, 'school_id' => $schoolId, 'actor_id' => (int) $actor['id']]);
        }
        ame_guardian_manager_audit($pdo, $actor, $schoolId, 'guardian_students_linked', 'guardian', (string) $guardianUserId, ['student_count' => count($studentIds), 'created_account' => $temporaryPassword !== null]);
        $pdo->commit();
        echo json_encode([
            'success' => true,
            'temporary_password' => $temporaryPassword,
            'message' => $temporaryPassword === null ? 'Learners linked to the existing guardian account.' : 'Guardian account created and learners linked. Share the temporary password securely; it is displayed once.',
        ]);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Guardian account/link update failed: ' . $exception->getMessage());
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => $exception instanceof DomainException ? $exception->getMessage() : 'Guardian account or learner links could not be saved. Check that the email is not already registered.']);
    }
    exit;
}

if ($action === 'revoke_link') {
    $linkId = filter_var($_POST['link_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$linkId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Select a valid guardian link.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare("UPDATE guardian_student_links
            SET status = 'revoked', revoked_by_user_id = :actor_id, revoked_at = NOW()
            WHERE id = :id AND school_id = :school_id AND status = 'active'");
        $update->execute(['actor_id' => (int) $actor['id'], 'id' => (int) $linkId, 'school_id' => $schoolId]);
        if ($update->rowCount() !== 1) throw new DomainException('Active guardian link not found in the selected school.');
        ame_guardian_manager_audit($pdo, $actor, $schoolId, 'guardian_student_link_revoked', 'guardian_student_link', (string) $linkId);
        $pdo->commit();
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
        exit;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Guardian link revocation failed: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Guardian access could not be revoked.']);
        exit;
    }
    echo json_encode(['success' => true, 'message' => 'Guardian access to this learner was revoked.']);
    exit;
}

if ($action === 'publish_notice') {
    $title = trim((string) ($_POST['title'] ?? ''));
    $body = trim((string) ($_POST['body'] ?? ''));
    $expiresOn = trim((string) ($_POST['expires_on'] ?? ''));
    $expiryDate = $expiresOn === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $expiresOn);
    if ($title === '' || $body === '' || mb_strlen($title, 'UTF-8') > 160 || mb_strlen($body, 'UTF-8') > 4000
        || ($expiresOn !== '' && (!$expiryDate || $expiryDate->format('Y-m-d') !== $expiresOn || $expiryDate->format('Y-m-d') < date('Y-m-d')))) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Enter a notice title, message, and a valid optional expiry date.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $insert = $pdo->prepare("INSERT INTO school_notices (school_id, title, body, expires_on, status, created_by_user_id)
            VALUES (:school_id, :title, :body, :expires_on, 'published', :user_id)");
        $insert->execute(['school_id' => $schoolId, 'title' => $title, 'body' => $body, 'expires_on' => $expiresOn !== '' ? $expiresOn : null, 'user_id' => (int) $actor['id']]);
        $noticeId = (int) $pdo->lastInsertId();
        ame_guardian_manager_audit($pdo, $actor, $schoolId, 'guardian_notice_published', 'school_notice', (string) $noticeId);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Guardian notice publishing failed: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The notice could not be published.']);
        exit;
    }
    echo json_encode(['success' => true, 'message' => 'Notice published to linked guardians.']);
    exit;
}

if ($action === 'reply_message') {
    $messageId = filter_var($_POST['message_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $reply = trim((string) ($_POST['reply'] ?? ''));
    if (!$messageId || $reply === '' || mb_strlen($reply, 'UTF-8') > 4000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Select a message and enter a reply of no more than 4,000 characters.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $teacherScope = $isTeacher ? ame_guardian_message_teacher_scope_sql() : '';
        $messageCheck = $pdo->prepare("SELECT m.id FROM guardian_messages m
            WHERE m.id = :id AND m.school_id = :school_id AND m.status <> 'closed'{$teacherScope}
            LIMIT 1 FOR UPDATE");
        $checkParams = ['id' => (int) $messageId, 'school_id' => $schoolId];
        if ($isTeacher) $checkParams['teacher_staff_id'] = $teacherStaffId;
        $messageCheck->execute($checkParams);
        if (!$messageCheck->fetchColumn()) throw new DomainException('Open message not found in the selected school.');
        $update = $pdo->prepare("UPDATE guardian_messages m SET staff_reply = :reply, replied_by_user_id = :actor_id, replied_at = NOW(),
            guardian_reply_read_at = NULL, status = 'replied'
            WHERE m.id = :id AND m.school_id = :school_id AND m.status <> 'closed'{$teacherScope}");
        $updateParams = ['reply' => $reply, 'actor_id' => (int) $actor['id'], 'id' => (int) $messageId, 'school_id' => $schoolId];
        if ($isTeacher) $updateParams['teacher_staff_id'] = $teacherStaffId;
        $update->execute($updateParams);
        ame_guardian_manager_audit($pdo, $actor, $schoolId, 'guardian_message_replied', 'guardian_message', (string) $messageId);
        $pdo->commit();
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
        exit;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Guardian message reply failed: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The message reply could not be saved.']);
        exit;
    }
    echo json_encode(['success' => true, 'message' => 'Reply sent to the guardian.']);
    exit;
}

if ($action === 'withdraw_notice') {
    $noticeId = filter_var($_POST['notice_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$noticeId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Select a valid notice.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare("UPDATE school_notices SET status = 'withdrawn'
            WHERE id = :id AND school_id = :school_id AND status = 'published'");
        $update->execute(['id' => (int) $noticeId, 'school_id' => $schoolId]);
        if ($update->rowCount() !== 1) throw new DomainException('Published notice not found in the selected school.');
        ame_guardian_manager_audit($pdo, $actor, $schoolId, 'guardian_notice_withdrawn', 'school_notice', (string) $noticeId);
        $pdo->commit();
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
        exit;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Guardian notice withdrawal failed: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The notice could not be withdrawn.']);
        exit;
    }
    echo json_encode(['success' => true, 'message' => 'Notice withdrawn from the guardian portal.']);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Unknown guardian-management action.']);
