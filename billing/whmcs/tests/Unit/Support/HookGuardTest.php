<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Support\RecordedDifferences;
use WHMCS\Module\Server\Relical\Support\HookGuard;

final class HookGuardTest extends TestCase
{
    private RecordedDifferences $differences;

    protected function setUp(): void
    {
        ActivityLog::reset();
        $this->differences = new RecordedDifferences();
    }

    private function guard(?\Throwable $recorderFails = null, ?\Closure $log = null): HookGuard
    {
        if ($recorderFails !== null) {
            $this->differences = new RecordedDifferences($recorderFails);
        }

        return new HookGuard($this->differences, $log);
    }

    public function testBodyResultIsReturnedAndNothingIsLogged(): void
    {
        $guard = $this->guard();

        self::assertSame('<p>panel</p>', $guard->run('ClientAreaProductDetailsOutput', static fn (): string => '<p>panel</p>', ''));
        self::assertSame([], ActivityLog::entries());
        self::assertSame([], $this->differences->recorded);
    }

    public function testAnExceptionInTheBodyIsCaughtLoggedAndRecorded(): void
    {
        $guard = $this->guard();

        $answer = $guard->run(
            'InvoiceCreation',
            static function (): never {
                throw new \RuntimeException('the ledger could not be read');
            },
            null,
            201
        );

        self::assertNull($answer);

        $messages = ActivityLog::messages();
        self::assertCount(1, $messages);
        self::assertStringContainsString('Relical for WHMCS', $messages[0]);
        self::assertStringContainsString('InvoiceCreation', $messages[0]);
        self::assertStringContainsString('RuntimeException', $messages[0]);
        self::assertStringContainsString('the ledger could not be read', $messages[0]);

        self::assertCount(1, $this->differences->recorded);
        self::assertSame(HookGuard::DIFFERENCE_GROUP, $this->differences->recorded[0]['group']);
        self::assertSame(14, HookGuard::DIFFERENCE_GROUP);
        self::assertSame(HookGuard::DIFFERENCE_KIND, $this->differences->recorded[0]['kind']);
        self::assertSame(201, $this->differences->recorded[0]['addonId']);
        self::assertStringContainsString('InvoiceCreation', $this->differences->recorded[0]['detail']);
        self::assertStringContainsString('RuntimeException: the ledger could not be read', $this->differences->recorded[0]['detail']);
    }

    public function testAnErrorIsCaughtAndTheFallbackReturned(): void
    {
        $guard = $this->guard();

        $answer = $guard->run('ClientAreaProductDetailsOutput', static function (): never {
            throw new \TypeError('an argument of the wrong type');
        }, '');

        self::assertSame('', $answer);
        self::assertCount(1, $this->differences->recorded);
        self::assertStringContainsString('TypeError', $this->differences->recorded[0]['detail']);
    }

    public function testAFailingRecorderIsLoggedAndNotRethrown(): void
    {
        $guard = $this->guard(new \RuntimeException('database gone'));

        $answer = $guard->run('DailyCronJob', static function (): never {
            throw new \LogicException('first fault');
        }, 'fallback');

        self::assertSame('fallback', $answer);
        $log = implode("\n", ActivityLog::messages());
        self::assertStringContainsString('first fault', $log);
        self::assertStringContainsString('database gone', $log);
    }

    public function testAFailingLogIsNotRethrownAndTheDifferenceIsStillRecorded(): void
    {
        $guard = $this->guard(null, static function (string $message): void {
            throw new \RuntimeException('activity log unavailable');
        });

        $answer = $guard->run('AfterCronJob', static function (): never {
            throw new \RuntimeException('converger fault');
        });

        self::assertNull($answer);
        self::assertCount(1, $this->differences->recorded);
        self::assertStringContainsString('converger fault', $this->differences->recorded[0]['detail']);
    }

    public function testTheMessageIsOneLineAndBounded(): void
    {
        $guard = $this->guard();

        $guard->run('PreCronJob', static function (): never {
            throw new \RuntimeException("line one\nline two\r\n" . str_repeat('é', 2000));
        });

        $message = ActivityLog::messages()[0];
        self::assertStringNotContainsString("\n", $message);
        self::assertStringNotContainsString("\r", $message);
        self::assertStringContainsString('line one line two', $message);
        self::assertTrue(mb_check_encoding($message, 'UTF-8'));
        self::assertTrue(mb_check_encoding($this->differences->recorded[0]['detail'], 'UTF-8'));

        // The fault's own text is cut at 500 characters and marked.
        $kept = 'line one line two ' . str_repeat('é', 500 - 18) . '…';
        self::assertSame(500, HookGuard::MAX_MESSAGE_CHARS);
        self::assertStringContainsString('RuntimeException: ' . $kept . ' (HookGuardTest.php:', $message);
        self::assertStringContainsString('RuntimeException: ' . $kept . ' (HookGuardTest.php:', $this->differences->recorded[0]['detail']);
    }

    public function testAMessageThatIsNotUtf8IsMadeValidAndBounded(): void
    {
        $guard = $this->guard();

        $guard->run('PreCronJob', static function (): never {
            throw new \RuntimeException('raw ' . str_repeat("\xC3", 3000));
        });

        $message = ActivityLog::messages()[0];
        $detail = $this->differences->recorded[0]['detail'];
        $kept = 'raw ' . str_repeat('?', 496) . '…';
        foreach ([$message, $detail] as $text) {
            self::assertTrue(mb_check_encoding($text, 'UTF-8'));
            self::assertStringContainsString('RuntimeException: ' . $kept . ' (HookGuardTest.php:', $text);
            self::assertLessThan(500 + 200, mb_strlen($text));
        }
    }

    public function testTheBodyRunsOnce(): void
    {
        $guard = $this->guard();
        $runs = 0;

        $guard->run('InvoiceCreation', static function () use (&$runs): never {
            $runs++;
            throw new \RuntimeException('fault');
        });

        self::assertSame(1, $runs);
    }
}
