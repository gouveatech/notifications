<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Support;

/**
 * A child process started without a shell (proc_open with an argument list), its stdout and stderr written to files
 * so a chatty child can never block on a full pipe. With $pipeStdout the first lines can be read as they come.
 */
final class RunningProcess
{
    public int $port = 0;

    /** @var array<int, resource> */
    private array $pipes = [];

    /** @param resource $process */
    private function __construct(private $process, public readonly string $stdoutFile, public readonly string $stderrFile)
    {
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env added to the parent's environment
     */
    public static function start(array $command, string $logPrefix, array $env = [], bool $pipeStdout = false): self
    {
        $stdout = $logPrefix . '.out';
        $stderr = $logPrefix . '.err';
        $spec = [0 => ['pipe', 'r'], 1 => $pipeStdout ? ['pipe', 'w'] : ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']];
        $environment = array_merge(self::environment(), $env);
        $process = proc_open($command, $spec, $pipes, null, $environment, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start ' . basename($command[1] ?? $command[0]) . '.');
        }
        fclose($pipes[0]);
        $running = new self($process, $stdout, $stderr);
        unset($pipes[0]);
        $running->pipes = $pipes;

        return $running;
    }

    /** @return array<string, string> */
    private static function environment(): array
    {
        return getenv();
    }

    public function readLine(float $timeoutSeconds): ?string
    {
        $pipe = $this->pipes[1] ?? null;
        if ($pipe === null) {
            return null;
        }
        stream_set_timeout($pipe, (int) ceil($timeoutSeconds));
        $line = fgets($pipe);

        return $line === false ? null : rtrim($line, "\r\n");
    }

    public function isRunning(): bool
    {
        return proc_get_status($this->process)['running'];
    }

    public function pid(): int
    {
        return proc_get_status($this->process)['pid'];
    }

    /** Waits for the process to exit; returns its exit code, or null when it is still running at the deadline. */
    public function wait(float $timeoutSeconds): ?int
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                $this->close();

                return $status['exitcode'];
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        return null;
    }

    /** Kills the process abruptly (TerminateProcess on Windows, SIGKILL elsewhere): no shutdown code runs. */
    public function kill(): void
    {
        if ($this->isRunning()) {
            proc_terminate($this->process, 9);
        }
        $this->wait(10.0);
        $this->close();
    }

    public function stop(): void
    {
        $this->kill();
    }

    public function output(): string
    {
        return is_file($this->stdoutFile) ? (string) file_get_contents($this->stdoutFile) : '';
    }

    public function errors(): string
    {
        return is_file($this->stderrFile) ? (string) file_get_contents($this->stderrFile) : '';
    }

    /**
     * The worker's last JSON line.
     *
     * @return array<string, mixed>
     */
    public function report(): array
    {
        $lines = preg_split('/\R/', trim($this->output())) ?: [];
        $report = json_decode((string) end($lines), true);
        if (!is_array($report)) {
            throw new \RuntimeException("The worker did not report.\nstdout: " . $this->output() . "\nstderr: " . $this->errors());
        }
        $typed = [];
        foreach ($report as $key => $value) {
            $typed[(string) $key] = $value;
        }

        return $typed;
    }

    private function close(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->pipes = [];
    }
}
