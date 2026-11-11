<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\Command;
use Noiz\Relical\RootScripts;
use PHPUnit\Framework\TestCase;

/**
 * Run now's start: job-run.php as root (relical-root, Plesk's
 * mod_wrapper), which starts the core's `backup --job <id>` in its own
 * transient systemd unit (Command::jobRun), and never the nightly
 * relical-backup.service.
 */
final class RootScriptsTest extends TestCase
{
    public function testRunNowAsksJobRunPhpAndPassesOnItsRefusal(): void
    {
        $calls = [];
        $answer = ['code' => 0, 'data' => ['started' => 'systemd'], 'stdout' => '{"started":"systemd"}', 'stderr' => '', 'timed_out' => false];
        $run = static function (string $script, array $args, float $timeout) use (&$calls, &$answer): array {
            $calls[] = [$script, $args, $timeout];

            return $answer;
        };

        self::assertNull(RootScripts::startBackupJob('j1', $run));
        self::assertSame([['job-run.php', ['j1'], RootScripts::START_TIMEOUT]], $calls);
        self::assertGreaterThan(2 * Command::START_TIMEOUT, RootScripts::START_TIMEOUT, 'job-run.php waits for reset-failed and systemd-run, each up to START_TIMEOUT');

        $answer = ['code' => 1, 'data' => ['error' => 'job-run: systemd-run relical-job-j1.service: Unit relical-job-j1.service was already loaded or has a fragment file.'], 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        self::assertSame('job-run: systemd-run relical-job-j1.service: Unit relical-job-j1.service was already loaded or has a fragment file.', RootScripts::startBackupJob('j1', $run));

        $answer = ['code' => 0, 'data' => null, 'stdout' => 'garbage', 'stderr' => '', 'timed_out' => false];
        self::assertSame('exit 0', RootScripts::startBackupJob('j1', $run), 'an answer that is not job-run.php\'s is no start');

        $answer = ['code' => -1, 'data' => null, 'stdout' => '', 'stderr' => '', 'timed_out' => true];
        self::assertSame('the server did not finish in time', RootScripts::startBackupJob('j1', $run));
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
        $ran = false;
        $why = RootScripts::startBackupJob($id, static function () use (&$ran): array {
            $ran = true;

            return ['code' => 0, 'data' => ['started' => 'systemd'], 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        });
        self::assertFalse($ran, 'nothing runs for a bad id');
        self::assertIsString($why);
        self::assertNotSame('', $why);
    }

    public function testTheDefaultStartGoesThroughTheRootScripts(): void
    {
        // Without a runner, run() is used: here relical-root does not exist,
        // so the start fails with a reason instead of passing for started.
        $why = RootScripts::startBackupJob('j1');
        self::assertIsString($why);
        self::assertNotSame('', $why);
    }
}
