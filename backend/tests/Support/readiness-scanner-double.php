<?php

// Isolated TLS protocol double, NOT a malware engine or real scanner verification.
[$script, $certificate, $key, $port, $ready] = $argv;
$server = stream_socket_server('tls://127.0.0.1:'.(int) $port, $number, $message,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(['ssl' => ['local_cert' => $certificate, 'local_pk' => $key]]));
if (!$server) {
    exit(2);
}
file_put_contents($ready, 'READY');
$read = static function ($socket, int $length): string {
    $bytes = '';
    while (strlen($bytes) < $length) {
        $chunk = fread($socket, $length - strlen($bytes));
        if ($chunk === false || $chunk === '') {
            throw new RuntimeException('Incomplete synthetic scan stream.');
        }
        $bytes .= $chunk;
    }
    return $bytes;
};
while (true) {
    $socket = @stream_socket_accept($server, 1);
    if (!$socket) {
        continue;
    }
    stream_set_timeout($socket, 5);
    try {
        $command = stream_get_line($socket, 64, "\0");
        if ($command === 'zPING') {
            fwrite($socket, "PONG\0");
        } elseif ($command === 'zVERSION') {
            fwrite($socket, 'ClamAV 1.4.3/1/'.gmdate('D M j H:i:s Y')."\0");
        } elseif ($command === 'zINSTREAM') {
            $bytes = '';
            while (($size = unpack('Nsize', $read($socket, 4))['size']) !== 0) {
                if ($size > 2097152 || strlen($bytes) + $size > 2097152) {
                    throw new RuntimeException('Synthetic stream limit.');
                }
                $bytes .= $read($socket, $size);
            }
            fwrite($socket, str_contains($bytes, 'SYNTHETIC-INFECTED') ? "stream: Synthetic.Test FOUND\0" : "stream: OK\0");
        }
    } catch (Throwable) {
        // Invalid synthetic requests receive no clean verdict.
    } finally {
        fclose($socket);
    }
}
