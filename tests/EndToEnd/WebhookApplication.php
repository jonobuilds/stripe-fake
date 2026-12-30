<?php

declare(strict_types=1);

/*
 * An application that receives webhooks, for PHP's built-in web server. WebhookDeliveryTest starts it.
 *
 * It answers one request at a time. For each webhook it writes a line to the file in RECEIVED, after it has asked Stripe for the object.
 */

use Stripe\Webhook;

require __DIR__.'/../../vendor/autoload.php';

$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = (string) getenv('RECEIVED');
if ($path === '/health') {
    exit('ok');
}
if ($path === '/slow') {
    sleep(1);
}
if ($path === '/moved') {
    header('Location: /webhooks', true, 302);
    exit;
}
if ($path === '/broken-once' && ! is_file("{$file}.broken")) {
    touch("{$file}.broken");
    http_response_code(500);
    exit;
}

$body = (string) file_get_contents('php://input');
$event = json_decode($body, true);
$secret = is_file("{$file}.secret") ? (string) file_get_contents("{$file}.secret") : 'whsec_test';
Webhook::constructEvent($body, (string) $_SERVER['HTTP_STRIPE_SIGNATURE'], $secret);

$found = null;
if (isset($event['data']['object']['id']) && $event['type'] === 'customer.created') {
    $found = json_decode((string) file_get_contents(getenv('STRIPE')."/v1/customers/{$event['data']['object']['id']}", context: stream_context_create([
        'http' => ['header' => 'Authorization: Bearer '.($_GET['key'] ?? 'sk_test_one')],
    ])), true)['email'];
}
file_put_contents($file, json_encode(['path' => $path, 'type' => $event['type'], 'found' => $found])."\n", FILE_APPEND);
if ($event['type'] === 'issuing_authorization.request') {
    if ($path === '/late') {
        sleep(3);
    }
    header('Stripe-Version: 2025-03-31.basil');
    exit(json_encode(['approved' => $event['data']['object']['pending_request']['amount'] < 5000, 'metadata' => ['by' => 'us']]));
}
echo 'ok';
