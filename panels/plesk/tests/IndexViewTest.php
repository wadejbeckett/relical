<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeZone;
use Noiz\Relical\Report;
use Noiz\Relical\Status;
use PHPUnit\Framework\TestCase;

/**
 * The administrator's main page (views/scripts/index/index.phtml) rendered
 * with what IndexController::indexAction hands it, built from the contract
 * fixtures: the critical banner and the Archive column.
 */
final class IndexViewTest extends TestCase
{
    /** @param array<string, mixed> $report Report::fromCli() */
    private static function render(array $report, array $rows): string
    {
        foreach ($rows as &$row) {
            $row += ['stored' => Status::bytes($row['stored_bytes']), 'backup_url' => '', 'adopt_url' => ''];
        }
        unset($row);
        $view = (object) [
            'headline' => ['last_success' => '', 'failed' => null, 'skipped' => null, 'last_failure' => ''],
            'form' => '<form></form>',
            'publicKey' => ['key' => 'ssh-ed25519 AAAA relical', 'error' => ''],
            'destination' => null,
            'configDestination' => '',
            'connectionUrl' => '/c',
            'probeUrl' => '/p',
            'backupUrl' => '/b',
            'logUrl' => '/l',
            'status' => ['rows' => $rows, 'error' => ''],
            'report' => $report,
        ];
        $file = __DIR__ . '/../plib/views/scripts/index/index.phtml';
        $render = function () use ($file): void {
            include $file;
        };
        ob_start();
        try {
            \Closure::bind($render, $view, null)();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    private static function contractReport(): array
    {
        return Report::fromCli(0, (string) file_get_contents(__DIR__ . '/fixtures/contract/report.json'), '');
    }

    public function testTheBannerShowsEveryCriticalEntry(): void
    {
        $report = self::contractReport();
        $html = self::render($report, Status::rows([], new DateTimeZone('UTC'), $report['archives']));

        self::assertStringContainsString('class="relical-critical"', $html);
        self::assertStringContainsString('example.test: integrity alarm al3f9c2e17b4d5 raised 2026-11-06T04:00:00Z: 3 contents failed read-back', $html);
        self::assertStringContainsString('twin.example.test: archives a0c1d2e3f4a5b6c7d and a0c2d3e4f5a6b7c8e carry the same binding', $html);
        self::assertLessThan(strpos($html, 'Settings</h3>'), strpos($html, 'class="relical-critical"'), 'the banner is at the top of the page');
    }

    public function testNoBannerWithoutCriticalEntries(): void
    {
        $report = Report::fromCli(0, (string) file_get_contents(__DIR__ . '/fixtures/report.json'), '');
        $html = self::render($report, []);

        self::assertStringNotContainsString('class="relical-critical"', $html);
    }

    public function testNoBannerWhenThereIsNoReport(): void
    {
        $html = self::render(Report::fromCli(2, '', 'unknown command report'), []);

        self::assertStringNotContainsString('class="relical-critical"', $html);
    }

    public function testTheBannerEscapesItsText(): void
    {
        $report = Report::fromCli(0, (string) json_encode(['critical' => ['<b>a.test</b> lost mail']]), '');
        $html = self::render($report, []);

        self::assertStringContainsString('&lt;b&gt;a.test&lt;/b&gt; lost mail', $html);
        self::assertStringNotContainsString('<b>a.test</b>', $html);
    }

    public function testTheArchiveColumn(): void
    {
        $report = self::contractReport();
        $html = self::render($report, Status::rows([], new DateTimeZone('UTC'), $report['archives']));

        self::assertStringContainsString('<th>Archive</th>', $html);
        self::assertMatchesRegularExpression('#<td>example\.test</td>.*?2 domains: 1 active, 1 frozen, 1 behind#s', $html);
        self::assertMatchesRegularExpression('#<td>twin\.example\.test</td>.*?1 domain: <span class="relical-error">1 blocked</span>, <span class="relical-error">1 failed</span>#s', $html);
        self::assertStringContainsString('twin.example.test: archives a0c1d2e3f4a5b6c7d and a0c2d3e4f5a6b7c8e carry the same binding; nothing is archived until an administrator resolves it', $html);
    }

    public function testAHeldArchivesWarningIsInItsArchiveCell(): void
    {
        $report = self::contractReport();
        $html = self::render($report, Status::rows([], new DateTimeZone('UTC'), $report['archives']));

        self::assertMatchesRegularExpression(
            '#<td>old\.example\.test</td>(?:(?!</tr>).)*<span class="relical-muted">old\.example\.test: held since 2025-10-20T02:00:00Z \(off\); purge due since 2026-10-20T02:00:00Z</span>#s',
            $html,
        );
    }

    public function testAFailedKeyEscrowIsShownWithItsErrorAndTime(): void
    {
        $state = Status::parse((string) json_encode([
            '_server' => ['escrow' => ['escrow' => ['ok' => false, 'time' => '2026-11-06T05:30:00Z', 'error' => 'upload refused']]],
        ]));
        $html = self::render(self::contractReport(), Status::rows($state, new DateTimeZone('UTC')));

        self::assertMatchesRegularExpression(
            '#<td>Plesk configuration</td>(?:(?!</tr>).)*<span class="relical-error">key escrow failed: upload refused \(2026-11-06 05:30\)</span>#s',
            $html,
        );
        self::assertStringNotContainsString('key escrow OK', $html);
    }

    public function testUnreadableArchiveEntriesAreCounted(): void
    {
        $report = Report::fromCli(0, (string) json_encode(['archives' => [
            ['domain' => 'a.test', 'subscription' => 'a.test', 'state' => 'active', 'ok' => true],
            ['domain' => 'b.test', 'state' => 'active', 'ok' => true],
            ['domain' => 'c.test', 'subscription' => 'c.test', 'state' => 'active', 'ok' => 'yes'],
        ]]), '');

        self::assertStringContainsString('2 archive entries of the report could not be read.', self::render($report, []));

        $one = Report::fromCli(0, (string) json_encode(['archives' => [['domain' => 'b.test', 'state' => 'active', 'ok' => true]]]), '');
        self::assertStringContainsString('1 archive entry of the report could not be read.', self::render($one, []));

        self::assertStringNotContainsString('could not be read', self::render(self::contractReport(), []));
    }

    public function testUnknownReportPartsAreNamed(): void
    {
        $report = Report::fromCli(0, (string) json_encode(['rows' => [], 'quarantine' => []]), '');
        $html = self::render($report, []);

        self::assertStringContainsString('quarantine', $html);
    }
}
