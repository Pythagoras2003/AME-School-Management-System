<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';

function ame_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

function ame_csrf_token(): string
{
    ame_start_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function ame_verify_csrf(?string $token): bool
{
    ame_start_session();
    return is_string($token) && isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function ame_current_user(): ?array
{
    ame_start_session();
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId < 1) {
        return null;
    }

    $pdo = ame_db();
    $stmt = $pdo->prepare(
        'SELECT u.id, u.email, u.first_name, u.last_name, u.must_change_password, r.code AS role_code, r.name AS role_name, s.id AS school_id, s.code AS school_code, s.name AS school_name
         FROM users u
         JOIN user_assignments ua ON ua.user_id = u.id AND ua.is_active = 1
         JOIN roles r ON r.id = ua.role_id
         LEFT JOIN schools s ON s.id = ua.school_id
         WHERE u.id = :user_id AND u.status = \'active\'
           AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
           AND (ua.active_to IS NULL OR ua.active_to >= CURDATE())
         ORDER BY (r.code = \'SYSTEM_ADMIN\') DESC, ua.id ASC
         LIMIT 1'
    );
    $stmt->execute(['user_id' => $userId]);
    $user = $stmt->fetch();
    if (!$user) {
        $_SESSION = [];
        session_regenerate_id(true);
        return null;
    }

    $user['is_admin'] = $user['role_code'] === 'SYSTEM_ADMIN';
    return $user;
}

function ame_require_user(): array
{
    $user = ame_current_user();
    if (!$user) {
        header('Location: ' . ame_app_url('login.php'));
        exit;
    }
    if (!empty($user['must_change_password']) && basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) !== 'change-password.php') {
        header('Location: ' . ame_app_url('change-password.php'));
        exit;
    }
    return $user;
}

function ame_require_api_user(): array
{
    $user = ame_current_user();
    if (!$user) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Please sign in to continue.']);
        exit;
    }
    if (!empty($user['must_change_password'])) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Change your temporary password before using the system.']);
        exit;
    }
    return $user;
}

function ame_assert_school_scope(array $user, int $schoolId): bool
{
    if ($user['is_admin']) {
        return $schoolId > 0;
    }
    return $schoolId === (int) $user['school_id'];
}

function ame_require_admin_api(): array
{
    $user = ame_require_api_user();
    if (!$user['is_admin']) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'System Administrator access is required.']);
        exit;
    }
    return $user;
}

function ame_school_scope_id(array $user): ?int
{
    return $user['is_admin'] ? null : (int) $user['school_id'];
}
