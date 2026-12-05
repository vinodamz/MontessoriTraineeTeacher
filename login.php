<?php
/**
 * login.php — unified PIN login.
 *   GET  → profile-card landing + numpad PIN modal.
 *   POST → AJAX endpoint. Expects { user_id, pin, _csrf }.
 *          Returns JSON { ok:true, redirect } or { ok:false, error }.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

start_session_once();

/**
 * Where to send someone once they're in.
 *
 * ?next= lets a page bounce through login and get the visitor back — the
 * OAuth authorize endpoint needs this, because a consent screen is useless
 * if signing in dumps you on the dashboard instead.
 *
 * Only a same-site path is ever accepted: it must begin with a single "/"
 * and carry no scheme, host or backslash. "//evil.example" and
 * "https://evil.example" are both rejected, so this cannot be turned into an
 * open redirect that lends the school's domain to a phishing link.
 */
function login_next_is_safe(string $p): bool
{
    if ($p === '' || $p[0] !== '/') return false;      // must be a local path
    if (str_starts_with($p, '//')) return false;       // protocol-relative
    if (strpbrk($p, "\\\r\n\t") !== false) return false;
    if (preg_match('~^/+[a-z][a-z0-9+.-]*:~i', $p)) return false;
    return true;
}

if (isset($_GET['next'])) {
    $next = (string)$_GET['next'];
    if (login_next_is_safe($next)) $_SESSION['_login_next'] = $next;
}

/** Consume the stored destination — one login, one bounce. */
function login_next_target(): string
{
    $t = (string)($_SESSION['_login_next'] ?? '');
    unset($_SESSION['_login_next']);
    return login_next_is_safe($t) ? $t : '/index.php';
}

if (current_user()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'redirect' => login_next_target()]);
        exit;
    }
    redirect(login_next_target());
}

// ---------- POST: AJAX PIN verification ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');

    if (!hash_equals($_SESSION['_csrf'] ?? '', $_POST['_csrf'] ?? '')) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Session expired — refresh the page.']);
        exit;
    }

    $userId = isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
    $pin    = preg_replace('/\D/', '', $_POST['pin'] ?? '');
    $cfg    = app_config();

    $now       = time();
    $tries     = (int)($_SESSION['_pin_tries'] ?? 0);
    $lockUntil = (int)($_SESSION['_pin_lock_until'] ?? 0);
    if ($lockUntil > $now) {
        http_response_code(429);
        echo json_encode(['ok' => false, 'error' => 'Too many tries. Wait ' . ($lockUntil - $now) . 's.']);
        exit;
    }

    if ($userId <= 0 || strlen($pin) < 4 || strlen($pin) > 6) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Enter a 4–6 digit PIN.']);
        exit;
    }

    $stmt = db()->prepare("SELECT id, name, role, modules, pin_hash FROM users WHERE id = :id AND active = 1");
    $stmt->execute([':id' => $userId]);
    $u = $stmt->fetch();

    if (!$u || !password_verify($pin, $u['pin_hash'])) {
        usleep(random_int(120000, 280000));
        $tries++;
        $_SESSION['_pin_tries'] = $tries;
        if ($tries >= ($cfg['app']['max_pin_tries'] ?? 5)) {
            $_SESSION['_pin_lock_until'] = $now + ($cfg['app']['lock_seconds'] ?? 30);
            $_SESSION['_pin_tries'] = 0;
        }
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Wrong PIN']);
        exit;
    }

    if (password_needs_rehash($u['pin_hash'], PASSWORD_DEFAULT)) {
        $upd = db()->prepare("UPDATE users SET pin_hash = :h WHERE id = :id");
        $upd->execute([':h' => password_hash($pin, PASSWORD_DEFAULT), ':id' => $u['id']]);
    }

    session_regenerate_id(true);
    $_SESSION['user_id']      = (int)$u['id'];
    $_SESSION['user_name']    = $u['name'];
    $_SESSION['user_role']    = $u['role'];
    $_SESSION['user_modules'] = user_modules_from_row($u);
    $_SESSION['_pin_tries']      = 0;
    $_SESSION['_pin_lock_until'] = 0;
    // 30-day "remember this device" cookie so shared-hosting session GC and
    // phone-browser restarts stop demanding a fresh login every time.
    remember_issue((int)$u['id']);

    echo json_encode(['ok' => true, 'redirect' => login_next_target()]);
    exit;
}

// ---------- GET: render landing ----------
$cfg = app_config();

// Bootstrap gate: if the unified `users` table isn't fully in place yet
// (missing entirely, or present without the `modules` column from a legacy
// LG schema), every query below would 500. Render a one-shot "Run setup"
// page instead — the user clicks through to /migrate.php which runs
// without auth specifically for this case.
if (!users_table_is_unified()) {
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Setup needed — <?= e(app_name()) ?></title>
        <link rel="stylesheet" href="/assets/css/tasks.css?v=<?= e(asset_version()) ?>">
        <link rel="stylesheet" href="/assets/css/style.css?v=<?= e(asset_version()) ?>">
    </head>
    <body>
    <main class="container">
        <h1>One-time database upgrade needed</h1>
        <p>The new unified app is deployed, but the database is still on the old schema.</p>
        <p>Click below to run the migration. It's safe — every step is idempotent,
           and your existing teachers, students, and assessments are preserved.</p>
        <p style="margin-top: 1.5rem;">
            <a class="btn btn-primary" href="/migrate.php">Run database upgrade</a>
        </p>
        <p class="muted" style="margin-top: 2rem; font-size: .9rem;">
            After it finishes, come back to <a href="/login.php">/login.php</a> and sign in with your existing PIN.
        </p>
    </main>
    </body>
    </html>
    <?php
    exit;
}

$users = db()->query("
    SELECT id, name, role, modules
    FROM users
    WHERE active = 1
    ORDER BY (role = 'admin') DESC, name ASC
")->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#F7F6F3">
    <title>Sign in — <?= e(app_name()) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="/assets/css/tasks.css?v=<?= e(asset_version()) ?>">
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= e(asset_version()) ?>">
</head>
<body class="landing calm-login">
<main class="login-shell" id="loginContent">
    <section class="login-panel" aria-labelledby="loginTitle">
        <a href="/login.php" class="brand login-brand"><img src="/assets/img/logo.png" alt="" class="brand-logo"><span class="brand-mark"><?= e(app_name()) ?></span></a>
        <div class="login-welcome">
            <h1 id="loginTitle"><?= (int)date('G') < 12 ? 'Good morning' : ((int)date('G') < 17 ? 'Good afternoon' : 'Good evening') ?></h1>
            <p>Tap your name, then your PIN.</p>
        </div>
    <?php if (!$users): ?>
        <div class="empty">
            <p>No active users yet. Open <code>/install.php</code> to create the first admin.</p>
        </div>
    <?php else: ?>
        <label class="login-find" for="profileSearch">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="10.5" cy="10.5" r="7.5"/><path d="m16 16 5 5"/></svg>
            <span class="sr-only">Find your name</span><input type="search" id="profileSearch" placeholder="Find your name" autocomplete="off" aria-controls="profileResults" aria-describedby="loginStatus">
        </label>
        <p id="loginStatus" class="login-status" role="status">Start typing your name to find your profile.</p>
        <section id="recentProfiles" class="login-recents" aria-labelledby="recentProfilesTitle" hidden>
            <div class="login-section-heading"><h2 id="recentProfilesTitle">Used on this device</h2><button type="button" id="clearRecent">Clear history</button></div>
            <ul id="recentProfileList" class="login-recent-grid"></ul>
        </section>
        <section id="profileResults" class="login-results" aria-labelledby="profileResultsTitle" hidden>
        <h2 id="profileResultsTitle">Matching names</h2>
        <ul class="profile-grid" role="list">
            <?php foreach ($users as $u): ?>
                <li>
                    <button type="button"
                            class="profile-card"
                            data-uid="<?= (int)$u['id'] ?>"
                            data-name="<?= e($u['name']) ?>">
                        <span class="profile-avatar"><?= e(user_initials($u['name'])) ?></span>
                        <span class="profile-meta">
                            <span class="profile-name"><?= e($u['name']) ?></span>
                            <span class="profile-role"><?= e(role_label($u['role'])) ?></span>
                        </span>
                    </button>
                </li>
            <?php endforeach; ?>
        </ul>
        </section>
        <noscript><p class="flash">Enable JavaScript to search for your name and enter your PIN.</p></noscript>
    <?php endif; ?>
        <p class="login-help">Forgot your PIN? Ask the school office.</p>
    </section>
    <aside class="login-art" aria-hidden="true">
        <img src="/assets/img/montessori-login.png" width="1254" height="1254" alt="" loading="lazy" decoding="async">
        <div><p>Little Graduates</p><h2>A calm start.<br>A purposeful day.</h2></div>
    </aside>
</main>

<div class="pin-overlay" id="pinOverlay" hidden>
    <div class="pin-modal" role="dialog" aria-modal="true" aria-labelledby="pinHello" aria-describedby="pinPrompt" tabindex="-1">
        <span class="pin-handle" aria-hidden="true"></span>
        <button class="pin-close" type="button" aria-label="Close" id="pinClose">&times;</button>
        <div class="pin-person"><span class="pin-person-avatar" id="pinAvatar" aria-hidden="true"></span><p class="pin-hello" id="pinHello">Enter your PIN</p></div>
        <p class="pin-prompt" id="pinPrompt">Use your 4–6 digit PIN.</p>
        <div class="pin-dots" id="pinDots" aria-hidden="true">
            <span></span><span></span><span></span><span></span><span></span><span></span>
        </div>
        <span id="pinProgress" class="sr-only" role="status">No digits entered.</span>
        <p class="pin-error" id="pinError" role="alert">&nbsp;</p>
        <div class="numpad" id="numpad">
            <?php foreach ([1,2,3,4,5,6,7,8,9] as $n): ?>
                <button type="button" class="key" data-k="<?= $n ?>"><?= $n ?></button>
            <?php endforeach; ?>
            <button type="button" class="key key-ghost" data-k="clear">Clear</button>
            <button type="button" class="key" data-k="0">0</button>
            <button type="button" class="key key-ghost" data-k="back" aria-label="Delete last digit">⌫</button>
        </div>
        <button type="button" id="pinSubmit" class="btn btn-primary pin-submit" disabled>Sign in</button>
        <p class="pin-help">Forgot your PIN? Ask the school office.</p>
    </div>
</div>

<script>window.LG_CSRF = <?= json_encode(csrf_token()) ?>;</script>
<script src="/assets/js/login.js?v=<?= e(asset_version()) ?>"></script>
</body>
</html>
