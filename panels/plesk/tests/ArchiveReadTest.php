<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\ArchiveRead;
use Noiz\Relical\Command;
use Noiz\Relical\Paths;
use Noiz\Relical\RestoreStore;
use Noiz\Relical\RootArgs;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ArchiveReadTest extends TestCase
{
    private const NOW = 1793956320;
    private const ARCHIVE = 'a3f9c2e17b4d5a608';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/relical-archive-read-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file) || is_link($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    private static function status(string $subscription = 'example.test', string $domain = 'example.test', string $archive = self::ARCHIVE): string
    {
        return json_encode(['archive' => $archive, 'domain' => ['id' => '17', 'name' => $domain, 'guid' => 'x'], 'subscription' => ['id' => '17', 'name' => $subscription], 'state' => 'active']) . "\n";
    }

    private static function points(string $archive = self::ARCHIVE, int $mbx = 4): string
    {
        return json_encode(['archive' => $archive, 'mbx' => $mbx, 'logins' => ['alice@example.test'], 'folders' => [], 'runs' => []]) . "\n";
    }

    /**
     * @param array<string, string|array{code: int, stdout: string}> $answers by core command
     * @param list<list<string>> $calls
     */
    private static function core(array $answers, array &$calls): callable
    {
        return static function (array $cli, float $timeout) use ($answers, &$calls): array {
            $calls[] = $cli;
            $answer = $answers[$cli[0]] ?? ['code' => 1, 'stdout' => '{"error": "no archive for this domain"}'];
            if (is_string($answer)) {
                $answer = ['code' => 0, 'stdout' => $answer];
            }

            return ['code' => $answer['code'], 'stdout' => $answer['stdout'], 'stderr' => '', 'timed_out' => $answer['timed_out'] ?? false];
        };
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function reads(): iterable
    {
        yield 'status' => [['status', 'example.test', 'example.test'], ['archive-status', '--domain', 'example.test']];
        yield 'status of an add-on domain' => [['status', 'example.test', 'shop.example.test'], ['archive-status', '--domain', 'shop.example.test']];
        yield 'points' => [['points', 'example.test', 'example.test', '4'], ['archive-points', '--domain', 'example.test', '--from', '4']];
        yield 'the held list' => [['list'], ['archive-list', '--held']];
        yield 'the archived domains of a subscription' => [['domains', '17', 'example.test'], ['usage']];
        yield 'the whole usage document' => [['usage'], ['usage']];
        yield 'the status of a held archive' => [['held-status', self::ARCHIVE], ['archive-status', '--archive', self::ARCHIVE]];
    }

    /**
     * @dataProvider reads
     * @param list<string> $args
     * @param list<string> $cli
     */
    public function testEveryReadIsAnAllowedCoreCommand(array $args, array $cli): void
    {
        self::assertSame($cli, ArchiveRead::cliArgs(ArchiveRead::parseArgs($args)));
        self::assertSame($args, Command::scriptArgs('archive-read.php', $args));
        self::assertSame(array_merge(Paths::rootCommand(), ['archive-read.php'], $args), Command::rootArgv('archive-read.php', $args));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function refusedReads(): iterable
    {
        yield 'nothing' => [[]];
        yield 'an unknown read' => [['restore', 'example.test', 'example.test']];
        yield 'status without the subscription' => [['status', 'example.test']];
        yield 'status of the server' => [['status', '_server', 'example.test']];
        yield 'status of a path' => [['status', 'example.test', '../x']];
        yield 'status with an option' => [['status', 'example.test', '--archive']];
        yield 'points without a mailbox' => [['points', 'example.test', 'example.test']];
        yield 'points of mailbox 0' => [['points', 'example.test', 'example.test', '0']];
        yield 'points with a leading zero' => [['points', 'example.test', 'example.test', '04']];
        yield 'points of a login' => [['points', 'example.test', 'example.test', 'alice']];
        yield 'the list of one subscription' => [['list', 'example.test']];
        yield 'too much' => [['status', 'example.test', 'example.test', '4']];
        yield 'non-ASCII' => [['status', 'example.test', 'bücher.example.test']];
        yield 'non-ASCII encoded' => [RootArgs::encode(['status', 'example.test', 'bücher.example.test'])];
        yield 'domains without the id' => [['domains', 'example.test']];
        yield 'domains with the name first' => [['domains', 'example.test', '17']];
        yield 'domains with a leading zero' => [['domains', '017', 'example.test']];
        yield 'domains of the server' => [['domains', '17', '_server']];
        yield 'domains with too much' => [['domains', '17', 'example.test', 'example.test']];
        yield 'the usage document of one subscription' => [['usage', 'example.test']];
        yield 'a held status without the archive' => [['held-status']];
        yield 'a held status of a domain' => [['held-status', 'example.test']];
        yield 'a held status of a short archive id' => [['held-status', 'a3f9c2e17b4d5a60']];
        yield 'a held status with too much' => [['held-status', self::ARCHIVE, 'example.test']];
    }

    /**
     * @dataProvider refusedReads
     * @param list<string> $args
     */
    public function testReadsOutsideTheAllowListAreRefused(array $args): void
    {
        $this->expectException(InvalidArgumentException::class);
        Command::scriptArgs('archive-read.php', $args);
    }

    public function testTheScriptTakesNoFreeText(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/archive-read.php');
        self::assertStringNotContainsString('RootArgs::decode', $source);
        self::assertStringContainsString("Command::scriptArgs('archive-read.php', array_slice(\$argv, 1))", $source);
        self::assertStringContainsString("ScriptIO::requireRoot('archive-read.php')", $source);
    }

    public function testStatusIsCachedForFiveMinutesForItsSubscription(): void
    {
        $store = new RestoreStore($this->dir);
        $calls = [];
        $core = self::core(['archive-status' => self::status()], $calls);
        $read = ArchiveRead::parseArgs(['status', 'example.test', 'example.test']);

        self::assertSame(['code' => 0, 'stdout' => self::status(), 'stderr' => ''], ArchiveRead::answer($store, $read, $core, self::NOW));
        self::assertSame(self::status(), ArchiveRead::answer($store, $read, $core, self::NOW + 299)['stdout']);
        self::assertCount(1, $calls, 'answered from the cache');
        ArchiveRead::answer($store, $read, $core, self::NOW + 300);
        self::assertCount(2, $calls, 'stale after five minutes');
    }

    public function testACacheIsNeverSharedAcrossSubscriptions(): void
    {
        $store = new RestoreStore($this->dir);
        $calls = [];
        $core = self::core(['archive-status' => self::status('example.test')], $calls);
        ArchiveRead::answer($store, ArchiveRead::parseArgs(['status', 'example.test', 'example.test']), $core, self::NOW);

        // The same domain asked under another subscription: not from the
        // cache, and refused because the core records it elsewhere.
        $other = ArchiveRead::answer($store, ArchiveRead::parseArgs(['status', 'other.example.test', 'example.test']), $core, self::NOW);
        self::assertCount(2, $calls);
        self::assertSame(1, $other['code']);
        self::assertSame('the archive of example.test is not recorded under subscription other.example.test', json_decode($other['stdout'], true)['error']);
        self::assertNull($store->cached('other.example.test', 'archive-status', self::NOW, 'example.test'), 'a refused answer is not cached');

        // A cache file copied under the other subscription's name is not returned for it.
        copy($store->cachePath('example.test', 'archive-status', 'example.test'), $store->cachePath('other.example.test', 'archive-status', 'example.test'));
        self::assertNull($store->cached('other.example.test', 'archive-status', self::NOW, 'example.test'));
    }

    public function testAStatusForAnotherDomainOrWithoutAnArchiveIsRefused(): void
    {
        $store = new RestoreStore($this->dir);
        $read = ArchiveRead::parseArgs(['status', 'example.test', 'example.test']);
        foreach ([self::status('example.test', 'shop.example.test'), self::status('example.test', 'example.test', '../x'), '{"domain": {"name": "example.test"}}', '[]', 'not json'] as $answer) {
            $calls = [];
            $result = ArchiveRead::answer($store, $read, self::core(['archive-status' => $answer], $calls), self::NOW);
            self::assertSame(1, $result['code'], $answer);
            self::assertIsString(json_decode($result['stdout'], true)['error'] ?? null);
            self::assertNull($store->cached('example.test', 'archive-status', self::NOW, 'example.test'));
        }
    }

    public function testACoreErrorIsPassedOnAndNotCached(): void
    {
        $store = new RestoreStore($this->dir);
        $calls = [];
        $read = ArchiveRead::parseArgs(['status', 'example.test', 'example.test']);
        $result = ArchiveRead::answer($store, $read, self::core([], $calls), self::NOW);

        self::assertSame(['code' => 1, 'stdout' => '{"error": "no archive for this domain"}', 'stderr' => ''], $result);
        ArchiveRead::answer($store, $read, self::core([], $calls), self::NOW);
        self::assertCount(2, $calls);

        $this->expectException(RuntimeException::class);
        ArchiveRead::answer($store, $read, self::core(['archive-status' => ['code' => -1, 'stdout' => '', 'timed_out' => true]], $calls), self::NOW);
    }

    public function testPointsAreAnsweredOnlyForADomainOfTheSubscription(): void
    {
        $store = new RestoreStore($this->dir);
        $calls = [];
        $read = ArchiveRead::parseArgs(['points', 'example.test', 'example.test', '4']);
        $core = self::core(['archive-status' => self::status(), 'archive-points' => self::points()], $calls);

        self::assertSame(self::points(), ArchiveRead::answer($store, $read, $core, self::NOW)['stdout']);
        self::assertSame([['archive-status', '--domain', 'example.test'], ['archive-points', '--domain', 'example.test', '--from', '4']], $calls, 'the status first');
        self::assertSame(self::status(), $store->cached('example.test', 'archive-status', self::NOW, 'example.test'), 'and it is cached too');

        $calls = [];
        ArchiveRead::answer($store, $read, $core, self::NOW + 1);
        self::assertSame([], $calls, 'from the cache');
        ArchiveRead::answer($store, ArchiveRead::parseArgs(['points', 'example.test', 'example.test', '5']), self::core(['archive-points' => self::points(self::ARCHIVE, 5)], $calls), self::NOW + 1);
        self::assertSame([['archive-points', '--domain', 'example.test', '--from', '5']], $calls, 'another mailbox: the cached status is enough');

        $calls = [];
        $elsewhere = ArchiveRead::answer($store, ArchiveRead::parseArgs(['points', 'other.example.test', 'example.test', '4']), self::core(['archive-status' => self::status('example.test'), 'archive-points' => self::points()], $calls), self::NOW);
        self::assertSame(1, $elsewhere['code']);
        self::assertSame([['archive-status', '--domain', 'example.test']], $calls, 'the points are never asked for a domain of another subscription');
    }

    public function testPointsOfAnotherArchiveOrMailboxAreRefused(): void
    {
        $read = ArchiveRead::parseArgs(['points', 'example.test', 'example.test', '4']);
        foreach ([self::points('a0000000000000001'), self::points(self::ARCHIVE, 5), '{"mbx": 4}'] as $answer) {
            $store = new RestoreStore($this->dir);
            $store->clearCache();
            $calls = [];
            $result = ArchiveRead::answer($store, $read, self::core(['archive-status' => self::status(), 'archive-points' => $answer], $calls), self::NOW);
            self::assertSame(1, $result['code'], $answer);
            self::assertNull($store->cached('example.test', 'archive-points', self::NOW, "example.test\x004"));
        }
    }

    public function testTheHeldListIsServerWide(): void
    {
        $store = new RestoreStore($this->dir);
        $calls = [];
        $core = self::core(['archive-list' => '[]'], $calls);

        self::assertSame('[]', ArchiveRead::answer($store, ArchiveRead::parseArgs(['list']), $core, self::NOW)['stdout']);
        self::assertSame('[]', $store->cached(Paths::SERVER_REPO, 'archive-list', self::NOW));
        ArchiveRead::answer($store, ArchiveRead::parseArgs(['list']), $core, self::NOW + 10);
        self::assertCount(1, $calls);

        $store->clearCache('example.test');
        self::assertNotNull($store->cached(Paths::SERVER_REPO, 'archive-list', self::NOW), 'not a subscription\'s answer');
        $store->clearCache(Paths::SERVER_REPO);
        self::assertNull($store->cached(Paths::SERVER_REPO, 'archive-list', self::NOW));

        $result = ArchiveRead::answer($store, ArchiveRead::parseArgs(['list']), self::core(['archive-list' => '{"archive": "x"}'], $calls), self::NOW);
        self::assertSame(1, $result['code'], 'a list must be a list');
    }

    private static function usage(): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/contract/usage.json');
    }

    public function testTheArchivedDomainsOfASubscriptionComeFromTheUsageDocument(): void
    {
        $store = new RestoreStore($this->dir);
        $calls = [];
        $core = self::core(['usage' => self::usage()], $calls);

        $answer = ArchiveRead::answer($store, ArchiveRead::parseArgs(['domains', '17', 'example.test']), $core, self::NOW);
        self::assertSame(0, $answer['code']);
        self::assertSame([
            'subscription' => ['id' => '17', 'name' => 'example.test'],
            'domains' => [
                ['id' => '17', 'name' => 'example.test', 'guid' => '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f', 'archive' => 'a3f9c2e17b4d5a608', 'state' => 'active'],
                ['id' => '23', 'name' => 'shop.example.test', 'guid' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', 'archive' => 'a5d07c3e9b1f24861', 'state' => 'frozen'],
            ],
        ], json_decode($answer['stdout'], true));
        self::assertSame([['usage']], $calls);
        self::assertStringNotContainsString('mailonly', $answer['stdout'], 'nothing of another subscription');
        self::assertStringNotContainsString('cust1', $answer['stdout'], 'nothing but the domains');
        self::assertSame(self::usage(), $store->cached(Paths::SERVER_REPO, 'usage', self::NOW), 'the document is cached for the server');

        $twin = json_decode(ArchiveRead::answer($store, ArchiveRead::parseArgs(['domains', '34', 'twin.example.test']), $core, self::NOW + 10)['stdout'], true);
        self::assertSame([['id' => '34', 'name' => 'twin.example.test', 'guid' => '4d5e6f7a-8b9c-4d0e-9f1a-2b3c4d5e6f7a', 'archive' => null, 'state' => 'blocked']], $twin['domains']);
        self::assertCount(1, $calls, 'another subscription is answered from the cache');

        $renamed = json_decode(ArchiveRead::answer($store, ArchiveRead::parseArgs(['domains', '17', 'renamed.example.test']), $core, self::NOW + 10)['stdout'], true);
        self::assertSame([], $renamed['domains'], 'the id and the name must both match');
        $nothing = json_decode(ArchiveRead::answer($store, ArchiveRead::parseArgs(['domains', '31', 'nohost.example.test']), $core, self::NOW + 10)['stdout'], true);
        self::assertSame([], $nothing['domains']);
    }

    public function testAnEntryOutsideTheContractIsLeftOut(): void
    {
        $usage = json_decode(self::usage(), true);
        $usage['domains'][0]['archive']['state'] = 'held';
        $usage['domains'][1]['domain']['guid'] = 'NOT-A-GUID';
        $usage['domains'][] = ['domain' => ['id' => '24', 'name' => 'x.example.test', 'guid' => '1a2b3c4d-0000-4000-8000-000000000000'], 'subscription' => ['id' => '17', 'name' => 'example.test'], 'archive' => ['id' => '../x', 'state' => 'active']];
        $usage['domains'][] = 'not an entry';

        self::assertSame([], ArchiveRead::subscriptionDomains($usage, '17', 'example.test'));
    }

    public function testAnAnswerThatIsNotAUsageDocumentIsRefusedAndNotCached(): void
    {
        $store = new RestoreStore($this->dir);
        foreach (['[]', '{"format": "relical-usage", "version": 2, "domains": []}', '{"format": "relical-usage", "version": 1}', 'not json'] as $answer) {
            $calls = [];
            $result = ArchiveRead::answer($store, ArchiveRead::parseArgs(['domains', '17', 'example.test']), self::core(['usage' => $answer], $calls), self::NOW);
            self::assertSame(1, $result['code'], $answer);
            self::assertIsString(json_decode($result['stdout'], true)['error'] ?? null);
            self::assertNull($store->cached(Paths::SERVER_REPO, 'usage', self::NOW));
        }
        $calls = [];
        $failed = ArchiveRead::answer($store, ArchiveRead::parseArgs(['domains', '17', 'example.test']), self::core(['usage' => ['code' => 1, 'stdout' => '{"error": "not implemented in this build"}']], $calls), self::NOW);
        self::assertSame(['code' => 1, 'stdout' => "{\"error\":\"not implemented in this build\"}\n", 'stderr' => ''], $failed);
    }

    public function testASecondReadOfTheSubscriptionMeanwhileIsToldToWait(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();
        $calls = [];
        $held = $store->archiveReadLock('example.test');
        self::assertNotNull($held);
        try {
            try {
                ArchiveRead::answer($store, ArchiveRead::parseArgs(['status', 'example.test', 'example.test']), self::core(['archive-status' => self::status()], $calls), self::NOW);
                self::fail('read twice at once');
            } catch (RuntimeException $e) {
                self::assertSame(ArchiveRead::BUSY, $e->getMessage());
            }
            self::assertSame([], $calls);
            self::assertNotNull($restoreRead = $store->readLock('example.test'), 'a restore read is not held up');
            RestoreStore::unlock($restoreRead);
            self::assertSame(0, ArchiveRead::answer($store, ArchiveRead::parseArgs(['status', 'other.example.test', 'other.example.test']), self::core(['archive-status' => self::status('other.example.test', 'other.example.test')], $calls), self::NOW)['code']);
            self::assertSame(0, ArchiveRead::answer($store, ArchiveRead::parseArgs(['list']), self::core(['archive-list' => '[]'], $calls), self::NOW)['code']);
        } finally {
            RestoreStore::unlock($held);
        }
    }

    public function testReadsShareTheServersReadSlots(): void
    {
        $store = new RestoreStore($this->dir);
        $store->ensure();
        $held = [];
        for ($i = 0; $i < RestoreStore::READ_SLOTS; $i++) {
            $held[] = $store->readSlot();
        }
        $calls = [];
        try {
            ArchiveRead::answer($store, ArchiveRead::parseArgs(['list']), self::core(['archive-list' => '[]'], $calls), self::NOW);
            self::fail('a fifth read ran');
        } catch (RuntimeException $e) {
            self::assertSame(ArchiveRead::SERVER_BUSY, $e->getMessage());
        } finally {
            foreach ($held as $slot) {
                RestoreStore::unlock($slot);
            }
        }
        self::assertSame([], $calls);
        self::assertNotNull($lock = $store->archiveReadLock(Paths::SERVER_REPO), 'the lock was let go');
        RestoreStore::unlock($lock);
    }

    public function testTheWholeUsageDocumentIsTheCachedOneOfTheServer(): void
    {
        $store = new RestoreStore($this->dir);
        $calls = [];
        $core = self::core(['usage' => self::usage()], $calls);

        ArchiveRead::answer($store, ArchiveRead::parseArgs(['domains', '17', 'example.test']), $core, self::NOW);
        $answer = ArchiveRead::answer($store, ArchiveRead::parseArgs(['usage']), $core, self::NOW + 10);
        self::assertSame(0, $answer['code']);
        self::assertSame(self::usage(), $answer['stdout'], 'the document as the core printed it');
        self::assertCount(1, $calls, 'the same cached document as the customer screens read');

        $store->clearCache(Paths::SERVER_REPO);
        $refused = ArchiveRead::answer($store, ArchiveRead::parseArgs(['usage']), self::core(['usage' => '[]'], $calls), self::NOW);
        self::assertSame(1, $refused['code']);
        self::assertNull($store->cached(Paths::SERVER_REPO, 'usage', self::NOW), 'a refused answer is not cached');
    }

    public function testTheStatusOfAHeldArchiveIsServerWideAndOfThatArchiveOnly(): void
    {
        $store = new RestoreStore($this->dir);
        $calls = [];
        $held = 'a1b2c3d4e5f607189';
        $status = json_encode(['archive' => $held, 'domain' => ['id' => '9', 'name' => 'old.example.test', 'guid' => 'x'], 'subscription' => ['id' => '9', 'name' => 'old.example.test'], 'state' => 'held', 'mailboxes' => []]) . "\n";
        $core = self::core(['archive-status' => $status], $calls);

        $answer = ArchiveRead::answer($store, ArchiveRead::parseArgs(['held-status', $held]), $core, self::NOW);
        self::assertSame(0, $answer['code']);
        self::assertSame($status, $answer['stdout']);
        self::assertSame([['archive-status', '--archive', $held]], $calls);
        ArchiveRead::answer($store, ArchiveRead::parseArgs(['held-status', $held]), $core, self::NOW + 10);
        self::assertCount(1, $calls, 'cached');
        self::assertSame($status, $store->cached(Paths::SERVER_REPO, 'archive-held-status', self::NOW, $held));
        self::assertNull($store->cached('old.example.test', 'archive-status', self::NOW, 'old.example.test'), 'never a subscription\'s cache');

        $other = ArchiveRead::answer($store, ArchiveRead::parseArgs(['held-status', self::ARCHIVE]), $core, self::NOW);
        self::assertSame(1, $other['code'], 'an answer for another archive is refused');
        self::assertNull($store->cached(Paths::SERVER_REPO, 'archive-held-status', self::NOW, self::ARCHIVE));
    }
}
