<?php
/**
 * postiz/index.php — Social media, built into MTT.
 *
 * Write a post once, add photos, tick the school's channels (Facebook,
 * Instagram, …) and post now or schedule it. Below: what's scheduled and
 * what went out recently. Everything goes through the school's Postiz
 * (includes/postiz.php); staff never leave MTT or sign in to Postiz.
 * Access is gated by the `postiz` module (admins always have it).
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/postiz.php';

$user    = require_module('postiz');
$isAdmin = ($user['role'] ?? '') === 'admin';
$tz      = new DateTimeZone(date_default_timezone_get());
$utc     = new DateTimeZone('UTC');
$self    = '/postiz/index.php';

const POSTIZ_MAX_PHOTOS = 4;
const POSTIZ_MAX_BYTES  = 10 * 1024 * 1024;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'setup' && $isAdmin) {
            postiz_auto_setup((string)app_setting('app_name', 'Little Graduates'));
            flash_set('ok', 'Social media is set up. Now connect the school\'s pages below.');
            redirect($self);
        }
        if ($action === 'connect' && $isAdmin) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $back   = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $self . '?connected=1';
            header('Location: ' . postiz_connect_link((string)($_POST['provider'] ?? ''), $back), true, 303);
            exit;
        }
        if ($action === 'delete') {
            postiz_delete_post((string)($_POST['post_id'] ?? ''));
            flash_set('ok', 'Post removed from the schedule.');
            redirect($self);
        }
        if ($action !== 'create') redirect($self);

        $content = trim(str_replace("\r\n", "\n", (string)($_POST['content'] ?? '')));
        if ($content === '') throw new RuntimeException('Write something to post.');
        if (mb_strlen($content) > 2200) throw new RuntimeException('Keep the post under 2,200 characters (Instagram\'s limit).');

        $picked = array_map('strval', (array)($_POST['channels'] ?? []));
        $byId   = [];
        foreach (postiz_integrations() as $ch) if (!$ch['disabled']) $byId[$ch['id']] = $ch;
        $channels = array_values(array_intersect_key($byId, array_flip($picked)));
        if (!$channels) throw new RuntimeException('Pick at least one channel.');

        $whenUtc = null;
        if (($_POST['when'] ?? 'now') === 'schedule') {
            $local = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', (string)($_POST['at'] ?? ''), $tz);
            if (!$local) throw new RuntimeException('Choose the date and time to post.');
            if ($local < new DateTimeImmutable('+2 minutes', $tz)) throw new RuntimeException('Pick a time in the future.');
            $whenUtc = $local->setTimezone($utc);
        }

        // Photos: images only, a few per post, checked by content not name.
        $images = [];
        $files  = $_FILES['photos'] ?? null;
        if (is_array($files) && is_array($files['name'] ?? null)) {
            $n = count($files['name']);
            for ($i = 0; $i < $n; $i++) {
                if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
                if ($files['error'][$i] !== UPLOAD_ERR_OK) throw new RuntimeException('A photo did not upload. Try again.');
                if (count($images) >= POSTIZ_MAX_PHOTOS) throw new RuntimeException('Add up to ' . POSTIZ_MAX_PHOTOS . ' photos per post.');
                if ($files['size'][$i] > POSTIZ_MAX_BYTES) throw new RuntimeException('Each photo must be under 10 MB.');
                $tmp  = $files['tmp_name'][$i];
                $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
                $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
                if ($ext === null || !is_uploaded_file($tmp)) throw new RuntimeException('Photos must be JPG, PNG or WebP.');
                $images[] = postiz_upload($tmp, 'lg-' . bin2hex(random_bytes(6)) . '.' . $ext, $mime);
            }
        }
        if (!$images && array_filter($channels, static fn($c) => str_starts_with($c['identifier'], 'instagram'))) {
            throw new RuntimeException('Instagram needs at least one photo.');
        }

        postiz_create_post($content, $channels, $whenUtc, $images);
        $names = implode(', ', array_map(static fn($c) => $c['name'], $channels));
        flash_set('ok', $whenUtc
            ? 'Scheduled for ' . $whenUtc->setTimezone($tz)->format('D j M, g:i A') . ' on ' . $names . '.'
            : 'Posting now to ' . $names . '. It can take a minute to appear.');
        redirect($self);
    } catch (RuntimeException $ex) {
        flash_set('error', $ex->getMessage());
        $_SESSION['postiz_draft'] = ['content' => (string)($_POST['content'] ?? ''), 'channels' => (array)($_POST['channels'] ?? [])];
        redirect($self);
    }
}

// First admin visit sets Postiz up by itself: no button, no sign-up.
if ($isAdmin && !postiz_configured() && postiz_base_url() !== '' && empty($_SESSION['postiz_setup_tried'])) {
    $_SESSION['postiz_setup_tried'] = true;
    try {
        postiz_auto_setup((string)app_setting('app_name', 'Little Graduates'));
        flash_set('ok', 'Social media is set up. Now connect the school\'s pages below.');
    } catch (RuntimeException $ex) {
        flash_set('error', $ex->getMessage());
    }
    redirect($self);
}

$draft = $_SESSION['postiz_draft'] ?? ['content' => '', 'channels' => []];
unset($_SESSION['postiz_draft']);

$error = '';
$channels = $upcoming = $recent = [];
if (postiz_configured()) {
    try {
        $channels = array_values(array_filter(postiz_integrations(), static fn($c) => !$c['disabled']));
        $now   = new DateTimeImmutable('now', $utc);
        $posts = postiz_list_posts($now->modify('-14 days'), $now->modify('+60 days'));
        foreach ($posts as $p) {
            $t = $p['date'] !== '' ? new DateTimeImmutable($p['date']) : $now;
            if ($t > $now && !in_array($p['state'], ['PUBLISHED', 'ERROR'], true)) $upcoming[] = $p + ['t' => $t];
            else $recent[] = $p + ['t' => $t];
        }
        usort($upcoming, static fn($a, $b) => $a['t'] <=> $b['t']);
        $recent = array_slice($recent, 0, 15);
    } catch (RuntimeException $ex) {
        $error = $ex->getMessage();
    }
}

$defaultAt = (new DateTimeImmutable('tomorrow 10:00', $tz))->format('Y-m-d\TH:i');
$minAt     = (new DateTimeImmutable('+5 minutes', $tz))->format('Y-m-d\TH:i');
$pageTitle = 'Social media';
require __DIR__ . '/../includes/header.php';

$stateLabel = static function (string $s): array {
    return match ($s) {
        'PUBLISHED' => ['Posted', 'pill-ok'],
        'ERROR'     => ['Failed', 'pill-warn'],
        'DRAFT'     => ['Draft', ''],
        default     => ['Scheduled', ''],
    };
};
?>

<div class="page-head">
    <div>
        <h1>Social media</h1>
        <p class="muted">Write once, post to the school's Facebook, Instagram and other pages.</p>
    </div>
</div>

<?php if (!postiz_configured()): ?>
    <div class="empty">
        <?php if (!$isAdmin): ?>
            <p>Social media isn't set up yet. Ask an admin to set it up.</p>
        <?php elseif (postiz_base_url() === ''): ?>
            <p>Social media isn't set up yet. Add the Postiz address as <strong>Social Media URL</strong> in <a href="/admin.php#app-settings">App settings</a>, then come back here.</p>
        <?php else: ?>
            <p>One step left: MTT sets up the school's social media account by itself. Nobody needs to sign up anywhere.</p>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="setup">
                <button class="btn btn-primary" type="submit">Set up Social media</button>
            </form>
        <?php endif; ?>
    </div>
<?php elseif ($error !== ''): ?>
    <div class="empty"><p><?= e($error) ?></p></div>
<?php else: ?>

<?php if (!$channels): ?>
    <div class="empty">
        <p>No social pages are connected yet.<?= $isAdmin ? ' Connect the school\'s pages below.' : ' Ask an admin to connect the school\'s pages.' ?></p>
    </div>
<?php else: ?>
<form method="post" class="card social-compose" enctype="multipart/form-data">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="create">
    <div class="field">
        <label for="sc-content">Post</label>
        <textarea id="sc-content" name="content" rows="5" maxlength="2200" required
                  placeholder="What happened at Little Graduates today?"><?= e((string)$draft['content']) ?></textarea>
    </div>
    <div class="field">
        <label for="sc-photos">Photos <span class="muted small">(up to <?= POSTIZ_MAX_PHOTOS ?>, JPG/PNG, needed for Instagram)</span></label>
        <input id="sc-photos" type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple>
    </div>
    <fieldset class="social-channels">
        <legend>Post to</legend>
        <?php foreach ($channels as $ch):
            $checked = !$draft['channels'] || in_array($ch['id'], (array)$draft['channels'], true); ?>
            <label class="social-opt social-channel">
                <input type="checkbox" name="channels[]" value="<?= e($ch['id']) ?>" <?= $checked ? 'checked' : '' ?>>
                <?php if ($ch['picture'] !== ''): ?><img src="<?= e($ch['picture']) ?>" alt="" width="24" height="24" loading="lazy" referrerpolicy="no-referrer"><?php endif; ?>
                <span><?= e($ch['name']) ?> <span class="muted small"><?= e(postiz_platform_label($ch['identifier'])) ?></span></span>
            </label>
        <?php endforeach; ?>
    </fieldset>
    <fieldset class="social-when">
        <legend>When</legend>
        <label class="social-opt"><input type="radio" name="when" value="now"> <span>Post now</span></label>
        <label class="social-opt"><input type="radio" name="when" value="schedule" checked> <span>Schedule for</span></label>
        <input type="datetime-local" name="at" value="<?= e($defaultAt) ?>" min="<?= e($minAt) ?>" aria-label="Date and time to post">
    </fieldset>
    <div class="actions">
        <button class="btn btn-primary" type="submit">Save post</button>
    </div>
</form>
<?php endif; ?>

<h2 class="section-h-spaced">Scheduled</h2>
<?php if (!$upcoming): ?>
    <p class="muted">Nothing scheduled.</p>
<?php else: ?>
    <ul class="card social-list">
        <?php foreach ($upcoming as $p): [$label, $tone] = $stateLabel($p['state']); ?>
            <li class="social-item">
                <div>
                    <strong><?= e($p['t']->setTimezone($tz)->format('D j M, g:i A')) ?></strong>
                    · <?= e($p['channel'] ?: postiz_platform_label($p['identifier'])) ?>
                    <span class="pill <?= e($tone) ?>"><?= e($label) ?></span>
                    <p class="social-text"><?= nl2br(e(mb_strimwidth($p['content'], 0, 280, '…'))) ?></p>
                </div>
                <form method="post" onsubmit="return confirm('Remove this post from the schedule?');">
                    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="post_id" value="<?= e($p['id']) ?>">
                    <button class="btn btn-ghost btn-small" type="submit">Remove</button>
                </form>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<h2 class="section-h-spaced">Recent</h2>
<?php if (!$recent): ?>
    <p class="muted">No posts in the last two weeks.</p>
<?php else: ?>
    <ul class="card social-list">
        <?php foreach ($recent as $p): [$label, $tone] = $stateLabel($p['state'] ?: 'PUBLISHED'); ?>
            <li class="social-item">
                <div>
                    <strong><?= e($p['t']->setTimezone($tz)->format('D j M, g:i A')) ?></strong>
                    · <?= e($p['channel'] ?: postiz_platform_label($p['identifier'])) ?>
                    <span class="pill <?= e($tone) ?>"><?= e($label) ?></span>
                    <p class="social-text"><?= nl2br(e(mb_strimwidth($p['content'], 0, 280, '…'))) ?></p>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<?php if ($isAdmin): ?>
    <h2 class="section-h-spaced">Connect a page</h2>
    <p class="muted small">Admins only. You sign in to the network once and come straight back here.</p>
    <div class="social-connect">
        <?php foreach (postiz_connectable() as $prov => $label): ?>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="connect">
                <input type="hidden" name="provider" value="<?= e($prov) ?>">
                <button class="btn btn-ghost" type="submit">+ <?= e($label) ?></button>
            </form>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
