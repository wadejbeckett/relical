<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\BackupJobRules;
use Noiz\Relical\Command;
use Noiz\Relical\RunAllJobs;
use PHPUnit\Framework\TestCase;

/**
 * Run all jobs now (CONTENT s-overview item 3; contract 0.4.0 "Run all
 * jobs now"): job-run.php all starts, as root, every job that is on and
 * not running, each as Run now starts one; the page names them.
 */
final class RunAllJobsTest extends TestCase
{
    private const NOW = '2026-11-11T12:00:00Z';

    /** @return array<string, mixed> a saved job, on */
    private static function job(string $id, string $name): array
    {
        return BackupJobRules::create($id, BackupJobRules::values([
            'name' => $name, 'sources' => ['files', 'db'], 'leave_out_logs' => true, 'destination' => 'd1', 'runs' => BackupJobRules::DEFAULT_RUNS, 'keep' => BackupJobRules::DEFAULT_KEEP,
        ], ['d1']), 'admin', self::NOW);
    }

    /** @return array<string, mixed> */
    private static function off(string $id, string $name): array
    {
        return BackupJobRules::switched(self::job($id, $name), false, 'admin', self::NOW);
    }

    /**
     * @param list<array<string, mixed>> $records
     * @param list<string> $held
     * @param array<string, string> $refuse id => why its start fails
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private static function start(array $records, array $held, array $refuse = []): array
    {
        $calls = [];
        $answer = RunAllJobs::start($records, $held, static function (string $id) use (&$calls, $refuse): ?string {
            $calls[] = $id;

            return $refuse[$id] ?? null;
        });

        return [$answer, $calls];
    }

    public function testEveryJobThatIsOnAndNotRunningIsStartedInTheOrderOfItsName(): void
    {
        $records = [self::job('j2', 'Site archive'), self::job('j1', 'Hourly sites'), self::off('j3', 'Weekly sites'), self::job('j4', 'Databases')];

        [$answer, $calls] = self::start($records, ['j2']);

        self::assertSame(['j4', 'j1'], $calls, 'the off job and the running job are not started');
        self::assertSame(['started' => ['j4', 'j1'], 'running' => ['j2'], 'off' => ['j3'], 'failed' => []], $answer);
    }

    public function testAnOffJobIsNeverStartedEvenWhenItIsNotRunning(): void
    {
        [$answer, $calls] = self::start([self::off('j1', 'A'), self::off('j2', 'B')], []);

        self::assertSame([], $calls);
        self::assertSame(['started' => [], 'running' => [], 'off' => ['j1', 'j2'], 'failed' => []], $answer);

        // A record that does not say it is on is not started either.
        $record = self::job('j1', 'A');
        unset($record['enabled']);
        [, $calls] = self::start([$record], []);
        self::assertSame([], $calls);
    }

    public function testAStartThatFailsIsReportedAndTheOthersStillStart(): void
    {
        [$answer, $calls] = self::start([self::job('j1', 'A'), self::job('j2', 'B')], [], ['j1' => 'systemd-run relical-job-j1.service: Unit relical-job-j1.service was already loaded or has a fragment file.']);

        self::assertSame(['j1', 'j2'], $calls);
        self::assertSame(['j2'], $answer['started']);
        self::assertSame([['id' => 'j1', 'error' => 'systemd-run relical-job-j1.service: Unit relical-job-j1.service was already loaded or has a fragment file.']], $answer['failed']);
    }

    // ----- the message -----

    public function testTheMessageNamesTheJobsAsContentGivesIt(): void
    {
        $names = ['j1' => 'Nightly sites', 'j2' => 'Mail archive', 'j3' => 'Shops every 2 hours', 'j4' => 'Weekly sites'];
        $message = RunAllJobs::message(['started' => ['j1', 'j2'], 'running' => ['j3'], 'off' => ['j4'], 'failed' => []], $names);

        self::assertSame([
            'level' => 'info',
            'message' => 'Started: Mail archive, Nightly sites. Shops every 2 hours is already running. Backup jobs beyond 2 at once wait for a free place.',
        ], $message);
        self::assertStringNotContainsString('Weekly sites', $message['message'], 'an off job is not named');
        self::assertStringNotContainsString('Log', $message['message'], 'the Log link is slice 7\'s');
    }

    public function testTheMessageWithoutARunningJobAndWithSeveralRunning(): void
    {
        $names = ['j1' => 'A', 'j2' => 'B', 'j3' => 'C'];
        self::assertSame('Started: A. Backup jobs beyond 2 at once wait for a free place.', RunAllJobs::message(['started' => ['j1'], 'running' => [], 'off' => [], 'failed' => []], $names)['message']);
        self::assertSame(
            ['level' => 'warning', 'message' => 'A, B and C are already running.'],
            RunAllJobs::message(['started' => [], 'running' => ['j3', 'j1', 'j2'], 'off' => [], 'failed' => []], $names)
        );
        self::assertSame('A and B are already running.', RunAllJobs::message(['started' => [], 'running' => ['j2', 'j1'], 'off' => [], 'failed' => []], $names)['message']);
    }

    public function testWithNoJobOnTheMessageSaysSo(): void
    {
        self::assertSame(['level' => 'warning', 'message' => 'No job is on.'], RunAllJobs::message(['started' => [], 'running' => [], 'off' => ['j1'], 'failed' => []], ['j1' => 'A']));
        self::assertSame(['level' => 'warning', 'message' => 'No job is on.'], RunAllJobs::message(['started' => [], 'running' => [], 'off' => [], 'failed' => []], []));
    }

    public function testAJobThatCouldNotBeStartedIsAnErrorWithItsReason(): void
    {
        $message = RunAllJobs::message(['started' => ['j2'], 'running' => [], 'off' => [], 'failed' => [['id' => 'j1', 'error' => 'systemd-run relical-job-j1.service: busy']]], ['j1' => 'A', 'j2' => 'B']);

        self::assertSame([
            'level' => 'error',
            'message' => 'Started: B. A could not be started: systemd-run relical-job-j1.service: busy. Backup jobs beyond 2 at once wait for a free place.',
        ], $message);
    }

    public function testAJobWhoseNameIsNotKnownIsNamedByItsId(): void
    {
        self::assertSame('Started: j7. Backup jobs beyond 2 at once wait for a free place.', RunAllJobs::message(['started' => ['j7'], 'running' => [], 'off' => [], 'failed' => []], [])['message']);
    }

    /** The "2" of the message is the core's default of Jobs at once, the only value this version runs with. */
    public function testJobsAtOnceIsTheCoresDefaultInTheContract(): void
    {
        $contract = (string) file_get_contents(__DIR__ . '/../../../docs/contract/0.4.0.md');
        $at = strpos($contract, "\n### Jobs at once\n");
        self::assertIsInt($at);
        $section = substr($contract, $at, (int) strpos($contract, "\n### ", $at + 1) - $at);
        self::assertSame(1, preg_match('/`jobs_at_once`: absent or `0` is (\d+);/', $section, $m));
        self::assertSame((int) $m[1], RunAllJobs::JOBS_AT_ONCE);
    }

    // ----- the decision -----

    /**
     * @param array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $result
     * @return array{0: array{level: string, message: string}, 1: int, 2: int}
     */
    private static function decide(bool $formValid, array $result): array
    {
        $runs = 0;
        $reads = 0;
        $decision = RunAllJobs::decide(
            $formValid,
            static function () use ($result, &$runs): array {
                $runs++;

                return $result;
            },
            static function () use (&$reads): array {
                $reads++;

                return ['j1' => 'Hourly sites', 'j2' => 'Site archive'];
            }
        );

        return [$decision, $runs, $reads];
    }

    private static function result(?array $data, int $code = 0, bool $timedOut = false): array
    {
        return ['code' => $code, 'data' => $data, 'stdout' => (string) json_encode($data), 'stderr' => '', 'timed_out' => $timedOut];
    }

    public function testWithoutPlesksFormTokenNothingRuns(): void
    {
        [$decision, $runs, $reads] = self::decide(false, self::result(['started' => ['j1'], 'running' => [], 'off' => [], 'failed' => []]));

        self::assertSame(['level' => '', 'message' => ''], $decision);
        self::assertSame([0, 0], [$runs, $reads]);
    }

    public function testAValidPostRunsTheScriptOnceAndNamesWhatItAnswered(): void
    {
        [$decision, $runs, $reads] = self::decide(true, self::result(['started' => ['j1'], 'running' => ['j2'], 'off' => [], 'failed' => []]));

        self::assertSame(['level' => 'info', 'message' => 'Started: Hourly sites. Site archive is already running. Backup jobs beyond 2 at once wait for a free place.'], $decision);
        self::assertSame([1, 1], [$runs, $reads]);
    }

    public function testAnAnswerThatIsNotTheScriptsIsAFailure(): void
    {
        foreach ([
            self::result(['error' => 'job-run: the job records cannot be read'], 1),
            self::result(null, 0),
            self::result(['started' => 'j1', 'running' => [], 'off' => [], 'failed' => []]),
            self::result(['started' => ['../x'], 'running' => [], 'off' => [], 'failed' => []]),
            self::result(['started' => [], 'running' => [], 'off' => []]),
            self::result(['started' => [], 'running' => [], 'off' => [], 'failed' => [['id' => 'j1']]]),
            self::result(['started' => ['j1'], 'running' => [], 'off' => [], 'failed' => []], 0, true),
        ] as $i => $result) {
            [$decision, , $reads] = self::decide(true, $result);
            self::assertSame('error', $decision['level'], (string) $i);
            self::assertStringStartsWith('Run all jobs now failed: ', $decision['message'], (string) $i);
            self::assertSame(0, $reads, (string) $i);
        }
        [$decision] = self::decide(true, self::result(['error' => 'job-run: the job records cannot be read'], 1));
        self::assertSame('Run all jobs now failed: job-run: the job records cannot be read. The Jobs tab shows which jobs are running.', $decision['message']);
    }

    /**
     * Where Run all jobs now goes back (SCREENS-3 8a): the Jobs list only
     * for `return` = jobs, posted by its toolbar; Overview for its own
     * `overview`, for none (a post made before the field existed) and for
     * anything else, an address included: the post never names a page.
     */
    public function testItGoesBackToTheJobsListOnlyForReturnJobs(): void
    {
        self::assertSame('return', RunAllJobs::RETURN_FIELD);
        self::assertSame(RunAllJobs::RETURN_JOBS, RunAllJobs::returnTo('jobs'));
        foreach (['overview', null, '', 'Jobs', 'jobs ', ['jobs'], 1, '/modules/relical/index.php/jobs/index', 'https://example.test/'] as $value) {
            self::assertSame(RunAllJobs::RETURN_OVERVIEW, RunAllJobs::returnTo($value), (string) json_encode($value));
        }
    }

    // ----- the script -----

    public function testJobRunTakesAllInPlaceOfAJobId(): void
    {
        self::assertSame(['all'], Command::scriptArgs('job-run.php', [RunAllJobs::ARGUMENT]));
        self::assertSame(['j1'], Command::scriptArgs('job-run.php', ['j1']));
        foreach ([['all', 'j1'], ['--all'], ['ALL'], ['all ']] as $args) {
            try {
                Command::scriptArgs('job-run.php', $args);
                self::fail(implode(' ', $args) . ' was accepted');
            } catch (\InvalidArgumentException $e) {
                self::assertSame('job-run.php takes <job id> or all', $e->getMessage());
            }
        }
    }

    /**
     * As root, after the argument check: the records and the held locks
     * are read by the script itself, and each job starts through the one
     * start Run now uses.
     */
    public function testTheScriptReadsTheJobsAsRootAndStartsEachAsRunNowDoes(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/job-run.php');
        $args = strpos($source, "Command::scriptArgs('job-run.php', array_slice(\$argv, 1))");
        $root = strpos($source, "ScriptIO::requireRoot('job-run.php');");
        $all = strpos($source, 'if ($id === RunAllJobs::ARGUMENT) {');
        self::assertTrue(is_int($args) && is_int($root) && is_int($all));
        self::assertTrue($args < $root && $root < $all);
        $branch = substr($source, $all);
        self::assertStringContainsString('BackupJobStore::fromPlesk()->all()', $branch);
        self::assertStringContainsString("RunLocks::read(Paths::LOCK, Paths::LOCKS_DIR, [RunLocks::class, 'procLocks'])", $branch);
        self::assertStringContainsString('RunAllJobs::start($records, $held,', $branch);
        self::assertStringContainsString('$startJob($id)', $branch);
        self::assertSame(1, substr_count($source, 'Command::jobRun('), 'one start for Run now and Run all');
        self::assertStringNotContainsString('relical-backup', $source);
    }
}
