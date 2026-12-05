<?php
/** Student summary permissions and data semantics, using disposable real tables.
 * Run: php tests/student_overview_test.php
 * MariaDB/native prepares: php tests/student_overview_test.php --local-db
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/student_overview.php';

$checks = 0;
function overview_check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
    echo "ok $message\n";
}

try {
    $local = in_array('--local-db', $argv, true);
    $pdo = $local ? db() : new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    // These shadows exist only on this connection. We never drop them during
    // the test, so no query can fall through to a persistent school table.
    $schemas = [
        'students' => 'id INTEGER PRIMARY KEY, teacher_id INTEGER, grade VARCHAR(40)',
        'attendance' => 'student_id INTEGER, attendance_date VARCHAR(10), status VARCHAR(20)',
        'student_parents' => 'id INTEGER PRIMARY KEY, student_id INTEGER, name VARCHAR(120), relation VARCHAR(20), phone VARCHAR(40), email VARCHAR(120), is_primary INTEGER',
        'fee_invoices' => 'id INTEGER PRIMARY KEY, student_id INTEGER, amount DECIMAL(12,2), status VARCHAR(20), due_date VARCHAR(10)',
        'fee_payments' => 'id INTEGER PRIMARY KEY, invoice_id INTEGER, amount DECIMAL(12,2)',
        'skill_indicators' => 'id INTEGER PRIMARY KEY, grade VARCHAR(40), category VARCHAR(60), is_active INTEGER',
        'student_custom_indicators' => 'id INTEGER PRIMARY KEY, student_id INTEGER, category VARCHAR(60), is_active INTEGER',
        'evaluation_cards' => 'student_id INTEGER, teacher_id INTEGER, month_year VARCHAR(8), indicator_id INTEGER, is_custom_indicator INTEGER, rating VARCHAR(10)',
        'assessments' => 'id INTEGER PRIMARY KEY, student_id INTEGER, month_year VARCHAR(8), category VARCHAR(60), category_avg DECIMAL(10,2)',
        'child_observations' => 'id INTEGER PRIMARY KEY, student_id INTEGER, observed_on VARCHAR(10), author_name VARCHAR(120), grade VARCHAR(40)',
        'child_observation_skills' => 'id INTEGER PRIMARY KEY, observation_id INTEGER, category VARCHAR(60), skill_text VARCHAR(255), rating_code VARCHAR(40), rating_label VARCHAR(255), evidence TEXT, next_steps TEXT',
        'student_observation_preferences' => 'student_id INTEGER PRIMARY KEY, enabled INTEGER',
    ];
    foreach ($schemas as $table => $columns) $pdo->exec("CREATE TEMPORARY TABLE $table ($columns)");
    $insert = static function (string $table, array $rows) use ($pdo): void {
        if (!$rows) return;
        $marks = implode(',', array_fill(0, count($rows[0]), '?'));
        $statement = $pdo->prepare("INSERT INTO $table VALUES ($marks)");
        foreach ($rows as $row) $statement->execute($row);
    };

    $insert('students', [[10, 2, 'Nursery'], [11, 3, 'LKG'], [12, null, 'Nursery'],
        [13, 2, 'Nursery'], [14, 2, 'Nursery'], [15, 2, 'Nursery'], [16, 2, 'Nursery'], [99, 2, 'Nursery']]);
    $students = $pdo->query('SELECT * FROM students WHERE id <> 99 ORDER BY id')->fetchAll();
    $today = date('Y-m-d');
    $month = current_month_year();
    $monthStart = new DateTimeImmutable('first day of this month');
    $previous = $monthStart->modify('-1 month');
    $next = $monthStart->modify('+1 month');
    $dates = [$today];
    for ($i = 0; count($dates) < 5; $i++) {
        $date = $monthStart->modify("+$i days")->format('Y-m-d');
        if (!in_array($date, $dates, true)) $dates[] = $date;
    }
    $marks = [];
    foreach (['present', 'late', 'absent', 'excused', 'holiday'] as $i => $status) $marks[] = [10, $dates[$i], $status];
    $marks[] = [10, $previous->format('Y-m-d'), 'present'];
    $marks[] = [10, $next->format('Y-m-d'), 'present'];
    $marks[] = [11, $today, 'absent'];
    $insert('attendance', $marks);
    $insert('student_parents', [
        [1, 10, 'Fallback guardian', 'father', '100', 'fallback@example.invalid', 0],
        [2, 10, 'Primary guardian', 'mother', '200', 'primary@example.invalid', 1],
        [3, 11, 'Foreign guardian', 'guardian', '300', 'foreign@example.invalid', 1],
    ]);
    $past = (new DateTimeImmutable('yesterday'))->format('Y-m-d');
    $future = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
    $insert('fee_invoices', [
        [1, 10, 100, 'open', $past], [2, 10, 100, 'partial', $past],
        [3, 10, 900, 'cancelled', $past], [4, 10, 800, 'waived', $past],
        [5, 14, 200, 'cancelled', $past], [6, 14, 300, 'waived', $past],
        [7, 15, 100, 'paid', $past],
        [8, 16, 50, 'open', '2020-02-31'], [9, 16, 60, 'open', null],
        [10, 16, 25, 'open', '0000-00-00'], [11, 16, 40, 'open', $future], [12, 16, 30, 'open', $today],
    ]);
    $insert('fee_payments', [[1, 2, 300], [2, 3, 1000], [3, 4, 500], [4, 7, 100]]);
    $insert('skill_indicators', [[100, 'Nursery', 'Practical life', 1], [101, 'Nursery', 'Language', 1],
        [102, 'Nursery', 'Language', 1], [103, 'Nursery', 'Retired', 0], [104, 'LKG', 'Maths', 1]]);
    $insert('student_custom_indicators', [[200, 10, 'Practical life', 1], [201, 11, 'Maths', 1], [202, 10, 'Retired custom', 0]]);
    $insert('evaluation_cards', [
        [10, 2, $month, 100, 0, 'P'], [10, 1, $month, 100, 0, 'E'],
        [10, 2, $month, 200, 1, 'M'], [10, 1, $month, 200, 1, 'P'],
        [10, 2, $month, 101, 0, ''], [10, 2, $month, 102, 0, null],
        [10, 2, $month, 103, 0, 'M'], [10, 2, $month, 999, 0, 'M'],
        [10, 2, $month, 104, 0, 'M'], [10, 2, $month, 201, 1, 'M'], [10, 2, $month, 202, 1, 'M'],
        [10, 2, $previous->format('M-y'), 101, 0, 'M'], [11, 3, $month, 104, 0, 'E'],
    ]);
    $insert('assessments', [[1, 10, $month, 'Practical life', 9.25], [2, 10, $month, 'Practical life', 7.75],
        [3, 10, $month, 'Retired', 4.25], [4, 11, $month, 'Maths', 11.5]]);
    $insert('child_observations', [[1, 10, $past, 'Earlier teacher', 'Earlier grade'],
        [2, 10, $today, 'Current teacher', 'Nursery'], [3, 11, $today, 'Foreign teacher', 'LKG']]);
    $insert('child_observation_skills', [
        [1, 1, 'Language', 'Earlier skill', 'OLD', 'Historical level eleven', 'OWN EARLIER', 'Earlier next step'],
        [2, 2, 'Practical life', 'Latest skill', 'M', 'Mastered', 'OWN LATEST', 'Latest next step'],
        [3, 3, 'Maths', 'Foreign skill', 'P', 'Practising', 'FOREIGN EVIDENCE', 'Foreign next step'],
    ]);
    $insert('student_observation_preferences', [[10, 0], [11, 1]]);

    $admin = ['id' => 1, 'role' => 'admin', 'modules' => []];
    $teacher = ['id' => 2, 'role' => 'teacher', 'modules' => ['montessori']];
    $manager = ['id' => 4, 'role' => 'teacher', 'modules' => ['students']];
    $combined = ['id' => 2, 'role' => 'teacher', 'modules' => ['students', 'montessori']];
    $support = ['id' => 5, 'role' => 'non_teaching', 'modules' => ['staff', 'tasks', 'transport']];
    $batch = static fn(array $viewer, ?array $rows = null): array => student_overview_batch($viewer, $rows ?? $students, $pdo);
    $history = static fn(array $viewer, int $id, int $limit = 3): ?array => student_overview_observations($viewer, ['id' => $id], $limit, $pdo);

    $all = $batch($admin);
    overview_check(count($all) === 7 && isset($all[11], $all[12]) && !isset($all[99]), 'admin sees supplied children, including unassigned, but not unrequested records');
    overview_check(count($batch($admin, [['id' => 10], ['id' => 10], ['id' => -1], ['id' => 999]])) === 1, 'duplicate, invalid and missing IDs do not create extra records');
    overview_check($batch($admin, []) === [], 'empty request has no summaries');
    overview_check($batch($support) === [], 'staff/tasks/transport grants do not expose child summaries');
    $own = $batch($teacher);
    overview_check(count($own) === 5 && !array_diff(array_keys($own), [10, 13, 14, 15, 16]), 'assessment-only teacher sees own children, not foreign or unassigned');
    overview_check($own[10]['fees'] === null && !$own[10]['can_view_fees'], 'assessment-only access does not expose own fee records');
    overview_check($own[10]['learning'] !== null && $own[10]['can_view_observations'], 'own Montessori learning and observations remain available');
    overview_check($batch($teacher, [['id' => 11, 'teacher_id' => 2, 'grade' => 'Nursery']]) === [], 'forged caller assignment is rechecked against the database');
    $managed = $batch($manager);
    overview_check(count($managed) === 7 && $managed[11]['fees'] !== null, 'Students module retains all-child profiles and fee summaries');
    overview_check($managed[10]['learning'] === null && !$managed[10]['can_view_learning'], 'Students-only login has no monthly learning summary');
    overview_check(!$managed[10]['can_view_observations'] && $history($manager, 10) === null, 'Students-only login has no dated observations');
    $broad = $batch($combined);
    overview_check($broad[11]['can_view_learning'] && $broad[11]['learning']['rated_skills'] === 1, 'Students plus Montessori retains the broader monthly Learning tab scope');
    overview_check(!$broad[11]['can_view_observations'] && $history($combined, 11) === null, 'broader monthly learning does not grant foreign dated observations');

    $attendance = $all[10]['attendance'];
    overview_check($attendance['total'] === 5 && $attendance['recorded_days'] === 4, 'attendance excludes adjacent months and holiday from recorded-day denominator');
    overview_check($attendance['attended'] === 2 && $attendance['present'] === 1 && $attendance['late'] === 1, 'attended counts present and late without inventing scheduled days');
    overview_check($attendance['absent'] === 1 && $attendance['excused'] === 1 && $attendance['holiday'] === 1, 'all saved attendance statuses retain their counts');
    overview_check($attendance['today_status'] === 'present', 'today status comes from its actual mark');
    overview_check($all[13]['attendance']['total'] === 0 && $all[13]['attendance']['today_status'] === null, 'successful empty attendance is zero records with no invented status');
    overview_check($all[10]['primary_parent']['name'] === 'Primary guardian', 'explicit primary parent wins over fallback ordering');
    overview_check($all[13]['parents_available'] && $all[13]['primary_parent'] === null, 'no parent is distinguishable from an unavailable parent query');

    $learning = $all[10]['learning'];
    overview_check($learning['rated_skills'] === 2 && $learning['configured_skills'] === 4, 'coverage excludes duplicate, retired, unknown, foreign-grade/custom, blank and prior-month ratings');
    overview_check($learning['assessed'] && $learning['recorded_categories'] === 1 && $learning['configured_categories'] === 2, 'category coverage describes current configured skills');
    $categories = array_column($learning['categories'], null, 'name');
    overview_check($categories['Practical life']['rated'] === 2 && $categories['Practical life']['total'] === 2 && $categories['Language']['rated'] === 0, 'per-category ring numerator uses distinct currently configured skills');
    overview_check(abs($categories['Practical life']['average'] - 7.75) < 0.001, 'stored category average stays raw instead of assuming a three-point rating scale');
    overview_check(!isset($categories['Retired']) && $categories['Language']['average'] === null, 'retired categories do not inflate current coverage and missing averages stay unknown');
    overview_check(!$all[13]['learning']['assessed'] && $all[13]['learning']['rated_skills'] === 0, 'configured child without saved assessment is not marked assessed');

    $fees = $all[10]['fees'];
    overview_check($fees['invoice_count'] === 4 && abs($fees['billed'] - 200) < 0.001 && abs($fees['paid'] - 300) < 0.001, 'waived/cancelled invoices remain counted records but their amounts and payments are excluded');
    overview_check(abs($fees['balance']) < 0.001 && abs($fees['overdue'] - 100) < 0.001 && $fees['status'] === 'overdue', 'net invoice credit does not erase another invoice overdue amount or imply all paid');
    overview_check($all[13]['fees']['status'] === 'no_invoices' && $all[13]['fees']['invoice_count'] === 0, 'no invoices is distinct from no balance due');
    overview_check($all[14]['fees']['status'] === 'clear' && $all[14]['fees']['billed'] === 0.0, 'only cancelled/waived records produce no balance due, not fabricated payments');
    overview_check($all[15]['fees']['status'] === 'clear' && abs($all[15]['fees']['paid'] - 100) < 0.001, 'actual paid invoice produces a settled balance');
    overview_check(abs($all[16]['fees']['balance'] - 205) < 0.001 && $all[16]['fees']['overdue'] === 0.0, 'invalid, absent, zero, today and future due dates do not become overdue');

    $ownHistory = $history($teacher, 10);
    overview_check(count($ownHistory) === 2 && $ownHistory[0]['evidence'] === 'OWN LATEST', 'disabled recording preference retains dated own-child history in newest-first order');
    overview_check($ownHistory[1]['rating_label'] === 'Historical level eleven' && $ownHistory[1]['grade'] === 'Earlier grade', 'observation history preserves historical level and grade labels');
    overview_check(count($history($admin, 10, 1)) === 1 && $history($admin, 11)[0]['evidence'] === 'FOREIGN EVIDENCE', 'admin may read other children and requested observation limit is applied');
    overview_check($history($teacher, 13) === [] && $history($teacher, 11) === null, 'authorized empty history differs from forbidden history');
    overview_check($history($admin, 999) === null, 'missing child cannot yield an observation summary');

    // Incompatible TEMPORARY shadows simulate unavailable optional modules.
    // Renaming a column keeps the shadow in place, unlike dropping a table.
    $pdo->exec('ALTER TABLE student_parents RENAME COLUMN name TO unavailable_name');
    $unavailable = $batch($admin);
    overview_check(!$unavailable[10]['parents_available'] && $unavailable[10]['primary_parent'] === null && $unavailable[10]['attendance'] !== null, 'parent-query failure is unavailable while other sections remain usable');
    $pdo->exec('ALTER TABLE attendance RENAME COLUMN status TO unavailable_status');
    overview_check($batch($admin)[10]['attendance'] === null, 'attendance-query failure is unavailable rather than zero records');
    $pdo->exec('ALTER TABLE fee_payments RENAME COLUMN amount TO unavailable_amount');
    $unavailable = $batch($admin);
    overview_check($unavailable[10]['can_view_fees'] && $unavailable[10]['fees'] === null, 'fee-query failure is unavailable rather than no balance due');
    $pdo->exec('ALTER TABLE skill_indicators RENAME COLUMN category TO unavailable_category');
    $unavailable = $batch($admin);
    overview_check($unavailable[10]['can_view_learning'] && $unavailable[10]['learning'] === null, 'learning-query failure is unavailable rather than no assessment');
    $pdo->exec('ALTER TABLE child_observations RENAME COLUMN grade TO unavailable_grade');
    overview_check($history($teacher, 10) === null, 'observation-query failure is unavailable rather than empty history');
    $pdo->exec('ALTER TABLE students RENAME COLUMN teacher_id TO unavailable_teacher_id');
    overview_check($batch($admin) === [] && $history($teacher, 10) === null, 'failed visibility lookup fails closed');

    echo 'Student overview tests passed (' . $checks . ' assertions; ' . ($local ? 'MariaDB native prepares' : 'SQLite') . ").\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . "\n");
    exit(1);
}
