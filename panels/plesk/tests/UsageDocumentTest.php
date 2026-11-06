<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\ApiCall;
use Noiz\Relical\UsageDocument;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The usage document as the extension reads it (contract 4.5) and the
 * argument the hook hands to control.php (ApiCall, 7b.1).
 */
final class UsageDocumentTest extends TestCase
{
    public function testTheFixtureLoadsWhole(): void
    {
        $doc = UsageDocument::decode((string) file_get_contents(ApiWorld::fixture('usage.json')));
        self::assertSame(ApiWorld::load('usage.json'), $doc->document());
    }

    public function testFilteringKeepsOneSubscriptionOrOneDomain(): void
    {
        $doc = UsageDocument::decode((string) file_get_contents(ApiWorld::fixture('usage.json')));
        foreach (['api/usage-subscription.json', 'api/usage-domain.json'] as $file) {
            $f = ApiWorld::load($file);
            $want = $f['response'];
            unset($want['ok']);
            self::assertSame($want, $doc->filtered($f['request']['subscription_id'], $f['request']['domain_id'] ?? null), $file);
        }
        self::assertSame([], $doc->filtered('17', '99')['domains']);
        self::assertSame($doc->document(), $doc->filtered(null));
    }

    public function testAHeldArchiveIsFoundByItsDomainsGuidNotByName(): void
    {
        $doc = UsageDocument::decode((string) file_get_contents(ApiWorld::fixture('usage.json')));
        self::assertNull($doc->heldArchive('5e6f7a8b-9c0d-4e1f-8a2b-3c4d5e6f7a8b'), 'old.example.test today');
        self::assertSame('a1b2c3d4e5f607189', $doc->heldArchive('9f0a1b2c-3d4e-4f5a-8b6c-7d8e9f0a1b2c')['archive'], 'the earlier old.example.test');
        self::assertSame('a3f9c2e17b4d5a608', $doc->domainArchive(ApiWorld::SUB_GUID)['id']);
        self::assertNull($doc->domainArchive(ApiWorld::NOHOST_GUID));
    }

    public function testTheLastHeldArchiveOfADomainIsItsOwn(): void
    {
        $usage = ApiWorld::usageAfterTheHold();
        $older = $usage['held_archives'][1];
        $older['archive'] = 'a0000000000000001';
        $older['held_since'] = '2026-01-01T00:00:00Z';
        $usage['held_archives'][] = $older;
        $doc = UsageDocument::decode((string) json_encode($usage));
        self::assertSame('a3f9c2e17b4d5a608', $doc->heldArchive(ApiWorld::SUB_GUID)['archive']);
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>}> */
    public static function broken(): iterable
    {
        yield 'another format' => [static fn (array $u): array => ['format' => 'relical-report'] + $u];
        yield 'another version' => [static fn (array $u): array => array_replace($u, ['version' => 2])];
        yield 'domains not a list' => [static fn (array $u): array => array_replace($u, ['domains' => ['a' => 1]])];
        yield 'a domain without a GUID' => [static function (array $u): array {
            unset($u['domains'][0]['domain']['guid']);

            return $u;
        }];
        yield 'an unknown archive state' => [static function (array $u): array {
            $u['domains'][0]['archive']['state'] = 'held';

            return $u;
        }];
        yield 'an archive id of another shape' => [static function (array $u): array {
            $u['domains'][0]['archive']['id'] = 'a3f9';

            return $u;
        }];
        yield 'a held archive without last_run' => [static function (array $u): array {
            unset($u['held_archives'][0]['last_run']);

            return $u;
        }];
        yield 'a held archive with a malformed time' => [static function (array $u): array {
            $u['held_archives'][0]['purge_due'] = 'next year';

            return $u;
        }];
        yield 'a subscription with an id that is a number' => [static function (array $u): array {
            $u['subscriptions'][0]['id'] = 17;

            return $u;
        }];
    }

    /**
     * @dataProvider broken
     * @param callable(array<string, mixed>): array<string, mixed> $break
     */
    public function testADocumentThatDoesNotFitIsRefusedWhole(callable $break): void
    {
        $this->expectException(InvalidArgumentException::class);
        UsageDocument::decode((string) json_encode($break(ApiWorld::load('usage.json'))));
    }

    public function testAMissingDocumentIsNoneAndALinkIsRefused(): void
    {
        $dir = sys_get_temp_dir() . '/relical-usage-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        try {
            self::assertNull(UsageDocument::load($dir . '/usage.json'));
            symlink(ApiWorld::fixture('usage.json'), $dir . '/usage.json');
            try {
                UsageDocument::load($dir . '/usage.json');
                self::fail('a symbolic link was read');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('symbolic link', $e->getMessage());
            }
            unlink($dir . '/usage.json');
            file_put_contents($dir . '/usage.json', '[]');
            $this->expectException(RuntimeException::class);
            UsageDocument::load($dir . '/usage.json');
        } finally {
            @unlink($dir . '/usage.json');
            rmdir($dir);
        }
    }

    public function testAnAdditiveKeyOfALaterCorePassesThrough(): void
    {
        $usage = ApiWorld::load('usage.json');
        $usage['domains'][0]['archive']['size_history'] = [];
        $usage['note'] = 'x';
        $doc = UsageDocument::decode((string) json_encode($usage));
        self::assertSame('x', $doc->document()['note']);
        self::assertSame([], $doc->filtered('17', '17')['domains'][0]['archive']['size_history']);
    }

    // ----- the argument control.php gets from the hook -----

    /** @return iterable<string, array{string}> */
    public static function badCallArguments(): iterable
    {
        $good = ['op' => '696e666f', 'ops' => 1, 'fields' => [], 'more' => false, 'caller_admin' => true, 'caller_login' => '61646d696e', 'source_address' => '3132372e302e302e31'];
        $with = static fn (array $over): string => (string) json_encode(array_replace($good, $over));
        yield 'not JSON' => ['{"op":'];
        yield 'keys in another order' => [(string) json_encode(['ops' => 1] + $good)];
        yield 'a key more' => [(string) json_encode($good + ['admin' => true])];
        yield 'upper-case hex' => [$with(['op' => '494E464F'])];
        yield 'odd hex' => [$with(['op' => '696e666'])];
        yield 'raw text' => [$with(['op' => 'info'])];
        yield 'an operation without a count' => [$with(['ops' => 0])];
        yield 'a count without an operation' => [$with(['op' => null])];
        yield 'a short string as long' => [$with(['fields' => [['6964', ['long' => 3]]]])];
        yield 'a nested name' => [$with(['fields' => [[['nested' => true], '31']]])];
        yield 'a field of three' => [$with(['fields' => [['6964', '31', '32']]])];
        yield 'too many fields' => [$with(['fields' => array_fill(0, 17, ['6964', '31'])])];
        yield 'a value over 256 bytes' => [$with(['fields' => [['6964', str_repeat('61', 257)]]])];
        yield 'a caller that is not hex' => [$with(['caller_login' => 'admin'])];
        yield 'a session verdict that is not a bool' => [$with(['caller_admin' => 1])];
        yield 'no session verdict' => [(string) json_encode(array_diff_key($good, ['caller_admin' => true]))];
        yield 'not printable' => ["{\"op\":\"\x01\"}"];
        yield 'too large' => [str_repeat(' ', ApiCall::MAX_ARG_BYTES + 1)];
    }

    /** @dataProvider badCallArguments */
    public function testTheHooksArgumentIsExactlyWhatItWrites(string $arg): void
    {
        $this->expectException(InvalidArgumentException::class);
        ApiCall::fromArgs(['--call', $arg]);
    }

    public function testTheLargestCallFitsTheArgument(): void
    {
        $fields = [];
        for ($i = 0; $i < 40; $i++) {
            $fields[str_repeat(chr(0xc0 + $i % 32), ApiCall::MAX_NAME_BYTES - 1) . $i] = str_repeat("\xff", ApiCall::MAX_VALUE_BYTES);
        }
        $call = ApiCall::fromPlesk([str_repeat("\xfe", ApiCall::MAX_OP_BYTES) => $fields], true, str_repeat("\xfd", 1000), str_repeat('9', 1000));
        $arg = $call->toArg();
        self::assertLessThanOrEqual(ApiCall::MAX_ARG_BYTES, strlen($arg));
        $back = ApiCall::fromArg($arg);
        self::assertTrue($back->hasMoreFields());
        self::assertCount(ApiCall::MAX_FIELDS, (array) $back->fields());
        self::assertSame($call->fields(), $back->fields());
        self::assertSame(ApiCall::MAX_CALLER_BYTES, strlen((string) $back->callerLogin()));
    }
}
