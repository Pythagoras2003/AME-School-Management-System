<?php

declare(strict_types=1);

function ame_class_roster_import_class(array $rows, string $fallbackClass): string
{
    $classes = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $className = trim((string) ($row['class_name'] ?? ''));
        if ($className !== '') {
            $classes[mb_strtolower($className, 'UTF-8')] = $className;
        }
    }

    if (count($classes) > 1) {
        throw new InvalidArgumentException('Import one class at a time; all students in the file must have the same class.');
    }

    $className = $classes ? reset($classes) : trim($fallbackClass);
    if (!is_string($className) || $className === '' || strlen($className) > 80) {
        throw new InvalidArgumentException('Provide a valid class name no longer than 80 characters.');
    }

    return $className;
}
