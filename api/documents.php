<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/document-access.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
$user = ame_require_api_user();
if ($user['role_code'] === 'GUARDIAN') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Guardian access is limited to the guardian portal.']);
    exit;
}
$pdo = ame_db();
$canViewFinance = in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'BURSAR'], true);
$privateDirectory = ame_private_storage_directory('documents');
$allowedCategories = [
    'Policy',
    'Governance',
    'Foundation',
    'Infrastructure',
    'School Report',
    'School Information',
    'Financial',
    'Teacher Records',
    'Vacancy Declaration',
    'Teacher Transfer',
];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $scope = ame_document_visibility_scope($user);
    $where = $scope['sql'];
    $params = $scope['params'];
    if (!$canViewFinance) $where .= ' AND d.category <> \'Financial\'';
    $stmt = $pdo->prepare(
        'SELECT d.id, d.category, d.original_filename, d.title, d.tags, d.expires_on,
                d.verification_status, d.verified_at, d.media_type, d.file_size_bytes, d.created_at,
                s.name AS school_name,
                CASE WHEN d.category = \'Teacher Records\'
                    THEN NULLIF(TRIM(CONCAT(uploader.first_name, \' \', uploader.last_name)), \'\')
                    ELSE NULL
                END AS uploaded_by_name,
                CONCAT(verifier.first_name, \' \', verifier.last_name) AS verified_by_name
         FROM documents d
         JOIN schools s ON s.id = d.school_id
         LEFT JOIN users uploader ON uploader.id = d.uploaded_by_user_id
         LEFT JOIN users verifier ON verifier.id = d.verified_by_user_id
         WHERE 1 = 1' . $where . ' ORDER BY d.created_at DESC'
    );
    $stmt->execute($params);
    echo json_encode(['success' => true, 'documents' => $stmt->fetchAll()]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

if (!ame_verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Request validation failed. Refresh the page and try again.']);
    exit;
}

$action = trim((string) ($_POST['action'] ?? 'upload'));
if ($action === 'verify') {
    $documentId = filter_var($_POST['document_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $status = trim((string) ($_POST['verification_status'] ?? ''));
    if (!$documentId || !in_array($status, ['verified', 'unverified'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid document and verification status.']);
        exit;
    }

    $scope = ame_document_visibility_scope($user);
    $documentParams = array_merge(['id' => $documentId], $scope['params']);
    $documentStmt = $pdo->prepare('SELECT d.id, d.school_id, d.category, d.verification_status FROM documents d WHERE d.id = :id' . $scope['sql'] . ' LIMIT 1');
    $documentStmt->execute($documentParams);
    $document = $documentStmt->fetch();
    if (!$document || (strcasecmp((string) $document['category'], 'Financial') === 0 && !$canViewFinance)) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Document not found in your authorized scope.']);
        exit;
    }

    $canVerify = $user['is_admin']
        || $user['role_code'] === 'PRINCIPAL'
        || ($user['role_code'] === 'BURSAR' && strcasecmp((string) $document['category'], 'Financial') === 0);
    if (!$canVerify) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'A principal or authorized financial officer must verify this document.']);
        exit;
    }

    try {
        $pdo->beginTransaction();
        if ($status === 'verified') {
            $update = $pdo->prepare('UPDATE documents SET verification_status = \'verified\', verified_by_user_id = :user_id, verified_at = NOW() WHERE id = :id AND school_id = :school_id');
            $update->execute(['user_id' => (int) $user['id'], 'id' => $documentId, 'school_id' => (int) $document['school_id']]);
        } else {
            $update = $pdo->prepare('UPDATE documents SET verification_status = \'unverified\', verified_by_user_id = NULL, verified_at = NULL WHERE id = :id AND school_id = :school_id');
            $update->execute(['id' => $documentId, 'school_id' => (int) $document['school_id']]);
        }
        $audit = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
            VALUES (:school_id, :actor_id, :action_code, \'document\', :entity_id, \'success\', :metadata, NOW())');
        $audit->execute([
            'school_id' => (int) $document['school_id'],
            'actor_id' => (int) $user['id'],
            'action_code' => $status === 'verified' ? 'document_verified' : 'document_verification_revoked',
            'entity_id' => (string) $documentId,
            'metadata' => json_encode(['category' => $document['category']], JSON_THROW_ON_ERROR),
        ]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Document verification update failed: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Document verification could not be updated.']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'verification_status' => $status,
        'verified_at' => $status === 'verified' ? date('Y-m-d H:i:s') : null,
        'message' => $status === 'verified' ? 'Document marked as verified.' : 'Document verification revoked.',
    ]);
    exit;
}

if ($action !== 'upload') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unknown document action.']);
    exit;
}

$category = trim((string) ($_POST['category'] ?? 'Policy'));
$schoolId = $user['is_admin'] ? (int) ($_POST['school_id'] ?? 0) : (int) $user['school_id'];
if (!in_array($category, $allowedCategories, true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Choose a valid document category.']);
    exit;
}
if ($category === 'Teacher Records' && $user['role_code'] !== 'TEACHER') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only teachers can upload documents to their Teacher Records.']);
    exit;
}
if (in_array($category, ['Vacancy Declaration', 'Teacher Transfer'], true) && !$user['is_admin']) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only administrators can upload vacancy declarations and teacher transfers.']);
    exit;
}
if ($category === 'Financial' && !$canViewFinance) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Financial document access is required.']);
    exit;
}
if ($schoolId < 1) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Select an authorized school.']);
    exit;
}
$termReportId = trim((string) ($_POST['school_term_report_id'] ?? ''));
if ($termReportId !== '') {
    $termReportId = filter_var($termReportId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $unauthorizedReportUploader = !$user['is_admin'] && $user['role_code'] !== 'PRINCIPAL';
    if (!$termReportId || $category !== 'School Report' || $unauthorizedReportUploader) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Only principals can attach school-report evidence to their school report.']);
        exit;
    }
    $reportCheck = $pdo->prepare("SELECT id FROM school_term_reports
        WHERE id = :report_id AND school_id = :school_id AND status IN ('draft', 'changes_requested') LIMIT 1");
    $reportCheck->execute(['report_id' => $termReportId, 'school_id' => $schoolId]);
    if (!$reportCheck->fetchColumn()) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'Evidence can only be attached to a draft or returned report for the selected school.']);
        exit;
    }
}
if (!isset($_FILES['document'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Select a PDF, Word document, or image.']);
    exit;
}
if ((int) $_FILES['document']['error'] !== UPLOAD_ERR_OK) {
    $uploadError = (int) $_FILES['document']['error'];
    $isSizeError = in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
    http_response_code($isSizeError ? 413 : 400);
    echo json_encode([
        'success' => false,
        'message' => $isSizeError
            ? 'The upload exceeds the server upload limit. Choose a smaller file or increase the server upload limit.'
            : 'The document upload did not complete. Choose the file again and retry.',
    ]);
    exit;
}

$file = $_FILES['document'];
if ((int) $file['size'] < 1 || (int) $file['size'] > 10485760 || !is_uploaded_file($file['tmp_name'])) {
    http_response_code((int) $file['size'] > 10485760 ? 413 : 400);
    echo json_encode(['success' => false, 'message' => 'Documents must be no larger than 10 MB after optimization.']);
    exit;
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$detectedMime = $finfo->file($file['tmp_name']);
$docxMime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
$allowedImageMimes = ['image/jpeg', 'image/png', 'image/webp'];
$isPdf = $detectedMime === 'application/pdf'
    && file_get_contents($file['tmp_name'], false, null, 0, 5) === '%PDF-';
$isDocx = false;
if (strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) === 'docx') {
    if (!class_exists(ZipArchive::class)) {
        http_response_code(503);
        echo json_encode(['success' => false, 'message' => 'Word document validation is unavailable on this server.']);
        exit;
    }

    $archive = new ZipArchive();
    $opened = $archive->open($file['tmp_name']);
    if ($opened === true) {
        $expandedSize = 0;
        $safeArchive = $archive->numFiles <= 1000;
        for ($index = 0; $safeArchive && $index < $archive->numFiles; $index++) {
            $entry = $archive->statIndex($index);
            if ($entry === false) {
                $safeArchive = false;
                break;
            }
            $expandedSize += (int) $entry['size'];
            if ($expandedSize > 52428800) $safeArchive = false;
        }

        $contentTypesStat = $safeArchive ? $archive->statName('[Content_Types].xml') : false;
        $contentTypes = $contentTypesStat !== false && (int) $contentTypesStat['size'] <= 1048576
            ? $archive->getFromName('[Content_Types].xml')
            : false;
        $documentXmlStat = $safeArchive ? $archive->statName('word/document.xml') : false;
        $documentXml = $documentXmlStat !== false && (int) $documentXmlStat['size'] <= 20971520
            ? $archive->getFromName('word/document.xml')
            : false;
        $isDocx = is_string($contentTypes)
            && str_contains($contentTypes, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml')
            && is_string($documentXml)
            && str_contains($documentXml, '<w:document');
        $archive->close();
    }
}
$imageInfo = $isPdf ? false : @getimagesize($file['tmp_name']);
$isImage = is_array($imageInfo)
    && in_array($detectedMime, $allowedImageMimes, true)
    && isset($imageInfo['mime'])
    && $imageInfo['mime'] === $detectedMime
    && (int) $imageInfo[0] > 0
    && (int) $imageInfo[1] > 0;
if (!$isPdf && !$isImage && !$isDocx) {
    http_response_code(415);
    echo json_encode(['success' => false, 'message' => 'Only valid PDF, DOCX, JPEG, PNG, or WebP documents are accepted.']);
    exit;
}
if ($isDocx) $detectedMime = $docxMime;
if ($isImage && (int) $imageInfo[0] * (int) $imageInfo[1] > 12000000) {
    http_response_code(413);
    echo json_encode(['success' => false, 'message' => 'Image dimensions exceed the safe 12-megapixel limit. Resize the image and try again.']);
    exit;
}
if ($isImage && (!function_exists('imagecreatefromstring')
    || ($detectedMime === 'image/jpeg' && !function_exists('imagejpeg'))
    || ($detectedMime === 'image/png' && !function_exists('imagepng'))
    || ($detectedMime === 'image/webp' && !function_exists('imagewebp')))) {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Image optimization is unavailable on this server.']);
    exit;
}

$schoolCheck = $pdo->prepare('SELECT id FROM schools WHERE id = :id LIMIT 1');
$schoolCheck->execute(['id' => $schoolId]);
if (!$schoolCheck->fetchColumn()) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'School not found.']);
    exit;
}

$submittedName = basename(str_replace('\\', '/', (string) $file['name']));
$filenameStem = trim((string) pathinfo($submittedName, PATHINFO_FILENAME));
$filenameStem = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $filenameStem) ?? '';
$filenameStem = trim(preg_replace('/\s+/', ' ', $filenameStem) ?? '');
if ($filenameStem === '') $filenameStem = 'school-document';
$filenameStem = mb_substr($filenameStem, 0, 220, 'UTF-8');
$extensionByMime = [
    'application/pdf' => 'pdf',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
];

$title = trim((string) ($_POST['title'] ?? ''));
if ($title === '') $title = $filenameStem;
$title = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $title) ?? '';
$title = trim(preg_replace('/\s+/', ' ', $title) ?? '');
$tags = trim((string) ($_POST['tags'] ?? ''));
$tags = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $tags) ?? '';
$tags = trim(preg_replace('/\s+/', ' ', $tags) ?? '');
$expiresOn = trim((string) ($_POST['expires_on'] ?? ''));
if ($title === '' || mb_strlen($title, 'UTF-8') > 255 || mb_strlen($tags, 'UTF-8') > 500) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Enter a document title (up to 255 characters) and tags (up to 500 characters).']);
    exit;
}
if ($expiresOn !== '') {
    $expiryDate = DateTimeImmutable::createFromFormat('!Y-m-d', $expiresOn);
    if (!$expiryDate || $expiryDate->format('Y-m-d') !== $expiresOn) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Enter a valid document expiry date.']);
        exit;
    }
}

if (!is_dir($privateDirectory) && !mkdir($privateDirectory, 0700, true) && !is_dir($privateDirectory)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Private document storage is unavailable.']);
    exit;
}
$denyFile = $privateDirectory . DIRECTORY_SEPARATOR . '.htaccess';
if (!is_file($denyFile) && file_put_contents($denyFile, "Require all denied\n") === false) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Private document storage protection could not be configured.']);
    exit;
}

$storageSource = $file['tmp_name'];
$storedMime = $detectedMime;
$optimizedPath = null;
if ($isImage) {
    $imageBytes = file_get_contents($file['tmp_name']);
    $sourceImage = $imageBytes === false ? false : @imagecreatefromstring($imageBytes);
    if ($sourceImage === false) {
        http_response_code(415);
        echo json_encode(['success' => false, 'message' => 'The image could not be decoded safely.']);
        exit;
    }
    $sourceWidth = (int) $imageInfo[0];
    $sourceHeight = (int) $imageInfo[1];
    $scale = min(1, 2400 / max($sourceWidth, $sourceHeight));
    $targetWidth = max(1, (int) round($sourceWidth * $scale));
    $targetHeight = max(1, (int) round($sourceHeight * $scale));
    $optimizedImage = imagecreatetruecolor($targetWidth, $targetHeight);
    if ($detectedMime === 'image/jpeg') {
        $white = imagecolorallocate($optimizedImage, 255, 255, 255);
        imagefill($optimizedImage, 0, 0, $white);
    } else {
        imagealphablending($optimizedImage, false);
        imagesavealpha($optimizedImage, true);
        $transparent = imagecolorallocatealpha($optimizedImage, 0, 0, 0, 127);
        imagefill($optimizedImage, 0, 0, $transparent);
    }
    $resampled = imagecopyresampled($optimizedImage, $sourceImage, 0, 0, 0, 0, $targetWidth, $targetHeight, $sourceWidth, $sourceHeight);
    imagedestroy($sourceImage);
    $optimizedPath = tempnam($privateDirectory, '.optimized_');
    $encoded = false;
    if ($resampled && $optimizedPath !== false) {
        if ($detectedMime === 'image/jpeg') $encoded = imagejpeg($optimizedImage, $optimizedPath, 88);
        elseif ($detectedMime === 'image/png') $encoded = imagepng($optimizedImage, $optimizedPath, 6);
        else $encoded = imagewebp($optimizedImage, $optimizedPath, 88);
    }
    imagedestroy($optimizedImage);
    if (!$encoded) {
        if (is_string($optimizedPath) && is_file($optimizedPath)) unlink($optimizedPath);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The image could not be optimized.']);
        exit;
    }
    if (filesize($optimizedPath) < (int) $file['size']) {
        $storageSource = $optimizedPath;
    } else {
        unlink($optimizedPath);
        $optimizedPath = null;
    }
}

$extension = $extensionByMime[$storedMime];
$originalName = $filenameStem . '.' . $extension;
$storageKey = bin2hex(random_bytes(24)) . '.' . $extension;
$destination = $privateDirectory . DIRECTORY_SEPARATOR . $storageKey;
$stored = $storageSource === $file['tmp_name']
    ? move_uploaded_file($file['tmp_name'], $destination)
    : rename($storageSource, $destination);
if (!$stored) {
    if (is_string($optimizedPath) && is_file($optimizedPath)) unlink($optimizedPath);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'The document could not be stored.']);
    exit;
}
$storedSize = filesize($destination);

try {
    $pdo->beginTransaction();
    $insert = $pdo->prepare('INSERT INTO documents
        (school_id, uploaded_by_user_id, category, storage_key, original_filename, title, tags, expires_on,
         verification_status, media_type, file_size_bytes, checksum_sha256)
        VALUES (:school_id, :user_id, :category, :storage_key, :filename, :title, :tags, :expires_on,
         \'unverified\', :media_type, :size, :checksum)');
    $insert->execute([
        'school_id' => $schoolId,
        'user_id' => (int) $user['id'],
        'category' => $category,
        'storage_key' => $storageKey,
        'filename' => $originalName,
        'title' => $title,
        'tags' => $tags !== '' ? $tags : null,
        'expires_on' => $expiresOn !== '' ? $expiresOn : null,
        'media_type' => $storedMime,
        'size' => (int) $storedSize,
        'checksum' => hash_file('sha256', $destination),
    ]);
    $documentId = (int) $pdo->lastInsertId();
    if ($termReportId) {
        $link = $pdo->prepare('INSERT INTO school_term_report_documents (report_id, school_id, document_id, linked_by_user_id)
            VALUES (:report_id, :school_id, :document_id, :user_id)');
        $link->execute([
            'report_id' => (int) $termReportId,
            'school_id' => $schoolId,
            'document_id' => $documentId,
            'user_id' => (int) $user['id'],
        ]);
    }
    $audit = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
        VALUES (:school_id, :actor_id, \'document_uploaded\', \'document\', :entity_id, \'success\', :metadata, NOW())');
    $audit->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'entity_id' => (string) $documentId,
        'metadata' => json_encode([
            'category' => $category,
            'school_term_report_id' => $termReportId ? (int) $termReportId : null,
            'media_type' => $storedMime,
            'file_size_bytes' => (int) $storedSize,
            'expires_on' => $expiresOn !== '' ? $expiresOn : null,
        ], JSON_THROW_ON_ERROR),
    ]);
    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if (is_file($destination)) unlink($destination);
    error_log('Document upload failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'The document record and audit entry could not be saved.']);
    exit;
}

echo json_encode([
    'success' => true,
    'id' => $documentId,
    'media_type' => $storedMime,
    'file_size_bytes' => (int) $storedSize,
    'message' => 'Document uploaded and added to the repository.',
]);
