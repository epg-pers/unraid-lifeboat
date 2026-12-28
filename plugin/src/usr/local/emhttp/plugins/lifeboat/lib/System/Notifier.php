<?php

declare(strict_types=1);

namespace Lifeboat\System;

interface Notifier
{
    /**
     * @param 'normal'|'warning'|'alert' $level
     */
    public function notify(string $level, string $subject, string $message): void;
}
