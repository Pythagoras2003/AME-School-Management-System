<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

$user = ame_require_user();
if ($user['role_code'] !== 'GUARDIAN') {
    header('Location: ' . ame_app_url('index.php'));
    exit;
}
header('Cache-Control: no-store, private');
header('Pragma: no-cache');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Guardian portal | AME-SMS</title>
    <link rel="stylesheet" href="<?php echo htmlspecialchars(ame_app_url('assets/offline.css'), ENT_QUOTES, 'UTF-8'); ?>">
    <script defer src="<?php echo htmlspecialchars(ame_app_url('assets/pwa-register.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
    <script defer src="<?php echo htmlspecialchars(ame_app_url('assets/guardian-portal.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
</head>
<body data-api-url="<?php echo htmlspecialchars(ame_app_url('api/guardian-portal.php'), ENT_QUOTES, 'UTF-8'); ?>" data-csrf-token="<?php echo htmlspecialchars(ame_csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
<header class="app-header guardian-header">
    <a class="guardian-brand" href="<?php echo htmlspecialchars(ame_app_url('guardian.php'), ENT_QUOTES, 'UTF-8'); ?>" aria-label="AME-SMS guardian portal home">
        <span class="guardian-brand-emblems">
            <img src="<?php echo htmlspecialchars(ame_app_url('assets/brand/ame-methodist-episcopal.svg'), ENT_QUOTES, 'UTF-8'); ?>" alt="African Methodist Episcopal Church" width="32" height="38">
            <span class="guardian-emblem-divider" aria-hidden="true"></span>
            <img src="<?php echo htmlspecialchars(ame_app_url('assets/brand/ame-schools-board.png'), ENT_QUOTES, 'UTF-8'); ?>" alt="AME Schools Board" width="36" height="42">
        </span>
        <span><strong>AME-SMS</strong><small>Guardian portal</small></span>
    </a>
    <nav>
        <button id="message-shortcut" class="button guardian-shortcut" type="button">Message school</button>
        <span id="connection-status" class="connection-status" aria-live="polite">Connecting…</span>
        <a href="<?php echo htmlspecialchars(ame_app_url('logout.php'), ENT_QUOTES, 'UTF-8'); ?>">Sign out</a>
    </nav>
</header>
<div id="offline-banner" class="guardian-offline-banner" hidden role="status">
    <div class="guardian-offline-inner">
        <span class="guardian-offline-icon" aria-hidden="true">!</span>
        <p><strong>You’re offline.</strong> Learner records are hidden and messages or responses are not saved for later.</p>
        <button id="reconnect-button" class="button small" type="button">Try again</button>
    </div>
</div>
<main class="page guardian-page">
    <section class="guardian-hero">
        <div class="guardian-hero-top">
            <p class="eyebrow">Private family view</p>
            <span class="guardian-privacy-badge"><span aria-hidden="true">✓</span> Staff-verified access</span>
        </div>
        <h1 id="welcome-heading">Your family dashboard</h1>
        <p>See updates for learners linked to your account, including school-reported disciplinary cases. Only linked learner information is shown—not internal support notes or financial records.</p>
        <div id="portal-status" class="guardian-toast" role="status" aria-live="polite">Loading your linked school information…</div>
    </section>
    <section class="guardian-overview panel" aria-label="Family overview">
        <div class="guardian-filter">
            <span class="guardian-label">Family view</span>
            <div id="learner-filter-pills" class="guardian-filter-pills" role="group" aria-label="Filter by learner"></div>
            <p class="muted">Choosing a learner filters their school updates and meetings.</p>
        </div>
        <div class="guardian-stats">
            <div class="guardian-stat"><span>Notices to review</span><strong id="stat-unread-notices">—</strong></div>
            <div class="guardian-stat"><span>Upcoming meetings</span><strong id="stat-upcoming-meetings">—</strong></div>
            <div class="guardian-stat"><span>Linked learners</span><strong id="stat-linked-learners">—</strong></div>
        </div>
    </section>
    <section id="offline-privacy-card" class="guardian-offline-card panel" hidden>
        <div class="guardian-offline-symbol" aria-hidden="true">↗</div>
        <h2>Family records are paused while offline</h2>
        <p class="muted">To protect privacy on shared devices, live learner information is removed from this page when the connection is lost. Reconnect to load it again. Nothing is stored or sent in the background.</p>
        <button id="offline-retry-button" class="button primary" type="button">Reconnect and reload records</button>
    </section>
    <div id="live-data-container" class="guardian-live-data" hidden>
        <section id="notices-section" class="panel guardian-panel">
            <div class="guardian-section-heading">
                <div><h2>School notices</h2><p class="muted">Important updates from your linked schools.</p></div>
                <span id="notices-badge" class="guardian-count-badge">All caught up</span>
            </div>
            <div id="notices-list" class="stack"></div>
        </section>
        <section id="disciplinary-section" class="panel guardian-panel">
            <div class="guardian-section-heading">
                <div><h2>Disciplinary updates</h2><p class="muted">View-only reports from your linked learner’s school. Contact the principal with questions.</p></div>
                <span id="disciplinary-cases-badge" class="guardian-count-badge">No cases</span>
            </div>
            <div id="disciplinary-cases-list" class="stack"></div>
        </section>
        <section class="panel guardian-panel">
            <div class="guardian-section-heading">
                <div><h2>Your learners</h2><p class="muted">Recent attendance and school-approved report cards.</p></div>
            </div>
            <div id="students-list" class="student-grid"></div>
        </section>
        <div class="guardian-bottom-grid">
            <section class="panel guardian-panel">
                <div class="guardian-section-heading">
                    <div><h2>Parent/guardian meetings</h2><p class="muted">Let the school know whether you can attend.</p></div>
                </div>
                <div id="meetings-list" class="stack"></div>
            </section>
            <section id="message-school-section" class="panel guardian-panel">
                <div class="guardian-section-heading">
                    <div><h2>Message the school</h2><p class="muted">Contact the school for a linked learner.</p></div>
                </div>
                <p class="guardian-safety-note">Please don’t use this form for emergencies or highly sensitive personal details.</p>
                <form id="message-form" class="guardian-message-form">
                    <label for="message-student">Learner</label>
                    <select id="message-student" name="student_id" required></select>
                    <label for="message-subject">Subject</label>
                    <input id="message-subject" name="subject" maxlength="160" required>
                    <label for="message-body">Message</label>
                    <textarea id="message-body" name="body" rows="4" maxlength="2000" required></textarea>
                    <button class="button primary" type="submit">Send message</button>
                </form>
            </section>
        </div>
        <section class="panel guardian-panel">
            <div class="guardian-section-heading">
                <div><h2>Your messages</h2><p class="muted">Messages and replies from your linked schools.</p></div>
                <span id="thread-count" class="guardian-count-badge">0 messages</span>
            </div>
            <div id="messages-list" class="stack"></div>
        </section>
    </div>
</main>
<footer class="guardian-footer">
    <span>AME-SMS · Family access</span>
    <span>Linked learner information only · No financial records or internal support notes</span>
</footer>
</body>
</html>
