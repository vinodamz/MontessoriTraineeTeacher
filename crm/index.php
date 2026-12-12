<?php
/**
 * crm/index.php — admissions pipeline board.
 *
 * Kanban view of every inquiry family grouped by pipeline status, plus a
 * revenue-projection card at the top (weighted by per-inquiry probability).
 * Cards link through to the detail page.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/crm.php';

$user = require_module('crm');
$userId = (int)$user['id'];

// ---- AJAX: drag-and-drop status change -----------------------------------
// Mirrors the tasks/tasks.php op=move pattern: POST + X-Requested-With,
// JSON back. Status-only — probability stays whatever the user last set.
$isAjax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['op'] ?? '') === 'move' && $isAjax) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        csrf_check();
        $id = (int)($_POST['id'] ?? 0);
        $st = $_POST['status'] ?? '';
        if ($id <= 0 || !array_key_exists($st, crm_statuses())) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'bad input']);
            exit;
        }
        // One shared transition path: applies the new stage's default
        // probability (dragging to Offered used to keep the old 20%),
        // stamps enrolled_at, handles lost_reason, audit-logs.
        $res = crm_move_stage($id, $st, [
            'lost_reason' => $_POST['lost_reason'] ?? null,
            'via'         => 'kanban_drag',
        ]);
        if (!$res['ok']) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $res['error'],
                              'need_reason' => $res['error'] === 'lost_reason required']);
            exit;
        }
        echo json_encode(['ok' => true]);
        exit;
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

// ---- AJAX: reassign owner ------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['op'] ?? '') === 'reassign' && $isAjax) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        csrf_check();
        $id    = (int)($_POST['id'] ?? 0);
        $newId = (int)($_POST['owner_id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'bad input']);
            exit;
        }
        $prev = db()->prepare("SELECT owner_id FROM inquiry_families WHERE id = :id");
        $prev->execute([':id' => $id]);
        $prevOwner = $prev->fetchColumn();
        $prevOwner = $prevOwner === false || $prevOwner === null ? null : (int)$prevOwner;

        db()->prepare("UPDATE inquiry_families SET owner_id = :o WHERE id = :id")
            ->execute([':o' => $newId > 0 ? $newId : null, ':id' => $id]);

        if (($prevOwner ?? 0) !== ($newId > 0 ? $newId : 0)) {
            crm_audit_log('owner_changed', $id, [
                'from' => $prevOwner, 'to' => $newId > 0 ? $newId : null, 'via' => 'kanban_picker',
            ]);
        }
        echo json_encode(['ok' => true]);
        exit;
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

// ---- Owner filter --------------------------------------------------------
// Default to the whole team (no owner filter) so the board opens on every
// open application; "Mine", "Unassigned" or a teammate narrow it down.
$hasOwnerParam = isset($_GET['owner']) && $_GET['owner'] !== '';
$ownerFilter = $hasOwnerParam ? (string)$_GET['owner'] : 'all';

// ---- Stage scope -----------------------------------------------------------
// Default to open applications only; closed stages (Enrolled, Lost) are
// one click away with ?stages=all.
$stageScope = ($_GET['stages'] ?? '') === 'all' ? 'all' : 'open';
$boardStatuses = $stageScope === 'all'
    ? crm_pipeline_statuses()
    : array_filter(crm_pipeline_statuses(), fn($m) => $m['open']);
$stageWhere = $stageScope === 'all'
    ? ''
    : " AND f.status IN ('" . implode("','", array_keys($boardStatuses)) . "')";

// Teacher / job applicants tagged "Teacher application" are not admissions,
// so the board leaves them out. A search still finds them (searching the tag
// name lists them all).
$hasSearch    = isset($_GET['q']) && trim((string)$_GET['q']) !== '';
$teacherWhere = $hasSearch ? '' : crm_exclude_teacher_applications_sql('f');
$ownerWhere  = '';
$ownerParam  = null;
if ($ownerFilter === 'mine') {
    $ownerWhere = ' AND f.owner_id = :owner_param';
    $ownerParam = $userId;
} elseif ($ownerFilter === 'unassigned') {
    $ownerWhere = ' AND f.owner_id IS NULL';
} elseif (ctype_digit($ownerFilter) && (int)$ownerFilter > 0) {
    $ownerWhere = ' AND f.owner_id = :owner_param';
    $ownerParam = (int)$ownerFilter;
}
// 'all' → no extra clause.

// Team list for the filter dropdown + the reassign picker on each card.
$team = db()->query("
    SELECT id, name FROM users
    WHERE active = 1 AND (role = 'admin' OR FIND_IN_SET('crm', modules) > 0)
    ORDER BY name
")->fetchAll();
$teamById = [];
foreach ($team as $tu) $teamById[(int)$tu['id']] = $tu['name'];

// ---- Free-text search ----------------------------------------------------
// Search is whitespace-tokenized: every word must hit at least one column,
// across name / phone / email / source / notes / status code+label /
// campaign / owner / child / parent / tag.
//
// Phone matching strips non-digits on both sides so "9876543210" finds
// "+91 98765-43210" and vice versa.
//
// Status matching covers both the code ("school_visited") and the human
// label ("School visited") via a CASE expression.
$q     = trim((string)($_GET['q'] ?? ''));
$words = $q === '' ? [] : preg_split('/\s+/', $q);

// Build the CASE expression that maps status codes to their human labels
// once so each word can LIKE against it. Status codes are safe — they
// come from crm_statuses().
$statusCase = "CASE f.status";
foreach (crm_statuses() as $code => $meta) {
    $statusCase .= " WHEN " . db()->quote($code) . " THEN " . db()->quote($meta['label']);
}
$statusCase .= " ELSE f.status END";

// Strip non-digits from a phone column with nested REPLACE — works across
// MySQL versions that don't have REGEXP_REPLACE.
$digitOnly = function (string $col): string {
    return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE($col,' ',''),'+',''),'-',''),'(',''),')',''),'.','')";
};

$qWhere  = '';
$qParams = [];
$wordConds = [];
foreach ($words as $i => $w) {
    $w = trim($w);
    if ($w === '') continue;
    // 14 unique placeholders (one per text column) + 2 for phone digits.
    $names = [];
    for ($j = 0; $j < 14; $j++) {
        $name = ':w' . $i . '_' . $j;
        $names[$j] = $name;
        $qParams[$name] = '%' . $w . '%';
    }
    $phoneName = ':w' . $i . '_pf';
    $parPhone  = ':w' . $i . '_pp';
    $digits    = preg_replace('/\D/', '', $w);
    // If the word had no digits, fall back to the raw term so non-phone
    // searches still match "Sharma" against the phone column normally.
    $phoneVal  = $digits !== '' ? '%' . $digits . '%' : '%' . $w . '%';
    $qParams[$phoneName] = $phoneVal;
    $qParams[$parPhone]  = $phoneVal;

    $famPhoneCol = $digitOnly('f.primary_phone');
    $parPhoneCol = $digitOnly('p.phone');

    $wordConds[] = "(
           f.primary_name  LIKE {$names[0]}
        OR $famPhoneCol    LIKE {$phoneName}
        OR f.primary_email LIKE {$names[1]}
        OR f.source        LIKE {$names[2]}
        OR f.notes         LIKE {$names[3]}
        OR f.status        LIKE {$names[4]}
        OR {$statusCase}   LIKE {$names[5]}
        OR c.name          LIKE {$names[6]}
        OR u.name          LIKE {$names[7]}
        OR EXISTS (
            SELECT 1 FROM inquiry_children k
             WHERE k.family_id = f.id
               AND (CONCAT_WS(' ', k.first_name, k.last_name) LIKE {$names[8]}
                    OR k.target_grade LIKE {$names[9]})
        )
        OR EXISTS (
            SELECT 1 FROM inquiry_parents p
             WHERE p.family_id = f.id
               AND (p.name LIKE {$names[10]} OR $parPhoneCol LIKE {$parPhone}
                    OR p.email LIKE {$names[11]} OR p.occupation LIKE {$names[12]})
        )
        OR EXISTS (
            SELECT 1 FROM inquiry_family_tags ft
             JOIN crm_tags ct ON ct.id = ft.tag_id
             WHERE ft.family_id = f.id AND ct.name LIKE {$names[13]}
        )
    )";
}
if ($wordConds) {
    $qWhere = ' AND ' . implode(' AND ', $wordConds);
}

$sql = "
    SELECT f.*,
           c.name AS campaign_name,
           u.name AS owner_name,
           (SELECT COUNT(*) FROM inquiry_children k WHERE k.family_id = f.id) AS kid_count,
           (SELECT MIN(t.follow_up_at) FROM inquiry_touchpoints t
             WHERE t.family_id = f.id AND t.follow_up_at >= NOW())            AS next_followup
    FROM inquiry_families f
    LEFT JOIN crm_campaigns c ON c.id = f.campaign_id
    LEFT JOIN users         u ON u.id = f.owner_id
    WHERE f.status <> 'lead'
    $stageWhere
    $teacherWhere
    $ownerWhere
    $qWhere
    ORDER BY FIELD(f.priority,'urgent','high','normal','low'), f.updated_at DESC
";
$stmt = db()->prepare($sql);
if ($ownerParam !== null) $stmt->bindValue(':owner_param', $ownerParam, PDO::PARAM_INT);
foreach ($qParams as $k => $v) $stmt->bindValue($k, $v);
$stmt->execute();
$rows = $stmt->fetchAll();

// Future intake: families parked in the "Future intake" stage, and open
// families whose expected start date is still ahead, sit in their own list
// below the board. They join the board once the expected start date arrives
// (a Future-intake family with no date stays in the list until one is set).
$today = date('Y-m-d');
$futureRows = [];
$rows = array_values(array_filter($rows, function ($r) use ($today, &$futureRows) {
    $start = (string)($r['expected_start'] ?? '');
    $isFuture = $r['status'] === 'future_intake'
        ? ($start === '' || $start > $today)
        : ($start !== '' && $start > $today && (crm_statuses()[$r['status']]['open'] ?? false));
    if ($isFuture) $futureRows[] = $r;
    return !$isFuture;
}));
// Dated ones first, soonest first; undated at the end.
usort($futureRows, fn($a, $b) => strcmp((string)($a['expected_start'] ?: '9999'), (string)($b['expected_start'] ?: '9999')));

$teacherAppCount = 0;
try {
    $teacherAppCount = (int)db()->query("
        SELECT COUNT(DISTINCT ft.family_id) FROM inquiry_family_tags ft
        JOIN crm_tags t ON t.id = ft.tag_id
        WHERE t.name = " . db()->quote(CRM_TEACHER_APPLICATION_TAG))->fetchColumn();
} catch (Throwable $e) {}

// Batch-load substitution vars for the WhatsApp template picker so the
// kanban doesn't go N+1 (one parent + child lookup per card).
$waVarsByFam = crm_wa_vars_for_families(array_column($rows, 'id'));
// (future-intake rows are listed without card actions, so no WA vars needed)
$waTemplates = crm_wa_templates_active();
$tagsByFam   = crm_tags_for_families(array_column($rows, 'id'));

// Group by status for the kanban columns (pipeline only — leads excluded).
$byStatus = [];
foreach (array_keys($boardStatuses) as $code) $byStatus[$code] = [];
foreach ($rows as $r) {
    $byStatus[$r['status']][] = $r;
}

// Count of leads sitting in /crm/leads.php — shown as a quick-link chip.
$leadCount = (int)db()->query("SELECT COUNT(*) FROM inquiry_families WHERE status = 'lead'")->fetchColumn();

// Counts for the owner-filter chips so users see how many they own at a glance.
$ownerCounts = [];
try {
    $cstmt = db()->query("
        SELECT
            SUM(owner_id = $userId)               AS mine,
            SUM(owner_id IS NULL)                 AS unassigned,
            COUNT(*)                              AS total
        FROM inquiry_families f
        WHERE f.status <> 'lead' $stageWhere $teacherWhere
    ")->fetch();
    $ownerCounts = [
        'mine'       => (int)($cstmt['mine'] ?? 0),
        'unassigned' => (int)($cstmt['unassigned'] ?? 0),
        'all'        => (int)($cstmt['total'] ?? 0),
    ];
} catch (Throwable $e) {
    $ownerCounts = ['mine' => 0, 'unassigned' => 0, 'all' => 0];
}

// Build the filter querystring helper so each chip preserves the search term.
$filterUrl = function (string $ownerVal, ?string $stagesVal = null) use ($q, $stageScope): string {
    $params = ['owner' => $ownerVal];
    if ($q !== '') $params['q'] = $q;
    $stagesVal ??= $stageScope;
    if ($stagesVal === 'all') $params['stages'] = 'all';
    return '/crm/index.php?' . http_build_query($params);
};

$projection = crm_revenue_projection();
$money      = fn(float $v) => '₹' . number_format($v, 0);

// Follow-ups due in the next 7 days — handy reminder above the board.
// Filtered by the same owner chip as the kanban so the card and the
// board stay in sync (Mine → only the user's, Team → everyone's,
// Unassigned → null-owner only, specific teammate → that user's).
$dueSql = "
    SELECT t.id, t.family_id, t.follow_up_at, t.kind, f.primary_name, f.owner_id
    FROM inquiry_touchpoints t
    JOIN inquiry_families f ON f.id = t.family_id
    WHERE t.follow_up_at IS NOT NULL
      AND t.follow_up_at <= DATE_ADD(NOW(), INTERVAL 7 DAY)
      AND f.status IN ('" . implode("','", crm_open_statuses()) . "')
      $ownerWhere
    ORDER BY t.follow_up_at
    LIMIT 10
";
$dueStmt = db()->prepare($dueSql);
if ($ownerParam !== null) $dueStmt->bindValue(':owner_param', $ownerParam, PDO::PARAM_INT);
$dueStmt->execute();
$dueFollowups = $dueStmt->fetchAll();

// The list is LIMIT 10 for display; the tile needs the real total.
$dueCountSql = "
    SELECT COUNT(*)
    FROM inquiry_touchpoints t
    JOIN inquiry_families f ON f.id = t.family_id
    WHERE t.follow_up_at IS NOT NULL
      AND t.follow_up_at <= DATE_ADD(NOW(), INTERVAL 7 DAY)
      AND f.status IN ('" . implode("','", crm_open_statuses()) . "')
      $ownerWhere
";
$dueCountStmt = db()->prepare($dueCountSql);
if ($ownerParam !== null) $dueCountStmt->bindValue(':owner_param', $ownerParam, PDO::PARAM_INT);
$dueCountStmt->execute();
$dueFollowupsTotal = (int)$dueCountStmt->fetchColumn();

// Small read-only summaries of the same visible pipeline rows. Global
// projections and owner-only follow-ups retain their existing query scopes.
$followupScope = $ownerFilter === 'mine' ? 'Mine'
    : ($ownerFilter === 'unassigned' ? 'Unassigned' : ($teamById[(int)$ownerFilter] ?? 'Team'));
$openVisible = 0;
$sourceMix = [];
foreach ($rows as $row) {
    if (in_array($row['status'], crm_open_statuses(), true)) $openVisible++;
    $source = trim((string)($row['source'] ?? '')) ?: 'Not recorded';
    $sourceMix[$source] = ($sourceMix[$source] ?? 0) + 1;
}
arsort($sourceMix);
$childrenByFamily = [];
if ($rows || $futureRows) {
    $familyIds = array_map('intval', array_merge(array_column($rows, 'id'), array_column($futureRows, 'id')));
    $childStatement = db()->prepare('SELECT family_id, first_name, last_name, target_grade FROM inquiry_children WHERE family_id IN (' . implode(',', array_fill(0, count($familyIds), '?')) . ') ORDER BY id');
    $childStatement->execute($familyIds);
    foreach ($childStatement as $child) $childrenByFamily[(int)$child['family_id']][] = $child;
}

$pageTitle  = 'Admissions';
$wideLayout = true;
$bodyClass = 'page-admissions-board';
require __DIR__ . '/../includes/header.php';
?>

<div class="admissions-board-workspace">
    <div class="admissions-board-heading">
        <div><h1>Admissions</h1><p><?= count($rows) ?> <?= count($rows) === 1 ? 'family' : 'families' ?> shown · <?= e($followupScope) ?> · <?= $stageScope === 'all' ? 'all stages' : 'open applications' ?><?= $q !== '' ? ' · filtered by search' : '' ?><?= $futureRows ? ' · ' . count($futureRows) . ' future intake below' : '' ?> · raw leads are in the Lead list</p></div>
        <div class="admissions-board-actions"><nav class="admissions-board-views" aria-label="Admissions views"><a href="/crm/index.php" aria-current="page">Board</a><a href="/crm/leads.php">Lead list</a><a href="/crm/calendar.php">Calendar</a><a href="/crm/dashboard.php">Reports</a></nav><a class="btn btn-primary" href="/crm/edit.php">+ New inquiry</a></div>
    </div>

    <div class="admissions-board-toolbar">
        <details class="admissions-board-filters"<?= $q !== '' ? ' open' : '' ?>>
            <summary>Filters <span><?= e($followupScope) ?> · <?= $stageScope === 'all' ? 'All stages' : 'Open only' ?><?= $q !== '' ? ' · ' . e($q) : '' ?></span></summary>
            <div class="crm-pipe-filter">
                <form method="get" class="crm-pipe-search" role="search"><?php if ($hasOwnerParam): ?><input type="hidden" name="owner" value="<?= e($ownerFilter) ?>"><?php endif; ?><?php if ($stageScope === 'all'): ?><input type="hidden" name="stages" value="all"><?php endif; ?><label for="crm-q">Search inquiries</label><input id="crm-q" type="search" name="q" value="<?= e($q) ?>" placeholder="Name, phone, child, tag, source or stage…" autocomplete="off"><button class="btn" type="submit">Search</button><?php if ($q !== ''): ?><a class="btn btn-ghost" href="<?= e('/crm/index.php?' . http_build_query(['owner' => $ownerFilter] + ($stageScope === 'all' ? ['stages' => 'all'] : []))) ?>">Clear</a><?php endif; ?></form>
                <?php if ($q !== ''): ?><p class="crm-pipe-hint"><?= count($rows) ?> matches for “<?= e($q) ?>”<?php if ($ownerFilter === 'all'): ?> · searched the whole team<?php endif; ?>. All search words must match.</p><?php endif; ?>
                <nav class="crm-pipe-chips" aria-label="Owner filter">
                    <?php foreach (['mine'=>'Mine','all'=>'Team','unassigned'=>'Unassigned'] as $ownerKey=>$ownerLabel): ?><a class="crm-pipe-chip<?= $ownerFilter === $ownerKey ? ' on' : '' ?>" href="<?= e($filterUrl($ownerKey)) ?>"<?= $ownerFilter === $ownerKey ? ' aria-current="true"' : '' ?>><?= e($ownerLabel) ?> <span class="pill"><?= (int)$ownerCounts[$ownerKey] ?></span></a><?php endforeach; ?>
                </nav>
                <nav class="crm-pipe-chips" aria-label="Stage filter">
                    <?php foreach (['open'=>'Open applications','all'=>'Include enrolled & lost'] as $stageKey=>$stageLabel): ?><a class="crm-pipe-chip<?= $stageScope === $stageKey ? ' on' : '' ?>" href="<?= e($filterUrl($ownerFilter, $stageKey)) ?>"<?= $stageScope === $stageKey ? ' aria-current="true"' : '' ?>><?= e($stageLabel) ?></a><?php endforeach; ?>
                </nav>
                <form method="get" class="admissions-owner-filter"><input type="hidden" name="q" value="<?= e($q) ?>"><?php if ($stageScope === 'all'): ?><input type="hidden" name="stages" value="all"><?php endif; ?><label for="crm-owner">Owner</label><select class="crm-pipe-owner-select" id="crm-owner" name="owner"><option value="mine"<?= $ownerFilter === 'mine' ? ' selected' : '' ?>>My inquiries</option><option value="all"<?= $ownerFilter === 'all' ? ' selected' : '' ?>>Whole team</option><option value="unassigned"<?= $ownerFilter === 'unassigned' ? ' selected' : '' ?>>Unassigned</option><?php foreach ($team as $tu): $tid=(int)$tu['id']; if($tid===$userId)continue; ?><option value="<?= $tid ?>"<?= $ownerFilter === (string)$tid ? ' selected' : '' ?>><?= e($tu['name']) ?></option><?php endforeach; ?></select><button class="btn" type="submit">Apply owner</button></form>
                <p class="crm-pipe-hint">The board opens on the whole team's open applications. Owner totals cover the stages shown, before search. Families tagged “<?= e(CRM_TEACHER_APPLICATION_TAG) ?>” are left out<?php if ($teacherAppCount): ?> (<a href="<?= e('/crm/index.php?' . http_build_query(['owner' => 'all', 'stages' => 'all', 'q' => CRM_TEACHER_APPLICATION_TAG])) ?>"><?= $teacherAppCount ?> to see</a>)<?php endif; ?>.</p>
            </div>
        </details>
        <details class="admissions-board-tools"><summary>More tools</summary><nav aria-label="Admissions tools"><a href="/crm/today.php">Today's calls</a><a href="/crm/bot_chats.php">Bot chats</a><a href="/crm/funnel.php">Funnel report</a><a href="/crm/campaigns.php">Campaigns</a><a href="/crm/tags.php">Tags</a><?php if ($user['role'] === 'admin'): ?><a href="/crm/stages.php">Stages</a><a href="/crm/probability_rules.php">Probability rules</a><a href="/crm/wa_templates.php">WhatsApp templates</a><a href="/crm/audit.php">Audit log</a><?php if (is_readable(__DIR__ . '/../sql/odoo_dump/leads.csv')): ?><a href="/crm/import_odoo.php">Import Odoo</a><?php endif; ?><?php endif; ?></nav></details>
    </div>

    <div class="admissions-board-kpis" aria-label="Admissions summary">
        <div><span>Open in this view</span><strong><?= $openVisible ?></strong><small>Owner and search filters applied</small></div>
        <div><span>Follow-ups through <?= e(date('j M', strtotime('+7 days'))) ?></span><strong><?= $dueFollowupsTotal ?></strong><small><?= e($followupScope) ?> · includes overdue and raw leads · ignores search</small></div>
        <a href="/crm/leads.php"><span>Raw leads</span><strong><?= $leadCount ?></strong><small>Team total · open the Lead list</small></a>
    </div>

    <?php if (!$rows): ?>
    <div class="admissions-board-empty"><h2>No inquiries in this view</h2><p>Change the owner or search filter to see other families, or add a new inquiry.</p><a class="btn" href="/crm/index.php?owner=all&amp;stages=all">View every stage for the team</a></div>
    <?php else: ?>
    <p class="admissions-board-help" id="admissions-board-help">Scroll across for every stage. Open a card's actions to change its stage or owner.</p>
    <div class="crm-board" tabindex="0" role="region" aria-label="Admissions stages" aria-describedby="admissions-board-help" data-csrf="<?= e(csrf_token()) ?>" data-lost-reasons="<?= e(json_encode(crm_lost_reasons(), JSON_UNESCAPED_UNICODE)) ?>">
        <?php foreach ($boardStatuses as $code => $meta): $cards = $byStatus[$code]; ?>
        <section class="crm-col crm-col-<?= e($code) ?>" id="col-<?= e($code) ?>" data-status="<?= e($code) ?>">
            <header class="crm-col-head"><span class="admissions-stage-dot<?= !$meta['open'] ? ' is-closed' : '' ?>" aria-hidden="true"></span><h2><?= e($meta['label']) ?></h2><span class="pill"><?= count($cards) ?></span><a class="crm-col-add" href="/crm/edit.php?status=<?= e($code) ?>" title="Add inquiry to <?= e($meta['label']) ?>" aria-label="Add inquiry to <?= e($meta['label']) ?>">+</a></header>
            <ul class="crm-col-list" data-status="<?= e($code) ?>" role="list">
                <?php foreach ($cards as $r): $familyId = (int)$r['id']; $kids = $childrenByFamily[$familyId] ?? []; $fee = $r['expected_fee'] !== null ? $money((float)$r['expected_fee']) : null; $prob = (int)$r['probability']; ?>
                <li class="crm-card-li" data-inquiry-id="<?= $familyId ?>">
                    <article class="crm-card">
                        <div class="crm-card-name"><a href="/crm/view.php?id=<?= $familyId ?>"><?= e($r['primary_name']) ?></a><?php if (($r['priority'] ?? 'normal') !== 'normal'): ?><span class="admissions-priority admissions-priority-<?= e($r['priority']) ?>"><?= e(crm_priority_label($r['priority'])) ?></span><?php endif; ?></div>
                        <div class="admissions-card-children"><?php if ($kids): ?><?php foreach (array_slice($kids,0,2) as $child): ?><p><?= e(trim($child['first_name'].' '.$child['last_name']) ?: 'Child name not recorded') ?><?= trim((string)$child['target_grade']) !== '' ? ' · ' . e($child['target_grade']) : '' ?></p><?php endforeach; ?><?php if (count($kids)>2): ?><small>+<?= count($kids)-2 ?> more children</small><?php endif; ?><?php else: ?><p>No child details yet</p><?php endif; ?></div>
                        <div class="admissions-card-next"><span class="admissions-source"><?= e(trim((string)$r['source']) ?: 'Source not recorded') ?></span><?php if ($r['next_followup']): ?><span>Follow-up <?= e(date('j M · g:ia', strtotime($r['next_followup']))) ?></span><?php endif; ?></div>
                        <?php if ($r['status'] === 'lost' && !empty($r['lost_reason'])): ?><p class="admissions-card-lost">Lost: <?= e(crm_lost_reason_label($r['lost_reason'])) ?></p><?php endif; ?>
                        <details class="admissions-card-actions"><summary>Actions <span><?= e($r['owner_name'] ?: 'Unassigned') ?></span></summary>
                            <div class="admissions-card-action-body">
                                <?php if (!empty($r['primary_phone'])): ?><div class="crm-card-phone"><?= crm_phone_actions($r['primary_phone'], $familyId, $waVarsByFam[$familyId] ?? []) ?></div><?php endif; ?>
                                <?= crm_tag_pills($tagsByFam[$familyId] ?? []) ?>
                                <?php if (!empty($r['campaign_name'])): ?><p class="admissions-card-detail">Campaign: <?= e($r['campaign_name']) ?></p><?php endif; ?>
                                <p class="admissions-card-detail"><?= $fee !== null ? e($fee) . '/month expected' : 'Expected fee not recorded' ?> · <?= $prob ?>% probability</p>
                                <div class="crm-card-move"><label>Move to stage<select class="crm-card-status-select" aria-label="Move <?= e($r['primary_name']) ?> to another stage" data-current="<?= e($code) ?>"><option value="">Choose stage…</option><?php foreach (crm_pipeline_statuses() as $sc=>$sm): ?><option value="<?= e($sc) ?>"<?= $sc===$code?' hidden':'' ?>><?= e($sm['label']) ?></option><?php endforeach; ?></select></label><label>Reassign owner<select class="crm-card-owner-select" aria-label="Reassign owner of <?= e($r['primary_name']) ?>" data-current="<?= (int)($r['owner_id']??0) ?>"><option value="">Choose owner…</option><option value="0"<?= (int)($r['owner_id']??0)===0?' hidden':'' ?>>Unassigned</option><?php foreach ($team as $tu): $tid=(int)$tu['id']; ?><option value="<?= $tid ?>"<?= $tid===(int)($r['owner_id']??0)?' hidden':'' ?>><?= e($tu['name']) ?></option><?php endforeach; ?></select></label></div>
                                <a class="admissions-card-record" href="/crm/view.php?id=<?= $familyId ?>">Open inquiry and history →</a>
                                <noscript><p class="admissions-card-detail">Open the inquiry to update its stage or owner.</p></noscript>
                            </div>
                        </details>
                    </article>
                </li>
                <?php endforeach; ?>
            </ul>
            <p class="crm-col-empty"<?= $cards ? ' hidden' : '' ?>>No inquiries in this stage.</p>
        </section>
        <?php endforeach; ?>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>
    <script src="/assets/js/crm-board.js?v=<?= e((string)@filemtime(__DIR__ . '/../assets/js/crm-board.js')) ?>"></script>
    <?php endif; ?>

    <?php if ($futureRows): ?>
    <section class="admissions-future" aria-labelledby="admissions-future-title">
        <h2 id="admissions-future-title">Future intake <span class="pill"><?= count($futureRows) ?></span></h2>
        <p class="admissions-board-help">Families in the Future intake stage, and open applications whose expected start is still ahead. Each one moves onto the board on its expected start date; set the date on the inquiry for those without one.</p>
        <?php $futureByMonth = []; foreach ($futureRows as $fr) $futureByMonth[$fr['expected_start'] ? date('F Y', strtotime($fr['expected_start'])) : 'No start date yet'][] = $fr; ?>
        <?php foreach ($futureByMonth as $month => $monthRows): ?>
        <h3><?= e($month) ?> <span class="pill"><?= count($monthRows) ?></span></h3>
        <ul class="admissions-future-list" role="list">
            <?php foreach ($monthRows as $fr): $fid = (int)$fr['id']; $fkids = $childrenByFamily[$fid] ?? []; ?>
            <li><a href="/crm/view.php?id=<?= $fid ?>"><?= e($fr['primary_name']) ?></a>
                <span><?= e(crm_statuses()[$fr['status']]['label'] ?? $fr['status']) ?><?php if ($fr['expected_start']): ?> · starts <?= e(date('j M Y', strtotime($fr['expected_start']))) ?><?php endif; ?><?php if ($fkids): ?> · <?= e(implode(', ', array_map(fn($k) => trim($k['first_name'] . ' ' . $k['last_name']) . (trim((string)$k['target_grade']) !== '' ? ' (' . $k['target_grade'] . ')' : ''), $fkids))) ?><?php endif; ?> · <?= e($fr['owner_name'] ?: 'Unassigned') ?></span></li>
            <?php endforeach; ?>
        </ul>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <div class="admissions-board-insights">
        <section class="admissions-insight admissions-source-mix"><h2>Where these inquiries came from</h2><p>Source mix for <?= count($rows) ?> visible pipeline <?= count($rows)===1?'family':'families' ?>.</p>
            <?php if ($sourceMix): ?><div class="admissions-source-bar" aria-hidden="true"><?php foreach ($sourceMix as $source=>$count): ?><span style="flex:<?= $count ?>"></span><?php endforeach; ?></div><ul><?php foreach ($sourceMix as $source=>$count): ?><li><strong><?= e($source) ?></strong><span><?= $count ?> · <?= (int)round($count*100/count($rows)) ?>%</span></li><?php endforeach; ?></ul><?php else: ?><p>No source data in this view.</p><?php endif; ?>
        </section>
        <section class="admissions-insight admissions-projection"><h2>Monthly revenue projection</h2><p class="admissions-insight-value"><?= e($money((float)$projection['weighted'])) ?></p><p>Probability-weighted across <?= (int)$projection['count'] ?> open records with expected fees.</p><dl><div><dt>If all those records convert</dt><dd><?= e($money((float)$projection['pipeline'])) ?>/month</dd></div></dl><p class="admissions-insight-scope">Whole team, including raw leads. Owner and search filters do not apply.</p></section>
        <section class="admissions-insight admissions-followups"><div class="admissions-insight-heading"><h2>Follow-ups due</h2><a href="/crm/today.php">Today’s calls</a></div><p><?= e($followupScope) ?> · overdue and through <?= e(date('j M',strtotime('+7 days'))) ?>. Includes raw leads; search does not apply.</p>
            <?php if ($dueFollowups): ?><ul class="followup-list"><?php foreach ($dueFollowups as $followup): ?><li><a href="/crm/view.php?id=<?= (int)$followup['family_id'] ?>"><?= e($followup['primary_name']) ?></a><span><?= e(crm_touchpoint_kinds()[$followup['kind']]??$followup['kind']) ?> · <?= e(date('j M · g:ia',strtotime($followup['follow_up_at']))) ?><?php if ($followup['owner_id'] && isset($teamById[(int)$followup['owner_id']])): ?> · <?= e($teamById[(int)$followup['owner_id']]) ?><?php endif; ?></span></li><?php endforeach; ?></ul><?php if ($dueFollowupsTotal>count($dueFollowups)): ?><p>Showing <?= count($dueFollowups) ?> of <?= $dueFollowupsTotal ?> follow-ups.</p><?php endif; ?><?php else: ?><p>No follow-ups due in this owner view.</p><?php endif; ?>
        </section>
    </div>
</div>
<?php if ($waTemplates): ?>
<script id="wa-templates" type="application/json"><?= json_encode($waTemplates, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<script src="/assets/js/crm-wa-templates.js?v=<?= e((string)@filemtime(__DIR__ . '/../assets/js/crm-wa-templates.js')) ?>"></script>
<?php endif; ?>
<script src="/assets/js/crm-phone-log.js?v=<?= e((string)@filemtime(__DIR__ . '/../assets/js/crm-phone-log.js')) ?>"></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
