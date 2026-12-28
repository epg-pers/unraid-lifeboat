<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\Runner;
use RuntimeException;

/**
 * Finds out whether a newer Lifeboat has been published, and installs it,
 * using Unraid's own plugin manager so the result is the same as pressing
 * Update on the Plugins page.
 */
final class Updater
{
    public const PLUGIN = 'lifeboat.plg';
    /** Unraid's plugin manager, by its full path: the web server's search path may not include it. */
    public const BIN = '/usr/local/sbin/plugin';
    private const CHECK_EVERY = 6 * 3600;

    public function __construct(private readonly Paths $paths, private readonly Runner $runner, private readonly string $downloadDir = '/tmp/plugins')
    {
    }

    /**
     * What was learned at the last check, without going online.
     *
     * @return array{current:string,latest:string,available:bool,checked:int,ok:bool}
     */
    public function known(): array
    {
        $current = $this->paths->version();
        $cached = Files::readJson($this->cacheFile()) ?? [];
        $latest = (string) ($cached['latest'] ?? '');
        return ['current' => $current, 'latest' => $latest, 'available' => self::newer($latest, $current), 'checked' => (int) ($cached['checked'] ?? 0),
            // A file written before this flag existed holds an answer only if the check worked.
            'ok' => (bool) ($cached['ok'] ?? $latest !== '')];
    }

    /**
     * Asks the plugin manager to fetch the published version, at most every few hours unless forced.
     *
     * @return array{current:string,latest:string,available:bool,checked:int,ok:bool}
     */
    public function check(bool $force, int $now): array
    {
        $known = $this->known();
        if (!$force && $now - $known['checked'] < self::CHECK_EVERY) {
            return $known;
        }
        // What is already known stays known when the server is offline for a moment.
        $latest = $known['latest'];
        $ok = false;
        if ($this->runner->run([self::BIN, 'check', self::PLUGIN], [], null, null, 60)->ok()) {
            $version = $this->runner->run([self::BIN, 'version', $this->downloadDir . '/' . self::PLUGIN], [], null, null, 30);
            if ($version->ok() && preg_match('/^[0-9A-Za-z.]{1,32}\z/', trim($version->stdout)) === 1) {
                $latest = trim($version->stdout);
                $ok = true;
            }
        }
        // A failed check is remembered too, so a server that is offline is not asked on every visit.
        Files::ensureDir($this->paths->stateDir);
        Files::writeJson($this->cacheFile(), ['latest' => $latest, 'checked' => $now, 'ok' => $ok]);
        return $this->known();
    }

    /**
     * The command that installs the published version. It replaces this very code, so the caller runs it detached.
     *
     * @return list<string>
     */
    public function command(): array
    {
        if (!$this->known()['available']) {
            throw new RuntimeException('Lifeboat is already up to date.');
        }
        return [self::BIN, 'update', self::PLUGIN];
    }

    /**
     * Versions are dates with an optional letter, so they sort as text.
     */
    public static function newer(string $candidate, string $current): bool
    {
        return $candidate !== '' && $current !== 'dev' && strcmp($candidate, $current) > 0;
    }

    private function cacheFile(): string
    {
        return $this->paths->stateDir . '/update.json';
    }
}
