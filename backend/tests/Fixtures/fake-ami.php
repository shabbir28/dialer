<?php

declare(strict_types=1);

// A tiny Asterisk Manager stand-in for tests. Usage: php fake-ami.php <log file>. Prints its port, serves clients one after another.
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
echo parse_url(stream_socket_get_name($server, false), PHP_URL_PORT), "\n";
fflush(STDOUT);
$log = $argv[1];
while (($client = @stream_socket_accept($server, 2)) !== false) {
fwrite($client, "Asterisk Call Manager/9.0.0\r\n");
$block = [];
while (($line = fgets($client)) !== false) {
    $line = rtrim($line, "\r\n");
    if ($line !== '') {
        $block[] = $line;
        continue;
    }
    file_put_contents($log, implode('|', $block)."\n", FILE_APPEND);
    $action = $block[0] ?? '';
    $secretOk = ! str_contains(implode('|', $block), 'Secret: wrong');
    if ($action === 'Action: Login') {
        fwrite($client, $secretOk ? "Response: Success\r\nMessage: Authentication accepted\r\n\r\n" : "Response: Error\r\nMessage: Authentication failed\r\n\r\n");
    } elseif (in_array($action, ['Action: Originate', 'Action: Redirect', 'Action: Hangup', 'Action: Setvar', 'Action: QueuePenalty', 'Action: QueuePause'], true)) {
        fwrite($client, "Response: Success\r\nMessage: Originate successfully queued\r\n\r\n");
    } elseif ($action === 'Action: Logoff') {
        break;
    }
    $block = [];
}
fclose($client);
}
