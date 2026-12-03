<?php

namespace Tests\Support;

/** Owns only a directly spawned test child, without a Windows shell wrapper. */
final class ReadinessTestProcess
{
    private mixed $process;
    private string $errorLog;

    public function __construct(array $command, string $directory, array $environment)
    {
        $this->errorLog = tempnam(sys_get_temp_dir(), 'readiness-child-');
        $this->process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $this->errorLog, 'a'],
            2 => ['file', $this->errorLog, 'a']], $pipes, $directory, array_replace(getenv(), $environment),
            ['bypass_shell' => true]);
        if (!is_resource($this->process)) {
            throw new \RuntimeException('Cannot start isolated test child.');
        }
        fclose($pipes[0]);
    }

    public function isRunning(): bool
    {
        return is_resource($this->process) && proc_get_status($this->process)['running'];
    }

    public function getErrorOutput(): string
    {
        return (string) file_get_contents($this->errorLog);
    }

    public function stop(float $timeout = 0): void
    {
        if (!is_resource($this->process)) {
            return;
        }
        if ($this->isRunning()) {
            proc_terminate($this->process, 9);
        }
        $deadline = microtime(true) + 3;
        while ($this->isRunning() && microtime(true) < $deadline) {
            usleep(10000);
        }
        if ($this->isRunning()) {
            throw new \RuntimeException('Owned isolated test child did not stop.');
        }
        proc_close($this->process);
        $this->process = null;
    }
}
