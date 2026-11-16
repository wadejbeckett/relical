<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\Destination;
use Noiz\Relical\DestinationCheck;
use Noiz\Relical\Paths;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What hostkey.php and probe.php do (DestinationCheck), from their
 * arguments: without a destination id the 0.3.0 destination of the saved
 * settings, pinned in Paths::KNOWN_HOSTS, exactly as 0.3.0; with one, that
 * record and its own known_hosts.<id>, and no other file.
 */
final class DestinationCheckTest extends TestCase
{
    /** The 0.3.0 destination of the saved settings (Settings::configInput()). */
    private const SETTINGS = [
        'sftp_host' => 'u000000-sub1.your-storagebox.example', 'sftp_port' => 23,
        'sftp_user' => 'u000000-sub1', 'sftp_path' => 'relical',
    ];
    private const LEGACY_LINE = '[u000000-sub1.your-storagebox.example]:23 ssh-ed25519 ' . DestinationFakes::OTHER_KEY . "\n";
    private const D1_LINE = 'backup.example.test ssh-ed25519 ' . DestinationFakes::KEY . "\n";

    private DestinationFakes $f;

    protected function setUp(): void
    {
        $this->f = new DestinationFakes();
        $this->f->keys = [
            'backup.example.test' => DestinationFakes::KEY,
            'u000000-sub1.your-storagebox.example' => DestinationFakes::OTHER_KEY,
        ];
    }

    protected function tearDown(): void
    {
        $this->f->remove();
    }

    private function check(): DestinationCheck
    {
        return $this->f->check(self::SETTINGS, $this->f->legacyKnownHosts());
    }

    /** Adds d1 (backup.example.test) and pins the 0.3.0 destination's file; returns the two files' bytes. */
    private function addD1AndLegacy(): array
    {
        $out = $this->f->save()->add('admin', ['rev' => null, 'values' => DestinationFakes::VALUES, 'fingerprint' => DestinationFakes::FINGERPRINT]);
        self::assertTrue($out['ok'], $out['message']);
        file_put_contents($this->f->legacyKnownHosts(), self::LEGACY_LINE);
        $this->f->tests = [];

        return [(string) file_get_contents($this->f->legacyKnownHosts()), (string) file_get_contents($this->f->dir . '/etc/ssh/known_hosts.d1')];
    }

    public function testWithoutAnIdTheDestinationIsTheSavedSettingsPinnedInTheKnownHostsOf030(): void
    {
        $check = new DestinationCheck(static fn (): array => self::SETTINGS, $this->f->store(), static fn (): string => '', static fn (): array => ['ok' => true, 'message' => ''], static fn (): array => ['ok' => true, 'message' => ''], $this->f->use());
        $destination = $check->destination(null);

        self::assertSame(Paths::KNOWN_HOSTS, $destination->knownHosts);
        self::assertSame('u000000-sub1.your-storagebox.example', $destination->host);
        self::assertSame(23, $destination->port);
        self::assertSame('u000000-sub1', $destination->user);
    }

    public function testWithAnIdTheDestinationIsTheRecordPinnedInItsOwnFile(): void
    {
        $this->addD1AndLegacy();
        $destination = $this->check()->destination('d1');

        self::assertSame($this->f->dir . '/etc/ssh/known_hosts.d1', $destination->knownHosts);
        self::assertSame('backup.example.test', $destination->host);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('there is no destination d2');
        $this->check()->destination('d2');
    }

    public function testScanWithoutAnIdReadsTheSavedSettingsHostAndItsPin(): void
    {
        $this->addD1AndLegacy();

        self::assertSame(
            ['host' => 'u000000-sub1.your-storagebox.example', 'port' => 23, 'fingerprint' => DestinationFakes::OTHER_FINGERPRINT, 'pinned' => true],
            $this->check()->hostkey(['scan'])
        );
        self::assertSame(
            ['host' => 'backup.example.test', 'port' => 22, 'fingerprint' => DestinationFakes::FINGERPRINT, 'pinned' => true],
            $this->check()->hostkey(['scan', 'd1'])
        );
        $this->f->keys['backup.example.test'] = DestinationFakes::OTHER_KEY;
        self::assertFalse($this->check()->hostkey(['scan', 'd1'])['pinned']);
    }

    public function testTrustWithoutAnIdPinsOnlyTheFileOf030AsBefore(): void
    {
        [, $d1Before] = $this->addD1AndLegacy();
        unlink($this->f->legacyKnownHosts());
        $audit = count($this->f->auditLines());

        $out = $this->check()->hostkey(['trust', DestinationFakes::OTHER_FINGERPRINT]);

        self::assertSame(['ok' => true, 'fingerprint' => DestinationFakes::OTHER_FINGERPRINT], $out);
        self::assertSame(self::LEGACY_LINE, file_get_contents($this->f->legacyKnownHosts()));
        self::assertSame(0600, fileperms($this->f->legacyKnownHosts()) & 0777);
        self::assertSame($d1Before, file_get_contents($this->f->dir . '/etc/ssh/known_hosts.d1'));
        self::assertSame([], $this->f->tests, 'the 0.3.0 trust runs no connection test');
        self::assertCount($audit, $this->f->auditLines(), 'nor writes the destinations audit');
    }

    public function testTrustWithAnIdPinsOnlyThatRecordsFileAfterItsTestAndAuditsIt(): void
    {
        [$legacyBefore] = $this->addD1AndLegacy();
        $legacyInode = fileinode($this->f->legacyKnownHosts());
        $this->f->keys['backup.example.test'] = DestinationFakes::OTHER_KEY;
        $record = $this->f->store()->get('d1');

        $out = $this->check()->hostkey(['trust', DestinationFakes::OTHER_FINGERPRINT, 'd1']);

        self::assertSame(['ok' => true, 'fingerprint' => DestinationFakes::OTHER_FINGERPRINT], $out);
        self::assertSame('backup.example.test ssh-ed25519 ' . DestinationFakes::OTHER_KEY . "\n", file_get_contents($this->f->dir . '/etc/ssh/known_hosts.d1'));
        clearstatcache();
        self::assertSame($legacyBefore, file_get_contents($this->f->legacyKnownHosts()), 'the 0.3.0 file is byte-identical');
        self::assertSame($legacyInode, fileinode($this->f->legacyKnownHosts()), 'and not even rewritten');
        self::assertCount(1, $this->f->tests, 'pinned only after its connection test');
        self::assertSame('backup.example.test ssh-ed25519 ' . DestinationFakes::OTHER_KEY . "\n", $this->f->tests[0]['content']);
        $after = $this->f->store()->get('d1');
        self::assertSame($record['rev'], $after['rev'], 'a pin is not a change of the form');
        self::assertSame(['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Connected.'], $after['last_test']);
        $last = array_slice($this->f->auditLines(), -1)[0];
        self::assertSame('destination-pin', $last['kind']);
        self::assertSame('d1', $last['destination']);
        self::assertSame('root', $last['actor']);
        self::assertSame('ok', $last['result']);
        self::assertSame(DestinationFakes::FINGERPRINT, $last['before']['host_key']);
        self::assertSame(DestinationFakes::OTHER_FINGERPRINT, $last['after']['host_key']);
    }

    public function testTrustWithAnIdWhoseTestFailsPinsNothingAndAuditsTheFailure(): void
    {
        [$legacyBefore, $d1Before] = $this->addD1AndLegacy();
        $this->f->keys['backup.example.test'] = DestinationFakes::OTHER_KEY;
        $this->f->answer = ['ok' => false, 'message' => 'Permission denied (publickey).'];
        $files = $this->f->files();

        try {
            $this->check()->hostkey(['trust', DestinationFakes::OTHER_FINGERPRINT, 'd1']);
            self::fail('pinned a key whose connection test failed');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Permission denied (publickey).', $e->getMessage());
            self::assertStringContainsString('nothing was pinned', $e->getMessage());
        }
        self::assertSame($d1Before, file_get_contents($this->f->dir . '/etc/ssh/known_hosts.d1'));
        self::assertSame($legacyBefore, file_get_contents($this->f->legacyKnownHosts()));
        self::assertSame($files, $this->f->files());
        $last = array_slice($this->f->auditLines(), -1)[0];
        self::assertSame('destination-pin', $last['kind']);
        self::assertSame('failed: Permission denied (publickey).', $last['result']);
    }

    public function testTrustWithAnIdOfAnotherKeyPinsNothing(): void
    {
        [, $d1Before] = $this->addD1AndLegacy();

        try {
            $this->check()->hostkey(['trust', DestinationFakes::OTHER_FINGERPRINT, 'd1']);
            self::fail('pinned a key that is not the confirmed one');
        } catch (RuntimeException $e) {
            self::assertSame('The backup server offered another host key than the one checked. Press Check host key and compare the new key with the one the backup server shows, then test again.; nothing was pinned', $e->getMessage());
        }
        self::assertSame([], $this->f->tests);
        self::assertSame($d1Before, file_get_contents($this->f->dir . '/etc/ssh/known_hosts.d1'));
    }

    public function testAHostThatGivesNoKeyIsSaidInTheContractsWords(): void
    {
        [$legacyBefore, $d1Before] = $this->addD1AndLegacy();
        unset($this->f->keys['backup.example.test'], $this->f->keys['u000000-sub1.your-storagebox.example']);

        try {
            $this->check()->hostkey(['trust', DestinationFakes::FINGERPRINT, 'd1']);
            self::fail('pinned a key that the host did not give');
        } catch (RuntimeException $e) {
            self::assertSame('backup.example.test gave no ED25519 host key on port 22. Check the host name and the port, and that the backup server lets this server in, then test again.; nothing was pinned', $e->getMessage());
        }
        foreach ([['scan', 'd1'], ['scan'], ['trust', DestinationFakes::OTHER_FINGERPRINT]] as $args) {
            try {
                $this->check()->hostkey($args);
                self::fail('hostkey.php ' . implode(' ', $args) . ' answered without a key');
            } catch (InvalidArgumentException $e) {
                self::assertStringEndsWith('did not offer an ed25519 host key', $e->getMessage(), 'the 0.3.0 words');
            }
        }
        self::assertSame([], $this->f->tests);
        self::assertSame($d1Before, file_get_contents($this->f->dir . '/etc/ssh/known_hosts.d1'));
        self::assertSame($legacyBefore, file_get_contents($this->f->legacyKnownHosts()));
    }

    public function testTrustWithAnIdWaitsForTheDestinationsLock(): void
    {
        $this->addD1AndLegacy();
        $this->f->keys['backup.example.test'] = DestinationFakes::OTHER_KEY;
        $lock = fopen($this->f->dir . '/etc/destinations.lock', 'c');
        self::assertNotFalse($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        try {
            $this->check()->hostkey(['trust', DestinationFakes::OTHER_FINGERPRINT, 'd1']);
            self::fail('pinned while another write held the lock');
        } catch (RuntimeException $e) {
            self::assertStringStartsWith('busy:', $e->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        self::assertSame(self::D1_LINE, file_get_contents($this->f->dir . '/etc/ssh/known_hosts.d1'));
    }

    public function testProbeWithoutAnIdTestsTheSavedSettingsAndKeepsNoRecord(): void
    {
        $this->addD1AndLegacy();
        $record = (string) file_get_contents($this->f->dir . '/etc/destinations/d1.json');
        $audit = count($this->f->auditLines());

        self::assertSame(['ok' => true, 'message' => 'Connected.'], $this->check()->probe([]));

        self::assertCount(1, $this->f->tests);
        self::assertSame('u000000-sub1.your-storagebox.example', $this->f->tests[0]['host']);
        self::assertSame($this->f->legacyKnownHosts(), $this->f->tests[0]['known_hosts']);
        self::assertSame($record, file_get_contents($this->f->dir . '/etc/destinations/d1.json'));
        self::assertCount($audit, $this->f->auditLines());
    }

    public function testProbeWithAnIdTestsThatRecordWithItsOwnFileAndKeepsTheOutcome(): void
    {
        $this->addD1AndLegacy();
        $this->f->answer = ['ok' => false, 'message' => 'No answer.'];

        self::assertSame(['ok' => false, 'message' => 'No answer.'], $this->check()->probe(['d1']));

        self::assertSame($this->f->dir . '/etc/ssh/known_hosts.d1', $this->f->tests[0]['known_hosts']);
        self::assertSame(self::D1_LINE, $this->f->tests[0]['content']);
        $record = $this->f->store()->get('d1');
        self::assertSame(['time' => DestinationFakes::NOW, 'ok' => false, 'message' => 'No answer.'], $record['last_test']);
        self::assertSame(1, $record['rev']);
        self::assertSame('destination-test', array_slice($this->f->auditLines(), -1)[0]['kind']);
    }

    /**
     * The record paths run the write test, the 0.3.0 probe its list-only
     * test: probe.php without an id runs only the list-only test; probe.php
     * <id> and hostkey.php trust <fingerprint> <id> only the write test,
     * and keep its outcome as the record's last test.
     */
    public function testTheRecordPathsRunTheWriteTestAndThe030ProbeTheListOnlyTest(): void
    {
        $this->addD1AndLegacy();
        $ran = [];
        $check = new DestinationCheck(
            static fn (): array => self::SETTINGS,
            $this->f->store(),
            function (Destination $destination): string {
                return $destination->knownHostsName() . ' ssh-ed25519 ' . $this->f->keys[$destination->host] . "\n";
            },
            function (Destination $destination) use (&$ran): array {
                $ran[] = ['write', $destination->host, $destination->knownHosts];

                return ['ok' => true, 'message' => 'Relical wrote, read back and removed a test file in relical on backup.example.test.'];
            },
            function (Destination $destination) use (&$ran): array {
                $ran[] = ['list', $destination->host, $destination->knownHosts];

                return ['ok' => true, 'message' => 'Connected.'];
            },
            $this->f->use(),
            $this->f->legacyKnownHosts()
        );

        self::assertSame(['ok' => true, 'message' => 'Connected.'], $check->probe([]));
        self::assertSame(['list', 'u000000-sub1.your-storagebox.example', $this->f->legacyKnownHosts()], $ran[0]);

        self::assertSame(['ok' => true, 'message' => 'Relical wrote, read back and removed a test file in relical on backup.example.test.'], $check->probe(['d1']));
        self::assertSame(['write', 'backup.example.test', $this->f->dir . '/etc/ssh/known_hosts.d1'], $ran[1]);
        self::assertSame('Relical wrote, read back and removed a test file in relical on backup.example.test.', $this->f->store()->require('d1')['last_test']['message']);

        $this->f->store()->recordTest('d1', 'root', ['time' => DestinationFakes::NOW, 'ok' => false, 'message' => 'earlier']);
        self::assertSame(['ok' => true, 'fingerprint' => DestinationFakes::FINGERPRINT], $check->hostkey(['trust', DestinationFakes::FINGERPRINT, 'd1']));
        self::assertSame('write', $ran[2][0]);
        self::assertSame('backup.example.test', $ran[2][1]);
        self::assertSame('Relical wrote, read back and removed a test file in relical on backup.example.test.', $this->f->store()->require('d1')['last_test']['message']);
        self::assertCount(3, $ran);
    }

    /** On a server: the write test for the records, ConnectionTest's list-only test for the 0.3.0 probe. */
    public function testOnAServerTheRecordsGetTheWriteTestAndThe030ProbeConnectionTest(): void
    {
        $check = (string) file_get_contents(__DIR__ . '/../plib/library/Relical/DestinationCheck.php');
        self::assertStringContainsString("[\$write, 'sftp'],\n            [DestinationSave::class, 'connectionTest'],", $check);
        self::assertStringContainsString("[\$write, 'folder']", $check);
        $save = (string) file_get_contents(__DIR__ . '/../plib/library/Relical/DestinationSave.php');
        self::assertStringContainsString("new self(\$store, [self::class, 'keyscan'], [\$write, 'sftp'], DestinationUse::fromPlesk(), [\$write, 'folder'])", $save);
        self::assertStringContainsString('return ConnectionTest::run($destination, $sftp, Paths::SSH_KEY, [Process::class, \'capture\']);', $save);
    }

    public function testTheScriptsRunTheseFunctions(): void
    {
        foreach (['hostkey.php' => '->hostkey($args)', 'probe.php' => '->probe($args)'] as $script => $call) {
            $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/' . $script);
            self::assertStringContainsString('DestinationCheck::fromPlesk()', $source, $script);
            self::assertStringContainsString('ScriptIO::ok(DestinationCheck::fromPlesk()' . $call . ')', $source, $script);
        }
    }
}
