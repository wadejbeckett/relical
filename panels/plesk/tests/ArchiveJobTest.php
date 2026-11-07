<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\ArchiveJob;
use Noiz\Relical\Command;
use Noiz\Relical\JobStore;
use Noiz\Relical\PanelAudit;
use Noiz\Relical\Paths;
use Noiz\Relical\RestoreStore;
use Noiz\Relical\RootArgs;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ArchiveJobTest extends TestCase
{
    private const ID = 'j20261106T091200Z-3fa8c2';
    private const NOW = 1793956320; // 2026-11-06T09:12:00Z
    private const ARCHIVE = 'a3f9c2e17b4d5a608';
    private const ALARM = 'al3f9c2e17b4d5';
    private const PLAN = 'p7c2e91a0b3d4f5e6';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-archive-job-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (['jobs', 'restores', 'panel'] as $sub) {
            foreach (glob($this->dir . '/' . $sub . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
                if (is_file($file) || is_link($file)) {
                    unlink($file);
                }
            }
            if (is_dir($this->dir . '/' . $sub)) {
                rmdir($this->dir . '/' . $sub);
            }
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    /** @return iterable<string, array{string, list<string>, list<string>}> kind, the caller's flags, the core command line */
    public static function kinds(): iterable
    {
        yield 'archive now' => ['archive', ['--domain', 'example.test'], ['archive', '--domain', 'example.test']];
        yield 'archive now without removal' => ['archive', ['--no-remove', '--domain', 'example.test'], ['archive', '--domain', 'example.test', '--no-remove']];
        yield 'removal dry run' => ['removal-dry-run', ['--domain', 'example.test'], ['archive', '--domain', 'example.test', '--dry-run']];
        yield 'clean-up dry run' => ['cleanup-dry-run', ['--domain', 'example.test', '--before', '1730851200'], ['archive-cleanup', '--domain', 'example.test', '--before', '1730851200', '--dry-run']];
        yield 'clean-up dry run of one mailbox' => ['cleanup-dry-run', ['--domain', 'example.test', '--mailbox', 'alice', '--before', '1730851200'], ['archive-cleanup', '--domain', 'example.test', '--mailbox', 'alice', '--before', '1730851200', '--dry-run']];
        yield 'clean-up' => ['cleanup', ['--domain', 'example.test', '--plan', self::PLAN, '--confirm', 'example.test'], ['archive-cleanup', '--domain', 'example.test', '--plan', self::PLAN, '--confirm', 'example.test']];
        yield 'rebuild dry run by domain' => ['rebuild-dry-run', ['--domain', 'example.test'], ['archive-rebuild', '--domain', 'example.test', '--dry-run']];
        yield 'rebuild by archive' => ['rebuild', ['--archive', self::ARCHIVE], ['archive-rebuild', '--archive', self::ARCHIVE]];
        yield 'repair dry run' => ['repair-dry-run', ['--archive', self::ARCHIVE], ['archive-repair', '--archive', self::ARCHIVE, '--dry-run']];
        yield 'repair' => ['repair', ['--archive', self::ARCHIVE], ['archive-repair', '--archive', self::ARCHIVE, '--actor', 'admin']];
        yield 'adopt' => ['adopt', ['--archive', self::ARCHIVE, '--domain', 'example.test', '--confirm', 'example.test'], ['archive-adopt', '--archive', self::ARCHIVE, '--domain', 'example.test', '--confirm', 'example.test', '--actor', 'admin']];
        yield 'adopt from another account' => ['adopt', ['--archive', self::ARCHIVE, '--domain', 'example.test', '--confirm', 'example.test', '--other-account-ok', '--confirm-account', 'cust0'], ['archive-adopt', '--archive', self::ARCHIVE, '--domain', 'example.test', '--confirm', 'example.test', '--actor', 'admin', '--other-account-ok', '--confirm-account', 'cust0']];
        yield 'purge dry run' => ['purge-dry-run', ['--archive', self::ARCHIVE], ['archive-purge', '--archive', self::ARCHIVE, '--dry-run']];
        yield 'purge' => ['purge', ['--archive', self::ARCHIVE, '--confirm', 'old.example.test'], ['archive-purge', '--archive', self::ARCHIVE, '--confirm', 'old.example.test', '--actor', 'admin']];
        yield 'purge with a live name' => ['purge', ['--archive', self::ARCHIVE, '--confirm', 'old.example.test', '--live-name-ok'], ['archive-purge', '--archive', self::ARCHIVE, '--confirm', 'old.example.test', '--actor', 'admin', '--live-name-ok']];
        yield 'restore into a mailbox' => ['restore-into', ['--archive', self::ARCHIVE, '--from', '4', '--into', 'bob@example.test'], ['archive-restore', '--archive', self::ARCHIVE, '--from', '4', '--into', 'bob@example.test']];
        yield 'restore into a mailbox of another account over its quota' => ['restore-into', ['--archive', self::ARCHIVE, '--from', '4', '--into', 'bob@example.test', '--ignore-quota', '--other-account-ok', '--confirm-account', 'cust0'], ['archive-restore', '--archive', self::ARCHIVE, '--from', '4', '--into', 'bob@example.test', '--ignore-quota', '--other-account-ok', '--confirm-account', 'cust0']];
        yield 'acknowledge' => ['ack', ['--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"read back by hand"'], ['archive-ack', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--actor', 'admin']];
        yield 'acknowledge with the reason first' => ['ack', ['--reason', '"gepr\\u00fcft"', '--archive', self::ARCHIVE, '--alarm', self::ALARM], ['archive-ack', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--actor', 'admin']];
    }

    /**
     * @dataProvider kinds
     * @param list<string> $flags
     * @param list<string> $cli
     */
    public function testEveryKindRunsOneAllowedCoreCommand(string $kind, array $flags, array $cli): void
    {
        $args = array_merge([self::ID, $kind, 'example.test', 'admin'], $flags);
        $job = ArchiveJob::parseArgs($args);

        self::assertSame('run', $job['mode']);
        self::assertSame($cli, $job['cli']);
        self::assertSame(array_merge([Paths::RELICAL_BIN, '-config', Paths::CONFIG], $cli), Command::parse($cli)->argv(), 'the allow-list accepts it as it is');
        self::assertSame($args, Command::scriptArgs('archive-job.php', $args));
        self::assertSame('check', ArchiveJob::parseArgs(array_merge([ArchiveJob::CHECK_FLAG], $args))['mode']);
    }

    public function testEveryKindIsTested(): void
    {
        $tested = array_unique(array_map(static fn (array $case): string => $case[0], iterator_to_array(self::kinds())));
        sort($tested);
        $kinds = array_keys(ArchiveJob::KINDS);
        sort($kinds);
        self::assertSame($kinds, $tested);
    }

    public function testEveryKindIsAnAllowedCoreCommandWithItsOwnFlags(): void
    {
        foreach (ArchiveJob::KINDS as $kind => $spec) {
            self::assertArrayHasKey($spec['command'], Command::COMMANDS, $kind);
            self::assertStringStartsWith('archive', $spec['command'], $kind);
            foreach (array_merge($spec['flags'], $spec['fixed']) as $flag) {
                self::assertContains($flag, Command::COMMANDS[$spec['command']], $kind . ' --' . $flag);
            }
            self::assertNotContains('due', array_merge($spec['flags'], $spec['fixed']), $kind . ': the hourly run is never a panel job');
            self::assertNotContains('actor', $spec['flags'], $kind . ': the actor is the person acting, never a flag the caller sets');
            self::assertSame($spec['actor'], in_array('actor', Command::COMMANDS[$spec['command']], true) && !in_array('dry-run', $spec['fixed'], true), $kind);
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function refusedJobs(): iterable
    {
        yield 'nothing' => [[]];
        yield 'no flags for a kind that needs them' => [[self::ID, 'archive', 'example.test', 'admin']];
        yield 'an unknown kind' => [[self::ID, 'backup', 'example.test', 'admin', '--subscription', 'example.test']];
        yield 'a core command as a kind' => [[self::ID, 'archive-purge', 'example.test', 'admin', '--due']];
        yield 'the hourly run' => [[self::ID, 'archive', 'example.test', 'admin', '--due']];
        yield 'the daily purge' => [[self::ID, 'purge', 'example.test', 'admin', '--due']];
        yield 'archive by archive id' => [[self::ID, 'archive', 'example.test', 'admin', '--archive', self::ARCHIVE]];
        yield 'a dry run that is not dry' => [[self::ID, 'removal-dry-run', 'example.test', 'admin', '--domain', 'example.test', '--no-remove']];
        yield 'a dry run flag given' => [[self::ID, 'purge-dry-run', 'example.test', 'admin', '--archive', self::ARCHIVE, '--dry-run']];
        yield 'a dry run turned into a run' => [[self::ID, 'purge-dry-run', 'example.test', 'admin', '--archive', self::ARCHIVE, '--confirm', 'old.example.test']];
        yield 'an actor given' => [[self::ID, 'repair', 'example.test', 'admin', '--archive', self::ARCHIVE, '--actor', 'other']];
        yield 'an actor in a dry run' => [[self::ID, 'repair-dry-run', 'example.test', 'admin', '--archive', self::ARCHIVE, '--actor', 'admin']];
        yield 'a flag twice' => [[self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test', '--domain', 'other.example.test']];
        yield 'a flag without its value' => [[self::ID, 'archive', 'example.test', 'admin', '--domain']];
        yield 'an option as a value' => [[self::ID, 'archive', 'example.test', 'admin', '--domain', '-x']];
        yield 'a stray word' => [[self::ID, 'archive', 'example.test', 'admin', 'example.test']];
        yield 'a bad domain' => [[self::ID, 'archive', 'example.test', 'admin', '--domain', 'Example.test']];
        yield 'a confirmation of another domain' => [[self::ID, 'cleanup', 'example.test', 'admin', '--domain', 'example.test', '--plan', self::PLAN, '--confirm', 'other.example.test']];
        yield 'a clean-up without its plan' => [[self::ID, 'cleanup', 'example.test', 'admin', '--domain', 'example.test', '--confirm', 'example.test']];
        yield 'a clean-up mixing dry run and run' => [[self::ID, 'cleanup', 'example.test', 'admin', '--domain', 'example.test', '--before', '1730851200', '--plan', self::PLAN, '--confirm', 'example.test']];
        yield 'a rebuild of both' => [[self::ID, 'rebuild', 'example.test', 'admin', '--domain', 'example.test', '--archive', self::ARCHIVE]];
        yield 'a rebuild of nothing' => [[self::ID, 'rebuild', 'example.test', 'admin']];
        yield 'an adoption without its confirmation' => [[self::ID, 'adopt', 'example.test', 'admin', '--archive', self::ARCHIVE, '--domain', 'example.test']];
        yield 'an adoption from another account half confirmed' => [[self::ID, 'adopt', 'example.test', 'admin', '--archive', self::ARCHIVE, '--domain', 'example.test', '--confirm', 'example.test', '--other-account-ok']];
        yield 'a restore into a mailbox by domain' => [[self::ID, 'restore-into', 'example.test', 'admin', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test']];
        yield 'a restore into a mailbox without its target' => [[self::ID, 'restore-into', 'example.test', 'admin', '--archive', self::ARCHIVE, '--from', '4']];
        yield 'a restore into a mailbox of another account half confirmed' => [[self::ID, 'restore-into', 'example.test', 'admin', '--archive', self::ARCHIVE, '--from', '4', '--into', 'bob@example.test', '--confirm-account', 'cust0']];
        yield 'a restore into a mailbox of one folder' => [[self::ID, 'restore-into', 'example.test', 'admin', '--archive', self::ARCHIVE, '--from', '4', '--into', 'bob@example.test', '--folder-guid', 'e3b1c5d7f9a20416b8d0e2f4a6c8e0b2']];
        yield 'an acknowledgement without its alarm' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--reason', '"x"']];
        yield 'an acknowledgement without its reason' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM]];
        yield 'a reason for another kind' => [[self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test', '--reason', '"x"']];
        yield 'a reason twice' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"x"', '--reason', '"y"']];
        yield 'a reason without its value' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason']];
        yield 'a reason that is not JSON' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', 'checked']];
        yield 'a reason that is not a string' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '["x"]']];
        yield 'a reason with trailing input' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"x" "y"']];
        yield 'an empty reason' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '""']];
        yield 'a reason of blanks' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"   "']];
        yield 'a reason with a control character' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"a\\nb"']];
        yield 'a reason with a bidi override' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"a\\u202eb"']];
        yield 'a reason that is not UTF-8' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"\\ud800"']];
        yield 'a reason too long' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"' . str_repeat('x', ArchiveJob::REASON_MAX + 1) . '"']];
        yield 'a bad job id' => [['20261106091200-0123456789abcdef01234567', 'archive', 'example.test', 'admin', '--domain', 'example.test']];
        yield 'a job id as a path' => [['../j20261106T091200Z-3fa8c2', 'archive', 'example.test', 'admin', '--domain', 'example.test']];
        yield 'the server as subscription' => [[self::ID, 'archive', '_server', 'admin', '--domain', 'example.test']];
        yield 'a bad subscription' => [[self::ID, 'archive', '../x', 'admin', '--domain', 'example.test']];
        yield 'a bad actor' => [[self::ID, 'repair', 'example.test', '-admin', '--archive', self::ARCHIVE]];
        yield 'check twice' => [[ArchiveJob::CHECK_FLAG, ArchiveJob::CHECK_FLAG, self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test']];
        yield 'check after the id' => [[self::ID, ArchiveJob::CHECK_FLAG, 'archive', 'example.test', 'admin', '--domain', 'example.test']];
        yield 'result without an id' => [[ArchiveJob::RESULT_FLAG]];
        yield 'result of two' => [[ArchiveJob::RESULT_FLAG, self::ID, self::ID]];
        yield 'result of a path' => [[ArchiveJob::RESULT_FLAG, '../../etc/shadow']];
        yield 'result with check' => [[ArchiveJob::CHECK_FLAG, ArchiveJob::RESULT_FLAG, self::ID]];
    }

    /**
     * @dataProvider refusedJobs
     * @param list<string> $args
     */
    public function testJobsOutsideTheAllowListAreRefused(array $args): void
    {
        foreach ([static fn () => ArchiveJob::parseArgs($args), static fn () => Command::scriptArgs('archive-job.php', $args), static fn () => Command::rootArgv('archive-job.php', $args)] as $call) {
            try {
                $call();
                self::fail('accepted: ' . implode(' ', $args));
            } catch (InvalidArgumentException $e) {
                self::assertDoesNotMatchRegularExpression('/[^\x20-\x7e]/', $e->getMessage());
            }
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function jobsWithNonASCII(): iterable
    {
        yield 'the job id' => [['j20261106T091200Z-3fa8c２', 'archive', 'example.test', 'admin', '--domain', 'example.test']];
        yield 'the kind' => [[self::ID, 'archivé', 'example.test', 'admin', '--domain', 'example.test']];
        yield 'the subscription' => [[self::ID, 'archive', 'exämple.test', 'admin', '--domain', 'example.test']];
        yield 'the actor' => [[self::ID, 'repair', 'example.test', 'ädmin', '--archive', self::ARCHIVE]];
        yield 'the domain' => [[self::ID, 'archive', 'example.test', 'admin', '--domain', 'bücher.example.test']];
        yield 'the confirmation' => [[self::ID, 'purge', 'example.test', 'admin', '--archive', self::ARCHIVE, '--confirm', 'öld.example.test']];
        yield 'a flag' => [[self::ID, 'archive', 'example.test', 'admin', '--dömain', 'example.test']];
        yield 'the reason' => [[self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"geprüft"']];
    }

    /**
     * The ASCII rule of archive-job.php: every argument is an identifier
     * with an ASCII pattern, refused raw and refused encoded (the script
     * does not decode RootArgs, so an encoded value starts with "-").
     *
     * @dataProvider jobsWithNonASCII
     * @param list<string> $args
     */
    public function testNonASCIIIsRefusedRawAndEncoded(array $args): void
    {
        self::assertNotSame($args, RootArgs::encode($args));
        foreach ([$args, RootArgs::encode($args)] as $sent) {
            try {
                Command::scriptArgs('archive-job.php', $sent);
                self::fail('accepted: ' . implode(' ', $sent));
            } catch (InvalidArgumentException $e) {
                self::assertDoesNotMatchRegularExpression('/[^\x20-\x7e]/', $e->getMessage());
            }
        }
    }

    public function testAJobIdCarriesItsStartTime(): void
    {
        $id = ArchiveJob::newId(self::NOW, "\x3f\xa8\xc2");
        self::assertSame(self::ID, $id);
        self::assertSame(self::NOW, ArchiveJob::startedAt($id));
        self::assertNull(ArchiveJob::startedAt('j20261306T091200Z-3fa8c2'), 'month 13');
        self::assertNull(ArchiveJob::startedAt('x'));
        $this->expectException(InvalidArgumentException::class);
        ArchiveJob::newId(self::NOW, 'ab');
    }

    public function testTheRecordHasTheFieldsOfTheDesign(): void
    {
        $record = ArchiveJob::running(ArchiveJob::parseArgs([self::ID, 'cleanup-dry-run', 'example.test', 'admin', '--domain', 'example.test', '--before', '1730851200']), self::NOW);

        self::assertSame(['id', 'kind', 'subscription', 'domain', 'archive', 'args', 'state', 'started', 'finished', 'result', 'error', 'warning', 'by', 'by_admin', 'pid'], array_keys($record));
        self::assertFalse($record['by_admin'], 'a job counts as a customer\'s unless archive-job.php found an administrator');
        self::assertTrue(ArchiveJob::running(['admin' => true] + ArchiveJob::parseArgs([self::ID, 'cleanup-dry-run', 'example.test', 'admin', '--domain', 'example.test', '--before', '1730851200']), self::NOW)['by_admin']);
        self::assertSame('cleanup-dry-run', $record['kind']);
        self::assertSame('example.test', $record['domain']);
        self::assertNull($record['archive']);
        self::assertSame(['archive-cleanup', '--domain', 'example.test', '--before', '1730851200', '--dry-run'], $record['args']);
        self::assertSame('2026-11-06T09:12:00+00:00', $record['started']);
        self::assertSame('admin', $record['by']);

        $purge = ArchiveJob::running(ArchiveJob::parseArgs([self::ID, 'purge-dry-run', 'old.example.test', 'admin', '--archive', self::ARCHIVE]), self::NOW);
        self::assertNull($purge['domain']);
        self::assertSame(self::ARCHIVE, $purge['archive']);
    }

    public function testTheOutcomeIsTheCoresAnswer(): void
    {
        $record = ArchiveJob::running(ArchiveJob::parseArgs([self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test']), self::NOW);
        $ok = '[{"subscription": "example.test", "unit": "archive", "ok": true, "error": ""}]';

        $done = ArchiveJob::finished($record, 0, $ok, '', false, self::NOW + 60);
        self::assertSame('done', $done['state']);
        self::assertSame('', $done['error']);
        self::assertTrue($done['result'][0]['ok']);

        $failedResult = ArchiveJob::finished($record, 1, '[{"ok": true, "error": ""}, {"ok": false, "error": "the destination did not answer"}]', '', false, self::NOW);
        self::assertSame(['failed', 'the destination did not answer'], [$failedResult['state'], $failedResult['error']]);
        $failedError = ArchiveJob::finished($record, 1, '{"error": "not implemented in this build"}', '', false, self::NOW);
        self::assertSame('not implemented in this build', $failedError['error']);
        self::assertSame(ArchiveJob::INTERRUPTED, ArchiveJob::finished($record, 4, '', '', false, self::NOW)['error']);
        self::assertSame(ArchiveJob::TIMED_OUT, ArchiveJob::finished($record, -1, $ok, '', true, self::NOW)['error']);
        self::assertSame('panic: x', ArchiveJob::finished($record, 2, '', "first\npanic: x\n", false, self::NOW)['error']);
        self::assertSame('exit 1', ArchiveJob::finished($record, 1, '', '', false, self::NOW)['error']);
        self::assertSame('failed', ArchiveJob::finished($record, 0, 'not json', '', false, self::NOW)['state'], 'exit 0 without an answer is no success');
    }

    /**
     * A fake core: answers by command, records every call.
     *
     * @param array<string, array{code: int, stdout: string, stderr?: string, timed_out?: bool}> $answers by core command
     * @param list<list<string>> $calls
     */
    private static function core(array $answers, array &$calls, int $pid = 4242): callable
    {
        return static function (array $cli, float $timeout, ?callable $started) use ($answers, &$calls, $pid): array {
            $calls[] = $cli;
            if ($started !== null) {
                $started($pid);
            }
            $answer = $answers[$cli[0]] ?? ['code' => 1, 'stdout' => '{"error": "not implemented in this build"}'];

            return ['code' => $answer['code'], 'stdout' => $answer['stdout'], 'stderr' => $answer['stderr'] ?? '', 'timed_out' => $answer['timed_out'] ?? false];
        };
    }

    private static function status(string $subscription = 'example.test', string $archive = self::ARCHIVE): array
    {
        return ['code' => 0, 'stdout' => json_encode(['archive' => $archive, 'domain' => ['id' => '17', 'name' => 'example.test', 'guid' => 'x'], 'subscription' => ['id' => '17', 'name' => $subscription], 'state' => 'active'])];
    }

    /** @return array{JobStore, RestoreStore} */
    private function stores(): array
    {
        return [new JobStore($this->dir . '/jobs'), new RestoreStore($this->dir . '/restores')];
    }

    private static function clock(): callable
    {
        return static fn (): int => self::NOW;
    }

    public function testAJobRunsItsCommandAndLeavesItsRecord(): void
    {
        [$jobs, $cache] = $this->stores();
        $cache->ensure();
        $cache->cache('example.test', 'archive-status', '{}', self::NOW, 'example.test');
        $cache->cache('example.test', 'snapshots', '[]', self::NOW);
        $cache->cache(Paths::SERVER_REPO, 'archive-list', '[]', self::NOW);
        $cache->cache('other.example.test', 'archive-status', '{}', self::NOW, 'other.example.test');
        $calls = [];
        $seenWhileRunning = null;
        $core = self::core(['archive-status' => self::status(), 'archive' => ['code' => 0, 'stdout' => '[{"ok": true, "error": ""}]']], $calls);
        $watch = static function (array $cli, float $timeout, ?callable $started) use ($core, $jobs, &$seenWhileRunning): array {
            $answer = $core($cli, $timeout, $started);
            if ($cli[0] === 'archive') {
                $seenWhileRunning = [$jobs->read(self::ID), $jobs->isRunning('example.test'), $timeout];
            }
            return $answer;
        };

        $job = ArchiveJob::parseArgs([self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test']);
        $record = ArchiveJob::execute($jobs, $cache, $job, $watch, self::clock());

        self::assertSame([['archive-status', '--domain', 'example.test'], ['archive', '--domain', 'example.test']], $calls, 'the core is asked which archive, then runs the job');
        self::assertSame('done', $record['state']);
        self::assertSame(self::ARCHIVE, $record['archive']);
        self::assertSame(4242, $record['pid']);
        self::assertSame($record, $jobs->read(self::ID), 'the record is on disk, whoever looks');
        self::assertSame('running', $seenWhileRunning[0]['state'], 'written before the core ran');
        self::assertSame(4242, $seenWhileRunning[0]['pid']);
        self::assertSame(self::ARCHIVE, $seenWhileRunning[0]['archive']);
        self::assertTrue($seenWhileRunning[1], 'under the job lock');
        self::assertSame(ArchiveJob::JOB_TIMEOUT, $seenWhileRunning[2]);
        self::assertFalse($jobs->isRunning('example.test'), 'the lock is let go');

        self::assertNull($cache->cached('example.test', 'archive-status', self::NOW, 'example.test'), 'the subscription\'s archive answers are forgotten');
        self::assertNull($cache->cached('example.test', 'snapshots', self::NOW));
        self::assertNull($cache->cached(Paths::SERVER_REPO, 'archive-list', self::NOW), 'and the held list');
        self::assertSame('{}', $cache->cached('other.example.test', 'archive-status', self::NOW, 'other.example.test'), 'another subscription keeps its answers');
    }

    public function testASecondJobOfTheSubscriptionIsRefusedAndRunsNothing(): void
    {
        [$jobs, $cache] = $this->stores();
        $jobs->ensure();
        $held = $jobs->lock('example.test');
        self::assertNotNull($held);
        $calls = [];
        try {
            $record = ArchiveJob::execute($jobs, $cache, ArchiveJob::parseArgs([self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test']), self::core([], $calls), self::clock());
            self::assertSame(['failed', ArchiveJob::BUSY], [$record['state'], $record['error']]);
            self::assertSame([], $calls);
            self::assertSame('failed', $jobs->read(self::ID)['state']);
            self::assertSame(ArchiveJob::BUSY, ArchiveJob::check($jobs, ArchiveJob::parseArgs(['j20261106T091200Z-000001', 'archive', 'example.test', 'admin', '--domain', 'example.test']), self::NOW));

            $other = ArchiveJob::execute($jobs, $cache, ArchiveJob::parseArgs(['j20261106T091200Z-000002', 'archive', 'other.example.test', 'admin', '--domain', 'other.example.test']), self::core(['archive' => ['code' => 0, 'stdout' => '[]']], $calls), self::clock());
            self::assertSame('done', $other['state'], 'another subscription is not held up');
        } finally {
            JobStore::unlock($held);
        }
    }

    public function testAJobIdIsRunOnce(): void
    {
        [$jobs, $cache] = $this->stores();
        $calls = [];
        $job = ArchiveJob::parseArgs([self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test']);
        ArchiveJob::execute($jobs, $cache, $job, self::core(['archive' => ['code' => 0, 'stdout' => '[]']], $calls), self::clock());
        $before = $jobs->read(self::ID);

        self::assertSame('a job with this id exists already', ArchiveJob::check($jobs, $job, self::NOW));
        try {
            ArchiveJob::execute($jobs, $cache, $job, self::core([], $calls), self::clock());
            self::fail('ran twice');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('exists already', $e->getMessage());
        }
        self::assertSame($before, $jobs->read(self::ID));
    }

    public function testACheckAcceptsAFreeSubscription(): void
    {
        [$jobs] = $this->stores();
        $jobs->ensure();
        self::assertNull(ArchiveJob::check($jobs, ArchiveJob::parseArgs([self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test']), self::NOW));
        self::assertFalse($jobs->exists(self::ID), 'a check writes no record');
    }

    /** A removal dry run's record, started $ago seconds before NOW. */
    private static function dryRun(int $n, int $ago, array $extra = []): array
    {
        $job = ArchiveJob::parseArgs([sprintf('j20261106T091200Z-%06d', $n), 'removal-dry-run', 'example.test', 'cust1', '--domain', 'example.test']);

        return array_replace(ArchiveJob::running($job, self::NOW - $ago), ['state' => 'done', 'finished' => gmdate(DATE_ATOM, self::NOW - $ago + 60)], $extra);
    }

    /**
     * Plan 5.9: customers start at most six removal dry runs per
     * subscription per hour. Refusals before the job ran do not count;
     * administrators are exempt.
     */
    public function testCustomersStartSixRemovalDryRunsAnHour(): void
    {
        $records = [];
        for ($n = 1; $n <= 5; $n++) {
            $records[] = self::dryRun($n, 600 * $n);           // 10 to 50 minutes ago
        }
        $records[] = self::dryRun(6, 3600);                      // an hour ago: out
        $records[] = self::dryRun(7, 60, ['by_admin' => true]);  // an administrator's: out
        $records[] = self::dryRun(8, 60, ['state' => 'failed', 'error' => ArchiveJob::BUSY]);
        $records[] = self::dryRun(9, 60, ['state' => 'failed', 'error' => ArchiveJob::TOO_MANY_DRY_RUNS]);
        $records[] = self::dryRun(10, 60, ['subscription' => 'other.example.test']);
        $records[] = self::dryRun(11, 60, ['kind' => 'archive']);
        $records[] = self::dryRun(12, -60);                      // in the future: out
        $records[] = self::dryRun(13, 60, ['started' => 'not a date']);
        self::assertSame(5, ArchiveJob::recentCustomerDryRuns($records, 'example.test', self::NOW));

        $next = ArchiveJob::parseArgs([self::ID, 'removal-dry-run', 'example.test', 'cust1', '--domain', 'example.test']);
        self::assertNull(ArchiveJob::rateRefusal($records, $next, self::NOW), 'the sixth runs');
        $records[] = self::dryRun(14, 120, ['state' => 'failed', 'error' => 'the archive is locked']); // ran and failed: counts
        self::assertSame(6, ArchiveJob::recentCustomerDryRuns($records, 'example.test', self::NOW));
        self::assertSame(ArchiveJob::TOO_MANY_DRY_RUNS, ArchiveJob::rateRefusal($records, $next, self::NOW), 'the seventh is refused');
        self::assertNull(ArchiveJob::rateRefusal($records, ['admin' => true] + $next, self::NOW), 'administrators are exempt');
        self::assertNull(ArchiveJob::rateRefusal($records, ArchiveJob::parseArgs([self::ID, 'removal-dry-run', 'other.example.test', 'cust2', '--domain', 'other.example.test']), self::NOW), 'per subscription');
        self::assertNull(ArchiveJob::rateRefusal($records, ArchiveJob::parseArgs([self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test']), self::NOW), 'only the removal dry run is counted');
        self::assertNull(ArchiveJob::rateRefusal($records, $next, self::NOW + 1200), 'twenty minutes later two have left the hour');
    }

    public function testTheSeventhDryRunIsRefusedAsRootAndByTheCheck(): void
    {
        [$jobs, $cache] = $this->stores();
        $jobs->ensure();
        for ($n = 1; $n <= 6; $n++) {
            $jobs->create(self::dryRun($n, 300 * $n));
        }
        $calls = [];
        $job = ArchiveJob::parseArgs([self::ID, 'removal-dry-run', 'example.test', 'cust1', '--domain', 'example.test']);

        self::assertSame(ArchiveJob::TOO_MANY_DRY_RUNS, ArchiveJob::check($jobs, $job, self::NOW), 'the screens are told before the job is detached');
        $record = ArchiveJob::execute($jobs, $cache, $job, self::core([], $calls), self::clock());
        self::assertSame(['failed', ArchiveJob::TOO_MANY_DRY_RUNS], [$record['state'], $record['error']]);
        self::assertSame([], $calls, 'the core ran nothing');
        self::assertSame($record, $jobs->read(self::ID));
        self::assertFalse($jobs->isRunning('example.test'), 'the lock is let go');
        self::assertSame(ArchiveJob::TOO_MANY_DRY_RUNS, ArchiveJob::startError(['code' => 1, 'data' => ['error' => ArchiveJob::TOO_MANY_DRY_RUNS], 'stdout' => '', 'stderr' => '', 'timed_out' => false], false), 'a customer reads why');
        self::assertSame(ArchiveJob::TOO_MANY_DRY_RUNS, ArchiveJob::view(['found' => true, 'record' => $record, 'waiting' => false], 'example.test', self::ID, self::NOW, '', false)['error']);

        $admin = ['admin' => true] + ArchiveJob::parseArgs(['j20261106T091200Z-000100', 'removal-dry-run', 'example.test', 'admin', '--domain', 'example.test']);
        self::assertNull(ArchiveJob::check($jobs, $admin, self::NOW));
        $done = ArchiveJob::execute($jobs, $cache, $admin, self::core(['archive' => ['code' => 0, 'stdout' => '[]']], $calls), self::clock());
        self::assertSame('done', $done['state'], 'an administrator is exempt');
        self::assertTrue($done['by_admin']);
    }

    public function testTheScriptAsksWhetherTheStarterIsAnAdministratorAsRoot(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/archive-job.php');
        $root = strpos($source, "ScriptIO::requireRoot('archive-job.php')");
        $admin = strpos($source, "\$job['admin'] = \$job['mode'] !== 'result' && SettingsPanel::fromPlesk()->isAdmin(\$job['by']);");
        $check = strpos($source, '$refusal = ArchiveJob::check($jobs, $job, time());');
        $execute = strpos($source, 'ArchiveJob::execute(');
        self::assertTrue(is_int($root) && is_int($admin) && is_int($check) && is_int($execute));
        self::assertTrue($root < $admin && $admin < $check && $check < $execute, 'the administrator is asked of Plesk as root, before the check and the run');
    }

    public function testAnArchiveRecordedUnderAnotherSubscriptionIsRefused(): void
    {
        [$jobs, $cache] = $this->stores();
        $calls = [];
        $job = ['admin' => true] + ArchiveJob::parseArgs([self::ID, 'purge', 'example.test', 'admin', '--archive', self::ARCHIVE, '--confirm', 'example.test']);
        $record = ArchiveJob::execute($jobs, $cache, $job, self::core(['archive-status' => self::status('other.example.test')], $calls), self::clock(), $this->audit());

        self::assertSame('failed', $record['state']);
        self::assertSame('the archive ' . self::ARCHIVE . ' is recorded under subscription other.example.test, not example.test; nothing was done', $record['error']);
        self::assertSame([['archive-status', '--archive', self::ARCHIVE]], $calls, 'the purge never ran');

        $calls = [];
        $other = ArchiveJob::execute($jobs, $cache, ArchiveJob::parseArgs(['j20261106T091200Z-000001', 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"x"']), self::core(['archive-status' => self::status('example.test', 'a0000000000000001')], $calls), self::clock(), $this->audit());
        self::assertSame('failed', $other['state'], 'an answer about another archive');
        self::assertCount(1, $calls);

        $calls = [];
        $odd = ArchiveJob::execute($jobs, $cache, ArchiveJob::parseArgs(['j20261106T091200Z-000002', 'archive', 'example.test', 'admin', '--domain', 'example.test']), self::core(['archive-status' => self::status("x\nInjected")], $calls), self::clock());
        self::assertSame('the archive ' . self::ARCHIVE . ' is recorded under another subscription, not example.test; nothing was done', $odd['error'], 'a name that is not a domain is not repeated');
    }

    public function testAJobRunsWhenTheCoreCannotSayWhichArchive(): void
    {
        [$jobs, $cache] = $this->stores();
        $calls = [];
        $record = ArchiveJob::execute($jobs, $cache, ArchiveJob::parseArgs([self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test']), self::core(['archive' => ['code' => 0, 'stdout' => '[]']], $calls), self::clock());

        self::assertSame('done', $record['state'], 'the first run of a domain has no archive yet');
        self::assertNull($record['archive']);
        self::assertCount(2, $calls);
    }

    public function testAnAdoptionRunsWithoutTheSubscriptionCheck(): void
    {
        [$jobs, $cache] = $this->stores();
        $calls = [];
        $record = ArchiveJob::execute($jobs, $cache, ['admin' => true] + ArchiveJob::parseArgs([self::ID, 'adopt', 'example.test', 'admin', '--archive', self::ARCHIVE, '--domain', 'example.test', '--confirm', 'example.test']), self::core(['archive-adopt' => ['code' => 0, 'stdout' => '{}']], $calls), self::clock(), $this->audit());

        self::assertSame([['archive-adopt', '--archive', self::ARCHIVE, '--domain', 'example.test', '--confirm', 'example.test', '--actor', 'admin']], $calls, 'the held archive belongs to its old subscription');
        self::assertSame(self::ARCHIVE, $record['archive']);
        self::assertSame('done', $record['state']);
    }

    public function testACoreThatCannotStartFailsTheJob(): void
    {
        [$jobs, $cache] = $this->stores();
        $core = static function (array $cli): array {
            if ($cli[0] === 'archive-status') {
                return ['code' => 1, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
            }
            throw new RuntimeException('could not start /usr/local/lib/relical/relical');
        };
        $record = ArchiveJob::execute($jobs, $cache, ArchiveJob::parseArgs([self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test']), $core, self::clock());

        self::assertSame(['failed', 'could not start /usr/local/lib/relical/relical'], [$record['state'], $record['error']]);
        self::assertSame($record, $jobs->read(self::ID));
        self::assertFalse($jobs->isRunning('example.test'));
    }

    public function testTheResultOfAJobWhoseProcessDiedSaysItStopped(): void
    {
        [$jobs] = $this->stores();
        $jobs->ensure();
        self::assertSame(['found' => false], ArchiveJob::result($jobs, self::ID, self::NOW));

        $record = ArchiveJob::running(ArchiveJob::parseArgs([self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test']), self::NOW);
        $jobs->create($record);
        $answer = ArchiveJob::result($jobs, self::ID, self::NOW + 10, $this->dir);
        self::assertTrue($answer['found']);
        self::assertSame(['failed', ArchiveJob::STOPPED], [$answer['record']['state'], $answer['record']['error']]);
        self::assertSame('running', $jobs->read(self::ID)['state'], 'reported, not rewritten');

        $lock = $jobs->lock('example.test');
        try {
            $answer = ArchiveJob::result($jobs, self::ID, self::NOW + 10, $this->dir);
            self::assertSame('running', $answer['record']['state']);
            self::assertFalse($answer['waiting']);
        } finally {
            JobStore::unlock($lock);
        }
    }

    public function testTheResultSaysWhenTheJobWaitsForTheArchive(): void
    {
        $archives = $this->dir . '/archive';
        mkdir($archives . '/' . self::ARCHIVE, 0700, true);
        $runLock = $archives . '/' . self::ARCHIVE . '/run.lock';
        $jobs = new JobStore($this->dir . '/jobs');
        $jobs->ensure();
        $record = ArchiveJob::running(ArchiveJob::parseArgs([self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test']), self::NOW);
        $record['archive'] = self::ARCHIVE;
        $jobs->create($record);

        $jobLock = $jobs->lock('example.test');
        $hourly = fopen($runLock, 'c');
        self::assertIsResource($hourly);
        try {
            flock($hourly, LOCK_EX);
            $record['pid'] = getmypid() + 1;
            $jobs->write($record);
            $answer = ArchiveJob::result($jobs, self::ID, self::NOW, $archives);
            self::assertTrue($answer['waiting']);
            $view = ArchiveJob::view($answer, 'example.test', self::ID, self::NOW, '', false);
            self::assertSame(['waiting', ArchiveJob::WAITING, true], [$view['state'], $view['error'], $view['refresh']]);
        } finally {
            fclose($hourly);
            JobStore::unlock($jobLock);
            unlink($runLock);
            rmdir($archives . '/' . self::ARCHIVE);
            rmdir($archives);
        }
    }

    public function testTheStatusPage(): void
    {
        $record = ArchiveJob::running(ArchiveJob::parseArgs([self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test']), self::NOW);
        $found = static fn (array $r, bool $waiting = false): array => ['found' => true, 'record' => $r, 'waiting' => $waiting];

        $starting = ArchiveJob::view(['found' => false], 'example.test', self::ID, self::NOW + 5, '', false);
        self::assertSame(['starting', true], [$starting['state'], $starting['refresh']]);

        $late = ArchiveJob::view(['found' => false], null, self::ID, self::NOW + 60, 'mod_wrapper: refused', true);
        self::assertSame(['not-started', ArchiveJob::NOT_STARTED . ': mod_wrapper: refused', false], [$late['state'], $late['error'], $late['refresh']]);
        self::assertSame(ArchiveJob::NOT_STARTED . '.', ArchiveJob::view(['found' => false], null, self::ID, self::NOW + 60, '', true)['error']);
        self::assertSame(ArchiveJob::CANNOT_START, ArchiveJob::view(['found' => false], 'example.test', self::ID, self::NOW + 60, 'mod_wrapper: refused', false)['error'], 'a customer reads no server words');
        self::assertSame('missing', ArchiveJob::view(null, null, self::ID, self::NOW + 5, '', true)['state'], 'no answer is not a start');
        self::assertSame('missing', ArchiveJob::view(['found' => false], null, 'x', self::NOW, '', true)['state']);

        $running = ArchiveJob::view($found($record), 'example.test', self::ID, self::NOW, '', false);
        self::assertSame(['running', 'archive', 'example.test', true], [$running['state'], $running['kind'], $running['domain'], $running['refresh']]);
        self::assertSame('waiting', ArchiveJob::view($found($record, true), null, self::ID, self::NOW, '', true)['state']);

        self::assertSame('missing', ArchiveJob::view($found($record), 'other.example.test', self::ID, self::NOW, '', false)['state'], 'another subscription\'s job');
        self::assertSame('running', ArchiveJob::view($found($record), null, self::ID, self::NOW, '', true)['state'], 'an administrator sees every job');
        self::assertSame('missing', ArchiveJob::view($found($record), null, 'j20261106T091200Z-000001', self::NOW, '', true)['state'], 'the record of another job');

        $done = ArchiveJob::finished($record, 0, '[{"ok": true}]', '', false, self::NOW);
        $view = ArchiveJob::view($found($done), 'example.test', self::ID, self::NOW, '', false);
        self::assertSame(['done', [['ok' => true]], false], [$view['state'], $view['result'], $view['refresh']]);

        $failed = ArchiveJob::finished($record, 1, '{"error": "repository /srv/x is locked by host.example.test"}', '', false, self::NOW);
        self::assertSame('repository /srv/x is locked by host.example.test', ArchiveJob::view($found($failed), null, self::ID, self::NOW, '', true)['error']);
        self::assertSame(ArchiveJob::FAILED, ArchiveJob::view($found($failed), 'example.test', self::ID, self::NOW, '', false)['error'], 'a customer reads a plain sentence');
        self::assertIsArray($failed['result'] ?? null, 'the failed record carries the core\'s answer');
        self::assertSame($failed['result'], ArchiveJob::view($found($failed), null, self::ID, self::NOW, '', true)['result'], 'an administrator sees the core\'s answer');
        self::assertNull(ArchiveJob::view($found($failed), 'example.test', self::ID, self::NOW, '', false)['result'], 'a customer never sees a failed job\'s raw result');
        self::assertSame(ArchiveJob::BUSY, ArchiveJob::view($found(ArchiveJob::failed($record, ArchiveJob::BUSY, self::NOW)), 'example.test', self::ID, self::NOW, '', false)['error']);
    }

    public function testARefusedStartIsShownAtOnce(): void
    {
        $ok = ['code' => 0, 'data' => ['ok' => true], 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        self::assertNull(ArchiveJob::startError($ok, false));

        $refused = ['code' => 2, 'data' => ['error' => 'refused: --due is not allowed for a archive job'], 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        self::assertSame('The job was not started: refused: --due is not allowed for a archive job', ArchiveJob::startError($refused, true));
        self::assertSame(ArchiveJob::REFUSED_START, ArchiveJob::startError($refused, false));

        $wrapper = ['code' => 1, 'data' => null, 'stdout' => '', 'stderr' => "mod_wrapper: bad argument\n", 'timed_out' => false];
        self::assertSame('The job was not started: mod_wrapper: bad argument', ArchiveJob::startError($wrapper, true));

        $busy = ['code' => 1, 'data' => ['error' => ArchiveJob::BUSY], 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        self::assertSame(ArchiveJob::BUSY, ArchiveJob::startError($busy, false));

        $slow = ['code' => -1, 'data' => null, 'stdout' => '', 'stderr' => '', 'timed_out' => true];
        self::assertSame(ArchiveJob::CANNOT_START, ArchiveJob::startError($slow, false));
    }

    private function audit(): PanelAudit
    {
        return new PanelAudit($this->dir . '/panel/audit.jsonl', static fn (): string => '2026-11-06T09:12:00Z');
    }

    /** @return list<array<string, mixed>> */
    private function auditLines(): array
    {
        $path = $this->dir . '/panel/audit.jsonl';

        return is_file($path) ? array_map(static fn (string $l): array => json_decode($l, true), array_values(array_filter(explode("\n", (string) file_get_contents($path)), 'strlen'))) : [];
    }

    /**
     * The reason of an acknowledgement travels as one JSON string, which
     * is printable ASCII however the reason is written, so the script
     * still takes no raw free text and decodes no RootArgs.
     */
    public function testTheReasonOfAnAcknowledgementIsAnASCIIJSONString(): void
    {
        self::assertSame('"gepr\\u00fcft \\u2013 ok"', ArchiveJob::reasonArg("geprüft – ok"));
        self::assertSame('"a \\"quoted\\" one"', ArchiveJob::reasonArg('a "quoted" one'));
        $job = ArchiveJob::parseArgs([self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', ArchiveJob::reasonArg('  geprüft  ')]);
        self::assertSame('geprüft', $job['reason'], 'trimmed');
        self::assertNull(ArchiveJob::parseArgs([self::ID, 'archive', 'example.test', 'admin', '--domain', 'example.test'])['reason']);
        foreach (['', '   ', "a\nb", str_repeat('x', ArchiveJob::REASON_MAX + 1), "\xff"] as $bad) {
            try {
                ArchiveJob::reasonArg($bad);
                self::fail('accepted: ' . bin2hex($bad));
            } catch (InvalidArgumentException $e) {
                self::assertDoesNotMatchRegularExpression('/[^\x20-\x7e]/', $e->getMessage());
            }
        }
        self::assertSame(ArchiveJob::REASON_MAX, mb_strlen(ArchiveJob::parseArgs([self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', ArchiveJob::reasonArg(str_repeat('ü', ArchiveJob::REASON_MAX))])['reason']));
    }

    public function testAnAcknowledgementWritesItsReasonToThePanelAudit(): void
    {
        [$jobs, $cache] = $this->stores();
        $calls = [];
        $job = ArchiveJob::parseArgs([self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', ArchiveJob::reasonArg('checked by hand: the disk was replaced')]);
        $record = ArchiveJob::execute($jobs, $cache, $job, self::core(['archive-status' => self::status(), 'archive-ack' => ['code' => 0, 'stdout' => '{"archive": "' . self::ARCHIVE . '", "alarm": "' . self::ALARM . '"}']], $calls), self::clock(), $this->audit());

        self::assertSame('done', $record['state']);
        self::assertSame(['archive-ack', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--actor', 'admin'], $calls[1], 'the reason is not the core\'s');
        self::assertSame([[
            'time' => '2026-11-06T09:12:00Z', 'actor' => 'admin', 'kind' => 'archive-ack',
            'subscription' => ['id' => null, 'name' => 'example.test'], 'domain' => null,
            'before' => null, 'after' => ['archive' => self::ARCHIVE, 'alarm' => self::ALARM, 'reason' => 'checked by hand: the disk was replaced'],
            'request' => self::ID, 'source_address' => null, 'result' => 'ok',
        ]], $this->auditLines());

        $failed = ArchiveJob::execute($jobs, $cache, ArchiveJob::parseArgs(['j20261106T091200Z-000001', 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"again"']), self::core(['archive-status' => self::status(), 'archive-ack' => ['code' => 1, 'stdout' => '{"error": "no such alarm"}']], $calls), self::clock(), $this->audit());
        self::assertSame('failed', $failed['state']);
        self::assertSame('failed: no such alarm', $this->auditLines()[1]['result'], 'a refused acknowledgement is audited too');
    }

    public function testAnAcknowledgementThatCannotBeAuditedRunsNothing(): void
    {
        [$jobs, $cache] = $this->stores();
        mkdir($this->dir . '/panel/audit.jsonl', 0700, true);
        $calls = [];
        $job = ArchiveJob::parseArgs([self::ID, 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"x"']);
        try {
            $record = ArchiveJob::execute($jobs, $cache, $job, self::core(['archive-status' => self::status(), 'archive-ack' => ['code' => 0, 'stdout' => '{}']], $calls), self::clock(), $this->audit());
        } finally {
            rmdir($this->dir . '/panel/audit.jsonl');
            rmdir($this->dir . '/panel');
        }

        self::assertSame('failed', $record['state']);
        self::assertStringStartsWith('the acknowledgement could not be audited, so it was not made: ', $record['error']);
        self::assertSame([['archive-status', '--archive', self::ARCHIVE]], $calls, 'archive-ack never ran');

        $calls = [];
        $without = ArchiveJob::execute($jobs, $cache, ArchiveJob::parseArgs(['j20261106T091200Z-000001', 'ack', 'example.test', 'admin', '--archive', self::ARCHIVE, '--alarm', self::ALARM, '--reason', '"x"']), self::core(['archive-ack' => ['code' => 0, 'stdout' => '{}']], $calls), self::clock());
        self::assertSame('failed', $without['state'], 'nor without an audit');
        self::assertNotContains('archive-ack', array_column($calls, 0));
    }

    public function testTheScriptTakesNoFreeTextAndChecksBeforeItBecomesRoot(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/archive-job.php');
        self::assertStringNotContainsString('RootArgs::decode', $source);
        self::assertStringContainsString("Command::scriptArgs('archive-job.php', array_slice(\$argv, 1))", $source);
        self::assertLessThan(
            strpos($source, "ScriptIO::requireRoot('archive-job.php')"),
            strpos($source, 'ArchiveJob::parseArgs($args)'),
            'the job id and the kind are checked before and again as root'
        );
        self::assertStringContainsString('Command::parse($cli)->argv()', $source, 'the core argv comes from the allow-list');
        self::assertStringContainsString('PanelAudit::fromPlesk()', $source, 'an acknowledgement is audited');
    }

    public function testARestoreIntoAMailboxRunsWithoutTheSubscriptionCheck(): void
    {
        [$jobs, $cache] = $this->stores();
        $calls = [];
        $job = ['admin' => true] + ArchiveJob::parseArgs([self::ID, 'restore-into', 'example.test', 'admin', '--archive', self::ARCHIVE, '--from', '4', '--into', 'bob@example.test']);
        $record = ArchiveJob::execute($jobs, $cache, $job, self::core(['archive-status' => self::status('old.example.test'), 'archive-restore' => ['code' => 0, 'stdout' => '{"archive": "' . self::ARCHIVE . '", "messages": 3}']], $calls), self::clock(), $this->audit());

        self::assertSame([['archive-restore', '--archive', self::ARCHIVE, '--from', '4', '--into', 'bob@example.test']], $calls, 'the held archive belongs to its old subscription, the job to the target\'s');
        self::assertSame('done', $record['state']);
        self::assertSame(self::ARCHIVE, $record['archive']);
    }

    public function testTheAdministratorsArchiveJobsAreRefusedToCustomers(): void
    {
        [$jobs, $cache] = $this->stores();
        $jobs->ensure();
        foreach ([
            ['adopt', '--archive', self::ARCHIVE, '--domain', 'example.test', '--confirm', 'example.test'],
            ['restore-into', '--archive', self::ARCHIVE, '--from', '4', '--into', 'bob@example.test'],
            ['purge', '--archive', self::ARCHIVE, '--confirm', 'old.example.test'],
            ['purge-dry-run', '--archive', self::ARCHIVE],
            ['cleanup', '--domain', 'example.test', '--plan', self::PLAN, '--confirm', 'example.test'],
            ['cleanup-dry-run', '--domain', 'example.test', '--before', '1730851200'],
        ] as $n => $flags) {
            $kind = array_shift($flags);
            $id = sprintf('j20261106T091200Z-0000%02d', $n);
            $job = ArchiveJob::parseArgs(array_merge([$id, $kind, 'example.test', 'cust1'], $flags));
            self::assertContains($kind, ArchiveJob::ADMIN_KINDS);
            self::assertSame(ArchiveJob::ADMIN_ONLY, ArchiveJob::check($jobs, $job + ['admin' => false], self::NOW), $kind);
            self::assertNull(ArchiveJob::check($jobs, ['admin' => true] + $job, self::NOW), $kind);
            $calls = [];
            $record = ArchiveJob::execute($jobs, $cache, $job, self::core([], $calls), self::clock(), $this->audit());
            self::assertSame('failed', $record['state'], $kind);
            self::assertSame(ArchiveJob::ADMIN_ONLY, $record['error'], $kind);
            self::assertSame([], $calls, $kind . ': nothing ran');
        }
        $customer = ArchiveJob::parseArgs(['j20261106T091200Z-000099', 'removal-dry-run', 'example.test', 'cust1', '--domain', 'example.test']);
        self::assertNull(ArchiveJob::check($jobs, $customer, self::NOW), 'the customer\'s own dry run');
    }

    public function testAdoptionsRestoresIntoAMailboxAndPurgesAreAudited(): void
    {
        [$jobs, $cache] = $this->stores();
        $calls = [];
        $answers = [
            'archive-status' => self::status('old.example.test'),
            'archive-adopt' => ['code' => 0, 'stdout' => '{}'],
            'archive-restore' => ['code' => 1, 'stdout' => '{"error": "mailbox bob@example.test is busy"}'],
            'archive-purge' => ['code' => 0, 'stdout' => '{}'],
        ];
        $runs = [
            ['adopt', 'example.test', ['--archive', self::ARCHIVE, '--domain', 'example.test', '--confirm', 'example.test', '--other-account-ok', '--confirm-account', 'cust0']],
            ['restore-into', 'example.test', ['--archive', self::ARCHIVE, '--from', '4', '--into', 'bob@example.test', '--ignore-quota', '--other-account-ok', '--confirm-account', 'cust0']],
            ['purge', 'old.example.test', ['--archive', self::ARCHIVE, '--confirm', 'old.example.test', '--live-name-ok']],
        ];
        foreach ($runs as $n => [$kind, $subscription, $flags]) {
            ArchiveJob::execute($jobs, $cache, ['admin' => true] + ArchiveJob::parseArgs(array_merge([sprintf('j20261106T091200Z-00000%d', $n), $kind, $subscription, 'admin'], $flags)), self::core($answers, $calls), self::clock(), $this->audit());
        }
        $lines = $this->auditLines();
        self::assertCount(3, $lines);
        self::assertSame(['archive-adopt', 'archive-restore', 'archive-purge'], array_column($lines, 'kind'));
        self::assertSame(['actor' => 'admin', 'subscription' => ['id' => null, 'name' => 'example.test'], 'domain' => 'example.test',
            'after' => ['archive' => self::ARCHIVE, 'domain' => 'example.test', 'other_account' => true, 'previous_account' => 'cust0'],
            'request' => 'j20261106T091200Z-000000', 'result' => 'ok'], array_intersect_key($lines[0], array_flip(['actor', 'subscription', 'domain', 'after', 'request', 'result'])));
        self::assertSame(['archive' => self::ARCHIVE, 'from' => '4', 'into' => 'bob@example.test', 'other_account' => true, 'previous_account' => 'cust0', 'ignore_quota' => true], $lines[1]['after']);
        self::assertSame('failed: mailbox bob@example.test is busy', $lines[1]['result'], 'a refused restore is audited too');
        self::assertSame(['archive' => self::ARCHIVE, 'confirm' => 'old.example.test', 'live_name_ok' => true], $lines[2]['after']);
        self::assertSame(['id' => null, 'name' => 'old.example.test'], $lines[2]['subscription']);
    }

    /** A PanelAudit that opens, but whose lines cannot be written. */
    private function brokenAudit(): PanelAudit
    {
        return new PanelAudit($this->dir . '/panel/audit.jsonl', static function (): string {
            throw new \RuntimeException('the disk is full');
        });
    }

    public function testAnAuditLineThatCouldNotBeWrittenIsShownAsAWarning(): void
    {
        [$jobs, $cache] = $this->stores();
        $calls = [];
        $answers = ['archive-status' => self::status('old.example.test'), 'archive-adopt' => ['code' => 0, 'stdout' => '{}'], 'archive-purge' => ['code' => 0, 'stdout' => '{}'],
            'archive-restore' => ['code' => 1, 'stdout' => '{"error": "mailbox bob@example.test is busy"}']];
        $runs = [
            'adopt' => ['example.test', ['--archive', self::ARCHIVE, '--domain', 'example.test', '--confirm', 'example.test'], 'adoption'],
            'purge' => ['old.example.test', ['--archive', self::ARCHIVE, '--confirm', 'old.example.test'], 'purge'],
        ];
        $n = 0;
        foreach ($runs as $kind => [$subscription, $flags, $name]) {
            $id = sprintf('j20261106T091200Z-00000%d', $n++);
            $record = ArchiveJob::execute($jobs, $cache, ['admin' => true] + ArchiveJob::parseArgs(array_merge([$id, $kind, $subscription, 'admin'], $flags)), self::core($answers, $calls), self::clock(), $this->brokenAudit());
            self::assertSame('done', $record['state'], $kind . ': the core did act');
            self::assertSame('', $record['error'], $kind);
            self::assertSame(sprintf('The %s was made, but it could not be written to the panel audit: the disk is full', $name), $record['warning'], $kind);
            $found = ['found' => true, 'record' => $jobs->read($id), 'waiting' => false];
            $view = ArchiveJob::view($found, null, $id, self::NOW, '', true);
            self::assertSame(['done', $record['warning']], [$view['state'], $view['warning']], $kind . ': the status page shows it');
            self::assertSame('', ArchiveJob::view($found, $subscription, $id, self::NOW, '', false)['warning'], $kind . ': a customer reads no server words');
        }
        $failed = ArchiveJob::execute($jobs, $cache, ['admin' => true] + ArchiveJob::parseArgs(['j20261106T091200Z-000009', 'restore-into', 'example.test', 'admin', '--archive', self::ARCHIVE, '--from', '4', '--into', 'bob@example.test']), self::core($answers, $calls), self::clock(), $this->brokenAudit());
        self::assertSame('failed', $failed['state']);
        self::assertSame('mailbox bob@example.test is busy; the restore could not be written to the panel audit either: the disk is full', $failed['error']);
        self::assertSame('', $failed['warning']);

        $fine = ArchiveJob::execute($jobs, $cache, ['admin' => true] + ArchiveJob::parseArgs(['j20261106T091200Z-000008', 'adopt', 'example.test', 'admin', '--archive', self::ARCHIVE, '--domain', 'example.test', '--confirm', 'example.test']), self::core($answers, $calls), self::clock(), $this->audit());
        self::assertSame(['done', ''], [$fine['state'], $fine['warning']]);
        self::assertSame('', ArchiveJob::view(['found' => true, 'record' => $fine, 'waiting' => false], null, 'j20261106T091200Z-000008', self::NOW, '', true)['warning']);
    }

    public function testAFinishedPurgeIsSubmittedToTheActionLog(): void
    {
        [$jobs, $cache] = $this->stores();
        $calls = [];
        $events = [];
        $log = static function (string $event, int $objectId, array $old, array $new) use (&$events): void {
            $events[] = [$event, $objectId, $old, $new];
        };
        $answers = ['archive-status' => self::status('old.example.test'), 'archive-adopt' => ['code' => 0, 'stdout' => '{}'], 'archive-purge' => ['code' => 0, 'stdout' => '{}']];
        $purge = ['--archive', self::ARCHIVE, '--confirm', 'old.example.test', '--live-name-ok'];
        $record = ArchiveJob::execute($jobs, $cache, ['admin' => true] + ArchiveJob::parseArgs(array_merge([self::ID, 'purge', 'old.example.test', 'admin'], $purge)), self::core($answers, $calls), self::clock(), $this->audit(), $log);
        self::assertSame('done', $record['state']);
        self::assertSame([[ArchiveJob::PURGE_EVENT, 0, [], ['archive' => self::ARCHIVE, 'domain' => 'old.example.test', 'subscription' => 'old.example.test', 'actor' => 'admin', 'live_name_ok' => 'yes', 'job' => self::ID]]], $events);
        self::assertSame('relical_archive_purged', ArchiveJob::PURGE_EVENT);

        ArchiveJob::execute($jobs, $cache, ['admin' => true] + ArchiveJob::parseArgs(['j20261106T091200Z-000001', 'adopt', 'example.test', 'admin', '--archive', self::ARCHIVE, '--domain', 'example.test', '--confirm', 'example.test']), self::core($answers, $calls), self::clock(), $this->audit(), $log);
        $refused = ['archive-purge' => ['code' => 1, 'stdout' => '{"error": "guard 6 failed"}']] + $answers;
        $failed = ArchiveJob::execute($jobs, $cache, ['admin' => true] + ArchiveJob::parseArgs(array_merge(['j20261106T091200Z-000002', 'purge', 'old.example.test', 'admin'], $purge)), self::core($refused, $calls), self::clock(), $this->audit(), $log);
        self::assertSame('failed', $failed['state']);
        self::assertCount(1, $events, 'only a purge that was made');

        $refusing = static function (): void {
            throw new \RuntimeException('the event is not registered');
        };
        $warned = ArchiveJob::execute($jobs, $cache, ['admin' => true] + ArchiveJob::parseArgs(array_merge(['j20261106T091200Z-000003', 'purge', 'old.example.test', 'admin'], $purge)), self::core($answers, $calls), self::clock(), $this->audit(), $refusing);
        self::assertSame('done', $warned['state'], 'the purge is made and audited');
        self::assertSame('The purge was made, but Plesk\'s Action Log refused it: the event is not registered', $warned['warning']);

        $hook = (string) file_get_contents(__DIR__ . '/../plib/hooks/ActionLog.php');
        self::assertStringContainsString('$events[ArchiveJob::PURGE_EVENT] = ', $hook, 'the hook registers the event');
        $script = (string) file_get_contents(__DIR__ . '/../plib/scripts/archive-job.php');
        self::assertStringContainsString('pm_ActionLog::submit($event, $objectId, $old, $new);', $script, 'the job submits it');
    }

    public function testAnAdoptionThatCannotBeAuditedRunsNothing(): void
    {
        [$jobs, $cache] = $this->stores();
        $calls = [];
        $record = ArchiveJob::execute($jobs, $cache, ['admin' => true] + ArchiveJob::parseArgs([self::ID, 'adopt', 'example.test', 'admin', '--archive', self::ARCHIVE, '--domain', 'example.test', '--confirm', 'example.test']), self::core(['archive-adopt' => ['code' => 0, 'stdout' => '{}']], $calls), self::clock());

        self::assertSame('failed', $record['state']);
        self::assertStringStartsWith('the adoption could not be audited, so it was not made: ', $record['error']);
        self::assertSame([], $calls);
    }

    public function testTheTargetOfAnAdoptionOrRestoreMustBeOfTheJobsSubscription(): void
    {
        $plesk = static fn (string $name): ?string => ['example.test' => 'example.test', 'shop.example.test' => 'example.test', 'other.example.test' => 'other.example.test'][$name] ?? null;
        $job = static fn (string $kind, string $subscription, array $flags): array => ArchiveJob::parseArgs(array_merge([self::ID, $kind, $subscription, 'admin'], $flags));

        self::assertNull(ArchiveJob::targetRefusal($job('adopt', 'example.test', ['--archive', self::ARCHIVE, '--domain', 'shop.example.test', '--confirm', 'shop.example.test']), $plesk));
        self::assertSame('shop.example.test is not a domain of subscription other.example.test', ArchiveJob::targetRefusal($job('adopt', 'other.example.test', ['--archive', self::ARCHIVE, '--domain', 'shop.example.test', '--confirm', 'shop.example.test']), $plesk));
        self::assertSame('gone.example.test is not a domain of subscription example.test', ArchiveJob::targetRefusal($job('adopt', 'example.test', ['--archive', self::ARCHIVE, '--domain', 'gone.example.test', '--confirm', 'gone.example.test']), $plesk));
        self::assertNull(ArchiveJob::targetRefusal($job('restore-into', 'example.test', ['--archive', self::ARCHIVE, '--from', '4', '--into', 'bob@shop.example.test']), $plesk));
        self::assertSame('the mailbox bob@other.example.test is not of subscription example.test', ArchiveJob::targetRefusal($job('restore-into', 'example.test', ['--archive', self::ARCHIVE, '--from', '4', '--into', 'bob@other.example.test']), $plesk));
        self::assertNull(ArchiveJob::targetRefusal($job('purge', 'old.example.test', ['--archive', self::ARCHIVE, '--confirm', 'old.example.test']), $plesk), 'a purge has no live target');

        $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/archive-job.php');
        $target = strpos($source, 'ArchiveJob::targetRefusal($job, [PleskDomains::class, \'subscriptionOfName\'])');
        self::assertNotFalse($target, 'the script asks Plesk as root');
        self::assertLessThan(strpos($source, "if (\$job['mode'] === 'check')"), $target, 'for the check and for the run');
    }
}
