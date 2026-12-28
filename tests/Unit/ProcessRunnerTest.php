<?php

declare(strict_types=1);

namespace Lifeboat\Tests\Unit;

use Lifeboat\System\ProcessRunner;
use PHPUnit\Framework\TestCase;

final class ProcessRunnerTest extends TestCase
{
    public function testWhatDescribesTheWebRequestIsNotHandedToCommands(): void
    {
        $kept = ProcessRunner::ownEnvironment([
            'PATH' => '/usr/bin', 'HOME' => '/root', 'LANG' => 'en_GB.UTF-8', 'TZ' => 'Europe/London', 'PATHEXT' => 'x', 'HTTPSISH' => 'x',
            // Unraid's plugin tool prints nothing when it sees this one.
            'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/plugins/lifeboat/api.php', 'CONTENT_LENGTH' => '50', 'CONTENT_TYPE' => 'x',
            // Set by a browser's Proxy header; many download tools would obey it.
            'HTTP_PROXY' => 'http://attacker.example', 'HTTP_HOST' => 'tower', 'HTTP_COOKIE' => 'secret',
            'SERVER_NAME' => 'tower', 'REMOTE_ADDR' => '10.0.0.2', 'SCRIPT_FILENAME' => '/x', 'DOCUMENT_ROOT' => '/usr/local/emhttp',
            'GATEWAY_INTERFACE' => 'CGI/1.1', 'REDIRECT_STATUS' => '200', 'QUERY_STRING' => '', 'HTTPS' => 'on', 'PATH_INFO' => '', 'FCGI_ROLE' => 'RESPONDER',
        ]);
        self::assertSame(['PATH', 'HOME', 'LANG', 'TZ', 'PATHEXT', 'HTTPSISH'], array_keys($kept));
    }

    public function testACommandStartedWhileAnsweringARequestDoesNotSeeIt(): void
    {
        putenv('REQUEST_METHOD=POST');
        putenv('LIFEBOAT_TEST_KEPT=yes');
        try {
            $result = (new ProcessRunner())->run(['/bin/sh', '-c', 'echo "[${REQUEST_METHOD}] [${LIFEBOAT_TEST_KEPT}] [${EXTRA}]"'], ['EXTRA' => 'given']);
        } finally {
            putenv('REQUEST_METHOD');
            putenv('LIFEBOAT_TEST_KEPT');
        }
        self::assertSame('[] [yes] [given]', trim($result->stdout));
    }
}
