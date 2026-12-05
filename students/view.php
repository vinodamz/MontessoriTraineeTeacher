<?php
/**
 * students/view.php — read-only student profile.
 * Shows demographic + emergency + parents/guardians blocks and quick links to
 * the assessment module's per-student pages.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/student_form.php';
require_once __DIR__ . '/../includes/student_tabs.php';

$user = require_login();
if (!user_has_module($user, 'students') && !user_has_module($user, 'montessori')) {
    http_response_code(403);
    echo 'Forbidden — you do not have access to the students module.';
    exit;
}

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) { redirect('/students/index.php'); }

// Parent-form-link + intake actions (admins only). Handled before any HTML output.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $op = $_POST['op'] ?? '';
    if (in_array($op, ['generate_form_token', 'revoke_form_token', 'approve_intake'], true)) {
        require_admin();
        csrf_check();
        try {
            if ($op === 'generate_form_token') {
                revoke_active_form_tokens($id);
                generate_form_token($id, (int)$user['id']);
                flash_set('ok', 'Parent form link generated.');
            } elseif ($op === 'revoke_form_token') {
                $tokId = (int)($_POST['token_id'] ?? 0);
                if ($tokId > 0) revoke_form_token($tokId);
                flash_set('ok', 'Parent form link revoked.');
            } else {
                // Approve an intake_pending row: flip it to enrolled and
                // stamp the added date. The placeholder is_active=0 from
                // intake_new.php is also flipped on so the child shows up
                // in the default students list.
                db()->prepare("
                    UPDATE students
                    SET    enrollment_status  = 'enrolled',
                           is_active          = 1,
                           intake_approved_at = NOW()
                    WHERE  id = :id AND enrollment_status = 'intake_pending'
                ")->execute([':id' => $id]);
                // Once approved the parent link should no longer work —
                // they can keep editing via the regular form, but only an
                // admin can re-issue a fresh link from this same panel.
                revoke_active_form_tokens($id);
                flash_set('ok', 'Added to the student list.');
            }
        } catch (Throwable $e) {
            flash_set('error', 'Could not update: ' . $e->getMessage());
        }
        redirect('/students/view.php?id=' . $id);
    }
}

$stmt = db()->prepare("
    SELECT s.*, u.name AS teacher_name
    FROM students s
    LEFT JOIN users u ON u.id = s.teacher_id
    WHERE s.id = :id
");
$stmt->execute([':id' => $id]);
$s = $stmt->fetch();
if (!$s) {
    http_response_code(404);
    flash_set('error', 'Student not found.');
    redirect('/students/index.php');
}

// Teachers (assessment users) can only view their own students unless they
// also have the students module or are admin.
$canSeeAll = $user['role'] === 'admin' || user_has_module($user, 'students');
if (!$canSeeAll && (int)$s['teacher_id'] !== (int)$user['id']) {
    http_response_code(403);
    echo 'Forbidden — this student is not assigned to you.';
    exit;
}

$canEdit  = $user['role'] === 'admin' || user_has_module($user, 'students');
$isAdmin  = $user['role'] === 'admin';

// Active parent-form token (admins only — non-admins shouldn't see the link).
$activeFormToken = $isAdmin ? active_form_token_for_student($id) : null;

// Parents/guardians
$pstmt = db()->prepare("SELECT * FROM student_parents WHERE student_id = :id ORDER BY is_primary DESC, relation, id");
$pstmt->execute([':id' => $id]);
$parents = $pstmt->fetchAll();

// Recent documents (just the latest 5 — full list lives on documents.php).
$docCount = 0;
$recentDocs = [];
try {
    $dstmt = db()->prepare("SELECT COUNT(*) FROM student_documents WHERE student_id = :id");
    $dstmt->execute([':id' => $id]);
    $docCount = (int)$dstmt->fetchColumn();

    if ($docCount > 0) {
        $dstmt = db()->prepare("
            SELECT id, title, category, original_filename, size_bytes, mime_type, uploaded_at
            FROM student_documents
            WHERE student_id = :id
            ORDER BY uploaded_at DESC, id DESC
            LIMIT 5
        ");
        $dstmt->execute([':id' => $id]);
        $recentDocs = $dstmt->fetchAll();
    }
} catch (Throwable $e) { /* table may not yet exist — Phase 2 migration not run */ }

$full = trim($s['first_name'] . ' ' . $s['last_name']);
require_once __DIR__ . '/../includes/student_overview.php';
$overview = student_overview_batch($user, [$s])[$id] ?? null;
$canReport = $isAdmin || (user_has_module($user, 'montessori') && (int)$s['teacher_id'] === (int)$user['id']);
$recentObservations = $canReport ? student_overview_observations($user, $s, 3) : null;
$enrStatus = $s['enrollment_status'] ?? 'enrolled';
$approvalPrimary = $enrStatus === 'intake_pending' && $isAdmin;

/** Render a definition-list row only when the value is non-empty. */
function dl_row(string $label, ?string $value, bool $isMultiline = false): void
{
    if ($value === null || trim((string)$value) === '') return;
    echo '<div class="dl-row">';
    echo '<dt>' . e($label) . '</dt>';
    if ($isMultiline) {
        echo '<dd><pre class="pre-wrap">' . e($value) . '</pre></dd>';
    } else {
        echo '<dd>' . e($value) . '</dd>';
    }
    echo '</div>';
}

function fmt_date(?string $iso): string
{
    if (!$iso || $iso === '0000-00-00') return '';
    $d = DateTime::createFromFormat('Y-m-d', $iso);
    return $d ? $d->format('j M Y') : (string)$iso;
}

function age_from_dob(?string $iso): string
{
    if (!$iso || $iso === '0000-00-00') return '';
    try {
        $d   = new DateTime($iso);
        $now = new DateTime('today');
        $a   = $d->diff($now);
        if ($a->y > 0) return $a->y . 'y ' . $a->m . 'm';
        return $a->m . 'm';
    } catch (Throwable $e) { return ''; }
}

$pageTitle = $full;
$bodyClass = 'page-student-profile';
require __DIR__ . '/../includes/header.php';
?>

<div class="student-profile-workspace">
<a class="student-profile-back" href="/students/index.php">← Students</a>
<section class="student-profile-hero" aria-labelledby="student-profile-name">
    <span class="student-profile-avatar"><?= e(user_initials($full)) ?></span>
    <div class="student-profile-identity">
        <h1 id="student-profile-name"><?= e($full) ?></h1>
        <p><?= e($s['grade']) ?><?= !empty($s['section']) ? ' ' . e($s['section']) : '' ?><?php if (!empty($s['teacher_name'])): ?> · <?= e($s['teacher_name']) ?><?php endif; ?><?php if (age_from_dob($s['dob'] ?? null)): ?> · <?= e(age_from_dob($s['dob'])) ?><?php endif; ?><?php if (!empty($s['admission_number'])): ?> · <?= e($s['admission_number']) ?><?php endif; ?></p>
        <div class="student-profile-chips">
            <?php if (!empty($s['allergies'])): ?><span class="student-profile-chip profile-chip-warning">Allergy: <?= e(mb_strimwidth((string)$s['allergies'], 0, 90, '…')) ?></span><?php endif; ?>
            <?php if (!empty($s['transport']) && isset(STUDENT_TRANSPORT_MODES[$s['transport']])): ?><span class="student-profile-chip"><?= e(STUDENT_TRANSPORT_MODES[$s['transport']]) ?></span><?php endif; ?>
            <?php if (!empty($overview['attendance']['today_status'])): $todayStatus = (string)$overview['attendance']['today_status']; ?><span class="student-profile-chip profile-att-<?= e($todayStatus) ?>"><?= e(ucfirst($todayStatus)) ?> today</span><?php endif; ?>
            <?php if ($enrStatus !== 'enrolled'): ?><span class="student-profile-chip enr-<?= e($enrStatus) ?>"><?= e(enrollment_status_label($enrStatus)) ?></span><?php endif; ?>
            <?php if (!empty($s['academic_year'])): ?><span class="student-profile-chip"><?= e($s['academic_year']) ?></span><?php endif; ?>
        </div>
    </div>
    <div class="student-profile-actions">
        <?php if ($canEdit): ?><a class="btn<?= !$canReport && !$approvalPrimary ? ' btn-primary' : '' ?>" href="/students/edit.php?id=<?= $id ?>">Edit details</a><?php endif; ?>
        <?php if ($canReport): ?><a class="btn<?= !$approvalPrimary ? ' btn-primary' : '' ?>" href="/assessment/report.php?student_id=<?= $id ?>#sharelink">Share report</a><?php endif; ?>
    </div>
</section>

<?php student_tab_strip($id, 'profile', $user); ?>

<div class="student-profile-learning-grid">
    <?php if (!empty($overview['can_view_learning'])): $learning = $overview['learning'] ?? null; ?>
    <section class="student-overview-card student-profile-learning" aria-labelledby="student-learning-heading">
        <div class="student-overview-heading"><h2 id="student-learning-heading">Learning this month</h2><a href="/students/learning.php?student_id=<?= $id ?>">Learning record</a></div>
        <?php if ($learning !== null): ?>
        <p class="student-overview-subtitle"><?= e(month_year_label((string)$learning['month'])) ?> · <?= $learning['assessed'] ? 'Assessment recorded' : 'No assessment card yet' ?></p>
        <?php if ($learning['categories']): ?>
        <div class="student-learning-rings">
            <?php foreach ($learning['categories'] as $category): $rated = (int)$category['rated']; $total = (int)$category['total']; $validRatio = $total > 0 && $rated >= 0 && $rated <= $total; $percent = $validRatio ? (int)round($rated * 100 / $total) : 0; ?>
            <div class="student-learning-area">
                <?php if ($validRatio): ?><span class="student-learning-ring" style="--coverage:<?= $percent ?>%" aria-label="<?= e($category['name'] . ': ' . $rated . ' of ' . $total . ' configured skills rated') ?>"><span><?= $rated ?><small>/ <?= $total ?></small></span></span>
                <?php else: ?><span class="student-learning-raw"><?= $category['average'] !== null ? e(number_format((float)$category['average'], 2)) : '—' ?></span><?php endif; ?>
                <strong><?= e($category['name']) ?></strong>
                <small><?= $validRatio ? 'skills rated' : ($category['average'] !== null ? 'stored average' : 'No configured skills') ?></small>
            </div>
            <?php endforeach; ?>
        </div>
        <p class="student-learning-explanation">Rings show ratings recorded out of active configured skills, not achievement scores.</p>
        <?php else: ?><p class="student-overview-empty">No configured skills or monthly ratings to show yet.</p><?php endif; ?>
        <?php else: ?><p class="student-overview-empty">Learning summary is not available right now.</p><?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($canReport): ?>
    <section class="student-overview-card student-profile-observations" aria-labelledby="student-observations-heading">
        <div class="student-overview-heading"><h2 id="student-observations-heading">Recent observations</h2><a href="/assessment/progress.php?student_id=<?= $id ?>">View history</a></div>
        <?php if ($recentObservations): ?>
        <ul class="student-observation-list">
            <?php foreach ($recentObservations as $observation): ?>
            <li><span class="student-observation-mark" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m16 3 5 5L9 20l-6 1 1-6ZM14 5l5 5"/></svg></span><div><strong><?= e($observation['skill_text']) ?></strong><span class="student-observation-level"><?= e($observation['rating_label']) ?> · <?= e($observation['category']) ?></span><?php if (trim((string)$observation['evidence']) !== ''): ?><p><?= e(mb_strimwidth((string)$observation['evidence'], 0, 190, '…')) ?></p><?php endif; ?><small><?= e(fmt_date((string)$observation['observed_on'])) ?> · <?= e($observation['author_name']) ?></small></div></li>
            <?php endforeach; ?>
        </ul>
        <?php else: ?><p class="student-overview-empty"><?= $recentObservations === null ? 'Observation history is not available right now.' : 'No dated observations recorded yet.' ?></p><?php endif; ?>
    </section>
    <?php endif; ?>
</div>

<div class="student-profile-summary-grid">
    <section class="student-overview-card student-profile-attendance">
        <div class="student-overview-heading"><h2>Attendance · <?= e(date('F')) ?></h2><a href="/students/attendance_history.php?student_id=<?= $id ?>">History</a></div>
        <?php $attendance = $overview['attendance'] ?? null; if ($attendance !== null): ?>
            <?php if ((int)$attendance['total'] > 0): ?>
            <p class="student-summary-value<?= (int)$attendance['recorded_days'] === 0 ? ' student-summary-empty' : '' ?>"><?php if ((int)$attendance['recorded_days'] === 0): ?>Only holidays marked<?php else: ?><?= (int)$attendance['attended'] ?> of <?= (int)$attendance['recorded_days'] ?> days<?php endif; ?></p><p class="student-overview-subtitle"><?= (int)$attendance['recorded_days'] === 0 ? (int)$attendance['holiday'] . ' holiday marks this month' : 'Present or late · recorded days excluding holidays' ?></p>
            <div class="student-attendance-bar" aria-hidden="true"><?php foreach (['present','late','absent','excused','holiday'] as $status): if ((int)$attendance[$status] > 0): ?><span class="profile-att-<?= $status ?>" style="flex:<?= (int)$attendance[$status] ?>"></span><?php endif; endforeach; ?></div>
            <p class="student-attendance-words"><?php $parts = []; foreach (['present','late','absent','excused','holiday'] as $status) if ((int)$attendance[$status] > 0) $parts[] = (int)$attendance[$status] . ' ' . $status; echo e(implode(' · ', $parts)); ?></p>
            <?php else: ?><p class="student-summary-value student-summary-empty">No marks yet</p><p class="student-overview-subtitle">No attendance recorded this month.</p><?php endif; ?>
        <?php else: ?><p class="student-overview-empty">Attendance summary is not available right now.</p><?php endif; ?>
    </section>
    <?php if (!empty($overview['can_view_fees'])): $fees = $overview['fees'] ?? null; ?>
    <section class="student-overview-card student-profile-fees">
        <div class="student-overview-heading"><h2>Fees</h2><a href="/students/fees.php?student_id=<?= $id ?>">View fees</a></div>
        <?php if ($fees !== null): ?>
        <p class="student-summary-value<?= $fees['status'] === 'no_invoices' ? ' student-summary-empty' : '' ?>"><?php if ($fees['status'] === 'no_invoices'): ?>No invoices<?php elseif ((float)$fees['balance'] > 0): ?>₹<?= e(number_format((float)$fees['balance'], 2)) ?><?php elseif ((float)$fees['overdue'] > 0): ?>Review overdue invoices<?php else: ?>No balance due<?php endif; ?></p>
        <p class="student-overview-subtitle"><?php if ((float)$fees['overdue'] > 0): ?>₹<?= e(number_format((float)$fees['overdue'], 2)) ?> overdue<?php elseif ((float)$fees['balance'] > 0): ?>Outstanding balance<?php else: ?><?= (int)$fees['invoice_count'] ?> recorded <?= (int)$fees['invoice_count'] === 1 ? 'invoice' : 'invoices' ?><?php endif; ?></p>
        <?php else: ?><p class="student-overview-empty">Fee summary is not available right now.</p><?php endif; ?>
    </section>
    <?php endif; ?>
    <section class="student-overview-card student-profile-pickup">
        <div class="student-overview-heading"><h2>Pickup contact</h2><a href="#student-emergency" data-profile-open>Details</a></div>
        <?php if (!empty($s['pickup_person'])): ?><p class="student-pickup-name"><?= e($s['pickup_person']) ?></p><?php else: ?><p class="student-overview-empty">No pickup person recorded.</p><?php endif; ?>
        <?php if (!empty($s['pickup_phone'])): ?><p class="student-overview-subtitle"><?= e($s['pickup_phone']) ?></p><?php endif; ?>
        <?php if (!empty($s['emergency_contact_name'])): ?><p class="student-overview-subtitle">Emergency contact: <?= e($s['emergency_contact_name']) ?></p><?php endif; ?>
    </section>
</div>

<?php if ($enrStatus === 'intake_pending' && $isAdmin): ?>
<section class="student-profile-intake">
    <h2 style="margin-top:0; display:flex; align-items:center; justify-content:space-between; gap:.5rem;">
        <span>Waiting for parent — form not yet approved</span>
        <form method="post" style="margin:0;"
              onsubmit="return confirm('Add this child to the student list? The parent link will be revoked.');">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="op"    value="approve_intake">
            <button class="btn btn-primary" type="submit">Approve &amp; add to student list</button>
        </form>
    </h2>
    <p class="muted" style="margin:.3rem 0 0;">
        This is a draft admission record.
        Share the parent form link below with the family. Review their submission, then click <strong>Approve</strong> to add them to the student list — the added date will be stamped automatically.
        <?php if ($activeFormToken && !empty($activeFormToken['last_saved_at'])): ?>
            <br>Parent last saved: <strong><?= e(fmt_date(substr((string)$activeFormToken['last_saved_at'], 0, 10))) ?></strong>.
        <?php elseif ($activeFormToken && !empty($activeFormToken['last_accessed_at'])): ?>
            <br>Parent has opened the link but hasn't saved yet.
        <?php else: ?>
            <br>Parent hasn't opened the link yet.
        <?php endif; ?>
    </p>
</section>
<?php endif; ?>

<?php if ($isAdmin): ?>
<details class="student-profile-details" id="student-parent-link"<?= $enrStatus === 'intake_pending' ? ' open' : '' ?>><summary>Parent form link <span>Admin tools</span></summary><div class="student-profile-detail-body">
    <h2 style="display:flex; align-items:center; justify-content:space-between; gap:.5rem;">
        <span>Manage parent link</span>
        <?php if ($activeFormToken): ?>
            <form method="post" style="margin:0;" onsubmit="return confirm('Revoke this link? The parent will see \'Link not active\'.');">
                <input type="hidden" name="_csrf"    value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="op"       value="revoke_form_token">
                <input type="hidden" name="token_id" value="<?= (int)$activeFormToken['id'] ?>">
                <button class="btn btn-ghost" type="submit">Revoke</button>
            </form>
        <?php else: ?>
            <form method="post" style="margin:0;">
                <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="op"    value="generate_form_token">
                <button class="btn" type="submit">Generate link</button>
            </form>
        <?php endif; ?>
    </h2>
    <?php if ($activeFormToken):
        $url = parent_form_url((string)$activeFormToken['token']);
    ?>
        <p class="muted small" style="margin:0 0 .4rem;">Share this with the parent — no school login needed. They can edit child / parent details, address, emergency contact, and upload documents.</p>
        <div class="student-parent-link-actions">
            <input id="pf-url" type="text" readonly value="<?= e($url) ?>"
                   class="student-parent-form-url">
            <button type="button" class="btn btn-ghost"
                    onclick="navigator.clipboard.writeText(document.getElementById('pf-url').value).then(()=>{this.textContent='Copied';setTimeout(()=>this.textContent='Copy',1500);});">Copy</button>
            <a class="btn btn-ghost" target="_blank" rel="noopener" href="<?= e($url) ?>">Open</a>
        </div>
        <p class="muted small" style="margin:.3rem 0 0;">
            Created <?= e(fmt_date(substr((string)$activeFormToken['created_at'], 0, 10))) ?>
            <?php if (!empty($activeFormToken['last_saved_at'])): ?> · Last saved <?= e(fmt_date(substr((string)$activeFormToken['last_saved_at'], 0, 10))) ?><?php endif; ?>
            <?php if (!empty($activeFormToken['last_accessed_at'])): ?> · Last opened <?= e(fmt_date(substr((string)$activeFormToken['last_accessed_at'], 0, 10))) ?><?php endif; ?>
        </p>
    <?php else: ?>
        <p class="muted small">No active link. Generating one creates a unique URL the parent can use to edit this child's record without logging in. Revoke it anytime.</p>
    <?php endif; ?>
</div></details>
<?php endif; ?>

<?php if (in_array($enrStatus, ['withdrawn','graduated','on_break'], true)): ?>
<section class="card enr-callout enr-callout-<?= e($enrStatus) ?>">
    <h2>Enrollment: <?= e(enrollment_status_label($enrStatus)) ?></h2>
    <dl class="dl-grid">
        <?php
        dl_row('End date', fmt_date($s['withdrawal_date'] ?? null));
        if (!empty($s['withdrawal_reason'])) dl_row('Reason', withdrawal_reason_label($s['withdrawal_reason']));
        dl_row('Notes', $s['withdrawal_notes'] ?? null, true);
        ?>
        <?php if (empty($s['withdrawal_reason']) && empty($s['withdrawal_date']) && empty($s['withdrawal_notes'])): ?>
            <p class="muted">No reason recorded.<?php if ($canEdit): ?> <a href="/students/edit.php?id=<?= (int)$s['id'] ?>">Add one</a>.<?php endif; ?></p>
        <?php endif; ?>
    </dl>
</section>
<?php endif; ?>

<details class="student-profile-details" id="student-profile-details"><summary>Profile details</summary><div class="student-profile-detail-body">
<?php if ($canEdit): ?><p><a class="btn" href="/students/admission_pdf.php?id=<?= $id ?>" target="_blank" rel="noopener">Admission form (PDF)</a></p><?php endif; ?>
    <dl class="dl-grid">
        <?php
        dl_row('Date of birth', fmt_date($s['dob']) . (age_from_dob($s['dob']) ? ' (' . age_from_dob($s['dob']) . ')' : ''));
        dl_row('Gender', $s['gender'] ?? null);
        dl_row('Joining date', fmt_date($s['joining_date']));
        if (!empty($s['intake_approved_at'])) {
            dl_row('Added on', fmt_date(substr((string)$s['intake_approved_at'], 0, 10)));
        }
        dl_row('Blood group', $s['blood_group'] ?? null);
        dl_row('Allergies', $s['allergies'] ?? null, true);
        dl_row('Medical notes', $s['medical_notes'] ?? null, true);
        dl_row('Notes', $s['notes'] ?? null, true);
        ?>
    </dl>
</div></details>

<details class="student-profile-details" id="student-emergency"><summary>Address &amp; emergency</summary><div class="student-profile-detail-body">
    <dl class="dl-grid">
        <?php
        dl_row('Home address', $s['home_address'] ?? null, true);
        dl_row('Pickup person', $s['pickup_person'] ?? null);
        dl_row('Pickup phone', $s['pickup_phone'] ?? null);
        dl_row('Emergency contact', $s['emergency_contact_name'] ?? null);
        dl_row('Emergency phone', $s['emergency_contact_phone'] ?? null);
        ?>
        <?php if (empty($s['home_address']) && empty($s['pickup_person']) && empty($s['emergency_contact_name'])): ?>
            <p class="muted">No address or emergency contact recorded.</p>
        <?php endif; ?>
    </dl>
</div></details>

<details class="student-profile-details" id="student-parents"><summary>Parents / guardians <span><?= count($parents) ?> recorded</span></summary><div class="student-profile-detail-body">
    <?php if (!$parents): ?>
        <p class="muted">No parents or guardians recorded yet.<?php if ($canEdit): ?> Add them on the <a href="/students/edit.php?id=<?= (int)$s['id'] ?>">edit page</a>.<?php endif; ?></p>
    <?php else: ?>
        <ul class="parent-list">
            <?php foreach ($parents as $p): ?>
                <li class="parent-row">
                    <div>
                        <div class="parent-name">
                            <?= e($p['name']) ?>
                            <span class="pill"><?= e(ucfirst($p['relation'])) ?></span>
                            <?php if ($p['is_primary']): ?><span class="pill pill-warn">primary</span><?php endif; ?>
                        </div>
                        <div class="parent-meta muted small">
                            <?php if (!empty($p['phone'])): ?>📞 <?= e($p['phone']) ?>&nbsp;&nbsp;<?php endif; ?>
                            <?php if (!empty($p['email'])): ?>✉ <?= e($p['email']) ?>&nbsp;&nbsp;<?php endif; ?>
                            <?php if (!empty($p['occupation'])): ?>· <?= e($p['occupation']) ?><?php endif; ?>
                        </div>
                        <?php if (!empty($p['address'])): ?>
                            <div class="muted small"><?= e($p['address']) ?></div>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div></details>

<details class="student-profile-details" id="student-documents"><summary>Documents <span><?= (int)$docCount ?> uploaded</span></summary><div class="student-profile-detail-body">
    <div class="page-head" style="margin:0 0 .5rem;">
        <h2 style="margin:0;">Recent documents <?php if ($docCount): ?><span class="pill"><?= (int)$docCount ?></span><?php endif; ?></h2>
        <?php if ($canEdit): ?>
            <a class="btn btn-ghost" href="/students/documents.php?student_id=<?= (int)$s['id'] ?>">Manage</a>
        <?php endif; ?>
    </div>
    <?php if (!$recentDocs): ?>
        <p class="muted">No documents uploaded yet.<?php if ($canEdit): ?> <a href="/students/documents.php?student_id=<?= (int)$s['id'] ?>">Add one</a>.<?php endif; ?></p>
    <?php else: ?>
        <ul class="doc-list">
            <?php foreach ($recentDocs as $d): ?>
                <li class="doc-row">
                    <div>
                        <div class="doc-title">
                            <a href="/students/document_download.php?id=<?= (int)$d['id'] ?>"><?= e($d['title']) ?></a>
                            <span class="pill"><?= e(student_doc_category_label($d['category'])) ?></span>
                        </div>
                        <div class="doc-meta muted small">
                            <?= e($d['original_filename']) ?>
                            · <?= e(format_bytes((int)$d['size_bytes'])) ?>
                            · <?= e(substr((string)$d['uploaded_at'], 0, 16)) ?>
                        </div>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($docCount > count($recentDocs)): ?>
            <p class="muted small"><a href="/students/documents.php?student_id=<?= (int)$s['id'] ?>">See all <?= (int)$docCount ?> documents →</a></p>
        <?php endif; ?>
    <?php endif; ?>
</div></details>

</div>
<script>
(() => {
    const openProfileSection = hash => {
        const target = document.getElementById(hash.replace(/^#/, ''));
        if (target && target.matches('details.student-profile-details')) target.open = true;
    };
    document.querySelectorAll('[data-profile-open], .student-tabs a[href*="#student-"]').forEach(link => link.addEventListener('click', () => openProfileSection(new URL(link.href, location.href).hash)));
    window.addEventListener('hashchange', () => openProfileSection(location.hash));
    openProfileSection(location.hash);
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
