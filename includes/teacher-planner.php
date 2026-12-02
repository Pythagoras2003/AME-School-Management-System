<?php

declare(strict_types=1);

function ame_teacher_planner_normalize_due_date(string $value): ?string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Africa/Mbabane'));
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date) return null;
    if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) return null;

    return $date->format('Y-m-d') === $value ? $value : null;
}

function ame_teacher_planner_normalize_due_time(string $value): ?string
{
    if ($value === '') return null;

    $time = DateTimeImmutable::createFromFormat('!H:i', $value, new DateTimeZone('Africa/Mbabane'));
    $errors = DateTimeImmutable::getLastErrors();
    if (!$time) return null;
    if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) return null;

    return $time->format('H:i') === $value ? $time->format('H:i:s') : null;
}
