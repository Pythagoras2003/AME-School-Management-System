<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

$user = ame_require_api_user();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit('Method not allowed.');
}
if (!in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'SECRETARY'], true)) {
    http_response_code(403);
    exit('Access denied.');
}
$photoId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$photoId) {
    http_response_code(400);
    exit('Invalid photo.');
}

$sql = 'SELECT p.storage_key, p.original_filename, p.media_type
        FROM facility_photos p
        JOIN facilities f ON f.id = p.facility_id
        WHERE p.id = :id';
$params = ['id' => $photoId];
if (!$user['is_admin']) {
    $sql .= ' AND f.school_id = :school_id';
    $params['school_id'] = (int) $user['school_id'];
}
$stmt = ame_db()->prepare($sql . ' LIMIT 1');
$stmt->execute($params);
$photo = $stmt->fetch();
if (!$photo || !in_array($photo['media_type'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(404);
    exit('Photo not found.');
}

$privateDirectory = ame_private_storage_directory('facility_photos');
$path = $privateDirectory . DIRECTORY_SEPARATOR . basename((string) $photo['storage_key']);
if (!is_file($path)) {
    http_response_code(404);
    exit('Photo file not found.');
}

header('Content-Type: ' . $photo['media_type']);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="' . str_replace(['"', "\r", "\n"], '', basename((string) $photo['original_filename'])) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
