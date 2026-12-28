<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Support;

use Lifeboat\System\ContainerHost;
use RuntimeException;

final class FakeContainers implements ContainerHost
{
    /** @var array<string,array{name:string,image:string,running:bool,mounts:list<array{source:string,destination:string}>,network:string,ip:string,localImage?:bool,imageSize?:int,spec?:array<string,mixed>}> */
    public array $list = [];
    /** @var array<string,string> image name => file holding its content; the images this server has */
    public array $images = [];
    /** Where loaded images are written. */
    public string $imageDir = '';
    /** @var list<string> */
    public array $calls = [];
    /** @var list<array{name:string,driver:string,subnet:string,gateway:string}> */
    public array $networks = [];
    public bool $failStart = false;
    public bool $failTag = false;
    public bool $failCreate = false;
    /** Simulates a Docker daemon that cannot be reached. */
    public bool $down = false;
    /** @var (callable(string):void)|null called when a container is stopped */
    public $onStop = null;

    /**
     * @param list<string> $sources
     */
    public function add(string $name, array $sources, bool $running = true): void
    {
        $mounts = [];
        foreach ($sources as $source) {
            $mounts[] = ['source' => $source, 'destination' => '/data'];
        }
        $this->list[$name] = ['name' => $name, 'image' => "example/$name:latest", 'running' => $running, 'mounts' => $mounts, 'network' => 'bridge', 'ip' => '',
            'localImage' => false, 'imageId' => "id-of-$name"];
    }

    public function containers(): array
    {
        if ($this->down) {
            throw new RuntimeException('Docker is not running');
        }
        return array_values($this->list);
    }

    public function stop(string $name, int $timeoutSeconds): void
    {
        $this->calls[] = "stop $name";
        $this->list[$name]['running'] = false;
        if ($this->onStop !== null) {
            ($this->onStop)($name);
        }
    }

    public function start(string $name): void
    {
        $this->calls[] = "start $name";
        if ($this->failStart) {
            throw new RuntimeException('simulated start failure');
        }
        $this->list[$name]['running'] = true;
    }

    public function recreate(string $name): void
    {
        $this->calls[] = "recreate $name";
        $this->add($name, [], false);
    }

    public function hasImage(string $image): bool
    {
        return isset($this->images[$image]);
    }

    public function saveImageCommand(string $image): array
    {
        $this->calls[] = "save image $image";
        return ['cat', '--', $this->images[$image] ?? '/nonexistent-image'];
    }

    public function tagImage(string $id, string $name): void
    {
        $this->calls[] = "tag $id as $name";
        if (!$this->failTag) {
            $this->images[$name] = $this->imageDir . '/loaded.tar';
        }
    }

    public function loadImageCommand(): array
    {
        $this->calls[] = 'load image';
        return ['tee', $this->imageDir . '/loaded.tar'];
    }

    public function create(string $name, array $spec): void
    {
        $this->calls[] = "create $name from {$spec['image']}";
        if ($this->failCreate || !$this->hasImage((string) $spec['image'])) {
            throw new RuntimeException("no such image: {$spec['image']}");
        }
        $this->add($name, [], false);
    }

    public function networks(): array
    {
        return $this->networks;
    }

    public function createNetwork(array $network): void
    {
        $this->calls[] = "network {$network['name']}";
        $this->networks[] = $network;
    }
}
