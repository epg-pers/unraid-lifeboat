<?php

declare(strict_types=1);

namespace Lifeboat\System;

use RuntimeException;

final class LibvirtHost implements VmHost
{
    public function __construct(private readonly Runner $runner)
    {
    }

    public function defined(): array
    {
        $result = $this->runner->run(['virsh', 'list', '--all', '--name']);
        if (!$result->ok()) {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode("\n", $result->stdout))));
    }

    public function define(string $xmlFile): void
    {
        $result = $this->runner->run(['virsh', 'define', $xmlFile]);
        if (!$result->ok()) {
            throw new RuntimeException('Could not register the virtual machine: ' . $result->errorLine());
        }
    }
}
