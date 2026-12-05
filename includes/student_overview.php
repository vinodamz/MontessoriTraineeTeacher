<?php
/** Read-only, permission-scoped summaries for the student list and profile. */
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';

/** A missing optional table is unavailable, never an empty successful result. */
function student_overview_rows(string $sql, array $params = [], ?PDO $pdo = null): ?array
{
    try {
        $statement = ($pdo ?? db())->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll();
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Summarize already-listed rows in batches, rechecking their IDs against the
 * same visibility rule as students/view.php. Omitted IDs are not authorized or
 * could not be loaded. Each optional section is null when unavailable; its
 * can_view_* flag distinguishes an absent permission from a failed query.
 *
 * Attendance is this month's recorded marks, not scheduled school days.
 * Learning coverage means active configured skills with a nonblank monthly
 * rating. It is not achievement, readiness, or a normalized historical score.
 * Category averages remain raw stored values, without assuming a rating scale.
 *
 * @return array<int,array<string,mixed>> keyed by student ID
 */
function student_overview_batch(array $user, array $students, ?PDO $pdo = null): array
{
    $admin = ($user['role'] ?? '') === 'admin';
    $hasStudents = user_has_module($user, 'students');
    $hasMontessori = user_has_module($user, 'montessori');
    if (!$admin && !$hasStudents && !$hasMontessori) return [];

    $ids = array_values(array_unique(array_filter(array_map(
        static fn(array $student): int => (int)($student['id'] ?? 0), $students
    ), static fn(int $id): bool => $id > 0)));
    if (!$ids) return [];
    $query = static fn(string $sql, array $params = []): ?array => student_overview_rows($sql, $params, $pdo);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $params = $ids;
    $scope = '';
    if (!$admin && !$hasStudents) {
        $scope = ' AND teacher_id = ?';
        $params[] = (int)($user['id'] ?? 0);
    }
    $visible = $query("SELECT id, teacher_id, grade FROM students WHERE id IN ($placeholders)$scope", $params);
    if ($visible === null || !$visible) return [];

    $out = [];
    $visibleById = [];
    foreach ($visible as $student) {
        $id = (int)$student['id'];
        $visibleById[$id] = $student;
        $out[$id] = [
            'can_view_learning' => $admin || $hasMontessori,
            'can_view_fees' => $admin || $hasStudents,
            'can_view_observations' => $admin || ($hasMontessori && (int)$student['teacher_id'] === (int)($user['id'] ?? 0)),
            'attendance' => null,
            'primary_parent' => null,
            'parents_available' => false,
            'fees' => null,
            'learning' => null,
        ];
    }
    $ids = array_keys($out);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $today = date('Y-m-d');
    $monthStart = date('Y-m-01');
    $monthEnd = date('Y-m-01', strtotime('first day of next month'));

    $attendance = $query("SELECT student_id,
            SUM(status = 'present') AS present, SUM(status = 'late') AS late,
            SUM(status = 'absent') AS absent, SUM(status = 'excused') AS excused,
            SUM(status = 'holiday') AS holiday, COUNT(*) AS total,
            MAX(CASE WHEN attendance_date = ? THEN status END) AS today_status
        FROM attendance WHERE student_id IN ($placeholders)
          AND attendance_date >= ? AND attendance_date < ? GROUP BY student_id",
        array_merge([$today], $ids, [$monthStart, $monthEnd]));
    if ($attendance !== null) {
        foreach ($ids as $id) $out[$id]['attendance'] = [
            'month' => date('Y-m'), 'present' => 0, 'late' => 0, 'absent' => 0,
            'excused' => 0, 'holiday' => 0, 'total' => 0, 'recorded_days' => 0,
            'attended' => 0, 'today_status' => null,
        ];
        foreach ($attendance as $row) {
            $id = (int)$row['student_id'];
            foreach (['present', 'late', 'absent', 'excused', 'holiday', 'total'] as $key) {
                $out[$id]['attendance'][$key] = (int)$row[$key];
            }
            $out[$id]['attendance']['recorded_days'] = (int)$row['total'] - (int)$row['holiday'];
            $out[$id]['attendance']['attended'] = (int)$row['present'] + (int)$row['late'];
            $out[$id]['attendance']['today_status'] = $row['today_status'];
        }
    }

    // Match the primary/fallback ordering already used on the child profile.
    $parents = $query("SELECT id, student_id, name, relation, phone, email
        FROM student_parents WHERE student_id IN ($placeholders)
        ORDER BY is_primary DESC, relation, id", $ids);
    if ($parents !== null) {
        foreach ($ids as $id) $out[$id]['parents_available'] = true;
        foreach ($parents as $parent) {
            $id = (int)$parent['student_id'];
            if ($out[$id]['primary_parent'] !== null) continue;
            unset($parent['student_id']);
            $parent['id'] = (int)$parent['id'];
            $out[$id]['primary_parent'] = $parent;
        }
    }

    if ($admin || $hasStudents) {
        $invoices = $query("SELECT fi.id, fi.student_id, fi.amount, fi.status, fi.due_date,
                COALESCE(SUM(fp.amount), 0) AS paid_total
            FROM fee_invoices fi LEFT JOIN fee_payments fp ON fp.invoice_id = fi.id
            WHERE fi.student_id IN ($placeholders)
            GROUP BY fi.id, fi.student_id, fi.amount, fi.status, fi.due_date", $ids);
        if ($invoices !== null) {
            foreach ($ids as $id) $out[$id]['fees'] = [
                'invoice_count' => 0, 'billed' => 0.0, 'paid' => 0.0,
                'balance' => 0.0, 'overdue' => 0.0, 'status' => 'no_invoices',
            ];
            foreach ($invoices as $invoice) {
                $id = (int)$invoice['student_id'];
                $out[$id]['fees']['invoice_count']++;
                if (in_array($invoice['status'], ['cancelled', 'waived'], true)) continue;
                $amount = (float)$invoice['amount'];
                $paid = (float)$invoice['paid_total'];
                $out[$id]['fees']['billed'] += $amount;
                $out[$id]['fees']['paid'] += $paid;
                $dueDate = (string)($invoice['due_date'] ?? '');
                $parsedDue = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dueDate)
                    ? DateTimeImmutable::createFromFormat('!Y-m-d', $dueDate) : false;
                // This matches the open/partial overdue queue. A credit on a
                // different invoice does not erase this invoice's overdue sum.
                if (in_array($invoice['status'], ['open', 'partial'], true)
                    && $parsedDue && $parsedDue->format('Y-m-d') === $dueDate
                    && $dueDate > '0000-00-00' && $dueDate < $today) {
                    $out[$id]['fees']['overdue'] += max(0, $amount - $paid);
                }
            }
            foreach ($ids as $id) {
                $fees = &$out[$id]['fees'];
                // Keep the existing per-child fee page's aggregate semantics.
                $fees['balance'] = max(0, $fees['billed'] - $fees['paid']);
                $fees['status'] = $fees['invoice_count'] === 0 ? 'no_invoices'
                    : ($fees['overdue'] > 0.009 ? 'overdue' : ($fees['balance'] > 0.009 ? 'due' : 'clear'));
                unset($fees);
            }
        }
    }

    if ($admin || $hasMontessori) {
        $month = current_month_year();
        $grades = array_values(array_unique(array_column($visible, 'grade')));
        $gradePlaceholders = implode(',', array_fill(0, count($grades), '?'));
        $standard = $query("SELECT id, grade, category FROM skill_indicators
            WHERE is_active = 1 AND grade IN ($gradePlaceholders)", $grades);
        $custom = $query("SELECT id, student_id, category FROM student_custom_indicators
            WHERE is_active = 1 AND student_id IN ($placeholders)", $ids);
        $cards = $query("SELECT student_id, indicator_id, is_custom_indicator, rating
            FROM evaluation_cards WHERE student_id IN ($placeholders) AND month_year = ?", array_merge($ids, [$month]));
        $averages = $query("SELECT student_id, category, category_avg FROM assessments
            WHERE student_id IN ($placeholders) AND month_year = ? ORDER BY id", array_merge($ids, [$month]));
        if ($standard !== null && $custom !== null && $cards !== null && $averages !== null) {
            $standardByGrade = [];
            foreach ($standard as $skill) $standardByGrade[$skill['grade']]['std:' . (int)$skill['id']] = $skill['category'];
            $skillsByStudent = [];
            foreach ($visibleById as $id => $student) $skillsByStudent[$id] = $standardByGrade[$student['grade']] ?? [];
            foreach ($custom as $skill) $skillsByStudent[(int)$skill['student_id']]['cust:' . (int)$skill['id']] = $skill['category'];
            foreach ($skillsByStudent as $id => $skills) {
                $categories = [];
                foreach ($skills as $category) {
                    if (!isset($categories[$category])) $categories[$category] = ['name' => $category, 'rated' => 0, 'total' => 0, 'average' => null];
                    $categories[$category]['total']++;
                }
                $out[$id]['learning'] = [
                    'month' => $month, 'assessed' => false, 'rated_skills' => 0,
                    'configured_skills' => count($skills), 'recorded_categories' => 0,
                    'configured_categories' => count($categories), 'categories' => $categories,
                ];
            }
            $rated = [];
            foreach ($cards as $card) {
                $id = (int)$card['student_id'];
                $out[$id]['learning']['assessed'] = true;
                $key = ((int)$card['is_custom_indicator'] ? 'cust:' : 'std:') . (int)$card['indicator_id'];
                // Retired, foreign-grade, unknown and duplicate historical
                // keys never increase current configured-skill coverage.
                if (trim((string)($card['rating'] ?? '')) === '' || !isset($skillsByStudent[$id][$key]) || isset($rated[$id][$key])) continue;
                $rated[$id][$key] = true;
                $category = $skillsByStudent[$id][$key];
                $out[$id]['learning']['categories'][$category]['rated']++;
                $out[$id]['learning']['rated_skills']++;
            }
            foreach ($averages as $average) {
                $id = (int)$average['student_id'];
                $category = $average['category'];
                if (isset($out[$id]['learning']['categories'][$category])) {
                    $out[$id]['learning']['categories'][$category]['average'] = (float)$average['category_avg'];
                }
            }
            foreach ($ids as $id) {
                foreach ($out[$id]['learning']['categories'] as $category) {
                    if ($category['rated'] > 0) $out[$id]['learning']['recorded_categories']++;
                }
                ksort($out[$id]['learning']['categories'], SORT_NATURAL | SORT_FLAG_CASE);
                $out[$id]['learning']['categories'] = array_values($out[$id]['learning']['categories']);
            }
        }
    }
    return $out;
}

/**
 * Recent dated skill entries, using the stricter assessment/progress.php gate.
 * Recording opt-in is intentionally irrelevant to retained observation history.
 * null = forbidden/unavailable; [] = an authorized successful empty result.
 */
function student_overview_observations(array $user, array $student, int $limit = 3, ?PDO $pdo = null): ?array
{
    $admin = ($user['role'] ?? '') === 'admin';
    if (!$admin && !user_has_module($user, 'montessori')) return null;
    $id = (int)($student['id'] ?? 0);
    if ($id <= 0) return null;
    $params = [$id];
    $scope = '';
    if (!$admin) {
        $scope = ' AND teacher_id = ?';
        $params[] = (int)($user['id'] ?? 0);
    }
    $visible = student_overview_rows('SELECT id FROM students WHERE id = ?' . $scope, $params, $pdo);
    if (!$visible) return null;
    $limit = max(1, min(10, $limit));
    return student_overview_rows("SELECT o.id AS observation_id, o.observed_on, o.author_name, o.grade,
            s.category, s.skill_text, s.rating_code, s.rating_label, s.evidence, s.next_steps
        FROM child_observations o JOIN child_observation_skills s ON s.observation_id = o.id
        WHERE o.student_id = ? ORDER BY o.observed_on DESC, o.id DESC, s.id DESC LIMIT $limit", [$id], $pdo);
}
