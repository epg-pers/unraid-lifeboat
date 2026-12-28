<?php

declare(strict_types=1);

namespace Lifeboat\System;

final class ProcResult
{
    public function __construct(
        public readonly int $code,
        public readonly string $stdout,
        public readonly string $stderr,
    ) {
    }

    public function ok(): bool
    {
        return $this->code === 0;
    }

    /** The most useful single line to show a person when the command failed. */
    public function errorLine(): string
    {
        $text = trim($this->stderr) !== '' ? $this->stderr : $this->stdout;
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), static fn (string $l): bool => $l !== ''));
        return $lines === [] ? "exit code {$this->code}" : (string) end($lines);
    }
}
