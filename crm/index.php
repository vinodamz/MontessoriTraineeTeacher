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
// Default to open applications only: closed stages (Enrolled, Lost) and the
// "Teacher enquiry" stage (job applicants, not admissions) are one click
// away with ?stages=all.
$stageScope = ($_GET['stages'] ?? '') === 'all' ? 'all' : 'open';
$boardStatuses = $stageScope === 'all'
    ? crm_pipeline_statuses()
    : array_filter(crm_pipeline_statuses(), fn($m, $code) => $m['open'] && $code !== CRM_TEACHER_ENQUIRY_STAGE, ARRAY_FILTER_USE_BOTH);
$stageWhere = $stageScope === 'all'
    ? ''
    : " AND f.status IN ('" . implode("','", array_keys($boardStatuses)) . "')";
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
    $tst = db()->prepare("SELECT COUNT(*) FROM inquiry_families WHERE status = ?");
    $tst->execute([CRM_TEACHER_ENQUIRY_STAGE]);
    $teacherAppCount = (int)$tst->fetchColumn();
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


// Counts for the owner-filter chips so users see how many they own at a glance.
$ownerCounts = [];
try {
    $cstmt = db()->query("
        SELECT
            SUM(owner_id = $userId)               AS mine,
            SUM(owner_id IS NULL)                 AS unassigned,
            COUNT(*)                              AS total
        FROM inquiry_families f
        WHERE f.status <> 'lead' $stageWhere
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

$scopeLabel = $ownerFilter === 'mine' ? 'Mine'
    : ($ownerFilter === 'unassigned' ? 'Unassigned' : ($teamById[(int)$ownerFilter] ?? 'Everyone'));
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

<div class="admissions-board-workspace adm-board">
    <div class="admissions-board-heading">
        <div><h1>Admissions</h1><p><?= count($rows) ?> <?= count($rows) === 1 ? 'family' : 'families' ?> · <?= $stageScope === 'all' ? 'every stage' : 'open applications' ?><?= $q !== '' ? ' matching “' . e($q) . '”' : '' ?></p></div>
        <div class="admissions-board-actions"><?= crm_views_nav('board') ?><a class="btn btn-primary" href="/crm/edit.php">+ New inquiry</a></div>
    </div>

    <div class="adm-board-bar">
        <form method="get" class="adm-board-search" role="search">
            <?php if ($hasOwnerParam): ?><input type="hidden" name="owner" value="<?= e($ownerFilter) ?>"><?php endif; ?>
            <?php if ($stageScope === 'all'): ?><input type="hidden" name="stages" value="all"><?php endif; ?>
            <label class="sr-only" for="crm-q">Find a family</label>
            <input id="crm-q" type="search" name="q" value="<?= e($q) ?>" placeholder="Find a family: name, phone, child" autocomplete="off">
            <?php if ($q !== ''): ?><a class="btn btn-ghost" href="<?= e($filterUrl($ownerFilter)) ?>" onclick="this.href=this.href.replace(/([?&])q=[^&]*&?/,'$1')">Clear</a><?php endif; ?>
        </form>
        <nav class="adm-board-chips" aria-label="Whose families">
            <?php foreach (['all' => 'Everyone', 'mine' => 'Mine', 'unassigned' => 'Unassigned'] as $ownerKey => $ownerLabel): ?><a class="adm-chip<?= $ownerFilter === $ownerKey ? ' on' : '' ?>" href="<?= e($filterUrl($ownerKey)) ?>"<?= $ownerFilter === $ownerKey ? ' aria-current="true"' : '' ?>><?= e($ownerLabel) ?> <span><?= (int)$ownerCounts[$ownerKey] ?></span></a><?php endforeach; ?>
            <?php if (!isset(['all' => 1, 'mine' => 1, 'unassigned' => 1][$ownerFilter])): ?><span class="adm-chip on"><?= e($scopeLabel) ?></span><?php endif; ?>
            <a class="adm-chip adm-chip-toggle" href="<?= e($filterUrl($ownerFilter, $stageScope === 'all' ? 'open' : 'all')) ?>"><?= $stageScope === 'all' ? 'Hide joined & lost' : 'Show joined & lost' ?></a>
        </nav>
    </div>

    <?php if (!$rows): ?>
    <div class="admissions-board-empty"><h2>No families here</h2><p><?= $q !== '' ? 'Nobody matches that search.' : 'Nothing in this view yet.' ?></p><a class="btn" href="/crm/index.php?owner=all&amp;stages=all">Show everyone, every stage</a></div>
    <?php else: ?>
    <div class="crm-board" tabindex="0" role="region" aria-label="Admissions stages" data-csrf="<?= e(csrf_token()) ?>" data-lost-reasons="<?= e(json_encode(crm_lost_reasons(), JSON_UNESCAPED_UNICODE)) ?>">
        <?php foreach ($boardStatuses as $code => $meta): $cards = $byStatus[$code]; ?>
        <section class="crm-col crm-col-<?= e($code) ?><?= $cards ? '' : ' is-empty' ?>" id="col-<?= e($code) ?>" data-status="<?= e($code) ?>">
            <header class="crm-col-head"><span class="admissions-stage-dot<?= !$meta['open'] ? ' is-closed' : '' ?>" aria-hidden="true"></span><h2><?= e($meta['label']) ?></h2><span class="pill"><?= count($cards) ?></span></header>
            <ul class="crm-col-list" data-status="<?= e($code) ?>" role="list">
                <?php foreach ($cards as $r): $familyId = (int)$r['id']; $kids = $childrenByFamily[$familyId] ?? []; $fu = $r['next_followup'] ? strtotime($r['next_followup']) : null; ?>
                <li class="crm-card-li" data-inquiry-id="<?= $familyId ?>">
                    <article class="crm-card adm-card-simple">
                        <div class="crm-card-name"><a href="/crm/view.php?id=<?= $familyId ?>"><?= e($r['primary_name']) ?></a><?php if (in_array($r['priority'] ?? 'normal', ['urgent', 'high'], true)): ?><span class="admissions-priority admissions-priority-<?= e($r['priority']) ?>">Hot</span><?php endif; ?></div>
                        <p class="adm-card-kid"><?php if ($kids): $k = $kids[0]; ?><?= e(trim($k['first_name'] . ' ' . $k['last_name']) ?: 'Child') ?><?= trim((string)$k['target_grade']) !== '' ? ' · ' . e($k['target_grade']) : '' ?><?= count($kids) > 1 ? ' +' . (count($kids) - 1) : '' ?><?php else: ?>No child details yet<?php endif; ?></p>
                        <p class="adm-card-next"><?php if ($fu): ?><span class="<?= $fu < strtotime('tomorrow') ? 'is-due' : '' ?>"><?= $fu < strtotime('tomorrow') ? 'Call today' : 'Call ' . e(date('D j M', $fu)) ?></span><?php elseif ($r['status'] === 'lost' && !empty($r['lost_reason'])): ?><span><?= e(crm_lost_reason_label($r['lost_reason'])) ?></span><?php else: ?><span class="adm-card-src"><?= e(trim((string)$r['source']) ?: '') ?></span><?php endif; ?><span class="adm-card-owner"><?= e($r['owner_name'] ?: 'Unassigned') ?></span></p>
                        <div class="adm-card-btns">
                            <?= crm_phone_actions($r['primary_phone'] ?? '', $familyId, $waVarsByFam[$familyId] ?? []) ?>
                            <details class="admissions-card-actions adm-card-move"><summary>Move</summary>
                                <div class="admissions-card-action-body">
                                    <div class="crm-card-move"><label>Stage<select class="crm-card-status-select" aria-label="Move <?= e($r['primary_name']) ?> to another stage" data-current="<?= e($code) ?>"><option value="">Choose stage…</option><?php foreach (crm_pipeline_statuses() as $sc => $sm): ?><option value="<?= e($sc) ?>"<?= $sc === $code ? ' hidden' : '' ?>><?= e($sm['label']) ?></option><?php endforeach; ?></select></label><label>Owner<select class="crm-card-owner-select" aria-label="Reassign owner of <?= e($r['primary_name']) ?>" data-current="<?= (int)($r['owner_id'] ?? 0) ?>"><option value="">Choose owner…</option><option value="0"<?= (int)($r['owner_id'] ?? 0) === 0 ? ' hidden' : '' ?>>Unassigned</option><?php foreach ($team as $tu): $tid = (int)$tu['id']; ?><option value="<?= $tid ?>"<?= $tid === (int)($r['owner_id'] ?? 0) ? ' hidden' : '' ?>><?= e($tu['name']) ?></option><?php endforeach; ?></select></label></div>
                                    <noscript><p class="admissions-card-detail">Open the family to change its stage or owner.</p></noscript>
                                </div>
                            </details>
                        </div>
                    </article>
                </li>
                <?php endforeach; ?>
            </ul>
            <p class="crm-col-empty"<?= $cards ? ' hidden' : '' ?>>Nobody here</p>
        </section>
        <?php endforeach; ?>
    </div>
    <p class="adm-board-tip">Drag a card to another stage, or tap Move.<?php if ($stageScope !== 'all' && $teacherAppCount): ?> Teacher job enquiries (<?= $teacherAppCount ?>) are hidden; <a href="<?= e($filterUrl($ownerFilter, 'all')) ?>#col-<?= e(CRM_TEACHER_ENQUIRY_STAGE) ?>">show them</a>.<?php endif; ?></p>
    <script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>
    <script src="/assets/js/crm-board.js?v=<?= e((string)@filemtime(__DIR__ . '/../assets/js/crm-board.js')) ?>"></script>
    <?php endif; ?>

    <?php if ($futureRows): ?>
    <details class="admissions-future" id="future-intake">
        <summary><h2>Future intake <span class="pill"><?= count($futureRows) ?></span></h2><span class="adm-sub">Families starting later. Each one moves onto the board on its start date.</span></summary>
        <?php $futureByMonth = []; foreach ($futureRows as $fr) $futureByMonth[$fr['expected_start'] ? date('F Y', strtotime($fr['expected_start'])) : 'No start date yet'][] = $fr; ?>
        <?php foreach ($futureByMonth as $month => $monthRows): ?>
        <h3><?= e($month) ?> <span class="pill"><?= count($monthRows) ?></span></h3>
        <ul class="admissions-future-list" role="list">
            <?php foreach ($monthRows as $fr): $fid = (int)$fr['id']; $fkids = $childrenByFamily[$fid] ?? []; ?>
            <li><a href="/crm/view.php?id=<?= $fid ?>"><?= e($fr['primary_name']) ?></a>
                <span><?= e(crm_statuses()[$fr['status']]['label'] ?? $fr['status']) ?><?php if ($fr['expected_start']): ?> · starts <?= e(date('j M Y', strtotime($fr['expected_start']))) ?><?php endif; ?><?php if ($fkids): ?> · <?= e(implode(', ', array_map(fn($k) => trim($k['first_name'] . ' ' . $k['last_name']) . (trim((string)$k['target_grade']) !== '' ? ' (' . $k['target_grade'] . ')' : ''), $fkids))) ?><?php endif; ?></span></li>
            <?php endforeach; ?>
        </ul>
        <?php endforeach; ?>
    </details>
    <?php endif; ?>
</div>
<?php if ($waTemplates): ?>
<script id="wa-templates" type="application/json"><?= json_encode($waTemplates, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<script src="/assets/js/crm-wa-templates.js?v=<?= e((string)@filemtime(__DIR__ . '/../assets/js/crm-wa-templates.js')) ?>"></script>
<?php endif; ?>
<script src="/assets/js/crm-phone-log.js?v=<?= e((string)@filemtime(__DIR__ . '/../assets/js/crm-phone-log.js')) ?>"></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
