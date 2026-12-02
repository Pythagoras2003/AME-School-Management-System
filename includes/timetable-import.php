<?php

declare(strict_types=1);

function ame_timetable_parse_csv(mixed $stream): array
{
    if (!is_resource($stream)) {
        throw new DomainException('The timetable CSV could not be read.');
    }

    $headers = fgetcsv($stream, null, ',', '"', '');
    if (!is_array($headers)) {
        throw new DomainException('The CSV file is empty.');
    }
    if (isset($headers[0])) $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]) ?? (string) $headers[0];
    foreach ($headers as $header) {
        if (!mb_check_encoding((string) $header, 'UTF-8')) {
            throw new DomainException('The CSV header must use UTF-8 encoding.');
        }
    }
    $headers = array_map(static fn ($header): string => strtolower(trim((string) $header)), $headers);
    if ($headers !== ['day_of_week', 'starts_at', 'ends_at', 'subject', 'class_name', 'room']) {
        throw new DomainException('Use the downloaded CSV template with columns: day_of_week, starts_at, ends_at, subject, class_name, room.');
    }

    $dayNumbers = [
        'monday' => 1,
        'tuesday' => 2,
        'wednesday' => 3,
        'thursday' => 4,
        'friday' => 5,
        'saturday' => 6,
        '1' => 1,
        '2' => 2,
        '3' => 3,
        '4' => 4,
        '5' => 5,
        '6' => 6,
    ];
    $rows = [];
    $lineNumber = 1;
    while (($record = fgetcsv($stream, null, ',', '"', '')) !== false) {
        $lineNumber++;
        if (count($record) === 1 && trim((string) $record[0]) === '') continue;
        if (count($record) !== 6) {
            throw new DomainException('CSV row ' . $lineNumber . ' must contain six columns.');
        }
        foreach ($record as $value) {
            if (!mb_check_encoding((string) $value, 'UTF-8')) {
                throw new DomainException('CSV row ' . $lineNumber . ' must use UTF-8 encoding.');
            }
        }

        $day = $dayNumbers[strtolower(trim((string) $record[0]))] ?? null;
        $startsAt = trim((string) $record[1]);
        $endsAt = trim((string) $record[2]);
        $subject = trim((string) $record[3]);
        $className = trim((string) $record[4]);
        $room = trim((string) $record[5]);
        if (!$day
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $startsAt)
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $endsAt)
            || $endsAt <= $startsAt
            || $subject === ''
            || $className === ''
            || mb_strlen($subject, 'UTF-8') > 120
            || mb_strlen($className, 'UTF-8') > 80
            || mb_strlen($room, 'UTF-8') > 80) {
            throw new DomainException('CSV row ' . $lineNumber . ' has an invalid day, time, subject, class, or room.');
        }

        $rows[] = [
            'day_of_week' => $day,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'subject' => $subject,
            'class_name' => $className,
            'room' => $room,
        ];
        if (count($rows) > 100) {
            throw new DomainException('A timetable CSV may contain no more than 100 periods.');
        }
    }

    if (!$rows) {
        throw new DomainException('The CSV file has no timetable periods.');
    }

    return $rows;
}
