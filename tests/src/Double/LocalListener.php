<?php

declare(strict_types=1);

namespace WaffleTests\Commons\HttpClient\Double;

use RuntimeException;

/**
 * A one-shot HTTP listener on 127.0.0.1, in a child PHP process: it accepts one connection, records the
 * request head it receives and answers `200 ok`. Nothing outside the machine is contacted.
 */
final class LocalListener
{
    private const string SCRIPT = <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($server === false) {
            exit(1);
        }
        $name = (string) stream_socket_get_name($server, false);
        fwrite(STDOUT, substr($name, (int) strrpos($name, ':') + 1) . "\n");
        fflush(STDOUT);
        $connection = stream_socket_accept($server, 3);
        if ($connection === false) {
            exit(0);
        }
        $head = '';
        while (!str_contains($head, "\r\n\r\n") && !feof($connection)) {
            $head .= (string) fread($connection, 8192);
        }
        fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
        fclose($connection);
        fwrite(STDOUT, $head);
        PHP;

    public private(set) int $port;

    /** @var resource */
    private $process;

    /** @var resource */
    private $output;

    public function __construct()
    {
        $pipes = [];
        $process = proc_open([PHP_BINARY, '-n', '-r', self::SCRIPT], [1 => ['pipe', 'w']], $pipes, null, [
            'XDEBUG_MODE' => 'off',
        ]);
        $output = $pipes[1] ?? null;
        if (!is_resource($process) || !is_resource($output)) {
            throw new RuntimeException('The local listener did not start.');
        }

        $this->process = $process;
        $this->output = $output;
        $this->port = (int) fgets($this->output);
    }

    /** The request head the listener received ('' when nothing connected), once the child has exited. */
    public function received(): string
    {
        $head = (string) stream_get_contents($this->output);
        fclose($this->output);
        proc_close($this->process);

        return $head;
    }

    /** Stop the child without waiting for a connection. */
    public function stop(): void
    {
        proc_terminate($this->process);
        fclose($this->output);
        proc_close($this->process);
    }
}
