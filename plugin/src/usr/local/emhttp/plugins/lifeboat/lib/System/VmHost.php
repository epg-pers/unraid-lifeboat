<?php

declare(strict_types=1);

namespace Lifeboat\System;

interface VmHost
{
    /**
     * @return list<string> names of defined virtual machines
     * @throws \RuntimeException when the list cannot be read: an empty answer must mean "none"
     */
    public function defined(): array;

    /** Registers a virtual machine from a libvirt XML file. */
    public function define(string $xmlFile): void;

    /**
     * True while the machine is running or paused, which is when its disks are in use.
     *
     * @throws \RuntimeException when its state cannot be read
     */
    public function running(string $name): bool;

    /** The machine's saved definition, as libvirt XML. */
    public function xml(string $name): string;

    /** True when the machine starts with the array. */
    public function autostarts(string $name): bool;

    /**
     * The machine's hard disks. CD drives are left out.
     *
     * @return list<array{target:string,source:string,file:bool,format:string}> file is false for a passed-through physical disk
     */
    public function disks(string $name): array;

    /**
     * An image file followed by every image it depends on.
     *
     * @param string $format the image's format as the machine's definition states it; never guessed from the file
     * @return list<string>
     */
    public function chain(string $file, string $format): array;

    /** True when the guest agent answers, so filesystems can be paused for a clean snapshot. */
    public function agent(string $name): bool;

    /**
     * Redirects a running machine's writes to new overlay files, leaving its disk images unchanged.
     *
     * @param array<string,string> $overlays disk target => overlay file to create
     */
    public function snapshot(string $name, array $overlays, bool $quiesce): void;

    /** Merges a running machine's overlay back into the image below it and returns the machine to that image. */
    public function merge(string $name, string $target, string $into): void;

    /** Shuts the machine down, forcing it off if it has not stopped in time. */
    public function stop(string $name, int $timeoutSeconds): void;

    public function start(string $name): void;

    public function setAutostart(string $name, bool $on): void;
}
