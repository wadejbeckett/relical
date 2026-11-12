<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\ConfigWriter;
use Noiz\Relical\DestinationRecord;
use Noiz\Relical\DestinationSave;
use Noiz\Relical\DestinationStore;
use Noiz\Relical\DestinationsView;
use Noiz\Relical\SettingsBusy;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The destination records (DestinationStore) and Save with its test
 * (DestinationSave): written and read back, a stale revision refused, each
 * bad field refused, a failed test storing nothing, and each record's host
 * key pinned in its own known_hosts file.
 */
final class DestinationStoreTest extends TestCase
{
    private DestinationFakes $f;

    protected function setUp(): void
    {
        $this->f = new DestinationFakes();
        $this->f->keys = [
            'backup.example.test' => DestinationFakes::KEY,
            'sftp2.example.test' => DestinationFakes::OTHER_KEY,
        ];
    }

    protected function tearDown(): void
    {
        $this->f->remove();
    }

    /** @param array<string, mixed> $values */
    private static function payload(array $values, string $fingerprint, ?int $rev = null): array
    {
        return ['rev' => $rev, 'values' => $values, 'fingerprint' => $fingerprint];
    }

    private function addFirst(): array
    {
        $out = $this->f->save()->add('admin', self::payload(DestinationFakes::VALUES, DestinationFakes::FINGERPRINT));
        self::assertTrue($out['ok'], $out['message']);

        return $out['record'];
    }

    public function testAddWritesTheRecordAndItsOwnKnownHostsAndReadsThemBack(): void
    {
        $record = $this->addFirst();

        self::assertSame('d1', $record['id']);
        self::assertSame(1, $record['rev']);
        self::assertSame('sftp', $record['type']);
        self::assertSame('provider', $record['owner']);
        self::assertSame(['host' => 'backup.example.test', 'port' => 22, 'user' => 'relical', 'path' => 'relical'], $record['sftp']);
        self::assertSame(['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Connected.'], $record['last_test']);
        self::assertSame('admin', $record['changed_by']);

        $store = $this->f->store();
        self::assertSame($record, $store->get('d1'));
        self::assertSame([$record], $store->all());
        self::assertNull($store->get('d2'));
        self::assertSame('backup.example.test ssh-ed25519 ' . DestinationFakes::KEY . "\n", $store->pinnedLine('d1'));
        self::assertSame($this->f->dir . '/etc/ssh/known_hosts.d1', $store->destination('d1')->knownHosts);
        self::assertSame(0600, fileperms($this->f->dir . '/etc/destinations/d1.json') & 0777);
        self::assertSame(0600, fileperms($this->f->dir . '/etc/ssh/known_hosts.d1') & 0777);
        self::assertSame(0700, fileperms($this->f->dir . '/etc/destinations') & 0777);
        // The record's file is read as strictly as it is written.
        self::assertSame($record, DestinationRecord::decode((string) file_get_contents($this->f->dir . '/etc/destinations/d1.json'), 'd1'));
        self::assertSame(['etc/destinations/d1.json', 'etc/ssh/known_hosts.d1'], $this->f->files());

        $audit = $this->f->auditLines();
        self::assertCount(1, $audit);
        self::assertSame('destination-add', $audit[0]['kind']);
        self::assertSame('d1', $audit[0]['destination']);
        self::assertSame('ok', $audit[0]['result']);
        self::assertSame(DestinationFakes::FINGERPRINT, $audit[0]['after']['host_key']);
    }

    /** @return iterable<string, array{string}> the presets the slice 1 and slice 2 lab packages wrote */
    public static function oldPresets(): iterable
    {
        yield 'none' => ['none'];
        yield 'hetzner' => ['hetzner'];
    }

    /**
     * A destination has no preset (the owner, 12 November 2026). A record
     * an earlier package wrote with one still reads, lists as SFTP, opens
     * on its page, tests and serves a job, and is not rewritten by being
     * read; its next save writes it without the key, one revision on, as
     * any save.
     *
     * @dataProvider oldPresets
     */
    public function testARecordWithAPresetFromAnEarlierPackageWorksAndItsNextSaveDropsTheKey(string $preset): void
    {
        $record = $this->addFirst();
        self::assertArrayNotHasKey('preset', $record, 'a new record has no preset');
        $path = $this->f->dir . '/etc/destinations/d1.json';
        self::assertStringNotContainsString('preset', (string) file_get_contents($path));
        $old = [];
        foreach ($record as $key => $value) {
            $old[$key] = $value;
            if ($key === 'type') {
                $old['preset'] = $preset;
            }
        }
        file_put_contents($path, DestinationRecord::encode($old));
        $bytes = (string) file_get_contents($path);
        self::assertStringContainsString('"preset": "' . $preset . '"', $bytes);

        $store = $this->f->store();
        self::assertSame($record, $store->get('d1'));
        self::assertSame([$record], $store->all());
        self::assertSame($record, DestinationRecord::decode($bytes, 'd1'));
        $zone = new \DateTimeZone('UTC');
        self::assertSame('SFTP', DestinationsView::rows($store->all(), static fn (string $id): string => '/' . $id, $zone)[0]['type']);
        self::assertSame(
            ['dest_name' => 'Backup host', 'dest_host' => 'backup.example.test', 'dest_port' => '22', 'dest_user' => 'relical', 'dest_path' => 'relical'],
            array_column(DestinationsView::formFields($store->require('d1')), 'value', 'name'),
            'its page opens with its values'
        );
        self::assertSame('backup.example.test', $store->destination('d1')->host, 'a job reaches it');
        $config = ConfigWriter::render(ConfigWriter::input(ConfigWriterTest::unsavedSettings(), $store->all(), [ConfigWriterTest::jobRecord('d1')]), 'host.example.test');
        self::assertSame('sftp:relical@backup.example.test:relical/{subscription}', $config['destinations']['d1']['repository'], 'a job reaches it through the configuration');
        clearstatcache();
        self::assertSame($bytes, file_get_contents($path), 'reading it rewrites nothing');

        $test = $this->f->save()->testSaved('d1', 'admin');
        self::assertTrue($test['ok'], $test['message']);

        $out = $this->f->save()->set('d1', 'admin', self::payload(['name' => 'Renamed'] + DestinationFakes::VALUES, '', 1));
        self::assertTrue($out['ok'], $out['message']);
        self::assertSame(2, $out['record']['rev']);
        self::assertArrayNotHasKey('preset', $out['record']);
        $written = (string) file_get_contents($path);
        self::assertStringNotContainsString('preset', $written);
        self::assertSame(array_replace($record, ['rev' => 2, 'name' => 'Renamed']), DestinationRecord::decode($written, 'd1'));
    }

    /** A page opened before the upgrade still sends its preset: the save is taken and the key dropped. */
    public function testASavePayloadWithAPresetIsTakenAndTheKeyDropped(): void
    {
        foreach (['none', 'hetzner'] as $preset) {
            $json = '{"rev":2,"name":"Backup host","preset":"' . $preset . '","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}';
            self::assertSame(['rev' => 2, 'values' => DestinationFakes::VALUES, 'fingerprint' => ''], DestinationRecord::savePayload($json, true), $preset);
        }
        $json = '{"name":"Backup host","preset":"none","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}';
        self::assertSame(['rev' => null, 'values' => DestinationFakes::VALUES, 'fingerprint' => ''], DestinationRecord::savePayload($json, false));
        self::assertSame(['name', 'host', 'port', 'user', 'path'], DestinationRecord::FIELDS);
        self::assertStringNotContainsString('preset', DestinationsView::savePayload(DestinationFakes::VALUES, '', 2));
    }

    public function testTheTestRunsWithOnlyTheCheckedKeyInAFileOfItsOwnThatIsRemovedAfterwards(): void
    {
        $this->addFirst();

        self::assertCount(1, $this->f->tests);
        $test = $this->f->tests[0];
        self::assertStringStartsWith($this->f->dir . '/etc/ssh/.known_hosts.test-', $test['known_hosts']);
        self::assertSame('backup.example.test ssh-ed25519 ' . DestinationFakes::KEY . "\n", $test['content']);
        self::assertFileDoesNotExist($test['known_hosts']);
    }

    public function testAFailedTestKeepsNothing(): void
    {
        $this->f->answer = ['ok' => false, 'message' => 'The connection to relical@backup.example.test:relical (port 22) failed (exit 255): Permission denied (publickey).'];

        $out = $this->f->save()->add('admin', self::payload(DestinationFakes::VALUES, DestinationFakes::FINGERPRINT));

        self::assertFalse($out['ok']);
        self::assertNull($out['record']);
        self::assertStringContainsString('Permission denied (publickey)', $out['message']);
        self::assertSame([], $this->f->files(), 'no record, no known_hosts file, no test file');
        self::assertSame([], $this->f->store()->all());
        $audit = $this->f->auditLines();
        self::assertCount(1, $audit, 'the failed test is audited');
        self::assertSame('destination-add', $audit[0]['kind']);
        self::assertNull($audit[0]['destination']);
        self::assertNull($audit[0]['after']);
        self::assertStringStartsWith('failed: The connection to relical@backup.example.test', $audit[0]['result']);
    }

    public function testAChangeWhoseTestFailsLeavesTheRecordAndItsKeyAsTheyWere(): void
    {
        $this->addFirst();
        $before = $this->f->files();
        $record = (string) file_get_contents($this->f->dir . '/etc/destinations/d1.json');
        $known = (string) file_get_contents($this->f->dir . '/etc/ssh/known_hosts.d1');
        $this->f->keys['other.example.test'] = DestinationFakes::OTHER_KEY;
        $this->f->answer = ['ok' => false, 'message' => 'No answer.'];

        $out = $this->f->save()->set('d1', 'admin', self::payload(['host' => 'other.example.test'] + DestinationFakes::VALUES, DestinationFakes::OTHER_FINGERPRINT, 1));

        self::assertFalse($out['ok']);
        self::assertSame($before, $this->f->files());
        self::assertSame($record, file_get_contents($this->f->dir . '/etc/destinations/d1.json'));
        self::assertSame($known, file_get_contents($this->f->dir . '/etc/ssh/known_hosts.d1'));
    }

    public function testAKeyThatIsNotTheCheckedOneStoresNothing(): void
    {
        $out = $this->f->save()->add('admin', self::payload(DestinationFakes::VALUES, DestinationFakes::OTHER_FINGERPRINT));

        self::assertFalse($out['ok']);
        self::assertStringContainsString('not the one confirmed', $out['message']);
        self::assertSame([], $this->f->tests, 'not even tested');
        self::assertSame([], $this->f->files());
    }

    public function testAHostThatOffersNoKeyStoresNothing(): void
    {
        $out = $this->f->save()->add('admin', self::payload(['host' => 'silent.example.test'] + DestinationFakes::VALUES, DestinationFakes::FINGERPRINT));

        self::assertFalse($out['ok']);
        self::assertStringContainsString('did not offer an ed25519 host key', $out['message']);
        self::assertSame([], $this->f->files());
    }

    public function testSavingANewDestinationNeedsACheckedHostKey(): void
    {
        try {
            $this->f->save()->add('admin', self::payload(DestinationFakes::VALUES, ''));
            self::fail('saved without a checked host key');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationSave::CHECK_FIRST, $e->getMessage());
        }
        self::assertSame([], $this->f->files());
    }

    public function testPinningASecondDestinationLeavesTheFirstKnownHostsFileByteIdentical(): void
    {
        // The 0.3.0 destination's own file, as hostkey.php pinned it.
        $legacy = $this->f->dir . '/etc/ssh/known_hosts';
        mkdir(dirname($legacy), 0700, true);
        file_put_contents($legacy, "[sftp2.example.test]:23 ssh-ed25519 " . DestinationFakes::OTHER_KEY . "\n");
        $legacyBefore = (string) file_get_contents($legacy);
        $this->addFirst();
        $first = $this->f->dir . '/etc/ssh/known_hosts.d1';
        $firstBefore = (string) file_get_contents($first);
        $firstInode = fileinode($first);

        $out = $this->f->save()->add('admin', self::payload(DestinationFakes::BOX, DestinationFakes::OTHER_FINGERPRINT));

        self::assertTrue($out['ok']);
        self::assertSame('d2', $out['record']['id']);
        clearstatcache();
        self::assertSame($firstBefore, file_get_contents($first));
        self::assertSame($firstInode, fileinode($first), 'not even rewritten');
        self::assertSame($legacyBefore, file_get_contents($legacy));
        self::assertSame(
            '[sftp2.example.test]:23 ssh-ed25519 ' . DestinationFakes::OTHER_KEY . "\n",
            file_get_contents($this->f->dir . '/etc/ssh/known_hosts.d2')
        );
    }

    public function testAChangeBuiltFromAnOlderRevisionIsRefused(): void
    {
        $this->addFirst();
        $out = $this->f->save()->set('d1', 'admin', self::payload(['name' => 'Renamed'] + DestinationFakes::VALUES, '', 1));
        self::assertTrue($out['ok']);
        self::assertSame(2, $out['record']['rev']);
        self::assertSame('Renamed', $out['record']['name']);
        $tested = count($this->f->tests);
        $before = (string) file_get_contents($this->f->dir . '/etc/destinations/d1.json');

        try {
            $this->f->save()->set('d1', 'admin', self::payload(['name' => 'Stale'] + DestinationFakes::VALUES, '', 1));
            self::fail('a stale revision was accepted');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationStore::STALE, $e->getMessage());
        }
        self::assertSame($tested, count($this->f->tests), 'refused before anything connects');
        self::assertSame($before, file_get_contents($this->f->dir . '/etc/destinations/d1.json'));
        $refused = $this->f->auditLines()[2];
        self::assertSame('destination-set', $refused['kind']);
        self::assertSame('d1', $refused['destination']);
        self::assertSame('refused: ' . DestinationStore::STALE, $refused['result']);

        // The store refuses it on its own as well, and audits the refusal.
        try {
            $this->f->store()->set('d1', 'admin', 1, DestinationFakes::VALUES, 'x', ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => '']);
            self::fail('the store accepted a stale revision');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationStore::STALE, $e->getMessage());
        }
        self::assertCount(4, $this->f->auditLines());
        $last = $this->f->auditLines()[3];
        self::assertSame('destination-set', $last['kind']);
        self::assertSame('refused: ' . DestinationStore::STALE, $last['result']);
    }

    public function testAnUnchangedHostKeepsItsPinnedKeyWithoutACheck(): void
    {
        $this->addFirst();
        $this->f->keys = [];
        $out = $this->f->save()->set('d1', 'admin', self::payload(['path' => 'other'] + DestinationFakes::VALUES, '', 1));

        self::assertTrue($out['ok'], $out['message']);
        self::assertSame('other', $out['record']['sftp']['path']);
        self::assertSame('backup.example.test ssh-ed25519 ' . DestinationFakes::KEY . "\n", $this->f->store()->pinnedLine('d1'));

        // A changed host or port needs a check.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(DestinationSave::CHECK_FIRST);
        $this->f->save()->set('d1', 'admin', self::payload(['port' => 2222] + DestinationFakes::VALUES, '', 2));
    }

    public function testANameIsUsedOnce(): void
    {
        $this->addFirst();
        try {
            $this->f->save()->add('admin', self::payload(['name' => 'BACKUP HOST'] + DestinationFakes::BOX, DestinationFakes::OTHER_FINGERPRINT));
            self::fail('a taken name was accepted');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationStore::NAME_TAKEN, $e->getMessage());
        }
        $last = $this->f->auditLines()[1];
        self::assertSame('destination-add', $last['kind']);
        self::assertSame('admin', $last['actor']);
        self::assertSame('refused: ' . DestinationStore::NAME_TAKEN, $last['result']);
    }

    public function testEachRefusalAndFailedTestOfAChangeIsAudited(): void
    {
        $this->addFirst();
        $this->f->keys['other.example.test'] = DestinationFakes::OTHER_KEY;

        // A changed host without a checked key.
        try {
            $this->f->save()->set('d1', 'admin', self::payload(['host' => 'other.example.test'] + DestinationFakes::VALUES, '', 1));
            self::fail('a changed host was saved without a checked key');
        } catch (InvalidArgumentException $e) {
            self::assertSame(DestinationSave::CHECK_FIRST, $e->getMessage());
        }
        // A key that is not the checked one.
        $out = $this->f->save()->set('d1', 'admin', self::payload(['host' => 'other.example.test'] + DestinationFakes::VALUES, DestinationFakes::FINGERPRINT, 1));
        self::assertFalse($out['ok']);
        // A failed test.
        $this->f->answer = ['ok' => false, 'message' => 'No answer.'];
        $out = $this->f->save()->set('d1', 'admin', self::payload(['host' => 'other.example.test'] + DestinationFakes::VALUES, DestinationFakes::OTHER_FINGERPRINT, 1));
        self::assertFalse($out['ok']);

        $lines = array_slice($this->f->auditLines(), 1);
        self::assertSame(['destination-set', 'destination-set', 'destination-set'], array_column($lines, 'kind'));
        self::assertSame(['d1', 'd1', 'd1'], array_column($lines, 'destination'));
        self::assertSame('refused: ' . DestinationSave::CHECK_FIRST, $lines[0]['result']);
        self::assertStringStartsWith('failed: ', $lines[1]['result']);
        self::assertStringContainsString('not the one confirmed', $lines[1]['result']);
        self::assertSame('failed: No answer.', $lines[2]['result']);
        self::assertSame(1, $this->f->store()->get('d1')['rev'], 'nothing was changed');
    }

    public function testAWriteWaitsForTheDestinationsLockAndThenIsRefusedAsBusy(): void
    {
        $this->addFirst();
        $before = $this->f->files();
        $record = (string) file_get_contents($this->f->dir . '/etc/destinations/d1.json');
        $lock = fopen($this->f->dir . '/etc/destinations.lock', 'c');
        self::assertNotFalse($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        $test = ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Connected.'];
        try {
            foreach ([
                'add' => fn () => $this->f->store()->add('admin', DestinationFakes::BOX, '[sftp2.example.test]:23 ssh-ed25519 ' . DestinationFakes::OTHER_KEY . "\n", $test),
                'set' => fn () => $this->f->store()->set('d1', 'admin', 1, ['name' => 'Renamed'] + DestinationFakes::VALUES, 'backup.example.test ssh-ed25519 ' . DestinationFakes::KEY . "\n", $test),
            ] as $what => $write) {
                $started = microtime(true);
                try {
                    $write();
                    self::fail($what . ' wrote while another writer held the lock');
                } catch (SettingsBusy $e) {
                    self::assertStringStartsWith('busy:', $e->getMessage());
                }
                self::assertGreaterThanOrEqual(0.25, microtime(true) - $started, $what . ' waited for the lock');
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        self::assertSame($before, $this->f->files());
        self::assertSame($record, file_get_contents($this->f->dir . '/etc/destinations/d1.json'));

        // Once the lock is free the same write goes through.
        $out = $this->f->save()->set('d1', 'admin', self::payload(['name' => 'Renamed'] + DestinationFakes::VALUES, '', 1));
        self::assertTrue($out['ok'], $out['message']);
    }

    public function testAChangeWhoseRecordCannotBeWrittenPutsTheEarlierKeyBack(): void
    {
        $this->addFirst();
        $known = $this->f->dir . '/etc/ssh/known_hosts.d1';
        $knownBefore = (string) file_get_contents($known);
        $record = (string) file_get_contents($this->f->dir . '/etc/destinations/d1.json');
        $this->f->keys['other.example.test'] = DestinationFakes::OTHER_KEY;
        $this->f->failRecordWrite = true;

        try {
            $this->f->save()->set('d1', 'admin', self::payload(['host' => 'other.example.test'] + DestinationFakes::VALUES, DestinationFakes::OTHER_FINGERPRINT, 1));
            self::fail('the change was reported as saved');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('could not write', $e->getMessage());
        }

        self::assertSame($knownBefore, file_get_contents($known), 'the earlier key is pinned again');
        self::assertSame($record, file_get_contents($this->f->dir . '/etc/destinations/d1.json'));
        self::assertStringStartsWith('failed: could not write', array_slice($this->f->auditLines(), -1)[0]['result']);
    }

    public function testANewRecordThatCannotBeWrittenLeavesNoKeyBehind(): void
    {
        $this->f->failRecordWrite = true;

        try {
            $this->f->save()->add('admin', self::payload(DestinationFakes::VALUES, DestinationFakes::FINGERPRINT));
            self::fail('the destination was reported as saved');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('could not write', $e->getMessage());
        }

        self::assertSame([], $this->f->files());
    }

    /** @return iterable<string, array{string, mixed, string}> */
    public static function badFields(): iterable
    {
        yield 'no name' => ['name', ' ', 'Name is required'];
        yield 'a name with a tag' => ['name', 'Box <b>', 'Name may be at most'];
        yield 'a long name' => ['name', str_repeat('x', 65), 'Name may be at most'];
        yield 'no host' => ['host', '', 'Host is required'];
        yield 'an option as host' => ['host', '-oProxyCommand=id', 'Host must be a lower-case host name'];
        yield 'an upper-case host' => ['host', 'Box.example.test', 'Host must be a lower-case host name'];
        yield 'port 0' => ['port', 0, 'Port must be between 1 and 65535'];
        yield 'port too high' => ['port', 70000, 'Port must be between 1 and 65535'];
        yield 'no user' => ['user', '', 'User is required'];
        yield 'a user with @' => ['user', 'a@b', 'User must be lower-case letters'];
        yield 'no path' => ['path', '', 'Path is required'];
        yield 'a path with ..' => ['path', 'relical/../x', 'Path must not have an empty, "." or ".." part'];
        yield 'a reserved path' => ['path', 'relical/_archive', 'Path must not have'];
        yield 'a path with a space' => ['path', 'my backups', 'Path may hold only'];
    }

    /** @dataProvider badFields */
    public function testEachBadFieldIsRefusedAndNothingIsStored(string $field, mixed $value, string $message): void
    {
        $values = [$field => $value] + DestinationFakes::VALUES;
        $errors = DestinationRecord::errors($values);
        self::assertSame([$field], array_keys($errors));
        self::assertStringStartsWith($message, $errors[$field]);
        self::assertStringNotContainsString('Storage Box', $errors[$field]);

        try {
            $this->f->store()->add('admin', $values, 'backup.example.test ssh-ed25519 ' . DestinationFakes::KEY . "\n", ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => '']);
            self::fail('the store accepted a bad ' . $field);
        } catch (InvalidArgumentException $e) {
            self::assertStringStartsWith($message, $e->getMessage());
        }
        self::assertSame([], $this->f->files());
        self::assertStringStartsWith('refused: ' . $message, $this->f->auditLines()[0]['result']);
    }

    public function testTheStoreKeepsOnlyARecordWhoseTestPassed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->f->store()->add('admin', DestinationFakes::VALUES, 'x', ['time' => DestinationFakes::NOW, 'ok' => false, 'message' => 'no']);
    }

    public function testOnlyRootWrites(): void
    {
        $this->f->root = false;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('only as root');
        $this->f->store()->add('admin', DestinationFakes::VALUES, 'x', ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => '']);
    }

    public function testATestOfTheSavedDestinationIsKeptWithoutANewRevision(): void
    {
        $this->addFirst();
        $record = $this->f->store()->recordTest('d1', 'root', DestinationRecord::test('2026-11-11T10:00:00Z', false, "Permission denied\n(publickey)."));

        self::assertSame(1, $record['rev']);
        self::assertSame(['time' => '2026-11-11T10:00:00Z', 'ok' => false, 'message' => 'Permission denied (publickey).'], $record['last_test']);
        self::assertSame($record, $this->f->store()->get('d1'));
        self::assertSame('destination-test', $this->f->auditLines()[1]['kind']);
    }

    public function testATestOfTypedValuesStoresNothing(): void
    {
        $out = $this->f->save()->test(['id' => null, 'connection' => array_diff_key(DestinationFakes::VALUES, ['name' => 1]), 'fingerprint' => DestinationFakes::FINGERPRINT]);

        self::assertSame(['ok' => true, 'message' => 'Connected.'], $out);
        self::assertSame([], $this->f->files());
    }

    public function testHostKeyCheckSaysWhetherTheRecordHasThatKeyPinned(): void
    {
        $save = $this->f->save();
        self::assertSame(
            ['host' => 'backup.example.test', 'port' => 22, 'fingerprint' => DestinationFakes::FINGERPRINT, 'pinned' => false],
            $save->scan(['id' => null, 'host' => 'backup.example.test', 'port' => 22])
        );
        $this->addFirst();
        self::assertTrue($save->scan(['id' => 'd1', 'host' => 'backup.example.test', 'port' => 22])['pinned']);
        self::assertFalse($save->scan(['id' => 'd1', 'host' => 'sftp2.example.test', 'port' => 22])['pinned']);
        self::assertSame(['etc/destinations/d1.json', 'etc/ssh/known_hosts.d1'], $this->f->files(), 'a check writes nothing');
    }

    public function testAnUnreadableRecordIsNeverOverwritten(): void
    {
        $this->addFirst();
        $path = $this->f->dir . '/etc/destinations/d1.json';
        file_put_contents($path, '{"id": "d1"}');

        try {
            $this->f->store()->all();
            self::fail('read a broken record');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('cannot be read', $e->getMessage());
        }
        try {
            $this->f->save()->set('d1', 'admin', self::payload(DestinationFakes::VALUES, '', 1));
            self::fail('changed a broken record');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('cannot be read', $e->getMessage());
        }
        self::assertSame('{"id": "d1"}', file_get_contents($path));
    }
}
