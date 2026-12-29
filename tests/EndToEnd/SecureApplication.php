<?php

declare(strict_types=1);

/*
 * An application that receives webhooks at an https:// address, with a certificate that it has signed itself. WebhookDeliveryTest starts it.
 *
 * It writes the type of each webhook to the file in RECEIVED, and answers one request at a time.
 */

use Stripe\Webhook;

require __DIR__.'/../../vendor/autoload.php';

$file = (string) getenv('RECEIVED');
file_put_contents("{$file}.cnf", "[req]\ndistinguished_name = name\n[name]\n");
$options = ['config' => "{$file}.cnf", 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
$key = openssl_pkey_new($options);
$certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'shop.localhost'], $key, $options), null, $key, 1, $options);
openssl_x509_export($certificate, $public);
openssl_pkey_export($key, $private, null, $options);
file_put_contents("{$file}.pem", $public.$private);

$listener = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create(['ssl' => ['local_cert' => "{$file}.pem"]]));
fwrite(STDOUT, 'Listening on http://'.stream_socket_get_name($listener, false)."\n");
while (true) {
    $connection = stream_socket_accept($listener, 60);
    if ($connection === false) {
        exit;
    }
    if (! stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        continue;
    }
    $headers = [];
    while (! in_array($line = fgets($connection), ["\r\n", false], true)) {
        [$name, $value] = explode(':', $line, 2) + ['', ''];
        $headers[strtolower($name)] = trim($value);
    }
    $body = (string) stream_get_contents($connection, (int) $headers['content-length']);
    $event = Webhook::constructEvent($body, $headers['stripe-signature'], 'whsec_test');
    file_put_contents($file, json_encode(['type' => $event->type, 'host' => $headers['host']])."\n", FILE_APPEND);
    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
    fclose($connection);
}
