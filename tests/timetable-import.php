<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/timetable-import.php';

function expectSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . '; expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function parseTimetableCsv(string $contents): array
{
    $stream = tmpfile();
    if ($stream === false) throw new RuntimeException('Could not create a temporary CSV stream.');
    fwrite($stream, $contents);
    rewind($stream);
    try {
        return ame_timetable_parse_csv($stream);
    } finally {
        fclose($stream);
    }
}

expectSame(
    [[
        'day_of_week' => 1,
        'starts_at' => '08:00',
        'ends_at' => '08:40',
        'subject' => 'English',
        'class_name' => 'Grade 1',
        'room' => '',
    ]],
    parseTimetableCsv("day_of_week,starts_at,ends_at,subject,class_name,room\nMonday,08:00,08:40,English,Grade 1,\n"),
    'Valid period rows should parse into timetable entries'
);

expectSame(
    6,
    parseTimetableCsv("day_of_week,starts_at,ends_at,subject,class_name,room\nSaturday,08:00,08:40,SiSwati,Grade 2,\n")[0]['day_of_week'],
    'Saturday and named weekdays should be accepted'
);

expectSame(
    'English',
    parseTimetableCsv("\xEF\xBB\xBFday_of_week,starts_at,ends_at,subject,class_name,room\nMonday,08:00,08:40,English,Grade 1,\n")[0]['subject'],
    'Excel CSV files with a UTF-8 byte-order mark should be accepted'
);

$periodRows = "day_of_week,starts_at,ends_at,subject,class_name,room\n";
for ($index = 0; $index < 100; $index++) {
    $periodRows .= "Monday,08:00,08:40,English,Grade 1,\n";
}
expectSame(100, count(parseTimetableCsv($periodRows)), 'The maximum 100 periods should be accepted');

$periodRows .= "Monday,08:00,08:40,English,Grade 1,\n";
$overLimitRejected = false;
try {
    parseTimetableCsv($periodRows);
} catch (DomainException $exception) {
    $overLimitRejected = true;
}
expectSame(true, $overLimitRejected, 'Timetable CSV files with more than 100 periods must be rejected');

foreach ([
    "day,starts_at,ends_at,subject,class_name,room\nMonday,08:00,08:40,English,Grade 1,\n",
    "day_of_week,starts_at,ends_at,subject,class_name,room\nSunday,08:00,08:40,English,Grade 1,\n",
    "day_of_week,starts_at,ends_at,subject,class_name,room\nMonday,09:00,08:40,English,Grade 1,\n",
] as $invalidCsv) {
    try {
        parseTimetableCsv($invalidCsv);
    } catch (DomainException $exception) {
        continue;
    }
    throw new RuntimeException('Invalid timetable CSV data must be rejected.');
}

fwrite(STDOUT, "Timetable import tests passed.\n");
