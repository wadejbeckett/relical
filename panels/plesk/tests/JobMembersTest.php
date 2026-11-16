<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Noiz\Relical\Inventory;
use Noiz\Relical\JobMembers;
use Noiz\Relical\Paths;
use PHPUnit\Framework\TestCase;

/**
 * The lists of job-members.json and the hour rule (rule 4 of the working
 * model) on a fixed clock, and the file's read and write under its lock.
 */
final class JobMembersTest extends TestCase
{
    private const A = '6f1c2d3e-0000-4000-8000-000000000001';
    private const B = '6f1c2d3e-0000-4000-8000-000000000002';
    private const C = '6f1c2d3e-0000-4000-8000-000000000003';
    private const FIXTURE = __DIR__ . '/fixtures/job-members.json';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-job-members-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private static function clock(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    /**
     * A job that takes the subscriptions whose switch is on.
     *
     * @param list<string> $except
     * @return array<string, mixed>
     */
    private static function switchedOn(string $id = 'j1', array $except = []): array
    {
        return ['id' => $id, 'name' => 'Job ' . $id, 'covers' => ['kind' => 'switched_on', 'items' => []], 'except' => $except];
    }

    /** @return array<string, mixed> */
    private static function sub(string $guid, string $name, ?bool $switch, bool $locked = false, int $id = 17): array
    {
        return [
            'id' => $id, 'name' => $name, 'guid' => $guid,
            'switch' => $switch, 'switch_error' => $switch === null ? 'the answer has no value of it' : '', 'locked' => $locked,
        ];
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, array{name: string, locked: ?bool, missed: ?string}>
     */
    private static function members(array $state, string $job = 'j1'): array
    {
        return $state['jobs'][$job]['members'];
    }

    /**
     * Runs next() for one switched-on job over the given switch values,
     * by GUID, from $state.
     *
     * @param array<string, mixed>   $state
     * @param array<string, ?bool>   $switches GUID => the switch
     * @return array<string, mixed>
     */
    private static function step(array $state, array $switches, string $now): array
    {
        $subs = [];
        $n = 17;
        foreach ($switches as $guid => $switch) {
            $subs[] = self::sub($guid, 'site' . $n . '.example.test', $switch, false, $n);
            $n++;
        }

        return JobMembers::next($state, [self::switchedOn()], $subs, [], self::clock($now));
    }

    public function testASubscriptionTheChoiceTakesJoinsAtOnce(): void
    {
        $state = self::step(JobMembers::none(), [self::A => true, self::B => false], '2026-11-16T10:00:00Z');

        self::assertSame([self::A => ['name' => 'site17.example.test', 'locked' => false, 'missed' => null]], self::members($state));
        self::assertSame(['j1' => [self::A]], JobMembers::lists($state));
    }

    public function testAMemberLeavesOnlyAtAMissAnHourOrMoreAfterTheFirst(): void
    {
        $state = self::step(JobMembers::none(), [self::A => true], '2026-11-16T10:00:00Z');

        // The first inventory that does not take it: it stays, its missed time is set.
        $state = self::step($state, [self::A => false], '2026-11-16T10:05:00Z');
        self::assertSame('2026-11-16T10:05:00Z', self::members($state)[self::A]['missed']);
        self::assertSame(['j1' => [self::A]], JobMembers::lists($state));

        // Less than 3,600 s after: it stays, the missed time is unchanged.
        $state = self::step($state, [self::A => false], '2026-11-16T11:04:59Z');
        self::assertSame('2026-11-16T10:05:00Z', self::members($state)[self::A]['missed']);
        self::assertSame(['j1' => [self::A]], JobMembers::lists($state));

        // 3,600 s after: it leaves.
        $state = self::step($state, [self::A => false], '2026-11-16T11:05:00Z');
        self::assertSame([], self::members($state));
        self::assertSame(['j1' => []], JobMembers::lists($state));
    }

    /**
     * @return array<string, mixed>
     */
    private static function missedAt(string $missed): array
    {
        return ['version' => JobMembers::VERSION, 'jobs' => ['j1' => ['members' => [
            self::A => ['name' => 'site17.example.test', 'locked' => false, 'missed' => $missed],
        ]]]];
    }

    /** @return array<string, array{string, string, bool}> */
    public static function missedTimes(): array
    {
        return [
            'one second short of the hour' => ['2026-11-16T09:00:01Z', '2026-11-16T10:00:00Z', true],
            'exactly the hour' => ['2026-11-16T09:00:00Z', '2026-11-16T10:00:00Z', false],
            'more than the hour' => ['2026-11-16T08:59:59Z', '2026-11-16T10:00:00Z', false],
            'the same second' => ['2026-11-16T10:00:00Z', '2026-11-16T10:00:00Z', true],
            'one second in the future' => ['2026-11-16T10:00:01Z', '2026-11-16T10:00:00Z', true],
            'two hours in the future' => ['2026-11-16T12:00:00Z', '2026-11-16T10:00:00Z', true],
            'a day in the future' => ['2026-11-17T10:00:00Z', '2026-11-16T10:00:00Z', true],
        ];
    }

    /**
     * A missed time in the future (the clock was set back, or a tool wrote
     * a later time) is less than an hour before now: the member stays and
     * its missed time is unchanged, however far ahead it is.
     *
     * @dataProvider missedTimes
     */
    public function testAMemberNotTakenLeavesOnlyAnHourOrMoreAfterItsMissedTime(string $missed, string $now, bool $stays): void
    {
        $state = self::step(self::missedAt($missed), [self::A => false], $now);

        if ($stays) {
            self::assertSame([self::A => ['name' => 'site17.example.test', 'locked' => false, 'missed' => $missed]], self::members($state));
            self::assertSame(['j1' => [self::A]], JobMembers::lists($state));
        } else {
            self::assertSame([], self::members($state));
            self::assertSame(['j1' => []], JobMembers::lists($state));
        }
    }

    public function testAMemberMissedLongAfterTheFirstMissLeaves(): void
    {
        $state = self::step(JobMembers::none(), [self::A => true], '2026-11-16T10:00:00Z');
        $state = self::step($state, [self::A => false], '2026-11-16T10:00:00Z');
        $state = self::step($state, [self::A => false], '2026-11-18T03:00:00Z');

        self::assertSame([], self::members($state));
    }

    public function testTakenAgainBeforeItLeavesClearsTheMissedTime(): void
    {
        $state = self::step(JobMembers::none(), [self::A => true], '2026-11-16T10:00:00Z');
        $state = self::step($state, [self::A => false], '2026-11-16T10:05:00Z');
        $state = self::step($state, [self::A => true], '2026-11-16T10:30:00Z');
        self::assertNull(self::members($state)[self::A]['missed']);

        // The hour starts again at the next miss.
        $state = self::step($state, [self::A => false], '2026-11-16T11:10:00Z');
        self::assertSame('2026-11-16T11:10:00Z', self::members($state)[self::A]['missed']);
        self::assertSame(['j1' => [self::A]], JobMembers::lists($state));
    }

    public function testAfterItLeftTakenAgainItRejoins(): void
    {
        $state = self::step(JobMembers::none(), [self::A => true], '2026-11-16T10:00:00Z');
        $state = self::step($state, [self::A => false], '2026-11-16T10:00:00Z');
        $state = self::step($state, [self::A => false], '2026-11-16T11:00:00Z');
        self::assertSame(['j1' => []], JobMembers::lists($state));

        $state = self::step($state, [self::A => true], '2026-11-16T12:00:00Z');
        self::assertSame(['j1' => [self::A]], JobMembers::lists($state));
        self::assertNull(self::members($state)[self::A]['missed']);
    }

    public function testUnknownKeepsAMemberInAndANonMemberOutAndChangesNoMissedTime(): void
    {
        $state = self::step(JobMembers::none(), [self::A => true, self::B => true], '2026-11-16T10:00:00Z');
        $state = self::step($state, [self::A => true, self::B => false], '2026-11-16T10:05:00Z');

        // A and B unknown, C (not a member) unknown, long after B's first miss.
        $state = self::step($state, [self::A => null, self::B => null, self::C => null], '2026-11-16T15:00:00Z');
        self::assertSame(['j1' => [self::A, self::B]], JobMembers::lists($state));
        self::assertNull(self::members($state)[self::A]['missed']);
        self::assertSame('2026-11-16T10:05:00Z', self::members($state)[self::B]['missed']);
        self::assertArrayNotHasKey(self::C, self::members($state));

        // Read again and not taken: B's hour has long passed, so it leaves.
        $state = self::step($state, [self::A => true, self::B => false, self::C => false], '2026-11-16T15:10:00Z');
        self::assertSame(['j1' => [self::A]], JobMembers::lists($state));
    }

    public function testASubscriptionPleskCouldNotReportKeepsItsEntryUnchanged(): void
    {
        $state = self::step(JobMembers::none(), [self::A => true, self::B => true], '2026-11-16T10:00:00Z');
        $state = self::step($state, [self::A => false, self::B => true], '2026-11-16T10:05:00Z');
        $before = self::members($state);

        $notes = [
            ['name' => 'site17.example.test', 'reason' => 'left out of the backup: Plesk could not report its webspace (timeout)', 'invalid' => true, 'id' => '17'],
            ['name' => 'other.example.test', 'reason' => 'left out of the backup: Plesk could not report its sites (timeout)', 'invalid' => true, 'id' => '40', 'guids' => [self::B]],
        ];
        // Neither is listed; both are named by a failure note (by name, by GUID), long after A's first miss.
        $state = JobMembers::next($state, [self::switchedOn()], [], $notes, self::clock('2026-11-16T20:00:00Z'));

        self::assertSame($before, self::members($state));
    }

    public function testASubscriptionListedWithoutAUsableGuidKeepsItsEntryByName(): void
    {
        $state = self::step(JobMembers::none(), [self::A => true], '2026-11-16T10:00:00Z');
        $before = self::members($state);

        $subs = [self::sub('', 'site17.example.test', false)];
        $state = JobMembers::next($state, [self::switchedOn()], $subs, [], self::clock('2026-11-16T20:00:00Z'));

        self::assertSame($before, self::members($state));
    }

    public function testAnInformationalNoteDoesNotKeepAnEntry(): void
    {
        $state = self::step(JobMembers::none(), [self::A => true], '2026-11-16T10:00:00Z');
        // Only a failure note with an id says Plesk could not report the subscription.
        $notes = [Inventory::skip('site17.example.test', 'Plesk did not report the status of the domain')];

        $state = JobMembers::next($state, [self::switchedOn()], [], $notes, self::clock('2026-11-16T10:01:00Z'));

        self::assertSame(['j1' => []], JobMembers::lists($state));
    }

    public function testASubscriptionPleskNoLongerListsLeavesEveryListAtOnce(): void
    {
        $jobs = [self::switchedOn('j1'), ['id' => 'j2', 'name' => 'All', 'covers' => ['kind' => 'server', 'items' => []], 'except' => []]];
        $subs = [self::sub(self::A, 'example.test', true), self::sub(self::B, 'shop.example.test', true, false, 18)];
        $state = JobMembers::next(JobMembers::none(), $jobs, $subs, [], self::clock('2026-11-16T10:00:00Z'));
        self::assertSame(['j1' => [self::A, self::B], 'j2' => [self::A, self::B]], JobMembers::lists($state));

        // B deleted from Plesk a minute later: no hour to wait.
        $state = JobMembers::next($state, $jobs, [$subs[0]], [], self::clock('2026-11-16T10:01:00Z'));

        self::assertSame(['j1' => [self::A], 'j2' => [self::A]], JobMembers::lists($state));
    }

    public function testAJobWhoseRecordIsGoneLosesItsEntry(): void
    {
        $jobs = [self::switchedOn('j1'), self::switchedOn('j2')];
        $subs = [self::sub(self::A, 'example.test', true)];
        $state = JobMembers::next(JobMembers::none(), $jobs, $subs, [], self::clock('2026-11-16T10:00:00Z'));

        $state = JobMembers::next($state, [self::switchedOn('j2')], $subs, [], self::clock('2026-11-16T10:01:00Z'));

        self::assertSame(['j2'], array_keys($state['jobs']));
    }

    public function testANewJobsListIsWhatTheChoiceTakesNow(): void
    {
        $state = self::step(JobMembers::none(), [self::A => true], '2026-11-16T10:00:00Z');
        $subs = [self::sub(self::A, 'example.test', true), self::sub(self::B, 'shop.example.test', null, false, 18), self::sub(self::C, 'blog.example.test', false, false, 19)];

        $state = JobMembers::next($state, [self::switchedOn('j1'), self::switchedOn('j3')], $subs, [], self::clock('2026-11-16T10:01:00Z'));

        // Unknown is out of a new job: it was never a member.
        self::assertSame([self::A], JobMembers::lists($state)['j3']);
        self::assertNull(self::members($state, 'j3')[self::A]['missed']);
    }

    public function testExceptTakesAMemberOutUnderTheHourRule(): void
    {
        $subs = [self::sub(self::A, 'example.test', true)];
        $state = JobMembers::next(JobMembers::none(), [self::switchedOn()], $subs, [], self::clock('2026-11-16T10:00:00Z'));
        $state = JobMembers::next($state, [self::switchedOn('j1', [self::A])], $subs, [], self::clock('2026-11-16T10:30:00Z'));
        self::assertSame(['j1' => [self::A]], JobMembers::lists($state));

        $state = JobMembers::next($state, [self::switchedOn('j1', [self::A])], $subs, [], self::clock('2026-11-16T11:30:00Z'));
        self::assertSame(['j1' => []], JobMembers::lists($state));
    }

    public function testNameAndLockedFollowPlesk(): void
    {
        $state = JobMembers::next(JobMembers::none(), [self::switchedOn()], [self::sub(self::A, 'example.test', true)], [], self::clock('2026-11-16T10:00:00Z'));
        $state = JobMembers::next($state, [self::switchedOn()], [self::sub(self::A, 'renamed.example.test', false, true)], [], self::clock('2026-11-16T10:05:00Z'));

        self::assertSame(['name' => 'renamed.example.test', 'locked' => true, 'missed' => '2026-11-16T10:05:00Z'], self::members($state)[self::A]);
    }

    public function testLockedIsNullWhenTheSwitchWasNotRead(): void
    {
        $job = ['id' => 'j1', 'name' => 'All', 'covers' => ['kind' => 'server', 'items' => []], 'except' => []];
        $state = JobMembers::next(JobMembers::none(), [$job], [['id' => 17, 'name' => 'example.test', 'guid' => self::A]], [], self::clock('2026-11-16T10:00:00Z'));

        self::assertNull(self::members($state)[self::A]['locked']);
    }

    public function testTheMissedTimeIsWrittenInUtc(): void
    {
        $state = self::step(JobMembers::none(), [self::A => true], '2026-11-16T10:00:00Z');
        $state = JobMembers::next($state, [self::switchedOn()], [self::sub(self::A, 'site17.example.test', false)], [], new DateTimeImmutable('2026-11-16T12:05:00+02:00'));

        self::assertSame('2026-11-16T10:05:00Z', self::members($state)[self::A]['missed']);
    }

    public function testTheFixtureReadsAndWritesBackByteForByte(): void
    {
        $text = (string) file_get_contents(self::FIXTURE);
        $state = JobMembers::decode($text);

        self::assertSame(['j1' => [self::A, self::B], 'j2' => []], JobMembers::lists($state));
        self::assertSame('2026-11-16T10:00:00Z', $state['jobs']['j1']['members'][self::B]['missed']);
        self::assertSame($text, JobMembers::encode($state));
    }

    public function testTheContractSectionShowsTheFixtureAndTheLinesOfABrokenFile(): void
    {
        $doc = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/contract/0.4.0.md');
        $start = strpos($doc, "### Which subscriptions a job takes: job-members.json\n");
        self::assertNotFalse($start);
        $end = strpos($doc, "\n### ", $start + 10);
        $section = substr($doc, $start, $end === false ? null : $end - $start);

        self::assertStringNotContainsString('Written by S4-E3a.', $section);
        self::assertSame(1, preg_match('/```json\n(.*?)```/s', $section, $m));
        self::assertSame((string) file_get_contents(self::FIXTURE), $m[1]);
        // The lines as update() gives them, with the real path and the "why" written <why>.
        $broken = $this->brokenNote();
        self::assertSame(1, preg_match('/cannot be read \((.*)\); /', $broken, $why));
        self::assertStringContainsString(str_replace([$this->path(), '(' . $why[1] . ')'], [Paths::JOB_MEMBERS, '(<why>)'], $broken), $section);
        self::assertStringContainsString(str_replace($this->path(), Paths::JOB_MEMBERS, $this->busyNote()), $section);
        foreach ([$this->lockedNote(), $this->unsavedNote()] as $line) {
            self::assertSame(1, preg_match('/^(backup jobs: \S+ cannot be (?:locked|saved) )\((.*)\)(; .*)$/', $line, $parts));
            self::assertStringContainsString(str_replace($this->path(), Paths::JOB_MEMBERS, $parts[1]) . '(<why>)' . $parts[3], $section);
        }
    }

    private function lockedNote(): string
    {
        @mkdir(dirname($this->path()), 0700, true);
        @unlink($this->lock());
        mkdir($this->lock(), 0700);
        $note = $this->update([self::sub(self::A, 'example.test', true)], '2026-11-16T10:00:00Z')['note'];
        rmdir($this->lock());

        return (string) $note['reason'];
    }

    private function unsavedNote(): string
    {
        $failing = static function (string $path, string $text): void {
            throw new \RuntimeException('the disk is full');
        };
        $note = JobMembers::update([self::switchedOn()], [self::sub(self::A, 'example.test', true)], [], self::clock('2026-11-16T10:00:00Z'), $this->path(), $this->lock(), JobMembers::LOCK_WAIT, $failing)['note'];

        return (string) $note['reason'];
    }

    private function brokenNote(): string
    {
        mkdir(dirname($this->path()), 0700, true);
        file_put_contents($this->path(), '{');
        $note = $this->update([self::sub(self::A, 'example.test', true)], '2026-11-16T10:00:00Z')['note'];
        unlink($this->path());

        return (string) $note['reason'];
    }

    private function busyNote(): string
    {
        @mkdir(dirname($this->path()), 0700, true);
        $handle = fopen($this->lock(), 'c');
        self::assertNotFalse($handle);
        flock($handle, LOCK_EX);
        try {
            $note = $this->update([self::sub(self::A, 'example.test', true)], '2026-11-16T10:00:00Z', null, 0.0)['note'];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return (string) $note['reason'];
    }

    public function testNoListsEncodeAsEmptyObjects(): void
    {
        self::assertSame("{\n    \"version\": 1,\n    \"jobs\": {}\n}\n", JobMembers::encode(JobMembers::none()));
    }

    /** @return array<string, array{0: string}> */
    public static function brokenFiles(): array
    {
        $ok = (string) file_get_contents(self::FIXTURE);

        return [
            'not JSON' => ['{'],
            'a list' => ['[]'],
            'version 2' => [str_replace('"version": 1', '"version": 2', $ok)],
            'version as a string' => [str_replace('"version": 1', '"version": "1"', $ok)],
            'no version' => ['{"jobs": {}}'],
            'an unknown top key' => ['{"version": 1, "jobs": {}, "extra": 1}'],
            'jobs as a list' => ['{"version": 1, "jobs": []}'],
            'a bad job id' => ['{"version": 1, "jobs": {"J1": {"members": {}}}}'],
            'a job without members' => ['{"version": 1, "jobs": {"j1": {}}}'],
            'members as a list' => ['{"version": 1, "jobs": {"j1": {"members": []}}}'],
            'a bad GUID' => ['{"version": 1, "jobs": {"j1": {"members": {"Not-A-Guid": {"name": "example.test", "locked": false, "missed": null}}}}}'],
            'an unknown member key' => ['{"version": 1, "jobs": {"j1": {"members": {"' . self::A . '": {"name": "example.test", "locked": false, "missed": null, "x": 1}}}}}'],
            'a missing member key' => ['{"version": 1, "jobs": {"j1": {"members": {"' . self::A . '": {"name": "example.test", "missed": null}}}}}'],
            'a name of the wrong type' => ['{"version": 1, "jobs": {"j1": {"members": {"' . self::A . '": {"name": 7, "locked": false, "missed": null}}}}}'],
            'locked as a string' => ['{"version": 1, "jobs": {"j1": {"members": {"' . self::A . '": {"name": "example.test", "locked": "no", "missed": null}}}}}'],
            'a missed time with an offset' => ['{"version": 1, "jobs": {"j1": {"members": {"' . self::A . '": {"name": "example.test", "locked": false, "missed": "2026-11-16T10:00:00+02:00"}}}}}'],
            'a missed time that is not a time' => ['{"version": 1, "jobs": {"j1": {"members": {"' . self::A . '": {"name": "example.test", "locked": false, "missed": "2026-13-40T10:00:00Z"}}}}}'],
        ];
    }

    /** @dataProvider brokenFiles */
    public function testDecodeRefusesAnythingButTheStrictShape(string $json): void
    {
        $this->expectException(InvalidArgumentException::class);
        JobMembers::decode($json);
    }

    public function testTheFilePathsAreTheStateFolders(): void
    {
        self::assertSame('/var/lib/relical/job-members.json', Paths::JOB_MEMBERS);
        self::assertSame('/var/lib/relical/job-members.lock', Paths::JOB_MEMBERS_LOCK);
        self::assertSame('/var/lib/relical/jobs-copied.json', Paths::JOB_COPIES);
        self::assertStringStartsNotWith(Paths::LOCKS_DIR . '/', Paths::JOB_MEMBERS_LOCK);
    }

    // The file: read and write under the lock.

    private function path(): string
    {
        return $this->dir . '/state/job-members.json';
    }

    private function lock(): string
    {
        return $this->dir . '/state/job-members.lock';
    }

    private static function mode(string $path): int
    {
        clearstatcache();

        return fileperms($path) & 0777;
    }

    /**
     * @param list<array<string, mixed>> $subs
     * @return array{state: array<string, mixed>, note: ?array{name: string, reason: string}}
     */
    private function update(array $subs, string $now, ?array $jobs = null, float $wait = JobMembers::LOCK_WAIT): array
    {
        return JobMembers::update($jobs ?? [self::switchedOn()], $subs, [], self::clock($now), $this->path(), $this->lock(), $wait);
    }

    public function testAMissingFileReadsAsNoLists(): void
    {
        self::assertSame(JobMembers::none(), JobMembers::read($this->path()));
    }

    public function testUpdateWritesTheFile0600AndKeepsTheHourAcrossRuns(): void
    {
        $old = umask(0);
        try {
            $first = $this->update([self::sub(self::A, 'example.test', true)], '2026-11-16T10:00:00Z');
        } finally {
            umask($old);
        }

        self::assertNull($first['note']);
        self::assertSame(['j1' => [self::A]], JobMembers::lists($first['state']));
        self::assertSame(0600, self::mode($this->path()));
        self::assertSame(0600, self::mode($this->lock()));
        self::assertSame(0700, self::mode(dirname($this->path())));
        self::assertSame(JobMembers::encode($first['state']), file_get_contents($this->path()));

        $second = $this->update([self::sub(self::A, 'example.test', false)], '2026-11-16T10:30:00Z');
        self::assertSame('2026-11-16T10:30:00Z', JobMembers::read($this->path())['jobs']['j1']['members'][self::A]['missed']);
        self::assertSame(['j1' => [self::A]], JobMembers::lists($second['state']));

        $third = $this->update([self::sub(self::A, 'example.test', false)], '2026-11-16T11:30:00Z');
        self::assertSame(['j1' => []], JobMembers::lists($third['state']));
        self::assertSame(['j1' => []], JobMembers::lists(JobMembers::read($this->path())));
        self::assertSame([], array_values(array_filter((array) scandir(dirname($this->path())), static fn (string $f): bool => str_ends_with($f, '.tmp'))));
    }

    public function testTheLockIsReleasedAfterAnUpdate(): void
    {
        $this->update([self::sub(self::A, 'example.test', true)], '2026-11-16T10:00:00Z');

        $handle = fopen($this->lock(), 'c');
        self::assertNotFalse($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    public function testABrokenFileIsLeftUntouchedAndNothingIsWritten(): void
    {
        mkdir(dirname($this->path()), 0700);
        $broken = '{"version": 1, "jobs": {"j1": {"members": {"' . self::B . '": {"name": "shop.example.test", "locked": false, "missed": "yesterday"}}}}}';
        file_put_contents($this->path(), $broken);
        chmod($this->path(), 0600);
        $mtime = filemtime($this->path());

        $result = $this->update([self::sub(self::A, 'example.test', true), self::sub(self::B, 'shop.example.test', null, false, 18)], '2026-11-16T10:00:00Z');

        // The lists are what the choice takes now: B (unknown) is out, A is in.
        self::assertSame(['j1' => [self::A]], JobMembers::lists($result['state']));
        self::assertSame($broken, file_get_contents($this->path()));
        clearstatcache();
        self::assertSame($mtime, filemtime($this->path()));
        self::assertNotNull($result['note']);
        self::assertSame('', $result['note']['name']);
        self::assertArrayNotHasKey('invalid', $result['note']);
        self::assertStringStartsWith('backup jobs: ' . $this->path() . ' cannot be read (', $result['note']['reason']);
        self::assertStringContainsString('missed', $result['note']['reason']);
    }

    public function testAFileThatIsASymbolicLinkIsBrokenAndNotWrittenThrough(): void
    {
        mkdir(dirname($this->path()), 0700);
        $target = $this->dir . '/elsewhere.json';
        file_put_contents($target, (string) file_get_contents(self::FIXTURE));
        symlink($target, $this->path());

        // B's switch is unread: read through the link, the target's list
        // would keep B; refused, the choice alone does not take it.
        $result = $this->update(
            [self::sub(self::A, 'example.test', true), self::sub(self::B, 'shop.example.test', null, true, 18)],
            '2026-11-16T10:30:00Z',
        );

        self::assertSame(['j1' => [self::A]], JobMembers::lists($result['state']));
        self::assertSame(
            ['name' => '', 'reason' => 'backup jobs: ' . $this->path() . ' cannot be read (it is a symbolic link); this run takes each job\'s subscriptions from its choice alone and leaves the file as it is'],
            $result['note'],
        );
        self::assertTrue(is_link($this->path()));
        self::assertSame(file_get_contents(self::FIXTURE), file_get_contents($target));
    }

    public function testWhileTheLockIsHeldNothingIsWritten(): void
    {
        $this->update([self::sub(self::A, 'example.test', true)], '2026-11-16T10:00:00Z');
        $before = (string) file_get_contents($this->path());

        $handle = fopen($this->lock(), 'c');
        self::assertNotFalse($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        try {
            $result = $this->update([self::sub(self::A, 'example.test', false)], '2026-11-16T10:30:00Z', null, 0.2);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        // Worked out from the file as it is, without changing it.
        self::assertSame(['j1' => [self::A]], JobMembers::lists($result['state']));
        self::assertSame('2026-11-16T10:30:00Z', $result['state']['jobs']['j1']['members'][self::A]['missed']);
        self::assertSame($before, file_get_contents($this->path()));
        self::assertNotNull($result['note']);
        self::assertStringStartsWith('backup jobs: ' . $this->path() . ' is in use by another run', $result['note']['reason']);
    }

    public function testAFileThatCannotBeSavedGivesTheWorkedOutListsAndAnInformationalLine(): void
    {
        $this->update([self::sub(self::A, 'example.test', true)], '2026-11-16T10:00:00Z');
        $before = (string) file_get_contents($this->path());
        $failing = static function (string $path, string $text): void {
            throw new \RuntimeException(sprintf('could not write %s', $path));
        };

        $result = JobMembers::update([self::switchedOn()], [self::sub(self::A, 'example.test', false)], [], self::clock('2026-11-16T10:30:00Z'), $this->path(), $this->lock(), JobMembers::LOCK_WAIT, $failing);

        // The lists as worked out (A stays under the hour), the file as it was.
        self::assertSame(['j1' => [self::A]], JobMembers::lists($result['state']));
        self::assertSame('2026-11-16T10:30:00Z', $result['state']['jobs']['j1']['members'][self::A]['missed']);
        self::assertSame($before, file_get_contents($this->path()));
        self::assertNotNull($result['note']);
        self::assertSame('', $result['note']['name']);
        self::assertArrayNotHasKey('invalid', $result['note']);
        self::assertSame(
            'backup jobs: ' . $this->path() . ' cannot be saved (could not write ' . $this->path() . '); this run used the lists it worked out and the file keeps the lists it had',
            $result['note']['reason'],
        );
        // The lock is released.
        $handle = fopen($this->lock(), 'c');
        self::assertNotFalse($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    public function testAFileWhoseFolderCannotBeWrittenGivesAnInformationalLineAndNoException(): void
    {
        // The real writer: the file's folder is a regular file, so nothing can be made in it.
        $notAFolder = $this->dir . '/plain';
        file_put_contents($notAFolder, 'x');
        $path = $notAFolder . '/job-members.json';

        $result = JobMembers::update([self::switchedOn()], [self::sub(self::A, 'example.test', true)], [], self::clock('2026-11-16T10:00:00Z'), $path, $this->lock());

        self::assertSame(['j1' => [self::A]], JobMembers::lists($result['state']));
        self::assertNotNull($result['note']);
        self::assertSame(
            'backup jobs: ' . $path . ' cannot be locked (could not create ' . $notAFolder . '); this run worked out its lists from the file as it is and left it unchanged',
            $result['note']['reason'],
        );
        self::assertSame('x', file_get_contents($notAFolder));
    }

    public function testALockFileThatCannotBeOpenedGivesTheListsFromTheFileAndAnInformationalLine(): void
    {
        $this->update([self::sub(self::A, 'example.test', true)], '2026-11-16T10:00:00Z');
        $before = (string) file_get_contents($this->path());
        unlink($this->lock());
        mkdir($this->lock(), 0700);

        $result = $this->update([self::sub(self::A, 'example.test', false)], '2026-11-16T10:30:00Z');

        self::assertSame(['j1' => [self::A]], JobMembers::lists($result['state']));
        self::assertSame('2026-11-16T10:30:00Z', $result['state']['jobs']['j1']['members'][self::A]['missed']);
        self::assertSame($before, file_get_contents($this->path()));
        self::assertNotNull($result['note']);
        self::assertSame('', $result['note']['name']);
        self::assertSame(
            'backup jobs: ' . $this->path() . ' cannot be locked (could not open ' . $this->lock() . '); this run worked out its lists from the file as it is and left it unchanged',
            $result['note']['reason'],
        );
    }

    public function testALockFileThatIsASymbolicLinkGivesAnInformationalLine(): void
    {
        mkdir(dirname($this->path()), 0700);
        symlink($this->dir . '/elsewhere.lock', $this->lock());

        $result = $this->update([self::sub(self::A, 'example.test', true)], '2026-11-16T10:00:00Z');

        self::assertSame(['j1' => [self::A]], JobMembers::lists($result['state']));
        self::assertNotNull($result['note']);
        self::assertSame(
            'backup jobs: ' . $this->path() . ' cannot be locked (' . $this->lock() . ' is a symbolic link); this run worked out its lists from the file as it is and left it unchanged',
            $result['note']['reason'],
        );
        self::assertFileDoesNotExist($this->path());
        self::assertFileDoesNotExist($this->dir . '/elsewhere.lock');
    }

    public function testWithoutJobsNoFileAndNoLockFileIsMade(): void
    {
        $result = $this->update([self::sub(self::A, 'example.test', true)], '2026-11-16T10:00:00Z', []);

        self::assertSame(JobMembers::none(), $result['state']);
        self::assertNull($result['note']);
        self::assertFileDoesNotExist($this->path());
        self::assertFileDoesNotExist($this->lock());
        self::assertDirectoryDoesNotExist(dirname($this->path()));
    }

    public function testAnUnchangedListIsNotWrittenAgain(): void
    {
        $this->update([self::sub(self::A, 'example.test', true)], '2026-11-16T10:00:00Z');
        touch($this->path(), 1000000000);

        $this->update([self::sub(self::A, 'example.test', true)], '2026-11-16T10:01:00Z');

        clearstatcache();
        self::assertSame(1000000000, filemtime($this->path()));
    }
}
