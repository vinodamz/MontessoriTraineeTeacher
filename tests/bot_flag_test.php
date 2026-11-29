<?php
/**
 * crm_bot_flag(): which WhatsApp bot messages staff must check on
 * crm/bot_chats.php. Pure text rules, no database.
 *
 * Run: php tests/bot_flag_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/crm.php';

$cases = [
    // [text, should flag?]
    ['Sure! See you on Saturday at 11 AM. Your visit is confirmed 😊', true],
    ['Our team will call you tomorrow to fix a time.', true],
    ['We can offer a 10% discount on the admission fee for you.', true],
    ['Your seat is reserved for June.', true],
    ['Can I come Saturday 11am?', true],
    ['School fee: Rs 7,900 per month, paid quarterly. Montessori session 9:30 AM-12:30 PM; open till 6:00 PM with daycare.', false],
    ['Pick a slot here: https://mtt.thelittlegraduates.in/crm/book_visit.php or call +91 956244 0111.', false],
    ['We are in Kaloor, Kochi. Here is the map link.', false],
    ['Hi Asha! Thanks for reaching out to The Little Graduates.', false],
];

$failed = 0;
foreach ($cases as [$text, $want]) {
    $got = crm_bot_flag($text);
    $ok  = ($got !== null) === $want;
    echo ($ok ? 'ok   ' : 'FAIL ') . ($want ? 'flag ' : 'pass ') . mb_strimwidth($text, 0, 60, '…') . ($got ? "  [$got]" : '') . "\n";
    if (!$ok) $failed++;
}
echo $failed ? "\n$failed failed\n" : "\nall passed\n";
exit($failed ? 1 : 0);
