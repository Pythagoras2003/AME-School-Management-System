<?php

declare(strict_types=1);

function ame_action_reminder_sections_for_role(string $roleCode): ?array
{
    $sections = [
        'SYSTEM_ADMIN' => ['issues', 'support', 'term_reports', 'guardian_messages'],
        'PRINCIPAL' => ['issues', 'support', 'term_reports', 'guardian_messages', 'meetings'],
        'SECRETARY' => ['issues', 'support', 'meetings'],
        'TEACHER' => ['issues', 'support', 'guardian_messages', 'meetings'],
        'BURSAR' => ['issues'],
    ];

    return $sections[$roleCode] ?? null;
}

function ame_action_reminder_school_scope(string $alias, ?int $schoolId): array
{
    if (!in_array($alias, ['i', 'n', 'r', 'm', 'sm'], true)) {
        throw new InvalidArgumentException('Unsupported action-reminder table alias.');
    }

    if ($schoolId === null) {
        return ['sql' => '', 'params' => []];
    }

    if ($schoolId < 1) {
        throw new InvalidArgumentException('A valid school is required for this action-reminder scope.');
    }

    return [
        'sql' => " AND {$alias}.school_id = :scope_school_id",
        'params' => ['scope_school_id' => $schoolId],
    ];
}

function ame_action_reminder_teacher_scope(?int $staffId): array
{
    if ($staffId === null) {
        return ['sql' => '', 'params' => []];
    }

    if ($staffId < 1) {
        throw new InvalidArgumentException('A valid teacher is required for this action-reminder scope.');
    }

    return [
        'sql' => ' AND (n.staff_member_id = :creator_staff_id OR n.assigned_to_staff_member_id = :assignee_staff_id)',
        'params' => [
            'creator_staff_id' => $staffId,
            'assignee_staff_id' => $staffId,
        ],
    ];
}

function ame_action_reminder_due_status(string $date, DateTimeImmutable $today): array
{
    $dueDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $today->getTimezone());
    if (!$dueDate || $dueDate->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Action-reminder due dates must use YYYY-MM-DD.');
    }

    $days = (int) $today->diff($dueDate)->format('%r%a');
    if ($days < 0) {
        $overdueDays = abs($days);
        return [
            'status' => 'overdue',
            'detail' => 'Overdue by ' . $overdueDays . ' day' . ($overdueDays === 1 ? '' : 's'),
        ];
    }
    if ($days === 0) {
        return ['status' => 'due_today', 'detail' => 'Due today'];
    }

    return [
        'status' => 'due_soon',
        'detail' => 'Due in ' . $days . ' day' . ($days === 1 ? '' : 's'),
    ];
}
