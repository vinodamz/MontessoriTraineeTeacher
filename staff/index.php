<?php
/**
 * staff/index.php — Staff roster (admins) / self-redirect (non-admins).
 *
 * Admins see a table of every staff member with at-a-glance counts:
 * pending leave requests, this-month attendance, open messages. Non-admins
 * land on their own view.php — the rest of the module is self-service from
 * there.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/staff.php';

$user = require_module('staff');

if (!staff_is_admin($user)) {
    redirect('/staff/view.php?id=' . (int)$user['id']);
}

$roster   = staff_roster();
$photoMap = staff_photo_id_map();   // user_id → newest photo document id
$year     = (int)date('Y');
$month    = (int)date('n');

// Aggregate widgets in one shot, keyed by user_id.
$pendingByUser = [];
foreach (db()->query("
    SELECT user_id, COUNT(*) AS n FROM staff_leave_requests
    WHERE status = 'pending' GROUP BY user_id
")->fetchAll() as $r) $pendingByUser[(int)$r['user_id']] = (int)$r['n'];

$openMsgs = (int)db()->query("
    SELECT COUNT(*) FROM staff_messages WHERE status IN ('open','acknowledged')
")->fetchColumn();
$pendingAllLeaves = array_sum($pendingByUser);

$start = sprintf('%04d-%02d-01', $year, $month);
$end   = date('Y-m-t', strtotime($start));
$presentStmt = db()->prepare("
    SELECT user_id, COUNT(*) AS n FROM staff_attendance
    WHERE status IN ('present','late','wfh') AND att_date BETWEEN :s AND :e
    GROUP BY user_id
");
$presentStmt->execute([':s' => $start, ':e' => $end]);
$presentByUser = [];
foreach ($presentStmt->fetchAll() as $r) $presentByUser[(int)$r['user_id']] = (int)$r['n'];

// The roster is a read-only overview. Do not calculate balances or draft
// payslips here: those existing helpers perform ledger/allocation maintenance.
$staffToday = date('Y-m-d');
$staffIds = array_map(static fn(array $person): int => (int)$person['id'], $roster);
$staffReadRows = static function (string $sql, array $params = []): ?array {
    try {
        $statement = db()->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll();
    } catch (Throwable $e) {
        return null;
    }
};
$todayRows = $payRows = $issuedRows = $classRows = [];
if ($staffIds) {
    $staffPlaceholders = implode(',', array_fill(0, count($staffIds), '?'));
    $todayRows = $staffReadRows("SELECT user_id, status, check_in, check_out FROM staff_attendance
        WHERE att_date = ? AND user_id IN ($staffPlaceholders)", array_merge([$staffToday], $staffIds));
    // Same latest-effective-row rule as staff_current_pay(), in one batch.
    $payRows = $staffReadRows("SELECT p.* FROM staff_pay p
        WHERE p.user_id IN ($staffPlaceholders) AND p.effective_from <= ?
          AND NOT EXISTS (SELECT 1 FROM staff_pay newer WHERE newer.user_id = p.user_id
            AND newer.effective_from <= ? AND (newer.effective_from > p.effective_from
              OR (newer.effective_from = p.effective_from AND newer.id > p.id)))",
        array_merge($staffIds, [$staffToday, $staffToday]));
    $issuedRows = $staffReadRows("SELECT user_id, net_pay FROM staff_payslips
        WHERE user_id IN ($staffPlaceholders) AND period_year = ? AND period_month = ?",
        array_merge($staffIds, [$year, $month]));
    $classRows = $staffReadRows("SELECT teacher_id, grade, section FROM students
        WHERE teacher_id IN ($staffPlaceholders) AND COALESCE(is_active, 1) = 1
          AND COALESCE(enrollment_status, 'enrolled') = 'enrolled'
        GROUP BY teacher_id, grade, section ORDER BY grade, section", $staffIds);
}
$attendanceTodayByUser = $payByUser = $classesByUser = [];
foreach ($todayRows ?? [] as $row) $attendanceTodayByUser[(int)$row['user_id']] = $row;
foreach ($payRows ?? [] as $row) $payByUser[(int)$row['user_id']] = $row;
foreach ($classRows ?? [] as $row) $classesByUser[(int)$row['teacher_id']][] = $row['grade'] . (!empty($row['section']) ? ' ' . $row['section'] : '');
$activeStaff = $checkedInToday = $activeWithPay = 0;
$currentGross = $issuedNet = 0.0;
foreach ($roster as $person) {
    if ((int)$person['active'] !== 1) continue;
    $activeStaff++;
    $personId = (int)$person['id'];
    if (!empty($attendanceTodayByUser[$personId]['check_in'])) $checkedInToday++;
    if (isset($payByUser[$personId])) {
        $activeWithPay++;
        $currentGross += staff_pay_gross($payByUser[$personId]);
    }
}
foreach ($issuedRows ?? [] as $row) $issuedNet += (float)$row['net_pay'];
$pendingRequests = $staffReadRows("SELECT r.id, r.user_id, r.leave_type, r.start_date, r.end_date,
        r.half_day, r.days_count, r.reason, u.name AS user_name
    FROM staff_leave_requests r JOIN users u ON u.id = r.user_id
    WHERE r.status = 'pending' ORDER BY r.start_date, r.id LIMIT 4");
$staffMoney = static fn(float $amount): string => '₹' . number_format($amount, abs($amount - round($amount)) > 0.009 ? 2 : 0);
$staffAttendanceLabels = staff_attendance_statuses();
$staffLeaveLabels = staff_leave_types();
$bodyClass = 'page-staff-overview';

$pageTitle  = 'Staff';
$wideLayout = true;
require __DIR__ . '/../includes/header.php';
?>

<div class="staff-overview">
    <div class="staff-overview-heading">
        <div><h1>Staff</h1><p><?= count($roster) ?> on roster · <?= $activeStaff ?> active · <?= $todayRows === null ? 'Today’s attendance unavailable' : $checkedInToday . ' checked in today' ?></p></div>
        <div class="staff-overview-actions">
            <a class="btn staff-desktop-action" href="/staff/timesheet.php">Timesheet</a>
            <a class="btn staff-desktop-action" href="/staff/payroll.php">Payroll</a>
            <details class="staff-overview-tools"><summary class="btn">More tools <span aria-hidden="true">⌄</span></summary><div>
                <a href="/staff/attendance.php">Today's attendance</a>
                <a href="/staff/timesheet.php">Monthly in / out</a>
                <a href="/duties/admin.php">Duty lists</a>
                <a href="/staff/shifts.php">Working hours</a>
                <a href="/staff/leave.php">Leave requests</a>
                <a href="/staff/payroll.php">Payroll</a>
                <a href="/staff/messages.php">Messages · <?= $openMsgs ?> open</a>
                <a href="/recruitment/index.php">Recruitment</a>
            </div></details>
            <a class="btn btn-primary" href="/admin.php">+ Add person</a>
        </div>
    </div>

    <div class="staff-overview-layout">
        <section class="staff-roster-panel" aria-labelledby="staff-today-heading">
            <div class="staff-overview-section-head"><h2 id="staff-today-heading">Today</h2><time datetime="<?= e($staffToday) ?>"><?= e(date('D j M')) ?></time></div>
            <?php if (!$roster): ?>
                <div class="staff-overview-empty"><p>No staff yet. Add a person or hire a recruit from <a href="/recruitment/index.php">Recruitment</a>.</p></div>
            <?php else: ?>
                <div class="staff-roster-table-wrap"><table class="staff-overview-table">
                    <caption class="sr-only">Staff roster with today's recorded attendance, monthly attendance, leave links and current gross pay</caption>
                    <thead><tr><th scope="col">Person</th><th scope="col">Today</th><th scope="col">In</th><th scope="col">Leave</th><th scope="col">Current gross</th></tr></thead>
                    <tbody>
                    <?php foreach ($roster as $s):
                        $uid = (int)$s['id'];
                        $todayAttendance = $attendanceTodayByUser[$uid] ?? null;
                        $todayStatus = $todayAttendance['status'] ?? '';
                        $pay = $payByUser[$uid] ?? null;
                    ?>
                        <tr data-staff-id="<?= $uid ?>">
                            <th scope="row" class="staff-overview-person"><a href="/staff/view.php?id=<?= $uid ?>"><span class="staff-overview-avatar staff-overview-avatar-<?= $uid % 4 ?>"><?php if (!empty($photoMap[$uid])): ?><img src="/staff/download.php?id=<?= (int)$photoMap[$uid] ?>" alt="" loading="lazy"><?php else: ?><?= e(user_initials($s['name'])) ?><?php endif; ?></span><span><strong><?= e($s['name']) ?></strong><small><?= e(role_label((string)$s['role'])) ?><?php if (!empty($classesByUser[$uid])): ?> · <?= e(implode(', ', $classesByUser[$uid])) ?><?php endif; ?></small></span></a><span class="staff-account-status<?= (int)$s['active'] === 1 ? '' : ' is-inactive' ?>"><?= (int)$s['active'] === 1 ? 'Active account' : 'Inactive account' ?></span></th>
                            <td data-label="Today"><span class="staff-attendance-status staff-attendance-<?= e($todayStatus ?: 'unmarked') ?>"><?= $todayRows === null ? 'Unavailable' : ($todayAttendance ? e($staffAttendanceLabels[$todayStatus] ?? ucfirst($todayStatus)) : 'Not marked') ?></span><small class="staff-overview-subtext"><?= e(date('M')) ?>: <?= (int)($presentByUser[$uid] ?? 0) ?> recorded days*</small></td>
                            <td data-label="Check-in"><span class="staff-overview-time"><?= $todayRows === null ? 'Unavailable' : (!empty($todayAttendance['check_in']) ? e(staff_time_label($todayAttendance['check_in'])) : 'Not recorded') ?></span><?php if (!empty($todayAttendance['check_out'])): ?><small class="staff-overview-subtext">Out <?= e(staff_time_label($todayAttendance['check_out'])) ?></small><?php endif; ?></td>
                            <td data-label="Leave"><a class="staff-overview-text-link" href="/staff/leave.php?user_id=<?= $uid ?>#balance">View balance</a><?php if (!empty($pendingByUser[$uid])): ?><a class="staff-overview-pending" href="/staff/leave.php?user_id=<?= $uid ?>"><?= (int)$pendingByUser[$uid] ?> pending</a><?php else: ?><small class="staff-overview-subtext">No pending requests</small><?php endif; ?></td>
                            <td data-label="Current gross"><?php if ($payRows === null): ?><span class="staff-overview-muted">Unavailable</span><?php elseif ($pay): ?><a class="staff-overview-text-link staff-overview-pay" href="/staff/pay.php?id=<?= $uid ?>"><?= e($staffMoney(staff_pay_gross($pay))) ?></a><small class="staff-overview-subtext">per month · effective <?= e(date('j M Y', strtotime($pay['effective_from']))) ?></small><?php else: ?><a class="staff-overview-text-link" href="/staff/pay.php?id=<?= $uid ?>">Set pay</a><small class="staff-overview-subtext">No current structure</small><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <div class="staff-roster-notes"><p>*Monthly recorded days include Present, Late and WFH marks.</p><p>Current gross uses the structure effective on <?= e(date('j M Y')) ?>, before deductions and loss of pay.</p></div>
            <?php endif; ?>
        </section>

        <aside class="staff-overview-side" aria-label="Leave requests and payroll">
            <section class="staff-overview-panel" aria-labelledby="staff-pending-heading">
                <div class="staff-overview-section-head"><h2 id="staff-pending-heading">Leave requests</h2><span class="staff-request-count"><?= $pendingAllLeaves ?> pending</span></div>
                <?php if ($pendingRequests === null): ?><p class="staff-overview-muted">Request summary unavailable. Open leave requests to review the queue.</p>
                <?php elseif (!$pendingRequests): ?><p class="staff-overview-muted">No requests are waiting for a decision.</p>
                <?php else: ?>
                    <ul class="staff-pending-requests">
                    <?php foreach ($pendingRequests as $request): ?>
                        <li><div><strong><?= e($request['user_name']) ?></strong><span><?= e($staffLeaveLabels[$request['leave_type']] ?? $request['leave_type']) ?> · <?= e(staff_leave_days_phrase((float)$request['days_count'])) ?></span><span><?= e(date('D j M Y', strtotime($request['start_date']))) ?><?= $request['end_date'] !== $request['start_date'] ? ' to ' . e(date('D j M Y', strtotime($request['end_date']))) : '' ?><?php if ($request['half_day'] !== ''): ?> · <?= $request['half_day'] === 'first' ? 'First half' : 'Second half' ?><?php endif; ?></span><?php if (!empty($request['reason'])): ?><p><?= e($request['reason']) ?></p><?php endif; ?></div><a class="btn" href="/staff/leave.php#leave-request-<?= (int)$request['id'] ?>" aria-label="Review leave request from <?= e($request['user_name']) ?>">Review</a></li>
                    <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <a class="staff-overview-text-link" href="/staff/leave.php">All leave requests <span aria-hidden="true">→</span></a>
            </section>

            <section class="staff-payroll-panel" aria-labelledby="staff-payroll-heading">
                <p class="staff-overview-eyebrow">Pay overview</p><h2 id="staff-payroll-heading">Current monthly gross</h2>
                <strong class="staff-payroll-value"><?= $payRows === null ? 'Unavailable' : e($staffMoney($currentGross)) ?></strong>
                <p>Active roster · structures effective <?= e(date('j M Y')) ?> · before deductions and loss of pay.</p>
                <?php if ($payRows !== null): ?><p><?= $activeWithPay ?> of <?= $activeStaff ?> active staff have a pay structure. <?= $activeStaff - $activeWithPay ?> without a current structure.</p><?php if ($activeStaff > 0): ?><progress value="<?= $activeWithPay ?>" max="<?= $activeStaff ?>" aria-label="Active staff with a current pay structure"></progress><?php endif; ?><?php endif; ?>
                <div class="staff-issued-summary"><h3><?= e(date('F')) ?> issued net</h3><?php if ($issuedRows === null): ?><p>Issued payslip summary unavailable.</p><?php elseif (!$issuedRows): ?><p>No payslips issued for this month.</p><?php else: ?><strong><?= e($staffMoney($issuedNet)) ?></strong><p><?= count($issuedRows) ?> stored payslip<?= count($issuedRows) === 1 ? '' : 's' ?> · all roster members, including inactive accounts.</p><?php endif; ?></div>
                <a class="btn" href="/staff/payroll.php">Open payroll</a>
            </section>
            <a class="staff-messages-shortcut" href="/staff/messages.php"><span><strong>Staff messages</strong><span><?= $openMsgs ?> open or acknowledged</span></span><span aria-hidden="true">→</span></a>
        </aside>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
