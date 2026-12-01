<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();
$canManageStudents = in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'SECRETARY'], true);
if (!$canManageStudents) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Your position does not have learner-record access.']);
    exit;
}

function ame_student_school_scope(array $user, PDO $pdo, string $requestedCode = ''): ?int
{
    if (!$user['is_admin']) return (int) $user['school_id'];
    if ($requestedCode === '' || $requestedCode === 'ALL') return null;
    $stmt = $pdo->prepare('SELECT id FROM schools WHERE code = :code LIMIT 1');
    $stmt->execute(['code' => $requestedCode]);
    $schoolId = $stmt->fetchColumn();
    return $schoolId ? (int) $schoolId : -1;
}

function ame_student_audit(PDO $pdo, array $user, ?int $schoolId, string $action, array $metadata, string $outcome = 'success'): void
{
    $stmt = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, outcome, metadata, occurred_at) VALUES (:school_id, :actor_id, :action_code, \'student\', :outcome, :metadata, NOW())');
    $stmt->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'action_code' => $action,
        'outcome' => $outcome,
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ]);
}

function ame_normalize_bulk_student_rows(array $rows): array
{
    $normalized = [];
    $diagnostics = [];
    $numberRows = [];
    $nameRows = [];
    $rowNumber = 0;
    foreach ($rows as $row) {
        $rowNumber++;
        $sourceRow = is_array($row) && isset($row['source_row']) && filter_var($row['source_row'], FILTER_VALIDATE_INT)
            ? max(1, (int) $row['source_row'])
            : $rowNumber;
        if (!is_array($row)) {
            $diagnostics[] = ['row' => $sourceRow, 'severity' => 'error', 'message' => 'This row is not a learner record.'];
            continue;
        }

        $number = trim((string) ($row['student_number'] ?? ''));
        $firstName = trim((string) ($row['first_name'] ?? ''));
        $lastName = trim((string) ($row['last_name'] ?? ''));
        $fullName = trim((string) ($row['student_name'] ?? ''));
        if ($firstName === '' && $lastName === '' && $fullName !== '') {
            $parts = preg_split('/\s+/', $fullName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($parts) >= 2) {
                $lastName = (string) array_pop($parts);
                $firstName = implode(' ', $parts);
            }
        }
        if ($firstName === '' || $lastName === '') {
            $diagnostics[] = ['row' => $sourceRow, 'severity' => 'error', 'message' => 'Enter both a first name and a last name.'];
            continue;
        }
        if (mb_strlen($number, 'UTF-8') > 60 || mb_strlen($firstName, 'UTF-8') > 100 || mb_strlen($lastName, 'UTF-8') > 100) {
            $diagnostics[] = ['row' => $sourceRow, 'severity' => 'error', 'message' => 'Student number must be 60 characters or fewer and each name 100 characters or fewer.'];
            continue;
        }
        $grade = trim((string) ($row['grade_or_class'] ?? ''));
        if (mb_strlen($grade, 'UTF-8') > 80) {
            $diagnostics[] = ['row' => $sourceRow, 'severity' => 'error', 'message' => 'Grade/form must be 80 characters or fewer.'];
            continue;
        }
        if ($number === '') {
            $diagnostics[] = ['row' => $sourceRow, 'severity' => 'warning', 'message' => 'A learner number will be generated during import.'];
        }
        if ($grade === '') {
            $diagnostics[] = ['row' => $sourceRow, 'severity' => 'warning', 'message' => 'No grade/form supplied; this learner will be enrolled as Unassigned.'];
        }
        $nameKey = mb_strtolower(trim(preg_replace('/\s+/', ' ', $firstName . ' ' . $lastName) ?? ''), 'UTF-8');
        if ($number !== '') {
            $numberKey = mb_strtolower($number, 'UTF-8');
            if (isset($numberRows[$numberKey])) {
                $diagnostics[] = ['row' => $sourceRow, 'severity' => 'error', 'message' => 'This student number is repeated in the import.'];
                $diagnostics[] = ['row' => $numberRows[$numberKey], 'severity' => 'error', 'message' => 'This student number is repeated in the import.'];
            } else {
                $numberRows[$numberKey] = $sourceRow;
            }
        }
        if (isset($nameRows[$nameKey])) {
            $diagnostics[] = ['row' => $sourceRow, 'severity' => 'warning', 'message' => 'This name appears more than once in the import; check the learner numbers. Records will not be merged automatically.'];
            $diagnostics[] = ['row' => $nameRows[$nameKey], 'severity' => 'warning', 'message' => 'This name appears more than once in the import; check the learner numbers. Records will not be merged automatically.'];
        } else {
            $nameRows[$nameKey] = $sourceRow;
        }
        $normalized[] = [
            'source_row' => $sourceRow,
            'student_number' => $number,
            'generated_student_number' => $number === '',
            'first_name' => $firstName,
            'last_name' => $lastName,
            'grade_or_class' => $grade !== '' ? $grade : 'Unassigned',
            'normalized_name' => $nameKey,
        ];
    }
    if (!$normalized) {
        $diagnostics[] = ['row' => 0, 'severity' => 'error', 'message' => 'No valid learner records were found.'];
    }
    return ['rows' => $normalized, 'diagnostics' => $diagnostics];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $year = filter_var($_GET['year'] ?? date('Y'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
    $term = filter_var($_GET['term'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3]]);
    $schoolId = ame_student_school_scope($user, $pdo, trim((string) ($_GET['school'] ?? '')));
    if (!$year || $term === false || $schoolId === -1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid school, academic year, and term.']);
        exit;
    }
    $params = ['year' => (string) $year];
    $scope = '';
    if ($user['is_admin'] && trim((string) ($_GET['school'] ?? '')) === 'ALL') {
        $scope .= " AND e.school_id IN (SELECT id FROM schools WHERE status = 'active')";
    } elseif ($schoolId !== null) {
        $scope .= ' AND e.school_id = :school_id';
        $params['school_id'] = $schoolId;
    }
    if ($term > 0) {
        $scope .= ' AND e.term = :term';
        $params['term'] = $term;
    }
    $stmt = $pdo->prepare('SELECT st.id, st.student_number, st.first_name, st.last_name, st.status AS student_status, e.id AS enrolment_id, e.grade_or_class, e.term, e.enrolment_status, ay.name AS academic_year, s.id AS school_id, s.code AS school_code, s.name AS school_name
        FROM enrolments e JOIN students st ON st.id = e.student_id AND st.school_id = e.school_id
        JOIN academic_years ay ON ay.id = e.academic_year_id AND ay.school_id = e.school_id
        JOIN schools s ON s.id = e.school_id
        WHERE ay.name = :year' . $scope . ' ORDER BY s.name, e.grade_or_class, st.last_name, st.first_name');
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $counts = [];
    foreach ($rows as $row) {
        if ($row['enrolment_status'] !== 'enrolled' || $row['student_status'] !== 'active') continue;
        $grade = trim((string) ($row['grade_or_class'] ?? 'Unassigned')) ?: 'Unassigned';
        $counts[$grade] = ($counts[$grade] ?? 0) + 1;
    }

    $rosterParams = ['year' => (string) $year];
    $rosterScope = '';
    if ($user['is_admin'] && trim((string) ($_GET['school'] ?? '')) === 'ALL') {
        $rosterScope .= " AND r.school_id IN (SELECT id FROM schools WHERE status = 'active')";
    } elseif ($schoolId !== null) {
        $rosterScope .= ' AND r.school_id = :school_id';
        $rosterParams['school_id'] = $schoolId;
    }
    if ($term > 0) {
        $rosterScope .= ' AND r.term = :term';
        $rosterParams['term'] = $term;
    }
    $rosterStmt = $pdo->prepare("SELECT r.id AS roster_id, r.school_id, COALESCE(r.student_id, matched.student_id) AS student_id, st.student_number, st.first_name, st.last_name,
            st.status AS student_status, r.student_name, r.class_name AS grade_or_class, r.term, ay.name AS academic_year,
            s.code AS school_code, s.name AS school_name
        FROM teacher_class_roster r
        JOIN academic_years ay ON ay.id = r.academic_year_id AND ay.school_id = r.school_id
        JOIN schools s ON s.id = r.school_id
        LEFT JOIN (
            SELECT school_id, LOWER(TRIM(CONCAT(first_name, ' ', last_name))) AS full_name, MIN(id) AS student_id
            FROM students
            GROUP BY school_id, LOWER(TRIM(CONCAT(first_name, ' ', last_name)))
            HAVING COUNT(*) = 1
        ) matched ON r.student_id IS NULL AND matched.school_id = r.school_id
            AND matched.full_name = LOWER(TRIM(r.student_name))
        LEFT JOIN students st ON st.id = COALESCE(r.student_id, matched.student_id) AND st.school_id = r.school_id
        WHERE ay.name = :year" . $rosterScope . "
          AND (COALESCE(r.student_id, matched.student_id) IS NULL OR NOT EXISTS (
              SELECT 1 FROM enrolments e
              WHERE e.school_id = r.school_id AND e.student_id = COALESCE(r.student_id, matched.student_id)
                AND e.academic_year_id = r.academic_year_id AND e.term = r.term
          ))
        ORDER BY r.updated_at DESC, r.class_name, r.student_name");
    $rosterStmt->execute($rosterParams);
    $rosterRows = $rosterStmt->fetchAll();
    $seenRoster = [];
    foreach ($rosterRows as $rosterRow) {
        $studentId = (int) ($rosterRow['student_id'] ?? 0);
        $normalizedName = mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) $rosterRow['student_name']) ?? ''), 'UTF-8');
        $rosterKey = $studentId > 0
            ? $rosterRow['school_id'] . '|' . $studentId . '|' . $rosterRow['term']
            : $rosterRow['school_id'] . '|' . $rosterRow['term'] . '|' . $rosterRow['grade_or_class'] . '|' . $normalizedName;
        if (isset($seenRoster[$rosterKey])) continue;
        $seenRoster[$rosterKey] = true;
        $rosterRow['enrolment_id'] = null;
        $rosterRow['enrolment_status'] = 'teacher_roster';
        $rosterRow['record_source'] = 'teacher_roster';
        $rows[] = $rosterRow;
    }

    $allActiveSchools = $user['is_admin'] && trim((string) ($_GET['school'] ?? '')) === 'ALL';
    $qualityStudentScope = $allActiveSchools
        ? " AND s.school_id IN (SELECT id FROM schools WHERE status = 'active')"
        : ' AND s.school_id = :school_id';
    $qualityParams = $allActiveSchools ? [] : ['school_id' => $schoolId];
    $missingNumberStmt = $pdo->prepare('SELECT s.id AS student_id, s.school_id, s.student_number,
            CONCAT(s.first_name, \' \', s.last_name) AS student_name, s.status AS student_status,
            sc.name AS school_name
        FROM students s JOIN schools sc ON sc.id = s.school_id
        WHERE TRIM(s.student_number) = \'\'' . $qualityStudentScope . '
        ORDER BY sc.name, s.last_name, s.first_name LIMIT 100');
    $missingNumberStmt->execute($qualityParams);
    $missingNumberRows = $missingNumberStmt->fetchAll();
    $missingNumberCountStmt = $pdo->prepare('SELECT COUNT(*) FROM students s WHERE TRIM(s.student_number) = \'\'' . $qualityStudentScope);
    $missingNumberCountStmt->execute($qualityParams);

    $duplicateNameStmt = $pdo->prepare("SELECT s.school_id, sc.name AS school_name,
            MIN(CONCAT(s.first_name, ' ', s.last_name)) AS student_name, COUNT(*) AS matching_learners
        FROM students s JOIN schools sc ON sc.id = s.school_id
        WHERE s.status = 'active' AND TRIM(s.first_name) <> '' AND TRIM(s.last_name) <> ''" . $qualityStudentScope . "
        GROUP BY s.school_id, sc.name, LOWER(TRIM(CONCAT(s.first_name, ' ', s.last_name)))
        HAVING COUNT(*) > 1
        ORDER BY sc.name, student_name LIMIT 100");
    $duplicateNameStmt->execute($qualityParams);
    $duplicateNameCountStmt = $pdo->prepare("SELECT COUNT(*) FROM (
            SELECT s.school_id, LOWER(TRIM(CONCAT(s.first_name, ' ', s.last_name))) AS normalized_name
            FROM students s
            WHERE s.status = 'active' AND TRIM(s.first_name) <> '' AND TRIM(s.last_name) <> ''" . $qualityStudentScope . "
            GROUP BY s.school_id, LOWER(TRIM(CONCAT(s.first_name, ' ', s.last_name)))
            HAVING COUNT(*) > 1
        ) duplicate_name_groups");
    $duplicateNameCountStmt->execute($qualityParams);

    $unlinkedScope = $allActiveSchools
        ? "school_id IN (SELECT id FROM schools WHERE status = 'active')"
        : 'school_id = :school_id';
    $unlinkedCounts = [];
    foreach (['teacher_class_roster', 'teacher_student_marks', 'student_attendance', 'learner_support_notes'] as $table) {
        $unlinkedStmt = $pdo->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE student_id IS NULL AND ' . $unlinkedScope);
        $unlinkedStmt->execute($qualityParams);
        $unlinkedCounts[$table] = (int) $unlinkedStmt->fetchColumn();
    }

    echo json_encode([
        'success' => true,
        'students' => $rows,
        'counts' => $counts,
        'total_active' => array_sum($counts),
        'teacher_roster_count' => count($seenRoster),
        'data_quality' => [
            'missing_number_count' => (int) $missingNumberCountStmt->fetchColumn(),
            'missing_number_records' => $missingNumberRows,
            'possible_duplicate_name_group_count' => (int) $duplicateNameCountStmt->fetchColumn(),
            'possible_duplicate_name_groups' => $duplicateNameStmt->fetchAll(),
            'unlinked_legacy_records' => $unlinkedCounts,
        ],
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}
if (!ame_verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null))) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Request validation failed. Refresh the page and try again.']);
    exit;
}

$action = (string) ($_POST['action'] ?? '');
if ($user['role_code'] === 'SYSTEM_ADMIN' && in_array($action, ['create', 'bulk_import', 'validate_bulk_import'], true)) {
    ame_student_audit($pdo, $user, null, 'student_enrolment_write_denied', [
        'requested_action' => $action,
        'reason' => 'system_admin_cannot_create_learners',
    ], 'denied');
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'System administrators can view learner records but cannot add or import learners for schools.']);
    exit;
}

$year = filter_var($_POST['year'] ?? date('Y'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
$term = filter_var($_POST['term'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
$requestedSchoolId = $user['is_admin'] ? (int) ($_POST['school_id'] ?? 0) : (int) $user['school_id'];
if (!$year || $term === false || $requestedSchoolId < 1 || (!$user['is_admin'] && $requestedSchoolId !== (int) $user['school_id'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Choose a valid school, academic year, and term.']);
    exit;
}
$schoolStmt = $pdo->prepare("SELECT id, name FROM schools WHERE id = :id AND status = 'active' LIMIT 1");
$schoolStmt->execute(['id' => $requestedSchoolId]);
$school = $schoolStmt->fetch();
if (!$school) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'School not found or inactive.']);
    exit;
}

if ($action === 'validate_bulk_import') {
    $rows = json_decode((string) ($_POST['students_json'] ?? ''), true);
    if (!is_array($rows) || count($rows) < 1 || count($rows) > 1000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide between 1 and 1000 learner rows.']);
        exit;
    }
    $normalized = ame_normalize_bulk_student_rows($rows);
    $diagnostics = $normalized['diagnostics'];
    $findNumber = $pdo->prepare('SELECT first_name, last_name, status FROM students WHERE school_id = :school_id AND student_number = :number LIMIT 1');
    $findName = $pdo->prepare('SELECT student_number FROM students
        WHERE school_id = :school_id AND LOWER(TRIM(CONCAT(first_name, \' \', last_name))) = :name LIMIT 2');
    foreach ($normalized['rows'] as $row) {
        if ($row['student_number'] !== '') {
            $findNumber->execute(['school_id' => $requestedSchoolId, 'number' => $row['student_number']]);
            $existing = $findNumber->fetch();
            if ($existing) {
                $existingName = mb_strtolower(trim(preg_replace('/\s+/', ' ', $existing['first_name'] . ' ' . $existing['last_name']) ?? ''), 'UTF-8');
                if ($existingName !== $row['normalized_name']) {
                    $diagnostics[] = ['row' => $row['source_row'], 'severity' => 'error', 'message' => 'This learner number already belongs to a different name in this school. Review the register instead of overwriting identity details.'];
                    continue;
                }
                if ($existing['status'] !== 'active') {
                    $diagnostics[] = ['row' => $row['source_row'], 'severity' => 'error', 'message' => 'This learner number belongs to an inactive record. Use the existing learner record rather than reactivating it through import.'];
                    continue;
                }
                $diagnostics[] = ['row' => $row['source_row'], 'severity' => 'warning', 'message' => 'This number and name already match a learner; the existing learner identity will be preserved and only the enrolment can be updated.'];
                continue;
            }
        }
        $findName->execute(['school_id' => $requestedSchoolId, 'name' => $row['normalized_name']]);
        $nameMatches = $findName->fetchAll();
        if ($nameMatches) {
            $diagnostics[] = ['row' => $row['source_row'], 'severity' => 'warning', 'message' => 'A learner with this name already exists in the school. Check the student number; possible duplicates are never merged automatically.'];
        }
    }
    echo json_encode([
        'success' => true,
        'valid' => !array_filter($diagnostics, static fn(array $item): bool => $item['severity'] === 'error'),
        'diagnostics' => $diagnostics,
        'valid_row_count' => count($normalized['rows']),
    ]);
    exit;
}

if ($action === 'complete_form5') {
    if (!in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL'], true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Only the administrator or principal can complete the Form 5 year-end process.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $updateEnrolments = $pdo->prepare("UPDATE enrolments e JOIN academic_years ay ON ay.id = e.academic_year_id AND ay.school_id = e.school_id JOIN students st ON st.id = e.student_id AND st.school_id = e.school_id SET e.enrolment_status = 'completed' WHERE e.school_id = :school_id AND ay.name = :year AND e.enrolment_status = 'enrolled' AND LOWER(e.grade_or_class) REGEXP 'form[[:space:]]*5'");
        $updateEnrolments->execute(['school_id' => $requestedSchoolId, 'year' => (string) $year]);
        $completed = $updateEnrolments->rowCount();
        $updateStudents = $pdo->prepare("UPDATE students st SET st.status = 'graduated' WHERE st.school_id = :school_id AND st.status = 'active' AND EXISTS (SELECT 1 FROM enrolments e JOIN academic_years ay ON ay.id = e.academic_year_id AND ay.school_id = e.school_id WHERE e.student_id = st.id AND e.school_id = st.school_id AND ay.name = :year AND e.enrolment_status = 'completed' AND LOWER(e.grade_or_class) REGEXP 'form[[:space:]]*5')");
        $updateStudents->execute(['school_id' => $requestedSchoolId, 'year' => (string) $year]);
        ame_student_audit($pdo, $user, $requestedSchoolId, 'form5_year_completed', ['academic_year' => (int) $year, 'completed_enrolments' => $completed]);
        $pdo->commit();
        echo json_encode(['success' => true, 'completed' => $completed, 'school' => $school['name'], 'year' => (int) $year, 'message' => $completed . ' Form 5 enrolment records were completed. Student history remains available.']);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The Form 5 completion could not be saved.']);
    }
    exit;
}

if ($action === 'correct_student_number') {
    if ($user['role_code'] !== 'PRINCIPAL') {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Only the school principal can correct a learner number.']);
        exit;
    }
    $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $number = trim((string) ($_POST['student_number'] ?? ''));
    $reason = trim((string) ($_POST['reason'] ?? ''));
    if (!$studentId || $number === '' || strlen($number) > 60 || strlen($reason) < 5 || strlen($reason) > 500) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide a valid learner, a student number up to 60 characters, and a reason of 5–500 characters.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $studentStmt = $pdo->prepare('SELECT id, student_number FROM students WHERE id = :id AND school_id = :school_id LIMIT 1 FOR UPDATE');
        $studentStmt->execute(['id' => $studentId, 'school_id' => $requestedSchoolId]);
        $student = $studentStmt->fetch();
        if (!$student) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Learner not found in your school scope.']);
            exit;
        }
        if ((string) $student['student_number'] === $number) {
            $pdo->commit();
            echo json_encode(['success' => true, 'message' => 'Student number is unchanged.']);
            exit;
        }
        $duplicateStmt = $pdo->prepare('SELECT id FROM students WHERE school_id = :school_id AND student_number = :number LIMIT 1');
        $duplicateStmt->execute(['school_id' => $requestedSchoolId, 'number' => $number]);
        $duplicateId = (int) $duplicateStmt->fetchColumn();
        if ($duplicateId > 0 && $duplicateId !== (int) $student['id']) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'That student number is already used by another learner in this school.']);
            exit;
        }
        $update = $pdo->prepare('UPDATE students SET student_number = :number WHERE id = :id AND school_id = :school_id');
        $update->execute(['number' => $number, 'id' => $studentId, 'school_id' => $requestedSchoolId]);
        ame_student_audit($pdo, $user, $requestedSchoolId, 'student_number_corrected', [
            'student_id' => (int) $studentId,
            'old_student_number' => (string) $student['student_number'],
            'new_student_number' => $number,
            'reason' => $reason,
        ]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Student number corrected. Learner history remains linked to the same student record.']);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Student number correction failed: ' . $error->getMessage());
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'Student number could not be corrected. Check uniqueness and try again.']);
    }
    exit;
}

if ($action === 'create') {
    $number = trim((string) ($_POST['student_number'] ?? ''));
    $firstName = trim((string) ($_POST['first_name'] ?? ''));
    $lastName = trim((string) ($_POST['last_name'] ?? ''));
    $grade = trim((string) ($_POST['grade_or_class'] ?? ''));
    if ($number === '' || $firstName === '' || $lastName === '' || $grade === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Student number, name, and grade/form are required.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $yearStmt = $pdo->prepare("INSERT INTO academic_years (school_id, name, starts_on, ends_on, status) VALUES (:school_id, :name, :starts_on, :ends_on, 'active') ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
        $yearStmt->execute(['school_id' => $requestedSchoolId, 'name' => (string) $year, 'starts_on' => $year . '-01-01', 'ends_on' => $year . '-12-31']);
        $academicYearId = (int) $pdo->lastInsertId();
        $studentStmt = $pdo->prepare("INSERT INTO students (school_id, student_number, first_name, last_name, status) VALUES (:school_id, :student_number, :first_name, :last_name, 'active')");
        $studentStmt->execute(['school_id' => $requestedSchoolId, 'student_number' => $number, 'first_name' => $firstName, 'last_name' => $lastName]);
        $studentId = (int) $pdo->lastInsertId();
        $enrolmentStmt = $pdo->prepare("INSERT INTO enrolments (school_id, student_id, academic_year_id, term, grade_or_class, enrolment_status) VALUES (:school_id, :student_id, :year_id, :term, :grade, 'enrolled')");
        $enrolmentStmt->execute(['school_id' => $requestedSchoolId, 'student_id' => $studentId, 'year_id' => $academicYearId, 'term' => $term, 'grade' => $grade]);
        ame_student_audit($pdo, $user, $requestedSchoolId, 'student_enrolled', ['student_number' => $number, 'academic_year' => (int) $year, 'term' => $term, 'grade_or_class' => $grade]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Student enrolment saved.']);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'Student could not be enrolled. Check for an existing student number or term enrolment.']);
    }
    exit;
}

if ($action === 'bulk_import') {
    $rows = json_decode((string) ($_POST['students_json'] ?? ''), true);
    if (!is_array($rows) || count($rows) < 1 || count($rows) > 1000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide between 1 and 1000 learner rows.']);
        exit;
    }

    $normalization = ame_normalize_bulk_student_rows($rows);
    $normalized = $normalization['rows'];
    $errors = array_values(array_filter($normalization['diagnostics'], static fn(array $item): bool => $item['severity'] === 'error'));
    if ($errors) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Import has row errors. ' . $errors[0]['message'], 'diagnostics' => $errors]);
        exit;
    }

    $findNumber = $pdo->prepare('SELECT id, first_name, last_name, status FROM students WHERE school_id = :school_id AND student_number = :number LIMIT 1');
    foreach ($normalized as $row) {
        if ($row['student_number'] !== '') {
            $findNumber->execute(['school_id' => $requestedSchoolId, 'number' => $row['student_number']]);
            $existing = $findNumber->fetch();
            if ($existing) {
                $existingName = mb_strtolower(trim(preg_replace('/\s+/', ' ', $existing['first_name'] . ' ' . $existing['last_name']) ?? ''), 'UTF-8');
                if ($existingName !== $row['normalized_name'] || $existing['status'] !== 'active') {
                    http_response_code(409);
                    echo json_encode(['success' => false, 'message' => 'Row ' . $row['source_row'] . ': this number does not match an active learner with the same name. Review the register instead of overwriting identity details.']);
                    exit;
                }
                continue;
            }
        }
    }
    $reservedNumbers = [];
    foreach ($normalized as $row) {
        if ($row['student_number'] !== '') $reservedNumbers[mb_strtolower($row['student_number'], 'UTF-8')] = true;
    }

    try {
        $pdo->beginTransaction();
        $yearStmt = $pdo->prepare("INSERT INTO academic_years (school_id, name, starts_on, ends_on, status) VALUES (:school_id, :name, :starts_on, :ends_on, 'active') ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
        $yearStmt->execute(['school_id' => $requestedSchoolId, 'name' => (string) $year, 'starts_on' => $year . '-01-01', 'ends_on' => $year . '-12-31']);
        $yearId = (int) $pdo->lastInsertId();

        $created = 0;
        $matched = 0;
        $generatedSequence = 1;
        $usedNumbers = [];
        $find = $pdo->prepare('SELECT id, first_name, last_name, status FROM students WHERE school_id = :school_id AND student_number = :number LIMIT 1');
        foreach ($normalized as $row) {
            if ($row['generated_student_number']) {
                do {
                    $number = 'STU-' . $year . '-' . str_pad((string) $generatedSequence++, 4, '0', STR_PAD_LEFT);
                    $numberKey = mb_strtolower($number, 'UTF-8');
                    $numberExists = isset($reservedNumbers[$numberKey]) || isset($usedNumbers[$numberKey]);
                    if (!$numberExists) {
                        $find->execute(['school_id' => $requestedSchoolId, 'number' => $number]);
                        $numberExists = (bool) $find->fetchColumn();
                    }
                } while ($numberExists);
                $row['student_number'] = $number;
            }
            $numberKey = mb_strtolower($row['student_number'], 'UTF-8');
            if (isset($usedNumbers[$numberKey])) {
                throw new DomainException('The import contains a duplicate student number. Correct the file and retry.');
            }
            $usedNumbers[$numberKey] = true;
            $find->execute(['school_id' => $requestedSchoolId, 'number' => $row['student_number']]);
            $existing = $find->fetch();
            if ($existing) {
                if ($row['generated_student_number']) {
                    throw new DomainException('A generated student number was claimed by another record. Retry the import.');
                }
                $existingName = mb_strtolower(trim(preg_replace('/\s+/', ' ', $existing['first_name'] . ' ' . $existing['last_name']) ?? ''), 'UTF-8');
                if ($existingName !== $row['normalized_name'] || $existing['status'] !== 'active') {
                    throw new DomainException('Row ' . $row['source_row'] . ': this number does not match an active learner with the same name. Review the register instead of overwriting identity details.');
                }
                $studentId = (int) $existing['id'];
                $matched++;
            } else {
                $insert = $pdo->prepare("INSERT INTO students (school_id, student_number, first_name, last_name, status) VALUES (:school_id, :number, :first_name, :last_name, 'active')");
                $insert->execute(['school_id' => $requestedSchoolId, 'number' => $row['student_number'], 'first_name' => $row['first_name'], 'last_name' => $row['last_name']]);
                $studentId = (int) $pdo->lastInsertId();
                $created++;
            }
            $enrol = $pdo->prepare("INSERT INTO enrolments (school_id, student_id, academic_year_id, term, grade_or_class, enrolment_status) VALUES (:school_id, :student_id, :year_id, :term, :grade, 'enrolled') ON DUPLICATE KEY UPDATE grade_or_class = VALUES(grade_or_class)");
            $enrol->execute(['school_id' => $requestedSchoolId, 'student_id' => $studentId, 'year_id' => $yearId, 'term' => $term, 'grade' => $row['grade_or_class']]);
        }
        ame_student_audit($pdo, $user, $requestedSchoolId, 'bulk_student_import', ['academic_year' => (int) $year, 'term' => $term, 'created' => $created, 'matched_existing' => $matched]);
        $pdo->commit();
        echo json_encode(['success' => true, 'created' => $created, 'matched' => $matched, 'message' => $created . ' new learners created and ' . $matched . ' existing learner records matched. Existing learner identities and non-current enrolment statuses were preserved.']);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($error instanceof DomainException || $error instanceof InvalidArgumentException) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => $error->getMessage()]);
            exit;
        }
        if ($error instanceof PDOException && isset($error->errorInfo[0]) && $error->errorInfo[0] === '23000') {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'A learner number or enrolment was claimed by another import. Retry after reviewing the school register.']);
            exit;
        }
        error_log('Bulk learner import failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Bulk learner import could not be completed.']);
    }
    exit;
}

if ($action === 'update_grade') {
    if ($user['is_admin']) {
        ame_student_audit($pdo, $user, null, 'student_enrolment_write_denied', [
            'requested_action' => 'update_grade',
            'reason' => 'system_admin_cannot_update_class_level',
        ], 'denied');
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'System administrators can view student class/level but cannot change it.']);
        exit;
    }
    $enrolmentId = filter_var($_POST['enrolment_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $grade = trim((string) ($_POST['grade_or_class'] ?? ''));
    if (!$enrolmentId || $grade === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Select an enrolment and provide a grade/form.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare('UPDATE enrolments SET grade_or_class = :grade WHERE id = :id AND school_id = :school_id AND enrolment_status = \'enrolled\'');
        $update->execute(['grade' => $grade, 'id' => $enrolmentId, 'school_id' => $requestedSchoolId]);
        if (!$update->rowCount()) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Active enrolment not found in your school scope.']);
            exit;
        }
        ame_student_audit($pdo, $user, $requestedSchoolId, 'student_grade_updated', ['enrolment_id' => (int) $enrolmentId, 'grade_or_class' => $grade]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Grade/form update could not be saved.']);
        exit;
    }
    echo json_encode(['success' => true, 'message' => 'Student grade/form updated.']);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Unknown learner action.']);
