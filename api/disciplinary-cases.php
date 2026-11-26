<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('Pragma: no-cache');

$user = ame_require_api_user();
$pdo = ame_db();
$role = (string) $user['role_code'];
if (!in_array($role, ['SYSTEM_ADMIN', 'PRINCIPAL', 'TEACHER'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Disciplinary records are not available to this position.']);
    exit;
}

$teacherStaff = null;
if ($role === 'TEACHER') {
    $staffStmt = $pdo->prepare("SELECT id, school_id FROM staff_members
        WHERE user_id = :user_id AND staff_category = 'teaching' AND status = 'active' LIMIT 1");
    $staffStmt->execute(['user_id' => (int) $user['id']]);
    $teacherStaff = $staffStmt->fetch();
    if (!$teacherStaff) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'No active teacher record is linked to this account. Contact your principal.']);
        exit;
    }
}

function ame_disciplinary_audit(PDO $pdo, array $user, int $schoolId, string $action, int $caseId, array $metadata = []): void
{
    $stmt = $pdo->prepare("INSERT INTO audit_events
        (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
        VALUES (:school_id, :actor_id, :action_code, 'disciplinary_case', :entity_id, 'success', :metadata, NOW())");
    $stmt->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'action_code' => $action,
        'entity_id' => (string) $caseId,
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ]);
}

function ame_disciplinary_school_scope(PDO $pdo, array $user, ?array $teacherStaff, string $schoolCode): ?int
{
    if ($teacherStaff) return (int) $teacherStaff['school_id'];
    if ($user['role_code'] === 'PRINCIPAL') return (int) $user['school_id'];
    if ($schoolCode === '' || $schoolCode === 'ALL') return null;
    $stmt = $pdo->prepare("SELECT id FROM schools WHERE code = :code AND status = 'active' LIMIT 1");
    $stmt->execute(['code' => $schoolCode]);
    $schoolId = $stmt->fetchColumn();
    return $schoolId ? (int) $schoolId : -1;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $year = filter_var($_GET['year'] ?? date('Y'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
    $term = filter_var($_GET['term'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3]]);
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
    $schoolId = ame_disciplinary_school_scope($pdo, $user, $teacherStaff, trim((string) ($_GET['school'] ?? 'ALL')));
    if (!$year || $term === false || $page === false || $schoolId === -1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid school, academic year, and term.']);
        exit;
    }

    $where = 'ay.name = :year';
    $params = ['year' => (string) $year];
    if ($schoolId !== null) {
        $where .= ' AND d.school_id = :school_id';
        $params['school_id'] = $schoolId;
    } else {
        $where .= " AND sc.status = 'active'";
    }
    if ($term > 0) {
        $where .= ' AND d.term = :term';
        $params['term'] = $term;
    }
    if ($role === 'TEACHER') {
        $where .= ' AND d.reporting_staff_member_id = :staff_id';
        $params['staff_id'] = (int) $teacherStaff['id'];
    }

    $summaryStmt = $pdo->prepare("SELECT d.status, COUNT(*) AS total
        FROM disciplinary_cases d
        JOIN academic_years ay ON ay.id = d.academic_year_id AND ay.school_id = d.school_id
        JOIN schools sc ON sc.id = d.school_id
        WHERE {$where}
        GROUP BY d.status");
    $summaryStmt->execute($params);
    $summary = ['reported' => 0, 'under_review' => 0, 'resolved' => 0, 'total' => 0];
    foreach ($summaryStmt->fetchAll() as $row) {
        $summary[$row['status']] = (int) $row['total'];
        $summary['total'] += (int) $row['total'];
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*)
        FROM disciplinary_cases d
        JOIN academic_years ay ON ay.id = d.academic_year_id AND ay.school_id = d.school_id
        JOIN schools sc ON sc.id = d.school_id
        WHERE {$where}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();
    $perPage = 20;
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $pages);
    $casesStmt = $pdo->prepare("SELECT d.id, d.school_id, sc.name AS school_name, d.student_id,
            st.student_number, CONCAT(st.first_name, ' ', st.last_name) AS student_name,
            d.academic_year_id, ay.name AS academic_year, d.term, d.class_name, d.incident_date,
            d.incident_type, d.description, d.action_taken, d.status, d.created_at,
            CONCAT(reporter.first_name, ' ', reporter.last_name) AS teacher_name
        FROM disciplinary_cases d
        JOIN students st ON st.id = d.student_id AND st.school_id = d.school_id
        JOIN schools sc ON sc.id = d.school_id
        JOIN academic_years ay ON ay.id = d.academic_year_id AND ay.school_id = d.school_id
        JOIN staff_members sm ON sm.id = d.reporting_staff_member_id AND sm.school_id = d.school_id
        JOIN users reporter ON reporter.id = d.reported_by_user_id
        WHERE {$where}
        ORDER BY d.incident_date DESC, d.id DESC
        LIMIT :limit OFFSET :offset");
    foreach ($params as $key => $value) $casesStmt->bindValue($key, $value);
    $casesStmt->bindValue('limit', $perPage, PDO::PARAM_INT);
    $casesStmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
    $casesStmt->execute();

    $students = [];
    if ($role === 'TEACHER') {
        $yearStmt = $pdo->prepare('SELECT id FROM academic_years WHERE school_id = :school_id AND name = :year LIMIT 1');
        $yearStmt->execute(['school_id' => (int) $teacherStaff['school_id'], 'year' => (string) $year]);
        $academicYearId = (int) $yearStmt->fetchColumn();
        if ($academicYearId > 0) {
            $studentTerm = $term > 0 ? ' AND r.term = :term' : '';
            $studentParams = [
                'staff_id' => (int) $teacherStaff['id'],
                'school_id' => (int) $teacherStaff['school_id'],
                'year_id' => $academicYearId,
            ];
            if ($term > 0) $studentParams['term'] = $term;
            $studentStmt = $pdo->prepare("SELECT DISTINCT st.id AS student_id, st.student_number,
                    st.first_name, st.last_name, r.class_name
                FROM teacher_class_roster r
                JOIN students st ON st.id = r.student_id AND st.school_id = r.school_id
                WHERE r.staff_member_id = :staff_id AND r.school_id = :school_id
                  AND r.academic_year_id = :year_id{$studentTerm} AND st.status = 'active'
                ORDER BY st.last_name, st.first_name, r.class_name");
            $studentStmt->execute($studentParams);
            $students = $studentStmt->fetchAll();
        }
    }

    echo json_encode([
        'success' => true,
        'rows' => $casesStmt->fetchAll(),
        'students' => $students,
        'summary' => $summary,
        'count' => $total,
        'page' => $page,
        'per_page' => $perPage,
        'pages' => $pages,
    ], JSON_UNESCAPED_UNICODE);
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
try {
    $pdo->beginTransaction();
    if ($action === 'create_case') {
        if ($role !== 'TEACHER') throw new DomainException('Only teachers can submit a disciplinary report.');
        $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $year = filter_var($_POST['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
        $term = filter_var($_POST['term'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
        $className = trim((string) ($_POST['class_name'] ?? ''));
        $incidentDate = trim((string) ($_POST['incident_date'] ?? ''));
        $incidentType = trim((string) ($_POST['incident_type'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $actionTaken = trim((string) ($_POST['action_taken'] ?? ''));
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $incidentDate);
        $validIncidentTypes = ['bullying', 'fighting', 'disruption', 'property_damage', 'substance_use', 'attendance', 'other'];
        if (!$studentId || !$year || !$term || $className === '' || $incidentDate === '' || !$parsedDate
            || $parsedDate->format('Y-m-d') !== $incidentDate || $incidentDate > date('Y-m-d')
            || !in_array($incidentType, $validIncidentTypes, true)
            || $description === '' || mb_strlen($description, 'UTF-8') > 2000
            || mb_strlen($className, 'UTF-8') > 80 || mb_strlen($actionTaken, 'UTF-8') > 1000) {
            throw new DomainException('Enter the student, class, incident date, type, and a factual description within the stated limits.');
        }
        $incidentTerm = (int) floor(((int) $parsedDate->format('n') - 1) / 4) + 1;
        if ((int) $parsedDate->format('Y') !== $year || $incidentTerm !== $term) {
            throw new DomainException('The incident date must fall within the selected academic year and term.');
        }
        $schoolId = (int) $teacherStaff['school_id'];
        $yearStmt = $pdo->prepare('SELECT id FROM academic_years WHERE school_id = :school_id AND name = :year LIMIT 1');
        $yearStmt->execute(['school_id' => $schoolId, 'year' => (string) $year]);
        $academicYearId = (int) $yearStmt->fetchColumn();
        if (!$academicYearId) throw new DomainException('This academic year is not set up for your school.');
        $rosterStmt = $pdo->prepare("SELECT 1 FROM teacher_class_roster r
            JOIN students st ON st.id = r.student_id AND st.school_id = r.school_id
            WHERE r.staff_member_id = :staff_id AND r.school_id = :school_id
              AND r.academic_year_id = :year_id AND r.term = :term
              AND r.student_id = :student_id AND r.class_name = :class_name
              AND st.status = 'active' LIMIT 1");
        $rosterStmt->execute([
            'staff_id' => (int) $teacherStaff['id'],
            'school_id' => $schoolId,
            'year_id' => $academicYearId,
            'term' => $term,
            'student_id' => (int) $studentId,
            'class_name' => $className,
        ]);
        if (!$rosterStmt->fetchColumn()) throw new DomainException('Select a learner in one of your saved classes for this year and term.');

        $insert = $pdo->prepare("INSERT INTO disciplinary_cases
            (school_id, student_id, reporting_staff_member_id, reported_by_user_id, academic_year_id,
             term, class_name, incident_date, incident_type, description, action_taken)
            VALUES (:school_id, :student_id, :staff_id, :user_id, :year_id,
                    :term, :class_name, :incident_date, :incident_type, :description, :action_taken)");
        $insert->execute([
            'school_id' => $schoolId,
            'student_id' => (int) $studentId,
            'staff_id' => (int) $teacherStaff['id'],
            'user_id' => (int) $user['id'],
            'year_id' => $academicYearId,
            'term' => $term,
            'class_name' => $className,
            'incident_date' => $incidentDate,
            'incident_type' => $incidentType,
            'description' => $description,
            'action_taken' => $actionTaken !== '' ? $actionTaken : null,
        ]);
        $caseId = (int) $pdo->lastInsertId();
        $guardianCountStmt = $pdo->prepare("SELECT COUNT(DISTINCT l.guardian_user_id)
            FROM guardian_student_links l
            WHERE l.student_id = :student_id AND l.school_id = :school_id AND l.status = 'active'
              AND EXISTS (SELECT 1 FROM user_assignments ua JOIN roles guardian_role ON guardian_role.id = ua.role_id
                  WHERE ua.user_id = l.guardian_user_id AND ua.school_id = l.school_id AND ua.is_active = 1
                    AND guardian_role.code = 'GUARDIAN' AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
                    AND (ua.active_to IS NULL OR ua.active_to >= CURDATE()))");
        $guardianCountStmt->execute(['student_id' => (int) $studentId, 'school_id' => $schoolId]);
        $guardianCount = (int) $guardianCountStmt->fetchColumn();
        ame_disciplinary_audit($pdo, $user, $schoolId, 'disciplinary_case_reported', $caseId, [
            'student_id' => (int) $studentId,
            'incident_type' => $incidentType,
            'term' => $term,
            'year' => $year,
        ]);
        $message = $guardianCount > 0
            ? 'Disciplinary report sent to the principal and linked parent/guardian portal.'
            : 'Report sent to the principal. No active parent/guardian portal link was found for this learner; ask the school office to set up guardian access.';
    } elseif ($action === 'update_status') {
        if (!in_array($role, ['SYSTEM_ADMIN', 'PRINCIPAL'], true)) {
            throw new DomainException('Only a principal or system administrator can update a case status.');
        }
        $caseId = filter_var($_POST['case_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $status = trim((string) ($_POST['status'] ?? ''));
        if (!$caseId || !in_array($status, ['under_review', 'resolved'], true)) {
            throw new DomainException('Choose a valid case and status.');
        }
        $caseParams = ['case_id' => (int) $caseId];
        $scope = '';
        if ($role === 'PRINCIPAL') {
            $scope = ' AND school_id = :school_id';
            $caseParams['school_id'] = (int) $user['school_id'];
        }
        $check = $pdo->prepare("SELECT id, school_id FROM disciplinary_cases WHERE id = :case_id{$scope} LIMIT 1");
        $check->execute($caseParams);
        $case = $check->fetch();
        if (!$case) throw new DomainException('The disciplinary case was not found in your authorized school scope.');
        $update = $pdo->prepare('UPDATE disciplinary_cases SET status = :status, reviewed_by_user_id = :reviewer_id, reviewed_at = NOW() WHERE id = :case_id AND school_id = :school_id');
        $update->execute([
            'status' => $status,
            'reviewer_id' => (int) $user['id'],
            'case_id' => (int) $caseId,
            'school_id' => (int) $case['school_id'],
        ]);
        ame_disciplinary_audit($pdo, $user, (int) $case['school_id'], 'disciplinary_case_status_updated', (int) $caseId, ['status' => $status]);
        $message = 'Disciplinary case status updated.';
    } else {
        throw new DomainException('Choose a supported disciplinary case action.');
    }

    $pdo->commit();
    echo json_encode(['success' => true, 'message' => $message] + (isset($guardianCount) ? ['guardian_count' => $guardianCount] : []));
} catch (DomainException $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Disciplinary case action failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'The disciplinary case could not be saved. Please retry or contact your school administrator.']);
}
