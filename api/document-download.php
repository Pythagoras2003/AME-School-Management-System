<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

$user = ame_require_api_user();
if ($user['role_code'] === 'GUARDIAN') {
    http_response_code(403);
    exit('Guardian access is limited to the guardian portal.');
}
$documentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$documentId) {
    http_response_code(400);
    exit('Invalid document.');
}

$pdo = ame_db();
$schoolClause = $user['is_admin'] ? '' : ' AND d.school_id = :school_id';
$params = ['id' => $documentId];
if (!$user['is_admin']) {
    $params['school_id'] = (int) $user['school_id'];
}
$stmt = $pdo->prepare('SELECT d.storage_key, d.original_filename, d.media_type, d.category FROM documents d WHERE d.id = :id' . $schoolClause . ' LIMIT 1');
$stmt->execute($params);
$document = $stmt->fetch();
$canViewFinance = in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'BURSAR'], true);
$allowedMediaTypes = [
    'application/pdf',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'image/jpeg',
    'image/png',
    'image/webp',
];
if (!$document || !in_array($document['media_type'], $allowedMediaTypes, true) || (strcasecmp((string) $document['category'], 'Financial') === 0 && !$canViewFinance)) {
    http_response_code(404);
    exit('Document not found.');
}

$privateDirectory = ame_private_storage_directory('documents');
$path = $privateDirectory . DIRECTORY_SEPARATOR . basename((string) $document['storage_key']);
if (!is_file($path)) {
    http_response_code(404);
    exit('Document file not found.');
}

header('Content-Type: ' . $document['media_type']);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', basename((string) $document['original_filename'])) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
