<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeZone;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\Report;
use Noiz\Relical\Settings;
use Noiz\Relical\Status;
use PHPUnit\Framework\TestCase;

/**
 * The 0.3.0 settings page (views/scripts/index/settings.phtml, the action
 * index/settings since 0.4.0, unchanged) rendered with what
 * IndexController::settingsAction hands it, built from the contract
 * fixtures: the critical banner and the Archive column.
 */
final class IndexViewTest extends TestCase
{
    /** @param array<string, mixed> $report Report::fromCli() */
    private static function render(array $report, array $rows, ?array $archiveDefaults = null, ?array $escrow = null, int $recipients = 1): string
    {
        foreach ($rows as &$row) {
            $row += ['stored' => Status::bytes($row['stored_bytes']), 'backup_url' => '', 'adopt_url' => ''];
        }
        unset($row);
        $view = (object) [
            'headline' => ['last_success' => '', 'failed' => null, 'skipped' => null, 'last_failure' => ''],
            'settingsForm' => '<form></form>',
            'form' => '<form id="posted"></form>',
            'publicKey' => ['key' => 'ssh-ed25519 AAAA relical', 'error' => ''],
            'destination' => null,
            'configDestination' => '',
            'connectionUrl' => '/c',
            'probeUrl' => '/p',
            'backupUrl' => '/b',
            'logUrl' => '/l',
            'status' => ['rows' => $rows, 'error' => ''],
            'report' => $report,
            'archiveForm' => '<form id="archive"></form>',
            'archiveDefaults' => $archiveDefaults ?? self::defaults()->withoutOwnSettings(),
            'escrow' => $escrow ?? ['last_verified' => null, 'last' => null],
            'escrowRecipients' => $recipients,
            'escrowUrl' => '/e',
        ];
        $file = __DIR__ . '/../plib/views/scripts/index/settings.phtml';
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

    private static function defaults(array $set = []): EffectiveSettings
    {
        return EffectiveSettings::fromSettings(new Settings(static fn (string $name, ?string $default): ?string => $set[$name] ?? $default));
    }

    public function testTheEmailArchivingSectionFollowsTheSettingsAndSaysWhatIsInForce(): void
    {
        $html = self::render(Report::fromCli(2, '', 'no report'), []);

        self::assertStringContainsString('Email archiving</h3>', $html);
        self::assertStringContainsString('<form id="archive"></form>', $html);
        // `form` is the form Plesk reads a POST's field errors from; the page shows both forms by their own names.
        self::assertStringNotContainsString('<form id="posted"></form>', $html);
        self::assertLessThan(strpos($html, 'Email archiving</h3>'), strpos($html, '<form></form>'), 'after the main settings form');
        self::assertLessThan(strpos($html, 'Storage Box access'), strpos($html, '<form id="archive"></form>'));
        self::assertMatchesRegularExpression('/archives mail every 24 hours\s+and leaves the mail in the mailboxes\./', $html);

        $html = self::render(Report::fromCli(2, '', 'no report'), [], self::defaults([
            'archive_interval_hours' => '6', 'archive_mode' => 'copy-delete', 'archive_age_days' => '400',
        ])->withoutOwnSettings());
        self::assertMatchesRegularExpression('/every 6 hours\s+and removes mail older than 400 days from the mailboxes once it is archived, except flagged messages\./', $html);

        $html = self::render(Report::fromCli(2, '', 'no report'), [], self::defaults([
            'archive_mode' => 'copy-delete', 'archive_keep_flagged' => '0',
        ])->withoutOwnSettings());
        self::assertStringContainsString('older than 365 days from the mailboxes once it is archived.', $html);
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
    // ----- the key escrow -----

    public function testTheKeyEscrowShowsTheLastVerifiedUploadAndOffersUploadNow(): void
    {
        $escrow = [
            'last_verified' => ['time' => '2026-11-06 05:30', 'name' => 'relical-keys-host.example.test-20261106T053012Z.tar.age'],
            'last' => ['ok' => true, 'time' => '2026-11-06 05:30', 'error' => '', 'note' => '21 files, 2 recipients, verified; rotated 1'],
        ];
        $html = self::render(Report::fromCli(2, '', 'no report'), [], null, $escrow, 2);

        self::assertStringContainsString('Key escrow</h4>', $html);
        self::assertLessThan(strpos($html, 'Key escrow</h4>'), strpos($html, '<form id="archive"></form>'), 'below the email archiving form');
        self::assertLessThan(strpos($html, 'Storage Box access'), strpos($html, 'Key escrow</h4>'));
        self::assertMatchesRegularExpression('#Last verified upload</td><td class="relical-ok">2026-11-06 05:30 \(relical-keys-host\.example\.test-20261106T053012Z\.tar\.age\)</td>#', $html);
        self::assertMatchesRegularExpression('#Last run</td><td class="relical-ok">2026-11-06 05:30: 21 files, 2 recipients, verified; rotated 1</td>#', $html);
        self::assertStringContainsString('<tr><td>Recipients</td><td>2 public keys</td></tr>', $html);
        self::assertStringContainsString('<a class="relical-button" href="/e">Upload now</a>', $html);
        self::assertStringNotContainsString('relical-error', substr($html, (int) strpos($html, 'Key escrow</h4>'), (int) strpos($html, 'Storage Box access') - (int) strpos($html, 'Key escrow</h4>')));
    }

    public function testAFailedEscrowRunShowsItsErrorBesideTheLastVerifiedUpload(): void
    {
        $escrow = [
            'last_verified' => ['time' => '2026-11-06 05:30', 'name' => ''],
            'last' => ['ok' => false, 'time' => '2026-11-07 05:30', 'error' => 'the escrow destination: <refused> & gone', 'note' => ''],
        ];
        $html = self::render(Report::fromCli(2, '', 'no report'), [], null, $escrow);

        self::assertMatchesRegularExpression('#Last verified upload</td><td class="relical-ok">2026-11-06 05:30</td>#', $html);
        self::assertStringContainsString('<td class="relical-error">2026-11-07 05:30: failed: the escrow destination: &lt;refused&gt; &amp; gone</td>', $html);
        self::assertStringContainsString('href="/e">Upload now</a>', $html);
    }

    public function testWithoutARecipientThereIsNothingToUpload(): void
    {
        $html = self::render(Report::fromCli(2, '', 'no report'), [], null, null, 0);

        self::assertStringContainsString('Key escrow</h4>', $html);
        self::assertStringContainsString('Key escrow is not configured', $html);
        self::assertStringNotContainsString('Upload now', $html);
        self::assertStringNotContainsString('Last verified upload', $html);

        $html = self::render(Report::fromCli(2, '', 'no report'), [], null, null, 1);
        self::assertMatchesRegularExpression('#Last verified upload</td><td class="relical-error">none yet</td>#', $html);
        self::assertStringContainsString('Upload now', $html);
    }
}
