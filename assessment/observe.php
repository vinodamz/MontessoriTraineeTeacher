<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/observations.php';
$user = require_module('montessori');
// The quick-entry route is a read-only chooser. It uses the same ownership
// predicate and explicit opt-in as the existing single-child observation form.
if (!array_key_exists('student_id', $_GET)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(400); exit('Choose a child before recording an observation.'); }
    $query = db()->prepare('SELECT s.id, s.first_name, s.last_name, s.grade FROM students s
        JOIN student_observation_preferences p ON p.student_id = s.id AND p.enabled = 1'
        . ($user['role'] === 'admin' ? '' : ' WHERE s.teacher_id = :uid')
        . ' ORDER BY s.first_name, s.last_name');
    $query->execute($user['role'] === 'admin' ? [] : [':uid' => (int)$user['id']]);
    $children = $query->fetchAll();
    $pageTitle = 'New observation';
    $bodyClass = 'page-observation';
    require __DIR__ . '/../includes/header.php';
    ?>
    <div class="observation-workspace observation-chooser">
        <div class="classroom-page-heading"><a class="classroom-back" href="/today.php" aria-label="Back to Today">‹</a><div><h1>New observation</h1><p>Choose the child you observed</p></div></div>
        <?php if ($children): ?>
        <div class="observation-child-search" hidden><label for="observation-child-search">Find a child</label><input type="search" id="observation-child-search" autocomplete="off" placeholder="Search by name or grade"><p id="observation-child-count" class="muted" aria-live="polite"><?= count($children) ?> children with observations enabled</p></div>
        <ul class="observation-child-list">
            <?php foreach ($children as $child): $full = trim($child['first_name'] . ' ' . $child['last_name']); ?>
            <li data-observe-child="<?= e($full . ' ' . $child['grade']) ?>"><a href="/assessment/observe.php?student_id=<?= (int)$child['id'] ?>"><span class="student-avatar" style="--card:<?= e(user_color((int)$child['id'])) ?>"><?= e(user_initials($full)) ?></span><span><strong><?= e($full) ?></strong><small><?= e($child['grade']) ?></small></span><span aria-hidden="true">›</span></a></li>
            <?php endforeach; ?>
        </ul>
        <p class="observation-chooser-help">Only children with observations enabled appear here. You can manage this on a child's progress page.</p>
        <script>
        (() => {
            const search = document.getElementById('observation-child-search');
            document.querySelector('.observation-child-search').hidden = false;
            const rows = Array.from(document.querySelectorAll('[data-observe-child]'));
            search.addEventListener('input', () => {
                const needle = search.value.toLocaleLowerCase().trim();
                rows.forEach(row => { row.hidden = !row.dataset.observeChild.toLocaleLowerCase().includes(needle); });
                document.getElementById('observation-child-count').textContent = rows.filter(row => !row.hidden).length + ' children shown';
            });
        })();
        </script>
        <?php else: ?><section class="classroom-empty"><h2>No children ready for observations</h2><p>Enable observations on an assigned child's progress page to start recording. An administrator can help with class assignments.</p><a class="btn" href="/assessment/index.php">Open assessments</a></section><?php endif; ?>
    </div>
    <?php require __DIR__ . '/../includes/footer.php'; exit;
}
$studentId = (int)($_GET['student_id'] ?? 0);
$s = db()->prepare('SELECT * FROM students WHERE id=?');
$s->execute([$studentId]);
$student = $s->fetch();
if (!$student) { http_response_code(404); exit('Student not found.'); }
if (!observation_can_access($user,$student)) { http_response_code(403); exit('You can only observe your own students.'); }
$q = db()->prepare('SELECT enabled FROM student_observation_preferences WHERE student_id = ?');
$q->execute([$studentId]);
if (!$q->fetchColumn()) { http_response_code(403); exit('Enable observations for this student on the progress page first.'); }
$error = '';
$input = ['observed_on'=>date('Y-m-d'),'submission_token'=>bin2hex(random_bytes(32))];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $input = $_POST;
    try {
        observation_save(db(),$user,$student,$input);
        flash_set('ok','Observation saved.');
        redirect('progress.php?student_id='.$studentId);
    } catch (InvalidArgumentException $e) { $error=$e->getMessage(); }
    catch (Throwable $e) { error_log((string)$e); $error='Observation could not be saved. Please try again.'; }
}
$indicators=observation_indicators(db(),$student);
$ratings=rating_config_map();
$categories = array_values(array_unique(array_column($indicators, 'category')));
$byCategory = [];
foreach ($indicators as $key => $indicator) $byCategory[$indicator['category']][$key] = $indicator;
$observationDateValue = is_string($input['observed_on'] ?? null) ? $input['observed_on'] : '';
$readableDate = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $observationDateValue) ? DateTimeImmutable::createFromFormat('!Y-m-d', $observationDateValue) : false;
$observationDateLabel = $readableDate && $readableDate->format('Y-m-d') === $observationDateValue ? $readableDate->format('j F Y') : 'Choose a date';
$pageTitle='Record observation';
$bodyClass = 'page-observation';
require __DIR__.'/../includes/header.php';
?>
<div class="observation-workspace">
    <div class="classroom-page-heading"><a class="classroom-back" href="/today.php" aria-label="Cancel and return to Today">‹</a><div><h1>New observation</h1><p>Record what you noticed today</p></div><a class="btn btn-ghost observation-history-link" href="progress.php?student_id=<?= $studentId ?>">History</a></div>
    <?php if ($error): ?><div class="flash flash-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <div class="observation-child-context"><span class="observation-step-label">Child</span><div><span class="observation-child-chip"><span class="student-avatar" style="--card:<?= e(user_color($studentId)) ?>"><?= e(user_initials(trim($student['first_name'] . ' ' . $student['last_name']))) ?></span><?= e(trim($student['first_name'] . ' ' . $student['last_name'])) ?></span><span class="observation-child-grade"><?= e($student['grade']) ?></span><a href="/assessment/observe.php">Change child</a></div></div>
    <?php if (!$indicators || !$ratings): ?>
    <div class="classroom-empty">No active skills or ratings are configured for this child. Ask an administrator to configure them.</div>
    <?php else: ?>
    <form method="post" id="observationForm">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="submission_token" value="<?= e(is_string($input['submission_token'] ?? null) ? $input['submission_token'] : '') ?>">
        <div class="observation-date-row"><label for="observation-date">Observation date</label><div class="observation-date-value"><input id="observation-date" type="date" name="observed_on" required max="<?= e(date('Y-m-d')) ?>" value="<?= e($observationDateValue) ?>" aria-describedby="observation-date-readable"><span id="observation-date-readable" aria-live="polite"><?= e($observationDateLabel) ?></span></div></div>
        <div class="observation-filter-controls" hidden>
            <span class="observation-step-label">1 · Choose an area</span>
            <div class="observation-area-chips" aria-label="Filter skills by area"><button type="button" data-observation-area="" aria-pressed="false">All areas</button><?php foreach ($categories as $i => $category): ?><button type="button" data-observation-area="<?= e($category) ?>" aria-pressed="<?= $i === 0 ? 'true' : 'false' ?>"><?= e($category) ?></button><?php endforeach; ?></div>
            <label class="observation-search-label" for="skillSearch">Find a skill<input type="search" id="skillSearch" placeholder="Search skill or category" autocomplete="off"></label>
            <p id="skillSearchStatus" class="muted" aria-live="polite"></p>
        </div>
        <div class="observation-instructions"><span class="observation-step-label">2 · Record what you observed</span><p>Select a level only for skills you actually observed. Add evidence or next steps when useful.</p></div>
        <?php foreach ($byCategory as $category => $skills): ?>
        <section class="observation-area-group" data-category="<?= e($category) ?>">
            <h2 class="observation-category" data-category="<?= e($category) ?>"><?= e($category) ?></h2>
            <div class="observation-skills-grid">
                <?php foreach ($skills as $key => $ind): $pickedRating = is_array($input['rating'] ?? null) ? ($input['rating'][$key] ?? '') : ''; ?>
                <fieldset class="observation-skill" data-category="<?= e($ind['category']) ?>" data-search="<?= e($ind['category'] . ' ' . $ind['indicator_text']) ?>">
                    <legend><?= e($ind['indicator_text']) ?></legend>
                    <label>Observed level<select name="rating[<?= e($key) ?>]"><option value="">Not observed</option><?php foreach ($ratings as $code => $r): ?><option value="<?= e($code) ?>"<?= $pickedRating === $code ? ' selected' : '' ?>><?= e($code . ' · ' . $r['label']) ?></option><?php endforeach; ?></select></label>
                    <details class="observation-evidence"<?= $pickedRating !== '' ? ' open' : '' ?>>
                        <summary>Evidence and next steps <span>optional</span></summary>
                        <label>What did you notice?<textarea name="evidence[<?= e($key) ?>]" rows="3" maxlength="5000" placeholder="What the child did, said or tried"><?= e(is_string($input['evidence'][$key] ?? null) ? $input['evidence'][$key] : '') ?></textarea></label>
                        <label>Next steps<textarea name="next_steps[<?= e($key) ?>]" rows="2" maxlength="5000" placeholder="What to offer or observe next"><?= e(is_string($input['next_steps'][$key] ?? null) ? $input['next_steps'][$key] : '') ?></textarea></label>
                    </details>
                </fieldset>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endforeach; ?>
        <div class="observation-savebar"><div><span id="selectedCount" aria-live="polite">Select the skills you observed</span><small>Selected skills are saved even when filtered from view.</small></div><button class="btn btn-primary" type="submit">Save observation</button></div>
    </form>
    <script>
    (() => {
        const form = document.getElementById('observationForm');
        const dateInput = document.getElementById('observation-date');
        const dateLabel = document.getElementById('observation-date-readable');
        const dateFormatter = new Intl.DateTimeFormat('en-IN', {day:'numeric', month:'long', year:'numeric'});
        dateInput.addEventListener('change', () => {
            const parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(dateInput.value);
            if (!parts) { dateLabel.textContent = 'Choose a date'; return; }
            const selectedDate = new Date(Number(parts[1]), Number(parts[2]) - 1, Number(parts[3]));
            dateLabel.textContent = dateFormatter.format(selectedDate);
        });
        const controls = form.querySelector('.observation-filter-controls');
        const search = document.getElementById('skillSearch');
        const rows = Array.from(form.querySelectorAll('.observation-skill'));
        const chips = Array.from(form.querySelectorAll('[data-observation-area]'));
        let area = chips.find(chip => chip.getAttribute('aria-pressed') === 'true')?.dataset.observationArea || '';
        const countSelected = () => {
            const count = Array.from(form.querySelectorAll('select[name^="rating["]')).filter(field => field.value !== '').length;
            document.getElementById('selectedCount').textContent = count + (count === 1 ? ' skill selected' : ' skills selected');
        };
        const filter = () => {
            const query = search.value.toLocaleLowerCase().trim();
            rows.forEach(row => { row.hidden = (area !== '' && row.dataset.category !== area) || !row.dataset.search.toLocaleLowerCase().includes(query); });
            form.querySelectorAll('.observation-area-group').forEach(group => { group.hidden = !Array.from(group.querySelectorAll('.observation-skill')).some(row => !row.hidden); });
            document.getElementById('skillSearchStatus').textContent = rows.filter(row => !row.hidden).length + ' skills shown';
        };
        chips.forEach(chip => chip.addEventListener('click', () => {
            area = chip.dataset.observationArea;
            chips.forEach(button => button.setAttribute('aria-pressed', button === chip ? 'true' : 'false'));
            filter();
        }));
        search.addEventListener('input', filter);
        form.addEventListener('change', event => {
            if (event.target.matches('select[name^="rating["]')) {
                if (event.target.value !== '') event.target.closest('.observation-skill').querySelector('.observation-evidence').open = true;
                countSelected();
            }
        });
        controls.hidden = false;
        filter();
        countSelected();
    })();
    </script>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
