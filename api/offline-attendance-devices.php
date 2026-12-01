<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();
$isManager = $user['is_admin'] || $user['role_code'] === 'PRINCIPAL';
$teacherStaff = null;
if ($user['role_code'] === 'TEACHER') {
    $staffStmt = $pdo->prepare("SELECT id, school_id FROM staff_members
        WHERE user_id = :user_id AND staff_category = 'teaching' AND status = 'active' LIMIT 1");
    $staffStmt->execute(['user_id' => (int) $user['id']]);
    $teacherStaff = $staffStmt->fetch() ?: null;
}

function ame_attendance_device_response(int $statusCode, array $response): void
{
    http_response_code($statusCode);
    echo json_encode($response);
    exit;
}

function ame_attendance_device_audit(PDO $pdo, array $user, int $schoolId, string $action, string $deviceId): void
{
    $stmt = $pdo->prepare("INSERT INTO audit_events
        (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
        VALUES (:school_id, :actor_id, :action_code, 'managed_attendance_device', :entity_id, 'success', :metadata, NOW())");
    $stmt->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'action_code' => $action,
        'entity_id' => $deviceId,
        'metadata' => json_encode(['device_id' => $deviceId], JSON_THROW_ON_ERROR),
    ]);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') {
    $action = trim((string) ($_GET['action'] ?? ''));
    if ($action !== 'list' || !$isManager) {
        ame_attendance_device_response(403, ['success' => false, 'message' => 'You cannot review managed attendance devices.']);
    }
    $where = '';
    $params = [];
    if (!$user['is_admin']) {
        $where = ' WHERE d.school_id = :school_id';
        $params['school_id'] = (int) $user['school_id'];
    }
    $stmt = $pdo->prepare("SELECT d.device_id, d.school_id, s.code AS school_code, s.name AS school_name,
            d.user_id, CONCAT(u.first_name, ' ', u.last_name) AS requester_name, d.device_label,
            d.status, d.requested_at, d.approved_at, d.last_seen_at
        FROM managed_attendance_devices d
        JOIN schools s ON s.id = d.school_id
        JOIN users u ON u.id = d.user_id" . $where . "
        ORDER BY FIELD(d.status, 'pending', 'approved', 'revoked'), d.requested_at DESC
        LIMIT 500");
    $stmt->execute($params);
    ame_attendance_device_response(200, ['success' => true, 'devices' => $stmt->fetchAll()]);
}

if ($method !== 'POST') {
    ame_attendance_device_response(405, ['success' => false, 'message' => 'Method not allowed.']);
}
if (!ame_verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null))) {
    ame_attendance_device_response(403, ['success' => false, 'message' => 'Request validation failed. Refresh and retry.']);
}

$action = trim((string) ($_POST['action'] ?? ''));
if ($action === 'status') {
    if ($user['role_code'] !== 'TEACHER' || !$teacherStaff) {
        ame_attendance_device_response(403, ['success' => false, 'message' => 'Only an assigned teacher can check this device enrollment.']);
    }
    $deviceId = trim((string) ($_POST['device_id'] ?? ''));
    $deviceToken = trim((string) ($_POST['device_token'] ?? ''));
    if (preg_match('/^[a-f0-9-]{36}$/iD', $deviceId) !== 1
        || preg_match('/^[a-f0-9]{64}$/iD', $deviceToken) !== 1) {
        ame_attendance_device_response(400, ['success' => false, 'message' => 'The device enrollment credential is invalid.']);
    }
    $stmt = $pdo->prepare('SELECT device_id, device_label, status, requested_at, approved_at, device_token_hash
        FROM managed_attendance_devices
        WHERE device_id = :device_id AND school_id = :school_id AND user_id = :user_id LIMIT 1');
    $stmt->execute([
        'device_id' => $deviceId,
        'school_id' => (int) $teacherStaff['school_id'],
        'user_id' => (int) $user['id'],
    ]);
    $device = $stmt->fetch();
    $credentialMatches = $device && hash_equals($device['device_token_hash'], hash('sha256', $deviceToken));
    ame_attendance_device_response(200, [
        'success' => true,
        'status' => $credentialMatches ? $device['status'] : 'not_registered',
        'device' => $credentialMatches
            ? array_intersect_key($device, array_flip(['device_id', 'device_label', 'status', 'requested_at', 'approved_at']))
            : null,
    ]);
}

if ($action === 'request') {
    if ($user['role_code'] !== 'TEACHER' || !$teacherStaff) {
        ame_attendance_device_response(403, ['success' => false, 'message' => 'Only an assigned teacher can request device approval.']);
    }
    $deviceId = trim((string) ($_POST['device_id'] ?? ''));
    $deviceToken = trim((string) ($_POST['device_token'] ?? ''));
    $deviceLabel = trim((string) ($_POST['device_label'] ?? ''));
    if (preg_match('/^[a-f0-9-]{36}$/iD', $deviceId) !== 1
        || preg_match('/^[a-f0-9]{64}$/iD', $deviceToken) !== 1
        || $deviceLabel === '' || mb_strlen($deviceLabel, 'UTF-8') > 120) {
        ame_attendance_device_response(400, ['success' => false, 'message' => 'Provide a valid device and a short identifying label.']);
    }
    $tokenHash = hash('sha256', $deviceToken);
    try {
        $pdo->beginTransaction();
        $existingStmt = $pdo->prepare('SELECT device_token_hash, status FROM managed_attendance_devices
            WHERE device_id = :device_id AND school_id = :school_id AND user_id = :user_id LIMIT 1 FOR UPDATE');
        $existingStmt->execute([
            'device_id' => $deviceId,
            'school_id' => (int) $teacherStaff['school_id'],
            'user_id' => (int) $user['id'],
        ]);
        $existing = $existingStmt->fetch();
        if ($existing) {
            if (!hash_equals($existing['device_token_hash'], $tokenHash)) {
                throw new DomainException('This device identifier is already enrolled with different credentials.');
            }
            if ($existing['status'] === 'revoked') {
                throw new DomainException('This enrollment was revoked. Request a new enrollment from this browser.');
            }
            $update = $pdo->prepare("UPDATE managed_attendance_devices SET device_label = :label
                WHERE device_id = :device_id AND school_id = :school_id AND user_id = :user_id");
            $update->execute([
                'label' => $deviceLabel,
                'device_id' => $deviceId,
                'school_id' => (int) $teacherStaff['school_id'],
                'user_id' => (int) $user['id'],
            ]);
            $status = $existing['status'];
        } else {
            $insert = $pdo->prepare("INSERT INTO managed_attendance_devices
                (device_id, school_id, user_id, device_label, device_token_hash)
                VALUES (:device_id, :school_id, :user_id, :device_label, :token_hash)");
            $insert->execute([
                'device_id' => $deviceId,
                'school_id' => (int) $teacherStaff['school_id'],
                'user_id' => (int) $user['id'],
                'device_label' => $deviceLabel,
                'token_hash' => $tokenHash,
            ]);
            ame_attendance_device_audit($pdo, $user, (int) $teacherStaff['school_id'], 'attendance_device_requested', $deviceId);
            $status = 'pending';
        }
        $pdo->commit();
        ame_attendance_device_response(200, [
            'success' => true,
            'status' => $status,
            'message' => $status === 'approved' ? 'This browser is already approved.' : 'Approval requested. Ask your principal or AME administrator to review it.',
        ]);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($error instanceof DomainException) {
            ame_attendance_device_response(409, ['success' => false, 'message' => $error->getMessage()]);
        }
        error_log('Managed attendance device request failed: ' . $error->getMessage());
        ame_attendance_device_response(500, ['success' => false, 'message' => 'The device approval request could not be saved.']);
    }
}

if (in_array($action, ['approve', 'revoke'], true)) {
    if (!$isManager) {
        ame_attendance_device_response(403, ['success' => false, 'message' => 'Only a principal or AME administrator can manage device approvals.']);
    }
    $deviceId = trim((string) ($_POST['device_id'] ?? ''));
    if (preg_match('/^[a-f0-9-]{36}$/iD', $deviceId) !== 1) {
        ame_attendance_device_response(400, ['success' => false, 'message' => 'Choose a valid device enrollment.']);
    }
    try {
        $pdo->beginTransaction();
        $scope = $user['is_admin'] ? '' : ' AND school_id = :school_id';
        $params = ['device_id' => $deviceId];
        if (!$user['is_admin']) {
            $params['school_id'] = (int) $user['school_id'];
        }
        $deviceStmt = $pdo->prepare('SELECT school_id, status FROM managed_attendance_devices
            WHERE device_id = :device_id' . $scope . ' LIMIT 1 FOR UPDATE');
        $deviceStmt->execute($params);
        $device = $deviceStmt->fetch();
        if (!$device) {
            throw new DomainException('Device enrollment not found in your authorized school scope.');
        }
        if ($action === 'approve') {
            if ($device['status'] !== 'pending') {
                throw new DomainException('Only a pending device enrollment can be approved.');
            }
            $update = $pdo->prepare("UPDATE managed_attendance_devices
                SET status = 'approved', approved_by_user_id = :user_id, approved_at = NOW()
                WHERE device_id = :device_id AND status = 'pending'");
            $update->execute(['user_id' => (int) $user['id'], 'device_id' => $deviceId]);
        } else {
            if ($device['status'] === 'revoked') {
                throw new DomainException('This device enrollment has already been revoked.');
            }
            $update = $pdo->prepare("UPDATE managed_attendance_devices SET status = 'revoked'
                WHERE device_id = :device_id AND status IN ('pending', 'approved')");
            $update->execute(['device_id' => $deviceId]);
        }
        ame_attendance_device_audit(
            $pdo,
            $user,
            (int) $device['school_id'],
            $action === 'approve' ? 'attendance_device_approved' : 'attendance_device_revoked',
            $deviceId
        );
        $pdo->commit();
        ame_attendance_device_response(200, [
            'success' => true,
            'message' => $action === 'approve' ? 'Device approved for offline attendance.' : 'Device approval revoked.',
        ]);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($error instanceof DomainException) {
            ame_attendance_device_response(409, ['success' => false, 'message' => $error->getMessage()]);
        }
        error_log('Managed attendance device review failed: ' . $error->getMessage());
        ame_attendance_device_response(500, ['success' => false, 'message' => 'The device approval could not be updated.']);
    }
}

ame_attendance_device_response(400, ['success' => false, 'message' => 'Unknown device enrollment action.']);
