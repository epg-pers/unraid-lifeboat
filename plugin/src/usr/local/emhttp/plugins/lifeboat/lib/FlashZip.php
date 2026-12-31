<?php

declare(strict_types=1);

namespace Lifeboat;

use RuntimeException;

/**
 * The whole flash drive as one ZIP, the same as the one Unraid makes under Main > Flash > Flash Backup,
 * so it can be written to a new USB stick with Unraid's own tool.
 *
 * Unraid's script is not run, because it builds the ZIP in memory and needs about twice its size
 * there. The same program is given the same files here, but its output goes straight to the backup engine.
 */
final class FlashZip
{
    public const ITEM_ID = 'flash-zip';
    /** The name the ZIP is stored under. */
    public const FILENAME = 'unraid-flash.zip';
    /** Unraid leaves these out too: they hold the version of Unraid before the current one. */
    private const LEFT_OUT = ['prev', 'previous'];

    public function __construct(private readonly Paths $paths)
    {
    }

    /** The folder the command has to run in, so that names in the ZIP start at the top of the stick. */
    public function folder(): string
    {
        return $this->paths->flashRoot();
    }

    /**
     * False when the flash drive does not hold Unraid itself, so a ZIP of it could not start a server.
     */
    public static function available(Paths $paths): bool
    {
        return is_file($paths->flashRoot() . '/bzimage') && is_dir($paths->flashConfig);
    }

    /**
     * The command that writes the ZIP to its output.
     *
     * @return list<string>
     */
    public function command(): array
    {
        if (!self::available($this->paths)) {
            throw new RuntimeException('The flash drive could not be read, or Unraid is not on it.');
        }
        if (!is_executable($this->paths->zipBin)) {
            throw new RuntimeException('The zip program this needs is missing from this version of Unraid.');
        }
        $entries = array_values(array_filter(
            scandir($this->folder()) ?: [],
            // Hidden files are left out as Unraid does: they belong to other programs, such as its own cloud backup.
            static fn (string $entry): bool => $entry[0] !== '.' && !in_array($entry, self::LEFT_OUT, true)
        ));
        return [$this->paths->zipBin, '-qr', '-', '--', ...$entries];
    }
}
