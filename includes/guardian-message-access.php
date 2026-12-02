<?php

declare(strict_types=1);

function ame_guardian_message_teacher_staff_id(PDO $pdo, array $actor): ?int
{
    $schoolId = (int) ($actor['school_id'] ?? 0);
    if ($schoolId < 1) return null;

    $staff = $pdo->prepare("SELECT id FROM staff_members
        WHERE user_id = :user_id AND school_id = :school_id
          AND staff_category = 'teaching' AND status = 'active'
        LIMIT 1");
    $staff->execute([
        'user_id' => (int) $actor['id'],
        'school_id' => $schoolId,
    ]);
    $staffId = $staff->fetchColumn();

    return $staffId ? (int) $staffId : null;
}

function ame_guardian_message_teacher_scope_sql(): string
{
    return " AND EXISTS (
        SELECT 1
        FROM teacher_class_roster r
        JOIN academic_years ay ON ay.id = r.academic_year_id
            AND ay.school_id = r.school_id AND ay.status = 'active'
        JOIN students assigned_student ON assigned_student.id = r.student_id
            AND assigned_student.school_id = r.school_id AND assigned_student.status = 'active'
        WHERE r.school_id = m.school_id AND r.student_id = m.student_id
          AND r.staff_member_id = :teacher_staff_id
    )
    AND EXISTS (
        SELECT 1
        FROM guardian_student_links l
        JOIN users guardian ON guardian.id = l.guardian_user_id AND guardian.status = 'active'
        JOIN user_assignments ua ON ua.user_id = l.guardian_user_id
            AND ua.school_id = l.school_id AND ua.is_active = 1
        JOIN roles guardian_role ON guardian_role.id = ua.role_id AND guardian_role.code = 'GUARDIAN'
        WHERE l.guardian_user_id = m.guardian_user_id AND l.student_id = m.student_id
          AND l.school_id = m.school_id AND l.status = 'active'
          AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
          AND (ua.active_to IS NULL OR ua.active_to >= CURDATE())
    )";
}
