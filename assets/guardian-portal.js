'use strict';

(() => {
    const apiUrl = document.body.dataset.apiUrl;
    const csrfToken = document.body.dataset.csrfToken;
    const status = document.getElementById('portal-status');
    const liveData = document.getElementById('live-data-container');
    const offlineCard = document.getElementById('offline-privacy-card');
    const offlineBanner = document.getElementById('offline-banner');
    const connectionStatus = document.getElementById('connection-status');
    const messageForm = document.getElementById('message-form');
    let portalData = null;
    let selectedStudentId = 'all';
    let replyReadObserver = null;
    const markingReplyIds = new Set();
    const failedReplyIds = new Set();

    const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, character => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    })[character]);
    const numericValue = value => {
        const number = Number(value);
        return Number.isFinite(number) ? Math.max(0, number) : 0;
    };
    const safeId = value => {
        const number = Number(value);
        return Number.isSafeInteger(number) && number > 0 ? number : 0;
    };
    const readableStatus = value => {
        const text = String(value ?? '').replace(/_/g, ' ').trim();
        return text ? text.charAt(0).toUpperCase() + text.slice(1) : 'Recorded';
    };

    function setStatus(message, type = 'success') {
        status.textContent = message;
        status.hidden = !message;
        status.classList.toggle('is-error', type === 'error');
    }

    async function request(url, options = {}) {
        const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', ...options });
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(result.message || 'The request could not be completed.');
        }
        return result;
    }

    function updateNavigationBadge(id, count, label) {
        const badge = document.getElementById(id);
        const numericCount = Number(count);
        if (!Number.isSafeInteger(numericCount) || numericCount < 0) {
            badge.textContent = '!';
            badge.hidden = false;
            badge.title = `${label} count is unavailable.`;
            badge.setAttribute('aria-label', badge.title);
            return;
        }
        badge.textContent = numericCount > 99 ? '99+' : String(numericCount);
        badge.hidden = numericCount === 0;
        badge.title = `${numericCount} ${label}`;
        badge.setAttribute('aria-label', badge.title);
    }

    function updateNavigationCounts(counts) {
        updateNavigationBadge('guardian-replies-badge', counts.unread_reply_count, 'unread school replies');
        updateNavigationBadge('guardian-meetings-badge', counts.pending_meeting_count, 'meetings awaiting your response');
        updateNavigationBadge('guardian-notices-badge', counts.unread_notice_count, 'notices to review');
    }

    async function refreshNavigationCounts() {
        if (!navigator.onLine || document.visibilityState !== 'visible') return;
        try {
            const result = await request(`${apiUrl}?action=notification_counts`);
            updateNavigationCounts(result);
        } catch (error) {
            ['guardian-replies-badge', 'guardian-meetings-badge', 'guardian-notices-badge'].forEach(id => {
                const badge = document.getElementById(id);
                updateNavigationBadge(id, Number.NaN, badge.parentElement.textContent.trim());
                badge.title = error.message || 'Guardian notifications could not be refreshed.';
                badge.setAttribute('aria-label', badge.title);
            });
        }
    }

    function setActiveGuardianView(view) {
        document.querySelectorAll('[data-guardian-view]').forEach(section => {
            section.hidden = section.dataset.guardianView !== view;
        });
        document.querySelectorAll('[data-guardian-view-link]').forEach(link => {
            const active = link.dataset.guardianViewLink === view;
            link.classList.toggle('is-active', active);
            if (active) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        });
        if (view === 'messages') observeUnreadReplies();
    }

    async function markReplyRead(messageId, card) {
        if (markingReplyIds.has(messageId) || failedReplyIds.has(messageId)) return;
        markingReplyIds.add(messageId);
        try {
            const formData = new FormData();
            formData.set('action', 'mark_reply_read');
            formData.set('message_id', String(messageId));
            await request(apiUrl, {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrfToken },
                body: formData
            });
            const message = (portalData?.messages || []).find(item => safeId(item.id) === messageId);
            if (message) message.guardian_reply_read_at = new Date().toISOString();
            card.classList.remove('has-unread-reply');
            const marker = card.querySelector('.guardian-new-reply');
            if (marker) marker.remove();
            await refreshNavigationCounts();
        } catch (error) {
            failedReplyIds.add(messageId);
            setStatus(error.message || 'The school reply could not be marked as read.', 'error');
        } finally {
            markingReplyIds.delete(messageId);
        }
    }

    function observeUnreadReplies() {
        if (replyReadObserver) replyReadObserver.disconnect();
        if (!('IntersectionObserver' in window)) return;
        replyReadObserver = new IntersectionObserver(entries => {
            entries.forEach(entry => {
                if (document.visibilityState !== 'visible' || !entry.isIntersecting || entry.intersectionRatio < 0.6) return;
                const messageId = safeId(entry.target.dataset.messageId);
                if (!messageId) return;
                replyReadObserver.unobserve(entry.target);
                markReplyRead(messageId, entry.target);
            });
        }, { threshold: [0.6] });
        document.querySelectorAll('#messages-list .guardian-message-card.has-unread-reply').forEach(card => {
            replyReadObserver.observe(card);
        });
    }

    function selectedStudent() {
        if (!portalData || selectedStudentId === 'all') return null;
        return (portalData.students || []).find(student => safeId(student.student_id) === safeId(selectedStudentId)) || null;
    }

    function forSelectedSchool(records) {
        const student = selectedStudent();
        return student
            ? records.filter(record => safeId(record.school_id) === safeId(student.school_id))
            : records;
    }

    function renderFilters(students) {
        const activeId = String(selectedStudentId);
        const buttons = [{
            id: 'all',
            label: `All linked learners (${students.length})`,
            school: ''
        }, ...students.map(student => ({
            id: String(safeId(student.student_id)),
            label: `${student.first_name} ${student.last_name}`,
            school: student.school_name
        }))];

        document.getElementById('learner-filter-pills').innerHTML = buttons.map(option => `
            <button type="button" class="guardian-filter-pill${option.id === activeId ? ' is-selected' : ''}"
                data-student-filter="${escapeHtml(option.id)}" aria-pressed="${option.id === activeId}">
                <span>${escapeHtml(option.label)}</span>
                ${option.school ? `<small>${escapeHtml(option.school)}</small>` : ''}
            </button>
        `).join('');
    }

    function renderNotices() {
        const notices = forSelectedSchool(portalData.notices || []);
        const unreadCount = notices.filter(notice => !notice.acknowledged_at).length;
        const badge = document.getElementById('notices-badge');
        badge.textContent = unreadCount ? `${unreadCount} to review` : 'All caught up';
        badge.classList.toggle('is-pending', unreadCount > 0);
        document.getElementById('stat-unread-notices').textContent = String(unreadCount);

        document.getElementById('notices-list').innerHTML = notices.map(notice => `
            <article class="guardian-notice${notice.acknowledged_at ? '' : ' is-pending'}">
                <div class="guardian-notice-copy">
                    <div class="guardian-meta">
                        <span class="guardian-school-tag">${escapeHtml(notice.school_name)}</span>
                        <time>${escapeHtml(notice.created_at)}</time>
                    </div>
                    <h3>${escapeHtml(notice.title)}</h3>
                    <p class="message-body">${escapeHtml(notice.body)}</p>
                    ${notice.expires_on ? `<small class="guardian-expiry">Please review by ${escapeHtml(notice.expires_on)}</small>` : ''}
                </div>
                <div class="guardian-notice-action">
                    ${notice.acknowledged_at
                        ? `<span class="guardian-response is-confirmed">Acknowledged · ${escapeHtml(notice.acknowledged_at)}</span>`
                        : `<button class="button secondary small" type="button" data-ack-notice="${safeId(notice.id)}">Acknowledge notice</button>`}
                </div>
            </article>
        `).join('') || '<p class="muted guardian-empty">No current notices for this family view.</p>';
        return unreadCount;
    }

    function renderDisciplinaryCases() {
        const cases = (portalData.disciplinary_cases || []).filter(record =>
            selectedStudentId === 'all' || safeId(record.student_id) === safeId(selectedStudentId)
        );
        document.getElementById('disciplinary-cases-badge').textContent =
            `${cases.length} case${cases.length === 1 ? '' : 's'}`;
        const typeLabels = {
            bullying: 'Bullying',
            fighting: 'Fighting',
            disruption: 'Class disruption',
            property_damage: 'Property damage',
            substance_use: 'Substance-related concern',
            attendance: 'Attendance',
            other: 'Other'
        };
        document.getElementById('disciplinary-cases-list').innerHTML = cases.map(record => `
            <article class="guardian-case-card">
                <div class="guardian-case-heading">
                    <div><span class="guardian-school-tag">${escapeHtml(record.school_name)}</span>
                        <h3>${escapeHtml(record.student_name)} · ${escapeHtml(typeLabels[record.incident_type] || 'Other')}</h3></div>
                    <span class="guardian-status">${escapeHtml(readableStatus(record.status))}</span>
                </div>
                <p class="guardian-case-meta">Incident date: ${escapeHtml(record.incident_date)} · ${escapeHtml(record.academic_year)} · Term ${numericValue(record.term)} · Class ${escapeHtml(record.class_name)}</p>
                <p class="message-body guardian-case-description">${escapeHtml(record.description)}</p>
                ${record.action_taken ? `<div class="guardian-case-action"><strong>School action taken</strong><p class="message-body">${escapeHtml(record.action_taken)}</p></div>` : ''}
                <small class="guardian-case-reporter">Reported by ${escapeHtml(record.teacher_name)} · Added ${escapeHtml(record.created_at)}</small>
            </article>
        `).join('') || '<p class="muted guardian-empty">No disciplinary updates have been reported for this family view.</p>';
    }

    function renderAttendance(student) {
        const attendance = student.attendance_90_days || {};
        const total = numericValue(attendance.recorded_count);
        const present = numericValue(attendance.present_count);
        const absent = numericValue(attendance.absent_count);
        const late = numericValue(attendance.late_count);
        const excused = numericValue(attendance.excused_count);
        const presentPercent = total ? Math.min(100, Math.round((present / total) * 100)) : 0;
        const rows = student.recent_attendance || [];

        return `
            <section class="guardian-subsection">
                <div class="guardian-subsection-heading">
                    <div><h4>Attendance · last 90 days</h4><p>${total} attendance record${total === 1 ? '' : 's'} recorded</p></div>
                    <span class="guardian-attendance-rate">${presentPercent}% present</span>
                </div>
                <div class="guardian-progress" role="progressbar" aria-label="Attendance days marked present"
                    aria-valuemin="0" aria-valuemax="100" aria-valuenow="${presentPercent}">
                    <span style="width:${presentPercent}%"></span>
                </div>
                <div class="guardian-attendance-stats">
                    <div><strong>${present}</strong><span>Present</span></div>
                    <div><strong>${absent}</strong><span>Absent</span></div>
                    <div><strong>${late}</strong><span>Late</span></div>
                    <div><strong>${excused}</strong><span>Excused</span></div>
                </div>
                <details class="guardian-details">
                    <summary>Recent attendance · last 30 days</summary>
                    <p class="muted">Attendance is recorded by class or subject and may not represent a full day.</p>
                    ${rows.length ? `<ul>${rows.map(row => `
                        <li>
                            <div><time>${escapeHtml(row.date)}</time><small>${escapeHtml(row.class_name ? `Class ${row.class_name}` : 'Class not recorded')}${row.subject ? ` · ${escapeHtml(row.subject)}` : ''}</small></div>
                            <span class="status ${String(row.status).toLowerCase() === 'present' ? 'active' : ''}">${escapeHtml(readableStatus(row.status))}</span>
                            ${String(row.status).toLowerCase() === 'absent'
                                ? row.explanation_status
                                    ? `<div class="guardian-attendance-explanation"><strong>${row.explanation_status === 'replied' ? 'School replied' : 'Explanation sent to school'}</strong>${row.explanation_reply ? `<p class="message-body">${escapeHtml(row.explanation_reply)}</p>` : ''}</div>`
                                    : `<details class="guardian-attendance-explanation"><summary>Explain this recorded entry</summary><form data-attendance-explanation="${safeId(row.id)}"><label>Message to the school<textarea name="body" maxlength="2000" rows="2" required placeholder="Share any helpful context for this attendance entry."></textarea></label><button class="button secondary small" type="submit">Send explanation</button></form></details>`
                                : ''}
                        </li>`).join('')}</ul>`
                        : '<p class="muted">No attendance records are available for this period.</p>'}
                </details>
            </section>
        `;
    }

    function renderReports(student) {
        const reports = student.report_cards || [];
        return `
            <section class="guardian-subsection guardian-reports">
                <div class="guardian-subsection-heading">
                    <div><h4>Approved report cards</h4><p>Only reports approved by the school are shown.</p></div>
                    <span class="guardian-report-count">${reports.length} available</span>
                </div>
                <div class="guardian-report-list">
                    ${reports.map(report => {
                        const average = report.overall_average === null || report.overall_average === ''
                            ? '—'
                            : `${numericValue(report.overall_average).toFixed(1)}%`;
                        return `<article class="guardian-report-row">
                            <div><strong>${escapeHtml(report.academic_year)} · Term ${numericValue(report.term)}</strong>
                                <small>${escapeHtml(report.approved_at ? `Approved ${report.approved_at}` : 'Approved by the school')}</small></div>
                            <span class="guardian-report-grade">${escapeHtml(report.grade || average)}</span>
                            <p>${escapeHtml(report.descriptor || 'Approved report card')}</p>
                            ${report.promotion_status ? `<small class="guardian-promotion">${escapeHtml(readableStatus(report.promotion_status))}</small>` : ''}
                        </article>`;
                    }).join('') || '<p class="muted guardian-empty">No approved report cards are available yet.</p>'}
                </div>
            </section>
        `;
    }

    function renderStudents() {
        const students = (portalData.students || []).filter(student =>
            selectedStudentId === 'all' || safeId(student.student_id) === safeId(selectedStudentId)
        );
        document.getElementById('students-list').innerHTML = students.map(student => `
            <article class="guardian-student-card">
                <div class="guardian-student-heading">
                    <div class="guardian-avatar" aria-hidden="true">${escapeHtml(`${String(student.first_name || '').charAt(0)}${String(student.last_name || '').charAt(0)}`.toUpperCase())}</div>
                    <div class="guardian-student-identity">
                        <h3>${escapeHtml(student.first_name)} ${escapeHtml(student.last_name)}</h3>
                        <p>${escapeHtml(student.school_name)} <span aria-hidden="true">·</span> Student no. ${escapeHtml(student.student_number)}</p>
                    </div>
                    <span class="guardian-status">${escapeHtml(readableStatus(student.student_status))}</span>
                </div>
                ${renderAttendance(student)}
                ${renderReports(student)}
            </article>
        `).join('') || '<p class="muted guardian-empty">No active learner links are set up. Contact the school office to verify your learner links.</p>';
    }

    function renderMeetings() {
        const meetings = forSelectedSchool(portalData.meetings || []);
        document.getElementById('stat-upcoming-meetings').textContent = String(meetings.length);
        document.getElementById('meetings-list').innerHTML = meetings.map(meeting => {
            const response = meeting.guardian_response;
            return `<article class="guardian-meeting">
                <div class="guardian-meeting-heading">
                    <div><span class="guardian-school-tag">${escapeHtml(meeting.school_name)}</span>
                        <h3>${escapeHtml(meeting.title)}</h3></div>
                    <span class="guardian-response${response ? ' is-confirmed' : ''}">${response ? escapeHtml(readableStatus(response)) : 'Response requested'}</span>
                </div>
                <div class="guardian-meeting-details">
                    <p><strong>Date &amp; time</strong><span>${escapeHtml(meeting.starts_at)}${meeting.ends_at ? ` – ${escapeHtml(meeting.ends_at)}` : ''}</span></p>
                    <p><strong>Venue</strong><span>${escapeHtml(meeting.venue || 'To be confirmed')}</span></p>
                </div>
                <div class="guardian-meeting-actions">
                    <button class="button secondary small" type="button" data-meeting-id="${safeId(meeting.id)}" data-response="attending"${response === 'attending' ? ' aria-pressed="true"' : ''}>I will attend</button>
                    <button class="button quiet small" type="button" data-meeting-id="${safeId(meeting.id)}" data-response="not_attending"${response === 'not_attending' ? ' aria-pressed="true"' : ''}>Cannot attend</button>
                </div>
            </article>`;
        }).join('') || '<p class="muted guardian-empty">No upcoming parent/guardian meetings are scheduled.</p>';
    }

    function renderMessages() {
        const messages = (portalData.messages || []).filter(message =>
            selectedStudentId === 'all' || safeId(message.student_id) === safeId(selectedStudentId)
        );
        document.getElementById('thread-count').textContent = `${messages.length} message${messages.length === 1 ? '' : 's'}`;
        document.getElementById('messages-list').innerHTML = messages.map(message => {
            const hasUnreadReply = Boolean(message.staff_reply) && !message.guardian_reply_read_at;
            return `
            <article class="guardian-message-card${hasUnreadReply ? ' has-unread-reply' : ''}" data-message-id="${safeId(message.id)}">
                <div class="guardian-message-heading">
                    <div><h3>${escapeHtml(message.subject)}</h3>
                        <small>${escapeHtml(message.school_name)} · ${escapeHtml(message.student_first_name)} ${escapeHtml(message.student_last_name)} · ${escapeHtml(message.created_at)}</small></div>
                    <span class="guardian-status">${escapeHtml(readableStatus(message.status))}</span>
                </div>
                <p class="message-body">${escapeHtml(message.body)}</p>
                ${message.staff_reply
                    ? `<div class="guardian-school-reply"><strong>School reply</strong>${hasUnreadReply ? '<span class="guardian-new-reply">New reply · will mark read when viewed</span>' : ''}<p class="message-body">${escapeHtml(message.staff_reply)}</p><small>${escapeHtml(message.replied_at || '')}</small></div>`
                    : '<p class="guardian-waiting">Waiting for the school to reply.</p>'}
            </article>
        `}).join('') || '<p class="muted guardian-empty">You have not sent a message in this family view yet.</p>';
        observeUnreadReplies();
    }

    function render(data) {
        portalData = data;
        const students = Array.isArray(data.students) ? data.students : [];
        if (selectedStudentId !== 'all' && !students.some(student => safeId(student.student_id) === safeId(selectedStudentId))) {
            selectedStudentId = 'all';
        }
        document.getElementById('welcome-heading').textContent = `Welcome, ${data.guardian_name}`;
        document.getElementById('stat-linked-learners').textContent = String(students.length);
        renderFilters(students);
        renderNotices();
        renderDisciplinaryCases();
        renderStudents();
        renderMeetings();
        renderMessages();

        const studentSelect = document.getElementById('message-student');
        studentSelect.innerHTML = students.map(student =>
            `<option value="${safeId(student.student_id)}">${escapeHtml(student.first_name)} ${escapeHtml(student.last_name)} — ${escapeHtml(student.school_name)}</option>`
        ).join('') || '<option value="">No linked learners available</option>';
        studentSelect.disabled = students.length === 0;
        messageForm.querySelector('button[type="submit"]').disabled = students.length === 0;
        liveData.hidden = false;
        offlineCard.hidden = true;
    }

    function clearPortalDataForPrivacy() {
        portalData = null;
        selectedStudentId = 'all';
        document.getElementById('welcome-heading').textContent = 'Your family dashboard';
        document.getElementById('learner-filter-pills').replaceChildren();
        ['notices-list', 'disciplinary-cases-list', 'students-list', 'meetings-list', 'messages-list'].forEach(id => {
            document.getElementById(id).replaceChildren();
        });
        document.getElementById('stat-unread-notices').textContent = '—';
        document.getElementById('stat-upcoming-meetings').textContent = '—';
        document.getElementById('stat-linked-learners').textContent = '—';
        document.getElementById('notices-badge').textContent = '—';
        document.getElementById('disciplinary-cases-badge').textContent = '—';
        document.getElementById('thread-count').textContent = '—';
        ['guardian-replies-badge', 'guardian-meetings-badge', 'guardian-notices-badge'].forEach(id => {
            const badge = document.getElementById(id);
            badge.hidden = true;
            badge.textContent = '';
        });
        document.getElementById('message-student').replaceChildren();
        messageForm.reset();
        messageForm.querySelector('button[type="submit"]').disabled = true;
    }

    function enterOfflineMode() {
        connectionStatus.textContent = 'Offline';
        connectionStatus.classList.add('offline');
        offlineBanner.hidden = false;
        liveData.hidden = true;
        offlineCard.hidden = false;
        clearPortalDataForPrivacy();
        setStatus('Live family records are hidden while offline. Reconnect to load them again.');
    }

    function updateOnlineStatus() {
        const online = navigator.onLine;
        connectionStatus.textContent = online ? 'Online' : 'Offline';
        connectionStatus.classList.toggle('offline', !online);
        if (online) {
            offlineBanner.hidden = true;
        } else {
            enterOfflineMode();
        }
    }

    async function loadPortal(successMessage = '') {
        if (!navigator.onLine) {
            enterOfflineMode();
            return;
        }
        setStatus(portalData ? 'Refreshing family updates…' : 'Loading your linked school information…');
        try {
            const data = await request(apiUrl);
            if (!navigator.onLine) {
                enterOfflineMode();
                return;
            }
            failedReplyIds.clear();
            render(data);
            refreshNavigationCounts();
            setStatus(successMessage);
        } catch (error) {
            if (!navigator.onLine) {
                enterOfflineMode();
                return;
            }
            setStatus(error.message, 'error');
        }
    }

    document.getElementById('learner-filter-pills').addEventListener('click', event => {
        const target = event.target instanceof Element ? event.target.closest('[data-student-filter]') : null;
        if (!target || !portalData) return;
        selectedStudentId = target.dataset.studentFilter;
        render(portalData);
    });

    document.querySelector('.guardian-primary-nav').addEventListener('click', event => {
        const target = event.target instanceof Element ? event.target.closest('[data-guardian-view-link]') : null;
        if (!target) return;
        setActiveGuardianView(target.dataset.guardianViewLink);
    });

    document.getElementById('reconnect-button').addEventListener('click', () => loadPortal());
    document.getElementById('offline-retry-button').addEventListener('click', () => loadPortal());

    document.addEventListener('click', async event => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;
        const acknowledgeButton = target.closest('[data-ack-notice]');
        const meetingButton = target.closest('[data-meeting-id]');
        const actionButton = acknowledgeButton || meetingButton;
        if (!actionButton || actionButton.disabled) return;

        const formData = new FormData();
        if (acknowledgeButton) {
            formData.set('action', 'acknowledge_notice');
            formData.set('notice_id', acknowledgeButton.dataset.ackNotice);
        } else {
            formData.set('action', 'meeting_response');
            formData.set('meeting_id', meetingButton.dataset.meetingId);
            formData.set('response', meetingButton.dataset.response);
        }
        actionButton.disabled = true;
        setStatus('Saving your response…');
        try {
            const result = await request(apiUrl, {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrfToken },
                body: formData
            });
            await loadPortal(result.message);
        } catch (error) {
            actionButton.disabled = false;
            setStatus(error.message, 'error');
        }
    });

    messageForm.addEventListener('submit', async event => {
        event.preventDefault();
        const form = event.currentTarget;
        const button = form.querySelector('button[type="submit"]');
        if (button.disabled || !navigator.onLine) {
            if (!navigator.onLine) enterOfflineMode();
            return;
        }
        const originalLabel = button.textContent;
        button.disabled = true;
        button.textContent = 'Sending…';
        setStatus('Sending your message…');
        const formData = new FormData(form);
        formData.set('action', 'send_message');
        try {
            const result = await request(apiUrl, {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrfToken },
                body: formData
            });
            form.reset();
            await loadPortal(result.message);
        } catch (error) {
            setStatus(error.message, 'error');
        } finally {
            button.textContent = originalLabel;
            button.disabled = !portalData || !portalData.students || portalData.students.length === 0;
        }
    });

    liveData.addEventListener('submit', async event => {
        const form = event.target instanceof Element ? event.target.closest('form[data-attendance-explanation]') : null;
        if (!form) return;
        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        if (button.disabled || !navigator.onLine) {
            if (!navigator.onLine) enterOfflineMode();
            return;
        }
        button.disabled = true;
        button.textContent = 'Sending…';
        const formData = new FormData(form);
        formData.set('action', 'send_attendance_explanation');
        formData.set('attendance_id', form.dataset.attendanceExplanation);
        try {
            const result = await request(apiUrl, {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrfToken },
                body: formData
            });
            await loadPortal(result.message);
        } catch (error) {
            button.disabled = false;
            button.textContent = 'Send explanation';
            setStatus(error.message, 'error');
        }
    });

    window.addEventListener('offline', updateOnlineStatus);
    window.addEventListener('online', () => {
        updateOnlineStatus();
        loadPortal();
        refreshNavigationCounts();
    });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            refreshNavigationCounts();
            observeUnreadReplies();
        }
    });
    document.getElementById('messages-list').addEventListener('click', event => {
        if ('IntersectionObserver' in window) return;
        const card = event.target instanceof Element
            ? event.target.closest('.guardian-message-card.has-unread-reply')
            : null;
        if (card) markReplyRead(safeId(card.dataset.messageId), card);
    });
    window.setInterval(refreshNavigationCounts, 30000);
    setActiveGuardianView('home');
    updateOnlineStatus();
    if (navigator.onLine) {
        loadPortal();
        refreshNavigationCounts();
    }
})();
