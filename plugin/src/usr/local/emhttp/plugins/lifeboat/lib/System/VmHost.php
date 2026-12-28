<?php

declare(strict_types=1);

namespace Lifeboat\System;

interface VmHost
{
    /** @return list<string> names of defined virtual machines */
    public function defined(): array;

    /** Registers a virtual machine from a libvirt XML file. */
    public function define(string $xmlFile): void;
}
