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
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}
$requestedSchool = trim((string) ($_GET['school'] ?? ''));
if ($requestedSchool === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Select a school profile.']);
    exit;
}

$pdo = ame_db();
$schoolSql = 'SELECT id, code, name, category, postal_address, phone, email, fax_cell_phone,
                     head_teacher_name, head_teacher_phone, head_teacher_email,
                     deputy_head_name, deputy_head_phone, senior_leader_name, senior_leader_phone,
                     latitude, longitude, location_verified
              FROM schools WHERE ';
$schoolParams = [];
if ($user['is_admin']) {
    if (ctype_digit($requestedSchool)) {
        $schoolSql .= 'id = :school_id';
        $schoolParams['school_id'] = (int) $requestedSchool;
    } else {
        $schoolSql .= 'code = :school_code';
        $schoolParams['school_code'] = $requestedSchool;
    }
} else {
    $schoolSql .= 'id = :school_id AND id = :assigned_school_id';
    $schoolParams['school_id'] = (int) $user['school_id'];
    $schoolParams['assigned_school_id'] = (int) $user['school_id'];
}
$schoolStmt = $pdo->prepare($schoolSql . ' LIMIT 1');
$schoolStmt->execute($schoolParams);
$school = $schoolStmt->fetch();
if (!$school) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'School profile is not available in your assigned scope.']);
    exit;
}

$principalStmt = $pdo->prepare("SELECT u.first_name, u.last_name, u.email, sm.phone
    FROM user_assignments ua
    JOIN users u ON u.id = ua.user_id
    JOIN roles r ON r.id = ua.role_id AND r.code = 'PRINCIPAL'
    LEFT JOIN staff_members sm ON sm.user_id = u.id AND sm.school_id = ua.school_id
    WHERE ua.school_id = :school_id AND ua.is_active = 1 AND u.status = 'active'
    ORDER BY u.id LIMIT 1");
$principalStmt->execute(['school_id' => (int) $school['id']]);
$principal = $principalStmt->fetch() ?: null;

$canViewFinance = in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'BURSAR'], true);
$documentScope = ame_document_visibility_scope($user);
$documentSql = 'SELECT d.id, d.category, d.original_filename, d.title, d.media_type, d.verification_status, d.expires_on, d.created_at FROM documents d
    WHERE d.school_id = :school_id' . $documentScope['sql'];
$documentParams = array_merge(['school_id' => (int) $school['id']], $documentScope['params']);
if (!$canViewFinance) $documentSql .= ' AND d.category <> \'Financial\'';
$documentStmt = $pdo->prepare($documentSql . ' ORDER BY created_at DESC');
$documentStmt->execute($documentParams);

echo json_encode([
    'success' => true,
    'school' => [
        'id' => (int) $school['id'],
        'code' => $school['code'],
        'name' => $school['name'],
        'category' => $school['category'],
        'postal_address' => $school['postal_address'],
        'phone' => $school['phone'],
        'email' => $school['email'],
        'fax_cell_phone' => $school['fax_cell_phone'],
        'head_teacher_name' => $school['head_teacher_name'],
        'head_teacher_phone' => $school['head_teacher_phone'],
        'head_teacher_email' => $school['head_teacher_email'],
        'deputy_head_name' => $school['deputy_head_name'],
        'deputy_head_phone' => $school['deputy_head_phone'],
        'senior_leader_name' => $school['senior_leader_name'],
        'senior_leader_phone' => $school['senior_leader_phone'],
        'latitude' => $school['latitude'] === null ? null : (float) $school['latitude'],
        'longitude' => $school['longitude'] === null ? null : (float) $school['longitude'],
        'location_verified' => (bool) $school['location_verified'],
    ],
    'principal' => $principal ? [
        'name' => trim($principal['first_name'] . ' ' . $principal['last_name']),
        'email' => $principal['email'],
        'phone' => $principal['phone'],
    ] : null,
    'documents' => $documentStmt->fetchAll(),
]);
