<?php

declare(strict_types=1);

namespace Sussurrante\Whisper\Tests\Support;

/** A `php -S` child answering as `tests/Support/stub_server.php` says, on an ephemeral port. */
final class StubServer
{
    private mixed $process;

    public string $url;

    /** @param  array<string, string>  $env */
    public function __construct(array $env)
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $this->process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/stub_server.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env + ['HOME' => (string) getenv('HOME')],
        );
        for ($i = 0; $i < 100 && ! @fsockopen('127.0.0.1', $port); $i++) {
            usleep(50000);
        }
        $this->url = "http://127.0.0.1:$port";
    }

    public function __destruct()
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }
}
