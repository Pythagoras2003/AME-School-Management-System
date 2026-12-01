<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/meeting-notifications.php';

function ame_dispatch_meeting_notifications(PDO $pdo, string $type, DateTimeImmutable $now, bool $dryRun): int
{
    $isMeetingStart = $type === 'meeting_start';
    $reminderDate = $isMeetingStart ? 'DATE(m.starts_at)' : ':reminder_date';
    $timeCondition = $isMeetingStart
        ? 'm.starts_at >= :start_window AND m.starts_at <= :dispatch_time'
        : 'm.starts_at > :dispatch_time';
    $selectSql = "SELECT DISTINCT m.id AS meeting_id, u.id AS recipient_user_id,
            :notification_type AS notification_type, {$reminderDate} AS reminder_date
        FROM school_meetings m
        JOIN schools s ON s.id = m.school_id AND s.status = 'active'
        JOIN user_assignments ua ON ua.school_id = m.school_id AND ua.is_active = 1
        JOIN users u ON u.id = ua.user_id AND u.status = 'active'
        JOIN roles r ON r.id = ua.role_id
        WHERE m.meeting_type = 'Staff'
          AND r.code IN ('PRINCIPAL', 'SECRETARY', 'TEACHER')
          AND (m.created_by_user_id IS NULL OR m.created_by_user_id <> u.id)
            AND (ua.active_from IS NULL OR ua.active_from <= :active_from_date)
            AND (ua.active_to IS NULL OR ua.active_to >= :active_to_date)
          AND {$timeCondition}";
    $params = [
        'notification_type' => $type,
          'active_from_date' => $now->format('Y-m-d'),
          'active_to_date' => $now->format('Y-m-d'),
        'dispatch_time' => $now->format('Y-m-d H:i:s'),
    ];
    if ($isMeetingStart) {
        $params['start_window'] = $now->modify('-5 minutes')->format('Y-m-d H:i:s');
    } else {
        $params['reminder_date'] = $now->format('Y-m-d');
    }

    if ($dryRun) {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM (' . $selectSql . ') AS due_notifications');
        $statement->execute($params);
        return (int) $statement->fetchColumn();
    }

    $statement = $pdo->prepare('INSERT IGNORE INTO school_meeting_notifications
        (meeting_id, recipient_user_id, notification_type, reminder_date) ' . $selectSql);
    $statement->execute($params);
    return $statement->rowCount();
}

$dryRun = in_array('--dry-run', $argv, true);
$timezone = new DateTimeZone('Africa/Mbabane');
$now = new DateTimeImmutable('now', $timezone);
foreach ($argv as $argument) {
    if (strpos($argument, '--dry-run-at=') !== 0) {
        continue;
    }
    if (!$dryRun) {
        fwrite(STDERR, "--dry-run-at can only be used with --dry-run.\n");
        exit(2);
    }
    $value = substr($argument, strlen('--dry-run-at='));
    $simulatedNow = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $timezone);
    $dateErrors = DateTimeImmutable::getLastErrors();
    $hasDateErrors = $dateErrors !== false
        && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0);
    if (
        $simulatedNow === false
        || $hasDateErrors
        || $simulatedNow->format('Y-m-d H:i:s') !== $value
    ) {
        fwrite(STDERR, "Provide --dry-run-at as YYYY-MM-DD HH:MM:SS.\n");
        exit(2);
    }
    $now = $simulatedNow;
}
$pdo = ame_db();
$lockName = 'ame_meeting_notification_dispatch';
$lock = $pdo->prepare('SELECT GET_LOCK(:lock_name, 0)');
$lock->execute(['lock_name' => $lockName]);
if ((int) $lock->fetchColumn() !== 1) {
    fwrite(STDOUT, "Meeting notification dispatcher is already running.\n");
    exit(0);
}

try {
    $pdo->beginTransaction();
    $counts = [
        'daily_8am' => 0,
        'daily_10am' => 0,
        'meeting_start' => 0,
    ];
    foreach (ame_due_meeting_notification_types($now) as $type) {
        $counts[$type] = ame_dispatch_meeting_notifications($pdo, $type, $now, $dryRun);
    }
    $counts['meeting_start'] = ame_dispatch_meeting_notifications($pdo, 'meeting_start', $now, $dryRun);

    if ($dryRun) {
        $pdo->rollBack();
        fwrite(STDOUT, 'Dry run: ' . array_sum($counts) . " meeting notifications are due.\n");
    } else {
        if ($now->format('H') === '08' && (int) $now->format('i') <= 4) {
            $cutoff = $now->modify('-30 days')->format('Y-m-d');
            $cleanup = $pdo->prepare('DELETE FROM school_meeting_notifications WHERE reminder_date < :cutoff_date');
            $cleanup->execute(['cutoff_date' => $cutoff]);
        }
        $pdo->commit();
        fwrite(STDOUT, 'Created ' . array_sum($counts) . " meeting notifications.\n");
    }
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Meeting notification dispatch failed: ' . $error->getMessage());
    fwrite(STDERR, "Meeting notification dispatch failed. See the PHP error log.\n");
    exit(1);
}
