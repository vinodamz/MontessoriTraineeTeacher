<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/notify.php';
$cfg = app_config();
$user = current_user();
$v = asset_version();
$unreadCount = $user ? unread_count((int)$user['id']) : 0;
$navGroups = [];
$phoneItems = [];
$navPath = parse_url($_SERVER['REQUEST_URI'] ?? '/index.php', PHP_URL_PATH) ?: '/index.php';
$navIcons = [
    'home' => 'M3 10.5 12 3l9 7.5V21h-6v-6H9v6H3z',
    'users' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M22 21v-2a4 4 0 0 0-3-4',
    'check' => 'M9 11l3 3L22 4M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11',
    'calendar' => 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14H3V6a2 2 0 0 1 2-2z',
    'write' => 'M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z',
    'book' => 'M12 5v16M12 5C8 2 4 3 2 4v16c4-2 7-1 10 1 3-2 6-3 10-1V4c-2-1-6-2-10 1z',
    'box' => 'M21 8 12 3 3 8v8l9 5 9-5zM3 8l9 5 9-5M12 13v8',
    'list' => 'M9 6h12M9 12h12M9 18h12M4 6h.01M4 12h.01M4 18h.01',
    'person' => 'M20 21a8 8 0 0 0-16 0M12 13a5 5 0 1 0 0-10 5 5 0 0 0 0 10',
    'money' => 'M6 4h12M6 9h12M9 4c4 0 6 2 6 5s-3 5-6 5H8l7 7',
    'bus' => 'M5 17h14V6a2 2 0 0 0-2-2H7a2 2 0 0 0-2 2zM5 11h14M7 20v-3M17 20v-3',
    'inbox' => 'M22 12h-6l-2 3h-4l-2-3H2M5 5h14l3 7v7H2v-7z',
    'search' => 'M21 21l-5-5M18 10a8 8 0 1 0-16 0 8 8 0 0 0 16 0',
    'menu' => 'M4 6h16M4 12h16M4 18h16',
    'close' => 'M6 6l12 12M18 6 6 18',
];
$navIcon = static function (string $name) use ($navIcons): string {
    return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $navIcons[$name] . '"></path></svg>';
};
if ($user) {
    require_once __DIR__ . '/plans.php';
    $isNavAdmin = $user['role'] === 'admin';
    $isNavTeacher = $user['role'] === 'teacher';
    $hasClass = user_has_module($user, 'students') || user_has_module($user, 'montessori');
    $canNavSearch = $hasClass || user_has_module($user, 'staff');
    $navHome = ($isNavTeacher || $user['role'] === 'non_teaching') ? '/today.php' : '/index.php';
    $navClass = user_has_module($user, 'students') ? '/students/index.php' : '/assessment/index.php';
    // Build every module link through the original gate, including the duty-based Plans exception.
    $moduleLinks = [];
    foreach ([
        'tasks' => ['Tasks', '/tasks/index.php', 'list'],
        'montessori' => ['Assessment', '/assessment/index.php', 'book'],
        'students' => ['Students', '/students/index.php', 'users'],
        'crm' => ['Admissions', '/crm/home.php', 'users'],
        'recruitment' => ['Recruitment', '/recruitment/index.php', 'person'],
        'staff' => ['Staff', '/staff/index.php', 'person'],
        'expenses' => ['Expenses', '/expenses/index.php', 'money'],
        'fees' => ['Fees', '/fees/index.php', 'money'],
        'logbook' => ['Logbook', '/logbook/index.php', 'book'],
        'inventory' => ['Inventory', '/inventory/index.php', 'box'],
        'materials' => ['Materials', '/materials/daily.php', 'box'],
        'plans' => ['Weekly plans', '/plans/index.php', 'calendar'],
        'daycare' => ['Daycare', '/daycare/index.php', 'users'],
        'transport' => ['Transport', '/transport/index.php', 'bus'],
        'wacrm' => ['WhatsApp', '/wacrm/index.php', 'inbox'],
        'n8n' => ['n8n', '/n8n/index.php', 'list'],
        'postiz' => ['Social media', '/postiz/index.php', 'calendar'],
    ] as $module => $link) {
        if ($module === 'plans' ? plan_can_access($user) : user_has_module($user, $module)) {
            $moduleLinks[$module] = $link;
        }
    }
    $takeModules = static function (array $keys) use ($moduleLinks): array {
        return array_values(array_intersect_key($moduleLinks, array_flip($keys)));
    };
    if ($isNavAdmin) {
        $navGroups = [
            'Today' => [['Home', '/index.php', 'home'], ['Inbox', '/notifications.php', 'inbox']],
            'Children' => array_merge($takeModules(['students']), [['Attendance', '/students/attendance.php', 'check']], $takeModules(['montessori', 'plans'])),
            'Admissions' => $takeModules(['crm', 'wacrm']),
            'People' => array_merge($takeModules(['staff']), [['Leave', '/staff/leave.php', 'calendar'], ['Payroll', '/staff/payroll.php', 'money']], $takeModules(['recruitment'])),
            'Operations' => array_merge([['My duties', '/duties/index.php', 'check']], $takeModules(['tasks', 'transport', 'materials', 'inventory', 'logbook', 'daycare', 'n8n', 'postiz'])),
            'Money' => $takeModules(['fees', 'expenses']),
            'More' => [['Feedback', '/feedback/index.php', 'inbox'], ['Surveys', '/surveys/index.php', 'list'], ['Grades', '/grades.php', 'book'], ['MCP API', '/mcp_admin.php', 'list'], ['Admin', '/admin.php', 'person']],
        ];
    } else {
        $daily = [['Today', $navHome, 'home']];
        if ($isNavTeacher && $hasClass) $daily[] = ['My class', $navClass, 'users'];
        // The observation route offers a chooser within the existing child scope.
        if ($isNavTeacher && isset($moduleLinks['montessori'])) {
            $daily[] = ['Observations', '/assessment/observe.php', 'write'];
            $daily[] = $moduleLinks['montessori'];
        }
        if ($isNavTeacher) $daily = array_merge($daily, $takeModules(['plans', 'materials']));
        $daily[] = ['Tasks and duties', '/duties/index.php', 'check'];
        $daily[] = ['My leave', '/staff/leave.php', 'calendar'];
        $usedLinks = array_column($daily, 1);
        $more = array_values(array_filter($moduleLinks, static function (array $link) use ($usedLinks): bool { return !in_array($link[1], $usedLinks, true); }));
        $more[] = ['All apps', '/index.php?all=1', 'box'];
        $navGroups = ['My day' => $daily, 'More' => $more];
    }
    $phoneItems = [['Today', $navHome, 'home']];
    if ($isNavTeacher) {
        $phoneItems[] = $hasClass ? ['Class', $navClass, 'users'] : ['Duties', '/duties/index.php', 'check'];
        $phoneItems[] = isset($moduleLinks['montessori']) ? ['Observe', '/assessment/observe.php', 'write'] : ['Leave', '/staff/leave.php', 'calendar'];
    } elseif ($isNavAdmin) {
        $phoneItems[] = ['Children', '/students/index.php', 'users'];
        $phoneItems[] = ['Inbox', '/notifications.php', 'inbox'];
    } else {
        $phoneItems[] = ['Duties', '/duties/index.php', 'check'];
        $phoneItems[] = ['Leave', '/staff/leave.php', 'calendar'];
    }
    // Exact destinations win over section parents (Attendance before Students,
    // Leave before Staff). Select one link even when two labels share a URL.
    $activeNavLink = null;
    $activePrefixLength = 0;
    foreach ($navGroups as $links) {
        foreach ($links as $link) {
            if (isset($link[3]) || strpos($link[1], '?') !== false) continue;
            if ($navPath === $link[1]) {
                $activeNavLink = $link;
                break 2;
            }
            // Section homes (…/index.php, or …/home.php for Admissions) also
            // light up for every other page in their folder.
            if (!preg_match('~^(/.+/)(?:index|home)\.php$~', $link[1], $section)) continue;
            $prefix = $section[1];
            if ($prefix === '/' || strpos($navPath, $prefix) !== 0) continue;
            if (strlen($prefix) > $activePrefixLength) {
                $activeNavLink = $link;
                $activePrefixLength = strlen($prefix);
            }
        }
    }
    $navActive = static function (array $link) use ($activeNavLink): bool {
        return $activeNavLink !== null && $link === $activeNavLink;
    };
    $renderNavLink = static function (array $link) use ($navActive, $navIcon): void {
        ?><a class="workspace-nav-link" href="<?= e($link[1]) ?>"<?= $navActive($link) ? ' aria-current="page"' : '' ?><?= isset($link[3]) ? ' title="' . e($link[3]) . '"' : '' ?>><?= $navIcon($link[2]) ?><span><?= e($link[0]) ?></span></a><?php
    };
}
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
    <?php if ($user): ?><script src="/assets/js/navigation.js?v=<?= e($v) ?>" defer></script><?php endif; ?>
    <?php if (!empty($_SESSION['_app_workspace'])): ?>
    <link rel="stylesheet" href="/assets/css/app-workspace.css?v=<?= e($v) ?>">
    <script src="/assets/js/app-workspace.js?v=<?= e($v) ?>" defer data-user="<?= (int)($user['id'] ?? 0) ?>"></script>
    <?php endif; ?>
</head>
<body class="<?= e(trim(($bodyClass ?? '') . ($user ? ' has-workspace-nav' : ''))) ?>">
<?php if ($user): ?>
<a class="workspace-skip" href="#main-content">Skip to content</a>
<header class="workspace-topbar">
    <a href="<?= e($navHome) ?>" class="brand"><img src="/assets/img/logo.png" alt="" class="brand-logo"><span class="brand-mark"><?= e(app_name()) ?></span></a>
    <div class="workspace-top-actions">
        <?php if ($canNavSearch): ?><button class="workspace-icon-button" type="button" data-search-open aria-label="Search school" hidden><?= $navIcon('search') ?></button><?php endif; ?>
        <button class="workspace-icon-button" type="button" data-nav-open aria-controls="workspace-navigation" aria-expanded="false" aria-label="Open navigation" hidden><?= $navIcon('menu') ?></button>
    </div>
</header>
<button class="workspace-backdrop" type="button" data-nav-close aria-label="Close navigation" hidden></button>
<aside class="workspace-sidebar" id="workspace-navigation" aria-label="School navigation">
    <div class="workspace-sidebar-brand"><a href="<?= e($navHome) ?>" class="brand"><img src="/assets/img/logo.png" alt="" class="brand-logo"><span class="brand-mark"><?= e(app_name()) ?></span></a><button class="workspace-icon-button workspace-drawer-close" type="button" data-nav-close aria-label="Close navigation" hidden><?= $navIcon('close') ?></button></div>
    <?php if ($canNavSearch): ?><button type="button" class="workspace-search-trigger" data-search-open hidden><?= $navIcon('search') ?><span>Search anything</span><kbd>⌘ K</kbd></button><?php endif; ?>
    <nav class="workspace-navigation" aria-label="<?= $isNavAdmin ? 'Admin' : ($isNavTeacher ? 'Teacher' : 'Staff') ?>">
        <?php foreach ($navGroups as $group => $links): if (!$links) continue; ?>
            <?php if ($group === 'More'): ?>
                <details class="workspace-more"<?= array_filter($links, $navActive) ? ' open' : '' ?>><summary>More</summary><div class="workspace-nav-group"><?php foreach ($links as $link) $renderNavLink($link); ?></div></details>
            <?php else: ?>
                <div class="workspace-nav-group"><h2><?= e($group) ?></h2><?php foreach ($links as $link) $renderNavLink($link); ?></div>
            <?php endif; ?>
        <?php endforeach; ?>
    </nav>
    <div class="workspace-account">
        <div class="workspace-person"><span class="workspace-avatar"><?= e(user_initials($user['name'])) ?></span><div><strong><?= e(first_name($user['name'])) ?></strong><span><?= e(role_label($user['role'])) ?></span></div></div>
        <a href="/notifications.php">Notifications<?= $unreadCount ? ' (' . (int)$unreadCount . ')' : '' ?></a>
        <a href="/notification_preferences.php">Notification preferences</a>
        <a href="/logout.php">Log out</a>
    </div>
</aside>
<nav class="workspace-tabs" aria-label="Quick navigation">
    <?php foreach ($phoneItems as $link):
        $phoneCurrent = $navPath === $link[1];
        if (in_array($link[0], ['Class', 'Children'], true)) $phoneCurrent = strpos($navPath, '/students/') === 0;
        if ($link[0] === 'Duties') $phoneCurrent = strpos($navPath, '/duties/') === 0;
        if ($link[0] === 'Observe') $phoneCurrent = strpos($navPath, '/assessment/') === 0;
        if ($link[0] === 'Class' && $navClass === '/assessment/index.php') $phoneCurrent = false;
    ?><a href="<?= e($link[1]) ?>"<?= $phoneCurrent ? ' aria-current="page"' : '' ?><?= isset($link[3]) ? ' title="' . e($link[3]) . '"' : '' ?>><span><?= $navIcon($link[2]) ?></span><?= e($link[0]) ?></a><?php endforeach; ?>
    <button type="button" data-nav-open="account" aria-controls="workspace-navigation" aria-expanded="false" hidden><span><?= $navIcon('person') ?></span>Me</button>
</nav>
<dialog class="workspace-search-dialog" id="workspace-search" aria-labelledby="workspace-search-title">
    <div class="workspace-search-head"><label id="workspace-search-title" for="workspace-search-input">Search school</label><button type="button" class="workspace-icon-button" data-search-close aria-label="Close search"><?= $navIcon('close') ?></button></div>
    <div class="workspace-search-field"><?= $navIcon('search') ?><input id="workspace-search-input" type="search" placeholder="Search children, families or staff…" autocomplete="off" spellcheck="false" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="workspace-search-results" aria-describedby="workspace-search-status"></div>
    <p id="workspace-search-status" class="workspace-search-status" role="status">Type at least 2 characters to search.</p>
    <div id="workspace-search-results" role="listbox" aria-label="Search results"></div>
    <div class="workspace-search-help"><span>↑ ↓ to move</span><span>Enter to open</span><span>Esc to close</span></div>
</dialog>
<?php else: ?>
<header class="topbar"><a href="/index.php" class="brand"><img src="/assets/img/logo.png" alt="" class="brand-logo"><span class="brand-mark"><?= e(app_name()) ?></span></a></header>
<?php endif; ?>
<main id="main-content" tabindex="-1" class="container<?= !empty($wideLayout) ? ' wide' : '' ?>">
<?php foreach (flash_get() as $f): ?>
    <div class="flash flash-<?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
<?php endforeach; ?>
