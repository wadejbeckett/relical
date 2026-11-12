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
            fn (): bool => $this->root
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
        });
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
        self::assertSame([0, ['jobs' => []]], $this->jobs(['list']));
        $record = $this->addJob();

        self::assertSame([0, ['jobs' => [$record]]], $this->jobs(['list']));
        self::assertSame([0, ['record' => $record]], $this->jobs(['get', 'j1']));
        self::assertSame([2, ['error' => 'refused: there is no job j9']], $this->jobs(['get', 'j9']));
        self::assertSame(1, $this->writes, 'only the save wrote the configuration');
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

        [$code, $out] = $this->jobs(['set', 'j1', 'admin', self::json(['rev' => 1, 'name' => 'Nightly sites', 'runs' => BackupJobRules::DEFAULT_RUNS])]);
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
        self::assertSame('Website backup is off: it makes no new copies. What it stored stays restorable; nothing is deleted.', $out['message']);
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
            'sources' => 'Tick at least one thing to back up.',
            'destination' => 'Choose a destination.',
            'keep' => 'Keep at least one copy: set one count above 0.',
        ], $out['errors']);
        self::assertSame(implode(' ', $out['errors']), $out['message']);
        self::assertSame([0, ['jobs' => []]], $this->jobs(['list']));
        self::assertSame(0, $this->writes);

        $this->addJob();
        [$code, $out] = $this->jobs(['set', 'j1', 'admin', self::json(['rev' => 1, 'name' => '', 'runs' => BackupJobRules::DEFAULT_RUNS])]);
        self::assertSame([0, ['ok' => false, 'message' => 'Give the job a name.', 'errors' => ['name' => 'Give the job a name.']]], [$code, $out]);
        self::assertSame(1, $this->writes);
    }

    public function testOtherRefusalsExit2(): void
    {
        $this->addJob();

        self::assertSame(
            [2, ['error' => 'refused: this job was changed since the page was opened; open it again and repeat the change']],
            $this->jobs(['set', 'j1', 'admin', self::json(['rev' => 7, 'name' => 'Nightly sites', 'runs' => BackupJobRules::DEFAULT_RUNS])])
        );
        [$code, $out] = $this->jobs(['add', 'admin', self::json(['runs' => ['hours' => 5, 'every' => 'hours', 'minute' => 0, 'at' => '', 'weekday' => '', 'month_day' => '']] + BackupJobStoreTest::FORM)]);
        self::assertSame([2, 'refused: runs hours is not a value the form offers'], [$code, $out['error']]);
        [$code, $out] = $this->jobs(['set', 'j1', 'admin', self::json(['rev' => 1, 'name' => 'N', 'runs' => ['minute' => 60, 'every' => 'hours', 'hours' => 1, 'at' => '', 'weekday' => '', 'month_day' => '']])]);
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
        self::assertLessThan(strpos($jobs, "ScriptIO::requireRoot('jobs.php')"), strpos($jobs, "Command::scriptArgs('jobs.php'"));
        self::assertLessThan(strpos($jobs, 'JobsScript::run($args'), strpos($jobs, "ScriptIO::requireRoot('jobs.php')"));

        $destinations = (string) file_get_contents(__DIR__ . '/../plib/scripts/destinations.php');
        self::assertStringContainsString("ConfigFiles::afterSave('destinations', 'destination', \$out, [ConfigFiles::class, 'writeSaved'])", $destinations);
    }
}
