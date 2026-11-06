<?php

/*
 * A one-purpose HTTPS server for CurlTransportTest, started by TlsTestServer
 * as its own PHP process on 127.0.0.1 and an ephemeral port. Usage:
 *
 *     php tls-server.php <directory>
 *
 * It serves <directory>/cert.pem and key.pem, answers every request as
 * <directory>/script.json says, appends every request it reads to
 * <directory>/requests.jsonl and prints the port it listens on as its first
 * line. A connection that closes before sending a request (a certificate
 * check that went no further than the handshake) is not recorded. It exits
 * when no connection arrives for 30 seconds.
 *
 * script.json: {"mode": "answer" | "hang" | "close", "status": int,
 * "headers": [string], "body": string, "bodyBytes": int, "later": string}.
 * With "later" set, the first connection gets cert.pem and every later one
 * <directory>/later-cert.pem and later-key.pem. "answer" sends the
 * status, the headers and the body (bodyBytes bytes of "x" when set, with a
 * matching Content-Length); "hang" reads the request and answers nothing for
 * ten seconds; "close" reads the request and closes without answering.
 */

declare(strict_types=1);

$directory = $argv[1] ?? '';
if ($directory === '' || !is_dir($directory)) {
    fwrite(STDERR, "usage: tls-server.php <directory>\n");
    exit(2);
}

$scriptJson = file_get_contents($directory . '/script.json');
$script = is_string($scriptJson) ? json_decode($scriptJson, true) : null;
if (!is_array($script)) {
    fwrite(STDERR, "script.json is not a JSON object\n");
    exit(2);
}

// TCP, with TLS started on each accepted connection, so the certificate can
// be chosen per connection.
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
if ($server === false) {
    fwrite(STDERR, 'cannot listen: ' . $errstr . "\n");
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
fwrite(STDOUT, substr($name, (int) strrpos($name, ':') + 1) . "\n");
fflush(STDOUT);

set_error_handler(static fn (): bool => true);

$accepted = 0;
while (true) {
    $connection = stream_socket_accept($server, 30);
    if ($connection === false) {
        exit(0);
    }
    $prefix = ++$accepted > 1 && isset($script['later']) ? 'later-' : '';
    stream_context_set_option($connection, 'ssl', 'local_cert', $directory . '/' . $prefix . 'cert.pem');
    stream_context_set_option($connection, 'ssl', 'local_pk', $directory . '/' . $prefix . 'key.pem');
    stream_set_timeout($connection, 10);
    if (stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        // A refused handshake is not a reason to stop.
        fclose($connection);
        continue;
    }

    $head = '';
    while (!str_contains($head, "\r\n\r\n")) {
        $chunk = fread($connection, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $head .= $chunk;
    }
    if (!str_contains($head, "\r\n\r\n")) {
        fclose($connection);
        continue;
    }
    [$headers, $body] = explode("\r\n\r\n", $head, 2);
    $length = preg_match('/^content-length:\s*(\d+)\s*$/mi', $headers, $m) === 1 ? (int) $m[1] : 0;
    while (strlen($body) < $length) {
        $chunk = fread($connection, $length - strlen($body));
        if ($chunk === false || $chunk === '') {
            break;
        }
        $body .= $chunk;
    }
    file_put_contents(
        $directory . '/requests.jsonl',
        json_encode(['head' => $headers, 'body' => $body], JSON_THROW_ON_ERROR) . "\n",
        FILE_APPEND | LOCK_EX
    );

    $mode = $script['mode'] ?? 'answer';
    if ($mode === 'hang') {
        sleep(10);
        fclose($connection);
        continue;
    }
    if ($mode === 'close') {
        fclose($connection);
        continue;
    }

    $status = (int) ($script['status'] ?? 200);
    $extra = is_array($script['headers'] ?? null) ? $script['headers'] : [];
    $bytes = isset($script['bodyBytes']) ? (int) $script['bodyBytes'] : null;
    $answer = $bytes === null ? (string) ($script['body'] ?? '') : '';
    $size = $bytes ?? strlen($answer);
    $out = 'HTTP/1.1 ' . $status . " Test\r\nContent-Type: text/xml\r\nContent-Length: " . $size . "\r\nConnection: close\r\n";
    foreach ($extra as $line) {
        $out .= $line . "\r\n";
    }
    fwrite($connection, $out . "\r\n" . $answer);
    if ($bytes !== null) {
        $block = str_repeat('x', 65536);
        for ($sent = 0; $sent < $bytes;) {
            $piece = min(65536, $bytes - $sent);
            $written = fwrite($connection, $piece === 65536 ? $block : substr($block, 0, $piece));
            if ($written === false || $written === 0) {
                break;
            }
            $sent += $written;
        }
    }
    fclose($connection);
}
