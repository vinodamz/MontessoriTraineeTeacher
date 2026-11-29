<?php
/**
 * crm/bot_summary.php — AUTHENTICATED: the chat summary a staff member asked for.
 *
 * The handover alert is a WhatsApp template with a "Send summary" button. When
 * staff tap it, LGBot receives the button payload "sum:<parent last10>" and
 * calls this to get the text to send back: who, why, the running summary, the
 * last messages, a prefilled wa.me link to chat directly, and the MTT link.
 * Only numbers in app_settings.bot_handover_alert_phones may ask.
 *
 * Auth:  header  X-Lead-Secret: <app_settings.wacrm_sso_secret>
 * Body:  JSON { payload: "sum:<last10>", from: <staff wa_id> }
 * Reply: JSON { ok, text }  |  { ok: false, error }
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/crm.php';

header('Content-Type: application/json');
date_default_timezone_set(app_config()['app']['timezone'] ?? 'UTC');

$secret   = (string) app_setting('wacrm_sso_secret', '');
$provided = (string) ($_SERVER['HTTP_X_LEAD_SECRET'] ?? '');
if ($secret === '' || !hash_equals($secret, $provided)) {
    http_response_code(401);
    echo json_encode(['error' => 'unauthorized']);
    exit;
}

$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) $in = $_POST;
$payload = trim((string) ($in['payload'] ?? ''));
$from    = preg_replace('/\D/', '', (string) ($in['from'] ?? ''));

if (!preg_match('/^sum:(\d{10})$/', $payload, $m)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'bad payload']);
    exit;
}
// A parent who somehow sends this payload must not get another parent's chat.
$allowed = array_map(fn($p) => crm_phone_last10($p), crm_bot_alert_phones());
if (!in_array(crm_phone_last10($from), $allowed, true)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'not a staff alert number']);
    exit;
}

try {
    echo json_encode(['ok' => true, 'text' => crm_bot_summary_text(db(), $m[1])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'summary_failed']);
}
