<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Api\CircuitBreaker;
use WHMCS\Module\Server\Relical\Api\Exception\CircuitOpenException;
use WHMCS\Module\Server\Relical\Api\Exception\MalformedResponseException;
use WHMCS\Module\Server\Relical\Api\Exception\PermissionDeniedException;
use WHMCS\Module\Server\Relical\Api\Exception\PleskErrorException;
use WHMCS\Module\Server\Relical\Api\Exception\ResponseTooLargeException;
use WHMCS\Module\Server\Relical\Api\Exception\TransportException;

/**
 * Every breaker lives for the whole PHP process and cannot be closed, so
 * each test names its own server.
 */
final class CircuitBreakerTest extends TestCase
{
    private static function server(string $name): string
    {
        return $name . '.breaker.example.test:8443';
    }

    /** What $call threw, or null. */
    private static function thrown(\Closure $call): ?\Throwable
    {
        try {
            $call();
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }

    public function testOneBreakerPerServerPerProcess(): void
    {
        $first = CircuitBreaker::forServer(self::server('same'));

        self::assertSame($first, CircuitBreaker::forServer(self::server('same')));
        self::assertNotSame($first, CircuitBreaker::forServer(self::server('other')));
        self::assertSame(self::server('same'), $first->server());
    }

    public function testAClosedBreakerRunsTheExchangeAndReturnsItsAnswer(): void
    {
        $breaker = CircuitBreaker::forServer(self::server('closed'));

        self::assertFalse($breaker->isOpen());
        self::assertSame(['ok' => true], $breaker->call(static fn (): array => ['ok' => true]));
        self::assertFalse($breaker->isOpen());
    }

    public function testItOpensAfterOneTransportFailureAndStaysOpen(): void
    {
        $breaker = CircuitBreaker::forServer(self::server('opens'));
        $calls = 0;

        $failure = new TransportException('Plesk at opens.breaker.example.test:8443 could not be reached: timed out');
        $e = self::thrown(static function () use ($breaker, &$calls, $failure): void {
            $breaker->call(static function () use (&$calls, $failure): string {
                $calls++;
                throw $failure;
            });
        });
        self::assertSame($failure, $e, 'the transport failure was not rethrown as it was');

        self::assertTrue($breaker->isOpen());
        self::assertTrue(CircuitBreaker::forServer(self::server('opens'))->isOpen());

        for ($i = 0; $i < 3; $i++) {
            try {
                $breaker->call(static function () use (&$calls): string {
                    $calls++;

                    return 'reached';
                });
                self::fail('an open breaker let a call through');
            } catch (CircuitOpenException $e) {
                self::assertStringContainsString(self::server('opens'), $e->getMessage());
                self::assertStringContainsString('timed out', $e->getMessage());
            }
        }

        self::assertSame(1, $calls);
    }

    public function testAnOpenBreakerIsATransportFailureToItsCallers(): void
    {
        $breaker = CircuitBreaker::forServer(self::server('caller'));
        try {
            $breaker->call(static fn (): never => throw new ResponseTooLargeException('too large'));
        } catch (ResponseTooLargeException) {
        }

        $this->expectException(TransportException::class);
        $breaker->call(static fn (): string => 'reached');
    }

    public function testAnOversizedAnswerOpensIt(): void
    {
        $breaker = CircuitBreaker::forServer(self::server('oversize'));
        try {
            $breaker->call(static fn (): never => throw new ResponseTooLargeException('too large'));
        } catch (ResponseTooLargeException) {
        }

        self::assertTrue($breaker->isOpen());
    }

    public function testAnswersFromPleskDoNotOpenIt(): void
    {
        $breaker = CircuitBreaker::forServer(self::server('answers'));
        $failures = [
            new PermissionDeniedException(1006, 'Permission denied'),
            new PleskErrorException(11003, 'Invalid secret key usage.'),
            new MalformedResponseException('the answer has no <json> element'),
            new \RuntimeException('a business refusal handled above the transport'),
        ];

        foreach ($failures as $failure) {
            $e = self::thrown(static fn () => $breaker->call(static function () use ($failure): string {
                throw $failure;
            }));
            self::assertSame($failure, $e);
            self::assertFalse($breaker->isOpen(), get_class($failure) . ' opened the breaker');
        }

        self::assertSame('reached', $breaker->call(static fn (): string => 'reached'));
    }

    public function testGuardRefusesOnlyWhenOpen(): void
    {
        $breaker = CircuitBreaker::forServer(self::server('guard'));
        $breaker->guard();
        self::assertFalse($breaker->isOpen());

        $breaker->recordFailure(new TransportException('connection refused'));

        $this->expectException(CircuitOpenException::class);
        $breaker->guard();
    }
}
