<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\Command;
use Noiz\Relical\ConfigFiles;
use Noiz\Relical\DestinationSave;
use Noiz\Relical\DestinationUse;
use PHPUnit\Framework\TestCase;

/**
 * A destination a backup job uses (DestinationUse, through
 * DestinationSave): while a job record names it, where it points (host,
 * port, user, path) cannot change; while a run of such a job holds its
 * lock, nothing of it is saved or pinned, and a save holds those locks
 * for the length of its write. Each refusal is audited and leaves the
 * record, its known_hosts file and config.json byte for byte. Test
 * connection on the destination's page is audited with the login acting.
 */
final class DestinationUseTest extends TestCase
{
    private DestinationFakes $f;
    /** @var list<resource> */
    private array $handles = [];

    protected function setUp(): void
    {
        $this->f = new DestinationFakes();
        $this->f->keys = [
            'backup.example.test' => DestinationFakes::KEY,
            'other.example.test' => DestinationFakes::OTHER_KEY,
        ];
        $out = $this->f->save()->add('admin', self::payload(DestinationFakes::VALUES, DestinationFakes::FINGERPRINT));
        self::assertTrue($out['ok'], $out['message']);
        file_put_contents($this->config(), "{\"version\": 1}\n");
    }

    protected function tearDown(): void
    {
        foreach ($this->handles as $handle) {
            fclose($handle);
        }
        $this->f->remove();
    }

    /** @param array<string, mixed> $values */
    private static function payload(array $values, string $fingerprint, ?int $rev = null): array
    {
        return ['rev' => $rev, 'values' => $values, 'fingerprint' => $fingerprint];
    }

    private function config(): string
    {
        return $this->f->dir . '/etc/config.json';
    }

    /** @return array<string, string> the three files a save writes, by name */
    private function threeFiles(): array
    {
        $out = [];
        foreach (['etc/destinations/d1.json', 'etc/ssh/known_hosts.d1', 'etc/config.json'] as $file) {
            $out[$file] = (string) file_get_contents($this->f->dir . '/' . $file);
        }

        return $out;
    }

    /**
     * What destinations.php does with `set`: the save, then the
     * configuration written again (here: config.json gains a line, and
     * $during says whether the job's lock was free while it was written),
     * then the locks let go.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed> the script's answer, or {"error": "refused: ..."}
     */
    private function scriptSet(array $payload, ?bool &$lockFreeDuringConfig = null): array
    {
        $save = $this->f->save();
        try {
            $out = $save->set('d1', 'admin', $payload);
        } catch (InvalidArgumentException $e) {
            return ['error' => 'refused: ' . $e->getMessage()];
        }
        [, $answer] = ConfigFiles::afterSave('destinations', 'destination', $out, function () use (&$lockFreeDuringConfig): void {
            $lockFreeDuringConfig = $this->lockFree('j1');
            file_put_contents($this->config(), "{\"version\": 2}\n");
        });
        $save->release();

        return $answer;
    }

    /** Holds a job's lock as a run of the job does (core JobLock). */
    private function holdJobLock(string $id): void
    {
        if (!is_dir($this->f->locksDir())) {
            mkdir($this->f->locksDir(), 0700, true);
        }
        $handle = fopen($this->f->jobLock($id), 'c');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        $this->handles[] = $handle;
    }

    /** Whether a run of the job could take its lock now. */
    private function lockFree(string $id): bool
    {
        if (!is_file($this->f->jobLock($id))) {
            return true;
        }
        $handle = fopen($this->f->jobLock($id), 'c');
        self::assertIsResource($handle);
        $free = flock($handle, LOCK_EX | LOCK_NB);
        fclose($handle);

        return $free;
    }

    /** @return array<string, mixed> */
    private function lastAudit(): array
    {
        $lines = $this->f->auditLines();

        return $lines[count($lines) - 1];
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function moves(): iterable
    {
        yield 'another host' => [['host' => 'other.example.test'], DestinationFakes::OTHER_FINGERPRINT];
        yield 'another port' => [['port' => 2222], DestinationFakes::FINGERPRINT];
        yield 'another user' => [['user' => 'relical2'], ''];
        yield 'another path' => [['path' => 'elsewhere'], ''];
    }

    /**
     * @dataProvider moves
     * @param array<string, mixed> $change
     */
    public function testWhileAJobNamesTheDestinationWhereItPointsCannotChange(array $change, string $fingerprint): void
    {
        $this->f->jobs = [ConfigWriterTest::jobRecord('d1')];
        $files = $this->threeFiles();
        $tests = count($this->f->tests);

        $answer = $this->scriptSet(self::payload($change + DestinationFakes::VALUES, $fingerprint, 1));

        self::assertSame(['error' => 'refused: ' . DestinationUse::CONNECTION_FIXED], $answer);
        self::assertSame('A job stores its backups here, so the host, port, user and folder cannot be changed. Add a new destination instead.', DestinationUse::CONNECTION_FIXED . '.', 'SCREENS-3 D5, as the page shows it');
        self::assertSame($files, $this->threeFiles(), 'the record, its known_hosts file and config.json stay byte for byte');
        self::assertSame($tests, count($this->f->tests), 'refused before anything connects');
        $line = $this->lastAudit();
        self::assertSame(['admin', 'destination-set', 'd1', null, 'refused: ' . DestinationUse::CONNECTION_FIXED], [$line['actor'], $line['kind'], $line['destination'], $line['after'], $line['result']]);
        self::assertTrue($this->lockFree('j1'));
    }

    /**
     * A folder on this server a job names keeps its path (D6); its name may
     * change. Its save is refused before the store until its write test is
     * built, so refuseMove is checked on its own here.
     */
    public function testWhileAJobNamesAFolderOnThisServerItsPathCannotChange(): void
    {
        $use = $this->f->use();
        $record = [
            'id' => 'd2', 'rev' => 1, 'name' => 'Local disk', 'type' => 'folder', 'folder' => ['path' => '/var/backups/relical'],
            'owner' => 'provider', 'last_test' => null, 'created' => DestinationFakes::NOW, 'changed' => DestinationFakes::NOW, 'changed_by' => 'admin',
        ];
        $this->f->jobs = [ConfigWriterTest::jobRecord('d2')];

        $use->refuseMove($record, ['name' => 'Renamed', 'path' => '/var/backups/relical']);
        try {
            $use->refuseMove($record, ['name' => 'Local disk', 'path' => '/var/backups/relical2']);
            self::fail('a folder a job names changed its path');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationUse::PATH_FIXED, $e->getMessage());
        }
        self::assertSame('A job stores its backups here, so the path cannot be changed. Add a new destination instead.', DestinationUse::PATH_FIXED . '.', 'SCREENS-3 D6, as the page shows it');

        // With no job naming it, the path may change.
        $this->f->jobs = [ConfigWriterTest::jobRecord('d1')];
        $use->refuseMove($record, ['name' => 'Local disk', 'path' => '/var/backups/relical2']);
        $this->addToAssertionCount(1);
    }

    /** @dataProvider moves
     * @param array<string, mixed> $change
     */
    public function testWithNoJobNamingItTheDestinationMayPointElsewhereAsBefore(array $change, string $fingerprint): void
    {
        $this->f->jobs = [ConfigWriterTest::jobRecord('d2')];

        $answer = $this->scriptSet(self::payload($change + DestinationFakes::VALUES, $fingerprint, 1));

        self::assertTrue($answer['ok'] ?? false, json_encode($answer) ?: '');
        $key = array_key_first($change);
        self::assertSame($change[$key], $answer['record']['sftp'][$key]);
        self::assertSame("{\"version\": 2}\n", file_get_contents($this->config()));
    }

    public function testANewNameOrHostKeyStillPassesWhileAJobNamesIt(): void
    {
        $this->f->jobs = [ConfigWriterTest::jobRecord('d1')];

        $renamed = $this->scriptSet(self::payload(['name' => 'Renamed'] + DestinationFakes::VALUES, '', 1));
        self::assertTrue($renamed['ok'] ?? false, json_encode($renamed) ?: '');
        self::assertSame('Renamed', $renamed['record']['name']);

        $again = $this->scriptSet(self::payload(['name' => 'Renamed again'] + DestinationFakes::VALUES, '', 2));
        self::assertTrue($again['ok'] ?? false, json_encode($again) ?: '');
        self::assertArrayNotHasKey('preset', $again['record'], 'a destination has no preset');

        // The host now offers another key: checked and pinned with a save, or with hostkey.php trust.
        $this->f->keys['backup.example.test'] = DestinationFakes::OTHER_KEY;
        $key = $this->scriptSet(self::payload(['name' => 'Renamed again'] + DestinationFakes::VALUES, DestinationFakes::OTHER_FINGERPRINT, 3));
        self::assertTrue($key['ok'] ?? false, json_encode($key) ?: '');
        self::assertSame('backup.example.test ssh-ed25519 ' . DestinationFakes::OTHER_KEY . "\n", $this->f->store()->pinnedLine('d1'));

        $this->f->keys['backup.example.test'] = DestinationFakes::KEY;
        $pin = $this->f->save()->pin('d1', 'admin', DestinationFakes::FINGERPRINT);
        self::assertTrue($pin['ok'], $pin['message']);
        self::assertSame('backup.example.test ssh-ed25519 ' . DestinationFakes::KEY . "\n", $this->f->store()->pinnedLine('d1'));
        self::assertSame(['host' => 'backup.example.test', 'port' => 22, 'user' => 'relical', 'path' => 'relical'], $this->f->store()->require('d1')['sftp']);
    }

    public function testASaveWhileARunOfAJobNamingItHoldsItsLockIsRefusedAndChangesNothing(): void
    {
        $this->f->jobs = [ConfigWriterTest::jobRecord('d1')];
        $this->holdJobLock('j1');
        $files = $this->threeFiles();
        $tests = count($this->f->tests);

        $answer = $this->scriptSet(self::payload(['name' => 'Renamed'] + DestinationFakes::VALUES, DestinationFakes::FINGERPRINT, 1));

        self::assertSame(['error' => 'refused: ' . DestinationUse::IN_USE], $answer);
        self::assertSame('A backup is using this destination. Save again when it has finished.', DestinationUse::IN_USE . '.', 'the line under the form');
        self::assertSame($files, $this->threeFiles());
        self::assertSame($tests, count($this->f->tests), 'refused before anything connects');
        $line = $this->lastAudit();
        self::assertSame(['admin', 'destination-set', 'd1', 'refused: ' . DestinationUse::IN_USE], [$line['actor'], $line['kind'], $line['destination'], $line['result']]);
    }

    public function testAPinWhileARunOfAJobNamingItHoldsItsLockIsRefusedAndChangesNothing(): void
    {
        $this->f->jobs = [ConfigWriterTest::jobRecord('d1')];
        $this->holdJobLock('j1');
        $this->f->keys['backup.example.test'] = DestinationFakes::OTHER_KEY;
        $files = $this->threeFiles();
        $tests = count($this->f->tests);

        try {
            $this->f->save()->pin('d1', 'admin', DestinationFakes::OTHER_FINGERPRINT);
            self::fail('a pin under a run was written');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationUse::IN_USE, $e->getMessage());
        }
        // hostkey.php trust <fingerprint> <id> refuses it the same way.
        try {
            $this->f->check([], $this->f->legacyKnownHosts())->hostkey(['trust', DestinationFakes::OTHER_FINGERPRINT, 'd1']);
            self::fail('a pin under a run was written');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationUse::IN_USE, $e->getMessage());
        }

        self::assertSame($files, $this->threeFiles());
        self::assertSame($tests, count($this->f->tests));
        $line = $this->lastAudit();
        self::assertSame(['destination-pin', 'd1', 'refused: ' . DestinationUse::IN_USE], [$line['kind'], $line['destination'], $line['result']]);
    }

    public function testTheLockOfAJobThatDoesNotNameItDoesNotStopTheSave(): void
    {
        $other = ConfigWriterTest::jobRecord('d2');
        $other['id'] = 'j2';
        $this->f->jobs = [$other];
        $this->holdJobLock('j2');

        $answer = $this->scriptSet(self::payload(['name' => 'Renamed'] + DestinationFakes::VALUES, '', 1));

        self::assertTrue($answer['ok'] ?? false, json_encode($answer) ?: '');
    }

    /**
     * The job locks are taken before the test and kept until the
     * configuration is written, so a run that starts meanwhile is refused
     * by the core as a second start of a running job is; afterwards, and
     * after a refusal or a failed test, they are free again.
     */
    public function testTheJobLocksAreHeldForTheLengthOfTheWrite(): void
    {
        $this->f->jobs = [ConfigWriterTest::jobRecord('d1')];

        $duringTest = null;
        $save = new DestinationSave($this->f->store(), static fn (): string => 'backup.example.test ssh-ed25519 ' . DestinationFakes::KEY . "\n", function () use (&$duringTest): array {
            $duringTest = $this->lockFree('j1');

            return ['ok' => true, 'message' => 'Connected.'];
        }, $this->f->use());
        $out = $save->set('d1', 'admin', self::payload(['name' => 'Renamed'] + DestinationFakes::VALUES, '', 1));
        self::assertTrue($out['ok'], $out['message']);
        self::assertFalse($duringTest, 'held while the connection is tested');
        self::assertFalse($this->lockFree('j1'), 'still held after the record is written, until the configuration is');
        $save->release();
        self::assertTrue($this->lockFree('j1'));

        $during = null;
        $answer = $this->scriptSet(self::payload(['name' => 'Renamed again'] + DestinationFakes::VALUES, '', 2), $during);
        self::assertTrue($answer['ok'] ?? false);
        self::assertFalse($during, 'held while config.json is written');
        self::assertTrue($this->lockFree('j1'));

        $this->f->answer = ['ok' => false, 'message' => 'Permission denied (publickey).'];
        $failed = $this->scriptSet(self::payload(['name' => 'Failed'] + DestinationFakes::VALUES, '', 3));
        self::assertFalse($failed['ok']);
        self::assertTrue($this->lockFree('j1'), 'let go after a failed test');

        // A refusal after the locks were taken: no key is pinned any more, so the host key must be checked first.
        $this->f->answer = ['ok' => true, 'message' => 'Connected.'];
        unlink($this->f->dir . '/etc/ssh/known_hosts.d1');
        $refused = $this->scriptSet(self::payload(['name' => 'Refused'] + DestinationFakes::VALUES, '', 3));
        self::assertSame(['error' => 'refused: ' . DestinationSave::CHECK_FIRST], $refused);
        self::assertTrue($this->lockFree('j1'), 'let go after a refusal');
    }

    /**
     * Two jobs name the destination: a run of either one stops a save and
     * a pin, and a save holds the locks of both for the length of its
     * write.
     */
    public function testEveryJobThatNamesTheDestinationIsHeld(): void
    {
        $second = ConfigWriterTest::jobRecord('d1');
        $second['id'] = 'j2';
        $this->f->jobs = [ConfigWriterTest::jobRecord('d1'), $second];
        $this->f->keys['backup.example.test'] = DestinationFakes::OTHER_KEY;

        // A run of j2 holds its lock: a save with a new checked host key and a pin are refused.
        $this->holdJobLock('j2');
        $files = $this->threeFiles();
        $tests = count($this->f->tests);
        $answer = $this->scriptSet(self::payload(DestinationFakes::VALUES, DestinationFakes::OTHER_FINGERPRINT, 1));
        self::assertSame(['error' => 'refused: ' . DestinationUse::IN_USE], $answer);
        try {
            $this->f->save()->pin('d1', 'admin', DestinationFakes::OTHER_FINGERPRINT);
            self::fail('a pin under a run of the second job was written');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationUse::IN_USE, $e->getMessage());
        }
        self::assertSame($files, $this->threeFiles(), 'the record, its known_hosts file and config.json stay byte for byte');
        self::assertSame($tests, count($this->f->tests), 'refused before anything connects');
        self::assertTrue($this->lockFree('j1'), 'the lock of the first job is let go after the refusal');

        // The run ends: the save passes, holding both locks while it tests and writes.
        $run = array_pop($this->handles);
        flock($run, LOCK_UN);
        fclose($run);

        $duringTest = [];
        $save = new DestinationSave($this->f->store(), static fn (): string => 'backup.example.test ssh-ed25519 ' . DestinationFakes::OTHER_KEY . "\n", function () use (&$duringTest): array {
            $duringTest = [$this->lockFree('j1'), $this->lockFree('j2')];

            return ['ok' => true, 'message' => 'Connected.'];
        }, $this->f->use());
        $out = $save->set('d1', 'admin', self::payload(DestinationFakes::VALUES, DestinationFakes::OTHER_FINGERPRINT, 1));
        self::assertTrue($out['ok'], $out['message']);
        self::assertSame([false, false], $duringTest, 'both held while the connection is tested');
        $duringConfig = [];
        ConfigFiles::afterSave('destinations', 'destination', $out, function () use (&$duringConfig): void {
            $duringConfig = [$this->lockFree('j1'), $this->lockFree('j2')];
            file_put_contents($this->config(), "{\"version\": 2}\n");
        });
        self::assertSame([false, false], $duringConfig, 'both held while config.json is written');
        $save->release();
        self::assertSame([true, true], [$this->lockFree('j1'), $this->lockFree('j2')], 'both free afterwards');
        self::assertSame('backup.example.test ssh-ed25519 ' . DestinationFakes::OTHER_KEY . "\n", $this->f->store()->pinnedLine('d1'));
    }

    public function testAPinLetsGoOfTheJobLocksWhenItReturns(): void
    {
        $this->f->jobs = [ConfigWriterTest::jobRecord('d1')];
        $this->f->keys['backup.example.test'] = DestinationFakes::OTHER_KEY;

        $out = $this->f->save()->pin('d1', 'admin', DestinationFakes::OTHER_FINGERPRINT);

        self::assertTrue($out['ok'], $out['message']);
        self::assertTrue($this->lockFree('j1'));
    }

    public function testTestConnectionOnTheDestinationsPageIsAuditedWithTheLoginActing(): void
    {
        $this->f->answer = ['ok' => false, 'message' => 'Permission denied (publickey).'];

        $out = $this->f->save()->testSaved('d1', 'alice');

        self::assertSame(['ok' => false, 'message' => 'Permission denied (publickey).'], $out);
        $line = $this->lastAudit();
        self::assertSame(['alice', 'destination-test', 'd1', 'ok'], [$line['actor'], $line['kind'], $line['destination'], $line['result']]);
        self::assertSame(['time' => DestinationFakes::NOW, 'ok' => false, 'message' => 'Permission denied (publickey).'], $line['after']['last_test']);
        self::assertSame($line['after']['last_test'], $this->f->store()->require('d1')['last_test']);
        self::assertSame(1, $this->f->store()->require('d1')['rev']);
        self::assertSame($this->f->dir . '/etc/ssh/known_hosts.d1', $this->f->tests[count($this->f->tests) - 1]['known_hosts']);

        // probe.php <id>, run as root by hand, is audited as root as before.
        $this->f->check([], $this->f->legacyKnownHosts())->probe(['d1']);
        self::assertSame('root', $this->lastAudit()['actor']);

        $this->expectException(InvalidArgumentException::class);
        $this->f->save()->testSaved('d1', 'not a login');
    }

    public function testThePageRunsTestSavedWithTheLoginAndTheScriptTakesIt(): void
    {
        self::assertSame(['test-saved', 'd1', 'alice'], Command::scriptArgs('destinations.php', ['test-saved', 'd1', 'alice']));
        foreach ([['test-saved', 'd1'], ['test-saved', 'd1', 'not a login'], ['test-saved', '../d1', 'alice'], ['test-saved', 'd1', 'alice', '{}']] as $args) {
            try {
                Command::scriptArgs('destinations.php', $args);
                self::fail(json_encode($args) . ' was not refused');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }

        $controller = (string) file_get_contents(__DIR__ . '/../plib/controllers/IndexController.php');
        // The page's Test connection runs test-saved as the login acting (DestinationsView::check, tested in DestinationFormTest).
        self::assertStringContainsString("DestinationsView::check(\$request->getPost(), \$this->actor(), static fn (array \$args): array => RootScripts::run('destinations.php', \$args, self::SCRIPT_TIMEOUT), self::zone()))", $controller);
        $view = (string) file_get_contents(__DIR__ . '/../plib/library/Relical/DestinationsView.php');
        self::assertStringContainsString("\$args = ['test-saved', \$id, \$actor];", $view);
        self::assertStringNotContainsString("RootScripts::run('probe.php', [\$id]", $controller);
        $script = (string) file_get_contents(__DIR__ . '/../plib/scripts/destinations.php');
        self::assertStringContainsString('ScriptIO::ok($save->testSaved($args[1], $args[2]));', $script);
        // The configuration is written before the job locks are let go.
        self::assertMatchesRegularExpression('/ConfigFiles::afterSave\([^;]*;\s*\$save->release\(\);/', $script);
    }
}
