<?php
/** Personal home: classroom work for teachers, own work and attendance for staff. */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/class_attendance.php';
require_once __DIR__ . '/includes/staff.php';
require_once __DIR__ . '/includes/duties.php';
require_once __DIR__ . '/includes/plans.php';
require_once __DIR__ . '/includes/materials.php';

$user = require_login();
$uid = (int)$user['id'];
$isSupport = ($user['role'] ?? '') === 'non_teaching';
$onStaffRoster = staff_is_on_roster($user);
// A staff home must not require a classroom grant. Support homes deliberately
// do not load student records, even when an extra module has been granted.
$canClass = !$isSupport && class_attendance_can_open($user);
if (!$onStaffRoster && !$canClass) {
    http_response_code(403);
    exit('Forbidden — My Day is for staff.');
}

$today = date('Y-m-d');
$niceDate = date('l, j F');
$in = $out = null;
$shiftLabel = '';
try {
    $stmt = db()->prepare('SELECT check_in, check_out FROM staff_attendance WHERE user_id = :u AND att_date = :d');
    $stmt->execute([':u' => $uid, ':d' => $today]);
    $attendance = $stmt->fetch() ?: [];
    $in = $attendance['check_in'] ?? null;
    $out = $attendance['check_out'] ?? null;
    $shiftLabel = staff_shift_label(staff_shift($uid));
} catch (Throwable $e) { /* Own staff tables may not yet be provisioned. */ }

$myClass = $canClass ? class_attendance_my_class($uid, $today) : [];
$classCounts = class_attendance_counts($myClass);
$unmarked = $classCounts['unsaved'];
$pendingAssess = $myClass ? class_attendance_pending_assessments($user) : 0;
$hasAssessments = $canClass && user_has_module($user, 'montessori');
$classGrades = array_values(array_unique(array_column($myClass, 'grade')));
$classLabel = count($classGrades) === 1 ? (string)$classGrades[0] : 'My class';
$canCover = $canClass && class_attendance_can_mark_any($user);
$coverClasses = [];
if ($canCover) {
    $coverClasses = db()->query("SELECT grade, COUNT(*) AS children FROM students
        WHERE COALESCE(is_active, 1) = 1 AND COALESCE(enrollment_status, 'enrolled') = 'enrolled'
        GROUP BY grade ORDER BY " . grade_sql_order('grade'))->fetchAll();
    $validGrades = grade_names();
    $coverClasses = array_values(array_filter($coverClasses, static fn(array $row): bool => in_array($row['grade'], $validGrades, true)));
}
// Birthday notices use the same own-class records as attendance, not a
// school-wide query that could disclose children to a restricted login.
$birthdays = array_values(array_filter($myClass, static fn(array $s): bool => !empty($s['dob']) && substr((string)$s['dob'], 5, 5) === date('m-d')));

$myLeave = null;
$myLeavePending = 0;
try {
    $myLeave = staff_leave_balance_at($uid);
    $stmt = db()->prepare("SELECT COUNT(*) FROM staff_leave_requests WHERE user_id = :u AND status = 'pending'");
    $stmt->execute([':u' => $uid]);
    $myLeavePending = (int)$stmt->fetchColumn();
} catch (Throwable $e) { $myLeave = null; }

$dutyItems = [];
$dutyPending = $dutyDone = 0;
$dutiesReady = duty_tables_ready();
if ($dutiesReady) {
    duty_materialize_for_user($uid);
    foreach (DUTY_FREQUENCIES as $freq) {
        foreach (duty_items_for_user($uid, $freq, duty_period_key($freq)) as $item) {
            $item['home_period'] = duty_now_label($freq);
            $dutyItems[] = $item;
            if ($item['status'] === 'pending') $dutyPending++;
            if ($item['status'] === 'done') $dutyDone++;
        }
    }
}
$hasLogbook = !$isSupport && user_has_module($user, 'logbook');
$hasPlan = plan_can_access($user);
$hasMaterials = mm_can_daily_check($user);

// Transport has a shared module scope, not a per-user route assignment.
// Only a real trip ID is used for a trip link; an unstarted route uses the
// existing CSRF-protected open-trip action on the transport board instead.
$hasTransport = $isSupport && user_has_module($user, 'transport');
$nextTrip = null;
if ($hasTransport) {
    require_once __DIR__ . '/includes/transport.php';
    if (transport_tables_ready()) {
        $trips = array_values(array_filter(transport_board($today), static fn(array $row): bool => !in_array($row['trip']['status'] ?? 'scheduled', ['completed', 'cancelled'], true)));
        usort($trips, static function (array $a, array $b): int {
            $aRunning = ($a['trip']['status'] ?? '') === 'running';
            $bRunning = ($b['trip']['status'] ?? '') === 'running';
            if ($aRunning !== $bRunning) return $aRunning ? -1 : 1;
            return strcmp((string)($a['route'][$a['direction'] . '_time'] ?? ''), (string)($b['route'][$b['direction'] . '_time'] ?? ''));
        });
        $nextTrip = $trips[0] ?? null;
    }
}

$homeIcon = static function (string $name): string {
    $paths = [
        'check' => '<path d="m5 12 4 4L19 6"/>',
        'class' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M22 21v-2a4 4 0 0 0-3-3.87"/><circle cx="9" cy="7" r="4"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'star' => '<path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-2.9-5.6 2.9 1.1-6.2L3 9.6l6.2-.9Z"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18"/>',
        'write' => '<path d="m16 3 5 5L9 20l-6 1 1-6ZM14 5l5 5M14 21h7"/>',
        'alert' => '<path d="m10.3 3.9-8 14a2 2 0 0 0 1.7 3h16a2 2 0 0 0 1.7-3l-8-14a2 2 0 0 0-3.4 0ZM12 9v4M12 17h.01"/>',
        'task' => '<path d="M9 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V9M9 11l3 3L22 4"/>',
        'pin' => '<path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="3"/>',
        'bus' => '<rect x="4" y="3" width="16" height="16" rx="3"/><path d="M4 10h16M8 19v2M16 19v2M8 15h.01M16 15h.01"/>',
        'bell' => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/>',
    ];
    return '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? $paths['task']) . '</svg>';
};
$needs = [];
if ($hasAssessments && $myClass) $needs[] = ['href' => '/assessment/index.php', 'icon' => 'star', 'tone' => 'pink', 'title' => $pendingAssess > 0 ? 'Assess ' . $pendingAssess . ' ' . ($pendingAssess === 1 ? 'child' : 'children') . ' for ' . date('F') : date('F') . ' assessments', 'detail' => (count($myClass) - $pendingAssess) . ' of ' . count($myClass) . ' in my class done'];
if ($hasPlan) $needs[] = ['href' => '/plans/index.php', 'icon' => 'calendar', 'tone' => 'amber', 'title' => 'Weekly plan', 'detail' => 'Open your classroom plan'];
if ($hasMaterials) $needs[] = ['href' => '/materials/daily.php', 'icon' => 'task', 'tone' => 'blue', 'title' => 'Materials check', 'detail' => "Open today's checklist"];

$greeting = $isSupport ? 'Hello' : ((int)date('G') < 12 ? 'Good morning' : ((int)date('G') < 17 ? 'Good afternoon' : 'Good evening'));
$pageTitle = 'Today';
$bodyClass = 'page-today persona-home';
require __DIR__ . '/includes/header.php';
?>
<div class="today-home<?= $isSupport ? ' today-support' : '' ?><?= !$canClass && !$hasTransport && !$needs ? ' today-personal-only' : '' ?>">
    <div class="today-heading">
        <div><p><?= e($niceDate) ?></p><h1><?= e($greeting) ?>, <?= e(first_name($user['name'])) ?></h1></div>
        <a class="today-notifications" href="/notifications.php" aria-label="Notifications<?= $unreadCount > 0 ? ', ' . (int)$unreadCount . ' unread' : '' ?>"><?= $homeIcon('bell') ?><?php if ($unreadCount > 0): ?><span aria-hidden="true"></span><?php endif; ?></a>
    </div>

    <?php if ($onStaffRoster): ?>
    <div class="today-checkin<?= $in ? ' is-checked' : '' ?><?= $isSupport && !$in ? ' today-arrival' : '' ?>">
        <span class="today-checkin-icon"><?= $homeIcon($in ? 'check' : 'pin') ?></span>
        <div>
            <strong><?php if (!$in): ?><?= $isSupport ? "I'm here" : 'Start your day' ?><?php elseif (!$out): ?>Checked in at <?= e(staff_time_label($in)) ?><?php else: ?>Checked out at <?= e(staff_time_label($out)) ?><?php endif; ?></strong>
            <?php if (!$in): ?><span><?= $shiftLabel !== '' ? 'Shift ' . e($shiftLabel) : 'Record your arrival for today' ?></span>
            <?php elseif ($out): ?><span>Checked in <?= e(staff_time_label($in)) ?></span><?php endif; ?>
        </div>
        <?php if (!$in || !$out): ?>
        <form method="post" action="/staff/attendance.php">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="return_to" value="/today.php">
            <input type="hidden" name="op" value="<?= $in ? 'self_out' : 'self_in' ?>">
            <button class="btn" type="submit"><?= $in ? 'Check out' : 'Check in' ?></button>
        </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($myClass): ?>
    <div class="today-desk-stats" aria-label="My day at a glance">
        <div><span>My class today</span><strong><?= count($myClass) ?> children</strong><small><?= count($classGrades) ?> <?= count($classGrades) === 1 ? 'grade' : 'grades' ?> · <?= $unmarked ?> attendance unsaved</small></div>
        <?php if ($hasAssessments): ?><div><span><?= e(date('F')) ?> assessments</span><strong><?= count($myClass) - $pendingAssess ?> of <?= count($myClass) ?></strong><progress value="<?= count($myClass) - $pendingAssess ?>" max="<?= count($myClass) ?>" aria-label="Children assessed this month"></progress></div><?php endif; ?>
        <div><span>My duties</span><strong><?= $dutyPending ?> pending</strong><small><?= $dutyDone ?> completed in current periods</small></div>
        <?php if ($myLeave !== null): ?><div><span>My leave</span><strong><?= e(staff_leave_days_phrase((float)$myLeave['balance'])) ?></strong><small><?= $myLeavePending > 0 ? $myLeavePending . ' requests awaiting review' : 'Available balance' ?></small></div><?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="today-columns">
        <div class="today-main">
            <?php if ($myClass): ?>
            <section class="today-hero" aria-labelledby="today-attendance-heading">
                <p class="today-eyebrow"><?= e($classLabel) ?> · <?= count($myClass) ?> children</p>
                <h2 id="today-attendance-heading"><?= $unmarked > 0 ? ($unmarked === count($myClass) ? 'Attendance not taken yet' : $unmarked . ' attendance marks to save') : 'Attendance is saved' ?></h2>
                <div class="today-avatars" aria-hidden="true">
                    <?php foreach (array_slice($myClass, 0, 3) as $child): ?><span style="--card:<?= e(user_color((int)$child['id'])) ?>"><?= e(user_initials(trim($child['first_name'] . ' ' . $child['last_name']))) ?></span><?php endforeach; ?>
                    <?php if (count($myClass) > 3): ?><span class="today-avatar-more">+<?= count($myClass) - 3 ?></span><?php endif; ?>
                </div>
                <a class="btn btn-primary today-primary" href="/students/attendance.php?scope=own"><?= $unmarked > 0 ? 'Take attendance' : 'Review attendance' ?></a>
            </section>
            <?php elseif ($canCover && $coverClasses): ?>
            <section class="today-panel today-cover" aria-labelledby="cover-heading">
                <h2 class="today-eyebrow" id="cover-heading">Which class are you covering?</h2>
                <p class="muted">Choose a class to open today's attendance.</p>
                <form method="get" action="/students/attendance.php">
                    <fieldset class="today-class-choices">
                        <legend class="sr-only">Class to cover</legend>
                        <?php foreach ($coverClasses as $i => $cover): ?>
                        <label class="today-class-choice"><input type="radio" name="grade" value="<?= e($cover['grade']) ?>"<?= $i === 0 ? ' checked' : '' ?> required><span class="today-class-abbr"><?= e(user_initials((string)$cover['grade'])) ?></span><span><strong><?= e($cover['grade']) ?></strong><small><?= (int)$cover['children'] ?> enrolled children</small></span></label>
                        <?php endforeach; ?>
                    </fieldset>
                    <button type="submit" class="btn btn-primary today-primary">Open class attendance</button>
                </form>
            </section>
            <?php elseif ($canClass): ?>
            <section class="today-panel today-empty-class">
                <?= $homeIcon('class') ?><h2>Your classroom</h2>
                <p>No class is assigned to you yet. Ask an admin to assign your students.</p>
                <?php if ($canCover): ?><a class="btn" href="/students/attendance.php">Open attendance</a><?php endif; ?>
            </section>
            <?php endif; ?>

            <?php if ($hasTransport): ?>
            <section class="today-hero today-trip" aria-labelledby="today-trip-heading">
                <p class="today-eyebrow"><?= $homeIcon('bus') ?> Transport today</p>
                <?php if ($nextTrip): $route = $nextTrip['route']; $trip = $nextTrip['trip']; $direction = $nextTrip['direction']; $tripTime = $route[$direction . '_time'] ?? ''; ?>
                <h2 id="today-trip-heading"><?= e($route['name']) ?></h2>
                <p><?= e(transport_direction_label($direction)) ?><?= $tripTime ? ' · ' . e(staff_time_label($tripTime)) : '' ?> · <?= e(transport_trip_status_label($trip['status'] ?? 'scheduled')) ?></p>
                <?php if (!empty($route['cab_name'])): ?><p class="today-trip-meta"><?= e($route['cab_name']) ?></p><?php endif; ?>
                <?php if (!empty($trip['id'])): ?>
                <a class="btn btn-primary today-primary" href="/transport/trip.php?id=<?= (int)$trip['id'] ?>">Open trip</a>
                <?php else: ?>
                <form method="post" action="/transport/index.php">
                    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="open"><input type="hidden" name="route_id" value="<?= (int)$route['id'] ?>"><input type="hidden" name="direction" value="<?= e($direction) ?>">
                    <button type="submit" class="btn btn-primary today-primary">Open trip</button>
                </form>
                <?php endif; ?>
                <?php else: ?>
                <h2 id="today-trip-heading">No upcoming trips today</h2>
                <a class="btn today-primary" href="/transport/index.php">View transport board</a>
                <?php endif; ?>
            </section>
            <?php endif; ?>

            <?php if ($needs): ?>
            <section class="today-panel today-needs" aria-labelledby="today-needs-heading">
                <div class="today-section-heading"><h2 id="today-needs-heading">Needs you today</h2><span><?= count($needs) ?> <?= count($needs) === 1 ? 'item' : 'items' ?></span></div>
                <ul>
                    <?php foreach ($needs as $need): ?><li><a href="<?= e($need['href']) ?>"><span class="today-icon today-tone-<?= e($need['tone']) ?>"><?= $homeIcon($need['icon']) ?></span><span><strong><?= e($need['title']) ?></strong><small><?= e($need['detail']) ?></small></span><span class="today-chevron" aria-hidden="true">›</span></a></li><?php endforeach; ?>
                </ul>
            </section>
            <?php endif; ?>

            <?php if (!$isSupport): ?><nav class="today-quick-actions" aria-label="Quick actions">
                <?php if ($hasAssessments && $myClass): ?>
                <a href="/assessment/observe.php"><span class="today-quick-pink"><?= $homeIcon('write') ?></span><strong>Note an observation</strong></a>
                <?php endif; ?>
                <?php if ($hasLogbook): ?>
                <?php if (!$hasAssessments || !$myClass): ?>
                <a href="/logbook/add.php?type=observation"><span class="today-quick-pink"><?= $homeIcon('write') ?></span><strong>Note an observation</strong></a>
                <?php endif; ?>
                <a href="/logbook/add.php?type=incident"><span class="today-quick-amber"><?= $homeIcon('alert') ?></span><strong>Report an incident</strong></a>
                <?php endif; ?>
                <?php if ($onStaffRoster): ?><a href="/staff/leave.php"><span class="today-quick-green"><?= $homeIcon('calendar') ?></span><strong>Apply for leave</strong></a><?php endif; ?>
                <?php if (!$hasLogbook): ?><a href="/duties/index.php"><span class="today-quick-green"><?= $homeIcon('task') ?></span><strong>My duties</strong></a><?php endif; ?>
            </nav><?php endif; ?>

            <?php if ($myClass): ?>
            <section class="today-panel today-class-glance" aria-labelledby="class-glance-heading">
                <div class="today-section-heading"><h2 id="class-glance-heading"><?= e($classLabel) ?> at a glance</h2><span><?= count($myClass) ?> children</span></div>
                <ul><?php foreach ($myClass as $child): $full = trim($child['first_name'] . ' ' . $child['last_name']); ?><li><a href="/students/view.php?id=<?= (int)$child['id'] ?>"><span class="student-avatar" style="--card:<?= e(user_color((int)$child['id'])) ?>"><?= e(user_initials($full)) ?></span><span><strong><?= e($full) ?></strong><small><?= e($child['status'] ? ucfirst((string)$child['status']) : 'Attendance not saved') ?></small></span></a></li><?php endforeach; ?></ul>
            </section>
            <?php endif; ?>
        </div>

        <aside class="today-side" aria-label="My work and leave">
            <section class="today-panel today-duties" aria-labelledby="today-duties-heading">
                <div class="today-section-heading"><h2 id="today-duties-heading">My duties</h2><span><?= $dutyDone ?> of <?= count($dutyItems) ?> done</span></div>
                <?php if ($dutyItems): ?>
                <progress value="<?= $dutyDone ?>" max="<?= count($dutyItems) ?>" aria-label="My duties completed"></progress>
                <ul>
                    <?php foreach (array_slice($dutyItems, 0, 6) as $item): $done = $item['status'] === 'done'; $actionHref = duty_action_href((string)($item['action_key'] ?? ''), $uid); ?>
                    <li class="<?= $done ? 'is-done' : '' ?>">
                        <form method="post" action="/duties/index.php">
                            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="mark"><input type="hidden" name="id" value="<?= (int)$item['id'] ?>"><input type="hidden" name="status" value="<?= $done ? 'pending' : 'done' ?>">
                            <button type="submit" class="today-duty-check" aria-label="<?= e(($done ? 'Undo completion: ' : 'Mark done: ') . $item['title']) ?>"><?= $done ? $homeIcon('check') : '' ?></button>
                        </form>
                        <div><strong><?= e($item['title']) ?></strong><small><?= e($item['home_period']) ?><?= !empty($item['notes']) ? ' · ' . e($item['notes']) : '' ?></small><?php if ($item['status'] === 'not_done'): ?><small class="today-duty-reason">Could not complete: <?= e($item['reason'] ?? '') ?></small><?php endif; ?><?php if ($actionHref !== ''): ?><a class="today-duty-open" href="<?= e($actionHref) ?>">Open <?= ($item['action_key'] ?? '') === 'weekly_plan' ? 'plan' : 'checklist' ?> →</a><?php endif; ?></div>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php else: ?><p class="muted"><?= $dutiesReady ? 'No duties assigned right now.' : 'Your duties are not available yet.' ?></p><?php endif; ?>
                <a class="today-text-link" href="/duties/index.php">View all duties<?= $dutyPending > 0 ? ' · ' . $dutyPending . ' pending' : '' ?> <span aria-hidden="true">→</span></a>
            </section>

            <?php if ($myLeave !== null): ?>
            <section class="today-panel today-leave" aria-labelledby="today-leave-heading">
                <div class="today-section-heading"><h2 id="today-leave-heading">My leave</h2><?= $homeIcon('calendar') ?></div>
                <p class="today-leave-balance"><?= e(staff_leave_days_phrase((float)$myLeave['balance'])) ?><span>available</span></p>
                <?php if ($myLeavePending > 0): ?><p class="muted"><?= $myLeavePending ?> <?= $myLeavePending === 1 ? 'request awaiting' : 'requests awaiting' ?> review</p><?php endif; ?>
                <a class="today-text-link" href="/staff/leave.php">View leave and requests <span aria-hidden="true">→</span></a>
            </section>
            <?php endif; ?>

            <?php if ($birthdays): ?>
            <section class="today-panel today-birthdays"><h2>Birthdays in my class</h2><ul><?php foreach ($birthdays as $child): ?><li><a href="/students/view.php?id=<?= (int)$child['id'] ?>"><?= e(trim($child['first_name'] . ' ' . $child['last_name'])) ?></a><span>Today</span></li><?php endforeach; ?></ul></section>
            <?php endif; ?>

            <?php if ($myClass && $canCover && $coverClasses): ?>
            <details class="today-panel today-cover-more"><summary>Covering another class?</summary><form method="get" action="/students/attendance.php"><label for="today-cover-grade">Class</label><select id="today-cover-grade" name="grade"><?php foreach ($coverClasses as $cover): ?><option value="<?= e($cover['grade']) ?>"><?= e($cover['grade']) ?> · <?= (int)$cover['children'] ?> enrolled</option><?php endforeach; ?></select><button class="btn" type="submit">Open class attendance</button></form></details>
            <?php endif; ?>
        </aside>
    </div>

    <?php if ($myClass): ?>
    <details class="today-panel today-attendance" id="my-class-attendance">
        <summary>My class attendance <span><?= $unmarked > 0 ? $unmarked . ' not saved' : 'Saved for today' ?></span></summary>
        <form method="post" action="/students/attendance.php">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="date" value="<?= e($today) ?>"><input type="hidden" name="grade" value=""><input type="hidden" name="return_to" value="/today.php">
            <div class="att-actionbar"><strong>Today · <?= e($classLabel) ?></strong><button class="btn" type="button" data-att-all="present">All present</button><a class="btn btn-ghost" href="/students/attendance.php">Full page</a></div>
            <ul class="att-grid">
                <?php foreach ($myClass as $s): $sid = (int)$s['id']; $status = $s['status'] ?? 'present'; $full = trim($s['first_name'] . ' ' . $s['last_name']); ?>
                <li class="att-row" style="--card:<?= e(user_color($sid)) ?>">
                    <div class="att-who"><span class="student-avatar"><?= e(user_initials($full)) ?></span><div><div class="att-name"><a href="/students/view.php?id=<?= $sid ?>"><?= e($full) ?></a></div><div class="muted small"><span class="<?= e(grade_badge_class($s['grade'])) ?>"><?= e($s['grade']) ?></span><?php if (empty($s['status'])): ?> · <span class="pill pill-warn">not saved yet</span><?php endif; ?></div></div></div>
                    <div class="att-status"><?php foreach (CLASS_ATTENDANCE_STATUSES as $st): ?><label class="att-opt att-<?= e($st) ?><?= $status === $st ? ' is-on' : '' ?>"><input type="radio" name="mark[<?= $sid ?>][status]" value="<?= e($st) ?>"<?= $status === $st ? ' checked' : '' ?>><?= e(ucfirst($st)) ?></label><?php endforeach; ?></div>
                    <details class="att-notes"<?= trim((string)($s['notes'] ?? '')) !== '' ? ' open' : '' ?>><summary>Add a note</summary><input type="text" name="mark[<?= $sid ?>][notes]" maxlength="255" placeholder="Note for <?= e($s['first_name']) ?> (optional)" aria-label="Note for <?= e($full) ?>" value="<?= e($s['notes'] ?? '') ?>"></details>
                </li>
                <?php endforeach; ?>
            </ul>
            <div class="actions att-savebar"><button class="btn btn-big" type="submit">Save attendance</button></div>
        </form>
    </details>
    <script>
    (() => {
        const panel = document.getElementById('my-class-attendance');
        document.querySelectorAll('[data-open-attendance]').forEach(link => link.addEventListener('click', () => { panel.open = true; }));
        if (location.hash === '#my-class-attendance') panel.open = true;
        panel.querySelectorAll('.att-row').forEach(row => row.addEventListener('change', event => {
            if (event.target.matches('input[type=radio]')) row.querySelectorAll('.att-opt').forEach(label => label.classList.toggle('is-on', label.querySelector('input').checked));
        }));
        panel.querySelectorAll('[data-att-all]').forEach(button => button.addEventListener('click', () => {
            panel.querySelectorAll('.att-row').forEach(row => {
                const radio = row.querySelector('input[type=radio][value="' + button.dataset.attAll + '"]');
                if (radio) { radio.checked = true; radio.dispatchEvent(new Event('change', {bubbles: true})); }
            });
        }));
    })();
    </script>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
