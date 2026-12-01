<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

$user = ame_require_api_user();
$pdo = ame_db();
if ($user['role_code'] === 'GUARDIAN') {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Reporting access is not available to this account.']);
    exit;
}
$type = (string) ($_GET['type'] ?? '');
$format = (string) ($_GET['format'] ?? 'json');
$schoolCode = trim((string) ($_GET['school'] ?? 'ALL'));
$year = filter_var($_GET['year'] ?? date('Y'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);

if (!in_array($type, ['finance', 'finance_monthly_summary', 'finance_monthly_transactions', 'enrolment', 'receipt_history', 'school_overview'], true) || !in_array($format, ['json', 'csv'], true) || !$year) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Invalid report parameters.']);
    exit;
}

if (in_array($type, ['finance', 'finance_monthly_summary', 'finance_monthly_transactions', 'receipt_history'], true) && !in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'BURSAR'], true)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Financial access is required.']);
    exit;
}
if ($type === 'school_overview' && !in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL'], true)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'A principal or system administrator account is required for the school overview.']);
    exit;
}

$requestedSchool = null;
if (!$user['is_admin']) {
    $requestedSchool = (int) $user['school_id'];
} elseif ($schoolCode !== '' && $schoolCode !== 'ALL') {
    $schoolStmt = $pdo->prepare('SELECT id FROM schools WHERE code = :code LIMIT 1');
    $schoolStmt->execute(['code' => $schoolCode]);
    $requestedSchool = $schoolStmt->fetchColumn();
    if (!$requestedSchool) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'School not found.']);
        exit;
    }
}
if (!$user['is_admin'] && $schoolCode !== '' && $schoolCode !== 'ALL' && $schoolCode !== $user['school_code']) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'This account cannot access another school.']);
    exit;
}

if (in_array($type, ['finance_monthly_summary', 'finance_monthly_transactions'], true)) {
    if ($format !== 'json') {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Monthly finance views are available as on-screen reports.']);
        exit;
    }

    $term = filter_var($_GET['term'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3]]);
    if ($term === false) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Choose a term from 1 to 3, or 0 for the full year.']);
        exit;
    }

    if ($type === 'finance_monthly_summary') {
        $start = sprintf('%04d-01-01', $year);
        $end = sprintf('%04d-01-01', $year + 1);
        if ($term > 0) {
            $startMonth = (($term - 1) * 4) + 1;
            $start = sprintf('%04d-%02d-01', $year, $startMonth);
            $endMonth = $startMonth + 4;
            $endYear = $year;
            if ($endMonth > 12) {
                $endMonth -= 12;
                $endYear++;
            }
            $end = sprintf('%04d-%02d-01', $endYear, $endMonth);
        }
        $summarySql = 'SELECT MONTH(transaction_date) AS month,
                              SUM(CASE WHEN transaction_type = \'income\' THEN amount ELSE 0 END) AS income,
                              SUM(CASE WHEN transaction_type = \'expenditure\' THEN amount ELSE 0 END) AS expenditure,
                              COUNT(*) AS transaction_count
                       FROM financial_transactions
                       WHERE transaction_date >= :start_date AND transaction_date < :end_date'
            . ($requestedSchool === null ? '' : ' AND school_id = :school_id') . '
                       GROUP BY MONTH(transaction_date)
                       ORDER BY month';
        $summaryParams = ['start_date' => $start, 'end_date' => $end];
        if ($requestedSchool !== null) $summaryParams['school_id'] = (int) $requestedSchool;
        $summaryStmt = $pdo->prepare($summarySql);
        $summaryStmt->execute($summaryParams);
        $monthlyRows = $summaryStmt->fetchAll();
        $totals = ['income' => 0.0, 'expenditure' => 0.0, 'count' => 0];
        foreach ($monthlyRows as $row) {
            $totals['income'] += (float) $row['income'];
            $totals['expenditure'] += (float) $row['expenditure'];
            $totals['count'] += (int) $row['transaction_count'];
        }
        echo json_encode([
            'success' => true,
            'year' => $year,
            'term' => $term,
            'monthly' => $monthlyRows,
            'income' => $totals['income'],
            'expenditure' => $totals['expenditure'],
            'net' => $totals['income'] - $totals['expenditure'],
            'count' => $totals['count'],
        ]);
        exit;
    }

    $month = filter_var($_GET['month'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
    $search = trim((string) ($_GET['search'] ?? ''));
    if ($month === false || $page === false || strlen($search) > 100) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Choose a valid month and page.']);
        exit;
    }
    if ($term > 0 && (int) floor(($month - 1) / 4) + 1 !== $term) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'That month is outside the selected term.']);
        exit;
    }

    $monthStart = sprintf('%04d-%02d-01', $year, $month);
    $monthEnd = date('Y-m-d', strtotime($monthStart . ' +1 month'));
    $where = 'ft.transaction_date >= :start_date AND ft.transaction_date < :end_date';
    $transactionParams = ['start_date' => $monthStart, 'end_date' => $monthEnd];
    if ($requestedSchool !== null) {
        $where .= ' AND ft.school_id = :school_id';
        $transactionParams['school_id'] = (int) $requestedSchool;
    }
    if ($search !== '') {
        $where .= ' AND (ft.category LIKE :search_category OR ft.description LIKE :search_description OR ft.reference_number LIKE :search_reference)';
        $searchPattern = '%' . $search . '%';
        $transactionParams['search_category'] = $searchPattern;
        $transactionParams['search_description'] = $searchPattern;
        $transactionParams['search_reference'] = $searchPattern;
    }
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM financial_transactions ft WHERE ' . $where);
    $countStmt->execute($transactionParams);
    $total = (int) $countStmt->fetchColumn();
    $perPage = 20;
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $pages);
    $transactionSql = 'SELECT s.name AS school, s.code AS school_code, ft.transaction_date,
                               ft.transaction_type, ft.category, ft.description, ft.amount, ft.currency, ft.reference_number
                        FROM financial_transactions ft
                        JOIN schools s ON s.id = ft.school_id
                        WHERE ' . $where . '
                        ORDER BY ft.transaction_date DESC, ft.id DESC
                        LIMIT :limit OFFSET :offset';
    $transactionStmt = $pdo->prepare($transactionSql);
    foreach ($transactionParams as $key => $value) {
        $transactionStmt->bindValue($key, $value);
    }
    $transactionStmt->bindValue('limit', $perPage, PDO::PARAM_INT);
    $transactionStmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
    $transactionStmt->execute();
    echo json_encode([
        'success' => true,
        'year' => $year,
        'month' => $month,
        'term' => $term,
        'rows' => $transactionStmt->fetchAll(),
        'count' => $total,
        'page' => $page,
        'per_page' => $perPage,
        'pages' => $pages,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($type === 'school_overview') {
    $term = filter_var($_GET['term'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
    if ($term === false || $format !== 'json') {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Choose a term from 1 to 3.']);
        exit;
    }
    if ($requestedSchool === null) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Choose one school to generate its overview.']);
        exit;
    }

    $schoolStmt = $pdo->prepare(
        'SELECT s.code, s.name, s.category, s.postal_address, s.phone, s.email, s.fax_cell_phone,
                r.name AS region, c.name AS constituency
         FROM schools s
         LEFT JOIN regions r ON r.id = s.region_id
         LEFT JOIN constituencies c ON c.id = s.constituency_id
         WHERE s.id = :school_id
         LIMIT 1'
    );
    $schoolStmt->execute(['school_id' => (int) $requestedSchool]);
    $school = $schoolStmt->fetch();
    if (!$school) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'School not found.']);
        exit;
    }
    $school['emblem_url'] = ($emblemAsset = ame_school_emblem_asset((string) $school['code'])) !== null
        ? ame_app_url($emblemAsset)
        : null;

    $currentStudentsStmt = $pdo->prepare(
        "SELECT status, COUNT(*) AS total
         FROM students
         WHERE school_id = :school_id
         GROUP BY status"
    );
    $currentStudentsStmt->execute(['school_id' => (int) $requestedSchool]);
    $studentStatuses = [];
    foreach ($currentStudentsStmt->fetchAll() as $row) {
        $studentStatuses[$row['status']] = (int) $row['total'];
    }

    $enrolmentStmt = $pdo->prepare(
        'SELECT e.enrolment_status, e.outcome_status, COUNT(DISTINCT e.student_id) AS total
         FROM enrolments e
         JOIN academic_years ay ON ay.id = e.academic_year_id AND ay.school_id = e.school_id
         WHERE e.school_id = :school_id AND ay.name = :year AND e.term = :term
         GROUP BY e.enrolment_status, e.outcome_status'
    );
    $enrolmentStmt->execute(['school_id' => (int) $requestedSchool, 'year' => (string) $year, 'term' => $term]);
    $enrolmentStatuses = [];
    foreach ($enrolmentStmt->fetchAll() as $row) {
        $status = (string) $row['enrolment_status'];
        $outcome = (string) $row['outcome_status'];
        $enrolmentStatuses[$status] = ($enrolmentStatuses[$status] ?? 0) + (int) $row['total'];
        if ($outcome === 'dropout') {
            $enrolmentStatuses['dropout'] = ($enrolmentStatuses['dropout'] ?? 0) + (int) $row['total'];
        }
    }

    $classStmt = $pdo->prepare(
        'SELECT r.class_name, COALESCE(r.subject, sm.subject, \'\') AS subject,
                CONCAT(sm.first_name, \' \', sm.last_name) AS teacher,
                r.student_count, r.submitted_at
         FROM class_enrolment_reports r
         JOIN academic_years ay ON ay.id = r.academic_year_id AND ay.school_id = r.school_id
         JOIN staff_members sm ON sm.id = r.staff_member_id AND sm.school_id = r.school_id
         WHERE r.school_id = :school_id AND ay.name = :year AND r.term = :term
         ORDER BY r.class_name, subject, teacher'
    );
    $classStmt->execute(['school_id' => (int) $requestedSchool, 'year' => (string) $year, 'term' => $term]);
    $classReports = $classStmt->fetchAll();

    $marksStmt = $pdo->prepare(
        'SELECT COUNT(*) AS mark_count, COUNT(DISTINCT student_id) AS learner_count, AVG(mark) AS average_mark
         FROM teacher_student_marks t
         JOIN academic_years ay ON ay.id = t.academic_year_id AND ay.school_id = t.school_id
         WHERE t.school_id = :school_id AND ay.name = :year AND t.term = :term'
    );
    $marksStmt->execute(['school_id' => (int) $requestedSchool, 'year' => (string) $year, 'term' => $term]);
    $assessment = $marksStmt->fetch() ?: [];

    $attendanceStmt = $pdo->prepare(
        'SELECT a.status, COUNT(*) AS total
         FROM student_attendance a
         JOIN academic_years ay ON ay.id = a.academic_year_id AND ay.school_id = a.school_id
         WHERE a.school_id = :school_id AND ay.name = :year AND a.term = :term
         GROUP BY a.status'
    );
    $attendanceStmt->execute(['school_id' => (int) $requestedSchool, 'year' => (string) $year, 'term' => $term]);
    $attendance = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
    foreach ($attendanceStmt->fetchAll() as $row) {
        $attendance[$row['status']] = (int) $row['total'];
    }

    $staffStmt = $pdo->prepare(
        "SELECT staff_category, COUNT(*) AS total
         FROM staff_members
         WHERE school_id = :school_id AND status = 'active'
         GROUP BY staff_category"
    );
    $staffStmt->execute(['school_id' => (int) $requestedSchool]);
    $staffCounts = [];
    foreach ($staffStmt->fetchAll() as $row) {
        $staffCounts[$row['staff_category']] = (int) $row['total'];
    }
    $qualificationStmt = $pdo->prepare(
        "SELECT qualification, COUNT(*) AS total
         FROM staff_members
         WHERE school_id = :school_id AND staff_category = 'teaching' AND status = 'active'
           AND qualification IS NOT NULL AND TRIM(qualification) <> ''
         GROUP BY qualification
         ORDER BY qualification"
    );
    $qualificationStmt->execute(['school_id' => (int) $requestedSchool]);
    $staffQualifications = $qualificationStmt->fetchAll();

    $facilitiesStmt = $pdo->prepare(
        'SELECT facility_type, condition_status, COUNT(*) AS total
         FROM facilities
         WHERE school_id = :school_id
         GROUP BY facility_type, condition_status
         ORDER BY facility_type, condition_status'
    );
    $facilitiesStmt->execute(['school_id' => (int) $requestedSchool]);
    $facilities = $facilitiesStmt->fetchAll();

    $financeStmt = $pdo->prepare(
        'SELECT transaction_type, category, currency, SUM(amount) AS total, COUNT(*) AS transaction_count
         FROM financial_transactions
         WHERE school_id = :school_id AND transaction_date >= :start_date AND transaction_date < :end_date
         GROUP BY transaction_type, category, currency
         ORDER BY transaction_type, category'
    );
    $financeStmt->execute([
        'school_id' => (int) $requestedSchool,
        'start_date' => sprintf('%04d-01-01', $year),
        'end_date' => sprintf('%04d-01-01', $year + 1),
    ]);
    $financeCategories = $financeStmt->fetchAll();
    $finance = ['income' => 0.0, 'expenditure' => 0.0, 'levy' => 0.0, 'school_fees' => 0.0, 'transactions' => 0];
    foreach ($financeCategories as $row) {
        $amount = (float) $row['total'];
        $finance['transactions'] += (int) $row['transaction_count'];
        if ($row['transaction_type'] === 'income') {
            $finance['income'] += $amount;
            if (strcasecmp((string) $row['category'], 'School Levy') === 0) $finance['levy'] += $amount;
            if (strcasecmp((string) $row['category'], 'School Fees') === 0) $finance['school_fees'] += $amount;
        } else {
            $finance['expenditure'] += $amount;
        }
    }
    $finance['net'] = $finance['income'] - $finance['expenditure'];
    $disciplinaryCasesStmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM disciplinary_cases dc
         JOIN academic_years ay ON ay.id = dc.academic_year_id AND ay.school_id = dc.school_id
         WHERE dc.school_id = :school_id AND ay.name = :year AND dc.term = :term'
    );
    $disciplinaryCasesStmt->execute([
        'school_id' => (int) $requestedSchool,
        'year' => (string) $year,
        'term' => $term,
    ]);
    $disciplinaryCases = (int) $disciplinaryCasesStmt->fetchColumn();
    $attendanceTotal = array_sum($attendance);
    $attendanceRate = $attendanceTotal > 0
        ? round((($attendance['present'] + $attendance['late']) / $attendanceTotal) * 100, 1)
        : null;

    echo json_encode([
        'success' => true,
        'school' => $school,
        'year' => $year,
        'term' => $term,
        'learners' => [
            'active' => $studentStatuses['active'] ?? 0,
            'transferred' => $studentStatuses['transferred'] ?? 0,
            'withdrawn' => $studentStatuses['withdrawn'] ?? 0,
            'graduated' => $studentStatuses['graduated'] ?? 0,
            'enrolled_this_term' => $enrolmentStatuses['enrolled'] ?? 0,
            'transferred_this_term' => $enrolmentStatuses['transferred'] ?? 0,
            'withdrawn_this_term' => $enrolmentStatuses['withdrawn'] ?? 0,
            'dropouts_this_term' => $enrolmentStatuses['dropout'] ?? 0,
            'completed_this_term' => $enrolmentStatuses['completed'] ?? 0,
        ],
        'staff' => $staffCounts,
        'staff_qualifications' => $staffQualifications,
        'class_reports' => $classReports,
        'assessment' => [
            'marks_recorded' => (int) ($assessment['mark_count'] ?? 0),
            'learners_assessed' => (int) ($assessment['learner_count'] ?? 0),
            'average_mark' => $assessment['average_mark'] !== null ? round((float) $assessment['average_mark'], 1) : null,
        ],
        'attendance' => $attendance + ['record_count' => $attendanceTotal, 'rate' => $attendanceRate],
        'disciplinary_cases' => $disciplinaryCases,
        'facilities' => $facilities,
        'finance' => $finance,
        'finance_categories' => $financeCategories,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$schoolClause = $requestedSchool === null ? '' : ' AND s.id = :school_id';
$params = ['year' => $year];
if ($requestedSchool !== null) {
    $params['school_id'] = (int) $requestedSchool;
}

if ($type === 'enrolment') {
    $term = filter_var($_GET['term'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3]]);
    if ($term === false) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Term must be 1, 2, 3, or 0 for all terms.']);
        exit;
    }
    $termClause = $term > 0 ? ' AND e.term = :term' : '';
    if ($term > 0) {
        $params['term'] = $term;
    }
    $grade = trim((string) ($_GET['grade'] ?? ''));
    $gradeClause = $grade !== '' ? ' AND LOWER(TRIM(e.grade_or_class)) = LOWER(:grade)' : '';
    if ($grade !== '') {
        $params['grade'] = $grade;
    }
    $sql = 'SELECT s.name AS school, s.code AS school_code, ay.name AS academic_year, e.term, st.student_number, st.first_name, st.last_name, e.grade_or_class, e.enrolment_status, e.outcome_status
            FROM enrolments e
            JOIN schools s ON s.id = e.school_id
            JOIN academic_years ay ON ay.id = e.academic_year_id AND ay.school_id = e.school_id
            JOIN students st ON st.id = e.student_id AND st.school_id = e.school_id
            WHERE ay.name = :year' . $schoolClause . $termClause . $gradeClause . '
            ORDER BY s.name, e.term, st.last_name, st.first_name';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $gradeSuffix = $grade !== '' ? '_class_' . preg_replace('/[^a-z0-9]+/i', '_', $grade) : '';
    $filename = 'enrolment_' . $year . '_term_' . ($term > 0 ? $term : 'all') . $gradeSuffix . '.csv';
} elseif ($type === 'receipt_history') {
    $params = [];
    if ($requestedSchool !== null) {
        $params['school_id'] = (int) $requestedSchool;
    }
    $sql = "SELECT s.name AS school, s.code AS school_code, ft.transaction_date, ft.created_at AS recorded_at,
                   ft.category AS receipt_type, ft.description, ft.amount, ft.currency, ft.reference_number,
                   (
                       SELECT JSON_UNQUOTE(JSON_EXTRACT(ae.metadata, '$.channel'))
                       FROM audit_events ae
                       WHERE ae.action_code IN ('fee_receipt_recorded', 'levy_recorded')
                         AND ae.entity_type = 'financial_transaction'
                         AND ae.school_id = ft.school_id
                         AND (
                             JSON_UNQUOTE(JSON_EXTRACT(ae.metadata, '$.transaction_id')) = CAST(ft.id AS CHAR)
                             OR (
                                 JSON_EXTRACT(ae.metadata, '$.transaction_id') IS NULL
                                 AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(ae.metadata, '$.reference')), '') = COALESCE(ft.reference_number, '')
                                 AND JSON_UNQUOTE(JSON_EXTRACT(ae.metadata, '$.transaction_date')) = DATE_FORMAT(ft.transaction_date, '%Y-%m-%d')
                                 AND CAST(JSON_UNQUOTE(JSON_EXTRACT(ae.metadata, '$.amount')) AS DECIMAL(14, 2)) = ft.amount
                                 AND (
                                     JSON_UNQUOTE(JSON_EXTRACT(ae.metadata, '$.description')) = COALESCE(ft.description, '')
                                     OR (
                                         ft.description = 'Description not recorded'
                                         AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(ae.metadata, '$.description')), '') = ''
                                     )
                                 )
                             )
                         )
                       ORDER BY ae.id DESC
                       LIMIT 1
                   ) AS payment_channel
            FROM financial_transactions ft
            JOIN schools s ON s.id = ft.school_id
            WHERE ft.transaction_type = 'income'
              AND ft.category IN ('School Levy', 'School Fees')" . ($requestedSchool === null ? '' : ' AND s.id = :school_id') . '
            ORDER BY ft.transaction_date DESC, ft.id DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $levyTotal = 0.0;
    $schoolFeesTotal = 0.0;
    foreach ($rows as $row) {
        if ($row['receipt_type'] === 'School Levy') {
            $levyTotal += (float) $row['amount'];
        } else {
            $schoolFeesTotal += (float) $row['amount'];
        }
    }
    $filename = 'receipt_history.csv';
} else {
    $period = (string) ($_GET['period'] ?? 'year');
    $month = filter_var($_GET['month'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 12]]);
    $term = filter_var($_GET['term'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3]]);
    if (!in_array($period, ['month', 'term', 'year'], true) || $month === false || $term === false || ($period === 'month' && $month < 1) || ($period === 'term' && $term < 1)) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Choose a valid month, term, or year.']);
        exit;
    }

    $start = sprintf('%04d-01-01', $year);
    $end = sprintf('%04d-12-31', $year);
    if ($period === 'month') {
        $start = sprintf('%04d-%02d-01', $year, $month);
        $end = date('Y-m-t', strtotime($start));
    } elseif ($period === 'term') {
        $startMonth = (($term - 1) * 4) + 1;
        $start = sprintf('%04d-%02d-01', $year, $startMonth);
        $endMonth = $startMonth + 3;
        $end = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $endMonth)));
    }

    $params['start_date'] = $start;
    $params['end_date'] = $end;
    $params = ['start_date' => $start, 'end_date' => $end];
    if ($requestedSchool !== null) {
        $params['school_id'] = (int) $requestedSchool;
    }
    $sql = 'SELECT s.name AS school, s.code AS school_code, ft.transaction_date, ft.transaction_type, ft.category, ft.description, ft.amount, ft.currency, ft.reference_number
            FROM financial_transactions ft
            JOIN schools s ON s.id = ft.school_id
            WHERE ft.transaction_date BETWEEN :start_date AND :end_date' . ($requestedSchool === null ? '' : ' AND s.id = :school_id') . '
            ORDER BY ft.transaction_date DESC, s.name, ft.id DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $income = 0.0;
    $expenditure = 0.0;
    $schoolTotals = [];
    foreach ($rows as $row) {
        if ($row['transaction_type'] === 'income') {
            $income += (float) $row['amount'];
        } else {
            $expenditure += (float) $row['amount'];
        }
        $schoolKey = (string) $row['school'];
        if (!isset($schoolTotals[$schoolKey])) {
            $schoolTotals[$schoolKey] = [
                'school' => $row['school'],
                'school_code' => $row['school_code'],
                'income' => 0.0,
                'expenditure' => 0.0,
            ];
        }
        if ($row['transaction_type'] === 'income') {
            $schoolTotals[$schoolKey]['income'] += (float) $row['amount'];
        } else {
            $schoolTotals[$schoolKey]['expenditure'] += (float) $row['amount'];
        }
    }
    $schoolTotals = array_values($schoolTotals);
    usort($schoolTotals, static fn(array $a, array $b): int => strcmp((string) $a['school'], (string) $b['school']));
    $filename = 'finance_' . $period . '_' . $year . '.csv';
}

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $output = fopen('php://output', 'wb');
    fwrite($output, "\xEF\xBB\xBFsep=,\r\n");
    $writeCsvRow = static function (array $fields) use ($output): void {
        fputcsv($output, $fields, ',', '"', '', "\r\n");
    };
    if ($type === 'finance') {
        $writeCsvRow(['School', 'School Code', 'Date', 'Type', 'Category', 'Description', 'Amount', 'Currency', 'Reference']);
        foreach ($rows as $row) {
            $writeCsvRow(array_values($row));
        }
    } elseif ($type === 'receipt_history') {
        $writeCsvRow(['School', 'School Code', 'Transaction Date', 'Recorded At', 'Receipt Type', 'Description', 'Amount', 'Currency', 'Reference', 'Payment Channel']);
        foreach ($rows as $row) {
            $writeCsvRow(array_values($row));
        }
    } else {
        $writeCsvRow(['School', 'School Code', 'Academic Year', 'Term', 'Student Number', 'First Name', 'Last Name', 'Grade/Class', 'Status', 'Outcome']);
        foreach ($rows as $row) {
            $writeCsvRow(array_values($row));
        }
    }
    fclose($output);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
if ($type === 'finance') {
    echo json_encode(['success' => true, 'rows' => $rows, 'school_totals' => $schoolTotals, 'income' => $income, 'expenditure' => $expenditure, 'count' => count($rows)]);
} elseif ($type === 'receipt_history') {
    echo json_encode([
        'success' => true,
        'rows' => $rows,
        'count' => count($rows),
        'levy_total' => $levyTotal,
        'school_fees_total' => $schoolFeesTotal,
    ]);
} else {
    echo json_encode(['success' => true, 'rows' => $rows, 'count' => count($rows)]);
}
