<?php
/**
 * transport/trip.php — the driver / operator screen for one trip. Start,
 * mark each child, and tap to send WhatsApp alerts from your own phone.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/transport.php';

$user = transport_require();
$tripId = (int)($_GET['id'] ?? $_POST['trip_id'] ?? 0);
$trip = transport_trip_get($tripId);
if (!$trip) {
    http_response_code(404);
    exit('Trip not found.');
}
$self = '/transport/trip.php?id=' . $tripId;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string)($_POST['op'] ?? '');
    try {
        if ($op === 'start') {
            transport_trip_start($tripId, (int)$user['id']);
        } elseif ($op === 'finish') {
            transport_trip_finish($tripId);
            flash_set('ok', 'Trip completed.');
        } elseif ($op === 'cancel') {
            transport_trip_cancel($tripId);
            flash_set('ok', 'Trip cancelled.');
        } elseif (in_array($op, ['reached', 'done', 'absent', 'undo'], true)) {
            $stopId = (int)($_POST['stop_id'] ?? 0);
            $stop = transport_trip_stop_get($stopId);
            if (!$stop || (int)$stop['trip_id'] !== $tripId) throw new InvalidArgumentException('Stop not found.');
            transport_mark_stop($stopId, $op, (int)$user['id']);
            redirect($self . '#stop-' . $stopId);
        }
    } catch (InvalidArgumentException $e) {
        flash_set('error', $e->getMessage());
    }
    redirect($self);
}

$stops = transport_trip_stops($tripId);
$etas = transport_trip_etas($trip, $stops);
$due = transport_due_eta_alerts($stops, $etas);
$running = $trip['status'] === 'running';
$dir = (string)$trip['direction'];
$csrf = csrf_token();
$doneVerb = $dir === 'drop' ? 'Dropped' : 'Picked up';
$pending = count(array_filter($stops, static fn($s) => $s['status'] === 'pending'));
$parentsByStudent = [];
foreach ($stops as $s) $parentsByStudent[(int)$s['student_id']] = transport_parents_with_phone((int)$s['student_id']);
$dueToSend = count(array_filter($stops, static fn($s) => in_array((int)$s['id'], $due, true) && $parentsByStudent[(int)$s['student_id']]));

function trip_alert_href(int $stopId, string $kind, int $parentId, string $csrf): string
{
    return '/transport/alert.php?' . http_build_query(['stop' => $stopId, 'kind' => $kind, 'parent' => $parentId, 'k' => $csrf]);
}

$totalStops = count($stops);
$doneCount = count(array_filter($stops, static fn($s) => $s['status'] === 'done'));
$absentCount = count(array_filter($stops, static fn($s) => $s['status'] === 'absent'));
$nextStop = null;
foreach ($stops as $stop) {
    if ($stop['status'] === 'pending') { $nextStop = $stop; break; }
}
$nextStopId = $nextStop ? (int)$nextStop['id'] : 0;
$nextEta = $nextStop ? ($etas[$nextStopId] ?? null) : null;
$notComingLabel = $dir === 'pickup' ? 'Not coming' : 'Absent';
$vehicleDetails = array_filter([$trip['cab_name'], $trip['vehicle_no'], $trip['driver_name']], static fn($value) => trim((string)$value) !== '');
$stopStatus = static function (array $stop) use ($doneVerb, $etas, $trip): string {
    if ($stop['status'] === 'done') {
        return $doneVerb . (!empty($stop['done_at']) ? ' ' . date('g:i a', strtotime((string)$stop['done_at'])) : '');
    }
    if ($stop['status'] === 'absent') return 'Absent';
    $eta = $etas[(int)$stop['id']] ?? null;
    if ($eta && $eta['reached']) return 'At stop';
    if ($eta) return 'About ' . (int)$eta['minutes'] . ' min';
    return in_array($trip['status'], ['completed', 'cancelled'], true) ? 'Not marked' : 'Waiting';
};
// Reuse the existing forms for every stop, including out-of-order marking and
// undo. Parent alerts remain a deliberate action that opens the existing flow.
$renderStopActions = static function (array $stop, bool $featured = false) use ($running, $tripId, $csrf, $doneVerb, $notComingLabel, $due, $parentsByStudent): void {
    $sid = (int)$stop['id'];
    $reached = !empty($stop['reached_at']);
    $isDue = in_array($sid, $due, true);
    $parents = $parentsByStudent[(int)$stop['student_id']];
    if ($running && $stop['status'] === 'pending'):
?>
        <form method="post" class="transport-actions trip-mark-actions<?= $featured ? ' is-featured' : '' ?>">
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="trip_id" value="<?= $tripId ?>">
            <input type="hidden" name="stop_id" value="<?= $sid ?>">
            <button class="btn<?= $featured ? ' trip-picked-action' : '' ?>" name="op" value="done"><?= e($doneVerb) ?></button>
            <button class="btn" name="op" value="absent"><?= e($notComingLabel) ?></button>
            <?php if (!$reached): ?><button class="btn btn-ghost trip-reached-action" name="op" value="reached">Reached stop</button><?php endif; ?>
        </form>
        <?php if ($parents): ?>
        <details class="trip-parent-alerts"<?= $isDue || ($reached && empty($stop['reached_alert_at'])) ? ' open' : '' ?>>
            <summary>Parent alerts<?= $isDue ? ' · due now' : '' ?></summary>
            <div class="transport-actions">
                <?php foreach ($parents as $parent): $who = (string)($parent['relation'] ?: $parent['name']); ?>
                    <?php if (!$reached): ?><a class="btn btn-small<?= $isDue ? ' trip-alert-due' : ' btn-ghost' ?>" target="_blank" rel="noopener" href="<?= e(trip_alert_href($sid, 'eta', (int)$parent['id'], $csrf)) ?>">WhatsApp <?= e($who) ?>: <?= TRANSPORT_ETA_ALERT_MINUTES ?> min</a><?php endif; ?>
                    <a class="btn btn-small<?= $reached && empty($stop['reached_alert_at']) ? ' trip-alert-due' : ' btn-ghost' ?>" target="_blank" rel="noopener" href="<?= e(trip_alert_href($sid, 'reached', (int)$parent['id'], $csrf)) ?>">WhatsApp <?= e($who) ?>: cab reached</a>
                <?php endforeach; ?>
            </div>
            <p class="trip-caption">Opens WhatsApp on this phone with the message ready. Tap send there.</p>
        </details>
        <?php else: ?><p class="trip-caption">No parent phone on file.</p><?php endif; ?>
    <?php elseif ($running): ?>
        <form method="post" class="trip-undo-form">
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="trip_id" value="<?= $tripId ?>">
            <input type="hidden" name="stop_id" value="<?= $sid ?>">
            <button class="btn btn-ghost" name="op" value="undo">Undo</button>
        </form>
    <?php endif; ?>
    <?php if (!empty($stop['eta_alert_at']) || !empty($stop['reached_alert_at'])): ?>
        <p class="trip-caption trip-alert-history">
            <?php if ($stop['eta_alert_at']): ?><?= TRANSPORT_ETA_ALERT_MINUTES ?>-min alert opened <?= e(date('g:i a', strtotime((string)$stop['eta_alert_at']))) ?>. <?php endif; ?>
            <?php if ($stop['reached_alert_at']): ?>Reached alert opened <?= e(date('g:i a', strtotime((string)$stop['reached_alert_at']))) ?>.<?php endif; ?>
        </p>
    <?php endif;
};

$pageTitle = $trip['route_name'] . ' · ' . transport_direction_label($dir);
$bodyClass = 'page-driver-trip';
require __DIR__ . '/../includes/header.php';
?>
<div class="driver-trip">
    <div class="trip-page-head">
        <a class="trip-back" href="/transport/index.php"><span aria-hidden="true">←</span> Transport today</a>
        <span class="trip-status<?= $running ? ' is-running' : ($trip['status'] === 'completed' ? ' is-complete' : '') ?>"><?= e(transport_trip_status_label((string)$trip['status'])) ?></span>
    </div>

    <section class="trip-overview" aria-labelledby="trip-route-title">
        <p class="trip-eyebrow"><?= e(transport_direction_label($dir)) ?> · <?= e(date('D j M', strtotime((string)$trip['trip_date']))) ?></p>
        <h1 id="trip-route-title"><?= e((string)$trip['route_name']) ?></h1>
        <p class="trip-vehicle"><?= e(implode(' · ', $vehicleDetails)) ?></p>
        <div class="trip-progress-label"><strong><?= $doneCount + $absentCount ?> of <?= $totalStops ?> stops recorded</strong><span><?= $pending ?> remaining</span></div>
        <?php if ($totalStops): ?><progress class="trip-progress" value="<?= $doneCount + $absentCount ?>" max="<?= $totalStops ?>" aria-label="Stops recorded"></progress><?php endif; ?>
        <div class="trip-counts" aria-label="Trip counts"><span><strong><?= $doneCount ?></strong> <?= e(strtolower($doneVerb)) ?></span><span><strong><?= $absentCount ?></strong> absent</span><span><strong><?= $pending ?></strong> <?= in_array($trip['status'], ['completed', 'cancelled'], true) ? 'not marked' : 'waiting' ?></span></div>
        <?php if ($trip['status'] === 'scheduled'): ?>
        <div class="trip-start">
            <p class="trip-caption"><?= $totalStops ? 'Start when the cab leaves' . ($dir === 'drop' ? ' school' : '') . '.' : 'This trip has no children yet.' ?></p>
            <form method="post"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><input type="hidden" name="trip_id" value="<?= $tripId ?>"><button class="btn btn-primary" name="op" value="start"<?= $stops ? '' : ' disabled' ?>>Start trip</button></form>
        </div>
        <?php elseif (!empty($trip['started_at'])): ?><p class="trip-caption">Started <?= e(date('g:i a', strtotime((string)$trip['started_at']))) ?><?php if (!empty($trip['completed_at'])): ?> · Finished <?= e(date('g:i a', strtotime((string)$trip['completed_at']))) ?><?php endif; ?></p><?php endif; ?>
    </section>

    <?php if ($dueToSend): ?><div class="flash flash-warn transport-due" role="status"><?= $dueToSend === 1 ? 'A family is' : $dueToSend . ' families are' ?> about <?= TRANSPORT_ETA_ALERT_MINUTES ?> minutes away. Open the highlighted parent alert to let them know.</div><?php endif; ?>

    <div class="trip-content">
        <?php if ($nextStop && in_array($trip['status'], ['scheduled', 'running'], true)): ?>
        <section class="trip-next-stop" id="stop-<?= $nextStopId ?>" aria-labelledby="trip-next-title">
            <div class="trip-sheet-handle" aria-hidden="true"></div>
            <div class="trip-next-heading">
                <div><p class="trip-eyebrow">Stop <?= (int)$nextStop['stop_order'] ?> of <?= $totalStops ?></p><h2 id="trip-next-title"><?= $running ? 'Next stop' : 'First stop' ?></h2></div>
                <?php if ($nextEta): ?><div class="trip-eta"><strong><?= $nextEta['reached'] ? 'At stop' : (int)$nextEta['minutes'] . ' min' ?></strong><?php if (!$nextEta['reached']): ?><span>Estimated arrival</span><?php endif; ?></div><?php endif; ?>
            </div>
            <div class="trip-child-card">
                <div class="trip-child-heading"><span class="trip-child-avatar" aria-hidden="true"><?= e(user_initials(trim($nextStop['first_name'] . ' ' . $nextStop['last_name']))) ?></span><div><h3><?= e(trim($nextStop['first_name'] . ' ' . $nextStop['last_name'])) ?></h3><p><?= e((string)$nextStop['grade']) ?></p></div></div>
                <?php if ($nextStop['stop_note']): ?><p class="trip-stop-note"><?= e((string)$nextStop['stop_note']) ?></p><?php endif; ?>
                <?php $renderStopActions($nextStop, true); ?>
                <?php if (!$running): ?><p class="trip-caption">Start the trip to record this stop.</p><?php endif; ?>
            </div>
            <a class="trip-text-link" href="#trip-stops">See the full stop order <span aria-hidden="true">↓</span></a>
        </section>
        <?php elseif ($trip['status'] === 'completed' || $trip['status'] === 'cancelled'): ?>
        <section class="trip-result" aria-labelledby="trip-result-title"><span class="trip-result-icon" aria-hidden="true"><?= $trip['status'] === 'completed' ? '✓' : '−' ?></span><h2 id="trip-result-title">Trip <?= e((string)$trip['status']) ?></h2><p><?= $doneCount ?> <?= e(strtolower($doneVerb)) ?> · <?= $absentCount ?> absent<?= $pending ? ' · ' . $pending . ' not marked' : '' ?></p><a class="btn" href="/transport/index.php">Back to transport</a></section>
        <?php endif; ?>

        <section class="trip-stop-list" id="trip-stops" aria-labelledby="trip-stops-title">
            <div class="trip-list-heading"><h2 id="trip-stops-title">Stop order</h2><span><?= $totalStops ?> <?= $totalStops === 1 ? 'child' : 'children' ?></span></div>
            <?php if (!$stops): ?><p class="trip-caption">No children are on this trip.</p><?php endif; ?>
            <ol>
                <?php foreach ($stops as $s): $sid = (int)$s['id']; $featured = $sid === $nextStopId && in_array($trip['status'], ['scheduled', 'running'], true); ?>
                <li class="trip-stop-item<?= $s['status'] !== 'pending' ? ' is-finished' : '' ?><?= $featured ? ' is-next' : '' ?>">
                    <?php if ($featured): ?>
                    <a class="trip-stop-summary" href="#stop-<?= $sid ?>"><span class="trip-order-number"><?= (int)$s['stop_order'] ?></span><span class="trip-stop-name"><strong><?= e(trim($s['first_name'] . ' ' . $s['last_name'])) ?></strong><small><?= e((string)$s['grade']) ?> · <?= $running ? 'Next stop' : 'First stop' ?></small></span><span class="trip-stop-status"><?= e($stopStatus($s)) ?></span></a>
                    <?php else: ?>
                    <details class="trip-stop-record" id="stop-<?= $sid ?>"<?= in_array($sid, $due, true) ? ' open' : '' ?>>
                        <summary class="trip-stop-summary"><span class="trip-order-number"><?= (int)$s['stop_order'] ?></span><span class="trip-stop-name"><strong><?= e(trim($s['first_name'] . ' ' . $s['last_name'])) ?></strong><small><?= e((string)$s['grade']) ?></small></span><span class="trip-stop-status<?= $s['status'] === 'done' ? ' is-done' : ($s['status'] === 'absent' ? ' is-absent' : '') ?>"><?= e($stopStatus($s)) ?></span></summary>
                        <div class="trip-stop-detail"><?php if ($s['stop_note']): ?><p class="trip-stop-note"><?= e((string)$s['stop_note']) ?></p><?php endif; ?><?php $renderStopActions($s); ?></div>
                    </details>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ol>
        </section>
    </div>

    <?php if (in_array($trip['status'], ['scheduled', 'running'], true)): ?>
    <details class="trip-controls"><summary>Trip controls</summary><form method="post" class="actionbar"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><input type="hidden" name="trip_id" value="<?= $tripId ?>"><?php if ($running): ?><button class="btn" name="op" value="finish"<?= $pending ? ' onclick="return confirm(\'' . $pending . ' children are not marked yet. Finish anyway?\')"' : '' ?>>Finish trip</button><?php endif; ?><button class="btn trip-cancel" name="op" value="cancel" onclick="return confirm('Cancel this trip for today?')">Cancel trip</button></form></details>
    <?php endif; ?>
</div>

<?php if ($running): ?>
<script>
(function () {
    var url = '/transport/poll.php?id=<?= $tripId ?>';
    var sig = <?= json_encode(transport_trip_signature($trip, $stops, $due)) ?>;
    function check() {
        fetch(url, {credentials: 'same-origin', cache: 'no-store'})
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (d && d.sig !== sig) location.reload();
            })
            .catch(function () {});
    }
    setInterval(check, 30000);
})();
</script>
<?php endif; ?>
<script>
(function () {
    function openStop() {
        var id = location.hash.slice(1);
        var stop = document.getElementById(id);
        if (stop && stop.matches('details.trip-stop-record')) stop.open = true;
    }
    openStop();
    window.addEventListener('hashchange', openStop);
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
