<?php
/**
 * staff/leave.php — apply for leave, and approve it.
 *
 * Open to everyone signed in: applying for your own leave is not a management
 * function. Admins additionally see the whole queue and the balance controls.
 *
 *   GET  /staff/leave.php                 Admin: every request + filters.
 *                                         Everyone else: own requests + apply form.
 *   GET  /staff/leave.php?user_id=N       Admin: focus one staff member.
 *   POST op=apply     Anyone, for themselves (admins may apply on behalf via user_id).
 *   POST op=decide    { id, decision, note }  Admin: approve / reject.
 *   POST op=cancel    { id }                  Owner: cancel own pending request.
 *   POST op=opening   { user_id, days, as_of } Admin: set the balance as at a date.
 *   POST op=adjust    { user_id, days, note }  Admin: correct without resetting.
 *
 * Applying notifies the admins; deciding notifies the applicant. The decision
 * goes out as a 'system' notification so it cannot be muted — it changes
 * whether somebody is expected at work, and whether they are paid.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/staff.php';
require_once __DIR__ . '/../includes/notify.php';

// Every employee applies for their own leave, so this page is open to anyone
// signed in — not gated on the 'staff' module, which most teachers do not
// have. Nothing management-facing is exposed by that: the roster picker, the
// approve/reject buttons and the balance controls are all behind $isAdmin,
// and a non-admin's view is forced to their own user id below.
$user    = require_login();
$isAdmin = staff_is_admin($user);

// Preview does not submit or approve leave. It uses the existing duration,
// balance (including lazy credit maintenance), and payroll allocation helpers.
// Non-admin callers always preview their own balance.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['preview'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $previewUser = $isAdmin ? (int)($_GET['user_id'] ?? $user['id']) : (int)$user['id'];
    $previewStart = is_string($_GET['start_date'] ?? null) ? $_GET['start_date'] : '';
    $previewEnd = is_string($_GET['end_date'] ?? null) ? $_GET['end_date'] : '';
    $previewType = is_string($_GET['leave_type'] ?? 'casual') ? ($_GET['leave_type'] ?? 'casual') : '';
    $previewHalf = is_string($_GET['half_day'] ?? '') ? ($_GET['half_day'] ?? '') : 'invalid';
    $validDate = static function (string $value): bool {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) return false;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    };
    if (!$validDate($previewStart) || !$validDate($previewEnd) || $previewEnd < $previewStart
        || !array_key_exists($previewType, staff_leave_types())
        || !in_array($previewHalf, ['', 'first', 'second'], true)
        || ($isAdmin && !staff_member($previewUser))) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Choose a valid staff member and date range.']);
        exit;
    }
    try {
        $previewBalance = staff_leave_balance_at($previewUser);
        $previewDays = staff_leave_days($previewStart, $previewEnd, $previewStart === $previewEnd ? $previewHalf : '');
        $previewAllocation = staff_leave_allocate((float)$previewBalance['balance'], [[
            'days' => $previewDays, 'type' => $previewType,
            'draws' => in_array($previewType, staff_leave_paid_types(), true),
        ]]);
        echo json_encode(['ok' => true, 'days' => $previewDays,
            'paid' => $previewAllocation['paid_days'], 'unpaid' => $previewAllocation['lop_days'],
            'balance' => (float)$previewBalance['balance']]);
    } catch (Throwable $e) {
        http_response_code(503);
        echo json_encode(['ok' => false, 'error' => 'Leave estimate is unavailable. Your request can still be submitted.']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = $_POST['op'] ?? '';

    if ($op === 'apply') {
        $forUser = $isAdmin ? (int)($_POST['user_id'] ?? $user['id']) : (int)$user['id'];
        $type    = $_POST['leave_type'] ?? 'casual';
        if (!array_key_exists($type, staff_leave_types())) $type = 'casual';
        $start = $_POST['start_date'] ?? '';
        $end   = $_POST['end_date']   ?? $start;
        $reason = trim($_POST['reason'] ?? '') ?: null;

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) || $end < $start) {
            flash_set('error', 'Pick a valid date range.');
            redirect('/staff/leave.php');
        }
        // A half day only makes sense on a single date; the helper enforces it.
        $half = (string)($_POST['half_day'] ?? '');
        if (!in_array($half, ['', 'first', 'second'], true)) $half = '';
        if ($start !== $end) $half = '';

        $days = staff_leave_days($start, $end, $half);
        db()->prepare("
            INSERT INTO staff_leave_requests
                (user_id, leave_type, start_date, end_date, half_day, days_count, reason, status)
            VALUES (:u, :t, :s, :e, :h, :d, :r, 'pending')
        ")->execute([':u' => $forUser, ':t' => $type, ':s' => $start, ':e' => $end,
                     ':h' => $half, ':d' => $days, ':r' => $reason]);
        // Taken immediately: lastInsertId() reflects the most recent INSERT on
        // the connection, and reading it after the queries below would be a
        // trap for whoever adds another write in between.
        $newId = (int)db()->lastInsertId();

        // Tell them now whether this will be paid, rather than at payday.
        $bal  = staff_leave_balance_at($forUser);
        $note = '';
        if ($type === 'unpaid') {
            $note = ' This is unpaid leave — it will be deducted as loss of pay.';
        } elseif ($days > (float)$bal['balance']) {
            $short = round($days - max(0.0, (float)$bal['balance']), 2);
            $note  = ' Heads up: your balance is ' . rtrim(rtrim(number_format((float)$bal['balance'], 1), '0'), '.')
                   . ' day(s), so ' . rtrim(rtrim(number_format($short, 1), '0'), '.')
                   . ' of these would be loss of pay if approved.';
        }
        // Let the admins know somebody is waiting on them.
        $q = db()->prepare("SELECT * FROM staff_leave_requests WHERE id = :i");
        $q->execute([':i' => $newId]);
        if ($row = $q->fetch()) {
            $applicant = $forUser === (int)$user['id']
                       ? (string)$user['name']
                       : (string)((staff_member($forUser)['name'] ?? 'A staff member'));
            staff_leave_notify_applied($row, $applicant);
        }

        flash_set($note === '' ? 'ok' : 'error',
                  'Leave request submitted (' . rtrim(rtrim(number_format($days, 1), '0'), '.')
                  . ' day' . ($days == 1 ? '' : 's') . ').' . $note);
        redirect('/staff/leave.php' . ($isAdmin && $forUser !== (int)$user['id'] ? "?user_id=$forUser" : ''));
    }

    if ($op === 'decide' && $isAdmin) {
        $rid    = (int)($_POST['id'] ?? 0);
        $decide = $_POST['decision'] ?? '';
        $note   = trim($_POST['note'] ?? '') ?: null;
        if (in_array($decide, ['approved', 'rejected'], true) && $rid > 0) {
            $q = db()->prepare("SELECT * FROM staff_leave_requests WHERE id = :id AND status = 'pending'");
            $q->execute([':id' => $rid]);
            $req = $q->fetch();

            if ($req) {
                // Work out the paid/LOP split BEFORE the row is approved, so
                // the balance being drawn against does not already include it.
                $lop = 0.0;
                if (in_array($req['leave_type'], staff_leave_paid_types(), true)) {
                    $bal = staff_leave_balance_at((int)$req['user_id'], (string)$req['start_date']);
                    $lop = max(0.0, round((float)$req['days_count'] - max(0.0, (float)$bal['balance']), 2));
                } else {
                    $lop = (float)$req['days_count'];      // unpaid leave is all LOP
                }

                db()->prepare("
                    UPDATE staff_leave_requests
                    SET status = :s, decided_by = :by, decided_at = NOW(),
                        decision_note = :n, lop_days = :lop
                    WHERE id = :id AND status = 'pending'
                ")->execute([':s' => $decide, ':by' => (int)$user['id'], ':n' => $note,
                             ':lop' => $decide === 'approved' ? $lop : 0.0, ':id' => $rid]);

                // The estimate above is per-request; payroll allocates across the
                // whole month. Reconcile immediately so the number the admin is
                // about to be shown is the number that will be paid.
                if ($decide === 'approved') {
                    staff_leave_resync_month((int)$req['user_id'],
                        (int)date('Y', strtotime((string)$req['start_date'])),
                        (int)date('n', strtotime((string)$req['start_date'])));
                    $lop = (float)db()->query(
                        "SELECT lop_days FROM staff_leave_requests WHERE id = " . (int)$rid
                    )->fetchColumn();
                }

                $msg = 'Request ' . $decide . '.';
                if ($decide === 'approved') {
                    // Mark the days so the person stops reading as absent —
                    // which is what was previously docking their pay for
                    // leave that had been approved.
                    $marked = staff_leave_mark_attendance($req, (int)$user['id']);
                    $msg .= ' ' . $marked . ' day(s) marked as leave in attendance.';
                    if ($lop > 0) {
                        $msg .= ' ' . rtrim(rtrim(number_format($lop, 1), '0'), '.')
                              . ' day(s) will be loss of pay — the balance did not cover it.';
                    }
                }
                // Tell the person who asked. This is the whole point of the
                // exercise — otherwise they have to keep checking the page.
                staff_leave_notify_decided($req, $decide, $note, $decide === 'approved' ? $lop : 0.0);

                flash_set($decide === 'approved' && $lop > 0 ? 'error' : 'ok', $msg);
            }
        }
        redirect('/staff/leave.php' . (isset($_POST['user_id']) && (int)$_POST['user_id'] > 0 ? '?user_id=' . (int)$_POST['user_id'] : ''));
    }

    if ($op === 'cancel') {
        $rid = (int)($_POST['id'] ?? 0);
        $stmt = db()->prepare("SELECT * FROM staff_leave_requests WHERE id = :id");
        $stmt->execute([':id' => $rid]);
        $r = $stmt->fetch();
        if ($r && (int)$r['user_id'] === (int)$user['id'] && $r['status'] === 'pending') {
            db()->prepare("UPDATE staff_leave_requests SET status='cancelled' WHERE id = :id")->execute([':id' => $rid]);
            // So an admin who saw the request in their bell stops looking for it.
            staff_leave_notify_cancelled($r, (string)$user['name']);
            flash_set('ok', 'Request cancelled.');
        }
        redirect('/staff/leave.php');
    }

    // Set the balance as at a date. Everything before it stops counting, so
    // this is the one action that lets an admin say "as of today they have N"
    // without reconstructing years of history.
    if ($op === 'opening' && $isAdmin) {
        $uid  = (int)($_POST['user_id'] ?? 0);
        $date = (string)($_POST['as_of'] ?? date('Y-m-d'));
        $days = (float)($_POST['days'] ?? 0);
        $note = (string)($_POST['note'] ?? '');
        if ($uid > 0 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            staff_leave_ledger_add($uid, $date, 'opening', $days, $note, (int)$user['id']);
            flash_set('ok', 'Balance set to ' . rtrim(rtrim(number_format($days, 1), '0'), '.')
                          . ' day(s) as at ' . $date . '. The next monthly credit is added on the 1st after that date.');
        } else {
            flash_set('error', 'Pick a staff member and a valid date.');
        }
        redirect('/staff/leave.php?user_id=' . $uid . '#balance');
    }

    // A correction that does not reset history.
    if ($op === 'adjust' && $isAdmin) {
        $uid  = (int)($_POST['user_id'] ?? 0);
        $days = (float)($_POST['days'] ?? 0);
        $note = (string)($_POST['note'] ?? '');
        if ($uid > 0 && abs($days) > 0.001) {
            staff_leave_ledger_add($uid, date('Y-m-d'), 'adjust', $days, $note, (int)$user['id']);
            flash_set('ok', 'Adjusted by ' . ($days > 0 ? '+' : '')
                          . rtrim(rtrim(number_format($days, 1), '0'), '.') . ' day(s).');
        }
        redirect('/staff/leave.php?user_id=' . $uid . '#balance');
    }
}

// ---- GET ----------------------------------------------------------------
$focusUser = isset($_GET['user_id']) ? (int)$_GET['user_id'] : ($isAdmin ? 0 : (int)$user['id']);
if (!$isAdmin) $focusUser = (int)$user['id'];

$where  = '';
$params = [];
if ($focusUser > 0) {
    $where = ' WHERE r.user_id = :u';
    $params[':u'] = $focusUser;
}

$sql = "
    SELECT r.*, u.name AS user_name, d.name AS decider_name
    FROM staff_leave_requests r
    JOIN users u  ON u.id = r.user_id
    LEFT JOIN users d ON d.id = r.decided_by
    $where
    ORDER BY FIELD(r.status,'pending','approved','rejected','cancelled'), r.start_date DESC
    LIMIT 200
";
$stmt = db()->prepare($sql);
$stmt->execute($params);
$requests = $stmt->fetchAll();

$focusStaff = $focusUser > 0 ? staff_member($focusUser) : null;
$year       = (int)date('Y');
$balance    = $focusStaff ? staff_leave_balance_at((int)$focusStaff['id']) : [];
$ledger     = [];
if ($focusStaff) {
    $ls = db()->prepare(
        "SELECT l.entry_date, l.kind, l.days, l.note, u.name AS by_name
           FROM staff_leave_ledger l
           LEFT JOIN users u ON u.id = l.created_by
          WHERE l.user_id = :u
          ORDER BY l.entry_date DESC, l.id DESC LIMIT 20"
    );
    $ls->execute([':u' => (int)$focusStaff['id']]);
    $ledger = $ls->fetchAll();
    try {
        $cs = db()->prepare(
            "SELECT credit_month AS entry_date, 'credit' AS kind, days, 'Added on the 1st' AS note,
                    NULL AS by_name
               FROM staff_leave_credits
              WHERE user_id = :u
              ORDER BY credit_month DESC LIMIT 24"
        );
        $cs->execute([':u' => (int)$focusStaff['id']]);
        foreach ($cs->fetchAll() as $c) $ledger[] = $c;
        usort($ledger, static function ($a, $b) {
            return strcmp((string)$b['entry_date'], (string)$a['entry_date']);
        });
        $ledger = array_slice($ledger, 0, 24);
    } catch (Throwable $e) { /* credits table not migrated yet */ }
}

$leaveNumber = static fn($value): string => rtrim(rtrim(number_format((float)$value, 1), '0'), '.');
$leaveSummaryStaff = $focusStaff ?: staff_member((int)$user['id']);
$leaveSummaryBalance = $focusStaff ? $balance : null;
if ($leaveSummaryBalance === null && $leaveSummaryStaff) {
    try { $leaveSummaryBalance = staff_leave_balance_at((int)$leaveSummaryStaff['id']); }
    catch (Throwable $e) { /* Keep the form usable if a balance is unavailable. */ }
}
$leaveCredited = $leaveSummaryBalance ? max(0.0, (float)$leaveSummaryBalance['balance'] + (float)$leaveSummaryBalance['taken']) : 0.0;
$leaveRemainingPercent = $leaveCredited > 0 ? max(0, min(100, round((float)$leaveSummaryBalance['balance'] / $leaveCredited * 100))) : 0;
$applyUser = $focusUser > 0 ? $focusUser : (int)$user['id'];
// Presentation only: reuse the apply form's roster read and the existing
// request result. No per-request balance/accrual queries are added here.
$leaveAdminRoster = $isAdmin ? staff_roster(true) : [];
$leaveReviewPeople = [];
foreach ($leaveAdminRoster as $person) $leaveReviewPeople[(int)$person['id']] = (string)$person['name'];
if ($isAdmin) {
    foreach ($requests as $request) $leaveReviewPeople[(int)$request['user_id']] = (string)$request['user_name'];
    if ($focusStaff) $leaveReviewPeople[(int)$focusStaff['id']] = (string)$focusStaff['name'];
    asort($leaveReviewPeople, SORT_NATURAL | SORT_FLAG_CASE);
}
$pendingRequests = $isAdmin ? array_values(array_filter($requests, static fn(array $request): bool => $request['status'] === 'pending')) : [];
$historyRequests = $isAdmin ? array_values(array_filter($requests, static fn(array $request): bool => $request['status'] !== 'pending')) : $requests;
$bodyClass = 'page-leave' . ($isAdmin ? ' page-leave-admin' : '');
$pageTitle  = 'Staff leave';
$wideLayout = $isAdmin;
require __DIR__ . '/../includes/header.php';
?>

<div class="leave-page">
<div class="page-head">
    <div>
        <h1><?= $isAdmin ? 'Staff leave' : 'My leave' ?></h1>
        <p class="muted">
            <a href="<?= $isAdmin ? '/staff/index.php' : '/today.php' ?>">← <?= $isAdmin ? 'Staff' : 'Today' ?></a>
            <?php if ($focusStaff): ?> · for <strong><?= e($focusStaff['name']) ?></strong>
                <?php if ($isAdmin): ?><a class="muted" href="/staff/leave.php">(clear)</a><?php endif; ?><?php endif; ?>
        </p>
    </div>
</div>

<?php if ($isAdmin): ?>
<div class="leave-review-toolbar">
    <nav class="leave-review-nav" aria-label="Staff sections"><a href="/staff/index.php">Staff</a><a href="/staff/attendance.php">Attendance</a><a href="/staff/leave.php" aria-current="page">Leave</a><a href="/staff/payroll.php">Payroll</a></nav>
    <form method="get" class="leave-review-filter"><label for="leave-review-person">Staff member</label><select id="leave-review-person" name="user_id"><option value="0">All staff</option><?php foreach ($leaveReviewPeople as $personId => $personName): ?><option value="<?= $personId ?>"<?= $focusUser === $personId ? ' selected' : '' ?>><?= e($personName) ?></option><?php endforeach; ?></select><button class="btn" type="submit">Show</button><?php if ($focusUser > 0): ?><a class="btn btn-ghost" href="/staff/leave.php">Clear</a><?php endif; ?></form>
</div>

<section class="leave-review-queue" aria-labelledby="leave-review-heading">
    <div class="leave-review-heading"><div><h2 id="leave-review-heading">Leave requests</h2><p><?= $focusStaff ? e($focusStaff['name']) : 'All staff' ?> · <?= count($pendingRequests) ?> pending in this view</p></div><span class="leave-review-count"><?= count($pendingRequests) ?></span></div>
    <?php if (!$pendingRequests): ?><p class="leave-review-empty">No pending requests in this view.</p><?php else: ?>
    <div class="leave-review-cards">
        <?php foreach ($pendingRequests as $request): $requestId = (int)$request['id']; ?>
        <article class="leave-review-card" id="leave-request-<?= $requestId ?>">
            <div class="leave-review-card-heading"><span class="leave-review-avatar" aria-hidden="true"><?= e(user_initials($request['user_name'])) ?></span><div><h3><a href="/staff/view.php?id=<?= (int)$request['user_id'] ?>"><?= e($request['user_name']) ?></a></h3><p><?= e(staff_leave_types()[$request['leave_type']] ?? $request['leave_type']) ?> · <?= e(staff_leave_days_phrase((float)$request['days_count'])) ?></p></div><span class="leave-review-status">Pending</span></div>
            <p class="leave-review-dates"><?= e(date('D j M Y', strtotime($request['start_date']))) ?><?php if ($request['end_date'] !== $request['start_date']): ?> to <?= e(date('D j M Y', strtotime($request['end_date']))) ?><?php endif; ?><?php if ($request['half_day'] !== ''): ?> · <?= $request['half_day'] === 'first' ? 'First half' : 'Second half' ?><?php endif; ?></p>
            <?php if (trim((string)$request['reason']) !== ''): ?><p class="leave-review-reason"><?= nl2br(e($request['reason'])) ?></p><?php endif; ?>
            <a class="leave-review-balance-link" href="/staff/leave.php?user_id=<?= (int)$request['user_id'] ?>#balance">View balance and history</a>
            <form method="post" class="leave-review-decision">
                <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="decide"><input type="hidden" name="id" value="<?= $requestId ?>"><input type="hidden" name="user_id" value="<?= $focusUser ?>">
                <details class="leave-review-note"><summary>Decision note <span>optional</span></summary><label for="leave-decision-note-<?= $requestId ?>">Note for the staff member</label><textarea id="leave-decision-note-<?= $requestId ?>" name="note" rows="2" placeholder="Add context for this decision"></textarea></details>
                <div class="leave-review-decision-actions"><button class="btn leave-review-approve" type="submit" name="decision" value="approved">Approve</button><button class="btn" type="submit" name="decision" value="rejected">Reject</button></div>
            </form>
        </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <p class="leave-review-scope">This view contains up to 200 requests, with pending requests first.</p>
</section>

<details class="leave-admin-application" id="leave-admin-apply"><summary>Apply for leave <span>Yourself or another staff member</span></summary><div class="leave-admin-application-body">
<?php endif; ?>

<?php if ($leaveSummaryBalance !== null): ?>
<section class="leave-summary" aria-labelledby="leave-summary-title">
    <div class="leave-balance-ring" style="--leave-remaining:<?= e((string)$leaveRemainingPercent) ?>%" aria-hidden="true"><div><strong><?= e($leaveNumber($leaveSummaryBalance['balance'])) ?></strong><span>days</span></div></div>
    <div><h2 id="leave-summary-title"><?= e($leaveNumber($leaveSummaryBalance['balance'])) ?> days available today</h2>
        <?php if ($isAdmin): ?><p class="muted small"><?= e($leaveSummaryStaff['name'] ?? $user['name']) ?></p><?php endif; ?>
        <p><?= e($leaveNumber($leaveSummaryBalance['taken'])) ?> paid leave days used since <?= e(date('j M Y', strtotime($leaveSummaryBalance['since']))) ?>.</p>
        <details class="leave-summary-help"><summary>How leave is counted</summary><p class="muted small"><?= e(staff_leave_balance_explanation($leaveSummaryBalance)) ?></p></details>
    </div>
</section>
<?php endif; ?>

<div class="card leave-apply" id="apply">
    <h2>Ask for time off</h2>
    <form method="post" class="leave-apply-form" id="leaveApplyForm">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="op" value="apply">
        <?php if ($isAdmin): ?>
            <div class="field">
                <label for="leave-for-user">Staff member</label>
                <select name="user_id" id="leave-for-user">
                    <?php foreach ($leaveAdminRoster as $s): ?>
                        <option value="<?= (int)$s['id'] ?>" <?= $applyUser === (int)$s['id'] ? 'selected' : '' ?>>
                            <?= e($s['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <fieldset class="leave-types"><legend>Leave type</legend><div>
            <?php foreach (staff_leave_types() as $code => $label): ?><label><input type="radio" name="leave_type" value="<?= e($code) ?>"<?= $code === 'casual' ? ' checked' : '' ?>><span><?= e($label) ?></span></label><?php endforeach; ?>
        </div></fieldset>
        <div class="leave-date-range"><div class="field"><label for="lv-from">From</label><input type="date" name="start_date" id="lv-from" aria-describedby="leaveFromLabel" required><span class="muted small" id="leaveFromLabel">Choose a start date</span></div>
        <div class="field"><label for="lv-to">To</label><input type="date" name="end_date" id="lv-to" aria-describedby="leaveToLabel" required><span class="muted small" id="leaveToLabel">Choose an end date</span></div></div>
        <div class="field">
            <label for="lv-half">Day length</label>
            <select name="half_day" id="lv-half">
                <option value="">Full day</option>
                <option value="first">First half</option>
                <option value="second">Second half</option>
            </select>
            <span class="muted small" id="lv-half-note">Only for a single date</span>
        </div>
        <div class="leave-estimate" aria-live="polite"><strong id="leaveRange">Choose your dates</strong><span id="leaveEstimate">Your duration and paid / unpaid estimate will appear here.</span><small>Estimate uses your current balance. Final paid days are confirmed at approval and payroll.</small></div>
        <div class="field"><label for="leave-reason">Reason <span class="muted">(optional)</span></label><input name="reason" id="leave-reason" maxlength="500" placeholder="Anything your reviewer should know"></div>
        <div class="actions"><button class="btn btn-primary" type="submit">Send leave request</button></div>
    </form>
</div>

<?php if ($isAdmin): ?></div></details><?php endif; ?>

<?php if ($focusStaff): ?>
<?php $d = fn($v) => rtrim(rtrim(number_format((float)$v, 1), '0'), '.'); ?>
<details class="card leave-balance-details" id="balance">
    <summary>Balance details — <?= e($focusStaff['name']) ?></summary>

    <p style="font-size:1.6rem;margin:.2rem 0;">
        <strong><?= e($d($balance['balance'])) ?></strong>
        <span class="muted" style="font-size:1rem;">day<?= $balance['balance'] == 1 ? '' : 's' ?> available today</span>
    </p>

    <p class="muted small" style="margin-top:0;">
        <?= e($d($balance['opening'])) ?> starting balance
        <?php if (!empty($balance['opening_seed'])): ?>
            carried in on <?= e((string)$balance['since']) ?>
        <?php elseif (!empty($balance['from_open'])): ?>
            set on <?= e((string)$balance['since']) ?>
        <?php else: ?>
            from <?= e((string)$balance['since']) ?>
        <?php endif; ?>
        &nbsp;+&nbsp; <?= e($d($balance['accrued'])) ?> added on the 1st
        (<?= (int)$balance['months'] ?> month<?= $balance['months'] == 1 ? '' : 's' ?>)
        <?php if (abs((float)$balance['adjust']) > 0.001): ?>
            &nbsp;<?= $balance['adjust'] > 0 ? '+' : '−' ?>&nbsp;<?= e($d(abs((float)$balance['adjust']))) ?> adjusted
        <?php endif; ?>
        &nbsp;−&nbsp; <?= e($d($balance['taken'])) ?> paid leave used
        <?php if ((float)($balance['this_month_credit'] ?? 0) > 0): ?>
            <br>Includes <?= e($d($balance['this_month_credit'])) ?> day added on
            <?= e(date('j M Y', strtotime(date('Y-m-01', strtotime((string)$balance['as_of']))))) ?>.
        <?php endif; ?>
    </p>

    <p class="muted small"><?= e(staff_leave_balance_explanation($balance)) ?></p>
    <p class="muted small"><?= e(staff_leave_starting_balance_note($balance)) ?></p>
    <?php if ((int)$focusStaff['active'] !== 1): ?>
        <p class="muted small">This person is inactive, so they do not receive the monthly credit.</p>
    <?php endif; ?>

    <?php if ($isAdmin): ?>
    <div class="row" style="gap:1.5rem; flex-wrap:wrap; margin-top:1rem;">
        <form method="post" class="row" style="gap:.4rem; align-items:flex-end;">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="op" value="opening">
            <input type="hidden" name="user_id" value="<?= (int)$focusStaff['id'] ?>">
            <div class="field" style="margin:0;">
                <label class="small">Set balance to</label>
                <input type="number" step="0.5" min="0" max="365" name="days" value="0" style="width:90px;" required>
            </div>
            <div class="field" style="margin:0;">
                <label class="small">as at</label>
                <input type="date" name="as_of" value="<?= e(date('Y-m-d')) ?>" required>
            </div>
            <div class="field" style="margin:0;">
                <label class="small">Note</label>
                <input name="note" maxlength="255" placeholder="e.g. agreed at review">
            </div>
            <button class="btn" type="submit">Set</button>
        </form>

        <form method="post" class="row" style="gap:.4rem; align-items:flex-end;">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="op" value="adjust">
            <input type="hidden" name="user_id" value="<?= (int)$focusStaff['id'] ?>">
            <div class="field" style="margin:0;">
                <label class="small">Adjust by</label>
                <input type="number" step="0.5" min="-365" max="365" name="days" value="0" style="width:90px;" required>
            </div>
            <div class="field" style="margin:0;">
                <label class="small">Note</label>
                <input name="note" maxlength="255" placeholder="e.g. extra day for the fete">
            </div>
            <button class="btn btn-ghost" type="submit">Adjust</button>
        </form>
    </div>
    <p class="muted small" style="margin-bottom:0;">
        <strong>Set balance</strong> replaces the figure from that date — use it when you
        know the true number today. The next credit is added on the 1st after that date.
        <strong>Adjust</strong> nudges the balance without discarding history.
    </p>
    <?php endif; ?>

    <?php if ($ledger): ?>
    <h4 style="margin-bottom:.3rem;">Balance history</h4>
    <table class="admin-table">
        <thead><tr><th>Date</th><th>What</th><th>Days</th><th>Note</th><th>By</th></tr></thead>
        <tbody>
        <?php foreach ($ledger as $l): ?>
            <tr>
                <td><?= e((string)$l['entry_date']) ?></td>
                <td><?php
                    if ($l['kind'] === 'credit') echo 'Monthly credit';
                    elseif ($l['kind'] === 'opening' && (string)($l['note'] ?? '') === STAFF_LEAVE_SEED_NOTE) echo 'Starting balance';
                    elseif ($l['kind'] === 'opening') echo 'Balance set';
                    else echo 'Adjustment';
                ?></td>
                <td><?= ($l['kind'] !== 'opening' && (float)$l['days'] > 0) ? '+' : '' ?><?= e($d($l['days'])) ?></td>
                <td class="small"><?= e((string)($l['note'] ?? '')) ?></td>
                <td class="small"><?= e((string)($l['by_name'] ?? '—')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</details>
<?php endif; ?>

<div class="card leave-requests">
    <h2><?= $isAdmin ? 'Request history' : 'My requests' ?></h2>
    <?php if (!$historyRequests): ?>
        <p class="muted"><?= $isAdmin ? 'No decided or cancelled requests in this view.' : 'No requests yet.' ?></p>
    <?php else: ?>
        <table class="admin-table">
            <thead>
                <tr>
                    <th>Staff</th><th>Type</th><th>From</th><th>To</th><th>Days</th>
                    <th>LOP</th><th>Status</th><th>Reason / decision</th><th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($historyRequests as $r): ?>
                    <tr<?= $isAdmin ? ' id="leave-request-' . (int)$r['id'] . '"' : '' ?>>
                        <td data-label="Staff"><a href="/staff/view.php?id=<?= (int)$r['user_id'] ?>"><?= e($r['user_name']) ?></a></td>
                        <td data-label="Type"><?= e(staff_leave_types()[$r['leave_type']] ?? $r['leave_type']) ?></td>
                        <td data-label="From"><?= e(date('D j M Y', strtotime($r['start_date']))) ?></td>
                        <td data-label="To"><?= e(date('D j M Y', strtotime($r['end_date']))) ?></td>
                        <td data-label="Days">
                            <?= e(rtrim(rtrim(number_format((float)$r['days_count'], 1), '0'), '.')) ?>
                            <?php if ($r['half_day'] !== ''): ?>
                                <span class="muted small">(<?= $r['half_day'] === 'first' ? '1st' : '2nd' ?> half)</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Unpaid days">
                            <?php if ((float)$r['lop_days'] > 0): ?>
                                <strong style="color:#c62828;"><?= e(rtrim(rtrim(number_format((float)$r['lop_days'], 1), '0'), '.')) ?></strong>
                            <?php else: ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Status"><span class="pill pill-status-<?= e($r['status']) ?>"><?= e(staff_leave_statuses()[$r['status']] ?? $r['status']) ?></span></td>
                        <td class="muted small" data-label="Notes">
                            <?php if ($r['reason']): ?><?= e($r['reason']) ?><?php endif; ?>
                            <?php if ($r['decision_note']): ?><br><em>→ <?= e($r['decision_note']) ?></em><?php endif; ?>
                            <?php if ($r['decider_name']): ?><br><span class="muted">by <?= e($r['decider_name']) ?></span><?php endif; ?>
                        </td>
                        <td class="leave-request-actions">
                            <?php if ($r['status'] === 'pending' && $isAdmin): ?>
                                <form method="post" style="display:inline;">
                                    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="op" value="decide">
                                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                    <input type="hidden" name="user_id" value="<?= (int)$focusUser ?>">
                                    <input type="hidden" name="decision" value="approved">
                                    <button class="btn btn-ghost" type="submit">Approve</button>
                                </form>
                                <form method="post" style="display:inline;">
                                    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="op" value="decide">
                                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                    <input type="hidden" name="user_id" value="<?= (int)$focusUser ?>">
                                    <input type="hidden" name="decision" value="rejected">
                                    <button class="btn btn-ghost" type="submit">Reject</button>
                                </form>
                            <?php elseif ($r['status'] === 'pending' && (int)$r['user_id'] === (int)$user['id']): ?>
                                <form method="post" style="display:inline;"
                                      onsubmit="return confirm('Cancel this request?')">
                                    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="op" value="cancel">
                                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                    <button class="btn btn-ghost" type="submit">Cancel</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<script>
(() => {
    const form = document.getElementById('leaveApplyForm');
    if (!form) return;
    const from = document.getElementById('lv-from');
    const to = document.getElementById('lv-to');
    const half = document.getElementById('lv-half');
    const note = document.getElementById('lv-half-note');
    const range = document.getElementById('leaveRange');
    const result = document.getElementById('leaveEstimate');
    const readable = new Intl.DateTimeFormat('en-IN', {weekday:'short', day:'numeric', month:'short', year:'numeric'});
    let request;
    let sequence = 0;
    const dateLabel = value => {
        if (!value) return '';
        const parts = value.split('-').map(Number);
        return readable.format(new Date(parts[0], parts[1] - 1, parts[2], 12));
    };
    async function sync() {
        const single = from.value !== '' && from.value === to.value;
        half.disabled = !single;
        if (!single) half.value = '';
        note.textContent = single && half.value ? 'Counts as 0.5 days' : 'Half day is available for a single date';
        document.getElementById('leaveFromLabel').textContent = dateLabel(from.value) || 'Choose a start date';
        document.getElementById('leaveToLabel').textContent = dateLabel(to.value) || 'Choose an end date';
        if (request) request.abort();
        const current = ++sequence;
        result.classList.remove('is-unpaid');
        if (!from.value || !to.value || to.value < from.value) {
            range.textContent = 'Choose your dates';
            result.textContent = 'Your duration and paid / unpaid estimate will appear here.';
            return;
        }
        range.textContent = single ? dateLabel(from.value) : dateLabel(from.value) + ' to ' + dateLabel(to.value);
        if (!window.fetch) return;
        result.textContent = 'Checking your balance…';
        const params = new URLSearchParams(new FormData(form));
        params.delete('_csrf'); params.delete('op'); params.delete('reason');
        params.set('preview', '1');
        request = new AbortController();
        try {
            const response = await fetch('/staff/leave.php?' + params, {credentials:'same-origin', signal:request.signal, headers:{Accept:'application/json'}});
            const estimate = await response.json();
            if (current !== sequence) return;
            if (!response.ok || !estimate.ok) throw new Error(estimate.error || 'Estimate unavailable.');
            result.textContent = estimate.days + (estimate.days === 1 ? ' day' : ' days') + ' · ' + estimate.paid + ' paid · ' + estimate.unpaid + ' unpaid';
            result.classList.toggle('is-unpaid', estimate.unpaid > 0);
        } catch (error) {
            if (error.name !== 'AbortError' && current === sequence) result.textContent = 'Estimate unavailable. You can still submit your request.';
        }
    }
    from.addEventListener('change', () => {
        if (from.value && (!to.value || to.value < from.value)) to.value = from.value;
        to.min = from.value;
        sync();
    });
    to.addEventListener('change', sync);
    half.addEventListener('change', sync);
    form.querySelectorAll('[name="leave_type"], [name="user_id"]').forEach(control => control.addEventListener('change', sync));
    sync();
})();
</script>

<?php if ($isAdmin): ?>
<script>
(() => {
    function openLeaveSection() {
        if (location.hash === '#balance') {
            const balance = document.getElementById('balance');
            if (balance) balance.open = true;
        } else if (location.hash === '#apply' || location.hash === '#leave-admin-apply') {
            document.getElementById('leave-admin-apply').open = true;
        }
    }
    window.addEventListener('hashchange', openLeaveSection);
    openLeaveSection();
})();
</script>
<?php endif; ?>

</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
