<?php

declare(strict_types=1);

namespace Lifeboat;

use InvalidArgumentException;

/**
 * Storage providers are JSON definitions: the fields to ask for and how they map
 * onto a restic repository. Adding a provider means adding a file, not code.
 */
final class Providers
{
    /** @var array<string,array<string,mixed>> */
    private array $definitions = [];

    public function __construct(string $dir)
    {
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $def = Files::readJson($file);
            if (is_array($def) && isset($def['id'], $def['name'], $def['engine'], $def['fields'])) {
                $this->definitions[(string) $def['id']] = $def;
            }
        }
        uasort($this->definitions, static fn (array $a, array $b): int => [(int) ($a['order'] ?? 999), $a['name']] <=> [(int) ($b['order'] ?? 999), $b['name']]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function all(): array
    {
        return array_values($this->definitions);
    }

    public function has(string $id): bool
    {
        return isset($this->definitions[$id]);
    }

    /**
     * @return array<string,mixed>
     */
    public function get(string $id): array
    {
        if (!isset($this->definitions[$id])) {
            throw new InvalidArgumentException("Unknown storage provider: $id");
        }
        return $this->definitions[$id];
    }

    /**
     * @return list<string> keys of fields holding secrets
     */
    public function secretFields(string $id): array
    {
        $keys = [];
        foreach ($this->get($id)['fields'] as $field) {
            if (($field['type'] ?? '') === 'secret') {
                $keys[] = (string) $field['key'];
            }
        }
        return $keys;
    }

    /**
     * Checks a destination's settings and returns them cleaned, with defaults applied.
     *
     * @param array<string,mixed> $settings
     * @return array<string,string>
     */
    public function validate(string $id, array $settings): array
    {
        $clean = [];
        $labels = [];
        foreach ($this->get($id)['fields'] as $field) {
            $key = (string) $field['key'];
            $labels[$key] = (string) $field['label'];
            $value = trim((string) ($settings[$key] ?? ''));
            if ($value === '' && isset($field['default'])) {
                $value = (string) $field['default'];
            }
            if ($value === '' && !empty($field['required'])) {
                throw new InvalidArgumentException($field['label'] . ' is required.');
            }
            if (preg_match('/[\x00-\x1f]/', $value) === 1) {
                throw new InvalidArgumentException($field['label'] . ' contains characters that are not allowed.');
            }
            $clean[$key] = $value;
        }
        if (isset($clean['prefix'])) {
            $clean['prefix'] = trim($clean['prefix'], '/');
            if (preg_match('#^[A-Za-z0-9._/-]*$#', $clean['prefix']) !== 1 || str_contains($clean['prefix'], '..')) {
                throw new InvalidArgumentException('The folder may only contain letters, numbers, dots, dashes, underscores and slashes.');
            }
        }
        // These become part of the address the backup engine connects to.
        foreach (['account_id', 'bucket', 'region'] as $key) {
            if (isset($clean[$key]) && preg_match('/^[A-Za-z0-9._-]*$/', $clean[$key]) !== 1) {
                throw new InvalidArgumentException($labels[$key] . ' may only contain letters, numbers, dots, dashes and underscores.');
            }
        }
        if (isset($clean['endpoint']) && preg_match('#^https?://[A-Za-z0-9._-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~/-]*)?$#', $clean['endpoint']) !== 1) {
            throw new InvalidArgumentException('The endpoint must be an address starting with http:// or https://');
        }
        if (isset($clean['path']) && !str_starts_with($clean['path'], '/')) {
            throw new InvalidArgumentException('The folder must be a full path starting with /');
        }
        return $clean;
    }

    /**
     * Works out the restic repository string and environment for a destination.
     *
     * @param array<string,mixed> $settings
     * @return array{repository:string,env:array<string,string>,options:list<string>}
     */
    public function repository(string $id, array $settings): array
    {
        $def = $this->get($id);
        $settings = $this->validate($id, $settings);
        if ($def['engine'] === 'local') {
            return ['repository' => $settings['path'], 'env' => [], 'options' => []];
        }
        if ($def['engine'] !== 's3') {
            throw new InvalidArgumentException("Unsupported engine: {$def['engine']}");
        }
        $endpoint = rtrim($this->fill((string) $def['endpoint'], $settings), '/');
        $repository = 's3:' . $endpoint . '/' . $settings['bucket'];
        if (($settings['prefix'] ?? '') !== '') {
            $repository .= '/' . $settings['prefix'];
        }
        $options = [];
        $region = isset($def['region']) ? $this->fill((string) $def['region'], $settings) : '';
        if ($region !== '') {
            $options[] = 's3.region=' . $region;
        }
        return [
            'repository' => $repository,
            'env' => [
                'AWS_ACCESS_KEY_ID' => $settings['access_key_id'],
                'AWS_SECRET_ACCESS_KEY' => $settings['secret_access_key'],
            ],
            'options' => $options,
        ];
    }

    /**
     * Where an ordinary file beside the backups lives: a path for a folder, or an address and a key for online storage.
     *
     * @param array<string,mixed> $settings
     * @return array{path:string,url:string,bucketUrl:string,region:string,user:string}
     */
    public function fileTarget(string $id, array $settings, string $filename): array
    {
        $repo = $this->repository($id, $settings);
        if (!str_starts_with($repo['repository'], 's3:')) {
            return ['path' => rtrim($repo['repository'], '/') . '/' . $filename, 'url' => '', 'bucketUrl' => '', 'region' => '', 'user' => ''];
        }
        $settings = $this->validate($id, $settings);
        $endpoint = rtrim($this->fill((string) $this->get($id)['endpoint'], $settings), '/');
        $folder = trim($settings['bucket'] . '/' . ($settings['prefix'] ?? ''), '/');
        return [
            'path' => '',
            'bucketUrl' => $endpoint . '/' . rawurlencode($settings['bucket']),
            'url' => $endpoint . '/' . implode('/', array_map('rawurlencode', explode('/', $folder . '/' . $filename))),
            'region' => $settings['region'] ?? '',
            'user' => $settings['access_key_id'] . ':' . $settings['secret_access_key'],
        ];
    }

    /**
     * @param array<string,string> $settings
     */
    private function fill(string $template, array $settings): string
    {
        return (string) preg_replace_callback(
            '/\{([a-z_]+)\}/',
            static fn (array $m): string => $settings[$m[1]] ?? '',
            $template
        );
    }
}
