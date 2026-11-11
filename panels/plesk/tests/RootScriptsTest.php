<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\Command;
use Noiz\Relical\Paths;
use Noiz\Relical\RootScripts;
use PHPUnit\Framework\TestCase;

/**
 * Run now's start: the core's `backup --job <id>` through cli.php as root
 * (relical-root, Plesk's mod_wrapper), detached, and never the nightly
 * relical-backup.service.
 */
final class RootScriptsTest extends TestCase
{
    public function testRunNowStartsTheJobsBackupDetachedAsRoot(): void
    {
        $root = implode(' ', array_map([Command::class, 'shellQuote'], Paths::rootCommand()));

        self::assertSame(
            $root . " 'cli.php' 'backup' '--job' 'j1' < /dev/null > /dev/null 2>&1 &",
            RootScripts::backupJobCommand('j1')
        );
        self::assertStringEndsWith('/admin/bin/modules/relical/relical-root', Paths::rootCommand()[0], 'the setuid mod_wrapper link, so the run is root');
        self::assertStringNotContainsString('systemctl', RootScripts::backupJobCommand('j1'));
        self::assertStringNotContainsString('relical-backup', RootScripts::backupJobCommand('j1'));
    }

    /** @return iterable<string, array{string}> */
    public static function badIds(): iterable
    {
        yield 'empty' => [''];
        yield 'a flag' => ['--all'];
        yield 'a shell word' => ["j1' ; reboot '"];
        yield 'upper case' => ['J1'];
        yield 'too long' => ['j' . str_repeat('a', 32)];
    }

    /** @dataProvider badIds */
    public function testOnlyAJobIdIsStarted(string $id): void
    {
        self::assertFalse(RootScripts::startBackupJob($id));
        $this->expectException(InvalidArgumentException::class);
        RootScripts::backupJobCommand($id);
    }
}
