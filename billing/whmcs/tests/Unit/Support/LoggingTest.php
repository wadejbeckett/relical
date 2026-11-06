<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Stubs\ModuleCallLog;
use WHMCS\Module\Server\Relical\Support\Logging;

/** The module log entry is masked before WHMCS is given it (plan D5). */
final class LoggingTest extends TestCase
{
    protected function setUp(): void
    {
        ModuleCallLog::reset();
    }

    public function testEverySecretIsMaskedInRequestResponseAndDecodedDataKeysIncluded(): void
    {
        Logging::moduleCall(
            'archive-get',
            "POST https://panel.example.test:8443/enterprise/control/agent.php\nKEY: example-secret\n\n<packet/>",
            'answer naming example-secret',
            ['example-secret' => ['nested' => 'x example-secret y', 'n' => 3], 'list' => ['example-secret']],
            ['example-secret', '']
        );

        $entry = ModuleCallLog::entries()[0];
        self::assertSame('relical', $entry['module']);
        self::assertSame('archive-get', $entry['action']);
        self::assertSame("POST https://panel.example.test:8443/enterprise/control/agent.php\nKEY: ***\n\n<packet/>", $entry['request']);
        self::assertSame('answer naming ***', $entry['response']);
        self::assertSame(['***' => ['nested' => 'x *** y', 'n' => 3], 'list' => ['***']], $entry['processed']);
        self::assertSame(['example-secret'], $entry['replaceVars']);
    }

    public function testTheLongerOfTwoOverlappingSecretsIsMaskedWhole(): void
    {
        Logging::moduleCall('info', 'abc abcdef', '', '', ['abc', 'abcdef']);

        self::assertSame('*** ***', ModuleCallLog::entries()[0]['request']);
    }
}
