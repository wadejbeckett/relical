<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\BackupJobRules;
use Noiz\Relical\BackupJobStore;
use Noiz\Relical\ConfigFiles;
use Noiz\Relical\JobsScript;
use Noiz\Relical\PanelAudit;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What jobs.php answers (JobsScript::run) and what destinations.php
 * answers after a save (ConfigFiles::afterSave): each JSON shape and exit
 * code the Jobs tab and the Destinations tab read (contract 0.4.0, 4.6
 * and 4.6b).
 */
final class JobsScriptTest extends TestCase
{
    private const NOW = '2026-11-11T09:00:00Z';

    private string $dir;
    private bool $root = true;
    private int $writes = 0;
    private ?string $writeFails = null;
    /** @var list<array{writes: int, jobs: int}> what was there at each install of the jobs timer */
    private array $timerInstalls = [];
    private ?string $timerFails = null;
    /** @var list<list<string>> the job ids each read of the members was asked for */
    private array $memberReads = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-jobs-script-' . bin2hex(random_bytes(6));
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
            fn (): bool => $this->root,
            $this->dir . '/etc/ids.json',
            $this->dir . '/etc/config.json',
            $this->dir . '/var'
        );
    }

    /**
     * @param list<string> $args
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function jobs(array $args): array
    {
        return JobsScript::run($args, $this->store(), static fn (): array => ['d1'], function (): void {
            $this->writes++;
            if ($this->writeFails !== null) {
                throw new RuntimeException($this->writeFails);
            }
        }, function (): void {
            $this->timerInstalls[] = ['writes' => $this->writes, 'jobs' => count($this->store()->all())];
            if ($this->timerFails !== null) {
                throw new RuntimeException($this->timerFails);
            }
        }, function (array $ids): array {
            $this->memberReads[] = $ids;

            return self::members($ids);
        });
    }

    /**
     * What the members read gives in these tests: every job unknown but
     * j1, which holds example.test.
     *
     * @param list<string> $ids
     * @return array{error: string, jobs: array<string, mixed>}
     */
    private static function members(array $ids): array
    {
        $jobs = [];
        foreach ($ids as $id) {
            $jobs[$id] = $id === 'j1' ? ['count' => 1, 'subscriptions' => [['guid' => '6f1c2d3e-0000-4000-8000-000000000001', 'name' => 'example.test', 'locked' => false, 'missed' => null]], 'left' => []] : null;
        }

        return ['error' => '', 'jobs' => $jobs];
    }

    /** @param array<string, mixed> $form */
    private static function json(array $form): string
    {
        return json_encode($form, JSON_THROW_ON_ERROR);
    }

    private function addJob(): array
    {
        [$code, $out] = $this->jobs(['add', 'admin', self::json(BackupJobStoreTest::FORM)]);
        self::assertSame(0, $code);

        return $out['record'];
    }

    public function testListAndGet(): void
    {
        self::assertSame([0, ['jobs' => [], 'members' => ['error' => '', 'jobs' => []]]], $this->jobs(['list']));
        $record = $this->addJob();

        self::assertSame([0, ['jobs' => [$record], 'members' => self::members(['j1'])]], $this->jobs(['list']));
        self::assertSame([0, ['record' => $record, 'members' => self::members(['j1'])]], $this->jobs(['get', 'j1']));
        self::assertSame([2, ['error' => 'refused: there is no job j9']], $this->jobs(['get', 'j9']));
        self::assertSame(1, $this->writes, 'only the save wrote the configuration');
        self::assertSame([[], ['j1'], ['j1']], $this->memberReads, 'list asks for every record, get for its job; a job that is not there is not read');
    }

    /**
     * S4-E5b: list and get answer the subscriptions in each job beside the
     * records (SCREENS-4 5a, 5b, 6a); the records are as before, and no
     * save, Turn off or Turn on reads the members.
     */
    public function testListAndGetAnswerTheMembersBesideTheRecords(): void
    {
        $this->addJob();
        $this->jobs(['add', 'admin', self::json(['name' => 'Second'] + BackupJobStoreTest::FORM)]);
        $this->jobs(['turn-off', 'j2', 'admin', '{"rev":1}']);
        $this->memberReads = [];

        [$code, $list] = $this->jobs(['list']);
        self::assertSame(0, $code);
        self::assertSame(['jobs', 'members'], array_keys($list));
        self::assertSame(['j2', 'j1'], array_column($list['jobs'], 'id'), 'by name, as before');
        self::assertSame(['j2', 'j1'], $this->memberReads[0]);
        self::assertSame(['error' => '', 'jobs' => ['j2' => null, 'j1' => self::members(['j1'])['jobs']['j1']]], $list['members']);

        [$code, $get] = $this->jobs(['get', 'j2']);
        self::assertSame([0, ['record', 'members'], 'Second'], [$code, array_keys($get), $get['record']['name']]);
        self::assertSame(['error' => '', 'jobs' => ['j2' => null]], $get['members']);
        self::assertCount(2, $this->memberReads, 'only list and get read them');
    }

    /**
     * Every page that reads jobs.php list or get reads `data.jobs` and
     * `data.record` as before, and the members beside them through
     * JobMembersView::fromAnswer (SCREENS-4 5a, 5b, 6a, 8a).
     */
    public function testThePagesReadTheRecordsAsBeforeAndTheMembersBesideThem(): void
    {
        $jobs = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');
        $index = (string) file_get_contents(__DIR__ . '/../plib/controllers/IndexController.php');

        self::assertSame(1, substr_count($jobs, "RootScripts::run('jobs.php', ['list']"), 'one read of the list: listed()');
        self::assertSame(2, substr_count($jobs, "RootScripts::run('jobs.php', ['get', \$id]"), 'recordAndMembers() for the pages, savedRecord() for the saved Keep of jobs/next-runs');
        self::assertStringContainsString("is_array(\$result['data']['jobs'] ?? null)", $jobs);
        self::assertStringContainsString("is_array(\$result['data']['record'] ?? null)", $jobs);
        self::assertSame(2, substr_count($jobs, "JobMembersView::fromAnswer(\$result['data'], "));
        self::assertSame(1, substr_count($index, "RootScripts::run('jobs.php', ['list']"));
        self::assertStringContainsString("is_array(\$jobs['data']['jobs'] ?? null)", $index);
        self::assertStringContainsString("JobMembersView::fromAnswer(\$jobs['data'], ", $index);
    }

    public function testASavedJobWritesTheConfigurationAndAnswersOk(): void
    {
        [$code, $out] = $this->jobs(['add', 'admin', self::json(BackupJobStoreTest::FORM)]);

        self::assertSame(0, $code);
        self::assertSame(['ok', 'message', 'record'], array_keys($out));
        self::assertTrue($out['ok']);
        self::assertSame('Job Website backup saved', $out['message']);
        self::assertSame('j1', $out['record']['id']);
        self::assertSame(1, $this->writes);

        [$code, $out] = $this->jobs(['set', 'j1', 'admin', self::json(['rev' => 1, 'name' => 'Nightly sites', 'runs' => BackupJobRules::DEFAULT_RUNS, 'leave_out_logs' => true])]);
        self::assertSame(0, $code);
        self::assertTrue($out['ok']);
        self::assertSame('Job Nightly sites saved', $out['message']);
        self::assertSame(2, $out['record']['rev']);
        self::assertSame(2, $this->writes);
    }

    /** Turn off and Turn on store the job, write the configuration again and answer in the words of the job page. */
    public function testTurnOffAndTurnOnWriteTheConfigurationAndAnswerOk(): void
    {
        $this->addJob();

        [$code, $out] = $this->jobs(['turn-off', 'j1', 'admin', '{"rev":1}']);
        self::assertSame(0, $code);
        self::assertSame(['ok', 'message', 'record'], array_keys($out));
        self::assertTrue($out['ok']);
        self::assertSame('Website backup is off: it makes no new backups. What it stored stays restorable; nothing is deleted.', $out['message']);
        self::assertSame([2, false, self::NOW], [$out['record']['rev'], $out['record']['enabled'], $out['record']['turned_off']]);
        self::assertSame(2, $this->writes);

        [$code, $out] = $this->jobs(['turn-on', 'j1', 'admin', '{"rev":2}']);
        self::assertSame([0, true, 'Website backup is on'], [$code, $out['ok'], $out['message']]);
        self::assertSame([3, true, null], [$out['record']['rev'], $out['record']['enabled'], $out['record']['turned_off']]);
        self::assertSame(3, $this->writes);

        self::assertSame([2, ['error' => 'refused: job j1 is already on']], $this->jobs(['turn-on', 'j1', 'admin', '{"rev":3}']));
        self::assertSame([2, ['error' => 'refused: ' . BackupJobStore::STALE]], $this->jobs(['turn-off', 'j1', 'admin', '{"rev":2}']));
        self::assertSame([2, ['error' => 'refused: there is no job j9']], $this->jobs(['turn-off', 'j9', 'admin', '{"rev":1}']));
        self::assertSame(3, $this->writes, 'no refusal wrote the configuration');
    }

    public function testAnyNumberOfJobsIsSaved(): void
    {
        for ($n = 1; $n <= 3; $n++) {
            [$code, $out] = $this->jobs(['add', 'admin', self::json(['name' => 'Job ' . $n] + BackupJobStoreTest::FORM)]);
            self::assertSame([0, true, 'j' . $n], [$code, $out['ok'], $out['record']['id']]);
        }
        self::assertCount(3, $this->jobs(['list'])[1]['jobs']);
        self::assertSame(3, $this->writes);
    }

    /** A job refused at Save answers under each field, exit 0, and stores and writes nothing. */
    public function testFieldRefusalsAnswerUnderTheirFieldsWithExit0(): void
    {
        $form = ['name' => ' ', 'sources' => [], 'destination' => '', 'keep' => ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0, 'everything' => false]] + BackupJobStoreTest::FORM;
        [$code, $out] = $this->jobs(['add', 'admin', self::json($form)]);

        self::assertSame(0, $code);
        self::assertSame(['ok', 'message', 'errors'], array_keys($out));
        self::assertFalse($out['ok']);
        self::assertSame([
            'name' => 'Give the job a name.',
            'sources' => 'Tick at least one part.',
            'destination' => 'Choose a destination.',
            'keep' => 'Keep at least one backup: set one line above 0.',
        ], $out['errors']);
        self::assertSame(implode(' ', $out['errors']), $out['message']);
        self::assertSame([], $this->jobs(['list'])[1]['jobs']);
        self::assertSame(0, $this->writes);

        $this->addJob();
        [$code, $out] = $this->jobs(['set', 'j1', 'admin', self::json(['rev' => 1, 'name' => '', 'runs' => BackupJobRules::DEFAULT_RUNS, 'leave_out_logs' => true])]);
        self::assertSame([0, ['ok' => false, 'message' => 'Give the job a name.', 'errors' => ['name' => 'Give the job a name.']]], [$code, $out]);
        self::assertSame(1, $this->writes);
    }

    public function testOtherRefusalsExit2(): void
    {
        $this->addJob();

        self::assertSame(
            [2, ['error' => 'refused: this job was changed since the page was opened; open it again and repeat the change']],
            $this->jobs(['set', 'j1', 'admin', self::json(['rev' => 7, 'name' => 'Nightly sites', 'runs' => BackupJobRules::DEFAULT_RUNS, 'leave_out_logs' => true])])
        );
        [$code, $out] = $this->jobs(['add', 'admin', self::json(['runs' => ['hours' => 5, 'every' => 'hours', 'minute' => 0, 'at' => '', 'weekday' => '', 'month_day' => '']] + BackupJobStoreTest::FORM)]);
        self::assertSame([2, 'refused: runs hours is not a value the form offers'], [$code, $out['error']]);
        [$code, $out] = $this->jobs(['set', 'j1', 'admin', self::json(['rev' => 1, 'name' => 'N', 'runs' => ['minute' => 60, 'every' => 'hours', 'hours' => 1, 'at' => '', 'weekday' => '', 'month_day' => ''], 'leave_out_logs' => true])]);
        self::assertSame([2, 'refused: runs minute is not a value the form offers'], [$code, $out['error']]);
        [$code, $out] = $this->jobs(['add', 'admin', self::json(['mail' => true] + BackupJobStoreTest::FORM)]);
        self::assertSame(2, $code);
        self::assertStringStartsWith('refused: ', $out['error']);
        self::assertSame(1, $this->writes, 'no refusal wrote the configuration');
    }

    public function testAJobSavedWhoseConfigurationCannotBeWrittenExits1AndStaysSaved(): void
    {
        $this->writeFails = 'could not write /etc/relical/config.json';
        [$code, $out] = $this->jobs(['add', 'admin', self::json(BackupJobStoreTest::FORM)]);

        self::assertSame([1, ['error' => 'jobs: job j1 was saved, but the configuration was not written: could not write /etc/relical/config.json']], [$code, $out]);
        self::assertSame('j1', $this->jobs(['get', 'j1'])[1]['record']['id']);
    }

    /**
     * An add installs and starts the jobs timer (Installer::jobsUnitActions)
     * once the record is stored and config.json written; set, Turn off and
     * Turn on leave it as it is, and turning every job off keeps it.
     */
    public function testAnAddInstallsTheJobsTimerAfterTheRecordAndTheConfiguration(): void
    {
        $this->addJob();
        self::assertSame([['writes' => 1, 'jobs' => 1]], $this->timerInstalls, 'after the record was stored and the configuration written');

        $this->jobs(['set', 'j1', 'admin', self::json(['rev' => 1, 'name' => 'Nightly sites', 'runs' => BackupJobRules::DEFAULT_RUNS, 'leave_out_logs' => true])]);
        $this->jobs(['turn-off', 'j1', 'admin', '{"rev":2}']);
        $this->jobs(['turn-on', 'j1', 'admin', '{"rev":3}']);
        $this->jobs(['list']);
        $this->jobs(['get', 'j1']);
        self::assertCount(1, $this->timerInstalls, 'only an add installs it; nothing removes it');

        $this->jobs(['add', 'admin', self::json(['name' => 'Second'] + BackupJobStoreTest::FORM)]);
        self::assertSame(['writes' => 5, 'jobs' => 2], $this->timerInstalls[1], 'every add makes sure it is there');
    }

    /** An add that stores nothing, or whose configuration was not written, installs no timer. */
    public function testNoTimerIsInstalledForAnAddThatDidNotGetThatFar(): void
    {
        $this->jobs(['add', 'admin', self::json(['name' => ' '] + BackupJobStoreTest::FORM)]);
        $this->jobs(['add', 'admin', self::json(['mail' => true] + BackupJobStoreTest::FORM)]);
        $this->writeFails = 'could not write /etc/relical/config.json';
        $this->jobs(['add', 'admin', self::json(BackupJobStoreTest::FORM)]);

        self::assertSame([], $this->timerInstalls);
    }

    /** A jobs timer that could not be installed is in the answer, exit 1, and the job stays saved. */
    public function testAJobsTimerThatCannotBeInstalledIsInTheAnswerAndTheJobStaysSaved(): void
    {
        $this->timerFails = 'systemctl enable --now relical-jobs.timer: exit 1';
        [$code, $out] = $this->jobs(['add', 'admin', self::json(BackupJobStoreTest::FORM)]);

        self::assertSame([1, ['error' => 'jobs: job j1 was saved, but the jobs timer was not installed: systemctl enable --now relical-jobs.timer: exit 1']], [$code, $out]);
        self::assertSame('j1', $this->jobs(['get', 'j1'])[1]['record']['id']);
        self::assertSame(1, $this->writes, 'the configuration was written before');
    }

    public function testAFailedWorkExits1(): void
    {
        $this->root = false;

        self::assertSame(
            [1, ['error' => 'jobs: the job records are written only as root, through jobs.php']],
            $this->jobs(['add', 'admin', self::json(BackupJobStoreTest::FORM)])
        );
        self::assertSame(0, $this->writes);
    }

    /** destinations.php's answer after add and set: the same shapes. */
    public function testDestinationsAfterSave(): void
    {
        $writes = 0;
        $ok = ['ok' => true, 'message' => 'Destination saved', 'record' => ['id' => 'd2']];
        $write = static function () use (&$writes): void {
            $writes++;
        };

        self::assertSame([0, $ok], ConfigFiles::afterSave('destinations', 'destination', $ok, $write));
        self::assertSame(1, $writes);
        $failed = ['ok' => false, 'message' => 'The connection test failed.'];
        self::assertSame([0, $failed], ConfigFiles::afterSave('destinations', 'destination', $failed, $write));
        self::assertSame(1, $writes, 'nothing stored, nothing written');
        self::assertSame(
            [1, ['error' => 'destinations: destination d2 was saved, but the configuration was not written: busy']],
            ConfigFiles::afterSave('destinations', 'destination', $ok, static function (): void {
                throw new RuntimeException('busy');
            })
        );
    }

    /** The scripts answer through these functions, after checking their arguments and as root. */
    public function testTheScriptsUseThem(): void
    {
        $jobs = (string) file_get_contents(__DIR__ . '/../plib/scripts/jobs.php');
        self::assertStringContainsString('JobsScript::run($args, BackupJobStore::fromPlesk(),', $jobs);
        self::assertStringContainsString('[ConfigFiles::class, \'writeSaved\']', $jobs);
        self::assertStringContainsString('->jobsUnitActions(Units::renderAll(Units::loadTemplates(', $jobs);
        self::assertLessThan(strpos($jobs, "ScriptIO::requireRoot('jobs.php')"), strpos($jobs, "Command::scriptArgs('jobs.php'"));
        self::assertLessThan(strpos($jobs, 'JobsScript::run($args'), strpos($jobs, "ScriptIO::requireRoot('jobs.php')"));

        $destinations = (string) file_get_contents(__DIR__ . '/../plib/scripts/destinations.php');
        self::assertStringContainsString("ConfigFiles::afterSave('destinations', 'destination', \$out, [ConfigFiles::class, 'writeSaved'])", $destinations);
    }

    /** The J8 words after Turn off, SCREENS-3 section 10, letter for letter. */
    public function testTurnOffAnswersInJ8sWords(): void
    {
        self::assertSame('{name} is off: it makes no new backups. What it stored stays restorable; nothing is deleted.', sprintf(JobsScript::TURNED_OFF, '{name}'));
        self::assertSame(sprintf(JobsScript::TURNED_OFF, 'Website backup'), \Noiz\Relical\BackupJobsView::turnedOff('Website backup'));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function partsNotBuilt(): iterable
    {
        yield 'server settings' => [['files', 'server-settings']];
        yield 'extra folders' => [['extra-folders', 'mail']];
    }

    /**
     * @dataProvider partsNotBuilt
     * @param list<string> $sources
     */
    public function testAPartNotBuiltIsARefusedPayloadAndIssuesNoId(array $sources): void
    {
        [$code, $out] = $this->jobs(['add', 'admin', self::json(['sources' => $sources] + BackupJobStoreTest::FORM)]);

        self::assertSame(2, $code);
        self::assertStringStartsWith('refused: the data source ', $out['error']);
        self::assertFileDoesNotExist($this->dir . '/etc/ids.json');
        self::assertSame(0, $this->writes);
    }

    /**
     * Slice 4 (S4-E5a): Plesk configuration is stored as a part, a choice
     * of Subscriptions with its Except is stored, and a choice that lists
     * items and has none is refused under Subscriptions, storing nothing.
     */
    public function testPleskConfigurationAndSubscriptionsWithExceptAreStored(): void
    {
        [$code, $out] = $this->jobs(['add', 'admin', self::json(['name' => 'Panel', 'sources' => ['panel-config']] + BackupJobStoreTest::FORM)]);
        self::assertSame([0, true, ['panel-config']], [$code, $out['ok'], $out['record']['sources']]);
        $covers = ['kind' => 'plans', 'items' => ['7d1e0000-0000-4000-8000-000000000001']];
        $except = ['6f1c2d3e-0000-4000-8000-000000000003'];
        [$code, $out] = $this->jobs(['add', 'admin', self::json(['name' => 'Plans', 'covers' => $covers, 'except' => $except] + BackupJobStoreTest::FORM)]);
        self::assertSame([0, 'j2', $covers, $except], [$code, $out['record']['id'], $out['record']['covers'], $out['record']['except']]);
        self::assertSame(2, $this->writes);

        [$code, $out] = $this->jobs(['add', 'admin', self::json(['name' => 'None', 'covers' => ['kind' => 'clients', 'items' => []]] + BackupJobStoreTest::FORM)]);
        self::assertSame([0, false, ['covers' => 'Choose at least one customer or reseller.']], [$code, $out['ok'], $out['errors']]);
        [$code, $out] = $this->jobs(['add', 'admin', self::json(['name' => 'Only', 'covers' => ['kind' => 'subscriptions', 'items' => $except], 'except' => $except] + BackupJobStoreTest::FORM)]);
        self::assertSame([2, 'refused: Except is not used with Only these subscriptions.'], [$code, $out['error']]);
        self::assertSame(2, $this->writes, 'nothing more written');
    }

    /**
     * The root script refuses more than 800 picks (the items of the choice
     * and Except together) under Subscriptions as the page does, storing
     * nothing, and stores 800.
     */
    public function testTheRootScriptRefusesMoreThanEightHundredPicks(): void
    {
        $g = static fn (int $from, int $to): array => array_map(static fn (int $n): string => sprintf('6f1c2d3e-0000-4000-8000-%012d', $n), range($from, $to));
        foreach ([
            [['kind' => 'clients', 'items' => $g(1, 801)], []],
            [['kind' => 'server', 'items' => []], $g(1, 801)],
            [['kind' => 'plans', 'items' => $g(1, 401)], $g(402, 801)],
        ] as [$covers, $except]) {
            [$code, $out] = $this->jobs(['add', 'admin', self::json(['covers' => $covers, 'except' => $except] + BackupJobStoreTest::FORM)]);
            self::assertSame([0, false, ['covers' => 'A job can hold at most 800 picks: the service plans, customers or subscriptions chosen, together with Except. Choose fewer, or use a wider choice with a shorter Except.']], [$code, $out['ok'], $out['errors']]);
        }
        self::assertSame(0, $this->writes, 'nothing written');
        [$code, $out] = $this->jobs(['add', 'admin', self::json(['covers' => ['kind' => 'plans', 'items' => $g(1, 400)], 'except' => $g(401, 800)] + BackupJobStoreTest::FORM)]);
        self::assertSame([0, true, 400, 400], [$code, $out['ok'], count($out['record']['covers']['items']), count($out['record']['except'])]);
    }

    public function testMailAndTheWholeSubscriptionAreSavedAndASetTakesLeaveOutLogFiles(): void
    {
        [$code, $out] = $this->jobs(['add', 'admin', self::json(['name' => 'Mail', 'sources' => ['mail']] + BackupJobStoreTest::FORM)]);
        self::assertSame([0, true, ['mail']], [$code, $out['ok'], $out['record']['sources']]);
        [$code, $out] = $this->jobs(['add', 'admin', self::json(['name' => 'Everything', 'whole_subscription' => true, 'sources' => ['files', 'db', 'mail']] + BackupJobStoreTest::FORM)]);
        self::assertSame([0, 'j2', true], [$code, $out['record']['id'], $out['record']['whole_subscription']]);

        [$code, $out] = $this->jobs(['set', 'j2', 'admin', self::json(['rev' => 1, 'name' => 'Everything', 'runs' => BackupJobRules::DEFAULT_RUNS, 'leave_out_logs' => false])]);
        self::assertSame([0, false], [$code, $out['record']['leave_out_logs']]);
        [$code, $out] = $this->jobs(['set', 'j1', 'admin', self::json(['rev' => 1, 'name' => 'Mail', 'runs' => BackupJobRules::DEFAULT_RUNS, 'leave_out_logs' => false])]);
        self::assertSame([2, 'refused: job j1 backs up no Website files, so leave_out_logs must stay as saved'], [$code, $out['error']]);
        [$code, $out] = $this->jobs(['set', 'j1', 'admin', '{"rev":1,"name":"Mail","runs":null}']);
        self::assertSame(2, $code, 'a set without leave_out_logs is a refused payload');
        self::assertSame(3, $this->writes);
    }

    /**
     * Slice 3: a job may be added to run only when Run now is pressed,
     * a saved job may be moved to it, its Keep may hold a years line, and
     * a move to Hourly that would keep only the last backup of each day is
     * refused under Runs (J5), storing and writing nothing.
     */
    public function testAJobMayRunOnlyWhenRunNowIsPressedAndKeepYearsAndRefusesAnHourlyMove(): void
    {
        $years = ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 2, 'last' => 0, 'everything' => false];
        [$code, $out] = $this->jobs(['add', 'admin', self::json(['name' => 'Yearly', 'runs' => null, 'keep' => $years] + BackupJobStoreTest::FORM)]);
        self::assertSame([0, true, null, null], [$code, $out['ok'], $out['record']['runs'], $out['record']['runs_since']]);
        self::assertSame($years, $out['record']['keep']);
        $entry = BackupJobRules::configEntry($out['record']);
        self::assertNull($entry['runs']);
        self::assertArrayNotHasKey('runs_since', $entry);
        self::assertSame(2, $entry['keep']['yearly']);
        self::assertSame(1, $this->writes);

        // A saved job with Runs may be moved to Run now only.
        [$code, $out] = $this->jobs(['add', 'admin', self::json(['name' => 'Nightly'] + BackupJobStoreTest::FORM)]);
        self::assertSame([0, 'j2'], [$code, $out['record']['id']]);
        [$code, $out] = $this->jobs(['set', 'j2', 'admin', self::json(['rev' => 1, 'name' => 'Nightly', 'runs' => null, 'leave_out_logs' => true])]);
        self::assertSame([0, true, null], [$code, $out['ok'], $out['record']['runs']]);
        self::assertSame(self::NOW, $out['record']['runs_since'], 'the time its Runs counted from stays');
        self::assertSame(3, $this->writes);

        // J5: it keeps no hourly backups, so it is not made hourly.
        $hourly = ['every' => 'hours', 'hours' => 2, 'minute' => 0, 'at' => '', 'weekday' => '', 'month_day' => ''];
        [$code, $out] = $this->jobs(['set', 'j2', 'admin', self::json(['rev' => 2, 'name' => 'Nightly', 'runs' => $hourly, 'leave_out_logs' => true])]);
        self::assertSame([0, false], [$code, $out['ok']]);
        self::assertSame(['runs' => BackupJobRules::HOURLY_NOT_KEPT], $out['errors']);
        self::assertSame('Not saved: this job keeps no hourly backups, so running it every few hours would keep only the last backup of each day. Add a new hourly job instead.', $out['errors']['runs']);
        self::assertNull($this->store()->get('j2')['runs'], 'nothing stored');
        self::assertSame(3, $this->writes, 'a refusal wrote no configuration');
    }
}
