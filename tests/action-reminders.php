<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/action-reminders.php';
require_once __DIR__ . '/../includes/meeting-notifications.php';

function expectSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . '; expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function expectInvalidArgument(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException($message);
}

expectSame(
    ['issues', 'support', 'term_reports', 'guardian_messages'],
    ame_action_reminder_sections_for_role('SYSTEM_ADMIN'),
    'System Admin should receive oversight reminders'
);
expectSame(
    ['issues', 'support', 'term_reports', 'guardian_messages', 'meetings'],
    ame_action_reminder_sections_for_role('PRINCIPAL'),
    'Principal should receive school-level reminders'
);
expectSame(
    ['issues', 'support', 'meetings'],
    ame_action_reminder_sections_for_role('SECRETARY'),
    'Secretary should receive staff meeting notifications'
);
expectSame(
    ['issues', 'support', 'guardian_messages', 'meetings'],
    ame_action_reminder_sections_for_role('TEACHER'),
    'Teachers should receive parent message and staff meeting reminders'
);
expectSame(['issues'], ame_action_reminder_sections_for_role('BURSAR'), 'Bursar should only receive issue reminders');
expectSame(null, ame_action_reminder_sections_for_role('GUARDIAN'), 'Guardian should not receive staff reminders');

expectSame(
    ['sql' => '', 'params' => []],
    ame_action_reminder_school_scope('i', null),
    'System-wide scope should not add a school filter'
);
expectSame(
    ['sql' => ' AND r.school_id = :scope_school_id', 'params' => ['scope_school_id' => 42]],
    ame_action_reminder_school_scope('r', 42),
    'School-scoped reminder queries must bind the assigned school'
);
expectSame(
    ['sql' => ' AND sm.school_id = :scope_school_id', 'params' => ['scope_school_id' => 42]],
    ame_action_reminder_school_scope('sm', 42),
    'Meeting notifications must be limited to the assigned school'
);
expectInvalidArgument(
    static function (): void {
        ame_action_reminder_school_scope('r; DROP TABLE schools', 42);
    },
    'Unknown table aliases must be rejected'
);
expectSame(
    [
        'sql' => ' AND (n.staff_member_id = :creator_staff_id OR n.assigned_to_staff_member_id = :assignee_staff_id)',
        'params' => ['creator_staff_id' => 12, 'assignee_staff_id' => 12],
    ],
    ame_action_reminder_teacher_scope(12),
    'Teacher support reminders must be limited to created or assigned cases'
);

$today = new DateTimeImmutable('2026-12-01', new DateTimeZone('Africa/Mbabane'));
expectSame(
    ['status' => 'overdue', 'detail' => 'Overdue by 1 day'],
    ame_action_reminder_due_status('2026-11-30', $today),
    'Past reminders should be identified as overdue'
);
expectSame(
    ['status' => 'due_today', 'detail' => 'Due today'],
    ame_action_reminder_due_status('2026-12-01', $today),
    'Reminders due today should be identified separately'
);
expectSame(
    ['status' => 'due_soon', 'detail' => 'Due in 7 days'],
    ame_action_reminder_due_status('2026-12-08', $today),
    'Upcoming reminders should be described with the number of days remaining'
);
expectInvalidArgument(
    static function () use ($today): void {
        ame_action_reminder_due_status('2026-12-32', $today);
    },
    'Invalid due dates must be rejected'
);

$timezone = new DateTimeZone('Africa/Mbabane');
expectSame(
    ['daily_8am'],
    ame_due_meeting_notification_types(new DateTimeImmutable('2026-12-01 08:00:00', $timezone)),
    'The 8:00 AM reminder should be scheduled'
);
expectSame(
    ['daily_8am'],
    ame_due_meeting_notification_types(new DateTimeImmutable('2026-12-01 08:04:00', $timezone)),
    'The 8:00 AM reminder should tolerate a short scheduler delay'
);
expectSame(
    [],
    ame_due_meeting_notification_types(new DateTimeImmutable('2026-12-01 08:05:00', $timezone)),
    'The 8:00 AM reminder should not be sent outside its grace window'
);
expectSame(
    ['daily_10am'],
    ame_due_meeting_notification_types(new DateTimeImmutable('2026-12-01 10:00:00', $timezone)),
    'The 10:00 AM reminder should be scheduled'
);
expectSame(
    [],
    ame_due_meeting_notification_types(new DateTimeImmutable('2026-12-01 11:00:00', $timezone)),
    'No morning reminder should be scheduled at other times'
);

fwrite(STDOUT, "Action reminder tests passed.\n");
