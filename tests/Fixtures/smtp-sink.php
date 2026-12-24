<?php

declare(strict_types=1);

/**
 * A local SMTP test server (plain SMTP on 127.0.0.1, no TLS) that never relays anything: it stores each accepted
 * message as a file and answers by recipient local part: "perm-*" gets 550 at RCPT, "temp-*" gets 451 at RCPT,
 * "drop-*" has its message read and the connection closed without a reply (an uncertain outcome for the client).
 * Prints its port on the first line. Usage: php smtp-sink.php <message directory>. Synthetic test data only.
 */

$dir = $argv[1] ?? '';
if ($dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "usage: php smtp-sink.php <message directory>\n");
    exit(64);
}
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, "cannot listen: $error\n");
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
fwrite(STDOUT, substr($name, strrpos($name, ':') + 1) . "\n");
fflush(STDOUT);
$count = 0;

while (true) {
    $client = @stream_socket_accept($server, 120);
    if ($client === false) {
        exit(0);
    }
    stream_set_timeout($client, 30);
    $send = static function (string $line) use ($client): void {
        fwrite($client, $line . "\r\n");
    };
    $send('220 sink.example.test ESMTP test sink');
    $recipients = [];
    while (($line = fgets($client)) !== false) {
        $command = strtoupper(substr(rtrim($line, "\r\n"), 0, 4));
        if ($command === 'EHLO' || $command === 'HELO') {
            $send('250-sink.example.test');
            $send('250 8BITMIME');
        } elseif ($command === 'MAIL') {
            $recipients = [];
            $send('250 2.1.0 ok');
        } elseif ($command === 'RCPT') {
            preg_match('/<([^>]*)>/', $line, $match);
            $address = $match[1] ?? '';
            if (str_starts_with($address, 'perm-')) {
                $send('550 5.1.1 mailbox unavailable');
            } elseif (str_starts_with($address, 'temp-')) {
                $send('451 4.3.0 try again later');
            } else {
                $recipients[] = $address;
                $send('250 2.1.5 ok');
            }
        } elseif ($command === 'DATA') {
            $send('354 end with <CRLF>.<CRLF>');
            $data = '';
            while (($chunk = fgets($client)) !== false && $chunk !== ".\r\n") {
                $data .= $chunk;
            }
            if (str_starts_with($recipients[0] ?? '', 'drop-')) {
                file_put_contents($dir . '/dropped-' . bin2hex(random_bytes(4)) . '.eml', $data);
                break;
            }
            ++$count;
            $file = $dir . '/' . sprintf('%04d', $count) . '-' . bin2hex(random_bytes(4)) . '.eml';
            file_put_contents($file . '.tmp', 'X-Sink-Recipients: ' . implode(',', $recipients) . "\r\n" . $data);
            rename($file . '.tmp', $file);
            $send('250 2.0.0 queued as ' . $count);
        } elseif ($command === 'RSET' || $command === 'NOOP') {
            $send('250 2.0.0 ok');
        } elseif ($command === 'QUIT') {
            $send('221 2.0.0 bye');
            break;
        } else {
            $send('502 5.5.2 command not implemented');
        }
    }
    fclose($client);
}
