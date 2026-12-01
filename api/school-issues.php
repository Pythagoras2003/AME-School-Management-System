<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();
$allowedRoles = ['SYSTEM_ADMIN', 'PRINCIPAL', 'TEACHER', 'SECRETARY', 'BURSAR'];
$canManage = $user['is_admin'] || $user['role_code'] === 'PRINCIPAL';
if (!in_array($user['role_code'], $allowedRoles, true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'School issue follow-up is not available to this position.']);
    exit;
}

function ame_school_issue_audit(PDO $pdo, array $user, int $schoolId, string $action, int $issueId, array $metadata): void
{
    $stmt = $pdo->prepare("INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
        VALUES (:school_id, :actor_id, :action_code, 'school_issue', :entity_id, 'success', :metadata, NOW())");
    $stmt->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'action_code' => $action,
        'entity_id' => (string) $issueId,
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $schoolId = null;
    if (!$user['is_admin']) {
        $schoolId = (int) $user['school_id'];
    } elseif (isset($_GET['school_id']) && $_GET['school_id'] !== '' && $_GET['school_id'] !== 'ALL') {
        $schoolId = filter_var($_GET['school_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$schoolId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Choose a valid school.']);
            exit;
        }
    }

    $where = '';
    $params = [];
    if ($schoolId !== null) {
        $where = ' WHERE i.school_id = :school_id';
        $params['school_id'] = $schoolId;
    }
    $today = new DateTimeImmutable('today', new DateTimeZone('Africa/Mbabane'));
    $summaryParams = [
        'today_overdue' => $today->format('Y-m-d'),
        'today_due_soon' => $today->format('Y-m-d'),
        'week_due_soon' => $today->modify('+7 days')->format('Y-m-d'),
    ];
    if ($schoolId !== null) {
        $summaryParams['school_id'] = $schoolId;
    }
    $summaryStmt = $pdo->prepare("SELECT
            COALESCE(SUM(CASE WHEN status IN ('open', 'in_progress') AND due_date IS NOT NULL AND due_date < :today_overdue THEN 1 ELSE 0 END), 0) AS overdue,
            COALESCE(SUM(CASE WHEN status IN ('open', 'in_progress') AND priority IN ('high', 'urgent') THEN 1 ELSE 0 END), 0) AS priority_count,
            COALESCE(SUM(CASE WHEN status IN ('open', 'in_progress') AND due_date BETWEEN :today_due_soon AND :week_due_soon THEN 1 ELSE 0 END), 0) AS due_soon
        FROM school_issues" . ($schoolId !== null ? ' WHERE school_id = :school_id' : ''));
    $summaryStmt->execute($summaryParams);
    $summary = $summaryStmt->fetch();
    $issuesStmt = $pdo->prepare("SELECT i.id, i.school_id, s.code AS school_code, s.name AS school_name,
            i.category, i.title, i.description, i.priority, i.next_action, i.owner_staff_member_id, i.due_date,
            i.status, i.reported_by_user_id, i.created_at, i.updated_at,
            CONCAT(reporter.first_name, ' ', reporter.last_name) AS reporter_name,
            owner.staff_number AS owner_staff_number,
            CONCAT(owner.first_name, ' ', owner.last_name) AS owner_name
        FROM school_issues i
        JOIN schools s ON s.id = i.school_id
        JOIN users reporter ON reporter.id = i.reported_by_user_id
        LEFT JOIN staff_members owner ON owner.id = i.owner_staff_member_id AND owner.school_id = i.school_id" . $where . "
        ORDER BY FIELD(i.status, 'open', 'in_progress', 'resolved', 'closed'),
            FIELD(i.priority, 'urgent', 'high', 'normal', 'low'), i.due_date IS NULL, i.due_date, i.updated_at DESC
        LIMIT 500");
    $issuesStmt->execute($params);
    $issues = $issuesStmt->fetchAll();
    $todayValue = $today->format('Y-m-d');
    foreach ($issues as &$issue) {
        $issue['is_overdue'] = in_array($issue['status'], ['open', 'in_progress'], true)
            && $issue['due_date'] !== null
            && $issue['due_date'] < $todayValue;
    }
    unset($issue);
    $staffSql = 'SELECT sm.id, sm.school_id, sm.staff_number, sm.first_name, sm.last_name
        FROM staff_members sm WHERE sm.status = \'active\'';
    if ($schoolId !== null) {
        $staffSql .= ' AND sm.school_id = :school_id';
    }
    $staffSql .= ' ORDER BY sm.school_id, sm.last_name, sm.first_name';
    $staffStmt = $pdo->prepare($staffSql);
    if ($schoolId !== null) {
        $staffStmt->execute(['school_id' => $schoolId]);
    } else {
        $staffStmt->execute();
    }
    echo json_encode([
        'success' => true,
        'issues' => $issues,
        'staff' => $staffStmt->fetchAll(),
        'summary' => [
            'overdue' => (int) ($summary['overdue'] ?? 0),
            'high_priority' => (int) ($summary['priority_count'] ?? 0),
            'due_soon' => (int) ($summary['due_soon'] ?? 0),
        ],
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
if ($action === 'create') {
    $schoolId = $user['is_admin']
        ? filter_var($_POST['school_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : (int) $user['school_id'];
    $category = trim((string) ($_POST['category'] ?? ''));
    $title = trim((string) ($_POST['title'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $priority = trim((string) ($_POST['priority'] ?? 'normal'));
    $nextAction = trim((string) ($_POST['next_action'] ?? ''));
    $dueDate = trim((string) ($_POST['due_date'] ?? ''));
    $ownerInput = trim((string) ($_POST['owner_staff_member_id'] ?? ''));
    $ownerId = $ownerInput === '' ? null : filter_var($ownerInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $parsedDueDate = $dueDate === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $dueDate);
    if (!$schoolId || !in_array($category, ['water', 'sanitation', 'infrastructure', 'teaching_resources', 'safety', 'utilities', 'other'], true)
        || !in_array($priority, ['low', 'normal', 'high', 'urgent'], true)
        || $title === '' || mb_strlen($title, 'UTF-8') > 160
        || $description === '' || mb_strlen($description, 'UTF-8') > 2000
        || mb_strlen($nextAction, 'UTF-8') > 1000
        || ($ownerInput !== '' && $ownerId === false)
        || ($dueDate !== '' && (!$parsedDueDate || $parsedDueDate->format('Y-m-d') !== $dueDate))) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide a valid school, issue type, title, description, and optional follow-up details.']);
        exit;
    }
    if (!$user['is_admin'] && (int) $schoolId !== (int) $user['school_id']) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'This account cannot report an issue for another school.']);
        exit;
    }
    $schoolCheck = $pdo->prepare("SELECT id FROM schools WHERE id = :id AND status = 'active' LIMIT 1");
    $schoolCheck->execute(['id' => (int) $schoolId]);
    if (!$schoolCheck->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'School not found or inactive.']);
        exit;
    }
    if ($ownerId !== null && !$canManage) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Only principals and AME administrators can assign an issue owner.']);
        exit;
    }
    if ($ownerId !== null) {
        $ownerCheck = $pdo->prepare("SELECT id FROM staff_members WHERE id = :id AND school_id = :school_id AND status = 'active' LIMIT 1");
        $ownerCheck->execute(['id' => $ownerId, 'school_id' => (int) $schoolId]);
        if (!$ownerCheck->fetchColumn()) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Choose an active staff member from the selected school.']);
            exit;
        }
    }
    try {
        $pdo->beginTransaction();
        $insert = $pdo->prepare("INSERT INTO school_issues
            (school_id, category, title, description, priority, next_action, owner_staff_member_id, due_date, reported_by_user_id)
            VALUES (:school_id, :category, :title, :description, :priority, :next_action, :owner_id, :due_date, :user_id)");
        $insert->execute([
            'school_id' => (int) $schoolId,
            'category' => $category,
            'title' => $title,
            'description' => $description,
            'priority' => $priority,
            'next_action' => $nextAction !== '' ? $nextAction : null,
            'owner_id' => $canManage ? $ownerId : null,
            'due_date' => $dueDate !== '' ? $dueDate : null,
            'user_id' => (int) $user['id'],
        ]);
        $issueId = (int) $pdo->lastInsertId();
        ame_school_issue_audit($pdo, $user, (int) $schoolId, 'school_issue_reported', $issueId, [
            'category' => $category,
            'priority' => $priority,
        ]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'School issue recorded for follow-up.']);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('School issue creation failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The school issue could not be saved.']);
    }
    exit;
}

if ($action === 'update') {
    if (!$canManage) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Only principals and AME administrators can assign or update school issues.']);
        exit;
    }
    $issueId = filter_var($_POST['issue_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $status = trim((string) ($_POST['status'] ?? ''));
    $priority = trim((string) ($_POST['priority'] ?? 'normal'));
    $nextAction = trim((string) ($_POST['next_action'] ?? ''));
    $dueDate = trim((string) ($_POST['due_date'] ?? ''));
    $ownerInput = trim((string) ($_POST['owner_staff_member_id'] ?? ''));
    $ownerId = $ownerInput === '' ? null : filter_var($ownerInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $parsedDueDate = $dueDate === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $dueDate);
    if (!$issueId || !in_array($status, ['open', 'in_progress', 'resolved', 'closed'], true)
        || !in_array($priority, ['low', 'normal', 'high', 'urgent'], true)
        || mb_strlen($nextAction, 'UTF-8') > 1000
        || ($ownerInput !== '' && $ownerId === false)
        || ($dueDate !== '' && (!$parsedDueDate || $parsedDueDate->format('Y-m-d') !== $dueDate))) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide a valid issue, status, owner, next action, and due date.']);
        exit;
    }
    $params = ['id' => (int) $issueId];
    $scope = '';
    if (!$user['is_admin']) {
        $scope = ' AND school_id = :school_id';
        $params['school_id'] = (int) $user['school_id'];
    }
    $issueStmt = $pdo->prepare('SELECT id, school_id, status, priority, owner_staff_member_id, next_action, due_date
        FROM school_issues WHERE id = :id' . $scope . ' LIMIT 1');
    $issueStmt->execute($params);
    $issue = $issueStmt->fetch();
    if (!$issue) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'School issue not found in your authorized scope.']);
        exit;
    }
    if ($ownerId !== null) {
        $ownerCheck = $pdo->prepare("SELECT id FROM staff_members WHERE id = :id AND school_id = :school_id AND status = 'active' LIMIT 1");
        $ownerCheck->execute(['id' => $ownerId, 'school_id' => (int) $issue['school_id']]);
        if (!$ownerCheck->fetchColumn()) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Choose an active staff member from this issue’s school.']);
            exit;
        }
    }
    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare('UPDATE school_issues
            SET status = :status, priority = :priority, owner_staff_member_id = :owner_id, next_action = :next_action, due_date = :due_date
            WHERE id = :id AND school_id = :school_id');
        $update->execute([
            'status' => $status,
            'priority' => $priority,
            'owner_id' => $ownerId,
            'next_action' => $nextAction !== '' ? $nextAction : null,
            'due_date' => $dueDate !== '' ? $dueDate : null,
            'id' => (int) $issueId,
            'school_id' => (int) $issue['school_id'],
        ]);
        ame_school_issue_audit($pdo, $user, (int) $issue['school_id'], 'school_issue_followup_updated', (int) $issueId, [
            'status_from' => $issue['status'],
            'status_to' => $status,
            'priority_from' => $issue['priority'],
            'priority_to' => $priority,
            'owner_staff_member_id' => $ownerId,
            'next_action_changed' => $nextAction !== (string) ($issue['next_action'] ?? ''),
            'due_date_changed' => $dueDate !== (string) ($issue['due_date'] ?? ''),
        ]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Issue follow-up updated.']);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('School issue update failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The issue follow-up could not be updated.']);
    }
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Unknown school-issues action.']);
