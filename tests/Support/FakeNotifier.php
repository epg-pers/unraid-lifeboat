<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Support;

use Lifeboat\System\Notifier;

final class FakeNotifier implements Notifier
{
    /** @var list<array{level:string,subject:string,message:string}> */
    public array $sent = [];

    public function notify(string $level, string $subject, string $message): void
    {
        $this->sent[] = ['level' => $level, 'subject' => $subject, 'message' => $message];
    }
}
