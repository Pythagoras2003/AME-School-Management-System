<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$actor = ame_require_admin_api();
if (!ame_verify_csrf($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Your request expired. Refresh and try again.']);
    exit;
}

$schoolCode = trim((string) ($_POST['school_code'] ?? ''));
$latitude = filter_var($_POST['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
$longitude = filter_var($_POST['longitude'] ?? null, FILTER_VALIDATE_FLOAT);

if ($schoolCode === '' || $latitude === false || $longitude === false || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Select a school and enter valid latitude and longitude values.']);
    exit;
}

$pdo = ame_db();
$schoolStmt = $pdo->prepare('SELECT id, name FROM schools WHERE code = :code LIMIT 1');
$schoolStmt->execute(['code' => $schoolCode]);
$school = $schoolStmt->fetch();

if (!$school) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'School not found.']);
    exit;
}

$pdo->beginTransaction();
try {
    $updateStmt = $pdo->prepare('UPDATE schools SET latitude = :latitude, longitude = :longitude, location_verified = 1 WHERE id = :id');
    $updateStmt->execute([
        'latitude' => $latitude,
        'longitude' => $longitude,
        'id' => (int) $school['id'],
    ]);

    $auditStmt = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at) VALUES (:school_id, :actor_id, :action_code, :entity_type, :entity_id, :outcome, :metadata, NOW())');
    $auditStmt->execute([
        'school_id' => (int) $school['id'],
        'actor_id' => (int) $actor['id'],
        'action_code' => 'school_location_updated',
        'entity_type' => 'school',
        'entity_id' => $schoolCode,
        'outcome' => 'success',
        'metadata' => json_encode([
            'latitude' => $latitude,
            'longitude' => $longitude,
        ], JSON_THROW_ON_ERROR),
    ]);

    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'The school location could not be saved.']);
    exit;
}

echo json_encode([
    'success' => true,
    'message' => 'School location saved.',
    'school' => $school['name'],
    'latitude' => (float) $latitude,
    'longitude' => (float) $longitude,
]);