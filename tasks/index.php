<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$user = require_module('tasks');
if (!$user) {
    redirect('/login.php');
}

// Materialise today's recurring instances on every dashboard load.
materialize_recurrences();

$pageTitle = 'My tasks';

$cols = task_columns();
$hasKanban = $cols !== [];

// Stats per column (when kanban is set up), otherwise per status (legacy).
$colStats = [];   // [['name' => 'To do', 'color' => '#...', 'is_done' => 0, 'n' => 3], ...]
if ($hasKanban) {
    $counts = db()->query("SELECT column_id, COUNT(*) AS n FROM tasks WHERE column_id IS NOT NULL AND deleted_at IS NULL GROUP BY column_id")->fetchAll();
    $byCol = [];
    foreach ($counts as $r) $byCol[(int)$r['column_id']] = (int)$r['n'];
    foreach ($cols as $col) {
        $colStats[] = [
            'name'    => $col['name'],
            'color'   => $col['color'],
            'is_done' => (int)$col['is_done'],
            'n'       => $byCol[(int)$col['id']] ?? 0,
        ];
    }
}

// My open tasks (anything not in a "done" column, or not 'done' if no kanban).
if ($hasKanban) {
    $mineStmt = db()->prepare("
        SELECT t.*, u.name AS assignee_name, col.name AS column_name, col.color AS column_color
        FROM tasks t
        LEFT JOIN users u          ON u.id   = t.assigned_to_user_id
        LEFT JOIN task_columns col ON col.id = t.column_id
        WHERE t.assigned_to_user_id = :uid AND t.deleted_at IS NULL AND (col.is_done IS NULL OR col.is_done = 0)
        ORDER BY (t.due_date IS NULL), t.due_date ASC, FIELD(t.priority,'high','normal','low')
        LIMIT 10
    ");
} else {
    $mineStmt = db()->prepare("
        SELECT t.*, u.name AS assignee_name, NULL AS column_name, NULL AS column_color
        FROM tasks t
        LEFT JOIN users u ON u.id = t.assigned_to_user_id
        WHERE t.assigned_to_user_id = :uid AND t.deleted_at IS NULL AND t.status <> 'done'
        ORDER BY (t.due_date IS NULL), t.due_date ASC, FIELD(t.priority,'high','normal','low')
        LIMIT 10
    ");
}
$mineStmt->execute([':uid' => $user['id']]);
$mine = $mineStmt->fetchAll();

$bodyClass = 'page-tasks-home';
$tasksToday = new DateTimeImmutable('today');
include __DIR__ . '/../includes/header.php';
?>

<div class="tasks-home">
    <div class="tasks-home-heading">
        <div><h1>Tasks</h1><p>Hello, <?= e(first_name($user['name'])) ?> · <time datetime="<?= e($tasksToday->format('Y-m-d')) ?>"><?= e($tasksToday->format('D, j M Y')) ?></time></p></div>
        <div class="tasks-home-actions">
            <details class="tasks-home-tools">
                <summary class="btn">More tools <span aria-hidden="true">⌄</span></summary>
                <nav aria-label="More task tools">
                    <a href="/tasks/dashboard.php">Team dashboard</a>
                    <a href="/tasks/my.php">My subtasks</a>
                    <a href="/tasks/trash.php">Trash</a>
                </nav>
            </details>
            <a class="btn btn-primary" href="/tasks/tasks.php?new=1#task-editor">+ New task</a>
        </div>
    </div>

    <nav class="tasks-home-views" aria-label="Task views">
        <?php if ($hasKanban): ?><a href="/tasks/tasks.php?view=board">Board</a><?php endif; ?>
        <a href="/tasks/index.php" aria-current="page">Mine</a>
        <a href="/tasks/tasks.php?view=list">List</a>
        <a href="/tasks/calendar.php">Calendar</a>
    </nav>

    <div class="tasks-home-layout">
        <section class="tasks-home-mine" aria-labelledby="tasks-home-mine-title">
            <div class="tasks-home-section-heading">
                <div><h2 id="tasks-home-mine-title">Your open tasks</h2><p>Up to 10 open tasks assigned to you, earliest due first.</p></div>
                <span class="tasks-home-shown"><?= count($mine) ?> shown</span>
            </div>
            <?php if (!$mine): ?>
                <div class="tasks-home-empty"><strong>You have no open tasks</strong><p>No open tasks are assigned to you right now.</p><a class="tasks-home-text-link" href="/tasks/tasks.php?view=list">Browse all tasks <span aria-hidden="true">→</span></a></div>
            <?php else: ?>
                <ol class="tasks-home-list">
                    <?php foreach ($mine as $t):
                        $dueRaw = (string)($t['due_date'] ?? '');
                        $dueDate = $dueRaw !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $dueRaw) : false;
                        $dueDate = $dueDate && $dueDate->format('Y-m-d') === $dueRaw ? $dueDate : false;
                        $overdue = $dueDate && $dueDate < $tasksToday;
                        $dueToday = $dueDate && $dueDate == $tasksToday;
                        $priority = (string)$t['priority'];
                        $priorityStyle = in_array($priority, ['high', 'normal', 'low'], true) ? $priority : 'normal';
                    ?>
                        <li class="tasks-home-card" data-task-id="<?= (int)$t['id'] ?>">
                            <div class="tasks-home-card-status"><span><?= e($t['column_name'] ?? status_label($t['status'])) ?></span><span class="tasks-home-priority tasks-home-priority-<?= e($priorityStyle) ?>"><?= e(ucfirst($priority)) ?> priority</span></div>
                            <h3><a href="/tasks/tasks.php?edit=<?= (int)$t['id'] ?>#task-editor"><?= e($t['title']) ?></a></h3>
                            <div class="tasks-home-card-footer">
                                <span class="tasks-home-due<?= $overdue ? ' tasks-home-overdue' : ($dueToday ? ' tasks-home-due-today' : '') ?>">
                                    <?php if ($dueDate): ?><?= $overdue ? 'Overdue' : ($dueToday ? 'Today' : 'Due') ?> · <time datetime="<?= e($dueRaw) ?>"><?= e($dueDate->format('j M Y')) ?></time>
                                    <?php elseif ($dueRaw !== ''): ?>Due <?= e($dueRaw) ?>
                                    <?php else: ?>No due date<?php endif; ?>
                                </span>
                                <a class="tasks-home-open" href="/tasks/tasks.php?edit=<?= (int)$t['id'] ?>#task-editor">Open<span class="sr-only"> task: <?= e($t['title']) ?></span> <span aria-hidden="true">→</span></a>
                            </div>
                            <?php if (!empty($t['description'])): ?><details class="tasks-home-description"><summary>Description</summary><p><?= nl2br(e($t['description'])) ?></p></details><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <a class="tasks-home-text-link" href="/tasks/tasks.php?view=list&amp;assignee=me">View all tasks assigned to you <span aria-hidden="true">→</span></a>
            <?php endif; ?>
        </section>

        <aside class="tasks-home-side" aria-label="Team tasks and tools">
            <section class="tasks-home-team" aria-labelledby="tasks-home-team-title">
                <div class="tasks-home-section-heading"><div><h2 id="tasks-home-team-title">Team board</h2><p>Across all assignees</p></div></div>
                <?php if ($hasKanban): ?>
                    <dl class="tasks-home-column-counts">
                        <?php foreach ($colStats as $cs): ?><div><dt><?= e($cs['name']) ?></dt><dd><?= (int)$cs['n'] ?><span class="sr-only"> tasks</span></dd></div><?php endforeach; ?>
                    </dl>
                    <p class="tasks-home-scope">All team tasks in board columns, including completed tasks. Deleted tasks are excluded.</p>
                    <a class="tasks-home-text-link" href="/tasks/tasks.php?view=board">Open team board <span aria-hidden="true">→</span></a>
                <?php else: ?>
                    <p class="tasks-home-scope">Board columns are not available. You can still browse tasks in the list.</p>
                    <a class="tasks-home-text-link" href="/tasks/tasks.php?view=list">Open task list <span aria-hidden="true">→</span></a>
                <?php endif; ?>
            </section>
            <a class="tasks-home-shortcut" href="/tasks/my.php"><span><strong>My subtasks</strong><span>Your assigned steps across tasks</span></span><span aria-hidden="true">→</span></a>
            <a class="tasks-home-shortcut" href="/tasks/dashboard.php"><span><strong>Team dashboard</strong><span>Task totals and work by person</span></span><span aria-hidden="true">→</span></a>
        </aside>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
