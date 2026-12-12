<?php
/**
 * postiz/index.php — landing page for Postiz (school social media scheduler).
 *
 * Embeds the URL stored in app_settings.postiz_url. Access gated by the
 * `postiz` module — admin assigns it on /admin.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$user = require_module('postiz');

// School-app pages never embed a foreign frame or mint SSO on a GET.
if (!empty($_SESSION['_app_workspace'])) {
    $appKey = 'postiz';
    require __DIR__ . '/../app/external_view.php';
    exit;
}
$appKey = 'postiz';
require __DIR__ . '/../includes/external_app_view.php';
