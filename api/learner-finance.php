<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$user = ame_require_api_user();
$pdo = ame_db();
$canView = in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'BURSAR'], true);
$canRecord = in_array($user['role_code'], ['PRINCIPAL', 'BURSAR'], true);
if (!$canView) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Learner finance is not available to this position.']);
    exit;
}

function ame_learner_finance_audit(PDO $pdo, array $user, int $schoolId, string $action, string $entityType, string $entityId, array $metadata): void
{
    $stmt = $pdo->prepare("INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
        VALUES (:school_id, :actor_id, :action_code, :entity_type, :entity_id, 'success', :metadata, NOW())");
    $stmt->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'action_code' => $action,
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ]);
}

function ame_learner_finance_school(PDO $pdo, int $schoolId): ?array
{
    $stmt = $pdo->prepare("SELECT id, code, name FROM schools WHERE id = :id AND status = 'active' LIMIT 1");
    $stmt->execute(['id' => $schoolId]);
    $school = $stmt->fetch();
    return $school ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $year = filter_var($_GET['year'] ?? date('Y'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
    if (!$year) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid academic year.']);
        exit;
    }

    $schoolId = null;
    if (!$user['is_admin']) {
        $schoolId = (int) $user['school_id'];
    } elseif (isset($_GET['school_id']) && $_GET['school_id'] !== '' && $_GET['school_id'] !== 'ALL') {
        $schoolId = filter_var($_GET['school_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$schoolId || !ame_learner_finance_school($pdo, (int) $schoolId)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'School not found.']);
            exit;
        }
    }

    $where = ' WHERE ay.name = :year';
    $params = ['year' => (string) $year];
    if ($schoolId !== null) {
        $where .= ' AND sc.school_id = :school_id';
        $params['school_id'] = $schoolId;
    }
    $schedulesStmt = $pdo->prepare("SELECT sc.id, sc.school_id, s.code AS school_code, s.name AS school_name,
            ay.name AS academic_year, sc.charge_type, sc.name, sc.amount, sc.approval_reference,
            sc.status, sc.created_at, sc.approved_at, COUNT(DISTINCT lc.id) AS learner_count
        FROM school_charge_schedules sc
        JOIN schools s ON s.id = sc.school_id
        JOIN academic_years ay ON ay.id = sc.academic_year_id AND ay.school_id = sc.school_id
        LEFT JOIN learner_charges lc ON lc.schedule_id = sc.id AND lc.school_id = sc.school_id" . $where . "
        GROUP BY sc.id, sc.school_id, s.code, s.name, ay.name, sc.charge_type, sc.name, sc.amount,
                 sc.approval_reference, sc.status, sc.created_at, sc.approved_at
        ORDER BY s.name, sc.created_at DESC");
    $schedulesStmt->execute($params);

    $chargeWhere = ' WHERE ay.name = :year';
    if ($schoolId !== null) {
        $chargeWhere .= ' AND lc.school_id = :school_id';
    }
    $chargesStmt = $pdo->prepare("SELECT lc.id AS charge_id, lc.school_id, s.code AS school_code, s.name AS school_name,
            st.id AS student_id, st.student_number, CONCAT(st.first_name, ' ', st.last_name) AS student_name,
            sc.id AS schedule_id, sc.charge_type, sc.status AS schedule_status,
            sc.name AS charge_name, sc.amount AS scheduled_amount,
            lc.amount_due, COALESCE(SUM(lcp.amount), 0) AS amount_paid,
            GREATEST(lc.amount_due - COALESCE(SUM(lcp.amount), 0), 0) AS balance,
            CASE WHEN COALESCE(SUM(lcp.amount), 0) >= lc.amount_due THEN 'paid'
                 WHEN COALESCE(SUM(lcp.amount), 0) > 0 THEN 'partially_paid' ELSE 'unpaid' END AS payment_status
        FROM learner_charges lc
        JOIN schools s ON s.id = lc.school_id
        JOIN students st ON st.id = lc.student_id AND st.school_id = lc.school_id
        JOIN school_charge_schedules sc ON sc.id = lc.schedule_id AND sc.school_id = lc.school_id
        JOIN academic_years ay ON ay.id = sc.academic_year_id AND ay.school_id = sc.school_id
        LEFT JOIN learner_charge_payments lcp ON lcp.learner_charge_id = lc.id AND lcp.school_id = lc.school_id
        " . $chargeWhere . " AND sc.status IN ('approved', 'closed')
        GROUP BY lc.id, lc.school_id, s.code, s.name, st.id, st.student_number, st.first_name, st.last_name,
                 sc.id, sc.charge_type, sc.status, sc.name, sc.amount, lc.amount_due
        ORDER BY s.name, st.last_name, st.first_name, sc.name
        LIMIT 5000");
    $chargesStmt->execute($params);
    $paymentWhere = ' WHERE ay.name = :year';
    if ($schoolId !== null) {
        $paymentWhere .= ' AND lc.school_id = :school_id';
    }
    $paymentsStmt = $pdo->prepare("SELECT lcp.learner_charge_id, lcp.amount, lcp.payment_channel,
            lcp.created_at, ft.id AS transaction_id, ft.transaction_date, ft.reference_number
        FROM learner_charge_payments lcp
        JOIN learner_charges lc ON lc.id = lcp.learner_charge_id AND lc.school_id = lcp.school_id
        JOIN school_charge_schedules sc ON sc.id = lc.schedule_id AND sc.school_id = lc.school_id
        JOIN academic_years ay ON ay.id = sc.academic_year_id AND ay.school_id = sc.school_id
        JOIN financial_transactions ft ON ft.id = lcp.financial_transaction_id
        " . $paymentWhere . "
        ORDER BY lcp.created_at DESC
        LIMIT 5000");
    $paymentsStmt->execute($params);
    $paymentsByCharge = [];
    foreach ($paymentsStmt->fetchAll() as $payment) {
        $paymentsByCharge[(int) $payment['learner_charge_id']][] = $payment;
    }
    $charges = $chargesStmt->fetchAll();
    foreach ($charges as &$charge) {
        $charge['payments'] = $paymentsByCharge[(int) $charge['charge_id']] ?? [];
    }
    unset($charge);
    echo json_encode([
        'success' => true,
        'schedules' => $schedulesStmt->fetchAll(),
        'charges' => $charges,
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
    echo json_encode(['success' => false, 'message' => 'Request validation failed. Refresh and retry.']);
    exit;
}

$action = trim((string) ($_POST['action'] ?? ''));
if ($action === 'create_schedule' || $action === 'approve_schedule' || $action === 'close_schedule') {
    if (!$user['is_admin']) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'AME administrator approval is required to manage charge schedules.']);
        exit;
    }
    if ($action === 'create_schedule') {
        $schoolId = filter_var($_POST['school_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $year = filter_var($_POST['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
        $chargeType = trim((string) ($_POST['charge_type'] ?? ''));
        $name = trim((string) ($_POST['name'] ?? ''));
        $amountRaw = trim((string) ($_POST['amount'] ?? ''));
        $approvalReference = trim((string) ($_POST['approval_reference'] ?? ''));
        $amount = filter_var($amountRaw, FILTER_VALIDATE_FLOAT);
        if (!$schoolId || !$year || !in_array($chargeType, ['approved_non_tuition', 'construction_contribution'], true)
            || $name === '' || mb_strlen($name, 'UTF-8') > 160
            || $approvalReference === '' || mb_strlen($approvalReference, 'UTF-8') > 160
            || $amount === false || preg_match('/^\d+(?:\.\d{1,2})?$/D', $amountRaw) !== 1 || $amount <= 0 || $amount > 999999999999.99) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Provide a school, year, approved charge type, name, positive amount, and AME approval reference.']);
            exit;
        }
        $school = ame_learner_finance_school($pdo, (int) $schoolId);
        $allowedSchool = $school && (
            ($chargeType === 'approved_non_tuition' && in_array($school['code'], ['AME-HS-01', 'AME-HS-02'], true))
            || ($chargeType === 'construction_contribution' && str_starts_with($school['code'], 'AME-PR-'))
        );
        if (!$allowedSchool) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Non-tuition charges are limited to Hillside and Mantambe high schools; construction contributions are a separate primary-school category.']);
            exit;
        }
        try {
            $pdo->beginTransaction();
            $yearStmt = $pdo->prepare("INSERT INTO academic_years (school_id, name, starts_on, ends_on, status)
                VALUES (:school_id, :name, :starts_on, :ends_on, 'active')
                ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
            $yearStmt->execute([
                'school_id' => (int) $schoolId,
                'name' => (string) $year,
                'starts_on' => $year . '-01-01',
                'ends_on' => $year . '-12-31',
            ]);
            $yearId = (int) $pdo->lastInsertId();
            $insert = $pdo->prepare("INSERT INTO school_charge_schedules
                (school_id, academic_year_id, charge_type, name, amount, approval_reference, status, created_by_user_id)
                VALUES (:school_id, :year_id, :charge_type, :name, :amount, :approval_reference, 'draft', :user_id)");
            $insert->execute([
                'school_id' => (int) $schoolId,
                'year_id' => $yearId,
                'charge_type' => $chargeType,
                'name' => $name,
                'amount' => number_format((float) $amount, 2, '.', ''),
                'approval_reference' => $approvalReference,
                'user_id' => (int) $user['id'],
            ]);
            $scheduleId = (int) $pdo->lastInsertId();
            ame_learner_finance_audit($pdo, $user, (int) $schoolId, 'learner_charge_schedule_created', 'school_charge_schedule', (string) $scheduleId, [
                'type' => $chargeType,
                'name' => $name,
                'amount' => number_format((float) $amount, 2, '.', ''),
                'year' => (int) $year,
                'approval_reference' => $approvalReference,
            ]);
            $pdo->commit();
            echo json_encode(['success' => true, 'message' => 'Draft schedule saved. Approve it to create the annual learner balances.']);
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Learner charge schedule creation failed: ' . $error->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'The charge schedule could not be saved. Check for an existing schedule with the same name.']);
        }
        exit;
    }

    $scheduleId = filter_var($_POST['schedule_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$scheduleId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid charge schedule.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $scheduleStmt = $pdo->prepare('SELECT sc.id, sc.school_id, sc.status, sc.charge_type, sc.amount,
                sc.name, s.code AS school_code
            FROM school_charge_schedules sc JOIN schools s ON s.id = sc.school_id
            WHERE sc.id = :id LIMIT 1 FOR UPDATE');
        $scheduleStmt->execute(['id' => $scheduleId]);
        $schedule = $scheduleStmt->fetch();
        if (!$schedule) {
            throw new DomainException('Charge schedule not found.');
        }
        if ($action === 'approve_schedule') {
            if ($schedule['status'] !== 'draft') {
                throw new DomainException('Only a draft schedule can be approved.');
            }
            $permitted = ($schedule['charge_type'] === 'approved_non_tuition'
                    && in_array($schedule['school_code'], ['AME-HS-01', 'AME-HS-02'], true))
                || ($schedule['charge_type'] === 'construction_contribution'
                    && str_starts_with($schedule['school_code'], 'AME-PR-'));
            if (!$permitted) {
                throw new DomainException('This charge type is not permitted for the selected school.');
            }
            $insertCharges = $pdo->prepare("INSERT INTO learner_charges (school_id, schedule_id, student_id, amount_due)
                SELECT :school_id, :schedule_id, st.id, :amount
                FROM students st WHERE st.school_id = :students_school_id AND st.status = 'active'");
            $insertCharges->execute([
                'school_id' => (int) $schedule['school_id'],
                'schedule_id' => (int) $scheduleId,
                'amount' => $schedule['amount'],
                'students_school_id' => (int) $schedule['school_id'],
            ]);
            $learnerCount = $insertCharges->rowCount();
            if ($learnerCount < 1) {
                throw new DomainException('No active learners were found for this school, so the schedule was not approved.');
            }
            $update = $pdo->prepare("UPDATE school_charge_schedules SET status = 'approved', approved_by_user_id = :user_id, approved_at = NOW()
                WHERE id = :id AND status = 'draft'");
            $update->execute(['user_id' => (int) $user['id'], 'id' => (int) $scheduleId]);
            ame_learner_finance_audit($pdo, $user, (int) $schedule['school_id'], 'learner_charge_schedule_approved', 'school_charge_schedule', (string) $scheduleId, [
                'learner_count' => $learnerCount,
                'charge_type' => $schedule['charge_type'],
                'amount' => $schedule['amount'],
            ]);
            $pdo->commit();
            echo json_encode(['success' => true, 'message' => 'Schedule approved and applied to ' . $learnerCount . ' active learner(s).']);
            exit;
        }
        if ($schedule['status'] !== 'approved') {
            throw new DomainException('Only an approved schedule can be closed.');
        }
        $update = $pdo->prepare("UPDATE school_charge_schedules SET status = 'closed' WHERE id = :id AND status = 'approved'");
        $update->execute(['id' => (int) $scheduleId]);
        ame_learner_finance_audit($pdo, $user, (int) $schedule['school_id'], 'learner_charge_schedule_closed', 'school_charge_schedule', (string) $scheduleId, []);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Schedule closed. Existing balances remain visible; no further payments can be recorded.']);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($error instanceof DomainException) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => $error->getMessage()]);
            exit;
        }
        error_log('Learner charge schedule update failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The charge schedule could not be updated.']);
    }
    exit;
}

if ($action === 'record_payment') {
    if (!$canRecord || $user['school_id'] === null) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Only the school principal or bursar can record learner payments.']);
        exit;
    }
    $chargeId = filter_var($_POST['charge_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $amountRaw = trim((string) ($_POST['amount'] ?? ''));
    $amount = filter_var($amountRaw, FILTER_VALIDATE_FLOAT);
    $channel = trim((string) ($_POST['channel'] ?? ''));
    $date = trim((string) ($_POST['transaction_date'] ?? date('Y-m-d')));
    $reference = trim((string) ($_POST['reference'] ?? ''));
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $channels = ['Standard Bank EFT', 'MoMo / Mobile Money', 'School Bursar Receipt'];
    if (!$chargeId || $amount === false || preg_match('/^\d+(?:\.\d{1,2})?$/D', $amountRaw) !== 1
        || $amount <= 0 || $amount > 999999999999.99 || !in_array($channel, $channels, true)
        || !$parsedDate || $parsedDate->format('Y-m-d') !== $date || $parsedDate > new DateTimeImmutable('today')
        || mb_strlen($reference, 'UTF-8') > 100) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Provide a learner charge, positive amount, valid payment channel and date, and an optional reference.']);
        exit;
    }
    try {
        $pdo->beginTransaction();
        $chargeStmt = $pdo->prepare("SELECT lc.id, lc.school_id, lc.student_id, lc.amount_due, sc.name AS charge_name,
                sc.charge_type, sc.status AS schedule_status, st.student_number,
                CONCAT(st.first_name, ' ', st.last_name) AS student_name
            FROM learner_charges lc
            JOIN school_charge_schedules sc ON sc.id = lc.schedule_id AND sc.school_id = lc.school_id
            JOIN students st ON st.id = lc.student_id AND st.school_id = lc.school_id
            WHERE lc.id = :charge_id AND lc.school_id = :school_id
            FOR UPDATE");
        $chargeStmt->execute(['charge_id' => (int) $chargeId, 'school_id' => (int) $user['school_id']]);
        $charge = $chargeStmt->fetch();
        if (!$charge || $charge['schedule_status'] !== 'approved') {
            throw new DomainException('The learner charge is not open for payment in your school.');
        }
        $paidStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM learner_charge_payments
            WHERE learner_charge_id = :charge_id AND school_id = :school_id');
        $paidStmt->execute(['charge_id' => (int) $chargeId, 'school_id' => (int) $user['school_id']]);
        $balance = (float) $charge['amount_due'] - (float) $paidStmt->fetchColumn();
        if ((float) $amount > $balance + 0.00001) {
            throw new DomainException('The payment exceeds the remaining amount for this learner charge.');
        }
        $category = $charge['charge_type'] === 'construction_contribution'
            ? 'Primary Construction Contribution'
            : 'AME Approved Non-Tuition Charge';
        $description = 'Learner ' . $charge['student_number'] . ' - ' . $charge['student_name'] . ' - ' . $charge['charge_name'];
        $transaction = $pdo->prepare("INSERT INTO financial_transactions
            (school_id, transaction_type, category, description, amount, currency, transaction_date, reference_number, created_by_user_id)
            VALUES (:school_id, 'income', :category, :description, :amount, 'SZL', :transaction_date, :reference, :user_id)");
        $transaction->execute([
            'school_id' => (int) $charge['school_id'],
            'category' => $category,
            'description' => $description,
            'amount' => number_format((float) $amount, 2, '.', ''),
            'transaction_date' => $date,
            'reference' => $reference !== '' ? $reference : null,
            'user_id' => (int) $user['id'],
        ]);
        $transactionId = (int) $pdo->lastInsertId();
        $payment = $pdo->prepare('INSERT INTO learner_charge_payments
            (school_id, learner_charge_id, financial_transaction_id, amount, payment_channel, recorded_by_user_id)
            VALUES (:school_id, :charge_id, :transaction_id, :amount, :channel, :user_id)');
        $payment->execute([
            'school_id' => (int) $charge['school_id'],
            'charge_id' => (int) $chargeId,
            'transaction_id' => $transactionId,
            'amount' => number_format((float) $amount, 2, '.', ''),
            'channel' => $channel,
            'user_id' => (int) $user['id'],
        ]);
        ame_learner_finance_audit($pdo, $user, (int) $charge['school_id'], 'learner_charge_payment_recorded', 'financial_transaction', (string) $transactionId, [
            'charge_id' => (int) $chargeId,
            'amount' => number_format((float) $amount, 2, '.', ''),
            'category' => $category,
            'channel' => $channel,
            'reference' => $reference,
        ]);
        $pdo->commit();
        echo json_encode([
            'success' => true,
            'message' => 'Payment recorded for ' . $charge['student_name'] . '.',
            'receipt_number' => 'REC-' . $transactionId,
        ]);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($error instanceof DomainException) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => $error->getMessage()]);
            exit;
        }
        error_log('Learner charge payment failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The learner payment could not be recorded with its financial and audit records. No payment was committed.']);
    }
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Unknown learner-finance action.']);
