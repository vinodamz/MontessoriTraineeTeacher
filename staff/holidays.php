<?php
/**
 * staff/holidays.php — the staff calendar (admins).
 *
 * Working days are every day except the weekly off days and the holidays
 * listed here. An absence on a working day with no leave applied is taken
 * as leave ("Absent, no leave applied"), from the balance first and then as
 * loss of pay. See staff_absence_sync() in includes/staff.php.
 *
 *   POST op=add      { from, to, name }   Add one holiday or a range.
 *   POST op=delete   { date }             Remove a holiday.
 *   POST op=settings { off[], unmarked, start } Weekly offs and the rule.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/staff.php';

$user = require_login();
if (!staff_is_admin($user)) {
    redirect('/staff/leave.php');
}

$year = (int)($_GET['year'] ?? date('Y'));
if ($year < 2000 || $year > 2100) $year = (int)date('Y');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string)($_POST['op'] ?? '');

    if ($op === 'add') {
        $from = (string)($_POST['from'] ?? '');
        $to   = (string)($_POST['to'] ?? '') ?: $from;
        $name = trim((string)($_POST['name'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)
            || $to < $from || $name === '') {
            flash_set('error', 'Give the holiday a name and a valid date or range.');
        } elseif ((strtotime($to) - strtotime($from)) / 86400 > 62) {
            flash_set('error', 'Add at most two months at a time.');
        } else {
            $ins = db()->prepare(
                'INSERT INTO staff_holidays (holiday_date, name, created_by) VALUES (:d, :n, :by)
                 ON DUPLICATE KEY UPDATE name = VALUES(name)'
            );
            $dates = [];
            for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
                $ins->execute([':d' => $d, ':n' => mb_substr($name, 0, 120), ':by' => (int)$user['id']]);
                $dates[] = $d;
            }
            // Leave already taken for an absence on these days no longer applies.
            $cleared = staff_absence_clear_on($dates, 'Holiday added: ' . mb_substr($name, 0, 80));
            flash_set('ok', 'Added ' . $name . ' (' . count($dates) . ' day' . (count($dates) === 1 ? '' : 's') . ').'
                . ($cleared ? ' ' . $cleared . ' absence leave entr' . ($cleared === 1 ? 'y was' : 'ies were') . ' removed for those days.' : ''));
        }
        redirect('/staff/holidays.php?year=' . (int)substr($from ?: date('Y'), 0, 4));
    }

    if ($op === 'delete') {
        $d = (string)($_POST['date'] ?? '');
        db()->prepare('DELETE FROM staff_holidays WHERE holiday_date = :d')->execute([':d' => $d]);
        flash_set('ok', 'Holiday removed. If anyone was marked absent that day, it now counts as leave.');
        redirect('/staff/holidays.php?year=' . (int)substr($d, 0, 4));
    }

    if ($op === 'settings') {
        $off = array_values(array_unique(array_filter(
            array_map('intval', (array)($_POST['off'] ?? [])),
            static fn($v) => $v >= 0 && $v <= 6
        )));
        sort($off);
        staff_leave_setting_put('staff_weekly_off', implode(',', $off));
        staff_leave_setting_put('staff_absence_count_unmarked', !empty($_POST['unmarked']) ? '1' : '0');
        $start = (string)($_POST['start'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
            staff_leave_setting_put('staff_absence_leave_start', $start);
        }
        flash_set('ok', 'Calendar settings saved.');
        redirect('/staff/holidays.php?year=' . $year);
    }
    redirect('/staff/holidays.php');
}

// Bring absence leave up to date so the counts below are current.
staff_leave_sync_credits();

$holidays = staff_holidays_between("$year-01-01", "$year-12-31");
$off      = staff_weekly_off();
$unmarked = app_setting('staff_absence_count_unmarked', '0') === '1';
$start    = staff_absence_leave_start();
$names    = staff_weekday_names();

$autoCount = 0;
try {
    $autoCount = (int)db()->query(
        "SELECT COUNT(*) FROM staff_leave_requests WHERE leave_type = 'absent' AND status = 'approved'
            AND start_date >= '" . date('Y-m-01') . "'"
    )->fetchColumn();
} catch (Throwable $e) { /* not migrated */ }

$pageTitle = 'Staff holidays';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
    <div>
        <h1>Staff holidays</h1>
        <p class="muted">
            <a href="/staff/index.php">← Staff</a> ·
            <a href="/staff/leave_balances.php">Leave balances</a> ·
            <a href="/staff/leave.php">Leave requests</a>
        </p>
    </div>
</div>

<div class="card">
    <p style="margin-top:0;">
        Every day that is not a weekly off day or a holiday below is a working day.
        If someone is absent on a working day and has not applied for leave, it is recorded as
        <strong>Absent, no leave applied</strong>. That day comes off their leave balance, and once the
        balance runs out it is loss of pay on the payslip. You can change the type of these entries,
        or mark the person present, from <a href="/staff/leave.php">Leave requests</a>.
    </p>
    <p class="muted small" style="margin-bottom:0;">
        This month: <?= staff_working_days_in_month((int)date('Y'), (int)date('n')) ?> working days,
        <?= $autoCount ?> absence<?= $autoCount === 1 ? '' : 's' ?> taken as leave so far.
    </p>
</div>

<div class="card">
    <h3 style="margin-top:0;">Settings</h3>
    <form method="post">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="op" value="settings">
        <div class="field">
            <label>Weekly off days</label>
            <div class="row" style="gap:.8rem; flex-wrap:wrap;">
                <?php foreach ($names as $n => $label): ?>
                    <label style="font-weight:normal;"><input type="checkbox" name="off[]" value="<?= $n ?>" <?= in_array($n, $off, true) ? 'checked' : '' ?>> <?= e($label) ?></label>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="field">
            <label style="font-weight:normal;">
                <input type="checkbox" name="unmarked" value="1" <?= $unmarked ? 'checked' : '' ?>>
                Also treat a working day with no check-in or attendance at all as absent
            </label>
        </div>
        <div class="field">
            <label>Take absences as leave from</label>
            <input type="date" name="start" value="<?= e($start) ?>">
            <span class="muted small">Earlier absences stay as they were on issued payslips.</span>
        </div>
        <button class="btn btn-primary" type="submit">Save settings</button>
    </form>
</div>

<div class="card">
    <h3 style="margin-top:0;">Add a holiday</h3>
    <form method="post" class="row" style="gap:.5rem; align-items:flex-end; flex-wrap:wrap;">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="op" value="add">
        <div class="field" style="margin:0;"><label>From</label><input type="date" name="from" required></div>
        <div class="field" style="margin:0;"><label>To <span class="muted small">(optional)</span></label><input type="date" name="to"></div>
        <div class="field" style="margin:0; flex:1 1 200px;"><label>Name</label><input name="name" maxlength="120" placeholder="e.g. Diwali" required></div>
        <button class="btn btn-primary" type="submit">Add</button>
    </form>
</div>

<div class="card">
    <div class="row" style="justify-content:space-between; align-items:center;">
        <h3 style="margin:0;">Holidays in <?= $year ?></h3>
        <span>
            <a class="btn btn-ghost" href="?year=<?= $year - 1 ?>">← <?= $year - 1 ?></a>
            <a class="btn btn-ghost" href="?year=<?= $year + 1 ?>"><?= $year + 1 ?> →</a>
        </span>
    </div>
    <?php if (!$holidays): ?>
        <p class="muted">No holidays added for <?= $year ?> yet.</p>
    <?php else: ?>
        <table class="admin-table">
            <thead><tr><th>Date</th><th>Day</th><th>Holiday</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($holidays as $d => $n): ?>
                <tr>
                    <td><?= e(date('j M Y', strtotime($d))) ?></td>
                    <td class="muted"><?= e(date('l', strtotime($d))) ?></td>
                    <td><?= e($n) ?></td>
                    <td>
                        <form method="post" style="margin:0;" onsubmit="return confirm('Remove this holiday?')">
                            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="op" value="delete">
                            <input type="hidden" name="date" value="<?= e($d) ?>">
                            <button class="btn btn-ghost" type="submit">Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
