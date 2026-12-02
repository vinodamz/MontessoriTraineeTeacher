<?php
/**
 * Copy survey photos onto students who have no admission photo yet.
 *
 * Only surveys whose spec sets fill_missing_student_photo are considered.
 * The latest response for each child wins. A photo already on the admission
 * record is left alone, and running this again does not write a second file.
 *
 * Staff run the same job from Parent surveys → "Fill missing admission photos"
 * (admins only). This script is the command-line form of that button, for a
 * shell on the server:
 *
 *   php scripts/survey_fill_student_photos.php
 *   php scripts/survey_fill_student_photos.php --survey=6
 *
 * Exit 1 when a copy failed. A HEIC this server cannot convert is a skip,
 * not a failure — the log names the student so staff can add that photo.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this from the command line.\n");
    exit(1);
}

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/surveys.php';

$only = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--survey=([1-9][0-9]*)$/', $arg, $m)) {
        $only = (int)$m[1];
        continue;
    }
    fwrite(STDERR, "Unknown argument: {$arg}\nUsage: php scripts/survey_fill_student_photos.php [--survey=ID]\n");
    exit(1);
}

$report = survey_backfill_missing_student_photos($only);
echo survey_backfill_missing_student_photos_summary($report), "\n";
foreach ($report['notes'] as $note) {
    echo $note, "\n";
}
exit(((int)$report['failed']) > 0 ? 1 : 0);
