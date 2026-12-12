<?php
/**
 * index.php — unified home / module picker.
 *
 * Admins see school operations; teachers and support staff see Today.
 * The original module picker remains available at ?all=1.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/notify.php';
require_once __DIR__ . '/includes/staff.php';

$user = require_login();

// ---- Lazy attendance reminder ----
// After 11:00 local time, if the teacher hasn't marked attendance for any of
// their students today, fire one notification per day. Cheap query + dedup
// guard so we don't spam.
try {
    $hour = (int)(new DateTime('now'))->format('H');
    if ($hour >= 11 && ($user['role'] === 'teacher' || user_has_module($user, 'students') || user_has_module($user, 'montessori'))) {
        $today = (new DateTime('today'))->format('Y-m-d');

        // Has this user already received an attendance reminder today?
        $alreadySent = (bool)db()->prepare("
            SELECT 1 FROM notifications
            WHERE user_id = :uid AND event_type = 'attendance_reminder'
              AND DATE(created_at) = :today
            LIMIT 1
        ");
        $alreadySent->execute([':uid' => $user['id'], ':today' => $today]);
        if (!$alreadySent->fetchColumn()) {
            // How many of this user's active students still have no attendance row today?
            $missing = db()->prepare("
                SELECT COUNT(*) FROM students s
                LEFT JOIN attendance a
                  ON a.student_id = s.id AND a.attendance_date = :today
                WHERE COALESCE(s.is_active, 1) = 1
                  AND COALESCE(s.enrollment_status, 'enrolled') = 'enrolled'
                  AND s.teacher_id = :uid
                  AND a.id IS NULL
            ");
            $missing->execute([':today' => $today, ':uid' => $user['id']]);
            $missingCount = (int)$missing->fetchColumn();
            if ($missingCount > 0) {
                notify(
                    (int)$user['id'], 'attendance', 'attendance_reminder',
                    "$missingCount student" . ($missingCount === 1 ? '' : 's') . " still need attendance for today",
                    "It's after 11am and " . $missingCount . " of your students are unmarked for $today. Tap below to mark them now.",
                    '/students/attendance.php',
                    false  // don't email this — it's a soft nudge; bell only.
                );
            }
        }
    }
} catch (Throwable $e) { /* attendance reminder is best-effort */ }

$hasTasks    = user_has_module($user, 'tasks');
$hasMontess  = user_has_module($user, 'montessori');
$hasStudents = user_has_module($user, 'students');
$hasCrm      = user_has_module($user, 'crm');
$hasRecruit  = user_has_module($user, 'recruitment');
$hasStaff    = user_has_module($user, 'staff');
$hasExpenses = user_has_module($user, 'expenses');
$hasFees     = user_has_module($user, 'fees');
$hasLogbook  = user_has_module($user, 'logbook');
$hasInventory = user_has_module($user, 'inventory');
$hasMaterials = user_has_module($user, 'materials');
$hasWacrm     = user_has_module($user, 'wacrm');
$hasN8n       = user_has_module($user, 'n8n');
$hasPostiz    = user_has_module($user, 'postiz');
$hasDaycare   = user_has_module($user, 'daycare');
$hasPlans     = user_has_module($user, 'plans');
$hasTransport = user_has_module($user, 'transport');
try {
    require_once __DIR__ . '/includes/plans.php';
    if (plan_tables_ready() && plan_can_access($user)) $hasPlans = true;
} catch (Throwable $e) { /* plans helpers may lag migration */ }

// Quick-checkin: anyone on the staff roster (Admin → role teacher /
// non-teaching / admin, or the Staff module).
$inStaffRoster = staff_is_on_roster($user);
$todayAttendance = null;
if ($inStaffRoster) {
    try {
        $stmt = db()->prepare("SELECT * FROM staff_attendance WHERE user_id = :u AND att_date = :d");
        $stmt->execute([':u' => (int)$user['id'], ':d' => date('Y-m-d')]);
        $todayAttendance = $stmt->fetch() ?: null;
    } catch (Throwable $e) {}
}

// Persona homes take precedence over single-module shortcuts. All apps remains
// available to every signed-in user, including people with just one module.
$showAllApps = isset($_GET['all']);
if (!$showAllApps && in_array($user['role'], ['teacher', 'non_teaching'], true)) {
    redirect('/today.php');
}

if ($user['role'] === 'admin' && !$showAllApps) {
    $homeDate = date('Y-m-d');
    $homeMonthStart = date('Y-m-01');
    $homeNextMonth = date('Y-m-01', strtotime('first day of next month'));
    // Optional modules can be awaiting a migration. A failed query is unknown,
    // not a zero; keep the remaining dashboard available in that case.
    $homeRows = static function (string $sql, array $params = []): ?array {
        try {
            $q = db()->prepare($sql);
            $q->execute($params);
            return $q->fetchAll();
        } catch (Throwable $e) {
            return null;
        }
    };
    $homeOne = static function (string $sql, array $params = []) use ($homeRows): ?array {
        $rows = $homeRows($sql, $params);
        return $rows === null ? null : ($rows[0] ?? []);
    };
    $homeMoney = static fn($amount): string => '₹' . number_format((float)$amount, 0);
    $homeClasses = $homeRows("SELECT s.grade, s.section, s.teacher_id, u.name AS teacher_name,
            COUNT(*) AS total,
            SUM(a.status = 'present') AS present_count,
            SUM(a.status = 'late') AS late_count,
            SUM(a.status = 'absent') AS absent_count,
            SUM(a.status IN ('excused', 'holiday')) AS other_count,
            COUNT(a.id) AS marked
        FROM students s
        LEFT JOIN users u ON u.id = s.teacher_id
        LEFT JOIN attendance a ON a.student_id = s.id AND a.attendance_date = :day
        WHERE COALESCE(s.is_active, 1) = 1
          AND COALESCE(s.enrollment_status, 'enrolled') = 'enrolled'
        GROUP BY s.grade, s.section, s.teacher_id, u.name ORDER BY s.grade, s.section, u.name", [':day' => $homeDate]);
    $homeChildrenIn = $homeChildrenTotal = $homeUnmarkedClasses = 0;
    foreach ($homeClasses ?? [] as $class) {
        $homeChildrenIn += (int)$class['present_count'] + (int)$class['late_count'];
        $homeChildrenTotal += (int)$class['total'];
        if ((int)$class['marked'] < (int)$class['total']) $homeUnmarkedClasses++;
    }
    $homeFees = $homeOne('SELECT COALESCE(SUM(amount), 0) AS collected, COUNT(*) AS payments
        FROM fee_payments WHERE paid_on >= :start AND paid_on < :end',
        [':start' => $homeMonthStart, ':end' => $homeNextMonth]);
    $homeDues = $homeOne("SELECT COUNT(DISTINCT fi.student_id) AS children,
            COALESCE(SUM(fi.amount - COALESCE(p.paid, 0)), 0) AS amount
        FROM fee_invoices fi
        LEFT JOIN (SELECT invoice_id, SUM(amount) AS paid FROM fee_payments GROUP BY invoice_id) p ON p.invoice_id = fi.id
        WHERE fi.status IN ('open', 'partial') AND fi.due_date < :day
          AND fi.amount - COALESCE(p.paid, 0) > 0.009", [':day' => $homeDate]);
    $homeAdmissions = $homeFollowups = null;
    try {
        require_once __DIR__ . '/includes/crm.php';
        $homeOpenStatuses = crm_open_statuses();
        $homeOpenParams = implode(',', array_fill(0, count($homeOpenStatuses), '?'));
        $homeAdmissions = $homeOne("SELECT COUNT(*) AS total FROM inquiry_families WHERE status IN ($homeOpenParams)", $homeOpenStatuses);
        $homeFollowups = $homeOne("SELECT COUNT(*) AS total FROM inquiry_touchpoints t
            JOIN inquiry_families f ON f.id = t.family_id
            WHERE t.follow_up_at IS NOT NULL AND t.follow_up_at <= NOW()
              AND f.status IN ($homeOpenParams)", $homeOpenStatuses);
    } catch (Throwable $e) { /* Admissions summary remains unavailable. */ }
    $homeStaff = $homeOne("SELECT COUNT(*) AS total,
            SUM(a.check_in IS NOT NULL) AS checked_in,
            SUM(a.status = 'leave') AS on_leave
        FROM users u LEFT JOIN staff_attendance a ON a.user_id = u.id AND a.att_date = :day
        WHERE u.active = 1 AND (u.role IN ('admin','teacher','non_teaching') OR FIND_IN_SET('staff', u.modules) > 0)", [':day' => $homeDate]);
    $homeLeave = $homeOne("SELECT COUNT(*) AS total FROM staff_leave_requests WHERE status = 'pending'");
    $homePlans = $homeOne("SELECT COUNT(*) AS total FROM weekly_plans WHERE status = 'submitted'");
    $homeExpenses = $homeOne("SELECT COUNT(*) AS total, COALESCE(SUM(amount), 0) AS amount FROM expenses WHERE status = 'submitted'");
    $homeInbox = $homeOne('SELECT COUNT(*) AS total FROM notifications WHERE user_id = :uid AND read_at IS NULL', [':uid' => (int)$user['id']]);
    $homeTrips = $homeOne("SELECT COUNT(*) AS total, SUM(status = 'running') AS running,
        SUM(status = 'completed') AS completed, SUM(status = 'scheduled') AS scheduled
        FROM transport_trips WHERE trip_date = :day", [':day' => $homeDate]);
    $homeTasks = $homeRows("SELECT t.id, t.title, t.due_date FROM tasks t
        JOIN task_columns c ON c.id = t.column_id
        WHERE c.is_done = 0 AND t.deleted_at IS NULL AND t.due_date >= :day
        ORDER BY t.due_date, t.id LIMIT 3", [':day' => $homeDate]);
    $homeQueues = [
        ['tag' => 'LV', 'tone' => 'info', 'count' => $homeLeave['total'] ?? null, 'title' => 'Leave requests', 'meta' => 'Pending your decision', 'href' => '/staff/leave.php', 'action' => 'Review'],
        ['tag' => 'PL', 'tone' => 'ok', 'count' => $homePlans['total'] ?? null, 'title' => 'Weekly plans', 'meta' => 'Submitted for review', 'href' => '/plans/index.php', 'action' => 'Review'],
        ['tag' => 'AD', 'tone' => 'info', 'count' => $homeFollowups['total'] ?? null, 'title' => 'Admissions follow-ups', 'meta' => 'Due now or earlier', 'href' => '/crm/index.php', 'action' => 'Open'],
        ['tag' => '₹', 'tone' => 'warn', 'count' => $homeDues['children'] ?? null, 'title' => 'Children with overdue fees', 'meta' => $homeDues === null ? 'Summary unavailable' : $homeMoney($homeDues['amount']) . ' outstanding past its due date', 'href' => '/money.php', 'action' => 'View'],
        ['tag' => 'EX', 'tone' => 'warn', 'count' => $homeExpenses['total'] ?? null, 'title' => 'Expense claims', 'meta' => $homeExpenses === null ? 'Summary unavailable' : $homeMoney($homeExpenses['amount']) . ' submitted for review', 'href' => '/expenses/index.php?status=submitted', 'action' => 'Review'],
    ];
    $homeWaiting = array_values(array_filter($homeQueues, static fn(array $queue): bool => $queue['count'] === null || (int)$queue['count'] > 0));
    $homeHour = (int)date('G');
    $homeGreeting = $homeHour < 12 ? 'Good morning' : ($homeHour < 17 ? 'Good afternoon' : 'Good evening');
    $pageTitle = 'School today — Little Graduates';
    require __DIR__ . '/includes/header.php';
    ?>
    <div class="home-admin">
        <div class="home-admin-head">
            <div>
                <p class="home-admin-date"><?= e(date('l, j F')) ?></p>
                <h1><span class="home-admin-desktop-title"><?= e($homeGreeting) ?>, <?= e(first_name($user['name'])) ?></span><span class="home-admin-phone-title">School today</span></h1>
            </div>
            <div class="home-admin-actions"><a class="btn" href="/index.php?all=1">All apps</a><a class="btn btn-primary" href="/students/edit.php">+ New child</a></div>
        </div>
        <div class="home-admin-kpis" aria-label="School summary">
            <a class="home-admin-kpi" href="/students/attendance.php">
                <span class="home-admin-label">Children in today</span>
                <strong class="home-admin-value"><?= $homeClasses === null ? '—' : $homeChildrenIn ?><small><?= $homeClasses === null ? '' : ' / ' . $homeChildrenTotal ?></small></strong>
                <span class="home-admin-note <?= $homeUnmarkedClasses > 0 ? 'home-admin-warn' : '' ?>"><?= $homeClasses === null ? 'Summary unavailable' : ($homeUnmarkedClasses > 0 ? $homeUnmarkedClasses . ' class' . ($homeUnmarkedClasses === 1 ? '' : 'es') . ' not fully marked' : ($homeChildrenTotal > 0 ? 'All classes marked' : 'No enrolled children')) ?></span>
            </a>
            <a class="home-admin-kpi" href="/money.php">
                <span class="home-admin-label">Fees collected, <?= e(date('F')) ?></span>
                <strong class="home-admin-value home-admin-money"><?= $homeFees === null ? '—' : e($homeMoney($homeFees['collected'])) ?></strong>
                <span class="home-admin-note <?= (float)($homeDues['amount'] ?? 0) > 0 ? 'home-admin-danger' : '' ?>"><?= $homeDues === null ? 'Overdue summary unavailable' : e($homeMoney($homeDues['amount'])) . ' overdue' ?></span>
            </a>
            <a class="home-admin-kpi" href="/crm/index.php">
                <span class="home-admin-label">Admissions open</span>
                <strong class="home-admin-value"><?= $homeAdmissions === null ? '—' : (int)$homeAdmissions['total'] ?></strong>
                <span class="home-admin-note"><?= $homeFollowups === null ? 'Follow-ups unavailable' : (int)$homeFollowups['total'] . ' follow-up' . ((int)$homeFollowups['total'] === 1 ? '' : 's') . ' due' ?></span>
            </a>
            <a class="home-admin-kpi" href="/staff/attendance.php">
                <span class="home-admin-label">Staff in today</span>
                <strong class="home-admin-value"><?= $homeStaff === null ? '—' : (int)$homeStaff['checked_in'] ?><small><?= $homeStaff === null ? '' : ' / ' . (int)$homeStaff['total'] ?></small></strong>
                <span class="home-admin-note"><?= $homeStaff === null ? 'Summary unavailable' : (int)$homeStaff['on_leave'] . ' marked on leave' ?></span>
            </a>
        </div>
        <div class="home-admin-main-grid">
            <section class="home-admin-panel" aria-labelledby="home-waiting-title">
                <div class="home-admin-section-head"><h2 id="home-waiting-title">Waiting on you</h2><span class="home-admin-note">Review and decide</span></div>
                <?php if (!$homeWaiting): ?><p class="home-admin-empty">Nothing waiting for review. Your queues are clear.</p><?php endif; ?>
                <ul class="home-admin-queue">
                    <?php foreach ($homeWaiting as $queue): ?>
                        <li>
                            <span class="home-admin-tag home-admin-tag-<?= e($queue['tone']) ?>" aria-hidden="true"><?= e($queue['tag']) ?></span>
                            <div class="home-admin-queue-copy"><strong><?= $queue['count'] === null ? '—' : (int)$queue['count'] ?> <?= e($queue['title']) ?></strong><span><?= e($queue['count'] === null ? 'Summary unavailable' : $queue['meta']) ?></span></div>
                            <a class="btn" href="<?= e($queue['href']) ?>" aria-label="<?= e($queue['action'] . ' ' . strtolower($queue['title'])) ?>"><?= e($queue['action']) ?></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
            <section class="home-admin-panel" aria-labelledby="home-attendance-title">
                <div class="home-admin-section-head"><h2 id="home-attendance-title">Attendance by class</h2><a href="/students/attendance.php">Open register</a></div>
                <?php if ($homeClasses === null): ?><p class="home-admin-empty">Attendance summary is unavailable. Open the register to check the latest records.</p>
                <?php elseif (!$homeClasses): ?><p class="home-admin-empty">No active enrolled children yet.</p>
                <?php else: ?>
                    <div class="home-admin-classes">
                        <?php foreach ($homeClasses as $class):
                            $classTotal = (int)$class['total'];
                            $classPresent = (int)$class['present_count'];
                            $classLate = (int)$class['late_count'];
                            $classAbsent = (int)$class['absent_count'];
                            $classOther = (int)$class['other_count'];
                            $classUnmarked = max(0, $classTotal - (int)$class['marked']);
                        ?>
                            <div class="home-admin-class">
                                <div class="home-admin-class-head"><strong><?= e(($class['grade'] ?: 'Unassigned grade') . (!empty($class['section']) ? ' · ' . $class['section'] : '')) ?> <span>· <?= e($class['teacher_name'] ?: 'Unassigned teacher') ?></span></strong><span class="home-admin-note<?= $classUnmarked ? ' home-admin-warn' : '' ?>"><?= $classUnmarked ? $classUnmarked . ' unmarked' : 'All marked' ?></span></div>
                                <div class="home-admin-attendance-bar" aria-hidden="true">
                                    <span class="home-admin-bar-present" style="width:<?= round($classPresent / $classTotal * 100, 2) ?>%"></span><span class="home-admin-bar-late" style="width:<?= round($classLate / $classTotal * 100, 2) ?>%"></span><span class="home-admin-bar-absent" style="width:<?= round($classAbsent / $classTotal * 100, 2) ?>%"></span><span class="home-admin-bar-other" style="width:<?= round($classOther / $classTotal * 100, 2) ?>%"></span>
                                </div>
                                <p class="home-admin-note"><?= $classPresent ?> present · <?= $classLate ?> late · <?= $classAbsent ?> absent<?php if ($classOther): ?> · <?= $classOther ?> excused / holiday<?php endif; ?> · <?= $classTotal ?> total</p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>
        <div class="home-admin-operations">
            <section class="home-admin-panel home-admin-inbox" aria-labelledby="home-inbox-title">
                <p class="home-admin-eyebrow">Your inbox</p>
                <h2 id="home-inbox-title"><?= $homeInbox === null ? 'Inbox summary unavailable' : (int)$homeInbox['total'] . ' unread notification' . ((int)$homeInbox['total'] === 1 ? '' : 's') ?></h2>
                <p>School updates and requests sent to you.</p>
                <a class="btn" href="/notifications.php">Open inbox</a>
            </section>
            <section class="home-admin-panel" aria-labelledby="home-transport-title">
                <p class="home-admin-eyebrow">Transport today</p>
                <h2 id="home-transport-title"><?= $homeTrips === null ? 'Trip summary unavailable' : ((int)$homeTrips['total'] === 0 ? 'No trips created today' : (int)$homeTrips['running'] . ' trip' . ((int)$homeTrips['running'] === 1 ? '' : 's') . ' running') ?></h2>
                <p class="home-admin-note"><?= $homeTrips === null ? 'Open the board for route details.' : (int)$homeTrips['completed'] . ' completed · ' . (int)$homeTrips['scheduled'] . ' scheduled · ' . (int)$homeTrips['total'] . ' total' ?></p>
                <a class="home-admin-link" href="/transport/index.php">Open transport board <span aria-hidden="true">→</span></a>
            </section>
            <section class="home-admin-panel" aria-labelledby="home-upcoming-title">
                <p class="home-admin-eyebrow">Coming up</p><h2 id="home-upcoming-title">Tasks due next</h2>
                <?php if ($homeTasks === null): ?><p class="home-admin-note">Task summary unavailable.</p>
                <?php elseif (!$homeTasks): ?><p class="home-admin-note">No open tasks with an upcoming due date.</p>
                <?php else: ?><ul class="home-admin-upcoming"><?php foreach ($homeTasks as $task): ?><li><a href="/tasks/tasks.php?edit=<?= (int)$task['id'] ?>"><time datetime="<?= e($task['due_date']) ?>"><?= e(date('D j M', strtotime($task['due_date']))) ?></time><span><?= e($task['title']) ?></span></a></li><?php endforeach; ?></ul><?php endif; ?>
                <a class="home-admin-link" href="/tasks/tasks.php">All tasks <span aria-hidden="true">→</span></a>
            </section>
        </div>
        <?php if ($inStaffRoster):
            $homeCheckIn = $todayAttendance['check_in'] ?? null;
            $homeCheckOut = $todayAttendance['check_out'] ?? null;
        ?>
            <section class="home-admin-self" aria-label="My attendance">
                <div><strong>My attendance</strong><p class="home-admin-note"><?php if (!$homeCheckIn): ?>Not checked in yet<?php else: ?>In <?= e(substr($homeCheckIn, 0, 5)) ?><?= $homeCheckOut ? ' · Out ' . e(substr($homeCheckOut, 0, 5)) : '' ?><?php endif; ?></p></div>
                <form method="post" action="/staff/attendance.php">
                    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="return_to" value="/index.php">
                    <?php if (!$homeCheckIn || !$homeCheckOut): ?><input type="hidden" name="op" value="<?= $homeCheckIn ? 'self_out' : 'self_in' ?>"><button class="btn" type="submit"><?= $homeCheckIn ? 'Check out' : 'Check in' ?></button><?php else: ?><a class="btn" href="/staff/attendance.php">View attendance</a><?php endif; ?>
                </form>
            </section>
        <?php endif; ?>
    </div>
    <?php
    require __DIR__ . '/includes/footer.php';
    return;
}

// Single-module users go straight in.
$moduleCount = (int)$hasTasks + (int)$hasMontess + (int)$hasStudents + (int)$hasCrm + (int)$hasRecruit + (int)$hasStaff + (int)$hasExpenses + (int)$hasFees + (int)$hasLogbook + (int)$hasInventory + (int)$hasMaterials + (int)$hasWacrm + (int)$hasN8n + (int)$hasDaycare + (int)$hasPlans + (int)$hasTransport;
if ($moduleCount === 1 && !$showAllApps) {
    if ($hasTasks)     redirect('/tasks/index.php');
    if ($hasMontess)   redirect('/assessment/index.php');
    if ($hasStudents)  redirect('/students/index.php');
    if ($hasCrm)       redirect('/crm/index.php');
    if ($hasRecruit)   redirect('/recruitment/index.php');
    if ($hasStaff)     redirect('/staff/index.php');
    if ($hasExpenses)  redirect('/expenses/index.php');
    if ($hasFees)      redirect('/fees/index.php');
    if ($hasLogbook)   redirect('/logbook/index.php');
    if ($hasInventory) redirect('/inventory/index.php');
    if ($hasMaterials) redirect('/materials/daily.php');
    if ($hasPlans)     redirect('/plans/index.php');
    if ($hasWacrm)     redirect('/wacrm/index.php');
    if ($hasN8n)       redirect('/n8n/index.php');
    if ($hasPostiz)    redirect('/postiz/index.php');
    if ($hasDaycare)   redirect('/daycare/index.php');
    if ($hasTransport) redirect('/transport/index.php');
}
// 0 or 2+ modules → render the picker below.

// ---------- Stats for the picker tiles ------------------------------------
$tasksStats = ['todo' => 0, 'today' => 0, 'overdue' => 0];
if ($hasTasks) {
    try {
        $today = (new DateTime('today'))->format('Y-m-d');
        $row = db()->prepare("
            SELECT
              SUM(CASE WHEN c.is_done = 0 THEN 1 ELSE 0 END)                                AS open_tasks,
              SUM(CASE WHEN c.is_done = 0 AND t.due_date = :t1                THEN 1 ELSE 0 END) AS due_today,
              SUM(CASE WHEN c.is_done = 0 AND t.due_date IS NOT NULL AND t.due_date < :t2 THEN 1 ELSE 0 END) AS overdue
            FROM tasks t
            LEFT JOIN task_columns c ON c.id = t.column_id
        ");
        $row->execute([':t1' => $today, ':t2' => $today]);
        $r = $row->fetch();
        $tasksStats = [
            'todo'    => (int)($r['open_tasks'] ?? 0),
            'today'   => (int)($r['due_today']  ?? 0),
            'overdue' => (int)($r['overdue']    ?? 0),
        ];
    } catch (Throwable $e) { /* table may not exist yet — leave zeros */ }
}

$studentsStats = ['total' => 0, 'active' => 0];
if ($hasStudents) {
    try {
        $studentsStats['total']  = (int)db()->query("SELECT COUNT(*) FROM students")->fetchColumn();
        // is_active was added by migrate_002 — if it's missing the COALESCE keeps the count correct.
        $studentsStats['active'] = (int)db()->query("SELECT COUNT(*) FROM students WHERE COALESCE(is_active, 1) = 1")->fetchColumn();
    } catch (Throwable $e) { /* table may be in mid-migration */ }
}

$crmStats = ['open' => 0, 'weighted' => 0.0];
if ($hasCrm) {
    try {
        require_once __DIR__ . '/includes/crm.php';
        $open = "'" . implode("','", crm_open_statuses()) . "'";
        $crmStats['open'] = (int)db()->query(
            "SELECT COUNT(*) FROM inquiry_families WHERE status IN ($open)"
        )->fetchColumn();
        $proj = crm_revenue_projection();
        $crmStats['weighted'] = $proj['weighted'];
    } catch (Throwable $e) { /* tables may not exist yet */ }
}

$recruitStats = ['open' => 0, 'interviews_7d' => 0];
if ($hasRecruit) {
    try {
        require_once __DIR__ . '/includes/recruitment.php';
        $open = "'" . implode("','", recruit_open_statuses()) . "'";
        $recruitStats['open'] = (int)db()->query(
            "SELECT COUNT(*) FROM recruit_candidates WHERE status IN ($open)"
        )->fetchColumn();
        $recruitStats['interviews_7d'] = (int)db()->query("
            SELECT COUNT(*) FROM recruit_interviews
            WHERE occurred_at >= NOW() AND occurred_at <= DATE_ADD(NOW(), INTERVAL 7 DAY)
        ")->fetchColumn();
    } catch (Throwable $e) { /* tables may not exist yet */ }
}

$admTotal = 19000; $monthlyTotal = 8200;
if ($hasFees) {
    try {
        require_once __DIR__ . '/includes/fees.php';
        $fs = fee_structure();
        $admTotal     = array_sum(array_column($fs['admission'], 'amount'));
        $monthlyTotal = $fs['schoolFeeMonthly'] + $fs['monthlyBilling'];
    } catch (Throwable $e) {}
}

$expensesStats = ['this_month' => 0, 'pending' => 0, 'total' => 0.0];
if ($hasExpenses) {
    try {
        $monthStart = (new DateTime('first day of this month'))->format('Y-m-d');
        if ($user['role'] === 'admin') {
            $stmt = db()->prepare("
                SELECT
                  COUNT(*)                                                              AS n_month,
                  SUM(CASE WHEN status = 'submitted' THEN 1 ELSE 0 END)                 AS n_pending,
                  COALESCE(SUM(CASE WHEN expense_date >= :ms THEN amount ELSE 0 END), 0) AS total_month
                FROM expenses
            ");
            $stmt->execute([':ms' => $monthStart]);
        } else {
            $stmt = db()->prepare("
                SELECT
                  COUNT(*)                                                              AS n_month,
                  SUM(CASE WHEN status = 'submitted' THEN 1 ELSE 0 END)                 AS n_pending,
                  COALESCE(SUM(CASE WHEN expense_date >= :ms THEN amount ELSE 0 END), 0) AS total_month
                FROM expenses
                WHERE user_id = :u
            ");
            $stmt->execute([':ms' => $monthStart, ':u' => $user['id']]);
        }
        $r = $stmt->fetch();
        $expensesStats = [
            'this_month' => (int)($r['n_month']     ?? 0),
            'pending'    => (int)($r['n_pending']   ?? 0),
            'total'      => (float)($r['total_month'] ?? 0),
        ];
    } catch (Throwable $e) { /* table may not exist yet — leave zeros */ }
}

$mttStats = ['students' => 0, 'pending_this_month' => 0];
if ($hasMontess) {
    try {
        $month = current_month_year();
        if ($user['role'] === 'admin') {
            $mttStats['students'] = (int) db()->query("SELECT COUNT(*) FROM students")->fetchColumn();
            $stmt = db()->prepare("
                SELECT COUNT(*) FROM students s
                WHERE NOT EXISTS (
                    SELECT 1 FROM evaluation_cards e
                    WHERE e.student_id = s.id AND e.month_year = :m
                )
            ");
            $stmt->execute([':m' => $month]);
        } else {
            $stmt = db()->prepare("SELECT COUNT(*) FROM students WHERE teacher_id = :u");
            $stmt->execute([':u' => $user['id']]);
            $mttStats['students'] = (int)$stmt->fetchColumn();

            $stmt = db()->prepare("
                SELECT COUNT(*) FROM students s
                WHERE s.teacher_id = :u
                AND NOT EXISTS (
                    SELECT 1 FROM evaluation_cards e
                    WHERE e.student_id = s.id AND e.month_year = :m AND e.teacher_id = :u2
                )
            ");
            $stmt->execute([':u' => $user['id'], ':m' => $month, ':u2' => $user['id']]);
        }
        $mttStats['pending_this_month'] = (int)$stmt->fetchColumn();
    } catch (Throwable $e) { /* tables may not exist yet */ }
}

$pageTitle = 'Home — Little Graduates';
require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
    <div>
        <h1>Welcome, <?= e(first_name($user['name'])) ?> 👋</h1>
        <p class="muted"><?= e(date('l, j M')) ?>
            <?php if ($hasMontess): ?> · Assessment month: <strong><?= e(month_year_label(current_month_year())) ?></strong><?php endif; ?>
        </p>
    </div>
</div>

<?php if ($inStaffRoster):
    $in  = $todayAttendance['check_in']  ?? null;
    $out = $todayAttendance['check_out'] ?? null;
?>
<div class="card checkin-card">
    <div class="checkin-body">
        <div>
            <div class="checkin-label">My attendance</div>
            <?php if (!$in): ?>
                <div class="checkin-status muted">Not checked in yet — <?= e(date('H:i')) ?> now</div>
            <?php elseif (!$out): ?>
                <div class="checkin-status">Checked in at <strong><?= e(substr($in, 0, 5)) ?></strong></div>
            <?php else: ?>
                <div class="checkin-status">
                    In <strong><?= e(substr($in, 0, 5)) ?></strong>
                    · Out <strong><?= e(substr($out, 0, 5)) ?></strong>
                    <span class="pill pill-ok">Done for today</span>
                </div>
            <?php endif; ?>
        </div>
        <form method="post" action="/staff/attendance.php" class="checkin-action">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="return_to" value="/index.php">
            <?php if (!$in): ?>
                <input type="hidden" name="op" value="self_in">
                <button class="btn btn-primary btn-big">Check in now</button>
            <?php elseif (!$out): ?>
                <input type="hidden" name="op" value="self_out">
                <button class="btn btn-big">Check out</button>
            <?php else: ?>
                <a class="btn btn-ghost" href="/staff/attendance.php">View attendance</a>
            <?php endif; ?>
        </form>
    </div>
</div>
<?php endif; ?>

<?php
$staffStats = ['pending_leave' => 0, 'open_msgs' => 0];
if ($hasStaff) {
    try {
        $staffStats['pending_leave'] = (int)db()->query("SELECT COUNT(*) FROM staff_leave_requests WHERE status='pending'")->fetchColumn();
        $staffStats['open_msgs']     = (int)db()->query("SELECT COUNT(*) FROM staff_messages WHERE status IN ('open','acknowledged')")->fetchColumn();
    } catch (Throwable $e) {}
}

// App catalog — each entry: icon SVG, gradient class, subtitle, stats builder.
$apps = [];
if ($hasStudents) {
    $stats = [['label' => $studentsStats['active'] . ' active', 'tone' => '']];
    if ($studentsStats['total'] !== $studentsStats['active']) $stats[] = ['label' => $studentsStats['total'] . ' total', 'tone' => ''];
    $apps[] = ['key' => 'students', 'name' => 'Students', 'subtitle' => 'Roster · Parents · Attendance', 'href' => '/students/index.php', 'stats' => $stats];
}
if ($hasMontess) {
    $stats = [['label' => $mttStats['students'] . ' student' . ($mttStats['students'] === 1 ? '' : 's'), 'tone' => '']];
    if ($mttStats['pending_this_month'] > 0) $stats[] = ['label' => $mttStats['pending_this_month'] . ' pending', 'tone' => 'warn'];
    $apps[] = ['key' => 'assessment', 'name' => 'Assessment', 'subtitle' => 'Trainee teacher progress', 'href' => '/assessment/index.php', 'stats' => $stats];
}
if ($hasTasks) {
    $stats = [['label' => $tasksStats['todo'] . ' open', 'tone' => '']];
    if ($tasksStats['today']   > 0) $stats[] = ['label' => $tasksStats['today'] . ' today',   'tone' => ''];
    if ($tasksStats['overdue'] > 0) $stats[] = ['label' => $tasksStats['overdue'] . ' overdue', 'tone' => 'warn'];
    $apps[] = ['key' => 'tasks', 'name' => 'Tasks', 'subtitle' => 'Team board · Routines', 'href' => '/tasks/index.php', 'stats' => $stats];
}
if ($hasCrm) {
    $stats = [['label' => $crmStats['open'] . ' inquiries', 'tone' => '']];
    if ($crmStats['weighted'] > 0) $stats[] = ['label' => '₹' . number_format($crmStats['weighted'], 0) . '/mo', 'tone' => ''];
    $apps[] = ['key' => 'admissions', 'name' => 'Admissions', 'subtitle' => 'Pipeline · Tours · Follow-ups', 'href' => '/crm/index.php', 'stats' => $stats];
}
if ($hasRecruit) {
    $stats = [['label' => $recruitStats['open'] . ' candidates', 'tone' => '']];
    if ($recruitStats['interviews_7d'] > 0) $stats[] = ['label' => $recruitStats['interviews_7d'] . ' interviews 7d', 'tone' => 'warn'];
    $apps[] = ['key' => 'recruitment', 'name' => 'Recruitment', 'subtitle' => 'Candidates · Demo days', 'href' => '/recruitment/index.php', 'stats' => $stats];
}
if ($hasStaff) {
    $stats = [];
    if ($staffStats['pending_leave'] > 0) $stats[] = ['label' => $staffStats['pending_leave'] . ' leave', 'tone' => 'warn'];
    if ($staffStats['open_msgs']     > 0) $stats[] = ['label' => $staffStats['open_msgs'] . ' messages', 'tone' => ''];
    $apps[] = ['key' => 'staff', 'name' => 'Staff', 'subtitle' => 'Attendance · Leave · HR', 'href' => '/staff/index.php', 'stats' => $stats];
} else {
    // No module gates this one: everybody is entitled to leave, so everybody
    // gets a card for it. Those with the staff module reach the same page
    // through Staff, above, and do not need it listed twice.
    $myPendingLeave = 0;
    try {
        $st = db()->prepare("SELECT COUNT(*) FROM staff_leave_requests
                              WHERE user_id = :u AND status = 'pending'");
        $st->execute([':u' => (int)$user['id']]);
        $myPendingLeave = (int)$st->fetchColumn();
    } catch (Throwable $e) { /* pre-migration */ }
    $apps[] = ['key' => 'staff', 'name' => 'My leave', 'subtitle' => 'Balance · Apply · History',
               'href' => '/staff/leave.php',
               'stats' => $myPendingLeave > 0
                   ? [['label' => $myPendingLeave . ' awaiting approval', 'tone' => 'warn']] : []];
}

$dutyPendingHome = 0;
try {
    require_once __DIR__ . '/includes/duties.php';
    $dutyPendingHome = duty_pending_count((int)$user['id']);
} catch (Throwable $e) { $dutyPendingHome = 0; }
$apps[] = ['key' => 'duties', 'name' => 'My duties', 'subtitle' => 'Today’s checklist',
           'href' => '/duties/index.php',
           'stats' => $dutyPendingHome > 0
               ? [['label' => $dutyPendingHome . ' to tick', 'tone' => 'warn']] : []];
if ($user['role'] === 'admin') {
    $apps[] = ['key' => 'duties_admin', 'name' => 'Duty lists', 'subtitle' => 'Set up · Who’s done',
               'href' => '/duties/admin.php', 'stats' => []];
}
if ($hasFees || $hasExpenses) {
    $apps[] = ['key' => 'money', 'name' => 'Money overview', 'subtitle' => 'Collections · Dues · Spend', 'href' => '/money.php', 'stats' => []];
}
if ($hasExpenses) {
    $stats = [['label' => '₹' . number_format((float)$expensesStats['total'], 0), 'tone' => '']];
    if ($expensesStats['pending'] > 0) $stats[] = ['label' => $expensesStats['pending'] . ' to review', 'tone' => 'warn'];
    $apps[] = ['key' => 'expenses', 'name' => 'Expenses', 'subtitle' => 'Receipts · OCR · Reimburse', 'href' => '/expenses/index.php', 'stats' => $stats];
}
if ($hasFees) {
    $apps[] = ['key' => 'fees', 'name' => 'Fees', 'subtitle' => 'Calculator · CoFee · Guide', 'href' => '/fees/index.php',
               'stats' => [
                   ['label' => 'Admission ' . fee_inr($admTotal ?? 19000), 'tone' => ''],
                   ['label' => 'Monthly ' . fee_inr($monthlyTotal ?? 8200), 'tone' => ''],
               ]];
}
if ($hasLogbook) {
    $logToday = 0;
    try { $logToday = (int)db()->query("SELECT COUNT(*) FROM logbook_entries WHERE occurred_at >= CURDATE()")->fetchColumn(); } catch (Throwable $e) {}
    $stats = [];
    if ($logToday > 0) $stats[] = ['label' => $logToday . ' today', 'tone' => ''];
    $apps[] = ['key' => 'logbook', 'name' => 'Logbook', 'subtitle' => 'Visitors · Incidents · Observations', 'href' => '/logbook/index.php', 'stats' => $stats];
}
if ($hasInventory) {
    require_once __DIR__ . '/includes/inventory.php';
    $invStats = inventory_stats();
    $stats = [['label' => $invStats['items'] . ' items', 'tone' => '']];
    if ($invStats['low'] > 0) $stats[] = ['label' => $invStats['low'] . ' low', 'tone' => 'warn'];
    $apps[] = ['key' => 'inventory', 'name' => 'Inventory', 'subtitle' => 'Stock · Supplies · Reorder', 'href' => '/inventory/index.php', 'stats' => $stats];
}
if ($hasMaterials) {
    require_once __DIR__ . '/includes/materials.php';
    $mmTotal = (int)db()->query("SELECT COUNT(*) FROM mm_materials WHERE is_active = 1")->fetchColumn();
    $mmStmt  = db()->prepare("SELECT COUNT(*) FROM mm_condition_checks WHERE period = :p AND needs_replacement = 1");
    $mmStmt->execute([':p' => date('Y-m')]);
    $mmReplace = (int)$mmStmt->fetchColumn();
    $stats = [['label' => $mmTotal . ' materials', 'tone' => '']];
    if ($mmReplace > 0) $stats[] = ['label' => $mmReplace . ' to replace', 'tone' => 'warn'];
    $apps[] = ['key' => 'materials', 'name' => 'Materials', 'subtitle' => 'Daily check · photos · Kreedo', 'href' => '/materials/daily.php', 'stats' => $stats];
}
if ($hasPlans) {
    $planPending = 0;
    try {
        require_once __DIR__ . '/includes/plans.php';
        $openKeys = plan_teacher_open_week_keys();
        if (($user['role'] ?? '') === 'admin') {
            $ph = implode(',', array_fill(0, count($openKeys), '?'));
            $st = db()->prepare("SELECT COUNT(*) FROM weekly_plans WHERE week_key IN ($ph) AND status = 'submitted'");
            $st->execute($openKeys);
            $planPending = (int)$st->fetchColumn();
        } else {
            foreach ($openKeys as $wk) {
                $mine = plan_get_by_teacher_week((int)$user['id'], $wk);
                if ($mine === null || in_array((string)$mine['status'], ['draft', 'changes_requested'], true)) {
                    $planPending = 1;
                    break;
                }
            }
        }
    } catch (Throwable $e) { $planPending = 0; }
    $stats = $planPending > 0
        ? [['label' => ($user['role'] ?? '') === 'admin' ? ($planPending . ' to review') : 'Needs submit', 'tone' => 'warn']]
        : [];
    $apps[] = ['key' => 'plans', 'name' => 'Weekly Plans', 'subtitle' => 'Mon–Sat · Materials · Principal note', 'href' => '/plans/index.php', 'stats' => $stats];
}
if ($hasTransport) {
    $stats = [];
    try {
        $st = db()->prepare("SELECT COUNT(*) FROM transport_trips WHERE trip_date = CURDATE() AND status = 'running'");
        $st->execute();
        $onRoad = (int)$st->fetchColumn();
        if ($onRoad > 0) $stats[] = ['label' => $onRoad . ' on the road', 'tone' => 'warn'];
    } catch (Throwable $e) { /* transport tables may lag migration */ }
    $apps[] = ['key' => 'transport', 'name' => 'Transport', 'subtitle' => 'Daily cab · Pickup order · Parent alerts', 'href' => '/transport/index.php', 'stats' => $stats];
}
// External apps (wacrm, n8n, postiz) — driven by external_apps_registry() in
// includes/functions.php. Each tile shows the configured host as a hint,
// or "Not configured" prompting admin to set the URL.
foreach (external_apps_registry() as $appKey => $appMeta) {
    if (!user_has_module($user, $appKey)) continue;
    $url   = external_app_url($appKey);
    $host  = $url !== '' ? (parse_url($url, PHP_URL_HOST) ?: 'configured') : '';
    $stats = $host !== ''
        ? [['label' => $host, 'tone' => '']]
        : [['label' => 'Not configured', 'tone' => 'warn']];
    $apps[] = [
        'key'      => $appKey,
        'name'     => $appMeta['name'],
        'subtitle' => $appMeta['subtitle'],
        'href'     => $appMeta['route'],
        'stats'    => $stats,
    ];
}

// SVG glyphs — simple line icons (24x24, 1.8 stroke). Each module key maps here.
$icons = [
    'students'    => '<path d="M12 13a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    'assessment'  => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 8h6M9 12h6M9 16h4"/>',
    'tasks'       => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M8 10l2 2 4-4M8 16l2 2 4-4"/>',
    'admissions'  => '<path d="M4 4h16l-6 8v6l-4 2v-8L4 4Z"/>',
    'recruitment' => '<circle cx="9" cy="8" r="3"/><circle cx="17" cy="9" r="2.5"/><path d="M3 20a6 6 0 0 1 12 0M15 20a4 4 0 0 1 6 0"/>',
    'staff'       => '<path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z"/><rect x="6" y="14" width="12" height="7" rx="2"/><path d="M10 17h4"/>',
    'duties'      => '<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M8 10l2 2 4-4M8 16h8"/>',
    'duties_admin'=> '<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M8 10l2 2 4-4M8 16h8"/>',
    'expenses'    => '<rect x="4" y="5" width="16" height="14" rx="2"/><path d="M8 9h8M8 13h5M8 17h4"/><path d="M16 17l2 2 3-3"/>',
    'fees'        => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M8 7h8M8 11h8M8 15h4"/><circle cx="16" cy="16" r="2"/>',
    'money'       => '<circle cx="12" cy="12" r="9"/><path d="M9 8h6M9 12h6M10 8c3 0 4 1.5 4 3s-1 3-4 3l4 4"/>',
    'logbook'     => '<path d="M4 5a2 2 0 0 1 2-2h13v18H6a2 2 0 0 1-2-2Z"/><path d="M9 3v18M13 8h4M13 12h4"/>',
    'inventory'   => '<path d="M3 7l9-4 9 4-9 4-9-4Z"/><path d="M3 7v10l9 4 9-4V7"/><path d="M12 11v10"/>',
    'materials'   => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M8 4v16"/><path d="M15 13l2 2 3-3"/>',
    'plans'       => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 8h6M9 12h6M9 16h4"/>',
    'transport'   => '<path d="M5 17V8a3 3 0 0 1 3-3h8a3 3 0 0 1 3 3v9"/><path d="M3 17h18M5 12h14"/><circle cx="8" cy="18.5" r="1.5"/><circle cx="16" cy="18.5" r="1.5"/>',
];
// External-app SVGs are owned by the registry so they ship in one place.
foreach (external_apps_registry() as $extKey => $extMeta) {
    $icons[$extKey] = $extMeta['svg'];
}
// Group the tiles by what they're for, so the home screen reads as four
// short shelves instead of one 12-tile wall. Keys not listed land in Ops.
$GROUPS = [
    'children'   => ['label' => 'Children',   'keys' => ['students', 'assessment', 'logbook']],
    'admissions' => ['label' => 'Admissions', 'keys' => ['admissions']],
    'money'      => ['label' => 'Money',      'keys' => ['money', 'fees', 'expenses']],
    'ops'        => ['label' => 'School Ops', 'keys' => ['staff', 'duties', 'duties_admin', 'tasks', 'inventory', 'materials', 'plans', 'transport', 'recruitment', 'wacrm', 'n8n', 'postiz']],
];
$grouped = array_fill_keys(array_keys($GROUPS), []);
foreach ($apps as $app) {
    foreach ($GROUPS as $gk => $g) {
        if (in_array($app['key'], $g['keys'], true)) { $grouped[$gk][] = $app; continue 2; }
    }
    $grouped['ops'][] = $app;
}
?>

<?php foreach ($GROUPS as $gk => $g): if (!$grouped[$gk]) continue; ?>
<details class="app-group" open>
    <summary><?= e($g['label']) ?> <span class="muted small">(<?= count($grouped[$gk]) ?>)</span></summary>
    <ul class="app-grid" role="list">
        <?php foreach ($grouped[$gk] as $app): ?>
            <li>
                <a class="app-card" href="<?= e($app['href']) ?>">
                    <div class="app-icon app-icon-<?= e($app['key']) ?>">
                        <svg viewBox="0 0 24 24" width="34" height="34" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <?= $icons[$app['key']] ?? '' ?>
                        </svg>
                    </div>
                    <div class="app-text">
                        <div class="app-name"><?= e($app['name']) ?></div>
                        <div class="app-subtitle"><?= e($app['subtitle']) ?></div>
                        <?php if (!empty($app['stats'])): ?>
                            <div class="app-stats">
                                <?php foreach ($app['stats'] as $s): ?>
                                    <span class="pill <?= $s['tone'] === 'warn' ? 'pill-warn' : '' ?>"><?= e($s['label']) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</details>
<?php endforeach; ?>

<?php if (!$apps): ?>
    <div class="empty">
        <p>No apps assigned yet. Ask an admin to grant you access from <a href="/admin.php">Admin → Users</a>.</p>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
