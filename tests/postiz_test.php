<?php
/**
 * tests/postiz_test.php — Postiz API client (includes/postiz.php) against a
 * stubbed transport: config gating, channel parsing, post payload shape,
 * photo upload, post listing and error messages. Needs the dev database
 * (app_settings), like the other DB-backed tests.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/postiz.php';

function check(bool $ok, string $msg): void { if (!$ok) { fwrite(STDERR, "FAIL: $msg\n"); exit(1); } }

$set = db()->prepare("INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
$old = [app_setting('postiz_url', ''), app_setting('postiz_api_key', '')];
try {
    $set->execute(['postiz_url', '']); $set->execute(['postiz_api_key', '']); app_setting_clear_cache();
    check(!postiz_configured(), 'unconfigured should be off');
    $set->execute(['postiz_url', 'http://insecure.example']); $set->execute(['postiz_api_key', 'k']); app_setting_clear_cache();
    check(!postiz_configured(), 'http URL must not be accepted (key would travel in clear)');
    $set->execute(['postiz_url', 'https://pz.example/']); $set->execute(['postiz_api_key', 'secret-key']); app_setting_clear_cache();
    check(postiz_configured(), 'https + key should be configured');

    $calls = [];
    $GLOBALS['postiz_test_transport'] = function (string $m, string $url, ?array $body) use (&$calls) {
        $calls[] = [$m, $url, $body];
        if ($m === 'GET' && str_ends_with($url, '/integrations')) {
            return [200, json_encode([
                ['id' => 'fb1', 'name' => 'Little Graduates', 'identifier' => 'facebook', 'picture' => 'https://x/p.png', 'disabled' => false],
                ['id' => 'ig1', 'name' => 'littlegraduates', 'identifier' => 'instagram', 'picture' => '', 'disabled' => false],
                ['id' => 'old', 'name' => 'Old page', 'identifier' => 'linkedin', 'disabled' => true],
            ])];
        }
        if ($m === 'POST' && str_ends_with($url, '/upload')) return [201, json_encode(['id' => 'm1', 'path' => 'https://pz.example/uploads/a.jpg'])];
        if ($m === 'POST' && str_ends_with($url, '/posts')) return [201, json_encode([['postId' => 'p1', 'integration' => 'fb1']])];
        if ($m === 'GET' && str_contains($url, '/posts?')) {
            return [200, json_encode(['posts' => [
                ['id' => 'p1', 'content' => '<p>Sports day!</p>', 'publishDate' => '2026-12-20T04:30:00.000Z', 'state' => 'QUEUE', 'integration' => ['name' => 'Little Graduates', 'providerIdentifier' => 'facebook']],
            ]])];
        }
        if ($m === 'DELETE') return [200, '{}'];
        return [500, '{"message":"unexpected"}'];
    };

    $ch = postiz_integrations();
    check(count($ch) === 3 && $ch[0]['identifier'] === 'facebook' && $ch[2]['disabled'], 'integrations parsed');
    check($calls[0][1] === 'https://pz.example/api/public/v1/integrations', 'base URL trims slash and adds /api/public/v1');

    $img = postiz_upload(__FILE__, 'a.jpg', 'image/jpeg');
    check($img === ['id' => 'm1', 'path' => 'https://pz.example/uploads/a.jpg'], 'upload result');
    check(isset($calls[1][2]['__multipart']['file']) && $calls[1][2]['__multipart']['file'] instanceof CURLFile, 'upload is multipart');

    $when = new DateTimeImmutable('2026-12-20 10:00', new DateTimeZone('Asia/Kolkata'));
    postiz_create_post('Sports day!', [$ch[0], $ch[1]], $when->setTimezone(new DateTimeZone('UTC')), [$img]);
    $body = end($calls)[2];
    check($body['type'] === 'schedule' && $body['date'] === '2026-12-20T04:30:00.000Z', 'schedule time converted to UTC');
    check(count($body['posts']) === 2 && $body['posts'][0]['integration']['id'] === 'fb1', 'one entry per channel');
    check($body['posts'][0]['settings'] === ['__type' => 'facebook'], 'facebook settings');
    check($body['posts'][1]['settings'] === ['__type' => 'instagram', 'post_type' => 'post'], 'instagram needs post_type');
    check($body['posts'][1]['value'][0]['image'] === [$img] && $body['posts'][1]['value'][0]['content'] === 'Sports day!', 'content + image');

    postiz_create_post('Now', [$ch[0]], null);
    check(end($calls)[2]['type'] === 'now', 'post now');

    $posts = postiz_list_posts(new DateTimeImmutable('2026-12-01', new DateTimeZone('UTC')), new DateTimeImmutable('2026-12-31', new DateTimeZone('UTC')));
    check(count($posts) === 1 && $posts[0]['content'] === 'Sports day!' && $posts[0]['identifier'] === 'facebook', 'posts parsed, HTML stripped');

    postiz_delete_post('p1');
    check(end($calls)[0] === 'DELETE' && str_ends_with(end($calls)[1], '/posts/p1'), 'delete path');
    $threw = false; try { postiz_delete_post('../x'); } catch (RuntimeException $e) { $threw = true; }
    check($threw, 'delete rejects odd ids');

    $GLOBALS['postiz_test_transport'] = fn() => [401, '{"message":"Unauthorized"}'];
    $msg = ''; try { postiz_integrations(); } catch (RuntimeException $e) { $msg = $e->getMessage(); }
    check(str_contains($msg, 'API key'), 'bad key gives a readable message');
    $GLOBALS['postiz_test_transport'] = fn() => [400, '{"message":["date must be in the future"]}'];
    $msg = ''; try { postiz_integrations(); } catch (RuntimeException $e) { $msg = $e->getMessage(); }
    check(str_contains($msg, 'date must be in the future'), 'validation messages passed through');

    // One-click setup: register, read session from header or cookie, fetch key.
    $set->execute(['postiz_api_key', '']); app_setting_clear_cache();
    $seen = [];
    $GLOBALS['postiz_test_transport'] = function (string $m, string $url, ?array $body, array $hdr = []) use (&$seen) {
        $seen[] = [$m, $url, $body, $hdr];
        if (str_ends_with($url, '/api/auth/register')) return [200, '{"register":true}', ['set-cookie' => ['auth=jwt123; Path=/; HttpOnly', 'showorg=org9; Path=/']]];
        if (str_ends_with($url, '/api/user/self')) return [200, json_encode(['publicApi' => ($hdr['auth'] ?? '') === 'jwt123' && ($hdr['showorg'] ?? '') === 'org9' ? 'NEWKEY' : ''])];
        if (str_ends_with($url, '/integrations/connect')) return [200, json_encode(['url' => 'https://pz.example/integrations/connect/tok'])];
        return [500, '{}'];
    };
    postiz_auto_setup('Little Graduates');
    check(app_setting('postiz_api_key') === 'NEWKEY', 'setup saved the API key');
    check($seen[0][2]['provider'] === 'LOCAL' && str_starts_with($seen[0][2]['email'], 'social-mtt@') && strlen($seen[0][2]['password']) === 32, 'setup registers a generated owner');
    check(app_setting('postiz_owner_password') === $seen[0][2]['password'], 'owner login kept for emergencies');
    check(postiz_connect_link('facebook', 'https://mtt.example/postiz/index.php?connected=1') === 'https://pz.example/integrations/connect/tok', 'connect link');
    check(end($seen)[2] === ['integration' => 'facebook', 'redirectUrl' => 'https://mtt.example/postiz/index.php?connected=1'], 'connect payload');
    $threw = false; try { postiz_connect_link('myspace', 'https://x'); } catch (RuntimeException $e) { $threw = true; }
    check($threw, 'unknown network refused');

    $set->execute(['postiz_api_key', '']); app_setting_clear_cache();
    $GLOBALS['postiz_test_transport'] = fn() => [403, '{"message":"Registration is disabled"}', []];
    $msg = ''; try { postiz_auto_setup('LG'); } catch (RuntimeException $e) { $msg = $e->getMessage(); }
    check(str_contains($msg, 'already has an owner'), 'closed sign-up explained');
} finally {
    $set->execute(['postiz_owner_email', '']); $set->execute(['postiz_owner_password', '']);
    unset($GLOBALS['postiz_test_transport']);
    $set->execute(['postiz_url', (string)$old[0]]); $set->execute(['postiz_api_key', (string)$old[1]]);
}
echo "PASS: postiz client config, channels, payloads, upload, listing, errors\n";
