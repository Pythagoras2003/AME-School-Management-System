<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
if (!$user['is_admin'] && $user['role_code'] !== 'PRINCIPAL') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'The service map is not available to your position.']);
    exit;
}
$pdo = ame_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $sql = 'SELECT ss.id, ss.school_id, ss.service_type, ss.name, ss.phone, ss.address, ss.latitude, ss.longitude, s.code AS school_code, s.name AS school_name
            FROM school_services ss JOIN schools s ON s.id = ss.school_id';
    $params = [];
    if (!$user['is_admin']) {
        $sql .= ' WHERE ss.school_id = :school_id';
        $params['school_id'] = (int) $user['school_id'];
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY ss.service_type, ss.name');
    $stmt->execute($params);
    echo json_encode(['success' => true, 'services' => $stmt->fetchAll()]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}
if (!$user['is_admin']) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only administrators can add service locations.']);
    exit;
}
if (!ame_verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null))) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Request validation failed. Refresh and retry.']);
    exit;
}

$schoolId = filter_var($_POST['school_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$type = trim((string) ($_POST['service_type'] ?? ''));
$name = trim((string) ($_POST['name'] ?? ''));
$phone = trim((string) ($_POST['phone'] ?? ''));
$address = trim((string) ($_POST['address'] ?? ''));
$latitude = filter_var($_POST['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
$longitude = filter_var($_POST['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
if (!$schoolId || !in_array($type, ['clinic', 'police'], true) || $name === '' || strlen($name) > 160 || strlen($phone) > 40 || preg_match('/[\x00-\x1F\x7F]/', $phone) === 1 || strlen($address) > 500 || $latitude === false || $longitude === false || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Provide a valid school, service type, name, and verified coordinates.']);
    exit;
}
$schoolCheck = $pdo->prepare("SELECT id FROM schools WHERE id = :id AND status = 'active' LIMIT 1");
$schoolCheck->execute(['id' => $schoolId]);
if (!$schoolCheck->fetchColumn()) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'School not found or inactive.']);
    exit;
}

$pdo->beginTransaction();
try {
    $insert = $pdo->prepare('INSERT INTO school_services (school_id, service_type, name, phone, address, latitude, longitude, created_by_user_id)
        VALUES (:school_id, :service_type, :name, :phone, :address, :latitude, :longitude, :user_id)');
    $insert->execute([
        'school_id' => $schoolId,
        'service_type' => $type,
        'name' => $name,
        'phone' => $phone !== '' ? $phone : null,
        'address' => $address !== '' ? $address : null,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'user_id' => (int) $user['id'],
    ]);
    $serviceId = (int) $pdo->lastInsertId();
    $audit = $pdo->prepare("INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
        VALUES (:school_id, :actor_id, 'school_service_location_created', 'school_service', :entity_id, 'success', :metadata, NOW())");
    $audit->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'entity_id' => (string) $serviceId,
        'metadata' => json_encode(['service_type' => $type, 'name' => $name, 'latitude' => $latitude, 'longitude' => $longitude], JSON_THROW_ON_ERROR),
    ]);
    $pdo->commit();
    echo json_encode(['success' => true, 'message' => 'Verified service location saved.']);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'The service location could not be saved.']);
}
