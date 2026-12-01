<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$code = strtolower(trim((string) ($_GET['code'] ?? '')));
$valid = preg_match('/^[a-f0-9]{64}$/', $code) === 1;
$card = null;

if ($valid) {
    $stmt = ame_db()->prepare('SELECT rc.status, rc.overall_average, rc.class_rank, rc.grade, rc.descriptor, rc.promotion_status, rc.class_name, rc.term, ay.name AS academic_year,
        st.student_number, st.first_name, st.last_name, s.name AS school_name, s.code AS school_code
        FROM academic_report_cards rc
        JOIN students st ON st.id = rc.student_id AND st.school_id = rc.school_id
        JOIN schools s ON s.id = rc.school_id
        JOIN academic_years ay ON ay.id = rc.academic_year_id AND ay.school_id = rc.school_id
        WHERE rc.verification_code = :code AND rc.status = \'approved\' LIMIT 1');
    $stmt->execute(['code' => $code]);
    $card = $stmt->fetch();
}
$schoolEmblem = $card ? ame_school_emblem_asset($card['school_code']) : null;
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Report Card Verification | AME-SMS</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-100 p-4 font-sans text-slate-900">
    <main class="mx-auto max-w-xl rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
        <?php if ($card): ?>
            <?php if ($schoolEmblem): ?>
                <img src="<?php echo htmlspecialchars(ame_app_url($schoolEmblem), ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($card['school_name'], ENT_QUOTES, 'UTF-8'); ?> emblem" class="mb-4 h-24 max-w-48 object-contain">
            <?php else: ?>
                <div class="mb-4 grid h-24 w-32 place-items-center rounded-lg border border-dashed border-slate-300 text-center text-xs font-semibold text-slate-500">School emblem pending</div>
            <?php endif; ?>
            <div class="text-xs font-bold uppercase tracking-wider text-emerald-700">Verified academic report card</div>
            <h1 class="mt-2 text-2xl font-bold text-slate-900"><?php echo htmlspecialchars(trim($card['first_name'] . ' ' . $card['last_name']), ENT_QUOTES, 'UTF-8'); ?></h1>
            <p class="mt-1 text-sm text-slate-600"><?php echo htmlspecialchars($card['student_number'] . ' • ' . $card['school_name'], ENT_QUOTES, 'UTF-8'); ?></p>
            <dl class="mt-6 grid grid-cols-2 gap-3 text-sm">
                <div class="rounded-lg border border-slate-200 p-3"><dt class="text-xs text-slate-500">Academic year</dt><dd class="mt-1 font-bold"><?php echo htmlspecialchars($card['academic_year'], ENT_QUOTES, 'UTF-8'); ?></dd></div>
                <div class="rounded-lg border border-slate-200 p-3"><dt class="text-xs text-slate-500">Term</dt><dd class="mt-1 font-bold"><?php echo htmlspecialchars('Term ' . $card['term'], ENT_QUOTES, 'UTF-8'); ?></dd></div>
                <div class="rounded-lg border border-slate-200 p-3"><dt class="text-xs text-slate-500">Class</dt><dd class="mt-1 font-bold"><?php echo htmlspecialchars($card['class_name'], ENT_QUOTES, 'UTF-8'); ?></dd></div>
                <div class="rounded-lg border border-slate-200 p-3"><dt class="text-xs text-slate-500">Overall average</dt><dd class="mt-1 font-bold"><?php echo htmlspecialchars(number_format((float) $card['overall_average'], 1) . '%', ENT_QUOTES, 'UTF-8'); ?></dd></div>
                <div class="rounded-lg border border-slate-200 p-3"><dt class="text-xs text-slate-500">Grade</dt><dd class="mt-1 font-bold"><?php echo htmlspecialchars($card['grade'] . ' • ' . $card['descriptor'], ENT_QUOTES, 'UTF-8'); ?></dd></div>
                <div class="rounded-lg border border-slate-200 p-3"><dt class="text-xs text-slate-500">Class position</dt><dd class="mt-1 font-bold"><?php echo htmlspecialchars($card['class_rank'] ? '#' . $card['class_rank'] : 'Not ranked', ENT_QUOTES, 'UTF-8'); ?></dd></div>
            </dl>
        <?php else: ?>
            <div class="text-xs font-bold uppercase tracking-wider text-rose-700">Verification failed</div>
            <h1 class="mt-2 text-2xl font-bold">Report card not found</h1>
            <p class="mt-2 text-sm text-slate-600">The code is invalid or the report card has not been approved.</p>
        <?php endif; ?>
    </main>
</body>
</html>
