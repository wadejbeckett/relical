<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\JobMembersView;
use PHPUnit\Framework\TestCase;

/**
 * What a job's page and the Jobs list read of the subscriptions in each
 * job (SCREENS-4 5a, 5b, 6a): job-members.json and jobs-copied.json read
 * as they are, never written (safety level 1 of task S4-E5b).
 */
final class JobMembersViewTest extends TestCase
{
    private const A = '6f1c2d3e-0000-4000-8000-000000000001';
    private const B = '6f1c2d3e-0000-4000-8000-000000000002';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-members-view-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                is_dir($this->dir . '/' . $entry) ? rmdir($this->dir . '/' . $entry) : unlink($this->dir . '/' . $entry);
            }
        }
        rmdir($this->dir);
    }

    private function members(): string
    {
        return $this->dir . '/job-members.json';
    }

    private function copies(): string
    {
        return $this->dir . '/jobs-copied.json';
    }

    /** @param array<string, array<string, array{0: string, 1: ?string}>> $jobs job id => GUID => [name, missed] */
    private function writeMembers(array $jobs, ?bool $locked = false): void
    {
        $out = ['version' => 1, 'jobs' => new \stdClass()];
        foreach ($jobs as $id => $members) {
            $m = new \stdClass();
            foreach ($members as $guid => [$name, $missed]) {
                $m->{$guid} = ['name' => $name, 'locked' => $locked, 'missed' => $missed];
            }
            $out['jobs']->{$id} = ['members' => $m];
        }
        file_put_contents($this->members(), json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /** @param array<string, array<string, string>> $copies */
    private function writeCopies(array $copies): void
    {
        file_put_contents($this->copies(), (string) json_encode($copies));
    }

    /** @return array<string, int|false> every file in the folder and its time of change */
    private function snapshot(): array
    {
        clearstatcache();
        $out = [];
        foreach (scandir($this->dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $out[$entry] = filemtime($this->dir . '/' . $entry) . ':' . md5((string) file_get_contents($this->dir . '/' . $entry));
            }
        }

        return $out;
    }

    public function testAJobsListGivesItsSubscriptionsByNameAndTheCount(): void
    {
        $this->writeMembers(['j1' => [self::B => ['example.test', null], self::A => ['a.example.test', null]]]);

        $read = JobMembersView::read(['j1'], $this->members(), $this->copies());

        self::assertSame('', $read['error']);
        self::assertSame([
            'count' => 2,
            'subscriptions' => [
                ['guid' => self::A, 'name' => 'a.example.test', 'locked' => false, 'missed' => null],
                ['guid' => self::B, 'name' => 'example.test', 'locked' => false, 'missed' => null],
            ],
            'left' => [],
        ], $read['jobs']['j1']);
    }

    public function testASubscriptionMissingAtOneCheckStaysInWithItsTime(): void
    {
        $this->writeMembers(['j1' => [self::A => ['example.test', '2026-11-16T10:00:00Z']]], null);

        $job = JobMembersView::read(['j1'], $this->members(), $this->copies())['jobs']['j1'];

        self::assertSame(1, $job['count']);
        self::assertSame([['guid' => self::A, 'name' => 'example.test', 'locked' => null, 'missed' => '2026-11-16T10:00:00Z']], $job['subscriptions']);
    }

    public function testANameTheJobCopiedThatIsNotInItsListNowHasLeft(): void
    {
        $this->writeMembers(['j1' => [self::A => ['example.test', null]], 'j2' => []]);
        $this->writeCopies([
            'j1' => ['old.example.test' => '2026-11-15T01:00:12Z', 'example.test' => '2026-11-16T01:00:09Z', 'b.example.test' => '2026-11-14T01:00:00Z'],
            'j2' => ['example.test' => '2026-11-16T02:00:00Z'],
        ]);

        $read = JobMembersView::read(['j1', 'j2'], $this->members(), $this->copies());

        self::assertSame([
            ['name' => 'b.example.test', 'time' => '2026-11-14T01:00:00Z'],
            ['name' => 'old.example.test', 'time' => '2026-11-15T01:00:12Z'],
        ], $read['jobs']['j1']['left']);
        self::assertSame(['count' => 0, 'subscriptions' => [], 'left' => [['name' => 'example.test', 'time' => '2026-11-16T02:00:00Z']]], $read['jobs']['j2']);
    }

    public function testAJobWithoutAKeptListIsUnknownNeverNone(): void
    {
        $this->writeMembers(['j1' => [self::A => ['example.test', null]]]);
        $this->writeCopies(['j2' => ['example.test' => '2026-11-16T02:00:00Z']]);

        $read = JobMembersView::read(['j1', 'j2'], $this->members(), $this->copies());

        self::assertSame('', $read['error']);
        self::assertNull($read['jobs']['j2']);
        self::assertSame(1, $read['jobs']['j1']['count']);

        // No file at all: every job unknown, and nothing is wrong.
        unlink($this->members());
        self::assertSame(['error' => '', 'jobs' => ['j1' => null, 'j2' => null]], JobMembersView::read(['j1', 'j2'], $this->members(), $this->copies()));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function brokenFiles(): iterable
    {
        yield 'lists not JSON' => ['job-members.json', '{"version": 1, "jobs": '];
        yield 'lists of another shape' => ['job-members.json', '{"version": 1, "jobs": {"j1": {"members": []}}}'];
        yield 'copies not JSON' => ['jobs-copied.json', 'not json'];
        yield 'copies of another shape' => ['jobs-copied.json', '{"j1": {"example.test": 3}}'];
    }

    /** @dataProvider brokenFiles */
    public function testAFileThatCannotBeReadMakesEveryJobUnknownWithAnError(string $file, string $text): void
    {
        $this->writeMembers(['j1' => [self::A => ['example.test', null]]]);
        $this->writeCopies(['j1' => ['example.test' => '2026-11-16T02:00:00Z']]);
        file_put_contents($this->dir . '/' . $file, $text);

        $read = JobMembersView::read(['j1', 'j2'], $this->members(), $this->copies());

        self::assertSame(['j1' => null, 'j2' => null], $read['jobs']);
        self::assertStringStartsWith($this->dir . '/' . $file . ' cannot be read (', $read['error']);
        self::assertStringEndsWith(')', $read['error']);
    }

    public function testAListsFileThatIsAFolderMakesEveryJobUnknown(): void
    {
        mkdir($this->members());

        $read = JobMembersView::read(['j1'], $this->members(), $this->copies());

        self::assertSame(['j1' => null], $read['jobs']);
        self::assertStringStartsWith($this->members() . ' cannot be read (', $read['error']);
    }

    public function testNothingIsWrittenLockedOrMade(): void
    {
        $this->writeMembers(['j1' => [self::A => ['example.test', '2026-11-16T10:00:00Z']]]);
        $this->writeCopies(['j1' => ['old.example.test' => '2026-11-15T01:00:12Z']]);
        touch($this->members(), 1_700_000_000);
        touch($this->copies(), 1_700_000_000);
        $before = $this->snapshot();

        JobMembersView::read(['j1', 'j9'], $this->members(), $this->copies());
        JobMembersView::read([], $this->members(), $this->copies());

        self::assertSame($before, $this->snapshot());
        self::assertSame(['job-members.json', 'jobs-copied.json'], array_keys($this->snapshot()), 'no lock file');
        self::assertSame(['error' => '', 'jobs' => []], JobMembersView::read([], $this->dir . '/none.json', $this->dir . '/none2.json'));
        self::assertFileDoesNotExist($this->dir . '/none.json');
    }

    /** The page reads jobs.php's answer: a members part it cannot read is every job unknown, with why. */
    public function testThePageReadsTheMembersOfJobsPhpsAnswer(): void
    {
        $this->writeMembers(['j1' => [self::A => ['example.test', null]]]);
        $read = JobMembersView::read(['j1', 'j2'], $this->members(), $this->copies());
        $answer = json_decode((string) json_encode(['jobs' => [], 'members' => $read]), true);

        self::assertSame($read, JobMembersView::fromAnswer($answer, ['j1', 'j2']));
        self::assertSame(['error' => JobMembersView::NO_MEMBERS, 'jobs' => ['j1' => null]], JobMembersView::fromAnswer(['jobs' => []], ['j1']));
        self::assertSame(['error' => JobMembersView::NO_MEMBERS, 'jobs' => ['j1' => null]], JobMembersView::fromAnswer(['members' => ['error' => '', 'jobs' => ['j1' => ['count' => 'x']]]], ['j1']));
        self::assertSame(['error' => '', 'jobs' => ['j1' => null]], JobMembersView::fromAnswer(['members' => ['error' => '', 'jobs' => []]], ['j1']));
    }
}
