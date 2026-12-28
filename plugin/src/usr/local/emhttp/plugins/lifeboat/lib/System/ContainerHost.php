<?php

declare(strict_types=1);

namespace Lifeboat\System;

interface ContainerHost
{
    /**
     * localImage is true when the image was built or loaded on this server and can be downloaded from nowhere.
     * spec holds what is needed to create the container again without an Unraid template.
     *
     * @return list<array{name:string,image:string,running:bool,mounts:list<array{source:string,destination:string}>,network:string,ip:string,localImage?:bool|null,imageId?:string,imageSize?:int,spec?:array<string,mixed>}>
     */
    public function containers(): array;

    public function hasImage(string $image): bool;

    /**
     * The command that writes an image to its output, for the backup to read.
     *
     * @return list<string>
     */
    public function saveImageCommand(string $image): array;

    /**
     * The command that reads a saved image from its input.
     *
     * @return list<string>
     */
    public function loadImageCommand(): array;

    /** Gives a loaded image its name back, when it does not have it. */
    public function tagImage(string $id, string $name): void;

    /**
     * Creates a container from the settings saved by containers(), for one that has no template.
     *
     * @param array<string,mixed> $spec
     */
    public function create(string $name, array $spec): void;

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
