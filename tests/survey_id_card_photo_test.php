<?php
/**
 * ID card list: a survey photo wins, otherwise the admission photo.
 * Read-only — students.photo_path is never written.
 *
 * Run: php tests/survey_id_card_photo_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/surveys.php';

$failed = 0;
$passed = 0;

function expect_same($got, $want, string $name): void
{
    global $failed, $passed;
    if ($got === $want) {
        $passed++;
        echo "ok  $name\n";
        return;
    }
    $failed++;
    echo "FAIL $name\n";
    echo "     got  " . var_export($got, true) . "\n";
    echo "     want " . var_export($want, true) . "\n";
}

function expect_true($got, string $name): void
{
    expect_same((bool)$got, true, $name);
}

function expect_contains(string $haystack, string $needle, string $name): void
{
    expect_true(str_contains($haystack, $needle), $name);
}

$root = sys_get_temp_dir() . '/id-card-' . bin2hex(random_bytes(4));
$surveyDir = $root . '/survey';
$studentDir = $root . '/students';
mkdir($surveyDir, 0700, true);
mkdir($studentDir, 0700, true);
survey_photos_testing_dir($surveyDir);
student_photos_testing_dir($studentDir);

$pngA = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$pngB = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

function spec_with(bool $fallback): array
{
    $spec = [
        'key' => 'id_card_photos_demo',
        'title' => 'ID card photos',
        'sections' => [[
            'title' => 'Details',
            'questions' => [
                ['key' => 'person', 'type' => 'select', 'label' => 'Select name', 'required' => true,
                 'options' => ['student_7' => 'A Child', 'staff_4' => 'A Teacher']],
                ['key' => 'photo', 'type' => 'photo', 'label' => 'Upload a photo', 'required' => true],
            ],
        ]],
        'fill_missing_student_photo' => [
            'person_key' => 'person',
            'photo_key' => 'photo',
        ],
    ];
    if ($fallback) $spec['fill_missing_student_photo']['admission_fallback'] = true;
    $v = survey_definition_validate($spec);
    if (!$v['ok']) {
        throw new RuntimeException(implode(' ', $v['errors']));
    }
    return $v['spec'];
}

function put_bytes(string $dir, string $name, string $bytes): string
{
    file_put_contents($dir . '/' . $name, $bytes);
    return $dir . '/' . $name;
}

function survey_file(string $bytes): array
{
    $name = bin2hex(random_bytes(16)) . '.png';
    put_bytes(survey_photos_dir(), $name, $bytes);
    return [
        'file' => $name,
        'mime' => 'image/png',
        'size' => strlen($bytes),
        'name' => 'phone.png',
    ];
}

function child(int $id, string $first, string $last, ?string $photo, string $status = 'enrolled', int $active = 1): array
{
    return [
        'id' => $id,
        'first_name' => $first,
        'last_name' => $last,
        'grade' => 'LKG',
        'admission_number' => 'A' . $id,
        'photo_path' => $photo,
        'is_active' => $active,
        'enrollment_status' => $status,
    ];
}

function by_id(array $rows): array
{
    $out = [];
    foreach ($rows as $row) $out[$row['student_id']] = $row;
    return $out;
}

// --- Spec flag -----------------------------------------------------------

$plain = spec_with(false);
expect_same(
    $plain['fill_missing_student_photo'],
    ['person_key' => 'person', 'photo_key' => 'photo'],
    'omitting admission_fallback leaves the write-only flag'
);
expect_true(!survey_id_card_fallback_enabled($plain), 'the ID card list stays off without the flag');

$on = spec_with(true);
expect_same(
    $on['fill_missing_student_photo'],
    ['person_key' => 'person', 'photo_key' => 'photo', 'admission_fallback' => true],
    'true admission_fallback is kept on the spec'
);
expect_true(survey_id_card_fallback_enabled($on), 'the ID card list is on when the flag is true');

$explicitOff = spec_with(false);
$explicitOffRaw = $explicitOff;
$explicitOffRaw['fill_missing_student_photo']['admission_fallback'] = false;
$explicitOffRaw['sections'] = $plain['sections'];
$explicitOffRaw['key'] = 'id_card_photos_demo';
$explicitOffRaw['title'] = 'ID card photos';
$revalidated = survey_definition_validate($explicitOffRaw);
expect_true($revalidated['ok'], 'false admission_fallback still validates');
expect_true(
    !array_key_exists('admission_fallback', $revalidated['spec']['fill_missing_student_photo']),
    'false is not stored on the spec'
);

$bad = spec_with(false);
$bad['fill_missing_student_photo']['admission_fallback'] = 'yes';
$badV = survey_definition_validate($bad);
expect_true(!$badV['ok'], 'a non-boolean admission_fallback is rejected');
expect_contains(implode("\n", $badV['errors']), 'admission_fallback', 'the error names admission_fallback');

// --- Roster --------------------------------------------------------------

$spec = spec_with(true);
$surveyA = survey_file($pngA);
$surveyB = survey_file($pngB);
$admissionName = 'child8_' . bin2hex(random_bytes(8)) . '.png';
$admissionPath = put_bytes(student_photos_dir(), $admissionName, $pngB);
$admissionOnlyName = 'legacy_' . bin2hex(random_bytes(4)) . '.jpg';
$admissionOnlyPath = put_bytes(student_photos_dir(), $admissionOnlyName, $pngA);
$beforeSurvey = md5_file(survey_photos_dir() . '/' . $surveyA['file']);
$beforeAdmission = md5_file($admissionPath);

$students = [
    child(7, 'Survey', 'Wins', $admissionName),
    child(8, 'Admission', 'Only', $admissionOnlyName),
    child(9, 'No', 'Photo', null),
    child(10, 'Reply', 'NoPhoto', $admissionName),
    child(11, 'Gone', 'Child', null, 'withdrawn', 1),
    child(12, 'Inactive', 'Child', $admissionName, 'enrolled', 0),
];
$responses = [
    [
        'id' => 30,
        'submitted_at' => '2026-03-02 10:00:00',
        'answers' => ['person' => 'student_7', 'photo' => $surveyA],
    ],
    [
        'id' => 20,
        'submitted_at' => '2026-01-02 10:00:00',
        'answers' => ['person' => 'student_7', 'photo' => $surveyB],
    ],
    [
        'id' => 25,
        'submitted_at' => '2026-02-02 10:00:00',
        'answers' => ['person' => 'student_10'],
    ],
    [
        'id' => 40,
        'submitted_at' => '2026-03-03 10:00:00',
        'answers' => ['person' => 'staff_4', 'photo' => $surveyB],
    ],
];

$rows = survey_id_card_photo_rows($spec, $students, $responses);
$got = by_id($rows);
expect_same(array_keys($got), [9, 8, 10, 7], 'missing children come first, then admission, then survey');
expect_same($got[7]['source_label'], 'Survey upload', 'a survey photo wins over the admission photo');
expect_same($got[7]['response_id'], 30, 'the latest survey photo is the one used');
expect_same(md5_file($got[7]['photo_abs']), md5_file(survey_photos_dir() . '/' . $surveyA['file']), 'the winning file is the newer survey photo');
expect_same($got[8]['source_label'], 'Admission form', 'a child with no response uses the admission photo');
expect_same(md5_file($got[8]['photo_abs']), md5_file($admissionOnlyPath), 'the admission file is the one listed');
expect_same($got[9]['source_label'], 'Missing', 'a child with neither photo is missing');
expect_same($got[9]['photo_abs'], null, 'a missing child has no file');
expect_same($got[10]['source_label'], 'Admission form', 'a response without a photo falls back to admission');
expect_true(!isset($got[11]), 'a withdrawn child is not on the ID card list');
expect_true(!isset($got[12]), 'an inactive child is not on the ID card list');
expect_same(count($rows), 4, 'staff responses do not add a row');

$counts = survey_id_card_photo_counts($rows);
expect_same($counts, ['survey' => 1, 'admission' => 2, 'missing' => 1], 'counts match the sources');

// An older survey photo is used when the latest response has none.
$olderOnly = survey_id_card_photo_rows($spec, [child(7, 'Survey', 'Wins', null)], [
    ['id' => 2, 'submitted_at' => '2026-04-01 09:00:00', 'answers' => ['person' => 'student_7']],
    ['id' => 1, 'submitted_at' => '2026-01-01 09:00:00', 'answers' => ['person' => 'student_7', 'photo' => $surveyB]],
]);
expect_same($olderOnly[0]['source'], 'survey', 'an earlier survey photo still counts as a survey upload');
expect_same($olderOnly[0]['response_id'], 1, 'the response that actually has the photo is linked');

// A path that does not point at a file is not an admission photo.
$ghost = survey_id_card_photo_rows($spec, [child(7, 'Survey', 'Wins', 'child7_0123456789abcdef.png')], []);
expect_same($ghost[0]['source_label'], 'Missing', 'a photo_path with no file is missing');

$offRows = survey_id_card_photo_rows($plain, $students, $responses);
expect_same($offRows, [], 'without the flag there is no ID card list');

// Read-only: the files we started with are untouched.
expect_same(md5_file(survey_photos_dir() . '/' . $surveyA['file']), $beforeSurvey, 'listing does not rewrite the survey file');
expect_same(md5_file($admissionPath), $beforeAdmission, 'listing does not rewrite the admission file');
expect_same($students[0]['photo_path'], $admissionName, 'the student photo_path value is unchanged');

// --- CSV and ZIP ---------------------------------------------------------

$csv = survey_id_card_photo_csv($rows);
expect_true(str_starts_with($csv, "\xEF\xBB\xBF"), 'the ID card CSV has a UTF-8 BOM');
expect_contains($csv, 'Survey upload', 'the CSV names a survey upload');
expect_contains($csv, 'Admission form', 'the CSV names an admission photo');
expect_contains($csv, 'Missing', 'the CSV names a missing photo');
expect_contains($csv, 'No Photo', 'the CSV includes a child who did not upload');
expect_true(!str_contains($csv, 'staff_4'), 'the CSV does not list a staff person value');

$beforeOnly = md5_file($admissionOnlyPath);
$zipPath = $root . '/cards.zip';
expect_true(survey_id_card_photo_zip($rows, $zipPath), 'the photo ZIP is written');
$zip = new ZipArchive();
expect_true($zip->open($zipPath) === true, 'the photo ZIP opens');
$manifest = (string)$zip->getFromName('manifest.csv');
expect_contains($manifest, 'Survey upload', 'the ZIP manifest names the survey source');
expect_contains($manifest, 'Admission form', 'the ZIP manifest names the admission source');
expect_contains($manifest, 'Missing', 'the ZIP manifest includes a child with no photo');
$surveyEntry = (string)$got[7]['zip_file'];
$admissionEntry = (string)$got[8]['zip_file'];
expect_same($zip->getFromName($surveyEntry), $pngA, 'the ZIP survey photo is the survey bytes');
expect_same($zip->getFromName($admissionEntry), $pngA, 'the ZIP admission photo is the admission bytes');
expect_same($got[9]['zip_file'], '', 'a missing child has no ZIP entry name');
$zip->close();
expect_same(md5_file(survey_photos_dir() . '/' . $surveyA['file']), $beforeSurvey, 'packing the ZIP does not move the survey file');
expect_same(md5_file($admissionOnlyPath), $beforeOnly, 'packing the ZIP does not rewrite the admission file');
expect_true(is_file($admissionOnlyPath), 'the admission file was not removed');

// Cleanup.
survey_photos_testing_dir(null);
student_photos_testing_dir(null);
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $item) {
    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
}
@rmdir($root);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
