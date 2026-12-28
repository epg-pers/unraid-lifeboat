<?php

declare(strict_types=1);

namespace Lifeboat\System;

final class UnraidNotifier implements Notifier
{
    public function __construct(
        private readonly Runner $runner,
        private readonly string $script = '/usr/local/emhttp/webGui/scripts/notify',
    ) {
    }

    public function notify(string $level, string $subject, string $message): void
    {
        if (!is_file($this->script)) {
            return;
        }
        $this->runner->run([$this->script, '-e', 'Lifeboat', '-s', $subject, '-d', $message, '-i', $level, '-l', '/Settings/Lifeboat']);
    }
}
