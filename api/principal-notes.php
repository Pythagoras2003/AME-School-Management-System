<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('Pragma: no-cache');

$user = ame_require_api_user();
if (($user['role_code'] ?? '') !== 'PRINCIPAL' || (int) ($user['school_id'] ?? 0) < 1) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Principal access is required.']);
    exit;
}

$pdo = ame_db();
$principalUserId = (int) $user['id'];
$schoolId = (int) $user['school_id'];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $notesStmt = $pdo->prepare('SELECT id, title, content, created_at, updated_at
            FROM principal_notes
            WHERE principal_user_id = :principal_user_id AND school_id = :school_id
            ORDER BY updated_at DESC, id DESC');
        $notesStmt->execute([
            'principal_user_id' => $principalUserId,
            'school_id' => $schoolId,
        ]);
        $notes = array_map(static function (array $note): array {
            return [
                'id' => (int) $note['id'],
                'title' => $note['title'],
                'content' => $note['content'],
                'created_at' => $note['created_at'],
                'updated_at' => $note['updated_at'],
            ];
        }, $notesStmt->fetchAll());
        echo json_encode(['success' => true, 'notes' => $notes]);
    } catch (PDOException $exception) {
        error_log('Principal note listing failed with SQLSTATE ' . $exception->getCode() . '.');
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Your notes could not be loaded.']);
    }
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
$noteId = filter_var($_POST['note_id'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
if ($noteId === false) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Choose a valid note.']);
    exit;
}

if ($action === 'save') {
    $title = trim((string) ($_POST['title'] ?? ''));
    $content = trim((string) ($_POST['content'] ?? ''));
    if ($content === '' || mb_strlen($title, 'UTF-8') > 160 || mb_strlen($content, 'UTF-8') > 10000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Enter note text and keep the title under 160 characters and note under 10,000 characters.']);
        exit;
    }

    try {
        if ($noteId === 0) {
            $saveStmt = $pdo->prepare('INSERT INTO principal_notes (principal_user_id, school_id, title, content)
                VALUES (:principal_user_id, :school_id, :title, :content)');
            $saveStmt->execute([
                'principal_user_id' => $principalUserId,
                'school_id' => $schoolId,
                'title' => $title,
                'content' => $content,
            ]);
            echo json_encode(['success' => true, 'message' => 'Note saved.']);
            exit;
        }

        $ownershipStmt = $pdo->prepare('SELECT id FROM principal_notes
            WHERE id = :id AND principal_user_id = :principal_user_id AND school_id = :school_id LIMIT 1');
        $ownershipStmt->execute([
            'id' => $noteId,
            'principal_user_id' => $principalUserId,
            'school_id' => $schoolId,
        ]);
        if (!$ownershipStmt->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Note not found.']);
            exit;
        }

        $saveStmt = $pdo->prepare('UPDATE principal_notes SET title = :title, content = :content
            WHERE id = :id AND principal_user_id = :principal_user_id AND school_id = :school_id');
        $saveStmt->execute([
            'title' => $title,
            'content' => $content,
            'id' => $noteId,
            'principal_user_id' => $principalUserId,
            'school_id' => $schoolId,
        ]);
        echo json_encode(['success' => true, 'message' => 'Note updated.']);
        exit;
    } catch (PDOException $exception) {
        error_log('Principal note save failed with SQLSTATE ' . $exception->getCode() . '.');
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The note could not be saved.']);
        exit;
    }
}

if ($action === 'delete' && $noteId > 0) {
    try {
        $deleteStmt = $pdo->prepare('DELETE FROM principal_notes
            WHERE id = :id AND principal_user_id = :principal_user_id AND school_id = :school_id');
        $deleteStmt->execute([
            'id' => $noteId,
            'principal_user_id' => $principalUserId,
            'school_id' => $schoolId,
        ]);
        if ($deleteStmt->rowCount() !== 1) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Note not found.']);
            exit;
        }
        echo json_encode(['success' => true, 'message' => 'Note deleted.']);
        exit;
    } catch (PDOException $exception) {
        error_log('Principal note deletion failed with SQLSTATE ' . $exception->getCode() . '.');
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The note could not be deleted.']);
        exit;
    }
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Choose a valid notes action.']);
