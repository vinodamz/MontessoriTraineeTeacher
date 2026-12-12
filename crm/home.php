<?php
/**
 * crm/home.php — Admissions home: one simple dashboard to start the day.
 *
 * Answers three questions in order, so staff don't have to visit six pages:
 *   1. How are we doing?      four number tiles (calls due, new this week,
 *                             visits this week, joined this month)
 *   2. What do I do next?     one short to-do list: today's visits, overdue
 *                             and today's follow-ups, new families nobody
 *                             has contacted yet — each with Call / WhatsApp
 *   3. Where is everyone?     open families per stage, plus three small
 *                             charts (inquiries vs joins, sources, lost reasons)
 * Everything else (setup, imports, audit) sits in one "All tools" list.
 *
 * Teacher / job applications (tag "Teacher application") are left out of
 * every number, matching the Board. Families whose expected start date is
 * still ahead are counted as "Future intake" rather than as open work.
 * Read-only; every number links to the page where you act on it.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/crm.php';

$user = require_module('crm');
$pdo  = db();

$statuses   = crm_statuses();
$openCodes  = crm_open_statuses();
$openCsv    = "'" . implode("','", $openCodes) . "'";
$notTeacher = crm_not_teacher_application_sql('f');
// "Now" families: not parked for a later intake.
$notFuture  = " AND f.status <> 'future_intake' AND (f.expected_start IS NULL OR f.expected_start <= CURDATE())";

$safeCount = static function (string $sql) use ($pdo): int {
    try { return (int)$pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; }
};
$safeRows = static function (string $sql) use ($pdo): array {
    try { return $pdo->query($sql)->fetchAll(); } catch (Throwable $e) { return []; }
};

// ---- 1. Number tiles ---------------------------------------------------------
$fuBase = "FROM inquiry_touchpoints t JOIN inquiry_families f ON f.id = t.family_id
           WHERE t.follow_up_at IS NOT NULL AND f.status IN ($openCsv) $notTeacher";
$callsDue     = $safeCount("SELECT COUNT(DISTINCT f.id) $fuBase AND t.follow_up_at < CURDATE() + INTERVAL 1 DAY");
$callsOverdue = $safeCount("SELECT COUNT(DISTINCT f.id) $fuBase AND t.follow_up_at < CURDATE()");
$newWeek      = $safeCount("SELECT COUNT(*) FROM inquiry_families f WHERE f.created_at >= CURDATE() - INTERVAL 6 DAY $notTeacher");
$newPrevWeek  = $safeCount("SELECT COUNT(*) FROM inquiry_families f WHERE f.created_at >= CURDATE() - INTERVAL 13 DAY AND f.created_at < CURDATE() - INTERVAL 6 DAY $notTeacher");
$visitsWeek   = $safeCount("SELECT COUNT(*) FROM crm_appointments a WHERE a.status = 'booked' AND a.scheduled_at >= CURDATE() AND a.scheduled_at < CURDATE() + INTERVAL 7 DAY");
$visitsToday  = $safeCount("SELECT COUNT(*) FROM crm_appointments a WHERE a.status = 'booked' AND DATE(a.scheduled_at) = CURDATE()");
$joinedMonth  = $safeCount("SELECT COUNT(*) FROM inquiry_families f WHERE f.enrolled_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') $notTeacher");

$closedRow = $safeRows("SELECT SUM(f.status = 'enrolled') AS won, SUM(f.status = 'lost') AS lost
                        FROM inquiry_families f WHERE f.created_at >= CURDATE() - INTERVAL 12 MONTH $notTeacher");
$won  = (int)($closedRow[0]['won'] ?? 0);
$lost = (int)($closedRow[0]['lost'] ?? 0);
$conversion = ($won + $lost) > 0 ? (int)round(100 * $won / ($won + $lost)) : null;

// ---- 2. Do next ----------------------------------------------------------------
$todo = [];
$seen = [];
$addTodo = static function (array $row, string $why, string $tone, string $sort) use (&$todo, &$seen): void {
    $id = (int)$row['family_id'];
    if (isset($seen[$id])) return;
    $seen[$id] = true;
    $todo[] = ['id' => $id, 'name' => (string)$row['primary_name'], 'phone' => (string)($row['primary_phone'] ?? ''),
               'status' => (string)($row['status'] ?? ''), 'why' => $why, 'tone' => $tone, 'sort' => $sort];
};
foreach ($safeRows("SELECT a.scheduled_at, f.id AS family_id, f.primary_name, f.primary_phone, f.status
                    FROM crm_appointments a JOIN inquiry_families f ON f.id = a.family_id
                    WHERE a.status = 'booked' AND DATE(a.scheduled_at) = CURDATE()
                    ORDER BY a.scheduled_at") as $r) {
    $addTodo($r, 'School visit today ' . date('g:ia', strtotime($r['scheduled_at'])), 'visit', '1' . $r['scheduled_at']);
}
foreach ($safeRows("SELECT MIN(t.follow_up_at) AS due, f.id AS family_id, f.primary_name, f.primary_phone, f.status
                    $fuBase AND t.follow_up_at < CURDATE() + INTERVAL 1 DAY
                    GROUP BY f.id, f.primary_name, f.primary_phone, f.status
                    ORDER BY due LIMIT 40") as $r) {
    $due = strtotime($r['due']);
    $overdue = $due < strtotime('today');
    $addTodo($r, $overdue ? 'Follow-up overdue since ' . date('j M', $due) : 'Call today ' . date('g:ia', $due),
             $overdue ? 'late' : 'today', ($overdue ? '2' : '3') . $r['due']);
}
foreach ($safeRows("SELECT f.id AS family_id, f.primary_name, f.primary_phone, f.status, f.created_at
                    FROM inquiry_families f
                    WHERE f.status IN ('lead','new') $notTeacher
                      AND f.created_at >= CURDATE() - INTERVAL 30 DAY
                      AND NOT EXISTS (SELECT 1 FROM inquiry_touchpoints t WHERE t.family_id = f.id)
                    ORDER BY f.created_at LIMIT 40") as $r) {
    $days = max(0, (int)floor((strtotime('today') - strtotime(date('Y-m-d', strtotime($r['created_at'])))) / 86400));
    $addTodo($r, 'New, not contacted yet' . ($days > 0 ? ' · ' . $days . ($days === 1 ? ' day' : ' days') : ' · today'), 'new', '4' . $r['created_at']);
}
usort($todo, fn($a, $b) => strcmp($a['sort'], $b['sort']));
$todoTotal = count($todo);
$todo = array_slice($todo, 0, 8);
$waVarsByFam = crm_wa_vars_for_families(array_column($todo, 'id'));
$waTemplates = crm_wa_templates_active();

$botToCheck = $safeCount("SELECT COUNT(DISTINCT phone_last10) FROM crm_bot_messages WHERE flag_reason IS NOT NULL AND reviewed_at IS NULL");

// ---- 3. Stages -------------------------------------------------------------------
$stageCounts = [];
foreach ($safeRows("SELECT f.status, COUNT(*) AS n FROM inquiry_families f
                    WHERE f.status IN ($openCsv) $notTeacher $notFuture GROUP BY f.status") as $r) {
    $stageCounts[$r['status']] = (int)$r['n'];
}
$leadCount   = $stageCounts['lead'] ?? 0;
$futureCount = $safeCount("SELECT COUNT(*) FROM inquiry_families f WHERE f.status IN ($openCsv) $notTeacher
                           AND (f.status = 'future_intake' OR f.expected_start > CURDATE())");
$stageRows = [];
foreach (crm_pipeline_statuses() as $code => $meta) {
    if (!$meta['open'] || in_array($code, ['future_intake', 'teacher_enquiry'], true)) continue;
    $stageRows[$code] = ['label' => $meta['label'], 'n' => $stageCounts[$code] ?? 0];
}
$openTotal = array_sum(array_column($stageRows, 'n'));
$stageMax  = max(1, max(array_column($stageRows, 'n') ?: [0]));

// ---- Charts ------------------------------------------------------------------------
$months = 6;
$windowStart = (new DateTime('first day of this month'))->modify('-' . ($months - 1) . ' months')->format('Y-m-d');
$created = []; $enrolled = [];
foreach ($safeRows("SELECT DATE_FORMAT(f.created_at, '%Y-%m') AS ym, COUNT(*) AS n FROM inquiry_families f
                    WHERE f.created_at >= '$windowStart' $notTeacher GROUP BY ym") as $r) $created[$r['ym']] = (int)$r['n'];
foreach ($safeRows("SELECT DATE_FORMAT(f.enrolled_at, '%Y-%m') AS ym, COUNT(*) AS n FROM inquiry_families f
                    WHERE f.enrolled_at >= '$windowStart' $notTeacher GROUP BY ym") as $r) $enrolled[$r['ym']] = (int)$r['n'];
$trend = [];
$cursor = new DateTime($windowStart);
for ($i = 0; $i < $months; $i++) {
    $ym = $cursor->format('Y-m');
    $trend[] = ['label' => $cursor->format('M'), 'full' => $cursor->format('F Y'), 'in' => $created[$ym] ?? 0, 'won' => $enrolled[$ym] ?? 0];
    $cursor->modify('+1 month');
}
$trendMax = max(1, max(array_merge(array_column($trend, 'in'), array_column($trend, 'won'))));

$sources = [];
foreach ($safeRows("SELECT COALESCE(NULLIF(TRIM(COALESCE(c.name, f.source)), ''), 'Not recorded') AS src, COUNT(*) AS n
                    FROM inquiry_families f LEFT JOIN crm_campaigns c ON c.id = f.campaign_id
                    WHERE f.created_at >= '$windowStart' $notTeacher
                    GROUP BY src ORDER BY n DESC") as $r) $sources[$r['src']] = (int)$r['n'];
if (count($sources) > 6) {
    $rest = array_sum(array_slice($sources, 5));
    $sources = array_slice($sources, 0, 5, true) + ['Other' => $rest];
}
$sourceTotal = max(1, array_sum($sources));

$lostReasons = [];
foreach ($safeRows("SELECT COALESCE(NULLIF(f.lost_reason, ''), '') AS reason, COUNT(*) AS n FROM inquiry_families f
                    WHERE f.status = 'lost' AND f.updated_at >= CURDATE() - INTERVAL 12 MONTH $notTeacher
                    GROUP BY reason ORDER BY n DESC LIMIT 5") as $r) {
    $label = $r['reason'] === '' ? 'No reason given' : crm_lost_reason_label($r['reason']);
    $lostReasons[$label] = ($lostReasons[$label] ?? 0) + (int)$r['n'];
}
$lostMax = max(1, max($lostReasons ?: [0]));

$isAdmin    = $user['role'] === 'admin';
$plural     = static fn(int $n, string $one, string $many) => $n . ' ' . ($n === 1 ? $one : $many);
$pageTitle  = 'Admissions';
$wideLayout = true;
$bodyClass  = 'page-admissions-home';
require __DIR__ . '/../includes/header.php';
?>

<div class="adm-home">
    <div class="admissions-board-heading">
        <div>
            <h1>Admissions</h1>
            <p><?= e($plural($openTotal, 'open family', 'open families')) ?> · <?= e($plural($callsDue, 'call', 'calls')) ?> to make today · <?= e($plural($visitsWeek, 'visit', 'visits')) ?> booked this week</p>
        </div>
        <div class="admissions-board-actions">
            <?= crm_views_nav('home') ?>
            <a class="btn btn-primary" href="/crm/edit.php">+ New inquiry</a>
        </div>
    </div>

    <form class="adm-home-search" method="get" action="/crm/index.php" role="search">
        <input type="hidden" name="owner" value="all">
        <label class="sr-only" for="adm-q">Find a family</label>
        <input id="adm-q" type="search" name="q" placeholder="Find a family: name, phone, child" autocomplete="off">
        <button class="btn" type="submit">Find</button>
    </form>

    <section class="adm-home-kpis" aria-label="This week in numbers">
        <a class="adm-kpi<?= $callsOverdue > 0 ? ' is-alert' : '' ?>" href="/crm/today.php">
            <span>Calls due today</span><strong><?= $callsDue ?></strong>
            <small><?= $callsOverdue > 0 ? e($plural($callsOverdue, 'family', 'families')) . ' overdue' : 'Nothing overdue' ?></small>
        </a>
        <a class="adm-kpi" href="/crm/leads.php">
            <span>New this week</span><strong><?= $newWeek ?></strong>
            <small><?= $newPrevWeek === $newWeek ? 'Same as last week' : ($newWeek > $newPrevWeek ? ($newWeek - $newPrevWeek) . ' more than last week' : ($newPrevWeek - $newWeek) . ' fewer than last week') ?></small>
        </a>
        <a class="adm-kpi" href="/crm/calendar.php">
            <span>School visits, next 7 days</span><strong><?= $visitsWeek ?></strong>
            <small><?= $visitsToday > 0 ? e($plural($visitsToday, 'visit', 'visits')) . ' today' : 'None today' ?></small>
        </a>
        <a class="adm-kpi" href="/crm/dashboard.php">
            <span>Joined in <?= e(date('F')) ?></span><strong><?= $joinedMonth ?></strong>
            <small><?= $conversion !== null ? $conversion . '% of decided families joined (12 months)' : 'No decided families yet' ?></small>
        </a>
    </section>

    <div class="adm-home-main">
        <section class="adm-card adm-todo" aria-labelledby="adm-todo-h">
            <div class="adm-card-head">
                <h2 id="adm-todo-h">Do these next</h2>
                <a href="/crm/today.php">All calls →</a>
            </div>
            <?php if ($botToCheck > 0): ?>
            <a class="adm-todo-bot" href="/crm/bot_chats.php?view=review"><strong><?= e($plural($botToCheck, 'WhatsApp bot chat needs', 'WhatsApp bot chats need')) ?> a reply from you</strong><span>Check them →</span></a>
            <?php endif; ?>
            <?php if (!$todo): ?>
            <p class="adm-empty">All caught up. No visits, follow-ups or new families waiting right now.</p>
            <?php else: ?>
            <ul class="adm-todo-list">
                <?php foreach ($todo as $t): ?>
                <li class="adm-todo-item is-<?= e($t['tone']) ?>">
                    <div class="adm-todo-who">
                        <a href="/crm/view.php?id=<?= $t['id'] ?>"><?= e($t['name']) ?></a>
                        <span class="adm-todo-why"><?= e($t['why']) ?></span>
                        <span class="adm-todo-stage"><?= e(crm_status_label($t['status'])) ?></span>
                    </div>
                    <div class="adm-todo-act"><?= crm_phone_actions($t['phone'], $t['id'], $waVarsByFam[$t['id']] ?? []) ?><a class="btn btn-small" href="/crm/view.php?id=<?= $t['id'] ?>">Open</a></div>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($todoTotal > count($todo)): ?><p class="adm-more"><a href="/crm/today.php"><?= $todoTotal - count($todo) ?> more waiting → open Calls</a></p><?php endif; ?>
            <?php endif; ?>
        </section>

        <section class="adm-card adm-stages" aria-labelledby="adm-stages-h">
            <div class="adm-card-head">
                <h2 id="adm-stages-h">Where families are</h2>
                <a href="/crm/index.php">Board →</a>
            </div>
            <ul class="adm-bars">
                <?php foreach ($stageRows as $code => $s): ?>
                <li><a href="<?= $code === 'lead' ? '/crm/leads.php' : '/crm/index.php#col-' . e($code) ?>" title="<?= e($s['label']) ?>: <?= $s['n'] ?>">
                    <span class="adm-bar-label"><?= e($s['label']) ?></span>
                    <span class="adm-bar-track"><span class="adm-bar-fill" style="width:<?= $s['n'] ? max(3, (int)round(100 * $s['n'] / $stageMax)) : 0 ?>%"></span></span>
                    <span class="adm-bar-n"><?= $s['n'] ?></span>
                </a></li>
                <?php endforeach; ?>
            </ul>
            <p class="adm-note"><?= $leadCount > 0 ? '<a href="/crm/leads.php">' . e($plural($leadCount, 'raw lead', 'raw leads')) . '</a> not yet on the board · ' : '' ?><?= $futureCount > 0 ? '<a href="/crm/index.php#future-intake">' . e($plural($futureCount, 'family', 'families')) . ' for a future intake</a>' : 'No future-intake families' ?></p>
        </section>
    </div>

    <div class="adm-home-charts">
        <section class="adm-card" aria-labelledby="adm-trend-h">
            <div class="adm-card-head"><h2 id="adm-trend-h">Inquiries and joins</h2><span class="adm-sub">Last 6 months</span></div>
            <div class="adm-legend" aria-hidden="true"><span><i class="sw sw-in"></i>New inquiries</span><span><i class="sw sw-won"></i>Joined</span></div>
            <div class="adm-cols" role="img" aria-label="New inquiries and joins per month for the last 6 months">
                <?php foreach ($trend as $m): ?>
                <div class="adm-col">
                    <div class="adm-col-bars">
                        <span class="adm-col-bar sw-in" style="height:<?= $m['in'] ? max(2, (int)round(100 * $m['in'] / $trendMax)) : 0 ?>%" title="<?= e($m['full']) ?>: <?= $m['in'] ?> new inquiries"><em><?= $m['in'] ?: '' ?></em></span>
                        <span class="adm-col-bar sw-won" style="height:<?= $m['won'] ? max(2, (int)round(100 * $m['won'] / $trendMax)) : 0 ?>%" title="<?= e($m['full']) ?>: <?= $m['won'] ?> joined"><em><?= $m['won'] ?: '' ?></em></span>
                    </div>
                    <span class="adm-col-label"><?= e($m['label']) ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <table class="sr-only"><caption>Inquiries and joins per month</caption><tr><th>Month</th><th>New inquiries</th><th>Joined</th></tr><?php foreach ($trend as $m): ?><tr><td><?= e($m['full']) ?></td><td><?= $m['in'] ?></td><td><?= $m['won'] ?></td></tr><?php endforeach; ?></table>
        </section>

        <section class="adm-card" aria-labelledby="adm-src-h">
            <div class="adm-card-head"><h2 id="adm-src-h">Where families hear of us</h2><span class="adm-sub">Last 6 months</span></div>
            <?php if (!$sources): ?><p class="adm-empty">No inquiries in the last 6 months.</p><?php else: ?>
            <ul class="adm-bars adm-bars-plain">
                <?php foreach ($sources as $src => $n): ?>
                <li><div title="<?= e($src) ?>: <?= $n ?>">
                    <span class="adm-bar-label"><?= e($src) ?></span>
                    <span class="adm-bar-track"><span class="adm-bar-fill" style="width:<?= max(3, (int)round(100 * $n / max($sources))) ?>%"></span></span>
                    <span class="adm-bar-n"><?= (int)round(100 * $n / $sourceTotal) ?>%</span>
                </div></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </section>

        <section class="adm-card" aria-labelledby="adm-lost-h">
            <div class="adm-card-head"><h2 id="adm-lost-h">Why families didn't join</h2><span class="adm-sub">Last 12 months</span></div>
            <?php if (!$lostReasons): ?><p class="adm-empty">No families marked lost in the last 12 months.</p><?php else: ?>
            <ul class="adm-bars adm-bars-plain adm-bars-muted">
                <?php foreach ($lostReasons as $why => $n): ?>
                <li><div title="<?= e($why) ?>: <?= $n ?>">
                    <span class="adm-bar-label"><?= e($why) ?></span>
                    <span class="adm-bar-track"><span class="adm-bar-fill" style="width:<?= max(3, (int)round(100 * $n / $lostMax)) ?>%"></span></span>
                    <span class="adm-bar-n"><?= $n ?></span>
                </div></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </section>
    </div>

    <details class="adm-card adm-tools">
        <summary>All admissions tools</summary>
        <div class="adm-tools-grid">
            <div><h3>Every day</h3><a href="/crm/today.php">Today's calls</a><a href="/crm/index.php">Board</a><a href="/crm/leads.php">Lead list</a><a href="/crm/calendar.php">Visit calendar</a><a href="/crm/book_visit.php" target="_blank">Book a visit for a parent</a><a href="/crm/bot_chats.php">WhatsApp bot chats</a></div>
            <div><h3>Reports</h3><a href="/crm/dashboard.php">Charts and trends</a><a href="/crm/funnel.php">Funnel report</a><a href="/crm/campaigns.php">Campaigns</a></div>
            <div><h3>Setup</h3><a href="/crm/tags.php">Tags</a><?php if ($isAdmin): ?><a href="/crm/stages.php">Stages</a><a href="/crm/probability_rules.php">Probability rules</a><a href="/crm/wa_templates.php">WhatsApp templates</a><a href="/crm/lead_import.php">Import leads</a><a href="/crm/audit.php">Audit log</a><?php endif; ?></div>
        </div>
    </details>
</div>

<?php if ($waTemplates): ?>
<script id="wa-templates" type="application/json"><?= json_encode($waTemplates, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<script src="/assets/js/crm-wa-templates.js?v=<?= e((string)@filemtime(__DIR__ . '/../assets/js/crm-wa-templates.js')) ?>"></script>
<?php endif; ?>
<script src="/assets/js/crm-phone-log.js?v=<?= e((string)@filemtime(__DIR__ . '/../assets/js/crm-phone-log.js')) ?>"></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
