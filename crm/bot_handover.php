<?php
/**
 * crm/bot_handover.php — AUTHENTICATED: the n8n bot hands a chat to a person.
 *
 * n8n calls this when the parent taps "Talk to a human", or when the AI agent
 * answers HANDOVER because it cannot answer confidently. MTT pauses the bot for
 * this parent, rings the bell for admins, and WhatsApps every number in
 * app_settings.bot_handover_alert_phones a link that opens the chat on
 * crm/bot_chats.php so staff can reply (sent through the n8n LG Staff Reply
 * webhook). n8n only has to send reply_text to the parent.
 *
 * Auth:  header  X-Lead-Secret: <app_settings.wacrm_sso_secret>
 * Body:  JSON { phone (required), name?, reason?, message? }
 * Reply: JSON { ok, lead_id, handover, already, link, alert_phones[], alert_text, alerts_sent, reply_text }
 *        handover=false + already=true → chat was already with staff; nothing sent, reply_text null.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/crm.php';

header('Content-Type: application/json');
// No session here, so set the school's timezone ourselves: db() copies it to
// MySQL, and NOW() must match the times staff pages show.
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

$phone   = trim((string) ($in['phone'] ?? ''));
$name    = trim((string) ($in['name'] ?? ''));
$reason  = trim((string) ($in['reason'] ?? '')) ?: 'The bot could not answer';
$message = trim((string) ($in['message'] ?? ''));

if (crm_phone_last10($phone) === '') {
    http_response_code(400);
    echo json_encode(['error' => 'phone required']);
    exit;
}

try {
    $pdo    = db();
    $leadId = crm_find_lead_by_phone($phone);
    if ($leadId === null) {
        $pdo->prepare("INSERT INTO inquiry_families
                (primary_name, primary_phone, status, priority, probability, source, last_inbound_at)
             VALUES (:n, :p, 'lead', 'normal', :prob, 'whatsapp_bot', NOW())")
            ->execute([':n' => mb_substr($name !== '' ? $name : $phone, 0, 160), ':p' => $phone,
                       ':prob' => crm_default_probability('lead')]);
        $leadId = (int) $pdo->lastInsertId();
        crm_audit_log('bot_lead_created', $leadId, ['intent' => 'handover']);
    }
    $h = crm_bot_handover($pdo, $leadId, $phone, $reason, $message);
    echo json_encode(['ok' => true, 'lead_id' => $leadId] + $h + [
        'reply_text' => $h['handover'] ? crm_bot_handover_reply() : null,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'handover_failed']);
}
