<?php
/**
 * expenses/index.php — list view + filters.
 *
 * Teachers see only their own expenses; admins see everyone's. Filters are
 * URL-driven so the page is shareable + bookmarkable.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$user = require_login();
if ($user['role'] !== 'admin' && !user_has_module($user, 'expenses')) {
    http_response_code(403);
    echo 'Forbidden — you do not have the expenses module.';
    exit;
}

$isAdmin = $user['role'] === 'admin';

// ---------- Filters ------------------------------------------------------
$fStatus = $_GET['status']      ?? '';
$fCat    = (int)($_GET['cat']    ?? 0);
$fMonth  = $_GET['month']       ?? '';   // YYYY-MM
$fUser   = $isAdmin ? (int)($_GET['user'] ?? 0) : (int)$user['id'];

if (!array_key_exists($fStatus, EXPENSE_STATUSES)) $fStatus = '';
if (!preg_match('/^\d{4}-\d{2}$/', (string)$fMonth)) $fMonth = '';

$where  = [];
$params = [];
if ($fStatus !== '') { $where[] = 'e.status = :st';   $params[':st'] = $fStatus; }
if ($fCat    >  0)   { $where[] = 'e.category_id = :c'; $params[':c'] = $fCat; }
if ($fMonth  !== '') {
    $where[] = 'e.expense_date >= :ms AND e.expense_date < :me';
    $start = $fMonth . '-01';
    $end   = (new DateTime($start))->modify('+1 month')->format('Y-m-d');
    $params[':ms'] = $start; $params[':me'] = $end;
}
if ($fUser   >  0)   { $where[] = 'e.user_id = :u';   $params[':u']  = $fUser; }
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// ---------- Aggregates ---------------------------------------------------
$sumStmt = db()->prepare("
    SELECT
      COUNT(*)                                       AS n,
      COALESCE(SUM(amount), 0)                       AS total,
      COALESCE(SUM(CASE WHEN status = 'submitted'  THEN amount ELSE 0 END), 0) AS pending,
      COALESCE(SUM(CASE WHEN status = 'approved'   THEN amount ELSE 0 END), 0) AS approved,
      COALESCE(SUM(CASE WHEN status = 'reimbursed' THEN amount ELSE 0 END), 0) AS reimbursed
    FROM expenses e
    $whereSql
");
$sumStmt->execute($params);
$sum = $sumStmt->fetch();

// ---------- Rows ---------------------------------------------------------
$rowsStmt = db()->prepare("
    SELECT e.*, u.name AS user_name, c.name AS category_name
    FROM expenses e
    LEFT JOIN users u              ON u.id = e.user_id
    LEFT JOIN expense_categories c ON c.id = e.category_id
    $whereSql
    ORDER BY e.expense_date DESC, e.id DESC
    LIMIT 200
");
$rowsStmt->execute($params);
$rows = $rowsStmt->fetchAll();

$cats = expense_categories_active();

$users = [];
if ($isAdmin) {
    $users = db()->query("
        SELECT DISTINCT u.id, u.name
        FROM users u
        JOIN expenses e ON e.user_id = u.id
        ORDER BY u.name
    ")->fetchAll();
}

$money     = fn(float $v) => '₹' . number_format($v, 2);
$expenseFilterCount = (int)($fStatus !== '') + (int)($fCat > 0) + (int)($fMonth !== '') + (int)($isAdmin && $fUser > 0);
$bodyClass = 'page-expenses-ledger';
$wideLayout = true;
$pageTitle = 'Expenses';
require __DIR__ . '/../includes/header.php';
?>

<div class="expenses-ledger">
    <div class="expenses-ledger-heading">
        <div>
            <h1>Expenses</h1>
            <p><?= $isAdmin ? 'Staff receipts and reimbursements' : 'Your receipts and reimbursements' ?><?= $fMonth !== '' ? ' · ' . e(date('F Y', strtotime($fMonth . '-01'))) : ' · All months' ?></p>
        </div>
        <div class="expenses-ledger-actions">
            <?php if ($isAdmin): ?><a class="btn" href="/expenses/admin.php">Categories</a><?php endif; ?>
            <a class="btn btn-primary" href="/expenses/edit.php">+ New expense</a>
        </div>
    </div>

    <details class="expenses-ledger-filters"<?= $expenseFilterCount ? ' open' : '' ?>>
        <summary><span>Filters</span><span><?= $expenseFilterCount ? $expenseFilterCount . ' set' : 'Status, category or month' ?></span></summary>
        <form method="get" class="expenses-ledger-filter-form">
            <div class="field">
                <label for="expense-status">Status</label>
                <select id="expense-status" name="status">
                    <option value="">Any status</option>
                    <?php foreach (EXPENSE_STATUSES as $k => $v): ?>
                        <option value="<?= e($k) ?>" <?= $fStatus === $k ? 'selected' : '' ?>><?= e($v) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="expense-category">Category</label>
                <select id="expense-category" name="cat">
                    <option value="0">Any category</option>
                    <?php foreach ($cats as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $fCat === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="expense-month">Month</label>
                <input id="expense-month" type="month" name="month" value="<?= e($fMonth) ?>">
            </div>
            <?php if ($isAdmin && $users): ?>
                <div class="field">
                    <label for="expense-user">Submitted by</label>
                    <select id="expense-user" name="user">
                        <option value="0">Anyone</option>
                        <?php foreach ($users as $u): ?>
                            <option value="<?= (int)$u['id'] ?>" <?= $fUser === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="expenses-ledger-filter-actions"><button class="btn" type="submit">Apply filters</button><a class="btn" href="/expenses/index.php">Reset</a></div>
        </form>
    </details>

    <div class="expenses-ledger-summary" aria-label="Totals for the current filters">
        <dl>
            <div><dt>Filtered total</dt><dd><strong><?= e($money((float)$sum['total'])) ?></strong><span><?= (int)$sum['n'] ?> matching expense<?= (int)$sum['n'] === 1 ? '' : 's' ?></span></dd></div>
            <div><dt>Pending review</dt><dd><strong><?= e($money((float)$sum['pending'])) ?></strong><span>Submitted expenses</span></dd></div>
            <div><dt>Approved</dt><dd><strong><?= e($money((float)$sum['approved'])) ?></strong><span>Awaiting reimbursement</span></dd></div>
            <div><dt>Reimbursed</dt><dd><strong><?= e($money((float)$sum['reimbursed'])) ?></strong><span>Paid out</span></dd></div>
        </dl>
        <p>All totals follow the current filters<?= $isAdmin ? '' : ' and include only your expenses' ?>.</p>
    </div>

    <section class="expenses-ledger-register" aria-labelledby="expenses-ledger-title">
        <div class="expenses-ledger-register-heading">
            <h2 id="expenses-ledger-title">Expense ledger</h2>
            <span><?= count($rows) ?> shown · Newest first</span>
        </div>
        <?php if (!$rows): ?>
        <div class="expenses-ledger-empty">
            <h3>No expenses match</h3>
            <p>Try another month or clear your filters. Use New expense to add a receipt.</p>
            <a class="btn" href="/expenses/index.php">Reset filters</a>
        </div>
        <?php else: ?>
        <div class="expenses-ledger-table-wrap">
            <table class="expenses-ledger-table">
                <caption class="sr-only">Expenses matching your current filters, ordered by expense date, newest first</caption>
                <thead>
                    <tr>
                        <th scope="col">Merchant</th><th scope="col">Date</th><th scope="col">Category</th>
                        <?php if ($isAdmin): ?><th scope="col">Submitted by</th><?php endif; ?>
                        <th scope="col">Payment</th><th scope="col">Amount</th><th scope="col">Status</th><th scope="col">Receipt</th><th scope="col"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr data-expense-id="<?= (int)$r['id'] ?>">
                            <th scope="row" class="expenses-ledger-merchant"><?= e($r['merchant'] ?: 'Merchant not recorded') ?></th>
                            <td data-label="Date" class="expenses-ledger-date"><time datetime="<?= e($r['expense_date']) ?>"><?= e(date('j M Y', strtotime($r['expense_date']))) ?></time></td>
                            <td data-label="Category"><?= e($r['category_name'] ?: 'Not recorded') ?></td>
                            <?php if ($isAdmin): ?><td data-label="Submitted by"><?= e($r['user_name']) ?></td><?php endif; ?>
                            <td data-label="Payment"><?= e(expense_payment_label($r['payment_method'])) ?></td>
                            <td data-label="Amount" class="expenses-ledger-amount"><?= e($money((float)$r['amount'])) ?></td>
                            <td data-label="Status"><span class="<?= e(expense_status_class($r['status'])) ?>"><?= e(expense_status_label($r['status'])) ?></span></td>
                            <td data-label="Receipt" class="expenses-ledger-receipt">
                                <?php if (!empty($r['receipt_filename'])): ?>
                                    <a href="/expenses/receipt.php?id=<?= (int)$r['id'] ?>" target="_blank" rel="noopener" aria-label="View receipt for <?= e($r['merchant'] ?: 'expense ' . (int)$r['id']) ?> (opens in a new tab)">View receipt</a>
                                <?php else: ?>
                                    <span class="expenses-ledger-muted">Not attached</span>
                                <?php endif; ?>
                            </td>
                            <td class="expenses-ledger-open"><a class="btn" href="/expenses/edit.php?id=<?= (int)$r['id'] ?>" aria-label="Open <?= e($r['merchant'] ?: 'expense ' . (int)$r['id']) ?>">Open</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="expenses-ledger-foot">
            <?php if ((int)$sum['n'] > count($rows)): ?>
                Showing the newest <?= count($rows) ?> of <?= (int)$sum['n'] ?> matching expenses. Narrow the filters to find older records; totals include every match.
            <?php else: ?>
                Showing all <?= count($rows) ?> matching expense<?= count($rows) === 1 ? '' : 's' ?>.
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
