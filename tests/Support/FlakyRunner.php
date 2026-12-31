<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Support;

use Lifeboat\System\ProcResult;
use Lifeboat\System\Runner;

/**
 * Runs real commands, but can be told to fail any command containing a given argument.
 */
final class FlakyRunner implements Runner
{
    public ?string $failOn = null;
    /** @var (callable(list<string>):void)|null called before every command */
    public $onRun = null;

    public function __construct(private readonly Runner $inner)
    {
    }

    public function run(array $argv, array $env = [], ?string $stdin = null, ?callable $onLine = null, int $timeout = 0, ?string $cwd = null, ?callable $onChunk = null): ProcResult
    {
        if ($this->onRun !== null) {
            ($this->onRun)($argv);
        }
        if ($this->failOn !== null && in_array($this->failOn, $argv, true)) {
            return new ProcResult(1, '', 'simulated failure');
        }
        return $this->inner->run($argv, $env, $stdin, $onLine, $timeout, $cwd, $onChunk);
    }
}
