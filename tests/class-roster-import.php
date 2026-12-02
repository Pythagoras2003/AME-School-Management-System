<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/class-roster-import.php';

function expectRosterImportSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . '; expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function expectRosterImportInvalidArgument(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException($message);
}

expectRosterImportSame(
    'Grade 7',
    ame_class_roster_import_class([['class_name' => 'Grade 7']], '5'),
    'The class in an import file should override the selected class filter'
);
expectRosterImportSame(
    'Grade 5',
    ame_class_roster_import_class([['class_name' => ''], ['student_name' => 'Sample Student']], 'Grade 5'),
    'The selected class should be used when the import has no class values'
);
expectRosterImportInvalidArgument(
    static function (): void {
        ame_class_roster_import_class([['class_name' => 'Grade 5'], ['class_name' => 'Grade 7']], '5');
    },
    'Mixed-class imports should be rejected rather than silently misclassified'
);

fwrite(STDOUT, "Class roster import tests passed.\n");
