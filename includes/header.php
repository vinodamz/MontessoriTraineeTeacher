<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/notify.php';
$cfg  = app_config();
$user = current_user();
$v    = asset_version();
$unreadCount = $user ? unread_count((int)$user['id']) : 0;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#F7F6F3">
    <meta name="csrf-token" content="<?= e(function_exists('csrf_token') ? csrf_token() : '') ?>">
    <meta name="school-name" content="<?= e(function_exists('crm_school_full_name') ? crm_school_full_name() : app_name()) ?>">
    <title><?= e($pageTitle ?? app_name()) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="/assets/css/tasks.css?v=<?= e($v) ?>">
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= e($v) ?>">
    <?php if (!empty($_SESSION['_app_workspace'])): ?>
    <link rel="stylesheet" href="/assets/css/app-workspace.css?v=<?= e($v) ?>">
    <script src="/assets/js/app-workspace.js?v=<?= e($v) ?>" defer data-user="<?= (int)($user['id'] ?? 0) ?>"></script>
    <?php endif; ?>
</head>
<body<?= isset($bodyClass) ? ' class="' . e($bodyClass) . '"' : '' ?>>
<header class="topbar">
    <a href="/index.php" class="brand">
        <img src="/assets/img/logo.png" alt="" class="brand-logo">
        <span class="brand-mark"><?= e(app_name()) ?></span>
    </a>
    <?php if ($user): ?>
        <?php /* Phones: the nav folds behind a Menu button (CSS-only toggle,
                  works without JavaScript). Wider screens ignore it. */ ?>
        <input type="checkbox" id="nav-toggle" class="nav-toggle" aria-label="Show menu">
        <label for="nav-toggle" class="nav-toggle-btn">
            <span class="nav-toggle-bars" aria-hidden="true"></span>
            <span>Menu</span>
        </label>
        <nav>
            <?php if ($user['role'] === 'teacher'
                      && (user_has_module($user, 'students') || user_has_module($user, 'montessori'))):
                // Teacher nav (Phase 1): the daily loop up front, everything
                // else folded into one More menu. Admins keep the full nav.
                $teacherExtras = [];
                foreach ([
                    'tasks'       => ['Tasks',       '/tasks/index.php'],
                    'montessori'  => ['Assessment',  '/assessment/index.php'],
                    'crm'         => ['Admissions',  '/crm/index.php'],
                    'recruitment' => ['Recruitment', '/recruitment/index.php'],
                    'staff'       => ['Staff',       '/staff/index.php'],
                    'expenses'    => ['Expenses',    '/expenses/index.php'],
                    'fees'        => ['Fees',        '/fees/index.php'],
                    'logbook'     => ['Logbook',     '/logbook/index.php'],
                    'inventory'   => ['Inventory',   '/inventory/index.php'],
                    'materials'   => ['Materials',   '/materials/daily.php'],
                    'plans'       => ['Weekly Plans','/plans/index.php'],
                    'daycare'     => ['Daycare',     '/daycare/index.php'],
                    'transport'   => ['Transport',   '/transport/index.php'],
                    'wacrm'       => ['WACRM',       '/wacrm/index.php'],
                    'n8n'         => ['n8n',         '/n8n/index.php'],
                ] as $mk => [$mLabel, $mHref]) {
                    if ($mk === 'plans') {
                        // Dual-gated like materials daily: module OR weekly_plan duty.
                        require_once __DIR__ . '/plans.php';
                        if (!plan_can_access($user)) continue;
                    } elseif (!user_has_module($user, $mk)) {
                        continue;
                    }
                    $teacherExtras[] = [$mLabel, $mHref];
                }
            ?>
                <a href="/today.php">My Day</a>
                <a href="<?= user_has_module($user, 'students') ? '/students/index.php' : '/assessment/index.php' ?>">My Class</a>
                <details class="more-menu">
                    <summary>More ▾</summary>
                    <div class="more-menu-list">
                        <?php /* Applying for your own leave is not a module and not a
                                  management function, so it belongs here unconditionally.
                                  Anyone with the staff module reaches the same page
                                  through Staff, listed above, and does not need it twice. */ ?>
                        <?php if (!user_has_module($user, 'staff')): ?>
                            <a href="/staff/leave.php">My leave</a>
                        <?php endif; ?>
                        <a href="/duties/index.php">My duties</a>
                        <?php foreach ($teacherExtras as [$mLabel, $mHref]): ?>
                            <a href="<?= e($mHref) ?>"><?= e($mLabel) ?></a>
                        <?php endforeach; ?>
                        <a href="/index.php?all=1">All apps</a>
                    </div>
                </details>
            <?php else: ?>
            <a href="/index.php">Home</a>
            <a href="/duties/index.php">My duties</a>
            <?php if (user_has_module($user, 'tasks')): ?>
                <a href="/tasks/index.php">Tasks</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'montessori')): ?>
                <a href="/assessment/index.php">Assessment</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'students')): ?>
                <a href="/students/index.php">Students</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'crm')): ?>
                <a href="/crm/index.php">Admissions</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'recruitment')): ?>
                <a href="/recruitment/index.php">Recruitment</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'staff')): ?>
                <a href="/staff/index.php">Staff</a>
            <?php else: ?>
                <?php /* Applying for your own leave is not a management function,
                          so everyone gets a way in. Those with the staff module
                          reach the same page through Staff. */ ?>
                <a href="/staff/leave.php">My leave</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'expenses')): ?>
                <a href="/expenses/index.php">Expenses</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'fees')): ?>
                <a href="/fees/index.php">Fees</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'logbook')): ?>
                <a href="/logbook/index.php">Logbook</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'inventory')): ?>
                <a href="/inventory/index.php">Inventory</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'materials')): ?>
                <a href="/materials/daily.php">Materials</a>
            <?php endif; ?>
            <?php
                require_once __DIR__ . '/plans.php';
                if (plan_can_access($user)):
            ?>
                <a href="/plans/index.php">Weekly Plans</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'daycare')): ?>
                <a href="/daycare/index.php">Daycare</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'transport')): ?>
                <a href="/transport/index.php">Transport</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'wacrm')): ?>
                <a href="/wacrm/index.php">WACRM</a>
            <?php endif; ?>
            <?php if (user_has_module($user, 'n8n')): ?>
                <a href="/n8n/index.php">n8n</a>
            <?php endif; ?>
            <?php if ($user['role'] === 'admin'): ?>
                <a href="/feedback/index.php">Feedback</a>
                <a href="/surveys/index.php">Surveys</a>
                <a href="/grades.php">Grades</a>
                <a href="/mcp_admin.php">MCP API</a>
                <a href="/admin.php">Admin</a>
            <?php endif; ?>
            <?php endif; /* teacher vs full nav */ ?>
            <a href="/notifications.php" class="bell" title="Notifications" aria-label="Notifications<?= $unreadCount > 0 ? ' (' . $unreadCount . ' unread)' : '' ?>">
                <span class="bell-icon" aria-hidden="true">🔔</span>
                <?php if ($unreadCount > 0): ?>
                    <span class="bell-badge"><?= $unreadCount > 99 ? '99+' : (int)$unreadCount ?></span>
                <?php endif; ?>
            </a>
            <span class="who" style="--card: <?= e(user_color((int)$user['id'])) ?>;">
                <span class="who-avatar"><?= e(user_initials($user['name'])) ?></span>
                <span>
                    <span class="who-name"><?= e(first_name($user['name'])) ?></span><br>
                    <span class="who-role"><?= e(role_label($user['role'])) ?></span>
                </span>
            </span>
            <a href="/logout.php" class="who-out">Log out</a>
        </nav>
    <?php endif; ?>
</header>
<main class="container<?= !empty($wideLayout) ? ' wide' : '' ?>">
<?php foreach (flash_get() as $f): ?>
    <div class="flash flash-<?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
<?php endforeach; ?>
