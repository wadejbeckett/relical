<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\BackupJobRefused;
use Noiz\Relical\BackupJobRules;
use Noiz\Relical\BackupJobStore;
use Noiz\Relical\PanelAudit;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The backup job records (BackupJobStore, BackupJobRules): written and read
 * back, every refusal of GENERIC-JOB 2.6 that applies to this version word
 * for word, any number of jobs, Runs, Keep everything, Turn off and Turn
 * on, a stale revision refused, values not built refused, a record slice
 * 1 wrote read as it is, and every write audited.
 */
final class BackupJobStoreTest extends TestCase
{
    private const NOW = '2026-11-11T09:00:00Z';
    private const LATER = '2026-11-12T10:30:00Z';

    /** The Add job form of a blank job named Website backup. */
    public const FORM = [
        'name' => 'Website backup',
        'whole_subscription' => false,
        'sources' => ['files', 'db'],
        'leave_out_logs' => true,
        'covers' => ['kind' => 'server', 'items' => []],
        'except' => [],
        'destination' => 'd1',
        'runs' => BackupJobRules::DEFAULT_RUNS,
        'keep' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'everything' => false],
    ];

    /** A record slice 1 wrote (BackupJobRules at 9a414ea): Runs null, no runs_since, no turned_off. */
    public const SLICE_1_RECORD = __DIR__ . '/fixtures/job-record-slice-1.json';
    /** Records release 3 wrote: an hourly job keeping 24 hours and 7 days, and one keeping everything. */
    public const RELEASE_3_HOURLY = __DIR__ . '/fixtures/job-record-release-3-hourly.json';
    public const RELEASE_3_ARCHIVE = __DIR__ . '/fixtures/job-record-release-3-archive.json';

    private string $dir;
    private bool $root = true;
    private string $now = self::NOW;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-jobs-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        self::rmTree($this->dir);
    }

    private static function rmTree(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::rmTree($path . '/' . $entry);
                }
            }
            rmdir($path);
            return;
        }
        unlink($path);
    }

    private function store(): BackupJobStore
    {
        return new BackupJobStore(
            $this->dir . '/etc/jobs',
            new PanelAudit($this->dir . '/var/panel/audit.jsonl', fn (): string => $this->now),
            fn (): string => $this->now,
            0.3,
            fn (): bool => $this->root,
            $this->dir . '/etc/ids.json',
            $this->dir . '/etc/config.json',
            $this->dir . '/var'
        );
    }

    /** @return list<array<string, mixed>> */
    private function auditLines(): array
    {
        $path = $this->dir . '/var/panel/audit.jsonl';
        if (!is_file($path)) {
            return [];
        }

        return array_values(array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_filter(explode("\n", (string) file_get_contents($path)), 'strlen')
        ));
    }

    /** @return list<string> */
    private function files(): array
    {
        return array_map('basename', glob($this->dir . '/etc/jobs/*') ?: []);
    }

    /** @param array<string, mixed> $form */
    private static function payload(array $form): string
    {
        return json_encode($form, JSON_THROW_ON_ERROR);
    }

    public function testAddWritesTheJobWithEveryFieldOfTheGenericJobAndReadsItBack(): void
    {
        $record = $this->store()->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);

        self::assertSame([
            'id' => 'j1',
            'rev' => 1,
            'name' => 'Website backup',
            'whole_subscription' => false,
            'sources' => ['files', 'db'],
            'leave_out_logs' => true,
            'leave_out' => [],
            'extra_folders' => [],
            'mailbox_cleanup' => null,
            'covers' => ['kind' => 'server', 'items' => []],
            'except' => [],
            'backup_type' => 'incremental',
            'destination' => 'd1',
            'runs' => ['every' => 'daily', 'hours' => 0, 'minute' => 0, 'at' => '01:00', 'weekday' => '', 'month_day' => ''],
            'runs_since' => self::NOW,
            'keep' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'yearly' => 0, 'last' => 0, 'everything' => false],
            'warn_hours' => 0,
            'customers_may_restore' => false,
            'notify' => '',
            'enabled' => true,
            'turned_off' => null,
            'created' => self::NOW,
            'changed' => self::NOW,
            'changed_by' => 'admin',
        ], $record);
        self::assertSame($record, $this->store()->get('j1'));
        self::assertSame([$record], $this->store()->all());
        self::assertSame(0600, fileperms($this->dir . '/etc/jobs/j1.json') & 0777);
        self::assertSame(0700, fileperms($this->dir . '/etc/jobs') & 0777);
        self::assertSame($record, BackupJobRules::decode((string) file_get_contents($this->dir . '/etc/jobs/j1.json'), 'j1'));

        $audit = $this->auditLines();
        self::assertCount(1, $audit);
        self::assertSame(['job-add', 'j1', 'ok', null], [$audit[0]['kind'], $audit[0]['job'], $audit[0]['result'], $audit[0]['before']]);
        self::assertSame(1, $audit[0]['after']['rev']);
        self::assertSame(['files', 'db'], $audit[0]['after']['sources']);
    }

    public function testTheTicksAreKeptInRunOrderAndTheCountsMayComeAsTheFormPostsThem(): void
    {
        $form = ['sources' => ['db', 'files'], 'keep' => ['hourly' => '0', 'daily' => ' 7 ', 'weekly' => '0', 'monthly' => '0', 'last' => '3', 'everything' => false]] + self::FORM;
        $record = $this->store()->add('admin', BackupJobRules::addPayload(self::payload($form)), ['d1']);

        self::assertSame(['files', 'db'], $record['sources']);
        self::assertSame(['hourly' => 0, 'daily' => 7, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0, 'last' => 3, 'everything' => false], $record['keep']);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function refusals(): iterable
    {
        $zero = ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0, 'everything' => false];
        yield 'name empty' => [['name' => ''], 'name', 'Give the job a name.'];
        yield 'name only spaces' => [['name' => '   '], 'name', 'Give the job a name.'];
        yield 'name too long' => [['name' => str_repeat('a', 101)], 'name', 'Use at most 100 characters, without control characters, "<" or ">".'];
        yield 'name with a control character' => [['name' => "Web\tbackup"], 'name', 'Use at most 100 characters, without control characters, "<" or ">".'];
        yield 'name with "<"' => [['name' => '<img src=x onerror=alert(1)>'], 'name', 'Use at most 100 characters, without control characters, "<" or ">".'];
        yield 'name with only ">"' => [['name' => 'Sites > nightly'], 'name', 'Use at most 100 characters, without control characters, "<" or ">".'];
        yield 'nothing ticked' => [['sources' => []], 'sources', 'Tick at least one part.'];
        yield 'no destination' => [['destination' => ''], 'destination', 'Choose a destination.'];
        yield 'a destination that is not there' => [['destination' => 'd7'], 'destination', 'Choose a destination.'];
        yield 'the 0.3.0 destination' => [['destination' => 'storagebox'], 'destination', 'Choose a destination.'];
        yield 'every count 0' => [['keep' => $zero], 'keep', 'Keep at least one backup: set one line above 0.'];
        yield 'a count above 999' => [['keep' => ['daily' => 1000] + $zero], 'keep', 'Use a whole number from 0 to 999.'];
        yield 'a count below 0' => [['keep' => ['daily' => -1, 'weekly' => 3] + $zero], 'keep', 'Use a whole number from 0 to 999.'];
        yield 'a count that is not a number' => [['keep' => ['daily' => 'x'] + $zero], 'keep', 'Use a whole number from 0 to 999.'];
        yield 'a count with a fraction' => [['keep' => ['daily' => 1.5] + $zero], 'keep', 'Use a whole number from 0 to 999.'];
        yield 'a count as typed above 999' => [['keep' => ['daily' => '1000'] + $zero], 'keep', 'Use a whole number from 0 to 999.'];
    }

    /**
     * @dataProvider refusals
     * @param array<string, mixed> $override
     */
    public function testEachRefusalAtSaveIsWordForWordUnderItsFieldAndStoresNothing(array $override, string $field, string $message): void
    {
        self::assertSame([$field => $message], BackupJobRules::errors($override + self::FORM, ['d1']));
        try {
            $this->store()->add('admin', BackupJobRules::addPayload(self::payload($override + self::FORM)), ['d1']);
            self::fail('the job was stored');
        } catch (BackupJobRefused $e) {
            self::assertSame([$field => $message], $e->errors);
        }
        self::assertSame([], $this->files());
        $audit = $this->auditLines();
        self::assertSame('refused: ' . $message, $audit[0]['result']);
        self::assertNull($audit[0]['after']);
    }

    public function testABlankJobSavedUntouchedShowsTheFourRefusalsInTheFormsOrder(): void
    {
        $blank = ['name' => '', 'whole_subscription' => false, 'sources' => [], 'leave_out_logs' => true, 'destination' => '', 'runs' => BackupJobRules::DEFAULT_RUNS, 'keep' => ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0, 'everything' => false]];

        self::assertSame([
            'name' => 'Give the job a name.',
            'sources' => 'Tick at least one part.',
            'destination' => 'Choose a destination.',
            'keep' => 'Keep at least one backup: set one line above 0.',
        ], BackupJobRules::errors($blank, []));
    }

    public function testASecondThirdAndTenthJobAreSaved(): void
    {
        $store = $this->store();
        for ($n = 1; $n <= 10; $n++) {
            $record = $store->add('admin', BackupJobRules::addPayload(self::payload(['name' => 'Job ' . $n] + self::FORM)), ['d1']);
            self::assertSame('j' . $n, $record['id']);
        }

        self::assertCount(10, $store->all());
        self::assertSame(['j1', 'j2', 'j3', 'j10'], [$store->get('j1')['id'], $store->get('j2')['id'], $store->get('j3')['id'], $store->get('j10')['id']]);
        self::assertSame(array_fill(0, 10, 'ok'), array_column($this->auditLines(), 'result'));
    }

    /**
     * The one-job limit is gone from every file of the extension: no
     * screen, record or script says it any more.
     */
    public function testNoFileOfTheExtensionSaysThisVersionRunsOneJob(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../plib', \FilesystemIterator::SKIP_DOTS));
        $read = 0;
        foreach ($files as $file) {
            $read++;
            self::assertStringNotContainsString('runs one job', (string) file_get_contents((string) $file), (string) $file);
        }
        self::assertGreaterThan(50, $read, 'plib/ was read');
        self::assertFalse(defined(BackupJobRules::class . '::MAX_JOBS'));
        self::assertFalse(defined(BackupJobRules::class . '::ONE_JOB'));
    }

    /**
     * hasRecords() decides whether the jobs timer is installed: any record
     * file counts, readable or not; a store that cannot be listed throws,
     * which the installer counts as a job.
     */
    public function testHasRecordsSeesAnyRecordFileAndThrowsWhenTheStoreCannotBeListed(): void
    {
        self::assertFalse($this->store()->hasRecords(), 'no directory');
        mkdir($this->dir . '/etc/jobs', 0700, true);
        file_put_contents($this->dir . '/etc/jobs/.j1.json.0123456789ab.tmp', '{}');
        file_put_contents($this->dir . '/etc/jobs/notes.json', '{}');
        file_put_contents($this->dir . '/etc/jobs/j0.json', '{}');
        self::assertFalse($this->store()->hasRecords(), 'no record file among them');

        file_put_contents($this->dir . '/etc/jobs/j7.json', 'not a record');
        self::assertTrue($this->store()->hasRecords(), 'a record that cannot be read is still a job');
        unlink($this->dir . '/etc/jobs/j7.json');
        $this->store()->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);
        self::assertTrue($this->store()->hasRecords());

        self::rmTree($this->dir . '/etc/jobs');
        file_put_contents($this->dir . '/etc/jobs', 'a file');
        try {
            $this->store()->hasRecords();
            self::fail('a store that is not a directory was listed');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('could not list', $e->getMessage());
        }
        unlink($this->dir . '/etc/jobs');
        mkdir($this->dir . '/elsewhere', 0700);
        symlink($this->dir . '/elsewhere', $this->dir . '/etc/jobs');
        try {
            $this->store()->hasRecords();
            self::fail('a symbolic link was listed');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('is a symbolic link', $e->getMessage());
        }
    }

    public function testNoJobIsAddedWhileARecordCannotBeRead(): void
    {
        mkdir($this->dir . '/etc/jobs', 0700, true);
        file_put_contents($this->dir . '/etc/jobs/j1.json', "{broken\n");

        try {
            $this->store()->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);
            self::fail('a job was stored beside one that cannot be read');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('cannot be read', $e->getMessage());
        }
        self::assertSame(['j1.json'], $this->files());
        self::assertSame("{broken\n", file_get_contents($this->dir . '/etc/jobs/j1.json'), 'never overwritten');
        self::assertStringStartsWith('failed: ', $this->auditLines()[0]['result']);
    }

    /** @return iterable<string, array{array<string, int|string>}> */
    public static function runsOffered(): iterable
    {
        foreach (BackupJobRules::RUNS_HOURS as $hours) {
            yield 'every ' . $hours . ' hours' => [['every' => 'hours', 'hours' => $hours, 'minute' => 15, 'at' => '', 'weekday' => '', 'month_day' => '']];
        }
        yield 'every hour at minute 0' => [['every' => 'hours', 'hours' => 1, 'minute' => 0, 'at' => '', 'weekday' => '', 'month_day' => '']];
        yield 'every hour at minute 59' => [['every' => 'hours', 'hours' => 1, 'minute' => 59, 'at' => '', 'weekday' => '', 'month_day' => '']];
        yield 'daily at 00:00' => [['every' => 'daily', 'hours' => 0, 'minute' => 0, 'at' => '00:00', 'weekday' => '', 'month_day' => '']];
        yield 'daily at 23:59' => [['every' => 'daily', 'hours' => 0, 'minute' => 0, 'at' => '23:59', 'weekday' => '', 'month_day' => '']];
        foreach (BackupJobRules::RUNS_WEEKDAYS as $day) {
            yield 'weekly on ' . $day => [['every' => 'weekly', 'hours' => 0, 'minute' => 0, 'at' => '03:00', 'weekday' => $day, 'month_day' => '']];
        }
        yield 'monthly on day 1' => [['every' => 'monthly', 'hours' => 0, 'minute' => 0, 'at' => '04:30', 'weekday' => '', 'month_day' => '1']];
        yield 'monthly on day 28' => [['every' => 'monthly', 'hours' => 0, 'minute' => 0, 'at' => '04:30', 'weekday' => '', 'month_day' => '28']];
        yield 'monthly on the last day' => [['every' => 'monthly', 'hours' => 0, 'minute' => 0, 'at' => '04:30', 'weekday' => '', 'month_day' => 'last']];
    }

    /**
     * @dataProvider runsOffered
     * @param array<string, int|string> $runs
     */
    public function testEveryRunsTheFormOffersIsStoredAsTheCoreTakesIt(array $runs): void
    {
        $shuffled = array_reverse($runs, true);
        $record = $this->store()->add('admin', BackupJobRules::addPayload(self::payload(['runs' => $shuffled] + self::FORM)), ['d1']);

        self::assertSame($runs, $record['runs'], 'in the core\'s key order');
        self::assertSame(self::NOW, $record['runs_since']);
        self::assertSame($record, $this->store()->get('j1'));
        self::assertSame($runs, BackupJobRules::configEntry($record)['runs']);
    }

    /** @return iterable<string, array{mixed}> */
    public static function runsNoFormOffers(): iterable
    {
        $hours = ['every' => 'hours', 'hours' => 1, 'minute' => 0, 'at' => '', 'weekday' => '', 'month_day' => ''];
        $daily = BackupJobRules::DEFAULT_RUNS;
        $weekly = ['every' => 'weekly', 'weekday' => 'sunday'] + $daily;
        $monthly = ['every' => 'monthly', 'month_day' => '1'] + $daily;
        foreach ([0, 5, 7, 9, 10, 24] as $n) {
            yield 'every ' . $n . ' hours' => [['hours' => $n] + $hours];
        }
        yield 'hours as text' => [['hours' => '2'] + $hours];
        yield 'minute 60' => [['minute' => 60] + $hours];
        yield 'minute -1' => [['minute' => -1] + $hours];
        yield 'minute as text' => [['minute' => '15'] + $hours];
        yield 'a time with hours over 23' => [['at' => '24:00'] + $daily];
        yield 'a time without its leading 0' => [['at' => '1:00'] + $daily];
        yield 'a time with seconds' => [['at' => '01:00:00'] + $daily];
        yield 'a minute over 59 in the time' => [['at' => '01:60'] + $daily];
        yield 'a day in capitals' => [['weekday' => 'Sunday'] + $weekly];
        yield 'a short day' => [['weekday' => 'sun'] + $weekly];
        yield 'no day' => [['weekday' => ''] + $weekly];
        yield 'day 29' => [['month_day' => '29'] + $monthly];
        yield 'day 0' => [['month_day' => '0'] + $monthly];
        yield 'day 01' => [['month_day' => '01'] + $monthly];
        yield 'day as a number' => [['month_day' => 1] + $monthly];
        yield 'Last in capitals' => [['month_day' => 'Last'] + $monthly];
        yield 'yearly' => [['every' => 'yearly'] + $daily];
        yield 'no form' => [['every' => ''] + $daily];
        yield 'daily with a minute' => [['minute' => 5] + $daily];
        yield 'daily with hours' => [['hours' => 2] + $daily];
        yield 'daily with a day' => [['weekday' => 'monday'] + $daily];
        yield 'hours with a time' => [['at' => '01:00'] + $hours];
        yield 'weekly with a month day' => [['month_day' => '3'] + $weekly];
        yield 'a key missing' => [array_diff_key($daily, ['weekday' => true])];
        yield 'an unknown key' => [$daily + ['timezone' => 'UTC']];
        yield 'runs as text' => ['daily at 01:00'];
        yield 'runs as a list' => [array_values($daily)];
    }

    /**
     * A Runs no form offers is a refused payload (exit 2), not a message
     * under a field: the form offers only what the core takes.
     *
     * @dataProvider runsNoFormOffers
     */
    public function testARunsNoFormOffersIsARefusedPayload(mixed $runs): void
    {
        try {
            BackupJobRules::addPayload(self::payload(['runs' => $runs] + self::FORM));
            self::fail('the payload was taken');
        } catch (InvalidArgumentException $e) {
            self::assertNotInstanceOf(BackupJobRefused::class, $e);
        }
        if (is_array($runs)) {
            $this->expectException(InvalidArgumentException::class);
            BackupJobRules::setPayload(self::payload(['rev' => 1, 'name' => 'N', 'runs' => $runs, 'leave_out_logs' => true]));
        }
    }

    /**
     * Keep everything stores the six counts as 0 whatever was posted, and
     * reaches the configuration so (its years line, 0, is not written): a
     * Keep everything job rendered with a Keep table would be thinned by
     * its forget.
     */
    public function testKeepEverythingStoresTheSixCountsAs0WhateverWasPosted(): void
    {
        $store = $this->store();
        foreach ([
            ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0],
            ['hourly' => '24', 'daily' => 'x', 'weekly' => '-1', 'monthly' => 1000, 'last' => 1.5],
            ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0],
        ] as $n => $counts) {
            $form = ['name' => 'Archive ' . $n, 'keep' => $counts + ['everything' => true]] + self::FORM;
            self::assertSame([], BackupJobRules::errors(BackupJobRules::addPayload(self::payload($form)), ['d1']), 'nothing is refused under Keep');
            $record = $store->add('admin', BackupJobRules::addPayload(self::payload($form)), ['d1']);
            $everything = ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0, 'last' => 0, 'everything' => true];
            $entry = array_diff_key($everything, ['yearly' => 0]);
            self::assertSame($everything, $record['keep']);
            self::assertSame($everything, $store->get($record['id'])['keep']);
            self::assertSame($entry, BackupJobRules::configEntry($store->get($record['id']))['keep'], 'a years line of 0 is not written');
            self::assertSame($entry, $this->auditLines()[$n]['after']['keep']);
        }
    }

    public function testKeepEverythingMustBeATick(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BackupJobRules::addPayload(self::payload(['keep' => ['everything' => 'yes'] + self::FORM['keep']] + self::FORM));
    }

    public function testAnAddFilledByDuplicateCountsItsRunsFromItsOwnSave(): void
    {
        $store = $this->store();
        $first = $store->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);
        $this->now = self::LATER;
        $copy = ['name' => 'Copy of ' . $first['name']] + array_intersect_key($first, array_flip(BackupJobRules::FIELDS)) + self::FORM;
        $second = $store->add('admin', BackupJobRules::addPayload(self::payload($copy)), ['d1']);

        self::assertSame(['j2', 'Copy of Website backup', self::LATER, true], [$second['id'], $second['name'], $second['runs_since'], $second['enabled']]);
        self::assertSame(self::NOW, $store->get('j1')['runs_since'], 'the first job is left as it was');
    }

    /** @return iterable<string, array{string}> */
    public static function payloadsNoScreenSends(): iterable
    {
        $form = self::FORM;
        yield 'server settings ticked' => [json_encode(['sources' => ['files', 'server-settings']] + $form)];
        yield 'extra folders ticked' => [json_encode(['sources' => ['extra-folders']] + $form)];
        yield 'the whole subscription with server settings' => [json_encode(['whole_subscription' => true, 'sources' => ['panel-config', 'mail', 'files', 'db', 'server-settings']] + $form)];
        yield 'whole subscription not a tick' => [json_encode(['whole_subscription' => 1] + $form)];
        yield 'whole subscription missing' => [json_encode(array_diff_key($form, ['whole_subscription' => true]))];
        yield 'an unknown source' => [json_encode(['sources' => ['www']] + $form)];
        yield 'a source twice' => [json_encode(['sources' => ['files', 'files']] + $form)];
        yield 'a field not built' => [json_encode($form + ['warn_hours' => 48])];
        yield 'covers' => [json_encode(['covers' => ['kind' => 'plans', 'items' => ['1']]] + $form)];
        yield 'enabled' => [json_encode($form + ['enabled' => false])];
        yield 'runs_since' => [json_encode($form + ['runs_since' => '2026-11-01T00:00:00Z'])];
        yield 'no runs' => [json_encode(array_diff_key($form, ['runs' => true]))];
        yield 'keep everything left out' => [json_encode(['keep' => array_diff_key($form['keep'], ['everything' => true])] + $form)];
        yield 'a tier missing' => [json_encode(['keep' => ['daily' => 14, 'everything' => false]] + $form)];
        yield 'a field missing' => [json_encode(array_diff_key($form, ['leave_out_logs' => true]))];
        yield 'leave out logs not a tick' => [json_encode(['leave_out_logs' => 'yes'] + $form)];
        yield 'a name that is not text' => [json_encode(['name' => 7] + $form)];
        yield 'raw UTF-8' => ["{\"name\":\"B\xc3\xbcro\",\"sources\":[\"files\"],\"leave_out_logs\":true,\"destination\":\"d1\",\"runs\":{\"every\":\"daily\",\"hours\":0,\"minute\":0,\"at\":\"01:00\",\"weekday\":\"\",\"month_day\":\"\"},\"keep\":{\"hourly\":0,\"daily\":1,\"weekly\":0,\"monthly\":0,\"last\":0,\"everything\":false}}"];
        yield 'not an object' => ['["files"]'];
    }

    /** @dataProvider payloadsNoScreenSends */
    public function testAPayloadNoScreenSendsIsRefusedBeforeTheStore(string $json): void
    {
        $this->expectException(InvalidArgumentException::class);
        BackupJobRules::addPayload($json);
    }

    public function testANameMayBeAnyLanguageSentAsEscapes(): void
    {
        $record = $this->store()->add('admin', BackupJobRules::addPayload(json_encode(['name' => 'Büro täglich'] + self::FORM, JSON_THROW_ON_ERROR)), ['d1']);

        self::assertSame('Büro täglich', $record['name']);
    }

    public function testASavedJobChangesOnlyItsNameAndRunsAndRefusesAStaleRevision(): void
    {
        $store = $this->store();
        $first = $store->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);
        $this->now = self::LATER;

        $payload = BackupJobRules::setPayload(self::payload(['rev' => 1, 'name' => '  Nightly sites  ', 'runs' => BackupJobRules::DEFAULT_RUNS, 'leave_out_logs' => true]));
        $renamed = $store->set('j1', 'admin2', $payload['rev'], $payload['name'], $payload['runs'], $payload['leave_out_logs']);
        self::assertSame([2, 'Nightly sites', 'admin2', self::LATER], [$renamed['rev'], $renamed['name'], $renamed['changed_by'], $renamed['changed']]);
        self::assertSame(self::NOW, $renamed['runs_since'], 'a save that changes only the name keeps every due time');
        $others = array_flip(['rev', 'name', 'changed', 'changed_by']);
        self::assertSame(array_diff_key($first, $others), array_diff_key($renamed, $others));

        // Hourly would be J5 for this job (it keeps no hourly backups).
        $weekly = ['every' => 'weekly', 'hours' => 0, 'minute' => 0, 'at' => '02:00', 'weekday' => 'sunday', 'month_day' => ''];
        $this->now = '2026-11-13T08:00:00Z';
        $rescheduled = $store->set('j1', 'admin', 2, 'Nightly sites', $weekly, true);
        self::assertSame([3, $weekly, '2026-11-13T08:00:00Z'], [$rescheduled['rev'], $rescheduled['runs'], $rescheduled['runs_since']]);
        $others = array_flip(['rev', 'runs', 'runs_since', 'changed', 'changed_by']);
        self::assertSame(array_diff_key($renamed, $others), array_diff_key($rescheduled, $others));

        try {
            $store->set('j1', 'admin', 1, 'Older page', $weekly, true);
            self::fail('a stale change was stored');
        } catch (InvalidArgumentException $e) {
            self::assertSame(BackupJobStore::STALE, $e->getMessage());
        }
        try {
            $store->set('j1', 'admin', 3, ' ', $weekly, true);
            self::fail('an empty name was stored');
        } catch (BackupJobRefused $e) {
            self::assertSame(['name' => 'Give the job a name.'], $e->errors);
        }
        foreach (['<b>Nightly</b>', 'Sites > nightly'] as $name) {
            try {
                $store->set('j1', 'admin', 3, $name, $weekly, true);
                self::fail('a name with "<" or ">" was stored');
            } catch (BackupJobRefused $e) {
                self::assertSame(['name' => BackupJobRules::NAME_BAD], $e->errors);
            }
        }
        // A saved job may be moved to "Only when I press Run now"
        // (SCREENS-3 6e, open point 4); its runs_since stays as it was.
        $this->now = '2026-11-14T09:30:00Z';
        $byHand = $store->set('j1', 'admin', 3, 'Nightly sites', null, true);
        self::assertSame([4, null, '2026-11-13T08:00:00Z'], [$byHand['rev'], $byHand['runs'], $byHand['runs_since']]);
        self::assertSame($byHand, $store->get('j1'));
        self::assertSame($byHand, BackupJobRules::decode(BackupJobRules::encode($byHand), 'j1'), 'the record reads back with its runs_since');
        self::assertSame([null, '2026-11-13T08:00:00Z'], [BackupJobRules::configEntry($byHand)['runs'], BackupJobRules::configEntry($byHand)['runs_since']]);
        self::assertSame(['job-add', 'job-set', 'job-set', 'job-set', 'job-set', 'job-set', 'job-set', 'job-set'], array_column($this->auditLines(), 'kind'));
        self::assertSame(['ok', 'ok', 'ok', 'refused: ' . BackupJobStore::STALE, 'refused: Give the job a name.', 'refused: ' . BackupJobRules::NAME_BAD, 'refused: ' . BackupJobRules::NAME_BAD, 'ok'], array_column($this->auditLines(), 'result'));
    }

    public function testTurnOffAndTurnOnChangeOnlyOnOrOffWithTheirRevision(): void
    {
        $store = $this->store();
        $first = $store->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);
        $this->now = self::LATER;

        $off = $store->turnOff('j1', 'admin2', 1);
        self::assertSame([2, false, self::LATER, self::NOW], [$off['rev'], $off['enabled'], $off['turned_off'], $off['runs_since']]);
        $others = array_flip(['rev', 'enabled', 'turned_off', 'changed', 'changed_by']);
        self::assertSame(array_diff_key($first, $others), array_diff_key($off, $others));
        self::assertSame($off, $store->get('j1'));
        self::assertFalse(BackupJobRules::configEntry($off)['enabled']);
        self::assertArrayNotHasKey('turned_off', BackupJobRules::configEntry($off), 'the record\'s own, never in the configuration');

        try {
            $store->turnOff('j1', 'admin', 2);
            self::fail('a job off was turned off again');
        } catch (InvalidArgumentException $e) {
            self::assertSame('job j1 is already off', $e->getMessage());
        }
        try {
            $store->turnOn('j1', 'admin', 1);
            self::fail('a stale Turn on was stored');
        } catch (InvalidArgumentException $e) {
            self::assertSame(BackupJobStore::STALE, $e->getMessage());
        }

        $this->now = '2026-11-14T07:00:00Z';
        $on = $store->turnOn('j1', 'admin', 2);
        self::assertSame([3, true, null, '2026-11-14T07:00:00Z'], [$on['rev'], $on['enabled'], $on['turned_off'], $on['runs_since']], 'no run missed while off is made up');
        $others = array_flip(['rev', 'enabled', 'turned_off', 'runs_since', 'changed', 'changed_by']);
        self::assertSame(array_diff_key($off, $others), array_diff_key($on, $others));
        try {
            $store->turnOn('j1', 'admin', 3);
            self::fail('a job on was turned on again');
        } catch (InvalidArgumentException $e) {
            self::assertSame('job j1 is already on', $e->getMessage());
        }
        self::assertSame($on, $store->get('j1'));

        $audit = $this->auditLines();
        self::assertSame(['job-add', 'job-off', 'job-off', 'job-on', 'job-on', 'job-on'], array_column($audit, 'kind'));
        self::assertSame(['ok', 'ok', 'refused: job j1 is already off', 'refused: ' . BackupJobStore::STALE, 'ok', 'refused: job j1 is already on'], array_column($audit, 'result'));
        self::assertSame([true, false], [$audit[1]['before']['enabled'], $audit[1]['after']['enabled']]);
        self::assertSame([false, true], [$audit[4]['before']['enabled'], $audit[4]['after']['enabled']]);
        self::assertSame('j1', $audit[4]['job']);
    }

    /**
     * A record slice 1 wrote (Runs null, no runs_since, no turned_off) is
     * read, listed and rendered as it was; its next save adds turned_off,
     * and runs_since only once its Runs are set.
     */
    public function testARecordSlice1WroteIsReadAsItIsAndGainsTheNewKeysOnlyWhenSaved(): void
    {
        mkdir($this->dir . '/etc/jobs', 0700, true);
        $file = (string) file_get_contents(self::SLICE_1_RECORD);
        self::assertStringNotContainsString('turned_off', $file);
        self::assertStringNotContainsString('runs_since', $file);
        file_put_contents($this->dir . '/etc/jobs/j1.json', $file);
        $store = $this->store();

        $record = $store->get('j1');
        self::assertNull($record['runs']);
        self::assertNull($record['runs_since']);
        self::assertNull($record['turned_off']);
        self::assertTrue($record['enabled']);
        self::assertSame([$record], $store->all());
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/config-jobs.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame($fixture['jobs'][0], BackupJobRules::configEntry($record));
        self::assertSame($file, file_get_contents($this->dir . '/etc/jobs/j1.json'), 'reading writes nothing');

        $this->now = self::LATER;
        $renamed = $store->set('j1', 'admin', 1, 'Nightly sites', null, true);
        self::assertNull($renamed['runs']);
        self::assertNull($renamed['runs_since']);
        $saved = json_decode((string) file_get_contents($this->dir . '/etc/jobs/j1.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('turned_off', $saved);
        self::assertNull($saved['turned_off']);
        self::assertArrayNotHasKey('runs_since', $saved);
        self::assertArrayNotHasKey('runs_since', BackupJobRules::configEntry($renamed));

        $off = $store->turnOff('j1', 'admin', 2);
        $on = $store->turnOn('j1', 'admin', 3);
        self::assertNull($on['runs_since'], 'a job without Runs has nothing to count from');
        self::assertSame(array_diff_key($renamed, array_flip(['rev'])), array_diff_key($on, array_flip(['rev'])));
        self::assertSame(self::LATER, $off['turned_off']);

        $this->now = '2026-11-15T06:00:00Z';
        $scheduled = $store->set('j1', 'admin', 4, 'Nightly sites', BackupJobRules::DEFAULT_RUNS, true);
        self::assertSame([BackupJobRules::DEFAULT_RUNS, '2026-11-15T06:00:00Z'], [$scheduled['runs'], $scheduled['runs_since']]);
        self::assertSame('2026-11-15T06:00:00Z', BackupJobRules::configEntry($scheduled)['runs_since']);
        self::assertSame($scheduled, $store->get('j1'));
    }

    /** @return iterable<string, array{string}> */
    public static function setPayloadsRefused(): iterable
    {
        $runs = json_encode(BackupJobRules::DEFAULT_RUNS);
        yield 'a destination change' => ['{"rev":1,"name":"N","runs":' . $runs . ',"leave_out_logs":true,"destination":"d2"}'];
        yield 'a keep change' => ['{"rev":1,"name":"N","runs":' . $runs . ',"leave_out_logs":true,"keep":{"hourly":0,"daily":1,"weekly":0,"monthly":0,"last":0,"everything":false}}'];
        yield 'a source change' => ['{"rev":1,"name":"N","runs":' . $runs . ',"leave_out_logs":true,"sources":["db"]}'];
        yield 'a change to the whole subscription' => ['{"rev":1,"name":"N","runs":' . $runs . ',"leave_out_logs":true,"whole_subscription":true}'];
        yield 'turned off by a save' => ['{"rev":1,"name":"N","runs":' . $runs . ',"leave_out_logs":true,"enabled":false}'];
        yield 'no runs' => ['{"rev":1,"name":"N","leave_out_logs":true}'];
        yield 'no rev' => ['{"name":"N","runs":' . $runs . ',"leave_out_logs":true}'];
        yield 'rev 0' => ['{"rev":0,"name":"N","runs":' . $runs . ',"leave_out_logs":true}'];
        yield 'no leave_out_logs' => ['{"rev":1,"name":"N","runs":' . $runs . '}'];
        yield 'leave_out_logs not a tick' => ['{"rev":1,"name":"N","runs":' . $runs . ',"leave_out_logs":"0"}'];
        yield 'leave_out_logs null' => ['{"rev":1,"name":"N","runs":' . $runs . ',"leave_out_logs":null}'];
    }

    /** @dataProvider setPayloadsRefused */
    public function testASavedJobsDestinationTicksAndKeepCannotBeChanged(string $json): void
    {
        $this->expectException(InvalidArgumentException::class);
        BackupJobRules::setPayload($json);
    }

    /** @return iterable<string, array{string}> */
    public static function revPayloadsRefused(): iterable
    {
        yield 'no rev' => ['{}'];
        yield 'rev 0' => ['{"rev":0}'];
        yield 'rev as text' => ['{"rev":"2"}'];
        yield 'with a name' => ['{"rev":2,"name":"N"}'];
        yield 'with enabled' => ['{"rev":2,"enabled":true}'];
        yield 'not an object' => ['[2]'];
    }

    /** @dataProvider revPayloadsRefused */
    public function testTurnOffAndTurnOnTakeOnlyTheRevision(string $json): void
    {
        self::assertSame(7, BackupJobRules::revPayload('{"rev":7}'));
        $this->expectException(InvalidArgumentException::class);
        BackupJobRules::revPayload($json);
    }

    public function testOnlyRootWrites(): void
    {
        $this->root = false;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('only as root');
        $this->store()->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function recordsNotBuilt(): iterable
    {
        yield 'runs not whole' => [['runs' => ['every' => 'daily', 'at' => '01:00']]];
        yield 'runs every 5 hours' => [['runs' => ['every' => 'hours', 'hours' => 5, 'minute' => 0, 'at' => '', 'weekday' => '', 'month_day' => '']]];
        yield 'runs without runs_since' => [['runs_since' => null]];
        yield 'runs_since not a time' => [['runs_since' => '2026-11-11 09:00']];
        yield 'keep everything with a count' => [['keep' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'everything' => true]]];
        yield 'keep everything not a tick' => [['keep' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'everything' => 1]]];
        yield 'covers a plan' => [['covers' => ['kind' => 'plans', 'items' => ['1']]]];
        yield 'server settings' => [['sources' => ['files', 'server-settings']]];
        yield 'plesk configuration before mail' => [['sources' => ['files', 'panel-config', 'mail']]];
        yield 'mail before files' => [['sources' => ['mail', 'files']]];
        yield 'whole subscription written false' => [['whole_subscription' => false]];
        yield 'whole subscription not a tick' => [['whole_subscription' => 'yes']];
        yield 'whole subscription with no source' => [['whole_subscription' => true, 'sources' => []]];
        yield 'customers may restore' => [['customers_may_restore' => true]];
        yield 'off without the time it was turned off' => [['enabled' => false]];
        yield 'on with a time it was turned off' => [['turned_off' => self::NOW]];
        yield 'turned off not a time' => [['enabled' => false, 'turned_off' => 'yesterday']];
        yield 'enabled not a tick' => [['enabled' => 1]];
        yield 'warn hours' => [['warn_hours' => 48]];
        yield 'a 0.3.0 destination name' => [['destination' => 'storagebox']];
        yield 'keep all zero' => [['keep' => ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0, 'everything' => false]]];
        yield 'an unknown key' => [['schedule' => 'nightly']];
        yield 'runs_since without turned_off' => [[], ['turned_off']];
        yield 'no Runs, runs_since without turned_off' => [['runs' => null], ['turned_off']];
        yield 'Runs without runs_since or turned_off' => [[], ['runs_since', 'turned_off']];
        yield 'Runs with turned_off but no runs_since' => [[], ['runs_since']];
        yield 'runs_since written as null' => [['runs' => null, 'runs_since' => null]];
    }

    /**
     * @dataProvider recordsNotBuilt
     * @param array<string, mixed> $override
     * @param list<string>         $drop    keys the record file leaves out
     */
    public function testARecordFileIsReadAsStrictlyAsItIsWritten(array $override, array $drop = []): void
    {
        $values = BackupJobRules::values(self::FORM, ['d1']);
        // A record of a job that is not the whole subscription has no
        // whole_subscription key (encode()); an override may add one.
        $created = array_diff_key(BackupJobRules::create('j1', $values, 'admin', self::NOW), ['whole_subscription' => true]);
        // Nor a `yearly` of 0 in its Keep (keepFile()).
        $created['keep'] = array_diff_key($created['keep'], ['yearly' => 0]);
        $record = array_diff_key(array_replace($created, $override), array_flip($drop));
        self::assertSame(BackupJobRules::create('j1', $values, 'admin', self::NOW), BackupJobRules::decode(json_encode($created, JSON_THROW_ON_ERROR), 'j1'));

        $this->expectException(InvalidArgumentException::class);
        BackupJobRules::decode(json_encode($record, JSON_THROW_ON_ERROR), 'j1');
    }

    public function testASlice1RecordSavedBySlice2WithoutRunsIsRead(): void
    {
        $record = BackupJobRules::decode((string) file_get_contents(self::SLICE_1_RECORD), 'j1');
        $off = BackupJobRules::switched($record, false, 'admin', self::LATER);
        $text = BackupJobRules::encode($off);

        self::assertArrayNotHasKey('runs_since', json_decode($text, true, 32, JSON_THROW_ON_ERROR));
        self::assertSame($off, BackupJobRules::decode($text, 'j1'));
    }

    public function testARecordOffWithItsTimeIsRead(): void
    {
        $record = array_replace(BackupJobRules::create('j1', BackupJobRules::values(self::FORM, ['d1']), 'admin', self::NOW), ['enabled' => false, 'turned_off' => self::LATER]);

        self::assertSame($record, BackupJobRules::decode(BackupJobRules::encode($record), 'j1'));
    }

    public function testTheConfigEntryIsTheRecordWithoutItsRevisionTurnedOffAndTimes(): void
    {
        $record = BackupJobRules::create('j3', BackupJobRules::values([
            'name' => 'Site archive',
            'runs' => BackupJobRules::DEFAULT_RUNS,
            'keep' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'everything' => true],
        ] + self::FORM, ['d1']), 'admin', '2026-11-01T00:00:00Z');
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/config-jobs-runs.json'), true, 32, JSON_THROW_ON_ERROR);

        self::assertSame($fixture['jobs'][2], BackupJobRules::configEntry($record));
        self::assertSame(BackupJobRules::CONFIG_KEYS, array_keys(BackupJobRules::configEntry($record)));

        $slice1 = BackupJobRules::decode((string) file_get_contents(self::SLICE_1_RECORD), 'j1');
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/config-jobs.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame($fixture['jobs'][0], BackupJobRules::configEntry($slice1));
        self::assertSame(array_values(array_diff(BackupJobRules::CONFIG_KEYS, ['runs_since'])), array_keys(BackupJobRules::configEntry($slice1)));
    }

    // ----- the issued-ids ledger -----

    /** A record file for $id as release 3 wrote it, put there by hand. */
    private function putRecord(string $id): void
    {
        if (!is_dir($this->dir . '/etc/jobs')) {
            mkdir($this->dir . '/etc/jobs', 0700, true);
        }
        $record = BackupJobRules::create($id, BackupJobRules::values(self::FORM, ['d1']), 'admin', self::NOW);
        file_put_contents($this->dir . '/etc/jobs/' . $id . '.json', BackupJobRules::encode($record));
    }

    private function put(string $relative, string $content): void
    {
        $path = $this->dir . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, $content);
    }

    private function addOne(): string
    {
        return $this->store()->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1'])['id'];
    }

    private function ledger(): string
    {
        return (string) file_get_contents($this->dir . '/etc/ids.json');
    }

    public function testWithoutALedgerTheNextIdIsOneAboveTheHighestRecordAndTheLedgerIsWritten(): void
    {
        $this->putRecord('j1');
        $this->putRecord('j3');

        self::assertSame('j4', $this->addOne());
        self::assertSame(['version' => 1, 'job' => 4], json_decode($this->ledger(), true, 4, JSON_THROW_ON_ERROR));
        self::assertSame(0600, fileperms($this->dir . '/etc/ids.json') & 0777);
        self::assertSame('j5', $this->addOne());
        self::assertSame(5, json_decode($this->ledger(), true, 4, JSON_THROW_ON_ERROR)['job']);
    }

    public function testAnIdIsNeverGivenAgainAfterItsRecordIsRemovedByHand(): void
    {
        self::assertSame('j1', $this->addOne());
        unlink($this->dir . '/etc/jobs/j1.json');
        self::assertSame('j2', $this->addOne(), 'never j1 again');

        self::assertSame('j3', $this->addOne());
        unlink($this->dir . '/etc/jobs/j3.json');
        unlink($this->dir . '/etc/jobs/j2.json');
        self::assertSame('j4', $this->addOne(), 'never j2 or j3 again');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function seeds(): iterable
    {
        yield 'a job of config.json' => ['etc/config.json', '{"version": 1, "jobs": [{"id": "j2", "name": "A"}, {"id": "j5", "name": "B"}, {"id": "j-custom", "name": "C"}]}', 'j6'];
        yield 'a key of state-jobs.json' => ['var/state-jobs.json', '{"j7": {"example.test": {"files": {"ok": true}}}, "j3": {}}', 'j8'];
        yield 'a key of jobs-copied.json' => ['var/jobs-copied.json', '{"j9": {"example.test": "2026-11-12T01:00:00Z"}}', 'j10'];
        yield 'config.json without jobs' => ['etc/config.json', '{"version": 1}', 'j1'];
    }

    /** @dataProvider seeds */
    public function testWithoutALedgerOrARecordTheIdsTheCoreStillNamesAreNotGivenAgain(string $file, string $content, string $next): void
    {
        $this->put($file, $content);

        self::assertSame($next, $this->addOne());
        self::assertSame((int) substr($next, 1), json_decode($this->ledger(), true, 4, JSON_THROW_ON_ERROR)['job']);
    }

    public function testALedgerLowerThanARecordFileGivesWayToTheRecord(): void
    {
        $this->put('etc/ids.json', '{"version": 1, "job": 2}');
        $this->putRecord('j5');

        self::assertSame('j6', $this->addOne());
        self::assertSame(6, json_decode($this->ledger(), true, 4, JSON_THROW_ON_ERROR)['job']);
    }

    public function testALedgerThatExistsIsNeverSeededAgain(): void
    {
        $this->put('etc/ids.json', '{"version": 1, "job": 3}');
        $this->put('etc/config.json', '{"jobs": [{"id": "j40"}]}');

        self::assertSame('j4', $this->addOne(), 'the ledger is read, config.json is not');
    }

    /** @return iterable<string, array{string}> */
    public static function ledgersRefused(): iterable
    {
        yield 'not JSON' => ['{"version": 1, "job": 4'];
        yield 'empty' => [''];
        yield 'an array' => ['[1, 4]'];
        yield 'an unknown key' => ['{"version": 1, "job": 4, "held": 2}'];
        yield 'no job' => ['{"version": 1}'];
        yield 'no version' => ['{"job": 4}'];
        yield 'version 2' => ['{"version": 2, "job": 4}'];
        yield 'job as text' => ['{"version": 1, "job": "4"}'];
        yield 'job 0' => ['{"version": 1, "job": 0}'];
        yield 'job negative' => ['{"version": 1, "job": -3}'];
        yield 'job a fraction' => ['{"version": 1, "job": 4.0}'];
        yield 'job above the limit' => ['{"version": 1, "job": 1000000000}'];
    }

    /** @dataProvider ledgersRefused */
    public function testALedgerNotOfTheStrictShapeRefusesTheAddAndIsLeftAsItIs(string $content): void
    {
        $this->putRecord('j1');
        $this->put('etc/ids.json', $content);

        $this->assertAddFails('ids.json');
        self::assertSame($content, $this->ledger(), 'left as it is');
        self::assertSame(['j1.json'], $this->files(), 'nothing written');
    }

    public function testALedgerThatIsASymbolicLinkOrUnreadableRefusesTheAdd(): void
    {
        $this->put('elsewhere.json', '{"version": 1, "job": 4}');
        mkdir($this->dir . '/etc', 0700, true);
        symlink($this->dir . '/elsewhere.json', $this->dir . '/etc/ids.json');
        $this->assertAddFails('is a symbolic link');
        self::assertTrue(is_link($this->dir . '/etc/ids.json'));
        self::assertSame('{"version": 1, "job": 4}', file_get_contents($this->dir . '/elsewhere.json'));
        self::assertSame([], $this->files());

        unlink($this->dir . '/etc/ids.json');
        mkdir($this->dir . '/etc/ids.json');
        $this->assertAddFails('ids.json');
        self::assertTrue(is_dir($this->dir . '/etc/ids.json'));
        rmdir($this->dir . '/etc/ids.json');

        self::assertSame([], $this->files());
    }

    /** @return iterable<string, array{string, string}> */
    public static function seedsRefused(): iterable
    {
        foreach (['etc/config.json', 'var/state-jobs.json', 'var/jobs-copied.json'] as $file) {
            yield basename($file) . ' not JSON' => [$file, '{"j4": '];
            yield basename($file) . ' not an object' => [$file, '["j4"]'];
            yield basename($file) . ' empty' => [$file, ''];
        }
        yield 'config.json jobs not a list' => ['etc/config.json', '{"jobs": {"j4": {}}}'];
        yield 'config.json a job without an id' => ['etc/config.json', '{"jobs": [{"name": "A"}]}'];
        yield 'config.json a job id not text' => ['etc/config.json', '{"jobs": [{"id": 4}]}'];
    }

    /** @dataProvider seedsRefused */
    public function testAFileTheSeedCannotReadRefusesTheAddAndNothingIsWritten(string $file, string $content): void
    {
        $this->put($file, $content);

        $this->assertAddFails(basename($file));
        self::assertFileDoesNotExist($this->dir . '/etc/ids.json');
        self::assertSame([], $this->files());
        self::assertSame($content, file_get_contents($this->dir . '/' . $file));
    }

    public function testASeedFileThatCannotBeReadRefusesTheAdd(): void
    {
        foreach (['etc/config.json', 'var/state-jobs.json', 'var/jobs-copied.json'] as $file) {
            mkdir($this->dir . '/' . $file, 0700, true);
            $this->assertAddFails(basename($file));
            self::assertFileDoesNotExist($this->dir . '/etc/ids.json');
            rmdir($this->dir . '/' . $file);
        }
        self::assertSame('j1', $this->addOne(), 'absent, each is read as none');
    }

    public function testTheLedgerIsWrittenBeforeTheRecordSoAFailedRecordWriteLeavesTheNumberUsed(): void
    {
        // The jobs "directory" is a file: the ledger beside it is written,
        // then the record cannot be.
        $this->put('etc/jobs', 'not a directory');
        $this->assertAddFails('could not create');
        self::assertSame(1, json_decode($this->ledger(), true, 4, JSON_THROW_ON_ERROR)['job']);

        unlink($this->dir . '/etc/jobs');
        self::assertSame('j2', $this->addOne(), 'j1 was issued, though its record was never written');
    }

    public function testAFormRefusedAtSaveIssuesNoId(): void
    {
        try {
            $this->store()->add('admin', BackupJobRules::addPayload(self::payload(['name' => ''] + self::FORM)), ['d1']);
            self::fail('stored');
        } catch (BackupJobRefused) {
        }
        self::assertFileDoesNotExist($this->dir . '/etc/ids.json');
        self::assertSame('j1', $this->addOne());
    }

    /**
     * A store built without the ledger, config.json and state paths (only
     * fromPlesk() passes the server's) refuses to add, so no test and no
     * other caller ever reads or writes /etc/relical/ids.json.
     */
    public function testAStoreWithoutItsLedgerPathsAddsNothing(): void
    {
        $store = new BackupJobStore($this->dir . '/etc/jobs', new PanelAudit($this->dir . '/var/panel/audit.jsonl'), null, 0.3, static fn (): bool => true);
        try {
            $store->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);
            self::fail('added without a ledger');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('ledger', $e->getMessage());
        }
        self::assertSame([], $this->files());

        $source = (string) file_get_contents(__DIR__ . '/../plib/library/Relical/BackupJobStore.php');
        self::assertStringContainsString('new self(Paths::BACKUP_JOBS_DIR, PanelAudit::fromPlesk(), null, self::LOCK_WAIT, null, Paths::JOB_IDS, Paths::CONFIG, Paths::STATE_DIR)', $source);
        self::assertSame('/etc/relical/ids.json', \Noiz\Relical\Paths::JOB_IDS);
    }

    private function assertAddFails(string $words): void
    {
        try {
            $this->addOne();
            self::fail('the add was taken');
        } catch (RuntimeException $e) {
            self::assertStringContainsString($words, $e->getMessage());
        }
    }

    // ----- the whole subscription and Mail -----

    /** @return iterable<string, array{string}> */
    public static function savedRecords(): iterable
    {
        yield 'slice 1' => [self::SLICE_1_RECORD];
        yield 'release 3 hourly' => [self::RELEASE_3_HOURLY];
        yield 'release 3 keeping everything' => [self::RELEASE_3_ARCHIVE];
    }

    /** @dataProvider savedRecords */
    public function testRecordsOfReleases1To3RoundTripByteForByteAndRenderAsBefore(string $path): void
    {
        $file = (string) file_get_contents($path);
        $raw = json_decode($file, true, 32, JSON_THROW_ON_ERROR);
        $record = BackupJobRules::decode($file, $raw['id']);

        self::assertFalse($record['whole_subscription']);
        self::assertSame(['files', 'db'], $record['sources']);
        // A slice 1 record gains turned_off at its next write, as release 2
        // and 3 wrote it (contract, slice 2); nothing else changes.
        $expected = $raw['runs'] === null && !array_key_exists('turned_off', $raw)
            ? str_replace("    \"enabled\": true,\n", "    \"enabled\": true,\n    \"turned_off\": null,\n", $file)
            : $file;
        self::assertSame($expected, BackupJobRules::encode($record));
        self::assertSame(BackupJobRules::encode($record), BackupJobRules::encode(BackupJobRules::decode(BackupJobRules::encode($record), $raw['id'])));
        self::assertStringNotContainsString('whole_subscription', BackupJobRules::encode($record));
        $entry = array_diff_key($raw, array_flip(['rev', 'turned_off', 'created', 'changed', 'changed_by']));
        self::assertSame($entry, BackupJobRules::configEntry($record));
    }

    // ----- Subscriptions and Except (slice 4) -----

    /** @return iterable<string, array{string, string, array{kind: string, items: list<string>}, list<string>}> */
    public static function choiceRecords(): iterable
    {
        $g = static fn (int $n): string => sprintf('6f1c2d3e-0000-4000-8000-%012d', $n);
        yield 'switched on' => [__DIR__ . '/fixtures/job-record-switched-on.json', 'j2', ['kind' => 'switched_on', 'items' => []], []];
        yield 'service plans' => [__DIR__ . '/fixtures/job-record-plans.json', 'j3', ['kind' => 'plans', 'items' => ['7d1e0000-0000-4000-8000-000000000001', '7d1e0000-0000-4000-8000-000000000002']], []];
        yield 'customers or resellers' => [__DIR__ . '/fixtures/job-record-clients.json', 'j4', ['kind' => 'clients', 'items' => ['c9280000-0000-4000-8000-000000000001']], []];
        yield 'only these subscriptions' => [__DIR__ . '/fixtures/job-record-subscriptions.json', 'j5', ['kind' => 'subscriptions', 'items' => [$g(1), $g(2)]], []];
        yield 'with Except' => [__DIR__ . '/fixtures/job-record-except.json', 'j6', ['kind' => 'switched_on', 'items' => []], [$g(3), $g(4)]];
    }

    /**
     * A record of every choice of Subscriptions, and one with Except,
     * reads and writes back byte for byte and renders its configuration
     * entry with covers and except as the record holds them, the keys in
     * the core's order.
     *
     * @dataProvider choiceRecords
     * @param array{kind: string, items: list<string>} $covers
     * @param list<string> $except
     */
    public function testARecordOfEveryChoiceAndExceptRoundTripsAndRendersAsItIs(string $path, string $id, array $covers, array $except): void
    {
        $file = (string) file_get_contents($path);
        $record = BackupJobRules::decode($file, $id);

        self::assertSame($covers, $record['covers']);
        self::assertSame($except, $record['except']);
        self::assertSame($file, BackupJobRules::encode($record));
        $raw = json_decode($file, true, 32, JSON_THROW_ON_ERROR);
        $entry = BackupJobRules::configEntry($record);
        self::assertSame(array_diff_key($raw, array_flip(['rev', 'turned_off', 'created', 'changed', 'changed_by'])), $entry);
        self::assertSame(BackupJobRules::CONFIG_KEYS, array_keys($entry));
        // The rest is the release 3 record it was made from.
        $hourly = json_decode((string) file_get_contents(self::RELEASE_3_HOURLY), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(array_diff_key($hourly, array_flip(['id', 'name', 'covers', 'except'])), array_diff_key($raw, array_flip(['id', 'name', 'covers', 'except'])));
    }

    public function testANewJobStillCoversTheWholeServerWithNoExcept(): void
    {
        $record = $this->store()->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);

        self::assertSame(['kind' => 'server', 'items' => []], $record['covers']);
        self::assertSame([], $record['except']);
    }

    /** @return iterable<string, array{0: mixed, 1: mixed, 2: string, 3?: ?string}> */
    public static function choicesRefused(): iterable
    {
        $a = '6f1c2d3e-0000-4000-8000-000000000001';
        $b = '6f1c2d3e-0000-4000-8000-000000000002';
        yield 'a plan item' => [['kind' => 'plan_item', 'items' => []], [], 'covers plan_item of job j1 is not built in this version'];
        yield 'a plan item with an item' => [['kind' => 'plan_item', 'items' => ['relical-web']], [], 'covers plan_item of job j1 is not built in this version'];
        yield 'an unknown kind' => [['kind' => 'domains', 'items' => []], [], 'the covers of job j1 must be server, switched_on, plans, clients or subscriptions'];
        yield 'no kind' => [['items' => []], [], 'the covers of job j1 must be a kind and its items', 'covers is missing "kind"'];
        yield 'a key more' => [['kind' => 'server', 'items' => [], 'all' => true], [], 'the covers of job j1 must be a kind and its items', 'covers has the unknown key "all"'];
        yield 'the keys in another order' => [['items' => [], 'kind' => 'server'], [], 'the covers of job j1 must be a kind and its items', null];
        yield 'a kind that is not text' => [['kind' => 1, 'items' => []], [], 'the covers of job j1 must be a kind and its items'];
        yield 'the whole server with an item' => [['kind' => 'server', 'items' => [$a]], [], 'the covers server of job j1 lists nothing'];
        yield 'switched on with an item' => [['kind' => 'switched_on', 'items' => [$a]], [], 'the covers switched_on of job j1 lists nothing'];
        yield 'service plans without one' => [['kind' => 'plans', 'items' => []], [], 'the covers plans of job j1 must list at least one'];
        yield 'customers without one' => [['kind' => 'clients', 'items' => []], [], 'the covers clients of job j1 must list at least one'];
        yield 'subscriptions without one' => [['kind' => 'subscriptions', 'items' => []], [], 'the covers subscriptions of job j1 must list at least one'];
        yield 'an item that is a name' => [['kind' => 'plans', 'items' => ['Business']], [], 'the covers items of job j1 must be GUIDs in lower case (^[0-9a-f][0-9a-f-]{7,63}$)'];
        yield 'an item in upper case' => [['kind' => 'plans', 'items' => [strtoupper($a)]], [], 'the covers items of job j1 must be GUIDs in lower case'];
        yield 'an item that is not text' => [['kind' => 'plans', 'items' => [7]], [], 'the covers items of job j1 must be GUIDs in lower case'];
        yield 'an item twice' => [['kind' => 'clients', 'items' => [$a, $b, $a]], [], 'the covers items of job j1 list ' . $a . ' twice'];
        yield 'items not a list' => [['kind' => 'plans', 'items' => ['x' => $a]], [], 'the covers items of job j1 must be a list'];
        yield 'items not given as a list' => [['kind' => 'server', 'items' => null], [], 'the covers items of job j1 must be a list'];
        yield 'an except that is not a GUID' => [['kind' => 'server', 'items' => []], ['example.test'], 'the except of job j1 must be GUIDs in lower case'];
        yield 'an except twice' => [['kind' => 'switched_on', 'items' => []], [$a, $a], 'the except of job j1 list ' . $a . ' twice'];
        yield 'an except not a list' => [['kind' => 'server', 'items' => []], null, 'the except of job j1 must be a list'];
        yield 'only these with an except' => [['kind' => 'subscriptions', 'items' => [$a]], [$b], 'job j1 takes only the subscriptions it lists, so its except must be empty'];
    }

    /**
     * Check (4): covers.items are distinct lower-case GUIDs, none for the
     * whole server and switched on, at least one for the other three;
     * except distinct GUIDs and none with "only these subscriptions";
     * plan_item stays refused as not built. In a record file and in a
     * record handed to configEntry() alike; a record file whose covers
     * keys are missing, more or in another order is read by its strict
     * reader, which names the key, or puts the two keys in their order
     * ($fileMessage null), as it did before.
     *
     * @dataProvider choicesRefused
     */
    public function testAChoiceOrExceptNotByTheRulesIsRefused(mixed $covers, mixed $except, string $message, ?string $fileMessage = ''): void
    {
        $created = BackupJobRules::create('j1', BackupJobRules::values(self::FORM, ['d1']), 'admin', self::NOW);
        $record = array_replace($created, ['covers' => $covers, 'except' => $except]);
        try {
            BackupJobRules::configEntry($record);
            self::fail('configEntry took it');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        if ($fileMessage === null) {
            self::assertSame(['kind' => 'server', 'items' => []], BackupJobRules::decode(BackupJobRules::encode($record), 'j1')['covers']);

            return;
        }
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($fileMessage === '' ? $message : $fileMessage);
        BackupJobRules::decode(BackupJobRules::encode($record), 'j1');
    }

    public function testAWholeSubscriptionJobKeepsItsKeyAndRendersEveryBuiltPart(): void
    {
        $form = ['name' => 'Whole subscription', 'whole_subscription' => true, 'sources' => ['files', 'db', 'mail']] + self::FORM;
        $record = $this->store()->add('admin', BackupJobRules::addPayload(self::payload($form)), ['d1']);

        self::assertTrue($record['whole_subscription']);
        self::assertSame(['files', 'db', 'mail'], $record['sources']);
        $file = (string) file_get_contents($this->dir . '/etc/jobs/j1.json');
        self::assertSame(['id', 'rev', 'name', 'whole_subscription', 'sources'], array_slice(array_keys(json_decode($file, true, 32, JSON_THROW_ON_ERROR)), 0, 5));
        self::assertSame($record, BackupJobRules::decode($file, 'j1'));
        self::assertSame($file, BackupJobRules::encode($record));

        $entry = BackupJobRules::configEntry($record);
        self::assertSame(['files', 'db', 'mail', 'panel-config'], $entry['sources']);
        self::assertArrayNotHasKey('whole_subscription', $entry);
        self::assertSame(BackupJobRules::CONFIG_KEYS, array_keys($entry));
        self::assertSame(['files', 'db', 'mail', 'panel-config'], BackupJobRules::BUILT_SOURCES);
        self::assertArrayNotHasKey('whole_subscription', $this->auditLines()[0]['after']);

        // Rule 22: a whole-subscription job renders every part this
        // version builds, whatever its record lists.
        $older = array_replace($record, ['sources' => ['files', 'db']]);
        self::assertSame(['files', 'db', 'mail', 'panel-config'], BackupJobRules::configEntry($older)['sources']);
    }

    public function testOnlyTheseParts(): void
    {
        $mail = $this->store()->add('admin', BackupJobRules::addPayload(self::payload(['sources' => ['mail']] + self::FORM)), ['d1']);
        self::assertSame([false, ['mail']], [$mail['whole_subscription'], $mail['sources']]);
        self::assertSame(['mail'], BackupJobRules::configEntry($mail)['sources']);

        $all = $this->store()->add('admin', BackupJobRules::addPayload(self::payload(['sources' => ['mail', 'db', 'files']] + self::FORM)), ['d1']);
        self::assertSame(['files', 'db', 'mail'], $all['sources'], 'in run order as the record keeps it');
    }

    // ----- what a saved job may change -----

    public function testChangeableNamesTheFieldsASavedJobMayChange(): void
    {
        $values = BackupJobRules::values(self::FORM, ['d1']);
        $files = BackupJobRules::create('j1', $values, 'admin', self::NOW);
        self::assertSame(['name', 'runs', 'leave_out_logs', 'enabled'], BackupJobRules::changeable($files));
        self::assertSame(['name', 'runs', 'enabled'], BackupJobRules::changeable(array_replace($files, ['sources' => ['db', 'mail']])));
        self::assertSame(['name', 'runs', 'leave_out_logs', 'enabled'], BackupJobRules::changeable(array_replace($files, ['whole_subscription' => true, 'sources' => ['db']])));
        self::assertSame(['name', 'runs', 'leave_out_logs', 'enabled'], BackupJobRules::changeable(BackupJobRules::decode((string) file_get_contents(self::SLICE_1_RECORD), 'j1')));
        self::assertSame(['name', 'runs', 'enabled'], BackupJobRules::changeable(array_replace($files, ['sources' => ['mail']])));
    }

    public function testASaveChangesLeaveOutLogFilesOnlyForAJobWithWebsiteFiles(): void
    {
        $store = $this->store();
        $store->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);
        $payload = BackupJobRules::setPayload(self::payload(['rev' => 1, 'name' => 'Website backup', 'runs' => BackupJobRules::DEFAULT_RUNS, 'leave_out_logs' => false]));
        self::assertSame(['rev', 'name', 'runs', 'leave_out_logs'], array_keys($payload));
        $saved = $store->set('j1', 'admin', $payload['rev'], $payload['name'], $payload['runs'], $payload['leave_out_logs']);
        self::assertSame([2, false, self::NOW], [$saved['rev'], $saved['leave_out_logs'], $saved['runs_since']]);
        self::assertFalse(BackupJobRules::configEntry($saved)['leave_out_logs']);

        $store->add('admin', BackupJobRules::addPayload(self::payload(['name' => 'Databases', 'sources' => ['db', 'mail']] + self::FORM)), ['d1']);
        $kept = $store->set('j2', 'admin', 1, 'Databases nightly', BackupJobRules::DEFAULT_RUNS, true);
        self::assertSame([2, true], [$kept['rev'], $kept['leave_out_logs']], 'the saved value is taken');
        try {
            $store->set('j2', 'admin', 2, 'Databases nightly', BackupJobRules::DEFAULT_RUNS, false);
            self::fail('a job without Website files changed Leave out log files');
        } catch (InvalidArgumentException $e) {
            self::assertNotInstanceOf(BackupJobRefused::class, $e);
            self::assertStringContainsString('leave_out_logs', $e->getMessage());
        }
        self::assertSame($kept, $store->get('j2'));
    }

    // ----- slice 3: one backup a year, Run now only and J5 -----

    /**
     * A Keep's years line reaches the record and the configuration entry,
     * between the months line and the newest line, and is written only
     * above 0, so every record and entry of releases 1 to 3 is unchanged.
     */
    public function testTheYearsLineIsWrittenOnlyAboveZeroAndBetweenMonthlyAndLast(): void
    {
        $keep = ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'yearly' => 2, 'last' => 0, 'everything' => false];
        $record = $this->store()->add('admin', BackupJobRules::addPayload(self::payload(['keep' => $keep] + self::FORM)), ['d1']);

        self::assertSame($keep, $record['keep']);
        $file = (string) file_get_contents($this->dir . '/etc/jobs/j1.json');
        self::assertStringContainsString("\"monthly\": 12,\n        \"yearly\": 2,\n        \"last\": 0", $file);
        self::assertSame($record, BackupJobRules::decode($file, 'j1'));
        self::assertSame(['hourly', 'daily', 'weekly', 'monthly', 'yearly', 'last', 'everything'], array_keys(BackupJobRules::configEntry($record)['keep']));
        self::assertSame(2, BackupJobRules::configEntry($record)['keep']['yearly']);

        // Without a years line nothing is written, in the record or the entry.
        $plain = $this->store()->add('admin', BackupJobRules::addPayload(self::payload(['name' => 'Plain'] + self::FORM)), ['d1']);
        self::assertSame(0, $plain['keep']['yearly']);
        self::assertStringNotContainsString('yearly', (string) file_get_contents($this->dir . '/etc/jobs/j2.json'));
        self::assertSame(['hourly', 'daily', 'weekly', 'monthly', 'last', 'everything'], array_keys(BackupJobRules::configEntry($plain)['keep']));
        self::assertSame($plain, BackupJobRules::decode(BackupJobRules::encode($plain), 'j2'));
    }

    /**
     * A record file is read as strictly as it is written: its years line
     * stands between `monthly` and `last`, the Keep's keys in their order,
     * and only above 0 (the extension never writes `yearly` 0), so every
     * record that reads writes back byte for byte.
     */
    public function testARecordReadsAYearsLineOnlyInItsPlaceAndOnlyAboveZero(): void
    {
        $record = $this->store()->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);
        $file = json_decode(BackupJobRules::encode(['keep' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'yearly' => 2, 'last' => 0, 'everything' => false]] + $record), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['hourly', 'daily', 'weekly', 'monthly', 'yearly', 'last', 'everything'], array_keys($file['keep']));
        self::assertSame(2, BackupJobRules::decode(json_encode($file, JSON_THROW_ON_ERROR), 'j1')['keep']['yearly'], 'in its place it reads');

        $bad = [
            'yearly after last' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'yearly' => 3, 'everything' => false],
            'yearly first' => ['yearly' => 3, 'hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'everything' => false],
            'yearly 0 written' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'yearly' => 0, 'last' => 0, 'everything' => false],
            'counts out of order' => ['daily' => 14, 'hourly' => 0, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'everything' => false],
        ];
        foreach ($bad as $case => $keep) {
            try {
                BackupJobRules::decode(json_encode(['keep' => $keep] + $file, JSON_THROW_ON_ERROR), 'j1');
                self::fail('a record with ' . $case . ' was read');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('keep', $e->getMessage(), $case);
            }
        }
    }

    /**
     * An add payload may leave `yearly` out, but where it is there it
     * stands between `monthly` and `last` (contract, "Job records: years
     * in Keep and Run now only"); a payload that sends `yearly` 0 in its
     * place is taken, as the built form's payload is.
     */
    public function testAnAddPayloadTakesAYearsLineOnlyBetweenMonthlyAndLast(): void
    {
        $inPlace = ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'yearly' => 0, 'last' => 0, 'everything' => false];
        self::assertSame($inPlace, BackupJobRules::addPayload(self::payload(['keep' => $inPlace] + self::FORM))['keep']);

        $bad = [
            'yearly after last' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'yearly' => 2, 'everything' => false],
            'yearly first' => ['yearly' => 2, 'hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'everything' => false],
            'yearly before monthly' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'yearly' => 2, 'monthly' => 12, 'last' => 0, 'everything' => false],
            'yearly after everything' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'everything' => false, 'yearly' => 2],
        ];
        foreach ($bad as $case => $keep) {
            try {
                BackupJobRules::addPayload(self::payload(['keep' => $keep] + self::FORM));
                self::fail('an add payload with ' . $case . ' was taken');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('yearly', $e->getMessage(), $case);
            }
        }
    }

    /**
     * An add payload without `yearly` reads it as 0 (the built form sends
     * none until the years line is on it); a Keep of years only is saved;
     * a years line that is not a whole number from 0 to 999 is refused
     * under Keep.
     */
    public function testAnAddPayloadWithoutAYearsLineReadsItAsZeroAndYearsOnlyIsSaved(): void
    {
        $without = BackupJobRules::addPayload(self::payload(self::FORM));
        self::assertSame(['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'yearly' => 0, 'last' => 0, 'everything' => false], $without['keep']);

        $years = ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 2, 'last' => 0, 'everything' => false];
        $record = $this->store()->add('admin', BackupJobRules::addPayload(self::payload(['keep' => $years] + self::FORM)), ['d1']);
        self::assertSame($years, $record['keep']);
        self::assertSame([], BackupJobRules::errors(['keep' => $years] + self::FORM, ['d1']));

        $line = static fn (mixed $yearly): array => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'yearly' => $yearly, 'last' => 0, 'everything' => false];
        foreach ([0, 1, 999, '0', '999'] as $count) {
            self::assertSame([], BackupJobRules::errors(['keep' => $line($count)] + self::FORM, ['d1']), (string) $count);
        }
        foreach ([1000, -1, '1000', 1.5, 'x', null] as $bad) {
            self::assertSame(['keep' => BackupJobRules::KEEP_RANGE], BackupJobRules::errors(['keep' => $line($bad)] + self::FORM, ['d1']), json_encode($bad));
        }
        try {
            $this->store()->add('admin', BackupJobRules::addPayload(self::payload(['keep' => $line(1000)] + self::FORM)), ['d1']);
            self::fail('a years line above 999 was stored');
        } catch (BackupJobRefused $e) {
            self::assertSame(['keep' => BackupJobRules::KEEP_RANGE], $e->errors);
        }
    }

    /** Every line 0 is refused under Keep, word for word (SCREENS-3 row 53). */
    public function testEveryLineZeroIsRefusedWithTheWordsOfTheScreens(): void
    {
        self::assertSame('Keep at least one backup: set one line above 0.', BackupJobRules::KEEP_ZERO);
        $zero = ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0, 'last' => 0, 'everything' => false];

        self::assertSame(['keep' => BackupJobRules::KEEP_ZERO], BackupJobRules::errors(['keep' => $zero] + self::FORM, ['d1']));
        try {
            $this->store()->add('admin', BackupJobRules::addPayload(self::payload(['keep' => $zero] + self::FORM)), ['d1']);
            self::fail('a job that keeps nothing was stored');
        } catch (BackupJobRefused $e) {
            self::assertSame(['keep' => 'Keep at least one backup: set one line above 0.'], $e->errors);
        }
        self::assertSame([], $this->files());
    }

    /**
     * Add a job may store a job that runs only when Run now is pressed:
     * the record has no Runs and no `runs_since`, and its configuration
     * entry has `runs` null and no `runs_since`.
     */
    public function testAJobMayBeAddedToRunOnlyWhenRunNowIsPressed(): void
    {
        $record = $this->store()->add('admin', BackupJobRules::addPayload(self::payload(['runs' => null] + self::FORM)), ['d1']);

        self::assertSame([null, null, true, null], [$record['runs'], $record['runs_since'], $record['enabled'], $record['turned_off']]);
        $file = (string) file_get_contents($this->dir . '/etc/jobs/j1.json');
        self::assertArrayNotHasKey('runs_since', json_decode($file, true, 32, JSON_THROW_ON_ERROR));
        self::assertSame($record, BackupJobRules::decode($file, 'j1'));
        self::assertSame($record, $this->store()->get('j1'));
        $entry = BackupJobRules::configEntry($record);
        self::assertNull($entry['runs']);
        self::assertArrayNotHasKey('runs_since', $entry);

        // Its next save may give it Runs, which then count from that save.
        $this->now = self::LATER;
        $scheduled = $this->store()->set('j1', 'admin', 1, 'Website backup', BackupJobRules::DEFAULT_RUNS, true);
        self::assertSame([BackupJobRules::DEFAULT_RUNS, self::LATER], [$scheduled['runs'], $scheduled['runs_since']]);
    }

    /** @return iterable<string, array{array<string, mixed>, ?array<string, int|string>, bool}> */
    public static function hourlySaves(): iterable
    {
        $hourly = ['every' => 'hours', 'hours' => 2, 'minute' => 15, 'at' => '', 'weekday' => '', 'month_day' => ''];
        $everything = ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0, 'last' => 0, 'everything' => true];
        $table = ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'yearly' => 0, 'last' => 0, 'everything' => false];
        $kept = ['hourly' => 24, 'daily' => 7, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0, 'last' => 0, 'everything' => false];

        yield 'daily to hourly, no hourly line' => [['keep' => $table], $hourly, false];
        yield 'weekly to hourly, no hourly line' => [['keep' => $table, 'runs' => ['every' => 'weekly', 'hours' => 0, 'minute' => 0, 'at' => '02:00', 'weekday' => 'sunday', 'month_day' => '']], $hourly, false];
        yield 'run now only to hourly, no hourly line' => [['keep' => $table, 'runs' => null], $hourly, false];
        yield 'keeping every backup' => [['keep' => $everything], $hourly, true];
        yield 'already hourly with an hours count of 0' => [['keep' => $table, 'runs' => ['every' => 'hours', 'hours' => 12, 'minute' => 0, 'at' => '', 'weekday' => '', 'month_day' => '']], $hourly, true];
        yield 'an hourly line of its own' => [['keep' => $kept], $hourly, true];
        yield 'daily to weekly' => [['keep' => $table], ['every' => 'weekly', 'hours' => 0, 'minute' => 0, 'at' => '02:00', 'weekday' => 'sunday', 'month_day' => ''], true];
        yield 'daily to run now only' => [['keep' => $table], null, true];
    }

    /**
     * J5 (SCREENS-3 7c): a saved job that keeps rows without an hourly
     * line, and did not run hourly, is not moved to Hourly; nothing is
     * stored, and the refusal stands under Runs, word for word.
     *
     * @dataProvider hourlySaves
     * @param array<string, mixed>       $form the Add job form's values
     * @param ?array<string, int|string> $runs the Runs the save sends
     */
    public function testAMoveToHourlyIsRefusedOnlyWhereItWouldKeepTheLastBackupOfEachDay(array $form, ?array $runs, bool $stored): void
    {
        $store = $this->store();
        $saved = $store->add('admin', BackupJobRules::addPayload(self::payload($form + self::FORM)), ['d1']);
        $this->now = self::LATER;

        if (!$stored) {
            try {
                $store->set('j1', 'admin', 1, 'Website backup', $runs, true);
                self::fail('a job that keeps no hourly backups was made hourly');
            } catch (BackupJobRefused $e) {
                self::assertSame(['runs' => 'Not saved: this job keeps no hourly backups, so running it every few hours would keep only the last backup of each day. Add a new hourly job instead.'], $e->errors);
            }
            self::assertSame($saved, $store->get('j1'), 'nothing stored');
            self::assertSame('refused: ' . BackupJobRules::HOURLY_NOT_KEPT, $this->auditLines()[1]['result']);
            self::assertNull($this->auditLines()[1]['after']);

            return;
        }
        $new = $store->set('j1', 'admin', 1, 'Website backup', $runs, true);
        self::assertSame([2, $runs], [$new['rev'], $new['runs']]);
        self::assertSame($new, $store->get('j1'));
    }

    // ----- S4-E5a: Subscriptions and Except from Add a job; Plesk configuration -----

    private static function guid(int $n): string
    {
        return sprintf('6f1c2d3e-0000-4000-8000-%012d', $n);
    }

    /**
     * Add's payload carries Subscriptions and Except (SCREENS-4 3f): each
     * choice is stored with its GUIDs and Except as sent, and its
     * configuration entry carries them.
     */
    public function testAddStoresEveryChoiceOfSubscriptionsAndExcept(): void
    {
        $store = $this->store();
        foreach ([
            [['kind' => 'switched_on', 'items' => []], [self::guid(3)]],
            [['kind' => 'plans', 'items' => [self::guid(2), self::guid(1)]], [self::guid(3), self::guid(4)]],
            [['kind' => 'clients', 'items' => [self::guid(5)]], []],
            [['kind' => 'subscriptions', 'items' => [self::guid(6), self::guid(7)]], []],
            [['kind' => 'server', 'items' => []], [self::guid(8)]],
        ] as $i => [$covers, $except]) {
            $record = $store->add('admin', BackupJobRules::addPayload(self::payload(['covers' => $covers, 'except' => $except] + self::FORM)), ['d1']);
            self::assertSame('j' . ($i + 1), $record['id']);
            self::assertSame([$covers, $except], [$record['covers'], $record['except']]);
            $file = (string) file_get_contents($this->dir . '/etc/jobs/' . $record['id'] . '.json');
            self::assertSame($record, BackupJobRules::decode($file, $record['id']));
            self::assertSame($file, BackupJobRules::encode($record));
            $entry = BackupJobRules::configEntry($record);
            self::assertSame([$covers, $except], [$entry['covers'], $entry['except']]);
            self::assertSame(['covers' => $covers, 'except' => $except], array_intersect_key($this->auditLines()[$i]['after'], ['covers' => true, 'except' => true]));
        }
    }

    /** A choice that needs items and has none is refused under Subscriptions, and nothing is stored. */
    public function testAChoiceWithoutItemsIsRefusedUnderSubscriptions(): void
    {
        foreach (BackupJobRules::COVERS_NONE as $kind => $message) {
            try {
                $this->store()->add('admin', BackupJobRules::addPayload(self::payload(['covers' => ['kind' => $kind, 'items' => []]] + self::FORM)), ['d1']);
                self::fail($kind . ' without items was stored');
            } catch (BackupJobRefused $e) {
                self::assertSame(['covers' => $message], $e->errors);
            }
        }
        self::assertSame([
            'plans' => 'Choose at least one service plan.',
            'clients' => 'Choose at least one customer or reseller.',
            'subscriptions' => 'Choose at least one subscription.',
        ], BackupJobRules::COVERS_NONE);
        self::assertFileDoesNotExist($this->dir . '/etc/jobs/j1.json');
    }

    /** @return iterable<string, array{string, string}> */
    public static function subscriptionsNoScreenSends(): iterable
    {
        $form = self::FORM;
        $g = sprintf('6f1c2d3e-0000-4000-8000-%012d', 1);
        yield 'covers missing' => [json_encode(array_diff_key($form, ['covers' => true])), 'the job is missing "covers"'];
        yield 'except missing' => [json_encode(array_diff_key($form, ['except' => true])), 'the job is missing "except"'];
        yield 'covers not an object' => [json_encode(['covers' => 'server'] + $form), 'covers must be an object'];
        yield 'covers with another key' => [json_encode(['covers' => ['kind' => 'server', 'items' => [], 'all' => true]] + $form), 'covers has the unknown key "all"'];
        yield 'a kind no screen offers' => [json_encode(['covers' => ['kind' => 'everything', 'items' => []]] + $form), 'covers must be server, switched_on, plans, clients or subscriptions'];
        yield 'the plan item kind' => [json_encode(['covers' => ['kind' => 'plan_item', 'items' => [$g]]] + $form), 'covers plan_item is not built in this version'];
        yield 'a kind that is no word' => [json_encode(['covers' => ['kind' => 1, 'items' => []]] + $form), 'covers must be server, switched_on, plans, clients or subscriptions'];
        yield 'items for the whole server' => [json_encode(['covers' => ['kind' => 'server', 'items' => [$g]]] + $form), 'covers server lists nothing'];
        yield 'items for switched on' => [json_encode(['covers' => ['kind' => 'switched_on', 'items' => [$g]]] + $form), 'covers switched_on lists nothing'];
        yield 'an item that is no GUID' => [json_encode(['covers' => ['kind' => 'plans', 'items' => ['1']]] + $form), 'covers items must be GUIDs in lower case (^[0-9a-f][0-9a-f-]{7,63}$)'];
        yield 'an item in capitals' => [json_encode(['covers' => ['kind' => 'plans', 'items' => [strtoupper($g)]]] + $form), 'covers items must be GUIDs in lower case (^[0-9a-f][0-9a-f-]{7,63}$)'];
        yield 'an item twice' => [json_encode(['covers' => ['kind' => 'plans', 'items' => [$g, $g]]] + $form), 'covers items list ' . $g . ' twice'];
        yield 'items not a list' => [json_encode(['covers' => ['kind' => 'plans', 'items' => ['a' => $g]]] + $form), 'covers items must be a list'];
        yield 'except not a list' => [json_encode(['except' => $g] + $form), 'except must be a list'];
        yield 'except twice' => [json_encode(['except' => [$g, $g]] + $form), 'except list ' . $g . ' twice'];
        yield 'except with only these subscriptions' => [json_encode(['covers' => ['kind' => 'subscriptions', 'items' => [$g]], 'except' => [sprintf('6f1c2d3e-0000-4000-8000-%012d', 2)]] + $form), 'Except is not used with Only these subscriptions'];
    }

    /**
     * @dataProvider subscriptionsNoScreenSends
     */
    public function testASubscriptionsPayloadNoScreenSendsIsRefused(string $json, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        BackupJobRules::addPayload($json);
    }

    /** @return iterable<string, array{string, int, int}> the kind, its items and Except's at 800 picks */
    public static function picksAtTheLimit(): iterable
    {
        yield 'service plans alone' => ['plans', 800, 0];
        yield 'customers alone' => ['clients', 800, 0];
        yield 'only these subscriptions' => ['subscriptions', 800, 0];
        yield 'Except alone with the whole server' => ['server', 0, 800];
        yield 'Except alone with switched on' => ['switched_on', 0, 800];
        yield 'service plans and Except together' => ['plans', 400, 400];
    }

    /**
     * A job holds at most 800 picks, the items of the choice and Except
     * together (BackupJobRules::PICKS_MAX; SCREENS-4 3f): 800 are stored,
     * 801 (one more on the list, or on Except when the choice lists none)
     * are refused under Subscriptions in plain words, nothing stored.
     *
     * @dataProvider picksAtTheLimit
     */
    public function testAJobHoldsAtMostEightHundredPicks(string $kind, int $items, int $except): void
    {
        $g = static fn (int $from, int $count): array => $count === 0 ? [] : array_map(static fn (int $n): string => self::guid($n), range($from, $from + $count - 1));
        $covers = ['kind' => $kind, 'items' => $g(1, $items)];
        $exceptList = $g($items + 1, $except);
        $tooMany = ['kind' => $kind, 'items' => $g(1, $items === 0 ? 0 : $items + 1)];
        $tooManyExcept = $g($items + 2, $items === 0 ? $except + 1 : $except);
        self::assertSame(801, count($tooMany['items']) + count($tooManyExcept));
        self::assertSame(800, BackupJobRules::PICKS_MAX);
        self::assertSame('A job can hold at most 800 picks: the service plans, customers or subscriptions chosen, together with Except. Choose fewer, or use a wider choice with a shorter Except.', BackupJobRules::PICKS_TOO_MANY);
        $store = $this->store();
        $long = self::payload(['covers' => $tooMany, 'except' => $tooManyExcept] + self::FORM);
        self::assertLessThanOrEqual(BackupJobRules::PAYLOAD_MAX, strlen($long), '801 picks still cross mod_wrapper: the refusal is the limit, not the payload');
        try {
            $store->add('admin', BackupJobRules::addPayload($long), ['d1']);
            self::fail('801 picks were stored');
        } catch (BackupJobRefused $e) {
            self::assertSame(['covers' => BackupJobRules::PICKS_TOO_MANY], $e->errors);
        }
        self::assertFileDoesNotExist($this->dir . '/etc/jobs/j1.json');
        self::assertSame(['covers' => BackupJobRules::PICKS_TOO_MANY], BackupJobRules::errors(['covers' => $tooMany, 'except' => $tooManyExcept] + BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']));

        $record = $store->add('admin', BackupJobRules::addPayload(self::payload(['covers' => $covers, 'except' => $exceptList] + self::FORM)), ['d1']);
        self::assertSame([$covers, $exceptList], [$record['covers'], $record['except']]);
    }

    /**
     * THE PAYLOAD: it crosses Plesk's mod_wrapper as one argument, which
     * takes at most 32768 bytes (measured in the lab): "Only these
     * subscriptions" with 800 chips fits; 1,000 chips are refused as a
     * payload, never cut.
     */
    public function testEightHundredSubscriptionsFitThePayloadAndAThousandAreRefused(): void
    {
        self::assertSame(32768, BackupJobRules::PAYLOAD_MAX);
        $items = array_map(static fn (int $n): string => self::guid($n), range(1, 800));
        $json = self::payload(['covers' => ['kind' => 'subscriptions', 'items' => $items]] + self::FORM);
        self::assertGreaterThan(29000, strlen($json), 'about 37 bytes a GUID');
        self::assertLessThanOrEqual(BackupJobRules::PAYLOAD_MAX, strlen($json));
        $record = $this->store()->add('admin', BackupJobRules::addPayload($json), ['d1']);
        self::assertSame($items, $record['covers']['items']);

        $long = self::payload(['covers' => ['kind' => 'subscriptions', 'items' => array_map(static fn (int $n): string => self::guid($n), range(1, 1000))]] + self::FORM);
        self::assertGreaterThan(BackupJobRules::PAYLOAD_MAX, strlen($long));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('the job must be a JSON object of at most 32768 bytes of printable ASCII');
        BackupJobRules::addPayload($long);
    }

    /**
     * Rule 22: a whole-subscription record written by release 4 (sources
     * Website files, Databases and Mail) reads and writes back byte for
     * byte and renders every part this version builds, Plesk
     * configuration last; nothing is written to it.
     */
    public function testAReleaseFourWholeSubscriptionRecordTakesPleskConfigurationUnchanged(): void
    {
        $file = (string) file_get_contents(__DIR__ . '/fixtures/job-record-release-4-whole.json');
        $record = BackupJobRules::decode($file, 'j4');
        self::assertSame(['files', 'db', 'mail'], $record['sources']);
        self::assertTrue($record['whole_subscription']);
        self::assertSame($file, BackupJobRules::encode($record));
        self::assertSame(['files', 'db', 'mail', 'panel-config'], BackupJobRules::configEntry($record)['sources']);
        self::assertSame(['kind' => 'server', 'items' => []], BackupJobRules::configEntry($record)['covers']);
        self::assertSame([], BackupJobRules::configEntry($record)['except']);
    }

    /** The records of releases 1 to 3 keep their entries: their sources stay their own, without Plesk configuration. */
    public function testTheRecordsOfReleasesOneToThreeKeepTheirSources(): void
    {
        foreach ([self::SLICE_1_RECORD, self::RELEASE_3_HOURLY, self::RELEASE_3_ARCHIVE] as $path) {
            $file = (string) file_get_contents($path);
            $raw = json_decode($file, true, 32, JSON_THROW_ON_ERROR);
            $record = BackupJobRules::decode($file, $raw['id']);
            self::assertArrayNotHasKey('whole_subscription', $raw, basename($path));
            // The entry is the record without its own keys, byte for byte.
            $entry = BackupJobRules::configEntry($record);
            self::assertSame(array_diff_key($raw, array_flip(['rev', 'turned_off', 'created', 'changed', 'changed_by'])), $entry, basename($path));
            self::assertNotContains('panel-config', $entry['sources'], basename($path));
        }
    }

    /** Plesk configuration is a part a record may hold, alone or with others, in run order. */
    public function testPleskConfigurationIsAPartAJobMayHold(): void
    {
        $store = $this->store();
        $only = $store->add('admin', BackupJobRules::addPayload(self::payload(['sources' => ['panel-config']] + self::FORM)), ['d1']);
        self::assertSame(['panel-config'], $only['sources']);
        self::assertSame(['panel-config'], BackupJobRules::configEntry($only)['sources']);
        $mixed = $store->add('admin', BackupJobRules::addPayload(self::payload(['sources' => ['panel-config', 'mail', 'files']] + self::FORM)), ['d1']);
        self::assertSame(['files', 'mail', 'panel-config'], $mixed['sources']);
        $whole = $store->add('admin', BackupJobRules::addPayload(self::payload(['whole_subscription' => true, 'sources' => ['panel-config', 'mail', 'files', 'db']] + self::FORM)), ['d1']);
        self::assertSame(['files', 'db', 'mail', 'panel-config'], $whole['sources']);
    }
}
