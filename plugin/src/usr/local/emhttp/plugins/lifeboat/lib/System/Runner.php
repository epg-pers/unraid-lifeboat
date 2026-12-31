<?php

declare(strict_types=1);

namespace Lifeboat\System;

interface Runner
{
    /**
     * Runs a command without a shell.
     *
     * @param list<string>                 $argv
     * @param array<string,string>         $env    added to the current environment
     * @param callable(string):void|null   $onLine called for each line of standard output
     * @param int                          $timeout seconds before the command is stopped; 0 means no limit
     * @param string|null                  $cwd     folder to run in, when it matters
     * @param callable(string):void|null   $onChunk given standard output exactly as it arrives, for output that is not text
     */
    public function run(array $argv, array $env = [], ?string $stdin = null, ?callable $onLine = null, int $timeout = 0, ?string $cwd = null, ?callable $onChunk = null): ProcResult;
}
