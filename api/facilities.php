<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();
$canView = in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'SECRETARY'], true);
$canManage = $user['is_admin'] || $user['role_code'] === 'PRINCIPAL';
if (!$canView) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Facilities are not available to your position.']);
    exit;
}

function ame_facility_school_scope(array $user, PDO $pdo, string $requestedSchool): ?int
{
    if (!$user['is_admin']) return (int) $user['school_id'];
    if ($requestedSchool === '' || $requestedSchool === 'ALL') return null;
    if (ctype_digit($requestedSchool)) return (int) $requestedSchool;
    $stmt = $pdo->prepare('SELECT id FROM schools WHERE code = :code LIMIT 1');
    $stmt->execute(['code' => $requestedSchool]);
    $id = $stmt->fetchColumn();
    return $id ? (int) $id : -1;
}

function ame_facility_audit(PDO $pdo, array $user, int $schoolId, string $action, array $metadata): void
{
    $stmt = $pdo->prepare("INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, outcome, metadata, occurred_at)
        VALUES (:school_id, :actor_id, :action_code, 'facility', 'success', :metadata, NOW())");
    $stmt->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'action_code' => $action,
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $schoolId = ame_facility_school_scope($user, $pdo, trim((string) ($_GET['school'] ?? '')));
    if ($schoolId === -1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'School not found.']);
        exit;
    }

    $sql = 'SELECT f.id, f.school_id, f.facility_type, f.name, f.condition_status, f.notes, s.code AS school_code, s.name AS school_name
            FROM facilities f JOIN schools s ON s.id = f.school_id';
    $params = [];
    if ($schoolId !== null) {
        $sql .= ' WHERE f.school_id = :school_id';
        $params['school_id'] = $schoolId;
    }
    $sql .= ' ORDER BY s.name, f.facility_type, f.name';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $facilities = $stmt->fetchAll();
    if ($facilities) {
        $ids = array_map('intval', array_column($facilities, 'id'));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $maintenanceStmt = $pdo->prepare("SELECT id, facility_id, maintenance_date, description, status, cost
            FROM facility_maintenance WHERE facility_id IN ($marks) ORDER BY maintenance_date DESC, id DESC");
        $maintenanceStmt->execute($ids);
        $maintenance = [];
        foreach ($maintenanceStmt->fetchAll() as $row) $maintenance[(int) $row['facility_id']][] = $row;
        $photoStmt = $pdo->prepare("SELECT id, facility_id, original_filename, created_at
            FROM facility_photos WHERE facility_id IN ($marks) ORDER BY created_at DESC, id DESC");
        $photoStmt->execute($ids);
        $photos = [];
        foreach ($photoStmt->fetchAll() as $row) $photos[(int) $row['facility_id']][] = $row;
        foreach ($facilities as &$facility) {
            $id = (int) $facility['id'];
            $facility['maintenance'] = $maintenance[$id] ?? [];
            $facility['photos'] = $photos[$id] ?? [];
        }
        unset($facility);
    }
    echo json_encode(['success' => true, 'facilities' => $facilities]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}
if (!$canManage) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only principals and administrators can update facilities.']);
    exit;
}
if (!ame_verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null))) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Request validation failed. Refresh and retry.']);
    exit;
}

$schoolId = $user['is_admin'] ? (int) ($_POST['school_id'] ?? 0) : (int) $user['school_id'];
if ($schoolId < 1 || (!$user['is_admin'] && $schoolId !== (int) $user['school_id'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Select a valid school.']);
    exit;
}
$schoolCheck = $pdo->prepare("SELECT id FROM schools WHERE id = :id AND status = 'active' LIMIT 1");
$schoolCheck->execute(['id' => $schoolId]);
if (!$schoolCheck->fetchColumn()) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'School not found or inactive.']);
    exit;
}

$action = trim((string) ($_POST['action'] ?? ''));
if ($action === 'create') {
    $type = trim((string) ($_POST['facility_type'] ?? ''));
    $name = trim((string) ($_POST['name'] ?? ''));
    $condition = trim((string) ($_POST['condition_status'] ?? 'unknown'));
    $notes = trim((string) ($_POST['notes'] ?? ''));
    if ($type === '' || strlen($type) > 100 || $name === '' || strlen($name) > 160 || !in_array($condition, ['good', 'fair', 'poor', 'unusable', 'unknown'], true) || strlen($notes) > 1000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide a valid structure type, name, condition, and notes.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $insert = $pdo->prepare('INSERT INTO facilities (school_id, facility_type, name, condition_status, notes) VALUES (:school_id, :facility_type, :name, :condition_status, :notes)');
        $insert->execute(['school_id' => $schoolId, 'facility_type' => $type, 'name' => $name, 'condition_status' => $condition, 'notes' => $notes !== '' ? $notes : null]);
        $id = (int) $pdo->lastInsertId();
        ame_facility_audit($pdo, $user, $schoolId, 'facility_created', ['facility_id' => $id, 'facility_type' => $type]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Structure added to the inventory.']);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The structure could not be saved.']);
    }
    exit;
}

$facilityId = filter_var($_POST['facility_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$facilityCheck = $pdo->prepare('SELECT id FROM facilities WHERE id = :id AND school_id = :school_id LIMIT 1');
$facilityCheck->execute(['id' => $facilityId, 'school_id' => $schoolId]);
if (!$facilityId || !$facilityCheck->fetchColumn()) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Structure not found in the selected school.']);
    exit;
}

if ($action === 'update') {
    $condition = trim((string) ($_POST['condition_status'] ?? ''));
    if (!in_array($condition, ['good', 'fair', 'poor', 'unusable', 'unknown'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid structure condition.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare('UPDATE facilities SET condition_status = :condition_status WHERE id = :id AND school_id = :school_id');
        $update->execute(['condition_status' => $condition, 'id' => $facilityId, 'school_id' => $schoolId]);
        ame_facility_audit($pdo, $user, $schoolId, 'facility_condition_updated', ['facility_id' => (int) $facilityId, 'condition' => $condition]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Structure condition updated.']);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The structure condition could not be updated.']);
    }
    exit;
}

if ($action === 'maintenance') {
    $date = trim((string) ($_POST['maintenance_date'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $status = trim((string) ($_POST['status'] ?? 'completed'));
    $costInput = trim((string) ($_POST['cost'] ?? ''));
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $cost = $costInput === '' ? null : filter_var($costInput, FILTER_VALIDATE_FLOAT);
    if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date || $description === '' || strlen($description) > 1000 || !in_array($status, ['planned', 'in_progress', 'completed'], true) || ($costInput !== '' && ($cost === false || $cost < 0 || $cost > 9999999999))) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide a valid maintenance date, description, status, and non-negative cost.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $insert = $pdo->prepare('INSERT INTO facility_maintenance (facility_id, maintenance_date, description, status, cost, recorded_by_user_id) VALUES (:facility_id, :maintenance_date, :description, :status, :cost, :user_id)');
        $insert->execute(['facility_id' => $facilityId, 'maintenance_date' => $date, 'description' => $description, 'status' => $status, 'cost' => $cost, 'user_id' => (int) $user['id']]);
        ame_facility_audit($pdo, $user, $schoolId, 'facility_maintenance_recorded', ['facility_id' => (int) $facilityId]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Maintenance history recorded.']);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Maintenance history could not be saved.']);
    }
    exit;
}

if ($action === 'photo') {
    $file = $_FILES['photo'] ?? null;
    if (!$file || $file['error'] !== UPLOAD_ERR_OK || (int) $file['size'] < 1 || (int) $file['size'] > 5242880 || !is_uploaded_file($file['tmp_name'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Select an image no larger than 5 MB.']);
        exit;
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $image = @getimagesize($file['tmp_name']);
    if (!isset($extensions[$mime]) || !$image || $image['mime'] !== $mime || $image[0] > 6000 || $image[1] > 6000 || $image[0] * $image[1] > 24000000) {
        http_response_code(415);
        echo json_encode(['success' => false, 'message' => 'Only valid JPEG, PNG, or WebP images are accepted.']);
        exit;
    }
    $privateDirectory = ame_private_storage_directory('facility_photos');
    if (!is_dir($privateDirectory) && !mkdir($privateDirectory, 0700, true) && !is_dir($privateDirectory)) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Private photo storage is unavailable.']);
        exit;
    }
    $denyFile = $privateDirectory . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($denyFile) && file_put_contents($denyFile, "Require all denied\n") === false) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Private photo storage could not be secured.']);
        exit;
    }
    $storageKey = bin2hex(random_bytes(24)) . '.' . $extensions[$mime];
    $destination = $privateDirectory . DIRECTORY_SEPARATOR . $storageKey;
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The photo could not be stored.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $name = basename(str_replace('\\', '/', (string) $file['name']));
        $insert = $pdo->prepare('INSERT INTO facility_photos (facility_id, uploaded_by_user_id, storage_key, original_filename, media_type, file_size_bytes) VALUES (:facility_id, :user_id, :storage_key, :filename, :media_type, :file_size)');
        $insert->execute([
            'facility_id' => $facilityId,
            'user_id' => (int) $user['id'],
            'storage_key' => $storageKey,
            'filename' => substr($name, 0, 255),
            'media_type' => $mime,
            'file_size' => (int) $file['size'],
        ]);
        ame_facility_audit($pdo, $user, $schoolId, 'facility_photo_uploaded', ['facility_id' => (int) $facilityId]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Structure photo uploaded.']);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        @unlink($destination);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The photo record could not be saved.']);
    }
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Unknown facilities action.']);
