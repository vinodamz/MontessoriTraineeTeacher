<?php
/**
 * Opt-in: a survey photo fills a missing admission photo.
 *
 * The live students table is not used. Load and claim are stand-ins, and both
 * photo directories point at temp folders.
 *
 * Run: php tests/survey_fill_student_photo_test.php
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

$root = sys_get_temp_dir() . '/survey-fill-' . bin2hex(random_bytes(4));
$surveyDir = $root . '/survey';
$studentDir = $root . '/students';
$logFile = $root . '/error.log';
mkdir($surveyDir, 0700, true);
mkdir($studentDir, 0700, true);
survey_photos_testing_dir($surveyDir);
student_photos_testing_dir($studentDir);
ini_set('error_log', $logFile);

function base_spec(bool $flag = true): array
{
    $spec = [
        'key' => 'id_card_photos_demo',
        'title' => 'ID card photos',
        'sections' => [[
            'title' => 'Your details',
            'questions' => [
                ['key' => 'person', 'type' => 'select', 'label' => 'Select name', 'required' => true,
                 'options' => ['student_7' => 'A Child', 'staff_4' => 'A Teacher']],
                ['key' => 'photo', 'type' => 'photo', 'label' => 'Upload a photo', 'required' => true],
            ],
        ]],
    ];
    if ($flag) {
        $spec['fill_missing_student_photo'] = ['person_key' => 'person', 'photo_key' => 'photo'];
    }
    return $spec;
}

function validated_spec(bool $flag = true): array
{
    $v = survey_definition_validate(base_spec($flag));
    if (!$v['ok']) {
        throw new RuntimeException('spec failed validation: ' . implode(' ', $v['errors']));
    }
    return $v['spec'];
}

function stored_name(string $ext): string
{
    return bin2hex(random_bytes(16)) . '.' . $ext;
}

function put_survey_file(string $bytes, string $ext): string
{
    $name = stored_name($ext);
    file_put_contents(survey_photos_dir() . '/' . $name, $bytes);
    return $name;
}

function photo_answer(string $file, string $mime): array
{
    return [
        'file' => $file,
        'mime' => $mime,
        'size' => (int)filesize(survey_photos_dir() . '/' . $file),
        'name' => 'phone-photo.' . pathinfo($file, PATHINFO_EXTENSION),
    ];
}

/** @return array{0:callable, 1:callable, 2:ArrayObject} */
function student_store(array $seed): array
{
    // ArrayObject so the claim closure and the test share one row map.
    // A plain array returned from here would be a copy, and the test would
    // not see the filename the claim stored.
    $box = new ArrayObject($seed);
    $load = function (int $id) use ($box): ?array {
        if (!$box->offsetExists($id)) return null;
        $row = $box[$id];
        return is_array($row) ? $row : null;
    };
    $claim = function (int $id, string $filename) use ($box): bool {
        if (!$box->offsetExists($id)) return false;
        if (!survey_student_photo_filename_ok($id, $filename)) return false;
        $row = $box[$id];
        $cur = $row['photo_path'] ?? null;
        if ($cur !== null && $cur !== '') return false;
        $row['photo_path'] = $filename;
        $box[$id] = $row;
        return true;
    };
    return [$load, $claim, $box];
}

function student_files(): array
{
    $paths = glob(student_photos_dir() . '/*') ?: [];
    sort($paths);
    return $paths;
}

$pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$pngBlue = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

// --- Spec flag -----------------------------------------------------------

$plain = survey_definition_validate(base_spec(false));
expect_true($plain['ok'], 'a survey without the flag still validates');
expect_true(!array_key_exists('fill_missing_student_photo', $plain['spec']), 'validation does not invent the flag');

$off = base_spec(false);
$off['fill_missing_student_photo'] = false;
$offV = survey_definition_validate($off);
expect_true($offV['ok'], 'an explicit false flag still validates');
expect_true(!array_key_exists('fill_missing_student_photo', $offV['spec']), 'false does not opt the survey in');

$with = survey_definition_validate(base_spec(true));
expect_true($with['ok'], 'person + photo flag validates');
expect_same(
    $with['spec']['fill_missing_student_photo'],
    ['person_key' => 'person', 'photo_key' => 'photo'],
    'validated spec keeps the flag exactly'
);

$badPhoto = base_spec(true);
$badPhoto['fill_missing_student_photo']['photo_key'] = 'portrait';
$bad = survey_definition_validate($badPhoto);
expect_true(!$bad['ok'], 'a photo_key that is not a question is rejected');
expect_true(
    str_contains(implode("\n", $bad['errors']), 'portrait'),
    'the error names the missing photo key'
);

$badType = base_spec(true);
$badType['fill_missing_student_photo']['photo_key'] = 'person';
$badTypeV = survey_definition_validate($badType);
expect_true(!$badTypeV['ok'], 'photo_key must be a photo question');

$badShape = base_spec(false);
$badShape['fill_missing_student_photo'] = 'yes';
$badShapeV = survey_definition_validate($badShape);
expect_true(!$badShapeV['ok'], 'a string flag is rejected');

expect_same(survey_person_student_id('student_13'), 13, 'student_13 is student 13');
expect_same(survey_person_student_id('staff_4'), null, 'staff values are not students');
expect_same(survey_person_student_id('student_0'), null, 'student_0 is not an id');
expect_same(survey_person_student_id('student_13 '), null, 'a trailing space is not a student id');
expect_same(survey_person_student_id('Student_13'), null, 'the prefix is case sensitive');
expect_same(survey_person_student_id(13), null, 'a bare id is not a person value');
expect_same(survey_person_student_id(['student_13']), null, 'an array is not a person value');

expect_true(survey_student_photo_filename_ok(7, 'child7_' . str_repeat('ab', 8) . '.jpg'), 'admission filename matches child{id}_{16 hex}.ext');
expect_true(!survey_student_photo_filename_ok(7, 'child8_' . str_repeat('ab', 8) . '.jpg'), 'the id in the filename has to be that student');
expect_true(!survey_student_photo_filename_ok(7, 'child7_' . str_repeat('ab', 8) . '.heic'), 'heic is not an admission filename');

// --- Copy a missing photo ------------------------------------------------

$spec = validated_spec(true);
$file = put_survey_file($pngBytes, 'png');
$src = survey_photos_dir() . '/' . $file;
[$load, $claim, $students] = student_store([
    7 => ['id' => 7, 'photo_path' => null],
]);
$answers = ['person' => 'student_7', 'photo' => photo_answer($file, 'image/png')];
$result = survey_apply_missing_student_photo($spec, $answers, $load, $claim);
expect_same($result['status'], 'filled', 'an empty admission photo is filled');
$stored = $students[7]['photo_path'];
expect_true(is_string($stored) && preg_match('/^child7_[a-f0-9]{16}\.png$/', $stored) === 1, 'photo_path is child7_{16 hex}.png');
$dest = student_photos_dir() . '/' . $stored;
expect_true(is_file($dest), 'the admission file was written');
expect_true(is_file($src), 'the survey file is still there');
expect_same(md5_file($src), md5_file($dest), 'the admission file is a byte copy');
expect_true(fileinode($src) !== fileinode($dest), 'the admission file is not a hard link');
expect_true(!is_link($dest), 'the admission file is not a symlink');

// Empty string is missing, same as null.
$fileEmpty = put_survey_file($pngBytes, 'png');
[$loadE, $claimE, $studentsE] = student_store([
    7 => ['id' => 7, 'photo_path' => ''],
]);
$emptyResult = survey_apply_missing_student_photo($spec, [
    'person' => 'student_7',
    'photo'  => photo_answer($fileEmpty, 'image/png'),
], $loadE, $claimE);
expect_same($emptyResult['status'], 'filled', 'a blank photo_path is treated as missing');
expect_true(preg_match('/^child7_[a-f0-9]{16}\.png$/', (string)$studentsE[7]['photo_path']) === 1, 'blank photo_path is replaced with a filename');

// --- Never overwrite -----------------------------------------------------

$existingName = 'child7_' . str_repeat('cd', 8) . '.jpg';
file_put_contents(student_photos_dir() . '/' . $existingName, 'already-there');
$before = student_files();
[$loadK, $claimK, $studentsK] = student_store([
    7 => ['id' => 7, 'photo_path' => $existingName],
]);
$keptSrc = survey_photos_dir() . '/' . $file;
$kept = survey_apply_missing_student_photo($spec, $answers, $loadK, $claimK);
expect_same($kept['status'], 'already', 'an existing photo is left alone');
expect_same($studentsK[7]['photo_path'], $existingName, 'photo_path is unchanged');
expect_same(student_files(), $before, 'no new admission file is written');
expect_same(file_get_contents(student_photos_dir() . '/' . $existingName), 'already-there', 'the existing admission file is unchanged');
expect_true(is_file($keptSrc), 'the survey file is not moved when the child already has a photo');

[$loadSp, $claimSp, $studentsSp] = student_store([
    7 => ['id' => 7, 'photo_path' => ' '],
]);
$space = survey_apply_missing_student_photo($spec, $answers, $loadSp, $claimSp);
expect_same($space['status'], 'already', 'a non-empty photo_path is not treated as missing');
expect_same($studentsSp[7]['photo_path'], ' ', 'whitespace already stored is not overwritten');

// --- Staff, missing student, no flag ------------------------------------

$loads = 0;
$noLoad = function (int $id) use (&$loads): ?array {
    $loads++;
    return null;
};
$noClaim = function () use (&$loads): bool {
    $loads++;
    return false;
};
$staff = survey_apply_missing_student_photo($spec, [
    'person' => 'staff_4',
    'photo'  => photo_answer($file, 'image/png'),
], $noLoad, $noClaim);
expect_same($staff['status'], 'skipped', 'a staff person is ignored');
expect_same($loads, 0, 'a staff value does not look up a student');

$missing = survey_apply_missing_student_photo($spec, $answers, function () {
    return null;
}, $noClaim);
expect_same($missing['status'], 'skipped', 'a missing student is skipped');
expect_contains(file_get_contents($logFile) ?: '', 'does not exist', 'a missing student is logged');
expect_true(is_file($src), 'a missing student does not remove the survey file');

$unflagged = validated_spec(false);
$flagLoads = 0;
survey_maybe_fill_missing_student_photo($unflagged, $answers, function () use (&$flagLoads) {
    $flagLoads++;
    return null;
}, function () use (&$flagLoads) {
    $flagLoads++;
    return false;
});
expect_same($flagLoads, 0, 'a survey without the flag does not touch student photos');

// --- Failure must not throw, and must not leave an unclaimed file --------

[$loadBoom, $claimBoomUnused, $studentsBoom] = student_store([
    7 => ['id' => 7, 'photo_path' => null],
]);
unset($claimBoomUnused, $studentsBoom);
$filesBeforeFail = student_files();
$boom = survey_apply_missing_student_photo($spec, $answers, $loadBoom, function () {
    throw new RuntimeException('database went away');
});
expect_same($boom['status'], 'failed', 'a claim error is a failed fill, not an exception');
expect_same(student_files(), $filesBeforeFail, 'a failed claim removes the copy it just made');
expect_true(is_file($src), 'a failed claim leaves the survey file');
expect_contains(file_get_contents($logFile) ?: '', 'database went away', 'the claim error is logged');

$threw = false;
try {
    survey_maybe_fill_missing_student_photo($spec, $answers, $loadBoom, function () {
        throw new RuntimeException('still down');
    });
} catch (Throwable $e) {
    $threw = true;
}
expect_true(!$threw, 'the submit hook does not throw when the fill fails');

$lost = survey_apply_missing_student_photo($spec, [
    'person' => 'student_9',
    'photo'  => photo_answer($file, 'image/png'),
], function (int $id) {
    return ['id' => $id, 'photo_path' => null];
}, function () {
    return false;
});
expect_same($lost['status'], 'already', 'losing the conditional update does not keep an orphan file');
expect_same(
    count(array_filter(student_files(), static fn ($p) => str_contains(basename($p), 'child9_'))),
    0,
    'the unclaimed child9 file is removed'
);

// --- Latest response wins, then a second run does nothing ---------------

$older = put_survey_file($pngBlue, 'png');
$newer = put_survey_file($pngBytes, 'png');
[$loadB, $claimB, $studentsB] = student_store([
    7 => ['id' => 7, 'photo_path' => null],
    8 => ['id' => 8, 'photo_path' => null],
]);
$batch = survey_fill_missing_from_responses($spec, [
    ['person' => 'staff_4', 'photo' => photo_answer($newer, 'image/png')],
    ['person' => 'student_7', 'photo' => photo_answer($newer, 'image/png')],
    ['person' => 'student_7', 'photo' => photo_answer($older, 'image/png')],
    ['person' => 'student_8', 'photo' => photo_answer($older, 'image/png')],
], $loadB, $claimB);
expect_same($batch['filled'], 2, 'each student is filled once');
expect_same($batch['skipped'], 2, 'staff and the older response are skipped');
expect_same(
    md5_file(student_photos_dir() . '/' . $studentsB[7]['photo_path']),
    md5_file(survey_photos_dir() . '/' . $newer),
    'the latest photo for the student is the one copied'
);
expect_true(is_file(survey_photos_dir() . '/' . $older), 'the older survey file is not removed');
expect_true(is_file(survey_photos_dir() . '/' . $newer), 'the newer survey file is not removed');

$firstSaved = $studentsB[7]['photo_path'];
$again = survey_fill_missing_from_responses($spec, [
    ['person' => 'student_7', 'photo' => photo_answer($newer, 'image/png')],
    ['person' => 'student_8', 'photo' => photo_answer($older, 'image/png')],
], $loadB, $claimB);
expect_same($again['filled'], 0, 'a second run fills nothing');
expect_same($again['already'], 2, 'a second run sees the photos already stored');
expect_same($studentsB[7]['photo_path'], $firstSaved, 'the stored filename does not change on the second run');
$namesAfter = array_map('basename', student_files());
expect_true(in_array($studentsB[7]['photo_path'], $namesAfter, true), 'the first copy is still the admission file');

// Latest HEIC that cannot be decoded does not fall through to an older JPEG.
$heicName = put_survey_file(pack('N', 20) . 'ftypheic' . pack('N', 0) . 'heic', 'heic');
$jpegFallback = put_survey_file("\xFF\xD8\xFF\xD9", 'jpg');
[$loadH, $claimH, $studentsH] = student_store([
    11 => ['id' => 11, 'photo_path' => null],
]);
$heicBatch = survey_fill_missing_from_responses($spec, [
    ['person' => 'student_11', 'photo' => photo_answer($heicName, 'image/heic')],
    ['person' => 'student_11', 'photo' => photo_answer($jpegFallback, 'image/jpeg')],
], $loadH, $claimH);
expect_same($studentsH[11]['photo_path'], null, 'an unconverted HEIC does not get replaced by an older photo');
expect_same($heicBatch['filled'], 0, 'an unconverted HEIC fills nothing');
expect_true(is_file(survey_photos_dir() . '/' . $heicName), 'the HEIC survey file stays put');
expect_contains(
    file_get_contents($logFile) ?: '',
    'could not be converted',
    'an unconverted HEIC is logged for staff'
);
expect_same(
    count(array_filter(student_files(), static fn ($p) => str_contains(basename($p), 'child11_'))),
    0,
    'no admission file is written for an unconverted HEIC'
);

// --- Large images --------------------------------------------------------

$smallJpeg = $root . '/small.jpg';
$im = imagecreatetruecolor(16, 16);
$red = imagecolorallocate($im, 220, 30, 70);
imagefilledrectangle($im, 0, 0, 15, 15, $red);
imagejpeg($im, $smallJpeg, 90);
imagedestroy($im);
$padded = survey_photos_dir() . '/' . stored_name('jpg');
file_put_contents($padded, file_get_contents($smallJpeg) . str_repeat("\0", STUDENT_PHOTO_MAX_BYTES));
$paddedName = basename($padded);
$canDecodePad = @imagecreatefromjpeg($padded);
if ($canDecodePad) imagedestroy($canDecodePad);

$preparedPad = survey_photo_admission_bytes($padded, 'image/jpeg');
expect_true(is_array($preparedPad), 'an oversize jpeg still produces admission bytes');
if ($canDecodePad) {
    expect_true(empty($preparedPad['oversized']), 'a decodable oversize jpeg is resized instead of copied whole');
    expect_true((int)filesize($preparedPad['path']) <= STUDENT_PHOTO_MAX_BYTES, 'the resized jpeg is within 5 MB');
    expect_same($preparedPad['ext'], 'jpg', 'the resized file is a jpeg');
    if (!empty($preparedPad['temporary']) && is_file($preparedPad['path'])) @unlink($preparedPad['path']);
} else {
    expect_true(!empty($preparedPad['oversized']), 'an undecodable oversize jpeg is marked for copy-anyway');
}

$junkName = put_survey_file(str_repeat('J', STUDENT_PHOTO_MAX_BYTES + 32), 'jpg');
$junkPath = survey_photos_dir() . '/' . $junkName;
$junkPrepared = survey_photo_admission_bytes($junkPath, 'image/jpeg');
expect_true(is_array($junkPrepared) && !empty($junkPrepared['oversized']), 'a jpeg GD cannot resize is copied anyway');
expect_same($junkPrepared['path'], $junkPath, 'copy-anyway uses the original file');

[$loadJ, $claimJ, $studentsJ] = student_store([
    15 => ['id' => 15, 'photo_path' => null],
]);
$junkResult = survey_apply_missing_student_photo($spec, [
    'person' => 'student_15',
    'photo'  => photo_answer($junkName, 'image/jpeg'),
], $loadJ, $claimJ);
expect_same($junkResult['status'], 'filled', 'copy-anyway still fills the admission photo');
$junkDest = student_photos_dir() . '/' . $studentsJ[15]['photo_path'];
expect_true(is_file($junkPath), 'copy-anyway leaves the survey file');
expect_same(md5_file($junkPath), md5_file($junkDest), 'copy-anyway is a real copy of the original');
expect_true((int)filesize($junkDest) > STUDENT_PHOTO_MAX_BYTES, 'the copied file may exceed the 5 MB form limit');
expect_contains(file_get_contents($logFile) ?: '', 'copied anyway', 'copying over 5 MB is logged');

// A normal under-limit jpeg is copied as jpeg, not re-encoded.
$okJpegName = stored_name('jpg');
copy($smallJpeg, survey_photos_dir() . '/' . $okJpegName);
[$loadOk, $claimOk, $studentsOk] = student_store([
    16 => ['id' => 16, 'photo_path' => null],
]);
$okJpeg = survey_apply_missing_student_photo($spec, [
    'person' => 'student_16',
    'photo'  => photo_answer($okJpegName, 'image/jpeg'),
], $loadOk, $claimOk);
expect_same($okJpeg['status'], 'filled', 'a small jpeg fills the admission photo');
expect_true(preg_match('/^child16_[a-f0-9]{16}\.jpg$/', (string)$studentsOk[16]['photo_path']) === 1, 'a jpeg keeps the jpg extension');
expect_same(
    md5_file(survey_photos_dir() . '/' . $okJpegName),
    md5_file(student_photos_dir() . '/' . $studentsOk[16]['photo_path']),
    'a small jpeg is copied without re-encoding'
);

// Decodable oversize goes through the same apply path and stays within 5 MB.
if ($canDecodePad) {
    [$loadP, $claimP, $studentsP] = student_store([
        17 => ['id' => 17, 'photo_path' => null],
    ]);
    $padResult = survey_apply_missing_student_photo($spec, [
        'person' => 'student_17',
        'photo'  => photo_answer($paddedName, 'image/jpeg'),
    ], $loadP, $claimP);
    expect_same($padResult['status'], 'filled', 'a decodable oversize jpeg fills the admission photo');
    $padDest = student_photos_dir() . '/' . $studentsP[17]['photo_path'];
    expect_true(is_file(survey_photos_dir() . '/' . $paddedName), 'resizing does not remove the survey file');
    expect_true((int)filesize($padDest) <= STUDENT_PHOTO_MAX_BYTES, 'the admission copy of a decodable oversize jpeg is within 5 MB');
    expect_true(fileinode(survey_photos_dir() . '/' . $paddedName) !== fileinode($padDest), 'the resized admission file is its own file');
}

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
