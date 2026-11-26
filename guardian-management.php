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
        #page-status[role="status"]:not(:empty) { padding: 8px 11px; border-radius: 8px; background: #f0fdfa; }
        .management-header a:focus-visible, .management-panel button:focus-visible {
            outline: 3px solid #c59b27;
            outline-offset: 2px;
        }
        @media (max-width: 760px) {
            .management-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 650px) {
            .management-header { align-items: center; }
            .management-header nav { flex-direction: row; gap: 2px; }
            .management-header nav a { padding: 7px 6px; font-size: 12px; }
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
                <p>Read incoming messages and respond on behalf of the school.</p>
            </div>
            <div id="messages-list" class="stack"></div>
        </section>
    </div>
</main>
<script>
(() => {
    const apiUrl = <?php echo json_encode(ame_app_url('api/guardian-management.php'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    const csrfToken = <?php echo json_encode(ame_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    const isAdmin = <?php echo $actor['is_admin'] ? 'true' : 'false'; ?>;
    const fixedSchoolId = <?php echo $actor['is_admin'] ? 'null' : (int) $actor['school_id']; ?>;
    const schoolSelect = document.getElementById('school-select');
    const content = document.getElementById('management-content');
    const status = document.getElementById('page-status');
    const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, character => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    })[character]);
    let activeSchoolId = fixedSchoolId;
    let students = [];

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
        document.getElementById('messages-list').innerHTML = (data.messages || []).map(message => `<article class="card">
            <div class="row"><strong>${escapeHtml(message.subject)}</strong><span class="status">${escapeHtml(message.status)}</span></div>
            <p class="muted">From ${escapeHtml(message.guardian_first_name)} ${escapeHtml(message.guardian_last_name)} (${escapeHtml(message.guardian_email)}) · Learner: ${escapeHtml(message.student_first_name)} ${escapeHtml(message.student_last_name)} (${escapeHtml(message.student_number)}) · ${escapeHtml(message.created_at)}</p>
            <p class="message-body">${escapeHtml(message.body)}</p>
            ${message.staff_reply ? `<div class="reply"><strong>Latest staff reply</strong><p>${escapeHtml(message.staff_reply)}</p><small>${escapeHtml(message.replied_at)}</small></div>` : ''}
            ${message.status !== 'closed' ? `<form class="reply-form" data-message-id="${Number(message.id)}"><label>Reply<textarea name="reply" rows="2" maxlength="4000" required>${escapeHtml(message.staff_reply || '')}</textarea></label><button class="button primary small" type="submit">Send reply</button></form>` : ''}
        </article>`).join('') || '<p class="muted">No guardian messages have been received.</p>';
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
})();
</script>
</body>
</html>
