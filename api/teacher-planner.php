<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/teacher-planner.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('Pragma: no-cache');

$user = ame_require_api_user();
if ($user['role_code'] !== 'TEACHER') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'The teacher planner is not available to this position.']);
    exit;
}

$pdo = ame_db();
$staffStmt = $pdo->prepare("SELECT id, school_id FROM staff_members
    WHERE user_id = :user_id AND school_id = :school_id
      AND staff_category = 'teaching' AND status = 'active'
    LIMIT 1");
$staffStmt->execute([
    'user_id' => (int) $user['id'],
    'school_id' => (int) ($user['school_id'] ?? 0),
]);
$teacherStaff = $staffStmt->fetch();
if (!$teacherStaff) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'No active teacher record is linked to this account. Contact your principal.']);
    exit;
}

$schoolId = (int) $teacherStaff['school_id'];
$staffId = (int) $teacherStaff['id'];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $year = filter_var($_GET['year'] ?? date('Y'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
    $month = filter_var($_GET['month'] ?? date('n'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
    if (!$year || !$month) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid planner month.']);
        exit;
    }

    $monthStart = sprintf('%04d-%02d-01', $year, $month);
    $monthStartDate = new DateTimeImmutable($monthStart, new DateTimeZone('Africa/Mbabane'));
    $nextMonth = $monthStartDate->modify('+1 month')->format('Y-m-d');
    $monthStmt = $pdo->prepare("SELECT id, title, description, due_date, due_time, status, completed_at
        FROM teacher_planner_tasks
        WHERE school_id = :school_id AND staff_member_id = :staff_id
          AND due_date >= :month_start AND due_date < :next_month
        ORDER BY due_date, due_time, id");
    $monthStmt->execute([
        'school_id' => $schoolId,
        'staff_id' => $staffId,
        'month_start' => $monthStart,
        'next_month' => $nextMonth,
    ]);

    $openTasksStmt = $pdo->prepare("SELECT id, title, description, due_date, due_time, status, completed_at
        FROM teacher_planner_tasks
        WHERE school_id = :school_id AND staff_member_id = :staff_id AND status = 'open'
        ORDER BY due_date, due_time, id
        LIMIT 8");
    $openTasksStmt->execute(['school_id' => $schoolId, 'staff_id' => $staffId]);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM teacher_planner_tasks
        WHERE school_id = :school_id AND staff_member_id = :staff_id AND status = 'open'");
    $countStmt->execute(['school_id' => $schoolId, 'staff_id' => $staffId]);

    echo json_encode([
        'success' => true,
        'year' => (int) $year,
        'month' => (int) $month,
        'month_tasks' => $monthStmt->fetchAll(),
        'open_tasks' => $openTasksStmt->fetchAll(),
        'open_task_count' => (int) $countStmt->fetchColumn(),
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

$action = trim((string) ($_POST['action'] ?? ''));
try {
    if ($action === 'save') {
        $title = trim((string) ($_POST['title'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $dueDate = trim((string) ($_POST['due_date'] ?? ''));
        $dueTimeInput = trim((string) ($_POST['due_time'] ?? ''));
        $normalizedDate = ame_teacher_planner_normalize_due_date($dueDate);
        $normalizedTime = ame_teacher_planner_normalize_due_time($dueTimeInput);
        if (preg_match('/^.{1,160}$/us', $title) !== 1) {
            throw new DomainException('Enter a task title of 1 to 160 characters.');
        }
        if (preg_match('/^.{0,1000}$/us', $description) !== 1) {
            throw new DomainException('Task notes must be 1,000 characters or fewer.');
        }
        if ($normalizedDate === null) {
            throw new DomainException('Choose a valid task due date.');
        }
        if ($dueTimeInput !== '' && $normalizedTime === null) {
            throw new DomainException('Choose a valid task time.');
        }

        $insert = $pdo->prepare("INSERT INTO teacher_planner_tasks
            (school_id, staff_member_id, created_by_user_id, title, description, due_date, due_time)
            VALUES (:school_id, :staff_id, :user_id, :title, :description, :due_date, :due_time)");
        $insert->execute([
            'school_id' => $schoolId,
            'staff_id' => $staffId,
            'user_id' => (int) $user['id'],
            'title' => $title,
            'description' => $description !== '' ? $description : null,
            'due_date' => $normalizedDate,
            'due_time' => $normalizedTime,
        ]);
        echo json_encode(['success' => true, 'message' => 'Task added to your planner.', 'task_id' => (int) $pdo->lastInsertId()]);
        exit;
    }

    $taskId = filter_var($_POST['task_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$taskId) throw new DomainException('Choose a valid planner task.');

    $pdo->beginTransaction();
    $taskStmt = $pdo->prepare('SELECT id FROM teacher_planner_tasks
        WHERE id = :task_id AND school_id = :school_id AND staff_member_id = :staff_id
        FOR UPDATE');
    $taskStmt->execute(['task_id' => (int) $taskId, 'school_id' => $schoolId, 'staff_id' => $staffId]);
    if (!$taskStmt->fetchColumn()) throw new OutOfBoundsException('Planner task not found.');

    if ($action === 'toggle') {
        $status = (string) ($_POST['status'] ?? '');
        if (!in_array($status, ['open', 'completed'], true)) throw new DomainException('Choose a valid task status.');
        $update = $pdo->prepare('UPDATE teacher_planner_tasks
            SET status = :status, completed_at = :completed_at
            WHERE id = :task_id AND school_id = :school_id AND staff_member_id = :staff_id');
        $update->execute([
            'status' => $status,
            'completed_at' => $status === 'completed' ? date('Y-m-d H:i:s') : null,
            'task_id' => (int) $taskId,
            'school_id' => $schoolId,
            'staff_id' => $staffId,
        ]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => $status === 'completed' ? 'Task completed.' : 'Task reopened.']);
        exit;
    }

    if ($action === 'delete') {
        $delete = $pdo->prepare('DELETE FROM teacher_planner_tasks
            WHERE id = :task_id AND school_id = :school_id AND staff_member_id = :staff_id');
        $delete->execute(['task_id' => (int) $taskId, 'school_id' => $schoolId, 'staff_id' => $staffId]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Task removed from your planner.']);
        exit;
    }

    throw new DomainException('Choose a supported planner action.');
} catch (OutOfBoundsException $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
} catch (DomainException $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Teacher planner operation failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'The planner task could not be saved. Please try again.']);
}
