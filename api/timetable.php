<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('Pragma: no-cache');

$user = ame_require_api_user();
$pdo = ame_db();
$role = (string) $user['role_code'];
if (!in_array($role, ['SYSTEM_ADMIN', 'PRINCIPAL', 'TEACHER'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Teacher timetables are not available to this position.']);
    exit;
}

$teacherStaff = null;
if ($role === 'TEACHER') {
    $staffStmt = $pdo->prepare("SELECT id, school_id FROM staff_members
        WHERE user_id = :user_id AND staff_category = 'teaching' AND status = 'active' LIMIT 1");
    $staffStmt->execute(['user_id' => (int) $user['id']]);
    $teacherStaff = $staffStmt->fetch();
    if (!$teacherStaff) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'No active teacher record is linked to this account. Contact your principal.']);
        exit;
    }
}

function ame_timetable_school_id(PDO $pdo, array $user, ?array $teacherStaff, mixed $requestedSchoolId): int
{
    if ($teacherStaff) return (int) $teacherStaff['school_id'];
    if ($user['role_code'] === 'PRINCIPAL') return (int) $user['school_id'];
    $schoolId = filter_var($requestedSchoolId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$schoolId) return 0;
    $stmt = $pdo->prepare("SELECT id FROM schools WHERE id = :school_id AND status = 'active' LIMIT 1");
    $stmt->execute(['school_id' => (int) $schoolId]);
    return $stmt->fetchColumn() ? (int) $schoolId : 0;
}

function ame_timetable_audit(PDO $pdo, array $user, int $schoolId, string $action, int $entryId, array $metadata = []): void
{
    $stmt = $pdo->prepare("INSERT INTO audit_events
        (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
        VALUES (:school_id, :actor_id, :action_code, 'teacher_timetable_entry', :entity_id, 'success', :metadata, NOW())");
    $stmt->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'action_code' => $action,
        'entity_id' => (string) $entryId,
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $year = filter_var($_GET['year'] ?? date('Y'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
    $term = filter_var($_GET['term'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
    $schoolId = ame_timetable_school_id($pdo, $user, $teacherStaff, $_GET['school_id'] ?? null);
    if (!$year || !$term || !$schoolId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid school, academic year, and term.']);
        exit;
    }

    $yearStmt = $pdo->prepare('SELECT id FROM academic_years WHERE school_id = :school_id AND name = :year LIMIT 1');
    $yearStmt->execute(['school_id' => $schoolId, 'year' => (string) $year]);
    $academicYearId = (int) $yearStmt->fetchColumn();
    $entries = [];
    $teachers = [];
    if ($academicYearId > 0) {
        $staffClause = $teacherStaff ? ' AND tt.staff_member_id = :staff_id' : '';
        $entryParams = ['school_id' => $schoolId, 'year_id' => $academicYearId, 'term' => $term];
        if ($teacherStaff) $entryParams['staff_id'] = (int) $teacherStaff['id'];
        $entriesStmt = $pdo->prepare("SELECT tt.id, tt.staff_member_id, tt.day_of_week, tt.starts_at, tt.ends_at,
                tt.subject, tt.class_name, tt.room, sm.first_name AS teacher_first_name, sm.last_name AS teacher_last_name
            FROM teacher_timetable_entries tt
            JOIN staff_members sm ON sm.id = tt.staff_member_id AND sm.school_id = tt.school_id
            WHERE tt.school_id = :school_id AND tt.academic_year_id = :year_id AND tt.term = :term{$staffClause}
            ORDER BY tt.day_of_week, tt.starts_at, sm.last_name, tt.class_name");
        $entriesStmt->execute($entryParams);
        $entries = $entriesStmt->fetchAll();

        if (!$teacherStaff) {
            $teachersStmt = $pdo->prepare("SELECT id, first_name, last_name, subject
                FROM staff_members
                WHERE school_id = :school_id AND staff_category = 'teaching' AND status = 'active'
                ORDER BY last_name, first_name");
            $teachersStmt->execute(['school_id' => $schoolId]);
            $teachers = $teachersStmt->fetchAll();
        }
    }

    echo json_encode([
        'success' => true,
        'year' => (int) $year,
        'term' => (int) $term,
        'school_id' => $schoolId,
        'year_exists' => $academicYearId > 0,
        'entries' => $entries,
        'teachers' => $teachers,
    ], JSON_UNESCAPED_UNICODE);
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
if ($role !== 'SYSTEM_ADMIN') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only a system administrator can manage timetable entries.']);
    exit;
}

$action = trim((string) ($_POST['action'] ?? ''));
try {
    $schoolId = ame_timetable_school_id($pdo, $user, null, $_POST['school_id'] ?? null);
    if (!$schoolId) throw new DomainException('Choose a school within your authorized scope.');

    if ($action === 'delete') {
        $entryId = filter_var($_POST['entry_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$entryId) throw new DomainException('Choose a valid timetable entry.');
        $pdo->beginTransaction();
        $delete = $pdo->prepare('DELETE FROM teacher_timetable_entries WHERE id = :entry_id AND school_id = :school_id');
        $delete->execute(['entry_id' => (int) $entryId, 'school_id' => $schoolId]);
        if ($delete->rowCount() < 1) throw new DomainException('Timetable entry not found in this school.');
        ame_timetable_audit($pdo, $user, $schoolId, 'teacher_timetable_entry_deleted', (int) $entryId);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Timetable entry removed.']);
        exit;
    }
    if ($action !== 'save') throw new DomainException('Choose a supported timetable action.');

    $entryId = filter_var($_POST['entry_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $staffId = filter_var($_POST['staff_member_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $year = filter_var($_POST['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
    $term = filter_var($_POST['term'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
    $day = filter_var($_POST['day_of_week'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 6]]);
    $startsAt = trim((string) ($_POST['starts_at'] ?? ''));
    $endsAt = trim((string) ($_POST['ends_at'] ?? ''));
    $subject = trim((string) ($_POST['subject'] ?? ''));
    $className = trim((string) ($_POST['class_name'] ?? ''));
    $room = trim((string) ($_POST['room'] ?? ''));
    if ($entryId === false || !$staffId || !$year || !$term || !$day
        || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $startsAt)
        || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $endsAt)
        || $endsAt <= $startsAt || $subject === '' || $className === ''
        || mb_strlen($subject, 'UTF-8') > 120 || mb_strlen($className, 'UTF-8') > 80 || mb_strlen($room, 'UTF-8') > 80) {
        throw new DomainException('Enter a teacher, year, term, day, valid time range, subject, and class. Room is optional.');
    }

    $yearStmt = $pdo->prepare('SELECT id FROM academic_years WHERE school_id = :school_id AND name = :year LIMIT 1');
    $yearStmt->execute(['school_id' => $schoolId, 'year' => (string) $year]);
    $academicYearId = (int) $yearStmt->fetchColumn();
    if (!$academicYearId) throw new DomainException('This academic year is not set up for the selected school.');

    $staffStmt = $pdo->prepare("SELECT id FROM staff_members
        WHERE id = :staff_id AND school_id = :school_id AND staff_category = 'teaching' AND status = 'active' LIMIT 1");
    $staffStmt->execute(['staff_id' => (int) $staffId, 'school_id' => $schoolId]);
    if (!$staffStmt->fetchColumn()) throw new DomainException('Choose an active teacher from the selected school.');

    $pdo->beginTransaction();
    $conflictSql = "SELECT id FROM teacher_timetable_entries
        WHERE school_id = :school_id AND academic_year_id = :year_id AND term = :term AND day_of_week = :day
          AND starts_at < :candidate_end AND ends_at > :candidate_start
          AND (staff_member_id = :staff_id OR class_name = :class_name
               OR (:room_filter <> '' AND room = :room_match))";
    $conflictParams = [
        'school_id' => $schoolId,
        'year_id' => $academicYearId,
        'term' => $term,
        'day' => $day,
        'candidate_end' => $endsAt,
        'candidate_start' => $startsAt,
        'staff_id' => (int) $staffId,
        'class_name' => $className,
        'room_filter' => $room,
        'room_match' => $room,
    ];
    if ((int) $entryId > 0) {
        $conflictSql .= ' AND id <> :entry_id';
        $conflictParams['entry_id'] = (int) $entryId;
    }
    $conflict = $pdo->prepare($conflictSql . ' LIMIT 1 FOR UPDATE');
    $conflict->execute($conflictParams);
    if ($conflict->fetchColumn()) throw new DomainException('The teacher, class, or room already has an entry during this time.');

    if ((int) $entryId > 0) {
        $update = $pdo->prepare('UPDATE teacher_timetable_entries SET
                staff_member_id = :staff_id, academic_year_id = :year_id, term = :term, day_of_week = :day,
                starts_at = :starts_at, ends_at = :ends_at, subject = :subject, class_name = :class_name, room = :room
            WHERE id = :entry_id AND school_id = :school_id');
        $update->execute([
            'staff_id' => (int) $staffId, 'year_id' => $academicYearId, 'term' => $term, 'day' => $day,
            'starts_at' => $startsAt, 'ends_at' => $endsAt, 'subject' => $subject, 'class_name' => $className,
            'room' => $room !== '' ? $room : null, 'entry_id' => (int) $entryId, 'school_id' => $schoolId,
        ]);
        if ($update->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT 1 FROM teacher_timetable_entries WHERE id = :entry_id AND school_id = :school_id');
            $exists->execute(['entry_id' => (int) $entryId, 'school_id' => $schoolId]);
            if (!$exists->fetchColumn()) throw new DomainException('Timetable entry not found in this school.');
        }
        $savedId = (int) $entryId;
        $auditAction = 'teacher_timetable_entry_updated';
    } else {
        $insert = $pdo->prepare('INSERT INTO teacher_timetable_entries
            (school_id, staff_member_id, academic_year_id, term, day_of_week, starts_at, ends_at,
             subject, class_name, room, created_by_user_id)
            VALUES (:school_id, :staff_id, :year_id, :term, :day, :starts_at, :ends_at,
                    :subject, :class_name, :room, :created_by)');
        $insert->execute([
            'school_id' => $schoolId, 'staff_id' => (int) $staffId, 'year_id' => $academicYearId,
            'term' => $term, 'day' => $day, 'starts_at' => $startsAt, 'ends_at' => $endsAt,
            'subject' => $subject, 'class_name' => $className, 'room' => $room !== '' ? $room : null,
            'created_by' => (int) $user['id'],
        ]);
        $savedId = (int) $pdo->lastInsertId();
        $auditAction = 'teacher_timetable_entry_created';
    }
    ame_timetable_audit($pdo, $user, $schoolId, $auditAction, $savedId, [
        'staff_member_id' => (int) $staffId,
        'year' => $year,
        'term' => $term,
        'day_of_week' => $day,
    ]);
    $pdo->commit();
    echo json_encode(['success' => true, 'message' => 'Timetable entry saved.']);
} catch (DomainException $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Teacher timetable action failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'The timetable entry could not be saved. Please retry or contact your school administrator.']);
}
