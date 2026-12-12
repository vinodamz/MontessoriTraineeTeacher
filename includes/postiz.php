<?php
/**
 * includes/postiz.php — server-side client for the school's Postiz
 * (self-hosted social media scheduler) Public API.
 *
 * Staff never see Postiz itself: /postiz/index.php is a native MTT page
 * that lists the connected channels, uploads photos, schedules posts and
 * shows what's queued, all through this client. Postiz is only opened by
 * an admin to connect the social accounts (Facebook, Instagram, …).
 *
 * Settings (set on /admin.php → App settings):
 *   postiz_url      — base address, e.g. https://postiz-xyz.up.railway.app
 *   postiz_api_key  — Postiz → Settings → Public API key (kept server-side)
 *
 * API: {postiz_url}/api/public/v1, header "Authorization: <key>" (no Bearer).
 */
declare(strict_types=1);

require_once __DIR__ . '/functions.php';

function postiz_base_url(): string
{
    return rtrim(trim((string)app_setting('postiz_url', '')), '/');
}

function postiz_api_key(): string
{
    return trim((string)app_setting('postiz_api_key', ''));
}

function postiz_configured(): bool
{
    $u = postiz_base_url();
    return $u !== '' && preg_match('~^https://~i', $u) === 1 && postiz_api_key() !== '';
}

/**
 * One API call. $body: array → JSON; ['__multipart' => [...]] → multipart.
 * Returns decoded JSON (array). Throws RuntimeException with a short,
 * staff-readable message on any failure.
 */
function postiz_request(string $method, string $path, ?array $body = null, int $timeout = 30): array
{
    if (!postiz_configured()) throw new RuntimeException('Social media is not set up yet. Ask an admin to add the Postiz address and API key in App settings.');
    $url = postiz_base_url() . '/api/public/v1' . $path;
    // Tests swap the network for a stub: fn(method, url, body) => [status, rawBody].
    if (isset($GLOBALS['postiz_test_transport']) && is_callable($GLOBALS['postiz_test_transport'])) {
        [$code, $raw] = ($GLOBALS['postiz_test_transport'])($method, $url, $body);
        return postiz_decode((int)$code, (string)$raw);
    }
    $headers = ['Authorization: ' . postiz_api_key(), 'Accept: application/json'];
    $ch = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
    ];
    if ($body !== null) {
        if (isset($body['__multipart'])) {
            $opts[CURLOPT_POSTFIELDS] = $body['__multipart'];
        } else {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);
    $raw  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException('Could not reach Postiz (' . $err . ').');
    return postiz_decode($code, (string)$raw);
}

/** Turn a Postiz response into data or a staff-readable exception. */
function postiz_decode(int $code, string $raw): array
{
    $data = json_decode($raw, true);
    if ($code === 401 || $code === 403) throw new RuntimeException('Postiz rejected the API key. Ask an admin to check it in App settings.');
    if ($code === 429) throw new RuntimeException('Postiz is limiting requests right now. Try again in a few minutes.');
    if ($code < 200 || $code >= 300) {
        $m   = is_array($data) ? ($data['message'] ?? $data['error'] ?? '') : '';
        $msg = is_array($m) ? implode('; ', array_map(static fn($x) => is_scalar($x) ? (string)$x : '', $m)) : (is_scalar($m) ? (string)$m : '');
        throw new RuntimeException('Postiz error ' . $code . ($msg !== '' ? ': ' . mb_substr($msg, 0, 200) : '.'));
    }
    return is_array($data) ? $data : [];
}

/** Connected channels: [id, name, identifier, picture, disabled]. */
function postiz_integrations(): array
{
    $rows = postiz_request('GET', '/integrations');
    if (isset($rows['integrations']) && is_array($rows['integrations'])) $rows = $rows['integrations'];
    $out = [];
    foreach ($rows as $r) {
        if (!is_array($r) || empty($r['id'])) continue;
        $out[] = [
            'id'         => (string)$r['id'],
            'name'       => (string)($r['name'] ?? $r['profile'] ?? 'Channel'),
            'identifier' => (string)($r['identifier'] ?? $r['providerIdentifier'] ?? ''),
            'picture'    => (string)($r['picture'] ?? ''),
            'disabled'   => !empty($r['disabled']),
        ];
    }
    return $out;
}

/** Friendly platform label for a Postiz provider identifier. */
function postiz_platform_label(string $identifier): string
{
    $map = [
        'facebook' => 'Facebook', 'instagram' => 'Instagram', 'instagram-standalone' => 'Instagram',
        'linkedin' => 'LinkedIn', 'linkedin-page' => 'LinkedIn page', 'x' => 'X', 'youtube' => 'YouTube',
        'threads' => 'Threads', 'pinterest' => 'Pinterest', 'tiktok' => 'TikTok', 'gmb' => 'Google Business',
        'bluesky' => 'Bluesky', 'mastodon' => 'Mastodon', 'telegram' => 'Telegram',
    ];
    return $map[$identifier] ?? ucfirst(str_replace('-', ' ', $identifier));
}

/** Platform settings Postiz requires per post (the minimum for a normal feed post). */
function postiz_settings_for(string $identifier): array
{
    $s = ['__type' => $identifier];
    switch ($identifier) {
        case 'instagram':
        case 'instagram-standalone':
            $s['post_type'] = 'post';
            break;
        case 'x':
            $s['who_can_reply_post'] = 'everyone';
            break;
    }
    return $s;
}

/** Upload one photo; returns ['id' => …, 'path' => …]. */
function postiz_upload(string $tmpPath, string $filename, string $mime): array
{
    $file = new CURLFile($tmpPath, $mime, $filename);
    $res  = postiz_request('POST', '/upload', ['__multipart' => ['file' => $file]], 120);
    if (empty($res['id']) || empty($res['path'])) throw new RuntimeException('Postiz did not accept the photo.');
    return ['id' => (string)$res['id'], 'path' => (string)$res['path']];
}

/**
 * Create a post on several channels at once.
 * $channels: list of integrations (from postiz_integrations()).
 * $whenUtc: null = publish now, otherwise DateTimeImmutable in UTC.
 */
function postiz_create_post(string $content, array $channels, ?DateTimeImmutable $whenUtc, array $images = []): array
{
    $posts = [];
    foreach ($channels as $ch) {
        $posts[] = [
            'integration' => ['id' => $ch['id']],
            'value'       => [['content' => $content, 'image' => array_values($images)]],
            'settings'    => postiz_settings_for($ch['identifier']),
        ];
    }
    $date = ($whenUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.000\Z');
    return postiz_request('POST', '/posts', [
        'type'      => $whenUtc === null ? 'now' : 'schedule',
        'date'      => $date,
        'shortLink' => false,
        'tags'      => [],
        'posts'     => $posts,
    ]);
}

/** Posts between two UTC instants. Each: id, content, date, state, channel name/identifier/picture, group. */
function postiz_list_posts(DateTimeImmutable $fromUtc, DateTimeImmutable $toUtc): array
{
    $q = http_build_query([
        'startDate' => $fromUtc->format('Y-m-d\TH:i:s.000\Z'),
        'endDate'   => $toUtc->format('Y-m-d\TH:i:s.000\Z'),
    ]);
    $res  = postiz_request('GET', '/posts?' . $q);
    $rows = $res['posts'] ?? $res;
    $out  = [];
    foreach ((array)$rows as $p) {
        if (!is_array($p) || empty($p['id'])) continue;
        $integ = is_array($p['integration'] ?? null) ? $p['integration'] : [];
        $out[] = [
            'id'         => (string)$p['id'],
            'group'      => (string)($p['group'] ?? ''),
            'content'    => trim(strip_tags(str_replace(['<br>', '<br/>', '</p>'], "\n", (string)($p['content'] ?? '')))),
            'date'       => (string)($p['publishDate'] ?? $p['date'] ?? ''),
            'state'      => strtoupper((string)($p['state'] ?? $p['status'] ?? '')),
            'channel'    => (string)($integ['name'] ?? ''),
            'identifier' => (string)($integ['providerIdentifier'] ?? $integ['identifier'] ?? ''),
            'picture'    => (string)($integ['picture'] ?? ''),
            'error'      => (string)($p['error'] ?? ''),
        ];
    }
    usort($out, static fn($a, $b) => strcmp($b['date'], $a['date']));
    return $out;
}

function postiz_delete_post(string $id): void
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) throw new RuntimeException('Unknown post.');
    postiz_request('DELETE', '/posts/' . $id);
}
