<?php
/**
 * students/index.php — students list with search + grade/teacher/active filters.
 *
 * Visible to anyone with the `students` module OR the `montessori` module
 * (assessment teachers see the same list so they can find a student fast).
 * Admins implicitly have access.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$user = require_login();
if (!user_has_module($user, 'students') && !user_has_module($user, 'montessori')) {
    http_response_code(403);
    echo 'Forbidden — you do not have access to the students module.';
    exit;
}

// ---------- Filters --------------------------------------------------------
$q          = trim($_GET['q'] ?? '');
$gradeIn    = $_GET['grade'] ?? '';
$teacherIn  = isset($_GET['teacher_id']) ? (int)$_GET['teacher_id'] : 0;
$activeIn   = $_GET['active'] ?? 'active';  // 'active' | 'inactive' | 'all'

$validGrades   = grade_names();
$gradeFilter   = in_array($gradeIn, $validGrades, true) ? $gradeIn : '';

// Academic year + enrollment-status filters. Default to the LATEST year
// in the dropdown — academic_years_in_use() puts the upcoming year first,
// so during admissions season (April–May) the page lands on the year the
// team is currently enrolling for. Outside that window it lands on the
// most-recent year with student data.
$availableYears = academic_years_in_use();
$defaultYear    = $availableYears[0] ?? current_academic_year();
$yearIn = $_GET['year'] ?? $defaultYear;
if ($yearIn !== '' && $yearIn !== 'all' && !in_array($yearIn, $availableYears, true)) {
    $yearIn = $defaultYear;
}
$statusIn = $_GET['status'] ?? 'enrolled';   // 'enrolled' | 'left' | 'all' | specific code
$STATUSES_LEFT = ['withdrawn', 'graduated', 'on_break'];

// Intake-pending rows are created with is_active=0 (see students/intake_new.php)
// so the default active filter would otherwise hide them. When the admin
// explicitly asks for status=intake_pending, relax the active filter to
// include inactive rows. The same applies to the "left" bucket (graduated /
// withdrawn / on_break — those rows are typically inactive too).
if ($statusIn === 'intake_pending' || $statusIn === 'left') {
    $activeIn = 'all';
}

$where  = [];
$params = [];

if ($q !== '') {
    // A named placeholder may appear only once per statement: db() runs with
    // EMULATE_PREPARES off, and a native prepare rejects a repeat.
    $where[] = "(s.first_name LIKE :q1 OR s.last_name LIKE :q2 OR s.admission_number LIKE :q3)";
    $params[':q1'] = '%' . $q . '%';
    $params[':q2'] = '%' . $q . '%';
    $params[':q3'] = '%' . $q . '%';
}
if ($gradeFilter !== '') {
    $where[] = "s.grade = :g";
    $params[':g'] = $gradeFilter;
}
if ($teacherIn > 0) {
    $where[] = "s.teacher_id = :tid";
    $params[':tid'] = $teacherIn;
}
if ($activeIn === 'active') {
    $where[] = "COALESCE(s.is_active, 1) = 1";
} elseif ($activeIn === 'inactive') {
    $where[] = "COALESCE(s.is_active, 1) = 0";
}
if ($yearIn !== '' && $yearIn !== 'all') {
    $where[] = "s.academic_year = :ay";
    $params[':ay'] = $yearIn;
}
if ($statusIn === 'enrolled') {
    $where[] = "COALESCE(s.enrollment_status, 'enrolled') = 'enrolled'";
} elseif ($statusIn === 'left') {
    $where[] = "s.enrollment_status IN ('withdrawn','graduated','on_break')";
} elseif (array_key_exists($statusIn, ENROLLMENT_STATUSES)) {
    $where[] = "s.enrollment_status = :es";
    $params[':es'] = $statusIn;
}

// Non-admins without the students module (i.e. assessment teachers viewing the
// list) only see their own students, mirroring assessment/index.php behaviour.
if ($user['role'] !== 'admin' && !user_has_module($user, 'students')) {
    $where[] = "s.teacher_id = :me";
    $params[':me'] = $user['id'];
}

$sql = "
    SELECT s.id, s.admission_number, s.first_name, s.last_name, s.grade, s.section, s.gender,
           s.dob, s.joining_date, s.photo_path, s.is_active, s.teacher_id,
           s.academic_year, s.enrollment_status, s.withdrawal_reason,
           u.name AS teacher_name
    FROM students s
    LEFT JOIN users u ON u.id = s.teacher_id
    " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
    ORDER BY " . grade_sql_order('s.grade') . ",
             s.first_name, s.last_name
";
$stmt = db()->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll();

// Teachers list for the filter dropdown.
$teachers = db()->query("
    SELECT id, name FROM users
    WHERE active = 1
      AND (role = 'admin' OR FIND_IN_SET('montessori', modules) > 0)
    ORDER BY name
")->fetchAll();

// Grade totals retain every other filter and the same permission scope. The
// selected grade is deliberately omitted so neighboring tabs remain useful.
$gradeCountWhere = array_values(array_filter($where, static fn(string $clause): bool => $clause !== 's.grade = :g'));
$gradeCountParams = $params;
unset($gradeCountParams[':g']);
$gradeCountStatement = db()->prepare('SELECT s.grade, COUNT(*) AS total FROM students s '
    . ($gradeCountWhere ? 'WHERE ' . implode(' AND ', $gradeCountWhere) : '') . ' GROUP BY s.grade');
$gradeCountStatement->execute($gradeCountParams);
$gradeCounts = grade_buckets(0);
foreach ($gradeCountStatement->fetchAll() as $countRow) $gradeCounts[$countRow['grade']] = (int)$countRow['total'];

$canEdit = $user['role'] === 'admin' || user_has_module($user, 'students');
$showLearning = user_has_module($user, 'montessori');
require_once __DIR__ . '/../includes/student_overview.php';
$studentOverview = student_overview_batch($user, $students);
$visibleClasses = [];
foreach ($students as $student) $visibleClasses[$student['grade'] . '|' . ($student['section'] ?? '')] = true;
$listParams = ['q' => $q, 'grade' => $gradeFilter, 'teacher_id' => $teacherIn, 'year' => $yearIn, 'status' => $statusIn, 'active' => $activeIn];
$gradeHref = static function (string $grade) use ($listParams): string {
    return '/students/index.php?' . http_build_query(array_merge($listParams, ['grade' => $grade]));
};
$exportHref = '/students/export.php' . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
$advancedFilterCount = (int)($teacherIn > 0) + (int)($yearIn !== $defaultYear) + (int)($statusIn !== 'enrolled') + (int)($activeIn !== 'active');
$listMoney = static fn($amount): string => '₹' . number_format((float)$amount, abs((float)$amount - round((float)$amount)) > 0.009 ? 2 : 0);
$bodyClass = 'page-students-list';
$wideLayout = true;
$pageTitle = 'Students';
require __DIR__ . '/../includes/header.php';
?>

<div class="students-page">
    <div class="students-heading">
        <div><h1>Students</h1><p><?= count($students) ?> matching <?= count($students) === 1 ? 'child' : 'children' ?> · <?= e($yearIn === '' || $yearIn === 'all' ? 'All academic years' : $yearIn) ?><?php if ($visibleClasses): ?> · <?= count($visibleClasses) ?> <?= count($visibleClasses) === 1 ? 'class' : 'classes' ?><?php endif; ?></p></div>
        <div class="students-page-actions">
            <?php if ($canEdit): ?>
                <a class="btn students-desktop-tool" href="/students/import.php">Import</a>
                <a class="btn students-desktop-tool" href="<?= e($exportHref) ?>">Export</a>
                <a class="btn btn-primary" href="/students/add.php">+ Add child</a>
            <?php endif; ?>
            <details class="students-tools"><summary class="btn">More <span aria-hidden="true">⌄</span></summary><div>
                <a href="/students/attendance.php">Mark attendance</a>
                <?php if ($canEdit): ?>
                    <a href="/students/dashboard.php">Dashboard</a>
                    <a href="/students/grid.php">Edit all (grid)</a>
                    <a href="<?= e($exportHref) ?>">Export to Excel</a>
                    <a href="/students/import.php">Import from Excel</a>
                    <a href="/students/fees_report.php">Fees report</a>
                    <a href="/students/withdrawals.php">Withdrawals</a>
                    <a href="/students/yearend.php">Promote classes</a>
                <?php endif; ?>
            </div></details>
        </div>
    </div>

    <form method="get" class="students-filter-form" id="studentsFilterForm">
        <div class="students-search-row">
            <label class="students-search" for="q"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="10.5" cy="10.5" r="7"/><path d="m16 16 5 5"/></svg><span class="sr-only">Search children by name or admission number</span><input id="q" type="search" name="q" value="<?= e($q) ?>" placeholder="Name or admission number" autocomplete="off"></label>
            <button class="btn" type="submit">Search</button>
        </div>
        <details class="students-advanced" id="studentsAdvancedFilters">
            <summary>More filters<?php if ($advancedFilterCount): ?> <span><?= $advancedFilterCount ?> set</span><?php endif; ?></summary>
            <div class="students-filter-grid">
                <div class="field"><label for="grade">Grade</label><select id="grade" name="grade"><option value="">All grades</option><?php foreach ($validGrades as $g): ?><option value="<?= e($g) ?>" <?= $gradeFilter === $g ? 'selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="teacher_id">Teacher</label><select id="teacher_id" name="teacher_id"><option value="0">All teachers</option><?php foreach ($teachers as $t): ?><option value="<?= (int)$t['id'] ?>" <?= $teacherIn === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="year">Academic year</label><select id="year" name="year"><?php foreach ($availableYears as $y): ?><option value="<?= e($y) ?>" <?= $yearIn === $y ? 'selected' : '' ?>><?= e($y) ?></option><?php endforeach; ?><option value="all" <?= $yearIn === '' || $yearIn === 'all' ? 'selected' : '' ?>>All years</option></select></div>
                <div class="field"><label for="status">Enrollment</label><select id="status" name="status"><option value="enrolled" <?= $statusIn === 'enrolled' ? 'selected' : '' ?>>Currently enrolled</option><option value="left" <?= $statusIn === 'left' ? 'selected' : '' ?>>Left (withdrawn / graduated)</option><option value="all" <?= $statusIn === 'all' ? 'selected' : '' ?>>Any status</option><?php foreach (ENROLLMENT_STATUSES as $code => $label): ?><option value="<?= e($code) ?>" <?= $statusIn === $code ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="active">Active records</label><select id="active" name="active"><option value="active" <?= $activeIn === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $activeIn === 'inactive' ? 'selected' : '' ?>>Inactive</option><option value="all" <?= !in_array($activeIn, ['active', 'inactive'], true) ? 'selected' : '' ?>>All records</option></select></div>
            </div>
            <div class="students-filter-actions"><button class="btn" type="submit">Apply filters</button><a class="btn" href="/students/index.php">Reset filters</a></div>
        </details>
    </form>

    <nav class="students-grade-tabs" aria-label="Filter children by grade">
        <a href="<?= e($gradeHref('')) ?>"<?= $gradeFilter === '' ? ' aria-current="page"' : '' ?>>All <span><?= array_sum($gradeCounts) ?></span></a>
        <?php foreach ($validGrades as $g): ?><a href="<?= e($gradeHref($g)) ?>"<?= $gradeFilter === $g ? ' aria-current="page"' : '' ?>><?= e($g) ?> <span><?= (int)($gradeCounts[$g] ?? 0) ?></span></a><?php endforeach; ?>
    </nav>
    <p class="students-filter-context">Grade counts use your other filters.<?= $gradeFilter !== '' ? ' Showing ' . e($gradeFilter) . '.' : '' ?></p>

    <?php if (!$students): ?>
        <div class="students-empty"><h2>No children match these filters</h2><p>Try another grade or clear your filters to see more children.</p><a class="btn" href="/students/index.php">Reset filters</a><?php if ($canEdit): ?> <a class="students-text-link" href="/students/add.php">Add a child</a><?php endif; ?></div>
    <?php else: ?>
        <div class="students-table-wrap">
            <table class="students-table">
                <caption class="sr-only">Children matching your filters, with current-month attendance and available school records</caption>
                <thead><tr><th scope="col">Child</th><th scope="col">Class</th><th scope="col"><?= e(date('F')) ?> attendance</th><?php if ($showLearning): ?><th scope="col">Learning</th><?php endif; ?><?php if ($canEdit): ?><th scope="col">Fees</th><?php endif; ?><th scope="col">Parent</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                    <?php foreach ($students as $s):
                        $sid = (int)$s['id'];
                        $full = trim($s['first_name'] . ' ' . $s['last_name']);
                        $enrStatus = $s['enrollment_status'] ?? 'enrolled';
                        $hasLeft = in_array($enrStatus, ['withdrawn', 'graduated', 'on_break'], true);
                        $itemOverview = $studentOverview[$sid] ?? [];
                        $attendance = $itemOverview['attendance'] ?? null;
                        $learning = $itemOverview['learning'] ?? null;
                        $fees = $itemOverview['fees'] ?? null;
                        $parent = $itemOverview['primary_parent'] ?? null;
                    ?>
                    <tr class="<?= $s['is_active'] && !$hasLeft ? '' : 'students-inactive' ?>" data-student-id="<?= $sid ?>">
                        <th scope="row" class="students-child-cell">
                            <a class="students-child-link" href="/students/view.php?id=<?= $sid ?>"><span class="students-avatar students-avatar-<?= $sid % 4 ?>"><?php if (!empty($s['photo_path'])): ?><img src="<?= e(student_photo_url($s['photo_path'])) ?>" alt="" loading="lazy"><?php else: ?><?= e(user_initials($full)) ?><?php endif; ?></span><span><strong><?= e($full) ?></strong><small><?= !empty($s['admission_number']) ? e($s['admission_number']) : 'No admission number' ?></small></span></a>
                            <?php if ($enrStatus !== 'enrolled'): ?><span class="students-enrollment"><?= e(enrollment_status_label($enrStatus)) ?></span><?php elseif (!$s['is_active']): ?><span class="students-enrollment">Inactive</span><?php endif; ?>
                            <?php if ($enrStatus === 'withdrawn' && !empty($s['withdrawal_reason'])): ?><small class="students-subtext">Reason: <?= e(withdrawal_reason_label($s['withdrawal_reason'])) ?></small><?php endif; ?>
                        </th>
                        <td data-label="Class"><strong><?= e($s['grade']) ?><?= !empty($s['section']) ? ' · ' . e($s['section']) : '' ?></strong><small class="students-subtext"><?= e($s['teacher_name'] ?: 'No teacher assigned') ?><?php if (!empty($s['academic_year'])): ?> · <?= e($s['academic_year']) ?><?php endif; ?></small></td>
                        <td data-label="<?= e(date('M')) ?> attendance">
                            <?php if ($attendance === null): ?><span class="students-muted">Unavailable</span>
                            <?php elseif ((int)$attendance['recorded_days'] === 0): ?><span class="students-muted"><?= (int)$attendance['total'] > 0 ? 'Only holidays marked' : 'Not marked this month' ?></span>
                            <?php else: ?><strong><?= (int)$attendance['attended'] ?>/<?= (int)$attendance['recorded_days'] ?></strong><small class="students-subtext">present or late / recorded days</small><?php endif; ?>
                        </td>
                        <?php if ($showLearning): ?><td data-label="Learning">
                            <?php if (empty($itemOverview['can_view_learning'])): ?><span class="students-muted">Unavailable</span>
                            <?php elseif ($learning === null): ?><span class="students-muted">Unavailable</span>
                            <?php elseif (!$learning['assessed']): ?><span class="students-muted">No skill ratings this month</span>
                            <?php else: ?>
                                <?php if ((int)$learning['configured_skills'] > 0 && (int)$learning['rated_skills'] <= (int)$learning['configured_skills']): ?><progress class="students-learning-progress" value="<?= (int)$learning['rated_skills'] ?>" max="<?= (int)$learning['configured_skills'] ?>" aria-label="Skills rated this month"></progress><small class="students-subtext"><?= (int)$learning['rated_skills'] ?>/<?= (int)$learning['configured_skills'] ?> skills rated</small>
                                <?php else: ?><span><?= (int)$learning['rated_skills'] ?> skills rated</span><?php endif; ?>
                            <?php endif; ?>
                        </td><?php endif; ?>
                        <?php if ($canEdit): ?><td data-label="Fees">
                            <?php if (empty($itemOverview['can_view_fees']) || $fees === null): ?><span class="students-muted">Unavailable</span>
                            <?php else:
                                $feeStatus = $fees['status'];
                                $feeLabel = $feeStatus === 'no_invoices' ? 'No invoices' : ($feeStatus === 'clear' ? 'No dues' : ($feeStatus === 'overdue' ? $listMoney($fees['overdue']) . ' overdue' : $listMoney($fees['balance']) . ' due'));
                            ?><a class="students-fee students-fee-<?= e($feeStatus) ?>" href="/students/fees.php?student_id=<?= $sid ?>"><?= e($feeLabel) ?></a><?php endif; ?>
                        </td><?php endif; ?>
                        <td data-label="Parent"><span><?= $parent ? e($parent['name']) : (!empty($itemOverview['parents_available']) ? 'Not recorded' : 'Unavailable') ?></span><?php if ($parent && !empty($parent['relation'])): ?><small class="students-subtext"><?= e(ucfirst($parent['relation'])) ?></small><?php endif; ?></td>
                        <td class="students-action-cell"><details class="students-row-actions"><summary aria-label="Actions for <?= e($full) ?>">•••</summary><div><a href="/students/view.php?id=<?= $sid ?>">View profile</a><?php if ($canEdit): ?><a href="/students/edit.php?id=<?= $sid ?>">Edit</a><?php endif; ?><?php if (!empty($itemOverview['can_view_observations'])): ?><a href="/assessment/progress.php?student_id=<?= $sid ?>">Progress</a><?php elseif (!empty($itemOverview['can_view_learning'])): ?><a href="/students/learning.php?student_id=<?= $sid ?>">Learning</a><?php endif; ?></div></details></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <div class="students-table-foot"><span>Showing all <?= count($students) ?> matching <?= count($students) === 1 ? 'child' : 'children' ?></span><span>Attendance uses saved days, excludes holidays and includes late arrivals as present.</span></div>
        </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
