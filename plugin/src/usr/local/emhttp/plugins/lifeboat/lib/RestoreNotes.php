<?php

declare(strict_types=1);

namespace Lifeboat;

use Lifeboat\System\ProcResult;
use Lifeboat\System\Runner;
use RuntimeException;

/**
 * Plain-text instructions for opening the backups without Lifeboat or Unraid. They are kept beside
 * the backups and in the recovery kit. They never hold a password or a key.
 */
final class RestoreNotes
{
    public const FILENAME = 'HOW-TO-RESTORE.txt';
    private const TIMEOUT = 60;

    public function __construct(
        private readonly Paths $paths,
        private readonly Providers $providers,
        private readonly Runner $runner,
    ) {
    }

    /**
     * @param array<string,mixed> $destination a destination entry from the configuration
     */
    public function text(array $destination): string
    {
        $repo = $this->providers->repository((string) $destination['provider'], (array) $destination['settings']);
        $online = str_starts_with($repo['repository'], 's3:');
        $region = '';
        foreach ($repo['options'] as $option) {
            if (str_starts_with($option, 's3.region=')) {
                $region = substr($option, strlen('s3.region='));
            }
        }
        $host = (string) gethostname();
        $date = gmdate('j F Y');
        $key = $online ? <<<'TXT'

              - An access key for this storage. If you have lost it, create a new one
                with your storage provider.
            TXT : '';
        $connect = $online ? $this->online($repo['repository'], $region) : self::LOCAL;
        return <<<TXT
            LIFEBOAT BACKUPS: HOW TO RESTORE WITHOUT LIFEBOAT

            Server: $host
            This file was written on $date.

            These backups are encrypted, but you do not need Lifeboat or Unraid to open
            them. They are standard restic backups. Restic is free and runs on Windows,
            Mac and Linux.

            If your server still works, use Lifeboat's own Restore page instead.
            Please do not move, rename or delete anything stored beside this file.


            YOU NEED
              - Your Lifeboat encryption password. Without it, nobody can open these.$key
            Your recovery kit has everything listed here.


            1. GET RESTIC
               Download it from https://github.com/restic/restic/releases
               Unpack it into an empty folder and rename the program to "restic"
               ("restic.exe" on Windows). Open a terminal in that folder.
               On Mac or Linux, first run:  chmod +x restic
               If a Mac refuses to open it, allow it in System Settings under
               Privacy & Security.


            2. CONNECT TO THE BACKUPS
            $connect

            3. SEE WHAT IS THERE
               On Windows, type .\\restic.exe instead of ./restic from here on.

                 ./restic --no-lock snapshots

               Type your Lifeboat password when asked. Nothing shows as you type.
               "Tags" shows what each backup is, for example:
                 item=flash-zip          the whole Unraid USB stick, as a ZIP
                 item=flash              the Unraid settings only
                 item=container:NAME     a container's data
                 item=vm:NAME            a virtual machine's disks


            4. GET THE UNRAID USB STICK BACK
               This works if "item=flash-zip" is in the list.

                 ./restic --no-lock restore latest --tag item=flash-zip --target flash

               The ZIP will be inside the new "flash" folder. Write it to a USB stick
               with Unraid's own USB tool (https://unraid.net/download), choosing the
               option to use a local ZIP.

               - New stick: Unraid will ask you to transfer your licence to it.
               - CHANGED ANY DRIVES SINCE THIS BACKUP? The ZIP remembers the old drive
                 layout. Do not start the array until every drive is in the right slot.
                 A data drive in a parity slot will be erased.
               - Keep the ZIP private. It contains passwords and storage keys.


            5. GET ANYTHING ELSE BACK
               Copy the ID from the list in step 3, then:

                 ./restic --no-lock restore ID --target restored

               Files appear in the new "restored" folder, under their original paths.

            TXT;
    }

    private const LOCAL = <<<'TXT'
           Use the folder this file is in, as it appears on this computer.

           Windows (PowerShell):
             $env:RESTIC_REPOSITORY='E:\path\to\this\folder'

           Mac or Linux:
             export RESTIC_REPOSITORY='/path/to/this/folder'

        TXT;

    private function online(string $repository, string $region): string
    {
        $values = ['RESTIC_REPOSITORY' => $repository, 'AWS_ACCESS_KEY_ID' => 'your access key ID', 'AWS_SECRET_ACCESS_KEY' => 'your secret access key'];
        if ($region !== '') {
            $values['AWS_DEFAULT_REGION'] = $region;
        }
        $windows = '';
        $unix = '';
        foreach ($values as $name => $value) {
            // Single quotes: neither PowerShell nor a Unix shell changes anything inside them.
            $windows .= "     \$env:$name='" . str_replace("'", "''", $value) . "'\n";
            $unix .= "     export $name='" . str_replace("'", "'\\''", $value) . "'\n";
        }
        return "   Windows (PowerShell):\n$windows\n   Mac or Linux:\n$unix\n   The names start with AWS whichever storage provider you use.\n";
    }

    /**
     * Writes the instructions beside the backups, replacing the ones there.
     *
     * @param array<string,mixed> $destination
     */
    public function save(array $destination): void
    {
        $text = $this->text($destination);
        $target = $this->providers->fileTarget((string) $destination['provider'], (array) $destination['settings'], self::FILENAME);
        if ($target['url'] === '') {
            // Readable by anyone who can open the folder: it is there to be found.
            Files::writeAtomic($target['path'], $text, 0644);
            return;
        }
        // Most storage without a region of its own accepts this one. The rest is asked which it wants.
        $region = $target['region'] !== '' ? $target['region'] : 'us-east-1';
        $result = $this->upload($target, $region, $text);
        if (!$result->ok() && $target['region'] === '') {
            $actual = $this->region($target);
            if ($actual !== '' && $actual !== $region) {
                $result = $this->upload($target, $actual, $text);
            }
        }
        if (!$result->ok()) {
            throw new RuntimeException($result->errorLine());
        }
    }

    /**
     * @param array{path:string,url:string,bucketUrl:string,region:string,user:string} $target
     */
    private function upload(array $target, string $region, string $text): ProcResult
    {
        $file = $this->paths->scratchDir . '/' . self::FILENAME;
        Files::writeAtomic($file, $text);
        try {
            return $this->curl($target, $region, ['--header', 'Content-Type: text/plain; charset=utf-8',
                // Storage that protects files from being changed insists on a checksum.
                '--header', 'Content-MD5: ' . base64_encode(md5($text, true)), '--upload-file', $file, '--output', '/dev/null', '--url', $target['url']]);
        } finally {
            @unlink($file);
        }
    }

    /**
     * Asks the storage which region the bucket is in.
     *
     * @param array{path:string,url:string,bucketUrl:string,region:string,user:string} $target
     */
    private function region(array $target): string
    {
        $result = $this->curl($target, 'us-east-1', ['--url', $target['bucketUrl'] . '?location=']);
        return preg_match('#<LocationConstraint[^>]*>([A-Za-z0-9._-]+)</LocationConstraint>#', $result->stdout, $m) === 1 ? $m[1] : '';
    }

    /**
     * @param array{path:string,url:string,bucketUrl:string,region:string,user:string} $target
     * @param list<string>                                            $args
     */
    private function curl(array $target, string $region, array $args): ProcResult
    {
        // The key goes in through standard input, because a command's arguments can be read by every program on the server.
        return $this->runner->run(
            ['curl', '--silent', '--show-error', '--fail', '--proto', '=http,https', '--max-time', (string) self::TIMEOUT,
                '--aws-sigv4', "aws:amz:$region:s3", '--config', '-', ...$args],
            [],
            'user = "' . addcslashes($target['user'], '\\"') . "\"\n",
            null,
            self::TIMEOUT + 10
        );
    }
}
