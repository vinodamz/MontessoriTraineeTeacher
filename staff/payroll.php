<?php
/**
 * staff/payroll.php — admin payroll overview for a month.
 *
 * One row per staff member showing gross / LOP / net (draft or issued) for
 * the selected month, with links to each payslip. Admin only.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/staff.php';

$user = require_module('staff');
if (!staff_is_admin($user)) { http_response_code(403); echo 'Admins only.'; exit; }

$year  = (int)($_GET['year']  ?? date('Y'));
$month = (int)($_GET['month'] ?? date('n'));
if ($month < 1 || $month > 12) $month = (int)date('n');

$roster = staff_roster(true);

$rows = [];
$totals = ['gross' => 0.0, 'lop' => 0.0, 'ded' => 0.0, 'net' => 0.0, 'issued' => 0];
foreach ($roster as $s) {
    $uid    = (int)$s['id'];
    $issued = staff_payslip($uid, $year, $month);
    if ($issued) {
        $gross = (float)$issued['gross_earnings'];
        $lop   = (float)$issued['lop_amount'];
        $ded   = (float)$issued['total_deductions'];
        $net   = (float)$issued['net_pay'];
        $totals['issued']++;
    } else {
        $d     = staff_payslip_draft($uid, $year, $month);
        $gross = $d['gross_earnings'];
        $lop   = $d['lop_amount'];
        $ded   = $d['total_deductions'];
        $net   = $d['net_pay'];
        if (!$d['has_pay']) { $gross = $lop = $ded = $net = 0.0; }
    }
    $rows[] = [
        'id' => $uid, 'name' => $s['name'],
        'gross' => $gross, 'lop' => $lop, 'ded' => $ded, 'net' => $net,
        'issued' => (bool)$issued, 'has_pay' => $issued || staff_current_pay($uid, date('Y-m-t', strtotime("$year-$month-01"))),
    ];
    $totals['gross'] += $gross; $totals['lop'] += $lop; $totals['ded'] += $ded; $totals['net'] += $net;
}

$periodLabel = date('F Y', strtotime(sprintf('%04d-%02d-01', $year, $month)));
$missingPayCount = count(array_filter($rows, static fn(array $row): bool => !$row['has_pay']));
$draftCount = count($rows) - (int)$totals['issued'] - $missingPayCount;
$pageTitle   = 'Payroll — ' . $periodLabel;
$wideLayout  = true;
$bodyClass = 'page-staff-payroll';
require __DIR__ . '/../includes/header.php';
?>

<div class="staff-payroll">
    <div class="staff-payroll-heading">
        <div>
            <h1>Payroll</h1>
            <p><?= e($periodLabel) ?> · <?= count($rows) ?> active staff <?= count($rows) === 1 ? 'member' : 'members' ?></p>
        </div>
        <a class="btn" href="/staff/index.php">← Staff</a>
    </div>

    <form method="get" class="staff-payroll-period" aria-label="Payroll period">
        <div class="field">
            <label for="month">Month</label>
            <select id="month" name="month">
                <?php for ($m = 1; $m <= 12; $m++): ?>
                    <option value="<?= $m ?>" <?= $m === $month ? 'selected' : '' ?>><?= e(date('F', mktime(0,0,0,$m,1))) ?></option>
                <?php endfor; ?>
            </select>
        </div>
        <div class="field">
            <label for="year">Year</label>
            <select id="year" name="year">
                <?php for ($y = (int)date('Y'); $y >= (int)date('Y') - 3; $y--): ?>
                    <option value="<?= $y ?>" <?= $y === $year ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
        </div>
        <button class="btn btn-primary" type="submit">View month</button>
        <p>Review each draft before issuing its payslip.</p>
    </form>

    <div class="staff-payroll-summary" aria-label="Payroll summary">
        <section class="staff-payroll-net">
            <h2>Net pay · <?= e($periodLabel) ?></h2>
            <strong><?= e(staff_money($totals['net'])) ?></strong>
            <p>Combined issued payslips and current drafts. Staff without a pay structure are excluded from this amount.</p>
        </section>
        <dl class="staff-payroll-counts">
            <div><dt>Issued</dt><dd><strong><?= (int)$totals['issued'] ?></strong><span>Saved payslips</span></dd></div>
            <div><dt>Draft</dt><dd><strong><?= $draftCount ?></strong><span>Not yet issued</span></dd></div>
            <div><dt>No pay structure</dt><dd><strong><?= $missingPayCount ?></strong><span>Pay needs setting</span></dd></div>
        </dl>
    </div>

    <section class="staff-payroll-register" aria-labelledby="staff-payroll-register-title">
        <div class="staff-payroll-register-heading">
            <h2 id="staff-payroll-register-title">Payslips</h2>
            <p>Loss of pay and fixed deductions are shown separately.</p>
        </div>
        <?php if (!$rows): ?>
        <div class="staff-payroll-empty"><h3>No active staff</h3><p>There are no active staff members in this payroll roster.</p><a class="btn" href="/staff/index.php">View staff</a></div>
        <?php else: ?>
        <div class="staff-payroll-table-wrap">
            <table class="staff-payroll-table">
                <caption class="sr-only">Payroll for <?= e($periodLabel) ?>, including issued payslips, drafts and missing pay structures</caption>
                <thead>
                    <tr><th scope="col">Staff</th><th scope="col">Gross</th><th scope="col">Loss of pay</th><th scope="col">Deductions</th><th scope="col">Net pay</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Actions</span></th></tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr data-staff-id="<?= $r['id'] ?>">
                            <th scope="row" class="staff-payroll-person"><a href="/staff/view.php?id=<?= $r['id'] ?>"><?= e($r['name']) ?></a></th>
                            <?php if (!$r['has_pay']): ?>
                                <td colspan="4" class="staff-payroll-missing"><span>No pay structure for this period.</span><a class="btn" href="/staff/pay.php?id=<?= $r['id'] ?>">Set pay</a></td>
                            <?php else: ?>
                                <td data-label="Gross"><?= e(staff_money($r['gross'])) ?></td>
                                <td data-label="Loss of pay"><?= e(staff_money($r['lop'])) ?></td>
                                <td data-label="Deductions"><?= e(staff_money($r['ded'])) ?></td>
                                <td data-label="Net pay" class="staff-payroll-row-net"><strong><?= e(staff_money($r['net'])) ?></strong></td>
                            <?php endif; ?>
                            <td class="staff-payroll-status">
                                <?php if ($r['issued']): ?>
                                    <span class="staff-payroll-badge is-issued">Issued</span>
                                <?php elseif ($r['has_pay']): ?>
                                    <span class="staff-payroll-badge is-draft">Draft</span>
                                <?php else: ?>
                                    <span class="staff-payroll-badge is-missing">No pay structure</span>
                                <?php endif; ?>
                            </td>
                            <td class="staff-payroll-action"><a class="btn" href="/staff/payslip.php?id=<?= $r['id'] ?>&amp;year=<?= $year ?>&amp;month=<?= $month ?>" aria-label="<?= e(($r['issued'] ? 'View payslip for ' : 'Review payslip for ') . $r['name']) ?>"><?= $r['issued'] ? 'View payslip' : ($r['has_pay'] ? 'Review &amp; issue' : 'Review payslip') ?></a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row">Total</th>
                        <td data-label="Gross"><?= e(staff_money($totals['gross'])) ?></td>
                        <td data-label="Loss of pay"><?= e(staff_money($totals['lop'])) ?></td>
                        <td data-label="Deductions"><?= e(staff_money($totals['ded'])) ?></td>
                        <td data-label="Net pay"><strong><?= e(staff_money($totals['net'])) ?></strong></td>
                        <td colspan="2" class="staff-payroll-total-note">Issued + draft</td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
