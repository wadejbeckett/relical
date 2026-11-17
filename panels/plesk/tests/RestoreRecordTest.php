<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\RestoreRecord;
use PHPUnit\Framework\TestCase;

final class RestoreRecordTest extends TestCase
{
    private const ID = '20261029104000-0123456789abcdef01234567';
    private const NOW = 1793275200;
    private const ARGS = ['restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', 'abcdef12', '--path', 'httpdocs'];

    public function testARunningRecordNamesTheRequest(): void
    {
        $record = RestoreRecord::running(self::ID, self::ARGS, self::NOW);

        self::assertSame('example.test', $record['subscription']);
        self::assertSame('files', $record['unit']);
        self::assertSame(['snapshot' => 'abcdef12', 'path' => 'httpdocs'], $record['request']);
        self::assertSame('running', $record['state']);
        self::assertSame(gmdate(DATE_ATOM, self::NOW), $record['started']);
    }

    public function testOnlyACustomerRestoreIsRecorded(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RestoreRecord::running(self::ID, ['restore', '--subscription', '_server', '--unit', 'panel-config'], self::NOW);
    }

    public function testDoneNeedsExitZeroAndRestoredTo(): void
    {
        $record = RestoreRecord::running(self::ID, self::ARGS, self::NOW);
        $out = '{"subscription":"example.test","unit":"files","restored_to":"/var/www/vhosts/example.test/restored-2026-10-28-abcdef12","files":3,"bytes":2048}';

        $done = RestoreRecord::finished($record, 0, $out, '', false, self::NOW + 5);
        self::assertSame('done', $done['state']);
        self::assertSame(3, $done['result']['files']);

        self::assertSame('failed', RestoreRecord::finished($record, 0, '{"files":3}', '', false, self::NOW)['state']);
        self::assertSame('failed', RestoreRecord::finished($record, 1, $out, '', false, self::NOW)['state']);
        self::assertSame('failed', RestoreRecord::finished($record, 0, $out, '', true, self::NOW)['state']);
    }

    public function testTheFailureReasonComesFromTheCoreThenStderr(): void
    {
        $record = RestoreRecord::running(self::ID, self::ARGS, self::NOW);

        self::assertSame('no backup snapshots', RestoreRecord::finished($record, 1, '{"error": "no backup snapshots"}', 'x', false, self::NOW)['error']);
        self::assertSame('last line', RestoreRecord::finished($record, 2, '', "first\nlast line\n", false, self::NOW)['error']);
        self::assertSame('exit 1', RestoreRecord::finished($record, 1, '', '', false, self::NOW)['error']);
        self::assertSame('the restore did not finish in time', RestoreRecord::finished($record, -1, '', '', true, self::NOW)['error']);
    }

    public function testViewOfADoneFilesRestore(): void
    {
        $record = RestoreRecord::finished(
            RestoreRecord::running(self::ID, self::ARGS, self::NOW),
            0,
            '{"restored_to":"/var/www/vhosts/example.test/restored-2026-10-28-abcdef12","files":1,"bytes":2048}',
            '',
            false,
            self::NOW
        );
        $view = RestoreRecord::view($record, 'example.test', self::NOW, self::NOW, false);

        self::assertSame('done', $view['state']);
        self::assertSame('restored-2026-10-28-abcdef12', $view['location']);
        self::assertSame('1 file, ' . \Noiz\Relical\Status::bytes(2048), $view['count']);
        self::assertFalse($view['refresh']);
    }

    private const CONFIG = 'cccccccc00000000000000000000000000000000000000000000000000000003';
    private const CONFIG_ARGS = ['restore', '--subscription', 'example.test', '--unit', 'panel-config', '--snapshot', self::CONFIG, '--job', 'j1'];
    private const CONFIG_FILE = '/var/lib/relical/restore/panel-config-2026-10-20-cccccccc.tar';

    /** @return array<string, mixed> a done record of Save as a file */
    private static function configDone(): array
    {
        return RestoreRecord::finished(
            RestoreRecord::running(self::ID, self::CONFIG_ARGS, self::NOW, true),
            0,
            '{"subscription":"example.test","unit":"panel-config","snapshot":"' . self::CONFIG . '","restored_to":"' . self::CONFIG_FILE . '","bytes":81920,"note":"x"}',
            '',
            false,
            self::NOW
        );
    }

    /**
     * Save as a file (SCREENS-4 7) is an administrator's restore: its
     * record keeps the snapshot and the job; a customer's never records.
     */
    public function testAnAdministratorsPleskConfigurationRestoreIsRecorded(): void
    {
        $record = RestoreRecord::running(self::ID, self::CONFIG_ARGS, self::NOW, true);
        self::assertSame('panel-config', $record['unit']);
        self::assertSame(['snapshot' => self::CONFIG, 'job' => 'j1'], $record['request']);
        self::assertTrue($record['by_admin']);
        self::assertSame('done', self::configDone()['state']);

        $this->expectException(InvalidArgumentException::class);
        RestoreRecord::running(self::ID, self::CONFIG_ARGS, self::NOW, false);
    }

    /**
     * The status page of a done Plesk configuration restore: the file's
     * whole path is its location; a customer never reads such a record
     * (rule 26), it reads as missing.
     */
    public function testViewOfADonePleskConfigurationRestore(): void
    {
        $view = RestoreRecord::view(self::configDone(), 'example.test', self::NOW, self::NOW, true);
        self::assertSame('done', $view['state']);
        self::assertSame('panel-config', $view['unit']);
        self::assertSame(self::CONFIG_FILE, $view['location']);
        self::assertSame(self::CONFIG_FILE, $view['restored_to']);
        self::assertSame(self::CONFIG_FILE, RestoreRecord::location('panel-config', self::CONFIG_FILE));

        $customer = RestoreRecord::view(self::configDone(), 'example.test', self::NOW, self::NOW, false);
        self::assertSame('missing', $customer['state']);
        self::assertSame('', $customer['location']);
        $failed = RestoreRecord::failed(RestoreRecord::running(self::ID, self::CONFIG_ARGS, self::NOW, true), 'snapshot cccccccc not found', self::NOW);
        self::assertSame('missing', RestoreRecord::view($failed, 'example.test', self::NOW, self::NOW, false)['state']);
        self::assertSame('snapshot cccccccc not found', RestoreRecord::view($failed, 'example.test', self::NOW, self::NOW, true)['error']);
    }

    /**
     * The four paragraphs' values (SCREENS-4 7): {path} the file, {key} the
     * subscription's own key, {time} the restore point's time in the fact
     * form from the job's restore points, or else the date the file's name
     * carries.
     */
    public function testThePleskConfigurationFileFacts(): void
    {
        $view = RestoreRecord::view(self::configDone(), 'example.test', self::NOW, self::NOW, true);
        $points = [
            ['id' => 'ffffffff00000000', 'short' => 'ffffffff', 'fact' => '27 Oct 2026 23:05'],
            ['id' => self::CONFIG, 'short' => 'cccccccc', 'fact' => '20 Oct 2026 23:05'],
        ];
        $facts = RestoreRecord::configFile($view, 'example.test', $points);
        self::assertSame([
            'subscription' => 'example.test',
            'time' => '20 Oct 2026 23:05',
            'path' => self::CONFIG_FILE,
            'key' => '/etc/relical/keys/example.test.key',
        ], $facts);

        self::assertSame('20 Oct 2026', RestoreRecord::configFile($view, 'example.test', null)['time'], 'the points could not be read');
        self::assertSame('20 Oct 2026', RestoreRecord::configFile($view, 'example.test', [$points[0]])['time'], 'the point is gone');
        $odd = ['restored_to' => '/var/lib/relical/restore/odd.tar', 'location' => '/var/lib/relical/restore/odd.tar'] + $view;
        self::assertSame('cccccccc', RestoreRecord::configFile($odd, 'example.test', null)['time'], 'no date in the name: the short id');
    }

    public function testLocations(): void
    {
        self::assertSame('Restored 2026-10-28 abcdef12', RestoreRecord::location('mail', 'Restored 2026-10-28 abcdef12'));
        self::assertSame('Restored 2026-10-28 abcdef12', RestoreRecord::location('mail', 'INBOX.Restored 2026-10-28 abcdef12'));
        self::assertSame('restored-2026-10-28-abcdef12/example_wp.sql', RestoreRecord::location('db', '/var/www/vhosts/example.test/restored-2026-10-28-abcdef12/example_wp.sql'));
    }

    public function testARecordOfAnotherSubscriptionReadsAsMissing(): void
    {
        $record = RestoreRecord::running(self::ID, self::ARGS, self::NOW);

        self::assertSame('missing', RestoreRecord::view($record, 'other.example.test', self::NOW, self::NOW, false)['state']);
        self::assertSame('missing', RestoreRecord::view($record, 'other.example.test', self::NOW, self::NOW, true)['state']);
        self::assertSame('running', RestoreRecord::view($record, 'example.test', self::NOW, self::NOW, false)['state']);
        self::assertTrue(RestoreRecord::view($record, 'example.test', self::NOW, self::NOW, false)['refresh']);
    }

    public function testNoRecordIsStartingOnlyJustAfterTheStart(): void
    {
        self::assertSame('starting', RestoreRecord::view(null, 'example.test', self::NOW, self::NOW + 10, false)['state']);
        self::assertSame('missing', RestoreRecord::view(null, 'example.test', self::NOW, self::NOW + 600, false)['state']);
        self::assertSame('missing', RestoreRecord::view(null, 'example.test', null, self::NOW, false)['state']);
    }

    public function testACustomerSeesOnlyPlainErrors(): void
    {
        $record = RestoreRecord::failed(RestoreRecord::running(self::ID, self::ARGS, self::NOW), 'Fatal: unable to open repository at sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/example.test', self::NOW);

        $customer = RestoreRecord::view($record, 'example.test', self::NOW, self::NOW, false);
        self::assertSame('failed', $customer['state']);
        self::assertStringNotContainsString('storagebox', $customer['error']);
        self::assertStringContainsString('Nothing was changed', $customer['error']);

        $admin = RestoreRecord::view($record, 'example.test', self::NOW, self::NOW, true);
        self::assertStringContainsString('sftp:u000000-sub1', $admin['error']);
    }

    public function testPlainCoreErrorsReachTheCustomer(): void
    {
        self::assertSame(
            'Folder "Restored-x" already exists in info@example.test (delete or rename it).',
            RestoreRecord::customerError('folder "Restored-x" already exists in info@example.test (delete or rename it)')
        );
        self::assertSame('No backup snapshots.', RestoreRecord::customerError('no backup snapshots'));
        self::assertSame(RestoreRecord::BUSY, RestoreRecord::customerError(RestoreRecord::BUSY));
        self::assertSame(RestoreRecord::SERVER_BUSY, RestoreRecord::customerError(RestoreRecord::SERVER_BUSY));
        self::assertStringContainsString('Contact your hosting provider', RestoreRecord::customerError('repository at sftp:x already exists'));
        self::assertStringContainsString('Contact your hosting provider', RestoreRecord::customerError('home /var/www/vhosts/example.test is owned by uid 0'));
    }

    /**
     * The core's exact words (core/internal/restic/runner.go LockedMessage,
     * restore/restore.go, restore/files.go, restore/webspace.go), as a
     * customer of example.test sees them.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function coreErrors(): iterable
    {
        yield 'locked by a check or prune' => [
            'restic restore: the backup is being checked or pruned, try again in a few minutes (exit 11: repo already locked, waiting up to 2m0s for the lock | unable to create lock in backend: repository is already locked by PID 4242 on host.example.test by root (UID 0, GID 0) | lock was created at 2026-10-29 02:00:01 (1m2s ago) | storage ID 1a2b3c4d)',
            RestoreRecord::LOCKED,
        ];
        yield 'mail folder not in the snapshot' => [
            'folder "INBOX.Old" is not in snapshot 1a2b3c4d of info@example.test',
            'Folder "INBOX.Old" is not in snapshot 1a2b3c4d of info@example.test.',
        ];
        yield 'mailbox not in the snapshot' => [
            'mailbox info@example.test is not in snapshot 1a2b3c4d',
            'Mailbox info@example.test is not in snapshot 1a2b3c4d.',
        ];
        yield 'path not in the snapshot' => [
            'path "httpdocs/old.php" is not in snapshot 1a2b3c4d',
            'Path "httpdocs/old.php" is not in snapshot 1a2b3c4d.',
        ];
        yield 'left over by an interrupted restore' => [
            "/var/www/vhosts/example.test/restored-2026-10-29-1a2b3c4d already exists and is still owned by root: it is left from a restore of this snapshot that was interrupted; ask the server's administrator to remove it, then restore again",
            "/var/www/vhosts/example.test/restored-2026-10-29-1a2b3c4d already exists and is still owned by root: it is left from a restore of this snapshot that was interrupted; ask the server's administrator to remove it, then restore again.",
        ];
        yield 'an earlier restore of this snapshot' => [
            '/var/www/vhosts/example.test/restored-2026-10-29-1a2b3c4d already exists (it may be from an earlier, possibly incomplete restore of this snapshot); delete or rename it to restore this snapshot again',
            '/var/www/vhosts/example.test/restored-2026-10-29-1a2b3c4d already exists (it may be from an earlier, possibly incomplete restore of this snapshot); delete or rename it to restore this snapshot again.',
        ];
        yield 'a folder that appeared while the restore ran' => [
            "restored folder /var/www/vhosts/example.test/restored-2026-10-29-1a2b3c4d appeared in the webspace while the restore ran; nothing was replaced; ask the server's administrator",
            "Restored folder /var/www/vhosts/example.test/restored-2026-10-29-1a2b3c4d appeared in the webspace while the restore ran; nothing was replaced; ask the server's administrator.",
        ];
    }

    /** @dataProvider coreErrors */
    public function testCoreErrorsACustomerReads(string $core, string $shown): void
    {
        self::assertSame($shown, RestoreRecord::customerError($core, 'example.test'));
        $record = RestoreRecord::failed(RestoreRecord::running(self::ID, self::ARGS, self::NOW), $core, self::NOW);
        self::assertSame($shown, RestoreRecord::view($record, 'example.test', self::NOW, self::NOW, false)['error']);
    }

    /**
     * Allowlisted words that name more than the customer's subscription.
     *
     * @return iterable<string, array{string}>
     */
    public static function leakingErrors(): iterable
    {
        yield 'repository' => ['Fatal: create repository at sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/example.test failed: config file already exists'];
        yield 'sftp address' => ['folder "x" is not in snapshot 1a2b3c4d of sftp:u1@box'];
        yield 'relical config' => ['/etc/relical/keys/example.test.key already exists'];
        yield 'host name' => ['path "x" is not in snapshot 1a2b3c4d on host.example.test'];
        yield 'the word host' => ['folder "x" already exists on host web1'];
        yield 'another subscription' => ['/var/www/vhosts/other.test/restored-x already exists and is still owned by root: ask the server\'s administrator to remove it'];
        yield 'another subscription in a home path' => ['/var/www/vhosts/other.test/example.test/restored-x already exists'];
        yield 'a look-alike subscription' => ['/var/www/vhosts/example.test.evil/restored-x already exists'];
        yield 'a path outside any home' => ['/root/restored-x already exists'];
        yield 'another subscription\'s folder appeared' => ["restored folder /var/www/vhosts/other.test/restored-x appeared in the webspace while the restore ran; nothing was replaced; ask the server's administrator"];
        yield 'another domain' => ['mailbox info@example.test is not in snapshot 1a2b3c4d (other.test)'];
    }

    /** @dataProvider leakingErrors */
    public function testCoreErrorsNamingMoreStayHidden(string $core): void
    {
        self::assertStringContainsString('Contact your hosting provider', RestoreRecord::customerError($core, 'example.test'));
    }

    public function testAReadDuringACheckOrPruneSaysSo(): void
    {
        self::assertSame(RestoreRecord::LOCKED, RestoreRecord::customerReadError('restic snapshots: the backup is being checked or pruned, try again in a few minutes (exit 11: repository is already locked by PID 1 on host.example.test)'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function readErrors(): iterable
    {
        yield 'no key yet' => ['no key for example.test: no key file (/etc/relical/keys/example.test.key)', RestoreRecord::NO_BACKUPS_YET];
        yield 'no repository' => ['Fatal: repository does not exist: unable to open config file', RestoreRecord::NO_BACKUPS_YET];
        yield 'no snapshots' => ['no backup snapshots', RestoreRecord::NO_BACKUPS_YET];
        yield 'storage box down' => ['Fatal: unable to open repository at sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/example.test: ssh: connection refused', RestoreRecord::CANNOT_READ];
        yield 'anything else' => ['the server did not finish in time', RestoreRecord::CANNOT_READ];
        yield 'another page is reading' => [RestoreRecord::READ_BUSY, RestoreRecord::READ_BUSY];
        yield 'the server is busy reading' => [RestoreRecord::READ_SERVER_BUSY, RestoreRecord::READ_SERVER_BUSY];
    }

    /** @dataProvider readErrors */
    public function testReadErrorsACustomerSees(string $core, string $shown): void
    {
        self::assertSame($shown, RestoreRecord::customerReadError($core));
        self::assertStringNotContainsString('/etc/relical', $shown);
    }

    public function testWhenANewRestoreMayStart(): void
    {
        $free = ['running' => false, 'server_busy' => false, 'restored_folders' => 4];

        self::assertNull(RestoreRecord::startRefusal($free, 'files', false));
        self::assertSame(RestoreRecord::BUSY, RestoreRecord::startRefusal(['running' => true] + $free, 'mail', true));
        self::assertSame(RestoreRecord::SERVER_BUSY, RestoreRecord::startRefusal(['server_busy' => true] + $free, 'mail', false));
        self::assertSame(RestoreRecord::SERVER_BUSY, RestoreRecord::startRefusal(['server_busy' => true] + $free, 'files', true), 'the server cap holds for administrators too');
    }

    public function testFiveRestoredCopiesStopAFilesOrDatabaseRestore(): void
    {
        $full = ['running' => false, 'server_busy' => false, 'restored_folders' => 5];

        self::assertStringContainsString('already 5 restored copies', (string) RestoreRecord::startRefusal($full, 'files', false));
        self::assertNotNull(RestoreRecord::startRefusal($full, 'db', false));
        self::assertNull(RestoreRecord::startRefusal($full, 'mail', false), 'mail goes into the mailbox, not the home directory');
        self::assertNull(RestoreRecord::startRefusal($full, 'files', true), 'administrators are exempt');
    }

    /**
     * The screens ask restore-run.php, through relical-root and Plesk's
     * mod_wrapper, whether it accepts the start (`--check`) before they
     * start it detached: a detached start's refusal would go to /dev/null,
     * and the customer would see "running" and then "no restore with this
     * reference". A refusal is shown at once, as a plain sentence to a
     * customer and in the server's words to an administrator.
     */
    public function testARefusedStartIsShownAtOnce(): void
    {
        $accepted = ['code' => 0, 'data' => ['ok' => true], 'stdout' => "{\"ok\":true}\n", 'stderr' => '', 'timed_out' => false];
        self::assertNull(RestoreRecord::startError($accepted, false));
        self::assertNull(RestoreRecord::startError($accepted, true));

        $wrapper = ['code' => 1, 'data' => null, 'stdout' => '', 'stderr' => "relical-root: Command line argument number 15 contains unprintable characters\nSystem error 2: No such file or directory\n", 'timed_out' => false];
        self::assertSame(RestoreRecord::REFUSED_START, RestoreRecord::startError($wrapper, false));
        self::assertSame(
            'The restore was not started: relical-root: Command line argument number 15 contains unprintable characters; System error 2: No such file or directory',
            RestoreRecord::startError($wrapper, true)
        );

        $validation = ['code' => 2, 'data' => ['error' => 'refused: folder must be printable text of at most 255 bytes'], 'stdout' => '', 'stderr' => "refused: folder must be printable text of at most 255 bytes\n", 'timed_out' => false];
        self::assertSame(RestoreRecord::REFUSED_START, RestoreRecord::startError($validation, false));
        self::assertSame('The restore was not started: refused: folder must be printable text of at most 255 bytes', RestoreRecord::startError($validation, true));

        // Anything but a clear yes refuses; a check that did not answer in time is "try again later".
        $silent = ['code' => 0, 'data' => null, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        self::assertSame(RestoreRecord::REFUSED_START, RestoreRecord::startError($silent, false));
        self::assertSame('The restore was not started: exit 0', RestoreRecord::startError($silent, true));
        $slow = ['code' => -1, 'data' => null, 'stdout' => '', 'stderr' => '', 'timed_out' => true];
        self::assertSame(RestoreRecord::CANNOT_START, RestoreRecord::startError($slow, false));
        self::assertSame('The restore was not started: the server did not finish in time', RestoreRecord::startError($slow, true));

        self::assertStringNotContainsString('relical-root', RestoreRecord::REFUSED_START);
        self::assertStringContainsString('Nothing was restored', RestoreRecord::REFUSED_START);
    }

    public function testTheScreensCheckAStartBeforeTheyDetachIt(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/RestoreController.php');
        self::assertSame(1, preg_match('/private function start\(array \$args\): void\n    \{(.*?)\n    \}\n/s', $source, $m));
        $check = strpos($m[1], "RootScripts::run('restore-run.php', array_merge([Command::CHECK_FLAG, \$id]");
        $error = strpos($m[1], 'RestoreRecord::startError(');
        $detach = strpos($m[1], "RootScripts::startScriptInBackground('restore-run.php', array_merge([\$id]");
        self::assertIsInt($check, 'the start is checked through relical-root');
        self::assertIsInt($error);
        self::assertIsInt($detach);
        self::assertTrue($check < $error && $error < $detach, 'checked, and a refusal shown, before the detached start');
    }

    /**
     * The core's words for a mail restore that Dovecot left incomplete (the
     * folder is removed) and for an empty folder: plain, and the
     * customer's own folder names.
     */
    public function testTheMailRestoreChecksReachTheCustomer(): void
    {
        $short = 'the restore of alice@example.test brought back fewer messages than snapshot c73e5cd9 holds: "Projekte.Übersicht" 0 of 5, "Träger" 0 of 4; the incomplete folder "INBOX.Restored 2026-11-06 c73e5cd9" was removed, so nothing was restored';
        self::assertSame(ucfirst($short) . '.', RestoreRecord::customerError($short, 'example.test'));
        $empty = 'folder "INBOX.Trash" in snapshot c73e5cd9 of alice@example.test holds no messages; nothing to restore';
        self::assertSame(ucfirst($empty) . '.', RestoreRecord::customerError($empty, 'example.test'));
        $none = 'mailbox alice@example.test in snapshot c73e5cd9 holds no messages; nothing to restore';
        self::assertSame(ucfirst($none) . '.', RestoreRecord::customerError($none, 'example.test'));
        // When removing the incomplete folder failed too, the folder is
        // still there and doveadm's own words follow: an administrator's.
        $stuck = 'the restore of alice@example.test brought back fewer messages than snapshot c73e5cd9 holds: "Träger" 0 of 4; removing the incomplete folder "INBOX.Restored 2026-11-06 c73e5cd9" also failed: doveadm mailbox: signal: killed: ';
        self::assertStringContainsString('Contact your hosting provider', RestoreRecord::customerError($stuck, 'example.test'));
        self::assertStringContainsString('Contact your hosting provider', RestoreRecord::customerError($short . '; and more', 'example.test'));
        $ask = 'cannot tell whether Dovecot stores folder names in UTF-8 (doveadm config -h mailbox_list_utf8): doveadm config: exit status 89: doveconf: Fatal: x; nothing was restored';
        self::assertStringContainsString('Contact your hosting provider', RestoreRecord::customerError($ask, 'example.test'));
    }

    public function testAnUnreadableStateRefuses(): void
    {
        self::assertSame(RestoreRecord::CANNOT_START, RestoreRecord::startRefusal(null, 'mail', true));
        self::assertSame(RestoreRecord::CANNOT_START, RestoreRecord::startRefusal(['running' => false], 'mail', true));
        self::assertSame(RestoreRecord::CANNOT_START, RestoreRecord::startRefusal(['error' => 'x'], 'mail', true));
    }

    /** @return array<string, mixed> */
    private static function record(string $unit, string $started, array $extra = []): array
    {
        return array_merge(['subscription' => 'example.test', 'unit' => $unit, 'state' => 'done', 'started' => $started, 'error' => ''], $extra);
    }

    public function testRecentCustomerRestoresCountFilesAndDatabasesOfTheLastDay(): void
    {
        $now = strtotime('2026-10-29T12:00:00Z');
        $records = [
            self::record('files', '2026-10-29T11:00:00Z'),
            self::record('db', '2026-10-28T12:00:01Z'),
            self::record('files', '2026-10-29T10:00:00Z', ['state' => 'failed', 'error' => 'restic: exit 1']), // ran, counts
            self::record('files', '2026-10-29T09:00:00Z', ['state' => 'running']),
            self::record('files', '2026-10-28T12:00:00Z'),                                // 24 h ago: out
            self::record('mail', '2026-10-29T11:00:00Z'),                                 // mail: out
            self::record('archive', '2026-10-29T11:00:00Z'),                              // the archive's own counter: out
            self::record('files', '2026-10-29T11:00:00Z', ['by_admin' => true]),          // administrator: out
            self::record('files', '2026-10-29T11:00:00Z', ['state' => 'failed', 'error' => RestoreRecord::BUSY]),
            self::record('files', '2026-10-29T11:00:00Z', ['state' => 'failed', 'error' => RestoreRecord::SERVER_BUSY]),
            self::record('files', '2026-10-29T11:00:00Z', ['state' => 'failed', 'error' => RestoreRecord::TOO_MANY_RESTORES]),
            self::record('files', '2026-10-29T11:00:00Z', ['subscription' => 'other.example.test']),
            self::record('files', 'not a date'),
            'garbage',
        ];

        self::assertSame(4, RestoreRecord::recentCustomerRestores($records, 'example.test', $now));
    }

    /** @return iterable<string, array{string}> */
    public static function refusalsThatRestoredNothing(): iterable
    {
        yield 'busy' => [RestoreRecord::BUSY];
        yield 'server busy' => [RestoreRecord::SERVER_BUSY];
        yield 'over the limit' => [RestoreRecord::TOO_MANY_RESTORES];
        yield 'already exists' => ['/var/www/vhosts/example.test/restored-2026-10-29-6779981c already exists (it may be from an earlier, possibly incomplete restore of this snapshot); delete or rename it to restore this snapshot again'];
        yield 'left by root' => ['/var/www/vhosts/example.test/restored-2026-10-29-6779981c already exists and is still owned by root: it is left from a restore of this snapshot that was interrupted; ask the server\'s administrator to remove it, then restore again'];
        yield 'not in snapshot' => ['path "httpdocs/x" is not in snapshot 6779981c'];
        yield 'no snapshots' => ['no backup snapshots'];
        yield 'snapshot not found' => ['snapshot 6779981c not found'];
        yield 'no database backup' => ['snapshot 6779981c has no backup of database example_wp'];
        yield 'free space' => ['not enough free space for this restore in /var/www/vhosts/example.test (need 2.0 GiB, free 1.0 GiB)'];
        yield 'locked' => ['restic: unable to create lock in backend: ' . RestoreRecord::CORE_LOCKED];
        yield 'run lock' => ['another relical run holds the lock'];
    }

    /** @dataProvider refusalsThatRestoredNothing */
    public function testARestoreRefusedBeforeAnythingWasRestoredDoesNotCount(string $error): void
    {
        $now = strtotime('2026-10-29T12:00:00Z');
        $records = [
            self::record('files', '2026-10-29T11:00:00Z'),
            self::record('db', '2026-10-29T11:00:00Z'),
            self::record('files', '2026-10-29T11:30:00Z', ['state' => 'failed', 'error' => $error]),
        ];

        self::assertSame(2, RestoreRecord::recentCustomerRestores($records, 'example.test', $now));
    }

    public function testARestoreThatRanAndFailedStillCounts(): void
    {
        $now = strtotime('2026-10-29T12:00:00Z');
        $ran = [
            'the restore did not finish in time', RestoreRecord::STOPPED, 'restic: exit 1', 'exit 3', '',
            // The core's errTargetAppeared (core/internal/restore/webspace.go): restic ran in full.
            "restored folder /var/www/vhosts/example.test/restored-2026-10-29-6779981c appeared in the webspace while the restore ran; nothing was replaced; ask the server's administrator",
            // db.go renameInPlace, after the dump was written.
            '/var/www/vhosts/example.test/restored-2026-10-29-6779981c/example_wp.sql already exists',
        ];
        foreach ($ran as $error) {
            $records = [self::record('files', '2026-10-29T11:00:00Z', ['state' => 'failed', 'error' => $error])];
            self::assertSame(1, RestoreRecord::recentCustomerRestores($records, 'example.test', $now), $error);
        }
    }

    public function testRunningRecordsSayWhoStartedThem(): void
    {
        $args = ['restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', 'abcdef12'];

        self::assertFalse(RestoreRecord::running('20261029120000-abcdef0123456789abcdef01', $args, 1)['by_admin']);
        self::assertTrue(RestoreRecord::running('20261029120000-abcdef0123456789abcdef01', $args, 1, true)['by_admin']);
    }

    public function testThreeRestoresADayStopTheFourthForCustomersOnly(): void
    {
        $state = ['running' => false, 'server_busy' => false, 'restored_folders' => 0, 'recent_restores' => 3];

        self::assertSame(RestoreRecord::TOO_MANY_RESTORES, RestoreRecord::startRefusal($state, 'files', false));
        self::assertSame(RestoreRecord::TOO_MANY_RESTORES, RestoreRecord::startRefusal($state, 'db', false));
        self::assertNull(RestoreRecord::startRefusal($state, 'mail', false));
        self::assertNull(RestoreRecord::startRefusal($state, 'files', true), 'administrators are exempt');
        self::assertNull(RestoreRecord::startRefusal(['recent_restores' => 2] + $state, 'files', false));
        self::assertSame(RestoreRecord::TOO_MANY_RESTORES, RestoreRecord::customerError(RestoreRecord::TOO_MANY_RESTORES));
    }
    // ----- restores from the email archive -----

    private const ARCHIVE_ID = '20261106091200-4f2a9c1e0b3d5a7c9e1f2a4b';

    /** @return list<string> */
    private static function archiveArgs(array $extra = []): array
    {
        return array_merge([
            'archive-restore', '--subscription', 'example.test', '--domain', 'example.test', '--from', '4',
            '--into', 'bob@example.test', '--folder-guid', 'd588773410aced6ade0d0000d23dd890', '--request', self::ARCHIVE_ID,
        ], $extra);
    }

    public function testAnArchiveRestoreIsRecordedUnderItsSubscription(): void
    {
        $record = RestoreRecord::running(self::ARCHIVE_ID, self::archiveArgs(), self::NOW);

        self::assertSame('example.test', $record['subscription']);
        self::assertSame(RestoreRecord::ARCHIVE_UNIT, $record['unit']);
        self::assertSame(['domain' => 'example.test', 'from' => '4', 'into' => 'bob@example.test', 'folder-guid' => 'd588773410aced6ade0d0000d23dd890', 'request' => self::ARCHIVE_ID], $record['request']);
        self::assertSame('yes', RestoreRecord::running(self::ARCHIVE_ID, self::archiveArgs(['--ignore-quota']), self::NOW, true)['request']['ignore-quota']);

        $this->expectException(InvalidArgumentException::class);
        RestoreRecord::running(self::ARCHIVE_ID, self::archiveArgs(['--ignore-quota']), self::NOW, false);
    }

    public function testADoneArchiveRestoreSaysWhereTheMessagesAre(): void
    {
        $record = RestoreRecord::running(self::ARCHIVE_ID, self::archiveArgs(), self::NOW);
        $done = RestoreRecord::finished($record, 0, (string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-restore.json'), '', false, self::NOW + 60);
        $view = RestoreRecord::view($done, 'example.test', null, self::NOW + 61, false);

        self::assertSame('done', $view['state']);
        self::assertSame('Restored archive of alice 2026-11-06 4f2a9c1e', $view['location']);
        self::assertSame('912 messages', $view['count']);
        self::assertSame('bob@example.test', $view['request']['into']);
    }

    public function testAPartialArchiveRestoreTellsTheCustomerWhatArrived(): void
    {
        $record = RestoreRecord::running(self::ARCHIVE_ID, self::archiveArgs(), self::NOW);
        $partial = RestoreRecord::finished($record, 1, (string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-restore-partial.json'), '', false, self::NOW + 60);

        self::assertSame('failed', $partial['state']);
        $customer = RestoreRecord::view($partial, 'example.test', null, self::NOW + 61, false)['error'];
        self::assertSame('Not every message could be restored: 1494 messages are in the new folder Restored archive 2026-11-06 7b1d3e5f of alice@example.test, 3 could not be restored. Contact your hosting provider and quote the reference on this page.', $customer);
        self::assertStringNotContainsString('read-back', $customer, 'nothing of how the archive is checked');
        self::assertStringContainsString('failed read-back', RestoreRecord::view($partial, 'example.test', null, self::NOW + 61, true)['error'], 'the core\'s words for an administrator');

        $short = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-restore.json'), true);
        $short['folders'][0]['imported'] = 900;
        $short['messages'] = 900;
        $short['error'] = 'folder "INBOX.Restored archive of alice 2026-11-06 4f2a9c1e.Sent" came back short: 900 of 912';
        self::assertStringContainsString('900 messages are in the new folder', RestoreRecord::customerArchiveError($short['error'], $short));
        self::assertStringContainsString(', 12 could not be restored.', RestoreRecord::customerArchiveError($short['error'], $short));
    }

    /** @return iterable<string, array{string, string}> */
    public static function archiveRefusals(): iterable
    {
        yield 'frozen' => ['the archive of example.test is frozen (panel suspension); nothing was restored', RestoreRecord::ARCHIVE_NOT_AVAILABLE];
        yield 'not active' => ['archive a3f9c2e17b4d5a608 is not active; nothing was restored', RestoreRecord::ARCHIVE_NOT_AVAILABLE];
        yield 'quota' => ['the restore would exceed the mailbox\'s quota of 1.0 GiB (912 messages, 77.5 MiB; 12.0 MiB left); nothing was restored', RestoreRecord::ARCHIVE_QUOTA];
        yield 'busy' => ['mailbox bob@example.test is busy: another restore into it, or a removal of archived mail from it, held its lock for more than 2m0s; nothing was restored, try again in a few minutes', RestoreRecord::ARCHIVE_MAILBOX_BUSY];
        yield 'empty' => ['the selection is empty; nothing to restore', RestoreRecord::ARCHIVE_NOTHING_SELECTED];
        yield 'locked' => ['restic: ' . RestoreRecord::CORE_LOCKED, RestoreRecord::LOCKED];
        yield 'anything else' => ['restic restore of snapshot 8c1d0e5f in sftp:u000000-sub1@host.example.test:relical/_archive/a3f9c2e17b4d5a608: exit 1', RestoreRecord::ARCHIVE_FAILED];
        yield 'over the limit' => [RestoreRecord::TOO_MANY_ARCHIVE_RESTORES, RestoreRecord::TOO_MANY_ARCHIVE_RESTORES];
        yield 'busy subscription' => [RestoreRecord::BUSY, RestoreRecord::BUSY];
    }

    /** @dataProvider archiveRefusals */
    public function testTheCoresWordsNeverReachTheCustomerOfAnArchiveRestore(string $core, string $shown): void
    {
        self::assertSame($shown, RestoreRecord::customerArchiveError($core, ['error' => $core]));
        $record = RestoreRecord::failed(RestoreRecord::running(self::ARCHIVE_ID, self::archiveArgs(), self::NOW), $core, self::NOW + 1);
        self::assertSame($shown, RestoreRecord::view($record, 'example.test', null, self::NOW + 2, false)['error']);
        self::assertStringNotContainsString('sftp', $shown);
    }

    public function testArchiveRestoresHaveTheirOwnCounterOfThreeADay(): void
    {
        $now = strtotime('2026-11-06T12:00:00Z');
        $failed = static fn (string $error, ?array $result): array => ['state' => 'failed', 'error' => $error, 'result' => $result];
        $records = [
            self::record('archive', '2026-11-06T11:00:00Z'),
            self::record('archive', '2026-11-06T10:00:00Z', $failed('3 of 1497 messages were not restored', ['restored_to' => 'INBOX.Restored archive 2026-11-06 7b1d3e5f', 'messages' => 1494, 'error' => '3 of 1497 messages were not restored'])), // part arrived: counts
            self::record('archive', '2026-11-06T09:00:00Z', $failed('the restore did not finish in time', null)),   // nobody knows what arrived: counts
            self::record('archive', '2026-11-06T09:00:00Z', $failed('the selection is empty; nothing to restore', ['error' => 'the selection is empty; nothing to restore'])), // refused by the core: out
            self::record('archive', '2026-11-06T09:00:00Z', $failed(RestoreRecord::BUSY, null)),
            self::record('archive', '2026-11-06T09:00:00Z', $failed(RestoreRecord::SERVER_BUSY, null)),
            self::record('archive', '2026-11-06T09:00:00Z', $failed(RestoreRecord::TOO_MANY_ARCHIVE_RESTORES, null)),
            self::record('archive', '2026-11-06T11:00:00Z', ['by_admin' => true]),
            self::record('archive', '2026-11-05T12:00:00Z'),
            self::record('archive', '2026-11-06T11:00:00Z', ['subscription' => 'other.example.test']),
            self::record('files', '2026-11-06T11:00:00Z'),
            self::record('mail', '2026-11-06T11:00:00Z'),
        ];

        self::assertSame(3, RestoreRecord::recentArchiveRestores($records, 'example.test', $now));
        self::assertSame(1, RestoreRecord::recentCustomerRestores($records, 'example.test', $now), 'files and databases count apart');

        $state = ['running' => false, 'server_busy' => false, 'restored_folders' => 5, 'recent_restores' => 3, 'recent_archive_restores' => 3];
        self::assertSame(RestoreRecord::TOO_MANY_ARCHIVE_RESTORES, RestoreRecord::startRefusal($state, RestoreRecord::ARCHIVE_UNIT, false));
        self::assertNull(RestoreRecord::startRefusal($state, RestoreRecord::ARCHIVE_UNIT, true), 'administrators are exempt');
        self::assertNull(RestoreRecord::startRefusal(['recent_archive_restores' => 2] + $state, RestoreRecord::ARCHIVE_UNIT, false), 'restored copies and the files counter do not stop an archive restore');
        self::assertSame(RestoreRecord::CANNOT_START, RestoreRecord::startRefusal(['running' => false, 'server_busy' => false, 'restored_folders' => 0], RestoreRecord::ARCHIVE_UNIT, false), 'no counter: refused');
        self::assertSame(RestoreRecord::TOO_MANY_RESTORES, RestoreRecord::startRefusal(['restored_folders' => 0, 'recent_archive_restores' => 0] + $state, 'files', false), 'the archive counter does not free a files restore');
    }

    /**
     * What restore-run.php decides, as root and under the subscription's
     * restore lock, before a restore runs: each counter stops its own kind
     * for customers only.
     */
    public function testTheCountersStopTheNextRestoreAsRootForCustomersOnly(): void
    {
        $now = strtotime('2026-11-06T12:00:00Z');
        $three = static fn (string $unit): array => [
            self::record($unit, '2026-11-06T11:00:00Z'),
            self::record($unit, '2026-11-06T10:00:00Z'),
            self::record($unit, '2026-11-06T09:00:00Z'),
        ];
        $archive = RestoreRecord::running(self::ARCHIVE_ID, self::archiveArgs(), $now, false);
        $files = self::record('files', '2026-11-06T12:00:00Z');

        self::assertSame(RestoreRecord::TOO_MANY_ARCHIVE_RESTORES, RestoreRecord::runRefusal($three('archive'), $archive, false, $now));
        self::assertNull(RestoreRecord::runRefusal($three('archive'), $archive, true, $now), 'administrators are exempt');
        self::assertNull(RestoreRecord::runRefusal(array_slice($three('archive'), 0, 2), $archive, false, $now), 'the third restore of the day runs');
        self::assertNull(RestoreRecord::runRefusal($three('files'), $archive, false, $now), 'files restores do not stop an archive restore');

        self::assertSame(RestoreRecord::TOO_MANY_RESTORES, RestoreRecord::runRefusal($three('files'), $files, false, $now));
        self::assertSame(RestoreRecord::TOO_MANY_RESTORES, RestoreRecord::runRefusal($three('db'), ['unit' => 'db'] + $files, false, $now));
        self::assertNull(RestoreRecord::runRefusal($three('files'), $files, true, $now), 'administrators are exempt');
        self::assertNull(RestoreRecord::runRefusal($three('archive'), $files, false, $now), 'archive restores do not stop a files restore');
        self::assertNull(RestoreRecord::runRefusal($three('files'), ['unit' => 'mail'] + $files, false, $now), 'mail has no counter');
    }

    public function testRestoreRunEnforcesTheArchiveCounterAndChecksTheDomainsAsRoot(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/restore-run.php');
        $rootCheck = strpos($source, "ArchiveRequest::rootCheck(\$archive, [PleskDomains::class, 'subscriptionOfName'])");
        $checkOk = strpos($source, "if (\$check) {\n    ScriptIO::ok(['ok' => true]);");
        self::assertIsInt($rootCheck);
        self::assertIsInt($checkOk);
        self::assertTrue($rootCheck < $checkOk, 'the root check answers --check too');
        // Frozen means frozen (plan 5.9 item 8): every freeze the extension
        // resolves refuses the restore as root, administrators included,
        // before --check answers (ArchiveRequest::frozenCheck(), SettingsStore::frozen()).
        $frozen = strpos($source, "        ArchiveRequest::frozenCheck(\$archive, [PleskDomains::class, 'subscriptionIdOfName'], [SettingsStore::fromPlesk(), 'frozen']);\n");
        self::assertIsInt($frozen);
        self::assertTrue($rootCheck < $frozen && $frozen < $checkOk, 'after the domains, before --check answers');
        self::assertStringContainsString("    } catch (RuntimeException \$e) {\n        ScriptIO::fail('restore-run: ' . \$e->getMessage());\n    }\n    \$coreArgs = \$archive['cli'];", $source, 'a freeze that cannot be told refuses');
        self::assertSame(1, substr_count($source, 'ArchiveRequest::frozenCheck('));
        // The counters are decided by runRefusal() (tested above), under the
        // restore lock and before the slot, and the refusal is what is written.
        $guard = "    \$refusal = RestoreRecord::runRefusal(\$store->records(), \$record, \$admin, time());\n"
            . "    if (\$refusal !== null) {\n"
            . "        RestoreStore::unlock(\$lock);\n"
            . "        \$store->write(RestoreRecord::failed(\$record, \$refusal, time()));\n"
            . "        ScriptIO::fail(\$refusal);\n"
            . "    }\n";
        $lock = strpos($source, '$lock = $store->lock($record[\'subscription\']);');
        $at = strpos($source, $guard);
        $slot = strpos($source, '$slot = $store->slot();');
        self::assertIsInt($lock);
        self::assertIsInt($at, 'restore-run.php refuses what runRefusal() refuses');
        self::assertIsInt($slot);
        self::assertTrue($lock < $at && $at < $slot, 'the counters are checked under the lock, before the slot');
        self::assertSame(1, substr_count($source, 'RestoreRecord::runRefusal('));
        self::assertSame(1, preg_match('/\$admin = \$run\[1\] === Command::ADMIN_FLAG;/', $source));
        self::assertStringContainsString('Command::parse($coreArgs)->argv()', $source, 'the core runs without the panel\'s --subscription');

        $running = (string) file_get_contents(__DIR__ . '/../plib/scripts/restore-running.php');
        self::assertStringContainsString("'recent_archive_restores' => RestoreRecord::recentArchiveRestores(\$records, \$args[0], time())", $running);
    }
}
