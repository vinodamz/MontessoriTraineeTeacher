<?php
/**
 * materials/daily.php — today's material walk (daily, not monthly).
 *
 * Assigned as a duty (action_key=materials_check): the person opens this
 * page from My duties. UNIQUE (material_id, check_date) means a new day
 * has zero rows — a clean sheet — while yesterday stays in history.
 *
 *   GET                 today's list
 *   POST op=bulk_mark   no-JS save
 *   POST op=bulk_good   mark remaining Good
 *   POST op=ajax_mark   one-row autosave
 *   POST op=ajax_media  photo / video / voice memo
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/materials.php';
require_once __DIR__ . '/../includes/duties.php';

$user  = mm_require_daily_check();
$today = date('Y-m-d');
$canMonthly = user_has_module($user, 'materials');
$isAdmin = ($user['role'] ?? '') === 'admin';

function mm_daily_json_fail(int $code, string $error): void
{
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $error]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(413);
        echo json_encode(['ok' => false, 'error' => 'file too large for the server (limit ' . ini_get('post_max_size') . ') — record a shorter video']);
        exit;
    }
    csrf_check();
    $op = $_POST['op'] ?? '';

    if ($op === 'ajax_mark') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $mid  = (int)($_POST['material_id'] ?? 0);
            $code = (string)($_POST['condition_code'] ?? '');
            if ($mid <= 0 || !isset(mm_conditions()[$code])) {
                mm_daily_json_fail(400, 'pick a condition first');
            }
            $notes = array_key_exists('notes', $_POST) ? trim((string)$_POST['notes']) : '';
            $checkId = mm_daily_save_check($mid, $today, $code, $notes, (int)$user['id']);
            mm_daily_sync_duties((int)$user['id'], $today);
            $mediaN = 0;
            try {
                $mediaN = (int)db()->query("SELECT COUNT(*) FROM mm_daily_media WHERE check_id = " . (int)$checkId)->fetchColumn();
            } catch (Throwable $e) {}
            $sum = mm_daily_summary($today);
            echo json_encode([
                'ok'      => true,
                'check_id'=> $checkId,
                'label'   => mm_condition_label($code),
                'tone'    => mm_condition_tone($code),
                'media'   => $mediaN,
                'by'      => (string)$user['name'],
                'at'      => date('g:ia'),
                'pending' => (int)$sum['pending'],
                'checked' => (int)$sum['checked'],
                'total'   => (int)$sum['total_active'],
            ], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            mm_daily_json_fail(500, $e->getMessage());
        }
        exit;
    }

    if ($op === 'ajax_media') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $mid = (int)($_POST['material_id'] ?? 0);
            $chk = db()->prepare("SELECT id FROM mm_daily_checks WHERE material_id = :m AND check_date = :d");
            $chk->execute([':m' => $mid, ':d' => $today]);
            $checkId = (int)$chk->fetchColumn();
            if ($checkId <= 0) {
                mm_daily_json_fail(400, 'mark a condition first, then attach the photo');
            }
            $id = mm_daily_media_store($_FILES['media'] ?? [], $checkId, (int)$user['id']);
            if ($id === null) mm_daily_json_fail(400, 'no file received');
            $kind = db()->query("SELECT kind FROM mm_daily_media WHERE id = " . (int)$id)->fetchColumn();
            echo json_encode(['ok' => true, 'media_id' => $id, 'kind' => $kind, 'url' => '/materials/media.php?id=' . $id . '&daily=1']);
        } catch (Throwable $e) {
            mm_daily_json_fail(400, $e->getMessage());
        }
        exit;
    }

    if ($op === 'bulk_mark') {
        $existing = mm_daily_existing($today);
        $conds  = $_POST['cond']  ?? [];
        $notes  = $_POST['notes'] ?? [];
        $saved  = 0;
        foreach ($conds as $mid => $code) {
            $mid  = (int)$mid;
            $code = trim((string)$code);
            if ($mid <= 0 || $code === '' || !isset(mm_conditions()[$code])) continue;
            $note = trim((string)($notes[$mid] ?? ''));
            $prev = $existing[$mid] ?? null;
            if ($prev !== null && $prev['condition_code'] === $code && (string)$prev['notes'] === $note) {
                continue;
            }
            mm_daily_save_check($mid, $today, $code, $note, (int)$user['id']);
            $saved++;
        }
        mm_daily_sync_duties((int)$user['id'], $today);
        flash_set('ok', $saved > 0 ? "Saved $saved material" . ($saved === 1 ? '' : 's') . " for today." : 'Nothing changed.');
        redirect('/materials/daily.php');
    }

    if ($op === 'bulk_good') {
        $scope  = trim((string)($_POST['scope'] ?? ''));
        $where  = "m.is_active = 1 AND NOT EXISTS (SELECT 1 FROM mm_daily_checks c WHERE c.material_id = m.id AND c.check_date = :d)";
        $params = [':d' => $today];
        if ($scope !== '') { $where .= ' AND m.location = :loc'; $params[':loc'] = $scope; }
        $st = db()->prepare("SELECT m.id FROM mm_materials m WHERE $where");
        $st->execute($params);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $mid) {
            mm_daily_save_check((int)$mid, $today, 'good', null, (int)$user['id']);
        }
        mm_daily_sync_duties((int)$user['id'], $today);
        $label = $scope !== '' ? $scope : 'all shelves';
        flash_set('ok', count($ids) . ' unmarked material' . (count($ids) === 1 ? '' : 's') . " in $label marked Good.");
        redirect('/materials/daily.php');
    }
}

$q   = trim((string)($_GET['q'] ?? ''));
$loc = trim((string)($_GET['loc'] ?? ''));

$where  = ['m.is_active = 1'];
$params = [':d' => $today];
if ($q !== '')   { $where[] = 'm.name LIKE :q';    $params[':q']   = '%' . $q . '%'; }
if ($loc !== '') { $where[] = 'm.location = :loc'; $params[':loc'] = $loc; }
$whereSql = implode(' AND ', $where);

$rows = db()->prepare("
    SELECT m.id, m.name, m.location, m.sort_order,
           c.id AS check_id, c.condition_code, c.notes, c.checked_at, u.name AS checked_by
    FROM mm_materials m
    LEFT JOIN mm_daily_checks c ON c.material_id = m.id AND c.check_date = :d
    LEFT JOIN users u ON u.id = c.checked_by_user_id
    WHERE $whereSql
    ORDER BY m.location, m.sort_order, m.name
");
$rows->execute($params);
$materials = $rows->fetchAll();

$byLoc = [];
foreach ($materials as $m) $byLoc[$m['location']][] = $m;

$locations = db()->query("SELECT location FROM mm_materials WHERE is_active = 1 GROUP BY location ORDER BY MIN(sort_order)")->fetchAll(PDO::FETCH_COLUMN);
$summary   = mm_daily_summary($today);
$mediaN    = mm_daily_media_counts($today);
$latest    = mm_daily_latest_media($today);
$TONE_BG   = ['ok' => '#dff1d3;color:#2d6526', 'warn' => '#fcebc6;color:#6c4612', 'bad' => '#fbdcd8;color:#8b1c14'];

$assigned = [];
if (duty_tables_ready()) {
    foreach (duty_templates(true) as $tpl) {
        if ((string)($tpl['action_key'] ?? '') !== MM_DAILY_DUTY_ACTION) continue;
        $names = [];
        $nameById = [];
        foreach (duty_people() as $p) $nameById[(int)$p['id']] = (string)$p['name'];
        foreach (duty_assignee_ids($tpl) as $uid) {
            if (isset($nameById[$uid])) $names[] = $nameById[$uid];
        }
        $assigned[] = [
            'id'    => (int)$tpl['id'],
            'title' => (string)$tpl['title'],
            'when'  => duty_schedule_label($tpl),
            'who'   => $names ? implode(', ', $names) : duty_audience_label((string)$tpl['audience']),
        ];
    }
}

$bodyClass = 'page-materials-check';
$pageTitle = 'Daily material check — ' . mm_daily_date_label($today);
require __DIR__ . '/../includes/header.php';
?>

<div class="material-daily">

<div class="page-head mm-page-head">
    <a class="mm-back" href="/today.php" aria-label="Back to Today"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg></a>
    <div>
        <h1>Materials check</h1>
        <p class="muted"><time datetime="<?= e($today) ?>"><?= e(date('D, j M')) ?></time> · <span id="mmProgress"><?= (int)$summary['checked'] ?>/<?= (int)$summary['total_active'] ?> checked today</span></p>
    </div>
</div>
<details class="mm-tools" id="mmTools">
    <summary><span><strong>Shelf, search and tools</strong><span class="mm-filter-summary"><?= e($loc !== '' ? $loc : 'All shelves') ?><?= $q !== '' ? ' · Search: ' . e($q) : '' ?></span></span><span aria-hidden="true">⌄</span></summary>
<form class="filters no-print" method="get" style="display:flex; gap:.5rem; flex-wrap:wrap; align-items:center; margin-bottom:1rem;">
    <input type="search" name="q" aria-label="Search materials" placeholder="Search material…" value="<?= e($q) ?>">
    <select name="loc" aria-label="Shelf">
        <option value="">All shelves</option>
        <?php foreach ($locations as $l): ?>
            <option value="<?= e($l) ?>" <?= $l === $loc ? 'selected' : '' ?>><?= e($l) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn">Filter</button>
    <a class="btn btn-ghost" href="daily.php">Reset</a>
</form>
    <nav class="head-actions" aria-label="Materials tools">
        <?php if ($isAdmin): ?>
            <a class="btn" href="/duties/admin.php?view=edit&amp;preset=materials_check">Assign someone</a>
        <?php endif; ?>
        <?php if ($canMonthly): ?>
            <a class="btn btn-ghost" href="daily_history.php">Audit history</a>
            <a class="btn btn-ghost" href="daily_trends.php">Trends</a>
            <a class="btn btn-ghost" href="index.php">Monthly board</a>
        <?php endif; ?>
        <a class="btn btn-ghost" href="/duties/index.php">My duties</a>
    </nav>
<details class="mm-overview"><summary>Overview and assignments</summary>
<?php if ($isAdmin): ?>
<div class="card" style="margin-bottom:1rem;">
    <?php if ($assigned): ?>
        <p style="margin:0 0 .4rem;"><strong>Who walks the shelves</strong></p>
        <ul style="margin:0;">
            <?php foreach ($assigned as $a): ?>
                <li>
                    <a href="/duties/admin.php?view=edit&amp;id=<?= (int)$a['id'] ?>"><?= e($a['title']) ?></a>
                    <span class="muted small"> · <?= e($a['when']) ?> · <?= e($a['who']) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="muted small" style="margin:.5rem 0 0;">Daily = new blank sheet every calendar day. Weekly = they see the task once a week, still opening today’s blank sheet.</p>
    <?php else: ?>
        <p style="margin:0;">Nobody is assigned yet. <a href="/duties/admin.php?view=edit&amp;preset=materials_check">Create a daily or weekly materials-check task</a> and pick the person. They do not need the Materials module — the task on My duties is enough.</p>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="mmd2-tiles">
    <div class="mmd2-tile"><span class="v" id="mmChecked"><?= (int)$summary['checked'] ?></span><span class="l">Checked today</span></div>
    <div class="mmd2-tile"><span class="v" id="mmPending"><?= (int)$summary['pending'] ?></span><span class="l">Not yet checked</span></div>
    <div class="mmd2-tile"><span class="v" style="color:#2d6526"><?= (int)($summary['by_tone']['ok'] ?? 0) ?></span><span class="l">Good condition</span></div>
    <div class="mmd2-tile"><span class="v" style="color:#6c4612"><?= (int)($summary['by_tone']['warn'] ?? 0) ?></span><span class="l">Needs attention</span></div>
    <div class="mmd2-tile"><span class="v" style="color:#8b1c14"><?= (int)($summary['by_tone']['bad'] ?? 0) ?></span><span class="l">Damaged / missing</span></div>
    <div class="mmd2-tile"><span class="v"><?= (int)$summary['notes_count'] ?></span><span class="l">Notes logged</span></div>
</div>

</details>
</details>

<?php if (!$materials): ?>
    <div class="empty"><p>No materials match. <a href="daily.php">Clear filters</a>.</p></div>
<?php else: ?>

<div class="mm-walk-toolbar" id="mmWalkToolbar" hidden>
    <div><strong id="mmWalkPosition">One material at a time</strong><span id="mmWalkProgressText" class="muted small"></span></div>
    <button class="btn" type="button" id="mmWalkToggle">Show full sheet</button>
    <progress id="mmWalkProgress" value="0" max="1" aria-label="Materials checked in this view"></progress>
</div>

<form method="post" id="bulkForm" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="op" value="bulk_mark">

    <?php foreach ($byLoc as $location => $items):
        $shelfMarked = 0;
        foreach ($items as $it) if ($it['condition_code'] !== null) $shelfMarked++;
    ?>
    <section class="card mm-shelf" style="margin-bottom:1rem;">
        <div class="card-head" style="display:flex; justify-content:space-between; align-items:center; gap:.6rem; flex-wrap:wrap;">
            <h2 style="margin:0;"><?= e($location) ?>
                <span class="muted small">· <?= $shelfMarked ?>/<?= count($items) ?> checked</span></h2>
            <?php if ($shelfMarked < count($items)): ?>
                <button class="btn btn-ghost small" type="submit" form="goodForm"
                        name="scope" value="<?= e($location) ?>"
                        title="Every material on this shelf with no mark today becomes Good."
                        onclick="return confirm('Mark all still-unchecked materials in <?= e(addslashes($location)) ?> as Good?')">
                    rest are Good ✓
                </button>
            <?php endif; ?>
        </div>
        <div class="mm-list">
            <?php foreach ($items as $m): $marked = $m['condition_code'] !== null;
                $mid = (int)$m['id'];
                $nMedia = (int)($mediaN[$mid] ?? 0);
                $photo = $latest[$mid]['photo'] ?? null;
                $video = $latest[$mid]['video'] ?? null;
            ?>
            <div class="mm-item" id="m<?= $mid ?>" data-id="<?= $mid ?>" data-saved="<?= e((string)$m['condition_code']) ?>" data-location="<?= e($location) ?>">
                <div class="mm-top">
                    <?php if ($photo): ?>
                        <a class="mm-thumb" href="/materials/media.php?id=<?= (int)$photo['id'] ?>&amp;daily=1" target="_blank" rel="noopener">
                            <img src="/materials/media.php?id=<?= (int)$photo['id'] ?>&amp;daily=1&amp;thumb=1" alt="" loading="lazy">
                        </a>
                    <?php elseif ($video): ?>
                        <span class="mm-thumb" title="Video attached">🎥</span>
                    <?php endif; ?>
                    <strong class="mm-name" tabindex="-1"><?= e($m['name']) ?></strong>
                    <span class="pill small mm-media-pill" <?= $nMedia > 0 ? '' : 'hidden' ?>>📎 <span class="mm-media-n"><?= $nMedia ?></span></span>
                    <span class="mm-status muted small">
                        <?php if ($marked): ?>
                            <span class="pill small" style="background:<?= $TONE_BG[mm_condition_tone($m['condition_code'])] ?? '#eee' ?>"><?= e(mm_condition_label($m['condition_code'])) ?></span>
                            ✓ <?= e($m['checked_by'] ?? 'Unknown') ?> · <?= e(date('g:ia', strtotime((string)$m['checked_at']))) ?>
                        <?php else: ?>
                            <span style="color:#b3261e">not checked today</span>
                        <?php endif; ?>
                    </span>
                </div>
                <div class="mm-quick-conditions" hidden>
                    <?php foreach (['good', 'minor', 'broken', 'missing'] as $quickCode): ?><button type="button" class="btn mm-condition-choice mm-condition-<?= e(mm_condition_tone($quickCode)) ?>" data-mm-condition="<?= e($quickCode) ?>" aria-pressed="<?= $m['condition_code'] === $quickCode ? 'true' : 'false' ?>"><?= e(mm_condition_label($quickCode)) ?></button><?php endforeach; ?>
                </div>
                <div class="mm-controls">
                    <select name="cond[<?= $mid ?>]" class="mm-cond" aria-label="Condition of <?= e($m['name']) ?>">
                        <option value="">— condition —</option>
                        <?php foreach (mm_conditions() as $code => $meta): ?>
                            <option value="<?= e($code) ?>" <?= $m['condition_code'] === $code ? 'selected' : '' ?>><?= e($meta['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <input type="text" class="mm-note" name="notes[<?= $mid ?>]" maxlength="500"
                           aria-label="Note for <?= e($m['name']) ?>" placeholder="Add a note (optional)" value="<?= e((string)($m['notes'] ?? '')) ?>">
                    <button type="button" class="btn btn-ghost mm-snap" data-kind="photo" aria-label="Add photo of <?= e($m['name']) ?>" title="Take a photo">Add photo</button>
                    <button type="button" class="btn btn-ghost mm-snap" data-kind="video" aria-label="Add video of <?= e($m['name']) ?>" title="Record a video">Video</button>
                    <input type="file" class="mm-cam mm-cam-photo" accept="image/*" capture="environment" hidden>
                    <input type="file" class="mm-cam mm-cam-video" accept="video/*" capture="environment" hidden>
                    <input type="file" class="mm-file" accept="image/*,video/*" hidden>
                    <button type="button" class="btn btn-ghost mm-gallery" aria-label="Upload media for <?= e($m['name']) ?>" title="Upload from gallery">Gallery</button>
                </div>
                <div class="mm-upmsg muted small"></div>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endforeach; ?>

    <div class="no-print mm-sheet-save" style="position:sticky; bottom:0; background:var(--card-bg, #fff); border-top:2px solid #ddd; padding:.6rem .8rem; display:flex; gap:.7rem; align-items:center; z-index:50;">
        <button class="btn btn-primary" type="submit">Save today's check</button>
        <span id="pendingCount" class="muted small">Use Save today's check to save your changes.</span>
        <span id="uploadCount" class="small" style="color:#2d6ba0;"></span>
    </div>
</form>

<form method="post" id="goodForm">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="op" value="bulk_good">
</form>

<script>window.MM_DAILY = { uploadLimit: <?= mm_effective_upload_limit() ?> };</script>
<script src="/assets/js/materials-daily.js?v=<?= e(asset_version()) ?>"></script>
<div class="mm-walk-navigation" id="mmWalkNavigation" hidden>
    <div class="mm-walk-upnext"><span class="mm-walk-eyebrow">Up next</span><div id="mmWalkUpcoming"></div></div>
    <p id="mmWalkMessage" class="muted small" role="status" aria-live="polite"></p>
    <div class="mm-walk-actions">
        <button class="btn" type="button" id="mmWalkPrevious">Previous</button>
        <button class="btn mm-rest-good" type="submit" form="goodForm" name="scope" id="mmWalkGood">Rest are good</button>
        <button class="btn btn-primary" type="button" id="mmWalkNext">Next item</button>
    </div>
    <p class="muted small" id="mmWalkScope"></p>
</div>
<script>
(() => {
    const form = document.getElementById('bulkForm');
    if (!form || !window.fetch || !window.MutationObserver) return;
    const items = Array.from(form.querySelectorAll('.mm-item'));
    if (!items.length) return;
    const shelves = Array.from(form.querySelectorAll('.mm-shelf'));
    const toolbar = document.getElementById('mmWalkToolbar');
    const navigation = document.getElementById('mmWalkNavigation');
    const toggle = document.getElementById('mmWalkToggle');
    const previous = document.getElementById('mmWalkPrevious');
    const next = document.getElementById('mmWalkNext');
    const good = document.getElementById('mmWalkGood');
    const message = document.getElementById('mmWalkMessage');
    const upcoming = document.getElementById('mmWalkUpcoming');
    let walking = true;
    let current = Math.max(0, items.findIndex(item => !item.dataset.saved));
    const state = item => JSON.stringify({c: item.querySelector('.mm-cond').value, t: item.querySelector('.mm-note').value});
    const confirmed = item => state(item) === item.dataset.lastSaved;
    function refresh() {
        const checked = items.filter(item => item.dataset.saved !== '').length;
        document.getElementById('mmWalkProgress').max = items.length;
        document.getElementById('mmWalkProgress').value = checked;
        document.getElementById('mmWalkProgressText').textContent = checked + ' of ' + items.length + ' checked in this view';
        items.forEach(item => item.querySelectorAll('[data-mm-condition]').forEach(button => {
            button.setAttribute('aria-pressed', String(button.dataset.mmCondition === item.querySelector('.mm-cond').value));
        }));
    }
    function show(focus = false) {
        form.classList.toggle('mm-walking', walking);
        items.forEach((item, index) => {
            item.hidden = walking && index !== current;
            item.querySelector('.mm-quick-conditions').hidden = !walking;
        });
        shelves.forEach(shelf => { shelf.hidden = walking && !shelf.contains(items[current]); });
        navigation.hidden = !walking;
        toggle.textContent = walking ? 'Show full sheet' : 'Check one at a time';
        document.getElementById('mmWalkPosition').textContent = walking ? 'Material ' + (current + 1) + ' of ' + items.length : 'Full materials sheet';
        previous.disabled = current === 0;
        next.textContent = current === items.length - 1 ? 'Review sheet' : 'Next item';
        good.value = items[current].dataset.location;
        document.getElementById('mmWalkScope').textContent = 'Rest are good marks every unchecked material on ' + (good.value || 'all shelves') + ', including any hidden by search.';
        upcoming.replaceChildren();
        items.slice(current + 1, current + 4).forEach((item, offset) => {
            const button = document.createElement('button');
            button.type = 'button'; button.className = 'btn';
            button.textContent = item.querySelector('.mm-name').textContent;
            button.addEventListener('click', () => move(current + offset + 1));
            upcoming.append(button);
        });
        if (!upcoming.children.length) upcoming.textContent = 'Last material in this view';
        refresh();
        if (focus) items[current].querySelector('.mm-name').focus();
    }
    function move(index) {
        if (!confirmed(items[current])) {
            message.textContent = 'Wait for this change to save before moving on. If it failed, use Retry on this item.';
            return;
        }
        message.textContent = '';
        current = index; show(true);
    }
    items.forEach(item => item.querySelectorAll('[data-mm-condition]').forEach(button => button.addEventListener('click', () => {
        const select = item.querySelector('.mm-cond');
        select.value = button.dataset.mmCondition;
        select.dispatchEvent(new Event('change', {bubbles: true}));
        refresh();
    })));
    previous.addEventListener('click', () => move(Math.max(0, current - 1)));
    next.addEventListener('click', () => {
        if (current < items.length - 1) move(current + 1);
        else { walking = false; show(); }
    });
    toggle.addEventListener('click', () => { walking = !walking; show(); });
    good.addEventListener('click', event => {
        if (items.some(item => !confirmed(item))) {
            event.preventDefault();
            message.textContent = 'Wait for your changes to save before marking the rest good. Check the full sheet for any Retry message.';
        } else if (!window.confirm('Mark every still-unchecked material on ' + (good.value || 'all shelves') + ' as Good? This includes materials hidden by search.')) {
            event.preventDefault();
        }
    });
    new MutationObserver(refresh).observe(form, {subtree: true, attributes: true, attributeFilter: ['data-saved', 'data-last-saved']});
    form.addEventListener('change', refresh);
    toolbar.hidden = false;
    show();
})();
</script>

<?php endif; ?>

</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
