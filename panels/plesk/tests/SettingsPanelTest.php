<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\SettingsPanel;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * SettingsPanel checks every answer Plesk gives before SettingsStore acts
 * on it: an answer for another subscription or domain, a malformed field,
 * or a lookup that throws reads as "none" or "no". fromPlesk() itself is
 * checked on a real Plesk (task I4).
 */
final class SettingsPanelTest extends TestCase
{
    private const GUID = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    private const SUBSCRIPTION = ['id' => '17', 'name' => 'example.test', 'account_id' => '5'];
    private const DOMAIN = ['id' => '23', 'guid' => self::GUID, 'name' => 'shop.example.test', 'subscription_id' => '17', 'account_id' => '5'];

    /**
     * @param mixed $subscription what the subscription lookup answers, or a Throwable it throws
     * @param mixed $domain       what the domain lookup answers, or a Throwable it throws
     * @param mixed $admin        what the administrator lookup answers, or a Throwable it throws
     * @param mixed $manage       what the may-manage lookup answers, or a Throwable it throws
     * @param mixed $standing     what the suspension lookup answers, or a Throwable it throws
     */
    private static function panel(mixed $subscription = null, mixed $domain = null, mixed $admin = false, mixed $manage = false, mixed $standing = null): SettingsPanel
    {
        $answer = static function (mixed $value): mixed {
            if ($value instanceof \Throwable) {
                throw $value;
            }

            return $value;
        };

        return new SettingsPanel(
            static fn (string $id): mixed => $answer($subscription),
            static fn (string $guid): mixed => $answer($domain),
            static fn (string $login): mixed => $answer($admin),
            static fn (string $login, string $id): mixed => $answer($manage),
            static fn (string $id): mixed => $answer($standing)
        );
    }

    public function testCorrectAnswersAreTakenAsTheyAre(): void
    {
        self::assertSame(self::SUBSCRIPTION, self::panel(self::SUBSCRIPTION)->subscription('17'));
        self::assertSame(self::DOMAIN, self::panel(null, self::DOMAIN)->domain(self::GUID));
        self::assertSame(
            self::SUBSCRIPTION,
            self::panel(['id' => 17, 'name' => 'example.test', 'account_id' => 5])->subscription('17'),
            'integer ids from the SDK are read as strings'
        );
        self::assertTrue(self::panel(null, null, true)->isAdmin('admin'));
        self::assertTrue(self::panel(null, null, false, true)->mayManage('cust1', '17'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function wrongSubscriptions(): iterable
    {
        yield 'another subscription' => [['id' => '18'] + self::SUBSCRIPTION];
        yield 'an id with a leading zero' => [['id' => '017'] + self::SUBSCRIPTION];
        yield 'no id' => [['name' => 'example.test', 'account_id' => '5']];
        yield 'a name that is not a domain' => [['name' => 'Example test'] + self::SUBSCRIPTION];
        yield 'an empty name' => [['name' => ''] + self::SUBSCRIPTION];
        yield 'an account id of 0' => [['account_id' => '0'] + self::SUBSCRIPTION];
        yield 'an account id that is not a number' => [['account_id' => '5; 6'] + self::SUBSCRIPTION];
        yield 'no account id' => [['id' => '17', 'name' => 'example.test']];
        yield 'not an array' => ['17'];
        yield 'nothing' => [null];
        yield 'a lookup that throws' => [new RuntimeException('no such domain')];
    }

    /** @dataProvider wrongSubscriptions */
    public function testASubscriptionAnswerThatIsNotForThisIdReadsAsNone(mixed $answer): void
    {
        self::assertNull(self::panel($answer)->subscription('17'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function wrongDomains(): iterable
    {
        yield 'another GUID' => [['guid' => '7d8e9f0a-1b2c-4d3e-8f4a-5b6c7d8e9f0a'] + self::DOMAIN];
        yield 'the GUID in capitals' => [['guid' => strtoupper(self::GUID)] + self::DOMAIN];
        yield 'no GUID' => [['id' => '23', 'name' => 'shop.example.test', 'subscription_id' => '17', 'account_id' => '5']];
        yield 'a malformed id' => [['id' => 'x23'] + self::DOMAIN];
        yield 'a malformed subscription id' => [['subscription_id' => '0'] + self::DOMAIN];
        yield 'a malformed account id' => [['account_id' => '-5'] + self::DOMAIN];
        yield 'a name that is not a domain' => [['name' => 'shop example'] + self::DOMAIN];
        yield 'not an array' => [self::GUID];
        yield 'nothing' => [null];
        yield 'a lookup that throws' => [new RuntimeException('no such domain')];
    }

    /** @dataProvider wrongDomains */
    public function testADomainAnswerThatIsNotForThisGUIDReadsAsNone(mixed $answer): void
    {
        self::assertNull(self::panel(null, $answer)->domain(self::GUID));
    }

    private const STANDING = ['suspended' => false, 'domains' => [
        ['guid' => self::GUID, 'main' => true, 'suspended' => true],
    ]];

    public function testASuspensionAnswerIsTakenAsItIs(): void
    {
        self::assertSame(self::STANDING, self::panel(null, null, false, false, self::STANDING)->standing('17'));
        self::assertSame(['suspended' => true, 'domains' => []], self::panel(null, null, false, false, ['suspended' => true, 'domains' => []])->standing('17'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function wrongStandings(): iterable
    {
        yield 'a suspension that is not a bool' => [['suspended' => 0] + self::STANDING];
        yield 'no suspension' => [['domains' => self::STANDING['domains']]];
        yield 'domains that are not a list' => [['domains' => ['a' => self::STANDING['domains'][0]]] + self::STANDING];
        yield 'a domain without a GUID' => [['domains' => [['main' => true, 'suspended' => false]]] + self::STANDING];
        yield 'a GUID in capitals' => [['domains' => [['guid' => strtoupper(self::GUID), 'main' => true, 'suspended' => false]]] + self::STANDING];
        yield 'a domain suspension that is not a bool' => [['domains' => [['guid' => self::GUID, 'main' => true, 'suspended' => '1']]] + self::STANDING];
        yield 'nothing' => [null];
        yield 'a lookup that throws' => [new RuntimeException('Plesk API-RPC error')];
    }

    /** @dataProvider wrongStandings */
    public function testASuspensionAnswerThatDoesNotFitReadsAsNone(mixed $answer): void
    {
        self::assertNull(self::panel(null, null, false, false, $answer)->standing('17'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function answersThatAreNotYes(): iterable
    {
        yield 'false' => [false];
        yield 'one' => [1];
        yield 'a string' => ['true'];
        yield 'nothing' => [null];
        yield 'a lookup that throws' => [new RuntimeException('no such login')];
    }

    /** @dataProvider answersThatAreNotYes */
    public function testOnlyAPlainTrueIsAYes(mixed $answer): void
    {
        self::assertFalse(self::panel(null, null, $answer)->isAdmin('admin'));
        self::assertFalse(self::panel(null, null, false, $answer)->mayManage('cust1', '17'));
    }
}
