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
        'sources' => ['files', 'db'],
        'leave_out_logs' => true,
        'destination' => 'd1',
        'runs' => BackupJobRules::DEFAULT_RUNS,
        'keep' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'everything' => false],
    ];

    /** A record slice 1 wrote (BackupJobRules at 9a414ea): Runs null, no runs_since, no turned_off. */
    public const SLICE_1_RECORD = __DIR__ . '/fixtures/job-record-slice-1.json';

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
            fn (): bool => $this->root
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
            'keep' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'everything' => false],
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
        self::assertSame(['hourly' => 0, 'daily' => 7, 'weekly' => 0, 'monthly' => 0, 'last' => 3, 'everything' => false], $record['keep']);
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
        yield 'nothing ticked' => [['sources' => []], 'sources', 'Tick at least one thing to back up.'];
        yield 'no destination' => [['destination' => ''], 'destination', 'Choose a destination.'];
        yield 'a destination that is not there' => [['destination' => 'd7'], 'destination', 'Choose a destination.'];
        yield 'the 0.3.0 destination' => [['destination' => 'storagebox'], 'destination', 'Choose a destination.'];
        yield 'every count 0' => [['keep' => $zero], 'keep', 'Keep at least one copy: set one count above 0.'];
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
        $blank = ['name' => '', 'sources' => [], 'leave_out_logs' => true, 'destination' => '', 'runs' => BackupJobRules::DEFAULT_RUNS, 'keep' => ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0, 'everything' => false]];

        self::assertSame([
            'name' => 'Give the job a name.',
            'sources' => 'Tick at least one thing to back up.',
            'destination' => 'Choose a destination.',
            'keep' => 'Keep at least one copy: set one count above 0.',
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
        yield 'no runs' => [null];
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
        if (is_array($runs) || $runs === null) {
            $this->expectException(InvalidArgumentException::class);
            BackupJobRules::setPayload(self::payload(['rev' => 1, 'name' => 'N', 'runs' => $runs ?? 'none']));
        }
    }

    /**
     * Keep everything stores the five counts as 0 whatever was posted, and
     * reaches the configuration so: a Keep everything job rendered with a
     * Keep table would be thinned by its forget.
     */
    public function testKeepEverythingStoresTheFiveCountsAs0WhateverWasPosted(): void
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
            $everything = ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0, 'everything' => true];
            self::assertSame($everything, $record['keep']);
            self::assertSame($everything, $store->get($record['id'])['keep']);
            self::assertSame($everything, BackupJobRules::configEntry($store->get($record['id']))['keep']);
            self::assertSame($everything, $this->auditLines()[$n]['after']['keep']);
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
        yield 'mail ticked' => [json_encode(['sources' => ['files', 'mail']] + $form)];
        yield 'plesk configuration ticked' => [json_encode(['sources' => ['panel-config']] + $form)];
        yield 'an unknown source' => [json_encode(['sources' => ['www']] + $form)];
        yield 'a source twice' => [json_encode(['sources' => ['files', 'files']] + $form)];
        yield 'a field not built' => [json_encode($form + ['warn_hours' => 48])];
        yield 'covers' => [json_encode($form + ['covers' => ['kind' => 'plans', 'items' => ['1']]])];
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

        $payload = BackupJobRules::setPayload(self::payload(['rev' => 1, 'name' => '  Nightly sites  ', 'runs' => BackupJobRules::DEFAULT_RUNS]));
        $renamed = $store->set('j1', 'admin2', $payload['rev'], $payload['name'], $payload['runs']);
        self::assertSame([2, 'Nightly sites', 'admin2', self::LATER], [$renamed['rev'], $renamed['name'], $renamed['changed_by'], $renamed['changed']]);
        self::assertSame(self::NOW, $renamed['runs_since'], 'a save that changes only the name keeps every due time');
        $others = array_flip(['rev', 'name', 'changed', 'changed_by']);
        self::assertSame(array_diff_key($first, $others), array_diff_key($renamed, $others));

        $hourly = ['every' => 'hours', 'hours' => 2, 'minute' => 15, 'at' => '', 'weekday' => '', 'month_day' => ''];
        $this->now = '2026-11-13T08:00:00Z';
        $rescheduled = $store->set('j1', 'admin', 2, 'Nightly sites', $hourly);
        self::assertSame([3, $hourly, '2026-11-13T08:00:00Z'], [$rescheduled['rev'], $rescheduled['runs'], $rescheduled['runs_since']]);
        $others = array_flip(['rev', 'runs', 'runs_since', 'changed', 'changed_by']);
        self::assertSame(array_diff_key($renamed, $others), array_diff_key($rescheduled, $others));

        try {
            $store->set('j1', 'admin', 1, 'Older page', $hourly);
            self::fail('a stale change was stored');
        } catch (InvalidArgumentException $e) {
            self::assertSame(BackupJobStore::STALE, $e->getMessage());
        }
        try {
            $store->set('j1', 'admin', 3, ' ', $hourly);
            self::fail('an empty name was stored');
        } catch (BackupJobRefused $e) {
            self::assertSame(['name' => 'Give the job a name.'], $e->errors);
        }
        foreach (['<b>Nightly</b>', 'Sites > nightly'] as $name) {
            try {
                $store->set('j1', 'admin', 3, $name, $hourly);
                self::fail('a name with "<" or ">" was stored');
            } catch (BackupJobRefused $e) {
                self::assertSame(['name' => BackupJobRules::NAME_BAD], $e->errors);
            }
        }
        try {
            $store->set('j1', 'admin', 3, 'Nightly sites', null);
            self::fail('a job lost its Runs');
        } catch (InvalidArgumentException $e) {
            self::assertNotInstanceOf(BackupJobRefused::class, $e);
            self::assertSame('job j1 runs on its Runs; a save cannot take them away', $e->getMessage());
        }
        self::assertSame($rescheduled, $store->get('j1'));
        self::assertSame(['job-add', 'job-set', 'job-set', 'job-set', 'job-set', 'job-set', 'job-set', 'job-set'], array_column($this->auditLines(), 'kind'));
        self::assertSame(['ok', 'ok', 'ok', 'refused: ' . BackupJobStore::STALE, 'refused: Give the job a name.', 'refused: ' . BackupJobRules::NAME_BAD, 'refused: ' . BackupJobRules::NAME_BAD, 'refused: job j1 runs on its Runs; a save cannot take them away'], array_column($this->auditLines(), 'result'));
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
        $renamed = $store->set('j1', 'admin', 1, 'Nightly sites', null);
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
        $scheduled = $store->set('j1', 'admin', 4, 'Nightly sites', BackupJobRules::DEFAULT_RUNS);
        self::assertSame([BackupJobRules::DEFAULT_RUNS, '2026-11-15T06:00:00Z'], [$scheduled['runs'], $scheduled['runs_since']]);
        self::assertSame('2026-11-15T06:00:00Z', BackupJobRules::configEntry($scheduled)['runs_since']);
        self::assertSame($scheduled, $store->get('j1'));
    }

    /** @return iterable<string, array{string}> */
    public static function setPayloadsRefused(): iterable
    {
        $runs = json_encode(BackupJobRules::DEFAULT_RUNS);
        yield 'a destination change' => ['{"rev":1,"name":"N","runs":' . $runs . ',"destination":"d2"}'];
        yield 'a keep change' => ['{"rev":1,"name":"N","runs":' . $runs . ',"keep":{"hourly":0,"daily":1,"weekly":0,"monthly":0,"last":0,"everything":false}}'];
        yield 'a source change' => ['{"rev":1,"name":"N","runs":' . $runs . ',"sources":["db"]}'];
        yield 'turned off by a save' => ['{"rev":1,"name":"N","runs":' . $runs . ',"enabled":false}'];
        yield 'no runs' => ['{"rev":1,"name":"N"}'];
        yield 'no rev' => ['{"name":"N","runs":' . $runs . '}'];
        yield 'rev 0' => ['{"rev":0,"name":"N","runs":' . $runs . '}'];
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
        yield 'mail' => [['sources' => ['mail']]];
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
        $record = array_diff_key(array_replace(BackupJobRules::create('j1', $values, 'admin', self::NOW), $override), array_flip($drop));
        self::assertSame(BackupJobRules::create('j1', $values, 'admin', self::NOW), BackupJobRules::decode(json_encode(BackupJobRules::create('j1', $values, 'admin', self::NOW), JSON_THROW_ON_ERROR), 'j1'));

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
}
