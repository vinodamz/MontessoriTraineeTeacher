<?php
/**
 * crm/bot_chats.php — what the WhatsApp bot (n8n LGBot) is telling parents.
 *
 *   /crm/bot_chats.php                list of conversations, newest first;
 *                                     "Needs review" shows only flagged ones
 *   /crm/bot_chats.php?phone=<last10> one conversation in full, both sides
 *
 * Flags (crm_bot_flag): a bot reply that names a day/time, says "confirmed",
 * offers a discount or promises a call, and a parent message suggesting a day
 * or time. Staff tap "Looks fine" once they've checked or acted on it.
 *
 * Pause: staff can switch the bot off for one parent and reply themselves;
 * crm/bot_message.php and crm/bot_event.php then tell n8n to stay silent.
 *
 * Messages arrive from n8n via crm/bot_message.php (migrate_081).
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/crm.php';

$user = require_module('crm');
$pdo  = db();

$phone = crm_phone_last10((string) ($_GET['phone'] ?? $_POST['phone'] ?? ''));
$self  = '/crm/bot_chats.php' . ($phone !== '' ? '?phone=' . urlencode($phone) : '');

// ---- actions ----------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $uid    = (int) ($user['id'] ?? 0);
    try {
        if ($action === 'review' && ($mid = (int) ($_POST['message_id'] ?? 0)) > 0) {
            $pdo->prepare("UPDATE crm_bot_messages SET reviewed_at = NOW(), reviewed_by = :u
                           WHERE id = :id AND reviewed_at IS NULL")->execute([':u' => $uid, ':id' => $mid]);
            flash_set('ok', 'Marked as checked.');
        } elseif ($action === 'review_all' && $phone !== '') {
            $pdo->prepare("UPDATE crm_bot_messages SET reviewed_at = NOW(), reviewed_by = :u
                           WHERE phone_last10 = :p AND flag_reason IS NOT NULL AND reviewed_at IS NULL")
                ->execute([':u' => $uid, ':p' => $phone]);
            flash_set('ok', 'All flags in this chat marked as checked.');
        } elseif ($action === 'send' && $phone !== '') {
            $text = trim((string) ($_POST['text'] ?? ''));
            $to   = (string) ($_POST['to'] ?? $phone);
            if ($text === '') {
                flash_set('error', 'Type a message first.');
            } else {
                $res = crm_bot_send_staff_reply($pdo, $to, mb_substr($text, 0, 4000), $user);
                if ($res['ok']) {
                    // Staff are talking to this parent now: keep the bot out of it.
                    $lead = crm_bot_lead_for_phone($pdo, $phone);
                    if ($lead && $lead['bot_paused_at'] === null) {
                        $pdo->prepare("UPDATE inquiry_families SET bot_paused_at = NOW(), bot_paused_by = :u WHERE id = :id")
                            ->execute([':u' => $uid, ':id' => (int) $lead['id']]);
                        crm_audit_log('bot_paused', (int) $lead['id'], ['via' => 'staff_reply']);
                        flash_set('ok', 'Sent. The bot is now paused for this parent so it won\'t talk over you.');
                    } else {
                        flash_set('ok', 'Sent.');
                    }
                } else {
                    flash_set('error', (string) $res['error']);
                    $_SESSION['bot_chat_draft'] = $text;
                }
            }
        } elseif (in_array($action, ['pause', 'resume'], true) && $phone !== '') {
            $lead = crm_bot_lead_for_phone($pdo, $phone);
            if (!$lead) {
                flash_set('error', 'No lead for this number yet, so the bot cannot be paused.');
            } elseif ($action === 'pause') {
                $pdo->prepare("UPDATE inquiry_families SET bot_paused_at = NOW(), bot_paused_by = :u WHERE id = :id")
                    ->execute([':u' => $uid, ':id' => (int) $lead['id']]);
                crm_audit_log('bot_paused', (int) $lead['id']);
                flash_set('ok', 'Bot paused for this parent. Reply to them yourself on WhatsApp.');
            } else {
                $pdo->prepare("UPDATE inquiry_families SET bot_paused_at = NULL, bot_paused_by = NULL WHERE id = :id")
                    ->execute([':id' => (int) $lead['id']]);
                crm_audit_log('bot_resumed', (int) $lead['id']);
                flash_set('ok', 'Bot switched back on for this parent.');
            }
        }
    } catch (Throwable $e) {
        flash_set('error', 'Could not save that — has the database been migrated (migrate_081)?');
    }
    redirect($self);
}

$ready = true;
try {
    $pdo->query("SELECT 1 FROM crm_bot_messages LIMIT 1");
} catch (Throwable $e) {
    $ready = false;
}

/** Bubble-ish style per direction. */
function bc_bubble_style(string $dir, bool $flagged, string $kind = ''): string
{
    $base = 'max-width:78%; padding:.55rem .75rem; border-radius:12px; white-space:pre-wrap; word-wrap:break-word; ';
    if ($kind === 'staff') return $base . 'margin-left:auto; background:#e6f0fb; border:1px solid #b9d3f0;';
    if ($kind === 'handover') return $base . 'margin:0 auto; background:#fdecea; border:1px solid #f1b8b1; font-size:.9em;' . ($flagged ? ' box-shadow:0 0 0 2px #e0a200;' : '');
    $side = $dir === 'out'
        ? 'margin-left:auto; background:#e7f6ec; border:1px solid #bfe3cb;'
        : 'margin-right:auto; background:#fff; border:1px solid #ddd;';
    if ($flagged) $side .= ' box-shadow:0 0 0 2px #e0a200;';
    return $base . $side;
}

$pageTitle = 'Bot chats — Admissions';

// =============================================================================
// One conversation
// =============================================================================
if ($ready && $phone !== '') {
    $lead = crm_bot_lead_for_phone($pdo, $phone);
    $msgs = $pdo->prepare("SELECT * FROM crm_bot_messages WHERE phone_last10 = :p ORDER BY created_at ASC, id ASC LIMIT 1000");
    $msgs->execute([':p' => $phone]);
    $msgs = $msgs->fetchAll();
    $appts = [];
    if ($lead) {
        try {
            $a = $pdo->prepare("SELECT scheduled_at, status, child_name FROM crm_appointments
                                WHERE family_id = :f ORDER BY scheduled_at DESC LIMIT 5");
            $a->execute([':f' => (int) $lead['id']]);
            $appts = $a->fetchAll();
        } catch (Throwable $e) { /* no appointments table */ }
    }
    $name = $lead ? (string) $lead['primary_name'] : '';
    foreach ($msgs as $m) { if ($name === '' && $m['contact_name']) $name = (string) $m['contact_name']; }
    if ($name === '') $name = '+' . ltrim((string) ($msgs[0]['phone'] ?? $phone), '+');
    $openFlags = count(array_filter($msgs, fn($m) => $m['flag_reason'] !== null && $m['reviewed_at'] === null));
    $paused = $lead && $lead['bot_paused_at'] !== null;
    $waNumber = preg_replace('/\D/', '', (string) ($msgs[0]['phone'] ?? ('91' . $phone)));
    $lastIn = null;
    foreach ($msgs as $m) { if ($m['direction'] === 'in') $lastIn = strtotime((string) $m['created_at']); }
    $inWindow = $lastIn !== null && (time() - $lastIn) < 24 * 3600;
    $draft = (string) ($_SESSION['bot_chat_draft'] ?? '');
    unset($_SESSION['bot_chat_draft']);
    $bookLink = app_base_url() . '/crm/book_visit.php';
    $quick = [
        'Booking link' => "You can pick a day and time for a school visit here: $bookLink",
        'Calling you'  => "Thanks for your patience! I'll call you in a few minutes.",
        'Ask time'     => 'What day and time would suit you for a visit?',
        'Confirm visit'=> 'Your visit is confirmed for [day] at [time]. See you then! 😊',
        'Thank you'    => 'Thank you! Please message here anytime if you have more questions 😊',
    ];

    require __DIR__ . '/../includes/header.php';
    ?>
    <div class="page-head">
        <div>
            <h1><?= e($name) ?></h1>
            <p class="muted">
                <?= e((string) ($msgs[0]['phone'] ?? $phone)) ?>
                <?php if ($lead): ?> · <a href="/crm/view.php?id=<?= (int) $lead['id'] ?>"><?= e(crm_status_label((string) $lead['status'])) ?> — open lead</a><?php endif; ?>
                · <?= count($msgs) ?> message<?= count($msgs) === 1 ? '' : 's' ?>
            </p>
        </div>
        <div class="actionbar">
            <a class="btn" href="/crm/bot_chats.php">← All chats</a>
            <a class="btn" href="<?= e(crm_bot_direct_chat_link($waNumber, $name)) ?>" target="_blank" rel="noopener" title="Chat from your own WhatsApp — an opening message is filled in">Chat from my WhatsApp</a>
            <?php if ($lead): ?>
                <form method="post" style="display:inline;">
                    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="phone" value="<?= e($phone) ?>">
                    <?php if ($paused): ?>
                        <input type="hidden" name="action" value="resume">
                        <button class="btn btn-primary">Switch bot back on</button>
                    <?php else: ?>
                        <input type="hidden" name="action" value="pause">
                        <button class="btn" onclick="return confirm('Stop the bot replying to this parent? You will need to answer them yourself.');">Pause bot for this parent</button>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($paused): ?>
        <section class="card" style="border-left:4px solid #c0392b;">
            <strong>The bot is paused for this parent</strong> since <?= e(date('D j M, g:i a', strtotime((string) $lead['bot_paused_at']))) ?>.
            Their messages still show here, but nobody answers them automatically — reply on WhatsApp yourself.
        </section>
    <?php endif; ?>

    <?php if ($openFlags > 0): ?>
        <section class="card" style="border-left:4px solid #e0a200;">
            <strong><?= $openFlags ?> message<?= $openFlags === 1 ? '' : 's' ?> to check</strong> (outlined in yellow below).
            Make sure the school can keep anything the bot promised, and answer any day or time the parent suggested.
            <form method="post" style="display:inline; margin-left:.5rem;">
                <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="phone" value="<?= e($phone) ?>">
                <input type="hidden" name="action" value="review_all">
                <button class="btn btn-small">Mark all checked</button>
            </form>
        </section>
    <?php endif; ?>

    <section class="card">
        <h3>🗓️ School visits</h3>
        <?php if (!$appts): ?>
            <p class="muted">No visit booked through the booking page.
                <?php if ($openFlags > 0): ?>If the bot or the parent named a day or time above, that visit is <strong>not</strong> in the calendar yet.<?php endif; ?></p>
        <?php else: ?>
            <ul>
                <?php foreach ($appts as $a): ?>
                    <li><?= e(date('D j M Y, g:i a', strtotime((string) $a['scheduled_at']))) ?> — <?= e((string) $a['status']) ?><?= $a['child_name'] ? ' · ' . e((string) $a['child_name']) : '' ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="card">
        <?php if (!$msgs): ?>
            <p class="muted">No messages recorded for this number yet.</p>
        <?php endif; ?>
        <?php $lastDay = ''; foreach ($msgs as $m):
            $day = date('D j M Y', strtotime((string) $m['created_at']));
            $flagged = $m['flag_reason'] !== null && $m['reviewed_at'] === null;
            if ($day !== $lastDay): $lastDay = $day; ?>
                <p class="muted small" style="text-align:center; margin:1rem 0 .4rem;"><?= e($day) ?></p>
            <?php endif; ?>
            <div style="display:flex; flex-direction:column; margin:.35rem 0;">
                <div style="<?= bc_bubble_style((string) $m['direction'], $flagged, (string) $m['kind']) ?>"><?= e((string) $m['body']) ?></div>
                <div class="muted small" style="<?= $m['direction'] === 'out' ? 'text-align:right;' : '' ?> margin-top:.15rem;">
                    <?= $m['kind'] === 'staff' ? '🧑 ' . e((string) ($m['source_node'] ?: 'Staff')) : ($m['kind'] === 'handover' ? '🙋 Handed to staff' : ($m['direction'] === 'out' ? '🤖 Bot' : '👤 Parent')) ?> · <?= e(date('g:i a', strtotime((string) $m['created_at']))) ?>
                    <?php if ($m['direction'] === 'out' && $m['source_node'] && !in_array($m['kind'], ['staff', 'handover'], true)): ?> · <?= e((string) $m['source_node']) ?><?php endif; ?>
                    <?php if ($m['flag_reason'] !== null): ?>
                        · <span style="color:#a77800;">⚠ <?= e((string) $m['flag_reason']) ?></span>
                        <?php if ($flagged): ?>
                            <form method="post" style="display:inline;">
                                <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="phone" value="<?= e($phone) ?>">
                                <input type="hidden" name="action" value="review">
                                <input type="hidden" name="message_id" value="<?= (int) $m['id'] ?>">
                                <button class="btn btn-small">Looks fine</button>
                            </form>
                        <?php else: ?> · checked ✓<?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <div id="chat-end"></div>
    </section>

    <section class="card" id="reply" style="position:sticky; bottom:0; z-index:5; margin-bottom:0; box-shadow:0 -4px 14px rgba(0,0,0,.08);">
        <?php if (!$inWindow): ?>
            <p class="small" style="margin:0 0 .5rem; color:#a93226;">
                <?= $lastIn === null ? 'This parent has not messaged the bot yet.' : 'The parent last wrote more than 24 hours ago.' ?>
                WhatsApp only allows a typed reply within 24 hours of their last message — call them or use
                <a href="<?= e(crm_bot_direct_chat_link($waNumber, $name)) ?>" target="_blank" rel="noopener">Chat from my WhatsApp</a>.
            </p>
        <?php endif; ?>
        <form method="post" onsubmit="this.querySelector('button[type=submit]').disabled=true;">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="phone" value="<?= e($phone) ?>">
            <input type="hidden" name="to" value="<?= e($waNumber) ?>">
            <input type="hidden" name="action" value="send">
            <div style="display:flex; gap:.35rem; overflow-x:auto; padding-bottom:.4rem; -webkit-overflow-scrolling:touch;">
                <?php foreach ($quick as $lbl => $txt): ?>
                    <button type="button" class="btn btn-small" style="white-space:nowrap; flex:0 0 auto;"
                            data-text="<?= e($txt) ?>" onclick="var t=document.getElementById('reply-text'); t.value=this.dataset.text; t.focus();"><?= e($lbl) ?></button>
                <?php endforeach; ?>
            </div>
            <div style="display:flex; gap:.5rem; align-items:flex-end;">
                <textarea id="reply-text" name="text" rows="2" placeholder="Type your reply to <?= e($name) ?>…"
                          style="flex:1; font-size:16px; padding:.6rem .7rem; border-radius:12px; border:1px solid #ccc; resize:vertical; min-height:3rem;"
                          <?= $inWindow ? '' : 'disabled' ?>><?= e($draft) ?></textarea>
                <button type="submit" class="btn btn-primary" style="min-height:3rem; padding:0 1.1rem;" <?= $inWindow ? '' : 'disabled' ?>>Send</button>
            </div>
            <p class="muted small" style="margin:.35rem 0 0;">Sent from the school's WhatsApp number. Sending pauses the bot for this parent.</p>
        </form>
    </section>
    <script>window.scrollTo(0, document.body.scrollHeight);</script>
    <?php
    require __DIR__ . '/../includes/footer.php';
    exit;
}

// =============================================================================
// Conversation list
// =============================================================================
$view  = (string) ($_GET['view'] ?? 'all');
if (!in_array($view, ['all', 'review', 'paused'], true)) $view = 'all';
$rows  = [];
$counts = ['review' => 0, 'paused' => 0, 'today' => 0];

if ($ready) {
    $rows = $pdo->query("
        SELECT m.phone_last10,
               MAX(m.phone)        AS phone,
               MAX(m.contact_name) AS contact_name,
               COUNT(*)            AS n,
               MAX(m.created_at)   AS last_at,
               SUM(m.flag_reason IS NOT NULL AND m.reviewed_at IS NULL) AS open_flags,
               SUBSTRING_INDEX(GROUP_CONCAT(REPLACE(m.body, '\n', ' ') ORDER BY m.created_at DESC, m.id DESC SEPARATOR '\n'), '\n', 1) AS last_body,
               SUBSTRING_INDEX(GROUP_CONCAT(m.direction ORDER BY m.created_at DESC, m.id DESC), ',', 1) AS last_dir
        FROM crm_bot_messages m
        WHERE m.created_at >= NOW() - INTERVAL 90 DAY
        GROUP BY m.phone_last10
        ORDER BY last_at DESC
        LIMIT 300
    ")->fetchAll();

    foreach ($rows as &$r) {
        $lead = crm_bot_lead_for_phone($pdo, (string) $r['phone_last10']);
        $r['lead'] = $lead;
        $r['paused'] = $lead && $lead['bot_paused_at'] !== null;
        if ((int) $r['open_flags'] > 0) $counts['review']++;
        if ($r['paused']) $counts['paused']++;
        if (date('Y-m-d', strtotime((string) $r['last_at'])) === date('Y-m-d')) $counts['today']++;
    }
    unset($r);

    if ($view === 'review') $rows = array_values(array_filter($rows, fn($r) => (int) $r['open_flags'] > 0));
    if ($view === 'paused') $rows = array_values(array_filter($rows, fn($r) => $r['paused']));
}

require __DIR__ . '/../includes/header.php';
?>
<div class="page-head">
    <div>
        <h1>Bot chats</h1>
        <p class="muted">What the WhatsApp bot is telling parents · <?= $counts['today'] ?> chat<?= $counts['today'] === 1 ? '' : 's' ?> today ·
            <?= $counts['review'] ?> to check · <?= $counts['paused'] ?> paused</p>
    </div>
    <div class="actionbar">
        <a class="btn <?= $view === 'all' ? 'btn-primary' : '' ?>" href="/crm/bot_chats.php">All</a>
        <a class="btn <?= $view === 'review' ? 'btn-primary' : '' ?>" href="/crm/bot_chats.php?view=review">To check<?= $counts['review'] ? ' (' . $counts['review'] . ')' : '' ?></a>
        <a class="btn <?= $view === 'paused' ? 'btn-primary' : '' ?>" href="/crm/bot_chats.php?view=paused">Paused</a>
        <a class="btn" href="/crm/today.php">Today →</a>
    </div>
</div>

<?php if (!$ready): ?>
    <section class="card"><p>The bot chat log isn't set up yet. An admin needs to run <a href="/migrate.php">migrate.php</a>.</p></section>
<?php elseif (!$rows): ?>
    <section class="card"><p class="muted">
        <?= $view === 'review' ? 'Nothing to check — the bot hasn\'t promised anything that needs a look.' :
            ($view === 'paused' ? 'The bot is running for every parent.' :
            'No bot conversations recorded in the last 90 days yet. They appear here as soon as the bot sends or receives a message.') ?>
    </p></section>
<?php else: ?>
    <section class="card">
        <p class="muted small">⚠ = the bot named a day or time, said something is confirmed, offered a discount or promised a call — or the parent suggested a time. Open the chat to check it.</p>
        <?php foreach ($rows as $r):
            $lead = $r['lead'];
            $nm = $lead ? (string) $lead['primary_name'] : (string) ($r['contact_name'] ?: '+' . ltrim((string) $r['phone'], '+'));
        ?>
            <a href="/crm/bot_chats.php?phone=<?= e((string) $r['phone_last10']) ?>"
               style="display:block; padding:.7rem 0; border-top:1px solid #eee; color:inherit; text-decoration:none;">
                <div style="display:flex; justify-content:space-between; gap:.5rem; flex-wrap:wrap;">
                    <strong><?= e($nm) ?></strong>
                    <small class="muted" style="white-space:nowrap;"><?= e(date('j M, g:i a', strtotime((string) $r['last_at']))) ?> · <?= (int) $r['n'] ?> msgs</small>
                </div>
                <div class="muted small"><?= e((string) $r['phone']) ?><?= $lead ? ' · ' . e(crm_status_label((string) $lead['status'])) : '' ?></div>
                <div style="margin-top:.2rem; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">
                    <?= $r['last_dir'] === 'out' ? '🤖' : '👤' ?> <?= e(mb_strimwidth((string) $r['last_body'], 0, 140, '…')) ?>
                </div>
                <?php if ((int) $r['open_flags'] > 0 || $r['paused']): ?>
                    <div style="margin-top:.3rem;">
                        <?php if ((int) $r['open_flags'] > 0): ?><span class="pill" style="background:#fff4d6; color:#8a6100;">⚠ <?= (int) $r['open_flags'] ?> to check</span><?php endif; ?>
                        <?php if ($r['paused']): ?><span class="pill" style="background:#fdecea; color:#a93226;">Bot paused</span><?php endif; ?>
                    </div>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
