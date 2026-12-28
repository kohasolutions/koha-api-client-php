<?php

declare(strict_types=1);

namespace KohaSolutions\ApiClient\Tests;

/**
 * Runs tests/router.php on a real HTTP port.
 *
 * @phpstan-type Request array{method: string, target: string, token: bool, headers: array<string, string>, body: string}
 */
final class FakeKoha
{
    public readonly string $url;
    private readonly string $folder;
    /** @var resource */
    private $process;

    public function __construct()
    {
        $this->folder = sys_get_temp_dir() . '/fake-koha-' . bin2hex(random_bytes(6));
        mkdir($this->folder);
        $free = stream_socket_server('tcp://127.0.0.1:0') ?: throw new \RuntimeException('no free port');
        $address = (string) stream_socket_get_name($free, false);
        fclose($free);
        $null = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
        $process = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/router.php'], [1 => $null, 2 => $null], $pipes, null, ['FAKE_KOHA' => $this->folder] + getenv());
        $this->process = $process ?: throw new \RuntimeException('php -S does not start');
        $this->url = "http://$address";
        for ($try = 0; $try < 250 && !($up = @stream_socket_client("tcp://$address")); $try++) {
            usleep(20_000);
        }
        empty($up) ? throw new \RuntimeException('php -S does not answer') : fclose($up);
    }

    /** @param array<string, mixed> $case */
    public function play(array $case): void
    {
        file_put_contents("$this->folder/case.json", json_encode($case, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        file_put_contents("$this->folder/requests.jsonl", '');
    }

    /** @return list<Request> */
    public function requests(bool $token = false): array
    {
        $all = [];
        foreach (file("$this->folder/requests.jsonl") ?: [] as $line) {
            /** @var Request $request */
            $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if ($request['token'] === $token) {
                $all[] = $request;
            }
        }

        return $all;
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        array_map(unlink(...), glob("$this->folder/*") ?: []);
        rmdir($this->folder);
    }
}
