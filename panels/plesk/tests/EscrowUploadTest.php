<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\EscrowUpload;
use PHPUnit\Framework\TestCase;

/** "Upload now" of the key escrow on the settings page (IndexController::escrowAction). */
final class EscrowUploadTest extends TestCase
{
    /** @return array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} */
    private static function result(int $code, ?array $data, string $stderr = '', bool $timedOut = false): array
    {
        return ['code' => $code, 'data' => $data, 'stdout' => $data === null ? '' : (string) json_encode($data), 'stderr' => $stderr, 'timed_out' => $timedOut];
    }

    public function testWithoutARecipientNothingIsStarted(): void
    {
        $calls = 0;
        $message = EscrowUpload::now(0, static function () use (&$calls): array {
            $calls++;

            return self::result(0, ['started' => 'systemd']);
        });

        self::assertSame(0, $calls, 'escrow-run.php is not called');
        self::assertSame('error', $message['level']);
        self::assertStringContainsString('add at least one escrow recipient', $message['message']);
    }

    public function testAStartedUploadSaysWhereItsResultShows(): void
    {
        $seen = [];
        $message = EscrowUpload::now(2, static function (string $script, array $args) use (&$seen): array {
            $seen[] = [$script, $args];

            return self::result(0, ['started' => 'systemd']);
        });

        self::assertSame([['escrow-run.php', []]], $seen);
        self::assertSame('info', $message['level']);
        self::assertStringContainsString('has started in the background', $message['message']);
    }

    /** @return iterable<string, array{array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool}, string}> */
    public static function failures(): iterable
    {
        yield 'systemctl refused' => [self::result(1, ['error' => 'escrow-run: systemctl start relical-escrow.service: Unit relical-escrow.service is masked.']), 'Upload now: escrow-run: systemctl start relical-escrow.service: Unit relical-escrow.service is masked.'];
        yield 'the script did not answer' => [self::result(1, null, "PHP Warning: x\nescrow-run.php must run as root\n"), 'Upload now: escrow-run.php must run as root'];
        yield 'the script did not finish' => [self::result(-1, null, '', true), 'Upload now: the server did not finish in time'];
        yield 'an answer that is no start' => [self::result(0, ['ok' => true]), 'Upload now: escrow-run.php did not say the upload started'];
    }

    /**
     * @dataProvider failures
     * @param array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $result
     */
    public function testAFailureToStartIsShownAsAnError(array $result, string $want): void
    {
        $message = EscrowUpload::now(1, static fn (): array => $result);

        self::assertSame(['level' => 'error', 'message' => $want], $message);
    }
}
