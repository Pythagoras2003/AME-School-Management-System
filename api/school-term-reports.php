<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
$user = ame_require_api_user();
if (!in_array($user['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Termly school reports are available to principals and the AME administrator.']);
    exit;
}

$pdo = ame_db();
$isAdmin = $user['role_code'] === 'SYSTEM_ADMIN';

function ame_school_term_report_audit(PDO $pdo, array $user, int $schoolId, string $action, int $reportId, array $metadata = []): void
{
    $stmt = $pdo->prepare("INSERT INTO audit_events (school_id, actor_user_id, action_code, entity_type, entity_id, outcome, metadata, occurred_at)
        VALUES (:school_id, :actor_id, :action_code, 'school_term_report', :entity_id, 'success', :metadata, NOW())");
    $stmt->execute([
        'school_id' => $schoolId,
        'actor_id' => (int) $user['id'],
        'action_code' => $action,
        'entity_id' => (string) $reportId,
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $yearInput = trim((string) ($_GET['year'] ?? ''));
    $termInput = trim((string) ($_GET['term'] ?? ''));
    $year = $yearInput === '' ? null : filter_var($yearInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
    $term = $termInput === '' ? null : filter_var($termInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
    $schoolInput = trim((string) ($_GET['school_id'] ?? ''));
    $schoolId = $isAdmin ? null : (int) $user['school_id'];
    if ($isAdmin && $schoolInput !== '') {
        $schoolId = filter_var($schoolInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    }
    $invalidSchool = $isAdmin && $schoolInput !== '' && !$schoolId;
    if ($invalidSchool || $year === false || $term === false) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a valid school, academic year, and term.']);
        exit;
    }
    if (!$isAdmin && (int) $schoolId < 1) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'A principal account must be assigned to a school to view its reports.']);
        exit;
    }

    $where = [];
    $params = [];
    if ($schoolId !== null) {
        $where[] = 'r.school_id = :school_id';
        $params['school_id'] = (int) $schoolId;
    } else {
        $where[] = '1 = 1';
    }
    if ($year !== null) {
        $where[] = 'ay.name = :year';
        $params['year'] = (string) $year;
    }
    if ($term !== null) {
        $where[] = 'r.term = :term';
        $params['term'] = (int) $term;
    }
    $stmt = $pdo->prepare('SELECT r.id, r.school_id, s.code AS school_code, s.name AS school_name,
            s.postal_address AS school_postal_address, s.phone AS school_phone, s.email AS school_email,
            s.fax_cell_phone AS school_fax_cell_phone, r.academic_year_id, ay.name AS academic_year,
            r.term, r.enrolled_learners, r.teaching_staff, r.non_teaching_staff, r.achievements, r.academic_update,
            r.spirituality_community_update, r.food_security_update, r.infrastructure_update, r.staff_developments,
            r.challenges, r.support_requested, r.next_term_plans, r.status, r.submitted_at, r.review_note, r.reviewed_at,
            CONCAT(submitter.first_name, \' \', submitter.last_name) AS submitted_by,
            CONCAT(reviewer.first_name, \' \', reviewer.last_name) AS reviewed_by
        FROM school_term_reports r
        JOIN schools s ON s.id = r.school_id
        JOIN academic_years ay ON ay.id = r.academic_year_id AND ay.school_id = r.school_id
        LEFT JOIN users submitter ON submitter.id = r.submitted_by_user_id
        LEFT JOIN users reviewer ON reviewer.id = r.reviewed_by_user_id
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY ay.name DESC, r.term DESC, s.name LIMIT 100');
    $stmt->execute($params);
    $reports = $stmt->fetchAll();

    $reportIds = array_map(static fn(array $report): int => (int) $report['id'], $reports);
    $evidenceByReport = [];
    if ($reportIds) {
        $placeholders = implode(',', array_fill(0, count($reportIds), '?'));
        $evidenceStmt = $pdo->prepare("SELECT link.report_id, d.id, d.title, d.original_filename, d.media_type
            FROM school_term_report_documents link
            JOIN documents d ON d.id = link.document_id AND d.school_id = link.school_id
            WHERE link.report_id IN ({$placeholders})
            ORDER BY link.linked_at, d.id");
        $evidenceStmt->execute($reportIds);
        foreach ($evidenceStmt->fetchAll() as $document) {
            $evidenceByReport[(int) $document['report_id']][] = [
                'id' => (int) $document['id'],
                'title' => $document['title'],
                'filename' => $document['original_filename'],
                'media_type' => $document['media_type'],
            ];
        }
    }
    foreach ($reports as &$report) {
        $report['id'] = (int) $report['id'];
        $report['school_id'] = (int) $report['school_id'];
        $report['term'] = (int) $report['term'];
        $emblemAsset = ame_school_emblem_asset((string) $report['school_code']);
        $report['school_emblem_url'] = $emblemAsset !== null ? ame_app_url($emblemAsset) : null;
        foreach (['enrolled_learners', 'teaching_staff', 'non_teaching_staff'] as $countField) {
            $report[$countField] = $report[$countField] === null ? null : (int) $report[$countField];
        }
        $report['evidence'] = $evidenceByReport[$report['id']] ?? [];
    }
    unset($report);

    echo json_encode(['success' => true, 'reports' => $reports, 'can_review' => $isAdmin]);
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

$action = trim((string) ($_POST['action'] ?? ''));
if ($action === 'review') {
    if (!$isAdmin) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Only the AME administrator can review submitted school reports.']);
        exit;
    }
    $reportId = filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $status = trim((string) ($_POST['status'] ?? ''));
    $reviewNote = trim((string) ($_POST['review_note'] ?? ''));
    $missingReviewNote = $status === 'changes_requested' && $reviewNote === '';
    if (!$reportId || !in_array($status, ['approved', 'changes_requested'], true) || mb_strlen($reviewNote, 'UTF-8') > 2000 || $missingReviewNote) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a submitted report and provide a review note when requesting changes.']);
        exit;
    }

    try {
        $pdo->beginTransaction();
        $lock = $pdo->prepare('SELECT school_id, status FROM school_term_reports WHERE id = :id LIMIT 1 FOR UPDATE');
        $lock->execute(['id' => $reportId]);
        $report = $lock->fetch();
        if (!$report || $report['status'] !== 'submitted') {
            throw new DomainException('This report is no longer awaiting review. Refresh the report list and try again.');
        }
        $update = $pdo->prepare('UPDATE school_term_reports
            SET status = :status, review_note = :review_note, reviewed_by_user_id = :reviewer_id, reviewed_at = NOW()
            WHERE id = :id AND school_id = :school_id AND status = \'submitted\'');
        $update->execute([
            'status' => $status,
            'review_note' => $reviewNote !== '' ? $reviewNote : null,
            'reviewer_id' => (int) $user['id'],
            'id' => (int) $reportId,
            'school_id' => (int) $report['school_id'],
        ]);
        if ($update->rowCount() !== 1) throw new DomainException('This report changed before your review was saved. Refresh and retry.');
        ame_school_term_report_audit($pdo, $user, (int) $report['school_id'], $status === 'approved' ? 'school_term_report_approved' : 'school_term_report_changes_requested', (int) $reportId, ['status' => $status]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => $status === 'approved' ? 'School report approved.' : 'Changes requested from the school.']);
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('School term report review failed: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'The school report review could not be saved.']);
    }
    exit;
}

if (!in_array($action, ['save_draft', 'submit'], true) || $isAdmin) {
    http_response_code($isAdmin ? 403 : 400);
    echo json_encode(['success' => false, 'message' => $isAdmin
        ? 'The AME administrator reviews reports but cannot submit a school report.'
        : 'Choose a valid school report action.']);
    exit;
}

$reportIdInput = trim((string) ($_POST['report_id'] ?? ''));
$reportId = $reportIdInput === '' ? null : filter_var($reportIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$year = filter_var($_POST['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
$term = filter_var($_POST['term'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
if ($reportId === false || $year === false || $year === null || !$term) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Choose a valid report, academic year, and term.']);
    exit;
}

$schoolId = (int) ($user['school_id'] ?? 0);
if ($schoolId < 1) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'A principal account must be assigned to a school to submit its report.']);
    exit;
}
$textFields = [
    'achievements' => 5000,
    'academic_update' => 5000,
    'spirituality_community_update' => 5000,
    'food_security_update' => 5000,
    'infrastructure_update' => 5000,
    'staff_developments' => 5000,
    'challenges' => 5000,
    'support_requested' => 5000,
    'next_term_plans' => 5000,
];
$values = [];
foreach ($textFields as $field => $maxLength) {
    $value = trim((string) ($_POST[$field] ?? ''));
    if (mb_strlen($value, 'UTF-8') > $maxLength) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Each report section must be 5,000 characters or fewer.']);
        exit;
    }
    $values[$field] = $value === '' ? null : $value;
}
if ($action === 'submit' && (!$values['achievements'] || !$values['challenges'] || !$values['next_term_plans'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Complete achievements, challenges, and next-term plans before submitting.']);
    exit;
}

$counts = [];
foreach (['enrolled_learners', 'teaching_staff', 'non_teaching_staff'] as $field) {
    $raw = trim((string) ($_POST[$field] ?? ''));
    $count = $raw === '' ? null : filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 5000]]);
    if ($count === false) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Learner and staff counts must be whole numbers from 0 to 5,000.']);
        exit;
    }
    $counts[$field] = $count;
}

try {
    $pdo->beginTransaction();
    $schoolCheck = $pdo->prepare("SELECT id FROM schools WHERE id = :id AND status = 'active' LIMIT 1");
    $schoolCheck->execute(['id' => $schoolId]);
    if (!$schoolCheck->fetchColumn()) throw new DomainException('Your assigned school is not currently active.');

    $yearStmt = $pdo->prepare("INSERT INTO academic_years (school_id, name, starts_on, ends_on, status)
        VALUES (:school_id, :name, :starts_on, :ends_on, 'active')
        ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
    $yearStmt->execute(['school_id' => $schoolId, 'name' => (string) $year, 'starts_on' => $year . '-01-01', 'ends_on' => $year . '-12-31']);
    $academicYearId = (int) $pdo->lastInsertId();
    $select = $pdo->prepare('SELECT id, status FROM school_term_reports
        WHERE school_id = :school_id AND academic_year_id = :year_id AND term = :term LIMIT 1 FOR UPDATE');
    $select->execute(['school_id' => $schoolId, 'year_id' => $academicYearId, 'term' => (int) $term]);
    $existing = $select->fetch();
    if ($existing && !in_array($existing['status'], ['draft', 'changes_requested'], true)) {
        throw new DomainException('This report has already been submitted and cannot be edited unless changes are requested.');
    }
    if ($reportId && (!$existing || (int) $existing['id'] !== (int) $reportId)) {
        throw new DomainException('This report does not match the selected school year and term.');
    }

    if ($existing) {
        $id = (int) $existing['id'];
        $update = $pdo->prepare('UPDATE school_term_reports SET
            enrolled_learners = :enrolled_learners, teaching_staff = :teaching_staff, non_teaching_staff = :non_teaching_staff,
            achievements = :achievements, academic_update = :academic_update,
            spirituality_community_update = :spirituality_community_update, food_security_update = :food_security_update,
            infrastructure_update = :infrastructure_update, staff_developments = :staff_developments,
            challenges = :challenges, support_requested = :support_requested, next_term_plans = :next_term_plans,
            status = :status, submitted_by_user_id = CASE WHEN :is_submitted = 1 THEN :submitter_id ELSE submitted_by_user_id END,
            submitted_at = CASE WHEN :is_submitted_at = 1 THEN NOW() ELSE submitted_at END,
            review_note = CASE WHEN :clear_review_note = 1 THEN NULL ELSE review_note END,
            reviewed_by_user_id = CASE WHEN :clear_reviewed_by = 1 THEN NULL ELSE reviewed_by_user_id END,
            reviewed_at = CASE WHEN :clear_reviewed_at = 1 THEN NULL ELSE reviewed_at END
            WHERE id = :id AND school_id = :school_id');
        $update->execute(array_merge($counts, $values, [
            'status' => $action === 'submit' ? 'submitted' : $existing['status'],
            'is_submitted' => $action === 'submit' ? 1 : 0,
            'submitter_id' => (int) $user['id'],
            'is_submitted_at' => $action === 'submit' ? 1 : 0,
            'clear_review_note' => $action === 'submit' ? 1 : 0,
            'clear_reviewed_by' => $action === 'submit' ? 1 : 0,
            'clear_reviewed_at' => $action === 'submit' ? 1 : 0,
            'id' => $id,
            'school_id' => $schoolId,
        ]));
    } else {
        $insert = $pdo->prepare('INSERT INTO school_term_reports
            (school_id, academic_year_id, term, enrolled_learners, teaching_staff, non_teaching_staff,
             achievements, academic_update, spirituality_community_update, food_security_update, infrastructure_update,
             staff_developments, challenges, support_requested, next_term_plans, status, submitted_by_user_id, submitted_at)
            VALUES
            (:school_id, :year_id, :term, :enrolled_learners, :teaching_staff, :non_teaching_staff,
             :achievements, :academic_update, :spirituality_community_update, :food_security_update, :infrastructure_update,
             :staff_developments, :challenges, :support_requested, :next_term_plans, :status, :submitter_id,
             CASE WHEN :is_submitted = 1 THEN NOW() ELSE NULL END)');
        $insert->execute(array_merge($counts, $values, [
            'school_id' => $schoolId,
            'year_id' => $academicYearId,
            'term' => (int) $term,
            'status' => $action === 'submit' ? 'submitted' : 'draft',
            'submitter_id' => $action === 'submit' ? (int) $user['id'] : null,
            'is_submitted' => $action === 'submit' ? 1 : 0,
        ]));
        $id = (int) $pdo->lastInsertId();
    }

    ame_school_term_report_audit(
        $pdo,
        $user,
        $schoolId,
        $action === 'submit' ? 'school_term_report_submitted' : 'school_term_report_saved',
        $id,
        ['academic_year' => (int) $year, 'term' => (int) $term]
    );
    $pdo->commit();
    echo json_encode([
        'success' => true,
        'report_id' => $id,
        'status' => $action === 'submit' ? 'submitted' : ($existing['status'] ?? 'draft'),
        'message' => $action === 'submit' ? 'Termly school report submitted for review.' : 'Termly school report saved as a draft.',
    ]);
} catch (DomainException $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('School term report save failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'The termly school report could not be saved.']);
}
