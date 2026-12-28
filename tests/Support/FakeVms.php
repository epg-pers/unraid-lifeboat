<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Support;

use Lifeboat\System\VmHost;

final class FakeVms implements VmHost
{
    /** @var list<string> */
    public array $names = [];

    public function defined(): array
    {
        return $this->names;
    }

    public function define(string $xmlFile): void
    {
        $this->names[] = basename($xmlFile, '.xml');
    }
}
