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
$currentDate = new DateTimeImmutable('now', new DateTimeZone('Africa/Mbabane'));
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Guardian portal | AME-SMS</title>
    <link rel="stylesheet" href="<?php echo htmlspecialchars(ame_app_url('assets/offline.css?v=5'), ENT_QUOTES, 'UTF-8'); ?>">
    <style>
        body.guardian-background {
            position: relative;
            isolation: isolate;
            background: radial-gradient(circle at 18% 20%, rgba(11, 93, 59, .38), transparent 38%),
                linear-gradient(145deg, #0A2540 0%, #092a3b 58%, #071d32 100%);
        }
        .guardian-page-watermarks {
            position: fixed;
            z-index: -1;
            inset: 0;
            overflow: hidden;
            pointer-events: none;
        }
        .guardian-page-watermarks img {
            position: absolute;
            display: block;
            object-fit: contain;
        }
        .guardian-page-watermark-church {
            top: 14vh;
            left: 3vw;
            width: min(30vw, 390px);
            height: min(58vh, 430px);
            opacity: .15;
        }
        .guardian-page-watermark-schools {
            right: 4vw;
            bottom: 4vh;
            width: min(34vw, 480px);
            height: min(58vh, 460px);
            opacity: .12;
        }
        .guardian-hero {
            background: linear-gradient(115deg, rgba(10, 37, 64, .2), rgba(16, 53, 89, .36));
        }
        .guardian-footer {
            border-top-color: #ffffff20;
            background: transparent;
            color: #cbd5e1;
        }
        @media (max-width: 650px) {
            .guardian-page-watermark-church {
                top: 12vh;
                left: 2vw;
                width: min(42vw, 250px);
                height: min(40vh, 280px);
                opacity: .14;
            }
            .guardian-page-watermark-schools {
                right: 2vw;
                bottom: 5vh;
                width: min(50vw, 300px);
                height: min(40vh, 280px);
                opacity: .11;
            }
        }
    </style>
    <script defer src="<?php echo htmlspecialchars(ame_app_url('assets/pwa-register.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
    <script defer src="<?php echo htmlspecialchars(ame_app_url('assets/guardian-portal.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
</head>
<body class="guardian-background" data-api-url="<?php echo htmlspecialchars(ame_app_url('api/guardian-portal.php'), ENT_QUOTES, 'UTF-8'); ?>" data-csrf-token="<?php echo htmlspecialchars(ame_csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
<div class="guardian-page-watermarks" aria-hidden="true">
    <img class="guardian-page-watermark-church" src="<?php echo htmlspecialchars(ame_app_url('assets/brand/ame-methodist-episcopal.svg'), ENT_QUOTES, 'UTF-8'); ?>" alt="">
    <img class="guardian-page-watermark-schools" src="<?php echo htmlspecialchars(ame_app_url('assets/brand/ame-schools-board.svg'), ENT_QUOTES, 'UTF-8'); ?>" alt="">
</div>
<header class="app-header guardian-header">
    <a class="guardian-brand" href="<?php echo htmlspecialchars(ame_app_url('guardian.php'), ENT_QUOTES, 'UTF-8'); ?>" aria-label="AME-SMS guardian portal home">
        <span class="guardian-brand-emblems">
            <img src="<?php echo htmlspecialchars(ame_app_url('assets/brand/ame-methodist-episcopal.svg'), ENT_QUOTES, 'UTF-8'); ?>" alt="African Methodist Episcopal Church" width="32" height="38">
            <span class="guardian-emblem-divider" aria-hidden="true"></span>
            <img src="<?php echo htmlspecialchars(ame_app_url('assets/brand/ame-schools-board.png'), ENT_QUOTES, 'UTF-8'); ?>" alt="AME Schools Board" width="36" height="42">
        </span>
        <span><strong>AME-SMS</strong><small>Guardian portal</small></span>
    </a>
    <nav class="guardian-primary-nav" aria-label="Guardian portal">
        <button type="button" class="guardian-nav-link is-active" data-guardian-view-link="home" aria-current="page">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m3 10 9-7 9 7M5 9v12h14V9M9 21v-7h6v7"/></svg><span>Home</span>
        </button>
        <button type="button" class="guardian-nav-link" data-guardian-view-link="learners">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20v-1.5a6.5 6.5 0 0 1 13 0V20M16 5.2a3.5 3.5 0 0 1 0 6.6M18 14a5.5 5.5 0 0 1 3.5 5.2V20"/></svg><span>Learners</span>
        </button>
        <button type="button" class="guardian-nav-link" data-guardian-view-link="notices">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>
            <span>Notices</span><span id="guardian-notices-badge" class="guardian-replies-badge" hidden aria-live="polite" aria-atomic="true"></span>
        </button>
        <button type="button" class="guardian-nav-link" data-guardian-view-link="meetings">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 14h3M8 17h6"/></svg>
            <span>Meetings</span><span id="guardian-meetings-badge" class="guardian-replies-badge" hidden aria-live="polite" aria-atomic="true"></span>
        </button>
        <button type="button" class="guardian-nav-link" data-guardian-view-link="messages">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8A8.5 8.5 0 0 1 8.7 3.9a8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8z"/></svg>
            <span>Messages</span><span id="guardian-replies-badge" class="guardian-replies-badge" hidden aria-live="polite" aria-atomic="true"></span>
        </button>
    </nav>
    <nav class="guardian-utility-nav" aria-label="Account and connection">
        <span class="guardian-current-date" aria-label="Current date in Eswatini" title="<?php echo htmlspecialchars($currentDate->format('l, j F Y'), ENT_QUOTES, 'UTF-8'); ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg>
            <time datetime="<?php echo htmlspecialchars($currentDate->format('Y-m-d'), ENT_QUOTES, 'UTF-8'); ?>">
                <span class="guardian-date-short"><?php echo htmlspecialchars($currentDate->format('j M'), ENT_QUOTES, 'UTF-8'); ?></span>
                <span class="guardian-date-long"><?php echo htmlspecialchars($currentDate->format('D, j M Y'), ENT_QUOTES, 'UTF-8'); ?></span>
            </time>
        </span>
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
    <section class="guardian-hero" data-guardian-view="home">
        <div class="guardian-hero-top">
            <p class="eyebrow">Private family view</p>
            <span class="guardian-privacy-badge"><span aria-hidden="true">✓</span> Staff-verified access</span>
        </div>
        <h1 id="welcome-heading">Your family dashboard</h1>
        <p>See updates for learners linked to your account, including school-reported disciplinary cases. Only linked learner information is shown—not internal support notes or financial records.</p>
        <div id="portal-status" class="guardian-toast" role="status" aria-live="polite">Loading your linked school information…</div>
    </section>
    <section class="guardian-overview panel" data-guardian-view="home" aria-label="Family overview">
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
        <section id="notices-section" class="panel guardian-panel" data-guardian-view="notices">
            <div class="guardian-section-heading">
                <div><h2>School notices</h2><p class="muted">Important updates from your linked schools.</p></div>
                <span id="notices-badge" class="guardian-count-badge">All caught up</span>
            </div>
            <div id="notices-list" class="stack"></div>
        </section>
        <section id="disciplinary-section" class="panel guardian-panel" data-guardian-view="notices">
            <div class="guardian-section-heading">
                <div><h2>Disciplinary updates</h2><p class="muted">View-only reports from your linked learner’s school. Contact the principal with questions.</p></div>
                <span id="disciplinary-cases-badge" class="guardian-count-badge">No cases</span>
            </div>
            <div id="disciplinary-cases-list" class="stack"></div>
        </section>
        <section class="panel guardian-panel" data-guardian-view="learners">
            <div class="guardian-section-heading">
                <div><h2>Your learners</h2><p class="muted">Recent attendance and school-approved report cards.</p></div>
            </div>
            <div id="students-list" class="student-grid"></div>
        </section>
        <section class="panel guardian-panel" data-guardian-view="meetings">
            <div class="guardian-section-heading">
                <div><h2>Parent/guardian meetings</h2><p class="muted">Let the school know whether you can attend.</p></div>
            </div>
            <div id="meetings-list" class="stack"></div>
        </section>
        <section id="message-school-section" class="panel guardian-panel" data-guardian-view="messages">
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
        <section id="messages-section" class="panel guardian-panel" data-guardian-view="messages">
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
