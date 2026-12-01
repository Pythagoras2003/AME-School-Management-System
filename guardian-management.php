<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

$actor = ame_require_user();
if (!$actor['is_admin'] && $actor['role_code'] !== 'PRINCIPAL') {
    header('Location: ' . ame_app_url('index.php'));
    exit;
}
header('Cache-Control: no-store, private');
header('Pragma: no-cache');
$schools = $actor['is_admin']
    ? ame_db()->query("SELECT id, code, name FROM schools WHERE status = 'active' ORDER BY name")->fetchAll()
    : [];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Guardian access | AME-SMS</title>
    <link rel="stylesheet" href="<?php echo htmlspecialchars(ame_app_url('assets/offline.css'), ENT_QUOTES, 'UTF-8'); ?>">
    <script defer src="<?php echo htmlspecialchars(ame_app_url('assets/pwa-register.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
    <style>
        .management-header {
            position: sticky;
            top: 0;
            z-index: 20;
            min-height: 68px;
            padding-top: 9px;
            padding-bottom: 9px;
            box-shadow: 0 4px 16px #071b2e20;
        }
        .management-brand {
            display: flex;
            align-items: center;
            gap: 11px;
            color: #fff;
            text-decoration: none;
        }
        .management-brand-emblems {
            display: flex;
            align-items: center;
            gap: 7px;
            padding: 5px 9px;
            border: 1px solid #ffffff35;
            border-radius: 12px;
            background: #ffffff10;
        }
        .management-brand-emblems img { display: block; width: 29px; height: 38px; object-fit: contain; }
        .management-emblem-divider { width: 1px; height: 27px; background: #ffffff45; }
        .management-brand-copy { display: grid; gap: 2px; }
        .management-brand-copy strong { font-size: 14px; letter-spacing: .02em; }
        .management-brand-copy small { color: #c9d8e2; font-size: 11px; }
        .management-header nav { gap: 8px; }
        .management-header nav a { padding: 8px 10px; border-radius: 7px; }
        .management-header nav a:hover { background: #ffffff12; }
        .management-page { width: min(1180px, calc(100% - 32px)); margin-top: 28px; }
        .management-hero {
            position: relative;
            overflow: hidden;
            margin-bottom: 18px;
            padding: clamp(22px, 4vw, 36px);
            border: 1px solid #173c5b;
            border-radius: 20px;
            background: radial-gradient(circle at 92% 10%, #14b8a633, transparent 31%), linear-gradient(115deg, #0a2540, #103559);
            color: #fff;
            box-shadow: 0 16px 36px #0a25401c;
        }
        .management-hero .eyebrow { color: #7ee6d0; }
        .management-hero h1 { margin-bottom: 10px; color: #fff; font-size: clamp(27px, 5vw, 39px); }
        .management-hero > p:last-child { max-width: 820px; margin: 0; color: #d7e4eb; font-size: 14px; }
        .management-hero-badge {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            margin-bottom: 14px;
            padding: 6px 10px;
            border: 1px solid #ffffff35;
            border-radius: 999px;
            background: #ffffff12;
            color: #e7fbf6;
            font-size: 11px;
            font-weight: 700;
        }
        .management-hero-badge span { color: #7ee6d0; }
        .management-toolbar {
            min-height: 68px;
            margin-bottom: 18px;
            padding: 12px 16px;
            border: 1px solid #dce5eb;
            border-radius: 13px;
            background: #fff;
            box-shadow: 0 4px 14px #0a25400a;
        }
        .management-school-control { display: flex; align-items: center; gap: 12px; }
        .management-school-control label { flex: 0 0 auto; margin: 0; color: #475569; }
        .management-school-control select { width: min(380px, 55vw); margin: 0; }
        #page-status { color: #0b5d3b; font-size: 13px; }
        #page-status:empty { display: none; }
        #management-content[hidden] { display: none; }
        .management-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr); align-items: start; gap: 16px; }
        .management-grid + .management-grid, .management-section { margin-top: 16px; }
        .management-section-nav {
            position: sticky;
            top: 76px;
            z-index: 15;
            display: flex;
            flex-wrap: wrap;
            gap: 7px;
            margin: 0 0 16px;
            padding: 8px;
            border: 1px solid #dce5eb;
            border-radius: 14px;
            background: #fffffff2;
            box-shadow: 0 6px 18px #0a254012;
            backdrop-filter: blur(12px);
        }
        .management-section-nav a {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            min-height: 38px;
            padding: 8px 12px;
            border: 1px solid transparent;
            border-radius: 9px;
            color: #35516a;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
            transition: background .16s ease, color .16s ease, border-color .16s ease;
        }
        .management-section-nav a:hover,
        .management-section-nav a:focus-visible {
            border-color: #b9ded5;
            background: #effaf7;
            color: #0b5d3b;
        }
        .management-section-nav svg { width: 16px; height: 16px; fill: none; stroke: currentColor; stroke-linecap: round; stroke-linejoin: round; stroke-width: 1.8; }
        .management-nav-count {
            display: inline-grid;
            min-width: 20px;
            height: 20px;
            place-items: center;
            padding: 0 6px;
            border-radius: 999px;
            background: #b45309;
            color: #fff;
            font-size: 10px;
            font-weight: 800;
        }
        .management-nav-count[hidden] { display: none; }
        #management-content section[id] { scroll-margin-top: 142px; }
        .management-panel { min-width: 0; margin: 0; padding: clamp(16px, 2.5vw, 24px); border-color: #dfe7ec; border-radius: 15px; box-shadow: 0 5px 18px #0a25400a; }
        .management-section-heading { margin-bottom: 15px; }
        .management-section-heading h2 { margin: 0; color: #102b45; font-size: 17px; }
        .management-section-heading p { margin: 5px 0 0; color: #64748b; font-size: 12px; }
        .management-panel form > .button { margin-top: 3px; }
        .management-panel input:focus, .management-panel select:focus, .management-panel textarea:focus {
            border-color: #0f766e;
            outline: 3px solid #0f766e24;
        }
        .management-panel .student-choices { max-height: 280px; background: #fbfcfd; }
        .management-panel .student-choice:hover { background: #f0fdfa; }
        .management-panel .table-wrap { border: 1px solid #edf1f4; border-radius: 10px; }
        .management-panel table { min-width: 620px; }
        .management-panel th { padding-top: 12px; padding-bottom: 12px; background: #f8fafc; }
        .management-panel td { padding-top: 12px; padding-bottom: 12px; }
        .management-panel .card { border-radius: 11px; }
        .management-panel .secret-output { margin-bottom: 0; }
        .message-pending-count { display: inline-flex; align-items: center; gap: 6px; padding: 5px 9px; border-radius: 999px; background: #fff7ed; color: #b45309; font-size: 11px; font-weight: 700; }
        .message-inbox { display: grid; grid-template-columns: minmax(240px, .75fr) minmax(0, 1.5fr); min-height: 520px; overflow: hidden; border: 1px solid #dfe7ec; border-radius: 12px; background: #fff; }
        .message-conversations { max-height: 680px; overflow-y: auto; border-right: 1px solid #e2e8f0; background: #f8fafc; }
        .conversation-item { display: grid; grid-template-columns: 38px minmax(0, 1fr); gap: 10px; width: 100%; padding: 13px 12px; border: 0; border-bottom: 1px solid #e8edf1; background: transparent; color: #102b45; text-align: left; cursor: pointer; }
        .conversation-item:hover { background: #eef6f5; }
        .conversation-item.active { background: #e6f4f1; box-shadow: inset 3px 0 #08785b; }
        .conversation-avatar { display: grid; width: 38px; height: 38px; place-items: center; border-radius: 50%; background: #dceee9; color: #0b5d3b; font-size: 12px; font-weight: 800; }
        .conversation-copy { min-width: 0; }
        .conversation-topline, .conversation-subline { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
        .conversation-topline strong { overflow: hidden; font-size: 12px; text-overflow: ellipsis; white-space: nowrap; }
        .conversation-time, .conversation-preview { color: #64748b; font-size: 10px; }
        .conversation-preview { display: block; overflow: hidden; margin-top: 5px; text-overflow: ellipsis; white-space: nowrap; }
        .conversation-subline { margin-top: 4px; color: #64748b; font-size: 10px; }
        .conversation-status { color: #64748b; }
        .conversation-status.pending { color: #b45309; font-weight: 700; }
        .message-thread { display: grid; min-width: 0; grid-template-rows: auto minmax(0, 1fr) auto; background: #fbfdfc; }
        .message-thread > .message-empty { grid-row: 1 / -1; }
        .thread-header { display: flex; align-items: center; gap: 11px; padding: 14px 17px; border-bottom: 1px solid #e2e8f0; background: #fff; }
        .thread-header-copy { min-width: 0; flex: 1; }
        .thread-header-copy strong, .thread-header-copy small { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .thread-header-copy strong { color: #102b45; font-size: 13px; }
        .thread-header-copy small { margin-top: 3px; color: #64748b; font-size: 10px; }
        .thread-status { flex: 0 0 auto; padding: 5px 8px; border-radius: 999px; background: #edf2f7; color: #475569; font-size: 10px; font-weight: 700; text-transform: capitalize; }
        .thread-status.pending { background: #fff1dc; color: #a35400; }
        .thread-history { display: flex; min-height: 260px; max-height: 520px; flex-direction: column; gap: 12px; overflow-y: auto; padding: 20px; background-color: #f4f8f6; background-image: radial-gradient(#d7e5df 0.65px, transparent 0.65px); background-size: 14px 14px; }
        .thread-context { align-self: center; max-width: 95%; padding: 8px 11px; border: 1px solid #d7e5df; border-radius: 10px; background: #fff; color: #526579; font-size: 11px; text-align: center; }
        .chat-message { max-width: min(80%, 540px); padding: 10px 12px 7px; border: 1px solid #e4e9ec; border-radius: 12px; background: #fff; color: #18324a; box-shadow: 0 2px 6px #0a25400a; }
        .chat-message.incoming { align-self: flex-start; border-top-left-radius: 4px; }
        .chat-message.outgoing { align-self: flex-end; border-color: #c3e5d5; border-top-right-radius: 4px; background: #e8f6ee; }
        .chat-author { display: block; margin-bottom: 4px; color: #0b7353; font-size: 10px; font-weight: 800; }
        .chat-message p { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; font-size: 12px; line-height: 1.55; }
        .chat-message time { display: block; margin-top: 6px; color: #718096; font-size: 9px; text-align: right; }
        .chat-compose { padding: 14px 16px; border-top: 1px solid #e2e8f0; background: #fff; }
        .chat-compose label { display: block; margin-bottom: 7px; color: #475569; font-size: 10px; font-weight: 700; }
        .chat-compose textarea { min-height: 78px; resize: vertical; }
        .chat-compose-footer { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 8px; }
        .chat-compose-footer small { color: #64748b; font-size: 10px; }
        .message-empty { display: grid; min-height: 100%; place-items: center; padding: 30px; color: #64748b; font-size: 13px; text-align: center; }
        #page-status[role="status"]:not(:empty) { padding: 8px 11px; border-radius: 8px; background: #f0fdfa; }
        .management-header a:focus-visible, .management-panel button:focus-visible {
            outline: 3px solid #c59b27;
            outline-offset: 2px;
        }
        @media (max-width: 760px) {
            .management-grid { grid-template-columns: 1fr; }
            .message-inbox { grid-template-columns: minmax(0, 1fr); }
            .message-conversations { max-height: 260px; border-right: 0; border-bottom: 1px solid #e2e8f0; }
            .thread-history { min-height: 240px; padding: 14px; }
            .chat-message { max-width: 92%; }
        }
        @media (max-width: 650px) {
            .management-header { align-items: center; }
            .management-header nav { flex-direction: row; gap: 2px; }
            .management-header nav a { padding: 7px 6px; font-size: 12px; }
            .management-section-nav { top: 72px; flex-wrap: nowrap; overflow-x: auto; }
            .management-section-nav a { padding-right: 10px; padding-left: 10px; }
            .management-brand-emblems { gap: 5px; padding: 4px 6px; }
            .management-brand-emblems img { width: 24px; height: 33px; }
            .management-brand-copy small { font-size: 10px; }
            .management-page { width: min(100% - 24px, 1180px); margin-top: 18px; }
            .management-toolbar { align-items: stretch; }
            .management-school-control { align-items: stretch; flex-direction: column; gap: 4px; width: 100%; }
            .management-school-control select { width: 100%; }
        }
        @media (max-width: 420px) {
            .management-header { gap: 7px; padding-right: 10px; padding-left: 10px; }
            .management-brand { gap: 7px; }
            .management-brand-emblems img:first-child { display: none; }
            .management-emblem-divider { display: none; }
            .management-brand-copy strong { font-size: 12px; }
            .management-header nav a { font-size: 11px; }
        }
    </style>
</head>
<body>
<header class="app-header management-header">
    <a class="management-brand" href="<?php echo htmlspecialchars(ame_app_url('index.php'), ENT_QUOTES, 'UTF-8'); ?>" aria-label="AME-SMS staff system home">
        <span class="management-brand-emblems" aria-hidden="true">
            <img src="<?php echo htmlspecialchars(ame_app_url('assets/brand/ame-methodist-episcopal.svg'), ENT_QUOTES, 'UTF-8'); ?>" alt="">
            <span class="management-emblem-divider"></span>
            <img src="<?php echo htmlspecialchars(ame_app_url('assets/brand/ame-schools-board.png'), ENT_QUOTES, 'UTF-8'); ?>" alt="">
        </span>
        <span class="management-brand-copy"><strong>AME-SMS</strong><small>Guardian access management</small></span>
    </a>
    <nav aria-label="Main navigation">
        <a href="<?php echo htmlspecialchars(ame_app_url('index.php'), ENT_QUOTES, 'UTF-8'); ?>">Staff system</a>
        <a href="<?php echo htmlspecialchars(ame_app_url('logout.php'), ENT_QUOTES, 'UTF-8'); ?>">Sign out</a>
    </nav>
</header>
<main class="page management-page">
    <section class="management-hero">
        <span class="management-hero-badge"><span aria-hidden="true">✓</span> Privacy-controlled access</span>
        <h1>Guardian accounts and communication</h1>
        <p>Only staff-verified learner links grant access. Guardians see approved report cards, attendance summaries, school notices and parent meetings—never internal case notes or school-wide financial records.</p>
    </section>
    <div class="toolbar management-toolbar">
        <div class="management-school-control">
        <?php if ($actor['is_admin']): ?>
            <label for="school-select">School</label>
            <select id="school-select">
                <option value="">Choose a school</option>
                <?php foreach ($schools as $school): ?>
                    <option value="<?php echo (int) $school['id']; ?>"><?php echo htmlspecialchars($school['name'] . ' (' . $school['code'] . ')', ENT_QUOTES, 'UTF-8'); ?></option>
                <?php endforeach; ?>
            </select>
        <?php else: ?>
            <strong>Managing guardians for <?php echo htmlspecialchars((string) $actor['school_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
        <?php endif; ?>
        </div>
        <span id="page-status" role="status" aria-live="polite"></span>
    </div>
    <div id="management-content" hidden>
        <nav class="management-section-nav" aria-label="Guardian access sections">
            <a href="#guardian-link-section">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20v-1.5a6.5 6.5 0 0 1 13 0V20M16 5.2a3.5 3.5 0 0 1 0 6.6M18 14a5.5 5.5 0 0 1 3.5 5.2V20"/></svg>
                <span>Guardian access</span>
            </a>
            <a href="#guardian-notices-section">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>
                <span>Notices</span>
            </a>
            <a href="#guardian-meetings-section">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 14h3M8 17h6"/></svg>
                <span>Meetings</span>
            </a>
            <a href="#guardian-messages-section">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8A8.5 8.5 0 0 1 8.7 3.9a8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8z"/></svg>
                <span>Messages</span>
                <span id="guardian-nav-message-count" class="management-nav-count" hidden aria-live="polite" aria-atomic="true"></span>
            </a>
        </nav>
        <div class="management-grid">
        <section id="guardian-link-section" class="panel management-panel">
            <div class="management-section-heading">
                <h2>Create a verified guardian link</h2>
                <p>Add a guardian and connect them to active learners.</p>
            </div>
            <p class="muted">Use a guardian’s unique email address. An existing guardian account can be linked to additional learners in this school. New accounts receive a one-time temporary password that must be changed at first sign-in.</p>
            <form id="guardian-link-form">
                <div class="form-grid">
                    <label>First name<input name="first_name" maxlength="100" required autocomplete="given-name"></label>
                    <label>Last name<input name="last_name" maxlength="100" required autocomplete="family-name"></label>
                    <label class="wide">Guardian email<input type="email" name="email" maxlength="254" required autocomplete="email"></label>
                </div>
                <label class="block-label" for="student-search">Find active learners</label>
                <input id="student-search" type="search" placeholder="Search by name or student number">
                <div id="student-choices" class="student-choices" aria-live="polite"></div>
                <button class="button primary" type="submit">Create account or link learners</button>
            </form>
            <p id="temporary-password" class="secret-output" hidden></p>
        </section>
        <section id="guardian-links-section" class="panel management-panel">
            <div class="management-section-heading">
                <h2>Verified learner links</h2>
                <p>Review and revoke guardian access to learner records.</p>
            </div>
            <div class="table-wrap"><table><thead><tr><th>Guardian</th><th>Learner</th><th>Linked</th><th>Status</th><th></th></tr></thead><tbody id="links-list"></tbody></table></div>
        </section>
        </div>
        <div class="management-grid">
        <section id="guardian-notices-section" class="panel management-panel">
            <div class="management-section-heading">
                <h2>Publish a guardian notice</h2>
                <p>Share school updates with linked guardians.</p>
            </div>
            <form id="notice-form">
                <div class="form-grid">
                    <label>Title<input name="title" maxlength="160" required></label>
                    <label>Expiry date (optional)<input type="date" name="expires_on"></label>
                    <label class="wide">Message<textarea name="body" rows="4" maxlength="4000" required></textarea></label>
                </div>
                <button class="button primary" type="submit">Publish notice</button>
            </form>
            <div id="notices-list" class="stack"></div>
        </section>
        <section id="guardian-meetings-section" class="panel management-panel">
            <div class="management-section-heading">
                <h2>Meeting attendance responses</h2>
                <p>See guardian replies to upcoming meetings.</p>
            </div>
            <div id="meeting-responses-list" class="stack"></div>
        </section>
        </div>
        <section id="guardian-messages-section" class="panel management-panel management-section">
            <div class="management-section-heading">
                <h2>Guardian messages</h2>
                <p><?php echo $actor['is_admin']
                    ? 'System Administrators can review guardian conversations but cannot reply. Principals respond on behalf of the school.'
                    : 'Choose a conversation to read the guardian’s message and reply on behalf of the school.'; ?></p>
                <span id="messages-pending-count" class="message-pending-count" aria-live="polite">Checking messages…</span>
            </div>
            <div id="messages-list" class="message-inbox">
                <nav id="message-conversations" class="message-conversations" aria-label="Guardian conversations">
                    <div class="message-empty">Loading conversations…</div>
                </nav>
                <section id="message-thread" class="message-thread" aria-label="Selected conversation" aria-live="polite">
                    <div class="message-empty">Select a conversation to read the messages.</div>
                </section>
            </div>
        </section>
    </div>
</main>
<script>
(() => {
    const apiUrl = <?php echo json_encode(ame_app_url('api/guardian-management.php'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    const csrfToken = <?php echo json_encode(ame_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    const isAdmin = <?php echo $actor['is_admin'] ? 'true' : 'false'; ?>;
    const canReply = <?php echo $actor['is_admin'] ? 'false' : 'true'; ?>;
    const fixedSchoolId = <?php echo $actor['is_admin'] ? 'null' : (int) $actor['school_id']; ?>;
    const schoolSelect = document.getElementById('school-select');
    const content = document.getElementById('management-content');
    const status = document.getElementById('page-status');
    const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, character => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    })[character]);
    let activeSchoolId = fixedSchoolId;
    let students = [];
    let currentMessages = [];
    let currentMessageCount = 0;
    let selectedMessageId = null;

    async function request(url, options = {}) {
        const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', ...options });
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.message || 'The request could not be completed.');
        return result;
    }

    function renderStudents() {
        const query = document.getElementById('student-search').value.trim().toLowerCase();
        document.getElementById('student-choices').innerHTML = students.filter(student =>
            `${student.first_name} ${student.last_name} ${student.student_number}`.toLowerCase().includes(query)
        ).map(student => `<label class="student-choice"><input type="checkbox" name="student_ids[]" value="${Number(student.id)}"><span>${escapeHtml(student.first_name)} ${escapeHtml(student.last_name)} <small>${escapeHtml(student.student_number)}</small></span></label>`).join('')
            || '<p class="muted">No active learners found in this school.</p>';
    }

    function renderData(data) {
        students = data.students || [];
        renderStudents();
        document.getElementById('links-list').innerHTML = (data.links || []).map(link => `<tr>
            <td>${escapeHtml(link.guardian_first_name)} ${escapeHtml(link.guardian_last_name)}<small>${escapeHtml(link.guardian_email)}</small></td>
            <td>${escapeHtml(link.student_first_name)} ${escapeHtml(link.student_last_name)}<small>${escapeHtml(link.student_number)}</small></td>
            <td>${escapeHtml(link.linked_at)}</td>
            <td><span class="status ${link.status === 'active' ? 'active' : ''}">${escapeHtml(link.status)}</span></td>
            <td>${link.status === 'active' ? `<button class="button danger small" data-revoke-link="${Number(link.id)}" type="button">Revoke</button>` : ''}</td>
        </tr>`).join('') || '<tr><td colspan="5" class="muted">No guardian links for this school yet.</td></tr>';
        document.getElementById('notices-list').innerHTML = (data.notices || []).map(notice => `<article class="card">
            <div class="row"><strong>${escapeHtml(notice.title)}</strong><span class="status ${notice.status === 'published' ? 'active' : ''}">${escapeHtml(notice.status)}</span></div>
            <p>${escapeHtml(notice.body)}</p><small>Published ${escapeHtml(notice.created_at)}${notice.expires_on ? ` · Expires ${escapeHtml(notice.expires_on)}` : ''} · Acknowledged by ${Number(notice.acknowledgement_count || 0)} of ${Number(notice.recipient_count || 0)} linked guardians</small>
            ${notice.status === 'published' ? `<button class="button danger small" type="button" data-withdraw-notice="${Number(notice.id)}">Withdraw</button>` : ''}
        </article>`).join('') || '<p class="muted">No notices have been published.</p>';
        document.getElementById('meeting-responses-list').innerHTML = (data.meeting_responses || []).map(response => `<article class="card">
            <div class="row"><strong>${escapeHtml(response.title)}</strong><span class="status active">${escapeHtml(response.response.replace('_', ' '))}</span></div>
            <p>${escapeHtml(response.starts_at)} · ${escapeHtml(response.guardian_first_name)} ${escapeHtml(response.guardian_last_name)} (${escapeHtml(response.guardian_email)})</p>
        </article>`).join('') || '<p class="muted">No responses to upcoming parent/guardian meetings yet.</p>';
        renderMessages(data.messages || [], data.message_count);
    }

    function updateMessageCount(count) {
        currentMessageCount = Math.max(0, Number(count) || 0);
        const indicator = document.getElementById('messages-pending-count');
        const navIndicator = document.getElementById('guardian-nav-message-count');
        if (indicator) {
            indicator.textContent = currentMessageCount
                ? `${currentMessageCount} ${isAdmin ? 'awaiting a principal’s reply' : `awaiting reply${currentMessageCount === 1 ? '' : 's'}`}`
                : (isAdmin ? 'No messages awaiting a principal’s reply' : 'No messages awaiting reply');
        }
        if (navIndicator) {
            navIndicator.textContent = currentMessageCount > 99 ? '99+' : String(currentMessageCount);
            navIndicator.hidden = currentMessageCount === 0;
            navIndicator.setAttribute('aria-label', `${currentMessageCount} guardian messages ${isAdmin ? 'awaiting a principal’s reply' : 'awaiting reply'}`);
        }
    }

    function renderMessages(messages, messageCount = currentMessageCount) {
        currentMessages = messages;
        updateMessageCount(messageCount);
        const list = document.getElementById('message-conversations');
        const thread = document.getElementById('message-thread');
        if (!messages.length) {
            list.innerHTML = '<div class="message-empty">No guardian conversations yet.</div>';
            thread.innerHTML = '<div class="message-empty">New messages from guardians will appear here.</div>';
            selectedMessageId = null;
            return;
        }
        let selected = messages.find(message => Number(message.id) === Number(selectedMessageId));
        if (!selected) {
            selected = messages.find(message => message.status === 'open') || messages[0];
            selectedMessageId = Number(selected.id);
        }
        list.innerHTML = messages.map(message => {
            const subject = message.message_type === 'absence_explanation' ? 'Attendance explanation' : message.subject;
            const sender = `${message.guardian_first_name} ${message.guardian_last_name}`.trim();
            const initials = sender.split(/\s+/).slice(0, 2).map(part => part[0] || '').join('').toUpperCase();
            const preview = String(message.body || '').replace(/\s+/g, ' ').trim();
            const statusLabel = message.status === 'open'
                ? 'Awaiting reply'
                : message.status === 'replied' ? 'Replied' : 'Closed';
            return `<button type="button" class="conversation-item${Number(message.id) === Number(selectedMessageId) ? ' active' : ''}" data-message-id="${Number(message.id)}" aria-pressed="${Number(message.id) === Number(selectedMessageId)}">
                <span class="conversation-avatar" aria-hidden="true">${escapeHtml(initials || 'G')}</span>
                <span class="conversation-copy">
                    <span class="conversation-topline"><strong>${escapeHtml(sender)}</strong><small class="conversation-time">${escapeHtml(message.created_at)}</small></span>
                    <span class="conversation-subline"><span>${escapeHtml(message.student_first_name)} ${escapeHtml(message.student_last_name)}</span><span class="conversation-status${message.status === 'open' ? ' pending' : ''}">${escapeHtml(statusLabel)}</span></span>
                    <span class="conversation-preview"><strong>${escapeHtml(subject)}</strong> · ${escapeHtml(preview)}</span>
                </span>
            </button>`;
        }).join('');

        const guardianName = `${selected.guardian_first_name} ${selected.guardian_last_name}`.trim();
        const subject = selected.message_type === 'absence_explanation' ? 'Attendance entry explanation' : selected.subject;
        const statusLabel = selected.status === 'open'
            ? 'Awaiting reply'
            : selected.status === 'replied' ? 'Replied' : 'Closed';
        const attendanceContext = selected.message_type === 'absence_explanation'
            ? `<div class="thread-context">Attendance entry marked absent on ${escapeHtml(selected.attendance_date || 'date unavailable')}${selected.attendance_class ? ` · Class ${escapeHtml(selected.attendance_class)}` : ''}${selected.attendance_subject ? ` · ${escapeHtml(selected.attendance_subject)}` : ''}. This refers to the recorded entry, not necessarily a full day.</div>`
            : '';
        thread.innerHTML = `<header class="thread-header">
                <span class="conversation-avatar" aria-hidden="true">${escapeHtml(guardianName.split(/\s+/).slice(0, 2).map(part => part[0] || '').join('').toUpperCase() || 'G')}</span>
                <span class="thread-header-copy"><strong>${escapeHtml(guardianName)} · ${escapeHtml(subject)}</strong><small>${escapeHtml(selected.guardian_email)} · Learner: ${escapeHtml(selected.student_first_name)} ${escapeHtml(selected.student_last_name)} (${escapeHtml(selected.student_number)})</small></span>
                <span class="thread-status${selected.status === 'open' ? ' pending' : ''}">${escapeHtml(statusLabel)}</span>
            </header>
            <div class="thread-history" aria-label="Conversation messages">
                ${attendanceContext}
                <article class="chat-message incoming"><strong class="chat-author">${escapeHtml(guardianName)}</strong><p>${escapeHtml(selected.body)}</p><time>${escapeHtml(selected.created_at)}</time></article>
                ${selected.staff_reply ? `<article class="chat-message outgoing"><strong class="chat-author">School reply</strong><p>${escapeHtml(selected.staff_reply)}</p><time>${escapeHtml(selected.replied_at || '')}</time></article>` : ''}
            </div>
            ${canReply && selected.status !== 'closed' ? `<form class="reply-form chat-compose" data-message-id="${Number(selected.id)}">
                <label for="guardian-message-reply">${selected.staff_reply ? 'Update the latest school reply' : 'Reply to guardian'}</label>
                <textarea id="guardian-message-reply" name="reply" maxlength="4000" required placeholder="Write a clear, respectful response…">${escapeHtml(selected.staff_reply || '')}</textarea>
                <div class="chat-compose-footer"><small>This updates the latest school reply for this conversation.</small><button class="button primary small" type="submit">${selected.staff_reply ? 'Update reply' : 'Send reply'}</button></div>
            </form>` : selected.status === 'closed'
                ? '<div class="chat-compose"><small>This conversation is closed.</small></div>'
                : '<div class="chat-compose"><small>View-only: a principal will respond to this guardian.</small></div>'}`;
        const history = thread.querySelector('.thread-history');
        history.scrollTop = history.scrollHeight;
    }

    async function loadData() {
        if (!activeSchoolId) {
            content.hidden = true;
            status.textContent = 'Choose a school to manage guardian access.';
            return;
        }
        status.textContent = 'Loading school records…';
        try {
            const data = await request(`${apiUrl}?school_id=${encodeURIComponent(activeSchoolId)}`);
            renderData(data);
            content.hidden = false;
            status.textContent = '';
        } catch (error) {
            status.textContent = error.message;
        }
    }

    async function refreshMessageCount() {
        const params = new URLSearchParams({ action: 'message_count' });
        if (activeSchoolId) params.set('school_id', String(activeSchoolId));
        try {
            const result = await request(`${apiUrl}?${params}`);
            updateMessageCount(result.message_count);
        } catch (error) {
            const indicator = document.getElementById('messages-pending-count');
            if (indicator) {
                indicator.textContent = 'Message count unavailable';
                indicator.title = error.message || 'The guardian message count could not be refreshed.';
            }
        }
    }

    async function submitForm(form, action) {
        const formData = new FormData(form);
        formData.set('action', action);
        formData.set('school_id', String(activeSchoolId));
        const data = await request(apiUrl, { method: 'POST', headers: { 'X-CSRF-Token': csrfToken }, body: formData });
        return data;
    }

    document.getElementById('student-search').addEventListener('input', renderStudents);
    document.getElementById('guardian-link-form').addEventListener('submit', async event => {
        event.preventDefault();
        const form = event.currentTarget;
        status.textContent = 'Saving verified guardian access…';
        try {
            const data = await submitForm(form, 'link_guardian');
            form.reset();
            const password = document.getElementById('temporary-password');
            if (data.temporary_password) {
                password.textContent = `Temporary password (share securely once): ${data.temporary_password}`;
                password.hidden = false;
            } else {
                password.textContent = `${data.message} No new password was generated because this guardian account already exists. To issue a temporary password, open Staff system > User Accounts and choose Reset password for this guardian.`;
                password.hidden = false;
            }
            status.textContent = data.message;
            await loadData();
        } catch (error) {
            status.textContent = error.message;
        }
    });
    document.getElementById('notice-form').addEventListener('submit', async event => {
        event.preventDefault();
        const form = event.currentTarget;
        status.textContent = 'Publishing notice…';
        try {
            const data = await submitForm(form, 'publish_notice');
            form.reset();
            status.textContent = data.message;
            await loadData();
        } catch (error) {
            status.textContent = error.message;
        }
    });
    content.addEventListener('click', async event => {
        const revokeButton = event.target.closest('[data-revoke-link]');
        const withdrawButton = event.target.closest('[data-withdraw-notice]');
        if (!revokeButton && !withdrawButton) return;
        if (revokeButton && !window.confirm('Revoke this guardian’s access to the selected learner?')) return;
        if (withdrawButton && !window.confirm('Withdraw this notice from the guardian portal?')) return;
        const formData = new FormData();
        formData.set('school_id', String(activeSchoolId));
        if (revokeButton) {
            formData.set('action', 'revoke_link');
            formData.set('link_id', revokeButton.dataset.revokeLink);
        } else {
            formData.set('action', 'withdraw_notice');
            formData.set('notice_id', withdrawButton.dataset.withdrawNotice);
        }
        try {
            const data = await request(apiUrl, { method: 'POST', headers: { 'X-CSRF-Token': csrfToken }, body: formData });
            status.textContent = data.message;
            await loadData();
        } catch (error) {
            status.textContent = error.message;
        }
    });
    document.getElementById('message-conversations').addEventListener('click', event => {
        const conversation = event.target.closest('[data-message-id]');
        if (!conversation) return;
        selectedMessageId = Number(conversation.dataset.messageId);
        renderMessages(currentMessages, currentMessageCount);
    });
    content.addEventListener('submit', async event => {
        const form = event.target.closest('.reply-form');
        if (!form) return;
        event.preventDefault();
        const formData = new FormData(form);
        formData.set('action', 'reply_message');
        formData.set('school_id', String(activeSchoolId));
        formData.set('message_id', form.dataset.messageId);
        try {
            const data = await request(apiUrl, { method: 'POST', headers: { 'X-CSRF-Token': csrfToken }, body: formData });
            status.textContent = data.message;
            await loadData();
        } catch (error) {
            status.textContent = error.message;
        }
    });
    if (isAdmin) schoolSelect.addEventListener('change', () => { activeSchoolId = schoolSelect.value || null; loadData(); });
    loadData();
    refreshMessageCount();
    window.setInterval(() => {
        if (document.visibilityState === 'visible') refreshMessageCount();
    }, 30000);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') refreshMessageCount();
    });
})();
</script>
</body>
</html>
