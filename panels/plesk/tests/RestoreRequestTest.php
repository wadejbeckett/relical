<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeZone;
use InvalidArgumentException;
use Noiz\Relical\RestoreRequest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RestoreRequestTest extends TestCase
{
    private const MAIL_OLD = '1111111111111111111111111111111111111111111111111111111111111111';
    private const MAIL_NEW = '2222222222222222222222222222222222222222222222222222222222222222';
    private const FILES = 'aaaaaaaabbbbbbbbccccccccddddddddeeeeeeeeffffffff0000000011111111';
    private const DB_WP = 'dddddddd00000000000000000000000000000000000000000000000000000001';
    private const DB_SHOP = 'dddddddd00000000000000000000000000000000000000000000000000000002';
    private const CONFIG_OLD = 'cccccccc00000000000000000000000000000000000000000000000000000003';

    /** @return list<array<string, mixed>> what `snapshots` prints */
    private static function snapshots(): array
    {
        return [
            ['id' => self::MAIL_OLD, 'time' => '2026-10-27T01:00:05.1+02:00', 'paths' => ['/var/qmail/mailnames/example.test/info/Maildir'], 'tags' => ['mail']],
            ['id' => self::MAIL_NEW, 'time' => '2026-10-28T01:00:05+02:00', 'paths' => [], 'tags' => ['mail']],
            ['id' => self::FILES, 'time' => '2026-10-28T01:02:00+02:00', 'paths' => ['/var/www/vhosts/example.test'], 'tags' => ['files']],
            ['id' => self::DB_WP, 'time' => '2026-10-28T01:03:00+02:00', 'tags' => ['db', 'db:example_wp']],
            ['id' => self::DB_SHOP, 'time' => '2026-10-28T01:03:00+02:00', 'tags' => ['db', 'db:shop']],
            ['id' => 'eeeeeeee00000000', 'time' => '2026-10-28T01:04:00+02:00', 'tags' => ['db']],
            ['id' => 'eeeeeeee00000001', 'time' => '2026-10-28T01:04:00+02:00', 'tags' => ['db', 'db:x`;drop']],
            ['id' => 'ffffffff00000000', 'time' => '2026-10-28T01:05:00+02:00', 'tags' => ['panel-config']],
            ['id' => self::CONFIG_OLD, 'time' => '2026-10-21T01:05:00+02:00', 'paths' => ['/panel-config-example.test.tar'], 'tags' => ['panel-config', 'job:j1']],
            ['id' => 'not-hex!', 'time' => '2026-10-28T01:05:00+02:00', 'tags' => ['files']],
            ['id' => 'abababab', 'time' => 'yesterday-ish?', 'tags' => ['files']],
            ['id' => 'abababac', 'tags' => ['files']],
            'junk',
        ];
    }

    /** @return array<string, list<array<string, string>>> */
    private static function points(): array
    {
        return RestoreRequest::restorePoints(self::snapshots(), new DateTimeZone('UTC'));
    }

    /** @return array<string, array{domain: string, mailbox: string}> */
    private static function mailboxes(): array
    {
        return RestoreRequest::mailboxes([
            ['domain' => 'example.test', 'mailbox' => 'info', 'login' => 'info@example.test', 'path' => '/x', 'uid' => 1, 'gid' => 1],
            ['domain' => 'shop.example.test', 'mailbox' => 'sales', 'login' => 'sales@shop.example.test'],
        ]);
    }

    public function testRestorePointsAreGroupedByUnitNewestFirst(): void
    {
        $points = self::points();

        self::assertSame([self::MAIL_NEW, self::MAIL_OLD], array_column($points['mail'], 'id'));
        self::assertSame([self::FILES], array_column($points['files'], 'id'));
        self::assertSame(['example_wp', 'shop'], array_column($points['db'], 'database'));
        self::assertSame('22222222', $points['mail'][0]['short']);
        self::assertSame('2026-10-27 23:00', $points['mail'][0]['label']);
        self::assertSame('27 Oct 2026 23:00', $points['mail'][0]['fact'], 'the fact form (SCREENS-3 dates and times)');
        self::assertSame(['mail', 'files', 'db', 'panel-config'], array_keys($points));
    }

    /**
     * SCREENS-4 7: the restore points of a subscription's Plesk
     * configuration are the snapshots tagged panel-config of the same one
     * read (`snapshots --job J` returns every unit's), newest first, each
     * with its time in the fact form.
     */
    public function testThePleskConfigurationHasItsOwnRestorePoints(): void
    {
        $points = self::points();

        self::assertSame(['ffffffff00000000', self::CONFIG_OLD], array_column($points['panel-config'], 'id'));
        self::assertSame(['27 Oct 2026 23:05', '20 Oct 2026 23:05'], array_column($points['panel-config'], 'fact'));
        self::assertSame('cccccccc', $points['panel-config'][1]['short']);
        self::assertSame([], RestoreRequest::restorePoints([], new DateTimeZone('UTC'))['panel-config']);
    }

    /**
     * The arguments of Save as a file: `restore --subscription S --unit
     * panel-config --snapshot ID --job J`, an administrator's restore; the
     * restore point must be one of the job's Plesk configuration points,
     * and the copies without a job have none.
     */
    public function testSaveAsAFileRestoresTheChosenPointOfTheJob(): void
    {
        self::assertSame(
            ['restore', '--subscription', 'example.test', '--unit', 'panel-config', '--snapshot', self::CONFIG_OLD, '--job', 'j1'],
            RestoreRequest::config('example.test', ['snapshot' => self::CONFIG_OLD], self::points(), 'j1')
        );
        foreach ([
            'a files restore point' => [['snapshot' => self::FILES], 'j1', 'Choose one of the restore points in the list.'],
            'latest' => [['snapshot' => 'latest'], 'j1', 'Choose one of the restore points in the list.'],
            'none' => [[], 'j1', 'Choose one of the restore points in the list.'],
            'an array' => [['snapshot' => [self::CONFIG_OLD]], 'j1', 'Choose one of the restore points in the list.'],
            'a short id' => [['snapshot' => 'cccccccc'], 'j1', 'Choose one of the restore points in the list.'],
            'the nightly backup' => [['snapshot' => self::CONFIG_OLD], '', RestoreRequest::CHOOSE_JOB],
        ] as $name => [$input, $job, $message]) {
            try {
                RestoreRequest::config('example.test', $input, self::points(), $job);
                self::fail($name . ' was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertSame($message, $e->getMessage(), $name);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        RestoreRequest::config('_server', ['snapshot' => self::CONFIG_OLD], self::points(), 'j1');
    }

    /**
     * SCREENS-4 8b: the jobs a subscription left stay on the job choice,
     * labelled "{job name} ({subscription} has left this job)", so their
     * backups stay restorable (rule 5).
     */
    public function testTheJobsASubscriptionLeftStayChoices(): void
    {
        $jobs = RestoreRequest::jobs(['jobs' => [
            ['id' => 'j1', 'name' => 'Daily backup', 'sources' => ['panel-config', 'mail', 'files', 'db'], 'left' => false],
            ['id' => 'j2', 'name' => 'Switched on backup', 'sources' => ['panel-config', 'mail', 'files', 'db'], 'left' => true],
            ['id' => 'j3', 'name' => 'Websites', 'sources' => ['files']],
        ]]);
        self::assertSame([
            'j1' => ['name' => 'Daily backup', 'sources' => ['panel-config', 'mail', 'files', 'db']],
            'j2' => ['name' => 'Switched on backup', 'sources' => ['panel-config', 'mail', 'files', 'db'], 'left' => true],
            'j3' => ['name' => 'Websites', 'sources' => ['files']],
        ], $jobs);
        self::assertSame([
            'j1' => 'Daily backup',
            'j2' => 'Switched on backup (example.test has left this job)',
            'j3' => 'Websites',
            '' => RestoreRequest::NO_JOB_LABEL,
        ], RestoreRequest::jobChoices($jobs, true, 'example.test'));
        self::assertSame('j2', RestoreRequest::job($jobs, 'j2', true, false));

        // Only a true `left` marks a job; anything else reads as a job it takes.
        $odd = RestoreRequest::jobs(['jobs' => [['id' => 'j4', 'name' => 'Other', 'sources' => [], 'left' => 'yes']]]);
        self::assertSame(['j4' => ['name' => 'Other', 'sources' => []]], $odd);
    }

    /**
     * As root, an administrator may restore a subscription's Plesk
     * configuration from a job it left, as from any job whose copies of it
     * remain (Inventory::jobsOf); a customer never.
     */
    public function testAsRootAnAdministratorRestoresTheConfigurationOfAJobItLeft(): void
    {
        $covering = static fn (string $subscription): array => $subscription === 'example.test' ? ['j1', 'j2'] : [];
        $config = ['restore', '--subscription', 'example.test', '--unit', 'panel-config', '--snapshot', self::CONFIG_OLD, '--job', 'j2'];
        RestoreRequest::rootJobCheck($config, true, $covering);
        foreach ([[$config, false], [array_merge(array_slice($config, 0, 6), ['--job', 'j9']), true]] as [$args, $admin]) {
            try {
                RestoreRequest::rootJobCheck($args, $admin, $covering);
                self::fail('accepted');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testRestorePointsLeaveOutWhatTheyCannotUse(): void
    {
        $ids = array_merge(...array_map(static fn (array $l): array => array_column($l, 'id'), array_values(self::points())));

        self::assertNotContains('eeeeeeee00000000', $ids, 'a db snapshot without a name tag');
        self::assertNotContains('eeeeeeee00000001', $ids, 'a db snapshot with a bad name');
        self::assertNotContains('abababab', $ids, 'a snapshot without a readable time');
        self::assertNotContains('abababac', $ids);
        self::assertCount(7, $ids, 'five of mail, files and db, and two of the Plesk configuration');
    }

    public function testTheCoresErrorIsPassedOn(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('repository does not exist');
        RestoreRequest::restorePoints(['error' => 'repository does not exist']);
    }

    public function testMailboxesAreKeyedByAddressAndValidated(): void
    {
        $boxes = RestoreRequest::mailboxes([
            ['domain' => 'shop.example.test', 'mailbox' => 'sales'],
            ['domain' => 'example.test', 'mailbox' => 'info'],
            ['domain' => 'example.test', 'mailbox' => '-x'],
            ['domain' => '_server', 'mailbox' => 'info'],
            ['domain' => 'example.test'],
        ]);

        self::assertSame([
            'info@example.test' => ['domain' => 'example.test', 'mailbox' => 'info'],
            'sales@shop.example.test' => ['domain' => 'shop.example.test', 'mailbox' => 'sales'],
        ], $boxes);
    }

    public function testMailRestoreUsesTheListedMailboxAndRestorePoint(): void
    {
        self::assertSame(
            ['restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'shop.example.test', '--mailbox', 'sales', '--snapshot', self::MAIL_OLD, '--folder', 'INBOX'],
            RestoreRequest::mail('example.test', ['mailbox' => 'sales@shop.example.test', 'snapshot' => self::MAIL_OLD, 'folder' => ' INBOX '], self::mailboxes(), self::points())
        );
        self::assertSame(
            ['restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'example.test', '--mailbox', 'info', '--snapshot', self::MAIL_NEW],
            RestoreRequest::mail('example.test', ['mailbox' => 'info@example.test', 'snapshot' => self::MAIL_NEW, 'folder' => ''], self::mailboxes(), self::points())
        );
    }

    /**
     * Mail from a job (SCREENS-3 9): an administrator's restore of the
     * job's mail ends in `--job <id>` and passes restore-run.php's check
     * as root; without a job ("No job (the nightly backup)") it is the
     * 0.3.0 restore with no --job; a customer's restore that names a job
     * is still refused as root.
     */
    public function testAMailRestoreFromAJobEndsInItsJob(): void
    {
        $input = ['mailbox' => 'info@example.test', 'snapshot' => self::MAIL_NEW, 'folder' => 'INBOX'];
        $args = RestoreRequest::mail('example.test', $input, self::mailboxes(), self::points(), 'j1');
        self::assertSame(
            ['restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'example.test', '--mailbox', 'info', '--snapshot', self::MAIL_NEW, '--folder', 'INBOX', '--job', 'j1'],
            $args
        );
        self::assertSame(['--job', 'j1'], array_slice($args, -2));
        $covering = static fn (string $subscription): array => $subscription === 'example.test' ? ['j1'] : [];
        RestoreRequest::rootJobCheck($args, true, $covering);

        $nightly = RestoreRequest::mail('example.test', $input, self::mailboxes(), self::points(), '');
        self::assertSame(RestoreRequest::mail('example.test', $input, self::mailboxes(), self::points()), $nightly);
        self::assertNotContains('--job', $nightly);
        RestoreRequest::rootJobCheck($nightly, false, static fn (): array => throw new \LogicException('no job, no records read'));

        try {
            RestoreRequest::rootJobCheck($args, false, $covering);
            self::fail('a customer restored the mail of a job');
        } catch (InvalidArgumentException $e) {
            self::assertSame('a customer restores without the copies of a job in this version', $e->getMessage());
        }
        try {
            RestoreRequest::mail('example.test', $input, self::mailboxes(), self::points(), '--all');
            self::fail('a bad job id was accepted');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('job id', $e->getMessage());
        }
    }

    /** A job without Mail sends the mail page back to the restore points with the reason. */
    public function testAJobWithoutMailIsRefusedOnTheMailPage(): void
    {
        $jobs = RestoreRequest::jobs(['jobs' => [
            ['id' => 'j1', 'name' => 'Website backup', 'sources' => ['files', 'db']],
            ['id' => 'j2', 'name' => 'Daily backup', 'sources' => ['files', 'db', 'mail']],
        ]]);
        RestoreRequest::jobUnit($jobs, 'j2', 'mail');
        RestoreRequest::jobUnit($jobs, '', 'mail');
        self::assertSame(['mail', 'files', 'db'], RestoreRequest::jobFeatures($jobs, 'j2', ['mail', 'files', 'db']));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The job Website backup does not back up mail.');
        RestoreRequest::jobUnit($jobs, 'j1', 'mail');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refusedMail(): iterable
    {
        yield 'a mailbox not in the list' => [['mailbox' => 'boss@other.example.test', 'snapshot' => self::MAIL_NEW]];
        yield 'no mailbox' => [['snapshot' => self::MAIL_NEW]];
        yield 'a mailbox as an array' => [['mailbox' => ['info@example.test'], 'snapshot' => self::MAIL_NEW]];
        yield 'a files restore point' => [['mailbox' => 'info@example.test', 'snapshot' => self::FILES]];
        yield 'latest' => [['mailbox' => 'info@example.test', 'snapshot' => 'latest']];
        yield 'an unknown restore point' => [['mailbox' => 'info@example.test', 'snapshot' => '3333333333333333']];
        yield 'a folder that reads as an option' => [['mailbox' => 'info@example.test', 'snapshot' => self::MAIL_NEW, 'folder' => '-x']];
        yield 'a folder with a control character' => [['mailbox' => 'info@example.test', 'snapshot' => self::MAIL_NEW, 'folder' => "In\nbox"]];
    }

    /**
     * @dataProvider refusedMail
     * @param array<string, mixed> $input
     */
    public function testMailRestoreRefuses(array $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        RestoreRequest::mail('example.test', $input, self::mailboxes(), self::points());
    }

    public function testFilesRestoreOfAFolderOrEverything(): void
    {
        self::assertSame(
            ['restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', self::FILES, '--path', 'httpdocs/wp-content'],
            RestoreRequest::files('example.test', ['snapshot' => self::FILES, 'path' => '/httpdocs/wp-content/', 'what' => 'folder'], self::points())
        );
        self::assertSame(
            ['restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', self::FILES],
            RestoreRequest::files('example.test', ['snapshot' => self::FILES, 'path' => 'httpdocs', 'what' => 'all'], self::points())
        );
        self::assertSame(
            ['restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', self::FILES],
            RestoreRequest::files('example.test', ['snapshot' => self::FILES, 'path' => '', 'what' => 'folder'], self::points())
        );
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refusedFiles(): iterable
    {
        yield 'a mail restore point' => [['snapshot' => self::MAIL_NEW, 'path' => 'httpdocs']];
        yield 'climbing out' => [['snapshot' => self::FILES, 'path' => 'httpdocs/../../other.example.test']];
        yield 'dot dot' => [['snapshot' => self::FILES, 'path' => '..']];
        yield 'an empty segment' => [['snapshot' => self::FILES, 'path' => 'httpdocs//x']];
        yield 'an option' => [['snapshot' => self::FILES, 'path' => '-x']];
        yield 'a control character' => [['snapshot' => self::FILES, 'path' => "httpdocs\0"]];
    }

    /**
     * @dataProvider refusedFiles
     * @param array<string, mixed> $input
     */
    public function testFilesRestoreRefuses(array $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        RestoreRequest::files('example.test', $input + ['what' => 'folder'], self::points());
    }

    public function testDatabaseComesFromTheRestorePointNotTheForm(): void
    {
        self::assertSame(
            ['restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'shop', '--snapshot', self::DB_SHOP],
            RestoreRequest::database('example.test', ['snapshot' => self::DB_SHOP, 'database' => 'someone_elses'], self::points())
        );
    }

    public function testDatabaseRestoreRefusesAPointThatIsNotADatabase(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RestoreRequest::database('example.test', ['snapshot' => self::FILES], self::points());
    }

    public function testTheServerRepositoryIsNeverBuilt(): void
    {
        foreach ([
            static fn () => RestoreRequest::files('_server', ['snapshot' => self::FILES], self::points()),
            static fn () => RestoreRequest::snapshotsArgs('_server'),
            static fn () => RestoreRequest::mailboxesArgs('_server'),
            static fn () => RestoreRequest::lsArgs('_server', self::FILES, ''),
        ] as $build) {
            try {
                $build();
                self::fail('_server was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('domain', $e->getMessage());
            }
        }
    }

    public function testReadingArguments(): void
    {
        self::assertSame(['snapshots', '--subscription', 'example.test'], RestoreRequest::snapshotsArgs('example.test'));
        self::assertSame(['mailboxes', '--subscription', 'example.test'], RestoreRequest::mailboxesArgs('example.test'));
        self::assertSame(['ls', '--subscription', 'example.test', '--snapshot', self::FILES], RestoreRequest::lsArgs('example.test', self::FILES, '/'));
        self::assertSame(['ls', '--subscription', 'example.test', '--snapshot', self::FILES, '--path', 'httpdocs/a b'], RestoreRequest::lsArgs('example.test', self::FILES, 'httpdocs/a b/'));
    }

    public function testLsRefusesLatestAndBadPaths(): void
    {
        foreach (['latest', 'ABCDEF12', 'abc'] as $snapshot) {
            try {
                RestoreRequest::lsArgs('example.test', $snapshot, '');
                self::fail($snapshot . ' was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('restore point', $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        RestoreRequest::lsArgs('example.test', self::FILES, 'httpdocs/../..');
    }

    public function testListingPutsFoldersFirstAndOnlyOffersSafeFolderLinks(): void
    {
        $listing = RestoreRequest::listing([
            'path' => '/var/www/vhosts/example.test/httpdocs',
            'entries' => [
                ['name' => 'index.php', 'type' => 'file', 'size' => 405, 'mtime' => '2026-10-01T10:00:00Z'],
                ['name' => 'wp-content', 'type' => 'dir', 'size' => 0, 'mtime' => '2026-10-01T10:00:00Z'],
                ['name' => '..', 'type' => 'dir'],
                ['name' => 'a/b', 'type' => 'dir'],
                ['name' => "bad\nname", 'type' => 'dir'],
                ['name' => 'link', 'type' => 'symlink'],
                'junk',
            ],
            'truncated' => true,
        ], 'httpdocs');

        self::assertSame(['..', "bad\nname", 'wp-content', 'index.php', 'link'], array_column($listing['entries'], 'name'));
        self::assertSame(['', '', 'httpdocs/wp-content', '', ''], array_column($listing['entries'], 'browse'));
        self::assertTrue($listing['truncated']);
    }

    public function testListingPassesOnTheCoresError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('path /x is not in snapshot');
        RestoreRequest::listing(['error' => 'path /x is not in snapshot abcdef12'], '');
    }

    public function testBreadcrumb(): void
    {
        self::assertSame([['name' => '', 'path' => '']], RestoreRequest::breadcrumb(''));
        self::assertSame(
            [['name' => '', 'path' => ''], ['name' => 'httpdocs', 'path' => 'httpdocs'], ['name' => 'wp-content', 'path' => 'httpdocs/wp-content']],
            RestoreRequest::breadcrumb('/httpdocs/wp-content/')
        );
    }

    public function testRestoreIdCarriesItsStartTime(): void
    {
        $now = 1793275200; // 2026-10-29 10:40:00 UTC
        $id = RestoreRequest::newId($now, str_repeat("\xab", 12));

        self::assertSame(gmdate('YmdHis', $now) . '-' . str_repeat('ab', 12), $id);
        self::assertSame($now, RestoreRequest::startedAt($id));
        self::assertNull(RestoreRequest::startedAt('../../etc/passwd'));
    }

    public function testRestoreIdNeedsTwelveRandomBytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RestoreRequest::newId(0, 'short');
    }

    // ----- restoring from a chosen job (contract 0.4.0, "Reading a job") -----

    /** @return array<string, array{name: string, sources: list<string>}> */
    private static function jobs(): array
    {
        return RestoreRequest::jobs(['jobs' => [
            ['id' => 'j1', 'name' => 'Website backup', 'sources' => ['files', 'db']],
            ['id' => 'j2', 'name' => 'Databases only', 'sources' => ['db']],
        ]]);
    }

    public function testTheJobListIsReadFromTheRootScriptsAnswer(): void
    {
        self::assertSame([
            'j1' => ['name' => 'Website backup', 'sources' => ['files', 'db']],
            'j2' => ['name' => 'Databases only', 'sources' => ['db']],
        ], self::jobs());
        self::assertSame([], RestoreRequest::jobs(['jobs' => []]));
        self::assertSame(['jobs', 'example.test'], RestoreRequest::jobsRead('example.test'));
    }

    /**
     * restore-read.php jobs also says whether the configuration in force
     * has the 0.3.0 destination: only an explicit false means the nightly
     * backup does not exist.
     */
    public function testTheNightlyBackupIsInForceUnlessTheAnswerSaysOtherwise(): void
    {
        self::assertFalse(RestoreRequest::nightlyInForce(['jobs' => [], 'nightly' => false]));
        self::assertTrue(RestoreRequest::nightlyInForce(['jobs' => [], 'nightly' => true]));
        self::assertTrue(RestoreRequest::nightlyInForce(['jobs' => []]));
        self::assertTrue(RestoreRequest::nightlyInForce(['error' => 'restore-read: the job records cannot be read']));
        self::assertTrue(RestoreRequest::nightlyInForce(null));
        self::assertTrue(RestoreRequest::nightlyInForce(['jobs' => [], 'nightly' => 0]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function unreadableJobLists(): iterable
    {
        yield 'an error' => [['error' => 'restore-read: the job records cannot be read']];
        yield 'nothing' => [null];
        yield 'a list' => [[['id' => 'j1']]];
        yield 'a bad id' => [['jobs' => [['id' => 'J1', 'name' => 'x', 'sources' => []]]]];
        yield 'an id twice' => [['jobs' => [['id' => 'j1', 'name' => 'a', 'sources' => []], ['id' => 'j1', 'name' => 'b', 'sources' => []]]]];
        yield 'no name' => [['jobs' => [['id' => 'j1', 'sources' => []]]]];
        yield 'sources not a list' => [['jobs' => [['id' => 'j1', 'name' => 'a', 'sources' => 'files']]]];
    }

    /**
     * @dataProvider unreadableJobLists
     * @param mixed $data
     */
    public function testAJobListThatCannotBeReadIsAnError($data): void
    {
        $this->expectException(RuntimeException::class);
        RestoreRequest::jobs($data);
    }

    public function testTheErrorOfTheJobListIsPassedOn(): void
    {
        $this->expectExceptionMessage('restore-read: the job records cannot be read');
        RestoreRequest::jobs(['error' => 'restore-read: the job records cannot be read']);
    }

    public function testTheJobIsTakenOnlyFromTheList(): void
    {
        // An administrator: the job asked for, the first by default, or the copies without a job.
        self::assertSame('j2', RestoreRequest::job(self::jobs(), 'j2', true, true));
        self::assertSame('j1', RestoreRequest::job(self::jobs(), null, true, true));
        self::assertSame('', RestoreRequest::job(self::jobs(), '', true, true));
        // No job configured: the 0.3.0 pages.
        self::assertSame('', RestoreRequest::job([], null, true, false));
        self::assertSame('', RestoreRequest::job([], '', true, false));
        // A customer restores without job copies, whatever the request says.
        self::assertSame('', RestoreRequest::job([], 'j1', false, true));
        self::assertSame('', RestoreRequest::job(self::jobs(), 'j1', false, true));
        self::assertSame('', RestoreRequest::job(self::jobs(), null, false, true));

        foreach ([[self::jobs(), 'j3'], [self::jobs(), 'J1'], [self::jobs(), '../j1'], [[], 'j1']] as [$jobs, $param]) {
            try {
                RestoreRequest::job($jobs, $param, true, true);
                self::fail($param . ' was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertSame(RestoreRequest::CHOOSE_JOB, $e->getMessage());
            }
        }
    }

    /**
     * The status page reads no job list: it carries the job its URL names
     * on to its links (the page Back to the backups opens checks it
     * against the list, as every restore page does), after the same check
     * of its form; a customer's status page ignores it, as the customer's
     * other restore pages do.
     */
    public function testTheStatusPageCarriesTheJobItsUrlNames(): void
    {
        // An administrator: the job, or the copies without a job ('').
        self::assertSame('j2', RestoreRequest::statusJob('j2', true));
        self::assertSame('j20261116-a1', RestoreRequest::statusJob('j20261116-a1', true));
        self::assertSame('', RestoreRequest::statusJob('', true));
        // No job in the URL: the links stay as built.
        self::assertNull(RestoreRequest::statusJob(null, true));
        // A customer: never a job, whatever the request says.
        self::assertNull(RestoreRequest::statusJob('j2', false));
        self::assertNull(RestoreRequest::statusJob('<b>', false));
        self::assertNull(RestoreRequest::statusJob(['j1'], false));
        self::assertNull(RestoreRequest::statusJob(null, false));

        foreach (['J1', '../j1', 'j1"><script>', 'j1&id=x', "j1\n", 'x1', 'j', 'j' . str_repeat('a', 32), ['j1'], 7] as $param) {
            try {
                RestoreRequest::statusJob($param, true);
                self::fail(var_export($param, true) . ' was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertSame(RestoreRequest::CHOOSE_JOB, $e->getMessage());
            }
        }
    }

    /**
     * "No job (the nightly backup)" is offered only on a server that has the
     * 0.3.0 settings; there a request for it is refused like any job that
     * is not in the list, and the first job is the default. With no job
     * the pages stay 0.3.0's.
     */
    public function testTheNightlyBackupIsAChoiceOnlyWhenOffered(): void
    {
        self::assertSame('j1', RestoreRequest::job(self::jobs(), null, true, false));
        self::assertSame('j2', RestoreRequest::job(self::jobs(), 'j2', true, false));
        try {
            RestoreRequest::job(self::jobs(), '', true, false);
            self::fail('the nightly backup was accepted where it is not offered');
        } catch (InvalidArgumentException $e) {
            self::assertSame(RestoreRequest::CHOOSE_JOB, $e->getMessage());
        }
        self::assertSame('', RestoreRequest::job([], '', true, false), 'no job: the 0.3.0 pages');
        self::assertSame('', RestoreRequest::job(self::jobs(), '', false, false), 'a customer: the 0.3.0 pages');

        self::assertSame(['j1' => 'Website backup', 'j2' => 'Databases only', '' => RestoreRequest::NO_JOB_LABEL], RestoreRequest::jobChoices(self::jobs(), true));
        self::assertSame(['j1' => 'Website backup', 'j2' => 'Databases only'], RestoreRequest::jobChoices(self::jobs(), false));
        self::assertSame([], RestoreRequest::jobChoices([], true), 'no job: nothing to choose');
    }

    public function testAJobOffersOnlyWhatItBacksUp(): void
    {
        RestoreRequest::jobUnit(self::jobs(), 'j1', 'files');
        RestoreRequest::jobUnit(self::jobs(), 'j2', 'db');
        RestoreRequest::jobUnit(self::jobs(), '', 'mail');
        self::assertSame(['files', 'db'], RestoreRequest::jobFeatures(self::jobs(), 'j1', ['mail', 'files', 'db']));
        self::assertSame(['db'], RestoreRequest::jobFeatures(self::jobs(), 'j2', ['mail', 'files', 'db']));
        self::assertSame(['mail'], RestoreRequest::jobFeatures(self::jobs(), '', ['mail']));
        self::assertSame([], RestoreRequest::jobFeatures(self::jobs(), 'j1', ['mail']));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The job Databases only does not back up website files.');
        RestoreRequest::jobUnit(self::jobs(), 'j2', 'files');
    }

    public function testAJobsReadsAndRestoresNameIt(): void
    {
        self::assertSame(['snapshots', '--subscription', 'example.test', '--job', 'j1'], RestoreRequest::snapshotsArgs('example.test', 'j1'));
        self::assertSame(['ls', '--subscription', 'example.test', '--snapshot', self::FILES, '--path', 'httpdocs', '--job', 'j1'], RestoreRequest::lsArgs('example.test', self::FILES, 'httpdocs', 'j1'));
        self::assertSame(['snapshots', 'example.test', '--job', 'j1'], RestoreRequest::snapshotsRead('example.test', 'j1'));
        self::assertSame(['snapshots', 'example.test'], RestoreRequest::snapshotsRead('example.test', ''));
        self::assertSame(['ls', 'example.test', self::FILES, 'httpdocs/a b', '--job', 'j1'], RestoreRequest::lsRead('example.test', self::FILES, '/httpdocs/a b/', 'j1'));
        self::assertSame(['ls', 'example.test', self::FILES, '--job', 'j1'], RestoreRequest::lsRead('example.test', self::FILES, '', 'j1'));
        self::assertSame(['ls', 'example.test', self::FILES], RestoreRequest::lsRead('example.test', self::FILES, '', ''));

        self::assertSame(
            ['restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', self::FILES, '--path', 'httpdocs', '--job', 'j1'],
            RestoreRequest::files('example.test', ['snapshot' => self::FILES, 'path' => 'httpdocs', 'what' => 'folder'], self::points(), 'j1')
        );
        self::assertSame(
            ['restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'shop', '--snapshot', self::DB_SHOP, '--job', 'j1'],
            RestoreRequest::database('example.test', ['snapshot' => self::DB_SHOP], self::points(), 'j1')
        );
        // Without a job, exactly the 0.3.0 arguments.
        self::assertSame(
            ['restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'shop', '--snapshot', self::DB_SHOP],
            RestoreRequest::database('example.test', ['snapshot' => self::DB_SHOP], self::points(), '')
        );
        foreach ([
            static fn () => RestoreRequest::snapshotsArgs('example.test', 'J1'),
            static fn () => RestoreRequest::snapshotsRead('example.test', '--all'),
            static fn () => RestoreRequest::lsRead('example.test', self::FILES, '', 'j 1'),
            static fn () => RestoreRequest::files('example.test', ['snapshot' => self::FILES, 'what' => 'all'], self::points(), '-j1'),
        ] as $build) {
            try {
                $build();
                self::fail('a bad job id was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('job id', $e->getMessage());
            }
        }
    }

    /**
     * restore-run.php's check as root: a restore that names a job is an
     * administrator's, and the job must cover the subscription as the
     * records say now. A crafted request naming another job is refused
     * before anything runs; a restore without a job is not asked about.
     */
    public function testAsRootTheJobMustCoverTheSubscription(): void
    {
        $asked = [];
        $covering = static function (string $subscription) use (&$asked): array {
            $asked[] = $subscription;
            return $subscription === 'example.test' ? ['j1'] : [];
        };
        $files = ['restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', self::FILES];

        RestoreRequest::rootJobCheck($files, false, $covering);
        RestoreRequest::rootJobCheck($files, true, $covering);
        self::assertSame([], $asked, 'a restore without a job reads no job record');

        RestoreRequest::rootJobCheck(array_merge($files, ['--job', 'j1']), true, $covering);
        self::assertSame(['example.test'], $asked);

        $refusals = [
            [array_merge($files, ['--job', 'j2']), true, 'job j2 does not back up example.test'],
            [['restore', '--subscription', 'other.example.test', '--unit', 'db', '--database', 'x', '--job', 'j1'], true, 'job j1 does not back up other.example.test'],
            [array_merge($files, ['--job', 'j1']), false, RestoreRequest::CUSTOMER_JOB],
        ];
        foreach ($refusals as [$args, $admin, $message]) {
            try {
                RestoreRequest::rootJobCheck($args, $admin, $covering);
                self::fail($message);
            } catch (InvalidArgumentException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }

    public function testAsRootAJobsReadMustCoverTheSubscription(): void
    {
        $covering = static fn (string $subscription): array => $subscription === 'example.test' ? ['j1'] : [];
        RestoreRequest::readJobCheck('example.test', 'j1', $covering);
        RestoreRequest::readJobCheck('other.example.test', '', static fn (): array => throw new \LogicException('no job, no records read'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('job j1 does not back up other.example.test');
        RestoreRequest::readJobCheck('other.example.test', 'j1', $covering);
    }
}
