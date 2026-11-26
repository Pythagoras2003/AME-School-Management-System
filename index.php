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
    'disputedSchools' => [],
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
    $dashboardData['disputedSchools'] = [];
    $dashboardData['mapLocations'] = array_values(array_filter($dashboardData['mapLocations'], static fn(array $school): bool => ($school['code'] ?? '') === $currentUser['school_code']));
}
$teacherProfile = null;
if ($currentUser['role_code'] === 'TEACHER') {
    $teacherProfileStmt = ame_db()->prepare('SELECT id, staff_number, job_title, subject, additional_subjects, qualification FROM staff_members WHERE user_id = :user_id AND staff_category = \'teaching\' AND status = \'active\' LIMIT 1');
    $teacherProfileStmt->execute(['user_id' => (int) $currentUser['id']]);
    $teacherProfile = $teacherProfileStmt->fetch() ?: null;
}
if ($currentUser['is_admin']) {
    $managedSchools = ame_db()->query("SELECT id, code, name FROM schools WHERE status = 'active' ORDER BY name")->fetchAll();
} else {
    $managedSchoolsStmt = ame_db()->prepare("SELECT id, code, name FROM schools WHERE status = 'active' AND id = :school_id ORDER BY name");
    $managedSchoolsStmt->execute(['school_id' => (int) $currentUser['school_id']]);
    $managedSchools = $managedSchoolsStmt->fetchAll();
}
$displayName = trim($currentUser['first_name'] . ' ' . $currentUser['last_name']);
$displayRole = $currentUser['role_name'] . ($currentUser['school_name'] ? ' • ' . $currentUser['school_name'] : ' • All Schools');
$displayInitials = strtoupper(substr($currentUser['first_name'], 0, 1) . substr($currentUser['last_name'], 0, 1));
$schoolLogoPath = ame_app_url('assets/brand/ame-schools-board.png');
$currentSchoolFilter = $currentUser['is_admin'] ? 'ALL' : $currentUser['school_code'];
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
                    <select id="receipt-school" required class="w-full border border-slate-300 rounded-lg px-3 py-2 font-medium text-slate-800 focus:outline-none focus:ring-2 focus:ring-ame-green">
                        <!-- Populated dynamically based on role scope -->
                    </select>
                    <p id="receipt-school-scope-note" class="mt-1 hidden text-[11px] text-slate-500">Institution is limited to your authorized school.</p>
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
                        <span>School overview</span>
                    </button>
                    <?php if ($currentUser['role_code'] === 'TEACHER'): ?>
                        <button onclick="switchTab('my-class')" data-tab="my-class" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left"><i class="fa-solid fa-people-group w-4 text-center text-emerald-300"></i><span>My class enrolment</span></button>
                        <button onclick="switchTab('class-list')" data-tab="class-list" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left"><i class="fa-solid fa-list-check w-4 text-center text-emerald-300"></i><span>Class list</span></button>
                        <button onclick="switchTab('attendance')" data-tab="attendance" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left"><i class="fa-solid fa-calendar-check w-4 text-center text-emerald-300"></i><span>Attendance</span></button>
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
                    <button onclick="switchTab('students')" data-tab="students" class="nav-btn w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                        <i class="fa-solid fa-user-graduate w-4 text-center text-indigo-400"></i>
                        <span><?php echo $currentUser['role_code'] === 'SECRETARY' ? 'School Student List' : 'Students & Enrolment'; ?></span>
                    </button>
                    <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                        <a href="<?php echo htmlspecialchars(ame_app_url('guardian-management.php'), ENT_QUOTES, 'UTF-8'); ?>" class="w-full flex items-center gap-3 px-3 py-2 rounded-lg transition hover:bg-white/5 text-left">
                            <i class="fa-solid fa-people-roof w-4 text-center text-cyan-300"></i>
                            <span>Guardian access</span>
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
                            <span id="breadcrumb-current" class="font-heading font-bold text-sm sm:text-base text-ame-navy truncate">School overview</span>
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
                    <div class="hidden md:flex items-center gap-3 text-slate-300 text-[10px]">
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
                    <div class="bg-white rounded-xl p-6 border border-slate-200 shadow-card flex flex-col md:flex-row md:items-center justify-between gap-4">
                        <div>
                            <div class="flex items-center gap-2 mb-1">
                                <span class="text-[11px] font-bold uppercase tracking-wider text-ame-green">18th Episcopal District • Kingdom of Eswatini</span>
                                <span class="text-slate-300">•</span>
                                <span class="text-[11px] font-medium text-slate-500">Academic Year 2026</span>
                            </div>
                            <h1 id="dash-heading" class="font-heading text-xl sm:text-2xl font-extrabold text-ame-navy tracking-tight">
                                School Operations Overview
                            </h1>
                            <p id="dash-subheading" class="text-xs sm:text-sm text-slate-500 mt-0.5">
                                A clear operational view of learner records, academic performance, staff and school priorities.
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                            <button onclick="switchTab('gis')" class="px-3.5 py-2 rounded-lg border border-slate-300 bg-white text-slate-700 font-semibold text-xs hover:bg-slate-50 transition flex items-center gap-2">
                                <i class="fa-solid fa-map-pin text-ame-green"></i> Open GIS Map
                            </button>
                            <button id="dash-primary-action" onclick="openReceiptModal()" class="<?php echo $currentUser['is_admin'] ? 'hidden ' : ''; ?>px-4 py-2 rounded-lg bg-ame-navy text-white font-semibold text-xs hover:bg-ame-navyHover transition shadow-xs flex items-center gap-2">
                                <i class="fa-solid fa-plus text-ame-gold"></i> Record Levy Receipt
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
                    <div class="grid grid-cols-1 sm:grid-cols-2 <?php echo $disciplinaryCaseCount !== null ? 'xl:grid-cols-5' : 'xl:grid-cols-4'; ?> gap-4">
                        
                        <!-- KPI 1: Total Enrolment -->
                        <div id="kpi-infrastructure-card" class="bg-white rounded-xl p-5 border border-slate-200 shadow-card">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-semibold text-slate-500">Total Learner Enrolment</span>
                                <span class="w-8 h-8 rounded-lg bg-emerald-50 text-ame-green flex items-center justify-center text-sm">
                                    <i class="fa-solid fa-user-graduate"></i>
                                </span>
                            </div>
                            <div class="mt-3 flex items-baseline justify-between">
                                <span id="kpi-enrolment" class="font-heading text-2xl sm:text-3xl font-extrabold text-slate-900 tabular-nums">0</span>
                                <span class="inline-flex items-center gap-1 text-[11px] font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700">
                                    <i class="fa-solid fa-arrow-up text-[9px]"></i> 2026 Roll
                                </span>
                            </div>
                            <p id="kpi-enrolment-foot" class="text-xs text-slate-500 mt-2">Across registered AME institutions</p>
                        </div>

                        <!-- KPI 2: Active Teaching Staff -->
                        <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-card">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-semibold text-slate-500">Active Teaching Staff</span>
                                <span class="w-8 h-8 rounded-lg bg-blue-50 text-ame-navy flex items-center justify-center text-sm">
                                    <i class="fa-solid fa-chalkboard-user"></i>
                                </span>
                            </div>
                            <div class="mt-3 flex items-baseline justify-between">
                                <span id="kpi-teachers" class="font-heading text-2xl sm:text-3xl font-extrabold text-slate-900 tabular-nums">0</span>
                                <span id="kpi-ratio-badge" class="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 tabular-nums">
                                    Ratio pending
                                </span>
                            </div>
                            <p id="kpi-teachers-foot" class="text-xs text-slate-500 mt-2">Registered active teaching staff</p>
                        </div>

                        <!-- KPI 3: Infrastructure Portfolio -->
                        <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-card">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-semibold text-slate-500">Infrastructure Portfolio</span>
                                <span class="w-8 h-8 rounded-lg bg-amber-50 text-amber-700 flex items-center justify-center text-sm">
                                    <i class="fa-solid fa-building-wheat"></i>
                                </span>
                            </div>
                            <div class="mt-3 flex items-baseline justify-between">
                                <span id="kpi-infra-val" class="font-heading text-2xl sm:text-3xl font-extrabold text-slate-900 tabular-nums">Live</span>
                                <span id="kpi-classrooms-badge" class="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 tabular-nums">
                                    0 Classrooms
                                </span>
                            </div>
                            <p id="kpi-infra-foot" class="text-xs text-slate-500 mt-2">Registered facilities</p>
                        </div>

                        <!-- KPI 4: School Levy Collection (STRICTLY HIDDEN FOR SECRETARY) -->
                        <div id="kpi-finance-card" class="bg-white rounded-xl p-5 border border-slate-200 shadow-card relative">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-semibold text-slate-500">School Levy Mobilization</span>
                                <span class="w-8 h-8 rounded-lg bg-ame-goldSoft text-ame-gold flex items-center justify-center text-sm border border-ame-gold/30">
                                    <i class="fa-solid fa-coins"></i>
                                </span>
                            </div>
                            <div class="mt-3 flex items-baseline justify-between">
                                <span id="kpi-levy-val" class="font-heading text-2xl sm:text-3xl font-extrabold text-ame-green tabular-nums">E28,810</span>
                                <span id="kpi-levy-pct" class="text-[11px] font-bold px-2 py-0.5 rounded-full bg-emerald-50 text-ame-green tabular-nums">
                                    82.9%
                                </span>
                            </div>
                            <div class="mt-2.5">
                                <div class="w-full bg-slate-100 rounded-full h-1.5 overflow-hidden">
                                    <div id="kpi-levy-bar" class="bg-ame-green h-1.5 rounded-full transition-all duration-300" style="width: 82.9%"></div>
                                </div>
                                <div class="flex justify-between text-[11px] text-slate-400 mt-1 tabular-nums">
                                    <span>Collected</span>
                                    <span id="kpi-levy-target">Target: E34,750</span>
                                </div>
                            </div>
                            <?php if ($disciplinaryCaseCount !== null): ?>
                                <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-card">
                                    <div class="flex items-center justify-between">
                                        <span class="text-xs font-semibold text-slate-500">Disciplinary cases</span>
                                        <span class="w-8 h-8 rounded-lg bg-rose-50 text-rose-700 flex items-center justify-center text-sm"><i class="fa-solid fa-clipboard-list"></i></span>
                                    </div>
                                    <div class="mt-3"><span class="font-heading text-2xl sm:text-3xl font-extrabold text-slate-900 tabular-nums"><?php echo number_format($disciplinaryCaseCount); ?></span></div>
                                    <button type="button" onclick="switchTab('discipline')" class="mt-2 text-xs font-semibold text-ame-green hover:underline"><?php echo number_format($disciplinaryPendingCount); ?> awaiting review · Open case register</button>
                                </div>
                            <?php endif; ?>
                        </div>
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

                    <div id="early-warning-panel" class="rounded-xl border border-slate-200 bg-white shadow-card overflow-hidden">
                        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                            <div><h3 class="font-heading text-sm font-bold text-ame-navy">Early-warning watchlist</h3><p class="mt-1 text-xs text-slate-500">Risk is based on assessment performance, attendance, and overdue support follow-ups. Counts are per class/subject and may include the same learner more than once. Confirm alerts with the learner before acting.</p></div>
                            <div class="flex flex-wrap items-center gap-2">
                                <label class="text-xs font-semibold text-slate-600">Year<input id="early-warning-year" type="number" min="2000" max="2100" value="<?php echo (int) date('Y'); ?>" onchange="loadEarlyWarnings()" class="ml-2 w-24 rounded-md border border-slate-300 px-2 py-2"></label>
                                <label class="text-xs font-semibold text-slate-600">Term<select id="early-warning-term" onchange="loadEarlyWarnings()" class="ml-2 rounded-md border border-slate-300 bg-white px-2 py-2"><option value="1">Term 1</option><option value="2">Term 2</option><option value="3">Term 3</option></select></label>
                                <button type="button" onclick="loadEarlyWarnings()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Refresh alerts</button>
                            </div>
                        </div>
                        <div id="early-warning-summary" class="grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-7"></div>
                        <div class="mx-4 mb-4 rounded-lg border border-slate-200 bg-slate-50 p-4">
                            <div class="flex flex-wrap items-center justify-between gap-2"><h4 class="text-xs font-bold text-ame-navy">Support follow-ups needing attention</h4><span class="text-[11px] text-slate-500">Overdue and next 7 days · in-app only</span></div>
                            <div id="early-warning-followups" class="mt-3 space-y-2"><p class="text-xs text-slate-500">Loading follow-ups…</p></div>
                        </div>
                        <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-[11px] uppercase text-slate-500"><tr><th class="px-4 py-3">Student</th><th class="px-4 py-3">Class / Subject</th><th class="px-4 py-3">Risk</th><th class="px-4 py-3">Indicators</th><th class="px-4 py-3">Support cases</th></tr></thead><tbody id="early-warning-body" class="divide-y divide-slate-100"><tr><td colspan="5" class="px-4 py-4 text-slate-500">Loading early-warning data…</td></tr></tbody></table></div>
                    </div>

                    <?php if ($currentUser['is_admin'] || $currentUser['role_code'] === 'PRINCIPAL'): ?>
                        <section id="staff-contract-alert-panel" class="rounded-xl border border-amber-200 bg-white shadow-card overflow-hidden">
                            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-amber-100 px-5 py-4">
                                <div><h3 class="font-heading text-sm font-bold text-ame-navy">Staff contract & retirement reminders</h3><p class="mt-1 text-xs text-slate-500">Temporary contract countdowns and reminders within 12 months of the recorded permanent-teacher retirement date.</p></div>
                                <button type="button" onclick="switchTab('staff')" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Open Staff Directory</button>
                            </div>
                            <div id="staff-contract-alerts" class="space-y-3 p-4" aria-live="polite"><p class="text-xs text-slate-500">Loading staff contract dates…</p></div>
                        </section>
                    <?php endif; ?>

                    <!-- BOTTOM ROW: QUICK INSTITUTION REGISTRY -->
                    <div class="grid grid-cols-1">
                        
                        <!-- Quick Institution Directory -->
                        <div id="dashboard-registry-panel" class="bg-white rounded-xl border border-slate-200 shadow-card overflow-hidden">
                            <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
                                <div>
                                    <h3 class="font-heading font-bold text-sm text-ame-navy">Institutional Registry Snapshot</h3>
                                    <p class="text-xs text-slate-500">Click any institution to inspect full telemetry & infrastructure profile</p>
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
                </section>

                <!-- ========================================================= -->
                <!-- TAB 2: SCHOOLS REGISTRY (8 Active + 3 Disputed)           -->
                <!-- ========================================================= -->
                <section id="view-schools" class="view-section hidden space-y-5">
                    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-card flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h2 class="font-heading font-bold text-lg text-ame-navy">Central Registry of AME Schools</h2>
                            <p class="text-xs text-slate-500">Live central registry of active and disputed school records.</p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2.5">
                            <select id="region-filter" onchange="renderSchoolsDirectory()" class="text-xs border border-slate-300 rounded-lg px-3 py-2 bg-white font-medium text-slate-700 focus:outline-none focus:ring-2 focus:ring-ame-green">
                                <option value="ALL">All Regions (Eswatini)</option>
                                <option value="Hhohho">Hhohho Region</option>
                                <option value="Manzini">Manzini Region</option>
                                <option value="Shiselweni">Shiselweni Region</option>
                                <option value="Lubombo">Lubombo Region</option>
                            </select>
                            <input type="text" id="school-search-input" onkeyup="renderSchoolsDirectory()" placeholder="Filter by name or Inkhundla..." class="text-xs border border-slate-300 rounded-lg px-3.5 py-2 w-56 focus:outline-none focus:ring-2 focus:ring-ame-green">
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
                                <option value="2026">2026</option>
                                <option value="2025">2025</option>
                                <option value="2024">2024</option>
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
                                <option value="ALL">All grades / forms</option>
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
                                <div><h3 class="font-heading text-sm font-bold text-ame-navy">Bulk learner import</h3><p class="mt-1 text-xs text-slate-600">CSV/TXT or XLSX. Recommended columns: Student Number | First Name | Last Name | Grade / Form. Blank numbers receive a collision-checked school-local STU-year sequence.</p></div>
                                <input id="bulk-student-file" type="file" accept=".csv,.txt,.xls,.xlsx" onchange="previewBulkStudents(event)" class="max-w-full text-xs">
                            </div>
                            <p id="bulk-student-status" class="mt-3 text-xs text-slate-600" aria-live="polite"></p>
                            <div class="mt-3 overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-white text-[11px] uppercase text-slate-500"><tr><th class="p-2">Student number</th><th class="p-2">First name</th><th class="p-2">Last name</th><th class="p-2">Grade / form</th></tr></thead><tbody id="bulk-student-preview" class="divide-y divide-slate-200"></tbody></table></div>
                            <button type="button" onclick="confirmBulkStudentImport()" class="mt-3 rounded-md bg-ame-green px-4 py-2 text-xs font-bold text-white">Confirm learner import</button>
                            <button type="button" onclick="document.getElementById('bulk-student-import-panel').classList.add('hidden')" class="mt-3 ml-2 rounded-md border border-slate-300 bg-white px-4 py-2 text-xs font-semibold">Cancel</button>
                        </div>
                    <?php endif; ?>

                    <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-card">
                        <div class="flex flex-wrap items-center justify-between gap-3"><div><h3 class="font-heading text-sm font-bold text-ame-navy">Enrolment totals by grade/form</h3><p class="text-xs text-slate-500">Counts include currently enrolled learner records in the selected year and term.</p></div><div id="student-enrolment-counts" class="flex flex-wrap gap-2 text-xs"></div></div>
                    </div>

                    <div class="rounded-xl border border-amber-200 bg-white p-4 shadow-card">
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
                                <p class="mt-1 text-xs text-slate-600">Add a meeting title, audience, date, time, venue, and agenda.</p>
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
                <section id="view-gis" class="view-section hidden space-y-5">
                    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-card">
                        <div class="flex flex-wrap items-center justify-between gap-4 mb-4">
                            <div>
                                <h2 class="font-heading font-bold text-lg text-ame-navy">Geospatial Information & Eswatini School Network</h2>
                                <p class="text-xs text-slate-500">Interactive GPS coordinates across Hhohho, Manzini, Shiselweni, and Lubombo regions (Section 8).</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-3">
                                <div class="flex flex-wrap items-center gap-2 bg-slate-50 px-2.5 py-2 rounded-lg border border-slate-200 text-xs">
                                    <span class="font-semibold text-slate-600">Base map:</span>
                                    <button type="button" onclick="setMapBaseLayer('street')" class="map-base-layer-btn px-2.5 py-1.5 rounded-md border border-slate-300 bg-white text-slate-700 hover:border-ame-green hover:text-ame-green font-medium active-btn">Street</button>
                                    <button type="button" onclick="setMapBaseLayer('satellite')" class="map-base-layer-btn px-2.5 py-1.5 rounded-md border border-slate-300 bg-white text-slate-700 hover:border-ame-green hover:text-ame-green font-medium">Satellite</button>
                                </div>
                                <div class="flex flex-wrap items-center gap-3 bg-slate-50 px-3.5 py-2 rounded-lg border border-slate-200 text-xs">
                                    <label class="inline-flex items-center gap-1.5 cursor-pointer font-medium text-slate-700">
                                        <input type="checkbox" id="layer-primary" checked onchange="updateMapLayers()" class="accent-ame-green rounded">
                                        <span class="w-2.5 h-2.5 rounded-full bg-ame-green"></span> Primary (7)
                                    </label>
                                    <label class="inline-flex items-center gap-1.5 cursor-pointer font-medium text-slate-700">
                                        <input type="checkbox" id="layer-high" checked onchange="updateMapLayers()" class="accent-ame-navy rounded">
                                        <span class="w-2.5 h-2.5 rounded-full bg-ame-navy"></span> High School (2)
                                    </label>
                                    <label class="inline-flex items-center gap-1.5 cursor-pointer font-medium text-slate-700">
                                        <input type="checkbox" id="layer-disputed" checked onchange="updateMapLayers()" class="accent-rose-600 rounded">
                                        <span class="w-2.5 h-2.5 rounded-full bg-rose-600"></span> Disputed Sites (3)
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
                                            <h3 class="font-heading font-bold text-xs text-ame-navy"><i class="fa-solid fa-map-pin text-ame-green mr-1"></i> Edit School Location</h3>
                                            <span class="text-[10px] font-semibold uppercase text-emerald-700">Administrator</span>
                                        </div>
                                        <label class="block text-[11px] font-semibold text-slate-600" for="location-school-select">School</label>
                                        <select id="location-school-select" onchange="loadSelectedSchoolLocation()" class="w-full text-xs border border-slate-300 rounded-md px-2.5 py-2 bg-white text-slate-800">
                                            <?php foreach (array_merge($dashboardData['schools'] ?? [], $dashboardData['disputedSchools'] ?? [], $dashboardData['mapLocations'] ?? []) as $locationSchool): ?>
                                                <option value="<?php echo htmlspecialchars($locationSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($locationSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                            <?php endforeach; ?>
                                        </select>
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
                                            <i class="fa-solid fa-floppy-disk"></i> Save Location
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
                                            Select any pin on the Kingdom of Eswatini map to inspect GPS coordinates, Inkhundla constituency, enrolment capacity, and infrastructure notes.
                                        </div>
                                    </div>
                                </div>
                                <div class="mt-4 pt-3 border-t border-slate-200 space-y-1.5 text-[11px] text-slate-500">
                                    <div class="flex justify-between"><span>Hhohho District:</span><strong class="text-slate-700">1 Active, 1 Disputed</strong></div>
                                    <div class="flex justify-between"><span>Manzini District:</span><strong class="text-slate-700">2 Active (Urban)</strong></div>
                                    <div class="flex justify-between"><span>Shiselweni District:</span><strong class="text-slate-700">5 Active, 1 Disputed</strong></div>
                                    <div class="flex justify-between"><span>Lubombo District:</span><strong class="text-slate-700">1 Disputed (Malindza)</strong></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- ========================================================= -->
                <!-- TAB 8: REPORTS & ANALYTICS                                -->
                <!-- ========================================================= -->
                <section id="view-reports" class="view-section hidden space-y-5">
                    <div class="bg-white rounded-xl p-6 border border-slate-200 shadow-card">
                        <h2 class="font-heading font-bold text-lg text-ame-navy">Institutional & Board Reporting Engine</h2>
                        <p class="text-xs text-slate-500 mt-0.5">Export permissions are strictly governed by Section 9 institutional and financial clearance.</p>

                        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mt-5">
                            <div class="p-5 rounded-xl border border-slate-200 bg-slate-50/50 flex flex-col justify-between">
                                <div>
                                    <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-emerald-50 text-ame-green border border-emerald-200">Section 9.1</span>
                                    <h3 class="font-heading font-bold text-sm text-ame-navy mt-2">Institution Termly Profile</h3>
                                    <p class="text-xs text-slate-600 mt-1">Learner roll, class ratios, educator qualifications, and facility audit for the active school scope.</p>
                                </div>
                                <button onclick="showToast('Generated Institution Termly Report (PDF).', 'success')" class="mt-4 w-full py-2 rounded-lg bg-ame-navy text-white text-xs font-semibold hover:bg-ame-navyHover transition">
                                    <i class="fa-solid fa-download mr-1.5"></i> Export School Report
                                </button>
                            </div>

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

                            <div id="report-financial-card" class="p-5 rounded-xl border border-slate-200 bg-slate-50/50 flex flex-col justify-between">
                                <div>
                                    <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-amber-50 text-amber-800 border border-amber-200">Section 9.3 • Authorised</span>
                                    <h3 class="font-heading font-bold text-sm text-ame-navy mt-2">Income, Expenditure & Levy Ledger</h3>
                                    <p class="text-xs text-slate-600 mt-1">Audited financial statements, Standard Bank reconciliation, and school levy collection rates.</p>
                                </div>
                                <button onclick="showToast('Exported Financial Audit Statement (XLSX).', 'success')" class="mt-4 w-full py-2 rounded-lg bg-ame-navy text-white text-xs font-semibold hover:bg-ame-navyHover transition">
                                    <i class="fa-solid fa-file-excel mr-1.5"></i> Export Financial Ledger
                                </button>
                            </div>
                        </div>
                    </div>
                    <?php if ($currentUser['is_admin'] || in_array($currentUser['role_code'], ['PRINCIPAL', 'BURSAR'], true)): ?>
                        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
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
                        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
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
                                    <button type="button" onclick="printSchoolOverview()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Print / Save PDF</button>
                                </div>
                            </div>
                            <div id="school-overview-result" class="mt-4" aria-live="polite">
                                <p class="rounded-lg bg-slate-50 p-4 text-xs text-slate-500">Choose a year and term, then generate the school overview.</p>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if (in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                        <div class="rounded-xl border border-slate-200 bg-white shadow-card overflow-hidden">
                            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                                <div><h3 class="font-heading text-sm font-bold text-ame-navy">Class lists and assessment marks</h3><p class="mt-1 text-xs text-slate-500">Each student appears once. Select a student to expand their assessment history.</p></div>
                                <?php if ($currentUser['is_admin']): ?><select id="hierarchy-class-school" onchange="loadHierarchyClassData()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="ALL">All schools</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select><?php endif; ?>
                            </div>
                            <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-[11px] uppercase text-slate-500"><tr><th class="px-4 py-3">Teacher(s)</th><th class="px-4 py-3">Subject(s)</th><th class="px-4 py-3">Class(es)</th><th class="px-4 py-3">Student / history</th><th class="px-4 py-3">Assessments</th><th class="px-4 py-3 text-right">Latest mark</th></tr></thead><tbody id="hierarchy-class-body" class="divide-y divide-slate-100"><tr><td colspan="6" class="px-4 py-4 text-slate-500">Loading class records…</td></tr></tbody></table></div>
                        </div>
                    <?php endif; ?>
                    <?php if ($currentUser['is_admin'] || in_array($currentUser['role_code'], ['PRINCIPAL', 'SECRETARY'], true)): ?>
                        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-card">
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
                    <div class="rounded-xl border border-slate-200 bg-white shadow-card overflow-hidden">
                        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                            <div><h3 class="font-heading text-sm font-bold text-ame-navy">Term report cards and promotion register</h3><p class="mt-1 text-xs text-slate-500">Subject averages, class rank, descriptors, and principal approval.</p></div>
                            <div class="flex flex-wrap items-center gap-2">
                                <input id="report-card-year" type="number" min="2000" max="2100" value="2026" class="rounded-md border border-slate-300 px-3 py-2 text-xs">
                                <select id="report-card-term" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="1">Term 1</option><option value="2">Term 2</option><option value="3">Term 3</option></select>
                                <?php if ($currentUser['is_admin']): ?><select id="report-card-school" onchange="loadReportCards()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"><option value="ALL">All schools</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo htmlspecialchars($managedSchool['code'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select><?php endif; ?>
                                <button type="button" onclick="loadReportCards()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700">Load cards</button>
                                <?php if (in_array($currentUser['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL'], true)): ?><button type="button" onclick="approveAllReportCards()" class="rounded-md bg-ame-green px-3 py-2 text-xs font-semibold text-white">Approve class cards</button><?php endif; ?>
                            </div>
                        </div>
                        <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-[11px] uppercase text-slate-500"><tr><th class="px-4 py-3">Student</th><th class="px-4 py-3">Class</th><th class="px-4 py-3 text-right">Average</th><th class="px-4 py-3 text-right">Rank</th><th class="px-4 py-3">Grade</th><th class="px-4 py-3">Promotion</th><?php if (!$currentUser['is_admin']): ?><th class="px-4 py-3 text-right">Action</th><?php endif; ?></tr></thead><tbody id="report-cards-body" class="divide-y divide-slate-100"><tr><td colspan="<?php echo $currentUser['is_admin'] ? '6' : '7'; ?>" class="px-4 py-4 text-slate-500">Select a term and load report cards.</td></tr></tbody></table></div>
                    </div>
                </section>

                <!-- ========================================================= -->
                <!-- TAB 9: DOCUMENT REPOSITORY                                -->
                <!-- ========================================================= -->
                <section id="view-documents" class="view-section hidden space-y-5">
                    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-card flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h2 class="font-heading font-bold text-lg text-ame-navy">Controlled Document Repository</h2>
                            <p class="text-xs text-slate-500">Search titles, categories and tags; check expiry dates and verification status. Images are optimized before storage. Document text OCR is not enabled yet.</p>
                        </div>
                        <button type="button" onclick="toggleDocumentUpload()" class="px-4 py-2 rounded-lg bg-ame-green text-white text-xs font-semibold hover:bg-ame-greenHover transition">
                            <i class="fa-solid fa-cloud-arrow-up mr-1.5"></i> Upload Document
                        </button>
                    </div>

                    <form id="document-upload-form" onsubmit="uploadDocument(event)" class="hidden rounded-xl border border-emerald-200 bg-white p-5 shadow-card">
                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <?php if ($currentUser['is_admin']): ?>
                                <label class="text-xs font-semibold text-slate-700">School<select name="school_id" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="">Select school</option><?php foreach ($managedSchools as $managedSchool): ?><option value="<?php echo (int) $managedSchool['id']; ?>"><?php echo htmlspecialchars($managedSchool['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></label>
                            <?php endif; ?>
                            <label class="text-xs font-semibold text-slate-700">Document title<input name="title" maxlength="255" required placeholder="e.g. Child Safeguarding Policy" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                            <label class="text-xs font-semibold text-slate-700">Category<select name="category" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option>Policy</option><option>Governance</option><option>Foundation</option><option>Infrastructure</option><option>School Report</option><option>School Information</option><?php if (in_array($currentUser['role_code'], ['SYSTEM_ADMIN', 'PRINCIPAL', 'BURSAR'], true)): ?><option>Financial</option><?php endif; ?><?php if ($currentUser['is_admin']): ?><option>Vacancy Declaration</option><option>Teacher Transfer</option><?php endif; ?></select></label>
                            <label class="text-xs font-semibold text-slate-700">Search tags (comma-separated)<input name="tags" maxlength="500" placeholder="school report, term 2, 2026" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                            <label class="text-xs font-semibold text-slate-700">Expiry date (optional)<input name="expires_on" type="date" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2"></label>
                            <label class="text-xs font-semibold text-slate-700 sm:col-span-2 lg:col-span-1">PDF, Word document, or image (max 10 MB)<input id="document-upload-file" name="document" type="file" accept=".pdf,.docx,.jpg,.jpeg,.png,.webp,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document,image/jpeg,image/png,image/webp" required onchange="prepareDocumentFile(event)" class="mt-1 block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"></label>
                        </div>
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
                                    <select id="active-teacher-subject" onchange="changeActiveTeacherSubject(this.value)" class="mt-1 min-w-44 rounded-md border border-emerald-300 bg-white px-2 py-1 text-sm font-bold text-ame-navy"></select>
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
                                <select id="class-list-subject" onchange="changeActiveTeacherSubject(this.value); loadTeacherClassList(); loadAttendanceClasses()" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-xs"></select>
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
                                <label class="text-xs font-semibold text-slate-700">Teaching subject<select id="attendance-subject" onchange="changeActiveTeacherSubject(this.value); loadAttendanceClasses()" class="mt-1 block min-w-40 rounded-md border border-slate-300 bg-white px-3 py-2"></select></label>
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
                            <div class="mt-3 overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-[11px] uppercase text-slate-500"><tr><th class="px-3 py-2">Student</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Note</th></tr></thead><tbody id="class-attendance-body" class="divide-y divide-slate-100"><tr><td colspan="3" class="px-3 py-3 text-slate-500">Select a class and attendance date.</td></tr></tbody></table></div>
                        </div>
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
                        <?php if ($currentUser['is_admin']): ?>
                            <form id="timetable-entry-form" onsubmit="saveTimetableEntry(event)" class="rounded-xl border border-sky-200 bg-white p-5 shadow-card">
                                <h3 id="timetable-form-title" class="font-heading text-sm font-bold text-ame-navy">Add weekly period</h3>
                                <input id="timetable-entry-id" name="entry_id" type="hidden" value="0">
                                <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                    <label class="text-xs font-semibold text-slate-700">Teacher<select id="timetable-teacher" name="staff_member_id" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2"><option value="">Choose school first</option></select></label>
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
        const appUrl = path => `${APP_BASE_PATH}/${String(path).replace(/^\/+/, '')}`;
        const SCHOOLS = <?php echo json_encode($dashboardData['schools'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES); ?>;

        const ADDITIONAL_MAP_LOCATIONS = <?php echo json_encode($dashboardData['mapLocations'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES); ?>;

        const DISPUTED_SCHOOLS = <?php echo json_encode($dashboardData['disputedSchools'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES); ?>;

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
            return ['id' => (int) $school['id'], 'code' => $school['code'], 'name' => $school['name']];
        }, $managedSchools), JSON_UNESCAPED_SLASHES); ?>;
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
        let enrolmentChart = null;
        let levyChart = null;
        let mapInstance = null;
        let mapMarkers = { primary: [], high: [], disputed: [], clinics: [], police: [] };
        let mapBaseLayers = { street: null, satellite: null };
        let activeMapBaseLayer = 'street';
        let schoolProfileRequestId = 0;
        let SCHOOL_SERVICES = [];
        let FACILITY_DATA = [];
        let ACTIVE_TEACHER_SUBJECT = <?php echo json_encode($teacherProfile['subject'] ?? '', JSON_UNESCAPED_UNICODE); ?>;
        let TEACHER_ADDITIONAL_SUBJECTS = <?php echo json_encode(is_array(json_decode($teacherProfile['additional_subjects'] ?? '[]', true)) ? json_decode($teacherProfile['additional_subjects'] ?? '[]', true) : [], JSON_UNESCAPED_UNICODE); ?>;
        let TEACHER_SUBJECTS = <?php echo json_encode(array_values(array_unique(array_filter(array_merge([$teacherProfile['subject'] ?? ''], is_array(json_decode($teacherProfile['additional_subjects'] ?? '[]', true)) ? json_decode($teacherProfile['additional_subjects'] ?? '[]', true) : []))))); ?>;

        // 3. INITIALIZE ON LOAD
        window.onload = function () {
            initCharts();
            applyRBACAndFilters();
            initializeTeacherSubjects();
            loadEarlyWarnings();
            initializeFinancePeriod();
            toggleFinancePeriodInputs();
            loadFinanceReport();
            if (CURRENT_USER.roleCode === 'BURSAR') loadBursarReceiptHistory();
            loadDocumentsRepository();
            loadStudentsData();
            loadStaffData();
            if (['SYSTEM_ADMIN', 'PRINCIPAL', 'SECRETARY', 'TEACHER'].includes(CURRENT_USER.roleCode)) {
                loadSchoolMeetings();
                initializeSchoolMeetingForm();
            }
            initializeTeacherSubjects();
            loadClassReports();
            loadAuditEvents();
            if (CURRENT_USER.canManageUsers) loadManagedUsers();
            if (CURRENT_USER.roleCode === 'TEACHER') {
                addStudentMarkRow();
            }
            updateLocationEditorVisibility();
            loadSelectedSchoolLocation();
            if (window.location.hash === '#users' && CURRENT_USER.canManageUsers) switchTab('users');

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
                system_admin: ['dashboard', 'gis', 'schools', 'students', 'staff', 'finance', 'meetings', 'infrastructure', 'discipline', 'timetable', 'reports', 'documents', 'audit', 'users'],
                principal: ['dashboard', 'gis', 'schools', 'students', 'staff', 'finance', 'meetings', 'infrastructure', 'discipline', 'timetable', 'reports', 'documents', 'audit', 'users'],
                bursar: ['dashboard', 'finance', 'reports', 'documents'],
                secretary: ['dashboard', 'schools', 'students', 'meetings', 'staff', 'reports', 'documents'],
                teacher: ['dashboard', 'my-class', 'class-list', 'attendance', 'discipline', 'timetable', 'meetings', 'documents']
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
            document.getElementById('kpi-infrastructure-card').classList.toggle('hidden', !['system_admin', 'principal'].includes(currentRole));
            document.getElementById('chart-enrolment-wrapper').classList.toggle('hidden', currentRole === 'bursar');
            document.getElementById('dashboard-registry-panel').classList.toggle('hidden', currentRole === 'bursar');

            // Toggle Financial UI (Section 6.1 & 12)
            document.getElementById('nav-finance').classList.toggle('hidden', !hasFinance);
            document.getElementById('kpi-finance-card').classList.toggle('hidden', !hasFinance);
            document.getElementById('chart-levy-wrapper').classList.toggle('hidden', !hasFinance);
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
        let classAttendanceRequestId = 0;

        function initializeTeacherSubjects() {
            if (currentRole !== 'teacher') return;
            const options = TEACHER_SUBJECTS.length ? TEACHER_SUBJECTS : [ACTIVE_TEACHER_SUBJECT].filter(Boolean);
            if (!options.length) options.push('Subject not set');
            if (!ACTIVE_TEACHER_SUBJECT) ACTIVE_TEACHER_SUBJECT = options[0];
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
                TEACHER_SUBJECTS = [...new Set([ACTIVE_TEACHER_SUBJECT, ...TEACHER_ADDITIONAL_SUBJECTS].filter(Boolean))];
                initializeTeacherSubjects();
                if (status) status.textContent = result.message;
            } catch (error) {
                if (status) status.textContent = error.message;
            }
        }

        function changeActiveTeacherSubject(subject) {
            if (!subject) return;
            ACTIVE_TEACHER_SUBJECT = subject;
            clearSelectedStudentHistory();
            const search = document.getElementById('student-roster-search');
            if (search) search.value = '';
            ['active-teacher-subject', 'class-list-subject', 'attendance-subject'].forEach(id => {
                const select = document.getElementById(id);
                if (select) select.value = subject;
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
                    addStudentMarkRow();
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
            const params = new URLSearchParams({
                type: 'enrolment', format: 'csv',
                year: document.getElementById('enrolment-year-filter').value,
                term: document.getElementById('enrolment-term-filter').value,
                school: CURRENT_USER.isAdmin
                    ? (document.getElementById('student-school-filter')?.value || 'ALL')
                    : CURRENT_USER.schoolCode
            });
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
            const levyPct = levyExp > 0 ? ((levyCol / levyExp) * 100).toFixed(1) : '0.0';

            document.getElementById('kpi-enrolment').textContent = enrolment.toLocaleString();
            document.getElementById('kpi-teachers').textContent = teachers.toLocaleString();
            document.getElementById('kpi-classrooms-badge').textContent = `${classrooms} Classrooms`;

            if (currentSchoolFilter === 'ALL') {
                document.getElementById('dash-heading').textContent = 'AME Schools Board School Overview';
                document.getElementById('kpi-enrolment-foot').textContent = 'Across all registered AME institutions';
                const ratio = teachers > 0 ? `${Math.round(enrolment / teachers)}:1 Avg Ratio` : 'N/A Avg Ratio';
                document.getElementById('kpi-ratio-badge').textContent = ratio;
                document.getElementById('kpi-infra-val').textContent = 'Live';
                document.getElementById('kpi-infra-foot').textContent = 'Registered facilities across active schools';
            } else {
                const s = scoped[0] || SCHOOLS.find(school => school.code === CURRENT_USER.schoolCode);
                if (!s) return;
                document.getElementById('dash-heading').textContent = `${s.name} — School Overview`;
                document.getElementById('kpi-enrolment-foot').textContent = `${s.region} Region • ${s.inkhundla} Inkhundla`;
                document.getElementById('kpi-ratio-badge').textContent = `${s.ratio} Ratio`;
                document.getElementById('kpi-infra-val').textContent = 'Live';
                document.getElementById('kpi-infra-foot').textContent = `${s.setting} • Code: ${s.code}`;
            }

            // Financial KPI
            document.getElementById('kpi-levy-val').textContent = `E${levyCol.toLocaleString()}`;
            document.getElementById('kpi-levy-pct').textContent = `${levyPct}%`;
            document.getElementById('kpi-levy-target').textContent = `Target: E${levyExp.toLocaleString()}`;
            document.getElementById('kpi-levy-bar').style.width = `${Math.min(100, levyPct)}%`;

            // Update Chart Highlights
            if (enrolmentChart) {
                enrolmentChart.data.datasets[0].backgroundColor = SCHOOLS.map(s =>
                    (currentSchoolFilter === 'ALL' || s.id === currentSchoolFilter) ? '#0B5D3B' : 'rgba(11, 93, 59, 0.18)'
                );
                enrolmentChart.update();
            }
            if (levyChart) {
                levyChart.data.datasets[0].data = SCHOOLS.map(s => s.levyCollected);
                levyChart.data.datasets[0].backgroundColor = SCHOOLS.map(s =>
                    (currentSchoolFilter === 'ALL' || s.id === currentSchoolFilter) ? '#0A2540' : 'rgba(10, 37, 64, 0.18)'
                );
                levyChart.update();
            }
        }

        function initCharts() {
            const ctx1 = document.getElementById('enrolmentChart').getContext('2d');
            enrolmentChart = new Chart(ctx1, {
                type: 'bar',
                data: {
                    labels: SCHOOLS.map(s => s.name.replace(' AME ', ' ')),
                    datasets: [
                        {
                            label: 'Enrolled Learners (2026)',
                            data: SCHOOLS.map(s => s.enrolment),
                            backgroundColor: '#0B5D3B',
                            borderRadius: 5,
                            barPercentage: 0.65
                        },
                        {
                            label: 'Classroom Capacity (35/room)',
                            data: SCHOOLS.map(s => s.classrooms * 35),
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
                    labels: SCHOOLS.map(s => s.name.replace(' AME ', ' ').replace(' Primary', '').replace(' School', '')),
                    datasets: [
                        {
                            label: 'Collected (E)',
                            data: SCHOOLS.map(s => s.levyCollected),
                            backgroundColor: '#0A2540',
                            borderRadius: 4
                        },
                        {
                            label: 'Target (E)',
                            data: SCHOOLS.map(s => s.levyExpected),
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
            const regionVal = document.getElementById('region-filter').value;
            const query = document.getElementById('school-search-input').value.toLowerCase();

            // Combine 8 active schools + 3 disputed schools if viewing ALL schools
            let pool = currentSchoolFilter === 'ALL' ? [...SCHOOLS, ...DISPUTED_SCHOOLS] : getScopedSchools();

            pool = pool.filter(s => {
                const matchRegion = (regionVal === 'ALL' || s.region === regionVal);
                const matchQuery = s.name.toLowerCase().includes(query) || s.inkhundla.toLowerCase().includes(query) || s.code.toLowerCase().includes(query);
                return matchRegion && matchQuery;
            });

            tbody.innerHTML = pool.map(s => {
                const isDisputed = s.status === 'Disputed';
                const statusBadge = isDisputed
                    ? `<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-rose-50 text-rose-700 border border-rose-200"><i class="fa-solid fa-triangle-exclamation text-[9px]"></i> Disputed Land</span>`
                    : `<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-50 text-ame-green border border-emerald-200"><i class="fa-solid fa-circle-check text-[9px]"></i> Active</span>`;

                return `
                    <tr class="hover:bg-slate-50 transition">
                        <td class="py-3.5 px-4">
                            <div class="font-bold text-ame-navy">${s.name}</div>
                            <div class="text-[11px] font-mono text-slate-400">${s.code} • ${s.setting}</div>
                        </td>
                        <td class="py-3.5 px-4">
                            <div class="font-medium text-slate-800">${s.region}</div>
                            <div class="text-[11px] text-slate-400">${s.inkhundla}</div>
                        </td>
                        <td class="py-3.5 px-4 text-right font-bold tabular-nums">${isDisputed ? '—' : s.enrolment.toLocaleString()}</td>
                        <td class="py-3.5 px-4 text-right tabular-nums">${isDisputed ? '—' : s.teachers}</td>
                        <td class="py-3.5 px-4 text-right tabular-nums">${isDisputed ? '—' : s.classrooms}</td>
                        <td class="py-3.5 px-4 text-center font-mono">${s.ratio}</td>
                        <td class="py-3.5 px-4">
                            ${statusBadge}
                            <div class="text-[10px] text-slate-400 mt-0.5">${s.landStatus}</div>
                        </td>
                        <td class="py-3.5 px-4 text-right">
                            <button onclick="openSchoolModal('${s.id}')" class="px-2.5 py-1 rounded-md border border-slate-200 bg-white text-ame-navy font-semibold text-[11px] hover:bg-slate-100">
                                View Profile
                            </button>
                        </td>
                    </tr>
                `;
            }).join('');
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
            const selectedSchoolLevel = getSelectedStudentSchoolLevel();
            const levelFilter = selectedSchoolLevel === 'ALL'
                ? (document.getElementById('student-level-filter')?.value || 'ALL')
                : selectedSchoolLevel;
            const gradeFilter = document.getElementById('student-grade-filter')?.value || 'ALL';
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
                    const matchGrade = gradeFilter === 'ALL' || gradeInfo.filterKey === gradeFilter;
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
            const selected = filter.value || 'ALL';
            const schoolLevel = getSelectedStudentSchoolLevel();
            const levelFilter = document.getElementById('student-level-filter');
            const selectedLevel = schoolLevel === 'ALL' ? (levelFilter?.value || 'ALL') : schoolLevel;
            const levels = selectedLevel === 'ALL' ? ['Primary', 'High'] : [selectedLevel];
            const grades = [];
            if (levels.includes('Primary')) {
                grades.push(...Array.from({ length: 7 }, (_, index) => ({ value: `Primary:${index + 1}`, label: `Grade ${index + 1}` })));
            }
            if (levels.includes('High')) {
                grades.push(...Array.from({ length: 5 }, (_, index) => ({ value: `High:${index + 1}`, label: `Form ${index + 1}` })));
            }
            const hasOtherGrades = STUDENTS_DATA.some(student => {
                const info = getStudentGradeInfo(student);
                return info.filterKey === 'OTHER' && (selectedLevel === 'ALL' || info.level === selectedLevel);
            });
            if (hasOtherGrades) grades.push({ value: 'OTHER', label: 'Other / unclassified' });
            const levelDescription = selectedLevel === 'Primary' ? 'grades' : (selectedLevel === 'High' ? 'forms' : 'grades / forms');
            const gradeFilter = document.getElementById('student-grade-filter');
            if (gradeFilter) {
                gradeFilter.setAttribute('aria-label', selectedLevel === 'Primary' ? 'Filter by grade' : (selectedLevel === 'High' ? 'Filter by form' : 'Filter by grade or form'));
            }
            if (levelFilter) levelFilter.classList.toggle('hidden', schoolLevel !== 'ALL');
            filter.innerHTML = `<option value="ALL">All ${levelDescription}</option>` + grades.map(grade => `<option value="${grade.value}">${grade.label}</option>`).join('');
            filter.value = grades.some(grade => grade.value === selected) ? selected : 'ALL';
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
            const params = new URLSearchParams({
                year: document.getElementById('enrolment-year-filter').value,
                term: document.getElementById('enrolment-term-filter').value,
                school: CURRENT_USER.isAdmin && studentSchool ? studentSchool.value : (CURRENT_USER.isAdmin ? getReportSchoolCode() : CURRENT_USER.schoolCode)
            });
            const tbody = document.getElementById('students-table-body');
            if (!tbody) return;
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
            } catch (error) {
                SCHOOL_MEETINGS_DATA = [];
                const message = error instanceof Error ? error.message : 'School meetings could not be loaded.';
                body.innerHTML = `<tr><td colspan="${columnCount}" class="px-4 py-5 text-rose-700">${escapeHTML(message)}</td></tr>`;
                summary.textContent = 'School meetings could not be loaded.';
                if (teacherFeed && teacherSummary) {
                    teacherSummary.textContent = 'Staff meetings could not be loaded.';
                    teacherFeed.innerHTML = `<div class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700">${escapeHTML(message)}</div>`;
                }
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

        function openBulkStudentImport() {
            document.getElementById('bulk-student-import-panel')?.classList.remove('hidden');
            document.getElementById('bulk-student-import-panel')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        async function previewBulkStudents(event) {
            const file = event.target.files?.[0];
            const status = document.getElementById('bulk-student-status');
            const preview = document.getElementById('bulk-student-preview');
            pendingBulkStudents = [];
            if (!file) return;
            status.textContent = `Reading ${file.name}…`;
            try {
                const extension = file.name.split('.').pop()?.toLowerCase();
                if (extension === 'csv' || extension === 'txt') {
                    const text = await file.text();
                    const lines = text.replace(/^\uFEFF/, '').split(/\r?\n/).filter(line => line.trim());
                    const firstLine = (lines[0] || '').toLowerCase();
                    const start = /student|number|name|grade|class/.test(firstLine) ? 1 : 0;
                    pendingBulkStudents = lines.slice(start).map(line => {
                        const columns = line.split(/[,;\t]/).map(value => value.trim().replace(/^"|"$/g, ''));
                        return { student_number: columns[0] || '', first_name: columns[1] || '', last_name: columns[2] || '', grade_or_class: columns[3] || '', student_name: columns.length === 3 ? columns[1] : '' };
                    }).filter(row => row.student_number || row.student_name);
                } else if (extension === 'xls' || extension === 'xlsx') {
                    if (!window.XLSX) throw new Error('Excel import library could not be loaded.');
                    const workbook = XLSX.read(await file.arrayBuffer(), { type: 'array' });
                    const rows = XLSX.utils.sheet_to_json(workbook.Sheets[workbook.SheetNames[0]], { defval: '' });
                    pendingBulkStudents = rows.map(row => {
                        const keys = Object.keys(row);
                        const getValue = names => { const key = keys.find(candidate => names.includes(candidate.toLowerCase().replace(/[_\s]/g, '')) || names.includes(candidate.toLowerCase())); return key ? String(row[key]).trim() : ''; };
                        return {
                            student_number: getValue(['studentnumber', 'student number', 'admissionnumber', 'admission number', 'number', 'id']),
                            first_name: getValue(['firstname', 'first name']),
                            last_name: getValue(['lastname', 'last name', 'surname']),
                            grade_or_class: getValue(['grade', 'grade form', 'grade or form', 'class', 'class name']),
                            student_name: getValue(['studentname', 'student name', 'name'])
                        };
                    }).filter(row => row.student_number || row.student_name);
                } else {
                    throw new Error('Choose CSV, TXT, XLS, or XLSX.');
                }
                if (!pendingBulkStudents.length) throw new Error('No valid learner rows were found.');
                preview.innerHTML = pendingBulkStudents.map(row => `<tr><td class="p-2">${escapeHTML(row.student_number || 'Generated on import')}</td><td class="p-2">${escapeHTML(row.first_name || '—')}</td><td class="p-2 font-semibold">${escapeHTML(row.last_name || row.student_name || '—')}</td><td class="p-2">${escapeHTML(row.grade_or_class || '—')}</td></tr>`).join('');
                status.textContent = `${pendingBulkStudents.length} learner(s) ready to import. Review and confirm.`;
            } catch (error) {
                pendingBulkStudents = [];
                status.textContent = error.message;
                status.className = 'mt-3 text-xs text-rose-700';
            }
        }

        async function confirmBulkStudentImport() {
            if (!pendingBulkStudents.length) {
                showToast('Preview a valid learner file before importing.', 'error');
                return;
            }
            const status = document.getElementById('bulk-student-status');
            const data = new FormData();
            data.append('action', 'bulk_import');
            data.append('year', document.getElementById('enrolment-year-filter')?.value || '2026');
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

        function formatStaffCountdown(countdown) {
            if (countdown.overdue) return `Past due by ${countdown.days} day${countdown.days === 1 ? '' : 's'}`;
            if (countdown.dueToday) return 'Due today';
            const remaining = [];
            if (countdown.months) remaining.push(`${countdown.months} month${countdown.months === 1 ? '' : 's'}`);
            if (countdown.days) remaining.push(`${countdown.days} day${countdown.days === 1 ? '' : 's'}`);
            return `${remaining.join(', ')} left`;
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

            reminders.sort((a, b) => a.date.localeCompare(b.date) || `${a.staff.lastName} ${a.staff.firstName}`.localeCompare(`${b.staff.lastName} ${b.staff.firstName}`));
            const missingNotice = missingDates
                ? `<div class="rounded-lg border border-sky-200 bg-sky-50 px-3 py-2.5 text-xs text-sky-900">${missingDates} active teacher record${missingDates === 1 ? ' needs' : 's need'} a contract type and valid end or retirement date. Set it in the Staff Directory.</div>`
                : '';
            const reminderList = reminders.length
                ? reminders.map(item => {
                    const urgent = item.countdown.overdue || item.countdown.dueToday || (item.countdown.months === 0 && item.countdown.days <= 30);
                    const borderClass = urgent ? 'border-rose-200 bg-rose-50' : 'border-amber-200 bg-amber-50';
                    const colorClass = urgent ? 'text-rose-800' : 'text-amber-900';
                    const label = item.type === 'Temporary contract' ? 'Contract ends' : 'Retirement date';
                    const dateLabel = new Date(`${item.date}T00:00:00`).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
                    return `<article class="rounded-lg border ${borderClass} px-3 py-2.5"><div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1"><div class="text-xs font-bold ${colorClass}">${escapeHTML(item.staff.firstName)} ${escapeHTML(item.staff.lastName)} <span class="font-medium">· ${escapeHTML(item.type)}</span></div><div class="text-xs font-bold ${colorClass}">${escapeHTML(formatStaffCountdown(item.countdown))}</div></div><div class="mt-1 text-[11px] text-slate-600">${escapeHTML(item.staff.schoolName)} · ${label}: ${escapeHTML(dateLabel)}</div></article>`;
                }).join('')
                : '<p class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-xs text-emerald-800">No temporary contract deadlines or permanent-teacher retirements within the reminder period.</p>';
            container.innerHTML = `${missingNotice}${reminderList}`;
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
            const blob = new Blob(['\uFEFF', csv], { type: 'text/csv;charset=utf-8;' });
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
                            <span class="text-[10px] text-slate-500">${doc.verified_by_name ? `Verified by ${escapeHTML(doc.verified_by_name)} on ${escapeHTML(String(doc.verified_at || '').slice(0, 10))} · ` : ''}Added ${escapeHTML(String(doc.created_at || '').slice(0, 10))}</span>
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
            const school = [...SCHOOLS, ...DISPUTED_SCHOOLS].find(s => s.id === schoolId);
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
            const content = '\uFEFF' + rows.map(row => row.map(escapeCsv).join(',')).join('\r\n');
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

            mapInstance = L.map('eswatini-map').setView([-26.5225, 31.4659], 8);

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
            SCHOOLS.forEach(s => {
                const isHigh = s.level === 'High';
                const color = isHigh ? '#0A2540' : '#0B5D3B';
                const icon = L.divIcon({
                    className: 'custom-pin',
                    html: `<div style="background:${color}; width:16px; height:16px; border-radius:50%; border:3px solid #C59B27; box-shadow:0 2px 6px rgba(0,0,0,0.35);"></div>`,
                    iconSize: [16, 16],
                    iconAnchor: [8, 8]
                });
                const marker = L.marker([s.lat, s.lng], { icon }).addTo(mapInstance);
                marker.bindPopup(`<strong>${s.name}</strong><br>${s.region} • ${s.enrolment} Learners`);
                marker.on('click', () => populateMapTelemetry(s));
                marker.schoolCode = s.code;

                if (isHigh) mapMarkers.high.push(marker);
                else mapMarkers.primary.push(marker);
            });

            ADDITIONAL_MAP_LOCATIONS.forEach(location => {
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

            // Plot Disputed Sites
            DISPUTED_SCHOOLS.forEach(s => {
                const icon = L.divIcon({
                    className: 'custom-pin',
                    html: `<div style="background:#DC2626; width:15px; height:15px; border-radius:50%; border:2px solid #FFFFFF; box-shadow:0 2px 6px rgba(0,0,0,0.35);"></div>`,
                    iconSize: [15, 15],
                    iconAnchor: [7, 7]
                });
                const marker = L.marker([s.lat, s.lng], { icon }).addTo(mapInstance);
                marker.bindPopup(`<strong style="color:#DC2626;">${s.name}</strong><br>Disputed Land Site`);
                marker.on('click', () => populateMapTelemetry(s));
                marker.schoolCode = s.code;
                mapMarkers.disputed.push(marker);
            });

            mapInstance.on('click', event => {
                if (currentRole !== 'system_admin') return;
                const latitude = event.latlng.lat.toFixed(7);
                const longitude = event.latlng.lng.toFixed(7);
                document.getElementById('location-latitude').value = latitude;
                document.getElementById('location-longitude').value = longitude;
                document.getElementById('location-editor-status').textContent = 'Map position selected. Save to apply it to the selected school.';
                const serviceForm = document.getElementById('school-service-form');
                if (serviceForm) {
                    serviceForm.elements.latitude.value = latitude;
                    serviceForm.elements.longitude.value = longitude;
                    document.getElementById('school-service-status').textContent = 'Map coordinates filled. Add verified service details before saving.';
                }
            });
            loadSchoolServices();
        }

        function updateLocationEditorVisibility() {
            const editor = document.getElementById('location-editor');
            if (editor) editor.classList.toggle('hidden', currentRole !== 'system_admin');
        }

        function getLocationRecord(code) {
            return [...SCHOOLS, ...DISPUTED_SCHOOLS, ...ADDITIONAL_MAP_LOCATIONS].find(school => school.code === code);
        }

        function loadSelectedSchoolLocation() {
            const code = document.getElementById('location-school-select').value;
            const school = getLocationRecord(code);
            if (!school) return;
            document.getElementById('location-latitude').value = school.lat;
            document.getElementById('location-longitude').value = school.lng;
            document.getElementById('location-editor-status').textContent = 'Click the map to replace these coordinates, or edit the fields.';
        }

        async function saveSchoolLocation() {
            if (currentRole !== 'system_admin') {
                showToast('Only the System Administrator can update school locations.', 'error');
                return;
            }

            const schoolCode = document.getElementById('location-school-select').value;
            const latitudeValue = document.getElementById('location-latitude').value.trim();
            const longitudeValue = document.getElementById('location-longitude').value.trim();
            const latitude = Number(latitudeValue);
            const longitude = Number(longitudeValue);
            const status = document.getElementById('location-editor-status');
            if (!latitudeValue || !longitudeValue || !Number.isFinite(latitude) || latitude < -90 || latitude > 90 || !Number.isFinite(longitude) || longitude < -180 || longitude > 180) {
                status.textContent = 'Enter a latitude from -90 to 90 and longitude from -180 to 180.';
                return;
            }

            const body = new URLSearchParams({ school_code: schoolCode, latitude: String(latitude), longitude: String(longitude), actor_role: currentRole });
            status.textContent = 'Saving location...';
            try {
                const response = await fetch('api/location.php', {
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
                }
                mapMarkers.primary.concat(mapMarkers.high, mapMarkers.disputed)
                    .filter(marker => marker.schoolCode === schoolCode)
                    .forEach(marker => marker.setLatLng([result.latitude, result.longitude]));
                status.textContent = `Saved: ${result.latitude.toFixed(7)}, ${result.longitude.toFixed(7)}`;
                logAuditEvent('System Administrator', result.school, 'GIS / Map', 'Updated school coordinates');
                showToast('School location saved.', 'success');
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
            const showDisputed = document.getElementById('layer-disputed')?.checked !== false;
            const showClinics = document.getElementById('layer-clinics')?.checked !== false;
            const showPolice = document.getElementById('layer-police')?.checked !== false;

            mapMarkers.primary.forEach(m => showPrimary ? m.addTo(mapInstance) : mapInstance.removeLayer(m));
            mapMarkers.high.forEach(m => showHigh ? m.addTo(mapInstance) : mapInstance.removeLayer(m));
            mapMarkers.disputed.forEach(m => showDisputed ? m.addTo(mapInstance) : mapInstance.removeLayer(m));
            mapMarkers.clinics.forEach(m => showClinics ? m.addTo(mapInstance) : mapInstance.removeLayer(m));
            mapMarkers.police.forEach(m => showPolice ? m.addTo(mapInstance) : mapInstance.removeLayer(m));
        }

        function populateMapTelemetry(s) {
            const isDisputed = s.status === 'Disputed';
            document.getElementById('map-telemetry-panel').innerHTML = `
                <div class="p-4 rounded-xl bg-white border ${isDisputed ? 'border-rose-200' : 'border-emerald-200'} shadow-xs space-y-2.5">
                    <div class="flex items-center justify-between">
                        <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded ${isDisputed ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-ame-green'}">${s.code}</span>
                        <span class="text-[11px] font-semibold text-slate-500">${s.region} Region</span>
                    </div>
                    <h4 class="font-heading font-bold text-sm text-ame-navy">${s.name}</h4>
                    <div class="grid grid-cols-2 gap-2 text-[11px] pt-1">
                        <div><span class="text-slate-400 block">Inkhundla</span><strong class="text-slate-800">${s.inkhundla}</strong></div>
                        <div><span class="text-slate-400 block">Enrolment</span><strong class="text-slate-800">${isDisputed ? 'Pending' : s.enrolment + ' Learners'}</strong></div>
                        <div><span class="text-slate-400 block">Latitude</span><strong class="font-mono text-slate-700">${s.lat.toFixed(4)}° S</strong></div>
                        <div><span class="text-slate-400 block">Longitude</span><strong class="font-mono text-slate-700">${s.lng.toFixed(4)}° E</strong></div>
                    </div>
                    <div class="pt-2 border-t border-slate-100 text-[11px] text-slate-600">
                        ${s.infraNote}
                    </div>
                </div>
            `;
        }

        // 9. NAVIGATION, SEARCH & HELPERS
        function switchTab(tabId) {
            const roleTabs = {
                system_admin: ['dashboard', 'gis', 'schools', 'students', 'staff', 'finance', 'meetings', 'infrastructure', 'discipline', 'timetable', 'reports', 'documents', 'audit', 'users'],
                principal: ['dashboard', 'gis', 'schools', 'students', 'staff', 'finance', 'meetings', 'infrastructure', 'discipline', 'timetable', 'reports', 'documents', 'audit', 'users'],
                bursar: ['dashboard', 'finance', 'reports', 'documents'],
                secretary: ['dashboard', 'schools', 'students', 'meetings', 'staff', 'reports', 'documents'],
                teacher: ['dashboard', 'my-class', 'class-list', 'attendance', 'discipline', 'timetable', 'meetings', 'documents']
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
                dashboard: 'School overview',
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
                discipline: 'Disciplinary cases',
                timetable: CURRENT_USER.roleCode === 'TEACHER' ? 'My timetable' : 'Teacher timetable',
                reports: 'Reports & Analytics',
                documents: 'Document Repository',
                audit: 'Audit & Activity Logs'
                ,users: 'Manage users'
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
            if (tabId === 'finance') {
                renderFinanceLedger();
                loadFinanceReport();
                if (CURRENT_USER.isAdmin) loadAdminReceiptHistory();
            }
            if (tabId === 'reports') {
                loadReportsFinanceAnalytics();
                loadHierarchyClassData();
                loadReportCards();
                loadPrincipalCommandCenter();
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
                const canManage = CURRENT_USER.isAdmin;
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
            form.elements.staff_member_id.value = entry.staff_member_id;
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

        function closeFinanceMonthTransactions() {
            const modal = document.getElementById('finance-month-transactions-modal');
            if (!modal) return;
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            if (financeMonthTrigger && typeof financeMonthTrigger.focus === 'function') financeMonthTrigger.focus();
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
            let y = 15;
            const termLabel = report.term > 0 ? `Term ${report.term}` : 'Full year';
            const addPage = () => {
                pdf.addPage();
                y = 14;
                pdf.setFontSize(8);
                pdf.setFont(undefined, 'normal');
                pdf.text(`School financial report · ${report.school} · ${termLabel} ${report.year}`, margin, y);
                y += 8;
                drawHeaders();
            };
            const drawHeaders = () => {
                pdf.setFontSize(8);
                pdf.setFont(undefined, 'bold');
                headers.forEach((header, index) => pdf.text(header, columns[index].x, y));
                y += 5;
                pdf.setDrawColor(180);
                pdf.line(margin, y, pageWidth - margin, y);
                y += 4;
                pdf.setFont(undefined, 'normal');
            };
            const money = (currency, amount) => `${currency || 'SZL'} ${Number(amount || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

            pdf.setFontSize(16);
            pdf.setFont(undefined, 'bold');
            pdf.text('School Financial Transactions', margin, y);
            y += 7;
            pdf.setFontSize(9);
            pdf.setFont(undefined, 'normal');
            pdf.text(`School: ${report.school} · Period: ${termLabel} ${report.year} · Generated: ${new Date().toLocaleDateString()}`, margin, y);
            y += 6;
            pdf.text(`Money in: E${Number(report.income || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}    Money out: E${Number(report.expenditure || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}    Net: E${(Number(report.income || 0) - Number(report.expenditure || 0)).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}    Transactions: ${Number(report.count || 0)}`, margin, y);
            y += 9;
            drawHeaders();

            const rows = transactionRows;
            rows.forEach(row => {
                const values = [
                    String(row.transaction_date || 'Date not recorded'),
                    String(row.school || report.school),
                    row.transaction_type === 'income' ? 'Money in' : 'Money out',
                    String(row.category || 'Other'),
                    String(row.description || 'Description not recorded'),
                    money(row.currency, row.amount),
                    String(row.reference_number || '—')
                ];
                const wrapped = values.map((value, index) => pdf.splitTextToSize(value, columns[index].width));
                const rowHeight = Math.max(...wrapped.map(lines => lines.length)) * 4 + 3;
                if (y + rowHeight > pageHeight - 12) addPage();
                wrapped.forEach((lines, index) => pdf.text(lines, columns[index].x, y));
                y += rowHeight;
                pdf.setDrawColor(225);
                pdf.line(margin, y - 1, pageWidth - margin, y - 1);
            });
            if (rows.length === 0) {
                pdf.setFontSize(9);
                pdf.text('No financial transactions were recorded for this period.', margin, y);
            }

            const totalPages = pdf.internal.getNumberOfPages();
            for (let page = 1; page <= totalPages; page++) {
                pdf.setPage(page);
                pdf.setFontSize(8);
                pdf.setTextColor(100);
                pdf.text(`Page ${page} of ${totalPages}`, pageWidth - margin, pageHeight - 6, { align: 'right' });
            }
            const schoolSlug = String(report.school).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'school';
            pdf.save(`financial-transactions-${schoolSlug}-${report.year}-term-${report.term || 'all'}.pdf`);
            if (statusElement) statusElement.textContent = `PDF downloaded with ${rows.length.toLocaleString()} transaction${rows.length === 1 ? '' : 's'} for ${termLabel} ${report.year}.`;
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
                    <div class="flex flex-wrap items-start justify-between gap-2 border-b border-slate-200 pb-3">
                        <div><h4 class="font-heading text-lg font-bold text-ame-navy">${escapeHTML(report.school.name)}</h4>
                        <p class="text-xs text-slate-500">${escapeHTML(report.school.code)} · ${escapeHTML(report.school.category || 'School')} · ${escapeHTML(report.school.region || 'Region not recorded')} · ${escapeHTML(report.school.constituency || 'Inkhundla not recorded')}</p></div>
                        <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-700">Academic year ${escapeHTML(report.year)} · Term ${escapeHTML(report.term)}</span>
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

        function printSchoolOverview() {
            const report = document.getElementById('school-overview-result');
            if (!SCHOOL_OVERVIEW_DATA || !report) {
                showToast('Generate the school overview before printing.', 'error');
                return;
            }
            const printWindow = window.open('', '_blank');
            if (!printWindow) {
                showToast('Allow pop-ups to print or save this report as PDF.', 'error');
                return;
            }
            const title = `${SCHOOL_OVERVIEW_DATA.school.name} - School Overview`;
            printWindow.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>${escapeHTML(title)}</title><style>body{font-family:Arial,sans-serif;color:#172b3a;margin:24px;font-size:12px}h4{font-size:22px;margin:0 0 6px}h5{font-size:13px;margin:0;background:#f1f5f9;padding:9px}section{border:1px solid #cbd5e1;border-radius:6px;overflow:hidden;margin:12px 0;break-inside:avoid}p{line-height:1.5}table{width:100%;border-collapse:collapse}th,td{border-bottom:1px solid #e2e8f0;padding:7px;text-align:left}th{font-size:10px;text-transform:uppercase}td:nth-last-child(1){ }dl{display:grid;grid-template-columns:1fr auto;gap:8px 18px;padding:12px;margin:0}dt{color:#64748b}dd{margin:0;font-weight:bold;text-align:right}.grid{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}.lg\\\\:grid-cols-2{grid-template-columns:repeat(2,1fr)}.rounded-lg{border-radius:6px}.border{border:1px solid #cbd5e1}.p-3{padding:10px}.p-4{padding:14px}.text-slate-500{color:#64748b}.text-ame-navy{color:#17324d}.font-bold,.font-semibold{font-weight:bold}.text-lg{font-size:17px}.mt-1{margin-top:5px}.mb-2{margin-bottom:8px}@media print{body{margin:12mm}}</style></head><body><h1>${escapeHTML(title)}</h1>${report.innerHTML}</body></html>`);
            printWindow.document.close();
            printWindow.focus();
            window.setTimeout(() => printWindow.print(), 250);
        }

        let REPORT_CARD_DATA = [];

        async function loadReportCards() {
            const body = document.getElementById('report-cards-body');
            if (!body) return;
            const columnCount = CURRENT_USER.isAdmin ? 6 : 7;
            body.innerHTML = `<tr><td colspan="${columnCount}" class="px-4 py-4 text-slate-500">Loading report cards…</td></tr>`;
            try {
                const params = new URLSearchParams({
                    year: document.getElementById('report-card-year')?.value || '2026',
                    term: document.getElementById('report-card-term')?.value || '1'
                });
                if (CURRENT_USER.isAdmin) {
                    const schoolCode = document.getElementById('report-card-school')?.value;
                    if (schoolCode) params.set('school', schoolCode);
                }
                const response = await fetch(appUrl(`api/report-cards.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Report cards could not be loaded.');
                REPORT_CARD_DATA = result.report_cards || [];
                body.innerHTML = REPORT_CARD_DATA.length ? REPORT_CARD_DATA.map(card => `
                    <tr class="hover:bg-slate-50">
                        <td class="px-4 py-3"><div class="font-semibold text-slate-800">${escapeHTML(card.student_name)}</div><div class="text-[10px] text-slate-500">${escapeHTML(card.student_number)}</div></td>
                        <td class="px-4 py-3">${escapeHTML(card.class_name)}</td>
                        <td class="px-4 py-3 text-right font-mono font-bold">${card.overall_average === null ? '—' : `${Number(card.overall_average).toFixed(1)}%`}</td>
                        <td class="px-4 py-3 text-right font-mono">${card.class_rank === null ? '—' : `#${Number(card.class_rank)}`}</td>
                        <td class="px-4 py-3"><span class="font-bold text-ame-navy">${escapeHTML(card.grade)}</span><span class="ml-1 text-slate-500">${escapeHTML(card.descriptor)}</span></td>
                        <td class="px-4 py-3"><span class="rounded-full border px-2 py-1 font-semibold text-[11px] ${card.promotion_status === 'promoted' ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : card.promotion_status === 'requires_review' ? 'border-amber-200 bg-amber-50 text-amber-700' : 'border-slate-200 bg-slate-100 text-slate-600'}">${escapeHTML(card.promotion_status.replace('_', ' '))}</span></td>
                        ${CURRENT_USER.isAdmin ? '' : `<td class="px-4 py-3 text-right"><button type="button" onclick="printReportCard(${Number(card.student_id)})" class="rounded-md border border-slate-300 bg-white px-2.5 py-1.5 font-semibold text-slate-700">Print</button></td>`}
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

        function printReportCard(studentId) {
            if (CURRENT_USER.isAdmin) {
                showToast('Administrators can print analytics reports only; student report cards are not available to print.', 'error');
                return;
            }
            const card = REPORT_CARD_DATA.find(item => Number(item.student_id) === Number(studentId));
            if (!card) return;
            const subjectRows = card.subjects.length ? card.subjects.map(subject => `<tr><td>${escapeHTML(subject.subject)}</td><td>${Number(subject.average).toFixed(1)}%</td><td>${escapeHTML(subject.grade)} — ${escapeHTML(subject.descriptor)}</td></tr>`).join('') : '<tr><td colspan="3">No assessments recorded</td></tr>';
            const verificationUrl = card.verification_code ? `${location.origin}/verify-report.php?code=${encodeURIComponent(card.verification_code)}` : `${location.origin}/verify-report.php?code=PENDING_APPROVAL`;
            const schoolLogo = `${location.origin}${appUrl('assets/brand/ame-schools-board.png')}`;
            const popup = window.open('', '_blank', 'width=900,height=700');
            popup.document.write(`<!doctype html><html><head><title>Report Card - ${escapeHTML(card.student_name)}</title><style>body{font-family:Arial,sans-serif;color:#17324d;margin:32px}.brand{display:flex;align-items:center;gap:18px;border-bottom:4px solid #0b5d3b;padding-bottom:12px}.brand img{width:82px;height:82px;object-fit:contain}.brand h1{margin:0 0 8px}.meta{display:grid;grid-template-columns:repeat(2,1fr);gap:8px;margin:20px 0}.box{border:1px solid #cbd5e1;padding:10px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #cbd5e1;padding:8px;text-align:left}.summary{margin-top:18px}.status{font-weight:bold;color:#0b5d3b}@media print{button{display:none}}</style></head><body><div class="brand"><img src="${escapeHTML(schoolLogo)}" alt="AME Schools Board logo"><div><h1>AME-SMS Term Report Card</h1><strong>${escapeHTML(card.school_name)}</strong></div></div><button onclick="window.print()">Print report card</button><div class="meta"><div class="box"><small>LEARNER</small><br><strong>${escapeHTML(card.student_name)}</strong></div><div class="box"><small>STUDENT NUMBER</small><br><strong>${escapeHTML(card.student_number)}</strong></div><div class="box"><small>CLASS</small><br><strong>${escapeHTML(card.class_name)}</strong></div><div class="box"><small>PERIOD</small><br><strong>Term ${Number(card.term)} • ${escapeHTML(card.academic_year)}</strong></div></div><table><thead><tr><th>Subject</th><th>Average</th><th>Descriptor</th></tr></thead><tbody>${subjectRows}</tbody></table><div class="summary"><p><strong>Overall average:</strong> ${card.overall_average === null ? 'Pending' : `${Number(card.overall_average).toFixed(1)}%`}</p><p><strong>Grade / Descriptor:</strong> ${escapeHTML(card.grade)} — ${escapeHTML(card.descriptor)}</p><p><strong>Class Position:</strong> ${card.class_rank === null ? 'Not ranked' : `#${Number(card.class_rank)}`}</p><p class="status">Promotion status: ${escapeHTML(card.promotion_status.replace('_', ' ').toUpperCase())}</p><p><small>Verification URL: ${escapeHTML(verificationUrl)}</small></p></div></body></html>`);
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
            const className = selectedClass && selectedClass !== 'ALL' ? selectedClass : (classInput?.value.trim() || pendingClassListImport.find(row => row.class_name)?.class_name || '');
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
            try {
                const response = await fetch(appUrl(`api/attendance.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Attendance could not be loaded.');
                if (requestId !== classAttendanceRequestId) return;
                const saved = result.attendance || {};
                body.innerHTML = result.roster.length ? result.roster.map(row => {
                    const studentId = Number(row.student_id || 0);
                    const record = saved[`id:${studentId}`] || {};
                    return `<tr><td class="px-3 py-2 font-semibold">${escapeHTML(row.student_name)}${row.student_number ? `<span class="ml-1 text-[10px] font-normal text-slate-500">${escapeHTML(row.student_number)}</span>` : ''}${!studentId ? '<span class="ml-1 text-[10px] text-amber-700">Not linked</span>' : ''}</td><td class="px-3 py-2"><select data-attendance-id="${studentId}" ${studentId ? '' : 'disabled'} class="rounded-md border border-slate-300 bg-white px-2 py-1"><option value="present" ${record.status === 'present' ? 'selected' : ''}>Present</option><option value="absent" ${record.status === 'absent' ? 'selected' : ''}>Absent</option><option value="late" ${record.status === 'late' ? 'selected' : ''}>Late</option><option value="excused" ${record.status === 'excused' ? 'selected' : ''}>Excused</option></select></td><td class="px-3 py-2"><input data-attendance-note="${studentId}" ${studentId ? '' : 'disabled'} maxlength="500" value="${escapeHTML(record.note || '')}" class="w-full rounded-md border border-slate-300 px-2 py-1"></td></tr>`;
                }).join('') : '<tr><td colspan="3" class="px-3 py-3 text-slate-500">No roster found for this class.</td></tr>';
            } catch (error) {
                if (requestId !== classAttendanceRequestId) return;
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
                note: document.querySelector(`[data-attendance-note="${CSS.escape(select.dataset.attendanceId)}"]`)?.value || ''
            }));
            if (!rows.length) {
                showToast('No linked learners are available to record. Update the class list before saving attendance.', 'error');
                return;
            }
            const data = new FormData();
            data.append('action', 'save_attendance');
            data.append('year', document.getElementById('attendance-year')?.value || '2026');
            data.append('term', document.getElementById('attendance-term')?.value || '1');
            data.append('class_name', className);
            data.append('date', document.getElementById('class-attendance-date')?.value || '');
            data.append('subject', typeof ACTIVE_TEACHER_SUBJECT === 'string' ? ACTIVE_TEACHER_SUBJECT : '');
            data.append('attendance_json', JSON.stringify(rows));
            const status = document.getElementById('class-attendance-status');
            status.textContent = 'Saving attendance…';
            try {
                const response = await fetch(appUrl('api/attendance.php'), { method: 'POST', headers: { 'X-CSRF-Token': CSRF_TOKEN }, body: data });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Attendance could not be saved.');
                status.textContent = result.message;
                showToast(result.message, 'success');
                await loadClassAttendance();
            } catch (error) {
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
                    const selected = classFilter.value || 'ALL';
                    classFilter.innerHTML = '<option value="ALL">All classes</option>' + classes.map(name => `<option value="${escapeHTML(name)}">${escapeHTML(name)}</option>`).join('');
                    if (selected !== 'ALL' && classes.includes(selected)) classFilter.value = selected;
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
                        <td class="px-4 py-3 text-right"><button type="button" onclick="openStudentAssessment(${JSON.stringify(student.class_name)}, ${JSON.stringify(student.student_name)}, ${JSON.stringify(student.student_number || '')})" class="rounded-md border border-emerald-300 bg-emerald-50 px-2.5 py-1.5 font-semibold text-emerald-800">Enter mark</button></td>
                    </tr>
                    <tr id="${historyRowId}" class="hidden bg-slate-50">
                        <td colspan="5" class="px-4 py-3"><div id="${historyPanelId}" role="region" aria-label="Assessment history for ${escapeHTML(student.student_name)}" class="rounded-lg"></div></td>
                    </tr>`;
                }).join('') : '<tr><td colspan="5" class="px-4 py-4 text-slate-500">No students saved for this term and year.</td></tr>';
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
            if (!body) return;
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
                if (typeof ACTIVE_TEACHER_SUBJECT === 'string' && ACTIVE_TEACHER_SUBJECT) params.set('subject', ACTIVE_TEACHER_SUBJECT);
                const response = await fetch(appUrl(`api/early-warnings.php?${params}`));
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Early-warning data could not be loaded.');
                const summary = result.summary || { action_needed: 0, at_risk: 0, watch: 0, stable: 0, data_incomplete: 0 };
                const staffOptions = Array.isArray(result.staff_options) ? result.staff_options : [];
                const followUpReminders = Array.isArray(result.follow_up_reminders) ? result.follow_up_reminders : [];
                const followUpContainer = document.getElementById('early-warning-followups');
                if (followUpContainer) {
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
                document.getElementById('early-warning-summary').innerHTML = `
                    <div class="rounded-lg border border-rose-200 bg-rose-50 p-4"><span class="text-[11px] font-semibold text-rose-700">Action needed</span><div class="mt-1 text-xl font-bold text-rose-800">${Number(summary.action_needed)}</div></div>
                    <div class="rounded-lg border border-orange-200 bg-orange-50 p-4"><span class="text-[11px] font-semibold text-orange-700">At risk</span><div class="mt-1 text-xl font-bold text-orange-800">${Number(summary.at_risk)}</div></div>
                    <div class="rounded-lg border border-amber-200 bg-amber-50 p-4"><span class="text-[11px] font-semibold text-amber-700">Watch</span><div class="mt-1 text-xl font-bold text-amber-800">${Number(summary.watch)}</div></div>
                    <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-4"><span class="text-[11px] font-semibold text-emerald-700">Stable</span><div class="mt-1 text-xl font-bold text-emerald-800">${Number(summary.stable)}</div></div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 p-4"><span class="text-[11px] font-semibold text-slate-700">Missing records</span><div class="mt-1 text-xl font-bold text-slate-800">${Number(summary.data_incomplete)}</div></div>
                    <div class="rounded-lg border border-rose-200 bg-rose-50 p-4"><span class="text-[11px] font-semibold text-rose-700">Overdue follow-ups</span><div class="mt-1 text-xl font-bold text-rose-800">${Number(summary.follow_up_overdue || 0)}</div></div>
                    <div class="rounded-lg border border-amber-200 bg-amber-50 p-4"><span class="text-[11px] font-semibold text-amber-700">Due in 7 days</span><div class="mt-1 text-xl font-bold text-amber-800">${Number(summary.follow_up_due_soon || 0)}</div></div>`;
                const warnings = Array.isArray(result.warnings) ? result.warnings : [];
                body.innerHTML = warnings.length ? warnings.map(warning => {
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
                body.innerHTML = `<tr><td colspan="5" class="px-4 py-4 text-rose-700">${escapeHTML(error.message)}</td></tr>`;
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
                } else {
                    switchTab('schools');
                    document.getElementById('school-search-input').value = q;
                    renderSchoolsDirectory();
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
                return /[",\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
            };

            const content = [
                columns.join(','),
                ...rows.map(row => columns.map(column => escapeCsv(row[column])).join(','))
            ].join('\n');

            const blob = new Blob([content], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = `${type}_${CURRENT_USER.isAdmin ? 'all' : (CURRENT_USER.schoolCode || 'scope')}.csv`;
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
            URL.revokeObjectURL(link.href);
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