<?php

/**
 * The store's webhook address. Copied to the store's folder when the payment module is installed and removed with it
 * (an encapsulated plugin can't serve a file there itself); the copy in the plugin is the source.
 *
 * Zen Cart starts in its webhook mode (no visitor counting, no session for the caller), then the plugin's receiver
 * checks the signature and settles the order ({@see \Routable\ZenCart\Webhooks\WebhookReceiver}). POST only; the answer
 * is JSON and never cached. The plugin's classes are loaded by its observer, as every Zen Cart page loads them.
 */

declare(strict_types=1);

$loaderPrefix = 'webhook';
require 'includes/application_top.php';
$current_page_base = 'routable_webhook';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    http_response_code(405);
    header('Allow: POST');
    echo '{"code":"method_not_allowed"}';
} elseif (!class_exists(\Routable\ZenCart\Services::class)) {
    // The plugin is turned off: Routable tries again later.
    http_response_code(503);
    echo '{"code":"unavailable"}';
} else {
    $body = file_get_contents('php://input');
    $signature = $_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? '';
    [$status, $answer] = \Routable\ZenCart\Services::forStore()->receiver()->receive(false === $body ? '' : $body, is_string($signature) ? $signature : '');
    http_response_code($status);
    echo json_encode($answer);
}

require 'includes/application_bottom.php';
