<?php

declare(strict_types=1);

/**
 * Router for `php -S 127.0.0.1:<port>`: a local webhook receiver that verifies the GouveaTech webhook signature
 * and records every request (one JSON line per request, under a lock) in GTN_RECEIVER_DIR/requests.log.
 * Paths: /ok answers 200, /bad answers 400, /flaky answers 503 to the first request of each event id and 200 to
 * the next ones. Synthetic test data only; nothing leaves the machine.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use GouveaTech\Webhook\Event;
use GouveaTech\Webhook\Signature\Signer;

$dir = (string) getenv('GTN_RECEIVER_DIR');
$secret = (string) getenv('GTN_RECEIVER_SECRET');
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = (string) parse_url(is_string($uri) ? $uri : '/', PHP_URL_PATH);
$body = (string) file_get_contents('php://input');
$header = static function (string $name): string {
    $value = $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? '';

    return is_string($value) ? $value : '';
};
$id = $header('X-GT-Webhook-Id');
$verified = false;
try {
    $event = new Event($id, $header('X-GT-Webhook-Type'), (int) $header('X-GT-Webhook-Timestamp'), $body, 'application/json');
    $verified = (new Signer($secret))->verify($event, $header('X-GT-Webhook-Signature'));
} catch (\Throwable) {
    $verified = false;
}

$log = $dir . '/requests.log';
$handle = fopen($log, 'c+');
if ($handle === false) {
    http_response_code(500);
    exit;
}
flock($handle, LOCK_EX);
$previous = 0;
foreach (explode("\n", (string) stream_get_contents($handle)) as $line) {
    $entry = json_decode($line, true);
    if (is_array($entry) && ($entry['id'] ?? null) === $id) {
        ++$previous;
    }
}
$status = match ($path) {
    '/ok' => 200,
    '/bad' => 400,
    '/flaky' => $previous === 0 ? 503 : 200,
    default => 404,
};
if (!$verified) {
    $status = 401;
}
fseek($handle, 0, SEEK_END);
fwrite($handle, json_encode(['path' => $path, 'id' => $id, 'verified' => $verified, 'status' => $status, 'body' => json_decode($body, true)]) . "\n");
fflush($handle);
flock($handle, LOCK_UN);
fclose($handle);

http_response_code($status);
header('Content-Type: text/plain');
echo $status === 200 ? 'ok' : 'no';
