<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/auth.php';
$currentUser = ame_require_user();
if ($currentUser['role_code'] === 'GUARDIAN') {
    header('Location: ' . ame_app_url('guardian.php'));
    exit;
}
header('Cache-Control: no-store, private');
header('Pragma: no-cache');
$dashboardData = ame_dashboard_data();
$dashboardData = array_merge([
    'schools' => [],
    'mapLocations' => [],
    'documents' => [],
    'auditEvents' => [],
], is_array($dashboardData) ? $dashboardData : []);
$disciplinaryCaseCount = null;
$disciplinaryPendingCount = 0;
if ($currentUser['is_admin']) {
    $disciplinarySummary = ame_db()->query("SELECT COUNT(*) AS total, COALESCE(SUM(dc.status = 'reported'), 0) AS pending
        FROM disciplinary_cases dc JOIN schools s ON s.id = dc.school_id WHERE s.status = 'active'")->fetch();
    $disciplinaryCaseCount = (int) ($disciplinarySummary['total'] ?? 0);
    $disciplinaryPendingCount = (int) ($disciplinarySummary['pending'] ?? 0);
} elseif ($currentUser['role_code'] === 'PRINCIPAL') {
    $disciplinaryCountStmt = ame_db()->prepare("SELECT COUNT(*) AS total, COALESCE(SUM(status = 'reported'), 0) AS pending
        FROM disciplinary_cases WHERE school_id = :school_id");
    $disciplinaryCountStmt->execute(['school_id' => (int) $currentUser['school_id']]);
    $disciplinarySummary = $disciplinaryCountStmt->fetch();
    $disciplinaryCaseCount = (int) ($disciplinarySummary['total'] ?? 0);
    $disciplinaryPendingCount = (int) ($disciplinarySummary['pending'] ?? 0);
}
if (!$currentUser['is_admin']) {
    $dashboardData['schools'] = array_values(array_filter($dashboardData['schools'], static fn(array $school): bool => ($school['code'] ?? '') === $currentUser['school_code']));
    $dashboardData['mapLocations'] = array_values(array_filter($dashboardData['mapLocations'], static fn(array $school): bool => ($school['code'] ?? '') === $currentUser['school_code']));
}
$teacherProfile = null;
if ($currentUser['role_code'] === 'TEACHER') {
    $teacherProfileStmt = ame_db()->prepare('SELECT id, staff_number, job_title, subject, additional_subjects, qualification FROM staff_members WHERE user_id = :user_id AND staff_category = \'teaching\' AND status = \'active\' LIMIT 1');
    $teacherProfileStmt->execute(['user_id' => (int) $currentUser['id']]);
    $teacherProfile = $teacherProfileStmt->fetch() ?: null;
}
$teacherCoreSubject = trim((string) ($teacherProfile['subject'] ?? ''));
$teacherAdditionalSubjects = json_decode($teacherProfile['additional_subjects'] ?? '[]', true);
if (!is_array($teacherAdditionalSubjects)) {
    $teacherAdditionalSubjects = [];
}
$teacherSubjectOptions = [];
foreach (array_merge([$teacherCoreSubject], $teacherAdditionalSubjects) as $subjectOption) {
    if (!is_scalar($subjectOption)) {
        continue;
    }
    $subjectOption = trim((string) $subjectOption);
    if ($subjectOption !== '' && !in_array($subjectOption, $teacherSubjectOptions, true)) {
        $teacherSubjectOptions[] = $subjectOption;
    }
}
if ($currentUser['is_admin']) {
    $managedSchools = ame_db()->query("SELECT id, code, name FROM schools WHERE status = 'active' ORDER BY name")->fetchAll();
    $reportSchools = ame_db()->query('SELECT id, code, name, postal_address, phone, email, fax_cell_phone FROM schools ORDER BY name')->fetchAll();
} else {
    $managedSchoolsStmt = ame_db()->prepare("SELECT id, code, name FROM schools WHERE status = 'active' AND id = :school_id ORDER BY name");
    $managedSchoolsStmt->execute(['school_id' => (int) $currentUser['school_id']]);
    $managedSchools = $managedSchoolsStmt->fetchAll();
    $reportSchoolsStmt = ame_db()->prepare('SELECT id, code, name, postal_address, phone, email, fax_cell_phone FROM schools WHERE id = :school_id LIMIT 1');
    $reportSchoolsStmt->execute(['school_id' => (int) $currentUser['school_id']]);
    $reportSchools = $reportSchoolsStmt->fetchAll();
}
$displayName = trim($currentUser['first_name'] . ' ' . $currentUser['last_name']);
$displayRole = $currentUser['role_name'] . ($currentUser['school_name'] ? ' • ' . $currentUser['school_name'] : ' • All Schools');
$displayInitials = strtoupper(substr($currentUser['first_name'], 0, 1) . substr($currentUser['last_name'], 0, 1));
$currentDate = new DateTimeImmutable('now', new DateTimeZone('Africa/Mbabane'));
$currentAcademicYear = (int) $currentDate->format('Y');
$currentAcademicTerm = min(3, (int) ceil((int) date('n') / 4));
$schoolLogoPath = ame_app_url('assets/brand/ame-schools-board.png');
$currentSchoolFilter = $currentUser['is_admin'] ? 'ALL' : $currentUser['school_code'];
$currentSchoolRegion = 'Region not recorded';
if (!$currentUser['is_admin']) {
    foreach ($dashboardData['schools'] as $school) {
        if (($school['code'] ?? '') === $currentUser['school_code']) {
            $schoolRegion = trim((string) ($school['region'] ?? ''));
            if ($schoolRegion !== '' && $schoolRegion !== 'Region not recorded') {
                $currentSchoolRegion = $schoolRegion . ' Region';
            }
            break;
        }
    }
}
$csrfToken = ame_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AME-SMS | Eswatini School Management</title>
    <script defer src="<?php echo htmlspecialchars(ame_app_url('assets/pwa-register.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
    <!-- Tailwind CSS -->
    <script src="https://cdn.tailwindcss.com"></script>
    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/exceljs@4.4.0/dist/exceljs.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <!-- Leaflet.js -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <!-- Google Fonts: Inter & Plus Jakarta Sans -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <!-- Font Awesome 6 -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        ame: {
                            navy: '#0A2540',
                            navyHover: '#133456',
                            green: '#0B5D3B',
                            greenHover: '#0E7047',
                            gold: '#C59B27',
                            goldSoft: '#FEF9E7',
                            canvas: '#F8FAFC'
                        }
                    },
                    fontFamily: {
                        sans: ['Inter', 'system-ui', 'sans-serif'],
                        heading: ['Plus Jakarta Sans', 'system-ui', 'sans-serif'],
                    },
                    boxShadow: {
                        'card': '0 1px 3px 0 rgba(10, 37, 64, 0.04), 0 1px 2px -1px rgba(10, 37, 64, 0.03)',
                        'elevated': '0 10px 25px -5px rgba(10, 37, 64, 0.08), 0 8px 10px -6px rgba(10, 37, 64, 0.04)'
                    }
                }
            }
        }
    </script>

    <style>
        html {
            font-size: 16px;
        }
        body {
            background-color: #F8FAFC;
            color: #0F172A;
            font-feature-settings: "cv02", "cv03", "cv04", "cv11";
            line-height: 1.5;
        }
        .executive-header {
            position: relative;
            overflow: hidden;
            border: 0;
            background:
                radial-gradient(circle at 86% 20%, rgba(197, 155, 39, 0.18), transparent 22rem),
                linear-gradient(135deg, #0A2540 0%, #123A5A 100%);
            box-shadow: 0 14px 35px -18px rgba(10, 37, 64, 0.45);
        }
        .executive-header::after {
            content: "";
            position: absolute;
            width: 11rem;
            height: 11rem;
            right: -5.5rem;
            bottom: -7rem;
            border: 1px solid rgba(255, 255, 255, 0.12);
            border-radius: 9999px;
            box-shadow: 0 0 0 22px rgba(255, 255, 255, 0.025), 0 0 0 44px rgba(255, 255, 255, 0.018);
        }
        .executive-header > * {
            position: relative;
            z-index: 1;
        }
        .executive-kpi {
            position: relative;
            overflow: hidden;
            min-height: 180px;
            border-color: #E2E8F0;
            transition: transform 180ms ease, box-shadow 180ms ease, border-color 180ms ease;
        }
        .executive-kpi::before {
            content: "";
            position: absolute;
            inset: 0 auto 0 0;
            width: 3px;
            background: var(--kpi-accent, #0B5D3B);
        }
        .executive-kpi:hover {
            transform: translateY(-2px);
            border-color: #CBD5E1;
            box-shadow: 0 14px 30px -18px rgba(10, 37, 64, 0.28);
        }
        .executive-kpi .kpi-value {
            font-size: clamp(1.85rem, 2.4vw, 2.35rem);
            line-height: 1;
            letter-spacing: -0.04em;
        }
        .kpi-enrolment { --kpi-accent: #0B5D3B; }
        .kpi-staff { --kpi-accent: #315B83; }
        .kpi-infrastructure { --kpi-accent: #C59B27; }
        .kpi-finance { --kpi-accent: #16855A; }
        .text-xs {
            font-size: 0.75rem !important;
            line-height: 1.125rem !important;
        }
        .text-\[11px\] {
            font-size: 0.6875rem !important;
            line-height: 1rem !important;
        }
        .text-\[10px\] {
            font-size: 0.625rem !important;
            line-height: 0.875rem !important;
        }
        .text-\[9px\] {
            font-size: 0.5625rem !important;
            line-height: 0.8125rem !important;
        }
        .tabular-nums {
            font-variant-numeric: tabular-nums;
        }
        .sidebar-scroll::-webkit-scrollbar {
            width: 4px;
        }
        .sidebar-scroll::-webkit-scrollbar-track {
            background: transparent;
        }
        .sidebar-scroll::-webkit-scrollbar-thumb {
            background: rgba(255, 255, 255, 0.15);
            border-radius: 9999px;
        }
        #eswatini-map {
            height: 460px;
            width: 100%;
            border-radius: 0.75rem;
            z-index: 10;
        }
        .nav-pill-active {
            background-color: rgba(255, 255, 255, 0.11);
            color: #FFFFFF;
            box-shadow: inset 3px 0 0 #C59B27;
        }

        #sidebar {
            width: 248px !important;
            background: linear-gradient(180deg, #0A2540 0%, #09243a 100%);
        }
        #sidebar nav {
            padding-top: 18px;
        }
        #sidebar nav .nav-btn {
            min-height: 40px;
            border-radius: 7px;
            padding-left: 12px;
            padding-right: 12px;
        }
        #sidebar nav .nav-btn:hover {
            background: rgba(255, 255, 255, 0.055);
        }
        #sidebar nav [class*="uppercase"] {
            color: rgba(203, 213, 225, 0.58);
        }

        header.bg-white {
            box-shadow: 0 1px 0 rgba(15, 23, 42, 0.03);
        }
        main.flex-1 {
            background: #F7F9FC;
        }
        .view-section > .bg-white,
        .view-section > .overflow-hidden,
        .view-section > .grid > .bg-white,
        .view-section > .rounded-xl,
        .view-section form.rounded-xl,
        .view-section > div.rounded-xl {
            border-radius: 8px;
        }
        .shadow-card {
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.045), 0 5px 18px rgba(15, 23, 42, 0.025);
        }
        .view-section h1,
        .view-section h2,
        .view-section h3 {
            letter-spacing: 0;
        }
        .view-section table thead {
            background: #F8FAFC;
        }
        .view-section table th {
            height: 42px;
            border-bottom-color: #E2E8F0;
            white-space: nowrap;
        }
        .view-section table td {
            height: 48px;
            vertical-align: middle;
        }
        .view-section table tbody tr:hover {
            background: #F8FAFC;
        }
        input,
        select,
        textarea {
            border-radius: 7px !important;
        }
        button {
            border-radius: 7px !important;
        }

        @media (min-width: 1024px) {
            main.flex-1 {
                padding-left: 28px;
                padding-right: 28px;
            }
        }
        @media (max-width: 640px) {
            main.flex-1 {
                padding: 16px 12px 24px;
            }
            #scope-lock-bar {
                display: none;
            }
        }
    </style>
</head>
<body class="font-sans antialiased selection:bg-ame-green selection:text-white">

    <!-- Toast Notification Stack -->
    <div id="toast-container" class="fixed bottom-5 right-5 z-50 flex flex-col gap-2.5 pointer-events-none"></div>

    <!-- ===================================================================== -->
    <!-- MODAL 1: SCHOOL DETAIL INSPECTION DRAWER / MODAL                      -->
    <!-- ===================================================================== -->
    <div id="school-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4">
        <div class="bg-white rounded-2xl max-w-3xl w-full max-h-[90vh] flex flex-col border border-slate-200 shadow-elevated overflow-hidden animate-fadeIn">
            <div class="px-6 py-4 bg-ame-navy text-white flex items-center justify-between border-b border-ame-gold/40">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-lg bg-ame-green flex items-center justify-center border border-ame-gold text-ame-gold">
                        <i class="fa-solid fa-school"></i>
                    </div>
                    <div>
                        <h3 id="modal-school-name" class="font-heading font-bold text-base">Institution Profile</h3>
                        <p id="modal-school-meta" class="text-xs text-slate-300">Code • Region • Inkhundla</p>
                    </div>
                </div>
                <button onclick="closeSchoolModal()" class="text-slate-300 hover:text-white p-1.5 rounded-lg hover:bg-white/10 transition">
                    <i class="fa-solid fa-xmark text-lg"></i>
                </button>
            </div>
            <div id="modal-school-body" class="min-h-0 flex-1 overflow-y-auto p-6 space-y-5 text-xs">
                <!-- Populated dynamically -->
            </div>
            <div class="px-6 py-3.5 bg-slate-50 border-t border-slate-200 flex justify-end gap-2">
                <button onclick="closeSchoolModal()" class="px-4 py-2 rounded-lg border border-slate-300 bg-white text-slate-700 font-semibold text-xs hover:bg-slate-100 transition">Close Profile</button>
            </div>
        </div>
    </div>

    <!-- ===================================================================== -->
    <!-- MODAL 2: RECORD FEE / LEVY RECEIPT (AUDIT-TRAILED)                    -->
    <!-- ===================================================================== -->
    <div id="receipt-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4">
        <div class="bg-white rounded-2xl max-w-lg w-full max-h-[90vh] border border-slate-200 shadow-elevated overflow-y-auto">
            <div class="px-6 py-4 bg-ame-green text-white flex items-center justify-between">
                <div>
                    <span class="text-[10px] font-bold uppercase tracking-wider text-ame-goldSoft">Section 7.3 Financial Ledger</span>
                    <h3 class="font-heading font-bold text-base">Record School Money In / Money Out</h3>
                </div>
                <button onclick="closeReceiptModal()" class="text-white/80 hover:text-white p-1">
                    <i class="fa-solid fa-xmark text-lg"></i>
                </button>
            </div>
            <form id="receipt-form" onsubmit="submitLevyReceipt(event)" class="p-6 space-y-4 text-xs">
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Transaction direction</label>
                    <select id="receipt-transaction-type" onchange="toggleReceiptTransactionType()" required class="w-full border border-slate-300 rounded-lg px-3 py-2 font-medium text-slate-800 focus:outline-none focus:ring-2 focus:ring-ame-green">
                        <option value="income">Money in</option>
                        <option value="expenditure">Money out</option>
                    </select>
                </div>
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Institution</label>
                    <select id="receipt-school" onchange="updateReceiptIncomeOptions()" required class="w-full border border-slate-300 rounded-lg px-3 py-2 font-medium text-slate-800 focus:outline-none focus:ring-2 focus:ring-ame-green">
                        <!-- Populated dynamically based on role scope -->
                    </select>
                    <p id="receipt-school-scope-note" class="mt-1 hidden text-[11px] text-slate-500">Institution is limited to your authorized school.</p>
                    <p id="receipt-school-fee-policy" class="mt-1 hidden text-[11px] text-amber-800">Use the learner charge ledger for approved non-tuition charges or optional construction contributions. Tuition is not collected through this receipt form.</p>
                </div>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Amount (SZL Emalangeni)</label>
                        <input type="number" id="receipt-amount" min="0.01" max="999999999999.99" step="0.01" required placeholder="e.g. 500.00" class="w-full border border-slate-300 rounded-lg px-3 py-2 font-mono font-semibold text-slate-900 focus:outline-none focus:ring-2 focus:ring-ame-green">
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Payment channel</label>
                        <select id="receipt-channel" onchange="toggleReceiptOtherChannel()" required class="w-full border border-slate-300 rounded-lg px-3 py-2 font-medium text-slate-800 focus:outline-none focus:ring-2 focus:ring-ame-green">
                            <option value="Standard Bank EFT">Standard Bank EFT</option>
                            <option value="MoMo / Mobile Money">MoMo / Mobile Money</option>
                            <option value="School Bursar Receipt">School Bursar Receipt</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                </div>
                <div id="receipt-channel-other-wrap" class="hidden">
                    <label class="block font-semibold text-slate-700 mb-1">Other payment channel</label>
                    <input type="text" id="receipt-channel-other" maxlength="80" disabled placeholder="Enter payment channel" class="w-full border border-slate-300 rounded-lg px-3 py-2 text-slate-800 focus:outline-none focus:ring-2 focus:ring-ame-green disabled:cursor-not-allowed disabled:bg-slate-100">
                </div>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Receipt date</label>
                        <input type="date" id="receipt-date" required class="w-full border border-slate-300 rounded-lg px-3 py-2 text-slate-800 focus:outline-none focus:ring-2 focus:ring-ame-green">
                    </div>
                    <div id="receipt-income-type-wrap">
                        <label class="block font-semibold text-slate-700 mb-1">Receipt type</label>
                        <select id="receipt-type" required class="w-full border border-slate-300 rounded-lg px-3 py-2 font-medium text-slate-800 focus:outline-none focus:ring-2 focus:ring-ame-green">
                            <option value="School Levy">School Levy</option>
                            <option value="School Fees">School Fees</option>
                        </select>
                    </div>
                    <div id="receipt-expenditure-type-wrap" class="hidden">
                        <label class="block font-semibold text-slate-700 mb-1">Expenditure category</label>
                        <select id="receipt-expenditure-category" class="w-full border border-slate-300 rounded-lg px-3 py-2 font-medium text-slate-800 focus:outline-none focus:ring-2 focus:ring-ame-green">
                            <option value="Utilities">Utilities</option>
                            <option value="Salaries">Salaries</option>
                            <option value="Supplies">Supplies</option>
                            <option value="Transport">Transport</option>
                            <option value="Maintenance">Maintenance</option>
                            <option value="Food / Catering">Food / Catering</option>
                            <option value="Training">Training</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                </div>
                <div>
                    <label id="receipt-description-label" for="receipt-description" class="block font-semibold text-slate-700 mb-1">Income description</label>
                    <input type="text" id="receipt-description" maxlength="500" required placeholder="e.g. Term 3 levy payment from parent" class="w-full border border-slate-300 rounded-lg px-3 py-2 text-slate-800 focus:outline-none focus:ring-2 focus:ring-ame-green">
                </div>
                <div>
                    <label class="block font-semibold text-slate-700 mb-1">Receipt reference (optional)</label>
                    <input type="text" id="receipt-ref" maxlength="100" placeholder="e.g. Batch #14 or receipt number" class="w-full border border-slate-300 rounded-lg px-3 py-2 text-slate-800 focus:outline-none focus:ring-2 focus:ring-ame-green">
                </div>
                <div class="p-3 rounded-lg bg-amber-50 border border-amber-200 text-[11px] text-amber-900 flex items-start gap-2">
                    <i class="fa-solid fa-shield-halved text-amber-600 mt-0.5"></i>
                    <span>All fields can be reviewed before commit. Committed receipts are immutable and permanently recorded in the System Audit Log.</span>
                </div>
                <div class="pt-2 flex justify-end gap-2">
                    <button type="button" onclick="closeReceiptModal()" class="px-4 py-2 rounded-lg border border-slate-300 text-slate-700 font-semibold hover:bg-slate-50">Cancel</button>
                    <button type="submit" class="px-4 py-2 rounded-lg bg-ame-navy text-white font-bold hover:bg-ame-navyHover shadow-xs">Save Receipt</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ===================================================================== -->
    <!-- APPLICATION SHELL                                                     -->
    <!-- ===================================================================== -->
    <div class="flex min-h-screen">

        <!-- Mobile Sidebar Overlay -->
        <div id="sidebar-backdrop" onclick="toggleMobileSidebar()" class="fixed inset-0 bg-slate-900/50 z-30 hidden lg:hidden backdrop-blur-xs"></div>

        <!-- LEFT SIDEBAR (Executive Dark Navy) -->
        <aside id="sidebar" class="fixed lg:static inset-y-0 left-0 z-40 w-68 bg-ame-navy text-slate-300 flex flex-col transition-transform duration-200 transform -translate-x-full lg:translate-x-0 border-r border-slate-800 shrink-0" style="width: 272px;">
            
            <!-- Brand Identity Header -->
            <div class="h-16 px-5 flex items-center gap-3 border-b border-white/10">
                <div class="w-11 h-11 rounded-lg bg-white p-1 flex items-center justify-center border border-ame-gold shadow-xs shrink-0">
                    <img src="<?php echo htmlspecialchars($schoolLogoPath, ENT_QUOTES, 'UTF-8'); ?>" alt="AME Schools Board logo" class="w-full h-full object-contain">
                </div>
                <div class="min-w-0">
                    <div class="flex items-center gap-1.5">
                        <span class="font-heading font-extrabold text-white text-sm tracking-tight">AME-SMS</span>
                        <span class="text-[10px] font-bold px-1.5 py-0.2 rounded bg-ame-gold/20 text-ame-gold border border-ame-gold/30">ESWATINI</span>
                    </div>
                    <p class="text-[11px] text-slate-400 truncate">18th Episcopal District Board</p>
                </div>
            </div>

            <!-- Navigation Menu -->
            <nav class="flex-1 overflow-y-auto sidebar-scroll py-5 px-3 space-y-6 text-[13px] font-medium">
                
                <!-- Group 1: OVERVIEW -->
                <div class="space-y-1">
                    <div class="px-3 pb-1.5 text-[10px] font-bold uppercase tracking-widest text-slate-400/80">Overview</div>
                    <button onclick="switchTab('dashboard')" data-tab="dashboard" class="nav-btn nav-pill-active w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                        <i class="fa-solid fa-grid-2 w-4 text-center text-ame-gold"></i>
                        <span class="fa-solid fa-chart-line w-4 text-center text-ame-gold hidden"></span>
                        <span><?php echo $currentUser['role_code'] === 'TEACHER' ? 'My teaching' : 'School overview'; ?></span>
                    </button>
                    <?php if ($currentUser['role_code'] === 'TEACHER'): ?>
                        <button onclick="switchTab('my-class')" data-tab="my-class" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left"><i class="fa-solid fa-people-group w-4 text-center text-emerald-300"></i><span>My class enrolment</span></button>
                        <button onclick="switchTab('class-list')" data-tab="class-list" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left"><i class="fa-solid fa-list-check w-4 text-center text-emerald-300"></i><span>Class list</span></button>
                        <button onclick="switchTab('attendance')" data-tab="attendance" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left"><i class="fa-solid fa-calendar-check w-4 text-center text-emerald-300"></i><span>Attendance</span></button>
                        <button onclick="window.location.href='<?php echo htmlspecialchars(ame_app_url('guardian-management.php#guardian-messages-section'), ENT_QUOTES, 'UTF-8'); ?>'" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left"><i class="fa-solid fa-message w-4 text-center text-emerald-300"></i><span>Parent messages</span></button>
                    <?php endif; ?>
                    <button onclick="switchTab('gis')" data-tab="gis" class="nav-btn w-full flex items-center justify-between px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                        <div class="flex items-center gap-3">
                            <i class="fa-solid fa-map-location-dot w-4 text-center text-emerald-400"></i>
                            <span>GIS & Regional Map</span>
                        </div>
                        <span class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-emerald-500/15 text-emerald-300">Live</span>
                    </button>
                </div>

                <!-- Group 2: ADMINISTRATION -->
                <div class="space-y-1">
                    <div class="px-3 pb-1.5 text-[10px] font-bold uppercase tracking-widest text-slate-400/80">Administration</div>
                    <?php if ($currentUser['is_admin'] || in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                        <?php if ($currentUser['is_admin']): ?>
                            <button id="nav-schools" onclick="toggleAdminSchoolsNav()" data-tab="schools" aria-controls="admin-school-subnav" aria-expanded="false" class="nav-btn w-full flex items-center justify-between px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                                <span class="flex items-center gap-3">
                                    <i class="fa-solid fa-school w-4 text-center text-sky-400"></i>
                                    <span>Schools</span>
                                </span>
                                <span class="flex items-center gap-2">
                                    <span id="nav-school-count" class="text-[11px] font-bold px-2 py-0.5 rounded-full bg-white/10 text-white tabular-nums"><?php echo count($dashboardData['schools']); ?></span>
                                    <i id="admin-school-nav-chevron" class="fa-solid fa-chevron-down text-[10px] text-slate-400 transition-transform"></i>
                                </span>
                            </button>
                            <div id="admin-school-subnav" class="hidden ml-5 max-h-64 space-y-1 overflow-y-auto border-l border-white/10 pl-3">
                                <button type="button" class="school-directory-nav-item w-full rounded-md px-3 py-2 text-left text-xs text-slate-300 transition hover:bg-white/5 hover:text-white" onclick="selectAdminSchool('ALL', 'schools')">Schools Registry</button>
                                <button type="button" class="school-nav-item w-full rounded-md px-3 py-2 text-left text-xs text-slate-300 transition hover:bg-white/5 hover:text-white" data-school-id="ALL" onclick="selectAdminSchool('ALL')">All schools</button>
                                <?php foreach ($dashboardData['schools'] as $adminSchool): ?>
                                    <button type="button" class="school-nav-item w-full rounded-md px-3 py-2 text-left text-xs text-slate-300 transition hover:bg-white/5 hover:text-white" data-school-id="<?php echo htmlspecialchars((string) $adminSchool['id'], ENT_QUOTES, 'UTF-8'); ?>" onclick="selectAdminSchool('<?php echo htmlspecialchars((string) $adminSchool['id'], ENT_QUOTES, 'UTF-8'); ?>')"><?php echo htmlspecialchars($adminSchool['name'], ENT_QUOTES, 'UTF-8'); ?></button>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <button id="nav-schools" onclick="switchTab('schools')" data-tab="schools" class="nav-btn w-full flex items-center justify-between px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                                <span class="flex items-center gap-3">
                                    <i class="fa-solid fa-school w-4 text-center text-sky-400"></i>
                                    <span>Schools Registry</span>
                                </span>
                                <span id="nav-school-count" class="text-[11px] font-bold px-2 py-0.5 rounded-full bg-white/10 text-white tabular-nums">1</span>
                            </button>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($currentUser['role_code'] === 'PRINCIPAL'): ?>
                        <button onclick="switchTab('notes')" data-tab="notes" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                            <i class="fa-solid fa-note-sticky w-4 text-center text-amber-300"></i>
                            <span>My Notes</span>
                        </button>
                    <?php endif; ?>
                    <button onclick="switchTab('students')" data-tab="students" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                        <i class="fa-solid fa-user-graduate w-4 text-center text-indigo-400"></i>
                        <span><?php echo $currentUser['role_code'] === 'SECRETARY' ? 'School Student List' : 'Students & Enrolment'; ?></span>
                    </button>
                    <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                        <a href="<?php echo htmlspecialchars(ame_app_url('guardian-management.php'), ENT_QUOTES, 'UTF-8'); ?>" class="w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                            <i class="fa-solid fa-people-roof w-4 text-center text-cyan-300"></i>
                            <span>Guardian access</span>
                            <span id="guardian-message-count" class="hidden ml-auto min-w-5 rounded-full bg-rose-500 px-1.5 py-0.5 text-center text-[10px] font-extrabold leading-4 text-white shadow-sm" aria-live="polite" aria-atomic="true"></span>
                        </a>
                    <?php endif; ?>
                    <?php if ($currentUser['is_admin']): ?>
                        <button id="nav-staff" onclick="toggleAdminStaffNav()" data-tab="staff" aria-controls="admin-staff-subnav" aria-expanded="false" class="nav-btn w-full flex items-center justify-between px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                            <span class="flex items-center gap-3">
                                <i class="fa-solid fa-chalkboard-user w-4 text-center text-purple-400"></i>
                                <span>Staff Directory</span>
                            </span>
                            <i id="admin-staff-nav-chevron" class="fa-solid fa-chevron-down text-[10px] text-slate-400 transition-transform"></i>
                        </button>
                        <div id="admin-staff-subnav" class="hidden ml-5 max-h-64 space-y-1 overflow-y-auto border-l border-white/10 pl-3">
                            <button type="button" class="staff-nav-item w-full rounded-md px-3 py-2 text-left text-xs text-slate-300 transition hover:bg-white/5 hover:text-white" data-school-code="ALL" onclick="selectAdminStaffSchool('ALL')">All staff</button>
                            <?php foreach ($managedSchools as $managedStaffSchool): ?>
                                <button type="button" class="staff-nav-item w-full rounded-md px-3 py-2 text-left text-xs text-slate-300 transition hover:bg-white/5 hover:text-white" data-school-code="<?php echo htmlspecialchars($managedStaffSchool['code'], ENT_QUOTES, 'UTF-8'); ?>" onclick="selectAdminStaffSchool('<?php echo htmlspecialchars($managedStaffSchool['code'], ENT_QUOTES, 'UTF-8'); ?>')"><?php echo htmlspecialchars($managedStaffSchool['name'], ENT_QUOTES, 'UTF-8'); ?></button>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <button onclick="switchTab('staff')" data-tab="staff" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                            <i class="fa-solid fa-chalkboard-user w-4 text-center text-purple-400"></i>
                            <span>Staff Directory</span>
                        </button>
                    <?php endif; ?>
                </div>

                <!-- Group 3: OPERATIONS -->
                <div class="space-y-1">
                    <div class="px-3 pb-1.5 text-[10px] font-bold uppercase tracking-widest text-slate-400/80">Operations</div>
                    <?php if (in_array($currentUser['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'TEACHER'], true)): ?>
                        <button onclick="switchTab('discipline')" data-tab="discipline" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                            <i class="fa-solid fa-clipboard-list w-4 text-center text-rose-300"></i>
                            <span>Disciplinary cases</span>
                            <?php if ($disciplinaryPendingCount > 0): ?><span class="ml-auto rounded-full bg-rose-500 px-2 py-0.5 text-[10px] font-bold text-white" aria-label="<?php echo $disciplinaryPendingCount; ?> new reports"><?php echo number_format($disciplinaryPendingCount); ?></span><?php endif; ?>
                        </button>
                        <button onclick="switchTab('timetable')" data-tab="timetable" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                            <i class="fa-solid fa-calendar-week w-4 text-center text-sky-300"></i>
                            <span>Teacher timetable</span>
                        </button>
                    <?php endif; ?>
                    <!-- STRICT RBAC: Hidden when role is Secretary -->
                    <?php if ($currentUser['is_admin']): ?>
                        <button id="nav-finance" onclick="toggleAdminFinanceNav()" data-tab="finance" aria-controls="admin-finance-subnav" aria-expanded="false" class="nav-btn w-full flex items-center justify-between px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                            <span class="flex items-center gap-3">
                                <i class="fa-solid fa-coins w-4 text-center text-ame-gold"></i>
                                <span>Finance &amp; Levies</span>
                            </span>
                            <i id="admin-finance-nav-chevron" class="fa-solid fa-chevron-down text-[10px] text-slate-400 transition-transform"></i>
                        </button>
                        <div id="admin-finance-subnav" class="hidden ml-5 max-h-64 space-y-1 overflow-y-auto border-l border-white/10 pl-3">
                            <button type="button" class="finance-nav-item w-full rounded-md px-3 py-2 text-left text-xs text-slate-300 transition hover:bg-white/5 hover:text-white" data-school-code="ALL" onclick="selectAdminFinanceSchool('ALL')">All schools</button>
                            <?php foreach ($dashboardData['schools'] as $financeNavSchool): ?>
                                <button type="button" class="finance-nav-item w-full rounded-md px-3 py-2 text-left text-xs text-slate-300 transition hover:bg-white/5 hover:text-white" data-school-code="<?php echo htmlspecialchars($financeNavSchool['code'], ENT_QUOTES, 'UTF-8'); ?>" onclick="selectAdminFinanceSchool('<?php echo htmlspecialchars($financeNavSchool['code'], ENT_QUOTES, 'UTF-8'); ?>')"><?php echo htmlspecialchars($financeNavSchool['name'], ENT_QUOTES, 'UTF-8'); ?></button>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <button id="nav-finance" onclick="switchTab('finance')" data-tab="finance" class="nav-btn w-full flex items-center justify-between px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                            <div class="flex items-center gap-3">
                                <i class="fa-solid fa-coins w-4 text-center text-ame-gold"></i>
                                <span>Finance &amp; Levies</span>
                            </div>
                            <i class="fa-solid fa-lock text-[10px] text-ame-gold/80" title="Financial Role Clearance"></i>
                        </button>
                    <?php endif; ?>
                    <?php if ($currentUser['is_admin']): ?>
                        <button id="nav-meetings" onclick="toggleAdminMeetingsNav()" data-tab="meetings" aria-controls="admin-meetings-subnav" aria-expanded="false" class="nav-btn w-full flex items-center justify-between px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                            <span class="flex items-center gap-3">
                                <i class="fa-solid fa-calendar-days w-4 text-center text-sky-300"></i>
                                <span>School Meetings</span>
                            </span>
                            <i id="admin-meetings-nav-chevron" class="fa-solid fa-chevron-down text-[10px] text-slate-400 transition-transform"></i>
                        </button>
                        <div id="admin-meetings-subnav" class="hidden ml-5 max-h-64 space-y-1 overflow-y-auto border-l border-white/10 pl-3">
                            <button type="button" class="meeting-nav-item w-full rounded-md px-3 py-2 text-left text-xs text-slate-300 transition hover:bg-white/5 hover:text-white" data-school-code="ALL" onclick="selectAdminMeetingSchool('ALL')">All schools</button>
                            <?php foreach ($managedSchools as $meetingNavSchool): ?>
                                <button type="button" class="meeting-nav-item w-full rounded-md px-3 py-2 text-left text-xs text-slate-300 transition hover:bg-white/5 hover:text-white" data-school-code="<?php echo htmlspecialchars($meetingNavSchool['code'], ENT_QUOTES, 'UTF-8'); ?>" onclick="selectAdminMeetingSchool('<?php echo htmlspecialchars($meetingNavSchool['code'], ENT_QUOTES, 'UTF-8'); ?>')"><?php echo htmlspecialchars($meetingNavSchool['name'], ENT_QUOTES, 'UTF-8'); ?></button>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <button onclick="switchTab('meetings')" data-tab="meetings" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                            <i class="fa-solid fa-calendar-days w-4 text-center text-sky-300"></i>
                            <span>School Meetings</span>
                        </button>
                    <?php endif; ?>
                    <button onclick="switchTab('infrastructure')" data-tab="infrastructure" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                        <i class="fa-solid fa-building-columns w-4 text-center text-teal-400"></i>
                        <span>Infrastructure & Facilities</span>
                    </button>
                    <button onclick="switchTab('school-issues')" data-tab="school-issues" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                        <i class="fa-solid fa-list-check w-4 text-center text-amber-300"></i>
                        <span>School Needs &amp; Follow-up</span>
                    </button>
                </div>

                <!-- Group 4: GOVERNANCE -->
                <div class="space-y-1">
                    <div class="px-3 pb-1.5 text-[10px] font-bold uppercase tracking-widest text-slate-400/80">Governance</div>
                    <button onclick="switchTab('reports')" data-tab="reports" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                        <i class="fa-solid fa-file-chart-column w-4 text-center text-emerald-300"></i>
                        <i class="fa-solid fa-file-lines w-4 text-center text-emerald-300 hidden"></i>
                        <span>Reports & Analytics</span>
                    </button>
                    <button onclick="switchTab('documents')" data-tab="documents" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                        <i class="fa-solid fa-folder-closed w-4 text-center text-amber-300"></i>
                        <span>Document Repository</span>
                    </button>
                    <button onclick="switchTab('audit')" data-tab="audit" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                        <i class="fa-solid fa-shield-halved w-4 text-center text-rose-400"></i>
                        <span>Audit & Activity Logs</span>
                    </button>
                    <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                        <button onclick="switchTab('users')" data-tab="users" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                            <i class="fa-solid fa-users-gear w-4 text-center text-sky-300"></i>
                            <span>Manage users</span>
                        </button>
                    <?php endif; ?>
                </div>
            </nav>

            <!-- Compact User Profile Footer -->
            <div class="p-3.5 border-t border-white/10 bg-black/20">
                <div class="flex items-center gap-3">
                    <div id="user-avatar" class="w-9 h-9 rounded-full bg-ame-green border border-ame-gold text-white font-heading font-bold text-xs flex items-center justify-center shrink-0">
                        <?php echo htmlspecialchars($displayInitials, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <div class="min-w-0 flex-1">
                        <div class="user-display-name text-xs font-bold text-white truncate"><?php echo htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="user-display-role text-[11px] text-ame-gold truncate"><?php echo htmlspecialchars($displayRole, ENT_QUOTES, 'UTF-8'); ?></div>
                    </div>
                </div>
                <div id="sidebar-scope-pill" class="mt-2.5 px-2.5 py-1.5 rounded-md bg-white/5 border border-white/10 text-[11px] text-slate-300 flex items-center gap-2">
                    <i class="fa-solid fa-globe text-emerald-400 text-[10px]"></i>
                    <span class="truncate">Scope: All 8 Schools</span>
                </div>
            </div>
        </aside>

        <!-- MAIN WORKSPACE -->
        <div class="flex-1 flex flex-col min-w-0">

            <!-- TOP COMMAND BAR -->
            <header class="bg-white border-b border-slate-200 sticky top-0 z-20">
                <div class="h-16 px-4 sm:px-6 flex items-center justify-between gap-4">
                    
                    <!-- Left: Mobile Toggle & Breadcrumbs -->
                    <div class="flex items-center gap-3 min-w-0">
                        <button onclick="toggleMobileSidebar()" class="lg:hidden p-2 rounded-lg text-slate-600 hover:bg-slate-100">
                            <i class="fa-solid fa-bars"></i>
                        </button>
                        <div class="flex items-center gap-2 text-xs text-slate-500 truncate">
                            <span class="hidden sm:inline font-medium text-slate-400">AME-SMS</span>
                            <i class="fa-solid fa-chevron-right text-[9px] hidden sm:inline text-slate-300"></i>
                            <span id="breadcrumb-current" class="font-heading font-bold text-sm sm:text-base text-ame-navy truncate"><?php echo $currentUser['role_code'] === 'TEACHER' ? 'My teaching' : 'School overview'; ?></span>
                        </div>
                    </div>

                    <!-- Center: Global Search Bar (Cmd+K style) -->
                    <div class="hidden xl:flex items-center relative w-72">
                        <i class="fa-solid fa-magnifying-glass text-slate-400 text-xs absolute left-3"></i>
                        <input type="text" id="global-search-input" onkeyup="handleGlobalSearch(event)" placeholder="Search schools, students, staff..." class="w-full pl-8 pr-12 py-1.5 text-xs bg-slate-50 border border-slate-200 rounded-lg text-slate-800 placeholder-slate-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-ame-green/30 focus:border-ame-green transition">
                        <kbd class="absolute right-2.5 text-[10px] font-mono font-semibold text-slate-400 bg-white border border-slate-200 px-1.5 py-0.2 rounded">⌘K</kbd>
                    </div>

                    <!-- Right: Authenticated User -->
                    <div class="flex items-center gap-2">
                        <div id="action-reminders-root" class="relative">
                            <button id="action-reminders-toggle" type="button" onclick="toggleActionReminders()" aria-expanded="false" aria-controls="action-reminders-panel" aria-label="Notifications and reminders" class="relative inline-flex h-9 w-9 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-600 hover:bg-slate-50">
                                <i class="fa-solid fa-bell" aria-hidden="true"></i>
                                <span id="action-reminders-count" class="hidden absolute -right-1 -top-1 min-w-5 rounded-full bg-rose-600 px-1 text-center text-[10px] font-bold leading-5 text-white">0</span>
                            </button>
                            <section id="action-reminders-panel" class="hidden absolute right-0 top-full z-[70] mt-2 w-[min(90vw,24rem)] overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xl" aria-labelledby="action-reminders-title">
                                <div class="flex items-center justify-between border-b border-slate-100 px-4 py-3">
                                    <div>
                                        <h2 id="action-reminders-title" class="text-sm font-bold text-ame-navy">Notifications &amp; reminders</h2>
                                        <p class="mt-0.5 text-[11px] text-slate-500">Open items that may need your attention.</p>
                                    </div>
                                    <button type="button" onclick="loadActionReminders()" class="rounded-md border border-slate-200 px-2.5 py-1.5 text-[11px] font-semibold text-slate-600 hover:bg-slate-50">Refresh</button>
                                </div>
                                <div id="action-reminders-list" class="max-h-[65vh] overflow-y-auto p-3" role="status" aria-live="polite">
                                    <p class="text-xs text-slate-500">Loading action reminders…</p>
                                </div>
                            </section>
                        </div>
                        <div class="flex items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5">
                            <span class="text-right"><strong class="user-display-name block text-xs text-ame-navy"><?php echo htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8'); ?></strong><span class="user-display-role block text-[10px] text-slate-500"><?php echo htmlspecialchars($displayRole, ENT_QUOTES, 'UTF-8'); ?></span></span>
                            <a href="<?php echo htmlspecialchars(ame_app_url('logout.php'), ENT_QUOTES, 'UTF-8'); ?>" class="rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100">Sign out</a>
                        </div>
                        <?php if ($currentUser['is_admin']): ?>
                            <button type="button" onclick="switchTab('users')" class="rounded-md bg-ame-navy px-3 py-2 text-xs font-semibold text-white">Manage users</button>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Institution Scope Lock Security Strip -->
                <div id="scope-lock-bar" class="px-4 sm:px-6 py-1.5 bg-slate-900 text-slate-200 text-[11px] flex flex-wrap items-center justify-between gap-2 border-t border-slate-800">
                    <div class="flex items-center gap-2">
                        <span id="scope-lock-badge" class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 font-semibold">
                            <i class="fa-solid fa-lock-open text-[10px]"></i> Global Cross-School Scope
                        </span>
                        <span id="scope-lock-desc" class="text-slate-300">Records are restricted to the active school scope.</span>
                    </div>
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-slate-300 text-[10px]">
                        <span class="inline-flex items-center gap-1.5 text-white">
                            <i class="fa-regular fa-calendar text-amber-300" aria-hidden="true"></i>
                            <time datetime="<?php echo htmlspecialchars($currentDate->format('Y-m-d'), ENT_QUOTES, 'UTF-8'); ?>" aria-label="Current date in Eswatini" title="<?php echo htmlspecialchars($currentDate->format('l, j F Y'), ENT_QUOTES, 'UTF-8'); ?>">
                                <span class="sm:hidden"><?php echo htmlspecialchars($currentDate->format('j M'), ENT_QUOTES, 'UTF-8'); ?></span>
                                <span class="hidden sm:inline"><?php echo htmlspecialchars($currentDate->format('D, j M Y'), ENT_QUOTES, 'UTF-8'); ?></span>
                            </time>
                        </span>
                        <span>Academic Year 2026</span>
                        <span>•</span>
                        <span>Verified school scope</span>
                    </div>
                </div>
            </header>

            <!-- MAIN CONTENT VIEWPORT -->
            <main class="flex-1 p-4 sm:p-6 lg:p-8 max-w-[1440px] w-full mx-auto space-y-6">

                <!-- ========================================================= -->
                <!-- TAB 1: EXECUTIVE DASHBOARD                                -->
                <!-- ========================================================= -->
                <section id="view-dashboard" class="view-section space-y-6">

                    <?php if ($currentUser['role_code'] === 'TEACHER'): ?>
                        <div class="rounded-2xl bg-gradient-to-br from-ame-navy to-emerald-900 p-6 text-white shadow-card">
                            <div class="flex flex-wrap items-end justify-between gap-5">
                                <div>
                                    <div class="text-[11px] font-bold uppercase tracking-[0.16em] text-emerald-200">Teacher workspace</div>
                                    <h1 class="mt-1 font-heading text-2xl font-extrabold tracking-tight sm:text-3xl">My teaching overview</h1>
                                    <p class="mt-2 text-sm text-slate-200">Welcome, <?php echo htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8'); ?>. Focus on your classes, learners, and their progress.</p>
                                </div>
                                <div class="flex flex-wrap items-end gap-2">
                                    <label class="text-xs font-semibold text-slate-100">Academic year
                                        <input id="teacher-overview-year" type="number" min="2000" max="2100" value="<?php echo $currentAcademicYear; ?>" onchange="loadTeacherOverview(); loadTeacherPlanner();" class="mt-1 block w-28 rounded-md border border-white/30 bg-white px-3 py-2 text-slate-900">
                                    </label>
                                    <label class="text-xs font-semibold text-slate-100">Term
                                        <select id="teacher-overview-term" onchange="loadTeacherOverview(); loadTeacherPlanner();" class="mt-1 block rounded-md border border-white/30 bg-white px-3 py-2 text-slate-900">
                                            <option value="1"<?php echo $currentAcademicTerm === 1 ? ' selected' : ''; ?>>Term 1</option>
                                            <option value="2"<?php echo $currentAcademicTerm === 2 ? ' selected' : ''; ?>>Term 2</option>
                                            <option value="3"<?php echo $currentAcademicTerm === 3 ? ' selected' : ''; ?>>Term 3</option>
                                        </select>
                                    </label>
                                </div>
                            </div>
                        </div>
                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                            <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-card"><span class="text-[11px] font-semibold text-slate-500">My classes</span><div id="teacher-overview-class-count" class="mt-1 text-2xl font-extrabold text-ame-navy">—</div></div>
                            <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-card"><span class="text-[11px] font-semibold text-slate-500">Learner records in my classes</span><div id="teacher-overview-learner-count" class="mt-1 text-2xl font-extrabold text-ame-navy">—</div></div>
                            <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 shadow-card"><span class="text-[11px] font-semibold text-emerald-700">Assessments recorded</span><div id="teacher-overview-assessment-count" class="mt-1 text-2xl font-extrabold text-ame-green">—</div></div>
                            <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 shadow-card"><span class="text-[11px] font-semibold text-amber-800">Open planner tasks</span><div id="teacher-planner-open-task-count" class="mt-1 text-2xl font-extrabold text-amber-700">—</div></div>
                            <div class="rounded-xl border border-sky-200 bg-sky-50 p-4 shadow-card"><span class="text-[11px] font-semibold text-sky-800">Parent messages awaiting reply</span><div id="teacher-overview-message-count" class="mt-1 text-2xl font-extrabold text-sky-800">—</div></div>
                        </div>
                        <div class="grid items-start gap-4 xl:grid-cols-3">
                            <div class="order-2 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-card xl:col-span-3">
                                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                                    <div><h2 class="font-heading text-sm font-bold text-ame-navy">My classes and learners</h2><p class="mt-1 text-xs text-slate-500">Choose a class to view its learners or enter assessment marks.</p></div>
                                    <div class="flex flex-wrap gap-2">
                                        <button type="button" onclick="switchTab('class-list')" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Open class list</button>
                                        <button type="button" onclick="switchTab('attendance')" class="rounded-md bg-ame-green px-3 py-2 text-xs font-semibold text-white hover:bg-ame-greenHover">Take attendance</button>
                                    </div>
                                </div>
                                <div id="teacher-overview-classes" class="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-3">
                                    <div class="rounded-lg border border-slate-200 bg-slate-50 p-4 text-xs text-slate-500">Loading your classes…</div>
                                </div>
                            </div>
                            <div class="order-1 grid items-start gap-4 xl:col-span-3 xl:grid-cols-3">
                                <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-card xl:col-span-2">
                                    <div class="flex items-center justify-between gap-2 border-b border-slate-100 px-4 py-3">
                                        <div><h2 class="font-heading text-sm font-bold text-ame-navy">My planner</h2><p class="mt-1 text-[11px] text-slate-500">Classes, meetings, and task dates</p></div>
                                        <div class="flex items-center gap-1">
                                            <span class="mr-1 rounded-full bg-sky-50 px-2 py-1 text-[10px] font-semibold text-sky-800">Staff meetings: <span id="teacher-overview-meeting-count">—</span></span>
                                            <button id="teacher-planner-previous" type="button" class="rounded-md border border-slate-200 px-2 py-1 text-xs font-bold text-slate-600 hover:bg-slate-50" aria-label="Previous month">‹</button>
                                            <button id="teacher-planner-next" type="button" class="rounded-md border border-slate-200 px-2 py-1 text-xs font-bold text-slate-600 hover:bg-slate-50" aria-label="Next month">›</button>
                                        </div>
                                    </div>
                                    <div class="p-3">
                                        <div id="teacher-planner-month" class="mb-2 text-center text-xs font-bold text-ame-navy" aria-live="polite"></div>
                                        <div class="grid grid-cols-7 gap-1 text-center text-[10px] font-semibold text-slate-400" aria-hidden="true">
                                            <span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span>
                                        </div>
                                        <div id="teacher-planner-calendar" class="mt-1 grid grid-cols-7 gap-1" aria-label="Monthly planner calendar"></div>
                                        <div class="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-[10px] text-slate-500">
                                            <span><i class="mr-1 inline-block h-2 w-2 rounded-full bg-ame-green"></i>Classes</span>
                                            <span><i class="mr-1 inline-block h-2 w-2 rounded-full bg-amber-500"></i>Tasks</span>
                                            <span><i class="mr-1 inline-block h-2 w-2 rounded-full bg-sky-500"></i>Meetings</span>
                                        </div>
                                        <div class="mt-3 border-t border-slate-100 pt-3">
                                            <div id="teacher-planner-selected-date" class="text-xs font-bold text-ame-navy"></div>
                                            <div id="teacher-planner-agenda" class="mt-2 space-y-2" aria-live="polite"><p class="text-[11px] text-slate-500">Loading your planner…</p></div>
                                        </div>
                                    </div>
                                </section>
                                <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-card xl:col-span-1">
                                    <div class="flex items-center justify-between gap-2 border-b border-slate-100 px-4 py-3">
                                        <div><h2 class="font-heading text-sm font-bold text-ame-navy">My tasks</h2><p class="mt-1 text-[11px] text-slate-500">Personal reminders and follow-ups</p></div>
                                        <button id="teacher-planner-add-button" type="button" class="rounded-md bg-ame-green px-2.5 py-1.5 text-[11px] font-semibold text-white hover:bg-ame-greenHover">Add task</button>
                                    </div>
                                    <form id="teacher-planner-task-form" class="hidden space-y-2 border-b border-slate-100 bg-slate-50 p-3">
                                        <label class="block text-[11px] font-semibold text-slate-700">Task
                                            <input name="title" type="text" maxlength="160" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-2.5 py-2 text-xs" placeholder="e.g. Prepare Grade 5 assessments">
                                        </label>
                                        <div class="grid grid-cols-2 gap-2">
                                            <label class="text-[11px] font-semibold text-slate-700">Due date
                                                <input name="due_date" type="date" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-2 py-2 text-xs">
                                            </label>
                                            <label class="text-[11px] font-semibold text-slate-700">Time (optional)
                                                <input name="due_time" type="time" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-2 py-2 text-xs">
                                            </label>
                                        </div>
                                        <label class="block text-[11px] font-semibold text-slate-700">Notes (optional)
                                            <textarea name="description" rows="2" maxlength="1000" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-2.5 py-2 text-xs"></textarea>
                                        </label>
                                        <div class="flex justify-end gap-2">
                                            <button id="teacher-planner-cancel-button" type="button" class="rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-[11px] font-semibold text-slate-600">Cancel</button>
                                            <button type="submit" class="rounded-md bg-ame-navy px-3 py-1.5 text-[11px] font-semibold text-white">Save task</button>
                                        </div>
                                    </form>
                                    <div id="teacher-planner-task-status" class="sr-only" aria-live="polite"></div>
                                    <div id="teacher-planner-task-list" class="max-h-[360px] divide-y divide-slate-100 overflow-y-auto px-3">
                                        <p class="py-3 text-[11px] text-slate-500">Loading tasks…</p>
                                    </div>
                                </section>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div id="school-operations-overview" class="<?php echo $currentUser['role_code'] === 'TEACHER' ? 'hidden ' : ''; ?>space-y-6">
                    <?php if ($currentUser['role_code'] === 'TEACHER'): ?>
                        <div class="rounded-xl border border-emerald-200 bg-emerald-50/70 px-5 py-4">
                            <div class="text-[11px] font-bold uppercase tracking-wider text-emerald-800">Teaching profile</div>
                            <div class="mt-1 flex flex-wrap items-baseline gap-x-5 gap-y-1 text-sm text-slate-700">
                                <span class="font-semibold text-ame-navy"><?php echo htmlspecialchars($teacherProfile['subject'] ?? 'Subject not set', ENT_QUOTES, 'UTF-8'); ?></span>
                                <span><?php echo htmlspecialchars($teacherProfile['qualification'] ?? 'Qualification not set', ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php if (!empty($teacherProfile['staff_number'])): ?><span class="text-slate-500">Staff no. <?php echo htmlspecialchars($teacherProfile['staff_number'], ENT_QUOTES, 'UTF-8'); ?></span><?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Executive Header Card -->
                    <div class="executive-header rounded-2xl p-6 sm:p-7 flex flex-col md:flex-row md:items-center justify-between gap-5">
                        <div>
                            <div class="flex items-center gap-2 mb-1">
                                <span class="text-[11px] font-bold uppercase tracking-[0.16em] text-emerald-300">18th Episcopal District • Kingdom of Eswatini</span>
                            </div>
                            <h1 id="dash-heading" class="font-heading text-2xl sm:text-3xl font-extrabold text-white tracking-tight">
                                School Operations Overview
                            </h1>
                            <p id="dash-subheading" class="text-xs sm:text-sm text-slate-200 mt-1.5 max-w-2xl">
                                Key performance indicators and priorities for your school.
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                            <button onclick="switchTab('gis')" class="px-4 py-2.5 rounded-lg border border-white/20 bg-white/10 text-white font-semibold text-xs hover:bg-white/15 transition flex items-center gap-2 backdrop-blur-sm">
                                <i class="fa-solid fa-map-location-dot text-amber-300"></i> Open GIS Map
                            </button>
                            <button id="dash-primary-action" onclick="openReceiptModal()" class="<?php echo $currentUser['is_admin'] ? 'hidden ' : ''; ?>px-4 py-2.5 rounded-lg bg-amber-400 text-slate-950 font-bold text-xs hover:bg-amber-300 transition shadow-lg shadow-slate-950/10 flex items-center gap-2">
                                <i class="fa-solid fa-plus"></i> Record Levy Receipt
                            </button>
                        </div>
                    </div>

                    <?php if ($currentUser['role_code'] === 'TEACHER'): ?>
                        <div class="rounded-xl border border-sky-200 bg-white p-5 shadow-card">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <div class="flex items-center gap-2">
                                        <h2 class="font-heading text-sm font-bold text-ame-navy">Staff Meetings</h2>
                                        <span class="rounded-full bg-sky-50 px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide text-sky-800">For your school</span>
                                    </div>
                                    <p id="teacher-meetings-summary" class="mt-1 text-xs text-slate-500" aria-live="polite">Loading staff meetings…</p>
                                </div>
                                <button type="button" onclick="switchTab('meetings')" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">View meeting schedule</button>
                            </div>
                            <div id="teacher-staff-meetings-list" class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-500">Loading staff meetings…</div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- 4 EXECUTIVE KPI STAT CARDS -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 <?php echo $disciplinaryCaseCount !== null ? 'xl:grid-cols-5' : 'xl:grid-cols-4'; ?> gap-4">
                        
                        <!-- KPI 1: Total Enrolment -->
                        <div id="kpi-enrolment-card" class="executive-kpi kpi-enrolment bg-white rounded-xl p-5 border shadow-card">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-semibold text-slate-500">Enrolled learners</span>
                                <span class="w-8 h-8 rounded-lg bg-emerald-50 text-ame-green flex items-center justify-center text-sm">
                                    <i class="fa-solid fa-user-graduate"></i>
                                </span>
                            </div>
                            <div class="mt-3 flex items-baseline justify-between">
                                <span id="kpi-enrolment" class="kpi-value font-heading font-extrabold text-slate-900 tabular-nums">0</span>
                                <span class="inline-flex items-center gap-1 text-[11px] font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700">
                                    <i class="fa-solid fa-arrow-up text-[9px]"></i> 2026 Roll
                                </span>
                            </div>
                            <p id="kpi-enrolment-foot" class="text-xs text-slate-500 mt-2">Enrolled this academic year</p>
                        </div>

                        <!-- KPI 2: Active Teaching Staff -->
                        <div class="executive-kpi kpi-staff bg-white rounded-xl p-5 border shadow-card">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-semibold text-slate-500">Active Teaching Staff</span>
                                <span class="w-8 h-8 rounded-lg bg-blue-50 text-ame-navy flex items-center justify-center text-sm">
                                    <i class="fa-solid fa-chalkboard-user"></i>
                                </span>
                            </div>
                            <div class="mt-3 flex items-baseline justify-between">
                                <span id="kpi-teachers" class="kpi-value font-heading font-extrabold text-slate-900 tabular-nums">0</span>
                                <span id="kpi-ratio-badge" class="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 tabular-nums">
                                    Ratio pending
                                </span>
                            </div>
                            <p id="kpi-teachers-foot" class="text-xs text-slate-500 mt-2">Registered active teaching staff</p>
                        </div>

                        <!-- KPI 3: Infrastructure Portfolio -->
                        <div class="executive-kpi kpi-infrastructure bg-white rounded-xl p-5 border shadow-card">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-semibold text-slate-500">Registered classrooms</span>
                                <span class="w-8 h-8 rounded-lg bg-amber-50 text-amber-700 flex items-center justify-center text-sm">
                                    <i class="fa-solid fa-building-wheat"></i>
                                </span>
                            </div>
                            <div class="mt-3 flex items-baseline justify-between">
                                <span id="kpi-infra-val" class="kpi-value font-heading font-extrabold text-slate-900 tabular-nums">0</span>
                                <span id="kpi-classrooms-badge" class="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 tabular-nums">
                                    School total
                                </span>
                            </div>
                            <p id="kpi-infra-foot" class="text-xs text-slate-500 mt-2">Classrooms recorded in the registry</p>
                        </div>

                        <!-- KPI 4: School Levy Collection (STRICTLY HIDDEN FOR SECRETARY) -->
                        <div id="kpi-finance-card" class="executive-kpi kpi-finance bg-white rounded-xl p-5 border shadow-card relative">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-semibold text-slate-500">Levy collected</span>
                                <span class="w-8 h-8 rounded-lg bg-ame-goldSoft text-ame-gold flex items-center justify-center text-sm border border-ame-gold/30">
                                    <i class="fa-solid fa-coins"></i>
                                </span>
                            </div>
                            <div class="mt-3 flex items-baseline justify-between">
                                <span id="kpi-levy-val" class="kpi-value font-heading font-extrabold text-ame-green tabular-nums">E28,810</span>
                                <span id="kpi-levy-pct" class="text-[11px] font-bold px-2 py-0.5 rounded-full bg-emerald-50 text-ame-green tabular-nums">
                                    —
                                </span>
                            </div>
                            <div class="mt-2.5">
                                <div id="kpi-levy-progress" class="w-full bg-slate-100 rounded-full h-1.5 overflow-hidden">
                                    <div id="kpi-levy-bar" class="bg-ame-green h-1.5 rounded-full transition-all duration-300" style="width: 82.9%"></div>
                                </div>
                                <div class="flex justify-between text-[11px] text-slate-400 mt-1 tabular-nums">
                                    <span>Collected</span>
                                    <span id="kpi-levy-target">Target: E34,750</span>
                                </div>
                            </div>
                        </div>
                        <?php if ($disciplinaryCaseCount !== null): ?>
                            <div class="executive-kpi bg-white rounded-xl p-5 border shadow-card" style="--kpi-accent:#E11D48">
                                <div class="flex items-center justify-between">
                                    <span class="text-xs font-semibold text-slate-500">Disciplinary cases</span>
                                    <span class="w-8 h-8 rounded-lg bg-rose-50 text-rose-700 flex items-center justify-center text-sm"><i class="fa-solid fa-clipboard-list"></i></span>
                                </div>
                                <div class="mt-3"><span class="kpi-value font-heading font-extrabold text-slate-900 tabular-nums"><?php echo number_format($disciplinaryCaseCount); ?></span></div>
                                <button type="button" onclick="switchTab('discipline')" class="mt-2 text-xs font-semibold text-ame-green hover:underline"><?php echo number_format($disciplinaryPendingCount); ?> awaiting review · Open case register</button>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- ANALYTICS CHARTS ROW -->
                    <div id="dashboard-charts-row" class="grid grid-cols-1 lg:grid-cols-12 gap-6">
                        
                        <!-- Chart 1: Enrolment vs Capacity -->
                        <div id="chart-enrolment-wrapper" class="lg:col-span-7 bg-white rounded-xl p-5 border border-slate-200 shadow-card">
                            <div class="flex items-center justify-between mb-4">
                                <div>
                                    <h3 class="font-heading font-bold text-sm text-ame-navy">Enrolment vs. Classroom Capacity</h3>
                                    <p class="text-xs text-slate-500">2026 student roll benchmarked against standard 35-learner classroom capacity</p>
                                </div>
                                <span class="text-[11px] font-semibold px-2.5 py-1 rounded-md bg-slate-100 text-slate-600">2026 Registry</span>
                            </div>
                            <div class="h-72">
                                <canvas id="enrolmentChart"></canvas>
                            </div>
                        </div>

                        <!-- Chart 2: School Levy Collection vs Target (HIDDEN FOR SECRETARY) -->
                        <div id="chart-levy-wrapper" class="lg:col-span-5 bg-white rounded-xl p-5 border border-slate-200 shadow-card flex flex-col justify-between">
                            <div>
                                <div class="flex items-center justify-between mb-1">
                                    <h3 class="font-heading font-bold text-sm text-ame-navy">School Levy Collection vs. Target</h3>
                                    <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-amber-50 text-amber-800 border border-amber-200">Financial Scope</span>
                                </div>
                                <p class="text-xs text-slate-500 mb-4">Annual levy mobilization per institution (SZL)</p>
                                <div class="h-60">
                                    <canvas id="levyChart"></canvas>
                                </div>
                            </div>
                            <div class="pt-3 border-t border-slate-100 flex items-center justify-between text-xs text-slate-500">
                                <span>100% Target Achieved:</span>
                                <span class="font-semibold text-ame-green">Hillside High & Hhohho Primary</span>
                            </div>
                        </div>

                        <!-- Non-Financial Academic & Compliance Card (SHOWN ONLY FOR SECRETARY) -->
                        <div id="secretary-academic-panel" class="hidden lg:col-span-5 bg-white rounded-xl p-5 border border-slate-200 shadow-card flex flex-col justify-between">
                            <div>
                                <div class="flex items-center justify-between mb-2">
                                    <h3 class="font-heading font-bold text-sm text-ame-navy">Academic & Policy Compliance</h3>
                                    <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-sky-50 text-sky-700 border border-sky-200">Secretary View</span>
                                </div>
                                <p class="text-xs text-slate-500 mb-4">National Examination Benchmarks & Board Directives</p>
                                <div class="space-y-3">
                                    <div class="p-3.5 rounded-lg bg-slate-50 border border-slate-200/80 flex items-center justify-between">
                                        <div>
                                            <div class="text-xs font-semibold text-slate-700">Junior Certificate (JC) Pass Rate</div>
                                            <div class="text-[11px] text-slate-500">Hillside AME High School</div>
                                        </div>
                                        <span class="font-heading font-extrabold text-lg text-ame-green tabular-nums">96.6%</span>
                                    </div>
                                    <div class="p-3.5 rounded-lg bg-slate-50 border border-slate-200/80 flex items-center justify-between">
                                        <div>
                                            <div class="text-xs font-semibold text-slate-700">Grade 7 Primary Average Pass Rate</div>
                                            <div class="text-[11px] text-slate-500">12.3% Distinction Rate across network</div>
                                        </div>
                                        <span class="font-heading font-extrabold text-lg text-ame-navy tabular-nums">85.5%</span>
                                    </div>
                                    <div class="p-3.5 rounded-lg bg-emerald-50/60 border border-emerald-200/80">
                                        <div class="text-xs font-bold text-ame-green">2026 Standardized Uniform Rollout</div>
                                        <p class="text-[11px] text-slate-600 mt-0.5">Forest Green jersey & check dress policy active across all schools.</p>
                                    </div>
                                </div>
                            </div>
                            <div class="pt-3 border-t border-slate-100 text-[11px] text-slate-400 flex items-center gap-1.5">
                                <i class="fa-solid fa-eye-slash"></i> Financial charts & currency figures omitted per RBAC Section 6.1
                            </div>
                        </div>
                    </div>
                    </div>

                    <div id="early-warning-panel" class="rounded-xl border border-slate-200 bg-white shadow-card overflow-hidden">
                        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                            <div><h3 class="font-heading text-sm font-bold text-ame-navy"><?php echo in_array($currentUser['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL'], true) ? 'Academic & support priorities' : ($currentUser['role_code'] === 'TEACHER' ? 'Attendance & learner performance' : 'Early-warning watchlist'); ?></h3><p class="mt-1 text-xs text-slate-500"><?php echo in_array($currentUser['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL'], true) ? 'Summary indicators for the selected school scope.' : ($currentUser['role_code'] === 'TEACHER' ? 'Review attendance, assessment results, and support needs for learners who may need follow-up.' : 'Risk is based on assessment performance, attendance, and overdue support follow-ups.'); ?></p></div>
                            <div class="flex flex-wrap items-center gap-2">
                                <label class="text-xs font-semibold text-slate-600">Year<input id="early-warning-year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" onchange="loadEarlyWarnings()" class="ml-2 w-24 rounded-md border border-slate-300 px-2 py-2"></label>
                                <label class="text-xs font-semibold text-slate-600">Term<select id="early-warning-term" onchange="loadEarlyWarnings()" class="ml-2 rounded-md border border-slate-300 bg-white px-2 py-2"><option value="1">Term 1</option><option value="2">Term 2</option><option value="3">Term 3</option></select></label>
                                <button type="button" onclick="loadEarlyWarnings()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Refresh alerts</button>
                            </div>
                        </div>
                        <div id="early-warning-summary" class="grid gap-3 p-4 sm:grid-cols-2 <?php echo in_array($currentUser['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL'], true) ? 'xl:grid-cols-4' : 'xl:grid-cols-7'; ?>"></div>
                        <?php if (!in_array($currentUser['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL'], true)): ?>
                            <div class="mx-4 mb-4 rounded-lg border border-slate-200 bg-slate-50 p-4">
                                <div class="flex flex-wrap items-center justify-between gap-2"><h4 class="text-xs font-bold text-ame-navy">Support follow-ups needing attention</h4><span class="text-[11px] text-slate-500">Overdue or due within 7 days</span></div>
                                <div id="early-warning-followups" class="mt-3 space-y-2"><p class="text-xs text-slate-500">Loading follow-ups…</p></div>
                            </div>
                        <?php endif; ?>
                        <?php if (!in_array($currentUser['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL'], true)): ?>
                            <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-[11px] uppercase text-slate-500"><tr><th class="px-4 py-3">Student</th><th class="px-4 py-3">Class / Subject</th><th class="px-4 py-3">Risk</th><th class="px-4 py-3">Indicators</th><th class="px-4 py-3">Support cases</th></tr></thead><tbody id="early-warning-body" class="divide-y divide-slate-100"><tr><td colspan="5" class="px-4 py-4 text-slate-500">Loading early-warning data…</td></tr></tbody></table></div>
                        <?php endif; ?>
                    </div>

                    <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                        <section id="staff-contract-alert-panel" class="rounded-xl border border-amber-200 bg-white shadow-card overflow-hidden">
                            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-amber-100 px-5 py-4">
                                <div><h3 class="font-heading text-sm font-bold text-ame-navy">Staff reminders</h3><p class="mt-1 text-xs text-slate-500">Review contract dates and retirement details in the Staff Directory.</p></div>
                                <button type="button" onclick="switchTab('staff')" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Open Staff Directory</button>
                            </div>
                            <div id="staff-contract-alerts" class="space-y-3 p-4" aria-live="polite"><p class="text-xs text-slate-500">Loading staff contract dates…</p></div>
                        </section>
                    <?php endif; ?>

                    <!-- BOTTOM ROW: QUICK INSTITUTION REGISTRY -->
                    <div id="school-admin-dashboard-panels" class="<?php echo $currentUser['role_code'] === 'TEACHER' ? 'hidden ' : ''; ?>space-y-6">
                    <div class="grid grid-cols-1">
                        
                        <!-- Quick Institution Directory -->
                        <div id="dashboard-registry-panel" class="bg-white rounded-xl border border-slate-200 shadow-card overflow-hidden">
                            <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
                                <div>
                                    <h3 class="font-heading font-bold text-sm text-ame-navy">School comparison</h3>
                                    <p class="text-xs text-slate-500">Enrolment and staffing across registered schools</p>
                                </div>
                                <button onclick="switchTab('schools')" class="text-xs font-semibold text-ame-green hover:text-ame-greenHover">View Full Directory →</button>
                            </div>
                            <div class="overflow-x-auto">
                                <table class="w-full text-left border-collapse text-xs">
                                    <thead>
                                        <tr class="bg-slate-50 text-slate-500 border-b border-slate-200 text-[11px] uppercase tracking-wider">
                                            <th class="py-2.5 px-4 font-semibold">Institution</th>
                                            <th class="py-2.5 px-4 font-semibold">Region</th>
                                            <th class="py-2.5 px-4 font-semibold text-right">Learners</th>
                                            <th class="py-2.5 px-4 font-semibold text-right">Ratio</th>
                                            <th class="py-2.5 px-4 font-semibold text-right">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody id="dashboard-quick-schools" class="divide-y divide-slate-100">
                                        <!-- Populated via JS -->
                                    </tbody>
                                </table>
                            </div>
                        </div>

                    </div>
                    </div>
                </section>

                <!-- ========================================================= -->
                <!-- TAB 2: SCHOOLS REGISTRY                                  -->
                <!-- ========================================================= -->
                <section id="view-schools" class="view-section hidden space-y-5">
                    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-card flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h2 class="font-heading font-bold text-lg text-ame-navy"><?php echo $currentUser['is_admin'] ? 'Central Registry of AME Schools' : 'Your School Registry'; ?></h2>
                            <p class="text-xs text-slate-500"><?php echo $currentUser['is_admin'] ? 'Live central registry of active school records.' : 'School information scoped to your institution.'; ?></p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2.5">
                            <?php if ($currentUser['is_admin']): ?>
                                <select id="region-filter" onchange="renderSchoolsDirectory()" class="text-xs border border-slate-300 rounded-lg px-3 py-2 bg-white font-medium text-slate-700 focus:outline-none focus:ring-2 focus:ring-ame-green">
                                    <option value="ALL">All Regions (Eswatini)</option>
                                    <option value="Hhohho">Hhohho Region</option>
                                    <option value="Manzini">Manzini Region</option>
                                    <option value="Shiselweni">Shiselweni Region</option>
                                    <option value="Lubombo">Lubombo Region</option>
                                </select>
                            <?php else: ?>
                                <span class="inline-flex items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-semibold text-ame-green">
                                    <i class="fa-solid fa-location-dot" aria-hidden="true"></i>
                                    <?php echo htmlspecialchars($currentSchoolRegion, ENT_QUOTES, 'UTF-8'); ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($currentUser['is_admin']): ?>
                                <input type="text" id="school-search-input" onkeyup="renderSchoolsDirectory()" placeholder="Filter by name or Inkhundla..." class="text-xs border border-slate-300 rounded-lg px-3.5 py-2 w-56 focus:outline-none focus:ring-2 focus:ring-ame-green">
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="bg-white rounded-xl border border-slate-200 shadow-card overflow-hidden">
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-xs">
                                <thead>
                                    <tr class="bg-slate-50 text-slate-600 border-b border-slate-200 text-[11px] uppercase tracking-wider">
                                        <th class="py-3.5 px-4 font-semibold">School & Code</th>
                                        <th class="py-3.5 px-4 font-semibold">Region / Inkhundla</th>
                                        <th class="py-3.5 px-4 font-semibold text-right">Enrolment</th>
                                        <th class="py-3.5 px-4 font-semibold text-right">Teachers</th>
                                        <th class="py-3.5 px-4 font-semibold text-right">Classrooms</th>
                                        <th class="py-3.5 px-4 font-semibold text-center">Ratio</th>
                                        <th class="py-3.5 px-4 font-semibold">Status & Land Title</th>
                                        <th class="py-3.5 px-4 font-semibold text-right">Inspect</th>
                                    </tr>
                                </thead>
                                <tbody id="schools-directory-body" class="divide-y divide-slate-100">
                                    <!-- Populated via JS -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <!-- ========================================================= -->
                <!-- TAB 3: STUDENTS & ENROLMENT                               -->
                <!-- ========================================================= -->
                <section id="view-students" class="view-section hidden space-y-5">
                    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-card flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h2 class="font-heading font-bold text-lg text-ame-navy"><?php echo $currentUser['role_code'] === 'SECRETARY' ? 'School Student List' : 'Student Enrolment & Learner Records'; ?></h2>
                            <p class="text-xs text-slate-500"><?php echo $currentUser['role_code'] === 'SECRETARY' ? 'Students and teacher-submitted class lists for your assigned school, year, and term.' : 'Includes school enrolments and teacher-submitted class lists for the selected year and term.'; ?></p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <select id="enrolment-year-filter" onchange="loadStudentsData()" class="text-xs border border-slate-300 rounded-lg px-3 py-2 bg-white font-medium">
                                <?php for ($year = $currentAcademicYear; $year >= max(2000, $currentAcademicYear - 4); $year--): ?>
                                    <option value="<?php echo $year; ?>" <?php echo $year === $currentAcademicYear ? 'selected' : ''; ?>><?php echo $year; ?></option>
                                <?php endfor; ?>
                            </select>
                            <select id="enrolment-term-filter" onchange="loadStudentsData()" class="text-xs border border-slate-300 rounded-lg px-3 py-2 bg-white font-medium">
                                <option value="0">All terms</option>
                                <option value="1">Term 1</option>
                                <option value="2">Term 2</option>
                                <option value="3">Term 3</option>
                                <option value="UNASSIGNED">Unassigned</option>
                            </select>
                            <?php if ($currentUser['is_admin']): ?>
                                <select id="student-school-filter" onchange="handleStudentSchoolChange()" class="text-xs border border-slate-300 rounded-lg px-3 py-2 bg-white font-medium">
                                    <option value="ALL">All schools</option>
                                    <?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo htmlspecialchars($managedSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?>
                                </select>
                            <?php endif; ?>
                            <select id="student-level-filter" onchange="handleStudentLevelChange()" class="text-xs border border-slate-300 rounded-lg px-3 py-2 bg-white font-medium">
                                <option value="ALL">All school levels</option>
                                <option value="Primary">Primary (Grade 1–7)</option>
                                <option value="High">High School (Form 1–5)</option>
                            </select>
                            <select id="student-grade-filter" aria-label="Filter by grade or form" onchange="renderStudentsTable()" class="text-xs border border-slate-300 rounded-lg px-3 py-2 bg-white font-medium">
                                <?php if ($currentUser['role_code'] === 'PRINCIPAL'): ?>
                                    <option value="">Choose a form / class</option>
                                    <option value="ALL">View all forms / classes</option>
                                <?php else: ?>
                                    <option value="ALL">All grades / forms</option>
                                <?php endif; ?>
                            </select>
                            <input type="search" id="student-search-input" oninput="renderStudentsTable()" placeholder="Search name, student number, or class..." class="text-xs border border-slate-300 rounded-lg px-3.5 py-2 focus:outline-none focus:ring-2 focus:ring-ame-green">
                            <button onclick="downloadEnrolmentReport()" class="px-3.5 py-2 rounded-lg border border-slate-300 bg-white text-slate-700 font-semibold text-xs hover:bg-slate-50 transition">
                                <i class="fa-solid fa-file-csv text-ame-green mr-1"></i> Download Enrolment
                            </button>
                            <?php if (in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                                <button onclick="openStudentEntry()" class="px-3.5 py-2 rounded-lg bg-ame-green text-white font-semibold text-xs hover:bg-ame-greenHover"><i class="fa-solid fa-user-plus mr-1"></i> Add learner</button>
                                <button onclick="openBulkStudentImport()" class="px-3.5 py-2 rounded-lg border border-emerald-300 bg-emerald-50 text-emerald-800 font-semibold text-xs"><i class="fa-solid fa-file-import mr-1"></i> Import learners</button>
                            <?php endif; ?>
                            <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                                <button onclick="completeForm5Year()" class="px-3.5 py-2 rounded-lg border border-amber-300 bg-amber-50 text-amber-900 font-semibold text-xs hover:bg-amber-100"><i class="fa-solid fa-graduation-cap mr-1"></i> Complete Form 5 year</button>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if (in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                        <form id="student-entry-form" onsubmit="saveStudentEntry(event)" class="hidden rounded-xl border border-emerald-200 bg-emerald-50/40 p-5">
                            <div class="mb-3"><h3 class="font-heading text-sm font-bold text-ame-navy">Add learner to enrolment</h3><p class="text-xs text-slate-600">The record is saved to the selected school and academic year.</p></div>
                            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
                                <?php if ($currentUser['is_admin']): ?>
                                    <label class="text-xs font-semibold text-slate-700 lg:col-span-2">School<select name="school_id" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="">Select school</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></label>
                                <?php endif; ?>
                                <label class="text-xs font-semibold text-slate-700">Student number<input name="student_number" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">First name<input name="first_name" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Last name<input name="last_name" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Grade / form<input name="grade_or_class" required placeholder="Form 5A or Grade 7" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Year<input name="year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Term<select name="term" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="1">Term 1</option><option value="2">Term 2</option><option value="3">Term 3</option></select></label>
                            </div>
                            <button type="submit" class="mt-4 rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Register Learner</button>
                            <p id="student-entry-status" class="mt-2 text-xs" aria-live="polite"></p>
                        </form>
                    <?php endif; ?>

                    <?php if (in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                        <div id="bulk-student-import-panel" class="hidden rounded-xl border border-sky-200 bg-sky-50/40 p-5">
                            <div class="flex flex-wrap items-end justify-between gap-3">
                                <div><h3 class="font-heading text-sm font-bold text-ame-navy">Bulk learner import</h3><p class="mt-1 text-xs text-slate-600">CSV/TXT or XLS/XLSX with quoted commas supported. Recommended columns: Student Number | First Name | Last Name | Grade / Form. Rows are checked against the school register; possible same-name matches are warnings only and are never merged automatically.</p></div>
                                <input id="bulk-student-file" type="file" accept=".csv,.txt,.xls,.xlsx" onchange="previewBulkStudents(event)" class="max-w-full text-xs">
                            </div>
                            <p id="bulk-student-status" class="mt-3 text-xs text-slate-600" aria-live="polite"></p>
                            <div class="mt-3 overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-white text-[11px] uppercase text-slate-500"><tr><th class="p-2">Row</th><th class="p-2">Student number</th><th class="p-2">First name</th><th class="p-2">Last name</th><th class="p-2">Grade / form</th><th class="p-2">Preflight checks</th></tr></thead><tbody id="bulk-student-preview" class="divide-y divide-slate-200"></tbody></table></div>
                            <button id="bulk-student-confirm" type="button" onclick="confirmBulkStudentImport()" disabled class="mt-3 rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white disabled:cursor-not-allowed disabled:opacity-50">Confirm learner import</button>
                            <button type="button" onclick="document.getElementById('bulk-student-import-panel').classList.add('hidden')" class="mt-3 ml-2 rounded-md border border-slate-300 bg-white px-4 py-2 text-xs font-semibold">Cancel</button>
                        </div>
                    <?php endif; ?>

                    <div id="student-filter-prompt" class="<?php echo $currentUser['role_code'] === 'PRINCIPAL' ? '' : 'hidden'; ?> rounded-xl border border-sky-200 bg-sky-50 p-5">
                        <h3 class="font-heading text-sm font-bold text-ame-navy">Choose a form/class or view all to see learner records</h3>
                        <p class="mt-1 text-xs text-slate-600">The current academic year is selected by default. Change it only to review a different year.</p>
                        <p id="student-filter-status" class="mt-2 text-xs text-rose-700" aria-live="polite"></p>
                    </div>
                    <div id="student-results" class="<?php echo $currentUser['role_code'] === 'PRINCIPAL' ? 'hidden ' : ''; ?>space-y-5">
                    <div id="student-enrolment-summary" class="rounded-xl border border-slate-200 bg-white p-4 shadow-card">
                        <div class="flex flex-wrap items-center justify-between gap-3"><div><h3 class="font-heading text-sm font-bold text-ame-navy">Enrolment totals by grade/form</h3><p class="text-xs text-slate-500">Counts include currently enrolled learner records in the selected year and term.</p></div><div id="student-enrolment-counts" class="flex flex-wrap gap-2 text-xs"></div></div>
                    </div>

                    <div id="student-data-quality-card" class="rounded-xl border border-amber-200 bg-white p-4 shadow-card">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div><h3 class="font-heading text-sm font-bold text-ame-navy">Learner data quality</h3><p class="mt-1 text-xs text-slate-500">Possible duplicate names need human review; records are never merged automatically. Student number changes preserve the stable learner ID.</p></div>
                            <span id="student-data-quality-status" class="text-xs text-slate-500" aria-live="polite">Checking records…</span>
                        </div>
                        <div id="student-data-quality-summary" class="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-4"></div>
                        <div id="student-data-quality-details" class="mt-3 space-y-2 text-xs"></div>
                    </div>

                    <div class="bg-white rounded-xl border border-slate-200 shadow-card overflow-hidden">
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-xs">
                                <thead>
                                    <tr class="bg-slate-50 text-slate-600 border-b border-slate-200 text-[11px] uppercase tracking-wider">
                                        <th class="py-3.5 px-4 font-semibold">Student ID</th>
                                        <th class="py-3.5 px-4 font-semibold">Learner Full Name</th>
                                        <th class="py-3.5 px-4 font-semibold">Institution</th>
                                        <th class="py-3.5 px-4 font-semibold">Class / Level</th>
                                        <th class="py-3.5 px-4 font-semibold">Term / Year</th>
                                        <th class="py-3.5 px-4 font-semibold">Enrolment Status</th>
                                        <?php if ($currentUser['role_code'] === 'PRINCIPAL'): ?><th class="py-3.5 px-4 font-semibold">Identity</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody id="students-table-body" class="divide-y divide-slate-100">
                                    <tr><td colspan="<?php echo $currentUser['role_code'] === 'PRINCIPAL' ? 7 : 6; ?>" class="px-4 py-5 text-slate-500">Loading recorded enrolments…</td></tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 px-4 py-3">
                            <p id="student-list-pagination-summary" class="text-xs text-slate-500" aria-live="polite"></p>
                            <button id="student-list-show-more" type="button" onclick="showMoreStudents()" class="hidden rounded-md border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-ame-navy transition hover:bg-slate-50">Show more students</button>
                        </div>
                    </div>
                    </div>
                </section>

                <!-- ========================================================= -->
                <!-- TAB 4: STAFF DIRECTORY                                    -->
                <!-- ========================================================= -->
                <section id="view-staff" class="view-section hidden space-y-5">
                    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-card flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h2 class="font-heading font-bold text-lg text-ame-navy">Educators & Institutional Staff Directory</h2>
                            <p id="staff-directory-summary" class="text-xs text-slate-500">Staff records and positions for your authorized school scope.</p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <input type="search" id="staff-search-input" oninput="renderStaffTable()" placeholder="Search name, ID, subject, contact, history…" class="text-xs border border-slate-300 rounded-lg px-3.5 py-2 focus:outline-none focus:ring-2 focus:ring-ame-green">
                            <select id="staff-category-filter" onchange="renderStaffTable()" class="text-xs border border-slate-300 rounded-lg bg-white px-3 py-2"><option value="ALL">All staff types</option><option value="teaching">Academic staff</option><option value="non_teaching">Non-academic staff</option><option value="other">Other records</option></select>
                            <?php if ($currentUser['is_admin']): ?>
                                <select id="staff-school-filter" onchange="handleStaffSchoolChange()" class="text-xs border border-slate-300 rounded-lg bg-white px-3 py-2"><option value="ALL">All schools</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo htmlspecialchars($managedSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select>
                            <?php endif; ?>
                            <?php if ($currentUser['is_admin'] || in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                                <button onclick="openStaffEntry()" class="px-3.5 py-2 rounded-lg border border-slate-300 bg-white text-slate-700 font-semibold text-xs hover:bg-slate-50"><i class="fa-solid fa-user-plus mr-1"></i> Add staff</button>
                                <button onclick="importStaffPdf()" class="px-3.5 py-2 rounded-lg border border-slate-300 bg-white text-slate-700 font-semibold text-xs hover:bg-slate-50"><i class="fa-solid fa-file-arrow-up mr-1"></i> Import PDF list</button>
                            <?php endif; ?>
                            <button onclick="exportStaffExcel()" class="px-3.5 py-2 rounded-lg border border-slate-300 bg-white text-slate-700 font-semibold text-xs"><i class="fa-solid fa-file-excel mr-1"></i> Excel</button>
                            <button onclick="exportStaffCsv()" class="px-3.5 py-2 rounded-lg border border-slate-300 bg-white text-slate-700 font-semibold text-xs"><i class="fa-solid fa-file-csv mr-1"></i> CSV</button>
                            <button onclick="exportStaffPdf()" class="px-3.5 py-2 rounded-lg bg-ame-green text-white font-semibold text-xs hover:bg-ame-greenHover transition">
                                <i class="fa-solid fa-file-pdf mr-1"></i> Export PDF
                            </button>
                        </div>
                    </div>

                    <?php if ($currentUser['is_admin'] || in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                        <form id="staff-entry-form" onsubmit="saveStaffEntry(event)" class="hidden rounded-xl border border-emerald-200 bg-emerald-50/40 p-5">
                            <input type="hidden" name="staff_id">
                            <h3 id="staff-entry-heading" class="font-heading text-sm font-bold text-ame-navy">Add staff member</h3>
                            <p id="staff-entry-mode-help" class="mt-1 text-xs text-slate-600"></p>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <?php if ($currentUser['is_admin']): ?>
                                    <label class="text-xs font-semibold text-slate-700">School<select name="school_id" id="staff-entry-school" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="">Select school</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></label>
                                <?php endif; ?>
                                <label class="text-xs font-semibold text-slate-700">Staff number<input name="staff_number" required maxlength="60" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">First name<input name="first_name" required maxlength="100" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Last name<input name="last_name" required maxlength="100" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Staff category<select name="staff_category" id="staff-entry-category" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="teaching">Academic staff</option><option value="non_teaching">Non-academic staff</option><option value="other">Other</option></select></label>
                                <label class="text-xs font-semibold text-slate-700">Job title<input name="job_title" maxlength="120" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Subject<input name="subject" maxlength="120" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Additional subjects<input name="additional_subjects" maxlength="500" placeholder="Comma separated" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Qualification<input name="qualification" maxlength="200" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Phone<input name="phone" type="tel" maxlength="40" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Second phone<input name="phone_secondary" type="tel" maxlength="40" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Contact email<input name="contact_email" type="email" maxlength="254" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Status<select name="status" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="active">Active</option><option value="on_leave">On leave</option><option value="transferred">Transferred</option><option value="inactive">Inactive</option></select></label>
                                <label class="text-xs font-semibold text-slate-700 lg:col-span-2">Employment history<textarea name="employment_history" maxlength="4000" rows="2" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                            </div>
                            <div class="mt-4 flex flex-wrap items-center gap-3">
                                <button id="staff-entry-submit" class="rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Save staff member</button>
                                <button id="staff-entry-cancel" type="button" onclick="cancelStaffEntry()" class="hidden rounded-md border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700">Cancel</button>
                                <span id="staff-entry-status" class="text-xs" aria-live="polite"></span>
                            </div>
                        </form>
                    <?php endif; ?>
                    <div id="staff-import-panel" class="hidden rounded-xl border border-sky-200 bg-sky-50/40 p-5">
                        <div class="flex flex-wrap items-start justify-between gap-3"><div><h3 class="font-heading text-sm font-bold text-ame-navy">Review imported staff list</h3><p class="mt-1 text-xs text-slate-600">Required columns, in order: Staff Number | First Name | Last Name | Category | Job Title | Status. Category: teaching, non_teaching, or other. Status: active, on_leave, transferred, or inactive. Check every row before importing.</p></div><div class="flex gap-2"><button onclick="commitStaffPdfImport()" class="rounded-md bg-ame-green px-3 py-2 text-xs font-bold text-white">Confirm import</button><button onclick="cancelStaffPdfImport()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold">Cancel</button></div></div>
                        <p id="staff-import-status" class="mt-3 text-xs text-slate-600" aria-live="polite"></p>
                        <div class="mt-3 overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-white text-[11px] uppercase text-slate-500"><tr><th class="p-2">Staff number</th><th class="p-2">First name</th><th class="p-2">Last name</th><th class="p-2">Category</th><th class="p-2">Job title</th><th class="p-2">Status</th></tr></thead><tbody id="staff-import-preview" class="divide-y divide-slate-200"></tbody></table></div>
                    </div>

                    <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                        <form id="teacher-contract-form" onsubmit="saveTeacherContract(event)" class="hidden rounded-xl border border-amber-200 bg-amber-50/50 p-5">
                            <input type="hidden" name="staff_id" id="teacher-contract-staff-id">
                            <h3 class="font-heading text-sm font-bold text-ame-navy">Edit teacher details</h3>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <label class="text-xs font-semibold text-slate-700">Subject<input name="subject" id="teacher-contract-subject" maxlength="120" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Other subjects<input name="additional_subjects" id="teacher-contract-additional-subjects" maxlength="500" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Qualification<input name="qualification" id="teacher-contract-qualification" maxlength="200" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2" placeholder="e.g. B.Ed. / Diploma"></label>
                                <label class="text-xs font-semibold text-slate-700">Job title<input name="job_title" id="teacher-contract-job-title" maxlength="120" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Phone<input name="phone" id="teacher-contract-phone" type="tel" maxlength="40" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Contact email<input name="contact_email" id="teacher-contract-email" type="email" maxlength="254" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Contract type<select name="contract_type" id="teacher-contract-type-edit" onchange="toggleTeacherContractEditorFields()" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="temporary">Temporary</option><option value="permanent">Permanent</option></select></label>
                                <label class="text-xs font-semibold text-slate-700">Start date<input name="contract_start_date" id="teacher-contract-start" type="date" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"></label>
                                <label id="teacher-contract-duration-wrap" class="text-xs font-semibold text-slate-700">Duration in months<input name="contract_duration_months" id="teacher-contract-duration" type="number" min="1" max="600" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"></label>
                                <label id="teacher-contract-retirement-wrap" class="hidden text-xs font-semibold text-slate-700">Retirement date<input name="retirement_date" id="teacher-contract-retirement" type="date" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700 lg:col-span-2">Employment history<textarea name="employment_history" id="teacher-contract-history" maxlength="4000" rows="2" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"></textarea></label>
                            </div>
                            <div class="mt-4 flex flex-wrap items-center gap-2">
                                <button class="rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Save teacher details</button>
                                <button type="button" onclick="cancelTeacherContractForm()" class="rounded-md border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700">Cancel</button>
                                <span id="teacher-contract-status" class="text-xs text-slate-600" aria-live="polite"></span>
                            </div>
                        </form>
                    <?php endif; ?>

                    <div class="bg-white rounded-xl border border-slate-200 shadow-card overflow-hidden">
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-xs">
                                <thead>
                                    <tr class="bg-slate-50 text-slate-600 border-b border-slate-200 text-[11px] uppercase tracking-wider">
                                        <th class="py-3.5 px-4 font-semibold">Employee ID</th>
                                        <th class="py-3.5 px-4 font-semibold">Full Name</th>
                                        <th class="py-3.5 px-4 font-semibold">Assigned School</th>
                                        <th class="py-3.5 px-4 font-semibold">Role / Department</th>
                                        <th class="py-3.5 px-4 font-semibold">Subject</th>
                                        <th class="py-3.5 px-4 font-semibold">Qualification</th>
                                        <th class="py-3.5 px-4 font-semibold">Job title</th>
                                        <th class="py-3.5 px-4 font-semibold">Contact info</th>
                                        <th class="py-3.5 px-4 font-semibold">Employment history</th>
                                        <th class="py-3.5 px-4 font-semibold">Status</th>
                                        <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?><th class="py-3.5 px-4 font-semibold text-right">Contract</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody id="staff-table-body" class="divide-y divide-slate-100">
                                    <tr><td colspan="<?php echo ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL') ? '11' : '10'; ?>" class="px-4 py-5 text-slate-500">Loading staff records…</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <section id="view-meetings" class="view-section hidden space-y-5">
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                        <div>
                            <h2 class="font-heading text-lg font-bold text-ame-navy"><?php echo $currentUser['role_code'] === 'TEACHER' ? 'Staff Meetings' : 'School Meetings'; ?></h2>
                            <p class="mt-1 text-xs text-slate-500"><?php echo $currentUser['is_admin'] ? 'Use the navigation to choose one school or review meetings across all schools.' : ($currentUser['role_code'] === 'TEACHER' ? 'Staff-directed meetings scheduled for your assigned school.' : 'Schedule and review meetings for your assigned school.'); ?></p>
                            <?php if ($currentUser['is_admin']): ?><p id="school-meeting-scope" class="mt-1 text-xs font-semibold text-ame-green">All schools</p><?php endif; ?>
                        </div>
                        <div class="flex flex-wrap items-end gap-2">
                            <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                                <label class="text-xs font-semibold text-slate-700">Term
                                    <select id="meeting-term-filter" onchange="loadSchoolMeetings()" class="mt-1 block rounded-md border border-slate-300 bg-white px-3 py-2">
                                        <option value="ALL">All terms</option>
                                        <option value="1">Term 1</option>
                                        <option value="2">Term 2</option>
                                        <option value="3">Term 3</option>
                                    </select>
                                </label>
                            <?php endif; ?>
                            <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                                <button type="button" onclick="exportSchoolMeetingsPdf()" class="rounded-md bg-ame-green px-3.5 py-2 text-xs font-semibold text-white hover:bg-ame-greenHover"><i class="fa-solid fa-file-pdf mr-1"></i>Export PDF</button>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if (in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                        <form id="school-meeting-form" onsubmit="scheduleSchoolMeeting(event)" class="rounded-xl border border-emerald-200 bg-emerald-50/40 p-5">
                            <div class="mb-3">
                                <h3 class="font-heading text-sm font-bold text-ame-navy">Schedule a meeting</h3>
                                <p class="mt-1 text-xs text-slate-600">Staff meetings remind school staff and teachers at 8:00 AM and 10:00 AM daily until the meeting, then again when it starts.</p>
                            </div>
                            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <?php if ($currentUser['is_admin']): ?>
                                    <label class="text-xs font-semibold text-slate-700">School
                                        <select name="school_id" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2">
                                            <option value="">Select school</option>
                                            <?php foreach ($managedSchools as $meetingSchool): ?>
                                                <option value="<?php echo (int) $meetingSchool['id']; ?>"><?php echo htmlspecialchars($meetingSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                <?php endif; ?>
                                <label class="text-xs font-semibold text-slate-700">Meeting title
                                    <input name="title" maxlength="160" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2" placeholder="e.g. Parent information meeting">
                                </label>
                                <label class="text-xs font-semibold text-slate-700">Audience
                                    <select name="meeting_type" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2">
                                        <option value="Parent / guardian">Parents / guardians</option>
                                        <option value="Staff">Staff</option>
                                        <option value="School board">School board</option>
                                        <option value="Other">Other</option>
                                    </select>
                                </label>
                                <label class="text-xs font-semibold text-slate-700">Term
                                    <select name="term" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2">
                                        <option value="">Select term</option>
                                        <option value="1">Term 1</option>
                                        <option value="2">Term 2</option>
                                        <option value="3">Term 3</option>
                                    </select>
                                </label>
                                <label class="text-xs font-semibold text-slate-700">Starts
                                    <input name="starts_at" type="datetime-local" onchange="updateMeetingEndMin()" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2">
                                </label>
                                <label class="text-xs font-semibold text-slate-700">Ends (optional)
                                    <input name="ends_at" type="datetime-local" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2">
                                </label>
                                <label class="text-xs font-semibold text-slate-700">Venue
                                    <input name="venue" maxlength="200" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2" placeholder="e.g. School hall">
                                </label>
                                <label class="text-xs font-semibold text-slate-700 sm:col-span-2 lg:col-span-3">Agenda / notes
                                    <textarea name="agenda" maxlength="4000" rows="2" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2" placeholder="Optional meeting details"></textarea>
                                </label>
                            </div>
                            <div class="mt-4 flex flex-wrap items-center gap-3">
                                <button type="submit" class="rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white hover:bg-ame-greenHover">Save meeting</button>
                                <span id="school-meeting-form-status" class="text-xs text-slate-600" aria-live="polite"></span>
                            </div>
                        </form>
                    <?php endif; ?>

                    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-card">
                        <div class="border-b border-slate-100 px-5 py-4">
                            <h3 class="font-heading text-sm font-bold text-ame-navy">Scheduled meetings</h3>
                            <p id="school-meeting-summary" class="mt-1 text-xs text-slate-500" aria-live="polite">Loading school meetings…</p>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[900px] text-left text-xs">
                                <thead class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-500">
                                    <tr>
                                        <th class="px-4 py-3">Meeting</th>
                                        <th class="px-4 py-3">Audience</th>
                                        <th class="px-4 py-3">Term</th>
                                        <th class="px-4 py-3">Date / time</th>
                                        <th class="px-4 py-3">Venue</th>
                                        <th class="px-4 py-3">Agenda / notes</th>
                                        <?php if ($currentUser['is_admin']): ?><th class="px-4 py-3">School</th><?php endif; ?>
                                        <th class="px-4 py-3">Scheduled by</th>
                                    </tr>
                                </thead>
                                <tbody id="school-meeting-table-body" class="divide-y divide-slate-100">
                                    <tr><td colspan="<?php echo $currentUser['is_admin'] ? '8' : '7'; ?>" class="px-4 py-5 text-slate-500">Loading school meetings…</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <!-- ========================================================= -->
                <!-- TAB 5: FINANCE & LEVIES (STRICT RBAC CLEARANCE)           -->
                <!-- ========================================================= -->
                <section id="view-finance" class="view-section hidden space-y-6">
                    <div class="bg-white rounded-xl p-6 border border-slate-200 shadow-card flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <div class="inline-flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-ame-green mb-1">
                                <i class="fa-solid fa-lock"></i> Section 7.3 Restricted Financial Ledger
                            </div>
                            <h2 class="font-heading font-bold text-xl text-ame-navy">Board Income, Expenditure & School Levy Ledger</h2>
                            <p class="text-xs text-slate-500 mt-0.5">Audited Statement figures (Jan–Oct 2025/2026) & live institutional school levy collection.</p>
                        </div>
                        <?php if (!$currentUser['is_admin']): ?>
                            <?php if (!$currentUser['is_admin']): ?>
                                <button onclick="openReceiptModal()" class="px-4 py-2.5 rounded-lg bg-ame-navy text-white font-bold text-xs hover:bg-ame-navyHover transition shadow-xs flex items-center gap-2">
                                    <i class="fa-solid fa-receipt text-ame-gold"></i> Record Fee / Levy Receipt
                                </button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <div class="flex flex-wrap items-end gap-3 rounded-lg border border-slate-200 bg-white p-4">
                        <label class="text-xs font-semibold text-slate-700">Finance period
                            <select id="finance-period-filter" onchange="toggleFinancePeriodInputs(); loadFinanceReport()" class="mt-1 block text-xs border border-slate-300 rounded-md px-3 py-2 bg-white">
                                <option value="month">Month</option>
                                <option value="term">Term</option>
                                <option value="year">Year</option>
                            </select>
                        </label>
                        <label class="text-xs font-semibold text-slate-700">Year
                            <select id="finance-year-filter" onchange="loadFinanceReport()" class="mt-1 block text-xs border border-slate-300 rounded-md px-3 py-2 bg-white">
                                <option value="2026">2026</option><option value="2025">2025</option><option value="2024">2024</option>
                            </select>
                        </label>
                        <label id="finance-month-wrap" class="text-xs font-semibold text-slate-700">Month
                            <select id="finance-month-filter" onchange="loadFinanceReport()" class="mt-1 block text-xs border border-slate-300 rounded-md px-3 py-2 bg-white">
                                <option value="1">January</option><option value="2">February</option><option value="3">March</option><option value="4">April</option><option value="5">May</option><option value="6">June</option><option value="7">July</option><option value="8">August</option><option value="9">September</option><option value="10">October</option><option value="11">November</option><option value="12">December</option>
                            </select>
                        </label>
                        <label id="finance-term-wrap" class="hidden text-xs font-semibold text-slate-700">Term
                            <select id="finance-term-filter" onchange="loadFinanceReport()" class="mt-1 block text-xs border border-slate-300 rounded-md px-3 py-2 bg-white">
                                <option value="1">Term 1 (Jan-Apr)</option><option value="2">Term 2 (May-Aug)</option><option value="3">Term 3 (Sep-Dec)</option>
                            </select>
                        </label>
                        <?php if ($currentUser['is_admin']): ?>
                            <label class="text-xs font-semibold text-slate-700">School
                                <select id="finance-school-filter" onchange="handleFinanceFilterChange(this)" class="mt-1 block text-xs border border-slate-300 rounded-md px-3 py-2 bg-white">
                                    <option value="ALL">All schools</option>
                                    <?php foreach ($dashboardData['schools'] as $financeSchool): ?>
                                        <option value="<?php echo htmlspecialchars($financeSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($financeSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        <?php endif; ?>
                        <button onclick="loadFinanceReport()" class="rounded-md bg-ame-green px-3 py-2 text-xs font-semibold text-white"><i class="fa-solid fa-filter mr-1"></i> Apply</button>
                        <button onclick="downloadFinanceReport()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700"><i class="fa-solid fa-download mr-1"></i> Download CSV</button>
                    </div>

                    <!-- 4 Financial Balance Cards -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div class="bg-white p-5 rounded-xl border border-slate-200 shadow-card">
                            <span class="text-xs font-semibold text-slate-500">Income in selected period</span>
                            <div id="fin-total-income" class="font-heading text-2xl font-extrabold text-ame-green mt-2 tabular-nums">E1,235,370</div>
                            <p class="text-[11px] text-slate-400 mt-1">Database transactions matching the filters</p>
                        </div>
                        <div class="bg-white p-5 rounded-xl border border-slate-200 shadow-card">
                            <span class="text-xs font-semibold text-slate-500">Expenditure in selected period</span>
                            <div id="fin-total-expenditure" class="font-heading text-2xl font-extrabold text-slate-900 mt-2 tabular-nums">E0</div>
                            <p class="text-[11px] text-slate-400 mt-1">Database transactions matching the filters</p>
                        </div>
                        <div class="bg-white p-5 rounded-xl border border-slate-200 shadow-card">
                            <span class="text-xs font-semibold text-slate-500">Net movement in period</span>
                            <div id="fin-period-net" class="font-heading text-2xl font-extrabold text-ame-navy mt-2 tabular-nums">E0</div>
                            <p class="text-[11px] text-slate-400 mt-1">Income less expenditure</p>
                        </div>
                        <div class="bg-white p-5 rounded-xl border border-amber-200 bg-amber-50/30 shadow-card">
                            <span class="text-xs font-semibold text-amber-900">Transactions in period</span>
                            <div id="fin-period-count" class="font-heading text-2xl font-extrabold text-amber-800 mt-2 tabular-nums">0</div>
                            <p class="text-[11px] text-amber-700 mt-1">For the selected school scope</p>
                        </div>
                    </div>

                    <?php if ($currentUser['is_admin']): ?>
                    <div class="bg-white rounded-xl border border-slate-200 shadow-card overflow-hidden">
                        <div class="px-5 py-4 border-b border-slate-100">
                            <h3 class="font-heading font-bold text-sm text-ame-navy">Money in and money out by school</h3>
                            <p class="mt-1 text-xs text-slate-500">Totals for the selected period and school scope.</p>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-xs">
                                <thead class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-500">
                                    <tr><th class="px-4 py-3">School</th><th class="px-4 py-3 text-right">Money in</th><th class="px-4 py-3 text-right">Money out</th><th class="px-4 py-3 text-right">Net balance</th></tr>
                                </thead>
                                <tbody id="finance-school-summary-body" class="divide-y divide-slate-100">
                                    <tr><td colspan="4" class="px-4 py-4 text-slate-500">Loading school totals…</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="overflow-hidden rounded-xl border border-sky-200 bg-white shadow-card">
                        <div class="border-b border-sky-100 bg-sky-50/60 px-5 py-4">
                            <h3 class="font-heading text-sm font-bold text-ame-navy">Learner charge plans and balances</h3>
                            <p class="mt-1 text-xs text-slate-600">No tuition is configured. High-school charges require an AME approval reference; primary construction contributions are tracked separately as optional targets.</p>
                        </div>
                        <?php if ($currentUser['is_admin']): ?>
                            <form id="learner-charge-schedule-form" onsubmit="createLearnerChargeSchedule(event)" class="grid gap-3 border-b border-slate-100 bg-slate-50/60 p-5 sm:grid-cols-2 lg:grid-cols-6">
                                <label class="text-xs font-semibold text-slate-700 lg:col-span-2">School
                                    <select name="school_id" id="learner-charge-school" onchange="updateChargeTypeOptions()" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2">
                                        <option value="">Select eligible school</option>
                                        <?php foreach ($managedSchools as $managedSchool): ?>
                                            <?php if (in_array($managedSchool['code'], ['AME-HS-01', 'AME-HS-02'], true) || str_starts_with($managedSchool['code'], 'AME-PR-')): ?>
                                                <option value="<?php echo (int) $managedSchool['id']; ?>" data-school-code="<?php echo htmlspecialchars($managedSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label class="text-xs font-semibold text-slate-700">Charge category
                                    <select name="charge_type" id="learner-charge-type" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2">
                                        <option value="approved_non_tuition">AME-approved non-tuition charge</option>
                                        <option value="construction_contribution">Optional construction contribution</option>
                                    </select>
                                </label>
                                <label class="text-xs font-semibold text-slate-700">Academic year<input name="year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Schedule name<input name="name" maxlength="160" required placeholder="Use the approved charge name" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Annual amount per learner (E)<input name="amount" type="number" min="0.01" max="999999999999.99" step="0.01" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700 lg:col-span-2">AME approval reference<input name="approval_reference" maxlength="160" required placeholder="Resolution or approval reference" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <div class="flex items-end gap-3 lg:col-span-4"><button class="rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Save draft schedule</button><span id="learner-charge-schedule-status" class="text-xs text-slate-600" aria-live="polite"></span></div>
                            </form>
                        <?php endif; ?>
                        <div class="flex flex-wrap items-end gap-3 border-b border-slate-100 p-5">
                            <label class="text-xs font-semibold text-slate-700">Academic year<input id="learner-finance-year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" class="mt-1 block w-28 rounded-md border border-slate-300 px-3 py-2"></label>
                            <?php if ($currentUser['is_admin']): ?>
                                <label class="text-xs font-semibold text-slate-700">School
                                    <select id="learner-finance-school-filter" class="mt-1 block min-w-56 rounded-md border border-slate-300 bg-white px-3 py-2">
                                        <option value="ALL">All eligible schools</option>
                                        <?php foreach ($managedSchools as $managedSchool): ?>
                                            <?php if (in_array($managedSchool['code'], ['AME-HS-01', 'AME-HS-02'], true) || str_starts_with($managedSchool['code'], 'AME-PR-')): ?>
                                                <option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            <?php endif; ?>
                            <button type="button" onclick="loadLearnerFinance()" class="rounded-md bg-ame-navy px-4 py-2 text-xs font-semibold text-white">Load learner ledger</button>
                            <p id="learner-finance-summary" class="text-xs text-slate-600" aria-live="polite">Loading annual schedules and learner balances…</p>
                        </div>
                        <div class="border-b border-slate-100 p-5">
                            <h4 class="font-heading text-xs font-bold text-ame-navy">Annual schedules</h4>
                            <div class="mt-3 overflow-x-auto">
                                <table class="w-full min-w-[850px] text-left text-xs">
                                    <thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-500"><tr><?php if ($currentUser['is_admin']): ?><th class="px-3 py-2">School</th><?php endif; ?><th class="px-3 py-2">Schedule</th><th class="px-3 py-2">Year</th><th class="px-3 py-2 text-right">Annual amount</th><th class="px-3 py-2">Approval reference</th><th class="px-3 py-2">Status / learners</th><?php if ($currentUser['is_admin']): ?><th class="px-3 py-2">Action</th><?php endif; ?></tr></thead>
                                    <tbody id="learner-charge-schedules-body" class="divide-y divide-slate-100"><tr><td colspan="<?php echo $currentUser['is_admin'] ? '7' : '5'; ?>" class="px-3 py-4 text-slate-500">Loading schedules…</td></tr></tbody>
                                </table>
                            </div>
                        </div>
                        <div class="p-5">
                            <h4 class="font-heading text-xs font-bold text-ame-navy">Learner balances and payment history</h4>
                            <div class="mt-3 overflow-x-auto">
                                <table class="w-full min-w-[1000px] text-left text-xs">
                                    <thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-500"><tr><?php if ($currentUser['is_admin']): ?><th class="px-3 py-2">School</th><?php endif; ?><th class="px-3 py-2">Learner</th><th class="px-3 py-2">Charge / contribution</th><th class="px-3 py-2 text-right">Annual target</th><th class="px-3 py-2 text-right">Received</th><th class="px-3 py-2 text-right">Balance to target</th><?php if (in_array($currentUser['role_code'], ['PRINCIPAL', 'BURSAR'], true)): ?><th class="px-3 py-2">Record payment</th><?php endif; ?></tr></thead>
                                    <tbody id="learner-charges-body" class="divide-y divide-slate-100"><tr><td colspan="<?php echo $currentUser['is_admin'] ? '6' : (in_array($currentUser['role_code'], ['PRINCIPAL', 'BURSAR'], true) ? '7' : '6'); ?>" class="px-3 py-4 text-slate-500">Load a year to view learner balances.</td></tr></tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- School Levy Progress Table -->
                    <div class="bg-white rounded-xl border border-slate-200 shadow-card overflow-hidden">
                        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
                            <div>
                                <h3 class="font-heading font-bold text-sm text-ame-navy">School Levy Mobilization by Institution</h3>
                                <p class="text-xs text-slate-500">Live progress against annual target (SZL Emalangeni)</p>
                            </div>
                            <span id="fin-levy-summary-pill" class="text-xs font-bold px-3 py-1 rounded-full bg-emerald-50 text-ame-green tabular-nums">
                                Collected: E28,810 / E34,750
                            </span>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-xs">
                                <thead>
                                    <tr class="bg-slate-50 text-slate-600 border-b border-slate-200 text-[11px] uppercase tracking-wider">
                                        <th class="py-3 px-4 font-semibold">Institution</th>
                                        <th class="py-3 px-4 font-semibold text-right">Expected (E)</th>
                                        <th class="py-3 px-4 font-semibold text-right">Collected (E)</th>
                                        <th class="py-3 px-4 font-semibold text-right">Outstanding (E)</th>
                                        <th class="py-3 px-4 font-semibold w-48">Collection Progress</th>
                                    </tr>
                                </thead>
                                <tbody id="finance-levy-tbody" class="divide-y divide-slate-100">
                                    <!-- Populated via JS -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php if ($currentUser['is_admin']): ?>
                        <div class="bg-white rounded-xl border border-slate-200 shadow-card overflow-hidden">
                            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                                <div>
                                    <h3 class="font-heading font-bold text-sm text-ame-navy">Recorded Fees &amp; Levies</h3>
                                    <p class="mt-1 text-xs text-slate-500">Receipts recorded by the selected school. Choose a school in the Finance &amp; Levies navigation to filter.</p>
                                    <p id="admin-receipt-history-summary" class="mt-2 text-xs font-semibold text-slate-700" aria-live="polite">Loading recorded receipts…</p>
                                </div>
                                <button type="button" onclick="loadAdminReceiptHistory()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                                    <i class="fa-solid fa-rotate-right mr-1"></i> Refresh
                                </button>
                            </div>
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[980px] text-left text-xs">
                                    <thead class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-500">
                                        <tr>
                                            <th class="px-4 py-3">Transaction date</th>
                                            <th class="px-4 py-3">School</th>
                                            <th class="px-4 py-3">Receipt type</th>
                                            <th class="px-4 py-3">Description</th>
                                            <th class="px-4 py-3 text-right">Amount</th>
                                            <th class="px-4 py-3">Reference</th>
                                            <th class="px-4 py-3">Payment channel</th>
                                            <th class="px-4 py-3">Recorded at</th>
                                        </tr>
                                    </thead>
                                    <tbody id="admin-receipt-history-body" class="divide-y divide-slate-100">
                                        <tr><td colspan="8" class="px-4 py-5 text-slate-500">Loading recorded receipts…</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($currentUser['role_code'] === 'BURSAR'): ?>
                        <div class="bg-white rounded-xl border border-slate-200 shadow-card overflow-hidden">
                            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                                <div>
                                    <div class="flex items-center gap-2">
                                        <h3 class="font-heading font-bold text-sm text-ame-navy">Recorded Receipts &amp; Levies</h3>
                                        <span class="rounded-full bg-slate-100 px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide text-slate-600">Read only</span>
                                    </div>
                                    <p class="mt-1 text-xs text-slate-500">Complete receipt history for your assigned school. Saved entries cannot be edited here.</p>
                                    <p id="bursar-receipt-history-summary" class="mt-2 text-xs font-semibold text-slate-700" aria-live="polite">Loading saved receipts…</p>
                                </div>
                                <button type="button" onclick="loadBursarReceiptHistory()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                                    <i class="fa-solid fa-rotate-right mr-1"></i> Refresh
                                </button>
                            </div>
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[980px] text-left text-xs">
                                    <thead class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-500">
                                        <tr>
                                            <th class="px-4 py-3">Transaction date</th>
                                            <th class="px-4 py-3">Institution</th>
                                            <th class="px-4 py-3">Receipt type</th>
                                            <th class="px-4 py-3">Payment channel</th>
                                            <th class="px-4 py-3">Description</th>
                                            <th class="px-4 py-3 text-right">Amount</th>
                                            <th class="px-4 py-3">Reference</th>
                                            <th class="px-4 py-3">Recorded at</th>
                                        </tr>
                                    </thead>
                                    <tbody id="bursar-receipt-history-body" class="divide-y divide-slate-100">
                                        <tr><td colspan="8" class="px-4 py-5 text-slate-500">Loading saved receipts…</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>
                </section>

                <!-- ========================================================= -->
                <!-- TAB 5: FINANCE & LEVIES (STRICT RBAC CLEARANCE)           -->
                <!-- ========================================================= -->
                <section id="view-finance" class="view-section hidden space-y-6">
                    <div class="bg-white rounded-xl p-6 border border-slate-200 shadow-card flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <div class="inline-flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-ame-green mb-1">
                                <i class="fa-solid fa-lock"></i> Section 7.3 Restricted Financial Ledger
                            </div>
                            <h2 class="font-heading font-bold text-xl text-ame-navy">Board Income, Expenditure & School Levy Ledger</h2>
                            <p class="text-xs text-slate-500 mt-0.5">Audited Statement figures (Jan–Oct 2025/2026) & live institutional school levy collection.</p>
                        </div>
                        <button onclick="openReceiptModal()" class="px-4 py-2.5 rounded-lg bg-ame-navy text-white font-bold text-xs hover:bg-ame-navyHover transition shadow-xs flex items-center gap-2">
                            <i class="fa-solid fa-receipt text-ame-gold"></i> Record Fee / Levy Receipt
                        </button>
                    </div>

                    <div class="flex flex-wrap items-end gap-3 rounded-lg border border-slate-200 bg-white p-4">
                        <label class="text-xs font-semibold text-slate-700">Finance period
                            <select id="finance-period-filter" onchange="toggleFinancePeriodInputs(); loadFinanceReport()" class="mt-1 block text-xs border border-slate-300 rounded-md px-3 py-2 bg-white">
                                <option value="month">Month</option>
                                <option value="term">Term</option>
                                <option value="year">Year</option>
                            </select>
                        </label>
                        <label class="text-xs font-semibold text-slate-700">Year
                            <select id="finance-year-filter" onchange="loadFinanceReport()" class="mt-1 block text-xs border border-slate-300 rounded-md px-3 py-2 bg-white">
                                <option value="2026">2026</option><option value="2025">2025</option><option value="2024">2024</option>
                            </select>
                        </label>
                        <label id="finance-month-wrap" class="text-xs font-semibold text-slate-700">Month
                            <select id="finance-month-filter" onchange="loadFinanceReport()" class="mt-1 block text-xs border border-slate-300 rounded-md px-3 py-2 bg-white">
                                <option value="1">January</option><option value="2">February</option><option value="3">March</option><option value="4">April</option><option value="5">May</option><option value="6">June</option><option value="7">July</option><option value="8">August</option><option value="9">September</option><option value="10">October</option><option value="11">November</option><option value="12">December</option>
                            </select>
                        </label>
                        <label id="finance-term-wrap" class="hidden text-xs font-semibold text-slate-700">Term
                            <select id="finance-term-filter" onchange="loadFinanceReport()" class="mt-1 block text-xs border border-slate-300 rounded-md px-3 py-2 bg-white">
                                <option value="1">Term 1 (Jan-Apr)</option><option value="2">Term 2 (May-Aug)</option><option value="3">Term 3 (Sep-Dec)</option>
                            </select>
                        </label>
                        <?php if ($currentUser['is_admin']): ?>
                            <label class="text-xs font-semibold text-slate-700">School
                                <select id="finance-school-filter" onchange="handleFinanceFilterChange(this)" class="mt-1 block text-xs border border-slate-300 rounded-md px-3 py-2 bg-white">
                                    <option value="ALL">All schools</option>
                                    <?php foreach ($dashboardData['schools'] as $financeSchool): ?>
                                        <option value="<?php echo htmlspecialchars($financeSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($financeSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        <?php endif; ?>
                        <button onclick="loadFinanceReport()" class="rounded-md bg-ame-green px-3 py-2 text-xs font-semibold text-white"><i class="fa-solid fa-filter mr-1"></i> Apply</button>
                        <button onclick="downloadFinanceReport()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700"><i class="fa-solid fa-download mr-1"></i> Download CSV</button>
                    </div>

                    <!-- 4 Financial Balance Cards -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div class="bg-white p-5 rounded-xl border border-slate-200 shadow-card">
                            <span class="text-xs font-semibold text-slate-500">Income in selected period</span>
                            <div id="fin-total-income" class="font-heading text-2xl font-extrabold text-ame-green mt-2 tabular-nums">E1,235,370</div>
                            <p class="text-[11px] text-slate-400 mt-1">Database transactions matching the filters</p>
                        </div>
                        <div class="bg-white p-5 rounded-xl border border-slate-200 shadow-card">
                            <span class="text-xs font-semibold text-slate-500">Expenditure in selected period</span>
                            <div id="fin-total-expenditure" class="font-heading text-2xl font-extrabold text-slate-900 mt-2 tabular-nums">E0</div>
                            <p class="text-[11px] text-slate-400 mt-1">Database transactions matching the filters</p>
                        </div>
                        <div class="bg-white p-5 rounded-xl border border-slate-200 shadow-card">
                            <span class="text-xs font-semibold text-slate-500">Net movement in period</span>
                            <div id="fin-period-net" class="font-heading text-2xl font-extrabold text-ame-navy mt-2 tabular-nums">E0</div>
                            <p class="text-[11px] text-slate-400 mt-1">Income less expenditure</p>
                        </div>
                        <div class="bg-white p-5 rounded-xl border border-amber-200 bg-amber-50/30 shadow-card">
                            <span class="text-xs font-semibold text-amber-900">Transactions in period</span>
                            <div id="fin-period-count" class="font-heading text-2xl font-extrabold text-amber-800 mt-2 tabular-nums">0</div>
                            <p class="text-[11px] text-amber-700 mt-1">For the selected school scope</p>
                        </div>
                    </div>

                    <!-- School Levy Progress Table -->
                    <div class="bg-white rounded-xl border border-slate-200 shadow-card overflow-hidden">
                        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
                            <div>
                                <h3 class="font-heading font-bold text-sm text-ame-navy">School Levy Mobilization by Institution</h3>
                                <p class="text-xs text-slate-500">Live progress against annual target (SZL Emalangeni)</p>
                            </div>
                            <span id="fin-levy-summary-pill" class="text-xs font-bold px-3 py-1 rounded-full bg-emerald-50 text-ame-green tabular-nums">
                                Collected: E28,810 / E34,750
                            </span>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-xs">
                                <thead>
                                    <tr class="bg-slate-50 text-slate-600 border-b border-slate-200 text-[11px] uppercase tracking-wider">
                                        <th class="py-3 px-4 font-semibold">Institution</th>
                                        <th class="py-3 px-4 font-semibold text-right">Expected (E)</th>
                                        <th class="py-3 px-4 font-semibold text-right">Collected (E)</th>
                                        <th class="py-3 px-4 font-semibold text-right">Outstanding (E)</th>
                                        <th class="py-3 px-4 font-semibold w-48">Collection Progress</th>
                                    </tr>
                                </thead>
                                <tbody id="finance-levy-tbody" class="divide-y divide-slate-100">
                                    <!-- Populated via JS -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php if ($currentUser['is_admin'] || in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                        <form id="staff-entry-form" onsubmit="saveStaffEntry(event)" class="hidden rounded-xl border border-emerald-200 bg-emerald-50/40 p-5">
                            <h3 class="font-heading text-sm font-bold text-ame-navy">Add staff member</h3>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
                                <?php if ($currentUser['is_admin']): ?><label class="text-xs font-semibold text-slate-700 lg:col-span-2">School<select name="school_id" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="">Select school</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></label><?php endif; ?>
                                <label class="text-xs font-semibold text-slate-700">Staff number<input name="staff_number" required maxlength="60" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">First name<input name="first_name" required maxlength="100" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Last name<input name="last_name" required maxlength="100" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Grade / form<input name="grade_or_class" required placeholder="Form 5A or Grade 7" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Year<input name="year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Term<select name="term" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="1">Term 1</option><option value="2">Term 2</option><option value="3">Term 3</option></select></label>
                            </div>
                            <button class="mt-4 rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Save staff member</button>
                            <span id="staff-entry-status" class="ml-3 text-xs" aria-live="polite"></span>
                        </form>
                    <?php endif; ?>
                    <div id="staff-import-panel" class="hidden rounded-xl border border-sky-200 bg-sky-50/40 p-5">
                        <div class="flex flex-wrap items-start justify-between gap-3"><div><h3 class="font-heading text-sm font-bold text-ame-navy">Review imported staff list</h3><p class="mt-1 text-xs text-slate-600">Required columns, in order: Staff Number | First Name | Last Name | Category | Job Title | Status. Category: teaching, non_teaching, or other. Status: active, on_leave, transferred, or inactive. Check every row before importing.</p></div><div class="flex gap-2"><button onclick="commitStaffPdfImport()" class="rounded-md bg-ame-green px-3 py-2 text-xs font-bold text-white">Confirm import</button><button onclick="cancelStaffPdfImport()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold">Cancel</button></div></div>
                        <p id="staff-import-status" class="mt-3 text-xs text-slate-600" aria-live="polite"></p>
                        <div class="mt-3 overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-white text-[11px] uppercase text-slate-500"><tr><th class="p-2">Staff number</th><th class="p-2">First name</th><th class="p-2">Last name</th><th class="p-2">Category</th><th class="p-2">Job title</th><th class="p-2">Status</th></tr></thead><tbody id="staff-import-preview" class="divide-y divide-slate-200"></tbody></table></div>
                    </div>
                    <div class="bg-white rounded-xl border border-slate-200 shadow-card overflow-hidden">
                        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
                            <div><h3 class="font-heading font-bold text-sm text-ame-navy">Transactions for selected period</h3><p id="finance-report-summary" class="text-xs text-slate-500">Loading transactions…</p></div>
                        </div>
                        <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-slate-600"><tr><th class="px-4 py-3">Date</th><th class="px-4 py-3">School</th><th class="px-4 py-3">Type / Category</th><th class="px-4 py-3">Description</th><th class="px-4 py-3 text-right">Amount</th><th class="px-4 py-3">Reference</th></tr></thead><tbody id="finance-transactions-body" class="divide-y divide-slate-100"></tbody></table></div>
                    </div>
                </section>

                <!-- ========================================================= -->
                <!-- TAB 6: INFRASTRUCTURE DOSSIER                             -->
                <!-- ========================================================= -->
                <section id="view-infrastructure" class="view-section hidden space-y-6">
                    <div class="bg-white rounded-xl p-6 border border-slate-200 shadow-card">
                        <div class="flex flex-wrap items-center justify-between gap-4 mb-5">
                            <div>
                                <?php if ($currentUser['is_admin']): ?>
                                    <h2 class="font-heading font-bold text-lg text-ame-navy">Infrastructure Improvement Dossier (E9,785,000)</h2>
                                    <p class="text-xs text-slate-500">Facilities and classroom information from the live system records.</p>
                                <?php else: ?>
                                    <h2 class="font-heading font-bold text-lg text-ame-navy"><?php echo htmlspecialchars($currentUser['school_name'], ENT_QUOTES, 'UTF-8'); ?> Infrastructure & Facilities</h2>
                                    <p class="text-xs text-slate-500">Showing infrastructure records and project information for your assigned school only.</p>
                                <?php endif; ?>
                            </div>
                            <?php if ($currentUser['is_admin']): ?>
                                <span class="text-xs font-bold px-3 py-1.5 rounded-lg bg-ame-navy text-ame-gold">Total Portfolio: E9,785,000 (~$540k USD)</span>
                            <?php endif; ?>
                        </div>

                        <!-- Category Allocation Grid -->
                        <?php if ($currentUser['is_admin']): ?>
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                            <div class="p-4 rounded-xl border border-slate-200 bg-slate-50/60">
                                <div class="flex justify-between text-xs font-semibold text-slate-600">
                                    <span>Classrooms & Admin</span>
                                    <span class="text-ame-navy font-bold">39.8%</span>
                                </div>
                                <div class="font-heading text-xl font-extrabold text-ame-navy mt-1.5 tabular-nums">E3,890,000</div>
                                <div class="w-full bg-slate-200 h-1.5 rounded-full mt-2"><div class="bg-ame-navy h-1.5 rounded-full" style="width: 39.8%"></div></div>
                            </div>

                            <div class="p-4 rounded-xl border border-slate-200 bg-slate-50/60">
                                <div class="flex justify-between text-xs font-semibold text-slate-600">
                                    <span>Laboratories & Special</span>
                                    <span class="text-ame-green font-bold">22.0%</span>
                                </div>
                                <div class="font-heading text-xl font-extrabold text-ame-green mt-1.5 tabular-nums">E2,150,000</div>
                                <div class="w-full bg-slate-200 h-1.5 rounded-full mt-2"><div class="bg-ame-green h-1.5 rounded-full" style="width: 22.0%"></div></div>
                            </div>

                            <div class="p-4 rounded-xl border border-slate-200 bg-slate-50/60">
                                <div class="flex justify-between text-xs font-semibold text-slate-600">
                                    <span>Sanitation & Water</span>
                                    <span class="text-sky-700 font-bold">12.7%</span>
                                </div>
                                <div class="font-heading text-xl font-extrabold text-sky-800 mt-1.5 tabular-nums">E1,245,000</div>
                                <div class="w-full bg-slate-200 h-1.5 rounded-full mt-2"><div class="bg-sky-600 h-1.5 rounded-full" style="width: 12.7%"></div></div>
                            </div>

                            <div class="p-4 rounded-xl border border-slate-200 bg-slate-50/60">
                                <div class="flex justify-between text-xs font-semibold text-slate-600">
                                    <span>Teacher Housing</span>
                                    <span class="text-amber-700 font-bold">12.1%</span>
                                </div>
                                <div class="font-heading text-xl font-extrabold text-amber-800 mt-1.5 tabular-nums">E1,180,000</div>
                                <div class="w-full bg-slate-200 h-1.5 rounded-full mt-2"><div class="bg-ame-gold h-1.5 rounded-full" style="width: 12.1%"></div></div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Active Projects Table -->
                    <div class="bg-white rounded-xl border border-slate-200 shadow-card overflow-hidden">
                        <div class="px-5 py-4 border-b border-slate-100 font-heading font-bold text-sm text-ame-navy">
                            Active Priority Projects & Donor Funding Status
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-xs">
                                <thead>
                                    <tr class="bg-slate-50 text-slate-600 border-b border-slate-200 text-[11px] uppercase tracking-wider">
                                        <th class="py-3 px-4 font-semibold">Priority</th>
                                        <th class="py-3 px-4 font-semibold">School</th>
                                        <th class="py-3 px-4 font-semibold">Scope of Works</th>
                                        <th class="py-3 px-4 font-semibold text-right">Budget (E)</th>
                                        <th class="py-3 px-4 font-semibold">Funding Partner & Status</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    <?php if ($currentUser['is_admin'] || $currentUser['school_code'] === 'AME-PR-06'): ?>
                                    <tr>
                                        <td class="py-3.5 px-4 font-bold text-ame-navy">#1</td>
                                        <td class="py-3.5 px-4 font-semibold">Mavovokati AME Primary</td>
                                        <td class="py-3.5 px-4">Soup Kitchen Renovation (200-learner capacity) & Admin Block</td>
                                        <td class="py-3.5 px-4 text-right font-mono font-semibold">150,250</td>
                                        <td class="py-3.5 px-4"><span class="px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 font-semibold">Secured • Episcopal Grant ($5k)</span></td>
                                    </tr>
                                    <?php endif; ?>
                                    <?php if ($currentUser['is_admin'] || $currentUser['school_code'] === 'AME-PR-07'): ?>
                                    <tr>
                                        <td class="py-3.5 px-4 font-bold text-ame-navy">#2</td>
                                        <td class="py-3.5 px-4 font-semibold">Latsamela AME Primary</td>
                                        <td class="py-3.5 px-4">Semi-Detached & Single Staff Houses (Solar Geysers & Rainwater)</td>
                                        <td class="py-3.5 px-4 text-right font-mono font-semibold">303,170</td>
                                        <td class="py-3.5 px-4"><span class="px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 font-semibold">Secured • Rural Dev Fund</span></td>
                                    </tr>
                                    <?php endif; ?>
                                    <?php if ($currentUser['is_admin'] || $currentUser['school_code'] === 'AME-PR-04'): ?>
                                    <tr>
                                        <td class="py-3.5 px-4 font-bold text-ame-navy">#3</td>
                                        <td class="py-3.5 px-4 font-semibold">Mantambe AME Primary</td>
                                        <td class="py-3.5 px-4">Teachers Flush Toilets, 10 Pupil Latrines & RDF Semi-Detached Houses</td>
                                        <td class="py-3.5 px-4 text-right font-mono font-semibold">400,000</td>
                                        <td class="py-3.5 px-4"><span class="px-2.5 py-0.5 rounded-full bg-blue-50 text-blue-700 border border-blue-200 font-semibold">In Construction (90%)</span></td>
                                    </tr>
                                    <?php endif; ?>
                                    <?php if ($currentUser['is_admin'] || $currentUser['school_code'] === 'AME-HS-01'): ?>
                                    <tr>
                                        <td class="py-3.5 px-4 font-bold text-ame-navy">#4</td>
                                        <td class="py-3.5 px-4 font-semibold">Hillside AME High School</td>
                                        <td class="py-3.5 px-4">Drainage System, Guard House & 8 Two-Bedroom Staff Houses</td>
                                        <td class="py-3.5 px-4 text-right font-mono font-semibold">2,274,000</td>
                                        <td class="py-3.5 px-4"><span class="px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200 font-semibold">MoET / Taiwanese Embassy Review</span></td>
                                    </tr>
                                    <?php endif; ?>
                                    <?php if ($currentUser['is_admin'] || $currentUser['school_code'] === 'AME-PR-03'): ?>
                                    <tr>
                                        <td class="py-3.5 px-4 font-bold text-ame-navy">#5</td>
                                        <td class="py-3.5 px-4 font-semibold">Hhohho AME Primary</td>
                                        <td class="py-3.5 px-4">Administration Block Construction</td>
                                        <td class="py-3.5 px-4 text-right font-mono font-semibold">1,501,926</td>
                                        <td class="py-3.5 px-4"><span class="px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200 font-semibold">EU First Round Approved</span></td>
                                    </tr>
                                    <?php endif; ?>
                                    <?php if (!$currentUser['is_admin'] && !in_array($currentUser['school_code'], ['AME-PR-03', 'AME-PR-04', 'AME-PR-06', 'AME-PR-07', 'AME-HS-01'], true)): ?>
                                    <tr><td colspan="5" class="px-4 py-4 text-center text-slate-500">No priority project is recorded for this school.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h3 class="font-heading text-base font-bold text-ame-navy">School Structure Inventory</h3>
                                <p class="mt-1 text-xs text-slate-500"><?php echo $currentUser['is_admin'] ? 'Record structures across schools, including condition, maintenance history, and inspection photos.' : 'Record and review structures for ' . htmlspecialchars($currentUser['school_name'], ENT_QUOTES, 'UTF-8') . ' only.'; ?></p>
                            </div>
                            <?php if ($currentUser['is_admin']): ?>
                                <div class="flex flex-wrap items-end gap-3">
                                    <label class="text-xs font-semibold text-slate-700">School
                                        <select id="facility-school-filter" onchange="loadFacilities()" class="mt-1 rounded-md border border-slate-300 bg-white px-3 py-2">
                                            <option value="ALL">All schools</option>
                                            <?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo htmlspecialchars($managedSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?>
                                        </select>
                                    </label>
                                    <button type="button" onclick="exportFacilitiesCSV()" class="rounded-md bg-ame-navy px-3 py-2 text-xs font-semibold text-white"><i class="fa-solid fa-download mr-1"></i> Export facilities report</button>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                            <form id="facility-create-form" onsubmit="createFacility(event)" class="mt-4 grid gap-3 rounded-lg border border-slate-200 bg-slate-50 p-4 sm:grid-cols-2 lg:grid-cols-5">
                                <?php if ($currentUser['is_admin']): ?>
                                    <label class="text-xs font-semibold text-slate-700">School<select name="school_id" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="">Select school</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></label>
                                <?php endif; ?>
                                <label class="text-xs font-semibold text-slate-700">Structure type<input name="facility_type" required maxlength="100" placeholder="Classroom, hall, water point…" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Name / identifier<input name="name" required maxlength="160" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Condition<select name="condition_status" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="unknown">Unknown</option><option value="good">Good</option><option value="fair">Fair</option><option value="poor">Poor</option><option value="unusable">Unusable</option></select></label>
                                <label class="text-xs font-semibold text-slate-700 sm:col-span-2 lg:col-span-1">Notes<input name="notes" maxlength="1000" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                <div class="sm:col-span-2 lg:col-span-5"><button class="rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Add structure</button><span id="facility-create-status" class="ml-3 text-xs text-slate-600" aria-live="polite"></span></div>
                            </form>
                        <?php endif; ?>
                        <div id="facility-action-forms" class="mt-4 grid gap-3 md:grid-cols-2">
                            <form id="facility-maintenance-form" onsubmit="saveFacilityMaintenance(event)" class="hidden rounded-lg border border-amber-200 bg-amber-50/50 p-4">
                                <input type="hidden" name="facility_id">
                                <h4 class="text-xs font-bold text-ame-navy">Record maintenance</h4>
                                <div class="mt-3 grid gap-2 sm:grid-cols-2">
                                    <label class="text-xs font-semibold text-slate-700">Date<input name="maintenance_date" type="date" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"></label>
                                    <label class="text-xs font-semibold text-slate-700">Status<select name="status" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="completed">Completed</option><option value="planned">Planned</option><option value="in_progress">In progress</option></select></label>
                                    <label class="text-xs font-semibold text-slate-700 sm:col-span-2">Work / issue<textarea name="description" required maxlength="1000" rows="2" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"></textarea></label>
                                    <label class="text-xs font-semibold text-slate-700">Cost (E, optional)<input name="cost" type="number" min="0" step="0.01" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"></label>
                                </div>
                                <button class="mt-3 rounded-md bg-ame-green px-3 py-2 text-xs font-bold text-white">Save maintenance</button>
                                <button type="button" onclick="closeFacilityForms()" class="ml-2 rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold">Cancel</button>
                                <span id="facility-maintenance-status" class="ml-2 text-xs" aria-live="polite"></span>
                            </form>
                            <form id="facility-photo-form" onsubmit="uploadFacilityPhoto(event)" class="hidden rounded-lg border border-sky-200 bg-sky-50/50 p-4">
                                <input type="hidden" name="facility_id">
                                <h4 class="text-xs font-bold text-ame-navy">Upload structure photo</h4>
                                <label class="mt-3 block text-xs font-semibold text-slate-700">JPEG, PNG, or WebP (max 5 MB)<input name="photo" type="file" accept="image/jpeg,image/png,image/webp" required class="mt-1 block w-full rounded-md border border-slate-300 bg-white px-3 py-2"></label>
                                <button class="mt-3 rounded-md bg-ame-green px-3 py-2 text-xs font-bold text-white">Upload photo</button>
                                <button type="button" onclick="closeFacilityForms()" class="ml-2 rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold">Cancel</button>
                                <span id="facility-photo-status" class="ml-2 text-xs" aria-live="polite"></span>
                            </form>
                        </div>
                        <div id="facilities-list" class="mt-4 grid gap-3 lg:grid-cols-2" aria-live="polite">
                            <p class="text-xs text-slate-500">Loading structure inventory…</p>
                        </div>
                    </div>
                </section>

                <!-- ========================================================= -->
                <!-- TAB 7: GIS & REGIONAL MAP (Leaflet.js + Layer Toggles)    -->
                <!-- ========================================================= -->
                <section id="view-school-issues" class="view-section hidden space-y-5">
                    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 class="font-heading text-lg font-bold text-ame-navy">School needs &amp; follow-up</h2>
                                <p class="mt-1 max-w-3xl text-xs text-slate-600">Report practical school needs—such as water, repairs, safety, or teaching resources—and track the next action, responsible person, due date, and progress. Please keep reports factual and do not include confidential learner or staff details.</p>
                            </div>
                            <?php if ($currentUser['is_admin']): ?>
                                <label class="text-xs font-semibold text-slate-700">School
                                    <select id="school-issue-school-filter" onchange="loadSchoolIssues()" class="mt-1 rounded-md border border-slate-300 bg-white px-3 py-2">
                                        <option value="ALL">All schools</option>
                                        <?php foreach ($managedSchools as $managedSchool): ?>
                                            <option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            <?php endif; ?>
                        </div>
                    </div>
                    <form id="school-issue-create-form" onsubmit="createSchoolIssue(event)" class="rounded-xl border border-amber-200 bg-white p-5 shadow-card">
                        <h3 class="font-heading text-sm font-bold text-ame-navy">Report a school need</h3>
                        <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <?php if ($currentUser['is_admin']): ?>
                                <label class="text-xs font-semibold text-slate-700">School
                                    <select name="school_id" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2">
                                        <option value="">Select school</option>
                                        <?php foreach ($managedSchools as $managedSchool): ?>
                                            <option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            <?php endif; ?>
                            <label class="text-xs font-semibold text-slate-700">Issue area
                                <select name="category" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2">
                                    <option value="water">Water</option><option value="sanitation">Sanitation</option><option value="infrastructure">Infrastructure</option><option value="teaching_resources">Teaching resources</option><option value="safety">Safety</option><option value="utilities">Utilities</option><option value="other">Other</option>
                                </select>
                            </label>
                            <label class="text-xs font-semibold text-slate-700">Priority
                                <select name="priority" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2">
                                    <option value="low">Low</option><option value="normal" selected>Normal</option><option value="high">High</option><option value="urgent">Urgent</option>
                                </select>
                            </label>
                            <label class="text-xs font-semibold text-slate-700">Short title<input name="title" maxlength="160" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                            <label class="text-xs font-semibold text-slate-700 sm:col-span-2">What needs attention?<textarea name="description" maxlength="2000" rows="2" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                            <label class="text-xs font-semibold text-slate-700 sm:col-span-2">Suggested next action<textarea name="next_action" maxlength="1000" rows="2" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                            <label class="text-xs font-semibold text-slate-700">Target date (optional)<input name="due_date" type="date" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                        </div>
                        <div class="mt-3 flex flex-wrap items-center gap-3">
                            <button class="rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Submit for follow-up</button>
                            <span id="school-issue-create-status" class="text-xs text-slate-600" aria-live="polite"></span>
                        </div>
                    </form>
                    <div class="grid gap-3 sm:grid-cols-3" aria-label="School needs requiring attention" aria-live="polite">
                        <div class="rounded-xl border border-rose-200 bg-rose-50 p-4">
                            <div class="text-[11px] font-semibold uppercase tracking-wide text-rose-700">Overdue follow-ups</div>
                            <div id="school-issues-attention-overdue" class="mt-1 font-heading text-2xl font-extrabold text-rose-900 tabular-nums">—</div>
                        </div>
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4">
                            <div class="text-[11px] font-semibold uppercase tracking-wide text-amber-800">Active high / urgent</div>
                            <div id="school-issues-attention-priority" class="mt-1 font-heading text-2xl font-extrabold text-amber-950 tabular-nums">—</div>
                        </div>
                        <div class="rounded-xl border border-sky-200 bg-sky-50 p-4">
                            <div class="text-[11px] font-semibold uppercase tracking-wide text-sky-800">Due in next 7 days</div>
                            <div id="school-issues-attention-due-soon" class="mt-1 font-heading text-2xl font-extrabold text-sky-950 tabular-nums">—</div>
                        </div>
                    </div>
                    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-card">
                        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                            <div><h3 class="font-heading text-sm font-bold text-ame-navy">Reported needs &amp; follow-ups</h3><p id="school-issues-summary" class="mt-1 text-xs text-slate-500" aria-live="polite">Loading school needs…</p></div>
                            <button type="button" onclick="loadSchoolIssues()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Refresh</button>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[1000px] text-left text-xs">
                                <thead class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-500"><tr><?php if ($currentUser['is_admin']): ?><th class="px-4 py-3">School</th><?php endif; ?><th class="px-4 py-3">Need</th><th class="px-4 py-3">Priority</th><th class="px-4 py-3">Next action</th><th class="px-4 py-3">Owner</th><th class="px-4 py-3">Due</th><th class="px-4 py-3">Status</th><?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?><th class="px-4 py-3">Update</th><?php endif; ?></tr></thead>
                                <tbody id="school-issues-body" class="divide-y divide-slate-100"><tr><td colspan="<?php echo $currentUser['is_admin'] ? '8' : (($currentUser['role_code'] === 'PRINCIPAL') ? '7' : '6'); ?>" class="px-4 py-5 text-slate-500">Loading school needs…</td></tr></tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <section id="view-gis" class="view-section hidden space-y-5">
                    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-card">
                        <div class="flex flex-wrap items-center justify-between gap-4 mb-4">
                            <div>
                                <h2 class="font-heading font-bold text-lg text-ame-navy">Geospatial Information & School Locations</h2>
                                <p class="text-xs text-slate-500"><?php echo !$currentUser['is_admin'] ? 'Your school location and school-linked services. Other institutions are not shown.' : 'Interactive locations for active AME schools and their associated services.'; ?></p>
                            </div>
                            <div class="flex flex-wrap items-center gap-3">
                                <div class="flex flex-wrap items-center gap-2 bg-slate-50 px-2.5 py-2 rounded-lg border border-slate-200 text-xs">
                                    <span class="font-semibold text-slate-600">Base map:</span>
                                    <button type="button" onclick="setMapBaseLayer('street')" class="map-base-layer-btn px-2.5 py-1.5 rounded-md border border-slate-300 bg-white text-slate-700 hover:border-ame-green hover:text-ame-green font-medium active-btn">Street</button>
                                    <button type="button" onclick="setMapBaseLayer('satellite')" class="map-base-layer-btn px-2.5 py-1.5 rounded-md border border-slate-300 bg-white text-slate-700 hover:border-ame-green hover:text-ame-green font-medium">Satellite</button>
                                </div>
                                <?php if (!$currentUser['is_admin']): ?>
                                    <div class="flex items-center gap-2 bg-slate-50 px-3.5 py-2 rounded-lg border border-slate-200 text-xs font-medium text-slate-700">
                                        <span class="w-2.5 h-2.5 rounded-full bg-ame-green"></span> Your school only
                                    </div>
                                <?php else: ?>
                                <div class="flex flex-wrap items-center gap-3 bg-slate-50 px-3.5 py-2 rounded-lg border border-slate-200 text-xs">
                                    <label class="inline-flex items-center gap-1.5 cursor-pointer font-medium text-slate-700">
                                        <input type="checkbox" id="layer-primary" checked onchange="updateMapLayers()" class="accent-ame-green rounded">
                                        <span class="w-2.5 h-2.5 rounded-full bg-ame-green"></span> Primary schools
                                    </label>
                                    <label class="inline-flex items-center gap-1.5 cursor-pointer font-medium text-slate-700">
                                        <input type="checkbox" id="layer-high" checked onchange="updateMapLayers()" class="accent-ame-navy rounded">
                                        <span class="w-2.5 h-2.5 rounded-full bg-ame-navy"></span> High schools
                                    </label>
                                    <label class="inline-flex items-center gap-1.5 cursor-pointer font-medium text-slate-700">
                                        <input type="checkbox" id="layer-clinics" checked onchange="updateMapLayers()" class="accent-sky-600 rounded">
                                        <span class="w-2.5 h-2.5 rounded-full bg-sky-600"></span> Clinics
                                    </label>
                                    <label class="inline-flex items-center gap-1.5 cursor-pointer font-medium text-slate-700">
                                        <input type="checkbox" id="layer-police" checked onchange="updateMapLayers()" class="accent-amber-600 rounded">
                                        <span class="w-2.5 h-2.5 rounded-full bg-amber-600"></span> Police stations
                                    </label>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
                            <div class="lg:col-span-8">
                                <div id="eswatini-map" class="border border-slate-200 shadow-inner"></div>
                            </div>
                            <div class="lg:col-span-4 bg-slate-50 rounded-xl p-4 border border-slate-200 flex flex-col justify-between">
                                <div>
                                    <div id="location-editor" class="hidden mb-4 p-3.5 rounded-lg border border-emerald-200 bg-white space-y-3">
                                        <div class="flex items-center justify-between gap-2">
                                            <h3 class="font-heading font-bold text-xs text-ame-navy"><i class="fa-solid fa-map-pin text-ame-green mr-1"></i> <?php echo $currentUser['is_admin'] ? 'Edit School Location' : 'Set Your School Pin'; ?></h3>
                                            <span class="text-[10px] font-semibold uppercase text-emerald-700"><?php echo $currentUser['is_admin'] ? 'Administrator' : 'For verification'; ?></span>
                                        </div>
                                        <?php if ($currentUser['is_admin']): ?>
                                            <label class="block text-[11px] font-semibold text-slate-600" for="location-school-select">School</label>
                                            <select id="location-school-select" onchange="loadSelectedSchoolLocation()" class="w-full text-xs border border-slate-300 rounded-md px-2.5 py-2 bg-white text-slate-800">
                                                <?php foreach (array_merge($dashboardData['schools'] ?? [], $dashboardData['mapLocations'] ?? []) as $locationSchool): ?>
                                                    <option value="<?php echo htmlspecialchars($locationSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($locationSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php else: ?>
                                            <input id="location-school-select" type="hidden" value="<?php echo htmlspecialchars((string) ($currentUser['school_code'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                                            <p class="text-[11px] text-slate-500">Click your school on the map or enter its GPS coordinates. An administrator will verify submitted changes.</p>
                                        <?php endif; ?>
                                        <div class="grid grid-cols-2 gap-2">
                                            <label class="text-[11px] font-semibold text-slate-600">Latitude
                                                <input id="location-latitude" type="number" step="0.0000001" min="-90" max="90" class="mt-1 w-full text-xs font-mono border border-slate-300 rounded-md px-2.5 py-2" placeholder="-26.0000000">
                                            </label>
                                            <label class="text-[11px] font-semibold text-slate-600">Longitude
                                                <input id="location-longitude" type="number" step="0.0000001" min="-180" max="180" class="mt-1 w-full text-xs font-mono border border-slate-300 rounded-md px-2.5 py-2" placeholder="31.0000000">
                                            </label>
                                        </div>
                                        <p id="location-editor-status" class="text-[11px] text-slate-500" aria-live="polite">Click the map to set coordinates, or enter them above.</p>
                                        <button type="button" onclick="saveSchoolLocation()" class="w-full inline-flex items-center justify-center gap-2 rounded-md bg-ame-green px-3 py-2 text-xs font-semibold text-white hover:bg-emerald-800">
                                            <i class="fa-solid fa-floppy-disk"></i> <?php echo $currentUser['is_admin'] ? 'Save Location' : 'Submit Coordinates'; ?>
                                        </button>
                                    </div>
                                    <?php if ($currentUser['is_admin']): ?>
                                        <form id="school-service-form" onsubmit="saveSchoolService(event)" class="mb-4 rounded-lg border border-sky-200 bg-white p-3.5 space-y-2.5">
                                            <h3 class="font-heading font-bold text-xs text-ame-navy">Add clinic or police station</h3>
                                            <p class="text-[11px] text-slate-500">Enter verified service details. No locations are pre-filled or assumed.</p>
                                            <select name="school_id" required class="w-full text-xs border border-slate-300 rounded-md px-2.5 py-2 bg-white"><option value="">Associated school</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select>
                                            <div class="grid grid-cols-2 gap-2">
                                                <select name="service_type" class="text-xs border border-slate-300 rounded-md px-2.5 py-2 bg-white"><option value="clinic">Clinic</option><option value="police">Police station</option></select>
                                                <input name="name" required maxlength="160" placeholder="Service name" class="min-w-0 text-xs border border-slate-300 rounded-md px-2.5 py-2">
                                            </div>
                                            <input name="phone" maxlength="40" placeholder="Phone (optional)" class="w-full text-xs border border-slate-300 rounded-md px-2.5 py-2">
                                            <input name="address" maxlength="500" placeholder="Address / directions (optional)" class="w-full text-xs border border-slate-300 rounded-md px-2.5 py-2">
                                            <div class="grid grid-cols-2 gap-2">
                                                <input name="latitude" type="number" step="0.0000001" min="-90" max="90" required placeholder="Latitude" class="min-w-0 text-xs font-mono border border-slate-300 rounded-md px-2.5 py-2">
                                                <input name="longitude" type="number" step="0.0000001" min="-180" max="180" required placeholder="Longitude" class="min-w-0 text-xs font-mono border border-slate-300 rounded-md px-2.5 py-2">
                                            </div>
                                            <p id="school-service-status" class="text-[11px] text-slate-500" aria-live="polite">Click the map to fill the location coordinates.</p>
                                            <button class="w-full rounded-md bg-ame-green px-3 py-2 text-xs font-semibold text-white">Save verified location</button>
                                        </form>
                                    <?php endif; ?>
                                    <div class="flex items-center justify-between border-b border-slate-200 pb-2.5 mb-3">
                                        <h3 class="font-heading font-bold text-xs uppercase tracking-wider text-ame-navy">
                                            <i class="fa-solid fa-location-crosshairs text-ame-green mr-1.5"></i> Spatial Telemetry
                                        </h3>
                                        <span class="text-[10px] font-mono text-slate-400 shrink-0">WGS84</span>
                                    </div>
                                    <div id="map-telemetry-panel" class="space-y-3 text-xs">
                                        <div class="p-3.5 rounded-lg bg-white border border-slate-200 text-slate-500">
                                            <?php echo !$currentUser['is_admin'] ? 'Select your school pin to inspect its location and school details.' : 'Select a school pin to inspect its location, enrolment, and infrastructure details.'; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <?php if ($currentUser['role_code'] === 'PRINCIPAL'): ?>
                    <section id="view-notes" class="view-section hidden space-y-5">
                        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <h2 class="font-heading text-lg font-bold text-ame-navy">My Notes</h2>
                                    <p class="mt-1 text-xs text-slate-500">Keep personal reminders and working notes for your school.</p>
                                </div>
                                <span class="inline-flex items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-semibold text-ame-green">
                                    <i class="fa-solid fa-lock" aria-hidden="true"></i> Private to your account
                                </span>
                            </div>
                            <p class="mt-3 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-[11px] text-slate-600">Only the principal account that creates a note can view, edit, or delete it.</p>
                        </div>
                        <div class="grid gap-5 lg:grid-cols-5">
                            <form id="principal-note-form" onsubmit="savePrincipalNote(event)" class="space-y-3 rounded-xl border border-slate-200 bg-white p-5 shadow-card lg:col-span-2">
                                <h3 id="principal-note-form-heading" class="font-heading text-sm font-bold text-ame-navy">Write a note</h3>
                                <label class="block text-xs font-semibold text-slate-700">Title (optional)
                                    <input id="principal-note-title" type="text" maxlength="160" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm" placeholder="e.g. Follow up this week">
                                </label>
                                <label class="block text-xs font-semibold text-slate-700">Note
                                    <textarea id="principal-note-content" required maxlength="10000" rows="8" class="mt-1 w-full resize-y rounded-md border border-slate-300 px-3 py-2 text-sm" placeholder="Write a reminder or working note..."></textarea>
                                </label>
                                <p id="principal-note-status" class="text-xs text-slate-500" aria-live="polite"></p>
                                <div class="flex flex-wrap gap-2">
                                    <button id="principal-note-save-button" type="submit" class="rounded-md bg-ame-green px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-800">Save note</button>
                                    <button id="principal-note-cancel-button" type="button" onclick="cancelPrincipalNoteEdit()" class="hidden rounded-md border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700">Cancel edit</button>
                                </div>
                            </form>
                            <div class="space-y-3 rounded-xl border border-slate-200 bg-white p-5 shadow-card lg:col-span-3">
                                <div class="flex items-center justify-between gap-3">
                                    <h3 class="font-heading text-sm font-bold text-ame-navy">Saved notes</h3>
                                    <span id="principal-notes-load-status" class="text-[11px] text-slate-500" aria-live="polite"></span>
                                </div>
                                <div id="principal-notes-list" class="space-y-3">
                                    <p class="rounded-lg border border-dashed border-slate-300 px-4 py-6 text-center text-xs text-slate-500">Your saved notes will appear here.</p>
                                </div>
                            </div>
                        </div>
                    </section>
                <?php endif; ?>

                <!-- ========================================================= -->
                <!-- TAB 8: REPORTS & ANALYTICS                                -->
                <!-- ========================================================= -->
                <section id="view-reports" class="view-section hidden space-y-5">
                    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 class="font-heading text-lg font-bold text-ame-navy">Choose report sections</h2>
                                <p class="mt-1 text-xs text-slate-500">Select the reports you want to view. Nothing is displayed until you choose a section.</p>
                            </div>
                            <div class="flex gap-2">
                                <button type="button" onclick="showAllReportPanels()" class="rounded-md bg-ame-green px-3 py-2 text-xs font-semibold text-white">Show all available</button>
                                <button type="button" onclick="clearReportPanels()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Clear selection</button>
                            </div>
                        </div>
                        <fieldset class="mt-4">
                            <legend class="sr-only">Available report sections</legend>
                            <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                <label class="flex items-start gap-2 rounded-lg border border-slate-200 p-3 text-xs font-semibold text-slate-700">
                                    <input type="checkbox" value="institutional-board" data-report-section-option onchange="toggleReportPanel(this)" class="mt-0.5 accent-emerald-700">
                                    <span>Institutional &amp; board report exports</span>
                                </label>
                                <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                                    <label class="flex items-start gap-2 rounded-lg border border-slate-200 p-3 text-xs font-semibold text-slate-700">
                                        <input type="checkbox" value="termly-school-reports" data-report-section-option onchange="toggleReportPanel(this)" class="mt-0.5 accent-emerald-700">
                                        <span>Termly school reports</span>
                                    </label>
                                <?php endif; ?>
                                <?php if ($currentUser['is_admin'] || in_array($currentUser['role_code'], ['PRINCIPAL', 'BURSAR'], true)): ?>
                                    <label class="flex items-start gap-2 rounded-lg border border-slate-200 p-3 text-xs font-semibold text-slate-700">
                                        <input type="checkbox" value="financial-activity" data-report-section-option onchange="toggleReportPanel(this)" class="mt-0.5 accent-emerald-700">
                                        <span>Financial activity</span>
                                    </label>
                                <?php endif; ?>
                                <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                                    <label class="flex items-start gap-2 rounded-lg border border-slate-200 p-3 text-xs font-semibold text-slate-700">
                                        <input type="checkbox" value="comprehensive-overview" data-report-section-option onchange="toggleReportPanel(this)" class="mt-0.5 accent-emerald-700">
                                        <span>Comprehensive school overview</span>
                                    </label>
                                <?php endif; ?>
                                <?php if (in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                                    <label class="flex items-start gap-2 rounded-lg border border-slate-200 p-3 text-xs font-semibold text-slate-700">
                                        <input type="checkbox" value="class-assessments" data-report-section-option onchange="toggleReportPanel(this)" class="mt-0.5 accent-emerald-700">
                                        <span>Class lists &amp; assessment marks</span>
                                    </label>
                                <?php endif; ?>
                                <?php if ($currentUser['is_admin'] || in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                                    <label class="flex items-start gap-2 rounded-lg border border-slate-200 p-3 text-xs font-semibold text-slate-700">
                                        <input type="checkbox" value="principal-command-center" data-report-section-option onchange="toggleReportPanel(this)" class="mt-0.5 accent-emerald-700">
                                        <span>Principal command center</span>
                                    </label>
                                <?php endif; ?>
                                <?php if (in_array($currentUser['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'SECRETARY'], true)): ?>
                                    <label class="flex items-start gap-2 rounded-lg border border-slate-200 p-3 text-xs font-semibold text-slate-700">
                                        <input type="checkbox" value="student-report-cards" data-report-section-option onchange="toggleReportPanel(this)" class="mt-0.5 accent-emerald-700">
                                        <span>Student report cards &amp; promotion register</span>
                                    </label>
                                <?php endif; ?>
                            </div>
                        </fieldset>
                        <p id="reports-selection-status" class="mt-3 text-xs text-slate-500" role="status" aria-live="polite">No report sections selected.</p>
                    </div>
                    <div data-report-panel="institutional-board" class="hidden bg-white rounded-xl p-6 border border-slate-200 shadow-card">
                        <h2 class="font-heading font-bold text-lg text-ame-navy">Institutional & Board Reporting Engine</h2>
                        <p class="text-xs text-slate-500 mt-0.5">Export permissions are strictly governed by Section 9 institutional and financial clearance.</p>
                        <div class="mt-4 flex flex-wrap items-end gap-3 rounded-lg bg-slate-50 p-3">
                            <?php if ($currentUser['is_admin']): ?>
                                <label class="text-xs font-semibold text-slate-700">School
                                    <select id="report-export-school" class="mt-1 block min-w-48 rounded-md border border-slate-300 bg-white px-3 py-2 text-xs">
                                        <option value="ALL">All schools</option>
                                        <?php foreach ($managedSchools as $managedSchool): ?>
                                            <option value="<?php echo htmlspecialchars($managedSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            <?php endif; ?>
                            <label class="text-xs font-semibold text-slate-700">Academic year
                                <input id="report-export-year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" class="mt-1 block w-28 rounded-md border border-slate-300 px-3 py-2 text-xs">
                            </label>
                            <label class="text-xs font-semibold text-slate-700">Term
                                <select id="report-export-term" class="mt-1 block rounded-md border border-slate-300 bg-white px-3 py-2 text-xs">
                                    <option value="1" <?php echo $currentAcademicTerm === 1 ? 'selected' : ''; ?>>Term 1</option>
                                    <option value="2" <?php echo $currentAcademicTerm === 2 ? 'selected' : ''; ?>>Term 2</option>
                                    <option value="3" <?php echo $currentAcademicTerm === 3 ? 'selected' : ''; ?>>Term 3</option>
                                </select>
                            </label>
                            <?php if ($currentUser['is_admin']): ?>
                                <p class="text-[11px] text-slate-500">All-schools ledger exports create a separate branded worksheet for each school.</p>
                            <?php else: ?>
                                <p class="text-[11px] text-slate-500">Exports use your assigned school and include its emblem and contact details.</p>
                            <?php endif; ?>
                        </div>
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mt-4">
                            <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                            <div class="p-5 rounded-xl border border-slate-200 bg-slate-50/50 flex flex-col justify-between">
                                <div>
                                    <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-emerald-50 text-ame-green border border-emerald-200">Section 9.1</span>
                                    <h3 class="font-heading font-bold text-sm text-ame-navy mt-2">Institution Termly Profile</h3>
                                    <p class="text-xs text-slate-600 mt-1">Learner roll, class ratios, educator qualifications, and facility audit for the active school scope.</p>
                                </div>
                                <button type="button" onclick="downloadInstitutionTermlyProfile()" class="mt-4 w-full py-2 rounded-lg bg-ame-navy text-white text-xs font-semibold hover:bg-ame-navyHover transition">
                                    <i class="fa-solid fa-download mr-1.5"></i> Export School Report
                                </button>
                            </div>
                            <?php endif; ?>

                            <div id="report-consolidated-card" class="p-5 rounded-xl border border-ame-gold/60 bg-ame-goldSoft/40 flex flex-col justify-between">
                                <div>
                                    <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-ame-navy text-ame-gold">Section 9.2 • Super Admin</span>
                                    <h3 class="font-heading font-bold text-sm text-ame-navy mt-2">Mid-Year Conference Consolidated Report</h3>
                                    <p class="text-xs text-slate-600 mt-1">Live 18th Episcopal District cross-school summary.</p>
                                </div>
                                <button onclick="showToast('Exported Consolidated 2026 Board Report.', 'success')" class="mt-4 w-full py-2 rounded-lg bg-ame-green text-white text-xs font-semibold hover:bg-ame-greenHover transition">
                                    <i class="fa-solid fa-file-pdf mr-1.5"></i> Export Board Report
                                </button>
                            </div>

                            <div id="report-financial-card" class="<?php echo ($currentUser['is_admin'] || in_array($currentUser['role_code'], ['PRINCIPAL', 'BURSAR'], true)) ? '' : 'hidden'; ?> p-5 rounded-xl border border-slate-200 bg-slate-50/50 flex flex-col justify-between">
                                <div>
                                    <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-amber-50 text-amber-800 border border-amber-200">Section 9.3 • Authorised</span>
                                    <h3 class="font-heading font-bold text-sm text-ame-navy mt-2">Income, Expenditure & Levy Ledger</h3>
                                    <p class="text-xs text-slate-600 mt-1">Transaction details and totals for the selected school scope, term, and academic year.</p>
                                </div>
                                <button type="button" onclick="downloadInstitutionFinancialLedger()" class="mt-4 w-full py-2 rounded-lg bg-ame-navy text-white text-xs font-semibold hover:bg-ame-navyHover transition">
                                    <i class="fa-solid fa-file-excel mr-1.5"></i> Export Financial Ledger (.xlsx)
                                </button>
                            </div>
                        </div>
                    </div>
                    <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                        <div data-report-panel="termly-school-reports" class="hidden rounded-xl border border-emerald-200 bg-white p-5 shadow-card">
                            <div class="flex flex-wrap items-end justify-between gap-3">
                                <div>
                                    <h3 class="font-heading text-base font-bold text-ame-navy">Termly School Report</h3>
                                    <p class="mt-1 max-w-3xl text-xs text-slate-600">Principals prepare a structured school narrative for AME review. Use the sections that apply to your school; supporting School Report documents can be attached after saving a draft.</p>
                                </div>
                                <div class="flex flex-wrap items-end gap-2">
                                    <label class="text-xs font-semibold text-slate-700">Year
                                        <input id="school-term-report-filter-year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" class="mt-1 block w-24 rounded-md border border-slate-300 px-3 py-2 text-xs">
                                    </label>
                                    <label class="text-xs font-semibold text-slate-700">Term
                                        <select id="school-term-report-filter-term" class="mt-1 block rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="0">All terms</option><option value="1">Term 1</option><option value="2">Term 2</option><option value="3">Term 3</option></select>
                                    </label>
                                    <?php if ($currentUser['is_admin']): ?>
                                        <label class="text-xs font-semibold text-slate-700">School
                                            <select id="school-term-report-filter-school" class="mt-1 block rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="ALL">All schools</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo htmlspecialchars($managedSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select>
                                        </label>
                                    <?php endif; ?>
                                    <button type="button" onclick="loadSchoolTermReports()" class="rounded-md bg-ame-green px-3 py-2 text-xs font-semibold text-white">Refresh reports</button>
                                </div>
                            </div>
                            <?php if ($currentUser['role_code'] === 'PRINCIPAL'): ?>
                                <form id="school-term-report-form" onsubmit="saveSchoolTermReport(event, false)" class="mt-5 border-t border-slate-100 pt-4">
                                    <input type="hidden" name="report_id" value="">
                                    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                                        <h4 id="school-term-report-form-title" class="text-sm font-bold text-ame-navy">Start a report</h4>
                                        <button type="button" onclick="resetSchoolTermReportForm()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">New report</button>
                                    </div>
                                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                                        <label class="text-xs font-semibold text-slate-700">Academic year<input name="year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" required class="mt-1 block w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                        <label class="text-xs font-semibold text-slate-700">Term<select name="term" required class="mt-1 block w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="1">Term 1</option><option value="2">Term 2</option><option value="3">Term 3</option></select></label>
                                        <label class="text-xs font-semibold text-slate-700">Learners (optional)<input name="enrolled_learners" type="number" min="0" max="5000" class="mt-1 block w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                        <label class="text-xs font-semibold text-slate-700">Teaching staff (optional)<input name="teaching_staff" type="number" min="0" max="5000" class="mt-1 block w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                        <label class="text-xs font-semibold text-slate-700">Non-teaching staff (optional)<input name="non_teaching_staff" type="number" min="0" max="5000" class="mt-1 block w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                    </div>
                                    <div class="mt-3 grid gap-3 md:grid-cols-2">
                                        <label class="text-xs font-semibold text-slate-700">Achievements<textarea name="achievements" rows="3" maxlength="5000" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2" placeholder="Academic, co-curricular, school, or community achievements"></textarea></label>
                                        <label class="text-xs font-semibold text-slate-700">Academic progress<textarea name="academic_update" rows="3" maxlength="5000" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2" placeholder="Progress, assessment highlights, and areas needing support"></textarea></label>
                                        <label class="text-xs font-semibold text-slate-700">Spirituality and community<textarea name="spirituality_community_update" rows="3" maxlength="5000" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                                        <label class="text-xs font-semibold text-slate-700">Food security and learner wellbeing<textarea name="food_security_update" rows="3" maxlength="5000" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                                        <label class="text-xs font-semibold text-slate-700">Infrastructure and resources<textarea name="infrastructure_update" rows="3" maxlength="5000" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                                        <label class="text-xs font-semibold text-slate-700">Staff developments<textarea name="staff_developments" rows="3" maxlength="5000" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                                        <label class="text-xs font-semibold text-slate-700">Challenges<textarea name="challenges" rows="3" maxlength="5000" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                                        <label class="text-xs font-semibold text-slate-700">Support requested<textarea name="support_requested" rows="3" maxlength="5000" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                                        <label class="text-xs font-semibold text-slate-700 md:col-span-2">Plans for next term<textarea name="next_term_plans" rows="3" maxlength="5000" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                                    </div>
                                    <div id="school-term-report-evidence-panel" class="mt-3 hidden rounded-lg border border-sky-200 bg-sky-50 p-3">
                                        <label class="block text-xs font-semibold text-slate-700">Attach supporting School Report document
                                            <input id="school-term-report-evidence-file" type="file" accept=".pdf,.docx,.jpg,.jpeg,.png,.webp,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document,image/jpeg,image/png,image/webp" class="mt-1 block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-xs">
                                        </label>
                                        <button type="button" onclick="attachSchoolTermReportEvidence()" class="mt-2 rounded-md border border-sky-300 bg-white px-3 py-2 text-xs font-semibold text-sky-900">Upload evidence</button>
                                        <p id="school-term-report-evidence-status" class="mt-2 text-xs text-slate-600" aria-live="polite">Evidence is added to the private School Report document repository.</p>
                                        <ul id="school-term-report-evidence-list" class="mt-2 list-inside list-disc text-xs text-slate-700"></ul>
                                    </div>
                                    <p id="school-term-report-status" class="mt-3 text-xs text-slate-600" aria-live="polite"></p>
                                    <div class="mt-3 flex flex-wrap gap-2">
                                        <button type="button" onclick="saveSchoolTermReport(event, false)" class="rounded-md border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700">Save draft</button>
                                        <button type="button" onclick="saveSchoolTermReport(event, true)" class="rounded-md bg-ame-green px-4 py-2 text-xs font-semibold text-white">Submit for AME review</button>
                                    </div>
                                </form>
                            <?php endif; ?>
                            <div class="mt-5 border-t border-slate-100 pt-4">
                                <h4 class="text-sm font-bold text-ame-navy"><?php echo $currentUser['is_admin'] ? 'Reports awaiting review and school history' : 'Submitted reports and review history'; ?></h4>
                                <div id="school-term-reports-list" class="mt-3 space-y-3" aria-live="polite"><p class="rounded-lg bg-slate-50 p-4 text-xs text-slate-500">Load termly reports to view their status.</p></div>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($currentUser['is_admin'] || in_array($currentUser['role_code'], ['PRINCIPAL', 'BURSAR'], true)): ?>
                        <div data-report-panel="financial-activity" class="hidden rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                            <div class="flex flex-wrap items-end justify-between gap-3">
                                <div>
                                    <h3 class="font-heading text-base font-bold text-ame-navy">Money In & Out</h3>
                                    <p class="mt-1 text-xs text-slate-500">Monthly transactions and totals for the selected year or term, from saved finance records.</p>
                                </div>
                                <div class="flex flex-wrap items-end gap-2">
                                    <label class="text-xs font-semibold text-slate-700">Year
                                        <input id="reports-finance-year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" onchange="loadReportsFinanceAnalytics()" class="mt-1 block w-24 rounded-md border border-slate-300 px-3 py-2 text-xs">
                                    </label>
                                    <label class="text-xs font-semibold text-slate-700">Term
                                        <select id="reports-finance-term" onchange="loadReportsFinanceAnalytics()" class="mt-1 block rounded-md border border-slate-300 bg-white px-3 py-2 text-xs">
                                            <option value="0">Full year</option>
                                            <option value="1">Term 1 · Jan–Apr</option>
                                            <option value="2">Term 2 · May–Aug</option>
                                            <option value="3">Term 3 · Sep–Dec</option>
                                        </select>
                                    </label>
                                    <?php if ($currentUser['is_admin']): ?>
                                        <label class="text-xs font-semibold text-slate-700">School
                                            <select id="reports-finance-school" onchange="loadReportsFinanceAnalytics()" class="mt-1 block rounded-md border border-slate-300 bg-white px-3 py-2 text-xs">
                                                <option value="ALL">All schools</option>
                                                <?php foreach ($managedSchools as $managedSchool): ?>
                                                    <option value="<?php echo htmlspecialchars($managedSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                    <?php endif; ?>
                                    <button type="button" onclick="loadReportsFinanceAnalytics()" class="rounded-md bg-ame-green px-3 py-2 text-xs font-semibold text-white">Refresh</button>
                                    <button type="button" onclick="downloadReportsFinancePdf()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700"><i class="fa-solid fa-file-pdf mr-1"></i> Download PDF</button>
                                </div>
                            </div>
                            <div class="mt-4 grid gap-3 sm:grid-cols-3">
                                <div class="rounded-lg border border-emerald-200 bg-emerald-50/50 p-4"><span class="text-xs font-semibold text-emerald-800">Money in</span><div id="reports-finance-income" class="mt-1 text-xl font-bold text-emerald-800">Loading…</div></div>
                                <div class="rounded-lg border border-rose-200 bg-rose-50/50 p-4"><span class="text-xs font-semibold text-rose-800">Money out</span><div id="reports-finance-expenditure" class="mt-1 text-xl font-bold text-rose-800">Loading…</div></div>
                                <div class="rounded-lg border border-slate-200 bg-slate-50 p-4"><span class="text-xs font-semibold text-slate-600">Net movement</span><div id="reports-finance-net" class="mt-1 text-xl font-bold text-ame-navy">Loading…</div></div>
                            </div>
                            <p id="reports-finance-status" class="mt-3 text-xs text-slate-500" aria-live="polite">Loading finance activity…</p>
                            <div class="mt-3 h-72"><canvas id="reports-finance-chart" role="img" aria-label="Monthly money in and money out chart"></canvas></div>
                            <div class="mt-4 overflow-x-auto rounded-lg border border-slate-200">
                                <table class="w-full text-left text-xs">
                                    <thead class="bg-slate-50 text-[10px] uppercase text-slate-500"><tr><th class="px-3 py-2">Month</th><th class="px-3 py-2 text-right">Transactions</th><th class="px-3 py-2 text-right">Money in</th><th class="px-3 py-2 text-right">Money out</th><th class="px-3 py-2 text-right">Net</th></tr></thead>
                                    <tbody id="reports-finance-monthly-body" class="divide-y divide-slate-100"><tr><td colspan="5" class="px-3 py-3 text-slate-500">Monthly totals will appear here.</td></tr></tbody>
                                </table>
                            </div>
                        </div>
                        <div id="finance-month-transactions-modal" class="fixed inset-0 z-[80] hidden items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true" aria-labelledby="finance-month-transactions-title" onkeydown="if (event.key === 'Escape') closeFinanceMonthTransactions()">
                            <button type="button" class="absolute inset-0 h-full w-full cursor-default" aria-label="Close monthly transactions" onclick="closeFinanceMonthTransactions()"></button>
                            <div class="relative flex max-h-[90vh] w-full max-w-6xl flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-2xl">
                                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-5 py-4">
                                    <div><h3 id="finance-month-transactions-title" class="font-heading text-base font-bold text-ame-navy">Monthly transactions</h3><p id="finance-month-transactions-summary" class="mt-1 text-xs text-slate-500">Select a month to view its records.</p></div>
                                    <button type="button" onclick="closeFinanceMonthTransactions()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Close</button>
                                </div>
                                <form class="flex flex-wrap items-end gap-2 border-b border-slate-100 px-5 py-3" onsubmit="searchFinanceMonthTransactions(event)">
                                    <label class="min-w-[220px] flex-1 text-xs font-semibold text-slate-700">Search this month
                                        <input id="finance-month-transactions-search" type="search" maxlength="100" placeholder="Category, description, or reference" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-xs">
                                    </label>
                                    <button type="submit" class="rounded-md bg-ame-navy px-3 py-2 text-xs font-semibold text-white">Search</button>
                                </form>
                                <div class="min-h-0 flex-1 overflow-auto">
                                    <table class="w-full text-left text-xs">
                                        <thead class="sticky top-0 bg-slate-50 text-[10px] uppercase text-slate-500"><tr><th class="px-4 py-3">Full date</th><th class="px-4 py-3">School</th><th class="px-4 py-3">Type</th><th class="px-4 py-3">Category</th><th class="px-4 py-3">Description</th><th class="px-4 py-3 text-right">Amount</th><th class="px-4 py-3">Reference</th></tr></thead>
                                        <tbody id="finance-month-transactions-body" class="divide-y divide-slate-100"><tr><td colspan="7" class="px-4 py-5 text-slate-500">Choose a month to view its transactions.</td></tr></tbody>
                                    </table>
                                </div>
                                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 px-5 py-3">
                                    <p id="finance-month-transactions-page-status" class="text-xs text-slate-500" aria-live="polite"></p>
                                    <div class="flex gap-2"><button id="finance-month-transactions-previous" type="button" onclick="changeFinanceMonthTransactionsPage(-1)" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Previous</button><button id="finance-month-transactions-next" type="button" onclick="changeFinanceMonthTransactionsPage(1)" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Next</button></div>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                        <div data-report-panel="comprehensive-overview" class="hidden rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                            <div class="flex flex-wrap items-end justify-between gap-3">
                                <div class="max-w-2xl">
                                    <h3 class="font-heading text-base font-bold text-ame-navy">Comprehensive School Overview</h3>
                                    <p class="mt-1 text-xs text-slate-500">A principal's report combining class enrolment, learner movement, attendance, assessments, disciplinary cases, staff, facilities, and recorded money in and out.</p>
                                </div>
                                <div class="flex flex-wrap items-end gap-2">
                                    <?php if ($currentUser['is_admin']): ?>
                                        <label class="text-xs font-semibold text-slate-700">School
                                            <select id="overview-school" class="mt-1 block rounded-md border border-slate-300 bg-white px-3 py-2 text-xs">
                                                <option value="">Choose a school</option>
                                                <?php foreach ($managedSchools as $managedSchool): ?>
                                                    <option value="<?php echo htmlspecialchars($managedSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                    <?php endif; ?>
                                    <label class="text-xs font-semibold text-slate-700">Year
                                        <input id="overview-year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" class="mt-1 block w-24 rounded-md border border-slate-300 px-3 py-2 text-xs">
                                    </label>
                                    <label class="text-xs font-semibold text-slate-700">Term
                                        <select id="overview-term" class="mt-1 block rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="1">Term 1</option><option value="2">Term 2</option><option value="3">Term 3</option></select>
                                    </label>
                                    <button type="button" onclick="loadSchoolOverview()" class="rounded-md bg-ame-green px-4 py-2 text-xs font-semibold text-white hover:bg-ame-greenHover">Generate report</button>
                                    <button type="button" onclick="downloadSchoolOverviewPdf()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Download PDF</button>
                                </div>
                            </div>
                            <div id="school-overview-result" class="mt-4" aria-live="polite">
                                <p class="rounded-lg bg-slate-50 p-4 text-xs text-slate-500">Choose a year and term, then generate the school overview.</p>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if (in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                        <div data-report-panel="class-assessments" class="hidden rounded-xl border border-slate-200 bg-white shadow-card overflow-hidden">
                            <div data-report-school-letterhead class="px-5 pt-4"></div>
                            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                                <div><h3 class="font-heading text-sm font-bold text-ame-navy">Class lists and assessment marks</h3><p class="mt-1 text-xs text-slate-500">Each student appears once. Select a student to expand their assessment history.</p></div>
                                <?php if ($currentUser['is_admin']): ?><select id="hierarchy-class-school" onchange="loadHierarchyClassData()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="ALL">All schools</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select><?php endif; ?>
                            </div>
                            <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-[11px] uppercase text-slate-500"><tr><th class="px-4 py-3">Teacher(s)</th><th class="px-4 py-3">Subject(s)</th><th class="px-4 py-3">Class(es)</th><th class="px-4 py-3">Student / history</th><th class="px-4 py-3">Assessments</th><th class="px-4 py-3 text-right">Latest mark</th></tr></thead><tbody id="hierarchy-class-body" class="divide-y divide-slate-100"><tr><td colspan="6" class="px-4 py-4 text-slate-500">Loading class records…</td></tr></tbody></table></div>
                        </div>
                    <?php endif; ?>
                    <?php if ($currentUser['is_admin'] || in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                        <div data-report-panel="principal-command-center" class="hidden rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                            <div data-report-school-letterhead></div>
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <div><h3 class="font-heading text-sm font-bold text-ame-navy">Principal command center</h3><p class="mt-1 text-xs text-slate-500">Live academic submissions and missing work for the selected term.</p></div>
                                <button type="button" onclick="loadPrincipalCommandCenter()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Refresh status</button>
                            </div>
                            <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <div class="rounded-lg border border-slate-200 bg-slate-50 p-4"><span class="text-[11px] font-semibold text-slate-500">Class submissions</span><div id="principal-class-submissions" class="mt-1 text-xl font-bold text-ame-navy">—</div></div>
                                <div class="rounded-lg border border-slate-200 bg-slate-50 p-4"><span class="text-[11px] font-semibold text-slate-500">Registered learners</span><div id="principal-roster-count" class="mt-1 text-xl font-bold text-ame-navy">—</div></div>
                                <div class="rounded-lg border border-slate-200 bg-slate-50 p-4"><span class="text-[11px] font-semibold text-slate-500">Assessment marks</span><div id="principal-marks-count" class="mt-1 text-xl font-bold text-ame-navy">—</div></div>
                                <div class="rounded-lg border border-amber-200 bg-amber-50 p-4"><span class="text-[11px] font-semibold text-amber-700">Rosters needing marks</span><div id="principal-missing-marks" class="mt-1 text-xl font-bold text-amber-800">—</div></div>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if (in_array($currentUser['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'SECRETARY'], true)): ?>
                    <div data-report-panel="student-report-cards" class="hidden rounded-xl border border-slate-200 bg-white shadow-card overflow-hidden">
                        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                            <div><h3 class="font-heading text-sm font-bold text-ame-navy">Term report cards and promotion register</h3><p class="mt-1 text-xs text-slate-500">Subject averages, class rank, descriptors, and principal approval.</p></div>
                            <div class="flex flex-wrap items-center gap-2">
                                <input id="report-card-year" type="number" min="2000" max="2100" value="2026" onchange="resetReportCardClassFilter()" class="rounded-md border border-slate-300 px-3 py-2 text-xs">
                                <select id="report-card-term" onchange="resetReportCardClassFilter()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="1">Term 1</option><option value="2">Term 2</option><option value="3">Term 3</option></select>
                                <select id="report-card-class" aria-label="Filter report cards by class" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="ALL">All classes</option></select>
                                <?php if ($currentUser['is_admin']): ?><select id="report-card-school" onchange="loadReportCards()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="ALL">All schools</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo htmlspecialchars($managedSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select><?php endif; ?>
                                <button type="button" onclick="loadReportCards()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Load cards</button>
                                <?php if (in_array($currentUser['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL'], true)): ?><button type="button" onclick="approveAllReportCards()" class="rounded-md bg-ame-green px-3 py-2 text-xs font-semibold text-white">Approve class cards</button><?php endif; ?>
                            </div>
                        </div>
                        <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-[11px] uppercase text-slate-500"><tr><th class="px-4 py-3">Student</th><th class="px-4 py-3">Class</th><th class="px-4 py-3 text-right">Average</th><th class="px-4 py-3 text-right">Rank</th><th class="px-4 py-3">Grade</th><th class="px-4 py-3">Promotion</th><?php if (in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?><th class="px-4 py-3 text-right">Action</th><?php endif; ?></tr></thead><tbody id="report-cards-body" class="divide-y divide-slate-100"><tr><td colspan="<?php echo in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true) ? '7' : '6'; ?>" class="px-4 py-4 text-slate-500">Select a term and load report cards.</td></tr></tbody></table></div>
                    </div>
                </section>

                <!-- ========================================================= -->
                <!-- TAB 9: DOCUMENT REPOSITORY                                -->
                <!-- ========================================================= -->
                <section id="view-documents" class="view-section hidden space-y-5">
                    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-card flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h2 class="font-heading font-bold text-lg text-ame-navy"><?php echo $currentUser['role_code'] === 'TEACHER' ? 'Document Repository' : 'Controlled Document Repository'; ?></h2>
                            <p class="text-xs text-slate-500"><?php echo $currentUser['role_code'] === 'TEACHER' ? 'Upload professional documents in Teacher Records. They are visible only to you, your principal, and system administrators; shared school documents remain available below.' : 'Search titles, categories and tags; check expiry dates and verification status. Images are optimized before storage. Document text OCR is not enabled yet.'; ?></p>
                        </div>
                        <button type="button" onclick="toggleDocumentUpload()" class="px-4 py-2 rounded-lg bg-ame-green text-white text-xs font-semibold hover:bg-ame-greenHover transition">
                            <i class="fa-solid fa-cloud-arrow-up mr-1.5"></i> <?php echo $currentUser['role_code'] === 'TEACHER' ? 'Upload My Document' : 'Upload Document'; ?>
                        </button>
                    </div>

                    <form id="document-upload-form" onsubmit="uploadDocument(event)" class="hidden rounded-xl border border-emerald-200 bg-white p-5 shadow-card">
                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <?php if ($currentUser['is_admin']): ?>
                                <label class="text-xs font-semibold text-slate-700">School<select name="school_id" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="">Select school</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></label>
                            <?php endif; ?>
                            <label class="text-xs font-semibold text-slate-700">Document title<input name="title" maxlength="255" required placeholder="e.g. Child Safeguarding Policy" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                            <label class="text-xs font-semibold text-slate-700">Category
                                <select name="category" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2">
                                    <?php if ($currentUser['role_code'] === 'TEACHER'): ?><option selected>Teacher Records</option><?php endif; ?>
                                    <option>Policy</option><option>Governance</option><option>Foundation</option><option>Infrastructure</option><option>School Report</option><option>School Information</option>
                                    <?php if (in_array($currentUser['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'BURSAR'], true)): ?><option>Financial</option><?php endif; ?>
                                    <?php if ($currentUser['is_admin']): ?><option>Vacancy Declaration</option><option>Teacher Transfer</option><?php endif; ?>
                                </select>
                            </label>
                            <?php if ($currentUser['role_code'] === 'TEACHER'): ?>
                                <p class="self-start rounded-lg border border-sky-200 bg-sky-50 p-3 text-xs text-sky-900 sm:col-span-2 lg:col-span-3">Choose <strong>Teacher Records</strong> for documents private to you and your school leadership.</p>
                            <?php endif; ?>
                            <label class="text-xs font-semibold text-slate-700">Search tags (comma-separated)<input name="tags" maxlength="500" placeholder="school report, term 2, 2026" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                            <label class="text-xs font-semibold text-slate-700">Expiry date (optional)<input name="expires_on" type="date" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                            <label class="text-xs font-semibold text-slate-700 sm:col-span-2 lg:col-span-1">PDF, Word document, or image (max 10 MB)<input id="document-upload-file" name="document" type="file" accept=".pdf,.docx,.jpg,.jpeg,.png,.webp,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document,image/jpeg,image/png,image/webp" required onchange="prepareDocumentFile(event)" class="mt-1 block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"></label>
                        </div>
                        <aside class="mt-3 flex gap-2 rounded-lg border border-sky-200 bg-sky-50 p-3 text-xs text-sky-900">
                            <i class="fa-solid fa-circle-info mt-0.5 shrink-0 text-sky-600" aria-hidden="true"></i>
                            <p><strong>For the clearest records, a scanned soft copy is preferred over a camera capture.</strong> If you need to photograph a document, please make sure it is well lit, in focus, and fully in frame. Thank you for helping us keep school records easy to read.</p>
                        </aside>
                        <p id="document-upload-file-status" class="mt-2 text-[11px] text-slate-500" aria-live="polite">PDFs and Word documents are stored unchanged; images are optimized while preserving their format.</p>
                        <div class="mt-3 flex flex-wrap items-center gap-3">
                            <button type="submit" class="rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Save to Repository</button>
                            <button type="button" onclick="toggleDocumentUpload()" class="rounded-md border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700">Cancel</button>
                            <span id="document-upload-status" class="text-xs text-slate-600" aria-live="polite"></span>
                        </div>
                    </form>

                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4">
                        <label class="min-w-[220px] flex-1 text-xs font-semibold text-slate-700">Search documents<input id="documents-search" type="search" oninput="renderDocumentsRepository()" placeholder="Title, filename, tags, category, school..." class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                        <p id="documents-expiry-summary" class="text-xs font-semibold text-slate-600" aria-live="polite">Expiry status will appear here.</p>
                    </div>
                    <div class="flex flex-wrap gap-2" role="tablist" aria-label="Document categories">
                        <button type="button" role="tab" aria-selected="true" data-document-category="All" onclick="filterDocumentsCategory('All')" class="document-category-tab rounded-lg border border-ame-green bg-ame-green px-3 py-2 text-xs font-semibold text-white">All Documents</button>
                        <button type="button" role="tab" aria-selected="false" data-document-category="School Report" onclick="filterDocumentsCategory('School Report')" class="document-category-tab rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:border-emerald-300">School Reports</button>
                        <button type="button" role="tab" aria-selected="false" data-document-category="School Information" onclick="filterDocumentsCategory('School Information')" class="document-category-tab rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:border-emerald-300">School Information</button>
                        <?php if ($currentUser['is_admin'] || in_array($currentUser['role_code'], ['PRINCIPAL', 'TEACHER'], true)): ?><button type="button" role="tab" aria-selected="false" data-document-category="Teacher Records" onclick="filterDocumentsCategory('Teacher Records')" class="document-category-tab rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:border-emerald-300">Teacher Records</button><?php endif; ?>
                        <button type="button" role="tab" aria-selected="false" data-document-category="Vacancy Declaration" onclick="filterDocumentsCategory('Vacancy Declaration')" class="document-category-tab rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:border-emerald-300">Vacancy Declarations</button>
                        <button type="button" role="tab" aria-selected="false" data-document-category="Teacher Transfer" onclick="filterDocumentsCategory('Teacher Transfer')" class="document-category-tab rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:border-emerald-300">Teacher Transfers</button>
                    </div>
                    <div id="documents-grid" class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <!-- Populated via JS to enforce RBAC hiding of financial documents -->
                    </div>
                </section>

                <!-- ========================================================= -->
                <!-- TAB 10: AUDIT & ACTIVITY LOGS                             -->
                <!-- ========================================================= -->
                <section id="view-audit" class="view-section hidden space-y-5">
                    <div class="bg-white rounded-xl border border-slate-200 shadow-card overflow-hidden">
                        <div class="px-5 py-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <h2 class="font-heading font-bold text-base text-ame-navy">Immutable System Audit & Accountability Trail</h2>
                                <p class="text-xs text-slate-500">Tracks all role switches, financial receipts, and institutional modifications (Section 7.10).</p>
                            </div>
                            <span class="text-[11px] font-mono px-2.5 py-1 rounded bg-slate-100 text-slate-600">Append-Only Storage</span>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-xs">
                                <thead>
                                    <tr class="bg-slate-50 text-slate-600 border-b border-slate-200 text-[11px] uppercase tracking-wider">
                                        <th class="py-3 px-4 font-semibold">Timestamp (SAST)</th>
                                        <th class="py-3 px-4 font-semibold">Actor & Role</th>
                                        <th class="py-3 px-4 font-semibold">Institution Scope</th>
                                        <th class="py-3 px-4 font-semibold">Module</th>
                                        <th class="py-3 px-4 font-semibold">Outcome</th>
                                        <th class="py-3 px-4 font-semibold">Event Details</th>
                                    </tr>
                                </thead>
                                <tbody id="audit-table-body" class="divide-y divide-slate-100">
                                    <!-- Populated via JS -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>
                </section>

                <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                    <section id="view-users" class="view-section hidden space-y-5">
                        <div class="bg-white rounded-xl border border-slate-200 p-5 shadow-card">
                            <h2 class="font-heading text-lg font-bold text-ame-navy">Manage school users</h2>
                            <p id="users-scope-description" class="mt-1 text-xs text-slate-600">Create accounts and reset temporary passwords within your authorized scope.</p>
                        </div>
                        <div class="grid gap-5 xl:grid-cols-[minmax(0,1.4fr)_minmax(18rem,.8fr)]">
                            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-card">
                                <div class="border-b border-slate-100 px-5 py-4"><h3 class="font-heading text-sm font-bold text-ame-navy">System accounts in your scope</h3><p class="mt-1 text-xs text-slate-500">Academic teachers and school-office users only.</p></div>
                                <div class="overflow-x-auto">
                                    <table class="w-full text-left text-xs">
                                        <thead class="bg-slate-50 text-[11px] uppercase text-slate-500"><tr><th class="px-4 py-3">User</th><th class="px-4 py-3">Account type</th><th class="px-4 py-3">Position</th><th class="px-4 py-3">School</th><th class="px-4 py-3">Status</th><th class="px-4 py-3 text-right">Action</th></tr></thead>
                                        <tbody id="managed-users-body" class="divide-y divide-slate-100"><tr><td colspan="6" class="px-4 py-4 text-slate-500">Loading accounts…</td></tr></tbody>
                                    </table>
                                </div>
                                <div class="border-t border-slate-100 px-5 py-4"><h3 class="font-heading text-sm font-bold text-ame-navy">Staff register under this scope</h3><p class="mt-1 text-xs text-slate-500">Teachers are academic staff. Secretaries and bursars are non-academic staff; other non-academic personnel can be listed as record-only.</p></div>
                                <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-[11px] uppercase text-slate-500"><tr><th class="px-4 py-3">Staff</th><th class="px-4 py-3">Type</th><th class="px-4 py-3">Job / Subject</th><th class="px-4 py-3">School</th><th class="px-4 py-3">System access</th></tr></thead><tbody id="managed-staff-records-body" class="divide-y divide-slate-100"><tr><td colspan="5" class="px-4 py-4 text-slate-500">Loading staff records…</td></tr></tbody></table></div>
                            </div>
                            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                                <h3 id="user-create-heading" class="font-heading text-sm font-bold text-ame-navy">Create account</h3>
                                <p id="user-create-description" class="mt-1 text-xs text-slate-500">A temporary password will be generated. The user must change it at first sign-in.</p>
                                <form id="managed-user-form" onsubmit="createManagedUser(event)" class="mt-4 space-y-3">
                                    <label class="block text-xs font-semibold text-slate-700">First name<input required name="first_name" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm"></label>
                                    <label class="block text-xs font-semibold text-slate-700">Last name<input required name="last_name" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm"></label>
                                    <label class="block text-xs font-semibold text-slate-700">Email<input required type="email" name="email" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm"></label>
                                    <label class="block text-xs font-semibold text-slate-700">Primary phone<input type="tel" id="managed-user-phone" name="phone" maxlength="40" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm"><span id="managed-user-primary-phone-note" class="hidden mt-1 block text-[11px] font-normal text-slate-500">Required for principal accounts.</span></label>
                                    <div id="managed-user-secondary-phone-wrap" class="hidden">
                                        <label class="block text-xs font-semibold text-slate-700">Second phone (optional)<input type="tel" id="managed-user-phone-secondary" name="phone_secondary" maxlength="40" disabled class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm"></label>
                                    </div>
                                    <div id="teacher-contract-fields" class="hidden space-y-3 rounded-md border border-slate-200 bg-slate-50 p-3">
                                        <label class="block text-xs font-semibold text-slate-700">Staff number<input name="staff_number" id="teacher-staff-number" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm"></label>
                                        <label class="block text-xs font-semibold text-slate-700">Primary subject<input name="subject" id="teacher-subject" maxlength="120" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm"></label>
                                        <label class="block text-xs font-semibold text-slate-700">Other subjects <span class="font-normal text-slate-500">(comma separated)</span><input name="additional_subjects" maxlength="500" placeholder="Mathematics, Science, English" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm"></label>
                                        <label class="block text-xs font-semibold text-slate-700">Qualification<input name="qualification" id="teacher-create-qualification" maxlength="200" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2" placeholder="e.g. B.Ed. / Diploma"></label>
                                        <label class="block text-xs font-semibold text-slate-700">Job title<input name="job_title" value="Teacher" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm"></label>
                                        <label class="block text-xs font-semibold text-slate-700">Contract type<select name="contract_type" id="teacher-contract-type" onchange="toggleTeacherContractFields()" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm"><option value="">Select type</option><option value="temporary">Temporary</option><option value="permanent">Permanent</option></select></label>
                                        <label class="block text-xs font-semibold text-slate-700">Start date<input name="contract_start_date" type="date" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm"></label>
                                        <label id="teacher-duration-wrap" class="hidden text-xs font-semibold text-slate-700">Duration in months<input name="contract_duration_months" type="number" min="1" max="600" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm"></label>
                                        <label id="teacher-retirement-wrap" class="hidden text-xs font-semibold text-slate-700">Retirement date<input name="retirement_date" type="date" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm"></label>
                                        <label class="block text-xs font-semibold text-slate-700">Employment history<textarea name="employment_history" maxlength="4000" rows="2" placeholder="Previous school, role, and dates (optional)" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm"></textarea></label>
                                    </div>
                                    <?php if ($currentUser['is_admin']): ?>
                                        <label class="block text-xs font-semibold text-slate-700">School<select required name="school_id" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm"><option value="">Select school</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></label>
                                    <?php endif; ?>
                                    <label class="block text-xs font-semibold text-slate-700">Position<select required name="role_code" id="managed-user-role" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm"></select></label>
                                    <button class="w-full rounded-md bg-ame-green px-4 py-2.5 text-sm font-bold text-white hover:bg-emerald-800"><i class="fa-solid fa-user-plus mr-1.5"></i>Create with temporary password</button>
                                </form>
                                <div id="managed-user-result" class="mt-4 hidden rounded-md border border-emerald-200 bg-emerald-50 p-3 text-xs text-emerald-900" aria-live="polite"></div>
                            </div>
                        </div>
                    </section>
                <?php endif; ?>

                <?php if ($currentUser['role_code'] === 'TEACHER'): ?>
                    <section id="view-my-class" class="view-section hidden space-y-5">
                        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card flex flex-wrap items-center justify-between gap-4">
                            <div>
                                <h2 class="font-heading text-lg font-bold text-ame-navy">My class enrolment</h2>
                                <p class="mt-1 text-xs text-slate-600">Submit assessments and learner marks for the selected term and academic year.</p>
                            </div>
                            <div class="flex flex-wrap items-end gap-2">
                                <label class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm">
                                    <span class="block text-[10px] font-bold uppercase tracking-wider text-emerald-700">Teaching subject</span>
                                    <select id="active-teacher-subject" onchange="changeActiveTeacherSubject(this.value)" class="mt-1 min-w-44 rounded-md border border-emerald-300 bg-white px-2 py-1 text-sm font-bold text-ame-navy">
                                        <?php foreach ($teacherSubjectOptions as $subjectOption): ?><option value="<?php echo htmlspecialchars($subjectOption, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $subjectOption === $teacherCoreSubject ? ' selected' : ''; ?>><?php echo htmlspecialchars($subjectOption, ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?>
                                        <?php if (!$teacherSubjectOptions): ?><option value="" selected disabled>Subject not set</option><?php endif; ?>
                                    </select>
                                </label>
                                <button type="button" onclick="openTeacherSubjects()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Manage subjects</button>
                            </div>
                        </div>
                        <div id="teacher-subject-manager" class="hidden rounded-xl border border-slate-200 bg-slate-50 p-4">
                            <div class="flex flex-wrap items-end gap-3">
                                <label class="flex-1 min-w-64 text-xs font-semibold text-slate-700">Other subjects <span class="font-normal text-slate-500">(comma separated)</span><input id="teacher-additional-subjects" maxlength="500" placeholder="Mathematics, Science, English" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm"></label>
                                <button type="button" onclick="saveTeacherSubjects()" class="rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Save subjects</button>
                            </div>
                            <p id="teacher-subject-status" class="mt-2 text-xs text-slate-600" aria-live="polite"></p>
                        </div>
                        <form id="class-report-form" onsubmit="submitClassReport(event)" class="grid gap-3 rounded-xl border border-emerald-200 bg-white p-5 sm:grid-cols-2 lg:grid-cols-5">
                            <label class="text-xs font-semibold text-slate-700">Academic year<input name="year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" required onchange="handleTeacherClassChange()" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                            <label class="text-xs font-semibold text-slate-700">Term<select name="term" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="1">Term 1</option><option value="2">Term 2</option><option value="3">Term 3</option></select></label>
                            <label class="text-xs font-semibold text-slate-700">Class / form<input name="class_name" maxlength="80" placeholder="Grade 4A" required onchange="handleTeacherClassChange()" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                            <label class="text-xs font-semibold text-slate-700">Assessment type<select name="assessment_type" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="test">Test</option><option value="exam">Exam</option></select></label>
                            <label class="text-xs font-semibold text-slate-700">Assessment number<input name="assessment_number" type="number" min="1" max="20" value="1" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                            <div class="lg:col-span-5">
                                <div class="flex items-center justify-between gap-3">
                                    <span class="text-xs font-semibold text-slate-700">Student register</span>
                                    <button type="button" onclick="addStudentMarkRow()" class="rounded border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-800">Add new student</button>
                                </div>
                                <label for="student-roster-search" class="mt-3 block max-w-xl text-xs font-semibold text-slate-700">Find a student in this class
                                    <input id="student-roster-search" type="search" autocomplete="off" placeholder="Type a student name..." oninput="renderSavedClassRoster()" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-normal focus:outline-none focus:ring-2 focus:ring-emerald-500">
                                </label>
                                <div id="saved-class-roster" class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-4" aria-live="polite"></div>
                                <div id="selected-student-history" class="mt-3 hidden" aria-live="polite"></div>
                                <div id="student-mark-rows" class="mt-2 space-y-2"></div>
                                <input type="hidden" name="student_count" id="teacher-student-count" value="0">
                            </div>
                            <button class="self-end rounded-md bg-ame-green px-4 py-2.5 text-sm font-bold text-white">Save class record</button>
                            <p id="class-report-status" class="text-xs text-slate-600 sm:col-span-2 lg:col-span-5" aria-live="polite"></p>
                        </form>
                        <div id="class-assessment-summary" class="grid gap-3 sm:grid-cols-3"></div>
                        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-card">
                            <div class="border-b border-slate-100 px-5 py-4"><h3 class="font-heading text-sm font-bold text-ame-navy">My submitted marks</h3><p class="mt-1 text-xs text-slate-500">Each student appears once. Select a student to expand their assessment and attendance history.</p></div>
                            <div class="overflow-x-auto"><table class="w-full text-left border-collapse text-xs"><thead class="bg-slate-50 text-[11px] uppercase text-slate-500"><tr><th class="px-4 py-3">Year</th><th class="px-4 py-3">Terms</th><th class="px-4 py-3">Class</th><th class="px-4 py-3">Subject</th><th class="px-4 py-3">Assessments</th><th class="px-4 py-3">Student / history</th><th class="px-4 py-3 text-right">Latest mark</th><th class="px-4 py-3 text-right">Average</th></tr></thead><tbody id="class-reports-body" class="divide-y divide-slate-100"><tr><td colspan="8" class="px-4 py-4 text-slate-500">Loading reports…</td></tr></tbody></table></div>
                        </div>
                    </section>

                    <section id="view-class-list" class="view-section hidden space-y-5">
                        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card flex flex-wrap items-center justify-between gap-4">
                            <div>
                                <h2 class="font-heading text-lg font-bold text-ame-navy">Class list</h2>
                                <p class="mt-1 text-xs text-slate-600">All saved students in your classes for the selected term and year.</p>
                                <p id="class-list-sync-notice" class="mt-2 hidden text-xs text-amber-800" aria-live="polite"></p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <select id="class-list-subject" onchange="changeActiveTeacherSubject(this.value); loadTeacherClassList(); loadAttendanceClasses()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs">
                                    <?php foreach ($teacherSubjectOptions as $subjectOption): ?><option value="<?php echo htmlspecialchars($subjectOption, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $subjectOption === $teacherCoreSubject ? ' selected' : ''; ?>><?php echo htmlspecialchars($subjectOption, ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?>
                                    <?php if (!$teacherSubjectOptions): ?><option value="" selected disabled>Subject not set</option><?php endif; ?>
                                </select>
                                <input id="class-list-year" type="number" min="2000" max="2100" value="2026" onchange="loadTeacherClassList()" class="rounded-md border border-slate-300 px-3 py-2 text-xs">
                                <select id="class-list-term" onchange="loadTeacherClassList()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="1">Term 1</option><option value="2">Term 2</option><option value="3">Term 3</option></select>
                                <select id="class-list-filter" onchange="loadTeacherClassList()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="ALL">All classes</option></select>
                                <button type="button" onclick="openClassListImport()" class="rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-800"><i class="fa-solid fa-file-arrow-up mr-1"></i> Import class list</button>
                                <button type="button" onclick="loadTeacherClassList()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Refresh</button>
                            </div>
                        </div>
                        <div id="class-list-import-panel" class="hidden rounded-xl border border-sky-200 bg-sky-50/40 p-5">
                            <div class="flex flex-wrap items-end justify-between gap-3">
                                <div>
                                    <h3 class="font-heading text-sm font-bold text-ame-navy">Upload class list</h3>
                                    <p class="mt-1 text-xs text-slate-600">CSV/XLS/XLSX or PDF. Recommended columns: Student Number | Student Name | Class. Name-only rows sync only when they match one active learner exactly.</p>
                                </div>
                                <input id="class-list-file" type="file" accept=".csv,.txt,.pdf,.xls,.xlsx" onchange="previewClassListFile(event)" class="max-w-full text-xs">
                            </div>
                            <p id="class-list-import-status" class="mt-3 text-xs text-slate-600" aria-live="polite"></p>
                            <div class="mt-3 overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-white text-[11px] uppercase text-slate-500"><tr><th class="p-2">Student number</th><th class="p-2">Student name</th><th class="p-2">Class</th></tr></thead><tbody id="class-list-import-preview" class="divide-y divide-slate-200"></tbody></table></div>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <button type="button" onclick="confirmClassListImport()" class="rounded-md bg-ame-green px-3 py-2 text-xs font-bold text-white">Confirm import</button>
                                <button type="button" onclick="cancelClassListImport()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold">Cancel</button>
                            </div>
                        </div>
                        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                            <h3 class="font-heading text-sm font-bold text-ame-navy">Open a learner support case</h3>
                            <p class="mt-1 text-xs text-slate-500">Record the concern and any support already tried. Avoid writing confidential counseling details here.</p>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <label class="text-xs font-semibold text-slate-700">Student<select id="support-student" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"></select></label>
                                <label class="text-xs font-semibold text-slate-700">Concern type<select id="support-note-type" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="academic">Academic</option><option value="behaviour">Behaviour</option><option value="welfare">Welfare</option><option value="attendance">Attendance</option><option value="other">Other</option></select></label>
                                <label class="text-xs font-semibold text-slate-700">Support action<select id="support-intervention-type" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="remedial_lesson">Remedial lesson</option><option value="parent_meeting">Parent / guardian meeting</option><option value="counseling_referral">Counseling referral</option><option value="bursary_referral">Bursary referral</option><option value="attendance_plan">Attendance plan</option><option value="other">Other support</option></select></label>
                                <label class="text-xs font-semibold text-slate-700">Case owner<select id="support-assignee" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="<?php echo (int) ($teacherProfile['id'] ?? 0); ?>">Me</option></select></label>
                                <label class="text-xs font-semibold text-slate-700 sm:col-span-2">Concern / context<textarea id="support-note-text" maxlength="1000" rows="2" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                                <label class="text-xs font-semibold text-slate-700 sm:col-span-2">Support tried or planned<textarea id="support-action-taken" maxlength="1000" rows="2" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                                <label class="text-xs font-semibold text-slate-700">Follow-up date<input id="support-follow-up" type="date" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                            </div>
                            <button type="button" onclick="saveLearnerSupportNote()" class="mt-3 rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Open support case</button>
                            <span id="support-note-status" class="ml-3 text-xs text-slate-600"></span>
                        </div>
                        <div class="grid gap-3 sm:grid-cols-3">
                            <div class="rounded-lg border border-slate-200 bg-white p-4"><span class="text-[11px] font-semibold text-slate-500">Saved students</span><div id="class-list-count" class="mt-1 text-xl font-bold text-ame-navy">0</div></div>
                            <div class="rounded-lg border border-slate-200 bg-white p-4"><span class="text-[11px] font-semibold text-slate-500">Teaching subject</span><div class="mt-1 text-sm font-bold text-ame-navy"><?php echo htmlspecialchars($teacherProfile['subject'] ?? 'Subject not set', ENT_QUOTES, 'UTF-8'); ?></div></div>
                            <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-4"><span class="text-[11px] font-semibold text-emerald-700">Marks entered</span><div id="class-list-marks-count" class="mt-1 text-xl font-bold text-ame-green">0</div></div>
                        </div>
                        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-card">
                            <div class="border-b border-slate-100 px-5 py-4"><h3 class="font-heading text-sm font-bold text-ame-navy">Registered students</h3><p class="mt-1 text-xs text-slate-500">Select a student to expand their assessment and attendance history.</p></div>
                            <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-[11px] uppercase text-slate-500"><tr><th class="px-4 py-3">Student</th><th class="px-4 py-3">Class</th><th class="px-4 py-3">Subject</th><th class="px-4 py-3">Latest mark</th><th class="px-4 py-3 text-right">Action</th></tr></thead><tbody id="class-list-body" class="divide-y divide-slate-100"><tr><td colspan="5" class="px-4 py-4 text-slate-500">Loading class list…</td></tr></tbody></table></div>
                        </div>
                    </section>
                    <section id="view-attendance" class="view-section hidden space-y-5">
                        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                            <h2 class="font-heading text-lg font-bold text-ame-navy">Attendance</h2>
                            <p class="mt-1 text-xs text-slate-600">Record and review attendance for one of your classes.</p>
                            <div class="mt-4 flex flex-wrap items-end gap-3">
                                <label class="text-xs font-semibold text-slate-700">Teaching subject<select id="attendance-subject" onchange="changeActiveTeacherSubject(this.value); loadAttendanceClasses()" class="mt-1 block min-w-40 rounded-md border border-slate-300 bg-white px-3 py-2">
                                    <?php foreach ($teacherSubjectOptions as $subjectOption): ?><option value="<?php echo htmlspecialchars($subjectOption, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $subjectOption === $teacherCoreSubject ? ' selected' : ''; ?>><?php echo htmlspecialchars($subjectOption, ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?>
                                    <?php if (!$teacherSubjectOptions): ?><option value="" selected disabled>Subject not set</option><?php endif; ?>
                                </select></label>
                                <label class="text-xs font-semibold text-slate-700">Academic year<input id="attendance-year" type="number" min="2000" max="2100" value="2026" onchange="loadAttendanceClasses()" class="mt-1 block w-28 rounded-md border border-slate-300 px-3 py-2"></label>
                                <label class="text-xs font-semibold text-slate-700">Term<select id="attendance-term" onchange="loadAttendanceClasses()" class="mt-1 block rounded-md border border-slate-300 bg-white px-3 py-2"><option value="1">Term 1</option><option value="2">Term 2</option><option value="3">Term 3</option></select></label>
                                <label class="text-xs font-semibold text-slate-700">Class<select id="attendance-class-filter" onchange="loadClassAttendance()" class="mt-1 block min-w-40 rounded-md border border-slate-300 bg-white px-3 py-2"><option value="">Select class</option></select></label>
                            </div>
                        </div>
                        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                            <div class="flex flex-wrap items-end gap-3">
                                <label class="text-xs font-semibold text-slate-700">Attendance date<input id="class-attendance-date" type="date" value="<?php echo date('Y-m-d'); ?>" onchange="loadClassAttendance()" class="mt-1 block rounded-md border border-slate-300 px-3 py-2"></label>
                                <button type="button" onclick="saveClassAttendance()" class="rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Save attendance</button>
                                <span id="class-attendance-status" class="text-xs text-slate-600" aria-live="polite"></span>
                            </div>
                            <p class="mt-2 text-[11px] text-slate-500">Notes are optional. Leave them blank when students are present and no extra context is needed.</p>
                            <?php if ($currentUser['role_code'] === 'TEACHER'): ?>
                            <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50/70 p-3">
                                <div class="mb-2 flex flex-wrap items-end gap-2 pl-5">
                                    <label class="text-[11px] font-semibold text-amber-950">Browser/device label
                                        <input id="offline-attendance-device-label" maxlength="120" placeholder="School asset tag or device name" required class="mt-1 block rounded-md border border-amber-300 bg-white px-2 py-1 text-xs">
                                    </label>
                                    <button id="offline-attendance-device-request" type="button" onclick="requestOfflineAttendanceDeviceApproval()" class="rounded border border-amber-400 bg-white px-2.5 py-1.5 text-[10px] font-bold text-amber-950">Request device approval</button>
                                    <button id="offline-attendance-device-refresh" type="button" onclick="refreshOfflineAttendanceDeviceStatus()" class="rounded border border-amber-400 bg-white px-2.5 py-1.5 text-[10px] font-bold text-amber-950">Check approval</button>
                                    <span id="offline-attendance-device-status" class="text-[11px] text-amber-900" aria-live="polite">Checking device approval…</span>
                                </div>
                                <label class="flex items-start gap-2 text-xs font-semibold text-amber-950">
                                    <input id="offline-attendance-enabled" type="checkbox" disabled onchange="toggleOfflineAttendance()" class="mt-0.5">
                                    <span>Enable offline attendance on this approved school device</span>
                                </label>
                                <p class="mt-1 pl-5 text-[11px] text-amber-900">A principal or AME administrator must approve this browser before offline capture is enabled. Pending entries are encrypted in this browser, scoped to your account and school, removed after sync, and expire after seven days. A different account signing in clears local attendance data.</p>
                                <div class="mt-2 flex flex-wrap items-center gap-3 pl-5">
                                    <button id="offline-attendance-sync" type="button" onclick="syncQueuedAttendance()" class="hidden rounded border border-amber-400 bg-white px-2.5 py-1.5 text-[10px] font-bold text-amber-950">Sync pending entries</button>
                                    <button id="offline-attendance-clear-conflicts" type="button" onclick="clearOfflineAttendanceConflicts()" class="hidden rounded border border-rose-300 bg-white px-2.5 py-1.5 text-[10px] font-bold text-rose-800">Clear reviewed conflicts</button>
                                    <span id="offline-attendance-status" class="text-[11px] text-amber-900" aria-live="polite">Offline capture is disabled on this device.</span>
                                </div>
                            </div>
                            <?php endif; ?>
                            <div class="mt-3 overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-[11px] uppercase text-slate-500"><tr><th class="px-3 py-2">Student</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Note (optional)</th></tr></thead><tbody id="class-attendance-body" class="divide-y divide-slate-100"><tr><td colspan="3" class="px-3 py-3 text-slate-500">Select a class and attendance date.</td></tr></tbody></table></div>
                        </div>
                        <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                                <div class="flex flex-wrap items-center justify-between gap-3">
                                    <div>
                                        <h3 class="font-heading text-sm font-bold text-ame-navy">Offline attendance device approvals</h3>
                                        <p class="mt-1 text-xs text-slate-600">Approve or revoke browser enrollments. This is an application allowlist, not external MDM attestation.</p>
                                    </div>
                                    <button type="button" onclick="loadManagedAttendanceDevices()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Refresh devices</button>
                                </div>
                                <div class="mt-3 overflow-x-auto">
                                    <table class="w-full min-w-[700px] text-left text-xs">
                                        <thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-500"><tr><?php if ($currentUser['is_admin']): ?><th class="px-3 py-2">School</th><?php endif; ?><th class="px-3 py-2">Device label</th><th class="px-3 py-2">Requested by</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Last sync</th><th class="px-3 py-2">Action</th></tr></thead>
                                        <tbody id="managed-attendance-devices-body" class="divide-y divide-slate-100"><tr><td colspan="<?php echo $currentUser['is_admin'] ? '6' : '5'; ?>" class="px-3 py-4 text-slate-500">Loading device enrollments…</td></tr></tbody>
                                    </table>
                                </div>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <?php if (in_array($currentUser['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'TEACHER'], true)): ?>
                    <section id="view-discipline" class="view-section hidden space-y-5">
                        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                            <h2 class="font-heading text-lg font-bold text-ame-navy">Disciplinary cases</h2>
                            <p class="mt-1 text-xs text-slate-600">Teacher reports are added to the principal’s case register and the linked parent/guardian portal for the family to see when they sign in. Write a factual, respectful account and avoid confidential counseling or medical details.</p>
                        </div>
                        <?php if ($currentUser['role_code'] === 'TEACHER'): ?>
                            <form id="disciplinary-case-form" onsubmit="submitDisciplinaryCase(event)" class="rounded-xl border border-rose-200 bg-white p-5 shadow-card">
                                <h3 class="font-heading text-sm font-bold text-ame-navy">Report a case</h3>
                                <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                    <label class="text-xs font-semibold text-slate-700">Academic year<input id="disciplinary-report-year" name="year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" required onchange="loadDisciplinaryCases()" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                    <label class="text-xs font-semibold text-slate-700">Term<select id="disciplinary-report-term" name="term" required onchange="loadDisciplinaryCases()" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="1"<?php echo min(3, (int) ceil((int) date('n') / 4)) === 1 ? ' selected' : ''; ?>>Term 1</option><option value="2"<?php echo min(3, (int) ceil((int) date('n') / 4)) === 2 ? ' selected' : ''; ?>>Term 2</option><option value="3"<?php echo min(3, (int) ceil((int) date('n') / 4)) === 3 ? ' selected' : ''; ?>>Term 3</option></select></label>
                                    <label class="text-xs font-semibold text-slate-700">Incident date<input name="incident_date" type="date" max="<?php echo date('Y-m-d'); ?>" value="<?php echo date('Y-m-d'); ?>" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                    <label class="text-xs font-semibold text-slate-700">Incident type<select name="incident_type" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="">Select type</option><option value="bullying">Bullying</option><option value="fighting">Fighting</option><option value="disruption">Class disruption</option><option value="property_damage">Property damage</option><option value="substance_use">Substance-related concern</option><option value="attendance">Attendance</option><option value="other">Other</option></select></label>
                                    <label class="text-xs font-semibold text-slate-700 sm:col-span-2">Student<select id="disciplinary-student" name="student_id" required onchange="updateDisciplinaryClasses()" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="">Loading your class learners…</option></select></label>
                                    <label class="text-xs font-semibold text-slate-700 sm:col-span-2">Class<select id="disciplinary-class" name="class_name" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="">Select a student first</option></select></label>
                                    <label class="text-xs font-semibold text-slate-700 sm:col-span-2 lg:col-span-4">What happened?<textarea name="description" maxlength="2000" rows="3" required placeholder="Describe the incident factually." class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                                    <label class="text-xs font-semibold text-slate-700 sm:col-span-2 lg:col-span-4">Immediate action taken <span class="font-normal text-slate-500">(optional)</span><textarea name="action_taken" maxlength="1000" rows="2" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></textarea></label>
                                </div>
                                <div class="mt-3 flex flex-wrap items-center gap-3"><button id="disciplinary-submit-button" class="rounded-md bg-rose-700 px-4 py-2 text-xs font-bold text-white">Send report</button><span id="disciplinary-report-status" class="text-xs text-slate-600" aria-live="polite"></span></div>
                            </form>
                        <?php endif; ?>
                        <div class="rounded-xl border border-slate-200 bg-white shadow-card">
                            <div class="flex flex-wrap items-end justify-between gap-3 border-b border-slate-100 px-5 py-4">
                                <div><h3 class="font-heading text-sm font-bold text-ame-navy"><?php echo $currentUser['role_code'] === 'TEACHER' ? 'My submitted reports' : 'School disciplinary register'; ?></h3><p class="mt-1 text-xs text-slate-500">Each case is saved against its learner, class, academic year, and term.</p></div>
                                <div class="flex flex-wrap items-end gap-2">
                                    <?php if ($currentUser['is_admin']): ?>
                                        <label class="text-xs font-semibold text-slate-700">School<select id="disciplinary-school-filter" onchange="loadDisciplinaryCases()" class="mt-1 block rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="ALL">All schools</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo htmlspecialchars($managedSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></label>
                                    <?php endif; ?>
                                    <?php if ($currentUser['role_code'] !== 'TEACHER'): ?>
                                        <label class="text-xs font-semibold text-slate-700">Year<input id="disciplinary-filter-year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" onchange="loadDisciplinaryCases()" class="mt-1 block w-24 rounded-md border border-slate-300 px-3 py-2 text-xs"></label>
                                        <label class="text-xs font-semibold text-slate-700">Term<select id="disciplinary-filter-term" onchange="loadDisciplinaryCases()" class="mt-1 block rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="0">All terms</option><option value="1">Term 1</option><option value="2">Term 2</option><option value="3">Term 3</option></select></label>
                                    <?php endif; ?>
                                    <button type="button" onclick="loadDisciplinaryCases()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Refresh</button>
                                </div>
                            </div>
                            <div id="disciplinary-summary" class="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4"></div>
                            <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-[10px] uppercase text-slate-500"><tr><th class="px-4 py-3">Incident date</th><th class="px-4 py-3">Student / school</th><th class="px-4 py-3">Type</th><th class="px-4 py-3">Class / teacher</th><th class="px-4 py-3">Report and action</th><th class="px-4 py-3">Status</th><th class="px-4 py-3">Review</th></tr></thead><tbody id="disciplinary-cases-body" class="divide-y divide-slate-100"><tr><td colspan="7" class="px-4 py-4 text-slate-500">Loading disciplinary cases…</td></tr></tbody></table></div>
                            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 px-5 py-3"><p id="disciplinary-page-status" class="text-xs text-slate-500" aria-live="polite"></p><div class="flex gap-2"><button id="disciplinary-previous" type="button" onclick="changeDisciplinaryCasesPage(-1)" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Previous</button><button id="disciplinary-next" type="button" onclick="changeDisciplinaryCasesPage(1)" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Next</button></div></div>
                        </div>
                    </section>

                    <section id="view-timetable" class="view-section hidden space-y-5">
                        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
                            <div class="flex flex-wrap items-end justify-between gap-3">
                                <div><h2 class="font-heading text-lg font-bold text-ame-navy"><?php echo $currentUser['role_code'] === 'TEACHER' ? 'My weekly timetable' : 'Teacher timetables'; ?></h2><p class="mt-1 text-xs text-slate-600">A weekly schedule for the selected school year and term, Monday to Saturday.<?php echo $currentUser['role_code'] === 'PRINCIPAL' ? ' This view is read-only; contact a system administrator to request changes.' : ''; ?></p></div>
                                <div class="flex flex-wrap items-end gap-2">
                                    <?php if ($currentUser['is_admin']): ?>
                                        <label class="text-xs font-semibold text-slate-700">School<select id="timetable-school" onchange="loadTeacherTimetable()" class="mt-1 block min-w-48 rounded-md border border-slate-300 bg-white px-3 py-2"><option value="">Choose school</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></label>
                                    <?php endif; ?>
                                    <label class="text-xs font-semibold text-slate-700">Year<input id="timetable-year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" onchange="loadTeacherTimetable()" class="mt-1 block w-24 rounded-md border border-slate-300 px-3 py-2"></label>
                                    <label class="text-xs font-semibold text-slate-700">Term<select id="timetable-term" onchange="loadTeacherTimetable()" class="mt-1 block rounded-md border border-slate-300 bg-white px-3 py-2"><option value="1"<?php echo min(3, (int) ceil((int) date('n') / 4)) === 1 ? ' selected' : ''; ?>>Term 1</option><option value="2"<?php echo min(3, (int) ceil((int) date('n') / 4)) === 2 ? ' selected' : ''; ?>>Term 2</option><option value="3"<?php echo min(3, (int) ceil((int) date('n') / 4)) === 3 ? ' selected' : ''; ?>>Term 3</option></select></label>
                                </div>
                            </div>
                            <p id="timetable-status" class="mt-3 text-xs text-slate-500" aria-live="polite">Choose a year and term to load the timetable.</p>
                        </div>
                        <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'TEACHER'): ?>
                            <form id="timetable-entry-form" onsubmit="saveTimetableEntry(event)" class="rounded-xl border border-sky-200 bg-white p-5 shadow-card">
                                <h3 id="timetable-form-title" class="font-heading text-sm font-bold text-ame-navy">Add weekly period</h3>
                                <input id="timetable-entry-id" name="entry_id" type="hidden" value="0">
                                <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                    <?php if ($currentUser['is_admin']): ?><label class="text-xs font-semibold text-slate-700">Teacher<select id="timetable-teacher" name="staff_member_id" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="">Choose school first</option></select></label><?php endif; ?>
                                    <label class="text-xs font-semibold text-slate-700">Day<select name="day_of_week" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="1">Monday</option><option value="2">Tuesday</option><option value="3">Wednesday</option><option value="4">Thursday</option><option value="5">Friday</option><option value="6">Saturday</option></select></label>
                                    <label class="text-xs font-semibold text-slate-700">Start time<input name="starts_at" type="time" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                    <label class="text-xs font-semibold text-slate-700">End time<input name="ends_at" type="time" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                    <label class="text-xs font-semibold text-slate-700">Subject<input name="subject" maxlength="120" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                    <label class="text-xs font-semibold text-slate-700">Class / form<input name="class_name" maxlength="80" required class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                    <label class="text-xs font-semibold text-slate-700">Room <span class="font-normal text-slate-500">(optional)</span><input name="room" maxlength="80" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                                </div>
                                <div class="mt-3 flex flex-wrap items-center gap-3"><button id="timetable-save-button" class="rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Save period</button><button id="timetable-cancel-edit" type="button" onclick="resetTimetableForm()" class="hidden rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Cancel edit</button><span id="timetable-form-status" class="text-xs text-slate-600" aria-live="polite"></span></div>
                            </form>
                        <?php endif; ?>
                        <?php if ($currentUser['role_code'] === 'TEACHER'): ?>
                            <div class="grid gap-4 lg:grid-cols-2">
                                <form id="timetable-csv-form" onsubmit="importTeacherTimetableCsv(event)" class="rounded-xl border border-emerald-200 bg-white p-5 shadow-card">
                                    <h3 class="font-heading text-sm font-bold text-ame-navy">Import timetable from CSV</h3>
                                    <p class="mt-1 text-xs leading-5 text-slate-600">Download the template and add one period per row. Use Monday–Saturday and 24-hour times such as 08:00; leave room blank if there is none. Import replaces your timetable for the selected year and term only.</p>
                                    <a href="<?php echo htmlspecialchars(ame_app_url('templates/teacher-timetable-template.csv'), ENT_QUOTES, 'UTF-8'); ?>" download class="mt-3 inline-flex items-center gap-2 text-xs font-semibold text-ame-green hover:underline"><i class="fa-solid fa-download" aria-hidden="true"></i> Download CSV template</a>
                                    <label class="mt-3 block text-xs font-semibold text-slate-700">Timetable CSV (max 1 MB, 100 periods)<input name="timetable_csv" type="file" accept=".csv,text/csv" required class="mt-1 block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"></label>
                                    <div class="mt-3 flex flex-wrap items-center gap-3"><button id="timetable-csv-button" type="submit" class="rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Replace selected term</button><span id="timetable-csv-status" class="text-xs text-slate-600" aria-live="polite"></span></div>
                                </form>
                                <form id="timetable-pdf-form" onsubmit="uploadTeacherTimetablePdf(event)" class="rounded-xl border border-amber-200 bg-white p-5 shadow-card">
                                    <h3 class="font-heading text-sm font-bold text-ame-navy">Submit timetable PDF for review</h3>
                                    <p class="mt-1 text-xs leading-5 text-slate-600">PDFs are stored in your private Teacher Records for your principal or system administrator to review. They are not automatically read into the timetable.</p>
                                    <label class="mt-3 block text-xs font-semibold text-slate-700">Timetable PDF (max 10 MB)<input name="document" type="file" accept=".pdf,application/pdf" required class="mt-1 block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"></label>
                                    <div class="mt-3 flex flex-wrap items-center gap-3"><button id="timetable-pdf-button" type="submit" class="rounded-md border border-slate-300 bg-white px-4 py-2 text-xs font-bold text-slate-700">Upload PDF for review</button><span id="timetable-pdf-status" class="text-xs text-slate-600" aria-live="polite"></span></div>
                                </form>
                            </div>
                        <?php endif; ?>
                        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-card">
                            <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-[10px] uppercase text-slate-500"><tr><th class="px-4 py-3">Day</th><th class="px-4 py-3">Time</th><th class="px-4 py-3">Teacher</th><th class="px-4 py-3">Subject</th><th class="px-4 py-3">Class</th><th class="px-4 py-3">Room</th><th class="px-4 py-3">Actions</th></tr></thead><tbody id="timetable-entries-body" class="divide-y divide-slate-100"><tr><td colspan="7" class="px-4 py-4 text-slate-500">Select a school, year, and term to view the timetable.</td></tr></tbody></table></div>
                        </div>
                    </section>
                <?php endif; ?>

            </main>
        </div>
    </div>

    <!-- ===================================================================== -->
    <!-- JAVASCRIPT APPLICATION ENGINE                                         -->
    <!-- ===================================================================== -->
    <script>
        // 1. AUTHENTIC DATASET FROM 2026 AME MID-YEAR CONFERENCE REPORT
        const APP_BASE_PATH = <?php echo json_encode(ame_app_base_path(), JSON_UNESCAPED_SLASHES); ?>;
        const CURRENT_ACADEMIC_YEAR = <?php echo json_encode((string) $currentAcademicYear); ?>;
        const appUrl = path => `${APP_BASE_PATH}/${String(path).replace(/^\/+/, '')}`;
        const SCHOOLS = <?php echo json_encode($dashboardData['schools'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES); ?>;

        const ADDITIONAL_MAP_LOCATIONS = <?php echo json_encode($dashboardData['mapLocations'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES); ?>;

        let STUDENTS_DATA = [];
        const STUDENT_LIST_PAGE_SIZE = 15;
        let STUDENT_LIST_VISIBLE_COUNT = STUDENT_LIST_PAGE_SIZE;
        const STUDENT_NAME_COLLATOR = new Intl.Collator(undefined, { sensitivity: 'base', numeric: true });

        let SUBMITTED_MARK_GROUPS = [];

        let STAFF_DATA = [];
        let SCHOOL_MEETINGS_DATA = [];
        let pendingStaffImport = [];

        let DOCUMENTS_DATA = [];
        let DOCUMENT_UPLOAD_FILE = null;
        let ACTIVE_DOCUMENT_CATEGORY = 'All';

        let auditEvents = [];
        let auditLoadError = '';

        async function loadAuditEvents() {
            try {
                const response = await fetch(appUrl('api/audit.php?limit=100'));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Audit events could not be loaded.');
                auditLoadError = '';
                auditEvents = (result.events || []).map(event => ({
                    time: event.time,
                    actor: event.actor,
                    role: event.role,
                    scope: event.scope,
                    module: event.module,
                    detail: event.detail,
                    action: event.action,
                    outcome: event.outcome
                }));
                renderAuditTable();
            } catch (error) {
                auditLoadError = error instanceof Error ? error.message : 'Audit events could not be loaded.';
                auditEvents = [];
                renderAuditTable();
            }
        }

        // 2. APPLICATION STATE
        const CURRENT_USER = <?php echo json_encode([
            'id' => (int) $currentUser['id'],
            'name' => $currentUser['first_name'] . ' ' . $currentUser['last_name'],
            'roleCode' => $currentUser['role_code'],
            'roleName' => $currentUser['role_name'],
            'schoolCode' => $currentUser['school_code'],
            'schoolName' => $currentUser['school_name'],
            'isAdmin' => (bool) $currentUser['is_admin'],
            'schoolId' => $currentUser['school_id'] ? (int) $currentUser['school_id'] : null,
            'canManageUsers' => (bool) ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'),
            'canManageStudents' => (bool) in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true),
        ], JSON_UNESCAPED_SLASHES); ?>;
        const DATABASE_SCHOOLS = <?php echo json_encode(array_map(static function (array $school): array {
            $emblemAsset = ame_school_emblem_asset((string) $school['code']);
            return [
                'id' => (int) $school['id'],
                'code' => $school['code'],
                'name' => $school['name'],
                'postalAddress' => $school['postal_address'],
                'phone' => $school['phone'],
                'email' => $school['email'],
                'faxCellPhone' => $school['fax_cell_phone'],
                'emblemUrl' => $emblemAsset !== null ? ame_app_url($emblemAsset) : null,
            ];
        }, $reportSchools), JSON_UNESCAPED_SLASHES); ?>;
        const CSRF_TOKEN = <?php echo json_encode($csrfToken); ?>;
        const normalizeRoleCode = (roleCode = '') => {
            const normalized = String(roleCode || '').trim().toUpperCase();
            if (normalized === 'SYSTEM_ADMIN' || normalized === 'SUPER_ADMIN') return 'system_admin';
            if (normalized === 'PRINCIPAL') return 'principal';
            if (normalized === 'BURSAR') return 'bursar';
            if (normalized === 'SECRETARY') return 'secretary';
            if (normalized === 'TEACHER') return 'teacher';
            return 'system_admin';
        };
        let currentRole = normalizeRoleCode(CURRENT_USER.roleCode);
        let currentSchoolFilter = CURRENT_USER.isAdmin ? 'ALL' : (SCHOOLS.find(school => school.code === CURRENT_USER.schoolCode)?.id || 'ALL');
        let currentMeetingSchoolCode = CURRENT_USER.isAdmin ? 'ALL' : (CURRENT_USER.schoolCode || '');
        let currentTab = 'dashboard';
        let principalNotes = [];
        let editingPrincipalNoteId = null;
        let enrolmentChart = null;
        let levyChart = null;
        let mapInstance = null;
        let mapMarkers = { primary: [], high: [], clinics: [], police: [] };
        let mapBaseLayers = { street: null, satellite: null };
        let activeMapBaseLayer = 'street';
        let schoolProfileRequestId = 0;
        let SCHOOL_SERVICES = [];
        let FACILITY_DATA = [];
        const CORE_TEACHER_SUBJECT = <?php echo json_encode($teacherCoreSubject, JSON_UNESCAPED_UNICODE); ?>;
        let ACTIVE_TEACHER_SUBJECT = CORE_TEACHER_SUBJECT;
        let TEACHER_ADDITIONAL_SUBJECTS = <?php echo json_encode($teacherAdditionalSubjects, JSON_UNESCAPED_UNICODE); ?>;
        let TEACHER_SUBJECTS = <?php echo json_encode($teacherSubjectOptions, JSON_UNESCAPED_UNICODE); ?>;
        let ACTION_REMINDER_REQUEST_ID = 0;
        let TEACHER_OVERVIEW_REQUEST_ID = 0;
        let TEACHER_PLANNER_REQUEST_ID = 0;
        let TEACHER_PLANNER_MONTH = new Date(new Date().getFullYear(), new Date().getMonth(), 1);
        let TEACHER_PLANNER_SELECTED_DATE = new Date();
        let TEACHER_PLANNER_MEETING_ERROR = '';
        let TEACHER_PLANNER_MEETINGS_LOADING = true;
        let TEACHER_PLANNER_DATA = {
            monthTasks: [],
            openTasks: [],
            openTaskCount: 0,
            scheduleEntries: [],
            taskLoading: true,
            scheduleLoading: true,
            taskError: '',
            scheduleError: '',
            scheduleNotice: ''
        };
        let PENDING_TEACHER_CLASS_FILTER = '';

        function closeActionReminders() {
            const panel = document.getElementById('action-reminders-panel');
            const button = document.getElementById('action-reminders-toggle');
            if (!panel || !button) return;
            panel.classList.add('hidden');
            button.setAttribute('aria-expanded', 'false');
        }

        function toggleActionReminders() {
            const panel = document.getElementById('action-reminders-panel');
            const button = document.getElementById('action-reminders-toggle');
            if (!panel || !button) return;
            const opening = panel.classList.contains('hidden');
            panel.classList.toggle('hidden', !opening);
            button.setAttribute('aria-expanded', String(opening));
            if (opening) loadActionReminders();
        }

        function renderActionReminders(result) {
            const list = document.getElementById('action-reminders-list');
            if (!list) return;
            const items = Array.isArray(result.items) ? result.items : [];
            if (!items.length) {
                list.innerHTML = '<p class="px-2 py-4 text-center text-xs text-slate-500">You are all caught up.</p>';
                return;
            }

            const allowedTargets = new Set(['issues', 'support', 'reports', 'guardian', 'meetings']);
            list.innerHTML = items.map(item => {
                const target = allowedTargets.has(item.target) ? item.target : '';
                const highPriority = item.severity === 'high';
                const cardStyle = highPriority ? 'border-rose-200 bg-rose-50/60' : 'border-slate-200 bg-white';
                const school = item.school_name
                    ? `<p class="mt-1 text-[10px] text-slate-500">${escapeHTML(item.school_name)}</p>`
                    : '';
                const action = target
                    ? `<button type="button" onclick="openActionReminder('${target}')" class="mt-2 text-[11px] font-bold text-ame-green hover:underline">${escapeHTML(item.action_label || 'Open')} <span aria-hidden="true">→</span></button>`
                    : '';
                return `<article class="mb-2 rounded-lg border ${cardStyle} p-3 last:mb-0">
                    <div class="flex items-start justify-between gap-2">
                        <p class="text-xs font-semibold text-slate-800">${escapeHTML(item.title || 'Action required')}</p>
                        ${highPriority ? '<span class="shrink-0 rounded-full bg-rose-100 px-2 py-0.5 text-[9px] font-bold uppercase text-rose-700">Urgent</span>' : ''}
                    </div>
                    <p class="mt-1 text-[11px] text-slate-600">${escapeHTML(item.detail || '')}</p>
                    ${school}
                    ${action}
                </article>`;
            }).join('') + (result.has_more ? '<p class="px-2 pt-2 text-[10px] text-slate-500">More items are available in the linked sections.</p>' : '');
        }

        async function loadActionReminders() {
            const list = document.getElementById('action-reminders-list');
            const badge = document.getElementById('action-reminders-count');
            const button = document.getElementById('action-reminders-toggle');
            if (!list || !badge || !button) return;
            const requestId = ++ACTION_REMINDER_REQUEST_ID;
            list.innerHTML = '<p class="px-2 py-4 text-xs text-slate-500">Refreshing action reminders…</p>';
            try {
                const response = await fetch(appUrl('api/action-reminders.php'), {
                    credentials: 'same-origin',
                    cache: 'no-store'
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Action reminders could not be loaded.');
                const count = Number(result.total_count);
                if (!Number.isSafeInteger(count) || count < 0 || !Array.isArray(result.items)) {
                    throw new Error('Action reminders returned an invalid response.');
                }
                if (requestId !== ACTION_REMINDER_REQUEST_ID) return;
                badge.textContent = count > 99 ? '99+' : String(count);
                badge.classList.toggle('hidden', count === 0);
                button.title = count
                    ? `${count} notification${count === 1 ? '' : 's'} or reminder${count === 1 ? '' : 's'}`
                    : 'No notifications or reminders';
                renderActionReminders(result);
            } catch (error) {
                if (requestId !== ACTION_REMINDER_REQUEST_ID) return;
                const message = error instanceof Error ? error.message : 'Action reminders could not be loaded.';
                badge.textContent = '!';
                badge.classList.remove('hidden');
                button.title = message;
                list.innerHTML = `<p class="rounded-md border border-rose-200 bg-rose-50 p-3 text-xs text-rose-800">${escapeHTML(message)}</p>`;
            }
        }

        function openActionReminder(target) {
            closeActionReminders();
            if (target === 'issues') {
                switchTab('school-issues');
                return;
            }
            if (target === 'support') {
                switchTab('dashboard');
                document.getElementById('early-warning-panel')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                return;
            }
            if (target === 'reports') {
                switchTab('reports');
                const option = document.querySelector('[data-report-section-option][value="termly-school-reports"]');
                if (option && !option.checked) {
                    option.checked = true;
                    toggleReportPanel(option);
                }
                document.querySelector('[data-report-panel="termly-school-reports"]')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                return;
            }
            if (target === 'guardian') {
                window.location.href = appUrl('guardian-management.php');
                return;
            }
            if (target === 'meetings') {
                switchTab('meetings');
            }
        }

        async function loadGuardianMessageCount() {
            const badge = document.getElementById('guardian-message-count');
            if (!badge) return;
            const overviewCount = document.getElementById('teacher-overview-message-count');
            try {
                const response = await fetch(appUrl('api/guardian-management.php?action=message_count'), {
                    credentials: 'same-origin',
                    cache: 'no-store'
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Guardian message count could not be loaded.');
                const count = Number(result.message_count);
                if (!Number.isSafeInteger(count) || count < 0) throw new Error('Guardian message count returned an invalid value.');
                badge.textContent = count > 99 ? '99+' : String(count);
                badge.classList.toggle('hidden', count === 0);
                badge.title = count
                    ? `${count} guardian message${count === 1 ? '' : 's'} awaiting a school reply`
                    : 'No guardian messages awaiting a school reply';
                badge.setAttribute('aria-label', badge.title);
                if (overviewCount) {
                    overviewCount.textContent = String(count);
                    overviewCount.title = badge.title;
                }
            } catch (error) {
                badge.textContent = '!';
                badge.classList.remove('hidden');
                badge.title = error.message || 'Guardian message count could not be refreshed.';
                badge.setAttribute('aria-label', badge.title);
                if (overviewCount) {
                    overviewCount.textContent = '!';
                    overviewCount.title = badge.title;
                }
            }
        }

        function initializeTeacherWorkspace() {
            initializeTeacherPlanner();
            loadTeacherOverview();
            loadTeacherPlanner();
            loadSchoolMeetings();
            initializeSchoolMeetingForm();
            loadEarlyWarnings();
            loadGuardianMessageCount();
        }

        if (currentRole === 'teacher') {
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', initializeTeacherWorkspace, { once: true });
            } else {
                initializeTeacherWorkspace();
            }
        }

        // 3. INITIALIZE ON LOAD
        window.onload = function () {
            if (currentRole !== 'teacher') initCharts();
            applyRBACAndFilters();
            initializeTeacherSubjects();
            if (currentRole !== 'teacher') loadEarlyWarnings();
            initializeFinancePeriod();
            toggleFinancePeriodInputs();
            loadFinanceReport();
            if (CURRENT_USER.roleCode === 'BURSAR') loadBursarReceiptHistory();
            if (currentRole !== 'teacher') loadGuardianMessageCount();
            loadActionReminders();
            window.setInterval(() => {
                if (document.visibilityState === 'visible') loadGuardianMessageCount();
            }, 30000);
            window.setInterval(() => {
                if (document.visibilityState === 'visible') loadActionReminders();
            }, 60000);
            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible') loadGuardianMessageCount();
            });
            document.addEventListener('click', event => {
                const root = document.getElementById('action-reminders-root');
                if (root && !root.contains(event.target)) closeActionReminders();
            });
            document.addEventListener('keydown', event => {
                if (event.key === 'Escape') closeActionReminders();
            });
            loadDocumentsRepository();
            loadStudentsData();
            loadStaffData();
            if (['SYSTEM_ADMIN', 'PRINCIPAL', 'SECRETARY'].includes(CURRENT_USER.roleCode)) {
                loadSchoolMeetings();
                initializeSchoolMeetingForm();
            }
            initializeTeacherSubjects();
            loadClassReports();
            loadAuditEvents();
            if (CURRENT_USER.canManageUsers) loadManagedUsers();
            if (CURRENT_USER.roleCode === 'TEACHER') {
                initializeOfflineAttendance().catch(error => {
                    const status = document.getElementById('offline-attendance-status');
                    if (status) status.textContent = error.message || 'Offline attendance could not be initialized.';
                });
            }
            if (CURRENT_USER.isAdmin || CURRENT_USER.roleCode === 'PRINCIPAL') loadManagedAttendanceDevices();
            updateLocationEditorVisibility();
            loadSelectedSchoolLocation();
            const requestedTab = new URLSearchParams(window.location.search).get('tab');
            if (requestedTab && document.getElementById(`view-${requestedTab}`)) {
                switchTab(requestedTab);
            } else if (window.location.hash === '#users' && CURRENT_USER.canManageUsers) {
                switchTab('users');
            }

            // Global Cmd+K shortcut focus
            document.addEventListener('keydown', (e) => {
                if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
                    e.preventDefault();
                    const searchInput = document.getElementById('global-search-input');
                    if (searchInput) searchInput.focus();
                }
            });
        };

        // 4. ROLE-BASED ACCESS CONTROL & INSTITUTIONAL ISOLATION
        function handleRoleChange() {
            currentRole = normalizeRoleCode(CURRENT_USER.roleCode);
            currentSchoolFilter = CURRENT_USER.isAdmin ? 'ALL' : (SCHOOLS.find(school => school.code === CURRENT_USER.schoolCode)?.id || 'ALL');
            updateLocationEditorVisibility();

            const userAvatar = document.getElementById('user-avatar');
            const userNames = document.querySelectorAll('.user-display-name');
            const userRoles = document.querySelectorAll('.user-display-role');
            const initials = CURRENT_USER.name.split(/\s+/).map(part => part[0]).slice(0, 2).join('').toUpperCase();
            const roleLabel = `${CURRENT_USER.roleName}${CURRENT_USER.schoolName ? ` • ${CURRENT_USER.schoolName}` : ' • All Schools'}`;
            userAvatar.textContent = initials || 'U';
            userNames.forEach(element => { element.textContent = CURRENT_USER.name; });
            userRoles.forEach(element => { element.textContent = roleLabel; });

            if (currentRole === 'secretary' && currentTab === 'finance') {
                switchTab('dashboard');
            }

            applyRBACAndFilters();
        }

        function toggleAdminSchoolsNav() {
            if (!CURRENT_USER.isAdmin) return;
            const submenu = document.getElementById('admin-school-subnav');
            const button = document.getElementById('nav-schools');
            const chevron = document.getElementById('admin-school-nav-chevron');
            if (!submenu || !button) return;
            const expanded = submenu.classList.contains('hidden');
            submenu.classList.toggle('hidden', !expanded);
            button.setAttribute('aria-expanded', String(expanded));
            if (chevron) chevron.classList.toggle('rotate-180', expanded);
        }

        function toggleAdminStaffNav() {
            if (!CURRENT_USER.isAdmin) return;
            const submenu = document.getElementById('admin-staff-subnav');
            const button = document.getElementById('nav-staff');
            const chevron = document.getElementById('admin-staff-nav-chevron');
            if (!submenu || !button) return;
            const expanded = submenu.classList.contains('hidden');
            submenu.classList.toggle('hidden', !expanded);
            button.setAttribute('aria-expanded', String(expanded));
            if (chevron) chevron.classList.toggle('rotate-180', expanded);
        }

        function toggleAdminFinanceNav() {
            if (!CURRENT_USER.isAdmin) return;
            const submenu = document.getElementById('admin-finance-subnav');
            const button = document.getElementById('nav-finance');
            const chevron = document.getElementById('admin-finance-nav-chevron');
            if (!submenu || !button) return;
            const expanded = submenu.classList.contains('hidden');
            submenu.classList.toggle('hidden', !expanded);
            button.setAttribute('aria-expanded', String(expanded));
            if (chevron) chevron.classList.toggle('rotate-180', expanded);
        }

        function toggleAdminMeetingsNav() {
            if (!CURRENT_USER.isAdmin) return;
            const submenu = document.getElementById('admin-meetings-subnav');
            const button = document.getElementById('nav-meetings');
            const chevron = document.getElementById('admin-meetings-nav-chevron');
            if (!submenu || !button) return;
            const expanded = submenu.classList.contains('hidden');
            submenu.classList.toggle('hidden', !expanded);
            button.setAttribute('aria-expanded', String(expanded));
            if (chevron) chevron.classList.toggle('rotate-180', expanded);
        }

        function updateAdminNavSelections() {
            const staffSchool = document.getElementById('staff-school-filter');
            const financeSchool = document.querySelector('[id="finance-school-filter"]');
            document.querySelectorAll('.school-nav-item, .school-directory-nav-item, .staff-nav-item, .finance-nav-item, .meeting-nav-item').forEach(button => {
                const isStaffItem = button.classList.contains('staff-nav-item');
                const isFinanceItem = button.classList.contains('finance-nav-item');
                const isMeetingItem = button.classList.contains('meeting-nav-item');
                const isSchoolDirectoryItem = button.classList.contains('school-directory-nav-item');
                const selected = isStaffItem
                    ? currentTab === 'staff' && button.dataset.schoolCode === (staffSchool?.value || 'ALL')
                    : isFinanceItem
                        ? currentTab === 'finance' && button.dataset.schoolCode === (financeSchool?.value || 'ALL')
                        : isMeetingItem
                            ? currentTab === 'meetings' && button.dataset.schoolCode === currentMeetingSchoolCode
                            : isSchoolDirectoryItem
                                ? currentTab === 'schools'
                                : currentTab === 'students' && button.dataset.schoolId === currentSchoolFilter;
                button.classList.toggle('bg-white/10', selected);
                button.classList.toggle('font-semibold', selected);
                button.classList.toggle('text-white', selected);
                button.classList.toggle('text-slate-300', !selected);
                button.setAttribute('aria-current', selected ? 'page' : 'false');
            });
        }

        function selectAdminSchool(schoolId, destinationTab = 'students') {
            if (!CURRENT_USER.isAdmin) return;
            if (!['students', 'schools'].includes(destinationTab)) {
                showToast('The selected school destination is not available.', 'error');
                return;
            }
            const selectedSchool = schoolId === 'ALL' ? null : SCHOOLS.find(school => school.id === schoolId);
            if (schoolId !== 'ALL' && !selectedSchool) {
                showToast('The selected school is not available.', 'error');
                return;
            }

            currentSchoolFilter = selectedSchool?.id || 'ALL';
            const schoolCode = selectedSchool?.code || 'ALL';
            const databaseSchool = selectedSchool ? DATABASE_SCHOOLS.find(school => school.code === selectedSchool.code) : null;
            document.querySelectorAll('[id="finance-school-filter"]').forEach(filter => { filter.value = schoolCode; });
            ['student-school-filter', 'staff-school-filter'].forEach(id => {
                const filter = document.getElementById(id);
                if (filter) filter.value = schoolCode;
            });
            const hierarchySchool = document.getElementById('hierarchy-class-school');
            if (hierarchySchool) hierarchySchool.value = databaseSchool ? String(databaseSchool.id) : 'ALL';
            const reportCardSchool = document.getElementById('report-card-school');
            if (reportCardSchool) reportCardSchool.value = schoolCode;
            const regionFilter = document.getElementById('region-filter');
            const searchFilter = document.getElementById('school-search-input');
            const levelFilter = document.getElementById('student-level-filter');
            const gradeFilter = document.getElementById('student-grade-filter');
            const termFilter = document.getElementById('enrolment-term-filter');
            if (regionFilter) regionFilter.value = 'ALL';
            if (searchFilter) searchFilter.value = '';
            if (levelFilter) levelFilter.value = 'ALL';
            if (gradeFilter) gradeFilter.value = 'ALL';
            if (termFilter) termFilter.value = '0';
            updateStudentGradeFilter();

            applyRBACAndFilters();
            loadFinanceReport();
            loadStaffData();
            switchTab(destinationTab);
        }

        function selectAdminStaffSchool(schoolCode) {
            if (!CURRENT_USER.isAdmin) return;
            const staffSchool = document.getElementById('staff-school-filter');
            const schoolOptionExists = staffSchool && Array.from(staffSchool.options).some(option => option.value === schoolCode);
            if (!schoolOptionExists) {
                showToast('The selected school is not available in the staff directory.', 'error');
                return;
            }

            staffSchool.value = schoolCode;
            const selectedSchool = SCHOOLS.find(school => school.code === schoolCode);
            currentSchoolFilter = schoolCode === 'ALL' ? 'ALL' : (selectedSchool?.id || 'ALL');
            applyRBACAndFilters();
            switchTab('staff');
        }

        function selectAdminFinanceSchool(schoolCode) {
            if (!CURRENT_USER.isAdmin) return;
            const financeFilters = Array.from(document.querySelectorAll('[id="finance-school-filter"]'));
            const schoolOptionExists = schoolCode === 'ALL' || financeFilters.some(filter => Array.from(filter.options).some(option => option.value === schoolCode));
            if (!schoolOptionExists) {
                showToast('The selected school is not available in Finance & Levies.', 'error');
                return;
            }

            financeFilters.forEach(filter => { filter.value = schoolCode; });
            const selectedSchool = SCHOOLS.find(school => school.code === schoolCode);
            currentSchoolFilter = schoolCode === 'ALL' ? 'ALL' : (selectedSchool?.id || 'ALL');
            applyRBACAndFilters();
            switchTab('finance');
        }

        function selectAdminMeetingSchool(schoolCode) {
            if (!CURRENT_USER.isAdmin) return;
            const isAvailable = schoolCode === 'ALL' || DATABASE_SCHOOLS.some(school => school.code === schoolCode);
            if (!isAvailable) {
                showToast('The selected school is not available in School Meetings.', 'error');
                return;
            }
            currentMeetingSchoolCode = schoolCode;
            const scope = document.getElementById('school-meeting-scope');
            if (scope) {
                scope.textContent = schoolCode === 'ALL'
                    ? 'All schools'
                    : (DATABASE_SCHOOLS.find(school => school.code === schoolCode)?.name || schoolCode);
            }
            const scheduleSchool = document.querySelector('#school-meeting-form [name="school_id"]');
            if (scheduleSchool) {
                scheduleSchool.value = schoolCode === 'ALL'
                    ? ''
                    : String(DATABASE_SCHOOLS.find(school => school.code === schoolCode)?.id || '');
            }
            switchTab('meetings');
        }

        function handleStudentSchoolChange() {
            const filter = document.getElementById('student-school-filter');
            if (!CURRENT_USER.isAdmin || !filter) return;
            currentSchoolFilter = filter.value === 'ALL' ? 'ALL' : (SCHOOLS.find(school => school.code === filter.value)?.id || 'ALL');
            updateStudentGradeFilter();
            loadStudentsData();
            applyRBACAndFilters();
            loadStaffData();
        }

        function handleStaffSchoolChange() {
            if (!CURRENT_USER.isAdmin) return;
            const staffSchool = document.getElementById('staff-school-filter');
            if (!staffSchool) return;
            currentSchoolFilter = staffSchool.value === 'ALL' ? 'ALL' : (SCHOOLS.find(school => school.code === staffSchool.value)?.id || 'ALL');
            applyRBACAndFilters();
            loadStaffData();
        }

        function handleFinanceFilterChange(selectedFilter = null) {
            if (CURRENT_USER.isAdmin) {
                const financeFilters = Array.from(document.querySelectorAll('[id="finance-school-filter"]'));
                const sourceFilter = selectedFilter || financeFilters[0];
                if (!sourceFilter) return;
                const selectedCode = sourceFilter.value;
                financeFilters.forEach(filter => { filter.value = selectedCode; });
                const selectedSchool = SCHOOLS.find(school => school.code === selectedCode);
                currentSchoolFilter = selectedCode === 'ALL' ? 'ALL' : (selectedSchool?.id || 'ALL');
                applyRBACAndFilters();
            }
            renderFinanceLedger();
            loadFinanceReport();
            if (CURRENT_USER.isAdmin) loadAdminReceiptHistory();
        }

        function applyRBACAndFilters() {
            const hasFinance = ['system_admin', 'principal', 'bursar'].includes(currentRole);
            const isSuperAdmin = currentRole === 'system_admin';

            const roleTabs = {
                system_admin: ['dashboard', 'gis', 'schools', 'students', 'staff', 'finance', 'meetings', 'infrastructure', 'school-issues', 'discipline', 'timetable', 'reports', 'documents', 'audit', 'users'],
                principal: ['dashboard', 'gis', 'schools', 'students', 'staff', 'finance', 'meetings', 'infrastructure', 'school-issues', 'discipline', 'timetable', 'reports', 'documents', 'audit', 'users', 'notes'],
                bursar: ['dashboard', 'finance', 'reports', 'documents', 'school-issues'],
                secretary: ['dashboard', 'schools', 'students', 'meetings', 'staff', 'reports', 'documents', 'school-issues'],
                teacher: ['dashboard', 'my-class', 'class-list', 'attendance', 'discipline', 'timetable', 'meetings', 'documents', 'school-issues']
            };
            const allowedTabs = roleTabs[currentRole] || ['dashboard'];
            updateAdminNavSelections();
            document.querySelectorAll('.nav-btn[data-tab]').forEach(button => {
                button.classList.toggle('hidden', !allowedTabs.includes(button.dataset.tab));
            });
            document.querySelectorAll('.view-section[id^="view-"]').forEach(view => {
                const tab = view.id.slice(5);
                const allowed = allowedTabs.includes(tab);
                view.classList.toggle('hidden', !allowed || tab !== currentTab);
            });
            if (!allowedTabs.includes(currentTab)) switchTab('dashboard');
            document.getElementById('kpi-enrolment-card').classList.toggle('hidden', !['system_admin', 'principal'].includes(currentRole));
            document.getElementById('chart-enrolment-wrapper').classList.toggle('hidden', currentRole !== 'system_admin');
            document.getElementById('dashboard-registry-panel').classList.toggle('hidden', currentRole !== 'system_admin');

            // Toggle Financial UI (Section 6.1 & 12)
            document.getElementById('nav-finance').classList.toggle('hidden', !hasFinance);
            document.getElementById('kpi-finance-card').classList.toggle('hidden', !hasFinance);
            document.getElementById('chart-levy-wrapper').classList.toggle('hidden', !hasFinance || currentRole === 'principal');
            document.getElementById('secretary-academic-panel').classList.toggle('hidden', hasFinance);
            document.getElementById('dash-primary-action').classList.toggle('hidden', !hasFinance || CURRENT_USER.isAdmin);
            document.getElementById('report-financial-card').classList.toggle('hidden', !hasFinance);
            document.getElementById('report-consolidated-card').classList.toggle('hidden', !isSuperAdmin);
            const usersNav = document.querySelector('.nav-btn[data-tab="users"]');
            const usersView = document.getElementById('view-users');
            if (usersNav) usersNav.classList.toggle('hidden', !CURRENT_USER.canManageUsers);
            if (usersView) usersView.classList.toggle('hidden', !CURRENT_USER.canManageUsers || currentTab !== 'users');

            // Scope Lock Security Strip & Sidebar Pill
            const scopeBadge = document.getElementById('scope-lock-badge');
            const scopeDesc = document.getElementById('scope-lock-desc');
            const sidebarPill = document.getElementById('sidebar-scope-pill');

            if (isSuperAdmin && currentSchoolFilter === 'ALL') {
                scopeBadge.className = 'inline-flex items-center gap-1.5 px-2 py-0.5 rounded bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 font-semibold';
                scopeBadge.innerHTML = '<i class="fa-solid fa-lock-open text-[10px]"></i> Global Cross-School Scope';
                scopeDesc.textContent = 'System Administrator viewing all registered schools.';
                sidebarPill.innerHTML = '<i class="fa-solid fa-globe text-emerald-400 text-[10px]"></i><span class="truncate">Scope: All 8 Schools</span>';
            } else if (isSuperAdmin && currentSchoolFilter !== 'ALL') {
                const s = getSchoolById(currentSchoolFilter);
                scopeBadge.className = 'inline-flex items-center gap-1.5 px-2 py-0.5 rounded bg-amber-500/20 text-amber-300 border border-amber-500/30 font-semibold';
                scopeBadge.innerHTML = `<i class="fa-solid fa-filter text-[10px]"></i> Filtered: ${s.name}`;
                scopeDesc.textContent = `Super Admin inspecting ${s.name} (${s.region} Region • ${s.inkhundla}).`;
                sidebarPill.innerHTML = `<i class="fa-solid fa-school text-ame-gold text-[10px]"></i><span class="truncate">${s.name}</span>`;
            } else if (currentRole === 'teacher') {
                scopeBadge.className = 'inline-flex items-center gap-1.5 px-2 py-0.5 rounded bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 font-semibold';
                scopeBadge.innerHTML = '<i class="fa-solid fa-lock text-[10px]"></i> Teacher workspace';
                scopeDesc.textContent = 'Your workspace is focused on your classes and learners.';
                sidebarPill.innerHTML = '<i class="fa-solid fa-people-group text-emerald-400 text-[10px]"></i><span class="truncate">My classes</span>';
            } else {
                const s = getSchoolById(currentSchoolFilter);
                const finNote = hasFinance ? 'Financial access granted for this institution.' : 'Financial modules strictly hidden (Section 6.1).';
                scopeBadge.className = 'inline-flex items-center gap-1.5 px-2 py-0.5 rounded bg-rose-500/20 text-rose-300 border border-rose-500/30 font-semibold';
                scopeBadge.innerHTML = `<i class="fa-solid fa-lock text-[10px]"></i> Institution Scope Lock: ${s.name}`;
                scopeDesc.textContent = `Server-enforced isolation active. ${finNote}`;
                sidebarPill.innerHTML = `<i class="fa-solid fa-lock text-amber-400 text-[10px]"></i><span class="truncate">Locked: ${s.name}</span>`;
            }

            updateKPIs();
            renderQuickDashboardTables();
            renderSchoolsDirectory();
            renderStudentsTable();
            renderStaffTable();
            renderFinanceLedger();
            renderDocumentsRepository();
            renderAuditTable();
        }

        async function loadManagedUsers() {
            const tbody = document.getElementById('managed-users-body');
            const roleSelect = document.getElementById('managed-user-role');
            if (!tbody || !roleSelect) return;
            tbody.innerHTML = '<tr><td colspan="6" class="px-4 py-4 text-slate-500">Loading accounts…</td></tr>';
            try {
                const response = await fetch(appUrl('api/users.php'));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Accounts could not be loaded.');
                roleSelect.innerHTML = result.roles.map(role => `<option value="${escapeHTML(role.code)}">${escapeHTML(role.name)}</option>`).join('');
                roleSelect.onchange = toggleTeacherContractFields;
                toggleTeacherContractFields();
                document.getElementById('users-scope-description').textContent = CURRENT_USER.isAdmin
                    ? 'Create principal accounts across active schools and issue one-time temporary passwords.'
                    : `Manage system accounts for ${escapeHTML(CURRENT_USER.schoolName || 'your school')}. Teachers are academic staff; secretaries and bursars are non-academic staff. Other non-academic personnel can be added as record-only staff.`;
                document.getElementById('user-create-heading').textContent = CURRENT_USER.isAdmin ? 'Create principal account' : 'Create school staff account';
                document.getElementById('user-create-description').textContent = CURRENT_USER.isAdmin
                    ? 'The principal receives a one-time temporary password and must set a personal password at first sign-in.'
                    : 'Teachers are academic staff; Secretaries and Bursars are non-academic staff. Other non-academic personnel can be added in Staff Directory as record-only staff.';
                const staffRecordsBody = document.getElementById('managed-staff-records-body');
                if (staffRecordsBody) {
                    const staffRecords = Array.isArray(result.staff_records) ? result.staff_records : [];
                    staffRecordsBody.innerHTML = staffRecords.length ? staffRecords.map(staff => `
                        <tr>
                            <td class="px-4 py-3"><div class="font-semibold text-slate-800">${escapeHTML(staff.first_name)} ${escapeHTML(staff.last_name)}</div><div class="text-slate-500">${escapeHTML(staff.staff_number)}</div></td>
                            <td class="px-4 py-3"><span class="rounded-full border px-2 py-1 font-semibold text-[11px] ${staff.staff_category === 'teaching' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-slate-200 bg-slate-100 text-slate-700'}">${staff.staff_category === 'teaching' ? 'Academic staff' : staff.staff_category === 'non_teaching' ? 'Non-academic staff' : 'Other record'}</span></td>
                            <td class="px-4 py-3">${escapeHTML(staff.job_title || staff.subject || '—')}</td>
                            <td class="px-4 py-3">${escapeHTML(staff.school_name)}</td>
                            <td class="px-4 py-3">${staff.user_id ? '<span class="text-emerald-700">System account</span>' : '<span class="text-slate-500">Record-only</span>'}</td>
                        </tr>`).join('') : '<tr><td colspan="5" class="px-4 py-4 text-slate-500">No staff records in this scope.</td></tr>';
                }
                tbody.innerHTML = result.accounts.length ? result.accounts.map(account => `
                    <tr>
                        <td class="px-4 py-3"><div class="font-semibold text-slate-800">${escapeHTML(account.first_name)} ${escapeHTML(account.last_name)}</div><div class="text-slate-500">${escapeHTML(account.email)}</div></td>
                        <td class="px-4 py-3"><span class="rounded-full border px-2 py-1 font-semibold text-[11px] ${account.role_code === 'TEACHER' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-sky-200 bg-sky-50 text-sky-800'}">${escapeHTML(account.account_type)}</span></td>
                        <td class="px-4 py-3">${escapeHTML(account.role_name)}</td>
                        <td class="px-4 py-3">${escapeHTML(account.school_name || 'All schools')}</td>
                        <td class="px-4 py-3">${account.must_change_password ? '<span class="text-amber-700">Temporary password</span>' : '<span class="text-emerald-700">Active</span>'}</td>
                        <td class="px-4 py-3 text-right"><button type="button" onclick="resetManagedUserPassword(${Number(account.id)})" class="rounded border border-slate-300 px-2.5 py-1.5 font-semibold text-slate-700 hover:bg-slate-50">Reset password</button></td>
                    </tr>
                `).join('') : '<tr><td colspan="6" class="px-4 py-4 text-slate-500">No accounts in your scope yet.</td></tr>';
            } catch (error) {
                tbody.innerHTML = `<tr><td colspan="6" class="px-4 py-4 text-rose-700">${escapeHTML(error.message)}</td></tr>`;
            }
        }

        function toggleTeacherContractFields() {
            const roleCode = document.getElementById('managed-user-role')?.value;
            const isTeacher = roleCode === 'TEACHER';
            const isPrincipal = roleCode === 'PRINCIPAL';
            const fields = document.getElementById('teacher-contract-fields');
            if (fields) fields.classList.toggle('hidden', !isTeacher);
            const primaryPhone = document.getElementById('managed-user-phone');
            if (primaryPhone) primaryPhone.required = isPrincipal;
            document.getElementById('managed-user-primary-phone-note')?.classList.toggle('hidden', !isPrincipal);
            document.getElementById('managed-user-secondary-phone-wrap')?.classList.toggle('hidden', !isPrincipal);
            const secondaryPhone = document.getElementById('managed-user-phone-secondary');
            if (secondaryPhone) secondaryPhone.disabled = !isPrincipal;
            const type = document.getElementById('teacher-contract-type')?.value || '';
            document.getElementById('teacher-duration-wrap')?.classList.toggle('hidden', !isTeacher || type !== 'temporary');
            document.getElementById('teacher-retirement-wrap')?.classList.toggle('hidden', !isTeacher || type !== 'permanent');
            ['teacher-staff-number', 'teacher-subject', 'teacher-create-qualification', 'teacher-contract-type'].forEach(id => {
                const element = document.getElementById(id);
                if (element) element.required = isTeacher;
            });
            const contractStart = document.querySelector('#teacher-contract-fields [name="contract_start_date"]');
            if (contractStart) contractStart.required = isTeacher;
            const duration = document.querySelector('#teacher-duration-wrap input');
            const retirement = document.querySelector('#teacher-retirement-wrap input');
            if (duration) duration.required = isTeacher && type === 'temporary';
            if (retirement) retirement.required = isTeacher && type === 'permanent';
        }

        async function createManagedUser(event) {
            event.preventDefault();
            const form = document.getElementById('managed-user-form');
            const data = new FormData(form);
            data.append('action', 'create');
            if (CURRENT_USER.schoolId && !data.has('school_id')) data.append('school_id', String(CURRENT_USER.schoolId));
            if (data.get('role_code') !== 'PRINCIPAL') data.delete('phone_secondary');
            if (data.get('role_code') !== 'TEACHER') {
                ['staff_number', 'subject', 'qualification', 'job_title', 'contract_type', 'contract_start_date', 'contract_duration_months', 'retirement_date'].forEach(field => data.delete(field));
            }
            await submitManagedUserAction(data);
            if (document.getElementById('managed-user-result').dataset.success === 'true') {
                form.reset();
                toggleTeacherContractFields();
                loadManagedUsers();
                await loadStaffData();
            }
        }

        let SAVED_CLASS_ROSTER = [];
        let CLASS_ROSTER_LOAD_ERROR = '';
        let classRosterRequestId = 0;
        let studentHistoryRequestId = 0;
        let attendanceClassRequestId = 0;
        const OFFLINE_ATTENDANCE_DB_NAME = 'ame-managed-attendance-v1';
        const OFFLINE_ATTENDANCE_TTL_MS = 7 * 24 * 60 * 60 * 1000;
        let offlineAttendanceDbPromise = null;

        function offlineAttendanceScope() {
            return `${CURRENT_USER.id}:${CURRENT_USER.schoolId || 0}`;
        }

        function offlineAttendanceSettingKey() {
            return `ame_offline_attendance_enabled:${offlineAttendanceScope()}`;
        }

        function offlineAttendanceEnabled() {
            return localStorage.getItem(offlineAttendanceSettingKey()) === 'true';
        }

        function idbRequest(request) {
            return new Promise((resolve, reject) => {
                request.onsuccess = () => resolve(request.result);
                request.onerror = () => reject(request.error || new Error('Local attendance storage could not be accessed.'));
            });
        }

        async function deleteOfflineAttendanceDatabase() {
            offlineAttendanceDbPromise = null;
            await new Promise((resolve, reject) => {
                const request = indexedDB.deleteDatabase(OFFLINE_ATTENDANCE_DB_NAME);
                request.onsuccess = () => resolve();
                request.onerror = () => reject(request.error || new Error('Previous account data could not be cleared from this device.'));
                request.onblocked = () => reject(new Error('Close other AME tabs before changing the offline attendance account.'));
            });
        }

        async function openOfflineAttendanceDatabase() {
            if (!window.indexedDB || !window.crypto?.subtle) {
                throw new Error('This browser does not support encrypted offline attendance storage.');
            }
            if (!offlineAttendanceDbPromise) {
                offlineAttendanceDbPromise = new Promise((resolve, reject) => {
                    const request = indexedDB.open(OFFLINE_ATTENDANCE_DB_NAME, 2);
                    let failed = false;
                    request.onupgradeneeded = () => {
                        const db = request.result;
                        if (!db.objectStoreNames.contains('records')) db.createObjectStore('records', { keyPath: 'id' });
                        if (!db.objectStoreNames.contains('keys')) db.createObjectStore('keys', { keyPath: 'scope' });
                        if (!db.objectStoreNames.contains('device_credentials')) db.createObjectStore('device_credentials', { keyPath: 'scope' });
                    };
                    request.onsuccess = () => {
                        if (failed) {
                            request.result.close();
                            return;
                        }
                        resolve(request.result);
                    };
                    request.onerror = () => {
                        failed = true;
                        offlineAttendanceDbPromise = null;
                        reject(request.error || new Error('Encrypted attendance storage could not be opened.'));
                    };
                    request.onblocked = () => {
                        failed = true;
                        offlineAttendanceDbPromise = null;
                        reject(new Error('Close other AME tabs before enabling managed-device enrollment.'));
                    };
                });
            }
            return offlineAttendanceDbPromise;
        }

        async function getOfflineAttendanceKey(db, scope) {
            const read = db.transaction('keys', 'readonly');
            const existing = await idbRequest(read.objectStore('keys').get(scope));
            if (existing?.key) return existing.key;
            const key = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
            const write = db.transaction('keys', 'readwrite');
            write.objectStore('keys').put({ scope, key });
            await new Promise((resolve, reject) => {
                write.oncomplete = resolve;
                write.onerror = () => reject(write.error || new Error('The local encryption key could not be stored.'));
                write.onabort = () => reject(write.error || new Error('The local encryption key could not be stored.'));
            });
            return key;
        }

        async function encryptOfflineAttendance(db, record) {
            const key = await getOfflineAttendanceKey(db, record.scope);
            const iv = crypto.getRandomValues(new Uint8Array(12));
            const encoded = new TextEncoder().encode(JSON.stringify(record.payload));
            const ciphertext = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, encoded);
            return {
                id: record.id,
                scope: record.scope,
                kind: record.kind,
                context_key: record.context_key || '',
                iv: Array.from(iv),
                ciphertext: Array.from(new Uint8Array(ciphertext)),
                expires_at: record.expires_at || Date.now() + OFFLINE_ATTENDANCE_TTL_MS,
                conflict: Boolean(record.conflict)
            };
        }

        async function decryptOfflineAttendance(db, record) {
            const key = await getOfflineAttendanceKey(db, record.scope);
            const plaintext = await crypto.subtle.decrypt(
                { name: 'AES-GCM', iv: new Uint8Array(record.iv) },
                key,
                new Uint8Array(record.ciphertext)
            );
            return JSON.parse(new TextDecoder().decode(plaintext));
        }

        async function getOfflineAttendanceDeviceCredential(createIfMissing = false, forceNew = false) {
            const db = await openOfflineAttendanceDatabase();
            const scope = offlineAttendanceScope();
            if (!forceNew) {
                const stored = await idbRequest(db.transaction('device_credentials', 'readonly')
                    .objectStore('device_credentials').get(scope));
                if (stored) return await decryptOfflineAttendance(db, stored);
            }
            if (!createIfMissing && !forceNew) return null;
            const tokenBytes = crypto.getRandomValues(new Uint8Array(32));
            const credential = {
                device_id: createOfflineRequestId(),
                device_token: Array.from(tokenBytes, byte => byte.toString(16).padStart(2, '0')).join(''),
                status: 'not_registered',
                approved_until: 0
            };
            const encrypted = await encryptOfflineAttendance(db, {
                id: scope,
                scope,
                kind: 'device',
                payload: credential,
                expires_at: Number.MAX_SAFE_INTEGER
            });
            const transaction = db.transaction('device_credentials', 'readwrite');
            transaction.objectStore('device_credentials').put(encrypted);
            await new Promise((resolve, reject) => {
                transaction.oncomplete = resolve;
                transaction.onerror = () => reject(transaction.error || new Error('The device credential could not be stored securely.'));
                transaction.onabort = () => reject(transaction.error || new Error('The device credential could not be stored securely.'));
            });
            return credential;
        }

        async function saveOfflineAttendanceDeviceCredential(credential) {
            const db = await openOfflineAttendanceDatabase();
            const scope = offlineAttendanceScope();
            const encrypted = await encryptOfflineAttendance(db, {
                id: scope,
                scope,
                kind: 'device',
                payload: credential,
                expires_at: Number.MAX_SAFE_INTEGER
            });
            const transaction = db.transaction('device_credentials', 'readwrite');
            transaction.objectStore('device_credentials').put(encrypted);
            await new Promise((resolve, reject) => {
                transaction.oncomplete = resolve;
                transaction.onerror = () => reject(transaction.error || new Error('The device approval status could not be stored securely.'));
                transaction.onabort = () => reject(transaction.error || new Error('The device approval status could not be stored securely.'));
            });
        }

        async function offlineAttendanceDeviceApproved() {
            const credential = await getOfflineAttendanceDeviceCredential();
            return Boolean(credential && Number(credential.approved_until) > Date.now());
        }

        async function saveOfflineAttendanceRecord(record) {
            const db = await openOfflineAttendanceDatabase();
            const encrypted = await encryptOfflineAttendance(db, record);
            const transaction = db.transaction('records', 'readwrite');
            transaction.objectStore('records').put(encrypted);
            await new Promise((resolve, reject) => {
                transaction.oncomplete = resolve;
                transaction.onerror = () => reject(transaction.error || new Error('Attendance could not be saved to this device.'));
                transaction.onabort = () => reject(transaction.error || new Error('Attendance could not be saved to this device.'));
            });
        }

        async function getOfflineAttendanceRecords(kind) {
            const db = await openOfflineAttendanceDatabase();
            const records = await idbRequest(db.transaction('records', 'readonly').objectStore('records').getAll());
            const scope = offlineAttendanceScope();
            const matching = records.filter(record => record.scope === scope);
            const now = Date.now();
            const expired = matching.filter(record => Number(record.expires_at) <= now);
            if (expired.length) {
                const remove = db.transaction('records', 'readwrite');
                expired.forEach(record => remove.objectStore('records').delete(record.id));
                await new Promise((resolve, reject) => {
                    remove.oncomplete = resolve;
                    remove.onerror = () => reject(remove.error || new Error('Expired attendance data could not be removed.'));
                    remove.onabort = () => reject(remove.error || new Error('Expired attendance data could not be removed.'));
                });
            }
            const valid = matching.filter(record => Number(record.expires_at) > now && (!kind || record.kind === kind));
            const hydrated = [];
            for (const record of valid) {
                hydrated.push({ record, payload: await decryptOfflineAttendance(db, record) });
            }
            return hydrated;
        }

        async function deleteOfflineAttendanceRecords(kind) {
            const db = await openOfflineAttendanceDatabase();
            const records = await idbRequest(db.transaction('records', 'readonly').objectStore('records').getAll());
            const matching = records.filter(record => record.scope === offlineAttendanceScope() && (!kind || record.kind === kind));
            const transaction = db.transaction('records', 'readwrite');
            matching.forEach(record => transaction.objectStore('records').delete(record.id));
            await new Promise((resolve, reject) => {
                transaction.oncomplete = resolve;
                transaction.onerror = () => reject(transaction.error || new Error('Pending attendance could not be cleared.'));
                transaction.onabort = () => reject(transaction.error || new Error('Pending attendance could not be cleared.'));
            });
        }

        async function offlineAttendanceDeviceApi(action, fields = {}, method = 'POST') {
            let url = appUrl('api/offline-attendance-devices.php');
            const options = { method };
            if (method === 'GET') {
                const params = new URLSearchParams({ action, ...fields });
                url += `?${params}`;
            } else {
                const data = new FormData();
                data.append('action', action);
                Object.entries(fields).forEach(([key, value]) => data.append(key, String(value)));
                options.headers = { 'X-CSRF-Token': CSRF_TOKEN };
                options.body = data;
            }
            const response = await fetch(url, options);
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.message || 'Device enrollment could not be updated.');
            return result;
        }

        function setOfflineAttendanceDeviceApproval(credential) {
            const checkbox = document.getElementById('offline-attendance-enabled');
            if (!checkbox) return false;
            const approved = Boolean(credential && Number(credential.approved_until) > Date.now());
            checkbox.disabled = !approved;
            if (!approved) {
                document.getElementById('offline-attendance-sync')?.classList.add('hidden');
                document.getElementById('offline-attendance-clear-conflicts')?.classList.add('hidden');
            }
            if (!approved && offlineAttendanceEnabled()) {
                checkbox.checked = false;
                localStorage.removeItem(offlineAttendanceSettingKey());
            } else {
                checkbox.checked = approved && offlineAttendanceEnabled();
            }
            return approved;
        }

        async function refreshOfflineAttendanceDeviceStatus() {
            if (CURRENT_USER.roleCode !== 'TEACHER') return;
            const label = document.getElementById('offline-attendance-device-status');
            let credential = await getOfflineAttendanceDeviceCredential();
            if (!credential) {
                setOfflineAttendanceDeviceApproval(null);
                if (label) label.textContent = 'This browser has no enrollment request yet.';
                return;
            }
            if (!navigator.onLine) {
                const approved = setOfflineAttendanceDeviceApproval(credential);
                if (label) label.textContent = approved
                    ? 'Offline: using the most recently verified approval. Reconnect periodically to confirm it remains active.'
                    : 'Connect to the internet to check this browser’s approval.';
                return;
            }
            let result;
            try {
                result = await offlineAttendanceDeviceApi('status', {
                    device_id: credential.device_id,
                    device_token: credential.device_token
                });
            } catch (error) {
                const approved = setOfflineAttendanceDeviceApproval(credential);
                if (label) label.textContent = approved
                    ? 'Could not refresh approval. The previously approved status is available temporarily; reconnect soon.'
                    : error.message || 'Device approval could not be checked.';
                return;
            }
            credential.status = result.status;
            credential.approved_until = result.status === 'approved'
                ? Date.now() + OFFLINE_ATTENDANCE_TTL_MS
                : 0;
            await saveOfflineAttendanceDeviceCredential(credential);
            const approved = setOfflineAttendanceDeviceApproval(credential);
            if (label) {
                label.textContent = approved
                    ? 'Approved for offline attendance. Refresh approval online at least every seven days.'
                    : result.status === 'pending'
                        ? 'Approval is pending. Ask your principal or AME administrator to review the request.'
                        : result.status === 'revoked'
                            ? 'This enrollment was revoked. Request approval again to re-enroll this browser.'
                            : 'This browser is not registered. Submit a device approval request.';
            }
        }

        async function requestOfflineAttendanceDeviceApproval() {
            const label = document.getElementById('offline-attendance-device-status');
            const deviceLabel = document.getElementById('offline-attendance-device-label')?.value.trim();
            if (!navigator.onLine) {
                if (label) label.textContent = 'Connect to the internet before requesting device approval.';
                return;
            }
            if (!deviceLabel) {
                if (label) label.textContent = 'Enter a short device label so the approver can identify this browser.';
                return;
            }
            try {
                let credential = await getOfflineAttendanceDeviceCredential();
                if (credential?.status === 'revoked') {
                    credential = await getOfflineAttendanceDeviceCredential(true, true);
                } else if (!credential) {
                    credential = await getOfflineAttendanceDeviceCredential(true);
                }
                const result = await offlineAttendanceDeviceApi('request', {
                    device_id: credential.device_id,
                    device_token: credential.device_token,
                    device_label: deviceLabel
                });
                credential.status = result.status;
                credential.approved_until = result.status === 'approved'
                    ? Date.now() + OFFLINE_ATTENDANCE_TTL_MS
                    : 0;
                await saveOfflineAttendanceDeviceCredential(credential);
                setOfflineAttendanceDeviceApproval(credential);
                if (label) label.textContent = result.message;
            } catch (error) {
                if (label) label.textContent = error.message || 'Device approval could not be requested.';
            }
        }

        async function loadManagedAttendanceDevices() {
            const body = document.getElementById('managed-attendance-devices-body');
            if (!body || !(CURRENT_USER.isAdmin || CURRENT_USER.roleCode === 'PRINCIPAL')) return;
            try {
                const result = await offlineAttendanceDeviceApi('list', {}, 'GET');
                body.innerHTML = result.devices.length ? result.devices.map(device => {
                    const schoolCell = CURRENT_USER.isAdmin
                        ? `<td class="px-3 py-2">${escapeHTML(device.school_name)}</td>`
                        : '';
                    const action = device.status === 'pending'
                        ? `<button type="button" onclick="updateManagedAttendanceDevice('${escapeHTML(device.device_id)}','approve')" class="rounded bg-ame-green px-2 py-1 text-[10px] font-bold text-white">Approve</button> <button type="button" onclick="updateManagedAttendanceDevice('${escapeHTML(device.device_id)}','revoke')" class="rounded border border-rose-300 px-2 py-1 text-[10px] font-bold text-rose-800">Reject</button>`
                        : device.status === 'approved'
                            ? `<button type="button" onclick="updateManagedAttendanceDevice('${escapeHTML(device.device_id)}','revoke')" class="rounded border border-rose-300 px-2 py-1 text-[10px] font-bold text-rose-800">Revoke</button>`
                            : '<span class="text-slate-400">No action</span>';
                    return `<tr>${schoolCell}<td class="px-3 py-2">${escapeHTML(device.device_label)}</td><td class="px-3 py-2">${escapeHTML(device.requester_name)}</td><td class="px-3 py-2 capitalize">${escapeHTML(device.status)}</td><td class="px-3 py-2">${escapeHTML(device.last_seen_at || 'Never')}</td><td class="px-3 py-2">${action}</td></tr>`;
                }).join('') : `<tr><td colspan="${CURRENT_USER.isAdmin ? 6 : 5}" class="px-3 py-4 text-slate-500">No device enrollment requests found.</td></tr>`;
            } catch (error) {
                body.innerHTML = `<tr><td colspan="${CURRENT_USER.isAdmin ? 6 : 5}" class="px-3 py-4 text-rose-700">${escapeHTML(error.message || 'Device enrollments could not be loaded.')}</td></tr>`;
            }
        }

        async function updateManagedAttendanceDevice(deviceId, action) {
            if (!['approve', 'revoke'].includes(action)) return;
            if (action === 'revoke' && !window.confirm('Revoke this browser’s offline attendance approval? Pending local attendance will no longer sync from this device.')) return;
            try {
                const result = await offlineAttendanceDeviceApi(action, { device_id: deviceId });
                showToast(result.message, 'success');
                await loadManagedAttendanceDevices();
            } catch (error) {
                showToast(error.message || 'Device approval could not be updated.', 'error');
            }
        }

        async function initializeOfflineAttendance() {
            const scope = offlineAttendanceScope();
            const previousScope = localStorage.getItem('ame_offline_attendance_scope');
            if (previousScope && previousScope !== scope && window.indexedDB) {
                await deleteOfflineAttendanceDatabase();
                localStorage.removeItem('ame_offline_attendance_enabled:' + previousScope);
            }
            localStorage.setItem('ame_offline_attendance_scope', scope);
            const checkbox = document.getElementById('offline-attendance-enabled');
            const status = document.getElementById('offline-attendance-status');
            const syncButton = document.getElementById('offline-attendance-sync');
            if (!checkbox || CURRENT_USER.roleCode !== 'TEACHER') return;
            checkbox.disabled = true;
            try {
                let credential = await getOfflineAttendanceDeviceCredential();
                if (navigator.onLine) {
                    await refreshOfflineAttendanceDeviceStatus();
                    credential = await getOfflineAttendanceDeviceCredential();
                }
                const approved = setOfflineAttendanceDeviceApproval(credential);
                if (!approved) {
                    if (status) status.textContent = 'Offline capture is unavailable until this browser has current approval.';
                    return;
                }
                if (!checkbox.checked) {
                    if (status) status.textContent = 'This browser is approved. Offline capture is currently disabled.';
                    return;
                }
                const pending = await getOfflineAttendanceRecords('queue');
                const conflicts = pending.filter(item => item.record.conflict).length;
                status.textContent = pending.length
                    ? `${pending.length} pending attendance submission(s)${conflicts ? ` · ${conflicts} need review` : ''}.`
                    : 'Offline capture is enabled on this approved school device. No pending submissions.';
                syncButton.classList.toggle('hidden', pending.length === 0);
                document.getElementById('offline-attendance-clear-conflicts')?.classList.toggle('hidden', conflicts === 0);
                if (pending.length && navigator.onLine) syncQueuedAttendance();
            } catch (error) {
                status.textContent = error.message || 'Encrypted offline attendance is unavailable.';
                checkbox.checked = false;
                localStorage.removeItem(offlineAttendanceSettingKey());
            }
        }

        async function toggleOfflineAttendance() {
            const checkbox = document.getElementById('offline-attendance-enabled');
            const status = document.getElementById('offline-attendance-status');
            if (!checkbox || CURRENT_USER.roleCode !== 'TEACHER') return;
            if (checkbox.checked) {
                if (!await offlineAttendanceDeviceApproved()) {
                    checkbox.checked = false;
                    checkbox.disabled = true;
                    status.textContent = 'A currently approved device enrollment is required before offline capture can be enabled.';
                    return;
                }
                if (!window.confirm('Confirm this is an authorized school device with a secured user account. Attendance entries may be stored here temporarily until synced or expired.')) {
                    checkbox.checked = false;
                    return;
                }
                localStorage.setItem(offlineAttendanceSettingKey(), 'true');
                try {
                    await openOfflineAttendanceDatabase();
                    status.textContent = 'Encrypted offline capture is enabled for your account and school.';
                    await updateOfflineAttendanceStatus();
                } catch (error) {
                    checkbox.checked = false;
                    localStorage.removeItem(offlineAttendanceSettingKey());
                    status.textContent = error.message || 'Offline attendance could not be enabled.';
                }
                return;
            }
            const queued = await getOfflineAttendanceRecords('queue').catch(() => []);
            if (queued.length && !window.confirm('Disabling offline capture will delete all pending attendance and cached rosters on this device. Continue?')) {
                checkbox.checked = true;
                return;
            }
            try {
                await deleteOfflineAttendanceRecords();
                localStorage.removeItem(offlineAttendanceSettingKey());
                status.textContent = 'Offline capture is disabled and local attendance has been cleared.';
                document.getElementById('offline-attendance-sync')?.classList.add('hidden');
            } catch (error) {
                checkbox.checked = true;
                status.textContent = error.message || 'Local attendance could not be cleared.';
            }
        }

        async function updateOfflineAttendanceStatus(message = '') {
            const status = document.getElementById('offline-attendance-status');
            const syncButton = document.getElementById('offline-attendance-sync');
            if (!status || !offlineAttendanceEnabled()) return;
            const pending = await getOfflineAttendanceRecords('queue');
            const conflicts = pending.filter(item => item.record.conflict).length;
            syncButton.classList.toggle('hidden', pending.length === 0);
            document.getElementById('offline-attendance-clear-conflicts')?.classList.toggle('hidden', conflicts === 0);
            status.textContent = message || (pending.length
                ? `${pending.length} pending attendance submission(s)${conflicts ? ` · ${conflicts} need review` : ''}.`
                : 'Offline capture is enabled on this approved school device. No pending submissions.');
        }

        async function clearOfflineAttendanceConflicts() {
            const pending = await getOfflineAttendanceRecords('queue');
            const conflicts = pending.filter(item => item.record.conflict);
            if (!conflicts.length) return;
            if (!window.confirm('Only clear these after reviewing the current online attendance and manually re-entering any changes you still need. Clear the stored conflicting submissions?')) return;
            try {
                for (const item of conflicts) {
                    await deleteOfflineAttendanceRecord(item.record.id);
                    await deleteOfflineAttendanceContext(item.record.context_key);
                }
                await updateOfflineAttendanceStatus('Reviewed conflict data was cleared. Reload the online class list before entering any remaining changes.');
            } catch (error) {
                document.getElementById('offline-attendance-status').textContent = error.message || 'Conflicting attendance could not be cleared.';
            }
        }

        function attendanceContext() {
            return {
                year: document.getElementById('attendance-year')?.value || '2026',
                term: document.getElementById('attendance-term')?.value || '1',
                class_name: document.getElementById('attendance-class-filter')?.value || '',
                date: document.getElementById('class-attendance-date')?.value || '',
                subject: typeof ACTIVE_TEACHER_SUBJECT === 'string' ? ACTIVE_TEACHER_SUBJECT : ''
            };
        }

        function attendanceContextKey(context) {
            return JSON.stringify([context.year, context.term, context.class_name, context.date, context.subject]);
        }

        function renderAttendanceRoster(result) {
            const saved = result.attendance || {};
            return result.roster.length ? result.roster.map(row => {
                const studentId = Number(row.student_id || 0);
                const record = saved[`id:${studentId}`] || {};
                const baseStatus = record.status || '';
                const baseNote = record.note || '';
                return `<tr><td class="px-3 py-2 font-semibold">${escapeHTML(row.student_name)}${row.student_number ? `<span class="ml-1 text-[10px] font-normal text-slate-500">${escapeHTML(row.student_number)}</span>` : ''}${!studentId ? '<span class="ml-1 text-[10px] text-amber-700">Not linked</span>' : ''}</td><td class="px-3 py-2"><select data-attendance-id="${studentId}" data-attendance-version="${escapeHTML(record.updated_at || '')}" data-base-status="${escapeHTML(baseStatus)}" data-base-note="${escapeHTML(baseNote)}" ${studentId ? '' : 'disabled'} class="rounded-md border border-slate-300 bg-white px-2 py-1"><option value="present" ${record.status === 'present' ? 'selected' : ''}>Present</option><option value="absent" ${record.status === 'absent' ? 'selected' : ''}>Absent</option><option value="late" ${record.status === 'late' ? 'selected' : ''}>Late</option><option value="excused" ${record.status === 'excused' ? 'selected' : ''}>Excused</option></select></td><td class="px-3 py-2"><input data-attendance-note="${studentId}" ${studentId ? '' : 'disabled'} maxlength="500" placeholder="Optional" value="${escapeHTML(record.note || '')}" class="w-full rounded-md border border-slate-300 px-2 py-1"></td></tr>`;
            }).join('') : '<tr><td colspan="3" class="px-3 py-3 text-slate-500">No roster found for this class.</td></tr>';
        }

        async function cacheAttendanceRoster(context, result) {
            if (!offlineAttendanceEnabled() || !await offlineAttendanceDeviceApproved()) return;
            const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(attendanceContextKey(context)));
            const key = Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('');
            await saveOfflineAttendanceRecord({
                id: `roster:${offlineAttendanceScope()}:${key}`,
                scope: offlineAttendanceScope(),
                kind: 'roster',
                context_key: attendanceContextKey(context),
                payload: result
            });
        }

        async function queueAttendancePayload(payload, requestId = createOfflineRequestId()) {
            if (!await offlineAttendanceDeviceApproved()) {
                throw new Error('This browser is not currently approved to store offline attendance.');
            }
            const existing = await getOfflineAttendanceRecords('queue');
            const contextKey = attendanceContextKey(payload);
            const prior = existing.find(item => item.record.context_key === contextKey);
            let id = requestId;
            if (prior) {
                id = prior.record.id;
                const previousRows = new Map(prior.payload.rows.map(row => [Number(row.student_id), row]));
                payload.rows = payload.rows.map(row => {
                    const previous = previousRows.get(Number(row.student_id));
                    return previous ? {
                        ...row,
                        base_updated_at: previous.base_updated_at,
                        base_status: previous.base_status,
                        base_note: previous.base_note
                    } : row;
                });
            }
            await saveOfflineAttendanceRecord({
                id,
                scope: offlineAttendanceScope(),
                kind: 'queue',
                context_key: contextKey,
                payload,
                conflict: Boolean(prior?.record.conflict),
                expires_at: prior?.record.expires_at || Date.now() + OFFLINE_ATTENDANCE_TTL_MS
            });
            return id;
        }

        function createOfflineRequestId() {
            if (crypto.randomUUID) return crypto.randomUUID();
            const bytes = crypto.getRandomValues(new Uint8Array(16));
            bytes[6] = (bytes[6] & 0x0f) | 0x40;
            bytes[8] = (bytes[8] & 0x3f) | 0x80;
            const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
            return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
        }

        async function sendAttendancePayload(payload, requestId = '', offlineSync = false) {
            const data = new FormData();
            data.append('action', 'save_attendance');
            data.append('year', payload.year);
            data.append('term', payload.term);
            data.append('class_name', payload.class_name);
            data.append('date', payload.date);
            data.append('subject', payload.subject || '');
            data.append('attendance_json', JSON.stringify(payload.rows));
            if (requestId) data.append('offline_request_id', requestId);
            if (offlineSync) {
                const credential = await getOfflineAttendanceDeviceCredential();
                if (!credential || !await offlineAttendanceDeviceApproved()) {
                    throw new Error('This browser is not currently approved to sync offline attendance.');
                }
                data.append('offline_sync', '1');
                data.append('offline_device_id', credential.device_id);
                data.append('offline_device_token', credential.device_token);
            }
            const response = await fetch(appUrl('api/attendance.php'), {
                method: 'POST',
                headers: { 'X-CSRF-Token': CSRF_TOKEN },
                body: data
            });
            const result = await response.json();
            if (!response.ok || !result.success) {
                const error = new Error(result.message || 'Attendance could not be saved.');
                error.status = response.status;
                throw error;
            }
            return result;
        }

        async function syncQueuedAttendance() {
            if (!offlineAttendanceEnabled()) return;
            const status = document.getElementById('offline-attendance-status');
            if (!status) return;
            if (!await offlineAttendanceDeviceApproved()) {
                status.textContent = 'This browser’s approval is expired or revoked. Reconnect and check with your principal before syncing.';
                return;
            }
            if (!navigator.onLine) {
                await updateOfflineAttendanceStatus('Offline: attendance will sync when this device reconnects.');
                return;
            }
            try {
                const pending = await getOfflineAttendanceRecords('queue');
                let synced = 0;
                let conflictCount = 0;
                for (const item of pending) {
                    if (item.record.conflict) {
                        conflictCount++;
                        continue;
                    }
                    try {
                        await sendAttendancePayload(item.payload, item.record.id, true);
                        await deleteOfflineAttendanceRecord(item.record.id);
                        await deleteOfflineAttendanceContext(item.record.context_key);
                        synced++;
                    } catch (error) {
                        if (error.status === 409) {
                            await markOfflineAttendanceConflict(item.record);
                            conflictCount++;
                            continue;
                        }
                        if (error.status && error.status < 500) {
                            await updateOfflineAttendanceStatus(error.message);
                            return;
                        }
                        throw error;
                    }
                }
                const message = conflictCount
                    ? `${synced} synced · ${conflictCount} submission(s) need review. Reload the class list and resolve them manually.`
                    : synced
                        ? `${synced} offline attendance submission(s) synced and removed from this device.`
                        : '';
                await updateOfflineAttendanceStatus(message);
                if (synced && currentTab === 'attendance') await loadClassAttendance();
            } catch (error) {
                status.textContent = error.message || 'Pending attendance could not be synchronized.';
            }
        }

        async function deleteOfflineAttendanceRecord(id) {
            const db = await openOfflineAttendanceDatabase();
            const transaction = db.transaction('records', 'readwrite');
            transaction.objectStore('records').delete(id);
            await new Promise((resolve, reject) => {
                transaction.oncomplete = resolve;
                transaction.onerror = () => reject(transaction.error || new Error('Synced attendance could not be removed.'));
                transaction.onabort = () => reject(transaction.error || new Error('Synced attendance could not be removed.'));
            });
        }

        async function deleteOfflineAttendanceContext(contextKey) {
            const db = await openOfflineAttendanceDatabase();
            const records = await idbRequest(db.transaction('records', 'readonly').objectStore('records').getAll());
            const matching = records.filter(record => record.scope === offlineAttendanceScope() && record.context_key === contextKey);
            const transaction = db.transaction('records', 'readwrite');
            matching.forEach(record => transaction.objectStore('records').delete(record.id));
            await new Promise((resolve, reject) => {
                transaction.oncomplete = resolve;
                transaction.onerror = () => reject(transaction.error || new Error('Locally cached attendance could not be removed.'));
                transaction.onabort = () => reject(transaction.error || new Error('Locally cached attendance could not be removed.'));
            });
        }

        async function markOfflineAttendanceConflict(record) {
            const db = await openOfflineAttendanceDatabase();
            const transaction = db.transaction('records', 'readwrite');
            transaction.objectStore('records').put({ ...record, conflict: true });
            await new Promise((resolve, reject) => {
                transaction.oncomplete = resolve;
                transaction.onerror = () => reject(transaction.error || new Error('The attendance conflict could not be retained.'));
                transaction.onabort = () => reject(transaction.error || new Error('The attendance conflict could not be retained.'));
            });
        }

        window.addEventListener('online', async () => {
            if (CURRENT_USER.roleCode === 'TEACHER') {
                try {
                    await refreshOfflineAttendanceDeviceStatus();
                    await syncQueuedAttendance();
                } catch (error) {
                    const status = document.getElementById('offline-attendance-device-status');
                    if (status) status.textContent = error.message || 'Device approval could not be refreshed.';
                }
            }
        });
        let classAttendanceRequestId = 0;

        function initializeTeacherSubjects() {
            if (currentRole !== 'teacher') return;
            const options = [...new Set([CORE_TEACHER_SUBJECT, ...TEACHER_SUBJECTS, ...TEACHER_ADDITIONAL_SUBJECTS]
                .map(subject => String(subject || '').trim())
                .filter(Boolean))];
            if (!options.length) {
                ACTIVE_TEACHER_SUBJECT = '';
                ['active-teacher-subject', 'class-list-subject', 'attendance-subject'].forEach(id => {
                    const select = document.getElementById(id);
                    if (select) select.innerHTML = '<option value="" selected disabled>Subject not set</option>';
                });
                return;
            }
            const currentSubject = String(ACTIVE_TEACHER_SUBJECT || '').trim();
            ACTIVE_TEACHER_SUBJECT = options.includes(currentSubject)
                ? currentSubject
                : (options.includes(CORE_TEACHER_SUBJECT) ? CORE_TEACHER_SUBJECT : options[0]);
            ['active-teacher-subject', 'class-list-subject', 'attendance-subject'].forEach(id => {
                const select = document.getElementById(id);
                if (!select) return;
                select.innerHTML = options.map(subject => `<option value="${escapeHTML(subject)}">${escapeHTML(subject)}</option>`).join('');
                select.value = ACTIVE_TEACHER_SUBJECT;
            });
        }

        function openTeacherSubjects() {
            const panel = document.getElementById('teacher-subject-manager');
            if (!panel) return;
            panel.classList.toggle('hidden');
            document.getElementById('teacher-additional-subjects').value = TEACHER_ADDITIONAL_SUBJECTS.join(', ');
        }

        async function saveTeacherSubjects() {
            const input = document.getElementById('teacher-additional-subjects');
            const status = document.getElementById('teacher-subject-status');
            const data = new FormData();
            data.append('action', 'update_subjects');
            data.append('additional_subjects', input?.value || '');
            if (status) status.textContent = 'Saving subjects…';
            try {
                const response = await fetch(appUrl('api/staff.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Subjects could not be saved.');
                TEACHER_ADDITIONAL_SUBJECTS = result.subjects || [];
                TEACHER_SUBJECTS = [...new Set([CORE_TEACHER_SUBJECT, ACTIVE_TEACHER_SUBJECT, ...TEACHER_ADDITIONAL_SUBJECTS].filter(Boolean))];
                initializeTeacherSubjects();
                if (status) status.textContent = result.message;
            } catch (error) {
                if (status) status.textContent = error.message;
            }
        }

        function changeActiveTeacherSubject(subject) {
            const selectedSubject = String(subject || '').trim();
            if (!selectedSubject) return;
            ACTIVE_TEACHER_SUBJECT = selectedSubject;
            clearSelectedStudentHistory();
            const search = document.getElementById('student-roster-search');
            if (search) search.value = '';
            ['active-teacher-subject', 'class-list-subject', 'attendance-subject'].forEach(id => {
                const select = document.getElementById(id);
                if (select) select.value = selectedSubject;
            });
            loadClassReports();
        }

        function handleTeacherClassChange() {
            const search = document.getElementById('student-roster-search');
            if (search) search.value = '';
            clearSelectedStudentHistory();
            loadClassReports();
        }

        function clearSelectedStudentHistory() {
            studentHistoryRequestId += 1;
            const panel = document.getElementById('selected-student-history');
            if (panel) {
                panel.classList.add('hidden');
                panel.innerHTML = '';
            }
        }

        function renderSavedClassRoster() {
            const container = document.getElementById('saved-class-roster');
            if (!container) return;
            const className = document.querySelector('#class-report-form [name="class_name"]')?.value.trim().toLocaleLowerCase() || '';
            const query = document.getElementById('student-roster-search')?.value.trim().toLocaleLowerCase() || '';
            if (CLASS_ROSTER_LOAD_ERROR) {
                container.innerHTML = `<p class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-3 text-xs text-rose-700 sm:col-span-2 xl:col-span-4">${escapeHTML(CLASS_ROSTER_LOAD_ERROR)}</p>`;
                return;
            }
            if (!className) {
                container.innerHTML = '<p class="rounded-lg border border-dashed border-slate-300 bg-slate-50 px-3 py-3 text-xs text-slate-500 sm:col-span-2 xl:col-span-4">Enter a class or form above to search its students.</p>';
                return;
            }
            if (!query) {
                container.innerHTML = '<p class="rounded-lg border border-dashed border-slate-300 bg-slate-50 px-3 py-3 text-xs text-slate-500 sm:col-span-2 xl:col-span-4">Type a student name to search this class.</p>';
                return;
            }
            const students = [];
            const seen = new Set();
            SAVED_CLASS_ROSTER
                .filter(row => row.class_name.toLocaleLowerCase() === className)
                .forEach(row => {
                    const key = row.student_id ? `id:${row.student_id}` : (row.student_number ? `number:${row.student_number}` : `legacy:${row.student_name.toLocaleLowerCase()}`);
                    if (!seen.has(key)) {
                        seen.add(key);
                        students.push(row);
                    }
                });
            const matches = students.filter(row => `${row.student_name} ${row.student_number || ''}`.toLocaleLowerCase().includes(query));
            container.innerHTML = matches.length
                ? matches.map(student => `<button type="button" onclick="selectSavedClassStudent(this.dataset.studentName, this.dataset.studentNumber, this.dataset.studentId)" data-student-name="${escapeHTML(student.student_name)}" data-student-number="${escapeHTML(student.student_number || '')}" data-student-id="${Number(student.student_id || 0)}" class="flex min-h-10 w-full items-center justify-between gap-3 rounded-lg border border-slate-200 bg-white px-3 py-2 text-left text-xs font-medium text-slate-700 shadow-sm transition hover:border-emerald-300 hover:bg-emerald-50 hover:text-emerald-900 focus:outline-none focus:ring-2 focus:ring-emerald-500"><span class="min-w-0 flex-1">${escapeHTML(student.student_name)}${student.student_number ? `<span class="ml-2 text-[10px] text-slate-500">${escapeHTML(student.student_number)}</span>` : ''}</span><span class="shrink-0 text-[11px] font-semibold text-emerald-700">Add mark +</span></button>`).join('')
                : '<p class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-3 text-xs text-slate-500 sm:col-span-2 xl:col-span-4">No students in this class match that search.</p>';
        }

        function selectSavedClassStudent(studentName, studentNumber = '', studentId = '') {
            addStudentMarkRow(studentName, studentNumber);
            loadStudentHistory(studentName, studentId);
        }

        async function loadStudentHistory(studentName, studentId = '') {
            const panel = document.getElementById('selected-student-history');
            const className = document.querySelector('#class-report-form [name="class_name"]')?.value.trim() || '';
            const year = document.querySelector('#class-report-form [name="year"]')?.value || '';
            if (!panel) return;
            const requestId = ++studentHistoryRequestId;
            panel.classList.remove('hidden');
            panel.innerHTML = `<div class="rounded-lg border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-600">Loading past records for ${escapeHTML(studentName)}…</div>`;
            const params = new URLSearchParams({ year, class_name: className, student_name: studentName });
            if (Number(studentId) > 0) params.set('student_id', String(Number(studentId)));
            if (typeof ACTIVE_TEACHER_SUBJECT === 'string' && ACTIVE_TEACHER_SUBJECT) params.set('subject', ACTIVE_TEACHER_SUBJECT);
            try {
                const response = await fetch(appUrl(`api/student-history.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Student history could not be loaded.');
                if (requestId !== studentHistoryRequestId) return;
                renderStudentHistory(panel, result);
            } catch (error) {
                if (requestId !== studentHistoryRequestId) return;
                panel.innerHTML = `<div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-700">${escapeHTML(error.message)}</div>`;
            }
        }

        function renderStudentHistory(panel, history) {
            const marks = Array.isArray(history.marks) ? history.marks : [];
            const attendance = Array.isArray(history.attendance) ? history.attendance : [];
            const attendanceCounts = history.attendance_counts || {};
            const summary = ['present', 'absent', 'late', 'excused'].map(status => `
                <div class="rounded-md bg-slate-50 px-3 py-2 text-center">
                    <div class="text-sm font-bold text-ame-navy">${Number(attendanceCounts[status] || 0)}</div>
                    <div class="text-[10px] font-semibold uppercase text-slate-500">${status}</div>
                </div>`).join('');
            const markRows = marks.map(mark => `<tr><td class="px-3 py-2">${escapeHTML(mark.academic_year)}</td><td class="px-3 py-2">Term ${Number(mark.term)}</td><td class="px-3 py-2">${escapeHTML(mark.subject || '—')}</td><td class="px-3 py-2">${escapeHTML(mark.assessment_type.toUpperCase())} ${Number(mark.assessment_number)}</td><td class="px-3 py-2 text-right font-mono font-bold">${Number(mark.mark)}%</td></tr>`).join('');
            const attendanceRows = attendance.map(record => `<tr><td class="px-3 py-2">${escapeHTML(record.attendance_date)}</td><td class="px-3 py-2">${escapeHTML(record.academic_year)}</td><td class="px-3 py-2">Term ${Number(record.term)}</td><td class="px-3 py-2">${escapeHTML(record.status)}</td></tr>`).join('');
            panel.innerHTML = `
                <div class="rounded-lg border border-slate-200 bg-white p-4">
                    <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                        <h3 class="font-heading text-sm font-bold text-ame-navy">Past records for ${escapeHTML(history.student_name)}</h3>
                        <span class="text-xs text-slate-500">${escapeHTML(history.class_name)}${history.subject ? ` • ${escapeHTML(history.subject)}` : ''}</span>
                    </div>
                    <div class="grid gap-4 lg:grid-cols-2">
                        <section class="min-w-0">
                            <h4 class="mb-2 text-xs font-semibold text-slate-700">Past assessment marks</h4>
                            <div class="overflow-x-auto rounded-md border border-slate-200">
                                <table class="w-full text-left text-xs">
                                    <thead class="bg-slate-50 text-[10px] uppercase text-slate-500"><tr><th class="px-3 py-2">Year</th><th class="px-3 py-2">Term</th><th class="px-3 py-2">Subject</th><th class="px-3 py-2">Assessment</th><th class="px-3 py-2 text-right">Mark</th></tr></thead>
                                    <tbody class="divide-y divide-slate-100">${markRows || '<tr><td colspan="5" class="px-3 py-3 text-slate-500">No past marks found for this class.</td></tr>'}</tbody>
                                </table>
                            </div>
                        </section>
                        <section class="min-w-0">
                            <h4 class="mb-2 text-xs font-semibold text-slate-700">Attendance history</h4>
                            <div class="mb-2 grid grid-cols-4 gap-2">${summary}</div>
                            <div class="overflow-x-auto rounded-md border border-slate-200">
                                <table class="w-full text-left text-xs">
                                    <thead class="bg-slate-50 text-[10px] uppercase text-slate-500"><tr><th class="px-3 py-2">Date</th><th class="px-3 py-2">Year</th><th class="px-3 py-2">Term</th><th class="px-3 py-2">Status</th></tr></thead>
                                    <tbody class="divide-y divide-slate-100">${attendanceRows || '<tr><td colspan="4" class="px-3 py-3 text-slate-500">No past attendance found for this class.</td></tr>'}</tbody>
                                </table>
                            </div>
                            ${attendance.length ? '<p class="mt-1 text-[10px] text-slate-500">Showing the 10 most recent attendance records.</p>' : ''}
                        </section>
                    </div>
                </div>`;
        }

        function addStudentMarkRow(studentName = '', studentNumber = '') {
            const container = document.getElementById('student-mark-rows');
            if (!container) return;
            const row = document.createElement('div');
            row.className = 'grid gap-2 rounded-md border border-slate-200 bg-slate-50 p-2 md:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_100px_auto]';
            row.innerHTML = `
                <label class="text-[11px] font-semibold text-slate-700">Student name
                    <input name="student_names[]" type="text" maxlength="120" placeholder="Student name" value="${escapeHTML(studentName)}" required class="mt-1 w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                </label>
                <label class="text-[11px] font-semibold text-slate-700">Student number <span class="font-normal text-slate-500">(if new or name is shared)</span>
                    <input name="student_numbers[]" type="text" maxlength="60" placeholder="Student number" value="${escapeHTML(studentNumber)}" class="mt-1 w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                </label>
                <label class="text-[11px] font-semibold text-slate-700">Mark
                    <input name="marks[]" type="number" min="0" max="100" step="1" placeholder="0-100" required class="mt-1 w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                </label>
                <div class="flex items-end">
                    <button type="button" class="w-full rounded-md border border-slate-300 bg-white px-2 py-2 text-[11px] font-semibold text-slate-700 hover:bg-slate-100" onclick="this.closest('div.grid').remove(); updateTeacherStudentCount();">Remove</button>
                </div>
            `;
            container.appendChild(row);
            updateTeacherStudentCount();
        }

        function updateTeacherStudentCount() {
            const form = document.getElementById('class-report-form');
            if (!form) return;
            const count = form.querySelectorAll('[name="student_names[]"]').length;
            const hidden = document.getElementById('teacher-student-count');
            if (hidden) hidden.value = String(count);
        }

        async function loadTeacherOverview() {
            const container = document.getElementById('teacher-overview-classes');
            if (!container || currentRole !== 'teacher') return;

            const requestId = ++TEACHER_OVERVIEW_REQUEST_ID;
            const year = document.getElementById('teacher-overview-year')?.value || new Date().getFullYear();
            const term = document.getElementById('teacher-overview-term')?.value || '1';
            container.innerHTML = '<div class="rounded-lg border border-slate-200 bg-slate-50 p-4 text-xs text-slate-500">Loading your classes…</div>';

            try {
                const params = new URLSearchParams({ year });
                const response = await fetch(appUrl(`api/class-reports.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Your classes could not be loaded.');
                if (requestId !== TEACHER_OVERVIEW_REQUEST_ID) return;

                const groups = new Map();
                const ensureGroup = row => {
                    const className = String(row.class_name || '').trim();
                    const subject = String(row.subject || '').trim();
                    if (!className) return null;
                    const key = `${className.toLocaleLowerCase()}|${subject.toLocaleLowerCase()}`;
                    if (!groups.has(key)) {
                        groups.set(key, {
                            className,
                            subject,
                            learners: new Set(),
                            classListLearners: new Set(),
                            reportedLearnerCount: 0,
                            assessmentCount: 0
                        });
                    }
                    return groups.get(key);
                };
                const learnerKey = row => {
                    if (Number(row.student_id) > 0) return `id:${Number(row.student_id)}`;
                    const studentNumber = String(row.student_number || '').trim();
                    if (studentNumber) return `number:${studentNumber.toLocaleLowerCase()}`;
                    return `name:${String(row.student_name || '').trim().replace(/\s+/g, ' ').toLocaleLowerCase()}`;
                };

                (Array.isArray(result.reports) ? result.reports : [])
                    .filter(row => Number(row.term) === Number(term))
                    .forEach(report => {
                        const group = ensureGroup(report);
                        if (group) group.reportedLearnerCount = Math.max(group.reportedLearnerCount, Number(report.student_count) || 0);
                    });
                (Array.isArray(result.roster) ? result.roster : [])
                    .filter(row => Number(row.term) === Number(term))
                    .forEach(student => {
                        const group = ensureGroup(student);
                        if (group) {
                            const key = learnerKey(student);
                            group.learners.add(key);
                            group.classListLearners.add(key);
                        }
                    });
                const termMarks = (Array.isArray(result.student_marks) ? result.student_marks : [])
                    .filter(row => Number(row.term) === Number(term));
                termMarks.forEach(mark => {
                    const group = ensureGroup(mark);
                    if (group) {
                        group.learners.add(learnerKey(mark));
                        group.assessmentCount += 1;
                    }
                });

                const classes = [...groups.values()].sort((a, b) =>
                    a.className.localeCompare(b.className) || a.subject.localeCompare(b.subject)
                );
                const learnerClasses = new Set();
                classes.forEach(group => group.learners.forEach(key => learnerClasses.add(`${group.className.toLocaleLowerCase()}|${key}`)));
                const classCount = new Set(classes.map(group => group.className.toLocaleLowerCase())).size;
                document.getElementById('teacher-overview-class-count').textContent = String(classCount);
                document.getElementById('teacher-overview-learner-count').textContent = String(learnerClasses.size);
                document.getElementById('teacher-overview-assessment-count').textContent = String(termMarks.length);

                container.innerHTML = classes.length ? classes.map(group => {
                    const learnerCount = group.learners.size || group.reportedLearnerCount;
                    const learnerLabel = group.classListLearners.size
                        ? 'learners on class list'
                        : (group.learners.size ? 'learners with marks' : 'learners reported');
                    return `<article class="rounded-lg border border-slate-200 bg-white p-4 shadow-sm">
                        <div class="flex items-start justify-between gap-3">
                            <div><h3 class="font-heading text-sm font-bold text-ame-navy">${escapeHTML(group.className)}</h3><p class="mt-1 text-xs text-slate-500">${escapeHTML(group.subject || 'Subject not set')}</p></div>
                            <span class="rounded-full bg-emerald-50 px-2.5 py-1 text-[10px] font-bold text-emerald-800">${learnerCount} ${learnerCount === 1 ? 'learner' : 'learners'}</span>
                        </div>
                        <p class="mt-3 text-xs text-slate-600">${group.learners.size ? learnerLabel : 'Class list not yet recorded'} · ${group.assessmentCount} ${group.assessmentCount === 1 ? 'assessment' : 'assessments'} saved</p>
                        <div class="mt-4 flex flex-wrap gap-2">
                            <button type="button" data-teacher-action="learners" data-teacher-class="${escapeHTML(group.className)}" data-teacher-subject="${escapeHTML(group.subject)}" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">View learners</button>
                            <button type="button" data-teacher-action="marks" data-teacher-class="${escapeHTML(group.className)}" data-teacher-subject="${escapeHTML(group.subject)}" class="rounded-md bg-ame-green px-3 py-2 text-xs font-semibold text-white hover:bg-ame-greenHover">Enter marks</button>
                        </div>
                    </article>`;
                }).join('') : '<div class="rounded-lg border border-dashed border-slate-300 bg-slate-50 p-5 text-sm text-slate-600 sm:col-span-2 lg:col-span-3">No classes were found for this year and term. Open the class list to add your learners, or enter a class record to get started.</div>';

                container.querySelectorAll('[data-teacher-action]').forEach(button => {
                    button.addEventListener('click', () => openTeacherOverviewClass(
                        button.dataset.teacherClass || '',
                        button.dataset.teacherSubject || '',
                        button.dataset.teacherAction || ''
                    ));
                });
            } catch (error) {
                if (requestId !== TEACHER_OVERVIEW_REQUEST_ID) return;
                container.innerHTML = `<div class="rounded-lg border border-rose-200 bg-rose-50 p-4 text-xs text-rose-700 sm:col-span-2 lg:col-span-3">${escapeHTML(error.message || 'Your classes could not be loaded.')}</div>`;
                ['teacher-overview-class-count', 'teacher-overview-learner-count', 'teacher-overview-assessment-count'].forEach(id => {
                    document.getElementById(id).textContent = '—';
                });
            }
        }

        function teacherPlannerDateKey(date) {
            const year = date.getFullYear();
            const month = String(date.getMonth() + 1).padStart(2, '0');
            const day = String(date.getDate()).padStart(2, '0');
            return `${year}-${month}-${day}`;
        }

        function teacherPlannerDateLabel(date) {
            return date.toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric' });
        }

        async function loadTeacherPlanner() {
            if (currentRole !== 'teacher') return;
            const requestId = ++TEACHER_PLANNER_REQUEST_ID;
            const year = TEACHER_PLANNER_MONTH.getFullYear();
            const month = TEACHER_PLANNER_MONTH.getMonth() + 1;
            const academicYear = document.getElementById('teacher-overview-year')?.value || String(new Date().getFullYear());
            const term = document.getElementById('teacher-overview-term')?.value || '1';
            const params = new URLSearchParams({ year: String(year), month: String(month) });
            const timetableParams = new URLSearchParams({ year: String(academicYear), term: String(term) });
            TEACHER_PLANNER_DATA.taskLoading = true;
            TEACHER_PLANNER_DATA.scheduleLoading = true;
            TEACHER_PLANNER_DATA.monthTasks = [];
            TEACHER_PLANNER_DATA.openTasks = [];
            TEACHER_PLANNER_DATA.scheduleEntries = [];
            TEACHER_PLANNER_DATA.taskError = '';
            TEACHER_PLANNER_DATA.scheduleError = '';
            TEACHER_PLANNER_DATA.scheduleNotice = '';
            renderTeacherPlanner();

            const requestJson = async url => {
                const response = await fetch(appUrl(url), { credentials: 'same-origin', cache: 'no-store' });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Planner data could not be loaded.');
                return result;
            };
            const [tasksResult, timetableResult] = await Promise.allSettled([
                requestJson(`api/teacher-planner.php?${params}`),
                requestJson(`api/timetable.php?${timetableParams}`)
            ]);
            if (requestId !== TEACHER_PLANNER_REQUEST_ID) return;

            TEACHER_PLANNER_DATA.taskError = '';
            TEACHER_PLANNER_DATA.scheduleError = '';
            TEACHER_PLANNER_DATA.scheduleNotice = '';
            if (tasksResult.status === 'fulfilled') {
                const result = tasksResult.value;
                const openTaskCount = Number(result.open_task_count);
                if (!Array.isArray(result.month_tasks) || !Array.isArray(result.open_tasks)
                    || !Number.isSafeInteger(openTaskCount) || openTaskCount < 0) {
                    TEACHER_PLANNER_DATA.taskError = 'Planner tasks returned an invalid response.';
                } else {
                    TEACHER_PLANNER_DATA.monthTasks = result.month_tasks;
                    TEACHER_PLANNER_DATA.openTasks = result.open_tasks;
                    TEACHER_PLANNER_DATA.openTaskCount = openTaskCount;
                    const count = document.getElementById('teacher-planner-open-task-count');
                    if (count) {
                        count.textContent = String(TEACHER_PLANNER_DATA.openTaskCount);
                        count.title = `${TEACHER_PLANNER_DATA.openTaskCount} open personal planner task${TEACHER_PLANNER_DATA.openTaskCount === 1 ? '' : 's'}`;
                    }
                }
            }
            if (tasksResult.status === 'rejected' || TEACHER_PLANNER_DATA.taskError) {
                TEACHER_PLANNER_DATA.monthTasks = [];
                TEACHER_PLANNER_DATA.openTasks = [];
                if (tasksResult.status === 'rejected') {
                    TEACHER_PLANNER_DATA.taskError = tasksResult.reason instanceof Error ? tasksResult.reason.message : 'Planner tasks could not be loaded.';
                }
                const count = document.getElementById('teacher-planner-open-task-count');
                if (count) {
                    count.textContent = '!';
                    count.title = TEACHER_PLANNER_DATA.taskError;
                }
            }
            if (timetableResult.status === 'fulfilled') {
                const result = timetableResult.value;
                if (!Array.isArray(result.entries)) {
                    TEACHER_PLANNER_DATA.scheduleError = 'Your timetable returned an invalid response.';
                } else {
                    TEACHER_PLANNER_DATA.scheduleEntries = result.entries;
                    if (!result.year_exists) TEACHER_PLANNER_DATA.scheduleNotice = `Academic year ${academicYear} is not set up for your school yet.`;
                }
            }
            if (timetableResult.status === 'rejected' || TEACHER_PLANNER_DATA.scheduleError) {
                TEACHER_PLANNER_DATA.scheduleEntries = [];
                if (timetableResult.status === 'rejected') {
                    TEACHER_PLANNER_DATA.scheduleError = timetableResult.reason instanceof Error
                        ? timetableResult.reason.message
                        : 'Your timetable could not be loaded.';
                }
            }
            TEACHER_PLANNER_DATA.taskLoading = false;
            TEACHER_PLANNER_DATA.scheduleLoading = false;
            renderTeacherPlanner();
        }

        function renderTeacherPlanner() {
            const monthLabel = document.getElementById('teacher-planner-month');
            const calendar = document.getElementById('teacher-planner-calendar');
            const agenda = document.getElementById('teacher-planner-agenda');
            const selectedDate = document.getElementById('teacher-planner-selected-date');
            const taskList = document.getElementById('teacher-planner-task-list');
            if (!monthLabel || !calendar || !agenda || !selectedDate || !taskList) return;

            const year = TEACHER_PLANNER_MONTH.getFullYear();
            const month = TEACHER_PLANNER_MONTH.getMonth();
            monthLabel.textContent = TEACHER_PLANNER_MONTH.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
            selectedDate.textContent = teacherPlannerDateLabel(TEACHER_PLANNER_SELECTED_DATE);

            const firstWeekday = new Date(year, month, 1).getDay();
            const daysInMonth = new Date(year, month + 1, 0).getDate();
            const cells = Array.from({ length: firstWeekday }, () => '<span aria-hidden="true" class="min-h-9"></span>');
            for (let day = 1; day <= daysInMonth; day += 1) {
                const date = new Date(year, month, day);
                const dateKey = teacherPlannerDateKey(date);
                const hasClasses = TEACHER_PLANNER_DATA.scheduleEntries.some(entry => Number(entry.day_of_week) === date.getDay());
                const hasTasks = TEACHER_PLANNER_DATA.monthTasks.some(task => String(task.due_date).slice(0, 10) === dateKey);
                const hasMeeting = SCHOOL_MEETINGS_DATA.some(meeting => String(meeting.starts_at).slice(0, 10) === dateKey);
                const selected = teacherPlannerDateKey(TEACHER_PLANNER_SELECTED_DATE) === dateKey;
                const today = teacherPlannerDateKey(new Date()) === dateKey;
                const markers = [
                    hasClasses ? '<i class="h-1 w-1 rounded-full bg-ame-green"></i>' : '',
                    hasTasks ? '<i class="h-1 w-1 rounded-full bg-amber-500"></i>' : '',
                    hasMeeting ? '<i class="h-1 w-1 rounded-full bg-sky-500"></i>' : ''
                ].filter(Boolean).join('');
                cells.push(`<button type="button" data-planner-date="${dateKey}" aria-label="${escapeHTML(date.toLocaleDateString(undefined, { month: 'long', day: 'numeric', year: 'numeric' }))}${selected ? ', selected' : ''}" aria-pressed="${selected}" class="flex min-h-9 flex-col items-center justify-center rounded-md text-[11px] ${selected ? 'bg-ame-navy font-bold text-white' : today ? 'border border-ame-green font-bold text-ame-green' : 'text-slate-700 hover:bg-slate-100'}">
                    <span>${day}</span><span class="mt-0.5 flex h-1 gap-0.5">${markers}</span>
                </button>`);
            }
            calendar.innerHTML = cells.join('');

            const selectedKey = teacherPlannerDateKey(TEACHER_PLANNER_SELECTED_DATE);
            const lessons = TEACHER_PLANNER_DATA.scheduleEntries
                .filter(entry => Number(entry.day_of_week) === TEACHER_PLANNER_SELECTED_DATE.getDay())
                .sort((a, b) => String(a.starts_at).localeCompare(String(b.starts_at)));
            const tasks = TEACHER_PLANNER_DATA.monthTasks
                .filter(task => String(task.due_date).slice(0, 10) === selectedKey);
            const meetings = SCHOOL_MEETINGS_DATA
                .filter(meeting => String(meeting.starts_at).slice(0, 10) === selectedKey);
            const agendaItems = [];
            if (TEACHER_PLANNER_DATA.taskLoading) agendaItems.push('<p class="text-[11px] text-slate-500">Loading tasks…</p>');
            if (TEACHER_PLANNER_DATA.scheduleLoading) agendaItems.push('<p class="text-[11px] text-slate-500">Loading timetable…</p>');
            if (TEACHER_PLANNER_MEETINGS_LOADING) agendaItems.push('<p class="text-[11px] text-slate-500">Loading staff meetings…</p>');
            if (TEACHER_PLANNER_DATA.taskError) agendaItems.push(`<p class="rounded-md border border-rose-200 bg-rose-50 p-2 text-[11px] text-rose-700">Tasks: ${escapeHTML(TEACHER_PLANNER_DATA.taskError)}</p>`);
            if (TEACHER_PLANNER_DATA.scheduleError) agendaItems.push(`<p class="rounded-md border border-rose-200 bg-rose-50 p-2 text-[11px] text-rose-700">Timetable: ${escapeHTML(TEACHER_PLANNER_DATA.scheduleError)}</p>`);
            if (TEACHER_PLANNER_DATA.scheduleNotice) agendaItems.push(`<p class="rounded-md border border-amber-200 bg-amber-50 p-2 text-[11px] text-amber-800">${escapeHTML(TEACHER_PLANNER_DATA.scheduleNotice)}</p>`);
            if (TEACHER_PLANNER_MEETING_ERROR) agendaItems.push(`<p class="rounded-md border border-rose-200 bg-rose-50 p-2 text-[11px] text-rose-700">Staff meetings: ${escapeHTML(TEACHER_PLANNER_MEETING_ERROR)}</p>`);
            lessons.forEach(entry => {
                agendaItems.push(`<div class="flex items-start gap-2 rounded-md bg-emerald-50 p-2 text-[11px]"><span class="w-16 shrink-0 font-semibold text-emerald-800">${escapeHTML(String(entry.starts_at).slice(0, 5))}–${escapeHTML(String(entry.ends_at).slice(0, 5))}</span><span class="text-slate-700"><strong class="text-ame-navy">${escapeHTML(entry.subject)}</strong> · ${escapeHTML(entry.class_name)}${entry.room ? ` · ${escapeHTML(entry.room)}` : ''}</span></div>`);
            });
            meetings.forEach(meeting => {
                const startsAt = new Date(String(meeting.starts_at).replace(' ', 'T'));
                const time = Number.isNaN(startsAt.getTime()) ? '' : startsAt.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
                agendaItems.push(`<div class="rounded-md bg-sky-50 p-2 text-[11px]"><strong class="text-sky-900">${escapeHTML(time || 'Meeting')}</strong><span class="ml-2 text-slate-700">${escapeHTML(meeting.title)} · ${escapeHTML(meeting.venue)}</span></div>`);
            });
            tasks.forEach(task => {
                const time = String(task.due_time || '').slice(0, 5);
                const done = task.status === 'completed';
                agendaItems.push(`<div class="rounded-md bg-amber-50 p-2 text-[11px] ${done ? 'opacity-70' : ''}"><strong class="text-amber-900">${escapeHTML(time || 'Task')}</strong><span class="ml-2 text-slate-700">${escapeHTML(task.title)}${done ? ' · Completed' : ''}</span></div>`);
            });
            agenda.innerHTML = agendaItems.length
                ? agendaItems.join('')
                : '<p class="text-[11px] text-slate-500">Nothing scheduled for this date yet.</p>';

            if (TEACHER_PLANNER_DATA.taskLoading) {
                taskList.innerHTML = '<p class="py-3 text-[11px] text-slate-500">Loading your tasks…</p>';
            } else if (TEACHER_PLANNER_DATA.taskError) {
                taskList.innerHTML = `<p class="py-3 text-[11px] text-rose-700">${escapeHTML(TEACHER_PLANNER_DATA.taskError)}</p>`;
            } else if (!TEACHER_PLANNER_DATA.openTasks.length) {
                taskList.innerHTML = '<p class="py-3 text-[11px] text-slate-500">No open tasks. Add one to remember a lesson, marking deadline, or follow-up.</p>';
            } else {
                const todayKey = teacherPlannerDateKey(new Date());
                taskList.innerHTML = TEACHER_PLANNER_DATA.openTasks.map(task => {
                    const dueDate = new Date(`${String(task.due_date).slice(0, 10)}T00:00:00`);
                    const dateText = Number.isNaN(dueDate.getTime())
                        ? String(task.due_date)
                        : dueDate.toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
                    const overdue = String(task.due_date).slice(0, 10) < todayKey;
                    const dueLabel = `${overdue ? 'Overdue · ' : 'Due · '}${dateText}${task.due_time ? `, ${String(task.due_time).slice(0, 5)}` : ''}`;
                    return `<article class="flex items-start gap-2 py-3">
                        <input type="checkbox" data-planner-task-toggle="${Number(task.id)}" aria-label="Complete ${escapeHTML(task.title)}" class="mt-0.5 rounded border-slate-300 text-ame-green focus:ring-ame-green">
                        <div class="min-w-0 flex-1">
                            <div class="break-words text-xs font-semibold text-slate-800">${escapeHTML(task.title)}</div>
                            <div class="mt-1 text-[10px] ${overdue ? 'font-semibold text-rose-700' : 'text-slate-500'}">${escapeHTML(dueLabel)}</div>
                            ${task.description ? `<p class="mt-1 whitespace-pre-line break-words text-[10px] text-slate-600">${escapeHTML(task.description)}</p>` : ''}
                        </div>
                        <button type="button" data-planner-task-delete="${Number(task.id)}" aria-label="Delete ${escapeHTML(task.title)}" class="shrink-0 rounded px-1 text-xs font-bold text-slate-400 hover:bg-rose-50 hover:text-rose-700">×</button>
                    </article>`;
                }).join('');
            }
        }

        function initializeTeacherPlanner() {
            const previous = document.getElementById('teacher-planner-previous');
            const next = document.getElementById('teacher-planner-next');
            const calendar = document.getElementById('teacher-planner-calendar');
            const addButton = document.getElementById('teacher-planner-add-button');
            const cancelButton = document.getElementById('teacher-planner-cancel-button');
            const form = document.getElementById('teacher-planner-task-form');
            const taskList = document.getElementById('teacher-planner-task-list');
            previous?.addEventListener('click', () => changeTeacherPlannerMonth(-1));
            next?.addEventListener('click', () => changeTeacherPlannerMonth(1));
            calendar?.addEventListener('click', event => {
                const button = event.target.closest('[data-planner-date]');
                if (!button) return;
                const [year, month, day] = button.dataset.plannerDate.split('-').map(Number);
                TEACHER_PLANNER_SELECTED_DATE = new Date(year, month - 1, day);
                renderTeacherPlanner();
            });
            addButton?.addEventListener('click', () => {
                if (!form) return;
                form.classList.toggle('hidden');
                if (!form.classList.contains('hidden')) {
                    form.elements.due_date.value = teacherPlannerDateKey(TEACHER_PLANNER_SELECTED_DATE);
                    form.elements.title.focus();
                }
            });
            cancelButton?.addEventListener('click', () => {
                form?.reset();
                form?.classList.add('hidden');
            });
            form?.addEventListener('submit', saveTeacherPlannerTask);
            taskList?.addEventListener('change', event => {
                const checkbox = event.target.closest('[data-planner-task-toggle]');
                if (checkbox) updateTeacherPlannerTask(checkbox.dataset.plannerTaskToggle, 'toggle', 'completed');
            });
            taskList?.addEventListener('click', event => {
                const button = event.target.closest('[data-planner-task-delete]');
                if (button) updateTeacherPlannerTask(button.dataset.plannerTaskDelete, 'delete');
            });
        }

        function changeTeacherPlannerMonth(offset) {
            TEACHER_PLANNER_MONTH = new Date(TEACHER_PLANNER_MONTH.getFullYear(), TEACHER_PLANNER_MONTH.getMonth() + offset, 1);
            TEACHER_PLANNER_SELECTED_DATE = new Date(TEACHER_PLANNER_MONTH.getFullYear(), TEACHER_PLANNER_MONTH.getMonth(), 1);
            loadTeacherPlanner();
        }

        async function saveTeacherPlannerTask(event) {
            event.preventDefault();
            const form = document.getElementById('teacher-planner-task-form');
            const status = document.getElementById('teacher-planner-task-status');
            if (!form || !status) return;
            const data = new FormData(form);
            data.append('action', 'save');
            status.classList.remove('sr-only');
            status.textContent = 'Saving task…';
            try {
                const response = await fetch(appUrl('api/teacher-planner.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Task could not be saved.');
                form.reset();
                form.classList.add('hidden');
                status.textContent = result.message;
                await loadTeacherPlanner();
            } catch (error) {
                status.textContent = error instanceof Error ? error.message : 'Task could not be saved.';
            }
        }

        async function updateTeacherPlannerTask(taskId, action, statusValue = '') {
            const status = document.getElementById('teacher-planner-task-status');
            const data = new FormData();
            data.append('action', action);
            data.append('task_id', String(taskId));
            if (statusValue) data.append('status', statusValue);
            try {
                const response = await fetch(appUrl('api/teacher-planner.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Planner task could not be updated.');
                if (status) {
                    status.classList.remove('sr-only');
                    status.textContent = result.message;
                }
                await loadTeacherPlanner();
            } catch (error) {
                if (status) {
                    status.classList.remove('sr-only');
                    status.textContent = error instanceof Error ? error.message : 'Planner task could not be updated.';
                }
                renderTeacherPlanner();
            }
        }

        function openTeacherOverviewClass(className, subject, action) {
            const year = document.getElementById('teacher-overview-year')?.value || String(new Date().getFullYear());
            const term = document.getElementById('teacher-overview-term')?.value || '1';
            if (action === 'marks') {
                const form = document.getElementById('class-report-form');
                if (!form) return;
                form.querySelector('[name="year"]').value = year;
                form.querySelector('[name="term"]').value = term;
                form.querySelector('[name="class_name"]').value = className;
                if (subject) changeActiveTeacherSubject(subject);
                switchTab('my-class');
                return;
            }

            document.getElementById('class-list-year').value = year;
            document.getElementById('class-list-term').value = term;
            PENDING_TEACHER_CLASS_FILTER = className;
            if (subject) changeActiveTeacherSubject(subject);
            switchTab('class-list');
        }

        async function loadClassReports() {
            if (currentRole !== 'teacher') return;
            const body = document.getElementById('class-reports-body');
            if (!body) return;
            const requestId = ++classRosterRequestId;
            CLASS_ROSTER_LOAD_ERROR = 'Loading students…';
            renderSavedClassRoster();
            try {
                const year = document.querySelector('#class-report-form [name="year"]')?.value || new Date().getFullYear();
                const subjectParam = typeof ACTIVE_TEACHER_SUBJECT === 'string' && ACTIVE_TEACHER_SUBJECT ? `&subject=${encodeURIComponent(ACTIVE_TEACHER_SUBJECT)}` : '';
                const response = await fetch(appUrl(`api/class-reports.php?year=${encodeURIComponent(year)}${subjectParam}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Class reports could not be loaded.');
                if (requestId !== classRosterRequestId) return;
                SAVED_CLASS_ROSTER = Array.isArray(result.roster) ? result.roster : [];
                CLASS_ROSTER_LOAD_ERROR = '';
                renderSavedClassRoster();
                const markRows = Array.isArray(result.student_marks) ? result.student_marks : [];
                const studentAggregates = Array.isArray(result.student_aggregates) ? result.student_aggregates : [];
                const classAggregates = Array.isArray(result.class_aggregates) ? result.class_aggregates : [];
                const summary = document.getElementById('class-assessment-summary');
                if (summary) {
                    const totalMarks = markRows.length;
                    const testAverages = studentAggregates.filter(item => item.test_average !== null);
                    const latestClass = classAggregates[0];
                    summary.innerHTML = `
                        <div class="rounded-lg border border-slate-200 bg-white p-4"><span class="text-[11px] font-semibold text-slate-500">Marks entered</span><div class="mt-1 text-xl font-bold text-ame-navy">${totalMarks}</div></div>
                        <div class="rounded-lg border border-slate-200 bg-white p-4"><span class="text-[11px] font-semibold text-slate-500">Test averages ready</span><div class="mt-1 text-xl font-bold text-ame-navy">${testAverages.length}</div></div>
                        <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-4"><span class="text-[11px] font-semibold text-emerald-700">Class aggregate</span><div class="mt-1 text-xl font-bold text-ame-green">${latestClass ? `${latestClass.class_average}%` : 'Awaiting marks'}</div></div>`;
                }
                if (markRows.length) {
                    const normalizeStudentValue = value => String(value || '').trim().replace(/\s+/g, ' ').toLocaleLowerCase();
                    const groupedMarks = new Map();
                    markRows.forEach(mark => {
                        const normalizedName = normalizeStudentValue(mark.student_name);
                        const normalizedClass = normalizeStudentValue(mark.class_name);
                        const rosterMatches = SAVED_CLASS_ROSTER.filter(student =>
                            normalizeStudentValue(student.student_name) === normalizedName
                            && normalizeStudentValue(student.class_name) === normalizedClass
                        );
                        const studentIds = [...new Set(rosterMatches.map(student => Number(student.student_id || 0)).filter(id => id > 0))];
                        const studentNumbers = [...new Set(rosterMatches.map(student => String(student.student_number || '').trim()).filter(Boolean))];
                        const identity = studentIds.length === 1
                            ? `id:${studentIds[0]}`
                            : (studentNumbers.length === 1 ? `number:${studentNumbers[0]}` : `name:${normalizedName}|class:${normalizedClass}`);
                        if (!groupedMarks.has(identity)) {
                            groupedMarks.set(identity, {
                                studentName: mark.student_name,
                                studentNumber: studentNumbers.length === 1 ? studentNumbers[0] : '',
                                marks: [],
                            });
                        }
                        groupedMarks.get(identity).marks.push(mark);
                    });
                    SUBMITTED_MARK_GROUPS = [...groupedMarks.values()].sort((a, b) =>
                        normalizeStudentValue(a.studentName).localeCompare(normalizeStudentValue(b.studentName))
                    );
                    body.innerHTML = SUBMITTED_MARK_GROUPS.map((group, index) => {
                        const sortedMarks = [...group.marks].sort((a, b) =>
                            Number(b.academic_year) - Number(a.academic_year)
                            || Number(b.term) - Number(a.term)
                            || String(b.submitted_at || '').localeCompare(String(a.submitted_at || ''))
                            || Number(b.assessment_number) - Number(a.assessment_number)
                        );
                        const latest = sortedMarks[0];
                        const average = group.marks.reduce((total, mark) => total + Number(mark.mark), 0) / group.marks.length;
                        const years = [...new Set(group.marks.map(mark => String(mark.academic_year)))].sort();
                        const terms = [...new Set(group.marks.map(mark => Number(mark.term)))].sort((a, b) => a - b);
                        const classes = [...new Set(group.marks.map(mark => mark.class_name).filter(Boolean))].sort();
                        const detailsId = `submitted-mark-history-row-${index}`;
                        const panelId = `submitted-mark-history-panel-${index}`;
                        return `
                            <tr class="hover:bg-slate-50">
                                <td class="px-4 py-3">${escapeHTML(years.join(', '))}</td>
                                <td class="px-4 py-3">${terms.map(term => `Term ${term}`).join(', ')}</td>
                                <td class="px-4 py-3">${escapeHTML(classes.join(', ') || '—')}</td>
                                <td class="px-4 py-3">${escapeHTML([...new Set(group.marks.map(mark => mark.subject).filter(Boolean))].sort().join(', ') || '—')}</td>
                                <td class="px-4 py-3">${group.marks.length}</td>
                                <td class="px-4 py-3">
                                    <button type="button" aria-expanded="false" aria-controls="${detailsId}" onclick="toggleSubmittedMarkHistory(this, ${index})" class="text-left font-semibold text-ame-navy underline decoration-dotted underline-offset-2 hover:text-ame-green focus:outline-none focus:ring-2 focus:ring-emerald-500">
                                        ${escapeHTML(group.studentName)}
                                        ${group.studentNumber ? `<span class="ml-1 text-[10px] font-normal text-slate-500">${escapeHTML(group.studentNumber)}</span>` : ''}
                                        <span data-history-toggle-label class="ml-1 text-[10px] font-normal text-emerald-700">Expand history</span>
                                    </button>
                                </td>
                                <td class="px-4 py-3 text-right font-mono font-bold">${Number(latest.mark)}%</td>
                                <td class="px-4 py-3 text-right font-mono font-bold">${average.toFixed(1)}%</td>
                            </tr>
                            <tr id="${detailsId}" class="hidden bg-slate-50">
                                <td colspan="8" class="px-4 py-3">
                                    <div id="${panelId}" role="region" aria-label="Assessment history for ${escapeHTML(group.studentName)}" class="rounded-lg"></div>
                                </td>
                            </tr>`;
                    }).join('');
                    return;
                }
                SUBMITTED_MARK_GROUPS = [];
                const reports = Array.isArray(result.reports) ? result.reports : [];
                body.innerHTML = reports.length ? reports.map(report => `<tr><td class="px-4 py-3">${escapeHTML(report.academic_year)}</td><td class="px-4 py-3">Term ${Number(report.term)}</td><td class="px-4 py-3">${escapeHTML(report.class_name)}</td><td class="px-4 py-3">${escapeHTML(report.subject || report.teacher_subject || '—')}</td><td class="px-4 py-3">${Number(report.student_count)} students</td><td class="px-4 py-3">Class report</td><td class="px-4 py-3 text-right">—</td><td class="px-4 py-3 text-right">—</td></tr>`).join('') : '<tr><td colspan="8" class="px-4 py-4 text-slate-500">No class records submitted for this year.</td></tr>';
            } catch (error) {
                if (requestId !== classRosterRequestId) return;
                SUBMITTED_MARK_GROUPS = [];
                CLASS_ROSTER_LOAD_ERROR = error.message || 'The class student list could not be loaded.';
                renderSavedClassRoster();
                body.innerHTML = `<tr><td colspan="8" class="px-4 py-4 text-rose-700">${escapeHTML(error.message)}</td></tr>`;
            }
        }

        async function toggleSubmittedMarkHistory(button, groupIndex) {
            const group = SUBMITTED_MARK_GROUPS[groupIndex];
            const details = document.getElementById(`submitted-mark-history-row-${groupIndex}`);
            const panel = document.getElementById(`submitted-mark-history-panel-${groupIndex}`);
            if (!group || !details || !panel) return;
            const expanded = button.getAttribute('aria-expanded') === 'true';
            button.setAttribute('aria-expanded', String(!expanded));
            const toggleLabel = button.querySelector('[data-history-toggle-label]');
            if (toggleLabel) toggleLabel.textContent = expanded ? 'Expand history' : 'Hide history';
            details.classList.toggle('hidden', expanded);
            if (expanded || panel.dataset.loaded === 'true' || panel.dataset.loading === 'true') return;

            panel.dataset.loading = 'true';
            panel.innerHTML = '<div class="rounded-lg border border-slate-200 bg-white px-4 py-3 text-xs text-slate-600">Loading student history…</div>';
            try {
                const year = document.querySelector('#class-report-form [name="year"]')?.value || new Date().getFullYear();
                const classes = [...new Set(group.marks.map(mark => mark.class_name).filter(Boolean))];
                const histories = await Promise.all(classes.map(async className => {
                    const params = new URLSearchParams({ year: String(year), class_name: className, student_name: group.studentName });
                    if (group.studentId) params.set('student_id', String(group.studentId));
                    const response = await fetch(appUrl(`api/student-history.php?${params}`));
                    const result = await response.json();
                    if (!response.ok || !result.success) throw new Error(result.message || `History for ${className} could not be loaded.`);
                    return result;
                }));
                const attendanceCounts = { present: 0, absent: 0, late: 0, excused: 0 };
                histories.forEach(history => {
                    Object.keys(attendanceCounts).forEach(status => {
                        attendanceCounts[status] += Number(history.attendance_counts?.[status] || 0);
                    });
                });
                const marks = histories.flatMap(history => history.marks || []).sort((a, b) =>
                    Number(b.academic_year) - Number(a.academic_year)
                    || Number(b.term) - Number(a.term)
                    || String(a.subject || '').localeCompare(String(b.subject || ''))
                    || Number(b.assessment_number) - Number(a.assessment_number)
                );
                const attendance = histories.flatMap(history => history.attendance || []);
                renderStudentHistory(panel, {
                    student_name: group.studentName,
                    class_name: classes.join(', '),
                    subject: [...new Set(marks.map(mark => mark.subject).filter(Boolean))].sort().join(', '),
                    marks,
                    attendance,
                    attendance_counts: attendanceCounts,
                });
                panel.dataset.loaded = 'true';
            } catch (error) {
                panel.innerHTML = `<div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-700">Student history could not be loaded: ${escapeHTML(error.message)}</div>`;
            } finally {
                panel.dataset.loading = 'false';
            }
        }

        async function submitClassReport(event) {
            event.preventDefault();
            const form = document.getElementById('class-report-form');
            const data = new FormData(form);
            if (typeof ACTIVE_TEACHER_SUBJECT === 'string' && ACTIVE_TEACHER_SUBJECT) data.append('active_subject', ACTIVE_TEACHER_SUBJECT);
            const status = document.getElementById('class-report-status');
            const studentRows = Array.from(form.querySelectorAll('[name="student_names[]"]')).map(input => {
                const row = input.closest('div.grid');
                return {
                    name: input.value.trim(),
                    number: row?.querySelector('[name="student_numbers[]"]')?.value.trim() || '',
                    mark: row?.querySelector('[name="marks[]"]')?.value.trim() || ''
                };
            }).filter(row => row.name);
            if (studentRows.length === 0) {
                status.textContent = 'Select a student from the class register or add a new student before saving marks.';
                return;
            }
            if (studentRows.length > 0) {
                data.delete('student_count');
                data.delete('student_names[]');
                data.delete('student_numbers[]');
                data.delete('roster_names[]');
                data.delete('roster_student_numbers[]');
                data.delete('marks[]');
                data.append('student_count', String(studentRows.length));
                studentRows.forEach(row => data.append('student_names[]', row.name));
                studentRows.forEach(row => data.append('student_numbers[]', row.number));
                studentRows.forEach(row => data.append('roster_names[]', row.name));
                studentRows.forEach(row => data.append('roster_student_numbers[]', row.number));
                studentRows.forEach(row => data.append('marks[]', row.mark));
            }
            status.textContent = 'Saving class record…';
            try {
                const response = await fetch(appUrl('api/class-reports.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Class record could not be saved.');
                status.textContent = result.message;
                form.querySelector('[name="class_name"]').value = '';
                const rosterSearch = document.getElementById('student-roster-search');
                if (rosterSearch) rosterSearch.value = '';
                clearSelectedStudentHistory();
                const currentRows = document.getElementById('student-mark-rows');
                if (currentRows) {
                    currentRows.innerHTML = '';
                }
                updateTeacherStudentCount();
                loadClassReports();
                loadTeacherClassList();
            } catch (error) {
                status.textContent = error.message;
            }
        }

        async function resetManagedUserPassword(userId) {
            if (!window.confirm('Reset this account password? The user will need to set a new personal password at next sign-in.')) return;
            const data = new FormData();
            data.append('action', 'reset_password');
            data.append('user_id', String(userId));
            await submitManagedUserAction(data);
            loadManagedUsers();
        }

        async function submitManagedUserAction(formData) {
            const resultPanel = document.getElementById('managed-user-result');
            resultPanel.classList.remove('hidden');
            resultPanel.dataset.success = 'false';
            resultPanel.textContent = 'Saving account changes…';
            try {
                const response = await fetch(appUrl('api/users.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: formData
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Account change failed.');
                resultPanel.dataset.success = 'true';
                resultPanel.innerHTML = `<strong>${escapeHTML(result.message)}</strong><div class="mt-2">Temporary password: <code class="rounded bg-white px-2 py-1 font-mono font-bold select-all">${escapeHTML(result.temporaryPassword)}</code></div><p class="mt-2">Share this credential directly and securely. It will not be shown again.</p>`;
            } catch (error) {

                resultPanel.textContent = error.message || 'Account change failed.';
            }
        }

        function getSchoolById(id) {
            return SCHOOLS.find(s => s.id === id) || SCHOOLS[0];
        }

        function escapeHTML(value) {
            return String(value ?? '').replace(/[&<>"']/g, character => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
            })[character]);
        }

        function getScopedSchools() {
            if (currentSchoolFilter === 'ALL') return SCHOOLS;
            return SCHOOLS.filter(s => s.id === currentSchoolFilter || s.code === currentSchoolFilter);
        }

        function getReportSchoolCode() {
            const financeSchool = document.getElementById('finance-school-filter');
            if (CURRENT_USER.isAdmin && financeSchool && financeSchool.value !== 'ALL') return financeSchool.value;
            if (CURRENT_USER.isAdmin && currentSchoolFilter !== 'ALL') {
                return SCHOOLS.find(school => school.id === currentSchoolFilter)?.code || 'ALL';
            }
            return CURRENT_USER.isAdmin ? 'ALL' : CURRENT_USER.schoolCode;
        }

        function toggleFinancePeriodInputs() {
            const period = document.getElementById('finance-period-filter')?.value || 'year';
            document.getElementById('finance-month-wrap')?.classList.toggle('hidden', period !== 'month');
            document.getElementById('finance-term-wrap')?.classList.toggle('hidden', period !== 'term');
        }

        function setFinanceReportDate(dateValue) {
            const dateMatch = /^(\d{4})-(\d{2})-\d{2}$/.exec(dateValue);
            if (!dateMatch) return;

            const yearSelect = document.getElementById('finance-year-filter');
            const year = dateMatch[1];
            if (yearSelect) {
                if (!Array.from(yearSelect.options).some(option => option.value === year)) {
                    const yearOption = document.createElement('option');
                    yearOption.value = year;
                    yearOption.textContent = year;
                    yearSelect.insertBefore(yearOption, yearSelect.options[0] || null);
                }
                yearSelect.value = year;
            }

            const periodSelect = document.getElementById('finance-period-filter');
            if (periodSelect) periodSelect.value = 'month';
            const monthSelect = document.getElementById('finance-month-filter');
            if (monthSelect) monthSelect.value = String(Number(dateMatch[2]));
            toggleFinancePeriodInputs();
        }

        function initializeFinancePeriod() {
            const today = new Date();
            const year = today.getFullYear();
            const month = String(today.getMonth() + 1).padStart(2, '0');
            setFinanceReportDate(`${year}-${month}-01`);
        }

        async function loadFinanceReport() {
            const body = document.getElementById('finance-transactions-body');
            if (!body) return;
            const params = new URLSearchParams({
                type: 'finance',
                year: document.getElementById('finance-year-filter').value,
                period: document.getElementById('finance-period-filter').value,
                month: document.getElementById('finance-month-filter').value,
                term: document.getElementById('finance-term-filter').value,
                school: getReportSchoolCode()
            });
            body.innerHTML = '<tr><td colspan="6" class="px-4 py-4 text-slate-500">Loading transactions…</td></tr>';
            try {
                const response = await fetch(appUrl(`api/report.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Finance report could not be loaded.');
                body.innerHTML = result.rows.length ? result.rows.map(row => `
                    <tr><td class="px-4 py-3 whitespace-nowrap">${escapeHTML(row.transaction_date)}</td><td class="px-4 py-3">${escapeHTML(row.school)}</td><td class="px-4 py-3"><span class="rounded-full px-2 py-1 text-[10px] font-bold ${row.transaction_type === 'expenditure' ? 'bg-rose-50 text-rose-800' : 'bg-emerald-50 text-emerald-800'}">${row.transaction_type === 'expenditure' ? 'Money out' : 'Money in'}</span> / ${escapeHTML(row.category)}</td><td class="px-4 py-3">${escapeHTML(row.description || 'Description not recorded')}</td><td class="px-4 py-3 text-right font-mono ${row.transaction_type === 'expenditure' ? 'text-rose-700' : 'text-emerald-700'}">${row.transaction_type === 'expenditure' ? '-' : '+'}${escapeHTML(row.currency)} ${Number(row.amount).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td><td class="px-4 py-3">${escapeHTML(row.reference_number)}</td></tr>
                `).join('') : '<tr><td colspan="6" class="px-4 py-4 text-slate-500">No transactions recorded for this period.</td></tr>';
                document.getElementById('finance-report-summary').textContent = `${result.count} transactions • Income E${Number(result.income).toLocaleString()} • Expenditure E${Number(result.expenditure).toLocaleString()}`;
                document.getElementById('fin-total-income').textContent = `E${Number(result.income).toLocaleString()}`;
                document.getElementById('fin-total-expenditure').textContent = `E${Number(result.expenditure).toLocaleString()}`;
                document.getElementById('fin-period-net').textContent = `E${(Number(result.income) - Number(result.expenditure)).toLocaleString()}`;
                document.getElementById('fin-period-count').textContent = Number(result.count).toLocaleString();
                const schoolSummaryBody = document.getElementById('finance-school-summary-body');
                if (schoolSummaryBody) {
                    const totals = Array.isArray(result.school_totals) ? result.school_totals : [];
                    schoolSummaryBody.innerHTML = totals.length ? totals.map(row => {
                        const net = Number(row.income) - Number(row.expenditure);
                        return `<tr><td class="px-4 py-3 font-semibold text-slate-700">${escapeHTML(row.school)} <span class="ml-1 text-slate-400">${escapeHTML(row.school_code)}</span></td><td class="px-4 py-3 text-right font-mono text-emerald-700">E${Number(row.income).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td><td class="px-4 py-3 text-right font-mono text-rose-700">E${Number(row.expenditure).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td><td class="px-4 py-3 text-right font-mono font-bold ${net < 0 ? 'text-rose-700' : 'text-ame-navy'}">E${net.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td></tr>`;
                    }).join('') : '<tr><td colspan="4" class="px-4 py-4 text-slate-500">No financial transactions recorded for this period.</td></tr>';
                }
            } catch (error) {
                body.innerHTML = '<tr><td colspan="6" class="px-4 py-4 text-rose-700">Finance report could not be loaded.</td></tr>';
                document.getElementById('finance-report-summary').textContent = error.message;
            }
        }

        function updateChargeTypeOptions() {
            const schoolSelect = document.getElementById('learner-charge-school');
            const typeSelect = document.getElementById('learner-charge-type');
            if (!schoolSelect || !typeSelect) return;
            const schoolCode = schoolSelect.selectedOptions[0]?.dataset.schoolCode || '';
            const highSchool = ['AME-HS-01', 'AME-HS-02'].includes(schoolCode);
            [...typeSelect.options].forEach(option => {
                option.disabled = highSchool
                    ? option.value !== 'approved_non_tuition'
                    : option.value !== 'construction_contribution';
            });
            typeSelect.value = highSchool ? 'approved_non_tuition' : 'construction_contribution';
        }

        async function createLearnerChargeSchedule(event) {
            event.preventDefault();
            const form = event.currentTarget;
            const status = document.getElementById('learner-charge-schedule-status');
            const data = new FormData(form);
            data.append('action', 'create_schedule');
            status.textContent = 'Saving draft…';
            try {
                const response = await fetch(appUrl('api/learner-finance.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'The schedule could not be saved.');
                status.textContent = result.message;
                showToast(result.message, 'success');
                document.getElementById('learner-finance-year').value = form.elements.year.value;
                form.reset();
                updateChargeTypeOptions();
                await loadLearnerFinance();
            } catch (error) {
                status.textContent = error.message || 'The schedule could not be saved.';
                showToast(status.textContent, 'error');
            }
        }

        async function loadLearnerFinance() {
            const schedulesBody = document.getElementById('learner-charge-schedules-body');
            const chargesBody = document.getElementById('learner-charges-body');
            const summary = document.getElementById('learner-finance-summary');
            if (!schedulesBody || !chargesBody || !summary) return;
            const year = document.getElementById('learner-finance-year')?.value || String(new Date().getFullYear());
            const schoolId = document.getElementById('learner-finance-school-filter')?.value || 'ALL';
            const params = new URLSearchParams({ year });
            if (CURRENT_USER.isAdmin) params.set('school_id', schoolId);
            summary.textContent = 'Loading annual schedules and learner balances…';
            try {
                const response = await fetch(appUrl(`api/learner-finance.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Learner finance could not be loaded.');
                const schedules = Array.isArray(result.schedules) ? result.schedules : [];
                const charges = Array.isArray(result.charges) ? result.charges : [];
                const admin = CURRENT_USER.isAdmin;
                const canRecord = ['PRINCIPAL', 'BURSAR'].includes(CURRENT_USER.roleCode);
                schedulesBody.innerHTML = schedules.length ? schedules.map(schedule => {
                    const category = schedule.charge_type === 'construction_contribution'
                        ? 'Optional construction contribution'
                        : 'Approved non-tuition charge';
                    let action = '';
                    if (admin && schedule.status === 'draft') {
                        action = `<button type="button" onclick="manageLearnerChargeSchedule(${Number(schedule.id)}, 'approve_schedule')" class="rounded bg-emerald-700 px-2 py-1 text-[10px] font-bold text-white">Approve &amp; apply</button>`;
                    } else if (admin && schedule.status === 'approved') {
                        action = `<button type="button" onclick="manageLearnerChargeSchedule(${Number(schedule.id)}, 'close_schedule')" class="rounded border border-slate-300 px-2 py-1 text-[10px] font-semibold text-slate-700">Close</button>`;
                    }
                    return `<tr>
                        ${admin ? `<td class="px-3 py-2 font-semibold">${escapeHTML(schedule.school_name)}</td>` : ''}
                        <td class="px-3 py-2"><div class="font-semibold">${escapeHTML(schedule.name)}</div><div class="mt-0.5 text-[10px] text-slate-500">${category}</div></td>
                        <td class="px-3 py-2">${escapeHTML(schedule.academic_year)}</td>
                        <td class="px-3 py-2 text-right font-mono">${Number(schedule.amount).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td>
                        <td class="px-3 py-2">${escapeHTML(schedule.approval_reference)}</td>
                        <td class="px-3 py-2"><span class="rounded-full px-2 py-1 text-[10px] font-bold ${schedule.status === 'approved' ? 'bg-emerald-50 text-emerald-800' : schedule.status === 'closed' ? 'bg-slate-100 text-slate-700' : 'bg-amber-50 text-amber-800'}">${escapeHTML(schedule.status)}</span><div class="mt-1 text-[10px] text-slate-500">${Number(schedule.learner_count).toLocaleString()} learner(s)</div></td>
                        ${admin ? `<td class="px-3 py-2">${action || '—'}</td>` : ''}
                    </tr>`;
                }).join('') : `<tr><td colspan="${admin ? 7 : 5}" class="px-3 py-4 text-slate-500">No charge schedules are configured for ${escapeHTML(year)}. Tuition is not preconfigured.</td></tr>`;

                chargesBody.innerHTML = charges.length ? charges.map(charge => {
                    const optional = charge.charge_type === 'construction_contribution';
                    const paymentControl = canRecord && Number(charge.balance) > 0 && charge.schedule_status === 'approved'
                        ? `<div class="flex min-w-[250px] flex-wrap items-center gap-1">
                                <input data-payment-amount="${Number(charge.charge_id)}" type="number" min="0.01" max="${Number(charge.balance).toFixed(2)}" step="0.01" placeholder="Amount" class="w-24 rounded border border-slate-300 px-2 py-1">
                                <input data-payment-reference="${Number(charge.charge_id)}" maxlength="100" placeholder="Reference (optional)" class="w-36 rounded border border-slate-300 px-2 py-1">
                                <select data-payment-channel="${Number(charge.charge_id)}" class="rounded border border-slate-300 bg-white px-2 py-1"><option>School Bursar Receipt</option><option>MoMo / Mobile Money</option><option>Standard Bank EFT</option></select>
                                <button type="button" onclick="recordLearnerChargePayment(${Number(charge.charge_id)})" class="rounded bg-ame-green px-2 py-1 text-[10px] font-bold text-white">Record</button>
                            </div>`
                        : canRecord && Number(charge.balance) <= 0
                            ? '<span class="text-emerald-700">Target met</span>'
                            : canRecord && charge.schedule_status !== 'approved'
                                ? '<span class="text-slate-500">Schedule closed</span>'
                                : '';
                    const payments = Array.isArray(charge.payments) ? charge.payments : [];
                    const paymentHistory = payments.length
                            ? `<details class="mt-1 text-[10px] text-slate-500"><summary class="cursor-pointer">${payments.length} receipt(s)</summary><div class="mt-1 space-y-1">${payments.map(payment => `<div>${escapeHTML(payment.transaction_date)} · ${Number(payment.amount).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} · ${escapeHTML(payment.payment_channel)} · REC-${Number(payment.transaction_id)}${payment.reference_number ? ` · Ref ${escapeHTML(payment.reference_number)}` : ''}</div>`).join('')}</div></details>`
                            : '<div class="mt-1 text-[10px] text-slate-400">No payments recorded</div>';
                    return `<tr>
                        ${admin ? `<td class="px-3 py-2">${escapeHTML(charge.school_name)}</td>` : ''}
                        <td class="px-3 py-2"><div class="font-semibold">${escapeHTML(charge.student_name)}</div><div class="text-[10px] text-slate-500">${escapeHTML(charge.student_number)}</div></td>
                        <td class="px-3 py-2"><div class="font-semibold">${escapeHTML(charge.charge_name)}</div><div class="mt-0.5 text-[10px] ${optional ? 'text-amber-700' : 'text-slate-500'}">${optional ? 'Optional contribution target · not a required fee' : 'Approved non-tuition charge'}</div></td>
                        <td class="px-3 py-2 text-right font-mono">${Number(charge.amount_due).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td>
                        <td class="px-3 py-2 text-right font-mono">${Number(charge.amount_paid).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}${paymentHistory}</td>
                        <td class="px-3 py-2 text-right font-mono">${Number(charge.balance).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td>
                        ${canRecord ? `<td class="px-3 py-2">${paymentControl}</td>` : ''}
                    </tr>`;
                }).join('') : `<tr><td colspan="${admin ? 6 : (canRecord ? 7 : 6)}" class="px-3 py-4 text-slate-500">No approved learner charges or construction contribution targets exist for ${escapeHTML(year)}.</td></tr>`;
                summary.textContent = `${schedules.length} schedule(s) · ${charges.length} learner balance(s) · ${year}`;
            } catch (error) {
                const message = error instanceof Error ? error.message : 'Learner finance could not be loaded.';
                summary.textContent = message;
                schedulesBody.innerHTML = `<tr><td colspan="${CURRENT_USER.isAdmin ? 7 : 5}" class="px-3 py-4 text-rose-700">${escapeHTML(message)}</td></tr>`;
                chargesBody.innerHTML = `<tr><td colspan="${CURRENT_USER.isAdmin ? 6 : (['PRINCIPAL', 'BURSAR'].includes(CURRENT_USER.roleCode) ? 7 : 6)}" class="px-3 py-4 text-rose-700">${escapeHTML(message)}</td></tr>`;
            }
        }

        async function manageLearnerChargeSchedule(scheduleId, action) {
            const prompt = action === 'approve_schedule'
                ? 'Approve this annual schedule and apply it to all active learners at that school?'
                : 'Close this schedule? Existing balances will remain visible, but further payments will stop.';
            if (!window.confirm(prompt)) return;
            const data = new FormData();
            data.append('action', action);
            data.append('schedule_id', String(scheduleId));
            try {
                const response = await fetch(appUrl('api/learner-finance.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'The schedule could not be updated.');
                showToast(result.message, 'success');
                await loadLearnerFinance();
            } catch (error) {
                showToast(error.message || 'The schedule could not be updated.', 'error');
            }
        }

        async function recordLearnerChargePayment(chargeId) {
            const amount = document.querySelector(`[data-payment-amount="${chargeId}"]`)?.value || '';
            const channel = document.querySelector(`[data-payment-channel="${chargeId}"]`)?.value || '';
            const data = new FormData();
            data.append('action', 'record_payment');
            data.append('charge_id', String(chargeId));
            data.append('amount', amount);
            data.append('channel', channel);
            data.append('reference', document.querySelector(`[data-payment-reference="${chargeId}"]`)?.value.trim() || '');
            const today = new Date();
            data.append('transaction_date', new Date(today.getTime() - today.getTimezoneOffset() * 60000).toISOString().slice(0, 10));
            try {
                const response = await fetch(appUrl('api/learner-finance.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Payment could not be recorded.');
                showToast(`${result.message} Receipt ${result.receipt_number}.`, 'success');
                await Promise.all([loadLearnerFinance(), loadFinanceReport()]);
            } catch (error) {
                showToast(error.message || 'Payment could not be recorded.', 'error');
            }
        }

        async function loadAdminReceiptHistory() {
            const body = document.getElementById('admin-receipt-history-body');
            const summary = document.getElementById('admin-receipt-history-summary');
            if (!CURRENT_USER.isAdmin || !body || !summary) return;

            const schoolCode = document.querySelector('[id="finance-school-filter"]')?.value || 'ALL';
            const params = new URLSearchParams({ type: 'receipt_history', school: schoolCode });
            body.innerHTML = '<tr><td colspan="8" class="px-4 py-5 text-slate-500">Loading recorded receipts…</td></tr>';
            summary.textContent = 'Loading recorded receipts…';
            try {
                const response = await fetch(appUrl(`api/report.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Recorded receipts could not be loaded.');

                const rows = Array.isArray(result.rows) ? result.rows : [];
                body.innerHTML = rows.length ? rows.map(row => `
                    <tr class="hover:bg-slate-50">
                        <td class="whitespace-nowrap px-4 py-3">${escapeHTML(row.transaction_date)}</td>
                        <td class="px-4 py-3 font-semibold text-slate-700">${escapeHTML(row.school)}</td>
                        <td class="px-4 py-3"><span class="rounded-full ${row.receipt_type === 'School Levy' ? 'bg-emerald-50 text-emerald-800' : 'bg-sky-50 text-sky-800'} px-2 py-1 text-[10px] font-bold">${escapeHTML(row.receipt_type)}</span></td>
                        <td class="max-w-xs px-4 py-3">${escapeHTML(row.description || 'Description not recorded')}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right font-mono font-semibold tabular-nums">${escapeHTML(row.currency || 'SZL')} ${Number(row.amount).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td>
                        <td class="px-4 py-3">${escapeHTML(row.reference_number || '—')}</td>
                        <td class="px-4 py-3">${escapeHTML(row.payment_channel || 'Not recorded')}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-slate-500">${escapeHTML(row.recorded_at || '—')}</td>
                    </tr>
                `).join('') : '<tr><td colspan="8" class="px-4 py-5 text-slate-500">No fee or levy receipts have been recorded for this school scope.</td></tr>';
                summary.textContent = `${Number(result.count).toLocaleString()} receipts · School Levy E${Number(result.levy_total).toLocaleString()} · School Fees E${Number(result.school_fees_total).toLocaleString()}`;
            } catch (error) {
                const message = error instanceof Error ? error.message : 'Recorded receipts could not be loaded.';
                summary.textContent = message;
                body.innerHTML = `<tr><td colspan="8" class="px-4 py-5 text-rose-700">${escapeHTML(message)}</td></tr>`;
            }
        }

        async function loadBursarReceiptHistory() {
            const body = document.getElementById('bursar-receipt-history-body');
            const summary = document.getElementById('bursar-receipt-history-summary');
            if (!body || !summary) return;

            body.innerHTML = '<tr><td colspan="8" class="px-4 py-5 text-slate-500">Loading saved receipts…</td></tr>';
            summary.textContent = 'Loading saved receipts…';
            try {
                const response = await fetch(appUrl('api/report.php?type=receipt_history'));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Receipt history could not be loaded.');

                body.innerHTML = result.rows.length ? result.rows.map(row => `
                    <tr class="hover:bg-slate-50">
                        <td class="whitespace-nowrap px-4 py-3">${escapeHTML(row.transaction_date)}</td>
                        <td class="px-4 py-3 font-semibold text-slate-700">${escapeHTML(row.school)}</td>
                        <td class="px-4 py-3"><span class="rounded-full ${row.receipt_type === 'School Levy' ? 'bg-emerald-50 text-emerald-800' : 'bg-sky-50 text-sky-800'} px-2 py-1 text-[10px] font-bold">${escapeHTML(row.receipt_type)}</span></td>
                        <td class="px-4 py-3">${escapeHTML(row.payment_channel || 'Not available')}</td>
                        <td class="max-w-xs px-4 py-3">${escapeHTML(row.description || 'Description not recorded')}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right font-mono font-semibold tabular-nums">${escapeHTML(row.currency)} ${Number(row.amount).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td>
                        <td class="px-4 py-3">${escapeHTML(row.reference_number || '-')}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-slate-500">${escapeHTML(row.recorded_at || '-')}</td>
                    </tr>
                `).join('') : '<tr><td colspan="8" class="px-4 py-5 text-slate-500">No fee or levy receipts have been recorded for this school.</td></tr>';
                summary.textContent = `${Number(result.count).toLocaleString()} receipts · School Levy E${Number(result.levy_total).toLocaleString()} · School Fees E${Number(result.school_fees_total).toLocaleString()}`;
            } catch (error) {
                const message = error instanceof Error ? error.message : 'Receipt history could not be loaded.';
                body.innerHTML = `<tr><td colspan="8" class="px-4 py-5 text-rose-700">${escapeHTML(message)}</td></tr>`;
                summary.textContent = 'Receipt history could not be loaded.';
            }
        }

        function downloadFinanceReport() {
            const params = new URLSearchParams({
                type: 'finance', format: 'csv',
                year: document.getElementById('finance-year-filter').value,
                period: document.getElementById('finance-period-filter').value,
                month: document.getElementById('finance-month-filter').value,
                term: document.getElementById('finance-term-filter').value,
                school: getReportSchoolCode()
            });
            window.location.href = appUrl(`api/report.php?${params}`);
        }

        function downloadEnrolmentReport() {
            const year = document.getElementById('enrolment-year-filter')?.value || CURRENT_ACADEMIC_YEAR;
            const grade = document.getElementById('student-grade-filter')?.value ?? '';
            if (CURRENT_USER.roleCode === 'PRINCIPAL' && !grade) {
                showToast('Choose a form/class or select View all before downloading enrolment records.', 'error');
                return;
            }
            const params = new URLSearchParams({
                type: 'enrolment', format: 'csv',
                year,
                term: document.getElementById('enrolment-term-filter').value,
                school: CURRENT_USER.isAdmin
                    ? (document.getElementById('student-school-filter')?.value || 'ALL')
                    : CURRENT_USER.schoolCode
            });
            if (grade && grade !== 'ALL') params.set('grade', grade);
            window.location.href = appUrl(`api/report.php?${params}`);
        }

        // 5. UPDATE KPIS & CHARTS
        function updateKPIs() {
            const scoped = getScopedSchools();
            const enrolment = scoped.reduce((acc, s) => acc + s.enrolment, 0);
            const teachers = scoped.reduce((acc, s) => acc + s.teachers, 0);
            const classrooms = scoped.reduce((acc, s) => acc + s.classrooms, 0);
            const levyExp = scoped.reduce((acc, s) => acc + s.levyExpected, 0);
            const levyCol = scoped.reduce((acc, s) => acc + s.levyCollected, 0);
            const levyPct = levyExp > 0 ? ((levyCol / levyExp) * 100).toFixed(1) : null;

            document.getElementById('kpi-enrolment').textContent = enrolment.toLocaleString();
            document.getElementById('kpi-teachers').textContent = teachers.toLocaleString();
            document.getElementById('kpi-infra-val').textContent = classrooms.toLocaleString();

            if (currentSchoolFilter === 'ALL') {
                document.getElementById('dash-heading').textContent = 'AME Schools Board Overview';
                document.getElementById('dash-subheading').textContent = 'Network-wide indicators and school comparisons.';
                document.getElementById('kpi-enrolment-foot').textContent = 'Across all registered AME institutions';
                const ratio = teachers > 0 ? `${Math.round(enrolment / teachers)}:1 Avg Ratio` : 'N/A Avg Ratio';
                document.getElementById('kpi-ratio-badge').textContent = ratio;
                document.getElementById('kpi-infra-foot').textContent = 'Registered facilities across active schools';
                document.getElementById('kpi-classrooms-badge').textContent = 'Network total';
            } else {
                const s = scoped[0] || SCHOOLS.find(school => school.code === CURRENT_USER.schoolCode);
                if (!s) return;
                document.getElementById('dash-heading').textContent = `${s.name} Overview`;
                document.getElementById('dash-subheading').textContent = currentRole === 'principal'
                    ? 'Key indicators and priority actions for your school.'
                    : `Overview for ${s.name}.`;
                document.getElementById('kpi-enrolment-foot').textContent = 'Enrolled learners this academic year';
                document.getElementById('kpi-ratio-badge').textContent = `${s.ratio} Ratio`;
                document.getElementById('kpi-infra-foot').textContent = 'Classrooms recorded for this school';
                document.getElementById('kpi-classrooms-badge').textContent = 'School total';
            }

            // Financial KPI
            document.getElementById('kpi-levy-val').textContent = `E${levyCol.toLocaleString()}`;
            document.getElementById('kpi-levy-pct').textContent = levyPct === null ? '—' : `${levyPct}%`;
            document.getElementById('kpi-levy-target').textContent = levyPct === null ? 'Target not set' : `Target: E${levyExp.toLocaleString()}`;
            document.getElementById('kpi-levy-progress').classList.toggle('hidden', levyPct === null);
            document.getElementById('kpi-levy-bar').style.width = levyPct === null ? '0%' : `${Math.min(100, Number(levyPct))}%`;

            // Update Chart Highlights
            const chartSchools = currentRole === 'system_admin' ? SCHOOLS : getScopedSchools();
            if (enrolmentChart) {
                enrolmentChart.data.labels = chartSchools.map(s => s.name.replace(' AME ', ' '));
                enrolmentChart.data.datasets[0].data = chartSchools.map(s => s.enrolment);
                enrolmentChart.data.datasets[1].data = chartSchools.map(s => s.classrooms * 35);
                enrolmentChart.data.datasets[0].backgroundColor = chartSchools.map(s =>
                    (currentSchoolFilter === 'ALL' || s.id === currentSchoolFilter) ? '#0B5D3B' : 'rgba(11, 93, 59, 0.18)'
                );
                enrolmentChart.update();
            }
            if (levyChart) {
                levyChart.data.labels = chartSchools.map(s => s.name.replace(' AME ', ' ').replace(' Primary', '').replace(' School', ''));
                levyChart.data.datasets[0].data = chartSchools.map(s => s.levyCollected);
                levyChart.data.datasets[1].data = chartSchools.map(s => s.levyExpected);
                levyChart.data.datasets[0].backgroundColor = chartSchools.map(s =>
                    (currentSchoolFilter === 'ALL' || s.id === currentSchoolFilter) ? '#0A2540' : 'rgba(10, 37, 64, 0.18)'
                );
                levyChart.update();
            }
        }

        function initCharts() {
            const chartSchools = currentRole === 'system_admin' ? SCHOOLS : getScopedSchools();
            const ctx1 = document.getElementById('enrolmentChart').getContext('2d');
            enrolmentChart = new Chart(ctx1, {
                type: 'bar',
                data: {
                    labels: chartSchools.map(s => s.name.replace(' AME ', ' ')),
                    datasets: [
                        {
                            label: 'Enrolled Learners (2026)',
                            data: chartSchools.map(s => s.enrolment),
                            backgroundColor: '#0B5D3B',
                            borderRadius: 5,
                            barPercentage: 0.65
                        },
                        {
                            label: 'Classroom Capacity (35/room)',
                            data: chartSchools.map(s => s.classrooms * 35),
                            backgroundColor: '#CBD5E1',
                            borderRadius: 5,
                            barPercentage: 0.65
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11, family: 'Inter' } } }
                    },
                    scales: {
                        y: { beginAtZero: true, grid: { color: '#F1F5F9' }, ticks: { font: { size: 11 } } },
                        x: { grid: { display: false }, ticks: { font: { size: 10 } } }
                    }
                }
            });

            const ctx2 = document.getElementById('levyChart').getContext('2d');
            levyChart = new Chart(ctx2, {
                type: 'bar',
                data: {
                    labels: chartSchools.map(s => s.name.replace(' AME ', ' ').replace(' Primary', '').replace(' School', '')),
                    datasets: [
                        {
                            label: 'Collected (E)',
                            data: chartSchools.map(s => s.levyCollected),
                            backgroundColor: '#0A2540',
                            borderRadius: 4
                        },
                        {
                            label: 'Target (E)',
                            data: chartSchools.map(s => s.levyExpected),
                            backgroundColor: '#E2E8F0',
                            borderRadius: 4
                        }
                    ]
                },
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 10, family: 'Inter' } } }
                    },
                    scales: {
                        x: { beginAtZero: true, grid: { color: '#F1F5F9' }, ticks: { font: { size: 10 } } },
                        y: { grid: { display: false }, ticks: { font: { size: 10 } } }
                    }
                }
            });
        }

        // 6. RENDER TABLES & FEEDS
        function renderQuickDashboardTables() {
            const quickTbody = document.getElementById('dashboard-quick-schools');
            const scoped = getScopedSchools();
            quickTbody.innerHTML = scoped.map(s => `
                <tr onclick="openSchoolModal('${s.id}')" class="hover:bg-slate-50 cursor-pointer transition">
                    <td class="py-2.5 px-4">
                        <div class="font-semibold text-ame-navy">${s.name}</div>
                        <div class="text-[11px] text-slate-400">${s.inkhundla}</div>
                    </td>
                    <td class="py-2.5 px-4 text-slate-600">${s.region}</td>
                    <td class="py-2.5 px-4 text-right font-bold text-slate-800 tabular-nums">${s.enrolment.toLocaleString()}</td>
                    <td class="py-2.5 px-4 text-right font-mono text-slate-600">${s.ratio}</td>
                    <td class="py-2.5 px-4 text-right">
                        <span class="text-[11px] font-semibold text-ame-green hover:underline">Inspect →</span>
                    </td>
                </tr>
            `).join('');

        }

        function renderSchoolsDirectory() {
            const tbody = document.getElementById('schools-directory-body');
            const regionVal = CURRENT_USER.isAdmin
                ? (document.getElementById('region-filter')?.value || 'ALL')
                : 'ALL';
            const searchInput = document.getElementById('school-search-input');
            const query = searchInput ? searchInput.value.toLowerCase() : '';

            let pool = currentSchoolFilter === 'ALL' ? [...SCHOOLS] : getScopedSchools();

            pool = pool.filter(s => {
                const matchRegion = !CURRENT_USER.isAdmin || regionVal === 'ALL' || s.region === regionVal;
                const matchQuery = s.name.toLowerCase().includes(query) || s.inkhundla.toLowerCase().includes(query) || s.code.toLowerCase().includes(query);
                return matchRegion && matchQuery;
            });

            tbody.innerHTML = pool.map(s => `
                    <tr class="hover:bg-slate-50 transition">
                        <td class="py-3.5 px-4">
                            <div class="font-bold text-ame-navy">${s.name}</div>
                            <div class="text-[11px] font-mono text-slate-400">${s.code} • ${s.setting}</div>
                        </td>
                        <td class="py-3.5 px-4">
                            <div class="font-medium text-slate-800">${s.region}</div>
                            <div class="text-[11px] text-slate-400">${s.inkhundla}</div>
                        </td>
                        <td class="py-3.5 px-4 text-right font-bold tabular-nums">${s.enrolment.toLocaleString()}</td>
                        <td class="py-3.5 px-4 text-right tabular-nums">${s.teachers}</td>
                        <td class="py-3.5 px-4 text-right tabular-nums">${s.classrooms}</td>
                        <td class="py-3.5 px-4 text-center font-mono">${s.ratio}</td>
                        <td class="py-3.5 px-4">
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-50 text-ame-green border border-emerald-200"><i class="fa-solid fa-circle-check text-[9px]"></i> Active</span>
                            <div class="text-[10px] text-slate-400 mt-0.5">${s.landStatus}</div>
                        </td>
                        <td class="py-3.5 px-4 text-right">
                            <button onclick="openSchoolModal('${s.id}')" class="px-2.5 py-1 rounded-md border border-slate-200 bg-white text-ame-navy font-semibold text-[11px] hover:bg-slate-100">
                                View Profile
                            </button>
                        </td>
                    </tr>
                `).join('');
        }

        function getStudentGradeInfo(student) {
            const grade = String(student.grade || '').trim();
            const schoolIsHigh = /\bhigh\b/i.test(String(student.school || ''));
            const formMatch = grade.match(/^(?:form|f)\s*([1-5])\s*([a-z])?$/i);
            const gradeMatch = grade.match(/^(?:grade\s*)?([1-7])\s*([a-z])?$/i);
            if (formMatch) {
                return { level: 'High', gradeNumber: Number(formMatch[1]), section: (formMatch[2] || '').toUpperCase(), filterKey: `High:${Number(formMatch[1])}` };
            }
            if (gradeMatch) {
                const level = gradeMatch[0].toLocaleLowerCase().startsWith('grade') ? 'Primary' : (schoolIsHigh ? 'High' : 'Primary');
                return { level, gradeNumber: Number(gradeMatch[1]), section: (gradeMatch[2] || '').toUpperCase(), filterKey: `${level}:${Number(gradeMatch[1])}` };
            }
            return { level: student.level || 'Other', gradeNumber: 99, section: '', filterKey: 'OTHER' };
        }

        function getSelectedStudentSchoolLevel() {
            const schoolFilter = document.getElementById('student-school-filter');
            const schoolCode = CURRENT_USER.isAdmin ? (schoolFilter?.value || 'ALL') : CURRENT_USER.schoolCode;
            if (!schoolCode || schoolCode === 'ALL') return 'ALL';

            const school = DATABASE_SCHOOLS.find(item => item.code === schoolCode)
                || SCHOOLS.find(item => item.code === schoolCode)
                || STUDENTS_DATA.find(student => student.schoolCode === schoolCode);
            const schoolName = String(school?.name || school?.school || '');
            if (/\bhigh\b|\bsecondary\b/i.test(schoolName) || /\bHS\b/i.test(schoolCode)) return 'High';
            if (/\bprimary\b/i.test(schoolName) || /\bPR\b/i.test(schoolCode)) return 'Primary';

            const observedLevels = [...new Set(STUDENTS_DATA
                .filter(student => student.schoolCode === schoolCode)
                .map(getStudentGradeInfo)
                .map(info => info.level)
                .filter(level => level === 'Primary' || level === 'High'))];
            return observedLevels.length === 1 ? observedLevels[0] : 'ALL';
        }

        function updateStudentResultsVisibility() {
            const gradeFilter = document.getElementById('student-grade-filter');
            const selectedGrade = gradeFilter?.value ?? '';
            const isPrincipal = CURRENT_USER.roleCode === 'PRINCIPAL';
            const hasViewSelection = !isPrincipal || selectedGrade !== '';
            const results = document.getElementById('student-results');
            const prompt = document.getElementById('student-filter-prompt');
            if (results) results.classList.toggle('hidden', !hasViewSelection);
            if (prompt) prompt.classList.toggle('hidden', hasViewSelection);
            if (isPrincipal) {
                const showSchoolSummary = hasViewSelection && selectedGrade === 'ALL';
                document.getElementById('student-enrolment-summary')?.classList.toggle('hidden', !showSchoolSummary);
                document.getElementById('student-data-quality-card')?.classList.toggle('hidden', !showSchoolSummary);
            }
            return hasViewSelection;
        }

        function handleStudentLevelChange() {
            updateStudentGradeFilter();
            renderStudentsTable();
        }

        function showMoreStudents() {
            STUDENT_LIST_VISIBLE_COUNT += STUDENT_LIST_PAGE_SIZE;
            renderStudentsTable(false);
        }

        function renderStudentsTable(resetPagination = true) {
            const tbody = document.getElementById('students-table-body');
            if (!tbody) return;
            if (resetPagination) STUDENT_LIST_VISIBLE_COUNT = STUDENT_LIST_PAGE_SIZE;
            const canDisplayStudents = updateStudentResultsVisibility();
            const gradeFilterElement = document.getElementById('student-grade-filter');
            const gradeFilter = gradeFilterElement?.value ?? 'ALL';
            if (!canDisplayStudents) {
                tbody.innerHTML = `<tr><td colspan="${CURRENT_USER.roleCode === 'PRINCIPAL' ? 7 : 6}" class="px-4 py-5 text-slate-500">Choose a form/class or select View all to display learner records.</td></tr>`;
                const paginationSummary = document.getElementById('student-list-pagination-summary');
                const showMoreButton = document.getElementById('student-list-show-more');
                if (paginationSummary) paginationSummary.textContent = '';
                if (showMoreButton) showMoreButton.classList.add('hidden');
                return;
            }
            const selectedSchoolLevel = getSelectedStudentSchoolLevel();
            const levelFilter = selectedSchoolLevel === 'ALL'
                ? (document.getElementById('student-level-filter')?.value || 'ALL')
                : selectedSchoolLevel;
            const query = document.getElementById('student-search-input')?.value.trim().toLocaleLowerCase() || '';
            const normalize = value => String(value || '').trim().replace(/\s+/g, ' ').toLocaleLowerCase();
            const groups = new Map();
            STUDENTS_DATA.forEach(student => {
                const normalizedName = normalize(student.name);
                const identityKey = student.studentDbId
                    ? `id:${student.studentDbId}`
                    : (student.id ? `number:${normalize(student.id)}` : `name:${normalizedName}`);
                const identity = `${student.schoolId}|${identityKey}`;
                if (!groups.has(identity)) groups.set(identity, { name: student.name, school: student.school, records: [] });
                groups.get(identity).records.push(student);
            });

            const visibleGroups = [...groups.values()].map(group => {
                const visibleRecords = group.records.filter(student => {
                    const gradeInfo = getStudentGradeInfo(student);
                    const matchSchool = currentSchoolFilter === 'ALL' || student.schoolId === currentSchoolFilter;
                    const matchLevel = levelFilter === 'ALL' || gradeInfo.level === levelFilter;
                    const matchGrade = gradeFilter === 'ALL' || normalize(student.grade) === normalize(gradeFilter);
                    const searchText = `${student.name} ${student.id} ${student.grade}`.toLocaleLowerCase();
                    return matchSchool && matchLevel && matchGrade && searchText.includes(query);
                });
                const gradeInfos = visibleRecords.map(getStudentGradeInfo).sort((a, b) =>
                    (a.level === b.level ? 0 : (a.level === 'Primary' ? -1 : 1))
                    || a.gradeNumber - b.gradeNumber
                    || STUDENT_NAME_COLLATOR.compare(a.section, b.section)
                );
                const firstName = group.records[0]?.firstName || '';
                const surname = group.records[0]?.lastName || String(group.name || '').trim().split(/\s+/).slice(-1)[0] || '';
                return { ...group, visibleRecords, sortGrade: gradeInfos[0] || { level: 'Other', gradeNumber: 99, section: '' }, surname, firstName };
            }).filter(group => group.visibleRecords.length);

            visibleGroups.sort((a, b) =>
                (a.sortGrade.level === b.sortGrade.level ? 0 : (a.sortGrade.level === 'Primary' ? -1 : 1))
                || a.sortGrade.gradeNumber - b.sortGrade.gradeNumber
                || STUDENT_NAME_COLLATOR.compare(a.sortGrade.section, b.sortGrade.section)
                || STUDENT_NAME_COLLATOR.compare(a.surname, b.surname)
                || STUDENT_NAME_COLLATOR.compare(a.firstName, b.firstName)
            );
            const displayedGroups = visibleGroups.slice(0, STUDENT_LIST_VISIBLE_COUNT);
            const paginationSummary = document.getElementById('student-list-pagination-summary');
            const showMoreButton = document.getElementById('student-list-show-more');
            if (paginationSummary) {
                paginationSummary.textContent = visibleGroups.length
                    ? `Showing ${displayedGroups.length} of ${visibleGroups.length} students`
                    : 'No students to display';
            }
            if (showMoreButton) {
                const remaining = Math.max(0, visibleGroups.length - displayedGroups.length);
                showMoreButton.classList.toggle('hidden', remaining === 0);
                showMoreButton.textContent = `Show next ${Math.min(STUDENT_LIST_PAGE_SIZE, remaining)} students`;
            }

            tbody.innerHTML = displayedGroups.length ? displayedGroups.map((group, index) => {
                const records = group.records;
                const visibleRecords = group.visibleRecords;
                const identityRecord = records.find(student => student.studentDbId) || records[0];
                const identifiers = [...new Set(visibleRecords.map(student => student.id).filter(Boolean))];
                const grades = [...new Set(visibleRecords.map(student => {
                    const gradeInfo = getStudentGradeInfo(student);
                    return gradeInfo.gradeNumber < 99
                        ? `${gradeInfo.level === 'Primary' ? 'Grade' : 'Form'} ${gradeInfo.gradeNumber}${gradeInfo.section}`
                        : student.grade;
                }).filter(Boolean))];
                const terms = [...new Set(visibleRecords.map(student => student.termLabel).filter(Boolean))];
                const statuses = [...new Set(visibleRecords.map(student => student.status).filter(Boolean))];
                const historyRowId = `student-history-row-${index}`;
                const sortedRecords = [...records].sort((a, b) =>
                    String(b.academicYear || '').localeCompare(String(a.academicYear || ''))
                    || Number(b.term || 0) - Number(a.term || 0)
                    || String(a.id || '').localeCompare(String(b.id || ''))
                );
                const historyRows = sortedRecords.map(student => `<tr>
                    <td class="px-3 py-2 font-mono">${escapeHTML(student.id || '—')}</td>
                    <td class="px-3 py-2">${student.enrolmentId ? `<input aria-label="Grade or form for ${escapeHTML(group.name)}" value="${escapeHTML(student.grade)}" ${CURRENT_USER.isAdmin ? 'readonly aria-readonly="true" title="Class / level is read-only for administrators"' : `onchange="updateStudentGrade(${Number(student.enrolmentId)}, this.value)"`} class="w-28 rounded border border-slate-200 px-2 py-1 text-xs ${CURRENT_USER.isAdmin ? 'cursor-not-allowed bg-slate-100 text-slate-500' : 'bg-white'}">` : `<span>${escapeHTML(student.grade)}</span><span class="ml-1 text-[10px] text-slate-500">Teacher register</span>`}</td>
                    <td class="px-3 py-2 font-mono text-slate-500">${escapeHTML(student.termLabel)}</td>
                    <td class="px-3 py-2">${escapeHTML(student.status)}</td>
                </tr>`).join('');
                return `<tr class="hover:bg-slate-50">
                    <td class="py-3 px-4 font-mono font-semibold text-ame-navy">${escapeHTML(identifiers.join(', ') || '—')}</td>
                    <td class="py-3 px-4">
                        <button type="button" aria-expanded="false" aria-controls="${historyRowId}" onclick="toggleStudentListHistory(this, ${index})" class="text-left font-bold text-ame-navy underline decoration-dotted underline-offset-2 hover:text-ame-green focus:outline-none focus:ring-2 focus:ring-emerald-500">
                            ${escapeHTML(group.name || 'Unnamed student')}
                            <span data-student-history-label class="ml-1 text-[10px] font-normal text-emerald-700">${records.length > 1 ? `View ${records.length} records` : 'View history'}</span>
                        </button>
                    </td>
                    <td class="py-3 px-4 text-slate-600">${escapeHTML(group.school)}</td>
                    <td class="py-3 px-4">${escapeHTML(grades.join(', ') || '—')}</td>
                    <td class="py-3 px-4 font-mono text-slate-500">${escapeHTML(terms.join(', ') || '—')}</td>
                    <td class="py-3 px-4"><span class="rounded-full border px-2 py-1 font-semibold text-[11px] ${statuses.length === 1 && statuses[0] === 'Enrolled' ? 'border-emerald-200 bg-emerald-50 text-ame-green' : 'border-slate-200 bg-slate-100 text-slate-600'}">${escapeHTML(statuses.length === 1 ? statuses[0] : 'Multiple records')}</span></td>
                    ${CURRENT_USER.roleCode === 'PRINCIPAL' && identityRecord?.studentDbId ? `<td class="py-3 px-4"><button type="button" onclick="changeStudentNumber(this.dataset.studentId, this.dataset.schoolId, this.dataset.studentNumber)" data-student-id="${identityRecord.studentDbId}" data-school-id="${identityRecord.schoolDbId}" data-student-number="${escapeHTML(identityRecord.id)}" class="rounded-md border border-slate-300 bg-white px-2 py-1 text-[11px] font-semibold text-slate-700">Correct number</button></td>` : (CURRENT_USER.roleCode === 'PRINCIPAL' ? '<td class="py-3 px-4 text-slate-400">No learner record</td>' : '')}
                </tr>
                <tr id="${historyRowId}" class="hidden bg-slate-50">
                    <td colspan="${CURRENT_USER.roleCode === 'PRINCIPAL' ? 7 : 6}" class="px-4 py-3">
                        <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                            <table class="w-full text-left text-xs">
                                <thead class="bg-slate-50 text-[10px] uppercase text-slate-500"><tr><th class="px-3 py-2">Student ID</th><th class="px-3 py-2">Class / Level</th><th class="px-3 py-2">Term / Year</th><th class="px-3 py-2">Status</th></tr></thead>
                                <tbody class="divide-y divide-slate-100">${historyRows}</tbody>
                            </table>
                        </div>
                    </td>
                </tr>`;
            }).join('') : `<tr><td colspan="${CURRENT_USER.roleCode === 'PRINCIPAL' ? 7 : 6}" class="px-4 py-5 text-slate-500">No learner records found for this school, year, term, and grade/form.</td></tr>`;
        }

        function toggleStudentListHistory(button, studentIndex) {
            const details = document.getElementById(`student-history-row-${studentIndex}`);
            if (!details) return;
            const expanded = button.getAttribute('aria-expanded') === 'true';
            button.setAttribute('aria-expanded', String(!expanded));
            const toggleLabel = button.querySelector('[data-student-history-label]');
            if (toggleLabel) toggleLabel.textContent = expanded ? 'View history' : 'Hide history';
            details.classList.toggle('hidden', expanded);
        }

        function updateStudentGradeFilter() {
            const filter = document.getElementById('student-grade-filter');
            if (!filter) return;
            const isPrincipal = CURRENT_USER.roleCode === 'PRINCIPAL';
            const selected = filter.value;
            const schoolLevel = getSelectedStudentSchoolLevel();
            const levelFilter = document.getElementById('student-level-filter');
            const selectedLevel = schoolLevel === 'ALL' ? (levelFilter?.value || 'ALL') : schoolLevel;
            const levels = selectedLevel === 'ALL' ? ['Primary', 'High'] : [selectedLevel];
            const classes = new Map();
            STUDENTS_DATA.forEach(student => {
                const info = getStudentGradeInfo(student);
                const className = String(student.grade || '').trim();
                if (!className || !levels.includes(info.level)) return;
                const key = className.replace(/\s+/g, ' ').toLocaleLowerCase();
                if (!classes.has(key)) classes.set(key, className);
            });
            const grades = [...classes.values()].sort((left, right) => {
                const leftInfo = getStudentGradeInfo({ grade: left, school: CURRENT_USER.schoolName });
                const rightInfo = getStudentGradeInfo({ grade: right, school: CURRENT_USER.schoolName });
                return (leftInfo.level === rightInfo.level ? 0 : (leftInfo.level === 'Primary' ? -1 : 1))
                    || leftInfo.gradeNumber - rightInfo.gradeNumber
                    || STUDENT_NAME_COLLATOR.compare(leftInfo.section, rightInfo.section)
                    || STUDENT_NAME_COLLATOR.compare(left, right);
            });
            const levelDescription = selectedLevel === 'Primary' ? 'grades' : (selectedLevel === 'High' ? 'forms' : 'grades / forms');
            filter.setAttribute('aria-label', selectedLevel === 'Primary' ? 'Filter by grade or class' : (selectedLevel === 'High' ? 'Filter by form or class' : 'Filter by grade, form or class'));
            if (levelFilter) levelFilter.classList.toggle('hidden', schoolLevel !== 'ALL');
            const placeholder = isPrincipal ? '<option value="">Choose a form / class</option>' : '';
            const allLabel = isPrincipal ? 'View all forms / classes' : `All ${levelDescription}`;
            filter.innerHTML = `${placeholder}<option value="ALL">${allLabel}</option>`
                + grades.map(grade => `<option value="${escapeHTML(grade)}">${escapeHTML(grade)}</option>`).join('');
            const selectionExists = selected === 'ALL' || (isPrincipal && selected === '') || grades.includes(selected);
            filter.value = selectionExists ? selected : (isPrincipal ? '' : 'ALL');
        }

        function renderStudentDataQuality(data = {}) {
            const summary = document.getElementById('student-data-quality-summary');
            const details = document.getElementById('student-data-quality-details');
            const status = document.getElementById('student-data-quality-status');
            if (!summary || !details || !status) return;

            const missingCount = Number(data.missing_number_count || 0);
            const duplicateGroups = Array.isArray(data.possible_duplicate_name_groups) ? data.possible_duplicate_name_groups : [];
            const duplicateCount = Number(data.possible_duplicate_name_group_count ?? duplicateGroups.length);
            const unlinked = data.unlinked_legacy_records || {};
            const unlinkedTotal = Object.values(unlinked).reduce((total, count) => total + Number(count || 0), 0);
            const missingRows = Array.isArray(data.missing_number_records) ? data.missing_number_records : [];
            summary.innerHTML = `
                <div class="rounded-lg border border-amber-200 bg-amber-50 p-3"><span class="text-[11px] font-semibold text-amber-800">Missing student numbers</span><div class="mt-1 text-lg font-bold text-amber-900">${missingCount}</div></div>
                <div class="rounded-lg border border-sky-200 bg-sky-50 p-3"><span class="text-[11px] font-semibold text-sky-800">Possible duplicate names</span><div class="mt-1 text-lg font-bold text-sky-900">${duplicateCount}</div></div>
                <div class="rounded-lg border border-orange-200 bg-orange-50 p-3"><span class="text-[11px] font-semibold text-orange-800">Unlinked historical rows</span><div class="mt-1 text-lg font-bold text-orange-900">${unlinkedTotal}</div></div>
                <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3"><span class="text-[11px] font-semibold text-emerald-800">Duplicate numbers</span><div class="mt-1 text-lg font-bold text-emerald-900">0 allowed</div></div>`;

            const missingMarkup = missingRows.map(student => `
                <div class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-amber-100 bg-amber-50/50 px-3 py-2">
                    <span>${escapeHTML(student.student_name)} · ${escapeHTML(student.school_name || 'School')} <span class="text-amber-800">(${escapeHTML(student.student_status)})</span></span>
                    ${CURRENT_USER.roleCode === 'PRINCIPAL'
                        ? `<button type="button" onclick="changeStudentNumber(${Number(student.student_id)}, ${Number(student.school_id)}, '')" class="rounded border border-amber-300 bg-white px-2 py-1 text-[11px] font-semibold text-amber-900">Assign number</button>`
                        : '<span class="text-slate-500">Principal correction required</span>'}
                </div>`).join('');
            const duplicateMarkup = duplicateGroups.map(group => `
                <div class="rounded-md border border-sky-100 bg-sky-50/50 px-3 py-2">
                    Possible same-name learners: <strong>${escapeHTML(group.student_name)}</strong> at ${escapeHTML(group.school_name)} (${Number(group.matching_learners)} records). Verify identities; do not merge on name alone.
                </div>`).join('');
            const unlinkedMarkup = Object.entries(unlinked).filter(([, count]) => Number(count) > 0).map(([table, count]) => `
                <span class="mr-2 inline-flex rounded border border-orange-200 bg-orange-50 px-2 py-1 text-orange-900">${escapeHTML(table.replace(/_/g, ' '))}: ${Number(count)}</span>`).join('');
            details.innerHTML = [
                missingMarkup ? `<div><p class="mb-1 font-semibold text-slate-700">Learners needing a number${missingCount > missingRows.length ? ` (showing ${missingRows.length} of ${missingCount})` : ''}</p><div class="space-y-1">${missingMarkup}</div></div>` : '',
                duplicateMarkup ? `<div><p class="mb-1 font-semibold text-slate-700">Names to verify${duplicateCount > duplicateGroups.length ? ` (showing ${duplicateGroups.length} of ${duplicateCount})` : ''}</p><div class="space-y-1">${duplicateMarkup}</div></div>` : '',
                unlinkedMarkup ? `<div><p class="mb-1 font-semibold text-slate-700">Historical rows needing identity review</p>${unlinkedMarkup}</div>` : '',
                !missingCount && !duplicateCount && !unlinkedTotal
                    ? '<p class="rounded-md border border-emerald-100 bg-emerald-50 px-3 py-2 text-emerald-800">No identity-quality issues were found in this scope.</p>'
                    : ''
            ].filter(Boolean).join('');
            status.textContent = 'Checked for this school scope';
        }

        async function loadStudentsData() {
            const studentSchool = document.getElementById('student-school-filter');
            const yearFilter = document.getElementById('enrolment-year-filter');
            const year = yearFilter?.value || CURRENT_ACADEMIC_YEAR;
            const params = new URLSearchParams({
                year,
                term: document.getElementById('enrolment-term-filter').value,
                school: CURRENT_USER.isAdmin && studentSchool ? studentSchool.value : (CURRENT_USER.isAdmin ? getReportSchoolCode() : CURRENT_USER.schoolCode)
            });
            const tbody = document.getElementById('students-table-body');
            if (!tbody) return;
            updateStudentResultsVisibility();
            const filterStatus = document.getElementById('student-filter-status');
            if (filterStatus) filterStatus.textContent = '';
            document.getElementById('student-enrolment-counts').innerHTML = '';
            document.getElementById('student-data-quality-summary').innerHTML = '';
            document.getElementById('student-data-quality-details').innerHTML = '';
            document.getElementById('student-data-quality-status').textContent = 'Checking records…';
            tbody.innerHTML = `<tr><td colspan="${CURRENT_USER.roleCode === 'PRINCIPAL' ? 7 : 6}" class="px-4 py-5 text-slate-500">Loading recorded enrolments…</td></tr>`;
            try {
                const response = await fetch(appUrl(`api/students.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Enrolments could not be loaded.');
                renderStudentDataQuality(result.data_quality || {});
                STUDENTS_DATA = result.students.map(row => ({
                    enrolmentId: Number(row.enrolment_id || 0),
                    studentDbId: Number(row.id || row.student_id || 0),
                    schoolDbId: Number(row.school_id),
                    id: row.student_number || '',
                    name: row.student_name || `${row.first_name || ''} ${row.last_name || ''}`.trim(),
                    firstName: row.first_name || '',
                    lastName: row.last_name || '',
                    schoolCode: row.school_code || '',
                    schoolId: SCHOOLS.find(school => school.code === row.school_code)?.id || row.school_code,
                    school: row.school_name,
                    level: /^form/i.test(row.grade_or_class || '') ? 'High' : 'Primary',
                    grade: row.grade_or_class || '',
                    termLabel: `Term ${row.term} • ${row.academic_year}`,
                    term: Number(row.term),
                    academicYear: String(row.academic_year || ''),
                    status: row.record_source === 'teacher_roster'
                        ? 'Teacher roster'
                        : (row.enrolment_status === 'enrolled' && row.student_status === 'active' ? 'Enrolled' : row.enrolment_status)
                }));
                updateStudentGradeFilter();
                const counts = Object.entries(result.counts || {});
                const rosterCount = Number(result.teacher_roster_count || 0);
                document.getElementById('student-enrolment-counts').innerHTML = (counts.length
                    ? counts.map(([grade, count]) => `<span class="rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1 font-semibold text-emerald-800">${escapeHTML(grade)}: ${Number(count).toLocaleString()}</span>`).join('') + `<span class="rounded-full bg-ame-navy px-3 py-1 font-bold text-white">Total active enrolments: ${Number(result.total_active).toLocaleString()}</span>`
                    : '<span class="text-slate-500">No active enrolments recorded for this filter.</span>')
                    + (rosterCount ? `<span class="rounded-full border border-amber-200 bg-amber-50 px-3 py-1 font-semibold text-amber-900">Teacher roster records: ${rosterCount.toLocaleString()}</span>` : '');
                renderStudentsTable();
            } catch (error) {
                STUDENTS_DATA = [];
                updateStudentGradeFilter();
                if (filterStatus) filterStatus.textContent = error instanceof Error ? error.message : 'Learner records could not be loaded.';
                const qualityStatus = document.getElementById('student-data-quality-status');
                if (qualityStatus) qualityStatus.textContent = `Quality scan unavailable: ${error.message}`;
                document.getElementById('student-enrolment-counts').textContent = error.message;
                renderStudentsTable();
            }
        }

        async function changeStudentNumber(studentId, schoolId, currentNumber) {
            if (CURRENT_USER.roleCode !== 'PRINCIPAL') {
                showToast('Only the school principal can correct a student number.', 'error');
                return;
            }
            const number = window.prompt('Enter the corrected student number (unique within this school):', currentNumber || '');
            if (number === null) return;
            const reason = window.prompt('Why is this correction needed? Do not include private counseling or health details.');
            if (reason === null) return;
            const data = new FormData();
            data.append('action', 'correct_student_number');
            data.append('student_id', String(studentId));
            data.append('student_number', number);
            data.append('reason', reason);
            data.append('school_id', String(schoolId));
            data.append('year', document.getElementById('enrolment-year-filter')?.value || String(new Date().getFullYear()));
            data.append('term', document.getElementById('enrolment-term-filter')?.value || '1');
            try {
                const response = await fetch(appUrl('api/students.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Student number could not be corrected.');
                showToast(result.message, 'success');
                await loadStudentsData();
            } catch (error) {
                showToast(error.message, 'error');
            }
        }

        async function loadSchoolMeetings() {
            const body = document.getElementById('school-meeting-table-body');
            const summary = document.getElementById('school-meeting-summary');
            const teacherFeed = document.getElementById('teacher-staff-meetings-list');
            const teacherSummary = document.getElementById('teacher-meetings-summary');
            if (!body || !summary) return;

            const columnCount = CURRENT_USER.isAdmin ? 8 : 7;
            body.innerHTML = `<tr><td colspan="${columnCount}" class="px-4 py-5 text-slate-500">Loading school meetings…</td></tr>`;
            summary.textContent = 'Loading school meetings…';
            SCHOOL_MEETINGS_DATA = [];
            TEACHER_PLANNER_MEETINGS_LOADING = true;
            renderTeacherPlanner();
            if (teacherFeed && teacherSummary) {
                teacherSummary.textContent = 'Loading staff meetings…';
                teacherFeed.innerHTML = '<div class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-500">Loading staff meetings…</div>';
            }
            try {
                const params = new URLSearchParams();
                if (CURRENT_USER.isAdmin) params.set('school', currentMeetingSchoolCode);
                const termFilter = document.getElementById('meeting-term-filter');
                if (termFilter) params.set('term', termFilter.value);
                const query = params.toString();
                const response = await fetch(appUrl(`api/meetings.php${query ? `?${query}` : ''}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'School meetings could not be loaded.');

                const meetings = Array.isArray(result.meetings) ? result.meetings : [];
                SCHOOL_MEETINGS_DATA = meetings;
                TEACHER_PLANNER_MEETINGS_LOADING = false;
                TEACHER_PLANNER_MEETING_ERROR = '';
                const now = new Date();
                const upcomingMeetings = meetings.filter(meeting => {
                    const startsAt = new Date(String(meeting.starts_at).replace(' ', 'T'));
                    return !Number.isNaN(startsAt.getTime()) && startsAt >= now;
                });
                const upcomingCount = upcomingMeetings.length;
                body.innerHTML = meetings.length ? meetings.map(meeting => {
                    const startsAt = new Date(String(meeting.starts_at).replace(' ', 'T'));
                    const startsText = Number.isNaN(startsAt.getTime()) ? meeting.starts_at : startsAt.toLocaleString();
                    const endsAt = meeting.ends_at ? new Date(String(meeting.ends_at).replace(' ', 'T')) : null;
                    const endsText = endsAt && !Number.isNaN(endsAt.getTime()) ? `– ${endsAt.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}` : '';
                    const isUpcoming = !Number.isNaN(startsAt.getTime()) && startsAt >= now;
                    return `
                        <tr class="hover:bg-slate-50">
                            <td class="px-4 py-3"><div class="font-semibold text-ame-navy">${escapeHTML(meeting.title)}</div><span class="mt-1 inline-flex rounded-full ${isUpcoming ? 'bg-emerald-50 text-emerald-800' : 'bg-slate-100 text-slate-600'} px-2 py-0.5 text-[10px] font-bold">${isUpcoming ? 'Upcoming' : 'Past'}</span></td>
                            <td class="px-4 py-3">${escapeHTML(meeting.meeting_type)}</td>
                            <td class="px-4 py-3">${meeting.term ? `Term ${Number(meeting.term)}` : 'Unassigned'}</td>
                            <td class="whitespace-nowrap px-4 py-3">${escapeHTML(startsText)} ${escapeHTML(endsText)}</td>
                            <td class="px-4 py-3">${escapeHTML(meeting.venue)}</td>
                            <td class="max-w-sm px-4 py-3">${escapeHTML(meeting.agenda || '—')}</td>
                            ${CURRENT_USER.isAdmin ? `<td class="px-4 py-3">${escapeHTML(meeting.school_name)}</td>` : ''}
                            <td class="px-4 py-3">${escapeHTML(meeting.scheduled_by)}</td>
                        </tr>
                    `;
                }).join('') : `<tr><td colspan="${columnCount}" class="px-4 py-5 text-slate-500">No meetings are scheduled for this school.</td></tr>`;
                summary.textContent = `${meetings.length.toLocaleString()} scheduled meeting(s) · ${upcomingCount.toLocaleString()} upcoming`;
                const teacherMeetingCount = document.getElementById('teacher-overview-meeting-count');
                if (teacherMeetingCount) {
                    teacherMeetingCount.textContent = String(upcomingCount);
                    teacherMeetingCount.title = `${upcomingCount} upcoming staff meeting${upcomingCount === 1 ? '' : 's'}`;
                }
                if (teacherFeed && teacherSummary) {
                    teacherSummary.textContent = upcomingCount
                        ? `${upcomingCount.toLocaleString()} upcoming staff meeting(s) for your school.`
                        : 'No upcoming staff meetings are scheduled for your school.';
                    teacherFeed.innerHTML = upcomingMeetings.length ? upcomingMeetings.slice(0, 3).map(meeting => {
                        const startsAt = new Date(String(meeting.starts_at).replace(' ', 'T'));
                        return `
                            <div class="rounded-lg border border-sky-100 bg-sky-50/50 p-3">
                                <div class="font-semibold text-ame-navy">${escapeHTML(meeting.title)}</div>
                                <div class="mt-1 text-[11px] font-medium text-sky-900">${escapeHTML(startsAt.toLocaleString())} · ${escapeHTML(meeting.venue)}</div>
                                ${meeting.agenda ? `<div class="mt-1 text-[11px] text-slate-600">${escapeHTML(meeting.agenda)}</div>` : ''}
                            </div>
                        `;
                    }).join('') : '<div class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-500">No upcoming staff meetings.</div>';
                }
                renderTeacherPlanner();
            } catch (error) {
                SCHOOL_MEETINGS_DATA = [];
                TEACHER_PLANNER_MEETINGS_LOADING = false;
                const message = error instanceof Error ? error.message : 'School meetings could not be loaded.';
                TEACHER_PLANNER_MEETING_ERROR = message;
                const teacherMeetingCount = document.getElementById('teacher-overview-meeting-count');
                if (teacherMeetingCount) {
                    teacherMeetingCount.textContent = '!';
                    teacherMeetingCount.title = message;
                }
                body.innerHTML = `<tr><td colspan="${columnCount}" class="px-4 py-5 text-rose-700">${escapeHTML(message)}</td></tr>`;
                summary.textContent = 'School meetings could not be loaded.';
                if (teacherFeed && teacherSummary) {
                    teacherSummary.textContent = 'Staff meetings could not be loaded.';
                    teacherFeed.innerHTML = `<div class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">${escapeHTML(message)}</div>`;
                }
                renderTeacherPlanner();
            }
        }

        function exportSchoolMeetingsPdf() {
            if (!CURRENT_USER.isAdmin && CURRENT_USER.roleCode !== 'PRINCIPAL') {
                showToast('PDF export is available to administrators and principals.', 'error');
                return;
            }
            if (!window.jspdf?.jsPDF) {
                showToast('PDF export library could not be loaded.', 'error');
                return;
            }
            if (!SCHOOL_MEETINGS_DATA.length) {
                showToast('There are no meetings matching the current school and term filters.', 'error');
                return;
            }

            const { jsPDF } = window.jspdf;
            const pdf = new jsPDF({ orientation: 'portrait', unit: 'mm', format: 'a4' });
            const margin = 14;
            const pageWidth = pdf.internal.pageSize.getWidth();
            const pageHeight = pdf.internal.pageSize.getHeight();
            const contentWidth = pageWidth - margin * 2;
            let y = 16;
            const termFilter = document.getElementById('meeting-term-filter')?.value || 'ALL';
            const termLabel = termFilter === 'ALL' ? 'All terms' : (termFilter === 'UNASSIGNED' ? 'Unassigned term' : `Term ${termFilter}`);
            const scopeLabel = document.getElementById('school-meeting-scope')?.textContent || CURRENT_USER.schoolName || 'Assigned school';

            pdf.setFontSize(16);
            pdf.setFont(undefined, 'bold');
            pdf.text('AME School Meeting Register', margin, y);
            y += 7;
            pdf.setFontSize(9);
            pdf.setFont(undefined, 'normal');
            pdf.text(`School: ${scopeLabel} | ${termLabel} | Generated: ${new Date().toLocaleDateString()}`, margin, y);
            y += 9;
            const addPage = () => {
                pdf.addPage();
                y = 16;
                pdf.setFontSize(8);
                pdf.setFont(undefined, 'normal');
                pdf.text(`AME School Meeting Register | ${scopeLabel} | ${termLabel}`, margin, y);
                y += 8;
            };
            const writeWrappedLines = (lines, fontSize, bold = false) => {
                pdf.setFontSize(fontSize);
                pdf.setFont(undefined, bold ? 'bold' : 'normal');
                lines.forEach(line => {
                    if (y > pageHeight - margin) addPage();
                    pdf.text(line, margin, y);
                    y += 4.5;
                });
            };

            SCHOOL_MEETINGS_DATA.forEach((meeting, index) => {
                const startsAt = new Date(String(meeting.starts_at).replace(' ', 'T'));
                const startLabel = Number.isNaN(startsAt.getTime()) ? meeting.starts_at : startsAt.toLocaleString();
                const endsAt = meeting.ends_at ? new Date(String(meeting.ends_at).replace(' ', 'T')) : null;
                const endLabel = endsAt && !Number.isNaN(endsAt.getTime()) ? ` - ${endsAt.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}` : '';
                const details = [
                    `School: ${meeting.school_name || scopeLabel}`,
                    `Audience: ${meeting.meeting_type} | ${meeting.term ? `Term ${meeting.term}` : 'Term unassigned'}`,
                    `Date: ${startLabel}${endLabel}`,
                    `Venue: ${meeting.venue}`,
                    `Agenda: ${meeting.agenda || '—'}`,
                    `Scheduled by: ${meeting.scheduled_by || 'Former user'}`,
                ];
                const titleLines = pdf.splitTextToSize(`${index + 1}. ${meeting.title}`, contentWidth);
                const wrappedDetails = details.flatMap(detail => pdf.splitTextToSize(String(detail), contentWidth));
                writeWrappedLines(titleLines, 11, true);
                y += 1;
                writeWrappedLines(wrappedDetails, 9);
                y += 4;
                if (y < pageHeight - margin) pdf.line(margin, y, pageWidth - margin, y);
                y += 5;
            });

            const schoolSlug = CURRENT_USER.isAdmin ? currentMeetingSchoolCode.toLowerCase() : String(CURRENT_USER.schoolCode || 'assigned-school').toLowerCase();
            pdf.save(`school-meetings-${schoolSlug}-${termFilter.toLowerCase()}.pdf`);
        }

        async function scheduleSchoolMeeting(event) {
            event.preventDefault();
            const form = document.getElementById('school-meeting-form');
            const status = document.getElementById('school-meeting-form-status');
            const submitButton = form.querySelector('[type="submit"]');
            const data = new FormData(form);
            if (submitButton) submitButton.disabled = true;
            status.textContent = 'Saving meeting…';
            status.className = 'text-xs text-slate-600';
            try {
                const response = await fetch(appUrl('api/meetings.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Meeting could not be scheduled.');
                form.reset();
                initializeSchoolMeetingForm();
                status.textContent = result.message;
                await loadSchoolMeetings();
                showToast(result.message, 'success');
            } catch (error) {
                status.textContent = error instanceof Error ? error.message : 'Meeting could not be scheduled.';
                status.className = 'text-xs text-rose-700';
            } finally {
                if (submitButton) submitButton.disabled = false;
            }
        }

        function initializeSchoolMeetingForm() {
            const startInput = document.querySelector('#school-meeting-form [name="starts_at"]');
            if (!startInput) return;
            const now = new Date();
            now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
            startInput.min = now.toISOString().slice(0, 16);
            updateMeetingEndMin();
        }

        function updateMeetingEndMin() {
            const startInput = document.querySelector('#school-meeting-form [name="starts_at"]');
            const endInput = document.querySelector('#school-meeting-form [name="ends_at"]');
            if (!endInput) return;
            if (startInput?.value) {
                endInput.min = startInput.value;
            } else {
                endInput.removeAttribute('min');
            }
        }

        let pendingBulkStudents = [];
        let pendingBulkDiagnostics = [];
        let bulkStudentImportValid = false;

        function openBulkStudentImport() {
            document.getElementById('bulk-student-import-panel')?.classList.remove('hidden');
            document.getElementById('bulk-student-import-panel')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        function parseDelimitedStudentRows(text) {
            const source = String(text || '').replace(/^\uFEFF/, '');
            const firstLine = source.split(/\r?\n/, 1)[0] || '';
            const delimiterCounts = [',', ';', '\t'].map(delimiter => {
                let count = 0;
                let quoted = false;
                for (let index = 0; index < firstLine.length; index += 1) {
                    if (firstLine[index] === '"') {
                        if (quoted && firstLine[index + 1] === '"') index += 1;
                        else quoted = !quoted;
                    } else if (!quoted && firstLine[index] === delimiter) {
                        count += 1;
                    }
                }
                return { delimiter, count };
            }).sort((left, right) => right.count - left.count);
            const delimiter = delimiterCounts[0].count > 0 ? delimiterCounts[0].delimiter : ',';
            const rows = [];
            let cells = [];
            let value = '';
            let quoted = false;
            let line = 1;
            let rowLine = 1;
            for (let index = 0; index < source.length; index += 1) {
                const character = source[index];
                if (character === '"') {
                    if (quoted && source[index + 1] === '"') {
                        value += '"';
                        index += 1;
                    } else if (quoted) {
                        quoted = false;
                    } else if (value.trim() === '') {
                        value = '';
                        quoted = true;
                    } else {
                        value += character;
                    }
                } else if (character === delimiter && !quoted) {
                    cells.push(value.trim());
                    value = '';
                } else if ((character === '\r' || character === '\n') && !quoted) {
                    cells.push(value.trim());
                    if (cells.some(cell => cell !== '')) rows.push({ cells, line: rowLine });
                    cells = [];
                    value = '';
                    if (character === '\r' && source[index + 1] === '\n') index += 1;
                    line += 1;
                    rowLine = line;
                } else if (character === '\r' || character === '\n') {
                    value += '\n';
                    if (character === '\r' && source[index + 1] === '\n') index += 1;
                    line += 1;
                } else {
                    value += character;
                }
            }
            if (quoted) throw new Error('The CSV/TXT file contains an unclosed quoted field.');
            cells.push(value.trim());
            if (cells.some(cell => cell !== '')) rows.push({ cells, line: rowLine });
            return rows;
        }

        function mapBulkStudentRows(records) {
            if (!records.length) return [];
            const normalizeHeader = value => String(value || '').trim().toLowerCase().replace(/[\s_-]+/g, '');
            const aliases = {
                student_number: ['studentnumber', 'admissionnumber', 'admissionno', 'number', 'id'],
                first_name: ['firstname', 'givenname'],
                last_name: ['lastname', 'surname', 'familyname'],
                grade_or_class: ['grade', 'gradeform', 'gradeorclass', 'class', 'classname', 'form'],
                student_name: ['studentname', 'fullname', 'name']
            };
            const headers = records[0].cells.map(normalizeHeader);
            const isHeader = headers.some(header => Object.values(aliases).some(names => names.includes(header)));
            const body = isHeader ? records.slice(1) : records;
            const headerIndexes = {};
            const cleanText = value => String(value || '').replace(/\s+/g, ' ').trim();
            if (isHeader) {
                Object.entries(aliases).forEach(([field, names]) => {
                    headerIndexes[field] = headers.findIndex(header => names.includes(header));
                });
            }
            return body.map((record, index) => {
                const columns = record.cells;
                const row = { student_number: '', first_name: '', last_name: '', grade_or_class: '', student_name: '', source_row: record.line || index + 1 };
                if (isHeader) {
                    Object.entries(headerIndexes).forEach(([field, columnIndex]) => {
                        if (columnIndex >= 0) row[field] = field === 'student_number'
                            ? String(columns[columnIndex] || '').trim()
                            : cleanText(columns[columnIndex]);
                    });
                } else if (columns.length >= 4) {
                    row.student_number = String(columns[0] || '').trim();
                    row.first_name = cleanText(columns[1]);
                    row.last_name = cleanText(columns[2]);
                    row.grade_or_class = cleanText(columns[3]);
                } else if (columns.length === 3) {
                    row.student_number = String(columns[0] || '').trim();
                    row.student_name = cleanText(columns[1]);
                    row.grade_or_class = cleanText(columns[2]);
                } else if (columns.length === 2) {
                    row.first_name = cleanText(columns[0]);
                    row.last_name = cleanText(columns[1]);
                } else {
                    row.student_name = cleanText(columns[0]);
                }
                if (!row.first_name && !row.last_name && row.student_name) {
                    const parts = row.student_name.trim().split(/\s+/).filter(Boolean);
                    if (parts.length >= 2) {
                        row.last_name = parts.pop();
                        row.first_name = parts.join(' ');
                    }
                }
                return row;
            }).filter(row => row.student_number || row.first_name || row.last_name || row.student_name || row.grade_or_class);
        }

        function renderBulkStudentPreview() {
            const preview = document.getElementById('bulk-student-preview');
            const confirmButton = document.getElementById('bulk-student-confirm');
            const errorsByRow = new Map();
            pendingBulkDiagnostics.forEach(item => {
                const key = Number(item.row || 0);
                if (!errorsByRow.has(key)) errorsByRow.set(key, []);
                errorsByRow.get(key).push(item);
            });
            preview.innerHTML = pendingBulkStudents.map(row => {
                const diagnostics = errorsByRow.get(Number(row.source_row)) || [];
                const messages = diagnostics.map(item => `<span class="mr-1 inline-block rounded px-1.5 py-0.5 ${item.severity === 'error' ? 'bg-rose-100 text-rose-800' : 'bg-amber-100 text-amber-900'}">${escapeHTML(item.message)}</span>`).join('');
                return `<tr><td class="p-2">${Number(row.source_row)}</td><td class="p-2">${escapeHTML(row.student_number || 'Generated on import')}</td><td class="p-2">${escapeHTML(row.first_name || '—')}</td><td class="p-2 font-semibold">${escapeHTML(row.last_name || '—')}</td><td class="p-2">${escapeHTML(row.grade_or_class || 'Unassigned')}</td><td class="p-2">${messages || '<span class="text-emerald-700">Ready</span>'}</td></tr>`;
            }).join('');
            const globalDiagnostics = errorsByRow.get(0) || [];
            if (globalDiagnostics.length) {
                preview.insertAdjacentHTML('beforeend', `<tr><td colspan="6" class="p-2 text-rose-800">${globalDiagnostics.map(item => escapeHTML(item.message)).join(' ')}</td></tr>`);
            }
            confirmButton.disabled = !bulkStudentImportValid;
        }

        async function validateBulkStudentPreview() {
            const status = document.getElementById('bulk-student-status');
            const data = new FormData();
            data.set('action', 'validate_bulk_import');
            data.set('year', document.getElementById('enrolment-year-filter')?.value || String(new Date().getFullYear()));
            data.set('term', document.getElementById('enrolment-term-filter')?.value && document.getElementById('enrolment-term-filter').value !== '0' ? document.getElementById('enrolment-term-filter').value : '1');
            data.set('school_id', String(CURRENT_USER.schoolId || 0));
            data.set('students_json', JSON.stringify(pendingBulkStudents));
            status.textContent = 'Checking names and learner numbers against the school register…';
            status.className = 'mt-3 text-xs text-slate-600';
            document.getElementById('bulk-student-confirm').disabled = true;
            const response = await fetch(appUrl('api/students.php'), {
                method: 'POST',
                headers: { 'X-CSRF-Token': CSRF_TOKEN },
                body: data
            });
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.message || 'Learner rows could not be validated.');
            pendingBulkDiagnostics = result.diagnostics || [];
            bulkStudentImportValid = Boolean(result.valid);
            renderBulkStudentPreview();
            const errors = pendingBulkDiagnostics.filter(item => item.severity === 'error').length;
            const warnings = pendingBulkDiagnostics.filter(item => item.severity === 'warning').length;
            status.textContent = `${result.valid_row_count} learner row(s) checked · ${errors} error(s) · ${warnings} warning(s). ${errors ? 'Correct the errors before importing.' : 'Review all warnings before confirming.'}`;
            status.className = errors ? 'mt-3 text-xs text-rose-700' : (warnings ? 'mt-3 text-xs text-amber-800' : 'mt-3 text-xs text-emerald-700');
        }

        async function previewBulkStudents(event) {
            const file = event.target.files?.[0];
            const status = document.getElementById('bulk-student-status');
            pendingBulkStudents = [];
            pendingBulkDiagnostics = [];
            bulkStudentImportValid = false;
            renderBulkStudentPreview();
            if (!file) return;
            status.textContent = `Reading ${file.name}…`;
            try {
                const extension = file.name.split('.').pop()?.toLowerCase();
                if (extension === 'csv' || extension === 'txt') {
                    pendingBulkStudents = mapBulkStudentRows(parseDelimitedStudentRows(await file.text()));
                } else if (extension === 'xls' || extension === 'xlsx') {
                    if (!window.XLSX) throw new Error('Excel import library could not be loaded.');
                    const workbook = XLSX.read(await file.arrayBuffer(), { type: 'array' });
                    const sheetName = workbook.SheetNames[0];
                    if (!sheetName) throw new Error('The Excel file does not contain a worksheet.');
                    const matrix = XLSX.utils.sheet_to_json(workbook.Sheets[sheetName], { header: 1, defval: '', blankrows: false, raw: false });
                    pendingBulkStudents = mapBulkStudentRows(matrix.map((cells, index) => ({ cells, line: index + 1 })));
                } else {
                    throw new Error('Choose CSV, TXT, XLS, or XLSX.');
                }
                if (!pendingBulkStudents.length) throw new Error('No valid learner rows were found.');
                renderBulkStudentPreview();
                await validateBulkStudentPreview();
            } catch (error) {
                pendingBulkStudents = [];
                pendingBulkDiagnostics = [];
                bulkStudentImportValid = false;
                renderBulkStudentPreview();
                status.textContent = error.message || 'Learner file could not be read.';
                status.className = 'mt-3 text-xs text-rose-700';
            }
        }

        async function confirmBulkStudentImport() {
            if (!pendingBulkStudents.length || !bulkStudentImportValid) {
                showToast('Correct the learner import errors and run the preview checks again.', 'error');
                return;
            }
            const warningCount = pendingBulkDiagnostics.filter(item => item.severity === 'warning').length;
            if (warningCount && !window.confirm(`The preflight check found ${warningCount} warning(s). Possible duplicate names will not be merged automatically. Continue with the import?`)) return;
            const status = document.getElementById('bulk-student-status');
            const data = new FormData();
            data.append('action', 'bulk_import');
            data.append('year', document.getElementById('enrolment-year-filter')?.value || CURRENT_ACADEMIC_YEAR);
            data.append('term', document.getElementById('enrolment-term-filter')?.value && document.getElementById('enrolment-term-filter').value !== '0' ? document.getElementById('enrolment-term-filter').value : '1');
            data.append('students_json', JSON.stringify(pendingBulkStudents));
            if (CURRENT_USER.isAdmin) {
                const schoolCode = document.getElementById('student-school-filter')?.value;
                const school = schoolCode && schoolCode !== 'ALL' ? SCHOOLS.find(item => item.code === schoolCode) : null;
                data.append('school_id', String(school?.id || 0));
            } else {
                data.append('school_id', String(CURRENT_USER.schoolId || 0));
            }
            if (Number(data.get('school_id')) < 1) {
                status.textContent = 'Select a valid school before importing.';
                return;
            }
            status.textContent = 'Importing learners…';
            try {
                const response = await fetch(appUrl('api/students.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Bulk learner import failed.');
                pendingBulkStudents = [];
                pendingBulkDiagnostics = [];
                bulkStudentImportValid = false;
                renderBulkStudentPreview();
                status.textContent = result.message;
                showToast(result.message, 'success');
                await loadStudentsData();
            } catch (error) {
                status.textContent = error.message;
                status.className = 'mt-3 text-xs text-rose-700';
            }
        }

        function openStudentEntry() {
            const form = document.getElementById('student-entry-form');
            if (!form || form.dataset.saving === 'true') return;
            if (!form.classList.contains('hidden')) {
                if (formHasUnsavedChanges(form) && !window.confirm('Discard unsaved learner details?')) return;
                form.reset();
                form.classList.add('hidden');
                const status = document.getElementById('student-entry-status');
                status.textContent = '';
                status.className = 'mt-2 text-xs';
                return;
            }
            form.reset();
            const status = document.getElementById('student-entry-status');
            status.textContent = '';
            status.className = 'mt-2 text-xs';
            setFormStateBaseline(form);
            form.classList.remove('hidden');
        }

        async function saveStudentEntry(event) {
            event.preventDefault();
            const form = document.getElementById('student-entry-form');
            if (form.dataset.saving === 'true') return;
            const data = new FormData(form);
            data.append('action', 'create');
            if (CURRENT_USER.isAdmin && !data.has('school_id')) data.append('school_id', String(CURRENT_USER.schoolId));
            const status = document.getElementById('student-entry-status');
            const submitButton = form.querySelector('[type="submit"]');
            const originalButtonMarkup = submitButton?.innerHTML || '';
            form.dataset.saving = 'true';
            status.textContent = 'Saving enrolment…';
            if (submitButton) {
                submitButton.disabled = true;
                submitButton.setAttribute('aria-busy', 'true');
                submitButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1" aria-hidden="true"></i> Saving…';
            }
            try {
                const response = await fetch(appUrl('api/students.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Enrolment could not be saved.');
                status.textContent = result.message;
                form.reset();
                setFormStateBaseline(form);
                form.classList.add('hidden');
                showToast('Learner registered successfully.', 'success');
                loadStudentsData();
            } catch (error) {
                status.textContent = error.message || 'Enrolment could not be saved.';
                status.className = 'mt-2 text-xs text-rose-700';
            } finally {
                form.dataset.saving = 'false';
                if (submitButton) {
                    submitButton.disabled = false;
                    submitButton.removeAttribute('aria-busy');
                    submitButton.innerHTML = originalButtonMarkup;
                }
            }
        }

        async function updateStudentGrade(enrolmentId, grade) {
            const data = new FormData();
            data.append('action', 'update_grade');
            data.append('enrolment_id', String(enrolmentId));
            data.append('grade_or_class', grade);
            data.append('year', document.getElementById('enrolment-year-filter').value);
            data.append('term', String(STUDENTS_DATA.find(student => student.enrolmentId === enrolmentId)?.term || 1));
            data.append('school_id', String(CURRENT_USER.isAdmin ? (STUDENTS_DATA.find(student => student.enrolmentId === enrolmentId)?.schoolDbId || 0) : CURRENT_USER.schoolId || 0));
            try {
                const response = await fetch(appUrl('api/students.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Grade/form update failed.');
                showToast(result.message, 'success');
                loadStudentsData();
            } catch (error) {
                showToast(error.message, 'error');
            }
        }

        async function completeForm5Year() {
            if (!window.confirm('Complete all currently enrolled Form 5 records for this school and academic year? Their enrolment history will remain available, and student status will become graduated.')) return;
            const data = new FormData();
            data.append('action', 'complete_form5');
            data.append('year', document.getElementById('enrolment-year-filter').value);
            data.append('term', '3');
            if (CURRENT_USER.isAdmin) {
                const studentSchool = document.getElementById('student-school-filter');
                const school = DATABASE_SCHOOLS.find(item => item.code === (studentSchool?.value || 'ALL'));
                if (!school) {
                    showToast('Select one school before completing its Form 5 year.', 'error');
                    return;
                } else {
                    data.append('school_id', String(school.id));
                }
            } else if (CURRENT_USER.schoolId) {
                data.append('school_id', String(CURRENT_USER.schoolId));
            }
            try {
                const response = await fetch(appUrl('api/students.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Form 5 completion failed.');
                showToast(result.message, 'success');
                loadStudentsData();
            } catch (error) {
                showToast(error.message, 'error');
            }
        }

        function getStaffDateCountdown(dateValue) {
            const parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(dateValue || ''));
            if (!parts) return null;
            const targetYear = Number(parts[1]);
            const targetMonth = Number(parts[2]);
            const targetDay = Number(parts[3]);
            const targetTime = Date.UTC(targetYear, targetMonth - 1, targetDay);
            const targetDate = new Date(targetTime);
            if (targetDate.getUTCFullYear() !== targetYear || targetDate.getUTCMonth() !== targetMonth - 1 || targetDate.getUTCDate() !== targetDay) return null;

            const today = new Date();
            const todayTime = Date.UTC(today.getFullYear(), today.getMonth(), today.getDate());
            const dayLength = 86400000;
            if (targetTime < todayTime) return { overdue: true, days: Math.floor((todayTime - targetTime) / dayLength) };
            if (targetTime === todayTime) return { dueToday: true, months: 0, days: 0 };

            const addCalendarMonths = count => {
                const monthIndex = today.getFullYear() * 12 + today.getMonth() + count;
                const year = Math.floor(monthIndex / 12);
                const month = monthIndex % 12;
                const day = Math.min(today.getDate(), new Date(Date.UTC(year, month + 1, 0)).getUTCDate());
                return Date.UTC(year, month, day);
            };
            let months = (targetYear - today.getFullYear()) * 12 + (targetMonth - 1 - today.getMonth());
            while (months > 0 && addCalendarMonths(months) > targetTime) months -= 1;
            const days = Math.round((targetTime - addCalendarMonths(months)) / dayLength);
            return { overdue: false, months, days };
        }

        function renderStaffContractAlerts() {
            const container = document.getElementById('staff-contract-alerts');
            if (!container) return;
            const reminders = [];
            let missingDates = 0;
            STAFF_DATA.filter(staff => staff.category === 'teaching' && staff.status === 'active').forEach(staff => {
                if (staff.contractType === 'temporary') {
                    if (!staff.contractEndDate) {
                        missingDates += 1;
                        return;
                    }
                    const countdown = getStaffDateCountdown(staff.contractEndDate);
                    if (countdown) reminders.push({ staff, type: 'Temporary contract', date: staff.contractEndDate, countdown });
                    else missingDates += 1;
                    return;
                }
                if (staff.contractType === 'permanent') {
                    if (!staff.retirementDate) {
                        missingDates += 1;
                        return;
                    }
                    const countdown = getStaffDateCountdown(staff.retirementDate);
                    if (!countdown) {
                        missingDates += 1;
                        return;
                    }
                    if (countdown.overdue || countdown.dueToday || countdown.months < 12 || (countdown.months === 12 && countdown.days === 0)) {
                        reminders.push({ staff, type: 'Permanent-teacher retirement', date: staff.retirementDate, countdown });
                    }
                    return;
                }
                missingDates += 1;
            });

            container.innerHTML = `
                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3"><div class="text-xl font-bold text-amber-900">${reminders.length}</div><div class="text-xs text-amber-800">Contract or retirement reminders</div></div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-4 py-3"><div class="text-xl font-bold text-slate-800">${missingDates}</div><div class="text-xs text-slate-600">Teacher records needing date details</div></div>
                </div>
                `;
        }

        function renderStaffTable() {
            const tbody = document.getElementById('staff-table-body');
            const query = document.getElementById('staff-search-input').value.toLowerCase();
            const categoryFilter = document.getElementById('staff-category-filter')?.value || 'ALL';
            const filtered = STAFF_DATA.filter(sf => {
                const matchSchool = (currentSchoolFilter === 'ALL' || sf.schoolCode === (SCHOOLS.find(school => school.id === currentSchoolFilter)?.code || currentSchoolFilter));
                const matchCategory = categoryFilter === 'ALL' || sf.category === categoryFilter;
                const matchQuery = `${sf.staffNumber} ${sf.firstName} ${sf.lastName} ${sf.schoolName} ${sf.categoryLabel} ${sf.jobTitle} ${sf.subject} ${sf.additionalSubjects.join(' ')} ${sf.qualification} ${sf.phone} ${sf.phoneSecondary} ${sf.contactEmail} ${sf.employmentHistory} ${sf.statusLabel}`.toLowerCase().includes(query);
                return matchSchool && matchCategory && matchQuery;
            });

            tbody.innerHTML = filtered.length ? filtered.map(sf => `
                <tr class="hover:bg-slate-50">
                    <td class="py-3 px-4 font-mono font-semibold text-ame-navy">${escapeHTML(sf.staffNumber)}</td>
                    <td class="py-3 px-4 font-bold text-slate-800">${escapeHTML(sf.firstName)} ${escapeHTML(sf.lastName)}</td>
                    <td class="py-3 px-4 text-slate-600">${escapeHTML(sf.schoolName)}</td>
                    <td class="py-3 px-4 font-medium ${sf.category === 'teaching' ? 'text-ame-green' : 'text-slate-600'}"><span class="rounded-full border px-2 py-1 text-[11px] ${sf.category === 'teaching' ? 'border-emerald-200 bg-emerald-50' : 'border-slate-200 bg-slate-100'}">${sf.category === 'teaching' ? 'Academic staff' : sf.category === 'non_teaching' ? 'Non-academic staff' : 'Other record'}</span></td>
                    <td class="py-3 px-4 text-slate-600">${escapeHTML([sf.subject, ...sf.additionalSubjects].filter(Boolean).join(', ') || '—')}</td>
                    <td class="py-3 px-4 text-slate-600">${escapeHTML(sf.qualification || '—')}</td>
                    <td class="py-3 px-4 text-slate-600">${escapeHTML(sf.jobTitle || '—')}</td>
                    <td class="py-3 px-4 text-slate-600">${escapeHTML([sf.phone, sf.phoneSecondary, sf.contactEmail].filter(Boolean).join(' · ') || '—')}</td>
                    <td class="py-3 px-4 text-slate-600"><span class="block max-w-xs whitespace-pre-wrap">${escapeHTML(sf.employmentHistory || '—')}</span></td>
                    <td class="py-3 px-4"><span class="rounded-full border px-2 py-1 font-semibold text-[11px] ${sf.status === 'active' ? 'border-emerald-200 bg-emerald-50 text-ame-green' : 'border-slate-200 bg-slate-100 text-slate-600'}">${escapeHTML(sf.statusLabel)}</span></td>
                    ${CURRENT_USER.isAdmin || CURRENT_USER.roleCode === 'PRINCIPAL' ? `<td class="py-3 px-4 text-right">${CURRENT_USER.isAdmin && sf.id > 0 ? `<button onclick="editStaffDetails(${sf.id})" class="mr-1 rounded-md border border-slate-300 bg-white px-2 py-1 text-[11px] font-semibold text-slate-700">Edit details</button>` : ''}${sf.accountOnly ? '<span class="rounded-full border border-sky-200 bg-sky-50 px-2 py-1 text-[11px] font-semibold text-sky-700">Account synced</span>' : sf.category === 'teaching' ? `<button onclick="editTeacherContract(${sf.id})" class="rounded-md border border-slate-300 bg-white px-2 py-1 text-[11px] font-semibold text-slate-700">${sf.contractType ? 'Edit contract' : 'Set contract'}</button>` : '<span class="rounded-full border border-slate-200 bg-slate-100 px-2 py-1 text-[11px] font-semibold text-slate-600">Record-only</span>'}</td>` : ''}
                </tr>
            `).join('') : `<tr><td colspan="${CURRENT_USER.isAdmin || CURRENT_USER.roleCode === 'PRINCIPAL' ? 11 : 10}" class="px-4 py-5 text-slate-500">No staff records found for this school scope.</td></tr>`;
        }

        async function loadStaffData() {
            const staffSchool = document.getElementById('staff-school-filter');
            const selectedSchool = CURRENT_USER.isAdmin && staffSchool ? staffSchool.value : (CURRENT_USER.isAdmin ? getStaffSchoolCode() : CURRENT_USER.schoolCode);
            const params = new URLSearchParams({ school: selectedSchool });
            try {
                const response = await fetch(appUrl(`api/staff.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Staff records could not be loaded.');
                STAFF_DATA = result.staff.map(row => ({
                    id: Number(row.id),
                    accountOnly: Boolean(Number(row.account_only)),
                    schoolDbId: Number(row.school_id),
                    staffNumber: row.staff_number,
                    firstName: row.first_name,
                    lastName: row.last_name,
                    schoolCode: row.school_code,
                    schoolName: row.school_name,
                    category: row.staff_category,
                    categoryLabel: (row.staff_category || 'teaching').replace('_', ' ').replace(/^./, c => c.toUpperCase()),
                    jobTitle: row.job_title || '',
                    subject: row.subject || '',
                    additionalSubjects: (() => { try { const values = typeof row.additional_subjects === 'string' ? JSON.parse(row.additional_subjects) : row.additional_subjects; return Array.isArray(values) ? values : []; } catch (_) { return []; } })(),
                    qualification: row.qualification || '',
                    phone: row.phone || '',
                    phoneSecondary: row.phone_secondary || '',
                    contactEmail: row.contact_email || '',
                    employmentHistory: row.employment_history || '',
                    status: row.status,
                    statusLabel: (row.status || 'active').replace('_', ' ').replace(/^./, c => c.toUpperCase()),
                    contractType: row.contract_type || '',
                    contractStartDate: row.contract_start_date || '',
                    contractDurationMonths: row.contract_duration_months || '',
                    contractEndDate: row.contract_end_date || '',
                    retirementDate: row.retirement_date || ''
                }));
                document.getElementById('staff-directory-summary').textContent = `${STAFF_DATA.length} staff record${STAFF_DATA.length === 1 ? '' : 's'} in the selected school scope.`;
                renderStaffContractAlerts();
                renderStaffTable();
            } catch (error) {
                STAFF_DATA = [];
                const alertContainer = document.getElementById('staff-contract-alerts');
                if (alertContainer) alertContainer.innerHTML = `<p class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2.5 text-xs text-rose-800">Staff contract reminders could not be loaded: ${escapeHTML(error.message)}</p>`;
                document.getElementById('staff-table-body').innerHTML = `<tr><td colspan="${CURRENT_USER.isAdmin || CURRENT_USER.roleCode === 'PRINCIPAL' ? 11 : 10}" class="px-4 py-5 text-rose-700">${escapeHTML(error.message)}</td></tr>`;
            }
        }

        function getStaffSchoolCode() {
            if (currentSchoolFilter === 'ALL') return 'ALL';
            return SCHOOLS.find(school => school.id === currentSchoolFilter)?.code || 'ALL';
        }

        function openStaffEntry() {
            const form = document.getElementById('staff-entry-form');
            if (!form) return;
            if (form.classList.contains('hidden')) {
                form.reset();
                form.elements.namedItem('staff_id').value = '';
                const school = form.elements.namedItem('school_id');
                const category = form.elements.namedItem('staff_category');
                if (school) school.disabled = false;
                if (category) category.disabled = false;
                document.getElementById('staff-entry-heading').textContent = 'Add staff member';
                document.getElementById('staff-entry-mode-help').textContent = '';
                document.getElementById('staff-entry-submit').textContent = 'Save staff member';
                document.getElementById('staff-entry-cancel').classList.add('hidden');
                document.getElementById('staff-entry-status').textContent = '';
            }
            form.classList.toggle('hidden');
        }

        function editStaffDetails(staffId) {
            if (!CURRENT_USER.isAdmin) return;
            const staff = STAFF_DATA.find(row => row.id === Number(staffId));
            const form = document.getElementById('staff-entry-form');
            if (!staff || !form || staff.id < 1) return;

            form.reset();
            form.elements.namedItem('staff_id').value = String(staff.id);
            form.elements.namedItem('school_id').value = String(staff.schoolDbId);
            form.elements.namedItem('school_id').disabled = true;
            form.elements.namedItem('staff_number').value = staff.staffNumber || '';
            form.elements.namedItem('first_name').value = staff.firstName || '';
            form.elements.namedItem('last_name').value = staff.lastName || '';
            form.elements.namedItem('staff_category').value = staff.category || 'other';
            form.elements.namedItem('staff_category').disabled = true;
            form.elements.namedItem('job_title').value = staff.jobTitle || '';
            form.elements.namedItem('subject').value = staff.subject || '';
            form.elements.namedItem('additional_subjects').value = staff.additionalSubjects.join(', ');
            form.elements.namedItem('qualification').value = staff.qualification || '';
            form.elements.namedItem('phone').value = staff.phone || '';
            form.elements.namedItem('phone_secondary').value = staff.phoneSecondary || '';
            form.elements.namedItem('contact_email').value = staff.contactEmail || '';
            form.elements.namedItem('status').value = staff.status || 'active';
            form.elements.namedItem('employment_history').value = staff.employmentHistory || '';
            document.getElementById('staff-entry-heading').textContent = 'Edit staff details';
            document.getElementById('staff-entry-mode-help').textContent = 'Updates the staff directory record. Login credentials and login email are not changed.';
            document.getElementById('staff-entry-submit').textContent = 'Save changes';
            document.getElementById('staff-entry-cancel').classList.remove('hidden');
            document.getElementById('staff-entry-status').textContent = '';
            form.classList.remove('hidden');
            form.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        function cancelStaffEntry() {
            const form = document.getElementById('staff-entry-form');
            if (!form) return;
            form.reset();
            form.elements.namedItem('staff_id').value = '';
            const school = form.elements.namedItem('school_id');
            const category = form.elements.namedItem('staff_category');
            if (school) school.disabled = false;
            if (category) category.disabled = false;
            document.getElementById('staff-entry-heading').textContent = 'Add staff member';
            document.getElementById('staff-entry-mode-help').textContent = '';
            document.getElementById('staff-entry-submit').textContent = 'Save staff member';
            document.getElementById('staff-entry-cancel').classList.add('hidden');
            document.getElementById('staff-entry-status').textContent = '';
            form.classList.add('hidden');
        }

        async function saveStaffEntry(event) {
            event.preventDefault();
            const form = document.getElementById('staff-entry-form');
            const status = document.getElementById('staff-entry-status');
            if (!form || !status) return;
            const data = new FormData(form);
            const staffId = Number(data.get('staff_id') || 0);
            if (staffId > 0) {
                const staff = STAFF_DATA.find(row => row.id === staffId);
                if (!CURRENT_USER.isAdmin || !staff) {
                    showToast('This staff record is not available for editing.', 'error');
                    return;
                }
                data.append('action', 'update_details');
                data.append('school_id', String(staff.schoolDbId));
                data.delete('staff_category');
            } else {
                data.append('action', 'create');
                if (!CURRENT_USER.isAdmin && CURRENT_USER.schoolId) data.append('school_id', String(CURRENT_USER.schoolId));
            }
            status.textContent = staffId > 0 ? 'Saving staff details…' : 'Saving staff record…';
            try {
                const response = await fetch(appUrl('api/staff.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || (staffId > 0 ? 'Staff details could not be saved.' : 'Staff record could not be saved.'));
                status.textContent = result.message;
                showToast(result.message, 'success');
                cancelStaffEntry();
                await loadStaffData();
            } catch (error) {
                status.textContent = error.message;
                showToast(error.message, 'error');
            }
        }

        function toggleTeacherContractEditorFields() {
            const type = document.getElementById('teacher-contract-type-edit')?.value || 'temporary';
            document.getElementById('teacher-contract-duration-wrap')?.classList.toggle('hidden', type !== 'temporary');
            document.getElementById('teacher-contract-retirement-wrap')?.classList.toggle('hidden', type !== 'permanent');
            const duration = document.getElementById('teacher-contract-duration');
            const retirement = document.getElementById('teacher-contract-retirement');
            if (duration) duration.required = type === 'temporary';
            if (retirement) retirement.required = type === 'permanent';
        }

        function editTeacherContract(staffId) {
            const staff = STAFF_DATA.find(row => row.id === Number(staffId));
            if (!staff) return;
            const form = document.getElementById('teacher-contract-form');
            if (!form) return;
            form.classList.remove('hidden');
            document.getElementById('teacher-contract-staff-id').value = String(staff.id);
            document.getElementById('teacher-contract-subject').value = staff.subject || '';
            document.getElementById('teacher-contract-additional-subjects').value = Array.isArray(staff.additionalSubjects) ? staff.additionalSubjects.join(', ') : '';
            document.getElementById('teacher-contract-qualification').value = staff.qualification || '';
            document.getElementById('teacher-contract-job-title').value = staff.jobTitle || 'Teacher';
            document.getElementById('teacher-contract-phone').value = staff.phone || '';
            document.getElementById('teacher-contract-email').value = staff.contactEmail || '';
            document.getElementById('teacher-contract-history').value = staff.employmentHistory || '';
            document.getElementById('teacher-contract-type-edit').value = staff.contractType || 'temporary';
            document.getElementById('teacher-contract-start').value = staff.contractStartDate || '';
            document.getElementById('teacher-contract-duration').value = staff.contractDurationMonths || '';
            document.getElementById('teacher-contract-retirement').value = staff.retirementDate || '';
            toggleTeacherContractEditorFields();
            form.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        function cancelTeacherContractForm() {
            document.getElementById('teacher-contract-form')?.classList.add('hidden');
            const status = document.getElementById('teacher-contract-status');
            if (status) status.textContent = '';
        }

        async function saveTeacherContract(event) {
            event.preventDefault();
            const form = document.getElementById('teacher-contract-form');
            if (!form) return;
            const data = new FormData(form);
            data.append('action', 'update_contract');
            const staffId = Number(data.get('staff_id') || 0);
            const staff = STAFF_DATA.find(row => row.id === staffId);
            const schoolId = CURRENT_USER.isAdmin ? (staff?.schoolDbId || 0) : (CURRENT_USER.schoolId || 0);
            data.append('school_id', String(schoolId));
            if (!staff || schoolId < 1) {
                showToast('This teacher record is missing an authorized school scope.', 'error');
                return;
            }
            const status = document.getElementById('teacher-contract-status');
            status.textContent = 'Saving teacher details…';
            try {
                const response = await fetch(appUrl('api/staff.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Teacher details could not be saved.');
                status.textContent = result.message;
                showToast(result.message, 'success');
                await loadStaffData();
                form.classList.add('hidden');
            } catch (error) {
                status.textContent = error.message;
                showToast(error.message, 'error');
            }
        }

        async function commitStaffPdfImport() {
            if (!pendingStaffImport.length) {
                const status = document.getElementById('staff-import-status');
                if (status) status.textContent = 'There are no staff rows to import.';
                return;
            }
            const data = new FormData();
            data.append('action', 'import');
            data.append('staff_json', JSON.stringify(pendingStaffImport));
            if (CURRENT_USER.isAdmin) {
                const selectedCode = document.getElementById('staff-school-filter')?.value;
                const selectedSchool = selectedCode && selectedCode !== 'ALL' ? SCHOOLS.find(school => school.code === selectedCode) : null;
                if (selectedSchool) data.append('school_id', String(selectedSchool.id));
            } else if (CURRENT_USER.schoolId) {
                data.append('school_id', String(CURRENT_USER.schoolId));
            }
            const status = document.getElementById('staff-import-status');
            status.textContent = 'Validating and importing staff…';
            try {
                const response = await fetch(appUrl('api/staff.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Staff import failed.');
                status.textContent = result.message;
                pendingStaffImport = [];
                await loadStaffData();
            } catch (error) {
                status.textContent = error.message;
            }
        }

        function getFilteredStaffRows() {
            const query = document.getElementById('staff-search-input')?.value.trim().toLowerCase() || '';
            const categoryFilter = document.getElementById('staff-category-filter')?.value || 'ALL';
            const selectedSchool = getStaffSchoolCode();
            return STAFF_DATA.filter(staff => {
                const inSchool = selectedSchool === 'ALL' || staff.schoolCode === selectedSchool;
                const inCategory = categoryFilter === 'ALL' || staff.category === categoryFilter;
                const searchable = `${staff.staffNumber} ${staff.firstName} ${staff.lastName} ${staff.schoolName} ${staff.categoryLabel} ${staff.jobTitle} ${staff.subject} ${staff.additionalSubjects.join(' ')} ${staff.qualification} ${staff.phone} ${staff.phoneSecondary} ${staff.contactEmail} ${staff.employmentHistory} ${staff.statusLabel}`.toLowerCase();
                return inSchool && inCategory && searchable.includes(query);
            });
        }

        function getStaffExportRecords() {
            return getFilteredStaffRows().map(staff => ({
                'Employee ID': staff.staffNumber,
                'First name': staff.firstName,
                'Last name': staff.lastName,
                'School': staff.schoolName,
                'Staff category': staff.categoryLabel,
                'Job title': staff.jobTitle,
                'Subject': [staff.subject, ...staff.additionalSubjects].filter(Boolean).join(', '),
                'Qualification': staff.qualification,
                'Phone': staff.phone,
                'Second phone': staff.phoneSecondary,
                'Contact email': staff.contactEmail,
                'Employment history': staff.employmentHistory,
                'Status': staff.statusLabel,
                'Contract type': staff.contractType,
                'Contract start': staff.contractStartDate,
                'Contract end': staff.contractEndDate,
                'Retirement date': staff.retirementDate
            }));
        }

        function downloadStaffCsv(records, fileName) {
            if (!records.length) {
                showToast('There are no staff records matching the current filters.', 'error');
                return;
            }
            const headers = Object.keys(records[0]);
            const quote = value => `"${String(value ?? '').replace(/"/g, '""')}"`;
            const csv = [headers, ...records.map(record => headers.map(header => record[header] || ''))]
                .map(row => row.map(quote).join(',')).join('\r\n');
            const blob = new Blob(['\uFEFFsep=,\r\n', csv], { type: 'text/csv;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = fileName;
            link.click();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        }

        function exportStaffCsv() {
            downloadStaffCsv(getStaffExportRecords(), `staff-register-${getStaffSchoolCode().toLowerCase()}.csv`);
        }

        function exportStaffExcel() {
            if (!window.XLSX) {
                showToast('Excel export library could not be loaded.', 'error');
                return;
            }
            const records = getStaffExportRecords();
            if (!records.length) {
                showToast('There are no staff records matching the current filters.', 'error');
                return;
            }
            const workbook = window.XLSX.utils.book_new();
            const worksheet = window.XLSX.utils.json_to_sheet(records);
            window.XLSX.utils.book_append_sheet(workbook, worksheet, 'Staff Register');
            window.XLSX.writeFile(workbook, `staff-register-${getStaffSchoolCode().toLowerCase()}.xlsx`);
        }

        function exportStaffPdf() {
            if (!window.jspdf?.jsPDF) {
                showToast('PDF export library could not be loaded.', 'error');
                return;
            }
            const rows = getFilteredStaffRows();
            if (!rows.length) {
                showToast('There are no staff records matching the current filters.', 'error');
                return;
            }
            const { jsPDF } = window.jspdf;
            const pdf = new jsPDF({ orientation: 'landscape', format: 'a3' });
            pdf.setFontSize(16);
            pdf.text('AME Schools Board - Staff Register', 14, 16);
            pdf.setFontSize(9);
            pdf.text(`Generated ${new Date().toLocaleDateString()} | ${CURRENT_USER.isAdmin ? getStaffSchoolCode() : CURRENT_USER.schoolName}`, 14, 23);
            let y = 33;
            const headers = ['Staff no.', 'Name', 'School', 'Category', 'Job title', 'Subject', 'Qualification', 'Contact', 'Employment history', 'Status'];
            const widths = [25, 38, 42, 28, 38, 32, 40, 42, 68, 25];
            const xs = [14, 39, 77, 119, 147, 185, 217, 257, 299, 367];
            const clip = (value, limit) => {
                const text = String(value || '-');
                return text.length > limit ? `${text.slice(0, limit - 3)}...` : text;
            };
            pdf.setFont(undefined, 'bold');
            headers.forEach((value, i) => pdf.text(value, xs[i], y));
            pdf.setFont(undefined, 'normal');
            pdf.setFontSize(7.5);
            y += 7;
            rows.forEach(staff => {
                const values = [clip(staff.staffNumber, 80), clip(`${staff.firstName} ${staff.lastName}`, 120), clip(staff.schoolName, 140), clip(staff.categoryLabel, 80), clip(staff.jobTitle, 250), clip([staff.subject, ...staff.additionalSubjects].filter(Boolean).join(', '), 350), clip(staff.qualification, 250), clip([staff.phone, staff.contactEmail].filter(Boolean).join('\n'), 220), clip(staff.employmentHistory, 700), clip(staff.statusLabel, 80)];
                const wrapped = values.map((value, i) => pdf.splitTextToSize(String(value), widths[i]));
                const rowHeight = Math.max(...wrapped.map(lines => lines.length)) * 5 + 3;
                if (y + rowHeight > 280) {
                    pdf.addPage();
                    y = 18;
                    pdf.setFontSize(7);
                    pdf.setFont(undefined, 'bold');
                    headers.forEach((value, i) => pdf.text(value, xs[i], y));
                    pdf.setFont(undefined, 'normal');
                    pdf.setFontSize(7.5);
                    y += 7;
                }
                wrapped.forEach((lines, i) => pdf.text(lines, xs[i], y));
                y += rowHeight;
            });
            pdf.save(`staff-register-${getStaffSchoolCode().toLowerCase()}.pdf`);
        }

        function renderFinanceLedger() {
            const tbody = document.getElementById('finance-levy-tbody');
            const financeSchool = document.getElementById('finance-school-filter');
            const financeCode = CURRENT_USER.isAdmin && financeSchool ? financeSchool.value : null;
            const scoped = financeCode && financeCode !== 'ALL'
                ? SCHOOLS.filter(school => school.code === financeCode)
                : getScopedSchools();
            const totalExp = scoped.reduce((sum, s) => sum + s.levyExpected, 0);
            const totalCol = scoped.reduce((sum, s) => sum + s.levyCollected, 0);

            document.getElementById('fin-levy-summary-pill').textContent = `Collected: E${totalCol.toLocaleString()} / E${totalExp.toLocaleString()}`;

            tbody.innerHTML = scoped.map(s => {
                const bal = Math.max(0, s.levyExpected - s.levyCollected);
                const pct = Math.min(100, Math.round((s.levyCollected / s.levyExpected) * 100));
                const barColor = pct === 100 ? 'bg-ame-green' : (pct >= 80 ? 'bg-ame-navy' : 'bg-amber-500');
                return `
                    <tr class="hover:bg-slate-50">
                        <td class="py-3 px-4 font-bold text-ame-navy">${s.name}</td>
                        <td class="py-3 px-4 text-right font-mono tabular-nums">E${s.levyExpected.toLocaleString()}</td>
                        <td class="py-3 px-4 text-right font-mono font-bold text-ame-green tabular-nums">E${s.levyCollected.toLocaleString()}</td>
                        <td class="py-3 px-4 text-right font-mono text-slate-500 tabular-nums">E${bal.toLocaleString()}</td>
                        <td class="py-3 px-4">
                            <div class="flex items-center gap-2">
                                <div class="flex-1 bg-slate-100 rounded-full h-1.5 overflow-hidden">
                                    <div class="${barColor} h-1.5 rounded-full" style="width: ${pct}%"></div>
                                </div>
                                <span class="font-mono font-bold text-[11px] w-9 text-right">${pct}%</span>
                            </div>
                        </td>
                    </tr>
                `;
            }).join('');
        }

        function filterDocumentsCategory(category) {
            ACTIVE_DOCUMENT_CATEGORY = category;
            document.querySelectorAll('.document-category-tab').forEach(button => {
                const active = button.dataset.documentCategory === category;
                button.setAttribute('aria-selected', active ? 'true' : 'false');
                button.classList.toggle('border-ame-green', active);
                button.classList.toggle('bg-ame-green', active);
                button.classList.toggle('text-white', active);
                button.classList.toggle('border-slate-300', !active);
                button.classList.toggle('bg-white', !active);
                button.classList.toggle('text-slate-700', !active);
            });
            renderDocumentsRepository();
        }

        function renderDocumentsRepository() {
            const hasFinance = ['system_admin', 'principal', 'bursar'].includes(currentRole);
            const grid = document.getElementById('documents-grid');
            const visibleDocs = DOCUMENTS_DATA.filter(d => !d.restrictedFinance || hasFinance);
            const query = (document.getElementById('documents-search')?.value || '').trim().toLowerCase();
            const filteredDocs = visibleDocs.filter(doc => {
                const matchesCategory = ACTIVE_DOCUMENT_CATEGORY === 'All' || doc.category === ACTIVE_DOCUMENT_CATEGORY;
                const matchesQuery = [
                    doc.title, doc.filename, doc.tags, doc.category, doc.school_name
                ].some(value => String(value || '').toLowerCase().includes(query));
                return matchesCategory && matchesQuery;
            });
            const localNow = new Date();
            const today = `${localNow.getFullYear()}-${String(localNow.getMonth() + 1).padStart(2, '0')}-${String(localNow.getDate()).padStart(2, '0')}`;
            let expiredCount = 0;
            let expiringCount = 0;
            visibleDocs.forEach(doc => {
                if (!doc.expires_on) return;
                const daysToExpiry = Math.floor((Date.parse(`${doc.expires_on}T00:00:00Z`) - Date.parse(`${today}T00:00:00Z`)) / 86400000);
                if (daysToExpiry < 0) expiredCount++;
                else if (daysToExpiry <= 30) expiringCount++;
            });
            document.getElementById('documents-expiry-summary').textContent = `${expiredCount} expired · ${expiringCount} expiring within 30 days`;

            grid.innerHTML = filteredDocs.length ? filteredDocs.map(doc => {
                const daysToExpiry = doc.expires_on
                    ? Math.floor((Date.parse(`${doc.expires_on}T00:00:00Z`) - Date.parse(`${today}T00:00:00Z`)) / 86400000)
                    : null;
                const expiryLabel = daysToExpiry === null
                    ? ''
                    : (daysToExpiry < 0 ? `Expired ${doc.expires_on}` : (daysToExpiry <= 30 ? `Expires ${doc.expires_on}` : `Expiry ${doc.expires_on}`));
                const expiryStyle = daysToExpiry === null
                    ? ''
                    : (daysToExpiry < 0 ? 'border-rose-200 bg-rose-50 text-rose-700' : (daysToExpiry <= 30 ? 'border-amber-200 bg-amber-50 text-amber-800' : 'border-slate-200 bg-slate-50 text-slate-600'));
                const canVerify = currentRole === 'system_admin' || currentRole === 'principal' || (currentRole === 'bursar' && doc.restrictedFinance);
                const tags = String(doc.tags || '').split(',').map(tag => tag.trim()).filter(Boolean);
                const uploadedBy = doc.category === 'Teacher Records' && doc.uploaded_by_name
                    ? `Uploaded by ${escapeHTML(doc.uploaded_by_name)} · `
                    : '';
                const fileType = doc.media_type === 'application/pdf'
                    ? 'PDF'
                    : (doc.media_type === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
                        ? 'Word document'
                        : doc.media_type.replace('image/', '').toUpperCase());
                const fileIcon = doc.restrictedFinance
                    ? 'fa-file-invoice-dollar'
                    : (doc.media_type === 'application/pdf' ? 'fa-file-pdf' : (doc.media_type.startsWith('image/') ? 'fa-file-image' : 'fa-file-word'));
                return `
                    <article class="bg-white p-4 rounded-xl border ${doc.restrictedFinance ? 'border-amber-200 bg-amber-50/20' : 'border-slate-200'} shadow-card">
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex min-w-0 items-center gap-3">
                                <div class="w-10 h-10 rounded-lg ${doc.restrictedFinance ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-ame-navy'} flex items-center justify-center shrink-0">
                                    <i class="fa-solid ${fileIcon} text-base"></i>
                                </div>
                                <div class="min-w-0">
                                    <div class="font-bold text-xs text-ame-navy break-words">${escapeHTML(doc.title || doc.filename)}</div>
                                    <div class="text-[11px] text-slate-500 break-words">${escapeHTML(doc.filename)} · ${escapeHTML(doc.school_name)} · ${escapeHTML(doc.category)} · ${fileType} · ${formatDocumentSize(doc.file_size_bytes)}</div>
                                </div>
                            </div>
                            <span class="shrink-0 rounded-full border px-2 py-1 text-[10px] font-bold ${doc.verification_status === 'verified' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-slate-200 bg-slate-50 text-slate-600'}">${doc.verification_status === 'verified' ? 'Verified' : 'Unverified'}</span>
                        </div>
                        <div class="mt-3 flex flex-wrap gap-1.5">
                            ${expiryLabel ? `<span class="rounded-full border px-2 py-1 text-[10px] font-semibold ${expiryStyle}">${escapeHTML(expiryLabel)}</span>` : ''}
                            ${tags.map(tag => `<span class="rounded-full bg-sky-50 px-2 py-1 text-[10px] font-medium text-sky-800">${escapeHTML(tag)}</span>`).join('')}
                        </div>
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
                            <span class="text-[10px] text-slate-500">${uploadedBy}${doc.verified_by_name ? `Verified by ${escapeHTML(doc.verified_by_name)} on ${escapeHTML(String(doc.verified_at || '').slice(0, 10))} · ` : ''}Added ${escapeHTML(String(doc.created_at || '').slice(0, 10))}</span>
                            <div class="flex gap-2">
                                ${canVerify ? `<button type="button" onclick="setDocumentVerification(${Number(doc.id)}, '${doc.verification_status === 'verified' ? 'unverified' : 'verified'}')" class="rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-[11px] font-semibold text-slate-700 hover:bg-slate-50">${doc.verification_status === 'verified' ? 'Revoke verification' : 'Mark verified'}</button>` : ''}
                                <a href="${appUrl('api/document-download.php?id=' + encodeURIComponent(doc.id))}" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-ame-green hover:bg-slate-50"><i class="fa-solid fa-download mr-1"></i> Download</a>
                            </div>
                        </div>
                    </article>`;
            }).join('') : `<div class="md:col-span-2 rounded-lg border border-dashed border-slate-300 bg-white p-6 text-sm text-slate-600">${visibleDocs.length ? 'No documents match this search.' : 'No documents are available in your school scope yet.'}</div>`;
        }

        async function loadDocumentsRepository() {
            try {
                const response = await fetch(appUrl('api/documents.php'));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Documents could not be loaded.');
                DOCUMENTS_DATA = result.documents.map(document => ({
                    id: document.id,
                    filename: document.original_filename,
                    title: document.title || '',
                    tags: document.tags || '',
                    uploaded_by_name: document.uploaded_by_name || '',
                    school_name: document.school_name,
                    category: document.category,
                    expires_on: document.expires_on,
                    verification_status: document.verification_status || 'unverified',
                    verified_at: document.verified_at,
                    verified_by_name: document.verified_by_name,
                    media_type: document.media_type,
                    file_size_bytes: Number(document.file_size_bytes || 0),
                    created_at: document.created_at,
                    restrictedFinance: document.category.toLowerCase() === 'financial'
                }));
                renderDocumentsRepository();
            } catch (error) {
                document.getElementById('documents-grid').innerHTML = '<div class="md:col-span-2 rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">The document repository could not be loaded.</div>';
            }
        }

        function renderAuditTable() {
            const tbody = document.getElementById('audit-table-body');
            if (!tbody) return;
            if (auditLoadError) {
                tbody.innerHTML = `<tr><td colspan="6" class="px-4 py-5 text-rose-700">Audit activity could not be loaded: ${escapeHTML(auditLoadError)}</td></tr>`;
                return;
            }
            tbody.innerHTML = auditEvents.length ? auditEvents.map(ev => `
                <tr class="hover:bg-slate-50">
                    <td class="py-3 px-4 font-mono text-[11px] text-slate-500 whitespace-nowrap">${escapeHTML(ev.time || '')}</td>
                    <td class="py-3 px-4 font-bold text-ame-navy">${escapeHTML(ev.actor || 'System')}${ev.role ? `<span class="ml-1 font-normal text-slate-500">${escapeHTML(ev.role)}</span>` : ''}</td>
                    <td class="py-3 px-4 font-medium text-ame-green">${escapeHTML(ev.scope || 'All Schools')}</td>
                    <td class="py-3 px-4"><span class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-[11px]">${escapeHTML(ev.module || '')}</span></td>
                    <td class="py-3 px-4"><span class="px-2 py-0.5 rounded ${ev.outcome === 'success' ? 'bg-emerald-50 text-emerald-800' : 'bg-rose-50 text-rose-800'} text-[11px]">${escapeHTML(ev.outcome === 'success' ? 'Successful' : ev.outcome === 'denied' ? 'Not allowed' : ev.outcome === 'failed' ? 'Failed' : 'Recorded')}</span></td>
                    <td class="py-3 px-4 text-slate-700">${escapeHTML(ev.detail || '')}</td>
                </tr>
            `).join('') : '<tr><td colspan="6" class="px-4 py-5 text-slate-500">No live audit activity recorded yet.</td></tr>';
        }

        // 7. MODALS & INTERACTIVE ACTIONS
        function openSchoolModal(schoolId) {
            const school = SCHOOLS.find(s => s.id === schoolId);
            if (!school) return;

            document.getElementById('modal-school-name').textContent = school.name;
            document.getElementById('modal-school-meta').textContent = `${school.code} • ${school.region} Region • ${school.inkhundla} Inkhundla`;

            const hasFinance = ['system_admin', 'principal', 'bursar'].includes(currentRole);
            const financeRow = (hasFinance && school.status === 'Active')
                ? `<div class="p-3.5 rounded-xl bg-emerald-50/70 border border-emerald-200 flex items-center justify-between">
                        <div>
                            <div class="text-[11px] font-bold uppercase text-ame-green">School Levy Mobilization</div>
                            <div class="text-xs text-slate-600 mt-0.5">Collected E${school.levyCollected.toLocaleString()} of E${school.levyExpected.toLocaleString()} target</div>
                        </div>
                        <span class="font-heading font-extrabold text-lg text-ame-green">${Math.round((school.levyCollected / school.levyExpected) * 100)}%</span>
                   </div>`
                : '';

            document.getElementById('modal-school-body').innerHTML = `
                <div class="grid grid-cols-3 gap-3">
                    <div class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                        <span class="text-[11px] text-slate-500 block">Enrolment</span>
                        <strong class="font-heading text-lg text-ame-navy">${school.enrolment.toLocaleString()}</strong>
                    </div>
                    <div class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                        <span class="text-[11px] text-slate-500 block">Teaching Staff</span>
                        <strong class="font-heading text-lg text-ame-navy">${school.teachers}</strong>
                    </div>
                    <div class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                        <span class="text-[11px] text-slate-500 block">Classrooms</span>
                        <strong class="font-heading text-lg text-ame-navy">${school.classrooms} (${school.ratio})</strong>
                    </div>
                </div>
                ${financeRow}
                <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200 space-y-1.5">
                    <div class="font-bold text-ame-navy">Infrastructure & Land Demarcation Status</div>
                    <p class="text-slate-600">${school.infraNote}</p>
                    <div class="text-[11px] font-mono text-slate-500 pt-1">GPS: ${school.lat.toFixed(4)}° S, ${school.lng.toFixed(4)}° E • ${school.landStatus}</div>
                </div>
                <div id="modal-school-profile-extra" class="space-y-3">
                    <p class="text-xs text-slate-500">Loading school contacts and documents…</p>
                </div>
            `;

            const modal = document.getElementById('school-modal');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            loadSchoolProfile(school);
        }

        async function loadSchoolProfile(school) {
            const requestId = ++schoolProfileRequestId;
            const target = document.getElementById('modal-school-profile-extra');
            if (!target) return;
            try {
                const response = await fetch(appUrl(`api/school-profile.php?school=${encodeURIComponent(school.code)}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'School profile details could not be loaded.');
                if (requestId !== schoolProfileRequestId || !document.getElementById('school-modal').classList.contains('flex')) return;
                const profile = result.school;
                const principal = result.principal;
                const details = [
                    ['Postal address', profile.postal_address],
                    ['School phone', profile.phone],
                    ['Fax / Cell', profile.fax_cell_phone],
                    ['School email', profile.email]
                ].filter(([, value]) => value);
                const leadership = [
                    {
                        role: 'Head teacher',
                        name: profile.head_teacher_name || principal?.name,
                        phone: profile.head_teacher_phone || (!profile.head_teacher_name ? principal?.phone : ''),
                        email: profile.head_teacher_email || (!profile.head_teacher_name ? principal?.email : ''),
                    },
                    { role: 'Deputy head', name: profile.deputy_head_name, phone: profile.deputy_head_phone },
                    { role: 'Senior leader', name: profile.senior_leader_name, phone: profile.senior_leader_phone },
                ].filter(contact => contact.name);
                if (principal && profile.head_teacher_name && principal.name !== profile.head_teacher_name) {
                    leadership.push({ role: 'Linked principal account', name: principal.name, phone: principal.phone, email: principal.email });
                }
                const docs = (result.documents || []).map(doc => `
                    <li class="flex flex-wrap items-center justify-between gap-2 py-1.5">
                        <span class="text-slate-700">${escapeHTML(doc.title || doc.original_filename)} <span class="text-slate-400">(${escapeHTML(doc.category)} · ${doc.media_type === 'application/pdf' ? 'PDF' : (doc.media_type === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' ? 'Word document' : 'Image')} · ${doc.verification_status === 'verified' ? 'verified' : 'unverified'})</span></span>
                        <a href="${appUrl('api/document-download.php?id=' + encodeURIComponent(doc.id))}" class="font-semibold text-ame-green hover:underline">Download</a>
                    </li>
                `).join('');
                target.innerHTML = `
                    <div class="rounded-xl border border-slate-200 bg-white p-3.5">
                        <h4 class="font-bold text-ame-navy">School contact details</h4>
                        ${details.length ? `<div class="mt-2 grid gap-2 sm:grid-cols-2">${details.map(([label, value]) => `<div><span class="block text-[10px] font-semibold uppercase text-slate-400">${label}</span><span class="text-slate-700">${escapeHTML(value)}</span></div>`).join('')}</div>` : '<p class="mt-2 text-slate-500">No school contact details have been recorded.</p>'}
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-white p-3.5">
                        <h4 class="font-bold text-ame-navy">School leadership</h4>
                        ${leadership.length ? `<div class="mt-2 grid gap-3 sm:grid-cols-2">${leadership.map(contact => `<div><span class="block text-[10px] font-semibold uppercase text-slate-400">${escapeHTML(contact.role)}</span><span class="text-slate-700">${escapeHTML(contact.name)}</span>${contact.phone ? `<span class="mt-0.5 block text-xs text-slate-500">${escapeHTML(contact.phone)}</span>` : ''}${contact.email ? `<span class="mt-0.5 block text-xs text-slate-500">${escapeHTML(contact.email)}</span>` : ''}</div>`).join('')}</div>` : '<p class="mt-2 text-slate-500">No school leadership details have been recorded.</p>'}
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-white p-3.5">
                        <h4 class="font-bold text-ame-navy">School documents</h4>
                        ${docs ? `<ul class="mt-2 divide-y divide-slate-100">${docs}</ul>` : '<p class="mt-2 text-slate-500">No downloadable school documents are available in your access scope.</p>'}
                    </div>
                `;
            } catch (error) {
                if (requestId !== schoolProfileRequestId) return;
                target.innerHTML = `<p class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">${escapeHTML(error.message)}</p>`;
            }
        }

        function closeSchoolModal() {
            schoolProfileRequestId++;
            const modal = document.getElementById('school-modal');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }

        function openReceiptModal() {
            if (CURRENT_USER.isAdmin) {
                showToast('System administrators can view school receipts but cannot record them.', 'error');
                return;
            }
            if (currentRole === 'secretary') {
                showToast('Access Denied (Section 6.1): Secretary role has zero financial access.', 'error');
                return;
            }
            const select = document.getElementById('receipt-school');
            const scoped = getScopedSchools();
            if (!scoped.length) {
                showToast('No institution is available in your authorized scope.', 'error');
                return;
            }
            select.innerHTML = scoped.map(s => `<option value="${escapeHTML(s.id)}">${escapeHTML(s.name)}</option>`).join('');
            select.disabled = scoped.length === 1 && !CURRENT_USER.isAdmin;
            document.getElementById('receipt-school-scope-note')?.classList.toggle('hidden', !select.disabled);

            const form = document.getElementById('receipt-form');
            form.reset();
            select.value = String(scoped[0].id);
            updateReceiptIncomeOptions();
            const today = new Date();
            const localToday = new Date(today.getTime() - today.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
            const dateInput = document.getElementById('receipt-date');
            dateInput.value = localToday;
            dateInput.max = localToday;
            toggleReceiptOtherChannel();
            toggleReceiptTransactionType();

            const modal = document.getElementById('receipt-modal');
            setFormStateBaseline(form);
            modal.classList.remove('hidden');
            modal.classList.add('flex');
        }

        function closeReceiptModal(force = false) {
            const form = document.getElementById('receipt-form');
            if (form?.dataset.saving === 'true' && !force) return;
            if (!force && formHasUnsavedChanges(form) && !window.confirm('Discard unsaved receipt changes?')) return;
            const modal = document.getElementById('receipt-modal');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }

        function captureFormState(form) {
            return JSON.stringify(Array.from(form.querySelectorAll('input, select, textarea')).map(field => [
                field.name || field.id,
                ['checkbox', 'radio'].includes(field.type) ? field.checked : field.value
            ]));
        }

        function setFormStateBaseline(form) {
            if (form) form.dataset.savedState = captureFormState(form);
        }

        function formHasUnsavedChanges(form) {
            return Boolean(form?.dataset.savedState && form.dataset.savedState !== captureFormState(form));
        }

        function toggleReceiptOtherChannel() {
            const select = document.getElementById('receipt-channel');
            const input = document.getElementById('receipt-channel-other');
            const otherChannel = select.value === 'Other';
            document.getElementById('receipt-channel-other-wrap')?.classList.toggle('hidden', !otherChannel);
            input.disabled = !otherChannel;
            input.required = otherChannel;
            if (!otherChannel) input.value = '';
        }

        function toggleReceiptTransactionType() {
            const type = document.getElementById('receipt-transaction-type')?.value || 'income';
            const incomeWrap = document.getElementById('receipt-income-type-wrap');
            const expenditureWrap = document.getElementById('receipt-expenditure-type-wrap');
            const incomeSelect = document.getElementById('receipt-type');
            const expenditureSelect = document.getElementById('receipt-expenditure-category');
            const descriptionLabel = document.getElementById('receipt-description-label');
            const descriptionInput = document.getElementById('receipt-description');
            incomeWrap?.classList.toggle('hidden', type !== 'income');
            expenditureWrap?.classList.toggle('hidden', type !== 'expenditure');
            if (incomeSelect) incomeSelect.required = type === 'income';
            if (expenditureSelect) expenditureSelect.required = type === 'expenditure';
            if (descriptionLabel) descriptionLabel.textContent = type === 'income' ? 'Income description' : 'Expenditure description';
            if (descriptionInput) {
                descriptionInput.placeholder = type === 'income'
                    ? 'e.g. Term 3 levy payment from parent'
                    : 'e.g. Repair of classroom roof';
            }
        }

        function updateReceiptIncomeOptions() {
            const schoolId = document.getElementById('receipt-school')?.value || '';
            const school = SCHOOLS.find(item => String(item.id) === schoolId);
            const restrictedSchool = Boolean(school && (
                ['AME-HS-01', 'AME-HS-02'].includes(school.code)
                || String(school.code || '').startsWith('AME-PR-')
            ));
            const feeOption = [...(document.getElementById('receipt-type')?.options || [])].find(option => option.value === 'School Fees');
            if (feeOption) {
                feeOption.disabled = restrictedSchool;
                if (restrictedSchool && feeOption.selected) {
                    document.getElementById('receipt-type').value = 'School Levy';
                }
            }
            document.getElementById('receipt-school-fee-policy')?.classList.toggle('hidden', !restrictedSchool);
        }

        async function submitLevyReceipt(e) {
            e.preventDefault();
            if (CURRENT_USER.isAdmin) {
                showToast('System administrators cannot record receipts.', 'error');
                return;
            }
            const formElement = document.getElementById('receipt-form');
            if (formElement.dataset.saving === 'true') return;
            const schoolId = document.getElementById('receipt-school').value;
            const school = SCHOOLS.find(item => String(item.id) === schoolId);
            const isAuthorizedSchool = getScopedSchools().some(item => String(item.id) === schoolId);
            const amountValue = document.getElementById('receipt-amount').value;
            const amount = Number(amountValue);
            const channelSelect = document.getElementById('receipt-channel').value;
            const channel = channelSelect === 'Other' ? document.getElementById('receipt-channel-other').value.trim() : channelSelect;
            const transactionDate = document.getElementById('receipt-date').value;
            const receiptType = document.getElementById('receipt-type').value;
            const transactionType = document.getElementById('receipt-transaction-type').value;
            const expenditureCategory = document.getElementById('receipt-expenditure-category').value;
            const description = document.getElementById('receipt-description').value.trim();
            const reference = document.getElementById('receipt-ref').value.trim();

            if (!description) {
                showToast('Enter a description for this transaction.', 'error');
                return;
            }

            if (!school || !isAuthorizedSchool || !Number.isFinite(amount) || amount <= 0 || !channel || !transactionDate ||
                (transactionType === 'income' && !receiptType) ||
                (transactionType === 'expenditure' && !expenditureCategory)) {
                showToast('Complete the transaction details with a valid institution, amount, channel, date, and category.', 'error');
                return;
            }

            const actorName = `${CURRENT_USER.name} (${CURRENT_USER.roleName})`;

            const form = new FormData();
            form.append('school_id', schoolId);
            form.append('amount', amountValue);
            form.append('channel', channelSelect);
            if (channelSelect === 'Other') form.append('other_channel', channel);
            form.append('transaction_date', transactionDate);
            form.append('transaction_type', transactionType);
            form.append('receipt_type', receiptType);
            form.append('expenditure_category', expenditureCategory);
            form.append('description', description);
            form.append('reference', reference);

            const submitButton = formElement.querySelector('[type="submit"]');
            const originalButtonMarkup = submitButton?.innerHTML || '';
            formElement.dataset.saving = 'true';
            if (submitButton) {
                submitButton.disabled = true;
                submitButton.setAttribute('aria-busy', 'true');
                submitButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1" aria-hidden="true"></i> Saving…';
            }
            try {
                const response = await fetch(appUrl('api/receipt.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: form
                });
                const payload = await response.json();
                if (!response.ok || !payload.success) {
                    throw new Error(payload.message || 'Receipt submission failed.');
                }

                if (receiptType === 'School Levy') school.levyCollected += amount;
                setFinanceReportDate(transactionDate);
                logAuditEvent(
                    actorName,
                    school.name,
                    'Finance Ledger',
                    `Recorded E${amount.toLocaleString()} ${receiptType} receipt via ${channel}: ${description}${reference ? ` (${reference})` : ''} on ${transactionDate}`
                );
                applyRBACAndFilters();
                formElement.reset();
                toggleReceiptOtherChannel();
                setFormStateBaseline(formElement);
                closeReceiptModal(true);
                showToast(`Receipt #${payload.receipt_number} saved.`, 'success');
                loadFinanceReport();
                if (CURRENT_USER.roleCode === 'BURSAR') loadBursarReceiptHistory();
            } catch (error) {
                showToast(error.message || 'Receipt could not be saved.', 'error');
            } finally {
                formElement.dataset.saving = 'false';
                if (submitButton) {
                    submitButton.disabled = false;
                    submitButton.removeAttribute('aria-busy');
                    submitButton.innerHTML = originalButtonMarkup;
                }
            }
        }

        function logAuditEvent(actor, scope, module, detail) {
            const now = new Date();
            const timestamp = now.toISOString().replace('T', ' ').substring(0, 19);
            auditEvents.unshift({ time: timestamp, actor, role: CURRENT_USER.roleName, scope, module, detail, outcome: 'success' });
            auditLoadError = '';
            renderAuditTable();
        }

        async function loadSchoolIssues() {
            const body = document.getElementById('school-issues-body');
            const summary = document.getElementById('school-issues-summary');
            if (!body || !summary) return;
            const params = new URLSearchParams();
            if (CURRENT_USER.isAdmin) params.set('school_id', document.getElementById('school-issue-school-filter')?.value || 'ALL');
            body.innerHTML = `<tr><td colspan="${CURRENT_USER.isAdmin ? 8 : (CURRENT_USER.roleCode === 'PRINCIPAL' ? 7 : 6)}" class="px-4 py-5 text-slate-500">Loading school needs…</td></tr>`;
            summary.textContent = 'Loading school needs…';
            document.getElementById('school-issues-attention-overdue').textContent = '—';
            document.getElementById('school-issues-attention-priority').textContent = '—';
            document.getElementById('school-issues-attention-due-soon').textContent = '—';
            try {
                const query = params.toString();
                const response = await fetch(appUrl(`api/school-issues.php${query ? `?${query}` : ''}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'School needs could not be loaded.');
                const issues = Array.isArray(result.issues) ? result.issues : [];
                const staff = Array.isArray(result.staff) ? result.staff : [];
                const attention = result.summary || {};
                document.getElementById('school-issues-attention-overdue').textContent = Number(attention.overdue || 0).toLocaleString();
                document.getElementById('school-issues-attention-priority').textContent = Number(attention.high_priority || 0).toLocaleString();
                document.getElementById('school-issues-attention-due-soon').textContent = Number(attention.due_soon || 0).toLocaleString();
                const canManageIssues = CURRENT_USER.isAdmin || CURRENT_USER.roleCode === 'PRINCIPAL';
                body.innerHTML = issues.length ? issues.map(issue => {
                    const schoolStaff = staff.filter(member => Number(member.school_id) === Number(issue.school_id));
                    const ownerOptions = schoolStaff.map(member => `<option value="${Number(member.id)}" ${Number(member.id) === Number(issue.owner_staff_member_id) ? 'selected' : ''}>${escapeHTML(`${member.first_name} ${member.last_name} (${member.staff_number})`)}</option>`).join('');
                    const category = String(issue.category || '').replace(/_/g, ' ');
                    const priorities = ['low', 'normal', 'high', 'urgent'];
                    const priority = priorities.includes(String(issue.priority)) ? String(issue.priority) : 'normal';
                    const priorityStyles = {
                        low: 'border-slate-200 bg-slate-100 text-slate-700',
                        normal: 'border-sky-200 bg-sky-50 text-sky-800',
                        high: 'border-amber-200 bg-amber-100 text-amber-900',
                        urgent: 'border-rose-200 bg-rose-100 text-rose-900'
                    };
                    const priorityLabel = priority.charAt(0).toUpperCase() + priority.slice(1);
                    const priorityOptions = priorities.map(value => `<option value="${value}" ${priority === value ? 'selected' : ''}>${value.charAt(0).toUpperCase() + value.slice(1)}</option>`).join('');
                    const isOverdue = issue.is_overdue === true;
                    return `<tr>
                        ${CURRENT_USER.isAdmin ? `<td class="px-4 py-3 font-semibold">${escapeHTML(issue.school_name)}</td>` : ''}
                        <td class="px-4 py-3"><div class="font-semibold">${escapeHTML(issue.title)}</div><div class="text-[10px] capitalize text-amber-700">${escapeHTML(category)}</div><p class="mt-1 max-w-xs whitespace-normal text-slate-600">${escapeHTML(issue.description)}</p><p class="mt-1 text-[10px] text-slate-400">Reported by ${escapeHTML(issue.reporter_name)}</p></td>
                        <td class="px-4 py-3">${canManageIssues
                            ? `<select data-issue-priority="${Number(issue.id)}" class="rounded border border-slate-300 bg-white px-2 py-1 text-xs">${priorityOptions}</select>`
                            : `<span class="inline-flex rounded-full border px-2 py-1 text-[10px] font-bold ${priorityStyles[priority]}">${priorityLabel}</span>`}</td>
                        ${canManageIssues ? `<td class="px-4 py-3"><textarea data-issue-next-action="${Number(issue.id)}" maxlength="1000" rows="2" class="w-48 rounded border border-slate-300 px-2 py-1">${escapeHTML(issue.next_action || '')}</textarea></td>` : `<td class="px-4 py-3">${escapeHTML(issue.next_action || 'Not assigned yet')}</td>`}
                        ${canManageIssues ? `<td class="px-4 py-3"><select data-issue-owner="${Number(issue.id)}" class="max-w-44 rounded border border-slate-300 bg-white px-2 py-1"><option value="">Unassigned</option>${ownerOptions}</select></td>` : `<td class="px-4 py-3">${escapeHTML(issue.owner_name || 'Unassigned')}</td>`}
                        ${canManageIssues ? `<td class="px-4 py-3"><input data-issue-due="${Number(issue.id)}" type="date" value="${escapeHTML(issue.due_date || '')}" class="rounded border ${isOverdue ? 'border-rose-300 bg-rose-50 text-rose-900' : 'border-slate-300'} px-2 py-1">${isOverdue ? '<div class="mt-1 text-[10px] font-bold text-rose-700">Overdue</div>' : ''}</td>` : `<td class="px-4 py-3"><span class="${isOverdue ? 'font-bold text-rose-700' : ''}">${escapeHTML(issue.due_date || '—')}</span>${isOverdue ? '<div class="mt-1 text-[10px] font-bold text-rose-700">Overdue</div>' : ''}</td>`}
                        ${canManageIssues ? `<td class="px-4 py-3"><select data-issue-status="${Number(issue.id)}" class="rounded border border-slate-300 bg-white px-2 py-1"><option value="open" ${issue.status === 'open' ? 'selected' : ''}>Open</option><option value="in_progress" ${issue.status === 'in_progress' ? 'selected' : ''}>In progress</option><option value="resolved" ${issue.status === 'resolved' ? 'selected' : ''}>Resolved</option><option value="closed" ${issue.status === 'closed' ? 'selected' : ''}>Closed</option></select></td>` : `<td class="px-4 py-3"><span class="rounded-full bg-slate-100 px-2 py-1 text-[10px] font-bold">${escapeHTML(String(issue.status || '').replace(/_/g, ' '))}</span></td>`}
                        ${canManageIssues ? `<td class="px-4 py-3"><button type="button" onclick="updateSchoolIssue(${Number(issue.id)})" class="rounded bg-ame-green px-2.5 py-1.5 text-[10px] font-bold text-white">Save follow-up</button></td>` : ''}
                    </tr>`;
                }).join('') : `<tr><td colspan="${CURRENT_USER.isAdmin ? 8 : (canManageIssues ? 7 : 6)}" class="px-4 py-5 text-slate-500">No school needs are recorded for this scope.</td></tr>`;
                summary.textContent = `${issues.length} need(s) · ${issues.filter(issue => ['open', 'in_progress'].includes(issue.status)).length} require follow-up`;
            } catch (error) {
                const message = error instanceof Error ? error.message : 'School needs could not be loaded.';
                summary.textContent = message;
                body.innerHTML = `<tr><td colspan="${CURRENT_USER.isAdmin ? 8 : (CURRENT_USER.roleCode === 'PRINCIPAL' ? 7 : 6)}" class="px-4 py-5 text-rose-700">${escapeHTML(message)}</td></tr>`;
            }
        }

        async function createSchoolIssue(event) {
            event.preventDefault();
            const form = event.currentTarget;
            const status = document.getElementById('school-issue-create-status');
            const data = new FormData(form);
            data.append('action', 'create');
            status.textContent = 'Saving issue…';
            try {
                const response = await fetch(appUrl('api/school-issues.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'The issue could not be saved.');
                form.reset();
                status.textContent = result.message;
                showToast(result.message, 'success');
                await loadSchoolIssues();
            } catch (error) {
                status.textContent = error.message || 'The issue could not be saved.';
                showToast(status.textContent, 'error');
            }
        }

        async function updateSchoolIssue(issueId) {
            const data = new FormData();
            data.append('action', 'update');
            data.append('issue_id', String(issueId));
            data.append('status', document.querySelector(`[data-issue-status="${issueId}"]`)?.value || 'open');
            data.append('priority', document.querySelector(`[data-issue-priority="${issueId}"]`)?.value || 'normal');
            data.append('owner_staff_member_id', document.querySelector(`[data-issue-owner="${issueId}"]`)?.value || '');
            data.append('next_action', document.querySelector(`[data-issue-next-action="${issueId}"]`)?.value.trim() || '');
            data.append('due_date', document.querySelector(`[data-issue-due="${issueId}"]`)?.value || '');
            try {
                const response = await fetch(appUrl('api/school-issues.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'The issue follow-up could not be updated.');
                showToast(result.message, 'success');
                await loadSchoolIssues();
            } catch (error) {
                showToast(error.message || 'The issue follow-up could not be updated.', 'error');
            }
        }

        async function loadFacilities() {
            const list = document.getElementById('facilities-list');
            if (!list) return;
            const school = CURRENT_USER.isAdmin ? (document.getElementById('facility-school-filter')?.value || 'ALL') : CURRENT_USER.schoolCode;
            list.innerHTML = '<p class="text-xs text-slate-500">Loading structure inventory…</p>';
            try {
                const response = await fetch(appUrl(`api/facilities.php?school=${encodeURIComponent(school)}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Structure inventory could not be loaded.');
                FACILITY_DATA = result.facilities.map(facility => ({
                    ...facility,
                    id: Number(facility.id),
                    schoolDbId: Number(facility.school_id),
                    maintenance: facility.maintenance || [],
                    photos: facility.photos || []
                }));
                renderFacilities();
            } catch (error) {
                FACILITY_DATA = [];
                list.innerHTML = `<p class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">${escapeHTML(error.message)}</p>`;
            }
        }

        function exportFacilitiesCSV() {
            if (!CURRENT_USER.isAdmin) {
                showToast('Only the System Administrator can export cross-school facilities reports.', 'error');
                return;
            }
            if (!FACILITY_DATA.length) {
                showToast('No facility records are available for the selected school scope.', 'error');
                return;
            }

            const escapeCsv = value => {
                let text = value == null ? '' : String(value);
                if (/^[\t\r ]*[=+\-@]/.test(text)) text = `'${text}`;
                return /[",\r\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
            };
            const columns = ['School', 'School Code', 'Facility ID', 'Structure Type', 'Name', 'Condition', 'Notes', 'Maintenance Date', 'Maintenance Status', 'Maintenance Description', 'Maintenance Cost (E)', 'Inspection Photos'];
            const rows = [columns];
            FACILITY_DATA.forEach(facility => {
                const maintenance = facility.maintenance.length ? facility.maintenance : [null];
                maintenance.forEach(entry => rows.push([
                    facility.school_name,
                    facility.school_code,
                    facility.id,
                    facility.facility_type,
                    facility.name,
                    facility.condition_status,
                    facility.notes,
                    entry?.maintenance_date,
                    entry?.status,
                    entry?.description,
                    entry?.cost,
                    facility.photos.map(photo => photo.original_filename).join('; ')
                ]));
            });
            const content = '\uFEFFsep=,\r\n' + rows.map(row => row.map(escapeCsv).join(',')).join('\r\n');
            const blob = new Blob([content], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement('a');
            const selectedSchool = document.getElementById('facility-school-filter')?.value || 'ALL';
            const safeScope = selectedSchool.replace(/[^A-Za-z0-9_-]/g, '_');
            link.href = URL.createObjectURL(blob);
            link.download = `facilities_${safeScope}_${new Date().toISOString().slice(0, 10)}.csv`;
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
            setTimeout(() => URL.revokeObjectURL(link.href), 1000);
            showToast(`Exported ${FACILITY_DATA.length} facility records.`, 'success');
        }

        function renderFacilities() {
            const list = document.getElementById('facilities-list');
            if (!list) return;
            if (!FACILITY_DATA.length) {
                list.innerHTML = '<p class="rounded-lg border border-dashed border-slate-300 p-4 text-xs text-slate-500">No structures are recorded for this school scope yet.</p>';
                return;
            }
            const canManageFacilities = CURRENT_USER.isAdmin || CURRENT_USER.roleCode === 'PRINCIPAL';
            const conditionStyles = { good: 'bg-emerald-50 text-emerald-700 border-emerald-200', fair: 'bg-amber-50 text-amber-700 border-amber-200', poor: 'bg-orange-50 text-orange-700 border-orange-200', unusable: 'bg-rose-50 text-rose-700 border-rose-200', unknown: 'bg-slate-100 text-slate-600 border-slate-200' };
            list.innerHTML = FACILITY_DATA.map(facility => `
                <article class="rounded-lg border border-slate-200 bg-white p-4">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div><p class="text-[10px] font-semibold uppercase tracking-wide text-slate-400">${escapeHTML(facility.school_name)} · ${escapeHTML(facility.facility_type)}</p><h4 class="mt-1 font-heading text-sm font-bold text-ame-navy">${escapeHTML(facility.name)}</h4></div>
                        ${canManageFacilities ? `<label class="text-[10px] font-semibold text-slate-500">Condition<select onchange="updateFacilityCondition(${facility.id}, this.value)" class="ml-1 rounded-full border px-2 py-1 font-bold ${conditionStyles[facility.condition_status] || conditionStyles.unknown}">${['unknown', 'good', 'fair', 'poor', 'unusable'].map(value => `<option value="${value}" ${facility.condition_status === value ? 'selected' : ''}>${value[0].toUpperCase()}${value.slice(1)}</option>`).join('')}</select></label>` : `<span class="rounded-full border px-2 py-1 text-[10px] font-bold ${conditionStyles[facility.condition_status] || conditionStyles.unknown}">${escapeHTML((facility.condition_status || 'unknown').replace('_', ' '))}</span>`}
                    </div>
                    ${facility.notes ? `<p class="mt-2 whitespace-pre-wrap text-xs text-slate-600">${escapeHTML(facility.notes)}</p>` : ''}
                    ${facility.photos.length ? `<div class="mt-3 flex flex-wrap gap-2">${facility.photos.map(photo => `<a href="${appUrl('api/facility-photo.php?id=' + encodeURIComponent(photo.id))}" target="_blank" rel="noopener" title="${escapeHTML(photo.original_filename)}"><img src="${appUrl('api/facility-photo.php?id=' + encodeURIComponent(photo.id))}" alt="${escapeHTML(facility.name)} structure photo" loading="lazy" class="h-20 w-28 rounded-md border border-slate-200 object-cover"></a>`).join('')}</div>` : '<p class="mt-3 text-[11px] text-slate-400">No inspection photos uploaded.</p>'}
                    <div class="mt-3 border-t border-slate-100 pt-3">
                        <h5 class="text-[11px] font-bold uppercase text-slate-500">Maintenance history</h5>
                        ${facility.maintenance.length ? `<ul class="mt-1 space-y-1.5">${facility.maintenance.map(entry => `<li class="rounded-md bg-slate-50 p-2 text-[11px]"><div class="flex flex-wrap justify-between gap-1"><strong class="text-slate-700">${escapeHTML(entry.maintenance_date)} · ${escapeHTML(entry.status.replace('_', ' '))}</strong><span class="text-slate-500">${entry.cost === null ? '' : `E${Number(entry.cost).toLocaleString()}`}</span></div><p class="mt-0.5 whitespace-pre-wrap text-slate-600">${escapeHTML(entry.description)}</p></li>`).join('')}</ul>` : '<p class="mt-1 text-[11px] text-slate-400">No maintenance entries recorded.</p>'}
                    </div>
                    ${canManageFacilities ? `<div class="mt-3 flex flex-wrap gap-2"><button type="button" onclick="openFacilityMaintenance(${facility.id})" class="rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-[11px] font-semibold">Record maintenance</button><button type="button" onclick="openFacilityPhoto(${facility.id})" class="rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-[11px] font-semibold">Upload photo</button></div>` : ''}
                </article>
            `).join('');
        }

        function closeFacilityForms() {
            document.getElementById('facility-maintenance-form')?.classList.add('hidden');
            document.getElementById('facility-photo-form')?.classList.add('hidden');
        }

        async function updateFacilityCondition(facilityId, condition) {
            const facility = FACILITY_DATA.find(row => row.id === Number(facilityId));
            if (!facility) return;
            const data = new FormData();
            data.append('action', 'update');
            data.append('facility_id', String(facility.id));
            data.append('school_id', String(facility.schoolDbId));
            data.append('condition_status', condition);
            try {
                const response = await fetch(appUrl('api/facilities.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Structure condition could not be updated.');
                showToast(result.message, 'success');
                await loadFacilities();
            } catch (error) {
                showToast(error.message, 'error');
                await loadFacilities();
            }
        }

        function openFacilityMaintenance(facilityId) {
            const form = document.getElementById('facility-maintenance-form');
            const facility = FACILITY_DATA.find(row => row.id === Number(facilityId));
            if (!form || !facility) return;
            closeFacilityForms();
            form.reset();
            form.elements.facility_id.value = String(facility.id);
            const today = new Date();
            form.elements.maintenance_date.value = new Date(today.getTime() - today.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
            form.classList.remove('hidden');
            form.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        function openFacilityPhoto(facilityId) {
            const form = document.getElementById('facility-photo-form');
            const facility = FACILITY_DATA.find(row => row.id === Number(facilityId));
            if (!form || !facility) return;
            closeFacilityForms();
            form.reset();
            form.elements.facility_id.value = String(facility.id);
            form.classList.remove('hidden');
            form.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        async function submitFacilityForm(form, action, statusId) {
            const status = document.getElementById(statusId);
            const facilityId = Number(form.elements.facility_id?.value || 0);
            const facility = FACILITY_DATA.find(row => row.id === facilityId);
            if (!facility) throw new Error('Select a structure from the current school scope.');
            const data = new FormData(form);
            data.append('action', action);
            data.append('school_id', String(facility.schoolDbId));
            if (status) status.textContent = 'Saving…';
            const response = await fetch(appUrl('api/facilities.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.message || 'Structure details could not be saved.');
            if (status) status.textContent = result.message;
            showToast(result.message, 'success');
            form.reset();
            closeFacilityForms();
            await loadFacilities();
        }

        async function createFacility(event) {
            event.preventDefault();
            const form = event.currentTarget;
            const status = document.getElementById('facility-create-status');
            const data = new FormData(form);
            data.append('action', 'create');
            if (!CURRENT_USER.isAdmin && CURRENT_USER.schoolId) data.append('school_id', String(CURRENT_USER.schoolId));
            if (status) status.textContent = 'Saving…';
            try {
                const response = await fetch(appUrl('api/facilities.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Structure could not be saved.');
                form.reset();
                if (status) status.textContent = result.message;
                showToast(result.message, 'success');
                await loadFacilities();
            } catch (error) {
                if (status) status.textContent = error.message;
                showToast(error.message, 'error');
            }
        }

        async function saveFacilityMaintenance(event) {
            event.preventDefault();
            try {
                await submitFacilityForm(event.currentTarget, 'maintenance', 'facility-maintenance-status');
            } catch (error) {
                const status = document.getElementById('facility-maintenance-status');
                if (status) status.textContent = error.message;
                showToast(error.message, 'error');
            }
        }

        async function uploadFacilityPhoto(event) {
            event.preventDefault();
            try {
                await submitFacilityForm(event.currentTarget, 'photo', 'facility-photo-status');
            } catch (error) {
                const status = document.getElementById('facility-photo-status');
                if (status) status.textContent = error.message;
                showToast(error.message, 'error');
            }
        }

        async function loadSchoolServices() {
            try {
                const response = await fetch(appUrl('api/map-services.php'));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Nearby service locations could not be loaded.');
                SCHOOL_SERVICES = result.services;
                if (mapInstance) renderSchoolServiceMarkers();
            } catch (error) {
                SCHOOL_SERVICES = [];
                showToast(error.message, 'error');
            }
        }

        function renderSchoolServiceMarkers() {
            mapMarkers.clinics.forEach(marker => mapInstance.removeLayer(marker));
            mapMarkers.police.forEach(marker => mapInstance.removeLayer(marker));
            mapMarkers.clinics = [];
            mapMarkers.police = [];
            SCHOOL_SERVICES.forEach(service => {
                const isClinic = service.service_type === 'clinic';
                const color = isClinic ? '#0284C7' : '#D97706';
                const icon = L.divIcon({
                    className: 'custom-pin',
                    html: `<div style="background:${color}; width:15px; height:15px; border-radius:3px; border:2px solid #FFFFFF; box-shadow:0 2px 6px rgba(0,0,0,0.35);"></div>`,
                    iconSize: [15, 15],
                    iconAnchor: [7, 7]
                });
                const marker = L.marker([Number(service.latitude), Number(service.longitude)], { icon }).addTo(mapInstance);
                const contact = [service.phone, service.address].filter(Boolean).map(escapeHTML).join('<br>');
                marker.bindPopup(`<strong>${escapeHTML(service.name)}</strong><br>${escapeHTML(service.school_name)}<br>${contact}`);
                mapMarkers[isClinic ? 'clinics' : 'police'].push(marker);
            });
            updateMapLayers();
        }

        async function saveSchoolService(event) {
            event.preventDefault();
            const form = event.currentTarget;
            const status = document.getElementById('school-service-status');
            const data = new FormData(form);
            if (status) status.textContent = 'Saving verified service location…';
            try {
                const response = await fetch(appUrl('api/map-services.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Service location could not be saved.');
                showToast(result.message, 'success');
                form.reset();
                if (status) status.textContent = result.message;
                await loadSchoolServices();
            } catch (error) {
                if (status) status.textContent = error.message;
                showToast(error.message, 'error');
            }
        }

        // 8. GIS & LEAFLET MAP ENGINE
        function initEswatiniMap() {
            if (mapInstance) {
                setTimeout(() => mapInstance.invalidateSize(), 150);
                return;
            }

            const mapSchools = CURRENT_USER.isAdmin ? SCHOOLS : getScopedSchools();
            const additionalLocations = CURRENT_USER.isAdmin
                ? ADDITIONAL_MAP_LOCATIONS
                : ADDITIONAL_MAP_LOCATIONS.filter(location => location.code === CURRENT_USER.schoolCode);
            const ownSchool = mapSchools.find(school => school.code === CURRENT_USER.schoolCode)
                || additionalLocations.find(location => location.code === CURRENT_USER.schoolCode);
            const hasOwnCoordinates = ownSchool
                && ownSchool.lat !== null
                && ownSchool.lng !== null
                && ownSchool.lat !== undefined
                && ownSchool.lng !== undefined
                && Number.isFinite(Number(ownSchool.lat))
                && Number.isFinite(Number(ownSchool.lng));
            const initialCenter = !CURRENT_USER.isAdmin && hasOwnCoordinates
                ? [Number(ownSchool.lat), Number(ownSchool.lng)]
                : [-26.5225, 31.4659];
            mapInstance = L.map('eswatini-map').setView(initialCenter, !CURRENT_USER.isAdmin && hasOwnCoordinates ? 13 : 8);

            mapBaseLayers.street = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; OpenStreetMap | AME-SMS Geospatial Registry'
            });

            mapBaseLayers.satellite = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
                attribution: 'Tiles &copy; Esri | AME-SMS Geospatial Registry',
                maxZoom: 19
            });

            mapBaseLayers.street.addTo(mapInstance);
            setMapBaseLayer('street');

            // Plot Active Schools
            mapSchools.forEach(s => {
                if (s.lat === null || s.lng === null || s.lat === undefined || s.lng === undefined
                    || !Number.isFinite(Number(s.lat)) || !Number.isFinite(Number(s.lng))) return;
                const isHigh = s.level === 'High';
                const isOwnSchool = !CURRENT_USER.isAdmin && s.code === CURRENT_USER.schoolCode;
                addSchoolMapMarker(s, isOwnSchool);
            });

            additionalLocations.forEach(location => {
                if (location.lat === null || location.lng === null || location.lat === undefined || location.lng === undefined
                    || !Number.isFinite(Number(location.lat)) || !Number.isFinite(Number(location.lng))) return;
                const icon = L.divIcon({
                    className: 'custom-pin',
                    html: '<div style="background:#0A2540; width:16px; height:16px; border-radius:50%; border:3px solid #C59B27; box-shadow:0 2px 6px rgba(0,0,0,0.35);"></div>',
                    iconSize: [16, 16],
                    iconAnchor: [8, 8]
                });
                const marker = L.marker([location.lat, location.lng], { icon }).addTo(mapInstance);
                marker.bindPopup(`<strong>${location.name}</strong><br>Location pin`);
                marker.schoolCode = location.code;
                mapMarkers.high.push(marker);
            });

            mapInstance.on('click', event => {
                if (currentRole !== 'system_admin' && currentRole !== 'principal') return;
                const latitude = event.latlng.lat.toFixed(7);
                const longitude = event.latlng.lng.toFixed(7);
                document.getElementById('location-latitude').value = latitude;
                document.getElementById('location-longitude').value = longitude;
                document.getElementById('location-editor-status').textContent = currentRole === 'principal'
                    ? 'Map position selected. Submit it for administrator verification.'
                    : 'Map position selected. Save to apply it to the selected school.';
                const serviceForm = document.getElementById('school-service-form');
                if (serviceForm) {
                    serviceForm.elements.latitude.value = latitude;
                    serviceForm.elements.longitude.value = longitude;
                    document.getElementById('school-service-status').textContent = 'Map coordinates filled. Add verified service details before saving.';
                }
            });
            if (!CURRENT_USER.isAdmin) {
                const ownMarker = mapMarkers.primary.concat(mapMarkers.high).find(marker => marker.schoolCode === CURRENT_USER.schoolCode);
                if (ownMarker && ownSchool) {
                    populateMapTelemetry(ownSchool);
                    ownMarker.openPopup();
                } else {
                    document.getElementById('map-telemetry-panel').innerHTML = `
                        <div class="p-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 space-y-2">
                            <strong class="block">Your school pin needs coordinates</strong>
                            <span class="block">Use the fields above or click the map to add your school's location. The map will focus on it after submission.</span>
                        </div>`;
                }
            }
            loadSchoolServices();
        }

        function addSchoolMapMarker(school, isOwnSchool) {
            const isHigh = school.level === 'High';
            const color = isHigh ? '#0A2540' : '#0B5D3B';
            const icon = L.divIcon({
                className: 'custom-pin',
                html: isOwnSchool
                    ? `<div style="display:flex;align-items:center;gap:6px;white-space:nowrap;"><span style="display:flex;align-items:center;justify-content:center;background:${color};width:32px;height:32px;border-radius:50%;border:3px solid #C59B27;box-shadow:0 2px 8px rgba(0,0,0,0.45);color:#fff;font-size:14px;"><i class="fa-solid fa-school"></i></span><span style="background:#fff;border:1px solid #0B5D3B;border-radius:5px;padding:3px 6px;color:#0A2540;font-size:11px;font-weight:700;box-shadow:0 2px 5px rgba(0,0,0,0.2);">${escapeHTML(school.name)}</span></div>`
                    : `<div style="background:${color}; width:16px; height:16px; border-radius:50%; border:3px solid #C59B27; box-shadow:0 2px 6px rgba(0,0,0,0.35);"></div>`,
                iconSize: isOwnSchool ? [230, 36] : [16, 16],
                iconAnchor: isOwnSchool ? [16, 18] : [8, 8]
            });
            const marker = L.marker([school.lat, school.lng], { icon }).addTo(mapInstance);
            marker.bindPopup(`<strong>${escapeHTML(school.name)}</strong><br>${escapeHTML(school.region)} • ${Number(school.enrolment) || 0} Learners`);
            marker.on('click', () => populateMapTelemetry(school));
            marker.schoolCode = school.code;
            (isHigh ? mapMarkers.high : mapMarkers.primary).push(marker);
            return marker;
        }

        function updateLocationEditorVisibility() {
            const editor = document.getElementById('location-editor');
            if (editor) editor.classList.toggle('hidden', currentRole !== 'system_admin' && currentRole !== 'principal');
        }

        function getLocationRecord(code) {
            return [...SCHOOLS, ...ADDITIONAL_MAP_LOCATIONS].find(school => school.code === code);
        }

        function loadSelectedSchoolLocation() {
            const code = document.getElementById('location-school-select').value;
            const school = getLocationRecord(code);
            if (!school) return;
            document.getElementById('location-latitude').value = school.lat;
            document.getElementById('location-longitude').value = school.lng;
            document.getElementById('location-editor-status').textContent = school.lat !== null && school.lng !== null
                ? 'Click the map to replace these coordinates, or edit the fields.'
                : 'No coordinates saved yet. Click the map to choose a location, or enter coordinates above.';
        }

        async function saveSchoolLocation() {
            if (currentRole !== 'system_admin' && currentRole !== 'principal') {
                showToast('Only principals and the System Administrator can update school locations.', 'error');
                return;
            }

            const schoolCode = currentRole === 'principal'
                ? CURRENT_USER.schoolCode
                : document.getElementById('location-school-select').value;
            const latitudeValue = document.getElementById('location-latitude').value.trim();
            const longitudeValue = document.getElementById('location-longitude').value.trim();
            const latitude = Number(latitudeValue);
            const longitude = Number(longitudeValue);
            const status = document.getElementById('location-editor-status');
            if (!latitudeValue || !longitudeValue || !Number.isFinite(latitude) || latitude < -90 || latitude > 90 || !Number.isFinite(longitude) || longitude < -180 || longitude > 180) {
                status.textContent = 'Enter a latitude from -90 to 90 and longitude from -180 to 180.';
                return;
            }

            const body = new URLSearchParams({
                school_code: schoolCode,
                latitude: String(latitude),
                longitude: String(longitude),
                csrf_token: CSRF_TOKEN
            });
            status.textContent = currentRole === 'principal' ? 'Submitting coordinates for verification...' : 'Saving location...';
            try {
                const response = await fetch(appUrl('api/location.php'), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                    body
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Location could not be saved.');

                const school = getLocationRecord(schoolCode);
                if (school) {
                    school.lat = result.latitude;
                    school.lng = result.longitude;
                    school.locationVerified = result.verified;
                }
                let schoolMarker = mapMarkers.primary.concat(mapMarkers.high)
                    .find(marker => marker.schoolCode === schoolCode);
                if (!schoolMarker && school && currentRole === 'principal') {
                    schoolMarker = addSchoolMapMarker(school, true);
                }
                if (schoolMarker) schoolMarker.setLatLng([result.latitude, result.longitude]);
                mapInstance.setView([result.latitude, result.longitude], 13);
                if (schoolMarker && school) {
                    populateMapTelemetry(school);
                    schoolMarker.openPopup();
                }
                status.textContent = result.message;
                logAuditEvent(CURRENT_USER.name, result.school, 'GIS / Map', currentRole === 'principal' ? 'Submitted school coordinates for verification' : 'Updated school coordinates');
                showToast(result.message, 'success');
            } catch (error) {
                status.textContent = error.message || 'Location could not be saved.';
                showToast(status.textContent, 'error');
            }
        }

        function setMapBaseLayer(layerName) {
            if (!mapInstance || !mapBaseLayers[layerName]) return;

            Object.entries(mapBaseLayers).forEach(([key, layer]) => {
                if (layer) {
                    if (key === layerName) layer.addTo(mapInstance); else mapInstance.removeLayer(layer);
                }
            });

            activeMapBaseLayer = layerName;
            document.querySelectorAll('.map-base-layer-btn').forEach(btn => {
                const isActive = btn.textContent.toLowerCase().trim() === layerName ||
                    (layerName === 'street' && btn.textContent.toLowerCase().trim() === 'street') ||
                    (layerName === 'satellite' && btn.textContent.toLowerCase().trim() === 'satellite');
                btn.classList.toggle('active-btn', isActive);
                btn.classList.toggle('border-ame-green', isActive);
                btn.classList.toggle('text-ame-green', isActive);
                btn.classList.toggle('bg-emerald-50', isActive);
                btn.classList.toggle('font-semibold', isActive);
            });
        }

        function updateMapLayers() {
            if (!mapInstance) return;
            const showPrimary = document.getElementById('layer-primary')?.checked !== false;
            const showHigh = document.getElementById('layer-high')?.checked !== false;
            const showClinics = document.getElementById('layer-clinics')?.checked !== false;
            const showPolice = document.getElementById('layer-police')?.checked !== false;

            mapMarkers.primary.forEach(m => showPrimary ? m.addTo(mapInstance) : mapInstance.removeLayer(m));
            mapMarkers.high.forEach(m => showHigh ? m.addTo(mapInstance) : mapInstance.removeLayer(m));
            mapMarkers.clinics.forEach(m => showClinics ? m.addTo(mapInstance) : mapInstance.removeLayer(m));
            mapMarkers.police.forEach(m => showPolice ? m.addTo(mapInstance) : mapInstance.removeLayer(m));
        }

        function populateMapTelemetry(s) {
            const locationStatus = s.locationVerified === true
                ? '<span class="rounded bg-emerald-50 px-2 py-0.5 text-emerald-800">Verified location</span>'
                : s.locationVerified === false
                    ? '<span class="rounded bg-amber-50 px-2 py-0.5 text-amber-800">Awaiting verification</span>'
                    : '<span class="rounded bg-slate-100 px-2 py-0.5 text-slate-600">Verification status unavailable</span>';
            document.getElementById('map-telemetry-panel').innerHTML = `
                <div class="p-4 rounded-xl bg-white border border-emerald-200 shadow-xs space-y-2.5">
                    <div class="flex items-center justify-between">
                        <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-emerald-50 text-ame-green">${escapeHTML(s.code)}</span>
                        <span class="text-[11px] font-semibold text-slate-500">${escapeHTML(s.region)} Region</span>
                    </div>
                    <h4 class="font-heading font-bold text-sm text-ame-navy">${escapeHTML(s.name)}</h4>
                    <div class="text-[10px]">${locationStatus}</div>
                    <div class="grid grid-cols-2 gap-2 text-[11px] pt-1">
                        <div><span class="text-slate-400 block">Inkhundla</span><strong class="text-slate-800">${escapeHTML(s.inkhundla)}</strong></div>
                        <div><span class="text-slate-400 block">Enrolment</span><strong class="text-slate-800">${Number(s.enrolment) || 0} Learners</strong></div>
                        <div><span class="text-slate-400 block">Latitude</span><strong class="font-mono text-slate-700">${s.lat.toFixed(4)}° S</strong></div>
                        <div><span class="text-slate-400 block">Longitude</span><strong class="font-mono text-slate-700">${s.lng.toFixed(4)}° E</strong></div>
                    </div>
                    <div class="pt-2 border-t border-slate-100 text-[11px] text-slate-600">
                        ${escapeHTML(s.infraNote)}
                    </div>
                </div>
            `;
        }

        function loadReportPanelData(panelId) {
            switch (panelId) {
                case 'termly-school-reports':
                    loadSchoolTermReports();
                    break;
                case 'financial-activity':
                    loadReportsFinanceAnalytics();
                    break;
                case 'class-assessments':
                    loadHierarchyClassData();
                    break;
                case 'principal-command-center':
                    loadPrincipalCommandCenter();
                    break;
                case 'student-report-cards':
                    loadReportCards();
                    break;
            }
        }

        function updateReportPanelVisibility() {
            const options = Array.from(document.querySelectorAll('[data-report-section-option]'));
            const selectedPanels = new Set(options.filter(option => option.checked).map(option => option.value));
            document.querySelectorAll('[data-report-panel]').forEach(panel => {
                panel.classList.toggle('hidden', !selectedPanels.has(panel.dataset.reportPanel));
            });
            const school = DATABASE_SCHOOLS.find(item => item.code === CURRENT_USER.schoolCode);
            if (school) {
                document.querySelectorAll('[data-report-school-letterhead]').forEach(header => {
                    if (!header.innerHTML) header.innerHTML = schoolReportLetterheadMarkup(school);
                });
            }

            const status = document.getElementById('reports-selection-status');
            if (status) {
                status.textContent = selectedPanels.size
                    ? `${selectedPanels.size} of ${options.length} report sections selected.`
                    : 'No report sections selected.';
            }
        }

        function toggleReportPanel(option) {
            if (!option.checked && option.value === 'financial-activity') {
                closeFinanceMonthTransactions(false);
            }
            updateReportPanelVisibility();
            if (option.checked) loadReportPanelData(option.value);
        }

        function showAllReportPanels() {
            const options = Array.from(document.querySelectorAll('[data-report-section-option]'));
            const newlySelected = options.filter(option => !option.checked);
            options.forEach(option => { option.checked = true; });
            updateReportPanelVisibility();
            newlySelected.forEach(option => loadReportPanelData(option.value));
        }

        function clearReportPanels() {
            const options = Array.from(document.querySelectorAll('[data-report-section-option]'));
            if (options.some(option => option.value === 'financial-activity' && option.checked)) {
                closeFinanceMonthTransactions(false);
            }
            options.forEach(option => { option.checked = false; });
            updateReportPanelVisibility();
        }

        // 9. NAVIGATION, SEARCH & HELPERS
        async function loadPrincipalNotes() {
            const list = document.getElementById('principal-notes-list');
            const loadStatus = document.getElementById('principal-notes-load-status');
            if (!list || CURRENT_USER.roleCode !== 'PRINCIPAL') return;

            list.innerHTML = '<p class="rounded-lg border border-dashed border-slate-300 px-4 py-6 text-center text-xs text-slate-500">Loading your notes…</p>';
            if (loadStatus) loadStatus.textContent = 'Loading…';
            try {
                const response = await fetch(appUrl('api/principal-notes.php'), {
                    headers: { Accept: 'application/json' }
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Your notes could not be loaded.');
                if (!Array.isArray(result.notes)) throw new Error('The notes response was invalid.');
                principalNotes = result.notes;
                renderPrincipalNotes();
                if (loadStatus) loadStatus.textContent = `${principalNotes.length} saved`;
            } catch (error) {
                const message = error instanceof Error ? error.message : 'Your notes could not be loaded.';
                list.innerHTML = `<p class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-800">${escapeHTML(message)}</p>`;
                if (loadStatus) loadStatus.textContent = 'Load failed';
            }
        }

        function renderPrincipalNotes() {
            const list = document.getElementById('principal-notes-list');
            if (!list) return;
            if (!principalNotes.length) {
                list.innerHTML = '<p class="rounded-lg border border-dashed border-slate-300 px-4 py-6 text-center text-xs text-slate-500">No notes yet. Use the form to write your first note.</p>';
                return;
            }

            list.innerHTML = principalNotes.map(note => {
                const noteId = Number(note.id);
                const title = String(note.title || '').trim() || 'Untitled note';
                return `
                    <article class="rounded-lg border border-slate-200 bg-slate-50/70 p-4">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0 flex-1">
                                <h4 class="font-heading text-sm font-bold text-ame-navy">${escapeHTML(title)}</h4>
                                <p class="mt-1 text-[10px] text-slate-500">Updated ${escapeHTML(note.updated_at || note.created_at || '')}</p>
                            </div>
                            <div class="flex shrink-0 gap-2">
                                <button type="button" onclick="editPrincipalNote(${noteId})" class="rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-[11px] font-semibold text-slate-700 hover:bg-slate-100">Edit</button>
                                <button type="button" onclick="deletePrincipalNote(${noteId})" class="rounded-md border border-rose-200 bg-white px-2.5 py-1.5 text-[11px] font-semibold text-rose-700 hover:bg-rose-50">Delete</button>
                            </div>
                        </div>
                        <p class="mt-3 whitespace-pre-wrap break-words text-xs leading-5 text-slate-700">${escapeHTML(note.content)}</p>
                    </article>`;
            }).join('');
        }

        function editPrincipalNote(noteId) {
            const note = principalNotes.find(item => Number(item.id) === Number(noteId));
            if (!note) {
                showToast('That note is no longer available.', 'error');
                return;
            }
            editingPrincipalNoteId = Number(note.id);
            document.getElementById('principal-note-title').value = note.title || '';
            document.getElementById('principal-note-content').value = note.content || '';
            document.getElementById('principal-note-form-heading').textContent = 'Edit note';
            document.getElementById('principal-note-save-button').textContent = 'Update note';
            document.getElementById('principal-note-cancel-button').classList.remove('hidden');
            document.getElementById('principal-note-status').textContent = 'Editing your saved note.';
        }

        function cancelPrincipalNoteEdit() {
            document.getElementById('principal-note-form').reset();
            editingPrincipalNoteId = null;
            document.getElementById('principal-note-form-heading').textContent = 'Write a note';
            document.getElementById('principal-note-save-button').textContent = 'Save note';
            document.getElementById('principal-note-cancel-button').classList.add('hidden');
            document.getElementById('principal-note-status').textContent = '';
        }

        async function savePrincipalNote(event) {
            event.preventDefault();
            const title = document.getElementById('principal-note-title').value.trim();
            const content = document.getElementById('principal-note-content').value.trim();
            const status = document.getElementById('principal-note-status');
            const saveButton = document.getElementById('principal-note-save-button');
            if (!content) {
                status.textContent = 'Write some note text before saving.';
                return;
            }

            const data = new FormData();
            data.append('action', 'save');
            data.append('note_id', String(editingPrincipalNoteId || 0));
            data.append('title', title);
            data.append('content', content);
            saveButton.disabled = true;
            status.textContent = editingPrincipalNoteId ? 'Updating note…' : 'Saving note…';
            try {
                const response = await fetch(appUrl('api/principal-notes.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'The note could not be saved.');
                cancelPrincipalNoteEdit();
                status.textContent = result.message;
                await loadPrincipalNotes();
                showToast(result.message, 'success');
            } catch (error) {
                status.textContent = error instanceof Error ? error.message : 'The note could not be saved.';
                showToast(status.textContent, 'error');
            } finally {
                saveButton.disabled = false;
            }
        }

        async function deletePrincipalNote(noteId) {
            if (!window.confirm('Delete this note? This cannot be undone.')) return;
            const status = document.getElementById('principal-note-status');
            const data = new FormData();
            data.append('action', 'delete');
            data.append('note_id', String(noteId));
            status.textContent = 'Deleting note…';
            try {
                const response = await fetch(appUrl('api/principal-notes.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'The note could not be deleted.');
                if (editingPrincipalNoteId === Number(noteId)) cancelPrincipalNoteEdit();
                status.textContent = result.message;
                await loadPrincipalNotes();
                showToast(result.message, 'success');
            } catch (error) {
                status.textContent = error instanceof Error ? error.message : 'The note could not be deleted.';
                showToast(status.textContent, 'error');
            }
        }

        function switchTab(tabId) {
            const roleTabs = {
                system_admin: ['dashboard', 'gis', 'schools', 'students', 'staff', 'finance', 'meetings', 'infrastructure', 'school-issues', 'discipline', 'timetable', 'reports', 'documents', 'audit', 'users'],
                principal: ['dashboard', 'gis', 'schools', 'students', 'staff', 'finance', 'meetings', 'infrastructure', 'school-issues', 'discipline', 'timetable', 'reports', 'documents', 'audit', 'users', 'notes'],
                bursar: ['dashboard', 'finance', 'reports', 'documents', 'school-issues'],
                secretary: ['dashboard', 'schools', 'students', 'meetings', 'staff', 'reports', 'documents', 'school-issues'],
                teacher: ['dashboard', 'my-class', 'class-list', 'attendance', 'discipline', 'timetable', 'meetings', 'documents', 'school-issues']
            };
            if (!(roleTabs[currentRole] || ['dashboard']).includes(tabId)) {
                showToast('This section is not available for your position.', 'error');
                return;
            }
            if (tabId === 'finance' && currentRole === 'secretary') {
                showToast('Access Denied (Section 6.1): Secretary role lacks financial clearance.', 'error');
                return;
            }
            currentTab = tabId;
            updateAdminNavSelections();

            document.querySelectorAll('.view-section').forEach(el => el.classList.add('hidden'));
            const activeSection = document.getElementById(`view-${tabId}`);
            if (activeSection) activeSection.classList.remove('hidden');

            const titles = {
                dashboard: CURRENT_USER.roleCode === 'TEACHER' ? 'My teaching' : 'School overview',
                meetings: CURRENT_USER.roleCode === 'TEACHER' ? 'Staff Meetings' : 'School Meetings',
                'my-class': 'My class enrolment',
                'class-list': 'Class list',
                attendance: 'Attendance',
                gis: 'GIS & Regional Map',
                schools: 'Schools Registry',
                students: CURRENT_USER.roleCode === 'SECRETARY' ? 'School Student List' : 'Students & Enrolment',
                staff: 'Staff Directory',
                finance: 'Finance & Levies',
                infrastructure: 'Infrastructure & Facilities',
                'school-issues': 'School Needs & Follow-up',
                discipline: 'Disciplinary cases',
                timetable: CURRENT_USER.roleCode === 'TEACHER' ? 'My timetable' : 'Teacher timetable',
                reports: 'Reports & Analytics',
                documents: 'Document Repository',
                audit: 'Audit & Activity Logs',
                notes: 'My Notes',
                users: 'Manage users'
            };
            document.getElementById('breadcrumb-current').textContent = titles[tabId] || 'Dashboard';

            document.querySelectorAll('.nav-btn').forEach(btn => {
                btn.classList.toggle('nav-pill-active', btn.dataset.tab === tabId);
            });

            if (tabId === 'gis') {
                initEswatiniMap();
            }
            if (tabId === 'students') {
                loadStudentsData();
            }
            if (tabId === 'staff') {
                loadStaffData();
            }
            if (tabId === 'infrastructure') {
                loadFacilities();
            }
            if (tabId === 'school-issues') {
                loadSchoolIssues();
            }
            if (tabId === 'meetings') {
                loadSchoolMeetings();
            }
            if (tabId === 'my-class') {
                loadClassReports();
                loadEarlyWarnings();
            }
            if (tabId === 'class-list') {
                loadTeacherClassList();
            }
            if (tabId === 'attendance') {
                loadAttendanceClasses();
            }
            if (tabId === 'discipline') {
                loadDisciplinaryCases();
            }
            if (tabId === 'timetable') {
                loadTeacherTimetable();
            }
            if (tabId === 'audit') {
                loadAuditEvents();
            }
            if (tabId === 'notes') {
                loadPrincipalNotes();
            }
            if (tabId === 'finance') {
                renderFinanceLedger();
                loadFinanceReport();
                loadLearnerFinance();
                if (CURRENT_USER.isAdmin) loadAdminReceiptHistory();
            }
            // Close mobile drawer if open
            const sidebar = document.getElementById('sidebar');
            const backdrop = document.getElementById('sidebar-backdrop');
            if (!sidebar.classList.contains('-translate-x-full') && window.innerWidth < 1024) {
                sidebar.classList.add('-translate-x-full');
                backdrop.classList.add('hidden');
            }
        }

        let disciplinaryCasesPage = 1;
        let disciplinaryCasesRequestId = 0;
        let disciplinaryStudents = [];
        let DISCIPLINARY_CASES_DATA = null;

        function updateDisciplinaryClasses() {
            const studentSelect = document.getElementById('disciplinary-student');
            const classSelect = document.getElementById('disciplinary-class');
            if (!studentSelect || !classSelect) return;
            const studentId = Number(studentSelect.value);
            const currentClass = classSelect.value;
            const classes = [...new Set(disciplinaryStudents
                .filter(row => Number(row.student_id) === studentId)
                .map(row => row.class_name)
                .filter(Boolean))];
            classSelect.innerHTML = classes.length
                ? classes.map(className => `<option value="${escapeHTML(className)}">${escapeHTML(className)}</option>`).join('')
                : '<option value="">No saved class for this learner</option>';
            if (classes.includes(currentClass)) classSelect.value = currentClass;
            classSelect.disabled = classes.length === 0;
        }

        function renderDisciplinaryStudents(students) {
            const select = document.getElementById('disciplinary-student');
            if (!select) return;
            const currentValue = select.value;
            disciplinaryStudents = Array.isArray(students) ? students : [];
            const uniqueStudents = new Map();
            disciplinaryStudents.forEach(student => {
                if (!uniqueStudents.has(Number(student.student_id))) uniqueStudents.set(Number(student.student_id), student);
            });
            select.innerHTML = uniqueStudents.size
                ? '<option value="">Choose a learner in your saved classes</option>' + [...uniqueStudents.values()].map(student => `
                    <option value="${Number(student.student_id)}">${escapeHTML(student.first_name)} ${escapeHTML(student.last_name)} · ${escapeHTML(student.student_number)}</option>
                `).join('')
                : '<option value="">No linked learners found for this year and term</option>';
            if (uniqueStudents.has(Number(currentValue))) select.value = currentValue;
            updateDisciplinaryClasses();
        }

        async function loadDisciplinaryCases() {
            const body = document.getElementById('disciplinary-cases-body');
            const summary = document.getElementById('disciplinary-summary');
            const pageStatus = document.getElementById('disciplinary-page-status');
            if (!body || !summary || !pageStatus) return;
            const isTeacher = CURRENT_USER.roleCode === 'TEACHER';
            const year = isTeacher
                ? (document.getElementById('disciplinary-report-year')?.value || String(new Date().getFullYear()))
                : (document.getElementById('disciplinary-filter-year')?.value || String(new Date().getFullYear()));
            const term = isTeacher
                ? (document.getElementById('disciplinary-report-term')?.value || '1')
                : (document.getElementById('disciplinary-filter-term')?.value || '0');
            const params = new URLSearchParams({ year, term, page: String(disciplinaryCasesPage) });
            if (CURRENT_USER.isAdmin) params.set('school', document.getElementById('disciplinary-school-filter')?.value || 'ALL');
            const requestId = ++disciplinaryCasesRequestId;
            body.innerHTML = '<tr><td colspan="7" class="px-4 py-4 text-slate-500">Loading disciplinary cases…</td></tr>';
            pageStatus.textContent = '';
            try {
                const response = await fetch(appUrl(`api/disciplinary-cases.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Disciplinary cases could not be loaded.');
                if (requestId !== disciplinaryCasesRequestId) return;
                DISCIPLINARY_CASES_DATA = result;
                if (isTeacher) renderDisciplinaryStudents(result.students);
                const totals = result.summary || {};
                summary.innerHTML = [
                    ['All cases', totals.total || 0, 'bg-slate-50 text-slate-800'],
                    ['Reported', totals.reported || 0, 'bg-rose-50 text-rose-800'],
                    ['Under review', totals.under_review || 0, 'bg-amber-50 text-amber-800'],
                    ['Resolved', totals.resolved || 0, 'bg-emerald-50 text-emerald-800']
                ].map(([label, count, color]) => `<div class="rounded-lg border border-slate-200 p-3 ${color}"><span class="text-[11px] font-semibold">${label}</span><div class="mt-1 text-xl font-bold tabular-nums">${Number(count).toLocaleString()}</div></div>`).join('');
                const canReview = ['SYSTEM_ADMIN', 'PRINCIPAL'].includes(CURRENT_USER.roleCode);
                const typeLabels = {
                    bullying: 'Bullying', fighting: 'Fighting', disruption: 'Class disruption',
                    property_damage: 'Property damage', substance_use: 'Substance-related concern',
                    attendance: 'Attendance', other: 'Other'
                };
                const statusClasses = {
                    reported: 'bg-rose-50 text-rose-800',
                    under_review: 'bg-amber-50 text-amber-800',
                    resolved: 'bg-emerald-50 text-emerald-800'
                };
                body.innerHTML = result.rows.length ? result.rows.map(row => `
                    <tr class="align-top hover:bg-slate-50">
                        <td class="whitespace-nowrap px-4 py-3">${escapeHTML(row.incident_date)}</td>
                        <td class="px-4 py-3"><strong>${escapeHTML(row.student_name)}</strong><small class="block text-slate-500">${escapeHTML(row.student_number)}${CURRENT_USER.isAdmin ? ` · ${escapeHTML(row.school_name)}` : ''}</small></td>
                        <td class="px-4 py-3">${escapeHTML(typeLabels[row.incident_type] || 'Other')}</td>
                        <td class="px-4 py-3">${escapeHTML(row.class_name)}<small class="block text-slate-500">${escapeHTML(row.teacher_name)}</small></td>
                        <td class="min-w-[220px] px-4 py-3"><details><summary class="cursor-pointer font-semibold text-ame-navy">Read report</summary><p class="mt-2 whitespace-pre-wrap text-slate-700">${escapeHTML(row.description)}</p>${row.action_taken ? `<p class="mt-2 whitespace-pre-wrap text-slate-500"><strong>Action taken:</strong> ${escapeHTML(row.action_taken)}</p>` : ''}</details></td>
                        <td class="px-4 py-3"><span class="rounded-full px-2 py-1 text-[10px] font-bold ${statusClasses[row.status] || 'bg-slate-100 text-slate-700'}">${escapeHTML(String(row.status || 'reported').replace(/_/g, ' '))}</span></td>
                        <td class="px-4 py-3">${canReview && row.status !== 'resolved' ? `<div class="flex min-w-32 flex-col gap-1"><button type="button" onclick="updateDisciplinaryCaseStatus(${Number(row.id)}, 'under_review')" class="rounded border border-amber-300 bg-amber-50 px-2 py-1 text-[10px] font-semibold text-amber-900">Mark in review</button><button type="button" onclick="updateDisciplinaryCaseStatus(${Number(row.id)}, 'resolved')" class="rounded border border-emerald-300 bg-emerald-50 px-2 py-1 text-[10px] font-semibold text-emerald-900">Resolve case</button></div>` : '<span class="text-slate-400">—</span>'}</td>
                    </tr>
                `).join('') : '<tr><td colspan="7" class="px-4 py-5 text-slate-500">No disciplinary cases were recorded for this selection.</td></tr>';
                const start = result.count > 0 ? ((result.page - 1) * result.per_page) + 1 : 0;
                const end = Math.min(result.page * result.per_page, result.count);
                pageStatus.textContent = result.count > 0
                    ? `Showing ${start.toLocaleString()}–${end.toLocaleString()} of ${Number(result.count).toLocaleString()} · Page ${result.page} of ${result.pages}`
                    : 'No cases to display.';
                document.getElementById('disciplinary-previous').disabled = result.page <= 1;
                document.getElementById('disciplinary-next').disabled = result.page >= result.pages;
                disciplinaryCasesPage = result.page;
            } catch (error) {
                if (requestId !== disciplinaryCasesRequestId) return;
                const message = error instanceof Error ? error.message : 'Disciplinary cases could not be loaded.';
                body.innerHTML = `<tr><td colspan="7" class="px-4 py-5 text-rose-700">${escapeHTML(message)}</td></tr>`;
                summary.replaceChildren();
                pageStatus.textContent = '';
            }
        }

        function changeDisciplinaryCasesPage(change) {
            disciplinaryCasesPage = Math.max(1, disciplinaryCasesPage + change);
            loadDisciplinaryCases();
        }

        async function submitDisciplinaryCase(event) {
            event.preventDefault();
            const form = event.currentTarget;
            const button = document.getElementById('disciplinary-submit-button');
            const status = document.getElementById('disciplinary-report-status');
            button.disabled = true;
            status.classList.remove('text-rose-700');
            status.textContent = 'Sending report to your principal and linked parent/guardian…';
            const data = new FormData(form);
            data.set('action', 'create_case');
            try {
                const response = await fetch(appUrl('api/disciplinary-cases.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'The report could not be sent.');
                status.textContent = result.message;
                form.reset();
                disciplinaryCasesPage = 1;
                await loadDisciplinaryCases();
            } catch (error) {
                status.textContent = error instanceof Error ? error.message : 'The report could not be sent.';
                status.classList.add('text-rose-700');
            } finally {
                button.disabled = false;
            }
        }

        async function updateDisciplinaryCaseStatus(caseId, nextStatus) {
            if (nextStatus === 'resolved' && !window.confirm('Mark this case as resolved? The linked parent/guardian will see the updated status.')) return;
            const data = new FormData();
            data.set('action', 'update_status');
            data.set('case_id', String(caseId));
            data.set('status', nextStatus);
            try {
                const response = await fetch(appUrl('api/disciplinary-cases.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Case status could not be updated.');
                showToast(result.message, 'success');
                await loadDisciplinaryCases();
            } catch (error) {
                showToast(error instanceof Error ? error.message : 'Case status could not be updated.', 'error');
            }
        }

        let TEACHER_TIMETABLE_DATA = { entries: [], teachers: [], schoolId: 0 };
        let timetableRequestId = 0;
        const TIMETABLE_DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

        async function loadTeacherTimetable() {
            const body = document.getElementById('timetable-entries-body');
            const status = document.getElementById('timetable-status');
            if (!body || !status) return;
            const year = document.getElementById('timetable-year')?.value || String(new Date().getFullYear());
            const term = document.getElementById('timetable-term')?.value || '1';
            const params = new URLSearchParams({ year, term });
            if (CURRENT_USER.isAdmin) {
                const schoolId = document.getElementById('timetable-school')?.value || '';
                if (!schoolId) {
                    status.textContent = 'Choose a school to view or manage its teacher timetables.';
                    body.innerHTML = '<tr><td colspan="7" class="px-4 py-5 text-slate-500">Choose a school, year, and term to view the timetable.</td></tr>';
                    TEACHER_TIMETABLE_DATA = { entries: [], teachers: [], schoolId: 0 };
                    const teacherSelect = document.getElementById('timetable-teacher');
                    if (teacherSelect) teacherSelect.innerHTML = '<option value="">Choose school first</option>';
                    return;
                }
                params.set('school_id', schoolId);
            }
            const requestId = ++timetableRequestId;
            status.textContent = 'Loading weekly timetable…';
            body.innerHTML = '<tr><td colspan="7" class="px-4 py-5 text-slate-500">Loading timetable periods…</td></tr>';
            try {
                const response = await fetch(appUrl(`api/timetable.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Teacher timetable could not be loaded.');
                if (requestId !== timetableRequestId) return;
                TEACHER_TIMETABLE_DATA = { ...result, entries: Array.isArray(result.entries) ? result.entries : [] };
                const teacherSelect = document.getElementById('timetable-teacher');
                if (teacherSelect) {
                    const priorStaffId = teacherSelect.value;
                    teacherSelect.innerHTML = result.teachers.length
                        ? '<option value="">Choose teacher</option>' + result.teachers.map(teacher => `<option value="${Number(teacher.id)}">${escapeHTML(teacher.first_name)} ${escapeHTML(teacher.last_name)}${teacher.subject ? ` · ${escapeHTML(teacher.subject)}` : ''}</option>`).join('')
                        : '<option value="">No active teaching staff found</option>';
                    if (result.teachers.some(teacher => String(teacher.id) === priorStaffId)) teacherSelect.value = priorStaffId;
                }
                if (!result.year_exists) {
                    status.textContent = `Academic year ${escapeHTML(year)} is not set up for this school yet.`;
                } else {
                    status.textContent = `${result.entries.length.toLocaleString()} weekly period${result.entries.length === 1 ? '' : 's'} · Academic year ${escapeHTML(year)} · Term ${escapeHTML(term)}.`;
                }
                const canManage = CURRENT_USER.isAdmin || CURRENT_USER.roleCode === 'TEACHER';
                body.innerHTML = result.entries.length ? result.entries.map(entry => `
                    <tr class="hover:bg-slate-50">
                        <td class="whitespace-nowrap px-4 py-3 font-semibold">${TIMETABLE_DAYS[Number(entry.day_of_week) - 1] || '—'}</td>
                        <td class="whitespace-nowrap px-4 py-3">${escapeHTML(String(entry.starts_at).slice(0, 5))}–${escapeHTML(String(entry.ends_at).slice(0, 5))}</td>
                        <td class="px-4 py-3">${escapeHTML(entry.teacher_first_name)} ${escapeHTML(entry.teacher_last_name)}</td>
                        <td class="px-4 py-3">${escapeHTML(entry.subject)}</td>
                        <td class="px-4 py-3">${escapeHTML(entry.class_name)}</td>
                        <td class="px-4 py-3">${escapeHTML(entry.room || '—')}</td>
                        <td class="px-4 py-3">${canManage ? `<div class="flex gap-2"><button type="button" onclick="editTimetableEntry(${Number(entry.id)})" class="font-semibold text-ame-green hover:underline">Edit</button><button type="button" onclick="deleteTimetableEntry(${Number(entry.id)})" class="font-semibold text-rose-700 hover:underline">Remove</button></div>` : '—'}</td>
                    </tr>
                `).join('') : `<tr><td colspan="7" class="px-4 py-5 text-slate-500">${result.year_exists ? 'No timetable periods have been entered for this term.' : 'Create the academic year before adding timetable periods.'}</td></tr>`;
            } catch (error) {
                if (requestId !== timetableRequestId) return;
                const message = error instanceof Error ? error.message : 'Teacher timetable could not be loaded.';
                status.textContent = message;
                body.innerHTML = `<tr><td colspan="7" class="px-4 py-5 text-rose-700">${escapeHTML(message)}</td></tr>`;
            }
        }

        function resetTimetableForm() {
            const form = document.getElementById('timetable-entry-form');
            if (!form) return;
            form.reset();
            document.getElementById('timetable-entry-id').value = '0';
            document.getElementById('timetable-form-title').textContent = 'Add weekly period';
            document.getElementById('timetable-save-button').textContent = 'Save period';
            document.getElementById('timetable-cancel-edit').classList.add('hidden');
            const status = document.getElementById('timetable-form-status');
            status.textContent = '';
            status.classList.remove('text-rose-700');
        }

        function editTimetableEntry(entryId) {
            const entry = TEACHER_TIMETABLE_DATA.entries.find(row => Number(row.id) === Number(entryId));
            const form = document.getElementById('timetable-entry-form');
            if (!entry || !form) return;
            form.elements.entry_id.value = entry.id;
            if (form.elements.staff_member_id) form.elements.staff_member_id.value = entry.staff_member_id;
            form.elements.day_of_week.value = entry.day_of_week;
            form.elements.starts_at.value = String(entry.starts_at).slice(0, 5);
            form.elements.ends_at.value = String(entry.ends_at).slice(0, 5);
            form.elements.subject.value = entry.subject;
            form.elements.class_name.value = entry.class_name;
            form.elements.room.value = entry.room || '';
            document.getElementById('timetable-form-title').textContent = 'Edit weekly period';
            document.getElementById('timetable-save-button').textContent = 'Save changes';
            document.getElementById('timetable-cancel-edit').classList.remove('hidden');
            form.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        async function saveTimetableEntry(event) {
            event.preventDefault();
            const form = event.currentTarget;
            const status = document.getElementById('timetable-form-status');
            const data = new FormData(form);
            data.set('action', 'save');
            data.set('year', document.getElementById('timetable-year').value);
            data.set('term', document.getElementById('timetable-term').value);
            if (CURRENT_USER.isAdmin) data.set('school_id', document.getElementById('timetable-school').value);
            const button = document.getElementById('timetable-save-button');
            button.disabled = true;
            status.textContent = 'Saving timetable period…';
            try {
                const response = await fetch(appUrl('api/timetable.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Timetable entry could not be saved.');
                resetTimetableForm();
                document.getElementById('timetable-form-status').textContent = result.message;
                await loadTeacherTimetable();
            } catch (error) {
                status.textContent = error instanceof Error ? error.message : 'Timetable entry could not be saved.';
                status.classList.add('text-rose-700');
            } finally {
                button.disabled = false;
            }
        }

        async function deleteTimetableEntry(entryId) {
            if (!window.confirm('Remove this timetable period?')) return;
            const data = new FormData();
            data.set('action', 'delete');
            data.set('entry_id', String(entryId));
            if (CURRENT_USER.isAdmin) data.set('school_id', document.getElementById('timetable-school').value);
            try {
                const response = await fetch(appUrl('api/timetable.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Timetable entry could not be removed.');
                showToast(result.message, 'success');
                await loadTeacherTimetable();
            } catch (error) {
                showToast(error instanceof Error ? error.message : 'Timetable entry could not be removed.', 'error');
            }
        }

        async function importTeacherTimetableCsv(event) {
            event.preventDefault();
            const form = event.currentTarget;
            const button = document.getElementById('timetable-csv-button');
            const status = document.getElementById('timetable-csv-status');
            const year = document.getElementById('timetable-year').value;
            const term = document.getElementById('timetable-term').value;
            if (!form.elements.timetable_csv.files?.length) {
                status.textContent = 'Choose a CSV file first.';
                status.className = 'text-xs text-rose-700';
                return;
            }
            if (!window.confirm(`Replace your timetable for ${year}, Term ${term}? Other terms will not be changed.`)) return;
            const data = new FormData(form);
            data.set('action', 'import_csv');
            data.set('year', year);
            data.set('term', term);
            button.disabled = true;
            status.className = 'text-xs text-slate-600';
            status.textContent = 'Validating and importing timetable…';
            try {
                const response = await fetch(appUrl('api/timetable.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'The timetable CSV could not be imported.');
                form.reset();
                status.textContent = result.message;
                status.className = 'text-xs text-emerald-700';
                await loadTeacherTimetable();
            } catch (error) {
                status.textContent = error instanceof Error ? error.message : 'The timetable CSV could not be imported.';
                status.className = 'text-xs text-rose-700';
            } finally {
                button.disabled = false;
            }
        }

        async function uploadTeacherTimetablePdf(event) {
            event.preventDefault();
            const form = event.currentTarget;
            const button = document.getElementById('timetable-pdf-button');
            const status = document.getElementById('timetable-pdf-status');
            const file = form.elements.document.files?.[0];
            if (!file) {
                status.textContent = 'Choose a PDF file first.';
                status.className = 'text-xs text-rose-700';
                return;
            }
            const year = document.getElementById('timetable-year').value;
            const term = document.getElementById('timetable-term').value;
            const payload = new FormData();
            payload.set('action', 'upload');
            payload.set('category', 'Teacher Records');
            payload.set('title', `Timetable ${year} Term ${term}`);
            payload.set('tags', `teacher timetable, year ${year}, term ${term}`);
            payload.set('document', file, file.name);
            button.disabled = true;
            status.className = 'text-xs text-slate-600';
            status.textContent = 'Uploading PDF to your private Teacher Records…';
            try {
                const response = await fetch(appUrl('api/documents.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: payload
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'The timetable PDF could not be uploaded.');
                form.reset();
                status.textContent = `${result.message} Your principal can review it in the Documents repository.`;
                status.className = 'text-xs text-emerald-700';
                await loadDocumentsRepository();
            } catch (error) {
                status.textContent = error instanceof Error ? error.message : 'The timetable PDF could not be uploaded.';
                status.className = 'text-xs text-rose-700';
            } finally {
                button.disabled = false;
            }
        }

        function schoolReportLetterheadMarkup(school) {
            const name = school?.name || school?.school_name || 'School';
            const code = school?.code || school?.school_code || '';
            const postalAddress = school?.postalAddress || school?.school_postal_address || school?.postal_address || '';
            const phone = school?.phone || school?.school_phone || '';
            const email = school?.email || school?.school_email || '';
            const faxCellPhone = school?.faxCellPhone || school?.school_fax_cell_phone || '';
            const emblemUrl = school?.emblemUrl || school?.school_emblem_url || school?.emblem_url || '';
            const initials = String(name).split(/\s+/).filter(Boolean).map(part => part[0]).join('').slice(0, 4);
            return `<header class="school-report-letterhead mb-4 flex flex-wrap items-start justify-between gap-4 border-b border-slate-200 pb-4">
                <div class="school-report-letterhead-copy min-w-[220px] flex-1">
                    <h1 class="font-heading text-xl font-bold uppercase text-emerald-900">${escapeHTML(name)}</h1>
                    ${code ? `<p class="school-report-code text-[10px] text-slate-500">${escapeHTML(code)}</p>` : ''}
                    <p class="mt-1 text-xs text-slate-700">${escapeHTML(postalAddress || 'Postal address not recorded')}</p>
                    <p class="mt-1 text-xs text-slate-700">Phone: ${escapeHTML(phone || 'Not recorded')}${faxCellPhone ? ` · Fax / cell: ${escapeHTML(faxCellPhone)}` : ''}</p>
                    <p class="mt-1 text-xs text-slate-700">Email: ${email ? `<a class="text-blue-700 underline" href="mailto:${escapeHTML(email)}">${escapeHTML(email)}</a>` : 'Not recorded'}</p>
                </div>
                ${emblemUrl
                    ? `<img class="school-report-emblem h-28 w-40 object-contain" src="${escapeHTML(emblemUrl)}" alt="${escapeHTML(name)} emblem">`
                    : `<div class="school-report-emblem-placeholder flex h-28 w-40 flex-col items-center justify-center bg-slate-100 text-lg font-bold text-slate-700" role="img" aria-label="${escapeHTML(name)} emblem not supplied">${escapeHTML(initials || 'AME')}<small class="text-[10px] font-normal">Emblem not supplied</small></div>`}
            </header>`;
        }

        function writeSchoolReportPrintDocument(title, content) {
            const printWindow = window.open('', '_blank');
            if (!printWindow) {
                showToast('Allow pop-ups to print or save this report as PDF.', 'error');
                return false;
            }
            printWindow.document.write(`<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>${escapeHTML(title)}</title><style>
                body{font-family:Arial,sans-serif;color:#172b3a;margin:24px;font-size:12px;line-height:1.45}
                .school-report-letterhead{display:grid;grid-template-columns:1fr 180px;gap:24px;align-items:start;border-bottom:2px solid #d8e2dc;padding:0 0 18px;margin:0 0 20px}
                .school-report-letterhead h1{font-family:Georgia,serif;color:#28613b;font-size:25px;margin:0 0 8px;text-transform:uppercase}
                .school-report-letterhead p{margin:4px 0;font-size:13px}
                .school-report-letterhead a{color:#1473c9}
                .school-report-code{font-size:10px!important;color:#64748b}
                .school-report-emblem{width:180px;height:135px;object-fit:contain;justify-self:end}
                .school-report-emblem-placeholder{width:180px;height:110px;display:flex;flex-direction:column;justify-content:center;align-items:center;background:#f1f5f9;color:#334155;font-weight:bold;font-size:24px}
                .school-report-emblem-placeholder small{font-size:10px;font-weight:normal}
                h2{font-size:18px;margin:0 0 10px}h3,h4,h5{break-after:avoid}
                section{border:1px solid #cbd5e1;border-radius:6px;overflow:hidden;margin:12px 0;break-inside:avoid}
                p{line-height:1.5}table{width:100%;border-collapse:collapse}th,td{border-bottom:1px solid #e2e8f0;padding:7px;text-align:left}
                th{font-size:10px;text-transform:uppercase}dl{display:grid;grid-template-columns:1fr auto;gap:8px 18px;padding:12px;margin:0}dt{color:#64748b}dd{margin:0;font-weight:bold;text-align:right}
                .grid{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}.lg\\\\:grid-cols-2{grid-template-columns:repeat(2,1fr)}
                .rounded-lg{border-radius:6px}.border{border:1px solid #cbd5e1}.p-3{padding:10px}.p-4{padding:14px}
                .text-slate-500{color:#64748b}.text-ame-navy{color:#17324d}.font-bold,.font-semibold{font-weight:bold}.text-lg{font-size:17px}
                .mt-1{margin-top:5px}.mb-2{margin-bottom:8px}.whitespace-pre-wrap{white-space:pre-wrap}
                @media print{body{margin:12mm}.school-report-letterhead{break-inside:avoid}}
            </style></head><body>${content}</body></html>`);
            printWindow.document.close();
            printWindow.focus();
            window.setTimeout(() => printWindow.print(), 350);
            return true;
        }

        let reportsFinanceChart = null;
        let reportsFinanceRequestId = 0;
        let REPORTS_FINANCE_DATA = null;

        async function loadReportsFinanceAnalytics() {
            const incomeElement = document.getElementById('reports-finance-income');
            const expenditureElement = document.getElementById('reports-finance-expenditure');
            const netElement = document.getElementById('reports-finance-net');
            const statusElement = document.getElementById('reports-finance-status');
            const canvas = document.getElementById('reports-finance-chart');
            const monthlyBody = document.getElementById('reports-finance-monthly-body');
            if (!incomeElement || !expenditureElement || !netElement || !statusElement || !canvas || !monthlyBody) return;

            const year = document.getElementById('reports-finance-year')?.value || String(new Date().getFullYear());
            const selectedTerm = Number(document.getElementById('reports-finance-term')?.value || 0);
            const params = new URLSearchParams({
                type: 'finance_monthly_summary',
                year,
                term: String(selectedTerm)
            });
            const requestId = ++reportsFinanceRequestId;
            REPORTS_FINANCE_DATA = null;
            if (CURRENT_USER.isAdmin) {
                params.set('school', document.getElementById('reports-finance-school')?.value || 'ALL');
            } else {
                params.set('school', CURRENT_USER.schoolCode || '');
            }

            statusElement.textContent = 'Loading finance activity…';
            monthlyBody.innerHTML = '<tr><td colspan="5" class="px-3 py-3 text-slate-500">Loading monthly totals…</td></tr>';
            try {
                const response = await fetch(appUrl(`api/report.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Finance analytics could not be loaded.');
                if (requestId !== reportsFinanceRequestId) return;
                REPORTS_FINANCE_DATA = {
                    ...result,
                    year,
                    term: selectedTerm,
                    schoolCode: CURRENT_USER.isAdmin
                        ? (document.getElementById('reports-finance-school')?.value || 'ALL')
                        : (CURRENT_USER.schoolCode || ''),
                    school: CURRENT_USER.isAdmin
                        ? (document.getElementById('reports-finance-school')?.options[document.getElementById('reports-finance-school')?.selectedIndex]?.textContent || 'All schools')
                        : (CURRENT_USER.schoolName || CURRENT_USER.schoolCode || 'Assigned school')
                };

                const monthlyIncome = Array(12).fill(0);
                const monthlyExpenditure = Array(12).fill(0);
                const monthlyTransactions = Array(12).fill(0);
                (Array.isArray(result.monthly) ? result.monthly : []).forEach(row => {
                    const month = Number(row.month) - 1;
                    if (month < 0 || month > 11) return;
                    monthlyTransactions[month] = Number(row.transaction_count || 0);
                    monthlyIncome[month] = Number(row.income || 0);
                    monthlyExpenditure[month] = Number(row.expenditure || 0);
                });

                const formatMoney = amount => `E${Number(amount || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
                const visibleMonths = selectedTerm > 0
                    ? Array.from({ length: 4 }, (_, index) => (selectedTerm - 1) * 4 + index)
                    : months.map((_, index) => index);
                monthlyBody.innerHTML = visibleMonths.map(month => {
                    const monthlyNet = monthlyIncome[month] - monthlyExpenditure[month];
                    return `<tr>
                        <td class="px-3 py-2"><button type="button" onclick="openFinanceMonthTransactions(${month + 1})" class="text-left font-semibold text-ame-navy hover:text-ame-green hover:underline">${months[month]} ${escapeHTML(year)}<span class="block text-[10px] font-normal text-slate-500">View monthly transactions</span></button></td>
                        <td class="px-3 py-2 text-right"><button type="button" onclick="openFinanceMonthTransactions(${month + 1})" class="font-semibold text-ame-green hover:underline">${monthlyTransactions[month].toLocaleString()} <span class="text-[10px] font-normal">view</span></button></td>
                        <td class="px-3 py-2 text-right text-emerald-700">${formatMoney(monthlyIncome[month])}</td>
                        <td class="px-3 py-2 text-right text-rose-700">${formatMoney(monthlyExpenditure[month])}</td>
                        <td class="px-3 py-2 text-right font-semibold">${formatMoney(monthlyNet)}</td>
                    </tr>`;
                }).join('');
                const net = Number(result.income || 0) - Number(result.expenditure || 0);
                incomeElement.textContent = formatMoney(result.income);
                expenditureElement.textContent = formatMoney(result.expenditure);
                netElement.textContent = formatMoney(net);
                netElement.className = `mt-1 text-xl font-bold ${net < 0 ? 'text-rose-700' : 'text-ame-navy'}`;
                statusElement.textContent = `${Number(result.count || 0).toLocaleString()} recorded transactions · ${selectedTerm > 0 ? `Term ${selectedTerm}` : 'Full year'} ${year}.`;

                if (typeof Chart === 'undefined') throw new Error('The finance chart library did not load. Refresh the page to try again.');
                if (reportsFinanceChart) reportsFinanceChart.destroy();
                reportsFinanceChart = new Chart(canvas.getContext('2d'), {
                    type: 'bar',
                    data: {
                        labels: visibleMonths.map(month => `${months[month]} ${year}`),
                        datasets: [
                            { label: 'Money in', data: visibleMonths.map(month => monthlyIncome[month]), backgroundColor: '#0B5D3B', borderRadius: 4 },
                            { label: 'Money out', data: visibleMonths.map(month => monthlyExpenditure[month]), backgroundColor: '#C2413B', borderRadius: 4 }
                        ]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: { mode: 'index', intersect: false },
                        plugins: { legend: { position: 'bottom' } },
                        scales: {
                            y: { beginAtZero: true, ticks: { callback: value => `E${Number(value).toLocaleString()}` } }
                        }
                    }
                });
            } catch (error) {
                if (requestId !== reportsFinanceRequestId) return;
                const message = error instanceof Error ? error.message : 'Finance analytics could not be loaded.';
                statusElement.textContent = message;
                incomeElement.textContent = 'Unavailable';
                expenditureElement.textContent = 'Unavailable';
                netElement.textContent = 'Unavailable';
                monthlyBody.innerHTML = `<tr><td colspan="5" class="px-3 py-3 text-rose-700">${escapeHTML(message)}</td></tr>`;
                if (reportsFinanceChart) {
                    reportsFinanceChart.destroy();
                    reportsFinanceChart = null;
                }
            }
        }

        let FINANCE_MONTH_TRANSACTIONS = { year: '', term: 0, month: 0, page: 1, search: '' };
        let financeMonthRequestId = 0;
        let financeMonthTrigger = null;

        function openFinanceMonthTransactions(month) {
            if (!REPORTS_FINANCE_DATA) return;
            financeMonthTrigger = document.activeElement;
            FINANCE_MONTH_TRANSACTIONS = {
                year: String(REPORTS_FINANCE_DATA.year),
                term: Number(REPORTS_FINANCE_DATA.term),
                month: Number(month),
                page: 1,
                search: ''
            };
            const monthName = new Date(Number(FINANCE_MONTH_TRANSACTIONS.year), Number(month) - 1, 1)
                .toLocaleString(undefined, { month: 'long' });
            document.getElementById('finance-month-transactions-title').textContent = `${monthName} ${FINANCE_MONTH_TRANSACTIONS.year} transactions`;
            document.getElementById('finance-month-transactions-search').value = '';
            document.getElementById('finance-month-transactions-modal').classList.remove('hidden');
            document.getElementById('finance-month-transactions-modal').classList.add('flex');
            document.getElementById('finance-month-transactions-search').focus();
            loadFinanceMonthTransactions();
        }

        function closeFinanceMonthTransactions(restoreFocus = true) {
            const modal = document.getElementById('finance-month-transactions-modal');
            if (!modal) return;
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            if (restoreFocus && financeMonthTrigger && typeof financeMonthTrigger.focus === 'function') financeMonthTrigger.focus();
            financeMonthTrigger = null;
        }

        function searchFinanceMonthTransactions(event) {
            event.preventDefault();
            FINANCE_MONTH_TRANSACTIONS.search = document.getElementById('finance-month-transactions-search')?.value.trim() || '';
            FINANCE_MONTH_TRANSACTIONS.page = 1;
            loadFinanceMonthTransactions();
        }

        function changeFinanceMonthTransactionsPage(change) {
            FINANCE_MONTH_TRANSACTIONS.page = Math.max(1, FINANCE_MONTH_TRANSACTIONS.page + change);
            loadFinanceMonthTransactions();
        }

        async function loadFinanceMonthTransactions() {
            const body = document.getElementById('finance-month-transactions-body');
            const summary = document.getElementById('finance-month-transactions-summary');
            const pageStatus = document.getElementById('finance-month-transactions-page-status');
            const previousButton = document.getElementById('finance-month-transactions-previous');
            const nextButton = document.getElementById('finance-month-transactions-next');
            if (!body || !summary || !pageStatus || !previousButton || !nextButton || !REPORTS_FINANCE_DATA) return;

            const requestId = ++financeMonthRequestId;
            const params = new URLSearchParams({
                type: 'finance_monthly_transactions',
                year: FINANCE_MONTH_TRANSACTIONS.year,
                term: String(FINANCE_MONTH_TRANSACTIONS.term),
                month: String(FINANCE_MONTH_TRANSACTIONS.month),
                page: String(FINANCE_MONTH_TRANSACTIONS.page),
                search: FINANCE_MONTH_TRANSACTIONS.search,
                school: REPORTS_FINANCE_DATA.schoolCode
            });
            body.innerHTML = '<tr><td colspan="7" class="px-4 py-5 text-slate-500">Loading transactions…</td></tr>';
            summary.textContent = 'Loading this month’s saved transactions…';
            try {
                const response = await fetch(appUrl(`api/report.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Monthly transactions could not be loaded.');
                if (requestId !== financeMonthRequestId) return;
                const rows = Array.isArray(result.rows) ? result.rows : [];
                const formatMoney = (currency, amount) => `${escapeHTML(currency || 'SZL')} ${Number(amount || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                body.innerHTML = rows.length ? rows.map(row => `
                    <tr class="hover:bg-slate-50">
                        <td class="whitespace-nowrap px-4 py-3 font-medium">${escapeHTML(row.transaction_date)}</td>
                        <td class="px-4 py-3">${escapeHTML(row.school)}</td>
                        <td class="px-4 py-3"><span class="rounded-full px-2 py-1 text-[10px] font-bold ${row.transaction_type === 'income' ? 'bg-emerald-50 text-emerald-800' : 'bg-rose-50 text-rose-800'}">${row.transaction_type === 'income' ? 'Money in' : 'Money out'}</span></td>
                        <td class="px-4 py-3">${escapeHTML(row.category || '—')}</td>
                        <td class="min-w-[220px] px-4 py-3">${escapeHTML(row.description || 'Description not recorded')}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right font-semibold">${formatMoney(row.currency, row.amount)}</td>
                        <td class="px-4 py-3">${escapeHTML(row.reference_number || '—')}</td>
                    </tr>
                `).join('') : '<tr><td colspan="7" class="px-4 py-5 text-slate-500">No transactions match this month and search.</td></tr>';

                const start = result.count > 0 ? ((result.page - 1) * result.per_page) + 1 : 0;
                const end = Math.min(result.page * result.per_page, result.count);
                summary.textContent = `${Number(result.count).toLocaleString()} transaction${result.count === 1 ? '' : 's'} in ${new Date(result.year, result.month - 1, 1).toLocaleString(undefined, { month: 'long', year: 'numeric' })}.`;
                pageStatus.textContent = result.count > 0 ? `Showing ${start.toLocaleString()}–${end.toLocaleString()} of ${Number(result.count).toLocaleString()} · Page ${result.page} of ${result.pages}` : 'No transactions to display.';
                previousButton.disabled = result.page <= 1;
                nextButton.disabled = result.page >= result.pages;
                previousButton.classList.toggle('opacity-50', previousButton.disabled);
                nextButton.classList.toggle('opacity-50', nextButton.disabled);
                FINANCE_MONTH_TRANSACTIONS.page = result.page;
            } catch (error) {
                if (requestId !== financeMonthRequestId) return;
                const message = error instanceof Error ? error.message : 'Monthly transactions could not be loaded.';
                body.innerHTML = `<tr><td colspan="7" class="px-4 py-5 text-rose-700">${escapeHTML(message)}</td></tr>`;
                summary.textContent = 'Monthly transactions could not be loaded.';
                pageStatus.textContent = '';
            }
        }

        async function fetchSchoolEmblemDataUrl(school) {
            if (!school.emblemUrl) return null;
            const response = await fetch(school.emblemUrl);
            if (!response.ok) throw new Error(`The emblem for ${school.name} could not be loaded.`);
            const image = await response.blob();
            return await new Promise((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = () => resolve(reader.result);
                reader.onerror = () => reject(new Error(`The emblem for ${school.name} could not be prepared for the PDF.`));
                reader.readAsDataURL(image);
            });
        }

        function getReportExportCriteria() {
            const year = Number(document.getElementById('report-export-year')?.value);
            const term = Number(document.getElementById('report-export-term')?.value);
            const schoolCode = CURRENT_USER.isAdmin
                ? (document.getElementById('report-export-school')?.value || 'ALL')
                : (CURRENT_USER.schoolCode || '');
            if (!Number.isInteger(year) || year < 2000 || year > 2100 || ![1, 2, 3].includes(term)) {
                throw new Error('Choose a valid academic year and term before exporting.');
            }
            if (!schoolCode) throw new Error('This account is not assigned to a school.');
            return { year, term, schoolCode };
        }

        async function downloadInstitutionTermlyProfile() {
            if (!window.jspdf?.jsPDF) {
                showToast('PDF download library could not be loaded.', 'error');
                return;
            }
            let criteria;
            try {
                criteria = getReportExportCriteria();
                if (criteria.schoolCode === 'ALL') throw new Error('Choose one school to export its institution profile.');
            } catch (error) {
                showToast(error instanceof Error ? error.message : 'Choose a school, academic year, and term.', 'error');
                return;
            }

            try {
                const params = new URLSearchParams({
                    type: 'school_overview',
                    year: String(criteria.year),
                    term: String(criteria.term),
                    school: criteria.schoolCode
                });
                const response = await fetch(appUrl(`api/report.php?${params}`));
                const report = await response.json();
                if (!response.ok || !report.success) throw new Error(report.message || 'The institution profile could not be loaded.');

                const { jsPDF } = window.jspdf;
                const pdf = new jsPDF({ orientation: 'portrait', unit: 'mm', format: 'a4' });
                const margin = 14;
                const pageWidth = pdf.internal.pageSize.getWidth();
                const pageHeight = pdf.internal.pageSize.getHeight();
                const school = {
                    name: report.school.name,
                    code: report.school.code,
                    postalAddress: report.school.postal_address,
                    phone: report.school.phone,
                    email: report.school.email,
                    faxCellPhone: report.school.fax_cell_phone,
                    emblemUrl: report.school.emblem_url
                };
                const emblem = await fetchSchoolEmblemDataUrl(school);
                const title = 'Institution Termly Profile';
                let y = 0;
                const drawPageHeader = () => {
                    y = 13;
                    const textWidth = 135;
                    const writeHeaderLine = (text, size, bold, color) => {
                        pdf.setFontSize(size);
                        pdf.setFont(undefined, bold ? 'bold' : 'normal');
                        if (color) pdf.setTextColor(...color);
                        const lines = pdf.splitTextToSize(String(text), textWidth);
                        pdf.text(lines, margin, y);
                        y += lines.length * (size * 0.38 + 0.5);
                    };
                    writeHeaderLine(school.name, 16, true, [40, 97, 59]);
                    writeHeaderLine(`School code: ${school.code}`, 8, false, [90, 100, 110]);
                    writeHeaderLine(school.postalAddress || 'Postal address: Not recorded', 9, false);
                    writeHeaderLine(`Phone: ${school.phone || 'Not recorded'}${school.faxCellPhone ? ` · Fax / cell: ${school.faxCellPhone}` : ''}`, 9, false);
                    writeHeaderLine(`Email: ${school.email || 'Not recorded'}`, 9, false);
                    if (emblem) {
                        pdf.addImage(emblem, 'PNG', pageWidth - margin - 34, 12, 34, 32);
                    } else {
                        pdf.setDrawColor(190);
                        pdf.rect(pageWidth - margin - 38, 12, 38, 32);
                        pdf.setFontSize(7);
                        pdf.text('Emblem not supplied', pageWidth - margin - 36, 30);
                    }
                    y += 2;
                    writeHeaderLine(title, 12, true, [23, 50, 77]);
                    writeHeaderLine(`Academic year ${report.year} · Term ${report.term} · Generated ${new Date().toLocaleDateString()}`, 9, false);
                    pdf.setDrawColor(190);
                    pdf.line(margin, y + 1, pageWidth - margin, y + 1);
                    y += 7;
                    pdf.setTextColor(25, 35, 45);
                };
                const sectionTitle = section => {
                    pdf.setFontSize(10);
                    pdf.setFont(undefined, 'bold');
                    pdf.setTextColor(23, 50, 77);
                    pdf.text(section, margin, y);
                    y += 5;
                };
                const addSection = (section, rows) => {
                    if (y + 12 > pageHeight - margin) {
                        pdf.addPage();
                        drawPageHeader();
                    }
                    sectionTitle(section);
                    const displayRows = rows.length ? rows : ['No records have been recorded.'];
                    displayRows.forEach(row => {
                        const lines = pdf.splitTextToSize(String(row), pageWidth - margin * 2);
                        const rowHeight = lines.length * 4.5 + 2;
                        if (y + rowHeight > pageHeight - margin) {
                            pdf.addPage();
                            drawPageHeader();
                            sectionTitle(`${section} (continued)`);
                        }
                        pdf.setFont(undefined, 'normal');
                        pdf.setFontSize(9);
                        pdf.text(lines, margin, y);
                        y += rowHeight;
                    });
                    y += 3;
                };

                drawPageHeader();
                const learners = report.learners || {};
                const staff = report.staff || {};
                const finance = report.finance || {};
                const assessment = report.assessment || {};
                const attendance = report.attendance || {};
                const teacherCount = Number(staff.teaching || 0);
                const activeLearners = Number(learners.active || 0);
                const learnerTeacherRatio = teacherCount > 0
                    ? `${(activeLearners / teacherCount).toFixed(1)} learners per teaching staff member`
                    : 'No active teaching staff recorded';
                const money = value => `E${Number(value || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                addSection('Institution snapshot', [
                    `Active learners: ${activeLearners.toLocaleString()}`,
                    `Learners enrolled this term: ${Number(learners.enrolled_this_term || 0).toLocaleString()}`,
                    `Teaching staff: ${teacherCount.toLocaleString()}`,
                    `Non-teaching staff: ${Number(staff.non_teaching || 0).toLocaleString()}`,
                    `Learner-to-teaching-staff ratio: ${learnerTeacherRatio}`,
                    `Attendance rate: ${attendance.rate === null ? 'No attendance recorded' : `${Number(attendance.rate).toFixed(1)}%`}`,
                    `Average assessment mark: ${assessment.average_mark === null ? 'No marks recorded' : `${Number(assessment.average_mark).toFixed(1)}%`}`,
                    `Disciplinary cases this term: ${Number(report.disciplinary_cases || 0).toLocaleString()}`
                ]);
                addSection('Educator qualifications', (report.staff_qualifications || [])
                    .map(item => `${item.qualification}: ${Number(item.total || 0).toLocaleString()} educator(s)`));
                addSection('Class enrolment submissions', (report.class_reports || [])
                    .map(item => `${item.class_name || 'Class not recorded'} · ${item.subject || 'Subject not recorded'} · ${item.teacher || 'Teacher not recorded'} · ${Number(item.student_count || 0).toLocaleString()} learners`));
                addSection('Facility audit', (report.facilities || [])
                    .map(item => `${item.facility_type || 'Facility'} · ${String(item.condition_status || 'unknown').replace(/_/g, ' ')} · ${Number(item.total || 0).toLocaleString()}`));
                addSection('Financial summary', [
                    `Money in: ${money(finance.income)}`,
                    `Money out: ${money(finance.expenditure)}`,
                    `Net movement: ${money(finance.net)}`,
                    `Recorded transactions: ${Number(finance.transactions || 0).toLocaleString()}`
                ]);

                const totalPages = pdf.internal.getNumberOfPages();
                for (let page = 1; page <= totalPages; page++) {
                    pdf.setPage(page);
                    pdf.setFontSize(8);
                    pdf.setTextColor(100);
                    pdf.text(`Page ${page} of ${totalPages}`, pageWidth - margin, pageHeight - 7, { align: 'right' });
                }
                const schoolSlug = school.name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'school';
                pdf.save(`institution-termly-profile-${schoolSlug}-${report.year}-term-${report.term}.pdf`);
                showToast('Institution termly profile exported.', 'success');
            } catch (error) {
                showToast(error instanceof Error ? error.message : 'The institution profile could not be exported.', 'error');
            }
        }

        async function downloadInstitutionFinancialLedger() {
            if (!window.ExcelJS?.Workbook) {
                showToast('Excel export library could not be loaded. Refresh the page and try again.', 'error');
                return;
            }
            let criteria;
            try {
                criteria = getReportExportCriteria();
            } catch (error) {
                showToast(error instanceof Error ? error.message : 'Choose a school, academic year, and term.', 'error');
                return;
            }

            try {
                const params = new URLSearchParams({
                    type: 'finance',
                    period: 'term',
                    year: String(criteria.year),
                    term: String(criteria.term),
                    school: criteria.schoolCode
                });
                const response = await fetch(appUrl(`api/report.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'The financial ledger could not be loaded.');
                const selectedSchools = criteria.schoolCode === 'ALL'
                    ? DATABASE_SCHOOLS
                    : DATABASE_SCHOOLS.filter(school => school.code === criteria.schoolCode);
                if (!selectedSchools.length) throw new Error('No school profiles are available for this ledger export.');
                const rowsBySchool = new Map(selectedSchools.map(school => [school.code, []]));
                (Array.isArray(result.rows) ? result.rows : []).forEach(row => {
                    const schoolRows = rowsBySchool.get(row.school_code);
                    if (!schoolRows) throw new Error(`School profile not found for ${row.school || row.school_code}.`);
                    schoolRows.push(row);
                });

                const workbook = new window.ExcelJS.Workbook();
                workbook.creator = CURRENT_USER.name || 'AME School Management System';
                workbook.subject = `Term ${criteria.term} financial ledger ${criteria.year}`;
                workbook.title = 'Income, Expenditure & Levy Ledger';
                workbook.created = new Date();
                for (const school of selectedSchools) {
                    const rows = rowsBySchool.get(school.code);
                    const safeBaseName = school.name.replace(/[\[\]:*?\/\\]/g, '').slice(0, 31) || 'School';
                    let sheetName = safeBaseName;
                    let suffix = 2;
                    while (workbook.getWorksheet(sheetName)) {
                        const suffixText = ` ${suffix++}`;
                        sheetName = `${safeBaseName.slice(0, 31 - suffixText.length)}${suffixText}`;
                    }
                    const sheet = workbook.addWorksheet(sheetName);
                    sheet.columns = [
                        { width: 15 }, { width: 17 }, { width: 24 }, { width: 48 },
                        { width: 16 }, { width: 12 }, { width: 24 }, { width: 4 }
                    ];
                    for (let row = 1; row <= 5; row++) sheet.mergeCells(`A${row}:F${row}`);
                    sheet.getCell('A1').value = school.name;
                    sheet.getCell('A2').value = `School code: ${school.code}`;
                    sheet.getCell('A3').value = `Postal address: ${school.postalAddress || 'Not recorded'}`;
                    sheet.getCell('A4').value = `Phone: ${school.phone || 'Not recorded'}${school.faxCellPhone ? ` · Fax / cell: ${school.faxCellPhone}` : ''}`;
                    sheet.getCell('A5').value = `Email: ${school.email || 'Not recorded'}`;
                    sheet.getCell('A7').value = 'Income, Expenditure & Levy Ledger';
                    sheet.getCell('A8').value = `Academic year ${criteria.year} · Term ${criteria.term}`;
                    const income = rows.reduce((total, row) => total + (row.transaction_type === 'income' ? Number(row.amount || 0) : 0), 0);
                    const expenditure = rows.reduce((total, row) => total + (row.transaction_type === 'expenditure' ? Number(row.amount || 0) : 0), 0);
                    sheet.getCell('A9').value = 'Money in';
                    sheet.getCell('B9').value = income;
                    sheet.getCell('C9').value = 'Money out';
                    sheet.getCell('D9').value = expenditure;
                    sheet.getCell('E9').value = 'Net movement';
                    sheet.getCell('F9').value = income - expenditure;
                    sheet.getRow(11).values = ['Date', 'Type', 'Category', 'Description', 'Amount', 'Currency', 'Reference'];
                    sheet.getRow(11).font = { bold: true, color: { argb: 'FFFFFFFF' } };
                    sheet.getRow(11).fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF17324D' } };
                    if (rows.length) {
                        rows.forEach(row => sheet.addRow([
                            row.transaction_date || '',
                            row.transaction_type === 'income' ? 'Money in' : 'Money out',
                            row.category || 'Other',
                            row.description || 'Description not recorded',
                            Number(row.amount || 0),
                            row.currency || '',
                            row.reference_number || ''
                        ]));
                    } else {
                        sheet.addRow(['No financial transactions recorded for this period.']);
                    }
                    sheet.getCell('A1').font = { name: 'Georgia', size: 16, bold: true, color: { argb: 'FF28613B' } };
                    ['A2', 'A3', 'A4', 'A5'].forEach(cell => { sheet.getCell(cell).font = { size: 10, color: { argb: 'FF334155' } }; });
                    sheet.getCell('A7').font = { size: 13, bold: true, color: { argb: 'FF17324D' } };
                    sheet.getRow(9).font = { bold: true };
                    sheet.getRow(9).getCell(2).numFmt = '"E"#,##0.00';
                    sheet.getRow(9).getCell(4).numFmt = '"E"#,##0.00';
                    sheet.getRow(9).getCell(6).numFmt = '"E"#,##0.00';
                    for (let rowNumber = 12; rowNumber <= 11 + rows.length; rowNumber++) {
                        sheet.getRow(rowNumber).getCell(5).numFmt = '"E"#,##0.00';
                    }
                    sheet.autoFilter = { from: 'A11', to: 'G11' };
                    const emblem = await fetchSchoolEmblemDataUrl(school);
                    if (emblem) {
                        const imageId = workbook.addImage({ base64: emblem, extension: 'png' });
                        sheet.addImage(imageId, { tl: { col: 6, row: 0 }, br: { col: 8, row: 5 } });
                    } else {
                        sheet.getCell('G1').value = 'School emblem not supplied';
                    }
                }

                const buffer = await workbook.xlsx.writeBuffer();
                const file = new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
                const url = URL.createObjectURL(file);
                const link = document.createElement('a');
                link.href = url;
                link.download = `financial-ledger-${criteria.schoolCode === 'ALL' ? 'all-schools' : selectedSchools[0].name.toLowerCase().replace(/[^a-z0-9]+/g, '-')}-${criteria.year}-term-${criteria.term}.xlsx`;
                document.body.appendChild(link);
                link.click();
                link.remove();
                window.setTimeout(() => URL.revokeObjectURL(url), 1000);
                showToast('Financial ledger exported.', 'success');
            } catch (error) {
                showToast(error instanceof Error ? error.message : 'The financial ledger could not be exported.', 'error');
            }
        }

        async function downloadReportsFinancePdf() {
            if (!REPORTS_FINANCE_DATA) {
                showToast('Load the finance report before downloading its PDF.', 'error');
                return;
            }
            if (!window.jspdf?.jsPDF) {
                showToast('PDF download library could not be loaded.', 'error');
                return;
            }
            const report = REPORTS_FINANCE_DATA;
            const params = new URLSearchParams({
                type: 'finance',
                period: report.term > 0 ? 'term' : 'year',
                year: String(report.year),
                term: String(report.term),
                school: report.schoolCode
            });
            const statusElement = document.getElementById('reports-finance-status');
            let transactionRows = [];
            try {
                if (statusElement) statusElement.textContent = 'Preparing the complete filtered PDF…';
                const response = await fetch(appUrl(`api/report.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Transactions for the PDF could not be loaded.');
                transactionRows = Array.isArray(result.rows) ? result.rows : [];
            } catch (error) {
                const message = error instanceof Error ? error.message : 'Transactions for the PDF could not be loaded.';
                if (statusElement) statusElement.textContent = message;
                showToast(message, 'error');
                return;
            }
            try {
                const selectedSchools = report.schoolCode === 'ALL'
                    ? DATABASE_SCHOOLS
                    : DATABASE_SCHOOLS.filter(school => school.code === report.schoolCode);
                if (!selectedSchools.length) throw new Error('The school profile for this finance report could not be found.');

                const schoolGroups = new Map(selectedSchools.map(school => [school.code, []]));
                transactionRows.forEach(row => {
                    if (!schoolGroups.has(row.school_code)) {
                        throw new Error(`The school profile for ${row.school || row.school_code} could not be found.`);
                    }
                    schoolGroups.get(row.school_code).push(row);
                });

                const { jsPDF } = window.jspdf;
                const pdf = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a4' });
                const margin = 12;
                const pageWidth = pdf.internal.pageSize.getWidth();
                const pageHeight = pdf.internal.pageSize.getHeight();
                const headers = ['Full date', 'School', 'Type', 'Category', 'Description', 'Amount', 'Reference'];
                const columns = [
                    { x: 12, width: 23 },
                    { x: 37, width: 28 },
                    { x: 67, width: 20 },
                    { x: 89, width: 27 },
                    { x: 118, width: 73 },
                    { x: 193, width: 34 },
                    { x: 229, width: 56 }
                ];
                const termLabel = report.term > 0 ? `Term ${report.term}` : 'Full year';
                const money = (currency, amount) => `${currency || 'SZL'} ${Number(amount || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                const drawHeaders = y => {
                    pdf.setFontSize(8);
                    pdf.setFont(undefined, 'bold');
                    headers.forEach((header, index) => pdf.text(header, columns[index].x, y));
                    y += 5;
                    pdf.setDrawColor(180);
                    pdf.line(margin, y, pageWidth - margin, y);
                    pdf.setFont(undefined, 'normal');
                    return y + 4;
                };
                const drawSchoolHeader = async (school, rows) => {
                    const income = rows.reduce((total, row) => total + (row.transaction_type === 'income' ? Number(row.amount || 0) : 0), 0);
                    const expenditure = rows.reduce((total, row) => total + (row.transaction_type === 'expenditure' ? Number(row.amount || 0) : 0), 0);
                    const logo = await fetchSchoolEmblemDataUrl(school);
                    let y = 13;
                    const textWidth = 226;
                    const writeHeaderLine = (text, size, bold) => {
                        pdf.setFontSize(size);
                        pdf.setFont(undefined, bold ? 'bold' : 'normal');
                        const lines = pdf.splitTextToSize(text, textWidth);
                        pdf.text(lines, margin, y);
                        y += lines.length * (size * 0.38 + 0.5);
                    };
                    writeHeaderLine(school.name, 15, true);
                    writeHeaderLine(`School code: ${school.code}`, 8, false);
                    writeHeaderLine(school.postalAddress || 'Postal address: Not recorded', 9, false);
                    writeHeaderLine(`Phone: ${school.phone || 'Not recorded'}${school.faxCellPhone ? ` · Fax / cell: ${school.faxCellPhone}` : ''}`, 9, false);
                    writeHeaderLine(`Email: ${school.email || 'Not recorded'}`, 9, false);
                    if (logo) {
                        pdf.addImage(logo, 'PNG', pageWidth - margin - 28, 12, 28, 28);
                    } else {
                        pdf.setDrawColor(190);
                        pdf.rect(pageWidth - margin - 36, 12, 36, 28);
                        pdf.setFontSize(8);
                        pdf.text('Emblem not supplied', pageWidth - margin - 34, 33);
                    }
                    y += 2;
                    writeHeaderLine(`School Financial Transactions · ${termLabel} ${report.year} · Generated ${new Date().toLocaleDateString()}`, 10, true);
                    writeHeaderLine(`Money in: E${income.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}    Money out: E${expenditure.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}    Net: E${(income - expenditure).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}    Transactions: ${rows.length.toLocaleString()}`, 9, false);
                    return drawHeaders(y + 2);
                };

                for (const [schoolIndex, school] of selectedSchools.entries()) {
                    if (schoolIndex > 0) pdf.addPage();
                    const rows = schoolGroups.get(school.code);
                    let y = await drawSchoolHeader(school, rows);
                    if (rows.length === 0) {
                        pdf.setFontSize(9);
                        pdf.text('No financial transactions were recorded for this period.', margin, y);
                        continue;
                    }
                    for (const row of rows) {
                        const values = [
                            String(row.transaction_date || 'Date not recorded'),
                            String(row.school || school.name),
                            row.transaction_type === 'income' ? 'Money in' : 'Money out',
                            String(row.category || 'Other'),
                            String(row.description || 'Description not recorded'),
                            money(row.currency, row.amount),
                            String(row.reference_number || '—')
                        ];
                        const wrapped = values.map((value, index) => pdf.splitTextToSize(value, columns[index].width));
                        const rowHeight = Math.max(...wrapped.map(lines => lines.length)) * 4 + 3;
                        if (y + rowHeight > pageHeight - 12) {
                            pdf.addPage();
                            y = await drawSchoolHeader(school, rows);
                        }
                        wrapped.forEach((lines, index) => pdf.text(lines, columns[index].x, y));
                        y += rowHeight;
                        pdf.setDrawColor(225);
                        pdf.line(margin, y - 1, pageWidth - margin, y - 1);
                    }
                }

                const totalPages = pdf.internal.getNumberOfPages();
                for (let page = 1; page <= totalPages; page++) {
                    pdf.setPage(page);
                    pdf.setFontSize(8);
                    pdf.setTextColor(100);
                    pdf.text(`Page ${page} of ${totalPages}`, pageWidth - margin, pageHeight - 6, { align: 'right' });
                }
                const schoolSlug = report.schoolCode === 'ALL'
                    ? 'all-schools'
                    : (selectedSchools[0].name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'school');
                pdf.save(`financial-transactions-${schoolSlug}-${report.year}-term-${report.term || 'all'}.pdf`);
                if (statusElement) statusElement.textContent = `PDF downloaded with ${transactionRows.length.toLocaleString()} transaction${transactionRows.length === 1 ? '' : 's'} across ${selectedSchools.length.toLocaleString()} school${selectedSchools.length === 1 ? '' : 's'} for ${termLabel} ${report.year}.`;
            } catch (error) {
                const message = error instanceof Error ? error.message : 'The finance PDF could not be prepared.';
                if (statusElement) statusElement.textContent = message;
                showToast(message, 'error');
            }
        }

        let SCHOOL_OVERVIEW_DATA = null;

        async function loadSchoolOverview() {
            const resultContainer = document.getElementById('school-overview-result');
            if (!resultContainer) return;
            const year = document.getElementById('overview-year')?.value || String(new Date().getFullYear());
            const term = document.getElementById('overview-term')?.value || '1';
            const params = new URLSearchParams({ type: 'school_overview', year, term });
            if (CURRENT_USER.isAdmin) {
                const school = document.getElementById('overview-school')?.value || '';
                if (!school) {
                    resultContainer.innerHTML = '<p class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-xs text-amber-800">Choose a school before generating its overview.</p>';
                    return;
                }
                params.set('school', school);
            } else {
                params.set('school', CURRENT_USER.schoolCode || '');
            }

            SCHOOL_OVERVIEW_DATA = null;
            resultContainer.innerHTML = '<p class="rounded-lg bg-slate-50 p-4 text-xs text-slate-500">Building the school overview from saved records…</p>';
            try {
                const response = await fetch(appUrl(`api/report.php?${params}`));
                const report = await response.json();
                if (!response.ok || !report.success) throw new Error(report.message || 'The school overview could not be generated.');
                SCHOOL_OVERVIEW_DATA = report;
                renderSchoolOverview(report);
            } catch (error) {
                const message = error instanceof Error ? error.message : 'The school overview could not be generated.';
                resultContainer.innerHTML = `<p class="rounded-lg border border-rose-200 bg-rose-50 p-4 text-xs text-rose-800">${escapeHTML(message)}</p>`;
            }
        }

        function renderSchoolOverview(report) {
            const container = document.getElementById('school-overview-result');
            if (!container) return;
            const number = value => Number(value || 0).toLocaleString();
            const money = value => `E${Number(value || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
            const learners = report.learners || {};
            const staff = report.staff || {};
            const finance = report.finance || {};
            const attendance = report.attendance || {};
            const assessment = report.assessment || {};
            const classReports = Array.isArray(report.class_reports) ? report.class_reports : [];
            const facilities = Array.isArray(report.facilities) ? report.facilities : [];
            const financeCategories = Array.isArray(report.finance_categories) ? report.finance_categories : [];
            const averageMark = assessment.average_mark === null ? 'No marks recorded' : `${Number(assessment.average_mark).toFixed(1)}%`;
            const attendanceRate = attendance.rate === null ? 'No attendance recorded' : `${Number(attendance.rate).toFixed(1)}%`;
            const summaryCards = [
                ['Active learners', number(learners.active)],
                [`Enrolled · Term ${report.term}`, number(learners.enrolled_this_term)],
                ['Dropouts recorded', number(learners.dropouts_this_term)],
                ['Transfers · Term', number(learners.transferred_this_term)],
                ['Teaching staff', number(staff.teaching)],
                ['Other active staff', number((staff.non_teaching || 0) + (staff.other || 0))],
                ['Disciplinary cases · Term', number(report.disciplinary_cases)],
                ['Money in', money(finance.income)],
                ['Money out', money(finance.expenditure)],
                ['Net balance', money(finance.net)]
            ];
            const classRows = classReports.map(row => `<tr>
                <td class="px-3 py-2">${escapeHTML(row.class_name || '—')}</td>
                <td class="px-3 py-2">${escapeHTML(row.subject || '—')}</td>
                <td class="px-3 py-2">${escapeHTML(row.teacher || '—')}</td>
                <td class="px-3 py-2 text-right">${number(row.student_count)}</td>
                <td class="px-3 py-2">${escapeHTML(row.submitted_at || '—')}</td>
            </tr>`).join('');
            const financeRows = financeCategories.map(row => `<tr>
                <td class="px-3 py-2">${row.transaction_type === 'income' ? 'Money in' : 'Money out'}</td>
                <td class="px-3 py-2">${escapeHTML(row.category || 'Other')}</td>
                <td class="px-3 py-2 text-right">${money(row.total)}</td>
                <td class="px-3 py-2 text-right">${number(row.transaction_count)}</td>
            </tr>`).join('');
            const facilityRows = facilities.map(row => `<tr>
                <td class="px-3 py-2">${escapeHTML(row.facility_type || 'Facility')}</td>
                <td class="px-3 py-2">${escapeHTML(String(row.condition_status || 'unknown').replace('_', ' '))}</td>
                <td class="px-3 py-2 text-right">${number(row.total)}</td>
            </tr>`).join('');

            container.innerHTML = `
                <div class="space-y-4">
                    ${schoolReportLetterheadMarkup(report.school)}
                    <div class="flex flex-wrap items-start justify-between gap-2 border-b border-slate-200 pb-3">
                        <p class="text-xs text-slate-500">${escapeHTML(report.school.category || 'School')} · ${escapeHTML(report.school.region || 'Region not recorded')} · ${escapeHTML(report.school.constituency || 'Inkhundla not recorded')}</p>
                        <strong class="text-xs text-slate-700">Academic year ${escapeHTML(report.year)} · Term ${escapeHTML(report.term)}</strong>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        ${summaryCards.map(([label, value]) => `<div class="rounded-lg border border-slate-200 bg-white p-3"><div class="text-[11px] font-semibold text-slate-500">${escapeHTML(label)}</div><div class="mt-1 text-lg font-bold text-ame-navy">${escapeHTML(value)}</div></div>`).join('')}
                    </div>
                    <div class="grid gap-4 lg:grid-cols-2">
                        <section class="overflow-hidden rounded-lg border border-slate-200">
                            <h5 class="border-b border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-ame-navy">Learner movement and academic activity</h5>
                            <dl class="grid grid-cols-2 gap-x-4 gap-y-2 p-3 text-xs">
                                <dt class="text-slate-500">Withdrawn · Term ${report.term}</dt><dd class="text-right font-semibold">${number(learners.withdrawn_this_term)}</dd>
                                <dt class="text-slate-500">Completed · Term ${report.term}</dt><dd class="text-right font-semibold">${number(learners.completed_this_term)}</dd>
                                <dt class="text-slate-500">Currently transferred</dt><dd class="text-right font-semibold">${number(learners.transferred)}</dd>
                                <dt class="text-slate-500">Currently withdrawn</dt><dd class="text-right font-semibold">${number(learners.withdrawn)}</dd>
                                <dt class="text-slate-500">Attendance entries marked present or late</dt><dd class="text-right font-semibold">${escapeHTML(attendanceRate)}</dd>
                                <dt class="text-slate-500">Recorded attendance entries</dt><dd class="text-right font-semibold">${number(attendance.record_count)}</dd>
                                <dt class="text-slate-500">Assessment marks / learners assessed</dt><dd class="text-right font-semibold">${number(assessment.marks_recorded)} / ${number(assessment.learners_assessed)}</dd>
                                <dt class="text-slate-500">Average mark</dt><dd class="text-right font-semibold">${escapeHTML(averageMark)}</dd>
                            </dl>
                        </section>
                        <section class="overflow-hidden rounded-lg border border-slate-200">
                            <h5 class="border-b border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-ame-navy">Recorded levy and school fee collections</h5>
                            <dl class="grid grid-cols-2 gap-x-4 gap-y-2 p-3 text-xs">
                                <dt class="text-slate-500">School levy · ${report.year}</dt><dd class="text-right font-semibold">${money(finance.levy)}</dd>
                                <dt class="text-slate-500">School fees · ${report.year}</dt><dd class="text-right font-semibold">${money(finance.school_fees)}</dd>
                                <dt class="text-slate-500">Financial transactions</dt><dd class="text-right font-semibold">${number(finance.transactions)}</dd>
                                <dt class="text-slate-500">Active teaching staff</dt><dd class="text-right font-semibold">${number(staff.teaching)}</dd>
                                <dt class="text-slate-500">Active non-teaching staff</dt><dd class="text-right font-semibold">${number(staff.non_teaching)}</dd>
                                <dt class="text-slate-500">Active other staff</dt><dd class="text-right font-semibold">${number(staff.other)}</dd>
                            </dl>
                        </section>
                    </div>
                    <section class="overflow-hidden rounded-lg border border-slate-200">
                        <h5 class="border-b border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-ame-navy">Teacher class-enrolment submissions · Term ${report.term} (${number(classReports.length)} reports)</h5>
                        <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-white text-[10px] uppercase text-slate-500"><tr><th class="px-3 py-2">Class</th><th class="px-3 py-2">Subject</th><th class="px-3 py-2">Teacher</th><th class="px-3 py-2 text-right">Reported learners</th><th class="px-3 py-2">Submitted</th></tr></thead><tbody class="divide-y divide-slate-100">${classRows || '<tr><td colspan="5" class="px-3 py-3 text-slate-500">No class-enrolment reports have been submitted for this term.</td></tr>'}</tbody></table></div>
                    </section>
                    <div class="grid gap-4 lg:grid-cols-2">
                        <section class="overflow-hidden rounded-lg border border-slate-200">
                            <h5 class="border-b border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-ame-navy">Money in and money out by category · ${report.year}</h5>
                            <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-white text-[10px] uppercase text-slate-500"><tr><th class="px-3 py-2">Type</th><th class="px-3 py-2">Category</th><th class="px-3 py-2 text-right">Amount</th><th class="px-3 py-2 text-right">Transactions</th></tr></thead><tbody class="divide-y divide-slate-100">${financeRows || '<tr><td colspan="4" class="px-3 py-3 text-slate-500">No financial transactions recorded for this year.</td></tr>'}</tbody></table></div>
                        </section>
                        <section class="overflow-hidden rounded-lg border border-slate-200">
                            <h5 class="border-b border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-ame-navy">Registered facilities and condition</h5>
                            <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-white text-[10px] uppercase text-slate-500"><tr><th class="px-3 py-2">Facility type</th><th class="px-3 py-2">Condition</th><th class="px-3 py-2 text-right">Count</th></tr></thead><tbody class="divide-y divide-slate-100">${facilityRows || '<tr><td colspan="3" class="px-3 py-3 text-slate-500">No facility records have been entered.</td></tr>'}</tbody></table></div>
                        </section>
                    </div>
                    <p class="text-[10px] text-slate-500">This overview reflects information saved in the system. Learner counts and financial totals are based on recorded entries; missing records are not estimated.</p>
                </div>`;
        }

        async function downloadSchoolOverviewPdf() {
            if (!SCHOOL_OVERVIEW_DATA) {
                showToast('Generate the school overview before downloading its PDF.', 'error');
                return;
            }
            if (!window.jspdf?.jsPDF) {
                showToast('PDF download library could not be loaded.', 'error');
                return;
            }

            try {
                const report = SCHOOL_OVERVIEW_DATA;
                const { jsPDF } = window.jspdf;
                const pdf = new jsPDF({ orientation: 'portrait', unit: 'mm', format: 'a4' });
                const margin = 14;
                const pageWidth = pdf.internal.pageSize.getWidth();
                const pageHeight = pdf.internal.pageSize.getHeight();
                const school = {
                    name: report.school.name,
                    code: report.school.code,
                    postalAddress: report.school.postal_address,
                    phone: report.school.phone,
                    email: report.school.email,
                    faxCellPhone: report.school.fax_cell_phone,
                    emblemUrl: report.school.emblem_url
                };
                const emblem = await fetchSchoolEmblemDataUrl(school);
                const number = value => Number(value || 0).toLocaleString();
                const money = value => `E${Number(value || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                let y = 0;

                const drawPageHeader = () => {
                    y = 13;
                    const textWidth = 136;
                    const writeHeaderLine = (text, size, bold, color) => {
                        pdf.setFontSize(size);
                        pdf.setFont(undefined, bold ? 'bold' : 'normal');
                        if (color) pdf.setTextColor(...color);
                        const lines = pdf.splitTextToSize(String(text), textWidth);
                        pdf.text(lines, margin, y);
                        y += lines.length * (size * 0.38 + 0.5);
                    };
                    writeHeaderLine(school.name, 16, true, [40, 97, 59]);
                    writeHeaderLine(`School code: ${school.code}`, 8, false, [90, 100, 110]);
                    writeHeaderLine(`Postal address: ${school.postalAddress || 'Not recorded'}`, 9, false);
                    writeHeaderLine(`Phone: ${school.phone || 'Not recorded'}${school.faxCellPhone ? ` | Fax / cell: ${school.faxCellPhone}` : ''}`, 9, false);
                    writeHeaderLine(`Email: ${school.email || 'Not recorded'}`, 9, false);
                    if (emblem) {
                        pdf.addImage(emblem, 'PNG', pageWidth - margin - 34, 12, 34, 32);
                    } else {
                        pdf.setDrawColor(190);
                        pdf.rect(pageWidth - margin - 38, 12, 38, 32);
                        pdf.setFontSize(7);
                        pdf.text('Emblem not supplied', pageWidth - margin - 36, 30);
                    }
                    y += 2;
                    writeHeaderLine('Comprehensive School Overview', 12, true, [23, 50, 77]);
                    writeHeaderLine(`Academic year ${report.year} | Term ${report.term} | Generated ${new Date().toLocaleDateString()}`, 9, false);
                    pdf.setDrawColor(190);
                    pdf.line(margin, y + 1, pageWidth - margin, y + 1);
                    y += 7;
                    pdf.setTextColor(25, 35, 45);
                };
                const sectionTitle = title => {
                    pdf.setFontSize(10);
                    pdf.setFont(undefined, 'bold');
                    pdf.setTextColor(23, 50, 77);
                    pdf.text(title, margin, y);
                    y += 5;
                };
                const addSection = (title, rows) => {
                    if (y + 12 > pageHeight - margin) {
                        pdf.addPage();
                        drawPageHeader();
                    }
                    sectionTitle(title);
                    const displayRows = rows.length ? rows : ['No records have been recorded.'];
                    displayRows.forEach(row => {
                        const lines = pdf.splitTextToSize(String(row), pageWidth - margin * 2);
                        const rowHeight = lines.length * 4.5 + 2;
                        if (y + rowHeight > pageHeight - margin) {
                            pdf.addPage();
                            drawPageHeader();
                            sectionTitle(`${title} (continued)`);
                        }
                        pdf.setFont(undefined, 'normal');
                        pdf.setFontSize(9);
                        pdf.text(lines, margin, y);
                        y += rowHeight;
                    });
                    y += 3;
                };

                drawPageHeader();
                const learners = report.learners || {};
                const staff = report.staff || {};
                const finance = report.finance || {};
                const attendance = report.attendance || {};
                const assessment = report.assessment || {};
                addSection('Institution snapshot', [
                    `Active learners: ${number(learners.active)}`,
                    `Enrolled this term: ${number(learners.enrolled_this_term)}`,
                    `Teaching staff: ${number(staff.teaching)}`,
                    `Other active staff: ${number((staff.non_teaching || 0) + (staff.other || 0))}`,
                    `Learner attendance rate: ${attendance.rate === null ? 'No attendance recorded' : `${Number(attendance.rate).toFixed(1)}%`}`,
                    `Assessment marks / learners assessed: ${number(assessment.marks_recorded)} / ${number(assessment.learners_assessed)}`,
                    `Average assessment mark: ${assessment.average_mark === null ? 'No marks recorded' : `${Number(assessment.average_mark).toFixed(1)}%`}`,
                    `Disciplinary cases this term: ${number(report.disciplinary_cases)}`
                ]);
                addSection('Learner movement', [
                    `Dropouts this term: ${number(learners.dropouts_this_term)}`,
                    `Transfers this term: ${number(learners.transferred_this_term)}`,
                    `Withdrawals this term: ${number(learners.withdrawn_this_term)}`,
                    `Completions this term: ${number(learners.completed_this_term)}`,
                    `Currently transferred: ${number(learners.transferred)}`,
                    `Currently withdrawn: ${number(learners.withdrawn)}`
                ]);
                addSection('Staff qualifications', (report.staff_qualifications || [])
                    .map(item => `${item.qualification}: ${number(item.total)} educator(s)`));
                addSection('Class enrolment submissions', (report.class_reports || [])
                    .map(item => `${item.class_name || 'Class not recorded'} | ${item.subject || 'Subject not recorded'} | ${item.teacher || 'Teacher not recorded'} | ${number(item.student_count)} learners | ${item.submitted_at || 'Submission date not recorded'}`));
                addSection('Recorded fees and financial summary', [
                    `School levy: ${money(finance.levy)}`,
                    `School fees: ${money(finance.school_fees)}`,
                    `Money in: ${money(finance.income)}`,
                    `Money out: ${money(finance.expenditure)}`,
                    `Net balance: ${money(finance.net)}`,
                    `Recorded transactions: ${number(finance.transactions)}`
                ]);
                addSection('Money in and out by category', (report.finance_categories || [])
                    .map(item => `${item.transaction_type === 'income' ? 'Money in' : 'Money out'} | ${item.category || 'Other'} | ${item.currency || 'E'} ${Number(item.total || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} | ${number(item.transaction_count)} transaction(s)`));
                addSection('Registered facilities and condition', (report.facilities || [])
                    .map(item => `${item.facility_type || 'Facility'} | ${String(item.condition_status || 'unknown').replace(/_/g, ' ')} | ${number(item.total)}`));

                const totalPages = pdf.internal.getNumberOfPages();
                for (let page = 1; page <= totalPages; page++) {
                    pdf.setPage(page);
                    pdf.setFontSize(8);
                    pdf.setTextColor(100);
                    pdf.text(`Page ${page} of ${totalPages}`, pageWidth - margin, pageHeight - 7, { align: 'right' });
                }
                const schoolSlug = school.name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'school';
                pdf.save(`school-overview-${schoolSlug}-${report.year}-term-${report.term}.pdf`);
                showToast('School overview PDF downloaded.', 'success');
            } catch (error) {
                showToast(error instanceof Error ? error.message : 'The school overview PDF could not be generated.', 'error');
            }
        }

        let SCHOOL_TERM_REPORTS = [];
        const SCHOOL_TERM_REPORT_FIELDS = [
            ['achievements', 'Achievements'],
            ['academic_update', 'Academic progress'],
            ['spirituality_community_update', 'Spirituality and community'],
            ['food_security_update', 'Food security and learner wellbeing'],
            ['infrastructure_update', 'Infrastructure and resources'],
            ['staff_developments', 'Staff developments'],
            ['challenges', 'Challenges'],
            ['support_requested', 'Support requested'],
            ['next_term_plans', 'Plans for next term']
        ];

        function schoolTermReportFilterSchoolId() {
            if (!CURRENT_USER.isAdmin) return '';
            const code = document.getElementById('school-term-report-filter-school')?.value || 'ALL';
            if (code === 'ALL') return '';
            return String(SCHOOLS.find(school => school.code === code)?.id || '');
        }

        async function loadSchoolTermReports() {
            const list = document.getElementById('school-term-reports-list');
            if (!list) return;
            list.innerHTML = '<p class="rounded-lg bg-slate-50 p-4 text-xs text-slate-500">Loading termly reports…</p>';
            const params = new URLSearchParams();
            const year = document.getElementById('school-term-report-filter-year')?.value || '';
            const term = document.getElementById('school-term-report-filter-term')?.value || '0';
            const schoolId = schoolTermReportFilterSchoolId();
            if (year) params.set('year', year);
            if (term !== '0') params.set('term', term);
            if (schoolId) params.set('school_id', schoolId);
            try {
                const response = await fetch(appUrl(`api/school-term-reports.php?${params.toString()}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Termly reports could not be loaded.');
                SCHOOL_TERM_REPORTS = result.reports || [];
                renderSchoolTermReports();
            } catch (error) {
                list.innerHTML = `<p class="rounded-lg border border-rose-200 bg-rose-50 p-4 text-xs text-rose-800">${escapeHTML(error.message || 'Termly reports could not be loaded.')}</p>`;
            }
        }

        function renderSchoolTermReports() {
            const list = document.getElementById('school-term-reports-list');
            if (!list) return;
            const formatCount = value => Number(value || 0).toLocaleString();
            if (!SCHOOL_TERM_REPORTS.length) {
                list.innerHTML = '<p class="rounded-lg bg-slate-50 p-4 text-xs text-slate-500">No termly school reports match these filters.</p>';
                return;
            }
            const statusLabels = {
                draft: 'Draft',
                submitted: 'Awaiting AME review',
                changes_requested: 'Changes requested',
                approved: 'Approved'
            };
            const statusClasses = {
                draft: 'bg-slate-100 text-slate-700',
                submitted: 'bg-amber-100 text-amber-900',
                changes_requested: 'bg-rose-100 text-rose-800',
                approved: 'bg-emerald-100 text-emerald-800'
            };
            list.innerHTML = SCHOOL_TERM_REPORTS.map(report => {
                const sections = SCHOOL_TERM_REPORT_FIELDS
                    .filter(([key]) => report[key])
                    .map(([key, label]) => `<div><dt class="font-semibold text-slate-600">${escapeHTML(label)}</dt><dd class="mt-1 whitespace-pre-wrap text-slate-700">${escapeHTML(report[key])}</dd></div>`)
                    .join('');
                const evidence = (report.evidence || []).map(doc => `<li><a class="font-semibold text-ame-green hover:underline" href="${appUrl('api/document-download.php?id=' + encodeURIComponent(doc.id))}">${escapeHTML(doc.title || doc.filename)}</a></li>`).join('');
                const review = report.review_note ? `<div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950"><strong>AME review note:</strong><p class="mt-1 whitespace-pre-wrap">${escapeHTML(report.review_note)}</p></div>` : '';
                const reviewForm = CURRENT_USER.isAdmin && report.status === 'submitted' ? `
                    <form class="mt-3 grid gap-2 sm:grid-cols-[1fr_auto_auto]" onsubmit="reviewSchoolTermReport(event, ${report.id}, 'changes_requested')">
                        <input name="review_note" maxlength="2000" placeholder="Required note when requesting changes" class="rounded-md border border-slate-300 px-3 py-2 text-xs">
                        <button type="submit" class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-900">Request changes</button>
                        <button type="button" onclick="reviewSchoolTermReport(null, ${report.id}, 'approved')" class="rounded-md bg-ame-green px-3 py-2 text-xs font-semibold text-white">Approve</button>
                    </form>` : '';
                const editButton = !CURRENT_USER.isAdmin && ['draft', 'changes_requested'].includes(report.status)
                    ? `<button type="button" onclick="editSchoolTermReport(${report.id})" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Edit report</button>` : '';
                const counts = [
                    report.enrolled_learners === null ? '' : `${formatCount(report.enrolled_learners)} learners`,
                    report.teaching_staff === null ? '' : `${formatCount(report.teaching_staff)} teaching staff`,
                    report.non_teaching_staff === null ? '' : `${formatCount(report.non_teaching_staff)} non-teaching staff`
                ].filter(Boolean).join(' · ');
                return `<article class="rounded-lg border border-slate-200 bg-white p-4">
                    ${schoolReportLetterheadMarkup({
                        name: report.school_name,
                        code: report.school_code,
                        postalAddress: report.school_postal_address,
                        phone: report.school_phone,
                        email: report.school_email,
                        faxCellPhone: report.school_fax_cell_phone,
                        emblemUrl: report.school_emblem_url
                    })}
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div><h5 class="font-bold text-ame-navy">Termly School Report · ${escapeHTML(report.academic_year)} · Term ${escapeHTML(report.term)}</h5>
                            <p class="mt-1 text-[11px] text-slate-500">${counts ? `${escapeHTML(counts)} · ` : ''}${report.submitted_by ? `Submitted by ${escapeHTML(report.submitted_by)}` : 'Not yet submitted'}${report.submitted_at ? ` · ${escapeHTML(report.submitted_at)}` : ''}</p>
                        </div>
                        <span class="rounded-full px-3 py-1 text-[11px] font-semibold ${statusClasses[report.status] || statusClasses.draft}">${escapeHTML(statusLabels[report.status] || report.status)}</span>
                    </div>
                    <details class="mt-3 rounded-md bg-slate-50 p-3">
                        <summary class="cursor-pointer text-xs font-semibold text-slate-700">View report details and evidence</summary>
                        <dl class="mt-3 grid gap-3 text-xs sm:grid-cols-2">${sections || '<p class="text-slate-500">No report sections have been completed.</p>'}</dl>
                        ${evidence ? `<div class="mt-3 text-xs"><strong>Supporting documents</strong><ul class="mt-1 list-inside list-disc">${evidence}</ul></div>` : ''}
                    </details>
                    ${review}
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2"><div class="flex flex-wrap gap-2"><button type="button" onclick="printSchoolTermReport(${report.id})" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Print / Save PDF</button>${editButton}</div><span class="text-[11px] text-slate-500">${report.reviewed_by ? `Reviewed by ${escapeHTML(report.reviewed_by)}${report.reviewed_at ? ` · ${escapeHTML(report.reviewed_at)}` : ''}` : ''}</span></div>
                    ${reviewForm}
                </article>`;
            }).join('');
        }

        function printSchoolTermReport(reportId) {
            const report = SCHOOL_TERM_REPORTS.find(item => Number(item.id) === Number(reportId));
            if (!report) {
                showToast('Refresh the termly school reports before printing.', 'error');
                return;
            }
            const school = {
                name: report.school_name,
                code: report.school_code,
                postalAddress: report.school_postal_address,
                phone: report.school_phone,
                email: report.school_email,
                faxCellPhone: report.school_fax_cell_phone,
                emblemUrl: report.school_emblem_url
            };
            const reportFields = SCHOOL_TERM_REPORT_FIELDS
                .filter(([key]) => report[key])
                .map(([key, label]) => `<section><h2>${escapeHTML(label)}</h2><p class="whitespace-pre-wrap">${escapeHTML(report[key])}</p></section>`)
                .join('');
            const counts = [
                report.enrolled_learners === null ? '' : `${Number(report.enrolled_learners).toLocaleString()} learners`,
                report.teaching_staff === null ? '' : `${Number(report.teaching_staff).toLocaleString()} teaching staff`,
                report.non_teaching_staff === null ? '' : `${Number(report.non_teaching_staff).toLocaleString()} non-teaching staff`
            ].filter(Boolean).join(' · ');
            const content = `${schoolReportLetterheadMarkup(school)}
                <h2>Termly School Report · ${escapeHTML(report.academic_year)} · Term ${escapeHTML(report.term)}</h2>
                <p>${escapeHTML(counts || 'School counts not recorded')} · Status: ${escapeHTML(String(report.status || 'draft').replace(/_/g, ' '))}</p>
                <p>Submitted by: ${escapeHTML(report.submitted_by || 'Not yet submitted')}${report.submitted_at ? ` · ${escapeHTML(report.submitted_at)}` : ''}</p>
                ${reportFields || '<p>No report sections have been completed.</p>'}
                ${report.review_note ? `<section><h2>AME review note</h2><p class="whitespace-pre-wrap">${escapeHTML(report.review_note)}</p></section>` : ''}`;
            writeSchoolReportPrintDocument(`${report.school_name} - ${report.academic_year} Term ${report.term} School Report`, content);
        }

        function editSchoolTermReport(reportId) {
            const report = SCHOOL_TERM_REPORTS.find(item => Number(item.id) === Number(reportId));
            const form = document.getElementById('school-term-report-form');
            if (!report || !form) return;
            form.elements.report_id.value = report.id;
            form.elements.year.value = report.academic_year;
            form.elements.term.value = String(report.term);
            ['enrolled_learners', 'teaching_staff', 'non_teaching_staff', ...SCHOOL_TERM_REPORT_FIELDS.map(([key]) => key)]
                .forEach(key => { form.elements[key].value = report[key] ?? ''; });
            document.getElementById('school-term-report-form-title').textContent = `Edit ${report.academic_year} · Term ${report.term} report`;
            document.getElementById('school-term-report-evidence-panel').classList.remove('hidden');
            document.getElementById('school-term-report-status').textContent = report.status === 'changes_requested'
                ? 'AME has requested changes. Update the report and submit it again for review.'
                : 'Draft report. Save changes or submit when it is ready for AME review.';
            renderSchoolTermReportEvidence(report.evidence || []);
            form.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        function renderSchoolTermReportEvidence(evidence) {
            const list = document.getElementById('school-term-report-evidence-list');
            if (!list) return;
            list.innerHTML = evidence.length
                ? evidence.map(doc => `<li><a class="font-semibold text-ame-green hover:underline" href="${appUrl('api/document-download.php?id=' + encodeURIComponent(doc.id))}">${escapeHTML(doc.title || doc.filename)}</a></li>`).join('')
                : '<li>No supporting documents attached yet.</li>';
        }

        function resetSchoolTermReportForm() {
            const form = document.getElementById('school-term-report-form');
            if (!form) return;
            form.reset();
            form.elements.report_id.value = '';
            form.elements.year.value = String(new Date().getFullYear());
            document.getElementById('school-term-report-form-title').textContent = 'Start a report';
            document.getElementById('school-term-report-evidence-panel').classList.add('hidden');
            document.getElementById('school-term-report-status').textContent = '';
            document.getElementById('school-term-report-evidence-file').value = '';
            renderSchoolTermReportEvidence([]);
        }

        async function saveSchoolTermReport(event, submit) {
            if (event) event.preventDefault();
            const form = document.getElementById('school-term-report-form');
            const status = document.getElementById('school-term-report-status');
            if (!form || form.dataset.saving === 'true') return;
            const payload = new FormData(form);
            payload.set('action', submit ? 'submit' : 'save_draft');
            form.dataset.saving = 'true';
            status.textContent = submit ? 'Submitting report for AME review…' : 'Saving draft…';
            status.className = 'mt-3 text-xs text-slate-600';
            try {
                const response = await fetch(appUrl('api/school-term-reports.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: payload
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'School report could not be saved.');
                if (submit) {
                    resetSchoolTermReportForm();
                } else {
                    form.elements.report_id.value = String(result.report_id);
                    document.getElementById('school-term-report-evidence-panel').classList.remove('hidden');
                    document.getElementById('school-term-report-form-title').textContent = 'Edit saved draft';
                    status.textContent = result.message;
                    status.className = 'mt-3 text-xs text-emerald-700';
                }
                showToast(result.message, 'success');
                await loadSchoolTermReports();
            } catch (error) {
                status.textContent = error.message || 'School report could not be saved.';
                status.className = 'mt-3 text-xs text-rose-700';
            } finally {
                form.dataset.saving = 'false';
            }
        }

        async function reviewSchoolTermReport(event, reportId, status) {
            if (event) event.preventDefault();
            const form = event?.currentTarget;
            const payload = new FormData();
            payload.set('action', 'review');
            payload.set('report_id', String(reportId));
            payload.set('status', status);
            if (form) payload.set('review_note', String(new FormData(form).get('review_note') || ''));
            if (status === 'approved' && !window.confirm('Approve this termly school report?')) return;
            try {
                const response = await fetch(appUrl('api/school-term-reports.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: payload
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'School report review could not be saved.');
                showToast(result.message, 'success');
                await loadSchoolTermReports();
            } catch (error) {
                showToast(error.message || 'School report review could not be saved.', 'error');
            }
        }

        async function attachSchoolTermReportEvidence() {
            const form = document.getElementById('school-term-report-form');
            const reportId = form?.elements.report_id.value;
            const file = document.getElementById('school-term-report-evidence-file')?.files?.[0];
            const status = document.getElementById('school-term-report-evidence-status');
            if (!reportId || !file) {
                status.textContent = 'Save the report draft and choose a supporting document first.';
                status.className = 'mt-2 text-xs text-rose-700';
                return;
            }
            const payload = new FormData();
            payload.set('action', 'upload');
            payload.set('category', 'School Report');
            payload.set('title', file.name.replace(/\.[^.]+$/, '').slice(0, 255) || 'School report evidence');
            payload.set('school_term_report_id', reportId);
            payload.set('document', file, file.name);
            status.textContent = 'Uploading supporting document…';
            status.className = 'mt-2 text-xs text-slate-600';
            try {
                const response = await fetch(appUrl('api/documents.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: payload
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Supporting document could not be uploaded.');
                document.getElementById('school-term-report-evidence-file').value = '';
                status.textContent = result.message;
                status.className = 'mt-2 text-xs text-emerald-700';
                await Promise.all([loadSchoolTermReports(), loadDocumentsRepository()]);
                const report = SCHOOL_TERM_REPORTS.find(item => Number(item.id) === Number(reportId));
                renderSchoolTermReportEvidence(report?.evidence || []);
            } catch (error) {
                status.textContent = error.message || 'Supporting document could not be uploaded.';
                status.className = 'mt-2 text-xs text-rose-700';
            }
        }

        let REPORT_CARD_DATA = [];
        const REPORT_CARD_PRINT_ROLES = ['PRINCIPAL', 'SECRETARY'];
        const canPrintReportCards = REPORT_CARD_PRINT_ROLES.includes(CURRENT_USER.roleCode);

        function resetReportCardClassFilter() {
            const classSelect = document.getElementById('report-card-class');
            if (classSelect) classSelect.value = 'ALL';
        }

        async function loadReportCards() {
            const body = document.getElementById('report-cards-body');
            if (!body) return;
            const columnCount = canPrintReportCards ? 7 : 6;
            body.innerHTML = `<tr><td colspan="${columnCount}" class="px-4 py-4 text-slate-500">Loading report cards…</td></tr>`;
            try {
                const classSelect = document.getElementById('report-card-class');
                const selectedClass = classSelect?.value || 'ALL';
                const params = new URLSearchParams({
                    year: document.getElementById('report-card-year')?.value || '2026',
                    term: document.getElementById('report-card-term')?.value || '1',
                    class_name: selectedClass
                });
                if (CURRENT_USER.isAdmin) {
                    const schoolCode = document.getElementById('report-card-school')?.value;
                    if (schoolCode) params.set('school', schoolCode);
                }
                const response = await fetch(appUrl(`api/report-cards.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Report cards could not be loaded.');
                const availableClasses = Array.isArray(result.classes) ? result.classes : [];
                if (classSelect) {
                    classSelect.innerHTML = '<option value="ALL">All classes</option>' + availableClasses
                        .map(className => `<option value="${escapeHTML(className)}">${escapeHTML(className)}</option>`)
                        .join('');
                    if (selectedClass !== 'ALL' && !availableClasses.includes(selectedClass)) {
                        classSelect.value = 'ALL';
                        return loadReportCards();
                    }
                    classSelect.value = selectedClass;
                }
                REPORT_CARD_DATA = result.report_cards || [];
                body.innerHTML = REPORT_CARD_DATA.length ? REPORT_CARD_DATA.map(card => `
                    <tr class="hover:bg-slate-50">
                        <td class="px-4 py-3"><div class="font-semibold text-slate-800">${escapeHTML(card.student_name)}</div><div class="text-[10px] text-slate-500">${escapeHTML(card.student_number)}</div></td>
                        <td class="px-4 py-3">${escapeHTML(card.class_name)}</td>
                        <td class="px-4 py-3 text-right font-mono font-bold">${card.overall_average === null ? '—' : `${Number(card.overall_average).toFixed(1)}%`}</td>
                        <td class="px-4 py-3 text-right font-mono">${card.class_rank === null ? '—' : `#${Number(card.class_rank)}`}</td>
                        <td class="px-4 py-3"><span class="font-bold text-ame-navy">${escapeHTML(card.grade)}</span><span class="ml-1 text-slate-500">${escapeHTML(card.descriptor)}</span></td>
                        <td class="px-4 py-3"><span class="rounded-full border px-2 py-1 font-semibold text-[11px] ${card.promotion_status === 'promoted' ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : card.promotion_status === 'requires_review' ? 'border-amber-200 bg-amber-50 text-amber-700' : 'border-slate-200 bg-slate-100 text-slate-600'}">${escapeHTML(card.promotion_status.replace('_', ' '))}</span></td>
                        ${canPrintReportCards ? `<td class="px-4 py-3 text-right"><button type="button" onclick="printReportCard(${Number(card.student_id)})" class="rounded-md border border-slate-300 bg-white px-2.5 py-1.5 font-semibold text-slate-700">Print</button></td>` : ''}
                    </tr>`).join('') : `<tr><td colspan="${columnCount}" class="px-4 py-4 text-slate-500">No active learner records found for this filter.</td></tr>`;
            } catch (error) {
                body.innerHTML = `<tr><td colspan="${columnCount}" class="px-4 py-4 text-rose-700">${escapeHTML(error.message)}</td></tr>`;
            }
        }

        async function approveAllReportCards() {
            const data = new FormData();
            data.append('action', 'approve_all');
            data.append('year', document.getElementById('report-card-year')?.value || '2026');
            data.append('term', document.getElementById('report-card-term')?.value || '1');
            data.append('class_name', document.getElementById('report-card-class')?.value || 'ALL');
            if (CURRENT_USER.isAdmin) data.append('school', document.getElementById('report-card-school')?.value || 'ALL');
            try {
                const response = await fetch(appUrl('api/report-cards.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Report cards could not be approved.');
                showToast(result.message, 'success');
                await loadReportCards();
            } catch (error) {
                showToast(error.message, 'error');
            }
        }

        function printPrimaryReportCard(card) {
            const term = Number(card.term);
            const className = String(card.class_name || '').trim();
            const gradeMatch = className.match(/(?:grade\s*)?([0-7])\s*[a-z]?$/i);
            const gradeNumber = gradeMatch ? Number(gradeMatch[1]) : null;
            const isGradeZero = gradeNumber === 0;
            const isFoundationPhase = gradeNumber !== null && gradeNumber >= 1 && gradeNumber <= 4;
            const phaseTitle = isFoundationPhase ? 'FOUNDATION AND MIDDLE PHASE' : 'UPPER PHASE';
            const subjectNames = isFoundationPhase
                ? ['ENGLISH', 'MATHEMATICS', 'SISWATI', 'GENERAL STUDIES', 'HEALTH AND PHYSICAL EDUCATION', 'RELIGIOUS EDUCATION', 'EXPRESSIVE ARTS']
                : ['ENGLISH', 'MATHEMATICS', 'SISWATI', 'SCIENCE', 'SOCIAL STUDIES', 'RELIGIOUS EDUCATION', 'EXPRESSIVE ARTS', 'AGRICULTURE', 'CONSUMER SCIENCE', 'HEALTH AND PHYSICAL EDUCATION'];
            const normalizeSubject = value => String(value || '').toLowerCase().replace(/[^a-z0-9]/g, '');
            const subjectByName = new Map((card.subjects || []).map(subject => [normalizeSubject(subject.subject), subject]));
            const formatMark = value => value === null || value === undefined ? '' : (typeof value === 'number' ? value.toFixed(1) : String(value));
            const assessmentLabel = term === 2 ? 'MOCK EXAM' : 'FINAL EXAM';
            const foundationColumns = [
                { label: 'TESTS', value: subject => subject?.test_average },
                ...(term > 1 ? [{ label: assessmentLabel, value: subject => subject?.exam_average }] : []),
                { label: 'AVERAGE', value: subject => subject?.average },
                { label: 'GRADE', value: subject => subject?.grade || '' }
            ];
            const upperMonthColumns = term === 1
                ? [{ label: 'FEB', key: 'test_1' }, { label: 'MAR', key: 'test_2' }]
                : term === 2
                    ? [{ label: 'MAY', key: 'test_1' }, { label: 'JUNE', key: 'test_2' }]
                    : [{ label: 'SEPTEMBER', key: 'test_1' }, { label: 'OCTOBER', key: 'test_2' }];
            const upperColumns = [
                ...upperMonthColumns.map(column => ({ label: column.label, value: subject => subject?.assessment_marks?.[column.key] })),
                ...(term > 1 ? [{ label: assessmentLabel, value: subject => subject?.exam_average }] : []),
                { label: 'FINAL MARK', value: subject => subject?.average },
                { label: 'GRADE', value: subject => subject?.grade || '' }
            ];
            const markColumns = isFoundationPhase ? foundationColumns : upperColumns;
            const columns = [
                { label: 'SUBJECT', className: 'subject-column' },
                ...markColumns.map(column => ({ label: column.label, value: column.value, className: 'mark-column' })),
                { label: "TEACHER'S REMARKS", className: 'remarks-column' },
                { label: 'SIGN', className: 'sign-column' }
            ];
            const subjectRows = subjectNames.map(name => {
                const subject = subjectByName.get(normalizeSubject(name));
                const cells = columns.slice(1).map(column => {
                    if (!column.value) return `<td class="${column.className}">&nbsp;</td>`;
                    const value = column.value(subject);
                    return `<td class="${column.className}">${value === '' ? '' : escapeHTML(formatMark(value))}</td>`;
                }).join('');
                return `<tr><td class="subject-column">${escapeHTML(name)}</td>${cells}</tr>`;
            }).join('');
            const descriptorCells = [
                ['Excellent (E)', '80–100', 'Learner is outstanding in all areas of competency'],
                ['Very good (VG)', '70–79', 'Learner is highly proficient in most areas of competency'],
                ['Good (G)', '60–69', 'Learner has competencies satisfactorily'],
                ['Sufficient (S)', '40–59', 'Learner may have not achieved all competencies'],
                ['Not sufficient (NS)', '0–39', 'Learner has not been able to reach a minimum level of competency']
            ].map(([label, range, description]) => `<td><strong>${label}</strong><br>${range}<br>${description}</td>`).join('');
            const schoolName = escapeHTML(card.school_name);
            const postalAddress = card.school_postal_address
                ? escapeHTML(card.school_postal_address).replace(/\r?\n/g, '<br>')
                : '';
            const contactDetails = [postalAddress, card.school_phone ? `Tel: ${escapeHTML(card.school_phone)}` : '', card.school_email ? escapeHTML(card.school_email) : '']
                .filter(Boolean)
                .join('<br>');
            const logoAsset = card.school_emblem;
            const schoolLogo = logoAsset ? `${location.origin}${appUrl(logoAsset)}` : '';
            const schoolInitials = String(card.school_name || 'AME').split(/\s+/)
                .filter(part => !['AME', 'PRIMARY', 'SCHOOL', 'HIGH'].includes(part.toUpperCase()))
                .slice(0, 2)
                .map(part => part[0] || '')
                .join('')
                .toUpperCase() || 'AME';
            const emblem = schoolLogo
                ? `<img src="${escapeHTML(schoolLogo)}" alt="${schoolName} emblem">`
                : `<div class="emblem-placeholder">${escapeHTML(schoolInitials)}</div>`;
            const nextTermLabel = term < 3 ? `Term ${term + 1} ${term === 1 ? 'begins' : 'opens'}` : 'Next academic year opens';
            const termTransition = `<div class="term-transition"><span>Term ${term} closes: ................................</span><span>${escapeHTML(nextTermLabel)}: ................................</span></div>`;
            const competencyAreas = [
                {
                    title: 'SOCIAL AND EMOTIONAL DEVELOPMENT',
                    rows: [
                        ['Self-awareness', 'Recognises own name, feelings, strengths and personal needs.'],
                        ['Self-management', 'Begins to manage emotions, follows routines and makes simple choices.'],
                        ['Social awareness', 'Shows care, kindness and respect towards other people.'],
                        ['Relationships and cooperation', 'Plays, shares, takes turns and works cooperatively with others.'],
                        ['Responsible behaviour', 'Follows classroom rules and begins to understand the consequences of actions.']
                    ]
                },
                {
                    title: 'CULTURAL HERITAGE',
                    rows: [
                        ['Personal and family identity', 'Identifies self and talks about family members and the role they play.'],
                        ['Language and communication', 'Uses familiar words, greetings, songs or stories from home and community.'],
                        ['Cultural practices and traditions', 'Recognises and participates appropriately in familiar cultural celebrations, songs, dances or customs.'],
                        ['Community and belonging', 'Identifies familiar places, roles and people in the local community.'],
                        ['Respect for diversity', 'Shows respect for different families, beliefs, languages and cultural practices.']
                    ]
                }
            ];
            const competencyPage = area => `
                <section class="page competency-page">
                    <header class="competency-header">
                        <div><h1>${schoolName}</h1><p>LEARNING AREA: ${escapeHTML(area.title)}</p></div>
                        ${emblem}
                    </header>
                    <div class="competency-details">
                        <span>Learner's Name: <strong>${escapeHTML(card.student_name)}</strong></span>
                        <span>Class: <strong>${escapeHTML(className)}</strong></span>
                        <span>Term: <strong>${term}</strong></span>
                    </div>
                    <table class="competency-table">
                        <thead><tr><th>Strand</th><th>Competency / Learning Outcome</th><th>Achievement<br>Teacher's Comment</th></tr></thead>
                        <tbody>${area.rows.map(([strand, outcome]) => `<tr><td>${escapeHTML(strand)}</td><td>${escapeHTML(outcome)}</td><td class="achievement-rating">1&nbsp;&nbsp;&nbsp;2&nbsp;&nbsp;&nbsp;3&nbsp;&nbsp;&nbsp;4</td></tr>`).join('')}</tbody>
                    </table>
                    <p class="scale-note"><strong>Achievement scale:</strong> 4 – Exceeds expectations; 3 – Meets expectations; 2 – Developing; 1 – Needs support. Teacher to write the rating in the Achievement column.</p>
                    ${area.title === 'CULTURAL HERITAGE' ? `
                        <div class="comment-lines"><strong>General Teacher's Comment:</strong><span></span><span></span></div>
                        <div class="signature-grid">
                            <span>Class Teacher's Signature: ........................................</span><span>Date: ........................</span>
                            <span>Head Teacher's Signature: ........................................</span><span>Date: ........................</span>
                        </div>
                        <div class="school-stamp">School stamp</div>` : ''}
                </section>`;
            const academicPage = `
                <section class="page academic-page">
                    <header class="school-letterhead">
                        ${emblem}
                        <div class="school-copy"><h1>${schoolName}</h1>${contactDetails ? `<p>${contactDetails}</p>` : ''}</div>
                    </header>
                    <h2 class="phase-title">${phaseTitle}</h2>
                    <div class="learner-fields">
                        <p>Grade: <strong>${escapeHTML(className)}</strong></p><p>Year: <strong>${escapeHTML(card.academic_year)}</strong></p>
                        <p class="wide">Name of pupil: <strong>${escapeHTML(card.student_name)}</strong> <span style="float:right">Grade: <strong>${escapeHTML(className)}</strong></span></p>
                        <p>Pin: <strong>${escapeHTML(card.student_number || '')}</strong></p><p>No. of days absent: <strong>${Number(card.days_absent || 0)}</strong> &nbsp; Term: <strong>${term}</strong></p>
                    </div>
                    ${termTransition}
                    <table class="subject-table"><thead><tr>${columns.map(column => `<th class="${column.className}">${column.label}</th>`).join('')}</tr></thead><tbody>${subjectRows}</tbody></table>
                    <div class="descriptor-title">ASSESSMENT GRADE DESCRIPTORS</div>
                    <table class="descriptor-table"><tbody><tr>${descriptorCells}</tr></tbody></table>
                    <div class="comments"><strong>Class teacher General comments:</strong><div class="comment-line"></div><div class="comment-line"></div></div>
                    <div class="headteacher-area"><strong>Headteacher Comments:</strong><div class="comment-line"></div><div class="comment-line"></div><span class="stamp">School stamp</span></div>
                </section>`;
            const reportBody = isGradeZero
                ? `${competencyPage(competencyAreas[0])}${competencyPage(competencyAreas[1])}`
                : academicPage;
            const popup = window.open('', '_blank', 'width=1000,height=800');
            if (!popup) {
                showToast('Allow pop-ups to print report cards.', 'error');
                return;
            }
            popup.document.write(`<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>${schoolName} - Primary Report - ${escapeHTML(card.student_name)}</title><style>
                @page{size:A4 portrait;margin:11mm}
                @page competency{size:A4 landscape;margin:12mm}
                *{box-sizing:border-box}
                html{background:#e2e8f0}
                body{max-width:210mm;margin:0 auto;padding:16px 0;color:#171717;background:#e2e8f0;font-family:"Times New Roman",serif;font-size:10px;line-height:1.25}
                body.competency-report{max-width:297mm}
                .print-toolbar{display:flex;justify-content:flex-end;width:188mm;max-width:100%;margin:0 auto 10px}
                body.competency-report .print-toolbar{width:273mm}
                .print-toolbar button{border:0;border-radius:4px;padding:8px 13px;background:#0b5d3b;color:#fff;font:700 12px Arial,sans-serif;cursor:pointer}
                .page{margin:0 auto 16px;background:#fff;box-shadow:0 2px 10px rgba(15,23,42,.16);break-after:page;page-break-after:always}
                .academic-page{width:210mm;max-width:100%;min-height:270mm;padding:5mm}
                .school-letterhead{display:grid;grid-template-columns:250px 1fr;align-items:center;gap:14px;min-height:160px;padding-bottom:8px}
                .school-letterhead img{width:250px;height:150px;object-fit:contain}
                .competency-header img{width:150px;height:100px;object-fit:contain}
                .emblem-placeholder{display:grid;place-items:center;border:1px solid #777;font-size:22px;font-weight:bold}
                .school-letterhead .emblem-placeholder{width:230px;height:138px}
                .competency-header .emblem-placeholder{width:140px;height:90px}
                .school-copy{text-align:center}
                .school-copy h1,.competency-header h1{margin:0;font-size:17px;text-transform:uppercase}
                .school-copy p{margin:2px 0}
                .phase-title{text-align:center;margin:8px 0 12px;font-style:italic;font-weight:bold;text-decoration:underline}
                .learner-fields{display:grid;grid-template-columns:1fr 1fr;gap:4px 18px;font-size:11px}
                .learner-fields p{margin:1px 0}
                .learner-fields .wide{grid-column:1/-1}
                .dotted{display:inline-block;min-width:145px;border-bottom:1px dotted #222}
                .term-transition{display:flex;justify-content:space-between;margin:9px 0 11px;font-size:10px}
                table{width:100%;border-collapse:collapse;table-layout:fixed}
                th,td{border:1px solid #555;padding:4px 5px;vertical-align:middle}
                .subject-table{font-size:8.5px}
                .subject-table th{text-align:center;font-weight:bold}
                .subject-column{width:22%;text-align:left}
                .mark-column{text-align:center;width:8%}
                .remarks-column{width:21%;min-width:90px}
                .sign-column{width:8%}
                .subject-table td{height:25px}
                .subject-table .subject-column{font-size:9px}
                .descriptor-title{text-align:center;margin:12px 0 0;font-weight:bold}
                .descriptor-table{font-size:7.2px}
                .descriptor-table td{width:20%;height:72px;vertical-align:top}
                .comments{margin-top:13px;font-size:10px}
                .comment-line{height:22px;border-bottom:1px dotted #444}
                .headteacher-area{position:relative;margin-top:12px;min-height:58px}
                .stamp{position:absolute;right:4px;bottom:0}
                .competency-page{width:273mm;max-width:100%;page:competency;break-after:page;page-break-after:always;font-size:12px}
                .competency-page:last-child{break-after:auto;page-break-after:auto}
                .competency-header{display:flex;align-items:center;justify-content:space-between;gap:20px;margin-bottom:20px}
                .competency-header h1{color:#2e6d3d;font-size:20px}
                .competency-header p{margin:8px 0 0;color:#2e6d3d;font-size:14px;font-weight:bold}
                .competency-details{display:flex;justify-content:space-between;margin:10px 0 14px;font-size:12px}
                .competency-table{font-size:11px}
                .competency-table th{background:#538ca5;color:white;text-align:left;-webkit-print-color-adjust:exact;print-color-adjust:exact}
                .competency-table th:nth-child(1){width:19%}
                .competency-table th:nth-child(2){width:62%}
                .competency-table th:nth-child(3){width:19%;text-align:center}
                .competency-table td{height:55px}
                .competency-table .achievement-rating{text-align:center;white-space:nowrap;font-size:14px}
                .scale-note{margin-top:12px;font-size:10px}
                .comment-lines{display:grid;gap:20px;margin-top:20px}
                .comment-lines span{height:22px;border-bottom:1px dotted #333}
                .signature-grid{display:grid;grid-template-columns:2fr 1fr;gap:20px 14px;margin-top:24px}
                .school-stamp{text-align:right;margin-top:20px}
                @media print{
                    html,body{max-width:none;margin:0;padding:0;background:#fff}
                    .print-toolbar{display:none}
                    .page{margin:0;box-shadow:none}
                    .academic-page,.competency-page{width:auto;max-width:none;padding:0}
                    .academic-page{break-after:page;page-break-after:always}
                }
            </style></head><body class="${isGradeZero ? 'competency-report' : 'academic-report'}">
                <div class="print-toolbar"><button type="button" onclick="window.print()">Print report card</button></div>
                ${reportBody}
            </body></html>`);
            popup.document.close();
        }

        function printReportCard(studentId) {
            if (!REPORT_CARD_PRINT_ROLES.includes(CURRENT_USER.roleCode)) {
                showToast('Only principals and secretaries can print student report cards.', 'error');
                return;
            }
            const card = REPORT_CARD_DATA.find(item => Number(item.student_id) === Number(studentId));
            if (!card) return;
            if (String(card.school_category || '').toLowerCase() === 'primary school') {
                printPrimaryReportCard(card);
                return;
            }
            const subjectRows = card.subjects.length ? card.subjects.map(subject => `<tr><td>${escapeHTML(subject.subject)}</td><td>${Number(subject.average).toFixed(1)}%</td><td>${escapeHTML(subject.grade)} — ${escapeHTML(subject.descriptor)}</td></tr>`).join('') : '<tr><td colspan="3">No assessments recorded</td></tr>';
            const verificationUrl = card.verification_code ? `${location.origin}/verify-report.php?code=${encodeURIComponent(card.verification_code)}` : `${location.origin}/verify-report.php?code=PENDING_APPROVAL`;
            const logoAsset = card.school_emblem;
            const schoolLogo = logoAsset ? `${location.origin}${appUrl(logoAsset)}` : '';
            const schoolInitials = card.school_name.split(/\s+/)
                .filter(part => !['AME', 'PRIMARY', 'SCHOOL', 'HIGH'].includes(part.toUpperCase()))
                .slice(0, 2)
                .map(part => part[0] || '')
                .join('')
                .toUpperCase() || 'AME';
            const emblem = schoolLogo
                ? `<img src="${escapeHTML(schoolLogo)}" alt="${escapeHTML(card.school_name)} emblem">`
                : `<div class="emblem-placeholder" role="img" aria-label="${escapeHTML(card.school_name)} emblem not supplied"><strong>${escapeHTML(schoolInitials)}</strong><small>School emblem pending</small></div>`;
            const contactRows = [];
            if (card.school_postal_address) {
                contactRows.push(`<div><strong>Address</strong><span>${escapeHTML(card.school_postal_address).replace(/\r?\n/g, '<br>')}</span></div>`);
            }
            if (card.school_phone) {
                contactRows.push(`<div><strong>Telephone</strong><span>${escapeHTML(card.school_phone)}</span></div>`);
            }
            if (card.school_email) {
                contactRows.push(`<div><strong>Email</strong><a href="mailto:${escapeHTML(card.school_email)}">${escapeHTML(card.school_email)}</a></div>`);
            }
            const contactDetails = contactRows.length ? contactRows.join('') : '<div class="contact-unavailable">School contact details not recorded</div>';
            const popup = window.open('', '_blank', 'width=900,height=700');
            popup.document.write(`<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>${escapeHTML(card.school_name)} - Report Card - ${escapeHTML(card.student_name)}</title><style>
                @page{size:A4;margin:14mm}
                *{box-sizing:border-box}
                body{font-family:Arial,sans-serif;color:#172b3a;margin:24px auto;max-width:900px;font-size:12px;line-height:1.45}
                .print-toolbar{display:flex;justify-content:flex-end;margin-bottom:16px}
                .print-toolbar button{border:0;border-radius:6px;padding:9px 14px;background:#0b5d3b;color:#fff;font-weight:700;cursor:pointer}
                .school-letterhead{display:flex;align-items:center;justify-content:space-between;gap:24px;min-height:145px;padding:4px 0 18px;border-bottom:3px solid #28642e}
                .letterhead-copy{min-width:0;flex:1}
                .school-letterhead h1{margin:0 0 12px;color:#28642e;font-family:Georgia,'Times New Roman',serif;font-size:clamp(23px,3.8vw,38px);line-height:1.08;text-transform:uppercase;letter-spacing:.015em}
                .school-contacts{display:grid;gap:5px;color:#283746;font-size:12px}
                .school-contacts>div{display:flex;gap:8px;align-items:baseline}
                .school-contacts strong{min-width:72px;color:#47624a;font-size:10px;text-transform:uppercase;letter-spacing:.06em}
                .school-contacts a{color:#1769aa}
                .contact-unavailable{color:#64748b;font-style:italic}
                .letterhead-emblem{display:flex;flex:0 0 190px;align-items:center;justify-content:center;min-height:125px}
                .letterhead-emblem img{display:block;width:190px;height:125px;object-fit:contain}
                .emblem-placeholder{display:grid;width:160px;height:110px;place-content:center;gap:5px;border:1px dashed #94a3b8;border-radius:8px;color:#64748b;text-align:center}
                .emblem-placeholder strong{color:#28642e;font:700 30px Georgia,serif}
                .emblem-placeholder small{font-size:9px}
                .report-title{display:flex;align-items:center;justify-content:space-between;gap:16px;margin:22px 0 14px}
                .report-title h2{margin:2px 0;color:#0a2540;font-size:21px}
                .report-title p{margin:0;color:#64748b}
                .eyebrow{color:#0b5d3b;font-size:9px;font-weight:800;letter-spacing:.14em;text-transform:uppercase}
                .approval{padding:6px 10px;border:1px solid #bbf7d0;border-radius:999px;background:#f0fdf4;color:#166534;font-size:10px;font-weight:800;text-transform:uppercase}
                .learner-details{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px;margin:16px 0}
                .detail{padding:10px 12px;border:1px solid #dbe3e8;border-radius:6px}
                .detail small{display:block;margin-bottom:3px;color:#64748b;font-size:9px;font-weight:700;letter-spacing:.08em}
                .detail strong{font-size:12px}
                table{width:100%;border-collapse:collapse;margin-top:18px}
                th,td{padding:9px 10px;border:1px solid #cbd5e1;text-align:left}
                th{background:#f1f5f9;color:#334155;font-size:10px;text-transform:uppercase;letter-spacing:.04em}
                .summary{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:9px;margin-top:16px}
                .summary-item{padding:11px;border:1px solid #dbe3e8;border-radius:6px}
                .summary-item small{display:block;color:#64748b;font-size:9px;font-weight:700;text-transform:uppercase}
                .summary-item strong{display:block;margin-top:4px;color:#0a2540;font-size:17px}
                .promotion{margin-top:12px;padding:10px 12px;border-left:3px solid #28642e;background:#f0fdf4;color:#14532d;font-weight:700}
                .verification{margin-top:17px;color:#64748b;font-size:9px;overflow-wrap:anywhere}
                @media(max-width:600px){body{margin:12px}.school-letterhead{align-items:flex-start;gap:10px}.letterhead-emblem{flex-basis:100px;min-height:90px}.letterhead-emblem img{width:100px;height:90px}.emblem-placeholder{width:96px;height:80px}.school-letterhead h1{font-size:22px}.school-contacts>div{display:block}.school-contacts strong{display:block}.summary{grid-template-columns:1fr}}
                @media print{body{max-width:none;margin:0}.print-toolbar{display:none}.school-letterhead{break-inside:avoid}th{background:#f1f5f9!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}}
            </style></head><body>
                <div class="print-toolbar"><button type="button" onclick="window.print()">Print report card</button></div>
                <header class="school-letterhead">
                    <div class="letterhead-copy"><h1>${escapeHTML(card.school_name)}</h1><div class="school-contacts">${contactDetails}</div></div>
                    <div class="letterhead-emblem">${emblem}</div>
                </header>
                <section class="report-title"><div><div class="eyebrow">Student academic report</div><h2>Term Report Card</h2><p>Academic Year ${escapeHTML(card.academic_year)} · Term ${Number(card.term)}</p></div><span class="approval">${escapeHTML(card.approval_status || 'Pending approval')}</span></section>
                <section class="learner-details" aria-label="Learner details">
                    <div class="detail"><small>LEARNER</small><strong>${escapeHTML(card.student_name)}</strong></div>
                    <div class="detail"><small>STUDENT NUMBER</small><strong>${escapeHTML(card.student_number)}</strong></div>
                    <div class="detail"><small>CLASS</small><strong>${escapeHTML(card.class_name)}</strong></div>
                    <div class="detail"><small>REPORTING PERIOD</small><strong>Term ${Number(card.term)} · ${escapeHTML(card.academic_year)}</strong></div>
                </section>
                <table><thead><tr><th>Subject</th><th>Average</th><th>Grade / descriptor</th></tr></thead><tbody>${subjectRows}</tbody></table>
                <section class="summary" aria-label="Academic summary">
                    <div class="summary-item"><small>Overall average</small><strong>${card.overall_average === null ? 'Pending' : `${Number(card.overall_average).toFixed(1)}%`}</strong></div>
                    <div class="summary-item"><small>Class position</small><strong>${card.class_rank === null ? 'Not ranked' : `#${Number(card.class_rank)}`}</strong></div>
                    <div class="summary-item"><small>Grade / descriptor</small><strong>${escapeHTML(card.grade)} · ${escapeHTML(card.descriptor)}</strong></div>
                </section>
                <div class="promotion">Promotion status: ${escapeHTML(card.promotion_status.replace('_', ' ').toUpperCase())}</div>
                <p class="verification">Report verification: ${escapeHTML(verificationUrl)}</p>
            </body></html>`);
            popup.document.close();
        }

        let pendingClassListImport = [];

        function openClassListImport() {
            document.getElementById('class-list-import-panel')?.classList.remove('hidden');
            document.getElementById('class-list-import-panel')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        function cancelClassListImport() {
            pendingClassListImport = [];
            document.getElementById('class-list-import-panel')?.classList.add('hidden');
            const file = document.getElementById('class-list-file');
            if (file) file.value = '';
            document.getElementById('class-list-import-preview').innerHTML = '';
            document.getElementById('class-list-import-status').textContent = '';
        }

        async function previewClassListFile(event) {
            const file = event.target.files?.[0];
            const status = document.getElementById('class-list-import-status');
            const preview = document.getElementById('class-list-import-preview');
            if (!file) return;
            pendingClassListImport = [];
            status.textContent = `Reading ${file.name}…`;
            preview.innerHTML = '';

            try {
                const extension = file.name.split('.').pop()?.toLowerCase();
                const normalizeHeader = value => String(value).toLowerCase().replace(/[^a-z0-9]/g, '');
                const studentNumberHeaders = [
                    'studentnumber', 'studentno', 'studentid', 'idnumber',
                    'learnernumber', 'learnerno', 'learnerid',
                    'admissionnumber', 'admissionno', 'admission',
                    'admno', 'registrationnumber', 'registrationno', 'regnumber', 'regno',
                    'indexnumber', 'indexno', 'stnumber', 'stno', 'number', 'id'
                ];
                if (extension === 'csv' || extension === 'txt') {
                    const text = await file.text();
                    const lines = text.replace(/^\uFEFF/, '').split(/\r?\n/).filter(line => line.trim());
                    const parsedLines = lines.map(line => line.split(/[,;\t]/).map(value => value.trim().replace(/^"|"$/g, '')));
                    const headers = (parsedLines[0] || []).map(normalizeHeader);
                    const findHeader = names => headers.findIndex(header => names.includes(header));
                    const numberIndex = findHeader(studentNumberHeaders);
                    const nameIndex = findHeader(['studentname', 'learnername', 'name']);
                    const firstIndex = findHeader(['firstname', 'givenname']);
                    const lastIndex = findHeader(['lastname', 'surname', 'familyname']);
                    const classIndex = findHeader(['class', 'classname', 'grade', 'gradeform', 'gradeorform', 'form']);
                    const hasHeader = numberIndex >= 0 || nameIndex >= 0 || firstIndex >= 0 || lastIndex >= 0 || classIndex >= 0;
                    const fallbackClass = document.getElementById('class-list-filter')?.value;
                    pendingClassListImport = parsedLines.slice(hasHeader ? 1 : 0).map(columns => {
                        let studentNumber = '';
                        let firstName = '';
                        let lastName = '';
                        let studentName = '';
                        let className = '';
                        if (hasHeader) {
                            studentNumber = numberIndex >= 0 ? columns[numberIndex] || '' : '';
                            firstName = firstIndex >= 0 ? columns[firstIndex] || '' : '';
                            lastName = lastIndex >= 0 ? columns[lastIndex] || '' : '';
                            studentName = nameIndex >= 0 ? columns[nameIndex] || '' : `${firstName} ${lastName}`.trim();
                            className = classIndex >= 0 ? columns[classIndex] || '' : '';
                        } else {
                            studentNumber = columns[0] || '';
                            if (columns.length >= 4) {
                                firstName = columns[1] || '';
                                lastName = columns[2] || '';
                                studentName = `${firstName} ${lastName}`.trim();
                                className = columns[3] || '';
                            } else {
                                studentName = columns[1] || '';
                                className = columns[2] || '';
                            }
                        }
                        return {
                            student_number: studentNumber,
                            first_name: firstName,
                            last_name: lastName,
                            student_name: studentName,
                            class_name: className || (fallbackClass !== 'ALL' ? fallbackClass : '')
                        };
                    }).filter(row => row.student_name);
                } else if (extension === 'xls' || extension === 'xlsx') {
                    if (!window.XLSX) throw new Error('Excel import library could not be loaded.');
                    const workbook = XLSX.read(await file.arrayBuffer(), { type: 'array' });
                    const sheet = workbook.Sheets[workbook.SheetNames[0]];
                    const rows = XLSX.utils.sheet_to_json(sheet, { defval: '', raw: false });
                    pendingClassListImport = rows.map(row => {
                        const keys = Object.keys(row);
                        const getValue = names => {
                            const key = keys.find(candidate => names.includes(normalizeHeader(candidate)));
                            return key ? String(row[key]).trim() : '';
                        };
                        const first = getValue(['firstname', 'givenname']);
                        const last = getValue(['lastname', 'surname', 'familyname']);
                        return {
                            student_number: getValue(studentNumberHeaders),
                            student_name: getValue(['studentname', 'learnername', 'name']) || `${first} ${last}`.trim(),
                            first_name: first,
                            last_name: last,
                            class_name: getValue(['class', 'classname', 'grade', 'gradeform', 'gradeorform', 'form'])
                        };
                    }).filter(row => row.student_name);
                } else if (extension === 'pdf') {
                    if (!window.pdfjsLib) throw new Error('PDF reader could not be loaded.');
                    pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
                    const pdf = await pdfjsLib.getDocument({ data: await file.arrayBuffer() }).promise;
                    const lines = [];
                    for (let pageNumber = 1; pageNumber <= pdf.numPages; pageNumber++) {
                        const page = await pdf.getPage(pageNumber);
                        const content = await page.getTextContent();
                        lines.push(...content.items.map(item => item.str).join(' ').split(/\n|\r/));
                    }
                    const positionedItems = [];
                    for (const pageNumber of Array.from({ length: pdf.numPages }, (_, index) => index + 1)) {
                        const page = await pdf.getPage(pageNumber);
                        const content = await page.getTextContent();
                        positionedItems.push(...content.items
                            .filter(item => typeof item.str === 'string' && item.str.trim())
                            .map(item => ({ text: item.str.trim(), x: item.transform?.[4] || 0, y: item.transform?.[5] || 0 })));
                    }
                    positionedItems.sort((a, b) => b.y - a.y || a.x - b.x);
                    const rows = [];
                    for (const item of positionedItems) {
                        let row = rows.find(candidate => Math.abs(candidate.y - item.y) <= 5);
                        if (!row) {
                            row = { y: item.y, items: [] };
                            rows.push(row);
                        }
                        row.items.push(item);
                    }
                    const extracted = [];
                    for (const row of rows) {
                        row.items.sort((a, b) => a.x - b.x);
                        const line = row.items.map(item => item.text).join(' ').replace(/\s+/g, ' ').trim();
                        const match = line.match(/^([A-Za-z0-9_-]*\d[A-Za-z0-9_-]*)\s+(.+?)\s+(\S+)$/);
                        if (!match) continue;
                        const studentNumber = match[1].trim();
                        const studentName = match[2].trim();
                        const className = match[3].trim();
                        if (!studentName || /^student|^name|^class/i.test(studentName)) continue;
                        extracted.push({ student_number: studentNumber, student_name: studentName, class_name: className });
                    }
                    pendingClassListImport = extracted;
                } else {
                    throw new Error('Choose CSV, TXT, PDF, XLS, or XLSX.');
                }

                if (!pendingClassListImport.length) throw new Error('No valid student names were found.');
                preview.innerHTML = pendingClassListImport.map(row => `<tr><td class="p-2">${escapeHTML(row.student_number || '—')}</td><td class="p-2 font-semibold">${escapeHTML(row.student_name)}</td><td class="p-2">${escapeHTML(row.class_name || '—')}</td></tr>`).join('');
                const missingNumbers = pendingClassListImport.filter(row => !String(row.student_number || '').trim()).length;
                status.textContent = `${pendingClassListImport.length} student(s) ready to import. Review and confirm.${missingNumbers ? ` ${missingNumbers} row(s) have no detected student number; check the number column before importing.` : ''}`;
            } catch (error) {
                pendingClassListImport = [];
                status.textContent = error.message;
                status.className = 'mt-3 text-xs text-rose-700';
            }
        }

        async function confirmClassListImport() {
            if (!pendingClassListImport.length) {
                showToast('Preview a valid class list before importing.', 'error');
                return;
            }
            const status = document.getElementById('class-list-import-status');
            const year = document.getElementById('class-list-year')?.value || '2026';
            const term = document.getElementById('class-list-term')?.value || '1';
            const classInput = document.querySelector('#class-report-form [name="class_name"]');
            const selectedClass = document.getElementById('class-list-filter')?.value;
            const importedClasses = pendingClassListImport
                .map(row => String(row.class_name || '').trim())
                .filter(Boolean);
            const uniqueImportedClasses = new Set(importedClasses.map(className => className.toLocaleLowerCase()));
            if (uniqueImportedClasses.size > 1) {
                status.textContent = 'Import one class at a time. Split this file so all students have the same class.';
                status.className = 'mt-3 text-xs text-rose-700';
                return;
            }
            const className = importedClasses[0] || (selectedClass && selectedClass !== 'ALL' ? selectedClass : classInput?.value.trim() || '');
            if (!className) {
                status.textContent = 'Enter or select a class name before confirming.';
                status.className = 'mt-3 text-xs text-rose-700';
                return;
            }
            const data = new FormData();
            data.append('year', year);
            data.append('term', term);
            data.append('class_name', className);
            data.append('roster_json', JSON.stringify(pendingClassListImport));
            if (typeof ACTIVE_TEACHER_SUBJECT === 'string' && ACTIVE_TEACHER_SUBJECT) data.append('active_subject', ACTIVE_TEACHER_SUBJECT);
            status.textContent = 'Importing class list…';
            try {
                const response = await fetch(appUrl('api/class-roster-import.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Class list could not be imported.');
                status.textContent = result.message;
                showToast(result.message, 'success');
                pendingClassListImport = [];
                await loadTeacherClassList();
            } catch (error) {
                status.textContent = error.message;
                status.className = 'mt-3 text-xs text-rose-700';
            }
        }

        async function loadAttendanceClasses() {
            const classSelect = document.getElementById('attendance-class-filter');
            const body = document.getElementById('class-attendance-body');
            if (!classSelect || !body) return;
            const requestId = ++attendanceClassRequestId;
            const year = document.getElementById('attendance-year')?.value || new Date().getFullYear();
            const term = document.getElementById('attendance-term')?.value || '1';
            const subject = document.getElementById('attendance-subject')?.value || ACTIVE_TEACHER_SUBJECT;
            body.innerHTML = '<tr><td colspan="3" class="px-3 py-3 text-slate-500">Loading classes…</td></tr>';
            try {
                const params = new URLSearchParams({ year, term });
                if (subject) params.set('subject', subject);
                const response = await fetch(appUrl(`api/class-reports.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Attendance classes could not be loaded.');
                if (requestId !== attendanceClassRequestId) return;
                const roster = Array.isArray(result.roster) ? result.roster.filter(row => Number(row.term) === Number(term)) : [];
                const classes = [...new Set(roster.map(row => row.class_name).filter(Boolean))].sort();
                const selectedClass = classSelect.value;
                classSelect.innerHTML = '<option value="">Select class</option>' + classes.map(name => `<option value="${escapeHTML(name)}">${escapeHTML(name)}</option>`).join('');
                if (classes.includes(selectedClass)) classSelect.value = selectedClass;
                if (classSelect.value) {
                    await loadClassAttendance();
                } else {
                    body.innerHTML = classes.length
                        ? '<tr><td colspan="3" class="px-3 py-3 text-slate-500">Select a class and attendance date.</td></tr>'
                        : '<tr><td colspan="3" class="px-3 py-3 text-slate-500">No classes were found for this subject, year, and term.</td></tr>';
                }
            } catch (error) {
                if (requestId !== attendanceClassRequestId) return;
                classSelect.innerHTML = '<option value="">Select class</option>';
                body.innerHTML = `<tr><td colspan="3" class="px-3 py-3 text-rose-700">${escapeHTML(error.message)}</td></tr>`;
            }
        }

        async function loadClassAttendance() {
            const body = document.getElementById('class-attendance-body');
            if (!body) return;
            const requestId = ++classAttendanceRequestId;
            const className = document.getElementById('attendance-class-filter')?.value;
            if (!className || className === 'ALL') {
                body.innerHTML = '<tr><td colspan="3" class="px-3 py-3 text-slate-500">Select one class before recording attendance.</td></tr>';
                return;
            }
            const year = document.getElementById('attendance-year')?.value || '2026';
            const term = document.getElementById('attendance-term')?.value || '1';
            const date = document.getElementById('class-attendance-date')?.value || '';
            const params = new URLSearchParams({ year, term, class_name: className, date });
            if (typeof ACTIVE_TEACHER_SUBJECT === 'string' && ACTIVE_TEACHER_SUBJECT) params.set('subject', ACTIVE_TEACHER_SUBJECT);
            const context = attendanceContext();
            try {
                const response = await fetch(appUrl(`api/attendance.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Attendance could not be loaded.');
                if (requestId !== classAttendanceRequestId) return;
                body.innerHTML = renderAttendanceRoster(result);
                await cacheAttendanceRoster(context, result);
            } catch (error) {
                if (requestId !== classAttendanceRequestId) return;
                if (offlineAttendanceEnabled()) {
                    try {
                        const cached = await getOfflineAttendanceRecords('roster');
                        const localRoster = cached.find(item => item.record.context_key === attendanceContextKey(context));
                        if (localRoster) {
                            body.innerHTML = renderAttendanceRoster(localRoster.payload);
                            document.getElementById('class-attendance-status').textContent = 'Using the encrypted roster saved on this managed device. Changes will sync when online.';
                            return;
                        }
                    } catch (storageError) {
                        body.innerHTML = `<tr><td colspan="3" class="px-3 py-3 text-rose-700">${escapeHTML(storageError.message || 'Saved attendance data could not be opened.')}</td></tr>`;
                        return;
                    }
                }
                body.innerHTML = `<tr><td colspan="3" class="px-3 py-3 text-rose-700">${escapeHTML(error.message)}</td></tr>`;
            }
        }

        async function saveClassAttendance() {
            const className = document.getElementById('attendance-class-filter')?.value;
            if (!className || className === 'ALL') {
                showToast('Select one class before saving attendance.', 'error');
                return;
            }
            const rows = [...document.querySelectorAll('[data-attendance-id]:not(:disabled)')].map(select => ({
                student_id: Number(select.dataset.attendanceId),
                status: select.value,
                note: document.querySelector(`[data-attendance-note="${CSS.escape(select.dataset.attendanceId)}"]`)?.value || '',
                base_updated_at: select.dataset.attendanceVersion || null,
                base_status: select.dataset.baseStatus || null,
                base_note: select.dataset.baseNote || ''
            }));
            if (!rows.length) {
                showToast('No linked learners are available to record. Update the class list before saving attendance.', 'error');
                return;
            }
            const payload = { ...attendanceContext(), class_name: className, rows };
            const requestId = createOfflineRequestId();
            const status = document.getElementById('class-attendance-status');
            status.textContent = 'Saving attendance…';
            try {
                const result = await sendAttendancePayload(payload, requestId);
                status.textContent = result.message;
                showToast(result.message, 'success');
                await loadClassAttendance();
            } catch (error) {
                if (offlineAttendanceEnabled() && await offlineAttendanceDeviceApproved() && (!navigator.onLine || error instanceof TypeError)) {
                    try {
                        await queueAttendancePayload(payload, requestId);
                        status.textContent = 'Saved securely on this device. It will sync when the connection returns and expire after seven days.';
                        showToast('Attendance saved on this managed device for later sync.', 'success');
                        await updateOfflineAttendanceStatus();
                        return;
                    } catch (storageError) {
                        status.textContent = storageError.message || 'Attendance could not be saved locally.';
                        showToast(status.textContent, 'error');
                        return;
                    }
                }
                status.textContent = error.message;
                showToast(error.message, 'error');
            }
        }

        async function saveLearnerSupportNote() {
            const className = document.getElementById('class-list-filter')?.value;
            const studentId = document.getElementById('support-student')?.value;
            const note = document.getElementById('support-note-text')?.value.trim();
            if (!className || className === 'ALL' || !studentId || !note) {
                showToast('Select one class and a linked learner, then describe the concern.', 'error');
                return;
            }
            const data = new FormData();
            data.append('action', 'save_support_note');
            data.append('year', document.getElementById('class-list-year')?.value || '2026');
            data.append('term', document.getElementById('class-list-term')?.value || '1');
            data.append('class_name', className);
            data.append('student_id', studentId);
            data.append('subject', typeof ACTIVE_TEACHER_SUBJECT === 'string' ? ACTIVE_TEACHER_SUBJECT : '');
            data.append('note_type', document.getElementById('support-note-type')?.value || 'academic');
            data.append('intervention_type', document.getElementById('support-intervention-type')?.value || 'other');
            data.append('action_taken', document.getElementById('support-action-taken')?.value.trim() || '');
            data.append('assigned_to_staff_member_id', document.getElementById('support-assignee')?.value || '');
            data.append('note', note);
            data.append('follow_up_date', document.getElementById('support-follow-up')?.value || '');
            const status = document.getElementById('support-note-status');
            status.textContent = 'Saving note…';
            try {
                const response = await fetch(appUrl('api/attendance.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Support note could not be saved.');
                document.getElementById('support-note-text').value = '';
                document.getElementById('support-action-taken').value = '';
                status.textContent = result.message;
                showToast(result.message, 'success');
                await loadEarlyWarnings();
            } catch (error) {
                status.textContent = error.message;
                showToast(error.message, 'error');
            }
        }

        async function loadTeacherClassList() {
            const body = document.getElementById('class-list-body');
            if (!body) return;
            body.innerHTML = '<tr><td colspan="5" class="px-4 py-4 text-slate-500">Loading class list…</td></tr>';
            try {
                const year = document.getElementById('class-list-year')?.value || new Date().getFullYear();
                const term = document.getElementById('class-list-term')?.value || '1';
                const subjectParam = typeof ACTIVE_TEACHER_SUBJECT === 'string' && ACTIVE_TEACHER_SUBJECT ? `&subject=${encodeURIComponent(ACTIVE_TEACHER_SUBJECT)}` : '';
                const response = await fetch(appUrl(`api/class-reports.php?year=${encodeURIComponent(year)}&term=${encodeURIComponent(term)}${subjectParam}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Class list could not be loaded.');

                const roster = Array.isArray(result.roster) ? result.roster.filter(row => Number(row.term) === Number(term)) : [];
                const marks = Array.isArray(result.student_marks) ? result.student_marks.filter(row => Number(row.term) === Number(term)) : [];
                const syncNotice = document.getElementById('class-list-sync-notice');
                const unlinkedCount = roster.filter(row => !Number(row.student_id)).length;
                if (syncNotice) {
                    syncNotice.textContent = unlinkedCount
                        ? `${unlinkedCount} class-list record(s) are not linked to a learner ID. They cannot be selected for support cases until the class list is re-imported with student numbers or the learner record is corrected.`
                        : '';
                    syncNotice.classList.toggle('hidden', unlinkedCount === 0);
                }
                const classFilter = document.getElementById('class-list-filter');
                const classes = [...new Set(roster.map(row => row.class_name).filter(Boolean))].sort();
                if (classFilter) {
                    const selected = PENDING_TEACHER_CLASS_FILTER || classFilter.value || 'ALL';
                    classFilter.innerHTML = '<option value="ALL">All classes</option>' + classes.map(name => `<option value="${escapeHTML(name)}">${escapeHTML(name)}</option>`).join('');
                    if (selected !== 'ALL' && classes.includes(selected)) classFilter.value = selected;
                    PENDING_TEACHER_CLASS_FILTER = '';
                }

                const filterValue = classFilter?.value || 'ALL';
                const visibleRoster = roster.filter(row => filterValue === 'ALL' || row.class_name === filterValue);
                const uniqueRoster = [];
                const seen = new Set();
                for (const student of visibleRoster) {
                    const studentKey = student.student_id ? `id:${student.student_id}` : (student.student_number ? `number:${student.student_number}` : `legacy:${student.student_name.toLocaleLowerCase()}`);
                    const key = `${student.class_name}|${studentKey}`;
                    if (!seen.has(key)) {
                        seen.add(key);
                        uniqueRoster.push(student);
                    }
                }

                document.getElementById('class-list-count').textContent = String(uniqueRoster.length);
                document.getElementById('class-list-marks-count').textContent = String(marks.filter(mark => filterValue === 'ALL' || mark.class_name === filterValue).length);

                const supportSelect = document.getElementById('support-student');
                if (supportSelect) {
                    const selectedSupport = supportSelect.value;
                    const linkedStudents = uniqueRoster.filter(student => Number(student.student_id) > 0);
                    supportSelect.innerHTML = '<option value="">Select linked learner</option>' + linkedStudents.map(student => `<option value="${Number(student.student_id)}">${escapeHTML(student.student_name)}${student.student_number ? ` · ${escapeHTML(student.student_number)}` : ''}</option>`).join('');
                    if (selectedSupport && linkedStudents.some(student => String(student.student_id) === selectedSupport)) supportSelect.value = selectedSupport;
                }
                body.innerHTML = uniqueRoster.length ? uniqueRoster.map((student, index) => {
                    const studentMarks = marks.filter(mark => student.student_id
                        ? Number(mark.student_id) === Number(student.student_id) && mark.class_name === student.class_name && mark.subject === student.subject
                        : mark.class_name === student.class_name && mark.student_name === student.student_name && mark.subject === student.subject);
                    const latest = studentMarks.sort((a, b) => (b.assessment_number - a.assessment_number))[0];
                    const latestText = latest ? `${latest.assessment_type?.toUpperCase() || 'TEST'} ${latest.assessment_number}: ${latest.mark}%` : 'Not entered';
                    const historyRowId = `class-list-student-history-row-${index}`;
                    const historyPanelId = `class-list-student-history-panel-${index}`;
                    return `<tr class="hover:bg-slate-50">
                        <td class="px-4 py-3">
                            <button type="button" aria-expanded="false" aria-controls="${historyRowId}" data-class-name="${escapeHTML(student.class_name)}" data-student-name="${escapeHTML(student.student_name)}" data-student-id="${Number(student.student_id || 0)}" onclick="toggleClassListStudentHistory(this, ${index})" class="text-left font-semibold text-ame-navy underline decoration-dotted underline-offset-2 hover:text-ame-green focus:outline-none focus:ring-2 focus:ring-emerald-500">
                                ${escapeHTML(student.student_name)}
                                ${student.student_number ? `<span class="ml-1 text-[10px] font-normal text-slate-500">${escapeHTML(student.student_number)}</span>` : ''}
                                <span data-class-list-history-label class="ml-1 text-[10px] font-normal text-emerald-700">Expand history</span>
                            </button>
                        </td>
                        <td class="px-4 py-3">${escapeHTML(student.class_name)}</td>
                        <td class="px-4 py-3">${escapeHTML(student.subject || '—')}</td>
                        <td class="px-4 py-3">${escapeHTML(latestText)}</td>
                        <td class="px-4 py-3 text-right"><button type="button" data-enter-mark-index="${index}" class="rounded-md border border-emerald-300 bg-emerald-50 px-2.5 py-1.5 font-semibold text-emerald-800">Enter mark</button></td>
                    </tr>
                    <tr id="${historyRowId}" class="hidden bg-slate-50">
                        <td colspan="5" class="px-4 py-3"><div id="${historyPanelId}" role="region" aria-label="Assessment history for ${escapeHTML(student.student_name)}" class="rounded-lg"></div></td>
                    </tr>`;
                }).join('') : '<tr><td colspan="5" class="px-4 py-4 text-slate-500">No students saved for this term and year.</td></tr>';
                body.querySelectorAll('[data-enter-mark-index]').forEach(button => {
                    const student = uniqueRoster[Number(button.dataset.enterMarkIndex)];
                    if (!student) return;
                    button.addEventListener('click', () => openStudentAssessment(
                        student.class_name,
                        student.student_name,
                        student.student_number || ''
                    ));
                });
            } catch (error) {
                body.innerHTML = `<tr><td colspan="5" class="px-4 py-4 text-rose-700">${escapeHTML(error.message)}</td></tr>`;
            }
        }

        async function toggleClassListStudentHistory(button, studentIndex) {
            const details = document.getElementById(`class-list-student-history-row-${studentIndex}`);
            const panel = document.getElementById(`class-list-student-history-panel-${studentIndex}`);
            if (!details || !panel) return;
            const expanded = button.getAttribute('aria-expanded') === 'true';
            button.setAttribute('aria-expanded', String(!expanded));
            const toggleLabel = button.querySelector('[data-class-list-history-label]');
            if (toggleLabel) toggleLabel.textContent = expanded ? 'Expand history' : 'Hide history';
            details.classList.toggle('hidden', expanded);
            if (expanded || panel.dataset.loaded === 'true' || panel.dataset.loading === 'true') return;

            panel.dataset.loading = 'true';
            panel.innerHTML = '<div class="rounded-lg border border-slate-200 bg-white px-4 py-3 text-xs text-slate-600">Loading student history…</div>';
            try {
                const params = new URLSearchParams({
                    year: document.getElementById('class-list-year')?.value || String(new Date().getFullYear()),
                    class_name: button.dataset.className || '',
                    student_name: button.dataset.studentName || '',
                });
                if (Number(button.dataset.studentId) > 0) params.set('student_id', button.dataset.studentId);
                const response = await fetch(appUrl(`api/student-history.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Student history could not be loaded.');
                renderStudentHistory(panel, result);
                panel.dataset.loaded = 'true';
            } catch (error) {
                panel.innerHTML = `<div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-700">Student history could not be loaded: ${escapeHTML(error.message)}</div>`;
            } finally {
                panel.dataset.loading = 'false';
            }
        }

        function openStudentAssessment(className, studentName, studentNumber = '') {
            switchTab('my-class');
            const classInput = document.querySelector('#class-report-form [name="class_name"]');
            if (classInput) {
                classInput.value = className;
                classInput.dispatchEvent(new Event('change', { bubbles: true }));
            }
            setTimeout(() => addStudentMarkRow(studentName, studentNumber), 50);
        }

        async function loadPrincipalCommandCenter() {
            try {
                const year = document.getElementById('report-card-year')?.value || '2026';
                const term = document.getElementById('report-card-term')?.value || '1';
                const params = new URLSearchParams({ year, term });
                if (CURRENT_USER.isAdmin) {
                    const schoolSelect = document.getElementById('hierarchy-class-school');
                    if (schoolSelect?.value && schoolSelect.value !== 'ALL') {
                        const school = DATABASE_SCHOOLS.find(item => String(item.id) === schoolSelect.value);
                        if (school) params.set('school_id', String(school.id));
                    }
                }
                const response = await fetch(appUrl(`api/class-reports.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Command-center data could not be loaded.');
                const reports = Array.isArray(result.reports) ? result.reports : [];
                const roster = Array.isArray(result.roster) ? result.roster.filter(row => Number(row.term) === Number(term)) : [];
                const marks = Array.isArray(result.student_marks) ? result.student_marks.filter(row => Number(row.term) === Number(term)) : [];
                const reportKeys = new Set(reports.map(row => `${row.term}|${row.class_name}|${row.subject || row.teacher_subject || ''}`));
                const rosterKeys = new Set(roster.map(row => `${row.term}|${row.class_name}|${row.subject || ''}`));
                let missing = 0;
                rosterKeys.forEach(key => { if (!marks.some(mark => `${mark.term}|${mark.class_name}|${mark.subject || ''}` === key)) missing++; });
                document.getElementById('principal-class-submissions').textContent = String(reports.length);
                document.getElementById('principal-roster-count').textContent = String(roster.length);
                document.getElementById('principal-marks-count').textContent = String(marks.length);
                document.getElementById('principal-missing-marks').textContent = String(missing);
            } catch (error) {
                document.getElementById('principal-missing-marks').textContent = 'Unavailable';
                showToast(error.message, 'error');
            }
        }

        async function loadEarlyWarnings() {
            const body = document.getElementById('early-warning-body');
            const summaryContainer = document.getElementById('early-warning-summary');
            if (!summaryContainer) return;
            try {
                const year = document.getElementById('early-warning-year')?.value || new Date().getFullYear();
                const term = document.getElementById('early-warning-term')?.value || '1';
                const params = new URLSearchParams({ year, term });
                if (CURRENT_USER.isAdmin && currentSchoolFilter !== 'ALL') {
                    const school = SCHOOLS.find(item => item.id === currentSchoolFilter);
                    const databaseSchool = school && DATABASE_SCHOOLS.find(item => item.code === school.code);
                    if (!databaseSchool) throw new Error('The selected school could not be matched to its school record.');
                    params.set('school_id', String(databaseSchool.id));
                }
                if (currentRole !== 'teacher' && typeof ACTIVE_TEACHER_SUBJECT === 'string' && ACTIVE_TEACHER_SUBJECT) params.set('subject', ACTIVE_TEACHER_SUBJECT);
                const response = await fetch(appUrl(`api/early-warnings.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Early-warning data could not be loaded.');
                const summary = result.summary || { action_needed: 0, at_risk: 0, watch: 0, stable: 0, data_incomplete: 0 };
                const staffOptions = Array.isArray(result.staff_options) ? result.staff_options : [];
                const followUpReminders = Array.isArray(result.follow_up_reminders) ? result.follow_up_reminders : [];
                const followUpContainer = document.getElementById('early-warning-followups');
                const compactOverview = ['SYSTEM_ADMIN', 'PRINCIPAL'].includes(CURRENT_USER.roleCode);
                if (followUpContainer) {
                    if (compactOverview) {
                        const overdueCount = Number(summary.follow_up_overdue || 0);
                        const dueSoonCount = Number(summary.follow_up_due_soon || 0);
                        followUpContainer.innerHTML = overdueCount || dueSoonCount
                            ? `<p class="text-xs text-slate-600">${overdueCount} overdue · ${dueSoonCount} due in 7 days. Open Action Reminders for follow-up tasks.</p>`
                            : '<p class="text-xs text-slate-500">No follow-ups due in the next 7 days.</p>';
                    } else {
                        followUpContainer.innerHTML = followUpReminders.length ? followUpReminders.map(reminder => {
                            const caseId = Number(reminder.id);
                            const overdue = reminder.follow_up_status === 'overdue';
                            return `<details class="rounded-md border ${overdue ? 'border-rose-200 bg-rose-50/60' : 'border-amber-200 bg-amber-50/60'} p-3">
                                <summary class="flex cursor-pointer flex-wrap items-center justify-between gap-2 text-xs">
                                    <span class="font-semibold text-slate-800">${escapeHTML(reminder.student_name)}${reminder.student_number ? ` · ${escapeHTML(reminder.student_number)}` : ''} — ${escapeHTML(reminder.class_name)}${reminder.subject ? ` · ${escapeHTML(reminder.subject)}` : ''}</span>
                                    <span class="font-bold ${overdue ? 'text-rose-700' : 'text-amber-700'}">${overdue ? 'Overdue' : 'Due soon'} · ${escapeHTML(reminder.follow_up_date)}</span>
                                </summary>
                                <div class="mt-2 text-[11px] text-slate-600">${CURRENT_USER.isAdmin ? `${escapeHTML(reminder.school_name)} · ` : ''}${escapeHTML(reminder.intervention_type.replace('_', ' '))} · Owner: ${escapeHTML(reminder.owner_name.trim() || 'Unassigned')} · Case ${caseId}</div>
                                <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                    <label class="text-[11px] font-semibold text-slate-600">Case status<select id="follow-up-status-${caseId}" class="mt-1 w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs">${['open', 'in_progress', 'resolved'].map(status => `<option value="${status}" ${reminder.status === status ? 'selected' : ''}>${status.replace('_', ' ')}</option>`).join('')}</select></label>
                                    <label class="text-[11px] font-semibold text-slate-600">Outcome<select id="follow-up-outcome-${caseId}" class="mt-1 w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs">${[['pending', 'Pending follow-up'], ['improved', 'Improved'], ['no_change', 'No change'], ['declined', 'Support declined'], ['referred', 'Referred']].map(([value, label]) => `<option value="${value}" ${reminder.outcome === value ? 'selected' : ''}>${label}</option>`).join('')}</select></label>
                                    <label class="text-[11px] font-semibold text-slate-600 sm:col-span-2">Review note<textarea id="follow-up-review-note-${caseId}" maxlength="1000" rows="2" placeholder="Record relevant changes since the case opened; avoid confidential details." class="mt-1 w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs"></textarea></label>
                                    <button type="button" onclick="recordLearnerSupportReview(${caseId}, 'follow-up')" class="rounded border border-emerald-300 bg-emerald-50 px-2 py-1.5 text-xs font-semibold text-emerald-800 sm:col-span-2">Record review</button>
                                </div>
                            </details>`;
                        }).join('') + (Number(summary.follow_up_overdue || 0) + Number(summary.follow_up_due_soon || 0) > followUpReminders.length ? '<p class="text-[11px] text-slate-500">Showing the first 100 follow-ups; counts above include all matching cases.</p>' : '')
                            : '<p class="text-xs text-slate-500">No overdue cases or follow-ups due in the next 7 days.</p>';
                    }
                }
                summaryContainer.innerHTML = compactOverview ? `
                    <div class="rounded-lg border border-rose-200 bg-rose-50 p-4"><span class="text-[11px] font-semibold text-rose-700">Action needed</span><div class="mt-1 text-xl font-bold text-rose-800">${Number(summary.action_needed)}</div></div>
                    <div class="rounded-lg border border-orange-200 bg-orange-50 p-4"><span class="text-[11px] font-semibold text-orange-700">At risk</span><div class="mt-1 text-xl font-bold text-orange-800">${Number(summary.at_risk)}</div></div>
                    <div class="rounded-lg border border-rose-200 bg-rose-50 p-4"><span class="text-[11px] font-semibold text-rose-700">Overdue follow-ups</span><div class="mt-1 text-xl font-bold text-rose-800">${Number(summary.follow_up_overdue || 0)}</div></div>
                    <div class="rounded-lg border border-amber-200 bg-amber-50 p-4"><span class="text-[11px] font-semibold text-amber-700">Due in 7 days</span><div class="mt-1 text-xl font-bold text-amber-800">${Number(summary.follow_up_due_soon || 0)}</div></div>` : `
                    <div class="rounded-lg border border-rose-200 bg-rose-50 p-4"><span class="text-[11px] font-semibold text-rose-700">Action needed</span><div class="mt-1 text-xl font-bold text-rose-800">${Number(summary.action_needed)}</div></div>
                    <div class="rounded-lg border border-orange-200 bg-orange-50 p-4"><span class="text-[11px] font-semibold text-orange-700">At risk</span><div class="mt-1 text-xl font-bold text-orange-800">${Number(summary.at_risk)}</div></div>
                    <div class="rounded-lg border border-amber-200 bg-amber-50 p-4"><span class="text-[11px] font-semibold text-amber-700">Watch</span><div class="mt-1 text-xl font-bold text-amber-800">${Number(summary.watch)}</div></div>
                    <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-4"><span class="text-[11px] font-semibold text-emerald-700">Stable</span><div class="mt-1 text-xl font-bold text-emerald-800">${Number(summary.stable)}</div></div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 p-4"><span class="text-[11px] font-semibold text-slate-700">Missing records</span><div class="mt-1 text-xl font-bold text-slate-800">${Number(summary.data_incomplete)}</div></div>
                    <div class="rounded-lg border border-rose-200 bg-rose-50 p-4"><span class="text-[11px] font-semibold text-rose-700">Overdue follow-ups</span><div class="mt-1 text-xl font-bold text-rose-800">${Number(summary.follow_up_overdue || 0)}</div></div>
                    <div class="rounded-lg border border-amber-200 bg-amber-50 p-4"><span class="text-[11px] font-semibold text-amber-700">Due in 7 days</span><div class="mt-1 text-xl font-bold text-amber-800">${Number(summary.follow_up_due_soon || 0)}</div></div>`;
                const warnings = Array.isArray(result.warnings) ? result.warnings : [];
                if (body) body.innerHTML = warnings.length ? warnings.map(warning => {
                    const cases = (warning.support_cases || []).map(supportCase => {
                        const caseId = Number(supportCase.id);
                        const caseStaff = staffOptions.filter(staff => Number(staff.school_id) === Number(warning.school_id));
                        const ownerOptions = `<option value="">Unassigned</option>${caseStaff.map(staff => `<option value="${Number(staff.id)}" ${Number(supportCase.assigned_to_staff_member_id) === Number(staff.id) ? 'selected' : ''}>${escapeHTML(staff.name)}</option>`).join('')}`;
                        const reviewHistory = (supportCase.reviews || []).map(review => `
                            <div class="rounded border border-slate-200 bg-slate-50 p-2">
                                <div class="font-semibold">${escapeHTML(review.reviewed_at)} · ${escapeHTML(review.outcome.replace('_', ' '))} · ${escapeHTML(review.status_after.replace('_', ' '))}</div>
                                <div class="mt-1">Assessment average: ${review.baseline_mark_average === null ? '—' : Number(review.baseline_mark_average).toFixed(1)} → ${review.review_mark_average === null ? '—' : Number(review.review_mark_average).toFixed(1)}; attendance: ${review.baseline_attendance_rate === null ? '—' : `${Number(review.baseline_attendance_rate).toFixed(1)}%`} → ${review.review_attendance_rate === null ? '—' : `${Number(review.review_attendance_rate).toFixed(1)}%`}</div>
                                <div class="mt-1 whitespace-pre-wrap">${escapeHTML(review.review_note)}</div>
                            </div>`).join('');
                        const followUpLabel = supportCase.follow_up_status === 'overdue'
                            ? 'Overdue'
                            : (supportCase.follow_up_status === 'due_soon' ? 'Due within 7 days' : (supportCase.follow_up_date ? 'Scheduled' : 'No follow-up date'));
                        const followUpStyle = supportCase.follow_up_status === 'overdue'
                            ? 'text-rose-700'
                            : (supportCase.follow_up_status === 'due_soon' ? 'text-amber-700' : 'text-slate-500');
                        const interventionTypes = [
                            ['remedial_lesson', 'Remedial lesson'],
                            ['parent_meeting', 'Parent / guardian meeting'],
                            ['counseling_referral', 'Counseling referral'],
                            ['bursary_referral', 'Bursary referral'],
                            ['attendance_plan', 'Attendance plan'],
                            ['other', 'Other support']
                        ];
                        return `<details class="mb-2 rounded-md border border-slate-200 p-2 last:mb-0">
                            <summary class="cursor-pointer font-semibold text-slate-700">${escapeHTML(supportCase.note_type.replace('_', ' '))} · ${escapeHTML(supportCase.status.replace('_', ' '))} · ${escapeHTML(supportCase.outcome.replace('_', ' '))}</summary>
                            <div class="mt-2 text-[11px] text-slate-700">${escapeHTML(supportCase.note || '')}</div>
                            <div class="mt-2 text-[11px] ${followUpStyle}">${escapeHTML(followUpLabel)}${supportCase.follow_up_date ? ` · ${escapeHTML(supportCase.follow_up_date)}` : ''} · ${escapeHTML(supportCase.action_taken || 'No support action recorded yet.')}</div>
                            <div class="mt-2 rounded border border-emerald-100 bg-emerald-50/50 p-2 text-[11px] text-slate-600">Baseline at case opening — assessment average: ${supportCase.baseline_mark_average === null ? 'not recorded' : Number(supportCase.baseline_mark_average).toFixed(1)}; attendance: ${supportCase.baseline_attendance_rate === null ? 'not recorded' : `${Number(supportCase.baseline_attendance_rate).toFixed(1)}%`}</div>
                            ${reviewHistory ? `<div class="mt-2 space-y-1 text-[11px]"><div class="font-semibold text-slate-600">Follow-up review history</div>${reviewHistory}</div>` : ''}
                            <div class="mt-2 grid gap-2">
                                <label class="text-[11px] font-semibold text-slate-600">Owner<select id="support-case-owner-${caseId}" class="mt-1 w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs">${ownerOptions}</select></label>
                                <label class="text-[11px] font-semibold text-slate-600">Case status<select id="support-case-status-${caseId}" class="mt-1 w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs">${['open', 'in_progress', 'resolved'].map(status => `<option value="${status}" ${supportCase.status === status ? 'selected' : ''}>${status.replace('_', ' ')}</option>`).join('')}</select></label>
                                <label class="text-[11px] font-semibold text-slate-600">Support action<select id="support-case-intervention-${caseId}" class="mt-1 w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs">${interventionTypes.map(([value, label]) => `<option value="${value}" ${supportCase.intervention_type === value ? 'selected' : ''}>${label}</option>`).join('')}</select></label>
                                <label class="text-[11px] font-semibold text-slate-600">What was tried / planned<textarea id="support-case-action-${caseId}" maxlength="1000" rows="2" class="mt-1 w-full rounded border border-slate-300 px-2 py-1 text-xs">${escapeHTML(supportCase.action_taken || '')}</textarea></label>
                                <label class="text-[11px] font-semibold text-slate-600">Outcome<select id="support-case-outcome-${caseId}" class="mt-1 w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs">${[['pending', 'Pending follow-up'], ['improved', 'Improved'], ['no_change', 'No change'], ['declined', 'Support declined'], ['referred', 'Referred']].map(([value, label]) => `<option value="${value}" ${supportCase.outcome === value ? 'selected' : ''}>${label}</option>`).join('')}</select></label>
                                <label class="text-[11px] font-semibold text-slate-600">Follow-up date<input id="support-case-follow-up-${caseId}" type="date" value="${escapeHTML(supportCase.follow_up_date || '')}" class="mt-1 w-full rounded border border-slate-300 px-2 py-1 text-xs"></label>
                                <button type="button" onclick="updateLearnerSupportCase(${caseId})" class="rounded bg-ame-green px-2 py-1.5 text-xs font-semibold text-white">Save case update</button>
                                <label class="text-[11px] font-semibold text-slate-600">Follow-up review<textarea id="support-case-review-note-${caseId}" maxlength="1000" rows="2" placeholder="What changed since the support action?" class="mt-1 w-full rounded border border-slate-300 px-2 py-1 text-xs"></textarea></label>
                                <button type="button" onclick="recordLearnerSupportReview(${caseId})" class="rounded border border-emerald-300 bg-emerald-50 px-2 py-1.5 text-xs font-semibold text-emerald-800">Record follow-up review</button>
                            </div>
                        </details>`;
                    }).join('');
                    return `<tr>
                        <td class="px-4 py-3 font-semibold text-slate-800">${escapeHTML(warning.student_name)}${warning.student_number ? `<span class="ml-1 text-[10px] font-normal text-slate-500">${escapeHTML(warning.student_number)}</span>` : ''}</td>
                        <td class="px-4 py-3">${escapeHTML(warning.class_name)} • ${escapeHTML(warning.subject || '—')}</td>
                        <td class="px-4 py-3"><span class="rounded-full border px-2 py-1 font-semibold text-[11px] ${warning.risk === 'action_needed' ? 'border-rose-200 bg-rose-50 text-rose-700' : warning.risk === 'at_risk' ? 'border-orange-200 bg-orange-50 text-orange-700' : warning.risk === 'watch' ? 'border-amber-200 bg-amber-50 text-amber-700' : 'border-slate-200 bg-slate-50 text-slate-700'}">${warning.data_incomplete && warning.risk === 'stable' ? 'DATA INCOMPLETE' : escapeHTML(warning.risk.replace('_', ' ').toUpperCase())}</span></td>
                        <td class="px-4 py-3 text-slate-600">${warning.reasons.map(reason => escapeHTML(reason)).join(' • ')}</td>
                        <td class="px-4 py-3">${cases || '<span class="text-slate-500">No open cases</span>'}</td>
                    </tr>`;
                }).join('') : '<tr><td colspan="5" class="px-4 py-4 text-slate-500">No at-risk learners identified for this filter.</td></tr>';
            } catch (error) {
                if (body) {
                    body.innerHTML = `<tr><td colspan="5" class="px-4 py-4 text-rose-700">${escapeHTML(error.message)}</td></tr>`;
                } else {
                    summaryContainer.innerHTML = `<p class="sm:col-span-2 xl:col-span-7 text-xs text-rose-700">${escapeHTML(error.message)}</p>`;
                    const followUpContainer = document.getElementById('early-warning-followups');
                    if (followUpContainer) followUpContainer.innerHTML = `<p class="text-xs text-rose-700">${escapeHTML(error.message)}</p>`;
                }
            }
        }

        async function updateLearnerSupportCase(noteId) {
            const data = new FormData();
            data.append('action', 'update_support_note');
            data.append('note_id', String(noteId));
            data.append('status', document.getElementById(`support-case-status-${noteId}`)?.value || 'open');
            data.append('outcome', document.getElementById(`support-case-outcome-${noteId}`)?.value || 'pending');
            data.append('intervention_type', document.getElementById(`support-case-intervention-${noteId}`)?.value || 'other');
            data.append('action_taken', document.getElementById(`support-case-action-${noteId}`)?.value.trim() || '');
            data.append('assigned_to_staff_member_id', document.getElementById(`support-case-owner-${noteId}`)?.value || '');
            data.append('follow_up_date', document.getElementById(`support-case-follow-up-${noteId}`)?.value || '');
            try {
                const response = await fetch(appUrl('api/attendance.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Support case could not be updated.');
                showToast(result.message, 'success');
                await loadEarlyWarnings();
            } catch (error) {
                showToast(error.message, 'error');
            }
        }

        async function recordLearnerSupportReview(noteId, prefix = 'support-case') {
            const reviewNote = document.getElementById(`${prefix}-review-note-${noteId}`)?.value.trim() || '';
            if (!reviewNote) {
                showToast('Add a short follow-up note before recording the review.', 'error');
                return;
            }
            const data = new FormData();
            data.append('action', 'review_support_note');
            data.append('note_id', String(noteId));
            data.append('status_after', document.getElementById(`${prefix}-status-${noteId}`)?.value || 'in_progress');
            data.append('outcome', document.getElementById(`${prefix}-outcome-${noteId}`)?.value || 'pending');
            data.append('review_note', reviewNote);
            try {
                const response = await fetch(appUrl('api/attendance.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Follow-up review could not be saved.');
                const review = result.review || {};
                const displayMetric = (before, after) => before === null || after === null
                    ? 'not enough data'
                    : `${Number(before).toFixed(1)} → ${Number(after).toFixed(1)}`;
                showToast(`${result.message} Assessment: ${displayMetric(review.baseline_mark_average, review.review_mark_average)}; attendance: ${displayMetric(review.baseline_attendance_rate, review.review_attendance_rate)}.`, 'success');
                await loadEarlyWarnings();
            } catch (error) {
                showToast(error.message, 'error');
            }
        }

        async function loadHierarchyClassData() {
            const body = document.getElementById('hierarchy-class-body');
            if (!body) return;
            body.innerHTML = '<tr><td colspan="6" class="px-4 py-4 text-slate-500">Loading class records…</td></tr>';
            try {
                const params = new URLSearchParams({ year: '2026' });
                if (CURRENT_USER.isAdmin) {
                    const schoolSelect = document.getElementById('hierarchy-class-school');
                    if (schoolSelect?.value && schoolSelect.value !== 'ALL') params.set('school_id', schoolSelect.value);
                }
                const response = await fetch(appUrl(`api/class-reports.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Class records could not be loaded.');
                const roster = Array.isArray(result.roster) ? result.roster : [];
                const marks = Array.isArray(result.student_marks) ? result.student_marks : [];
                const normalizeStudentValue = value => String(value || '').trim().replace(/\s+/g, ' ').toLocaleLowerCase();
                const groupedStudents = new Map();
                const matchedMarkIds = new Set();
                const getStudentGroup = (student, fallbackClass = '') => {
                    const schoolId = Number(student.school_id || 0);
                    const studentId = Number(student.student_id || 0);
                    const studentNumber = String(student.student_number || '').trim();
                    const normalizedName = normalizeStudentValue(student.student_name);
                    const identity = studentId > 0
                        ? `id:${studentId}`
                        : (studentNumber ? `number:${studentNumber}` : `name:${normalizedName}|class:${normalizeStudentValue(fallbackClass || student.class_name)}`);
                    const key = `school:${schoolId}|${identity}`;
                    if (!groupedStudents.has(key)) {
                        groupedStudents.set(key, {
                            studentName: student.student_name || `${student.first_name || ''} ${student.last_name || ''}`.trim(),
                            studentId: studentId || null,
                            studentNumber,
                            teachers: new Set(),
                            subjects: new Set(),
                            classes: new Set(),
                            marks: [],
                            markIds: new Set(),
                        });
                    }
                    return groupedStudents.get(key);
                };
                const addMark = (group, mark, teacherName = '') => {
                    const markId = String(mark.id || `${mark.school_id}|${mark.staff_member_id}|${mark.class_name}|${mark.subject}|${mark.student_name}|${mark.term}|${mark.assessment_type}|${mark.assessment_number}`);
                    if (group.markIds.has(markId)) return;
                    group.markIds.add(markId);
                    group.marks.push({ ...mark, teacherName });
                    matchedMarkIds.add(`${mark.school_id}|${markId}`);
                };

                roster.forEach(student => {
                    const group = getStudentGroup(student);
                    const teacherName = `${student.first_name || ''} ${student.last_name || ''}`.trim();
                    if (teacherName) group.teachers.add(teacherName);
                    if (student.subject) group.subjects.add(student.subject);
                    if (student.class_name) group.classes.add(student.class_name);
                    marks.filter(mark =>
                        Number(mark.school_id) === Number(student.school_id)
                        && Number(mark.staff_member_id) === Number(student.staff_member_id)
                        && normalizeStudentValue(mark.class_name) === normalizeStudentValue(student.class_name)
                        && normalizeStudentValue(mark.subject) === normalizeStudentValue(student.subject)
                        && normalizeStudentValue(mark.student_name) === normalizeStudentValue(student.student_name)
                    ).forEach(mark => addMark(group, mark, teacherName));
                });
                marks.forEach(mark => {
                    const markId = String(mark.id || `${mark.school_id}|${mark.staff_member_id}|${mark.class_name}|${mark.subject}|${mark.student_name}|${mark.term}|${mark.assessment_type}|${mark.assessment_number}`);
                    if (matchedMarkIds.has(`${mark.school_id}|${markId}`)) return;
                    const group = getStudentGroup(mark, mark.class_name);
                    if (mark.subject) group.subjects.add(mark.subject);
                    if (mark.class_name) group.classes.add(mark.class_name);
                    addMark(group, mark);
                });

                const students = [...groupedStudents.values()].sort((a, b) =>
                    normalizeStudentValue(a.studentName).localeCompare(normalizeStudentValue(b.studentName))
                );
                const rows = students.length ? students.map((student, index) => {
                    const sortedMarks = [...student.marks].sort((a, b) =>
                        Number(b.academic_year) - Number(a.academic_year)
                        || Number(b.term) - Number(a.term)
                        || String(b.submitted_at || '').localeCompare(String(a.submitted_at || ''))
                        || Number(b.assessment_number) - Number(a.assessment_number)
                    );
                    const latest = sortedMarks[0];
                    const detailsId = `hierarchy-student-history-row-${index}`;
                    const detailRows = sortedMarks.length ? sortedMarks.map(mark => `<tr>
                        <td class="px-3 py-2">${escapeHTML(mark.academic_year)}</td>
                        <td class="px-3 py-2">Term ${Number(mark.term)}</td>
                        <td class="px-3 py-2">${escapeHTML(mark.teacherName || '—')}</td>
                        <td class="px-3 py-2">${escapeHTML(mark.subject || '—')}</td>
                        <td class="px-3 py-2">${escapeHTML(mark.class_name)}</td>
                        <td class="px-3 py-2">${escapeHTML(mark.assessment_type?.toUpperCase() || 'TEST')} ${Number(mark.assessment_number)}</td>
                        <td class="px-3 py-2 text-right font-mono font-bold">${Number(mark.mark)}%</td>
                    </tr>`).join('') : '<tr><td colspan="7" class="px-3 py-3 text-slate-500">No assessment marks recorded for this student.</td></tr>';
                    return `<tr class="hover:bg-slate-50">
                        <td class="px-4 py-3">${escapeHTML([...student.teachers].sort().join(', ') || '—')}</td>
                        <td class="px-4 py-3">${escapeHTML([...student.subjects].sort().join(', ') || '—')}</td>
                        <td class="px-4 py-3">${escapeHTML([...student.classes].sort().join(', ') || '—')}</td>
                        <td class="px-4 py-3">
                            <button type="button" aria-expanded="false" aria-controls="${detailsId}" onclick="toggleHierarchyStudentHistory(this, ${index})" class="text-left font-semibold text-ame-navy underline decoration-dotted underline-offset-2 hover:text-ame-green focus:outline-none focus:ring-2 focus:ring-emerald-500">
                                ${escapeHTML(student.studentName || 'Unnamed student')}
                                ${student.studentNumber ? `<span class="ml-1 text-[10px] font-normal text-slate-500">${escapeHTML(student.studentNumber)}</span>` : ''}
                                <span data-hierarchy-history-label class="ml-1 text-[10px] font-normal text-emerald-700">Expand history</span>
                            </button>
                        </td>
                        <td class="px-4 py-3">${student.marks.length || 'Roster only'}</td>
                        <td class="px-4 py-3 text-right font-mono font-bold">${latest ? `${escapeHTML(latest.assessment_type?.toUpperCase() || 'TEST')} ${Number(latest.assessment_number)} · ${Number(latest.mark)}%` : '—'}</td>
                    </tr>
                    <tr id="${detailsId}" class="hidden bg-slate-50">
                        <td colspan="6" class="px-4 py-3">
                            <div role="region" aria-label="Assessment history for ${escapeHTML(student.studentName || 'student')}" class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                                <table class="w-full text-left text-xs">
                                    <thead class="bg-slate-50 text-[10px] uppercase text-slate-500"><tr><th class="px-3 py-2">Year</th><th class="px-3 py-2">Term</th><th class="px-3 py-2">Teacher</th><th class="px-3 py-2">Subject</th><th class="px-3 py-2">Class</th><th class="px-3 py-2">Assessment</th><th class="px-3 py-2 text-right">Mark</th></tr></thead>
                                    <tbody class="divide-y divide-slate-100">${detailRows}</tbody>
                                </table>
                            </div>
                        </td>
                    </tr>`;
                }).join('') : '<tr><td colspan="6" class="px-4 py-4 text-slate-500">No class lists or marks submitted for this scope.</td></tr>';
                body.innerHTML = rows;
            } catch (error) {
                body.innerHTML = `<tr><td colspan="6" class="px-4 py-4 text-rose-700">${escapeHTML(error.message)}</td></tr>`;
            }
        }

        function toggleHierarchyStudentHistory(button, studentIndex) {
            const details = document.getElementById(`hierarchy-student-history-row-${studentIndex}`);
            if (!details) return;
            const expanded = button.getAttribute('aria-expanded') === 'true';
            button.setAttribute('aria-expanded', String(!expanded));
            const toggleLabel = button.querySelector('[data-hierarchy-history-label]');
            if (toggleLabel) toggleLabel.textContent = expanded ? 'Expand history' : 'Hide history';
            details.classList.toggle('hidden', expanded);
        }

        function handleGlobalSearch(e) {
            const q = e.target.value.trim().toLowerCase();
            if (!q) return;
            if (e.key === 'Enter') {
                if (STUDENTS_DATA.some(s => s.name.toLowerCase().includes(q) || s.id.toLowerCase().includes(q))) {
                    switchTab('students');
                    document.getElementById('student-search-input').value = q;
                    renderStudentsTable();
                } else if (STAFF_DATA.some(s => s.name.toLowerCase().includes(q))) {
                    switchTab('staff');
                    document.getElementById('staff-search-input').value = q;
                    renderStaffTable();
                } else if (CURRENT_USER.isAdmin || SCHOOLS.some(school =>
                    school.name.toLowerCase().includes(q)
                    || school.code.toLowerCase().includes(q)
                    || school.inkhundla.toLowerCase().includes(q)
                )) {
                    switchTab('schools');
                    const schoolSearchInput = document.getElementById('school-search-input');
                    if (schoolSearchInput) schoolSearchInput.value = q;
                    renderSchoolsDirectory();
                } else {
                    showToast('No matching student, staff, or school record was found in your school.', 'info');
                }
            }
        }

        function toggleDocumentUpload() {
            const form = document.getElementById('document-upload-form');
            if (!form || form.dataset.saving === 'true' || form.dataset.preparing === 'true') return;
            if (!form.classList.contains('hidden')) {
                if (formHasUnsavedChanges(form) && !window.confirm('Discard document details and the selected file?')) return;
                form.reset();
                DOCUMENT_UPLOAD_FILE = null;
                document.getElementById('document-upload-file-status').textContent = 'PDFs and Word documents are stored unchanged; images are optimized while preserving their format.';
                document.getElementById('document-upload-status').textContent = '';
                form.classList.add('hidden');
                setFormStateBaseline(form);
                return;
            }
            form.reset();
            DOCUMENT_UPLOAD_FILE = null;
            document.getElementById('document-upload-file-status').textContent = 'PDFs and Word documents are stored unchanged; images are optimized while preserving their format.';
            document.getElementById('document-upload-status').textContent = '';
            setFormStateBaseline(form);
            form.classList.remove('hidden');
        }

        async function prepareDocumentFile(event) {
            const input = event.target;
            const form = document.getElementById('document-upload-form');
            const status = document.getElementById('document-upload-file-status');
            const submitButton = form.querySelector('[type="submit"]');
            const file = input.files && input.files[0];
            DOCUMENT_UPLOAD_FILE = file || null;
            status.className = 'mt-2 text-[11px] text-slate-500';
            if (!file) {
                status.textContent = 'PDFs and Word documents are stored unchanged; images are optimized while preserving their format.';
                return;
            }
            const extension = file.name.toLowerCase().split('.').pop();
            const fileMime = file.type || ({ pdf: 'application/pdf', jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp' }[extension] || '');
            if (extension === 'docx') {
                if (file.size > 10 * 1024 * 1024) {
                    status.textContent = 'This Word document exceeds the 10 MB limit.';
                    status.className = 'mt-2 text-[11px] text-rose-700';
                    input.value = '';
                    DOCUMENT_UPLOAD_FILE = null;
                    return;
                }
                status.textContent = `Word document ready · ${formatDocumentSize(file.size)}. Documents are stored unchanged.`;
                return;
            }
            if (fileMime === 'application/pdf') {
                if (file.size > 10 * 1024 * 1024) {
                    status.textContent = 'This PDF exceeds the 10 MB limit; PDF compression is not enabled.';
                    status.className = 'mt-2 text-[11px] text-rose-700';
                    input.value = '';
                    DOCUMENT_UPLOAD_FILE = null;
                    return;
                }
                status.textContent = `PDF ready · ${formatDocumentSize(file.size)}. PDFs are stored unchanged.`;
                return;
            }
            if (!['image/jpeg', 'image/png', 'image/webp'].includes(fileMime)) {
                status.textContent = 'Choose a PDF, DOCX, JPEG, PNG, or WebP document.';
                status.className = 'mt-2 text-[11px] text-rose-700';
                input.value = '';
                DOCUMENT_UPLOAD_FILE = null;
                return;
            }
            if (file.size > 50 * 1024 * 1024) {
                status.textContent = 'Images larger than 50 MB cannot be prepared in this browser.';
                status.className = 'mt-2 text-[11px] text-rose-700';
                input.value = '';
                DOCUMENT_UPLOAD_FILE = null;
                return;
            }

            form.dataset.preparing = 'true';
            if (submitButton) submitButton.disabled = true;
            status.textContent = 'Optimizing image for upload…';
            try {
                const bitmap = await createImageBitmap(file);
                const scale = Math.min(1, 2600 / Math.max(bitmap.width, bitmap.height));
                const canvas = document.createElement('canvas');
                canvas.width = Math.max(1, Math.round(bitmap.width * scale));
                canvas.height = Math.max(1, Math.round(bitmap.height * scale));
                const context = canvas.getContext('2d');
                if (!context) throw new Error('Image optimization is not available in this browser.');
                context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
                if (typeof bitmap.close === 'function') bitmap.close();
                const optimizedBlob = await new Promise(resolve => canvas.toBlob(resolve, fileMime, 0.9));
                if (!optimizedBlob || optimizedBlob.type !== fileMime) {
                    throw new Error('This image format could not be optimized by the browser. Try a JPEG, PNG, or WebP image.');
                }
                if (optimizedBlob.size < file.size) {
                    DOCUMENT_UPLOAD_FILE = new File([optimizedBlob], file.name, { type: fileMime, lastModified: file.lastModified });
                }
                if (DOCUMENT_UPLOAD_FILE.size > 10 * 1024 * 1024) {
                    throw new Error('The optimized image still exceeds the 10 MB limit.');
                }
                status.textContent = DOCUMENT_UPLOAD_FILE.size < file.size
                    ? `Image optimized · ${formatDocumentSize(file.size)} → ${formatDocumentSize(DOCUMENT_UPLOAD_FILE.size)}.`
                    : `Image is ready · ${formatDocumentSize(file.size)}. Server optimization will be applied if it reduces the file size.`;
            } catch (error) {
                status.textContent = error.message || 'Image optimization failed.';
                status.className = 'mt-2 text-[11px] text-rose-700';
                input.value = '';
                DOCUMENT_UPLOAD_FILE = null;
            } finally {
                form.dataset.preparing = 'false';
                if (submitButton) submitButton.disabled = false;
            }
        }

        function formatDocumentSize(bytes) {
            const megabytes = Number(bytes) / (1024 * 1024);
            return megabytes >= 1 ? `${megabytes.toFixed(2)} MB` : `${Math.max(1, Math.round(Number(bytes) / 1024))} KB`;
        }

        async function uploadDocument(event) {
            event.preventDefault();
            const form = document.getElementById('document-upload-form');
            if (form.dataset.saving === 'true' || form.dataset.preparing === 'true') return;
            const input = document.getElementById('document-upload-file');
            const selectedFile = DOCUMENT_UPLOAD_FILE || (input.files && input.files[0]);
            const status = document.getElementById('document-upload-status');
            if (!selectedFile) {
                status.textContent = 'Select a PDF, Word document, or image.';
                status.className = 'text-xs text-rose-700';
                return;
            }
            const payload = new FormData(form);
            payload.set('document', selectedFile, selectedFile.name);
            payload.set('action', 'upload');
            const submitButton = form.querySelector('[type="submit"]');
            const originalButtonMarkup = submitButton?.innerHTML || '';
            form.dataset.saving = 'true';
            status.textContent = 'Saving document…';
            status.className = 'text-xs text-slate-600';
            if (submitButton) {
                submitButton.disabled = true;
                submitButton.setAttribute('aria-busy', 'true');
                submitButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1" aria-hidden="true"></i> Saving…';
            }
            try {
                const response = await fetch(appUrl('api/documents.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: payload
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Document upload failed.');
                form.reset();
                DOCUMENT_UPLOAD_FILE = null;
                setFormStateBaseline(form);
                form.classList.add('hidden');
                document.getElementById('document-upload-file-status').textContent = 'PDFs and Word documents are stored unchanged; images are optimized while preserving their format.';
                status.textContent = result.message;
                status.className = 'text-xs text-emerald-700';
                await loadDocumentsRepository();
                showToast('Document added to the repository.', 'success');
            } catch (error) {
                status.textContent = error.message || 'Document upload failed.';
                status.className = 'text-xs text-rose-700';
            } finally {
                form.dataset.saving = 'false';
                if (submitButton) {
                    submitButton.disabled = false;
                    submitButton.removeAttribute('aria-busy');
                    submitButton.innerHTML = originalButtonMarkup;
                }
            }
        }

        async function setDocumentVerification(documentId, verificationStatus) {
            if (verificationStatus === 'unverified' && !window.confirm('Revoke this document’s verified status?')) return;
            const form = new FormData();
            form.append('action', 'verify');
            form.append('document_id', String(documentId));
            form.append('verification_status', verificationStatus);
            try {
                const response = await fetch(appUrl('api/documents.php'), {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF_TOKEN },
                    body: form
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Verification could not be updated.');
                const document = DOCUMENTS_DATA.find(item => Number(item.id) === Number(documentId));
                if (document) {
                    document.verification_status = result.verification_status;
                    document.verified_at = result.verified_at;
                    document.verified_by_name = result.verification_status === 'verified' ? CURRENT_USER.name : '';
                    renderDocumentsRepository();
                }
                showToast(result.message, 'success');
            } catch (error) {
                showToast(escapeHTML(error.message || 'Document verification could not be updated.'), 'error');
            }
        }

        function exportTableCSV(type) {
            const rows = {
                students: STUDENTS_DATA.filter(row => CURRENT_USER.isAdmin || row.schoolId === (SCHOOLS.find(school => school.code === CURRENT_USER.schoolCode)?.id || CURRENT_USER.schoolCode)),
                staff: STAFF_DATA.filter(row => CURRENT_USER.isAdmin || row.schoolId === CURRENT_USER.schoolCode),
            }[type] || [];

            if (!rows.length) {
                showToast('No records are available in the current school scope.', 'error');
                return;
            }

            const columns = type === 'students'
                ? ['id', 'name', 'school', 'grade', 'guardian', 'status']
                : ['id', 'name', 'school', 'role', 'qual', 'status'];

            const escapeCsv = value => {
                const text = value == null ? '' : String(value);
                return /[",\r\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
            };

            const content = '\uFEFFsep=,\r\n' + [
                columns.join(','),
                ...rows.map(row => columns.map(column => escapeCsv(row[column])).join(','))
            ].join('\r\n');

            const blob = new Blob([content], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = `${type}_${CURRENT_USER.isAdmin ? 'all' : (CURRENT_USER.schoolCode || 'scope')}.csv`;
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
            setTimeout(() => URL.revokeObjectURL(link.href), 1000);
            showToast(`Exported ${rows.length} ${type} records to CSV.`, 'success');
        }

        function toggleMobileSidebar() {
            document.getElementById('sidebar').classList.toggle('-translate-x-full');
            document.getElementById('sidebar-backdrop').classList.toggle('hidden');
        }

        function showToast(message, type = 'info') {
            const container = document.getElementById('toast-container');
            const toast = document.createElement('div');
            const style = type === 'success'
                ? 'bg-ame-green border-ame-gold text-white'
                : (type === 'error' ? 'bg-rose-700 border-rose-400 text-white' : 'bg-ame-navy border-ame-gold text-white');
            toast.className = `${style} text-xs font-medium px-4 py-3 rounded-xl shadow-elevated border flex items-center gap-2.5 pointer-events-auto transition-opacity duration-300`;
            toast.innerHTML = `<i class="fa-solid fa-circle-check text-ame-gold"></i><span>${message}</span>`;
            container.appendChild(toast);
            setTimeout(() => {
                toast.style.opacity = '0';
                setTimeout(() => toast.remove(), 300);
            }, 3200);
        }

        document.getElementById('receipt-modal')?.addEventListener('click', event => {
            if (event.target === event.currentTarget) closeReceiptModal();
        });
        document.addEventListener('keydown', event => {
            const receiptModal = document.getElementById('receipt-modal');
            if (event.key === 'Escape' && receiptModal?.classList.contains('flex')) {
                event.preventDefault();
                closeReceiptModal();
            }
        });
    </script>
</body>
</html>