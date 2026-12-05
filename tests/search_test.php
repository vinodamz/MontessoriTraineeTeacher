<?php
/** Permission regressions using real queries on disposable tables, never school records.
 * Run: php tests/search_test.php
 * MariaDB/native prepares: php tests/search_test.php --local-db
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/search.php';

function search_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    echo "ok $message\n";
}

function search_urls(array $results, string $type): array
{
    return array_values(array_column(array_filter($results,
        static fn(array $result): bool => $result['type'] === $type), 'url'));
}

try {
    $local = in_array('--local-db', $argv, true);
    $pdo = $local ? db() : new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    if (!$local) {
        $pdo->sqliteCreateFunction('CONCAT', static fn(...$parts): string => implode('', $parts));
        $pdo->sqliteCreateFunction('FIND_IN_SET', static function (string $needle, ?string $set): int {
            $index = array_search($needle, explode(',', $set ?? ''), true);
            return $index === false ? 0 : $index + 1;
        });
    }
    // TEMPORARY tables shadow production names on this connection only and are
    // automatically removed at process exit. No persistent fixtures or deletes.
    $pdo->exec('CREATE TEMPORARY TABLE users (id INTEGER PRIMARY KEY, name VARCHAR(120),
        role VARCHAR(30), modules VARCHAR(255), active INTEGER, pin_hash VARCHAR(255))');
    $pdo->exec('CREATE TEMPORARY TABLE students (id INTEGER PRIMARY KEY, first_name VARCHAR(100),
        last_name VARCHAR(100), grade VARCHAR(60), admission_number VARCHAR(60), teacher_id INTEGER)');
    $pdo->exec('CREATE TEMPORARY TABLE student_parents (id INTEGER PRIMARY KEY, student_id INTEGER,
        name VARCHAR(120), relation VARCHAR(20), email VARCHAR(120), phone VARCHAR(40))');

    $userInsert = $pdo->prepare('INSERT INTO users VALUES (?, ?, ?, ?, ?, ?)');
    foreach ([
        [1, 'Needle Admin', 'admin', ''],
        [2, 'Needle Teacher', 'teacher', 'montessori'],
        [3, 'Needle Colleague', 'teacher', 'montessori'],
        [4, 'Needle Student Manager', 'teacher', 'students'],
        [5, 'Needle Staff Self', 'non_teaching', 'staff'],
        [6, 'Needle Duties Only', 'non_teaching', 'tasks,transport'],
        [7, 'Needle Dual Teacher', 'teacher', 'montessori,staff'],
    ] as $row) $userInsert->execute([...$row, 1, 'NEVER_RETURN_PIN_HASH']);
    $studentInsert = $pdo->prepare('INSERT INTO students VALUES (?, ?, ?, ?, ?, ?)');
    $studentInsert->execute([10, 'Needle', 'Own', 'Nursery', 'ADM-OWN-10', 2]);
    $studentInsert->execute([11, 'Needle', 'Foreign', 'LKG', 'ADM-FOREIGN-11', 3]);
    $studentInsert->execute([12, 'Needle', 'Unassigned', 'LKG', 'ADM-NONE-12', null]);
    $studentInsert->execute([13, '100%', 'Literal', 'Nursery', 'ADM-PERCENT-13', 2]);
    $studentInsert->execute([14, 'A_B', 'Literal', 'Nursery', 'ADM-UNDER-14', 2]);
    $studentInsert->execute([15, 'AxxB', 'Other', 'Nursery', 'ADM-OTHER-15', 2]);
    $studentInsert->execute([16, 'नंदिनी', 'Unicode', 'Nursery', 'ADM-UNICODE-16', 2]);
    $studentInsert->execute([17, 'Needle', 'Dual', 'UKG', 'ADM-DUAL-17', 7]);
    $parentInsert = $pdo->prepare('INSERT INTO student_parents VALUES (?, ?, ?, ?, ?, ?)');
    $parentInsert->execute([20, 10, 'Needle Family', 'guardian', 'never-return-own@example.invalid', '111-secret']);
    $parentInsert->execute([21, 11, 'Needle Family', 'guardian', 'never-return-foreign@example.invalid', '222-secret']);
    $parentInsert->execute([22, 12, 'Needle Unassigned Family', 'mother', 'never-return-unassigned@example.invalid', '333-secret']);

    $admin = ['id' => 1, 'role' => 'admin', 'modules' => []];
    $teacher = ['id' => 2, 'role' => 'teacher', 'modules' => ['montessori']];
    $manager = ['id' => 4, 'role' => 'teacher', 'modules' => ['students']];
    $staff = ['id' => 5, 'role' => 'non_teaching', 'modules' => ['staff']];
    $restricted = ['id' => 6, 'role' => 'non_teaching', 'modules' => ['tasks', 'transport']];
    $dual = ['id' => 7, 'role' => 'teacher', 'modules' => ['montessori', 'staff']];
    $search = static fn(array $viewer, string $query): array => workspace_search_results($pdo, $viewer, $query);

    search_check(!workspace_search_can_access($restricted) && $search($restricted, 'Needle') === [],
        'tasks/transport module cannot discover children, parents or staff');
    $own = $search($teacher, 'Needle');
    search_check(search_urls($own, 'child') === ['/students/view.php?id=10'],
        'assessment-only teacher sees own child, not foreign or unassigned children');
    search_check(search_urls($own, 'family') === ['/students/view.php?id=10'],
        'same guardian name does not expose their other child outside the teacher class');
    search_check(search_urls($own, 'staff') === [], 'assessment module does not imply staff access');
    search_check($search($teacher, 'FOREIGN') === [], 'foreign child admission number cannot bypass scope');
    search_check(search_urls($search($teacher, 'ADM-OWN'), 'child') === ['/students/view.php?id=10'],
        'teacher can find own admission number');
    search_check(count(search_urls($search($manager, 'Needle'), 'child')) === 4,
        'students module preserves existing permission to view all children');
    search_check(count(search_urls($search($manager, 'Needle'), 'family')) === 3,
        'students module may find families on permitted student profiles');
    search_check(search_urls($search($manager, 'Needle'), 'staff') === [],
        'students module does not grant staff profiles');
    search_check(search_urls($search($staff, 'Needle'), 'staff') === ['/staff/view.php?id=5'],
        'staff-only user can find only own staff profile');
    search_check($search($staff, 'Colleague') === [], 'staff module cannot enumerate colleagues');
    search_check(count($search($staff, 'Needle')) === 1, 'staff module does not expose children or families');
    search_check(search_urls($search($dual, 'Needle'), 'staff') === ['/staff/view.php?id=7'],
        'teacher with staff module still cannot view other staff');
    search_check(search_urls($search($dual, 'Needle'), 'child') === ['/students/view.php?id=17'],
        'staff module does not broaden teacher child scope');
    search_check(count(search_urls($search($admin, 'Needle'), 'staff')) === 7,
        'admin without explicit modules may search staff roster');
    search_check(count(search_urls($search($admin, 'Needle'), 'child')) === 4,
        'admin may search all children');
    search_check($search($teacher, '') === [] && $search($teacher, ' N ') === [],
        'empty and single-character queries return no records');
    search_check(search_urls($search($teacher, '0%'), 'child') === ['/students/view.php?id=13'],
        'percent is matched literally rather than expanding the query');
    search_check(search_urls($search($teacher, 'A_'), 'child') === ['/students/view.php?id=14'],
        'underscore is matched literally rather than exposing extra records');
    search_check($search($admin, "' OR 1=1 --") === [], 'SQL input stays data');
    search_check(search_urls($search($teacher, 'नंदिनी'), 'child') === ['/students/view.php?id=16'],
        'Unicode child names are searchable');
    search_check(search_urls($search($teacher, 'Needle Own'), 'child') === ['/students/view.php?id=10'],
        'full child names are searchable');
    search_check($search($admin, 'never-return') === [], 'contacts and PIN hashes are not searchable');

    for ($id = 100; $id < 120; $id++) {
        $userInsert->execute([$id, 'Needle Extra ' . $id, 'teacher', '', 1, 'NEVER_RETURN_PIN_HASH']);
        $studentInsert->execute([$id, 'Needle Extra', (string)$id, 'Nursery', 'EXTRA-' . $id, 2]);
        $parentInsert->execute([$id, $id, 'Needle Extra Family ' . $id, 'guardian', 'never-return@example.invalid', '999-secret']);
    }
    $bounded = $search($admin, 'Needle');
    search_check(count($bounded) === 30 && count(search_urls($bounded, 'child')) === 10
        && count(search_urls($bounded, 'family')) === 10 && count(search_urls($bounded, 'staff')) === 10,
        'large matches are bounded to ten results per category');
    foreach ($bounded as $result) {
        search_check(array_keys($result) === ['type', 'label', 'detail', 'url']
            && preg_match('~^/(students|staff)/view\\.php\\?id=[1-9][0-9]*$~', $result['url']) === 1,
            'result contains only minimal labels and an existing local destination');
    }
    search_check(!str_contains(json_encode($bounded), 'secret') && !str_contains(json_encode($bounded), 'NEVER_RETURN'),
        'response excludes contact details and credential data');
    echo 'Search permission tests passed (' . ($local ? 'MariaDB native prepares' : 'SQLite') . ").\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . "\n");
    exit(1);
}
