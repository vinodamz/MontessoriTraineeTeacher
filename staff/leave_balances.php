<?php
/**
 * staff/leave_balances.php — every staff member's leave on one page (admins).
 *
 * Leave is earned one day per month from the month a person joined,
 * including that month. This page is where an admin:
 *
 *   POST op=joined   { user_id, joined_on }  Set (or clear) a joining date.
 *   POST op=grant    { user_id, days, note } Give extra leave (default +1 day).
 *   POST op=recalc                           Rebuild every active balance from
 *                                            the joining dates. The table shows
 *                                            the before / after first.
 *   POST op=undo     { id }                  Undo the last rebuild.
 *
 * Per-person history, "Set balance" and approving requests stay on
 * staff/leave.php?user_id=N.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/staff.php';

$user = require_login();
if (!staff_is_admin($user)) {
    redirect('/staff/leave.php');
}

$fmt = static fn($v): string => rtrim(rtrim(number_format((float)$v, 1), '0'), '.');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op  = (string)($_POST['op'] ?? '');
    $uid = (int)($_POST['user_id'] ?? 0);

    if ($op === 'joined' && $uid > 0 && staff_member($uid)) {
        $date = (string)($_POST['joined_on'] ?? '');
        if ($date !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > date('Y-m-d'))) {
            flash_set('error', 'Pick a joining date that is not in the future.');
        } else {
            staff_leave_joined_on_save($uid, $date);
            flash_set('ok', $date === ''
                ? 'Joining date cleared. The login date is used until one is set.'
                : 'Joining date saved as ' . date('j M Y', strtotime($date)) . '.');
        }
        redirect('/staff/leave_balances.php#u' . $uid);
    }

    if ($op === 'grant' && $uid > 0 && staff_member($uid)) {
        $days = (float)($_POST['days'] ?? 1);
        $note = trim((string)($_POST['note'] ?? '')) ?: 'Extra leave granted';
        if (abs($days) < 0.001 || abs($days) > 31) {
            flash_set('error', 'Enter between 0.5 and 31 days.');
        } else {
            staff_leave_ledger_add($uid, date('Y-m-d'), 'adjust', $days, $note, (int)$user['id']);
            $who = (string)(staff_member($uid)['name'] ?? '');
            flash_set('ok', ($days > 0 ? 'Added ' : 'Removed ') . $fmt(abs($days))
                . ' day' . (abs($days) == 1.0 ? '' : 's') . ($days > 0 ? ' for ' : ' from ') . $who . '.');
        }
        redirect('/staff/leave_balances.php#u' . $uid);
    }

    if ($op === 'recalc') {
        $r = staff_leave_recalc_apply((int)$user['id']);
        flash_set('ok', 'Balances recalculated from joining dates for ' . $r['people']
            . ' staff. You can undo this from this page.');
        redirect('/staff/leave_balances.php');
    }

    if ($op === 'undo') {
        $ok = staff_leave_recalc_undo((int)($_POST['id'] ?? 0));
        flash_set($ok ? 'ok' : 'error', $ok
            ? 'Recalculation undone. Balances are back to what they were before it.'
            : 'That recalculation was already undone.');
        redirect('/staff/leave_balances.php');
    }
    redirect('/staff/leave_balances.php');
}

$rows     = staff_leave_overview();
$lastRun  = staff_leave_recalc_last();
$changed  = array_values(array_filter($rows, static fn($r) => abs((float)$r['change']) > 0.001));
$noJoined = array_values(array_filter($rows, static fn($r) => !$r['joined_set']));
$rate     = staff_leave_accrual_rate();

$pageTitle  = 'Leave balances';
$wideLayout = true;
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
    <div>
        <h1>Leave balances</h1>
        <p class="muted">
            <a href="/staff/index.php">← Staff</a> ·
            <a href="/staff/leave.php">Leave requests</a> ·
            <a href="/staff/holidays.php">Holidays</a>
        </p>
    </div>
</div>

<div class="card">
    <p style="margin-top:0;">
        Everyone earns <strong><?= e($fmt($rate)) ?> leave day a month</strong>, counted from the month they
        joined. Join in January and you have 1 day in January, 2 in February, and so on. Unused days carry forward.
        Paid leave taken comes off the balance. Leave beyond the balance is loss of pay on the payslip.
    </p>
    <?php if ($noJoined): ?>
        <p class="muted small" style="margin-bottom:0;">
            <?= count($noJoined) ?> staff member<?= count($noJoined) === 1 ? ' has' : 's have' ?> no joining date yet,
            so the date their login was created is used (marked <em>login date</em>). Set the real date before you recalculate.
        </p>
    <?php endif; ?>
</div>

<div class="card">
    <h3 style="margin-top:0;">Staff</h3>
    <div class="table-scroll">
    <table class="admin-table lb-table">
        <thead>
            <tr>
                <th>Name</th>
                <th>Joined on</th>
                <th title="Months from the joining month through this month">Months</th>
                <th>Taken</th>
                <th>Balance now</th>
                <th>From joining date</th>
                <th>Give leave</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r): $diff = (float)$r['change']; ?>
            <tr id="u<?= (int)$r['id'] ?>">
                <td data-label="Name">
                    <a href="/staff/leave.php?user_id=<?= (int)$r['id'] ?>#balance"><?= e($r['name']) ?></a>
                    <div class="muted small"><?= e(ucwords(str_replace('_', '-', $r['role']))) ?></div>
                </td>
                <td data-label="Joined on">
                    <form method="post" class="lb-inline">
                        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="op" value="joined">
                        <input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>">
                        <input type="date" name="joined_on" value="<?= e($r['joined']) ?>" max="<?= e(date('Y-m-d')) ?>"
                               aria-label="Joining date for <?= e($r['name']) ?>">
                        <button class="btn btn-ghost" type="submit">Save</button>
                    </form>
                    <?php if (!$r['joined_set']): ?><div class="muted small">login date</div><?php endif; ?>
                </td>
                <td data-label="Months"><?= (int)$r['months'] ?></td>
                <td data-label="Taken"><?= e($fmt($r['taken'])) ?><?php if (abs((float)$r['adjust']) > 0.001): ?>
                    <div class="muted small"><?= $r['adjust'] > 0 ? '+' : '−' ?><?= e($fmt(abs((float)$r['adjust']))) ?> given</div><?php endif; ?></td>
                <td data-label="Balance now"><strong><?= e($fmt($r['balance'])) ?></strong>
                    <?php if ($r['from_open']): ?><div class="muted small"><?= $r['opening_seed'] ? 'carried-in start' : 'set by admin' ?></div><?php endif; ?></td>
                <td data-label="From joining date">
                    <?= e($fmt($r['new_balance'])) ?>
                    <?php if (abs($diff) > 0.001): ?>
                        <span class="pill <?= $diff > 0 ? 'pill-ok' : 'pill-warn' ?>"><?= $diff > 0 ? '+' : '−' ?><?= e($fmt(abs($diff))) ?></span>
                    <?php else: ?>
                        <span class="muted small">same</span>
                    <?php endif; ?>
                </td>
                <td data-label="Give leave">
                    <form method="post" class="lb-inline">
                        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="op" value="grant">
                        <input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>">
                        <input type="number" name="days" value="1" step="0.5" min="-31" max="31" style="width:4.5rem;"
                               aria-label="Days to give <?= e($r['name']) ?>">
                        <button class="btn btn-ghost" type="submit">Give</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p class="muted small" style="margin-bottom:0;">
        <strong>From joining date</strong> is what the balance becomes if you recalculate below:
        months × <?= e($fmt($rate)) ?> + leave given − paid leave taken since joining.
        <strong>Give</strong> adds days today without changing anything else (use a minus number to take days away).
    </p>
</div>

<div class="card" id="recalc">
    <h3 style="margin-top:0;">Recalculate everyone from their joining date</h3>
    <?php if ($changed): ?>
        <p>
            This changes <?= count($changed) ?> of <?= count($rows) ?> balances to the <strong>From joining date</strong>
            figure above. Starting balances carried in earlier, and any balance an admin set by hand, are replaced.
            Leave already given and leave already taken still count. Loss of pay on past payslips is not changed.
        </p>
        <form method="post" onsubmit="return confirm('Recalculate <?= count($changed) ?> leave balances from joining dates?');">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="op" value="recalc">
            <button class="btn btn-primary" type="submit">Apply to <?= count($changed) ?> staff</button>
        </form>
    <?php else: ?>
        <p class="muted" style="margin-bottom:0;">Every balance already matches the joining dates. Nothing to change.</p>
    <?php endif; ?>
    <?php if ($lastRun): ?>
        <form method="post" style="margin-top:1rem;" onsubmit="return confirm('Undo the recalculation and put the old balances back?');">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="op" value="undo">
            <input type="hidden" name="id" value="<?= (int)$lastRun['id'] ?>">
            <span class="muted small">Last recalculated <?= e(date('j M Y, g:i a', strtotime((string)$lastRun['run_at']))) ?>
                <?php if (!empty($lastRun['by_name'])): ?>by <?= e((string)$lastRun['by_name']) ?><?php endif; ?>.</span>
            <button class="btn btn-ghost" type="submit">Undo</button>
        </form>
    <?php endif; ?>
</div>

<style>
.lb-inline { display: flex; gap: .3rem; align-items: center; flex-wrap: nowrap; margin: 0; }
.lb-inline input[type=date] { min-width: 9.5rem; }
.lb-table td { vertical-align: top; }
@media (max-width: 700px) {
    .lb-table thead { display: none; }
    .lb-table, .lb-table tbody, .lb-table tr, .lb-table td { display: block; width: 100%; }
    .lb-table tr { border-bottom: 1px solid var(--line, #eee); padding: .6rem 0; }
    .lb-table td { display: flex; justify-content: space-between; align-items: center; gap: .6rem;
                   border: 0; padding: .25rem 0; text-align: right; }
    .lb-table td::before { content: attr(data-label); font-weight: 600; text-align: left; flex: 0 0 auto; }
    .lb-table td[data-label="Name"] { display: block; text-align: left; font-size: 1.05rem; }
    .lb-table td[data-label="Name"]::before { content: none; }
    .lb-table td { flex-wrap: wrap; }
    .lb-table td > div.muted { flex: 0 0 100%; text-align: right; }
    .lb-table td[data-label="Name"] > div.muted { text-align: left; }
}
</style>

<?php require __DIR__ . '/../includes/footer.php'; ?>
