<?php

declare(strict_types=1);

function ame_document_visibility_scope(array $user): array
{
    $isAdmin = !empty($user['is_admin']);
    $roleCode = (string) ($user['role_code'] ?? '');
    $sql = '';
    $params = [];

    if (!$isAdmin) {
        $sql .= ' AND d.school_id = :document_school_id';
        $params['document_school_id'] = (int) ($user['school_id'] ?? 0);
    }

    if ($roleCode === 'TEACHER') {
        $sql .= " AND (d.category <> 'Teacher Records' OR d.uploaded_by_user_id = :document_owner_user_id)";
        $params['document_owner_user_id'] = (int) ($user['id'] ?? 0);
    } elseif (!$isAdmin && $roleCode !== 'PRINCIPAL') {
        $sql .= " AND d.category <> 'Teacher Records'";
    }

    return ['sql' => $sql, 'params' => $params];
}
