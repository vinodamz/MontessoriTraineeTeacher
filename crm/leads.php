<?php
/**
 * crm/leads.php — lead-focused list view.
 *
 * Same inquiry_families table as the pipeline board, but defaulted to
 * status='lead' and rendered as a filterable list with priority/campaign/
 * owner chips. From here you "+ New lead", bulk-import a CSV, or open a
 * lead's detail page to start the touchpoint timeline.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/crm.php';

$user = require_module('crm');

// ---- Filters -------------------------------------------------------------
$statusIn   = $_GET['status']   ?? 'lead';   // 'lead'|'all'|specific status code
$campaignIn = isset($_GET['campaign']) ? (int)$_GET['campaign'] : 0;
$priorityIn = $_GET['priority'] ?? '';
$ownerIn    = isset($_GET['owner']) ? (int)$_GET['owner'] : 0;
$q          = trim($_GET['q'] ?? '');

$where  = [];
$params = [];

if ($statusIn === 'lead') {
    $where[] = "f.status = 'lead'";
} elseif (array_key_exists($statusIn, crm_statuses())) {
    $where[] = "f.status = :st";
    $params[':st'] = $statusIn;
}
if ($campaignIn > 0) {
    $where[] = "f.campaign_id = :cid";
    $params[':cid'] = $campaignIn;
}
if ($priorityIn !== '' && array_key_exists($priorityIn, crm_priorities())) {
    $where[] = "f.priority = :pr";
    $params[':pr'] = $priorityIn;
}
if ($ownerIn > 0) {
    $where[] = "f.owner_id = :oid";
    $params[':oid'] = $ownerIn;
}
if ($q !== '') {
    // A named placeholder may appear only once per statement: db() runs with
    // EMULATE_PREPARES off, and a native prepare rejects a repeat.
    $where[] = "(f.primary_name LIKE :q1 OR f.primary_phone LIKE :q2 OR f.primary_email LIKE :q3)";
    $params[':q1'] = "%$q%";
    $params[':q2'] = "%$q%";
    $params[':q3'] = "%$q%";
}

$sql = "
    SELECT f.id, f.primary_name, f.primary_phone, f.primary_email,
           f.status, f.priority, f.created_at,
           c.name AS campaign_name, c.channel AS campaign_channel,
           u.name AS owner_name
    FROM inquiry_families f
    LEFT JOIN crm_campaigns c ON c.id = f.campaign_id
    LEFT JOIN users u         ON u.id = f.owner_id
    " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
    ORDER BY FIELD(f.priority,'urgent','high','normal','low'),
             f.created_at DESC
";
$stmt = db()->prepare($sql);
$stmt->execute($params);
$leads = $stmt->fetchAll();

// Batch-load WhatsApp template substitution vars for these leads.
$waVarsByFam = crm_wa_vars_for_families(array_column($leads, 'id'));
$waTemplates = crm_wa_templates_active();

$campaigns = db()->query("SELECT id, name, channel FROM crm_campaigns ORDER BY active DESC, name")->fetchAll();
$owners    = db()->query("
    SELECT id, name FROM users
    WHERE active = 1 AND (role = 'admin' OR FIND_IN_SET('crm', modules) > 0)
    ORDER BY name
")->fetchAll();

$leadStageLabel = $statusIn === 'lead' ? 'Leads only' : (array_key_exists($statusIn, crm_statuses()) ? crm_status_label($statusIn) : 'All stages');
$leadAdvancedCount = (int)($campaignIn > 0) + (int)($priorityIn !== '' && array_key_exists($priorityIn, crm_priorities())) + (int)($ownerIn > 0) + (int)($statusIn !== 'lead');
$bodyClass = 'page-admissions-leads';
$wideLayout = true;
$pageTitle = 'Leads — Admissions';
require __DIR__ . '/../includes/header.php';
?>

<div class="admissions-leads">
    <div class="adm-views-row"><?= crm_views_nav('leads') ?></div>
    <div class="admissions-leads-heading">
        <div><h1>Admissions</h1><p>Lead list · <?= count($leads) ?> <?= count($leads) === 1 ? 'match' : 'matches' ?> · <?= e($leadStageLabel) ?></p></div>
        <div class="admissions-leads-actions">
            <details class="admissions-leads-tools"><summary class="btn">More tools <span aria-hidden="true">⌄</span></summary><div><a href="/crm/lead_import.php">Bulk import</a><a href="/crm/campaigns.php">Campaigns</a></div></details>
            <a class="btn btn-primary" href="/crm/lead_new.php">+ New lead</a>
        </div>
    </div>
    <nav class="admissions-leads-views" aria-label="Admissions views"><a href="/crm/index.php">Board</a><a href="/crm/leads.php" aria-current="page">Lead list</a><a href="/crm/calendar.php">Calendar</a><a href="/crm/dashboard.php">Reports</a></nav>

    <form method="get" class="admissions-leads-filters" id="leadFilters">
        <div class="admissions-leads-search-row">
            <label class="admissions-leads-search" for="q"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="10.5" cy="10.5" r="7"/><path d="m16 16 5 5"/></svg><span class="sr-only">Search leads by name, phone or email</span><input id="q" type="search" name="q" value="<?= e($q) ?>" placeholder="Name, phone or email" autocomplete="off"></label>
            <button class="btn" type="submit">Search</button>
        </div>
        <details class="admissions-leads-advanced" id="leadAdvancedFilters">
            <summary>More filters<?php if ($leadAdvancedCount): ?> <span><?= $leadAdvancedCount ?> set</span><?php endif; ?></summary>
            <div class="admissions-leads-filter-grid">
                <div class="field"><label for="campaign">Campaign</label><select id="campaign" name="campaign"><option value="0">All campaigns</option><?php foreach ($campaigns as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $campaignIn === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="priority">Priority</label><select id="priority" name="priority"><option value="">All priorities</option><?php foreach (crm_priorities() as $code => $meta): ?><option value="<?= e($code) ?>" <?= $priorityIn === $code ? 'selected' : '' ?>><?= e($meta['label']) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="owner">Owner</label><select id="owner" name="owner"><option value="0">All owners</option><?php foreach ($owners as $o): ?><option value="<?= (int)$o['id'] ?>" <?= $ownerIn === (int)$o['id'] ? 'selected' : '' ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="status">Stage</label><select id="status" name="status"><option value="lead" <?= $statusIn === 'lead' ? 'selected' : '' ?>>Leads only</option><option value="all" <?= $statusIn === 'all' ? 'selected' : '' ?>>All stages</option><?php foreach (crm_statuses() as $code => $meta): if ($code === 'lead') continue; ?><option value="<?= e($code) ?>" <?= $statusIn === $code ? 'selected' : '' ?>><?= e($meta['label']) ?></option><?php endforeach; ?></select></div>
            </div>
            <div class="admissions-leads-filter-actions"><button class="btn" type="submit">Apply filters</button><a class="btn" href="/crm/leads.php">Reset filters</a></div>
        </details>
    </form>

    <?php if (!$leads): ?>
        <div class="admissions-leads-empty"><h2>No leads match these filters</h2><p>Try another stage or clear your filters. You can also <a href="/crm/lead_new.php">add a lead</a> or <a href="/crm/lead_import.php">import a batch</a>.</p><a class="btn" href="/crm/leads.php">Reset filters</a></div>
    <?php else: ?>
        <div class="admissions-leads-table-wrap">
            <table class="admissions-leads-table">
                <caption class="sr-only">Admissions leads matching your search and filters</caption>
                <thead><tr><th scope="col">Name</th><th scope="col">Contact</th><th scope="col">Campaign</th><th scope="col">Priority</th><th scope="col">Owner</th><th scope="col">Stage</th><th scope="col">Added</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                    <?php foreach ($leads as $l): ?>
                        <tr data-lead-id="<?= (int)$l['id'] ?>">
                            <th scope="row" class="admissions-lead-name"><a href="/crm/view.php?id=<?= (int)$l['id'] ?>"><?= e($l['primary_name']) ?></a></th>
                            <td data-label="Contact" class="admissions-lead-contact">
                                <?php if ($l['primary_phone']): ?><div class="phone-cell"><?= crm_phone_actions($l['primary_phone'], (int)$l['id'], $waVarsByFam[(int)$l['id']] ?? []) ?></div><?php endif; ?>
                                <?php if ($l['primary_email']): ?><span class="admissions-leads-subtext"><?= e($l['primary_email']) ?></span><?php endif; ?>
                                <?php if (!$l['primary_phone'] && !$l['primary_email']): ?><span class="admissions-leads-muted">No contact details</span><?php endif; ?>
                            </td>
                            <td data-label="Campaign"><?php if ($l['campaign_name']): ?><span class="admissions-leads-campaign"><?= e($l['campaign_name']) ?></span><span class="admissions-leads-subtext"><?= e(crm_channels()[$l['campaign_channel']] ?? '') ?></span><?php else: ?><span class="admissions-leads-muted">No campaign</span><?php endif; ?></td>
                            <td data-label="Priority"><span class="pill pill-prio-<?= e($l['priority']) ?>"><?= e(crm_priority_label($l['priority'])) ?></span></td>
                            <td data-label="Owner"><?= $l['owner_name'] ? e($l['owner_name']) : '<span class="admissions-leads-muted">Unassigned</span>' ?></td>
                            <td data-label="Stage"><span class="pill pill-status-<?= e($l['status']) ?>"><?= e(crm_status_label($l['status'])) ?></span></td>
                            <td data-label="Added" class="admissions-leads-date"><time datetime="<?= e(date('c', strtotime($l['created_at']))) ?>"><?= e(date('j M Y', strtotime($l['created_at']))) ?></time></td>
                            <td class="admissions-lead-open"><a class="btn" href="/crm/view.php?id=<?= (int)$l['id'] ?>" aria-label="Open <?= e($l['primary_name']) ?>">Open</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <div class="admissions-leads-table-foot">Showing all <?= count($leads) ?> matching <?= count($leads) === 1 ? 'family' : 'families' ?> · Sorted by priority, then newest first</div>
        </div>
    <?php endif; ?>
</div>

<?php if ($waTemplates): ?>
<script id="wa-templates" type="application/json"><?= json_encode($waTemplates, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<script src="/assets/js/crm-wa-templates.js?v=<?= e((string)@filemtime(__DIR__ . '/../assets/js/crm-wa-templates.js')) ?>"></script>
<?php endif; ?>
<script src="/assets/js/crm-phone-log.js?v=<?= e((string)@filemtime(__DIR__ . '/../assets/js/crm-phone-log.js')) ?>"></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
