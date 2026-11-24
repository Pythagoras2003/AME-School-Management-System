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
    $detail = is_array($metadata) && !empty($metadata)
        ? json_encode($metadata, JSON_UNESCAPED_UNICODE)
        : ucfirst(str_replace('_', ' ', $row['action_code']));
    $events[] = [
        'id' => (int) $row['id'],
        'time' => $row['occurred_at'],
        'actor' => $actor !== '' ? $actor : 'System',
        'role' => $row['role_name'] ?: 'System',
        'scope' => $row['school_name'] ?: 'All Schools',
        'module' => ucfirst(str_replace('_', ' ', $row['entity_type'])),
        'action' => $row['action_code'],
        'outcome' => $row['outcome'],
        'detail' => $detail,
    ];
}

echo json_encode(['success' => true, 'events' => $events]);
