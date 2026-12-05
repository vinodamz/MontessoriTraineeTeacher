<?php
/** Read-only global search, bounded and scoped to the existing destination pages. */
declare(strict_types=1);

require_once __DIR__ . '/class_attendance.php';
require_once __DIR__ . '/staff.php';

function workspace_search_can_access(array $user): bool
{
    return class_attendance_can_open($user) || user_has_module($user, 'staff');
}

/** Search literal text: user-entered SQL LIKE wildcards must not enumerate records. */
function workspace_search_pattern(string $query): string
{
    return '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
}

/**
 * The class helpers encode the same students/montessori gate and own-class rule
 * as students/index.php and students/view.php. Staff access also requires the
 * module AND staff_can_view(): the staff module alone never grants a roster.
 * Injecting PDO lets permission tests exercise real queries on isolated data.
 */
function workspace_search_results(PDO $pdo, array $user, string $query): array
{
    $query = trim($query);
    if (!workspace_search_can_access($user) || mb_strlen($query) < 2) return [];
    $pattern = workspace_search_pattern(mb_substr($query, 0, 100));
    $results = [];

    if (class_attendance_can_open($user)) {
        $scope = '';
        $params = [];
        if (!class_attendance_can_mark_any($user)) {
            $scope = ' AND s.teacher_id = :viewer';
            $params[':viewer'] = (int)$user['id'];
        }
        $children = $pdo->prepare("SELECT s.id, s.first_name, s.last_name, s.grade
            FROM students s
            WHERE (CONCAT(s.first_name, ' ', s.last_name) LIKE :name ESCAPE '!'
                OR s.admission_number LIKE :admission ESCAPE '!')" . $scope . "
            ORDER BY s.first_name, s.last_name, s.id LIMIT 10");
        $children->execute($params + [':name' => $pattern, ':admission' => $pattern]);
        foreach ($children->fetchAll(PDO::FETCH_ASSOC) as $child) {
            $results[] = [
                'type' => 'child',
                'label' => trim($child['first_name'] . ' ' . $child['last_name']),
                'detail' => (string)$child['grade'],
                'url' => '/students/view.php?id=' . (int)$child['id'],
            ];
        }

        // Join through the same scoped student, including when a guardian has
        // more than one child. Never return unrelated children or contact data.
        $families = $pdo->prepare("SELECT p.name, p.relation, s.id, s.first_name, s.last_name
            FROM student_parents p JOIN students s ON s.id = p.student_id
            WHERE p.name LIKE :name ESCAPE '!'" . $scope . "
            ORDER BY p.name, s.first_name, s.last_name, p.id LIMIT 10");
        $families->execute($params + [':name' => $pattern]);
        foreach ($families->fetchAll(PDO::FETCH_ASSOC) as $family) {
            $results[] = [
                'type' => 'family',
                'label' => (string)$family['name'],
                'detail' => ucfirst((string)$family['relation']) . ' · '
                    . trim($family['first_name'] . ' ' . $family['last_name']),
                'url' => '/students/view.php?id=' . (int)$family['id'],
            ];
        }
    }

    if (user_has_module($user, 'staff')) {
        $scope = staff_is_admin($user) ? '' : ' AND u.id = :viewer';
        $params = [':name' => $pattern];
        if ($scope !== '') $params[':viewer'] = (int)$user['id'];
        $staff = $pdo->prepare("SELECT u.id, u.name, u.role
            FROM users u
            WHERE (u.role IN ('admin', 'teacher', 'non_teaching')
                OR FIND_IN_SET('staff', u.modules) > 0)
                AND u.name LIKE :name ESCAPE '!'" . $scope . "
            ORDER BY u.active DESC, u.name, u.id LIMIT 10");
        $staff->execute($params);
        foreach ($staff->fetchAll(PDO::FETCH_ASSOC) as $member) {
            if (!staff_can_view($user, (int)$member['id'])) continue;
            $results[] = [
                'type' => 'staff',
                'label' => (string)$member['name'],
                'detail' => role_label((string)$member['role']),
                'url' => '/staff/view.php?id=' . (int)$member['id'],
            ];
        }
    }

    return $results;
}
