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

if (!in_array($type, ['finance', 'enrolment', 'receipt_history'], true) || !in_array($format, ['json', 'csv'], true) || !$year) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Invalid report parameters.']);
    exit;
}

if (in_array($type, ['finance', 'receipt_history'], true) && !in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'BURSAR'], true)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Financial access is required.']);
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
    $sql = 'SELECT s.name AS school, s.code AS school_code, ay.name AS academic_year, e.term, st.student_number, st.first_name, st.last_name, e.grade_or_class, e.enrolment_status, e.outcome_status
            FROM enrolments e
            JOIN schools s ON s.id = e.school_id
            JOIN academic_years ay ON ay.id = e.academic_year_id AND ay.school_id = e.school_id
            JOIN students st ON st.id = e.student_id AND st.school_id = e.school_id
            WHERE ay.name = :year' . $schoolClause . $termClause . '
            ORDER BY s.name, e.term, st.last_name, st.first_name';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $filename = 'enrolment_' . $year . '_term_' . ($term > 0 ? $term : 'all') . '.csv';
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
                                 AND JSON_UNQUOTE(JSON_EXTRACT(ae.metadata, '$.description')) = COALESCE(ft.description, '')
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
    if ($type === 'finance') {
        fputcsv($output, ['School', 'School Code', 'Date', 'Type', 'Category', 'Description', 'Amount', 'Currency', 'Reference']);
        foreach ($rows as $row) {
            fputcsv($output, array_values($row));
        }
    } elseif ($type === 'receipt_history') {
        fputcsv($output, ['School', 'School Code', 'Transaction Date', 'Recorded At', 'Receipt Type', 'Description', 'Amount', 'Currency', 'Reference', 'Payment Channel']);
        foreach ($rows as $row) {
            fputcsv($output, array_values($row));
        }
    } else {
        fputcsv($output, ['School', 'School Code', 'Academic Year', 'Term', 'Student Number', 'First Name', 'Last Name', 'Grade/Class', 'Status', 'Outcome']);
        foreach ($rows as $row) {
            fputcsv($output, array_values($row));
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
