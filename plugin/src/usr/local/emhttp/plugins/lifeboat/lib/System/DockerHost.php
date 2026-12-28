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
        $names = [];
        foreach ($containers as $c) {
            $names[(string) ($c['Id'] ?? '')] = ltrim((string) ($c['Name'] ?? ''), '/');
        }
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
                // Null when Docker would not say: then it is treated as local, to be safe.
                'localImage' => $image === null ? null : (array) ($image['RepoDigests'] ?? []) === [],
                'imageId' => (string) ($c['Image'] ?? ''),
                'imageSize' => (int) ($image['Size'] ?? 0),
                'spec' => self::spec($c, $image ?? [], $names),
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

    public function tagImage(string $id, string $name): void
    {
        if ($id === '' || $name === '' || $this->hasImage($name)) {
            return;
        }
        $this->must($this->runner->run(['docker', 'tag', '--', $id, $name], [], null, null, self::QUICK), "name the image $name");
    }

    public function create(string $name, array $spec): void
    {
        // Creating a container downloads its image when the server does not have it.
        $this->must($this->runner->run(self::createCommand($name, $spec), [], null, null, self::PULL), "create $name");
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
        $list = static fn (string $key): array => array_values(array_map('strval', (array) ($spec[$key] ?? [])));
        $single = ['network' => '--network', 'ip' => '--ip', 'hostname' => '--hostname', 'restart' => '--restart', 'user' => '--user',
            'workdir' => '--workdir', 'runtime' => '--runtime', 'cpuset' => '--cpuset-cpus', 'memory' => '--memory', 'shmSize' => '--shm-size',
            'pid' => '--pid', 'ipc' => '--ipc'];
        foreach ($single as $key => $flag) {
            if ((string) ($spec[$key] ?? '') !== '') {
                $args[] = $flag . '=' . $spec[$key];
            }
        }
        $many = ['env' => '--env', 'binds' => '--volume', 'mounts' => '--mount', 'ports' => '--publish', 'capAdd' => '--cap-add', 'capDrop' => '--cap-drop',
            'devices' => '--device', 'extraHosts' => '--add-host', 'dns' => '--dns', 'labels' => '--label', 'tmpfs' => '--tmpfs', 'sysctls' => '--sysctl',
            'groupAdd' => '--group-add', 'securityOpt' => '--security-opt'];
        foreach ($many as $key => $flag) {
            foreach ($list($key) as $value) {
                if ($value !== '') {
                    $args[] = $flag . '=' . $value;
                }
            }
        }
        foreach (['privileged' => '--privileged', 'readOnly' => '--read-only', 'tty' => '--tty', 'interactive' => '--interactive', 'init' => '--init'] as $key => $flag) {
            if (!empty($spec[$key])) {
                $args[] = $flag;
            }
        }
        // Empty arguments mean something here: an empty entry point switches the image's own off.
        $entrypoint = $list('entrypoint');
        if ($entrypoint !== []) {
            $args[] = '--entrypoint=' . array_shift($entrypoint);
        }
        $args[] = '--';
        $args[] = $image;
        return array_merge($args, $entrypoint, $list('cmd'));
    }

    /**
     * The settings a container was created with, leaving out whatever its image already says.
     * Settings that cannot be put back are named under "unsupported", so a restore can say so.
     *
     * @param array<string,mixed>  $c     one entry of docker inspect
     * @param array<string,mixed>  $image its image's entry of docker image inspect
     * @param array<string,string> $names container id => name, for a container that uses another's network
     * @return array<string,mixed>
     */
    public static function spec(array $c, array $image, array $names = []): array
    {
        $config = (array) ($c['Config'] ?? []);
        $host = (array) ($c['HostConfig'] ?? []);
        $base = (array) ($image['Config'] ?? []);
        $unsupported = [];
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
        $sysctls = [];
        foreach ((array) ($host['Sysctls'] ?? []) as $key => $value) {
            $sysctls[] = $key . '=' . $value;
        }
        $mounts = [];
        foreach ((array) ($host['Mounts'] ?? []) as $m) {
            $type = (string) ($m['Type'] ?? '');
            $source = (string) ($m['Source'] ?? '');
            $target = (string) ($m['Target'] ?? '');
            if (!in_array($type, ['bind', 'volume'], true) || $target === '' || str_contains($source . $target, ',')) {
                $unsupported[] = "a mount at $target";
                continue;
            }
            $mounts[] = "type=$type" . ($source !== '' ? ",source=$source" : '') . ",target=$target" . (!empty($m['ReadOnly']) ? ',readonly' : '');
        }

        $network = (string) ($host['NetworkMode'] ?? '');
        if (str_starts_with($network, 'container:')) {
            // Docker records the other container by id, which means nothing once it is created again.
            $other = substr($network, strlen('container:'));
            if (isset($names[$other])) {
                $network = 'container:' . $names[$other];
            } elseif (preg_match('/^[0-9a-f]{64}$/', $other) === 1) {
                $unsupported[] = 'the network of another container, which no longer exists';
                $network = '';
            }
        }
        $shared = in_array($network, ['host', 'none'], true) || str_starts_with($network, 'container:');
        $networks = (array) ($c['NetworkSettings']['Networks'] ?? []);
        if (count($networks) > 1) {
            $unsupported[] = 'its extra networks (' . implode(', ', array_diff(array_map('strval', array_keys($networks)), [$network])) . ')';
        }
        // Only an address that was fixed by hand is kept; one that Docker handed out is not.
        $ip = (string) ($networks[$network]['IPAMConfig']['IPv4Address'] ?? '');
        foreach (['DeviceRequests' => 'graphics cards given with --gpus', 'Ulimits' => 'resource limits (ulimits)', 'VolumesFrom' => 'volumes shared from another container'] as $key => $what) {
            if ((array) ($host[$key] ?? []) !== []) {
                $unsupported[] = $what;
            }
        }
        if (!in_array((string) ($host['UsernsMode'] ?? ''), ['', 'host'], true)) {
            $unsupported[] = 'its user namespace';
        }
        $restart = (string) ($host['RestartPolicy']['Name'] ?? '');
        $retries = (int) ($host['RestartPolicy']['MaximumRetryCount'] ?? 0);
        $differs = static fn (string $key): bool => ($config[$key] ?? null) !== ($base[$key] ?? null);
        $hostname = (string) ($config['Hostname'] ?? '');
        $shm = (int) ($host['ShmSize'] ?? 0);
        return [
            'image' => (string) ($config['Image'] ?? ''),
            'env' => array_values(array_diff(array_map('strval', (array) ($config['Env'] ?? [])), array_map('strval', (array) ($base['Env'] ?? [])))),
            'binds' => array_values(array_map('strval', (array) ($host['Binds'] ?? []))),
            'mounts' => $mounts,
            'ports' => $shared ? [] : $ports,
            'network' => in_array($network, ['', 'default'], true) ? '' : $network,
            'ip' => $shared ? '' : $ip,
            // Docker's own default is the start of the container's id.
            'hostname' => $shared || $hostname === '' || str_starts_with((string) ($c['Id'] ?? ''), $hostname) ? '' : $hostname,
            'restart' => in_array($restart, ['', 'no'], true) ? '' : $restart . ($restart === 'on-failure' && $retries > 0 ? ":$retries" : ''),
            'privileged' => !empty($host['Privileged']),
            'readOnly' => !empty($host['ReadonlyRootfs']),
            'tty' => !empty($config['Tty']),
            'interactive' => !empty($config['OpenStdin']),
            'init' => !empty($host['Init']),
            'capAdd' => array_values(array_map('strval', (array) ($host['CapAdd'] ?? []))),
            'capDrop' => array_values(array_map('strval', (array) ($host['CapDrop'] ?? []))),
            'devices' => $devices,
            'extraHosts' => array_values(array_map('strval', (array) ($host['ExtraHosts'] ?? []))),
            'dns' => array_values(array_map('strval', (array) ($host['Dns'] ?? []))),
            'labels' => $labels,
            'tmpfs' => $tmpfs,
            'sysctls' => $sysctls,
            'groupAdd' => array_values(array_map('strval', (array) ($host['GroupAdd'] ?? []))),
            'securityOpt' => array_values(array_map('strval', (array) ($host['SecurityOpt'] ?? []))),
            'user' => $differs('User') ? (string) ($config['User'] ?? '') : '',
            'workdir' => $differs('WorkingDir') ? (string) ($config['WorkingDir'] ?? '') : '',
            'runtime' => in_array((string) ($host['Runtime'] ?? ''), ['', 'runc'], true) ? '' : (string) $host['Runtime'],
            'cpuset' => (string) ($host['CpusetCpus'] ?? ''),
            'memory' => (int) ($host['Memory'] ?? 0) > 0 ? (string) (int) $host['Memory'] : '',
            'shmSize' => $shm > 0 && $shm !== 67108864 ? (string) $shm : '',
            'pid' => (string) ($host['PidMode'] ?? ''),
            'ipc' => (string) ($host['IpcMode'] ?? '') === 'host' ? 'host' : '',
            'entrypoint' => $differs('Entrypoint') ? array_values(array_map('strval', (array) ($config['Entrypoint'] ?? []))) : [],
            'cmd' => $differs('Cmd') ? array_values(array_map('strval', (array) ($config['Cmd'] ?? []))) : [],
            'unsupported' => $unsupported,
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
