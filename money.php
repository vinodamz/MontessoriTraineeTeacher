<?php
/**
 * money.php — the "Money in one place" overview (Phase 4 of the UX roadmap).
 *
 * Recorded fee payments, open balances and recorded expenses, with an
 * admin-only comparison by calendar month. Expense totals are not cash paid.
 *
 * Read-only rollup with deep links into the existing pages; the source
 * of truth stays where it was (per-child Fees tab, Expenses module).
 *
 * Access: admins, or anyone holding the fees, students OR expenses module.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
$canFees     = $user['role'] === 'admin' || user_has_module($user, 'fees') || user_has_module($user, 'students');
$canExpenses = $user['role'] === 'admin' || user_has_module($user, 'expenses');
if (!$canFees && !$canExpenses) {
    http_response_code(403);
    echo 'Forbidden — the Money overview needs the fees, students, or expenses module.';
    exit;
}

$isMoneyAdmin = $user['role'] === 'admin';
// Each destination retains its own existing module gate.
$canChildFees = $isMoneyAdmin || user_has_module($user, 'students');
$canFeeTools = $isMoneyAdmin || user_has_module($user, 'fees');
$inr = fn(float $v) => '₹' . number_format($v, abs($v - round($v)) > 0.00001 ? 2 : 0);
$monthStart = (new DateTime('first day of this month'))->format('Y-m-d');
$monthLabel = (new DateTime('today'))->format('F Y');
$fromLabel = (new DateTime($monthStart))->format('j M Y');

// ---- In: collections this month ------------------------------------------
$collected = 0.0; $nPayments = 0; $collectionsAvailable = false;
if ($canFees) {
    try {
        $r = db()->prepare("SELECT COALESCE(SUM(amount),0) AS s, COUNT(*) AS n FROM fee_payments WHERE paid_on >= :ms");
        $r->execute([':ms' => $monthStart]);
        $row = $r->fetch();
        if (!$row) throw new RuntimeException('Payment summary unavailable.');
        $collected = (float)$row['s'];
        $nPayments = (int)$row['n'];
        $collectionsAvailable = true;
    } catch (Throwable $e) {}
}

// ---- Owed: open dues per child --------------------------------------------
$dues = []; $duesTotal = 0.0; $duesAvailable = false;
if ($canFees) {
    try {
        $dues = db()->query("
            SELECT s.id AS student_id, s.first_name, s.last_name, s.grade,
                   SUM(fi.amount) AS billed,
                   COALESCE(SUM(fp.paid), 0) AS paid
            FROM fee_invoices fi
            JOIN students s ON s.id = fi.student_id
            LEFT JOIN (
                SELECT invoice_id, SUM(amount) AS paid FROM fee_payments GROUP BY invoice_id
            ) fp ON fp.invoice_id = fi.id
            WHERE fi.status IN ('open', 'partial')
            GROUP BY s.id
            HAVING billed - paid > 0.009
            ORDER BY SUM(fi.amount) - COALESCE(SUM(fp.paid), 0) DESC
        ")->fetchAll();
        foreach ($dues as $d) $duesTotal += (float)$d['billed'] - (float)$d['paid'];
        $duesAvailable = true;
    } catch (Throwable $e) {}
}

// ---- Out: expenses ----------------------------------------------------------
$expMonth = 0.0; $expPending = 0; $expPendingSum = 0.0; $expensesAvailable = false;
if ($canExpenses) {
    try {
        $r = db()->prepare("
            SELECT
              COALESCE(SUM(CASE WHEN expense_date >= :ms THEN amount ELSE 0 END), 0)            AS month_total,
              SUM(CASE WHEN status = 'submitted' THEN 1 ELSE 0 END)                              AS n_pending,
              COALESCE(SUM(CASE WHEN status = 'submitted' THEN amount ELSE 0 END), 0)            AS pending_total
            FROM expenses
        ");
        $r->execute([':ms' => $monthStart]);
        $row = $r->fetch();
        if (!$row) throw new RuntimeException('Expense summary unavailable.');
        $expMonth      = (float)$row['month_total'];
        $expPending    = (int)$row['n_pending'];
        $expPendingSum = (float)$row['pending_total'];
        $expensesAvailable = true;
    } catch (Throwable $e) {}
}

// New historical detail is admin-only. Unlike the existing top-line queries,
// these are bounded to six calendar months, including the current month.
$history = []; $historyFeesAvailable = false; $historyExpensesAvailable = false;
$historyMax = 0.0; $historyHasNegative = false;
if ($isMoneyAdmin) {
    $historyStart = (new DateTimeImmutable($monthStart))->modify('-5 months');
    $historyEnd = (new DateTimeImmutable($monthStart))->modify('+1 month');
    for ($i = 0; $i < 6; $i++) {
        $date = $historyStart->modify('+' . $i . ' months');
        $history[$date->format('Y-m')] = ['label' => $date->format('M'), 'full_label' => $date->format('F Y'), 'fees' => null, 'expenses' => null];
    }
    try {
        $stmt = db()->prepare("SELECT DATE_FORMAT(paid_on, '%Y-%m') AS month, SUM(amount) AS total
            FROM fee_payments WHERE paid_on >= :start AND paid_on < :end
            GROUP BY DATE_FORMAT(paid_on, '%Y-%m')");
        $stmt->execute([':start' => $historyStart->format('Y-m-d'), ':end' => $historyEnd->format('Y-m-d')]);
        $rows = $stmt->fetchAll();
        foreach ($history as &$period) $period['fees'] = 0.0;
        unset($period);
        foreach ($rows as $row) {
            if (isset($history[$row['month']])) $history[$row['month']]['fees'] = (float)$row['total'];
        }
        $historyFeesAvailable = true;
    } catch (Throwable $e) {}
    try {
        $stmt = db()->prepare("SELECT DATE_FORMAT(expense_date, '%Y-%m') AS month, SUM(amount) AS total
            FROM expenses WHERE expense_date >= :start AND expense_date < :end
            GROUP BY DATE_FORMAT(expense_date, '%Y-%m')");
        $stmt->execute([':start' => $historyStart->format('Y-m-d'), ':end' => $historyEnd->format('Y-m-d')]);
        $rows = $stmt->fetchAll();
        foreach ($history as &$period) $period['expenses'] = 0.0;
        unset($period);
        foreach ($rows as $row) {
            if (isset($history[$row['month']])) $history[$row['month']]['expenses'] = (float)$row['total'];
        }
        $historyExpensesAvailable = true;
    } catch (Throwable $e) {}
    foreach ($history as $period) {
        foreach (['fees', 'expenses'] as $series) {
            if ($period[$series] === null) continue;
            $historyMax = max($historyMax, abs($period[$series]));
            $historyHasNegative = $historyHasNegative || $period[$series] < 0;
        }
    }
}

$pageTitle = 'Money';
$bodyClass = 'page-money-overview';
require __DIR__ . '/includes/header.php';
?>

<div class="money-overview">
    <div class="money-heading">
        <div><h1>Money</h1><p><?= e($monthLabel) ?> · payments, open balances and expenses</p></div>
        <div class="money-actions">
            <details class="money-tools">
                <summary class="btn">More tools <span aria-hidden="true">⌄</span></summary>
                <nav aria-label="Money tools">
                    <?php if ($canChildFees): ?><a href="/students/fees_report.php">Fees report</a><?php endif; ?>
                    <?php if ($canFeeTools): ?><a href="/fees/index.php">Fee tools</a><?php endif; ?>
                    <?php if ($canFees): ?><a href="/fees_calculator.php">Fee calculator</a><?php endif; ?>
                    <?php if ($canExpenses): ?>
                        <a href="/expenses/index.php"><?= $isMoneyAdmin ? 'All expenses' : 'My expenses' ?></a>
                        <a href="/expenses/edit.php">Add expense</a>
                    <?php endif; ?>
                </nav>
            </details>
            <?php if ($canChildFees): ?>
                <a class="btn btn-primary" href="/students/fees_report.php">Manage child fees</a>
            <?php elseif ($canFeeTools): ?>
                <a class="btn btn-primary" href="/fees/index.php">Open fee tools</a>
            <?php elseif ($canExpenses): ?>
                <a class="btn btn-primary" href="/expenses/edit.php">+ Add expense</a>
            <?php endif; ?>
        </div>
    </div>

    <section class="money-kpis" aria-label="Money summary" aria-describedby="money-summary-scope">
        <?php if ($canFees): ?>
            <div class="money-kpi money-kpi-payments" data-money-kpi="payments">
                <h2>Fee payments recorded</h2>
                <strong><?= $collectionsAvailable ? e($inr($collected)) : 'Unavailable' ?></strong>
                <p><?= $collectionsAvailable ? $nPayments . ' payment' . ($nPayments === 1 ? '' : 's') . ' · ' : '' ?>from <?= e($fromLabel) ?> onward</p>
            </div>
            <div class="money-kpi money-kpi-dues" data-money-kpi="dues">
                <h2>Outstanding dues</h2>
                <strong><?= $duesAvailable ? e($inr($duesTotal)) : 'Unavailable' ?></strong>
                <p><?= $duesAvailable ? count($dues) . ' ' . (count($dues) === 1 ? 'child' : 'children') . ' with open balances' : 'Dues summary could not be loaded' ?></p>
            </div>
        <?php endif; ?>
        <?php if ($canExpenses): ?>
            <div class="money-kpi" data-money-kpi="expenses">
                <h2>Recorded expenses</h2>
                <strong><?= $expensesAvailable ? e($inr($expMonth)) : 'Unavailable' ?></strong>
                <p>All statuses · from <?= e($fromLabel) ?> onward</p>
            </div>
            <div class="money-kpi" data-money-kpi="review">
                <h2>Awaiting review</h2>
                <strong><?= $expensesAvailable ? e($inr($expPendingSum)) : 'Unavailable' ?></strong>
                <p><?= $expensesAvailable ? $expPending . ' submitted expense' . ($expPending === 1 ? '' : 's') . ' · all dates' : 'Expense summary could not be loaded' ?></p>
                <?php if ($isMoneyAdmin && $expensesAvailable && $expPending > 0): ?><a class="money-text-link" href="/expenses/index.php?status=submitted">Review expenses <span aria-hidden="true">→</span></a><?php endif; ?>
            </div>
        <?php endif; ?>
    </section>
    <p id="money-summary-scope" class="money-scope">The payment and expense totals above include future-dated records from <?= e($fromLabel) ?> onward. <?= $canExpenses ? 'Expenses include every status across the school; they are not a total of payments made.' : '' ?></p>

    <div class="money-layout<?= !$isMoneyAdmin ? ' money-layout-single' : '' ?>">
        <?php if ($canFees): ?>
            <section class="money-panel money-dues" aria-labelledby="money-dues-title">
                <div class="money-section-heading">
                    <div><h2 id="money-dues-title">Who owes what</h2><p>Open and partial invoices · all dates</p></div>
                    <?php if ($canChildFees): ?><a class="money-text-link" href="/students/fees_report.php">Fees report <span aria-hidden="true">→</span></a><?php endif; ?>
                </div>
                <?php if (!$duesAvailable): ?>
                    <p class="money-empty">The dues summary is unavailable. Try again shortly.</p>
                <?php elseif (!$dues): ?>
                    <div class="money-empty"><strong>No open balances</strong><p>No outstanding balances on open or partial invoices.</p></div>
                <?php else: ?>
                    <table class="money-dues-table">
                        <caption class="sr-only">Outstanding amounts by child, highest balance first. Billed and paid totals cover open and partial invoices only.</caption>
                        <thead><tr><th scope="col">Child</th><th scope="col">Billed / paid</th><th scope="col">Due</th><?php if ($canChildFees): ?><th scope="col"><span class="sr-only">Actions</span></th><?php endif; ?></tr></thead>
                        <tbody>
                            <?php foreach ($dues as $d):
                                $full = trim($d['first_name'] . ' ' . $d['last_name']);
                                $due = (float)$d['billed'] - (float)$d['paid'];
                            ?>
                                <tr data-student-id="<?= (int)$d['student_id'] ?>">
                                    <th scope="row" class="money-child">
                                        <?php if ($canChildFees): ?><a href="/students/view.php?id=<?= (int)$d['student_id'] ?>"><?= e($full) ?></a><?php else: ?><strong><?= e($full) ?></strong><?php endif; ?>
                                        <span class="<?= e(grade_badge_class($d['grade'])) ?>"><?= e($d['grade']) ?></span>
                                    </th>
                                    <td class="money-invoice-totals"><span>Billed <b><?= e($inr((float)$d['billed'])) ?></b></span><span>Paid <b><?= e($inr((float)$d['paid'])) ?></b></span></td>
                                    <td class="money-due-value"><span class="money-mobile-label">Due</span><strong><?= e($inr($due)) ?></strong></td>
                                    <?php if ($canChildFees): ?><td class="money-child-action"><a class="btn" href="/students/fees.php?student_id=<?= (int)$d['student_id'] ?>">Open fees<span class="sr-only"> for <?= e($full) ?></span> <span aria-hidden="true">→</span></a></td><?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($isMoneyAdmin): ?>
            <section class="money-panel money-history" aria-labelledby="money-history-title">
                <div class="money-section-heading"><div><h2 id="money-history-title">Last 6 calendar months</h2><p><?= e($historyStart->format('M Y')) ?> – <?= e((new DateTime($monthStart))->format('M Y')) ?></p></div></div>
                <?php if ($historyFeesAvailable || $historyExpensesAvailable): ?>
                    <div class="money-chart<?= $historyHasNegative ? ' money-chart-signed' : '' ?>" aria-hidden="true">
                        <?php foreach ($history as $period): ?>
                            <div class="money-chart-month"><div class="money-chart-bars">
                                <?php foreach (['fees', 'expenses'] as $series):
                                    $value = $period[$series];
                                    $height = $value !== null && $historyMax > 0 ? (abs($value) / $historyMax) * ($historyHasNegative ? 50 : 100) : 0;
                                ?>
                                    <div class="money-chart-track"><span class="money-chart-bar money-chart-<?= $series ?><?= $value !== null && $value < 0 ? ' money-chart-negative' : '' ?>" style="height:<?= number_format($height, 4, '.', '') ?>%"></span></div>
                                <?php endforeach; ?>
                            </div><span><?= e($period['label']) ?></span></div>
                        <?php endforeach; ?>
                    </div>
                    <div class="money-chart-legend"><span><i class="money-legend-fees" aria-hidden="true"></i>Fee payments<?= !$historyFeesAvailable ? ' · unavailable' : '' ?></span><span><i class="money-legend-expenses" aria-hidden="true"></i>Recorded expenses<?= !$historyExpensesAvailable ? ' · unavailable' : '' ?></span></div>
                    <?php if ($historyHasNegative): ?><p class="money-scope">Negative totals appear below the zero line.</p><?php endif; ?>
                <?php else: ?><p class="money-empty">The monthly comparison is unavailable. Try again shortly.</p><?php endif; ?>
                <details class="money-history-values" open>
                    <summary>Monthly amounts</summary>
                    <table class="money-history-table">
                        <caption class="sr-only">Exact recorded totals for each calendar month in Indian rupees</caption>
                        <thead><tr><th scope="col">Month</th><th scope="col">Fee payments</th><th scope="col">Expenses</th></tr></thead>
                        <tbody><?php foreach ($history as $key => $period): ?><tr data-month="<?= e($key) ?>"><th scope="row"><?= e($period['full_label']) ?></th><td><?= $period['fees'] !== null ? e($inr($period['fees'])) : 'Unavailable' ?></td><td><?= $period['expenses'] !== null ? e($inr($period['expenses'])) : 'Unavailable' ?></td></tr><?php endforeach; ?></tbody>
                    </table>
                </details>
                <p class="money-scope">Totals use each payment or expense date, within these six calendar months. Expenses include all statuses. The current month may include future-dated entries; later months are excluded.</p>
                <a class="money-text-link" href="/expenses/index.php">View expense records <span aria-hidden="true">→</span></a>
            </section>
        <?php elseif ($canExpenses && !$canFees): ?>
            <section class="money-panel money-expense-shortcut" aria-labelledby="money-expense-title"><h2 id="money-expense-title">Your expense records</h2><p>Open your submissions to view receipts, review status and reimbursements.</p><a class="btn" href="/expenses/index.php">View my expenses <span aria-hidden="true">→</span></a></section>
        <?php endif; ?>
    </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
