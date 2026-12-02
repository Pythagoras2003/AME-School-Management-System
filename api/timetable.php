<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/timetable-import.php';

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
        WHERE user_id = :user_id AND school_id = :school_id
          AND staff_category = 'teaching' AND status = 'active' LIMIT 1");
    $staffStmt->execute(['user_id' => (int) $user['id'], 'school_id' => (int) $user['school_id']]);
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

function ame_timetable_audit(PDO $pdo, array $user, int $schoolId, string $action, int $entryId, array $metadata = [], string $entityType = 'teacher_timetable_entry'): void
{
    $stmt = $pdo->prepare("INSERT INTO audit_events
        (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
        VALUES (:school_id, :actor_id, :action_code, :entity_type, :entity_id, 'success', :metadata, NOW())");
    $stmt->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'action_code' => $action,
        'entity_type' => $entityType,
        'entity_id' => (string) $entryId,
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ]);
}

function ame_timetable_has_conflict(
    PDO $pdo,
    int $schoolId,
    int $yearId,
    int $term,
    int $day,
    string $startsAt,
    string $endsAt,
    int $staffId,
    string $className,
    string $room,
    ?int $excludeEntryId = null
): bool {
    $sql = "SELECT id FROM teacher_timetable_entries
        WHERE school_id = :school_id AND academic_year_id = :year_id AND term = :term AND day_of_week = :day
          AND starts_at < :candidate_end AND ends_at > :candidate_start
          AND (staff_member_id = :staff_id OR class_name = :class_name
               OR (:room_filter <> '' AND room = :room_match))";
    $params = [
        'school_id' => $schoolId,
        'year_id' => $yearId,
        'term' => $term,
        'day' => $day,
        'candidate_end' => $endsAt,
        'candidate_start' => $startsAt,
        'staff_id' => $staffId,
        'class_name' => $className,
        'room_filter' => $room,
        'room_match' => $room,
    ];
    if ($excludeEntryId !== null) {
        $sql .= ' AND id <> :entry_id';
        $params['entry_id'] = $excludeEntryId;
    }
    $stmt = $pdo->prepare($sql . ' LIMIT 1 FOR UPDATE');
    $stmt->execute($params);
    return (bool) $stmt->fetchColumn();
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
if (!in_array($role, ['SYSTEM_ADMIN', 'TEACHER'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only teachers and system administrators can manage timetable entries.']);
    exit;
}

$action = trim((string) ($_POST['action'] ?? ''));
try {
    $schoolId = ame_timetable_school_id($pdo, $user, $teacherStaff, $_POST['school_id'] ?? null);
    if (!$schoolId) throw new DomainException('Choose a school within your authorized scope.');

    if ($action === 'import_csv') {
        if (!$teacherStaff) throw new DomainException('CSV timetable import is available to teachers only.');
        $year = filter_var($_POST['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
        $term = filter_var($_POST['term'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
        if (!$year || !$term) throw new DomainException('Choose a valid academic year and term before importing.');

        $file = $_FILES['timetable_csv'] ?? null;
        if (!is_array($file) || !isset($file['error'], $file['tmp_name'], $file['name'], $file['size'])) {
            throw new DomainException('Choose a timetable CSV file to import.');
        }
        if ((int) $file['error'] !== UPLOAD_ERR_OK) {
            throw new DomainException('The CSV upload did not complete. Choose the file again and retry.');
        }
        if (strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'csv'
            || (int) $file['size'] < 1
            || (int) $file['size'] > 1048576
            || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new DomainException('Choose a valid CSV file no larger than 1 MB.');
        }
        $stream = fopen((string) $file['tmp_name'], 'rb');
        if ($stream === false) throw new DomainException('The timetable CSV could not be read.');
        try {
            $rows = ame_timetable_parse_csv($stream);
        } finally {
            fclose($stream);
        }

        $yearStmt = $pdo->prepare('SELECT id FROM academic_years WHERE school_id = :school_id AND name = :year LIMIT 1');
        $yearStmt->execute(['school_id' => $schoolId, 'year' => (string) $year]);
        $academicYearId = (int) $yearStmt->fetchColumn();
        if (!$academicYearId) throw new DomainException('This academic year is not set up for your school.');

        $pdo->beginTransaction();
        $delete = $pdo->prepare('DELETE FROM teacher_timetable_entries
            WHERE school_id = :school_id AND staff_member_id = :staff_id
              AND academic_year_id = :year_id AND term = :term');
        $delete->execute([
            'school_id' => $schoolId,
            'staff_id' => (int) $teacherStaff['id'],
            'year_id' => $academicYearId,
            'term' => $term,
        ]);
        $insert = $pdo->prepare('INSERT INTO teacher_timetable_entries
            (school_id, staff_member_id, academic_year_id, term, day_of_week, starts_at, ends_at,
             subject, class_name, room, created_by_user_id)
            VALUES (:school_id, :staff_id, :year_id, :term, :day, :starts_at, :ends_at,
                    :subject, :class_name, :room, :created_by)');
        foreach ($rows as $row) {
            if (ame_timetable_has_conflict(
                $pdo,
                $schoolId,
                $academicYearId,
                (int) $term,
                (int) $row['day_of_week'],
                $row['starts_at'],
                $row['ends_at'],
                (int) $teacherStaff['id'],
                $row['class_name'],
                $row['room']
            )) {
                throw new DomainException('The imported timetable conflicts with an existing teacher, class, or room schedule. Your previous timetable was kept.');
            }
            $insert->execute([
                'school_id' => $schoolId,
                'staff_id' => (int) $teacherStaff['id'],
                'year_id' => $academicYearId,
                'term' => $term,
                'day' => $row['day_of_week'],
                'starts_at' => $row['starts_at'],
                'ends_at' => $row['ends_at'],
                'subject' => $row['subject'],
                'class_name' => $row['class_name'],
                'room' => $row['room'] !== '' ? $row['room'] : null,
                'created_by' => (int) $user['id'],
            ]);
        }
        ame_timetable_audit($pdo, $user, $schoolId, 'teacher_timetable_csv_imported', $academicYearId, [
            'year' => $year,
            'term' => $term,
            'period_count' => count($rows),
        ], 'teacher_timetable_import');
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => count($rows) . ' timetable periods imported.']);
        exit;
    }

    if ($action === 'delete') {
        $entryId = filter_var($_POST['entry_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$entryId) throw new DomainException('Choose a valid timetable entry.');
        $pdo->beginTransaction();
        $staffClause = $teacherStaff ? ' AND staff_member_id = :staff_id' : '';
        $delete = $pdo->prepare('DELETE FROM teacher_timetable_entries WHERE id = :entry_id AND school_id = :school_id' . $staffClause);
        $deleteParams = ['entry_id' => (int) $entryId, 'school_id' => $schoolId];
        if ($teacherStaff) $deleteParams['staff_id'] = (int) $teacherStaff['id'];
        $delete->execute($deleteParams);
        if ($delete->rowCount() < 1) throw new DomainException('Timetable entry not found in this school.');
        ame_timetable_audit($pdo, $user, $schoolId, 'teacher_timetable_entry_deleted', (int) $entryId);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Timetable entry removed.']);
        exit;
    }
    if ($action !== 'save') throw new DomainException('Choose a supported timetable action.');

    $entryId = filter_var($_POST['entry_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $staffId = $teacherStaff
        ? (int) $teacherStaff['id']
        : filter_var($_POST['staff_member_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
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
    if ((int) $entryId > 0 && $teacherStaff) {
        $ownedEntry = $pdo->prepare('SELECT 1 FROM teacher_timetable_entries
            WHERE id = :entry_id AND school_id = :school_id AND staff_member_id = :staff_id LIMIT 1');
        $ownedEntry->execute([
            'entry_id' => (int) $entryId,
            'school_id' => $schoolId,
            'staff_id' => (int) $teacherStaff['id'],
        ]);
        if (!$ownedEntry->fetchColumn()) throw new DomainException('Timetable entry not found in your schedule.');
    }
    if (ame_timetable_has_conflict(
        $pdo,
        $schoolId,
        $academicYearId,
        (int) $term,
        (int) $day,
        $startsAt,
        $endsAt,
        (int) $staffId,
        $className,
        $room,
        (int) $entryId > 0 ? (int) $entryId : null
    )) {
        throw new DomainException('The teacher, class, or room already has an entry during this time.');
    }

    if ((int) $entryId > 0) {
        $staffScope = $teacherStaff ? ' AND staff_member_id = :owner_staff_id' : '';
        $update = $pdo->prepare('UPDATE teacher_timetable_entries SET
                staff_member_id = :staff_id, academic_year_id = :year_id, term = :term, day_of_week = :day,
                starts_at = :starts_at, ends_at = :ends_at, subject = :subject, class_name = :class_name, room = :room
            WHERE id = :entry_id AND school_id = :school_id' . $staffScope);
        $updateParams = [
            'staff_id' => (int) $staffId, 'year_id' => $academicYearId, 'term' => $term, 'day' => $day,
            'starts_at' => $startsAt, 'ends_at' => $endsAt, 'subject' => $subject, 'class_name' => $className,
            'room' => $room !== '' ? $room : null, 'entry_id' => (int) $entryId, 'school_id' => $schoolId,
        ];
        if ($teacherStaff) $updateParams['owner_staff_id'] = (int) $teacherStaff['id'];
        $update->execute($updateParams);
        if ($update->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT 1 FROM teacher_timetable_entries WHERE id = :entry_id AND school_id = :school_id' . $staffScope);
            $existsParams = ['entry_id' => (int) $entryId, 'school_id' => $schoolId];
            if ($teacherStaff) $existsParams['owner_staff_id'] = (int) $teacherStaff['id'];
            $exists->execute($existsParams);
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
