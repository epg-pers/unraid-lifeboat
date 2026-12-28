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
    public function __construct(
        private readonly Runner $runner,
        private readonly string $rebuildScript = '/usr/local/emhttp/plugins/dynamix.docker.manager/scripts/rebuild_container',
    ) {
    }

    public function containers(): array
    {
        $names = $this->runner->run(['docker', 'ps', '-a', '--format', '{{.Names}}']);
        if (!$names->ok()) {
            throw new RuntimeException('Docker is not running: ' . $names->errorLine());
        }
        $list = array_values(array_filter(array_map('trim', explode("\n", $names->stdout))));
        if ($list === []) {
            return [];
        }
        $inspect = $this->runner->run(array_merge(['docker', 'inspect'], $list));
        $out = [];
        foreach ((array) json_decode($inspect->stdout, true) as $c) {
            $mounts = [];
            foreach ((array) ($c['Mounts'] ?? []) as $m) {
                if (($m['Type'] ?? '') === 'bind') {
                    $mounts[] = ['source' => (string) $m['Source'], 'destination' => (string) $m['Destination']];
                }
            }
            $network = (string) ($c['HostConfig']['NetworkMode'] ?? '');
            $ip = '';
            foreach ((array) ($c['NetworkSettings']['Networks'] ?? []) as $net) {
                $ip = (string) ($net['IPAddress'] ?? '');
                break;
            }
            $out[] = [
                'name' => ltrim((string) $c['Name'], '/'),
                'image' => (string) ($c['Config']['Image'] ?? ''),
                'running' => !empty($c['State']['Running']),
                'mounts' => $mounts,
                'network' => $network,
                'ip' => $ip,
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    public function stop(string $name, int $timeoutSeconds): void
    {
        $this->must($this->runner->run(['docker', 'stop', '-t', (string) $timeoutSeconds, $name]), "stop $name");
    }

    public function start(string $name): void
    {
        $this->must($this->runner->run(['docker', 'start', $name]), "start $name");
    }

    public function recreate(string $name): void
    {
        $result = $this->runner->run(['php', $this->rebuildScript, $name]);
        $exists = $this->runner->run(['docker', 'inspect', '--format', '{{.Name}}', $name]);
        if (!$exists->ok()) {
            throw new RuntimeException("Could not create $name from its template: " . $result->errorLine());
        }
    }

    public function networks(): array
    {
        $ls = $this->runner->run(['docker', 'network', 'ls', '--filter', 'type=custom', '--format', '{{.Name}}']);
        $out = [];
        foreach (array_filter(array_map('trim', explode("\n", $ls->stdout))) as $name) {
            $inspect = $this->runner->run(['docker', 'network', 'inspect', $name]);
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
        $this->must($this->runner->run($argv), "create network {$network['name']}");
    }

    private function must(ProcResult $result, string $what): void
    {
        if (!$result->ok()) {
            throw new RuntimeException("Could not $what: " . $result->errorLine());
        }
    }
}
