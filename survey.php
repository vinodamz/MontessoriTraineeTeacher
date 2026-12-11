<?php
/**
 * survey.php — PUBLIC, NO LOGIN.
 *
 * The parent-facing survey form. One link, shared with every family:
 *
 *     https://<school>/survey.php?t=<64-char token>
 *
 * The token is the sole credential and identifies *which survey*, not which
 * parent — parents type their own name and their child's on the form, exactly
 * as they would on a Google Form. An unknown, retired or closed token lands on
 * a generic "not accepting responses" page that says nothing about whether a
 * token ever existed.
 *
 *   GET  ?t=…   → render the form
 *   POST        → validate, store, show the thank-you page
 *
 * Answers are whitelisted against the spec in includes/surveys.php, so only
 * options the form actually offered can be stored. The form is multipart so
 * a photo question can carry an image; every other answer is still re-rendered
 * when that image is rejected.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';        // db + app_config; no require_login
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/surveys.php';

// auth.php defines the session bootstrap but doesn't run it — on a logged-in
// page require_login() does that. Nothing calls it here, so start it now:
// without it $_SESSION is empty when the POST branch checks the CSRF token
// (every parent would be told to submit twice) and submitted_at would be
// stamped in the server's timezone rather than the school's.
start_session_once();

$token   = (string)($_REQUEST['t'] ?? $_REQUEST['token'] ?? '');
$survey  = survey_by_token($token);
$spec    = $survey ? survey_spec((string)$survey['spec_key']) : null;
$appName = function_exists('app_name') ? app_name() : 'Little Graduates';

$done    = false;   // submitted successfully → thank-you page
$errors  = [];
$posted  = [];      // what the parent typed, for re-rendering after an error
$topErr  = '';
$dupErr  = '';      // "we already have this child" — information, not a fault
$dupHelp = '';
$prefill = null;    // signed ?pref= autofill for one student
$hidePicker = false;
$photoKept = [];    // staged photo slots, so a failed submit can keep the file

if ($spec && $survey) {
    $prefTok = (string)($_REQUEST['pref'] ?? '');
    if ($prefTok !== '') {
        $prefill = survey_prefill_for_form($survey, $spec, $prefTok);
        if ($prefill) {
            $hidePicker = !empty($prefill['hide_picker']);
            // Prefill seeds the form on GET; POST uses what the parent submitted.
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                $posted = $prefill['values'];
            }
        }
    }
}
if ($spec && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // PHP throws the whole body away when it is larger than post_max_size,
    // so there is nothing to re-render. Say so, instead of looking like a
    // blank form that forgot the CSRF token.
    if (survey_post_exceeded_limit()) {
        $topErr = 'That upload is larger than the server can accept. Please choose a photo under '
                . survey_photo_limit_label() . ' and try again.';
    } else {
        $posted = $_POST;

        // A hidden field no human ever sees. Bots fill every input they find, so
        // anything in here is not a parent — accepted silently so the bot doesn't
        // learn to try again, but nothing is stored.
        $trap = trim((string)($_POST['website'] ?? ''));

        $bucket = $_SESSION['survey_photo_staged'][$token] ?? [];
        if (!is_array($bucket)) $bucket = [];
        [$answers, $errors, $photoKept] = survey_collect($spec, $_POST, $_FILES, $bucket);
        $_SESSION['survey_photo_staged'][$token] = $photoKept;

        // Soft CSRF: a form left open long enough for the session to lapse would
        // fail a hard check and throw away five minutes of a parent's typing.
        // Re-render with everything they entered instead, and ask for one more tap.
        // Photos are staged before this check so the re-render can keep the file
        // they already waited to upload.
        $sessionToken = $_SESSION['_csrf'] ?? '';
        if ($sessionToken === '' || !hash_equals((string)$sessionToken, (string)($_POST['_csrf'] ?? ''))) {
            $topErr = 'This page had been open for a while, so we could not submit it straight away. '
                    . 'Your answers are still here — please press Submit once more.';
        } else {
            if (!$errors) {
                if ($trap !== '') {
                    // Nothing is stored for a bot, including the picture.
                    survey_photos_discard_pending($answers);
                    unset($_SESSION['survey_photo_staged'][$token]);
                } else {
                    $stored = null;
                    try {
                        $stored = survey_photos_commit($answers);
                        try {
                            survey_save_response((int)$survey['id'], $stored, $spec);
                        } catch (Throwable $e) {
                            survey_photos_rollback_committed($stored);
                            $stored = null;
                            throw $e;
                        }
                        survey_photos_discard_pending($answers);
                        unset($_SESSION['survey_photo_staged'][$token]);
                        // The response row is already stored. Copying a photo
                        // onto a child who has none is optional and must not
                        // turn a saved submission into an error page, or the
                        // parent would submit again.
                        try {
                            survey_maybe_fill_missing_student_photo($spec, $stored);
                        } catch (Throwable $e) {
                            error_log('[survey-photo] fill missing student photo failed after a saved response: ' . $e->getMessage());
                        }
                    } catch (PDOException $e) {
                        $topErr = 'Something went wrong saving your response. Please try again.';
                    } catch (SurveyDuplicateError $dup) {
                        // Not an error the parent caused, and usually not a mistake
                        // either — the other parent got there first, or they tapped
                        // Submit twice. So: say what we already have, when it
                        // arrived, and how to change it. A bare "duplicate" would
                        // leave somebody wondering whether their child is on the
                        // trip at all.
                        // Escaped once, at render — not here.
                        $when = strtotime((string)($dup->existing['submitted_at'] ?? ''));
                        $dupErr = 'We already have a consent form for '
                                . (string)$dup->existing['child_name']
                                . (($dup->existing['class'] ?? '') !== ''
                                    ? ' (' . (string)$dup->existing['class'] . ')' : '')
                                . ', filled in by ' . (string)$dup->existing['parent_name']
                                . ($when ? ' on ' . date('j M', $when) . ' at ' . date('g:ia', $when) : '')
                                . '. Nothing further is needed — your child is on our list.';
                        $dupHelp = 'If that was not you, or you would like to change the answers — '
                                 . 'including the photograph and video permission — please contact the '
                                 . 'school office. Consent already on file is only changed by school '
                                 . 'admin, not by submitting the form again, so someone at the office '
                                 . 'will need to clear this one before a new answer can be recorded. If '
                                 . 'you are submitting for a second child, check the spelling of their '
                                 . 'name — a sibling needs their own form under their own name.';
                    } catch (RuntimeException $e) {
                        $topErr = $e->getMessage() !== ''
                            ? $e->getMessage()
                            : 'Something went wrong saving your response. Please try again.';
                    } catch (Throwable $e) {
                        $topErr = 'Something went wrong saving your response. Please try again.';
                    }
                }
                // A duplicate must not fall through to the thank-you page — the
                // parent would leave believing a second form had been recorded.
                if ($topErr === '' && $dupErr === '') $done = true;
            } else {
                $topErr = 'Please check the highlighted questions below.';
            }
        }
    }
}

/** What the form should show for a question after a failed submit. */
function survey_posted($posted, string $key, $default = '')
{
    return $posted[$key] ?? $default;
}

if (!$survey || !$spec) {
    http_response_code(404);
    $pageTitle = 'Survey not available';
} elseif ($done) {
    $pageTitle = 'Thank you';
} else {
    $pageTitle = (string)$spec['title'];
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title><?= e($pageTitle) ?> · <?= e($appName) ?></title>
<style>
  :root { color-scheme: light; --pink: #e91e63; --deep: #ad1457; --ink: #2b2b2b; }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
         background: #fff5fa; color: var(--ink); line-height: 1.5; }
  header.sv-top { background: #fff; border-bottom: 3px solid var(--pink); padding: 1rem 1.2rem;
                  display: grid; grid-template-columns: 48px 1fr; gap: .8rem; align-items: center; }
  header.sv-top img { width: 48px; height: auto; }
  header.sv-top h1 { margin: 0; font-size: 1.05rem; color: var(--deep); font-weight: 800;
                     text-transform: uppercase; letter-spacing: .5px; }
  header.sv-top p { margin: .15rem 0 0; font-size: .8rem; color: #66bb6a; font-weight: 600; }
  main { max-width: 780px; margin: 0 auto; padding: 1.2rem 1.2rem 4rem; }

  .sv-card { background: #fff; border: 1px solid #f0dde6; border-radius: 12px;
             padding: 1.1rem 1.2rem; margin-bottom: 1rem; }
  .sv-intro { white-space: pre-line; }
  .sv-card > h2 { margin: 0 0 .2rem; font-size: 1rem; color: var(--deep);
                  text-transform: uppercase; letter-spacing: .4px; }
  .sv-card > h2 + p.sv-sec-intro { margin: .1rem 0 1rem; color: #6b6b6b; font-size: .9rem; }

  .sv-q { padding: .9rem 0; border-top: 1px solid #f6ebf1; }
  .sv-q:first-of-type { border-top: 0; padding-top: .2rem; }
  .sv-q > label.sv-label, .sv-q > .sv-label { display: block; font-weight: 600; margin-bottom: .1rem; }
  .sv-help { color: #7a7a7a; font-size: .85rem; margin: 0 0 .5rem; }
  .sv-req { color: var(--pink); }

  input[type=text], textarea, .sv-other input, select.sv-select {
      width: 100%; padding: .6rem .7rem; border: 1px solid #dfd3da; border-radius: 8px;
      font: inherit; color: inherit; background: #fff; }
  select.sv-select { appearance: auto; }
  textarea { min-height: 4.5rem; resize: vertical; }
  input[type=text]:focus, textarea:focus, select.sv-select:focus,
  .sv-typeahead-input:focus { outline: 2px solid #f8bbd0; border-color: var(--pink); }

  /* Privacy typeahead: type 3+ letters, never a full child list. */
  .sv-typeahead { position: relative; }
  .sv-typeahead-input { width: 100%; padding: .6rem .7rem; border: 1px solid #dfd3da; border-radius: 8px;
                        font: inherit; color: inherit; background: #fff; }
  .sv-typeahead-status { margin: .35rem 0 0; font-size: .82rem; color: #7a7a7a; }
  .sv-suggest { list-style: none; margin: .35rem 0 0; padding: 0; border: 1px solid #eadfe5;
                border-radius: 8px; background: #fff; max-height: 220px; overflow: auto;
                box-shadow: 0 4px 14px rgba(0,0,0,.08); }
  .sv-suggest[hidden] { display: none; }
  .sv-suggest button { display: block; width: 100%; text-align: left; border: 0; background: transparent;
                       padding: .65rem .75rem; font: inherit; cursor: pointer; color: inherit; }
  .sv-suggest button:hover, .sv-suggest button:focus { background: #fff5fa; outline: none; }
  .sv-suggest li + li button { border-top: 1px solid #f6ebf1; }
  .sv-typeahead-chosen { margin-top: .35rem; font-size: .9rem; color: #22603c; font-weight: 600; }

  /* Choices are full-width tap targets — most parents fill this in on a phone. */
  .sv-choice { display: flex; align-items: flex-start; gap: .6rem; padding: .5rem .6rem;
               border: 1px solid #eadfe5; border-radius: 8px; margin-bottom: .4rem;
               cursor: pointer; background: #fffdfe; }
  .sv-choice:hover { background: #fff5fa; }
  .sv-choice input { margin: .25rem 0 0; flex: 0 0 auto; width: 1.05rem; height: 1.05rem; accent-color: var(--pink); }
  .sv-choice span { flex: 1 1 auto; }
  .sv-other { margin: .3rem 0 0 1.9rem; }

  /* Matrix: a real table on a wide screen, stacked cards on a phone. */
  .sv-matrix { width: 100%; border-collapse: collapse; margin-top: .5rem; }
  .sv-matrix th { font-size: .74rem; font-weight: 600; color: #6b6b6b; text-align: center;
                  padding: .3rem .2rem; vertical-align: bottom; line-height: 1.2; }
  .sv-matrix th:first-child { text-align: left; width: 40%; }
  .sv-matrix td { text-align: center; padding: .45rem .2rem; border-top: 1px solid #f6ebf1; }
  .sv-matrix td:first-child { text-align: left; font-size: .92rem; }
  .sv-matrix input { width: 1.05rem; height: 1.05rem; accent-color: var(--pink); }
  .sv-mrow-label { display: none; }
  @media (max-width: 620px) {
      .sv-matrix, .sv-matrix tbody, .sv-matrix tr, .sv-matrix td { display: block; width: 100%; }
      .sv-matrix thead { display: none; }
      .sv-matrix tr { border: 1px solid #eadfe5; border-radius: 8px; margin-bottom: .5rem; padding: .5rem .6rem; }
      .sv-matrix td { border: 0; text-align: left; padding: .15rem 0; }
      .sv-matrix td:first-child { font-weight: 600; margin-bottom: .3rem; }
      .sv-mrow-label { display: inline; margin-left: .5rem; font-size: .9rem; }
      .sv-matrix td label { display: flex; align-items: center; padding: .3rem 0; }
  }

  .sv-err { border-left: 3px solid var(--pink); padding-left: .7rem; }
  .sv-err-msg { color: #c2185b; font-size: .85rem; margin: .25rem 0 0; font-weight: 600; }
  .sv-flash { background: #fdecef; border: 1px solid #f7c9d6; color: #a01040;
              padding: .8rem 1rem; border-radius: 10px; margin-bottom: 1rem; font-weight: 600; }
  /* Green, not pink: "we already have this" is reassurance, not a fault. */
  .sv-already { background: #edf7ee; border: 1px solid #c6e2c9; color: #205c28;
                padding: .9rem 1rem; border-radius: 10px; margin-bottom: 1rem;
                font-size: .95rem; line-height: 1.5; }

  .sv-submit { display: block; width: 100%; padding: .95rem 1rem; border: 0; border-radius: 10px;
               background: var(--pink); color: #fff; font-size: 1.05rem; font-weight: 700;
               cursor: pointer; }
  .sv-submit:hover { background: var(--deep); }
  .sv-foot { text-align: center; color: #8a8a8a; font-size: .8rem; margin-top: 1rem; }
  .sv-thanks { text-align: center; padding: 2rem 1.2rem; }
  .sv-thanks .sv-tick { font-size: 3rem; line-height: 1; }
  .sv-thanks h2 { color: var(--deep); margin: .6rem 0; }
  .sv-thanks p { white-space: pre-line; color: #4a4a4a; max-width: 34rem; margin: 0 auto; }
  .sv-hp { position: absolute; left: -9999px; width: 1px; height: 1px; overflow: hidden; }

  /* Autosave: a quiet confirmation, and the offer to discard a restored draft. */
  .sv-saved { position: fixed; right: .8rem; bottom: .8rem; z-index: 20;
              background: #2f7d4f; color: #fff; font-size: .8rem; font-weight: 600;
              padding: .4rem .75rem; border-radius: 999px; box-shadow: 0 2px 8px rgba(0,0,0,.18);
              opacity: 0; transform: translateY(.4rem); transition: opacity .2s, transform .2s;
              pointer-events: none; }
  .sv-saved.on { opacity: 1; transform: none; }
  .sv-restored { background: #eef7f0; border: 1px solid #cfe6d6; color: #22603c;
                 padding: .7rem 1rem; border-radius: 10px; margin-bottom: 1rem; font-size: .9rem; }
  .sv-restored button { background: none; border: 0; color: #22603c; font: inherit;
                        font-weight: 700; text-decoration: underline; cursor: pointer; padding: 0; }

  /* Photo: a full-width control. No capture= attribute, so a phone offers
     both the camera and the gallery instead of forcing one of them. */
  .sv-file { display: block; }
  .sv-file input[type=file] {
      display: block; width: 100%; font: inherit; font-size: 1rem;
      padding: .75rem; border: 1px dashed #dfd3da; border-radius: 10px; background: #fffdfe; }
  .sv-file input[type=file]::file-selector-button,
  .sv-file input[type=file]::-webkit-file-upload-button {
      font: inherit; font-weight: 700; padding: .6rem .95rem; margin-right: .75rem;
      border: 0; border-radius: 8px; background: var(--pink); color: #fff; cursor: pointer; }
  .sv-file-hint { display: block; margin-top: .4rem; color: #7a7a7a; font-size: .85rem; }
  .sv-photo-kept { margin: .55rem 0 0; padding: .55rem .7rem; background: #eef7f0;
                   border: 1px solid #cfe6d6; border-radius: 8px; color: #22603c; font-size: .9rem; }
  .sv-photo-remove { background: none; border: 0; color: #22603c; font: inherit; font-weight: 700;
                     text-decoration: underline; cursor: pointer; padding: 0; }
</style>
</head>
<body>

<header class="sv-top">
    <img src="/assets/img/logo.png" alt="">
    <div>
        <h1><?= e($appName) ?></h1>
        <p><?= e($spec['subtitle'] ?? 'Parent survey') ?></p>
    </div>
</header>

<main>
<?php if (!$survey || !$spec): ?>

    <div class="sv-card">
        <h2 style="text-transform:none; font-size:1.15rem;">This survey isn't accepting responses.</h2>
        <p>The link you opened has closed or is no longer in use. If you believe this is a
           mistake, please contact the school and we'll be glad to send you a fresh link.</p>
    </div>

<?php elseif ($done): ?>

    <div class="sv-card sv-thanks">
        <div class="sv-tick">🌸</div>
        <h2>Thank you!</h2>
        <p><?= e((string)($spec['thanks'] ?? 'Your response has been recorded.')) ?></p>
    </div>

<?php else: ?>

    <div class="sv-card">
        <h2 style="text-transform:none; font-size:1.2rem; letter-spacing:0;"><?= e((string)$spec['title']) ?></h2>
        <p class="sv-sec-intro" style="margin-top:.2rem;"><strong><?= e((string)($spec['subtitle'] ?? '')) ?></strong></p>
        <p class="sv-intro"><?= e((string)($spec['intro'] ?? '')) ?></p>
    </div>

    <?php if ($dupErr !== ''): ?>
        <?php /* Deliberately not styled as an error. Nothing has gone wrong for
                  this parent — their child is on the list — so red would only
                  worry them. It says what we hold, and what to do if it is
                  wrong. */ ?>
        <div class="sv-already">
            <p style="margin:0 0 .4rem;"><strong><?= e($dupErr) ?></strong></p>
            <p style="margin:0;"><?= e($dupHelp) ?></p>
        </div>
    <?php elseif ($topErr !== ''): ?>
        <div class="sv-flash"><?= e($topErr) ?></div>
    <?php endif; ?>

    <div id="sv-restored" class="sv-restored" hidden>
        We've brought back the answers you'd already filled in on this device.
        <button type="button" id="sv-discard">Start fresh instead</button>
    </div>

    <?php // data-restore is set only on a clean GET. After a failed submit the
          // server has already re-rendered what the parent typed, and letting the
          // saved draft overwrite that would undo their most recent edits. ?>
    <form method="post" enctype="multipart/form-data"
          action="/survey.php?t=<?= e($token) ?><?= isset($_REQUEST['pref']) && (string)$_REQUEST['pref'] !== '' ? '&amp;pref=' . e(rawurlencode((string)$_REQUEST['pref'])) : '' ?>" novalidate
          id="sv-form" data-key="<?= e(substr($token, 0, 16)) ?>"
          data-restore="<?= $posted && !$prefill ? '0' : ($prefill ? '0' : '1') ?>">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <?php if (survey_spec_has_photo($spec)): ?>
            <input type="hidden" name="MAX_FILE_SIZE" value="<?= (int)survey_photo_upload_ceiling() ?>">
        <?php endif; ?>
        <input type="hidden" name="t" value="<?= e($token) ?>">
        <?php if (!empty($_REQUEST['pref'])): ?>
            <input type="hidden" name="pref" value="<?= e((string)$_REQUEST['pref']) ?>">
        <?php endif; ?>
        <div class="sv-hp" aria-hidden="true">
            <label>Leave this field empty
                <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
        </div>

        <?php
        // Fill maps only — never embed the full roster (privacy).
        $pickerFillMaps = [];
        foreach (survey_questions($spec) as $pq) {
            $pk = (string)($pq['key'] ?? '');
            $ptype = (string)($pq['type'] ?? '');
            $popts = $pq['options'] ?? null;
            if ($ptype !== 'student_picker' && $popts !== 'students' && $popts !== 'parents') continue;
            $pickerFillMaps[$pk] = !empty($pq['fills']) && is_array($pq['fills'])
                ? $pq['fills']
                : ['child_name' => 'full_name', 'class' => 'grade', 'parent_name' => 'primary_parent'];
        }
        ?>

        <?php foreach ($spec['sections'] as $sec): ?>
            <div class="sv-card">
                <h2><?= e((string)$sec['title']) ?></h2>
                <?php if (!empty($sec['intro'])): ?>
                    <p class="sv-sec-intro"><?= e((string)$sec['intro']) ?></p>
                <?php endif; ?>

                <?php foreach ($sec['questions'] as $q):
                    $key   = (string)$q['key'];
                    $type  = (string)($q['type'] ?? 'text');
                    $err   = $errors[$key] ?? '';
                    $req   = !empty($q['required']);
                    $val   = survey_posted($posted, $key, $type === 'checkbox' || $type === 'matrix' ? [] : '');
                    $optsSource = $q['options'] ?? null;
                    $useTypeahead = $type === 'student_picker'
                                 || $optsSource === 'students'
                                 || $optsSource === 'parents';
                    if ($type === 'student_picker' && $hidePicker) {
                        // Prefill link: keep the chosen student id, hide the roster.
                        ?>
                        <input type="hidden" name="<?= e($key) ?>" value="<?= e((string)$val) ?>">
                        <?php
                        continue;
                    }
                    $chosenLabel = '';
                    if ($useTypeahead && (string)$val !== '') {
                        if ($type === 'student_picker' || $optsSource === 'students') {
                            $fd = survey_student_fill_data((int)$val);
                            if ($fd) {
                                $chosenLabel = $fd['full_name'];
                                if ($fd['grade'] !== '') $chosenLabel .= ' (' . $fd['grade'] . ')';
                            }
                        } elseif ($optsSource === 'parents' && preg_match('/^(\d+):(\d+)$/', (string)$val, $pm)) {
                            // Restore label after validation error without dumping the roster.
                            try {
                                $pst = db()->prepare(
                                    "SELECT p.name AS parent_name, s.first_name, s.last_name, s.grade
                                       FROM student_parents p
                                       JOIN students s ON s.id = p.student_id
                                      WHERE p.id = ? AND s.id = ? LIMIT 1"
                                );
                                $pst->execute([(int)$pm[1], (int)$pm[2]]);
                                $prow = $pst->fetch();
                                if ($prow) {
                                    $child = trim((string)$prow['first_name'] . ' ' . (string)$prow['last_name']);
                                    $chosenLabel = (string)$prow['parent_name'] . ' — ' . $child;
                                    if ((string)$prow['grade'] !== '') {
                                        $chosenLabel .= ' (' . (string)$prow['grade'] . ')';
                                    }
                                }
                            } catch (Throwable $e) {
                                $chosenLabel = '';
                            }
                        }
                    }
                ?>
                    <div class="sv-q <?= $err !== '' ? 'sv-err' : '' ?>">
                        <?php if ((string)($q['label'] ?? '') !== ''): ?>
                            <div class="sv-label" id="lbl-<?= e($key) ?>">
                                <?= e((string)$q['label']) ?><?php if ($req): ?> <span class="sv-req" title="Required">*</span><?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($q['help'])): ?>
                            <p class="sv-help"><?= e((string)$q['help']) ?></p>
                        <?php elseif ($useTypeahead): ?>
                            <p class="sv-help">Type at least 3 letters of the name. If several match, choose one from the list.</p>
                        <?php endif; ?>

                        <?php if ($type === 'text'): ?>
                            <input type="text" name="<?= e($key) ?>" maxlength="<?= SURVEY_NAME_MAX ?>"
                                   value="<?= e((string)$val) ?>" aria-labelledby="lbl-<?= e($key) ?>"
                                   <?php if (in_array($key, ['parent_name','child_name','class'], true)): ?>data-sv-fill="<?= e($key) ?>"<?php endif; ?>>

                        <?php elseif ($type === 'textarea'): ?>
                            <textarea name="<?= e($key) ?>" maxlength="<?= SURVEY_TEXT_MAX ?>" rows="3"
                                      aria-labelledby="lbl-<?= e($key) ?>"><?= e((string)$val) ?></textarea>

                        <?php elseif ($useTypeahead): ?>
                            <div class="sv-typeahead" data-sv-typeahead="<?= e($key) ?>">
                                <input type="hidden" name="<?= e($key) ?>" value="<?= e((string)$val) ?>"
                                       data-sv-picker-id="<?= e($key) ?>">
                                <input type="text" class="sv-typeahead-input" autocomplete="off"
                                       maxlength="<?= SURVEY_NAME_MAX ?>"
                                       placeholder="Start typing a name…"
                                       value="<?= e($chosenLabel) ?>"
                                       aria-labelledby="lbl-<?= e($key) ?>"
                                       aria-autocomplete="list"
                                       aria-controls="sug-<?= e($key) ?>"
                                       data-sv-picker-q="<?= e($key) ?>">
                                <ul class="sv-suggest" id="sug-<?= e($key) ?>" role="listbox" hidden></ul>
                                <p class="sv-typeahead-status" data-sv-picker-status="<?= e($key) ?>"></p>
                                <p class="sv-typeahead-chosen" data-sv-picker-chosen="<?= e($key) ?>"
                                   <?= $chosenLabel === '' ? 'hidden' : '' ?>>
                                    Selected: <?= e($chosenLabel !== '' ? $chosenLabel : '') ?>
                                </p>
                            </div>

                        <?php elseif ($type === 'select'): ?>
                            <select class="sv-select" name="<?= e($key) ?>" aria-labelledby="lbl-<?= e($key) ?>">
                                <option value=""><?= $req ? 'Please choose…' : '— optional —' ?></option>
                                <?php foreach (survey_options($q) as $code => $label): ?>
                                    <option value="<?= e((string)$code) ?>"
                                        <?= (string)$val === (string)$code ? 'selected' : '' ?>>
                                        <?= e((string)$label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>

                        <?php elseif ($type === 'radio'): ?>
                            <?php foreach (survey_options($q) as $code => $label): ?>
                                <label class="sv-choice">
                                    <input type="radio" name="<?= e($key) ?>" value="<?= e((string)$code) ?>"
                                           <?= (string)$val === (string)$code ? 'checked' : '' ?>
                                           <?php if ($key === 'class'): ?>data-sv-fill-radio="class"<?php endif; ?>>
                                    <span><?= e((string)$label) ?></span>
                                </label>
                            <?php endforeach; ?>

                        <?php elseif ($type === 'checkbox'): ?>
                            <?php $picked = array_map('strval', (array)$val); ?>
                            <?php foreach (survey_options($q) as $code => $label): ?>
                                <label class="sv-choice">
                                    <input type="checkbox" name="<?= e($key) ?>[]" value="<?= e((string)$code) ?>"
                                           <?= in_array((string)$code, $picked, true) ? 'checked' : '' ?>>
                                    <span><?= e((string)$label) ?></span>
                                </label>
                            <?php endforeach; ?>
                            <?php if (!empty($q['other'])): ?>
                                <div class="sv-other">
                                    <input type="text" name="<?= e($key) ?>_other" maxlength="<?= SURVEY_OTHER_MAX ?>"
                                           placeholder="Other — please tell us"
                                           value="<?= e((string)survey_posted($posted, $key . '_other')) ?>"
                                           aria-label="Other, for: <?= e((string)$q['label']) ?>">
                                </div>
                            <?php endif; ?>

                        <?php elseif ($type === 'matrix'):
                            $scale = (array)($q['scale'] ?? []);
                            $rowsV = (array)$val; ?>
                            <table class="sv-matrix">
                                <thead>
                                    <tr>
                                        <th></th>
                                        <?php foreach ($scale as $label): ?>
                                            <th scope="col"><?= e((string)$label) ?></th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ((array)($q['rows'] ?? []) as $rk => $rlabel): ?>
                                        <tr>
                                            <td><?= e((string)$rlabel) ?></td>
                                            <?php foreach ($scale as $code => $label): ?>
                                                <td>
                                                    <label>
                                                        <input type="radio" name="<?= e($key) ?>[<?= e((string)$rk) ?>]"
                                                               value="<?= e((string)$code) ?>"
                                                               <?= (string)($rowsV[$rk] ?? '') === (string)$code ? 'checked' : '' ?>
                                                               aria-label="<?= e((string)$rlabel . ' — ' . (string)$label) ?>">
                                                        <span class="sv-mrow-label"><?= e((string)$label) ?></span>
                                                    </label>
                                                </td>
                                            <?php endforeach; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>

                        <?php elseif ($type === 'photo'):
                            $slot = is_array($photoKept[$key] ?? null) ? $photoKept[$key] : null;
                            $kept = is_array($slot) ? survey_photo_ref($slot['ref'] ?? null, true) : null;
                            $limitLabel = survey_photo_limit_label(); ?>
                            <div class="sv-file">
                                <input id="file-<?= e($key) ?>" type="file" name="<?= e($key) ?>"
                                       accept="image/*,.jpg,.jpeg,.png,.webp,.heic,.heif"
                                       data-max-bytes="<?= (int)survey_photo_upload_ceiling() ?>"
                                       data-max-label="<?= e($limitLabel) ?>"
                                       aria-labelledby="lbl-<?= e($key) ?>">
                                <span class="sv-file-hint">JPG, PNG, WebP or HEIC, up to <?= e($limitLabel) ?>. Take a photo or choose one from your gallery.</span>
                            </div>
                            <p class="sv-err-msg sv-file-client-err" hidden></p>
                            <?php if ($kept && $slot): ?>
                                <p class="sv-photo-kept" data-sv-photo-kept="<?= e($key) ?>">
                                    Photo received<?= $kept['name'] !== '' ? ': ' . e($kept['name']) : '' ?>.
                                    It will be sent when you submit. Choose a different file only if you want to replace it.
                                    <button type="button" class="sv-photo-remove">Remove</button>
                                    <input type="hidden" name="<?= e($key) ?>__keep" value="<?= e((string)$slot['nonce']) ?>">
                                </p>
                            <?php endif; ?>
                        <?php endif; ?>

                        <?php if ($err !== ''): ?>
                            <p class="sv-err-msg"><?= e($err) ?></p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>

        <button class="sv-submit" type="submit">Submit my response</button>
        <p class="sv-foot">
            Only questions marked <span class="sv-req">*</span> are required —
            answer as much or as little as you like.<br>
            <span id="sv-foot-save">Once you've filled in your name, your child's name and their
            class, everything you type is kept on this device.</span>
        </p>
    </form>
    <div class="sv-saved" id="sv-saved" role="status" aria-live="polite">Saved</div>
    <?php if ($pickerFillMaps !== []): ?>
    <script type="application/json" id="sv-picker-fills"><?= json_encode($pickerFillMaps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
    <script type="application/json" id="sv-lookup-meta"><?= json_encode([
        'token' => $token,
        'min'   => SURVEY_LOOKUP_MIN_CHARS,
        'url'   => '/survey_lookup.php',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
    <?php endif; ?>

<?php endif; ?>
</main>

<script>
/*
 * Autosave. Every keystroke and every tap is written to this device's
 * localStorage, so a dropped connection, a phone that sleeps, or a
 * closed tab doesn't cost a parent the five minutes they just spent.
 *
 * Deliberately device-local: nothing is sent to the school until the parent
 * presses Submit. A parent who types a worry, thinks better of it and closes
 * the tab has not consented to send it, and a draft on a server is sent.
 * The trade-off is that a draft doesn't follow them to another phone.
 *
 * Everything here is an enhancement. With JS off the form behaves exactly as
 * it did before: the server still re-renders what was typed after a failed
 * submit, and nothing about saving changes.
 */
(function () {
    var form = document.getElementById('sv-form');
    if (!form || !window.localStorage) return;

    var KEY  = 'lg_survey_' + form.getAttribute('data-key');
    var MAXAGE = 30 * 24 * 60 * 60 * 1000;          // forget drafts after a month
    var SKIP = { '_csrf': 1, 't': 1, 'website': 1, 'pref': 1 };

    // localStorage throws in some private-browsing modes; a survey must never
    // break because of a storage quirk, so every access is guarded.
    function read()      { try { return JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (e) { return null; } }
    function write(o)    { try { localStorage.setItem(KEY, JSON.stringify(o)); return true; } catch (e) { return false; } }
    function drop()      { try { localStorage.removeItem(KEY); } catch (e) {} }

    function collect() {
        var data = {}, fd = new FormData(form), it = fd.entries(), row;
        while (!(row = it.next()).done) {
            var k = row.value[0], v = row.value[1];
            if (SKIP[k] || /__keep$/.test(k)) continue;
            // A File cannot be written to localStorage, and restoring one
            // would throw when the draft is applied. The server keeps a
            // staged photo across a failed submit; the draft does not try to.
            if (typeof File !== 'undefined' && v instanceof File) continue;
            if (k.slice(-2) === '[]') { (data[k] = data[k] || []).push(v); }
            else if (v !== '') { data[k] = v; }
        }
        return data;
    }

    // form.elements[name] handles 'understand[vision]' and 'valuable[]' without
    // any selector escaping, and hands back a RadioNodeList for grouped inputs.
    function apply(data) {
        var restored = 0;
        for (var k in data) {
            if (!Object.prototype.hasOwnProperty.call(data, k)) continue;
            var field = form.elements[k];
            if (!field) continue;                          // question since removed
            var vals  = data[k] instanceof Array ? data[k] : [data[k]];
            var nodes = (field.length !== undefined && !field.tagName) ? field : [field];
            for (var i = 0; i < nodes.length; i++) {
                var el = nodes[i];
                if (!el || el.type === 'file') continue;
                if (el.type === 'radio' || el.type === 'checkbox') {
                    for (var j = 0; j < vals.length; j++) {
                        if (el.value === vals[j]) { el.checked = true; restored++; }
                    }
                } else if (vals[0] != null) {
                    el.value = vals[0]; restored++;
                }
            }
        }
        return restored;
    }

    // Autosave waits for the parent to identify themselves. A draft belonging to
    // nobody is no use to the school and no comfort to the parent, and on a
    // shared device — the tablet passed around a hall — an anonymous half-draft
    // is the one most likely to be restored into a stranger's form.
    var BASICS = ['parent_name', 'child_name', 'class'];

    function valueOf(name) {
        var field = form.elements[name];
        if (!field) return '';
        if (field.length !== undefined && !field.tagName) {   // radio group
            for (var i = 0; i < field.length; i++) {
                if (field[i].checked) return field[i].value;
            }
            return '';
        }
        return (field.value || '').replace(/^\s+|\s+$/g, '');
    }

    function hasBasics() {
        for (var i = 0; i < BASICS.length; i++) {
            if (valueOf(BASICS[i]) === '') return false;
        }
        return true;
    }

    var badge = document.getElementById('sv-saved');
    var hideTimer, saveTimer;
    function flash(text) {
        if (!badge) return;
        badge.textContent = text;
        badge.classList.add('on');
        clearTimeout(hideTimer);
        hideTimer = setTimeout(function () { badge.classList.remove('on'); }, 1400);
    }

    function foot(text) {
        var el = document.getElementById('sv-foot-save');
        if (el) el.textContent = text;
    }

    // Latched: once saving has begun it keeps going even if a name is later
    // cleared. Freezing a draft mid-form because someone is re-typing their
    // surname would quietly strand everything they wrote afterwards.
    var started = false;

    function save() {
        if (!started) {
            if (!hasBasics()) return;
            started = true;
            foot('Saved on this device as you type — you can stop and come back.');
        }
        var ok = write({ at: new Date().getTime(), v: collect() });
        flash(ok ? 'Saved' : 'Could not save on this device');
        if (!ok) {                                        // say so once, then stop nagging
            foot('This browser is blocking local storage, so answers are not being kept — please finish in one go.');
        }
    }

    // Restore before wiring the listeners, so replaying a draft doesn't
    // immediately rewrite it, and only on a clean load (see data-restore).
    if (form.getAttribute('data-restore') === '1') {
        var saved = read();
        if (saved && saved.v && (new Date().getTime() - (saved.at || 0)) < MAXAGE) {
            if (apply(saved.v) > 0) {
                var note = document.getElementById('sv-restored');
                if (note) note.hidden = false;
                // A stored draft only exists because the basics were filled in
                // once already, so saving is live again from the first keystroke.
                started = true;
                foot('Saved on this device as you type — you can stop and come back.');
            }
        } else if (saved) {
            drop();                                        // stale
        }
    }

    var discard = document.getElementById('sv-discard');
    if (discard) {
        discard.addEventListener('click', function () {
            drop();
            form.reset();
            started = false;                     // back to waiting for the basics
            foot("Once you've filled in your name, your child's name and their class, "
                 + 'everything you type is kept on this device.');
            var note = document.getElementById('sv-restored');
            if (note) note.hidden = true;
        });
    }

    // Typing is debounced so we're not serialising the whole form on every
    // letter; taps on radios and checkboxes save straight away.
    form.addEventListener('input', function () {
        clearTimeout(saveTimer);
        saveTimer = setTimeout(save, 400);
    });
    form.addEventListener('change', function () {
        clearTimeout(saveTimer);
        save();
    });
    // A phone locking or the tab being swapped away is the most likely way a
    // half-filled form is lost, so flush on the way out too.
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') { clearTimeout(saveTimer); save(); }
    });

    // Once it's really submitted the draft has done its job.
    form.addEventListener('submit', function () { drop(); });
})();

/* Photo: drop a staged file, and warn before a too-large one is uploaded.
   The server still decides. This only saves a parent the wait. */
(function () {
    var form = document.getElementById('sv-form');
    if (!form) return;
    form.addEventListener('click', function (ev) {
        var btn = ev.target && ev.target.closest ? ev.target.closest('.sv-photo-remove') : null;
        if (!btn || !form.contains(btn)) return;
        var box = btn.parentNode;
        if (box && box.parentNode) box.parentNode.removeChild(box);
    });
    form.addEventListener('change', function (ev) {
        var input = ev.target;
        if (!input || input.type !== 'file') return;
        var warn = input.parentNode && input.parentNode.parentNode
            ? input.parentNode.parentNode.querySelector('.sv-file-client-err') : null;
        if (!warn) return;
        var f = input.files && input.files[0];
        var max = parseInt(input.getAttribute('data-max-bytes') || '0', 10);
        var label = input.getAttribute('data-max-label') || '10 MB';
        if (f && max && f.size > max) {
            warn.hidden = false;
            warn.textContent = 'That photo is too large. Please choose one under ' + label + '.';
        } else {
            warn.hidden = true;
            warn.textContent = '';
        }
    });
})();

/* Privacy typeahead: 3+ letters → lookup; multiple matches → choose. */
(function () {
    var form = document.getElementById('sv-form');
    if (!form || !window.fetch) return;
    var fillsEl = document.getElementById('sv-picker-fills');
    var metaEl  = document.getElementById('sv-lookup-meta');
    if (!fillsEl || !metaEl) return;
    var fillsMap = {}, meta = {};
    try {
        fillsMap = JSON.parse(fillsEl.textContent || '{}');
        meta = JSON.parse(metaEl.textContent || '{}');
    } catch (e) { return; }
    var minChars = meta.min || 3;
    var lookupUrl = meta.url || '/survey_lookup.php';
    var token = meta.token || '';

    function setField(name, value) {
        if (!name) return;
        var field = form.elements[name];
        if (!field) return;
        value = value == null ? '' : String(value);
        if (field.length !== undefined && !field.tagName) {
            for (var i = 0; i < field.length; i++) {
                if (field[i].type === 'radio') field[i].checked = (field[i].value === value);
            }
            return;
        }
        if (field.type === 'radio' || field.type === 'checkbox') {
            field.checked = (field.value === value);
            return;
        }
        field.value = value;
    }

    function applyFills(fills) {
        if (!fills) return;
        for (var field in fills) {
            if (!Object.prototype.hasOwnProperty.call(fills, field)) continue;
            setField(field, fills[field]);
        }
    }

    function letterCount(s) {
        return String(s || '').replace(/[^\u00C0-\u024Fa-zA-Z0-9]/g, '').length;
    }

    Object.keys(fillsMap || {}).forEach(function (pk) {
        var wrap = form.querySelector('[data-sv-typeahead="' + pk + '"]');
        if (!wrap) return;
        var hidden = wrap.querySelector('[data-sv-picker-id="' + pk + '"]');
        var input  = wrap.querySelector('[data-sv-picker-q="' + pk + '"]');
        var list   = wrap.querySelector('.sv-suggest');
        var status = wrap.querySelector('[data-sv-picker-status="' + pk + '"]');
        var chosen = wrap.querySelector('[data-sv-picker-chosen="' + pk + '"]');
        if (!hidden || !input || !list) return;

        var timer = null;
        var seq = 0;

        function setStatus(text) {
            if (status) status.textContent = text || '';
        }
        function setChosen(label) {
            if (!chosen) return;
            if (label) {
                chosen.hidden = false;
                chosen.textContent = 'Selected: ' + label;
            } else {
                chosen.hidden = true;
                chosen.textContent = '';
            }
        }
        function clearSuggest() {
            list.innerHTML = '';
            list.hidden = true;
        }
        function pick(match) {
            hidden.value = match.id;
            input.value = match.label;
            setChosen(match.label);
            applyFills(match.fills || {});
            clearSuggest();
            setStatus('');
            try { form.dispatchEvent(new Event('change', { bubbles: true })); } catch (e) {}
        }
        function render(matches) {
            list.innerHTML = '';
            if (!matches || !matches.length) {
                list.hidden = true;
                setStatus('No matching names — try another spelling.');
                return;
            }
            if (matches.length === 1) {
                pick(matches[0]);
                setStatus('Matched one name and filled it in. Change the text if that is not right.');
                return;
            }
            matches.forEach(function (m) {
                var li = document.createElement('li');
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.textContent = m.label;
                btn.addEventListener('click', function () { pick(m); });
                li.appendChild(btn);
                list.appendChild(li);
            });
            list.hidden = false;
            setStatus('Several names match — please choose one.');
        }
        function search() {
            var q = input.value.replace(/^\s+|\s+$/g, '');
            if (letterCount(q) < minChars) {
                hidden.value = '';
                setChosen('');
                clearSuggest();
                setStatus('Keep typing (at least ' + minChars + ' letters).');
                return;
            }
            var my = ++seq;
            setStatus('Looking up…');
            var url = lookupUrl
                + '?t=' + encodeURIComponent(token)
                + '&field=' + encodeURIComponent(pk)
                + '&q=' + encodeURIComponent(q);
            fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (my !== seq) return;
                    if (!data || !data.ok) {
                        clearSuggest();
                        setStatus('Could not look up names just now — try again.');
                        return;
                    }
                    render(data.matches || []);
                })
                .catch(function () {
                    if (my !== seq) return;
                    clearSuggest();
                    setStatus('Could not look up names just now — try again.');
                });
        }

        input.addEventListener('input', function () {
            // Typing again clears a previous selection until they pick again.
            hidden.value = '';
            setChosen('');
            clearTimeout(timer);
            timer = setTimeout(search, 280);
        });
        input.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') clearSuggest();
        });
        document.addEventListener('click', function (ev) {
            if (!wrap.contains(ev.target)) clearSuggest();
        });
    });
})();

<?php if ($done): ?>
/* Submitted successfully — clear the draft even though the form is gone. */
(function () {
    try { localStorage.removeItem('lg_survey_' + <?= json_encode(substr($token, 0, 16)) ?>); } catch (e) {}
})();
<?php endif; ?>
</script>

</body>
</html>
