<?php

declare(strict_types=1);

namespace Lifeboat\System;

use RuntimeException;

/**
 * Talks to Docker through its command line, and to Unraid's own script for
 * rebuilding a container from its template.
 */
final class DockerHost implements ContainerHost
{
    // A hung Docker daemon must not hold the job lock for ever.
    private const QUICK = 60;
    private const SLOW = 300;
    /** Recreating a container may pull its image. */
    private const PULL = 3600;

    public function __construct(
        private readonly Runner $runner,
        private readonly string $rebuildScript = '/usr/local/emhttp/plugins/dynamix.docker.manager/scripts/rebuild_container',
    ) {
    }

    public function containers(): array
    {
        $names = $this->runner->run(['docker', 'ps', '-a', '--format', '{{.Names}}'], [], null, null, self::QUICK);
        if (!$names->ok()) {
            throw new RuntimeException('Docker is not running: ' . $names->errorLine());
        }
        $list = array_values(array_filter(array_map('trim', explode("\n", $names->stdout))));
        if ($list === []) {
            return [];
        }
        $inspect = $this->runner->run(array_merge(['docker', 'inspect'], $list), [], null, null, self::QUICK);
        if (!$inspect->ok()) {
            throw new RuntimeException('Docker could not describe its containers: ' . $inspect->errorLine());
        }
        $containers = (array) json_decode($inspect->stdout, true);
        $images = $this->images(array_values(array_unique(array_filter(array_map(static fn ($c): string => (string) ($c['Image'] ?? ''), $containers)))));
        $out = [];
        foreach ($containers as $c) {
            $image = $images[(string) ($c['Image'] ?? '')] ?? null;
            $mounts = [];
            foreach ((array) ($c['Mounts'] ?? []) as $m) {
                if (($m['Type'] ?? '') === 'bind') {
                    $mounts[] = ['source' => (string) $m['Source'], 'destination' => (string) $m['Destination']];
                }
            }
            $network = (string) ($c['HostConfig']['NetworkMode'] ?? '');
            $ip = '';
            foreach ((array) ($c['NetworkSettings']['Networks'] ?? []) as $net) {
                // A stopped container has no live address, only the fixed one it was given.
                $ip = (string) (($net['IPAddress'] ?? '') ?: ($net['IPAMConfig']['IPv4Address'] ?? ''));
                break;
            }
            $out[] = [
                'name' => ltrim((string) $c['Name'], '/'),
                'image' => (string) ($c['Config']['Image'] ?? ''),
                'running' => !empty($c['State']['Running']),
                'mounts' => $mounts,
                'network' => $network,
                'ip' => $ip,
                // An image with no registry digest was never pulled or pushed: it exists only here.
                'localImage' => $image !== null && (array) ($image['RepoDigests'] ?? []) === [],
                'imageSize' => (int) ($image['Size'] ?? 0),
                'spec' => self::spec($c, $image ?? [], $ip),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    public function stop(string $name, int $timeoutSeconds): void
    {
        $this->must($this->runner->run(['docker', 'stop', '-t', (string) $timeoutSeconds, $name], [], null, null, $timeoutSeconds + self::QUICK), "stop $name");
    }

    public function start(string $name): void
    {
        $this->must($this->runner->run(['docker', 'start', $name], [], null, null, self::SLOW), "start $name");
    }

    public function recreate(string $name): void
    {
        $result = $this->runner->run(['php', $this->rebuildScript, $name], [], null, null, self::PULL);
        $exists = $this->runner->run(['docker', 'inspect', '--format', '{{.Name}}', $name], [], null, null, self::QUICK);
        if (!$exists->ok()) {
            throw new RuntimeException("Could not create $name from its template: " . $result->errorLine());
        }
    }

    public function hasImage(string $image): bool
    {
        return $image !== '' && $this->runner->run(['docker', 'image', 'inspect', '--format', '{{.Id}}', '--', $image], [], null, null, self::QUICK)->ok();
    }

    public function saveImageCommand(string $image): array
    {
        return ['docker', 'save', '--', $image];
    }

    public function loadImageCommand(): array
    {
        return ['docker', 'load', '--quiet'];
    }

    public function create(string $name, array $spec): void
    {
        $this->must($this->runner->run(self::createCommand($name, $spec), [], null, null, self::SLOW), "create $name");
    }

    /**
     * @param array<string,mixed> $spec
     * @return list<string>
     */
    public static function createCommand(string $name, array $spec): array
    {
        $image = (string) ($spec['image'] ?? '');
        if ($image === '' || str_starts_with($image, '-')) {
            throw new RuntimeException("The saved settings of $name do not name an image.");
        }
        $args = ['docker', 'create', '--name', $name];
        $strings = static fn (string $key): array => array_values(array_filter(array_map('strval', (array) ($spec[$key] ?? [])), static fn (string $v): bool => $v !== ''));
        $single = ['network' => '--network', 'ip' => '--ip', 'restart' => '--restart', 'user' => '--user', 'runtime' => '--runtime', 'cpuset' => '--cpuset-cpus'];
        foreach ($single as $key => $flag) {
            if ((string) ($spec[$key] ?? '') !== '') {
                $args[] = $flag . '=' . $spec[$key];
            }
        }
        $many = ['env' => '--env', 'binds' => '--volume', 'ports' => '--publish', 'capAdd' => '--cap-add', 'devices' => '--device',
            'extraHosts' => '--add-host', 'labels' => '--label', 'tmpfs' => '--tmpfs', 'groupAdd' => '--group-add', 'securityOpt' => '--security-opt'];
        foreach ($many as $key => $flag) {
            foreach ($strings($key) as $value) {
                $args[] = $flag . '=' . $value;
            }
        }
        if (!empty($spec['privileged'])) {
            $args[] = '--privileged';
        }
        $entrypoint = $strings('entrypoint');
        if ($entrypoint !== []) {
            $args[] = '--entrypoint=' . array_shift($entrypoint);
        }
        $args[] = '--';
        $args[] = $image;
        return array_merge($args, $entrypoint, $strings('cmd'));
    }

    /**
     * The settings a container was created with, leaving out whatever its image already says.
     *
     * @param array<string,mixed> $c     one entry of docker inspect
     * @param array<string,mixed> $image its image's entry of docker image inspect
     * @return array<string,mixed>
     */
    public static function spec(array $c, array $image, string $ip): array
    {
        $config = (array) ($c['Config'] ?? []);
        $host = (array) ($c['HostConfig'] ?? []);
        $base = (array) ($image['Config'] ?? []);
        $ports = [];
        foreach ((array) ($host['PortBindings'] ?? []) as $port => $bindings) {
            foreach ((array) $bindings as $b) {
                $hostIp = (string) ($b['HostIp'] ?? '');
                $ports[] = ($hostIp !== '' ? (str_contains($hostIp, ':') ? "[$hostIp]" : $hostIp) . ':' : '') . ($b['HostPort'] ?? '') . ':' . $port;
            }
        }
        $devices = [];
        foreach ((array) ($host['Devices'] ?? []) as $d) {
            $devices[] = ($d['PathOnHost'] ?? '') . ':' . ($d['PathInContainer'] ?? '') . ':' . (($d['CgroupPermissions'] ?? '') ?: 'rwm');
        }
        $labels = [];
        $baseLabels = (array) ($base['Labels'] ?? []);
        foreach ((array) ($config['Labels'] ?? []) as $key => $value) {
            if (($baseLabels[$key] ?? null) !== $value) {
                $labels[] = $key . '=' . $value;
            }
        }
        $tmpfs = [];
        foreach ((array) ($host['Tmpfs'] ?? []) as $path => $options) {
            $tmpfs[] = $path . ($options !== '' ? ':' . $options : '');
        }
        $network = (string) ($host['NetworkMode'] ?? '');
        $restart = (string) ($host['RestartPolicy']['Name'] ?? '');
        $retries = (int) ($host['RestartPolicy']['MaximumRetryCount'] ?? 0);
        $differs = static fn (string $key): bool => ($config[$key] ?? null) !== ($base[$key] ?? null);
        return [
            'image' => (string) ($config['Image'] ?? ''),
            'env' => array_values(array_diff(array_map('strval', (array) ($config['Env'] ?? [])), array_map('strval', (array) ($base['Env'] ?? [])))),
            'binds' => array_values(array_map('strval', (array) ($host['Binds'] ?? []))),
            'ports' => $ports,
            'network' => in_array($network, ['', 'default'], true) ? '' : $network,
            // Only a fixed address is kept: the default network hands them out itself.
            'ip' => in_array($network, ['', 'default', 'bridge', 'host', 'none'], true) || str_starts_with($network, 'container:') ? '' : $ip,
            'restart' => in_array($restart, ['', 'no'], true) ? '' : $restart . ($restart === 'on-failure' && $retries > 0 ? ":$retries" : ''),
            'privileged' => !empty($host['Privileged']),
            'capAdd' => array_values(array_map('strval', (array) ($host['CapAdd'] ?? []))),
            'devices' => $devices,
            'extraHosts' => array_values(array_map('strval', (array) ($host['ExtraHosts'] ?? []))),
            'labels' => $labels,
            'tmpfs' => $tmpfs,
            'groupAdd' => array_values(array_map('strval', (array) ($host['GroupAdd'] ?? []))),
            'securityOpt' => array_values(array_map('strval', (array) ($host['SecurityOpt'] ?? []))),
            'user' => $differs('User') ? (string) ($config['User'] ?? '') : '',
            'runtime' => in_array((string) ($host['Runtime'] ?? ''), ['', 'runc'], true) ? '' : (string) $host['Runtime'],
            'cpuset' => (string) ($host['CpusetCpus'] ?? ''),
            'entrypoint' => $differs('Entrypoint') ? array_values(array_map('strval', (array) ($config['Entrypoint'] ?? []))) : [],
            'cmd' => $differs('Cmd') ? array_values(array_map('strval', (array) ($config['Cmd'] ?? []))) : [],
        ];
    }

    /**
     * @param list<string> $ids
     * @return array<string,array<string,mixed>> image id => docker image inspect entry
     */
    private function images(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $result = $this->runner->run(array_merge(['docker', 'image', 'inspect'], $ids), [], null, null, self::QUICK);
        $out = [];
        // Docker prints what it found even when one image is missing.
        foreach ((array) json_decode($result->stdout, true) as $image) {
            if (is_array($image) && isset($image['Id'])) {
                $out[(string) $image['Id']] = $image;
            }
        }
        return $out;
    }

    public function networks(): array
    {
        $ls = $this->runner->run(['docker', 'network', 'ls', '--filter', 'type=custom', '--format', '{{.Name}}'], [], null, null, self::QUICK);
        $out = [];
        foreach (array_filter(array_map('trim', explode("\n", $ls->stdout))) as $name) {
            $inspect = $this->runner->run(['docker', 'network', 'inspect', $name], [], null, null, self::QUICK);
            $net = ((array) json_decode($inspect->stdout, true))[0] ?? null;
            // Unraid creates its own macvlan/ipvlan networks (br0, eth0...) from its network settings.
            if (!is_array($net) || ($net['Driver'] ?? '') !== 'bridge') {
                continue;
            }
            $ipam = $net['IPAM']['Config'][0] ?? [];
            $out[] = [
                'name' => (string) $name,
                'driver' => 'bridge',
                'subnet' => (string) ($ipam['Subnet'] ?? ''),
                'gateway' => (string) ($ipam['Gateway'] ?? ''),
            ];
        }
        return $out;
    }

    public function createNetwork(array $network): void
    {
        $argv = ['docker', 'network', 'create', '--driver', $network['driver']];
        if ($network['subnet'] !== '') {
            array_push($argv, '--subnet', $network['subnet']);
        }
        if ($network['gateway'] !== '') {
            array_push($argv, '--gateway', $network['gateway']);
        }
        $argv[] = $network['name'];
        $this->must($this->runner->run($argv, [], null, null, self::QUICK), "create network {$network['name']}");
    }

    private function must(ProcResult $result, string $what): void
    {
        if (!$result->ok()) {
            throw new RuntimeException("Could not $what: " . $result->errorLine());
        }
    }
}
