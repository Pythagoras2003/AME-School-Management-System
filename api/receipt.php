<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$actorUser = ame_require_api_user();
if ($actorUser['is_admin'] || !in_array($actorUser['role_code'], ['PRINCIPAL', 'BURSAR'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Financial access is required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}
if (!ame_verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null))) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Request validation failed. Refresh and try again.']);
    exit;
}

$rawSchoolId = trim((string) ($_POST['school_id'] ?? ''));
$amountRaw = trim((string) ($_POST['amount'] ?? ''));
$channel = trim((string) ($_POST['channel'] ?? ''));
$receiptType = trim((string) ($_POST['receipt_type'] ?? ''));
$transactionDate = trim((string) ($_POST['transaction_date'] ?? ''));
$description = trim((string) ($_POST['description'] ?? ''));
$reference = trim((string) ($_POST['reference'] ?? ''));
$transactionType = trim((string) ($_POST['transaction_type'] ?? 'income'));
$parsedAmount = filter_var($amountRaw, FILTER_VALIDATE_FLOAT);
$parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $transactionDate);
$amountIsValid = $parsedAmount !== false
    && preg_match('/^\d+(?:\.\d{1,2})?$/D', $amountRaw) === 1
    && $parsedAmount > 0
    && $parsedAmount <= 999999999999.99;
$dateIsValid = $parsedDate !== false
    && $parsedDate->format('Y-m-d') === $transactionDate
    && $parsedDate <= new DateTimeImmutable('today');
$allowedChannels = ['Standard Bank EFT', 'MoMo / Mobile Money', 'School Bursar Receipt'];
if ($channel !== 'Other' && !in_array($channel, $allowedChannels, true)) {
    $channelIsValid = false;
} elseif ($channel === 'Other') {
    $channel = trim((string) ($_POST['other_channel'] ?? ''));
    $channelIsValid = $channel !== '' && mb_strlen($channel, 'UTF-8') <= 80 && preg_match('/[\x00-\x1F\x7F]/', $channel) !== 1;
} else {
    $channelIsValid = true;
}

if (!in_array($transactionType, ['income', 'expenditure'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Choose whether this is money in or money out.']);
    exit;
}

if ($transactionType === 'expenditure') {
    $expenditureCategory = trim((string) ($_POST['expenditure_category'] ?? ''));
    $allowedExpenditureCategories = ['Utilities', 'Salaries', 'Supplies', 'Transport', 'Maintenance', 'Food / Catering', 'Training', 'Other'];
    if (!in_array($expenditureCategory, $allowedExpenditureCategories, true) || $expenditureCategory === '') $expenditureCategory = '';
    $receiptType = $expenditureCategory;
} elseif (!in_array($receiptType, ['School Levy', 'School Fees'], true)) {
    $receiptType = '';
}

if ($description === '' || mb_strlen($description, 'UTF-8') > 500) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Enter a transaction description of 1 to 500 characters.']);
    exit;
}

if (
    $rawSchoolId === ''
    || !$amountIsValid
    || !$channelIsValid
    || $receiptType === ''
    || !$dateIsValid
    || mb_strlen($reference, 'UTF-8') > 100
) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Provide a valid institution, amount, payment channel, receipt type, and date. Amounts must be positive with at most two decimal places; receipt dates cannot be in the future.']);
    exit;
}
$amount = number_format((float) $parsedAmount, 2, '.', '');

$slugMap = [
    'hillside_high' => 'AME-HS-01',
    'hillside_primary' => 'AME-PR-02',
    'hhohho_primary' => 'AME-PR-03',
    'mantambe_primary' => 'AME-PR-04',
    'mponono_primary' => 'AME-PR-05',
    'mavovokati_primary' => 'AME-PR-06',
    'latsamela_primary' => 'AME-PR-07',
    'chibidze_primary' => 'AME-PR-08',
];

$schoolCode = $slugMap[$rawSchoolId] ?? $rawSchoolId;
$pdo = ame_db();
$schoolStmt = $pdo->prepare('SELECT id, code, name FROM schools WHERE code = :code OR id = :id LIMIT 1');
$schoolStmt->execute(['code' => $schoolCode, 'id' => (int) $rawSchoolId]);
$school = $schoolStmt->fetch();

if (!$school) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'School not found.']);
    exit;
}
if (!$actorUser['is_admin'] && (int) $school['id'] !== (int) $actorUser['school_id']) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This account cannot record receipts for another school.']);
    exit;
}
if ($transactionType === 'income' && $receiptType === 'School Fees'
    && (in_array($school['code'], ['AME-HS-01', 'AME-HS-02'], true) || str_starts_with($school['code'], 'AME-PR-'))) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Use the learner charge ledger for approved non-tuition charges or primary construction contributions. Tuition is not collected through this system.']);
    exit;
}

try {
    $pdo->beginTransaction();
    $insertStmt = $pdo->prepare('INSERT INTO financial_transactions (school_id, transaction_type, category, description, amount, currency, transaction_date, reference_number, created_by_user_id) VALUES (:school_id, :transaction_type, :category, :description, :amount, :currency, :transaction_date, :reference_number, :user_id)');
    $insertStmt->execute([
        'school_id' => (int) $school['id'],
        'transaction_type' => $transactionType,
        'category' => $receiptType,
        'description' => $description,
        'amount' => $amount,
        'currency' => 'SZL',
        'transaction_date' => $transactionDate,
        'reference_number' => $reference !== '' ? $reference : null,
        'user_id' => (int) $actorUser['id'],
    ]);
    $transactionId = (int) $pdo->lastInsertId();

    $auditStmt = $pdo->prepare('INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at) VALUES (:school_id, :actor_id, :action_code, :entity_type, :entity_id, :outcome, :metadata, NOW())');
    $auditStmt->execute([
        'school_id' => (int) $school['id'],
        'actor_id' => (int) $actorUser['id'],
        'action_code' => $transactionType === 'income' ? 'fee_receipt_recorded' : 'school_expenditure_recorded',
        'entity_type' => 'financial_transaction',
        'entity_id' => $reference !== '' ? $reference : (string) $transactionId,
        'outcome' => 'success',
        'metadata' => json_encode([
            'transaction_id' => $transactionId,
            'receipt_type' => $receiptType,
            'transaction_type' => $transactionType,
            'transaction_date' => $transactionDate,
            'description' => $description,
            'channel' => $channel,
            'amount' => $amount,
            'reference' => $reference,
        ], JSON_THROW_ON_ERROR),
    ]);
    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Receipt transaction failed: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Receipt could not be saved with its audit record. No receipt was committed.']);
    exit;
}

echo json_encode([
    'success' => true,
    'message' => ($transactionType === 'income' ? 'Receipt' : 'Expenditure') . ' committed successfully.',
    'receipt_number' => ($transactionType === 'income' ? 'REC-' : 'EXP-') . $transactionId,
    'school' => $school['name'],
    'amount' => number_format((float) $amount, 2, '.', ','),
]);
