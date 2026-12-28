<?php

declare(strict_types=1);

namespace Lifeboat\System;

interface ContainerHost
{
    /**
     * @return list<array{name:string,image:string,running:bool,mounts:list<array{source:string,destination:string}>,network:string,ip:string}>
     */
    public function containers(): array;

    public function stop(string $name, int $timeoutSeconds): void;

    public function start(string $name): void;

    /** Creates (or replaces) the container from its Unraid template. */
    public function recreate(string $name): void;

    /**
     * User-defined networks that Unraid does not create by itself.
     *
     * @return list<array{name:string,driver:string,subnet:string,gateway:string}>
     */
    public function networks(): array;

    /**
     * @param array{name:string,driver:string,subnet:string,gateway:string} $network
     */
    public function createNetwork(array $network): void;
}
