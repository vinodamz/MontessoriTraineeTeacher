<?php
/**
 * includes/survey_student_photo.php — copy a survey photo onto a child who
 * has no admission photo yet.
 *
 * Opt-in, per spec:
 *
 *     "fill_missing_student_photo": {
 *         "person_key": "person",
 *         "photo_key": "photo",
 *         "admission_fallback": true
 *     }
 *
 * Surveys without that flag are untouched. When it is set, a successful
 * submit (and the admin backfill) may COPY the survey file into
 * uploads/student_photos/ as child{id}_{16 hex}.{ext} and store that
 * filename on students.photo_path.
 *
 * Rules that do not bend:
 *   - Copy only. The survey file stays where it is. No rename, no link.
 *   - Only a person value of student_<id>, and only when that student exists.
 *     staff_<id> is ignored.
 *   - Only when photo_path is null or ''. An existing photo is never replaced.
 *     The UPDATE itself repeats that condition, so two submits at once cannot
 *     overwrite each other.
 *   - A failure is logged and swallowed. The survey response is already saved.
 *
 * HEIC/HEIF are not admission types. They are converted to JPEG when Imagick
 * or GD can decode them. If this server cannot, the copy is skipped and
 * logged so staff can add the photo by hand.
 *
 * The admission form rejects files over 5 MB. This copier tries to resize or
 * re-encode down to that. When a JPEG, PNG or WebP cannot be shrunk, it is
 * copied anyway: this path is server-side, not the browser upload, and a
 * child with no photo is worse than a photo the form would have refused.
 * That choice is logged.
 *
 * admission_fallback is the other direction, and it is read-only. On the
 * responses page the school sees every active enrolled child and the photo
 * to print on an ID card: the survey upload when one exists, otherwise the
 * admission photo, otherwise missing. It never updates students.photo_path.
 * Staff responses stay in the ordinary response list.
 */
declare(strict_types=1);

require_once __DIR__ . '/survey_photos.php';
require_once __DIR__ . '/functions.php';

function survey_student_photo_log(string $message): void
{
    error_log('[survey-photo] ' . $message);
}

/**
 * The opt-in on a spec, or null when this survey does not fill admission photos.
 * A malformed flag is treated as off so a bad edit cannot break submit.
 *
 * @return array{person_key:string, photo_key:string, admission_fallback:bool}|null
 */
function survey_fill_missing_student_photo_config(array $spec): ?array
{
    $flag = $spec['fill_missing_student_photo'] ?? null;
    if (!is_array($flag)) return null;
    $person = trim((string)($flag['person_key'] ?? ''));
    $photo  = trim((string)($flag['photo_key'] ?? ''));
    if ($person === '' || $photo === '' || $person === $photo) return null;
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/', $person)) return null;
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/', $photo)) return null;
    return [
        'person_key' => $person,
        'photo_key'  => $photo,
        // Only a real boolean true opts in. A missing key, false, or a
        // string left in a hand-edited spec stays off.
        'admission_fallback' => ($flag['admission_fallback'] ?? false) === true,
    ];
}

/** True when this survey should list ID card photos, including the admission fallback. */
function survey_id_card_fallback_enabled(array $spec): bool
{
    $cfg = survey_fill_missing_student_photo_config($spec);
    return $cfg !== null && $cfg['admission_fallback'];
}

/** student_13 → 13. staff_4, student_0 and anything else → null. */
function survey_person_student_id($value): ?int
{
    if (!is_string($value) && !is_int($value)) return null;
    if (!preg_match('/^student_([1-9][0-9]{0,9})$/', (string)$value, $m)) return null;
    $id = (int)$m[1];
    // Reject a value PHP could not hold exactly, and ids MySQL cannot store.
    if ($id < 1 || (string)$id !== $m[1] || $id > 4294967295) return null;
    return $id;
}

function survey_student_photo_filename_ok(int $studentId, string $filename): bool
{
    if ($studentId < 1) return false;
    return preg_match(
        '/^child' . $studentId . '_[a-f0-9]{16}\.(jpg|png|webp|gif)$/',
        $filename
    ) === 1;
}

/** @return array{status:string, note:string} */
function survey_fill_result(string $status, string $note = ''): array
{
    return ['status' => $status, 'note' => $note];
}

/**
 * Absolute path of a stored survey photo, or null when the name is not one
 * of ours inside the survey photo directory.
 */
function survey_photo_stored_path(array $ref): ?string
{
    $file = (string)($ref['file'] ?? '');
    if ($file === '' || str_contains($file, '/') || str_contains($file, '\\')) return null;
    $dir = realpath(survey_photos_dir());
    if ($dir === false) return null;
    $path = $dir . DIRECTORY_SEPARATOR . $file;
    if (is_link($path)) return null;
    $real = realpath($path);
    if ($real === false || !is_file($real)) return null;
    if (!str_starts_with($real, $dir . DIRECTORY_SEPARATOR)) return null;
    return $real;
}

/**
 * Bytes to copy into the admission folder.
 *
 * Under 5 MB, a JPEG/PNG/WebP is returned as-is (temporary=false) so the
 * copy is byte-for-byte the survey file.
 *
 * Over 5 MB, or HEIC/HEIF, this tries Imagick and then GD. A fit result is a
 * temp file (temporary=true) the caller must delete.
 *
 * HEIC/HEIF that cannot be decoded returns null — do not store a type the
 * admission pages cannot show.
 *
 * A JPEG/PNG/WebP that cannot be resized returns the original with
 * oversized=true. The caller copies it and logs that it is over 5 MB.
 *
 * @return array{path:string, ext:string, temporary:bool, oversized:bool}|null
 */
function survey_photo_admission_bytes(string $src, string $mime): ?array
{
    if ($src === '' || !is_file($src) || is_link($src)) return null;
    $size = filesize($src);
    if ($size === false || $size <= 0) return null;

    $direct = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    $heif = ($mime === 'image/heic' || $mime === 'image/heif');
    if (!$heif && !isset($direct[$mime])) return null;

    if (isset($direct[$mime]) && $size <= STUDENT_PHOTO_MAX_BYTES) {
        return [
            'path'      => $src,
            'ext'       => $direct[$mime],
            'temporary' => false,
            'oversized' => false,
        ];
    }

    $fit = survey_photo_fit_with_imagick($src, $mime, STUDENT_PHOTO_MAX_BYTES)
        ?? survey_photo_fit_with_gd($src, $mime, STUDENT_PHOTO_MAX_BYTES);
    if ($fit !== null) {
        return [
            'path'      => $fit['path'],
            'ext'       => $fit['ext'],
            'temporary' => true,
            'oversized' => false,
        ];
    }

    if ($heif) return null;

    return [
        'path'      => $src,
        'ext'       => $direct[$mime],
        'temporary' => false,
        'oversized' => true,
    ];
}

/**
 * @return array{path:string, ext:string}|null
 */
function survey_photo_fit_with_imagick(string $src, string $mime, int $maxBytes): ?array
{
    if (!class_exists('Imagick')) return null;
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'], true)) {
        return null;
    }
    $im = null;
    try {
        $im = new Imagick();
        $im->readImage($src);
        if (method_exists($im, 'autoOrient')) $im->autoOrient();
        $w = max(1, $im->getImageWidth());
        $h = max(1, $im->getImageHeight());
        foreach ([1.0, 0.7, 0.45, 0.25] as $scale) {
            foreach ([82, 60] as $quality) {
                $try = clone $im;
                $tmp = false;
                $keep = false;
                try {
                    if ($scale < 1.0) {
                        $try->resizeImage(
                            max(1, (int)round($w * $scale)),
                            max(1, (int)round($h * $scale)),
                            Imagick::FILTER_LANCZOS,
                            1,
                            true
                        );
                    }
                    $try->setImageFormat('jpeg');
                    $try->setImageCompressionQuality($quality);
                    if (method_exists($try, 'stripImage')) $try->stripImage();
                    $tmp = tempnam(sys_get_temp_dir(), 'lgsp');
                    if ($tmp !== false) {
                        $try->writeImage($tmp);
                        $size = filesize($tmp);
                        if ($size !== false && $size > 0 && $size <= $maxBytes) {
                            $keep = true;
                            return ['path' => $tmp, 'ext' => 'jpg'];
                        }
                    }
                } finally {
                    $try->clear();
                    $try->destroy();
                    if (!$keep && is_string($tmp) && is_file($tmp)) @unlink($tmp);
                }
            }
        }
    } catch (Throwable $e) {
        return null;
    } finally {
        if ($im !== null) {
            $im->clear();
            $im->destroy();
        }
    }
    return null;
}

/**
 * @return array{path:string, ext:string}|null
 */
function survey_photo_fit_with_gd(string $src, string $mime, int $maxBytes): ?array
{
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) return null;
    $im = survey_photo_gd_open($src, $mime);
    if (!$im) return null;
    try {
        $w = imagesx($im);
        $h = imagesy($im);
        if ($w < 1 || $h < 1) return null;
        foreach (survey_photo_gd_attempts($mime) as $attempt) {
            $fitted = survey_photo_gd_write($im, $w, $h, $attempt);
            if ($fitted === null) continue;
            $size = filesize($fitted);
            if ($size !== false && $size > 0 && $size <= $maxBytes) {
                return ['path' => $fitted, 'ext' => (string)$attempt['ext']];
            }
            @unlink($fitted);
        }
        return null;
    } finally {
        imagedestroy($im);
    }
}

/** @param resource|\GdImage $im */
function survey_photo_gd_open(string $src, string $mime)
{
    $map = [
        'image/jpeg' => 'imagecreatefromjpeg',
        'image/png'  => 'imagecreatefrompng',
        'image/webp' => 'imagecreatefromwebp',
        'image/gif'  => 'imagecreatefromgif',
    ];
    if (isset($map[$mime]) && function_exists($map[$mime])) {
        $im = @$map[$mime]($src);
        if ($im) return $im;
    }
    if (!function_exists('imagecreatefromstring')) return false;
    $blob = @file_get_contents($src);
    if (!is_string($blob) || $blob === '') return false;
    return @imagecreatefromstring($blob) ?: false;
}

/** @return list<array{ext:string, scale:float, quality:int}> */
function survey_photo_gd_attempts(string $mime): array
{
    $scales = [1.0, 0.7, 0.45, 0.25];
    $qualities = [82, 60];
    $attempts = [];
    if ($mime === 'image/png') {
        foreach ($scales as $scale) {
            $attempts[] = ['ext' => 'png', 'scale' => $scale, 'quality' => 9];
        }
    } elseif ($mime === 'image/webp' && function_exists('imagewebp')) {
        foreach ($scales as $scale) {
            foreach ($qualities as $quality) {
                $attempts[] = ['ext' => 'webp', 'scale' => $scale, 'quality' => $quality];
            }
        }
    }
    foreach ($scales as $scale) {
        foreach ($qualities as $quality) {
            $attempts[] = ['ext' => 'jpg', 'scale' => $scale, 'quality' => $quality];
        }
    }
    return $attempts;
}

/**
 * @param resource|\GdImage $im
 * @param array{ext:string, scale:float, quality:int} $attempt
 */
function survey_photo_gd_write($im, int $w, int $h, array $attempt): ?string
{
    $scale = (float)$attempt['scale'];
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $frame = imagecreatetruecolor($nw, $nh);
    if ($frame === false) return null;

    $ext = (string)$attempt['ext'];
    if ($ext === 'jpg') {
        $white = imagecolorallocate($frame, 255, 255, 255);
        imagefilledrectangle($frame, 0, 0, $nw, $nh, $white);
    } else {
        imagealphablending($frame, false);
        imagesavealpha($frame, true);
        $clear = imagecolorallocatealpha($frame, 0, 0, 0, 127);
        imagefilledrectangle($frame, 0, 0, $nw, $nh, $clear);
    }
    imagecopyresampled($frame, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);

    $tmp = tempnam(sys_get_temp_dir(), 'lgsp');
    if ($tmp === false) {
        imagedestroy($frame);
        return null;
    }
    $ok = false;
    if ($ext === 'png')       $ok = @imagepng($frame, $tmp, 9);
    elseif ($ext === 'webp')  $ok = function_exists('imagewebp') && @imagewebp($frame, $tmp, (int)$attempt['quality']);
    else                      $ok = @imagejpeg($frame, $tmp, (int)$attempt['quality']);
    imagedestroy($frame);
    if (!$ok || !is_file($tmp) || (int)filesize($tmp) <= 0) {
        @unlink($tmp);
        return null;
    }
    return $tmp;
}

/**
 * Copy prepared bytes into the admission folder. Returns the basename to
 * store, or null. Never renames or links the source.
 */
function survey_photo_place_admission_file(int $studentId, array $prepared): ?string
{
    $ext = (string)($prepared['ext'] ?? '');
    $src = (string)($prepared['path'] ?? '');
    if (!in_array($ext, ['jpg', 'png', 'webp', 'gif'], true)) return null;
    if ($studentId < 1 || $src === '' || !is_file($src) || is_link($src)) return null;

    $dir = student_photos_dir();
    $name = '';
    for ($i = 0; $i < 5; $i++) {
        $candidate = 'child' . $studentId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!file_exists($dir . '/' . $candidate)) {
            $name = $candidate;
            break;
        }
    }
    if ($name === '' || !survey_student_photo_filename_ok($studentId, $name)) return null;

    $dest = $dir . '/' . $name;
    if (!@copy($src, $dest)) return null;
    @chmod($dest, 0644);
    clearstatcache(true, $dest);
    if (!is_file($dest) || is_link($dest) || (int)filesize($dest) <= 0) {
        if (file_exists($dest)) @unlink($dest);
        return null;
    }
    return $name;
}

/** Delete a file this copier just created and then failed to claim. */
function survey_photo_remove_admission_file(string $filename): void
{
    if (!preg_match('/^child[1-9][0-9]*_[a-f0-9]{16}\.(jpg|png|webp|gif)$/', $filename)) return;
    $dir = realpath(student_photos_dir());
    if ($dir === false) return;
    $path = $dir . DIRECTORY_SEPARATOR . $filename;
    if (is_link($path)) return;
    $real = realpath($path);
    if ($real === false || !is_file($real)) return;
    if (!str_starts_with($real, $dir . DIRECTORY_SEPARATOR)) return;
    @unlink($real);
}

/**
 * One response, one student. $loadStudent(int): ?array{id:int, photo_path:?string}.
 * $claimPhoto(int, string): bool — true only when the row was empty and is now set.
 *
 * @return array{status:string, note:string}
 */
function survey_apply_missing_student_photo(array $spec, array $answers, callable $loadStudent, callable $claimPhoto): array
{
    $cfg = survey_fill_missing_student_photo_config($spec);
    if ($cfg === null) return survey_fill_result('skipped');

    $studentId = survey_person_student_id($answers[$cfg['person_key']] ?? null);
    if ($studentId === null) return survey_fill_result('skipped');

    $ref = survey_photo_ref($answers[$cfg['photo_key']] ?? null);
    if ($ref === null) {
        survey_student_photo_log('student ' . $studentId . ' response has no usable photo; admission photo left unchanged');
        return survey_fill_result('skipped', 'Student ' . $studentId . ' has no usable survey photo.');
    }

    $prepared = null;
    $copied = null;
    try {
        $student = $loadStudent($studentId);
        if (!is_array($student)) {
            survey_student_photo_log('student ' . $studentId . ' does not exist; survey photo left in the survey folder');
            return survey_fill_result('skipped', 'Student ' . $studentId . ' was not found.');
        }
        $existing = $student['photo_path'] ?? null;
        if ($existing !== null && $existing !== '') {
            return survey_fill_result('already');
        }

        $src = survey_photo_stored_path($ref);
        if ($src === null) {
            survey_student_photo_log('student ' . $studentId . ' survey photo file is missing; admission photo left unchanged');
            return survey_fill_result('skipped', 'Student ' . $studentId . ' survey photo file is missing.');
        }

        $prepared = survey_photo_admission_bytes($src, (string)$ref['mime']);
        if ($prepared === null) {
            $mime = (string)$ref['mime'];
            survey_student_photo_log(
                'student ' . $studentId . ' survey photo is ' . $mime
                . ' and could not be converted for an admission photo; left for staff'
            );
            return survey_fill_result(
                'skipped',
                'Student ' . $studentId . ' photo (' . $mime . ') could not be converted; left for staff.'
            );
        }

        $note = '';
        if (!empty($prepared['oversized'])) {
            $bytes = (int)filesize((string)$prepared['path']);
            $note = 'Student ' . $studentId . ' photo is over 5 MB and could not be resized; copied anyway.';
            survey_student_photo_log(
                'notice: student ' . $studentId . ' admission photo is ' . $bytes
                . ' bytes, over the 5 MB form limit; copied anyway because it could not be resized'
            );
        }

        $copied = survey_photo_place_admission_file($studentId, $prepared);
        if ($copied === null) {
            survey_student_photo_log('student ' . $studentId . ' admission photo could not be copied');
            return survey_fill_result('failed', 'Student ' . $studentId . ' photo could not be copied.');
        }

        if ($claimPhoto($studentId, $copied) !== true) {
            survey_photo_remove_admission_file($copied);
            $copied = null;
            return survey_fill_result('already');
        }
        $copied = null;
        return survey_fill_result('filled', $note);
    } catch (Throwable $e) {
        if (is_string($copied) && $copied !== '') survey_photo_remove_admission_file($copied);
        survey_student_photo_log('student ' . $studentId . ' fill failed: ' . $e->getMessage());
        return survey_fill_result('failed', 'Student ' . $studentId . ' fill failed.');
    } finally {
        if (is_array($prepared) && !empty($prepared['temporary'])) {
            $tmp = (string)($prepared['path'] ?? '');
            if ($tmp !== '' && is_file($tmp)) @unlink($tmp);
        }
    }
}

/**
 * After a saved response. Never throws. Surveys without the flag return
 * immediately and do not touch the database.
 *
 * $loadStudent and $claimPhoto default to the live students table. Tests pass
 * stand-ins so this can run without MySQL.
 */
function survey_maybe_fill_missing_student_photo(array $spec, array $answers, ?callable $loadStudent = null, ?callable $claimPhoto = null): void
{
    try {
        if (survey_fill_missing_student_photo_config($spec) === null) return;
        survey_apply_missing_student_photo(
            $spec,
            $answers,
            $loadStudent ?? 'survey_student_photo_load',
            $claimPhoto ?? 'survey_student_photo_claim'
        );
    } catch (Throwable $e) {
        survey_student_photo_log('fill missing student photo failed: ' . $e->getMessage());
    }
}

/**
 * Newest response per student wins. Older responses for that student are
 * skipped, including when the newest photo cannot be used. Pass responses
 * newest first.
 *
 * @param list<array> $responses
 * @return array{filled:int, already:int, skipped:int, failed:int, notes:list<string>}
 */
function survey_fill_missing_from_responses(array $spec, array $responses, callable $loadStudent, callable $claimPhoto): array
{
    $report = ['filled' => 0, 'already' => 0, 'skipped' => 0, 'failed' => 0, 'notes' => []];
    if (survey_fill_missing_student_photo_config($spec) === null) return $report;

    $cfg = survey_fill_missing_student_photo_config($spec);
    $seen = [];
    foreach ($responses as $answers) {
        if (!is_array($answers)) {
            $report['skipped']++;
            continue;
        }
        $studentId = survey_person_student_id($answers[$cfg['person_key']] ?? null);
        if ($studentId !== null) {
            if (isset($seen[$studentId])) {
                $report['skipped']++;
                continue;
            }
            $seen[$studentId] = true;
        }
        $result = survey_apply_missing_student_photo($spec, $answers, $loadStudent, $claimPhoto);
        $status = (string)($result['status'] ?? 'failed');
        if (!isset($report[$status])) $status = 'failed';
        $report[$status]++;
        $note = trim((string)($result['note'] ?? ''));
        if ($note !== '' && count($report['notes']) < 50) $report['notes'][] = $note;
    }
    return $report;
}

/** @return array{id:int, photo_path:?string}|null */
function survey_student_photo_load(int $studentId): ?array
{
    if ($studentId < 1) return null;
    $st = db()->prepare("SELECT id, photo_path FROM students WHERE id = :id LIMIT 1");
    $st->execute([':id' => $studentId]);
    $row = $st->fetch();
    if (!$row) return null;
    $path = $row['photo_path'];
    return [
        'id'         => (int)$row['id'],
        'photo_path' => $path === null ? null : (string)$path,
    ];
}

/**
 * Set photo_path only while it is still empty. False means someone else
 * already stored a photo (or the filename is not one we generate).
 */
function survey_student_photo_claim(int $studentId, string $filename): bool
{
    if (!survey_student_photo_filename_ok($studentId, $filename)) return false;
    $st = db()->prepare(
        "UPDATE students
            SET photo_path = :p
          WHERE id = :id
            AND (photo_path IS NULL OR photo_path = '')"
    );
    $st->execute([':p' => $filename, ':id' => $studentId]);
    return $st->rowCount() > 0;
}

/** Answer arrays for one survey, newest first. Not capped at the grid's 2000. */
function survey_response_answers_newest_first(int $surveyId): array
{
    $st = db()->prepare(
        "SELECT answers
           FROM survey_responses
          WHERE survey_id = :s
          ORDER BY submitted_at DESC, id DESC"
    );
    $st->execute([':s' => $surveyId]);
    $out = [];
    while ($row = $st->fetch()) {
        $decoded = json_decode((string)($row['answers'] ?? ''), true);
        $out[] = is_array($decoded) ? $decoded : [];
    }
    return $out;
}

/**
 * Apply the rule to every opted-in survey already on file.
 * Idempotent: a second run finds photo_path set and writes nothing.
 * Pass a survey id to limit the run to that row.
 *
 * @return array{filled:int, already:int, skipped:int, failed:int, notes:list<string>}
 */
function survey_backfill_missing_student_photos(?int $onlySurveyId = null): array
{
    $totals = ['filled' => 0, 'already' => 0, 'skipped' => 0, 'failed' => 0, 'notes' => []];
    $add = static function (array $part) use (&$totals): void {
        foreach (['filled', 'already', 'skipped', 'failed'] as $k) {
            $totals[$k] += (int)($part[$k] ?? 0);
        }
        foreach ($part['notes'] ?? [] as $note) {
            if (count($totals['notes']) >= 50) break;
            $totals['notes'][] = (string)$note;
        }
    };

    try {
        $specs = survey_all_specs();
    } catch (Throwable $e) {
        survey_student_photo_log('backfill could not load specs: ' . $e->getMessage());
        $totals['failed']++;
        $totals['notes'][] = 'Could not load survey specs.';
        return $totals;
    }

    foreach ($specs as $key => $entry) {
        $spec = is_array($entry['spec'] ?? null) ? $entry['spec'] : null;
        if ($spec === null || survey_fill_missing_student_photo_config($spec) === null) continue;
        try {
            $st = db()->prepare("SELECT id FROM surveys WHERE spec_key = :k ORDER BY id");
            $st->execute([':k' => (string)$key]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            survey_student_photo_log('backfill could not list surveys for ' . $key . ': ' . $e->getMessage());
            $totals['failed']++;
            $totals['notes'][] = 'Could not list surveys for ' . $key . '.';
            continue;
        }
        if (!is_array($ids)) $ids = [];
        foreach ($ids as $sid) {
            $sid = (int)$sid;
            if ($onlySurveyId !== null && $sid !== $onlySurveyId) continue;
            try {
                $part = survey_fill_missing_from_responses(
                    $spec,
                    survey_response_answers_newest_first($sid),
                    'survey_student_photo_load',
                    'survey_student_photo_claim'
                );
                $add($part);
            } catch (Throwable $e) {
                survey_student_photo_log('backfill failed for survey ' . $sid . ': ' . $e->getMessage());
                $totals['failed']++;
                if (count($totals['notes']) < 50) {
                    $totals['notes'][] = 'Survey ' . $sid . ' could not be read.';
                }
            }
        }
    }
    return $totals;
}

function survey_backfill_missing_student_photos_summary(array $report): string
{
    return 'Admission photos: ' . (int)($report['filled'] ?? 0) . ' filled, '
        . (int)($report['already'] ?? 0) . ' already on file, '
        . (int)($report['skipped'] ?? 0) . ' skipped, '
        . (int)($report['failed'] ?? 0) . ' failed.';
}

// ---- ID card list (read-only) -------------------------------------------
//
// admission_fallback lists every active enrolled child and the photo to
// print. A survey upload wins. An admission photo is used only when the
// survey has no usable photo. Nothing here writes students.photo_path.

const SURVEY_ID_CARD_SOURCE_SURVEY    = 'Survey upload';
const SURVEY_ID_CARD_SOURCE_ADMISSION = 'Admission form';
const SURVEY_ID_CARD_SOURCE_MISSING   = 'Missing';

function survey_id_card_source_label(string $source): string
{
    if ($source === 'survey') return SURVEY_ID_CARD_SOURCE_SURVEY;
    if ($source === 'admission') return SURVEY_ID_CARD_SOURCE_ADMISSION;
    return SURVEY_ID_CARD_SOURCE_MISSING;
}

/** Absolute path of an admission photo, or null when the file is not ours. */
function survey_admission_photo_path(?string $stored): ?string
{
    if ($stored === null) return null;
    $name = basename(str_replace('\\', '/', trim($stored)));
    if ($name === '' || $name === '.' || $name === '..') return null;
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $name)) return null;
    $dir = realpath(student_photos_dir());
    if ($dir === false) return null;
    $path = $dir . DIRECTORY_SEPARATOR . $name;
    if (is_link($path)) return null;
    $real = realpath($path);
    if ($real === false || !is_file($real)) return null;
    if (!str_starts_with($real, $dir . DIRECTORY_SEPARATOR)) return null;
    return $real;
}

/** Answers array from a response row, or from a bare answers array. */
function survey_id_card_answers(array $response): array
{
    if (isset($response['answers']) && is_array($response['answers'])) return $response['answers'];
    if (isset($response['_a']) && is_array($response['_a'])) return $response['_a'];
    return $response;
}

/**
 * Newest first. Rows without a submitted_at keep the order they arrived in,
 * which the caller must already have made newest-first.
 *
 * @param list<array> $responses
 * @return list<array>
 */
function survey_id_card_responses_newest_first(array $responses): array
{
    $dated = false;
    foreach ($responses as $response) {
        if (is_array($response) && (string)($response['submitted_at'] ?? '') !== '') {
            $dated = true;
            break;
        }
    }
    if (!$dated) return array_values(array_filter($responses, 'is_array'));
    $rows = array_values(array_filter($responses, 'is_array'));
    usort($rows, static function (array $a, array $b): int {
        $byTime = strcmp((string)($b['submitted_at'] ?? ''), (string)($a['submitted_at'] ?? ''));
        if ($byTime !== 0) return $byTime;
        return ((int)($b['id'] ?? 0)) <=> ((int)($a['id'] ?? 0));
    });
    return $rows;
}

/**
 * The latest usable survey photo for one child, or null.
 *
 * @param list<array> $responses newest first
 * @return array{ref:array, response_id:int, submitted_at:string, path:string}|null
 */
function survey_id_card_survey_photo(int $studentId, string $personKey, string $photoKey, array $responses): ?array
{
    foreach ($responses as $response) {
        if (!is_array($response)) continue;
        $answers = survey_id_card_answers($response);
        if (survey_person_student_id($answers[$personKey] ?? null) !== $studentId) continue;
        $ref = survey_photo_ref($answers[$photoKey] ?? null);
        if ($ref === null) continue;
        $path = survey_photo_stored_path($ref);
        if ($path === null) continue;
        return [
            'ref'          => $ref,
            'response_id'  => (int)($response['id'] ?? 0),
            'submitted_at' => (string)($response['submitted_at'] ?? ''),
            'path'         => $path,
        ];
    }
    return null;
}

function survey_id_card_zip_filename(string $name, int $studentId, string $path): string
{
    $base = trim($name) !== '' ? trim($name) : ('child ' . $studentId);
    $base = preg_replace('/[^\p{L}\p{N}_ -]+/u', '', $base) ?? '';
    $base = trim((string)preg_replace('/\s+/u', '_', $base));
    $base = str_replace(['/', '\\'], '', $base);
    if ($base === '' || $base === '.' || $base === '..') $base = 'child';
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'heic', 'heif'], true)) $ext = 'img';
    if (function_exists('mb_substr')) $base = mb_substr($base, 0, 60);
    else                              $base = substr($base, 0, 60);
    return $base . '_' . $studentId . '.' . $ext;
}

/**
 * One row per active enrolled child. Survey photo wins over the admission
 * photo. Staff responses are ignored. Does not read or write the database;
 * pass the rows in.
 *
 * @param list<array> $students
 * @param list<array> $responses newest first when they have no submitted_at
 * @return list<array>
 */
function survey_id_card_photo_rows(array $spec, array $students, array $responses): array
{
    $cfg = survey_fill_missing_student_photo_config($spec);
    if ($cfg === null || !$cfg['admission_fallback']) return [];

    $responses = survey_id_card_responses_newest_first($responses);
    $rows = [];
    foreach ($students as $student) {
        if (!is_array($student)) continue;
        if ((int)($student['is_active'] ?? 0) !== 1) continue;
        if ((string)($student['enrollment_status'] ?? '') !== 'enrolled') continue;
        $id = (int)($student['id'] ?? 0);
        if ($id < 1) continue;

        $name = trim((string)($student['first_name'] ?? '') . ' ' . (string)($student['last_name'] ?? ''));
        $surveyPhoto = survey_id_card_survey_photo($id, $cfg['person_key'], $cfg['photo_key'], $responses);
        $admissionPath = survey_admission_photo_path(
            isset($student['photo_path']) ? (string)$student['photo_path'] : null
        );

        $source = 'missing';
        $photoAbs = null;
        $photoUrl = '';
        $photoRef = null;
        $responseId = 0;
        $submitted = '';
        $zipFile = '';
        if ($surveyPhoto !== null) {
            $source = 'survey';
            $photoAbs = $surveyPhoto['path'];
            $photoRef = $surveyPhoto['ref'];
            $responseId = $surveyPhoto['response_id'];
            $submitted = $surveyPhoto['submitted_at'];
            if ($responseId > 0) {
                $photoUrl = survey_photo_staff_link($responseId, $cfg['photo_key']);
            }
        } elseif ($admissionPath !== null) {
            $source = 'admission';
            $photoAbs = $admissionPath;
            $photoUrl = student_photo_url(basename($admissionPath));
        }
        if ($photoAbs !== null) {
            $zipFile = 'photos/' . survey_id_card_zip_filename($name, $id, $photoAbs);
        }

        $rows[] = [
            'student_id'       => $id,
            'name'             => $name,
            'grade'            => (string)($student['grade'] ?? ''),
            'admission_number' => (string)($student['admission_number'] ?? ''),
            'source'           => $source,
            'source_label'     => survey_id_card_source_label($source),
            'photo_url'        => $photoUrl,
            'photo_ref'        => $photoRef,
            'photo_abs'        => $photoAbs,
            'zip_file'         => $zipFile,
            'response_id'      => $responseId,
            'submitted_at'     => $submitted,
        ];
    }

    usort($rows, static function (array $a, array $b): int {
        $rank = ['missing' => 0, 'admission' => 1, 'survey' => 2];
        $bySource = ($rank[$a['source']] ?? 9) <=> ($rank[$b['source']] ?? 9);
        if ($bySource !== 0) return $bySource;
        $byGrade = strcasecmp($a['grade'], $b['grade']);
        if ($byGrade !== 0) return $byGrade;
        return strcasecmp($a['name'], $b['name']);
    });
    return $rows;
}

/** @return array{survey:int, admission:int, missing:int} */
function survey_id_card_photo_counts(array $rows): array
{
    $counts = ['survey' => 0, 'admission' => 0, 'missing' => 0];
    foreach ($rows as $row) {
        $source = (string)($row['source'] ?? '');
        if (isset($counts[$source])) $counts[$source]++;
    }
    return $counts;
}

/** Spreadsheet of the ID card set. UTF-8 BOM so Excel keeps the names. */
function survey_id_card_photo_csv(array $rows): string
{
    $fh = fopen('php://temp', 'r+');
    if ($fh === false) return '';
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, ['Child', 'Class', 'Admission number', 'Source', 'Photo', 'Submitted']);
    foreach ($rows as $row) {
        $when = (string)($row['submitted_at'] ?? '');
        $parsed = $when !== '' ? strtotime($when) : false;
        $stamp = $parsed !== false ? date('Y-m-d H:i', $parsed) : '';
        fputcsv($fh, [
            (string)($row['name'] ?? ''),
            (string)($row['grade'] ?? ''),
            (string)($row['admission_number'] ?? ''),
            (string)($row['source_label'] ?? ''),
            (string)($row['photo_url'] ?? ''),
            $stamp,
        ]);
    }
    rewind($fh);
    $csv = stream_get_contents($fh);
    fclose($fh);
    return is_string($csv) ? $csv : '';
}

/**
 * ZIP of the photos to print, plus a manifest. Reads the files; does not
 * move or rewrite them. Returns false when ZipArchive is unavailable or the
 * archive cannot be opened.
 */
function survey_id_card_photo_zip(array $rows, string $dest): bool
{
    if (!class_exists('ZipArchive')) return false;
    $zip = new ZipArchive();
    if ($zip->open($dest, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) return false;

    $fh = fopen('php://temp', 'r+');
    $manifest = '';
    if ($fh !== false) {
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, ['Child', 'Class', 'Admission number', 'Source', 'File']);
        foreach ($rows as $row) {
            fputcsv($fh, [
                (string)($row['name'] ?? ''),
                (string)($row['grade'] ?? ''),
                (string)($row['admission_number'] ?? ''),
                (string)($row['source_label'] ?? ''),
                (string)($row['zip_file'] ?? ''),
            ]);
        }
        rewind($fh);
        $manifest = (string)stream_get_contents($fh);
        fclose($fh);
    }
    $zip->addFromString('manifest.csv', $manifest);
    foreach ($rows as $row) {
        $path = (string)($row['photo_abs'] ?? '');
        $name = (string)($row['zip_file'] ?? '');
        if ($path === '' || $name === '' || !is_file($path) || is_link($path)) continue;
        if (!str_starts_with($name, 'photos/') || str_contains($name, '..')) continue;
        $zip->addFile($path, $name);
    }
    return $zip->close();
}

/**
 * The ID card list for one live survey. Read-only.
 *
 * @return list<array>
 */
function survey_id_card_photo_roster(int $surveyId, array $spec): array
{
    if (!survey_id_card_fallback_enabled($spec)) return [];
    try {
        $students = db()->query(
            "SELECT id, first_name, last_name, grade, admission_number, photo_path,
                    is_active, enrollment_status
               FROM students
              WHERE is_active = 1 AND enrollment_status = 'enrolled'
              ORDER BY grade, first_name, last_name"
        )->fetchAll();
        if (!is_array($students)) $students = [];
        $st = db()->prepare(
            "SELECT id, answers, submitted_at
               FROM survey_responses
              WHERE survey_id = :s
              ORDER BY submitted_at DESC, id DESC"
        );
        $st->execute([':s' => $surveyId]);
        $responses = [];
        while ($row = $st->fetch()) {
            $decoded = json_decode((string)($row['answers'] ?? ''), true);
            $responses[] = [
                'id'           => (int)$row['id'],
                'submitted_at' => (string)$row['submitted_at'],
                'answers'      => is_array($decoded) ? $decoded : [],
            ];
        }
    } catch (Throwable $e) {
        survey_student_photo_log('id card roster failed: ' . $e->getMessage());
        return [];
    }
    return survey_id_card_photo_rows($spec, $students, $responses);
}

/** Thumbnail for one ID card row. Output is escaped. */
function survey_id_card_photo_render(array $row, string $photoKey): void
{
    if (($row['source'] ?? '') === 'survey' && (int)($row['response_id'] ?? 0) > 0) {
        survey_photo_render((int)$row['response_id'], $photoKey, $row['photo_ref'] ?? null);
        return;
    }
    if (($row['source'] ?? '') === 'admission' && (string)($row['photo_url'] ?? '') !== '') {
        $href = e((string)$row['photo_url']);
        $style = 'width:72px;height:72px;object-fit:cover;border-radius:8px;border:1px solid #eadfe5;display:block;background:#fff5fa;';
        echo '<a href="' . $href . '" target="_blank" rel="noopener">';
        echo '<img src="' . $href . '" alt="" style="' . $style . '" loading="lazy">';
        echo '</a>';
        return;
    }
    echo '<span class="muted">—</span>';
}
