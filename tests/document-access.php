<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/document-access.php';

function expectDocumentAccessSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . '; expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

expectDocumentAccessSame(
    [
        'sql' => ' AND d.school_id = :document_school_id AND (d.category <> \'Teacher Records\' OR d.uploaded_by_user_id = :document_owner_user_id)',
        'params' => ['document_school_id' => 42, 'document_owner_user_id' => 12],
    ],
    ame_document_visibility_scope(['id' => 12, 'school_id' => 42, 'role_code' => 'TEACHER', 'is_admin' => false]),
    'Teachers should only see their own Teacher Records within their school'
);
expectDocumentAccessSame(
    [
        'sql' => ' AND d.school_id = :document_school_id',
        'params' => ['document_school_id' => 42],
    ],
    ame_document_visibility_scope(['id' => 13, 'school_id' => 42, 'role_code' => 'PRINCIPAL', 'is_admin' => false]),
    'Principals should see Teacher Records in their assigned school'
);
expectDocumentAccessSame(
    [
        'sql' => ' AND d.school_id = :document_school_id AND d.category <> \'Teacher Records\'',
        'params' => ['document_school_id' => 42],
    ],
    ame_document_visibility_scope(['id' => 14, 'school_id' => 42, 'role_code' => 'SECRETARY', 'is_admin' => false]),
    'Other school roles should not see Teacher Records'
);
expectDocumentAccessSame(
    ['sql' => '', 'params' => []],
    ame_document_visibility_scope(['id' => 1, 'school_id' => null, 'role_code' => 'SYSTEM_ADMIN', 'is_admin' => true]),
    'System administrators should retain repository-wide document access'
);

fwrite(STDOUT, "Document access tests passed.\n");
