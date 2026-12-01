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

$actor = ame_require_api_user();
if (!ame_verify_csrf($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Your request expired. Refresh and try again.']);
    exit;
}

$isAdmin = !empty($actor['is_admin']);
$isPrincipal = ($actor['role_code'] ?? '') === 'PRINCIPAL';
if (!$isAdmin && !$isPrincipal) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Principal or System Administrator access is required.']);
    exit;
}

$requestedSchoolCode = trim((string) ($_POST['school_code'] ?? ''));
$latitude = filter_var($_POST['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
$longitude = filter_var($_POST['longitude'] ?? null, FILTER_VALIDATE_FLOAT);

$missingAdminSchoolCode = $isAdmin && $requestedSchoolCode === '';
$invalidCoordinates = $latitude === false || $longitude === false || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180;
if ($missingAdminSchoolCode || $invalidCoordinates) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Select a school and enter valid latitude and longitude values.']);
    exit;
}

$pdo = ame_db();
$schoolStmt = $isAdmin
    ? $pdo->prepare('SELECT id, code, name FROM schools WHERE code = :code LIMIT 1')
    : $pdo->prepare('SELECT id, code, name FROM schools WHERE id = :school_id AND status = \'active\' LIMIT 1');
$schoolStmt->execute($isAdmin
    ? ['code' => $requestedSchoolCode]
    : ['school_id' => (int) ($actor['school_id'] ?? 0)]);
$school = $schoolStmt->fetch();

if (!$school) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'School not found.']);
    exit;
}

$schoolCode = (string) $school['code'];
if ($isPrincipal && $requestedSchoolCode !== '' && !hash_equals($schoolCode, $requestedSchoolCode)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'You can only update your own school location.']);
    exit;
}

$pdo->beginTransaction();
try {
    $updateStmt = $pdo->prepare('UPDATE schools SET latitude = :latitude, longitude = :longitude, location_verified = :location_verified WHERE id = :id');
    $updateStmt->execute([
        'latitude' => $latitude,
        'longitude' => $longitude,
        'location_verified' => $isAdmin ? 1 : 0,
        'id' => (int) $school['id'],
    ]);

    $auditStmt = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at) VALUES (:school_id, :actor_id, :action_code, :entity_type, :entity_id, :outcome, :metadata, NOW())');
    $auditStmt->execute([
        'school_id' => (int) $school['id'],
        'actor_id' => (int) $actor['id'],
        'action_code' => $isAdmin ? 'school_location_updated' : 'school_location_submitted',
        'entity_type' => 'school',
        'entity_id' => $schoolCode,
        'outcome' => 'success',
        'metadata' => json_encode([
            'latitude' => $latitude,
            'longitude' => $longitude,
            'verified' => $isAdmin,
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
    'message' => $isAdmin ? 'School location saved and verified.' : 'Coordinates saved and submitted for administrator verification.',
    'school' => $school['name'],
    'latitude' => (float) $latitude,
    'longitude' => (float) $longitude,
    'verified' => $isAdmin,
]);