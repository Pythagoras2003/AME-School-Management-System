<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/teacher-planner.php';

function expectSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . '; expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

expectSame('2026-02-28', ame_teacher_planner_normalize_due_date('2026-02-28'), 'Valid month-end dates should be preserved');
expectSame(null, ame_teacher_planner_normalize_due_date('2026-02-30'), 'Impossible calendar dates must be rejected');
expectSame(null, ame_teacher_planner_normalize_due_date('2026-2-03'), 'Non-canonical dates must be rejected');
expectSame('08:05:00', ame_teacher_planner_normalize_due_time('08:05'), 'Valid task times should be normalized for SQL');
expectSame(null, ame_teacher_planner_normalize_due_time(''), 'A task time should be optional');
expectSame(null, ame_teacher_planner_normalize_due_time('24:00'), 'Out-of-range task times must be rejected');

fwrite(STDOUT, "Teacher planner tests passed.\n");
