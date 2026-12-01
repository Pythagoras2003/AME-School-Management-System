<?php

declare(strict_types=1);

function ame_due_meeting_notification_types(DateTimeImmutable $now): array
{
    $hour = (int) $now->format('G');
    $minute = (int) $now->format('i');
    $types = [];

    if ($hour === 8 && $minute <= 4) {
        $types[] = 'daily_8am';
    }
    if ($hour === 10 && $minute <= 4) {
        $types[] = 'daily_10am';
    }

    return $types;
}
