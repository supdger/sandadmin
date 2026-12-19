<?php

declare(strict_types=1);

$port = isset($argv[1]) ? (int) $argv[1] : 0;
if ($port < 1 || $port > 65535) {
    fwrite(STDERR, "port invalid\n");
    exit(1);
}
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $error);
if ($server === false) {
    fwrite(STDERR, 'listen failed: ' . $error . "\n");
    exit(1);
}
$clients = [];
for (;;) {
    $client = stream_socket_accept($server, -1);
    if (is_resource($client)) {
        stream_set_blocking($client, false);
        $clients[] = $client;
    }
}
