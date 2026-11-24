<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();
$meetingViewRoles = ['SYSTEM_ADMIN', 'PRINCIPAL', 'SECRETARY', 'TEACHER'];
$meetingSchedulerRoles = ['PRINCIPAL', 'SECRETARY'];

if (!in_array($user['role_code'], $meetingViewRoles, true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'School meeting access is required.']);
    exit;
}

function ame_parse_meeting_datetime(string $value): ?DateTimeImmutable
{
    $schoolTimezone = new DateTimeZone('Africa/Mbabane');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $schoolTimezone);
    $errors = DateTimeImmutable::getLastErrors();
    if (
        $date === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $date->format('Y-m-d\TH:i') !== $value
    ) {
        return null;
    }

    return $date;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $termFilter = trim((string) ($_GET['term'] ?? 'ALL'));
    if ($termFilter !== 'ALL' && $termFilter !== 'UNASSIGNED' && !in_array($termFilter, ['1', '2', '3'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Select a valid meeting term.']);
        exit;
    }

    $schoolId = null;
    if ($user['is_admin']) {
        $schoolCode = trim((string) ($_GET['school'] ?? 'ALL'));
        if ($schoolCode !== '' && $schoolCode !== 'ALL') {
            $schoolStmt = $pdo->prepare("SELECT id FROM schools WHERE code = :code AND status = 'active' LIMIT 1");
            $schoolStmt->execute(['code' => $schoolCode]);
            $requestedSchoolId = $schoolStmt->fetchColumn();
            if (!$requestedSchoolId) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'School not found.']);
                exit;
            }
            $schoolId = (int) $requestedSchoolId;
        }
    } else {
        $schoolId = (int) ($user['school_id'] ?? 0);
        $requestedCode = trim((string) ($_GET['school'] ?? ''));
        if ($requestedCode !== '' && $requestedCode !== 'ALL' && $requestedCode !== $user['school_code']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'This account cannot view meetings for another school.']);
            exit;
        }
    }

    $schoolClause = $schoolId === null ? '' : ' AND m.school_id = :school_id';
    $termClause = $termFilter === 'UNASSIGNED'
        ? ' AND m.term IS NULL'
        : ($termFilter === 'ALL' ? '' : ' AND m.term = :term');
    $meetingTypeClause = $user['role_code'] === 'TEACHER' ? " AND m.meeting_type = 'Staff'" : '';
    $params = ['current_time' => (new DateTimeImmutable('now', new DateTimeZone('Africa/Mbabane')))->format('Y-m-d H:i:s')];
    if ($schoolId !== null) {
        $params['school_id'] = $schoolId;
    }
    if ($termFilter !== 'ALL' && $termFilter !== 'UNASSIGNED') {
        $params['term'] = (int) $termFilter;
    }
    $stmt = $pdo->prepare("SELECT m.id, m.school_id, s.code AS school_code, s.name AS school_name,
            m.title, m.meeting_type, m.term, m.starts_at, m.ends_at, m.venue, m.agenda,
            m.created_at, COALESCE(NULLIF(TRIM(CONCAT(u.first_name, ' ', u.last_name)), ''), 'Former user') AS scheduled_by
        FROM school_meetings m
        JOIN schools s ON s.id = m.school_id
        LEFT JOIN users u ON u.id = m.created_by_user_id
        WHERE s.status = 'active'" . $schoolClause . $termClause . $meetingTypeClause . "
        ORDER BY CASE WHEN m.starts_at >= :current_time THEN 0 ELSE 1 END, m.starts_at ASC, m.id DESC");
    $stmt->execute($params);
    echo json_encode(['success' => true, 'meetings' => $stmt->fetchAll()]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

if (!in_array($user['role_code'], $meetingSchedulerRoles, true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This account can view staff meetings but cannot schedule meetings.']);
    exit;
}

if (!ame_verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null))) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Request validation failed. Refresh the page and try again.']);
    exit;
}

$title = trim((string) ($_POST['title'] ?? ''));
$meetingType = trim((string) ($_POST['meeting_type'] ?? ''));
$term = filter_var($_POST['term'] ?? null, FILTER_VALIDATE_INT);
$startsAtRaw = trim((string) ($_POST['starts_at'] ?? ''));
$endsAtRaw = trim((string) ($_POST['ends_at'] ?? ''));
$venue = trim((string) ($_POST['venue'] ?? ''));
$agenda = trim((string) ($_POST['agenda'] ?? ''));
$startsAt = ame_parse_meeting_datetime($startsAtRaw);
$endsAt = $endsAtRaw === '' ? null : ame_parse_meeting_datetime($endsAtRaw);
$allowedMeetingTypes = ['Parent / guardian', 'Staff', 'School board', 'Other'];

if (
    $title === ''
    || mb_strlen($title, 'UTF-8') > 160
    || !in_array($meetingType, $allowedMeetingTypes, true)
    || $term === false
    || $term < 1
    || $term > 3
    || $startsAt === null
    || $startsAt < new DateTimeImmutable('now', new DateTimeZone('Africa/Mbabane'))
    || ($endsAtRaw !== '' && $endsAt === null)
    || ($endsAt !== null && $endsAt <= $startsAt)
    || $venue === ''
    || mb_strlen($venue, 'UTF-8') > 200
    || mb_strlen($agenda, 'UTF-8') > 4000
) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Provide a title, meeting type, term, future start time, venue, and a valid optional end time.']);
    exit;
}

if ($user['is_admin']) {
    $requestedSchoolId = filter_var($_POST['school_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($requestedSchoolId === false) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Select a school for this meeting.']);
        exit;
    }
    $schoolId = (int) $requestedSchoolId;
} else {
    $schoolId = (int) ($user['school_id'] ?? 0);
}

if ($schoolId < 1) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This account is not assigned to a school.']);
    exit;
}

$schoolStmt = $pdo->prepare("SELECT id, name FROM schools WHERE id = :id AND status = 'active' LIMIT 1");
$schoolStmt->execute(['id' => $schoolId]);
$school = $schoolStmt->fetch();
if (!$school) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'School not found or inactive.']);
    exit;
}

try {
    $pdo->beginTransaction();
    $insert = $pdo->prepare('INSERT INTO school_meetings (school_id, title, meeting_type, term, starts_at, ends_at, venue, agenda, created_by_user_id) VALUES (:school_id, :title, :meeting_type, :term, :starts_at, :ends_at, :venue, :agenda, :user_id)');
    $insert->execute([
        'school_id' => $schoolId,
        'title' => $title,
        'meeting_type' => $meetingType,
        'term' => $term,
        'starts_at' => $startsAt->format('Y-m-d H:i:s'),
        'ends_at' => $endsAt ? $endsAt->format('Y-m-d H:i:s') : null,
        'venue' => $venue,
        'agenda' => $agenda !== '' ? $agenda : null,
        'user_id' => (int) $user['id'],
    ]);
    $meetingId = (int) $pdo->lastInsertId();

    $audit = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at) VALUES (:school_id, :actor_id, \'meeting_scheduled\', \'school_meeting\', :entity_id, \'success\', :metadata, NOW())');
    $audit->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'entity_id' => (string) $meetingId,
        'metadata' => json_encode([
            'title' => $title,
            'meeting_type' => $meetingType,
            'term' => $term,
            'starts_at' => $startsAt->format('Y-m-d H:i:s'),
            'ends_at' => $endsAt ? $endsAt->format('Y-m-d H:i:s') : null,
            'venue' => $venue,
        ], JSON_THROW_ON_ERROR),
    ]);
    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('School meeting could not be saved: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'The meeting could not be scheduled. No meeting was saved.']);
    exit;
}

echo json_encode([
    'success' => true,
    'message' => 'Meeting scheduled for ' . $school['name'] . '.',
    'meeting_id' => $meetingId,
]);
