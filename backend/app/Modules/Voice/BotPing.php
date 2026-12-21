<?php

declare(strict_types=1);

namespace App\Modules\Voice;

/**
 * Two pings of a bot's server, run together: an ICMP echo (is the machine reachable, and how fast) and a SIP ping.
 * The SIP ping is one OPTIONS request over UDP to the bot's SIP port, timed until any SIP answer comes back
 * (a bot's SIP server may stay silent to OPTIONS from an unknown port, so the ICMP echo tells that the machine is up).
 * Nothing but these probes is sent, no call is opened and the call server is not changed.
 */
final class BotPing
{
    /**
     * Starts one ICMP echo per address and returns the running processes; collect them with icmpResult().
     *
     * @param array<int|string, string> $targets key => IPv4 address
     * @return array<int|string, array{process: resource, pipe: resource}>
     */
    public static function icmpStart(array $targets): array
    {
        $windows = PHP_OS_FAMILY === 'Windows';
        $running = [];
        foreach ($targets as $key => $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                continue;
            }
            $command = $windows ? ['ping', '-n', '1', '-w', '2000', $ip] : ['ping', '-c', '1', '-W', '2', $ip];
            $process = @proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
            if (! is_resource($process)) {
                continue;
            }
            fclose($pipes[0]);
            fclose($pipes[2]);
            $running[$key] = ['process' => $process, 'pipe' => $pipes[1]];
        }

        return $running;
    }

    /**
     * @param array<int|string, array{process: resource, pipe: resource}> $running
     * @return array<int|string, float|null> key => echo time in milliseconds, or null when nothing came back
     */
    public static function icmpResult(array $running): array
    {
        $result = [];
        foreach ($running as $key => $one) {
            $output = (string) stream_get_contents($one['pipe']);
            fclose($one['pipe']);
            proc_close($one['process']);
            $result[$key] = preg_match('/time[=<]\s*([0-9]+(?:\.[0-9]+)?)\s*ms/i', $output, $m) === 1 ? round((float) $m[1], 1) : null;
        }

        return $result;
    }

    /**
     * @param array<int|string, string> $targets key => IPv4 address
     * @return array<int|string, float|null> key => round trip in milliseconds, or null when nothing answered in time
     */
    public static function run(array $targets, int $port = 5060, float $wait = 1.5, string $from = 'dialvora.invalid'): array
    {
        $sockets = [];
        $sent = [];
        $result = [];
        foreach ($targets as $key => $ip) {
            $result[$key] = null;
            $socket = @stream_socket_client('udp://'.$ip.':'.$port, $code, $message, 1);
            if ($socket === false) {
                continue;
            }
            stream_set_blocking($socket, false);
            $tag = bin2hex(random_bytes(6));
            $packet = "OPTIONS sip:{$ip}:{$port} SIP/2.0\r\nVia: SIP/2.0/UDP {$from}:5060;branch=z9hG4bK{$tag};rport\r\nMax-Forwards: 70\r\n"
                ."From: <sip:ping@{$from}>;tag={$tag}\r\nTo: <sip:{$ip}:{$port}>\r\nCall-ID: {$tag}@{$from}\r\nCSeq: 1 OPTIONS\r\nContact: <sip:ping@{$from}>\r\nContent-Length: 0\r\n\r\n";
            $sent[$key] = microtime(true);
            if (@fwrite($socket, $packet) === false) {
                fclose($socket);

                continue;
            }
            $sockets[$key] = $socket;
        }
        $deadline = microtime(true) + $wait;
        while ($sockets !== [] && ($left = $deadline - microtime(true)) > 0) {
            $read = array_values($sockets);
            $write = $except = null;
            if (@stream_select($read, $write, $except, 0, (int) min(200000, $left * 1000000)) === false) {
                break;
            }
            foreach ($sockets as $key => $socket) {
                if (! in_array($socket, $read, true)) {
                    continue;
                }
                $reply = (string) @fread($socket, 2048);
                if (str_starts_with($reply, 'SIP/2.0')) {
                    $result[$key] = round((microtime(true) - $sent[$key]) * 1000, 1);
                    fclose($socket);
                    unset($sockets[$key]);
                }
            }
        }
        foreach ($sockets as $socket) {
            fclose($socket);
        }

        return $result;
    }
}
