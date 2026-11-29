<?php
/**
 * crm/bot_message.php — AUTHENTICATED transcript feed from the n8n WhatsApp bot.
 *
 * LGBot posts every message of a parent conversation here: each inbound parent
 * message (direction "in") as soon as it arrives, and each reply the bot sends
 * (direction "out": AI answers, menus, stage messages, PDFs, fixed texts). Staff
 * read them on crm/bot_chats.php.
 *
 * Bot messages that sound like a promise (a day/time, "confirmed", a discount,
 * "our team will call") are flagged for review; so are parent messages that
 * suggest a day or time, because someone has to answer those.
 *
 * The reply tells n8n whether staff have paused the bot for this parent. When
 * `bot_paused` is true, n8n must not send any automatic reply.
 *
 * Auth:  header  X-Lead-Secret: <app_settings.wacrm_sso_secret>
 * Body:  JSON {
 *          phone      (required)  parent's WhatsApp number (wa_id)
 *          direction  (required)  in | out
 *          text       (required)  message text (for media, a caption or label)
 *          kind?                  text | interactive | menu | template | document | ai | stage | …
 *          node?                  n8n node that sent it (for "out")
 *          wa_message_id?         WhatsApp message id; repeats are ignored
 *          name?                  WhatsApp profile name
 *        }
 * Reply: JSON { ok, id, lead_id, flagged, flag_reason, bot_paused }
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

$phone     = trim((string) ($in['phone'] ?? ''));
$direction = strtolower(trim((string) ($in['direction'] ?? '')));
$text      = trim((string) ($in['text'] ?? ''));
$kind      = substr(preg_replace('/[^a-z_]/', '', strtolower((string) ($in['kind'] ?? 'text'))), 0, 30) ?: 'text';
$node      = mb_substr(trim((string) ($in['node'] ?? '')), 0, 80);
$waId      = mb_substr(trim((string) ($in['wa_message_id'] ?? '')), 0, 120);
$name      = mb_substr(trim((string) ($in['name'] ?? '')), 0, 160);
$last10    = crm_phone_last10($phone);

if ($last10 === '' || !in_array($direction, ['in', 'out'], true) || $text === '') {
    http_response_code(400);
    echo json_encode(['error' => 'phone, direction (in|out) and text required']);
    exit;
}

try {
    $pdo  = db();
    $lead = crm_bot_lead_for_phone($pdo, $last10);
    $leadId = $lead ? (int) $lead['id'] : null;
    $paused = $lead && $lead['bot_paused_at'] !== null;

    if ($direction === 'out') {
        $flag = crm_bot_flag($text);
    } else {
        // A parent naming a day or time needs a human answer, not the bot's.
        $f = crm_bot_flag($text);
        $flag = ($f !== null && str_contains($f, 'day or time')) ? 'parent suggests a day or time' : null;
    }

    $id = 0;
    try {
        $pdo->prepare("INSERT INTO crm_bot_messages
                (family_id, phone, phone_last10, contact_name, direction, kind, source_node, body, wa_message_id, flag_reason)
             VALUES (:f, :p, :l, :n, :d, :k, :node, :b, :w, :fl)")
            ->execute([
                ':f' => $leadId, ':p' => mb_substr($phone, 0, 20), ':l' => $last10,
                ':n' => $name !== '' ? $name : null, ':d' => $direction, ':k' => $kind,
                ':node' => $node !== '' ? $node : null, ':b' => mb_substr($text, 0, 8000),
                ':w' => $waId !== '' ? $waId : null, ':fl' => $flag,
            ]);
        $id = (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        // Duplicate wa_message_id (WhatsApp retried the webhook) — already stored.
        if ($e->getCode() !== '23000') throw $e;
    }

    echo json_encode([
        'ok'          => true,
        'id'          => $id,
        'lead_id'     => $leadId,
        'flagged'     => $flag !== null,
        'flag_reason' => $flag,
        'bot_paused'  => $paused,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'message_failed']);
}
