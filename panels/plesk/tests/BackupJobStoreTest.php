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
 * for word, a second job refused, a stale revision refused, values not
 * built refused, and every write audited.
 */
final class BackupJobStoreTest extends TestCase
{
    private const NOW = '2026-11-11T09:00:00Z';

    /** The Add job form as the Website backup job of the contract fixture fills it. */
    public const FORM = [
        'name' => 'Website backup',
        'sources' => ['files', 'db'],
        'leave_out_logs' => true,
        'destination' => 'd1',
        'keep' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0],
    ];

    private string $dir;
    private bool $root = true;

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
            new PanelAudit($this->dir . '/var/panel/audit.jsonl', static fn (): string => self::NOW),
            static fn (): string => self::NOW,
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
            'runs' => null,
            'keep' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'everything' => false],
            'warn_hours' => 0,
            'customers_may_restore' => false,
            'notify' => '',
            'enabled' => true,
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
        $form = ['sources' => ['db', 'files'], 'keep' => ['hourly' => '0', 'daily' => ' 7 ', 'weekly' => '0', 'monthly' => '0', 'last' => '3']] + self::FORM;
        $record = $this->store()->add('admin', BackupJobRules::addPayload(self::payload($form)), ['d1']);

        self::assertSame(['files', 'db'], $record['sources']);
        self::assertSame(['hourly' => 0, 'daily' => 7, 'weekly' => 0, 'monthly' => 0, 'last' => 3, 'everything' => false], $record['keep']);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function refusals(): iterable
    {
        $zero = ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0];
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
        $blank = ['name' => '', 'sources' => [], 'leave_out_logs' => true, 'destination' => '', 'keep' => ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0]];

        self::assertSame([
            'name' => 'Give the job a name.',
            'sources' => 'Tick at least one thing to back up.',
            'destination' => 'Choose a destination.',
            'keep' => 'Keep at least one copy: set one count above 0.',
        ], BackupJobRules::errors($blank, []));
    }

    public function testASecondJobIsRefusedWithTheWordsOfAddJob(): void
    {
        $this->store()->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);

        try {
            $this->store()->add('admin', BackupJobRules::addPayload(self::payload(['name' => 'Second'] + self::FORM)), ['d1']);
            self::fail('a second job was stored');
        } catch (InvalidArgumentException $e) {
            self::assertNotInstanceOf(BackupJobRefused::class, $e);
            self::assertSame('This version runs one job.', $e->getMessage());
        }
        self::assertSame(['j1.json'], $this->files());
        self::assertSame('refused: This version runs one job.', $this->auditLines()[1]['result']);
    }

    public function testASecondJobIsRefusedAlsoWhileTheFirstCannotBeRead(): void
    {
        mkdir($this->dir . '/etc/jobs', 0700, true);
        file_put_contents($this->dir . '/etc/jobs/j1.json', "{broken\n");

        try {
            $this->store()->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);
            self::fail('a job was stored beside one that cannot be read');
        } catch (InvalidArgumentException $e) {
            self::assertSame(BackupJobRules::ONE_JOB, $e->getMessage());
        }
        self::assertSame("{broken\n", file_get_contents($this->dir . '/etc/jobs/j1.json'), 'never overwritten');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot be read');
        $this->store()->all();
    }

    /** @return iterable<string, array{string}> */
    public static function payloadsNoScreenSends(): iterable
    {
        $form = self::FORM;
        yield 'mail ticked' => [json_encode(['sources' => ['files', 'mail']] + $form)];
        yield 'plesk configuration ticked' => [json_encode(['sources' => ['panel-config']] + $form)];
        yield 'an unknown source' => [json_encode(['sources' => ['www']] + $form)];
        yield 'a source twice' => [json_encode(['sources' => ['files', 'files']] + $form)];
        yield 'a field not built' => [json_encode($form + ['runs' => ['every' => 'daily']])];
        yield 'covers' => [json_encode($form + ['covers' => ['kind' => 'plans', 'items' => ['1']]])];
        yield 'keep everything' => [json_encode(['keep' => $form['keep'] + ['everything' => true]] + $form)];
        yield 'a tier missing' => [json_encode(['keep' => ['daily' => 14]] + $form)];
        yield 'a field missing' => [json_encode(array_diff_key($form, ['leave_out_logs' => true]))];
        yield 'leave out logs not a tick' => [json_encode(['leave_out_logs' => 'yes'] + $form)];
        yield 'a name that is not text' => [json_encode(['name' => 7] + $form)];
        yield 'raw UTF-8' => ["{\"name\":\"B\xc3\xbcro\",\"sources\":[\"files\"],\"leave_out_logs\":true,\"destination\":\"d1\",\"keep\":{\"hourly\":0,\"daily\":1,\"weekly\":0,\"monthly\":0,\"last\":0}}"];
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

    public function testASavedJobChangesOnlyItsNameAndRefusesAStaleRevision(): void
    {
        $store = $this->store();
        $first = $store->add('admin', BackupJobRules::addPayload(self::payload(self::FORM)), ['d1']);

        $payload = BackupJobRules::setPayload('{"rev":1,"name":"  Nightly sites  "}');
        $renamed = $store->rename('j1', 'admin2', $payload['rev'], $payload['name']);
        self::assertSame(2, $renamed['rev']);
        self::assertSame('Nightly sites', $renamed['name']);
        self::assertSame('admin2', $renamed['changed_by']);
        self::assertSame(array_diff_key($first, array_flip(['rev', 'name', 'changed_by'])), array_diff_key($renamed, array_flip(['rev', 'name', 'changed_by'])));

        try {
            $store->rename('j1', 'admin', 1, 'Older page');
            self::fail('a stale change was stored');
        } catch (InvalidArgumentException $e) {
            self::assertSame(BackupJobStore::STALE, $e->getMessage());
        }
        try {
            $store->rename('j1', 'admin', 2, ' ');
            self::fail('an empty name was stored');
        } catch (BackupJobRefused $e) {
            self::assertSame(['name' => 'Give the job a name.'], $e->errors);
        }
        foreach (['<b>Nightly</b>', 'Sites > nightly'] as $name) {
            try {
                $store->rename('j1', 'admin', 2, $name);
                self::fail('a name with "<" or ">" was stored');
            } catch (BackupJobRefused $e) {
                self::assertSame(['name' => BackupJobRules::NAME_BAD], $e->errors);
            }
        }
        self::assertSame($renamed, $store->get('j1'));
        self::assertSame(['job-add', 'job-set', 'job-set', 'job-set', 'job-set', 'job-set'], array_column($this->auditLines(), 'kind'));
        self::assertSame(['ok', 'ok', 'refused: ' . BackupJobStore::STALE, 'refused: Give the job a name.', 'refused: ' . BackupJobRules::NAME_BAD, 'refused: ' . BackupJobRules::NAME_BAD], array_column($this->auditLines(), 'result'));
    }

    /** @return iterable<string, array{string}> */
    public static function setPayloadsRefused(): iterable
    {
        yield 'a destination change' => ['{"rev":1,"name":"N","destination":"d2"}'];
        yield 'a keep change' => ['{"rev":1,"name":"N","keep":{"hourly":0,"daily":1,"weekly":0,"monthly":0,"last":0}}'];
        yield 'no rev' => ['{"name":"N"}'];
        yield 'rev 0' => ['{"rev":0,"name":"N"}'];
    }

    /** @dataProvider setPayloadsRefused */
    public function testASavedJobsDestinationTicksAndKeepCannotBeChanged(string $json): void
    {
        $this->expectException(InvalidArgumentException::class);
        BackupJobRules::setPayload($json);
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
        yield 'runs' => [['runs' => ['every' => 'daily', 'at' => '01:00']]];
        yield 'keep everything' => [['keep' => ['hourly' => 0, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0, 'everything' => true]]];
        yield 'covers a plan' => [['covers' => ['kind' => 'plans', 'items' => ['1']]]];
        yield 'mail' => [['sources' => ['mail']]];
        yield 'customers may restore' => [['customers_may_restore' => true]];
        yield 'turned off' => [['enabled' => false]];
        yield 'warn hours' => [['warn_hours' => 48]];
        yield 'a 0.3.0 destination name' => [['destination' => 'storagebox']];
        yield 'keep all zero' => [['keep' => ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0, 'everything' => false]]];
        yield 'an unknown key' => [['schedule' => 'nightly']];
    }

    /**
     * @dataProvider recordsNotBuilt
     * @param array<string, mixed> $override
     */
    public function testARecordFileIsReadAsStrictlyAsItIsWritten(array $override): void
    {
        $values = BackupJobRules::values(self::FORM, ['d1']);
        $record = array_replace(BackupJobRules::create('j1', $values, 'admin', self::NOW), $override);

        $this->expectException(InvalidArgumentException::class);
        BackupJobRules::decode(BackupJobRules::encode($record), 'j1');
    }

    public function testTheConfigEntryIsTheRecordWithoutItsRevisionAndTimes(): void
    {
        $record = BackupJobRules::create('j1', BackupJobRules::values(self::FORM, ['d1']), 'admin', self::NOW);
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/config-jobs.json'), true, 32, JSON_THROW_ON_ERROR);

        self::assertSame($fixture['jobs'][0], BackupJobRules::configEntry($record));
        self::assertSame(BackupJobRules::CONFIG_KEYS, array_keys(BackupJobRules::configEntry($record)));
    }
}
