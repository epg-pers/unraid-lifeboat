<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\Runner;

/**
 * Builds a Restic client for a configured destination.
 */
final class Destinations
{
    public function __construct(
        private readonly Paths $paths,
        private readonly Providers $providers,
        private readonly Runner $runner,
        private readonly int $quickTimeout = 120,
    ) {
    }

    /**
     * @param array<string,mixed> $destination a destination entry from the configuration
     */
    public function restic(array $destination, string $password, int $uploadKbps = 0): Restic
    {
        $repo = $this->providers->repository((string) $destination['provider'], (array) $destination['settings']);
        return new Restic(
            $this->runner,
            $this->paths->resticBin,
            $repo['repository'],
            $password,
            $repo['env'],
            $this->paths->cacheDir(),
            $repo['options'],
            $uploadKbps,
            $this->quickTimeout,
        );
    }
}
