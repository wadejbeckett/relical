<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\Command;
use Noiz\Relical\Paths;
use Noiz\Relical\Process;
use Noiz\Relical\RootArgs;
use Noiz\Relical\Units;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CommandTest extends TestCase
{
    private const PREFIX = ['/usr/local/lib/relical/relical', '-config', '/etc/relical/config.json'];

    /** A job's runs and keep as next-runs takes them (contract 0.4.0, slice 3). */
    private const NR_RUNS = '{"every": "daily", "hours": 0, "minute": 0, "at": "01:00", "weekday": "", "month_day": ""}';
    private const NR_KEEP = '{"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "yearly": 0, "last": 0, "everything": false}';

    /** The resolved root command, quoted as the detached command quotes it. */
    private static function utility(): string
    {
        return implode(' ', array_map([Command::class, 'shellQuote'], Paths::rootCommand()));
    }

    /**
     * @param list<string> $existing
     * @return callable(string): bool
     */
    private static function existing(array $existing): callable
    {
        return static fn (string $path): bool => in_array($path, $existing, true);
    }

    public function testTheProductRootPrefersProductRootD(): void
    {
        self::assertSame('/opt/psa', Paths::productRootOf('/opt/psa', self::existing(['/opt/psa/admin/sbin/mod_wrapper', '/usr/local/psa/admin/sbin/mod_wrapper'])));
        self::assertSame('/usr/local/psa', Paths::productRootOf('/usr/local/psa/', self::existing(['/usr/local/psa/admin/sbin/mod_wrapper', '/opt/psa/admin/sbin/mod_wrapper'])));
        self::assertSame('/srv/psa', Paths::productRootOf('/srv/psa', self::existing(['/srv/psa/admin/sbin/mod_wrapper'])));
    }

    public function testTheProductRootFallsBackToTheKnownRoots(): void
    {
        self::assertSame('/usr/local/psa', Paths::productRootOf('/srv/psa', self::existing(['/usr/local/psa/admin/sbin/mod_wrapper'])));
        self::assertSame('/usr/local/psa', Paths::productRootOf(null, self::existing(['/usr/local/psa/admin/sbin/mod_wrapper'])));
        self::assertSame('/opt/psa', Paths::productRootOf(null, self::existing([])));
    }

    public function testTheProductRootIgnoresAnOddProductRootD(): void
    {
        $seen = [];
        $exists = static function (string $path) use (&$seen): bool {
            $seen[] = $path;
            return true;
        };
        foreach (['/opt/psa; id', 'opt/psa', '/opt/$(id)', "/opt/psa\n", '/opt/../tmp/x', ''] as $root) {
            $seen = [];
            self::assertSame('/opt/psa', Paths::productRootOf($root, $exists), var_export($root, true));
            self::assertSame(['/opt/psa/admin/sbin/mod_wrapper'], $seen, 'the odd root was never even checked');
        }
    }

    public function testRootScriptsRunThroughThePleskModWrapperLink(): void
    {
        self::assertSame(['/opt/psa/admin/bin/modules/relical/relical-root'], Paths::rootCommand('/opt/psa'));
        self::assertSame('/usr/local/psa/admin/sbin/modules/relical/relical-root', Paths::rootScript('/usr/local/psa'));
        self::assertSame(['/opt/psa/admin/sbin/modules/relical/relical-root', 'inventory.php'], Paths::inventoryCommand('/opt/psa'));
    }

    public function testTheRootEntryPointAllowsExactlyTheRootScripts(): void
    {
        $sbin = (string) file_get_contents(__DIR__ . '/../sbin/relical-root');
        self::assertSame(1, preg_match('/case "\$script" in\n(.*?)\)\n/s', $sbin, $m));
        $allowed = preg_split('/[|\\\\\s]+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY);
        $expected = array_merge(Command::SCRIPTS, ['inventory.php', 'post-install.php', 'pre-uninstall.php', 'notify.php']);
        sort($allowed);
        sort($expected);
        self::assertSame($expected, $allowed);
        foreach ($expected as $script) {
            self::assertFileExists(__DIR__ . '/../plib/scripts/' . $script);
        }
        self::assertTrue(is_executable(__DIR__ . '/../sbin/relical-root'), 'sbin/relical-root must be executable');
    }

    public function testTheRootEntryPointStartsPhpWithAnEmptyEnvironment(): void
    {
        $sbin = (string) file_get_contents(__DIR__ . '/../sbin/relical-root');
        $code = array_values(array_filter(
            array_map('trim', explode("\n", $sbin)),
            static fn (string $line): bool => $line !== '' && $line[0] !== '#'
        ));

        self::assertSame(
            'exec env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin LANG=C.UTF-8 "$php" -dauto_prepend_file=sdk.php "$file" "$@"',
            end($code),
            'PHPRC, PHP_INI_SCAN_DIR and the rest of the caller\'s environment must not reach PHP as root'
        );
        self::assertSame(1, preg_match_all('/^\s*exec\b/m', $sbin), 'one exec only');
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function hookArguments(): iterable
    {
        yield 'inventory' => ['inventory.php', [], true];
        yield 'inventory with an argument' => ['inventory.php', ['--subscription'], false];
        yield 'pre-uninstall' => ['pre-uninstall.php', [], true];
        yield 'pre-uninstall with an argument' => ['pre-uninstall.php', ['x'], false];
        yield 'post-install' => ['post-install.php', [], true];
        yield 'post-install upgrade' => ['post-install.php', ['upgrade'], true];
        yield 'post-install upgrade version' => ['post-install.php', ['upgrade', '0.2.0'], true];
        yield 'post-install upgrade version release' => ['post-install.php', ['upgrade', '0.2.0', '1'], true];
        yield 'post-install upgrade dashed version' => ['post-install.php', ['upgrade', '0.2.0-1'], true];
        yield 'post-install something else' => ['post-install.php', ['install'], false];
        yield 'post-install upgrade an option' => ['post-install.php', ['upgrade', '--x'], false];
        yield 'post-install upgrade too many' => ['post-install.php', ['upgrade', '1', '2', '3'], false];
        yield 'post-install upgrade with a space' => ['post-install.php', ['upgrade', '1 2'], false];
        yield 'not a hook' => ['cli.php', [], false];
    }

    /**
     * @dataProvider hookArguments
     * @param list<string> $args
     */
    public function testHooksRefuseExtraArguments(string $script, array $args, bool $ok): void
    {
        if (!$ok) {
            $this->expectException(InvalidArgumentException::class);
        }
        self::assertSame($args, Command::hookArgs($script, $args));
    }

    public function testRunEverythingNowStartsTheNightlyUnit(): void
    {
        self::assertSame(
            ['mode' => 'systemd', 'argv' => ['/usr/bin/systemctl', 'start', '--no-block', 'relical-backup.service']],
            Command::runAll('/usr/bin/systemctl')
        );
        $detached = Command::runAll(null);
        self::assertSame('detached', $detached['mode']);
        self::assertSame(['/usr/local/lib/relical/relical', '-config', '/etc/relical/config.json', 'backup', '--all'], $detached['argv']);
        self::assertSame(
            "'/usr/local/lib/relical/relical' '-config' '/etc/relical/config.json' 'backup' '--all' < /dev/null > /dev/null 2>&1 &",
            Command::background($detached['argv'])
        );
    }

    public function testRunNowStartsTheJobInItsOwnTransientUnitLikeTheNightlyRun(): void
    {
        $core = ['/usr/local/lib/relical/relical', '-config', '/etc/relical/config.json', 'backup', '--job', 'j1'];
        self::assertSame([
            'mode' => 'systemd',
            'unit' => 'relical-job-j1.service',
            'reset' => ['/usr/bin/systemctl', 'reset-failed', 'relical-job-j1.service'],
            'argv' => array_merge([
                '/usr/bin/systemd-run',
                '--unit=relical-job-j1.service',
                '--description=Relical backup job j1',
                '--no-block',
                '--property=Type=oneshot',
                '--property=Nice=19',
                '--property=IOSchedulingClass=idle',
                '--property=TimeoutStartSec=infinity',
                '--property=TimeoutStopSec=15min',
                '--property=SuccessExitStatus=4',
                '--property=OnFailure=relical-notify@relical-job-j1.service.service',
            ], $core),
        ], Command::jobRun('/usr/bin/systemctl', '/usr/bin/systemd-run', 'j1'));

        // Without systemd (or without systemd-run): the core detached, its
        // stderr in the job's start log.
        foreach ([[null, null], ['/usr/bin/systemctl', null], [null, '/usr/bin/systemd-run']] as [$systemctl, $run]) {
            self::assertSame(
                ['mode' => 'detached', 'unit' => '', 'reset' => [], 'argv' => $core],
                Command::jobRun($systemctl, $run, 'j1')
            );
        }
        self::assertSame('/var/lib/relical/job-run-j1.log', Paths::jobRunLog('j1'));
        self::assertSame(
            "'/usr/local/lib/relical/relical' '-config' '/etc/relical/config.json' 'backup' '--job' 'j1' < /dev/null > /dev/null 2> '/var/lib/relical/job-run-j1.log' &",
            Command::backgroundLogged($core, Paths::jobRunLog('j1'))
        );

        // Never the nightly unit, and only a job id.
        self::assertNotContains(Units::BACKUP_SERVICE, Command::jobRun('/usr/bin/systemctl', '/usr/bin/systemd-run', 'j1')['argv']);
        foreach (['', '--all', 'J1', "j1'; id", 'j' . str_repeat('a', 32)] as $bad) {
            try {
                Command::jobRun('/usr/bin/systemctl', '/usr/bin/systemd-run', $bad);
                self::fail($bad . ' was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testTheRunNowScriptChecksItsArgumentsBeforeRootAndReportsARefusedStart(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/job-run.php');
        $args = strpos($source, "Command::scriptArgs('job-run.php', array_slice(\$argv, 1))");
        $root = strpos($source, "ScriptIO::requireRoot('job-run.php')");
        self::assertNotFalse($args);
        self::assertNotFalse($root);
        self::assertLessThan($root, $args);
        self::assertStringNotContainsString('RootArgs::decode', $source);
        self::assertStringContainsString('Command::jobRun(', $source);
        self::assertStringContainsString("Command::startFailure(Process::capture(\$plan['argv'], Command::START_TIMEOUT), \$plan['unit'], 'systemd-run')", $source);
        self::assertStringContainsString("Command::backgroundLogged(\$plan['argv'], Paths::jobRunLog(\$id))", $source);
        self::assertStringNotContainsString('BACKUP_SERVICE', $source);
        self::assertStringNotContainsString('relical-backup', $source);
        self::assertSame(['j1'], Command::scriptArgs('job-run.php', ['j1']));

        // Refused as the panel user, before anything runs.
        $result = Process::capture([PHP_BINARY, __DIR__ . '/../plib/scripts/job-run.php', '--all'], 10);
        self::assertSame(2, $result['code']);
        self::assertStringContainsString('job-run.php takes <job id>', $result['stdout'] . $result['stderr']);
    }

    public function testUploadNowStartsTheDailyEscrowUnit(): void
    {
        self::assertSame(
            ['mode' => 'systemd', 'argv' => ['/usr/bin/systemctl', 'start', '--no-block', 'relical-escrow.service']],
            Command::escrowRun('/usr/bin/systemctl')
        );
        $detached = Command::escrowRun(null);
        self::assertSame('detached', $detached['mode']);
        // The upload itself, never a dry run, with the server's configuration.
        self::assertSame(['/usr/local/lib/relical/relical', '-config', '/etc/relical/config.json', 'escrow'], $detached['argv']);
        self::assertContains('escrow-run.php', Command::SCRIPTS);
        self::assertSame([], Command::scriptArgs('escrow-run.php', []));
    }

    public function testAFailedSystemctlStartIsAnError(): void
    {
        $ok = ['code' => 0, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        self::assertNull(Command::startFailure($ok, 'relical-escrow.service'));
        self::assertSame(
            'systemctl start relical-escrow.service: Unit relical-escrow.service is masked.',
            Command::startFailure(['code' => 1, 'stderr' => "\nUnit relical-escrow.service is masked.\n \n"] + $ok, 'relical-escrow.service')
        );
        self::assertSame('systemctl start relical-backup.service: exit 5', Command::startFailure(['code' => 5] + $ok, 'relical-backup.service'));
        self::assertSame(
            'systemd-run relical-job-j1.service: Unit relical-job-j1.service was already loaded or has a fragment file.',
            Command::startFailure(['code' => 1, 'stderr' => "Failed to start transient service unit: Unit relical-job-j1.service was already loaded or has a fragment file.\n"] + $ok, 'relical-job-j1.service', 'systemd-run'),
            'the job\'s transient unit names the tool that refused it'
        );
        // Stopped after its time: code -1, and no answer to rely on.
        self::assertSame(
            'systemctl start relical-escrow.service: no answer within 30 seconds',
            Command::startFailure(['code' => -1, 'timed_out' => true] + $ok, 'relical-escrow.service')
        );
        self::assertSame(
            'systemctl start relical-escrow.service: no answer within 30 seconds',
            Command::startFailure(['code' => 0, 'timed_out' => true] + $ok, 'relical-escrow.service'),
            'a timed out start is never a started one'
        );
        foreach (['escrow-run.php' => 'Units::ESCROW_SERVICE', 'run-all.php' => 'Units::BACKUP_SERVICE'] as $script => $unit) {
            $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/' . $script);
            self::assertStringContainsString('Command::startFailure(Process::capture($plan[\'argv\'], Command::START_TIMEOUT), ' . $unit . ')', $source, $script);
        }
    }

    public function testTheUploadNowScriptChecksItsArgumentsBeforeItNeedsRoot(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/escrow-run.php');
        $args = strpos($source, "Command::scriptArgs('escrow-run.php', array_slice(\$argv, 1))");
        $root = strpos($source, "ScriptIO::requireRoot('escrow-run.php')");
        self::assertNotFalse($args);
        self::assertNotFalse($root);
        self::assertLessThan($root, $args);
        self::assertStringContainsString('Command::escrowRun(', $source);
        self::assertStringNotContainsString('RootArgs::decode', $source);

        // Refused as the panel user, before anything runs.
        $result = Process::capture([PHP_BINARY, __DIR__ . '/../plib/scripts/escrow-run.php', '--dry-run'], 10);
        self::assertSame(2, $result['code']);
        self::assertStringContainsString('takes no arguments', $result['stdout'] . $result['stderr']);
    }

    public function testTheRootEntryPointRefusesOtherScripts(): void
    {
        foreach (['', 'zz.php', '../scripts/cli.php', 'cli.php/../x', '-x'] as $script) {
            $result = Process::capture(['/bin/sh', __DIR__ . '/../sbin/relical-root', $script], 5);
            self::assertSame(2, $result['code'], $script);
            self::assertStringContainsString('is not allowed', $result['stderr'], $script);
        }
    }

    /** @param list<string> $args */
    private static function argv(array $args): array
    {
        return Command::parse($args)->argv();
    }

    /** @return iterable<string, array{0: list<string>, 1: list<string>}> */
    public static function allowed(): iterable
    {
        yield 'backup one' => [['backup', '--subscription', 'example.test'], ['backup', '--subscription', 'example.test']];
        yield 'backup all' => [['backup', '--all'], ['backup', '--all']];
        yield 'backup unit' => [['backup', '--subscription', 'example.test', '--unit', 'db'], ['backup', '--subscription', 'example.test', '--unit', 'db']];
        yield 'backup all without forget' => [['backup', '--all', '--no-forget'], ['backup', '--all', '--no-forget']];
        yield 'backup all one unit without forget' => [['backup', '--no-forget', '--unit', 'files', '--all'], ['backup', '--all', '--unit', 'files', '--no-forget']];
        yield 'backup all one unit' => [['backup', '--all', '--unit', 'mail'], ['backup', '--all', '--unit', 'mail']];
        yield 'backup panel config' => [['backup', '--subscription', '_server', '--unit', 'panel-config'], ['backup', '--subscription', '_server', '--unit', 'panel-config']];
        yield 'backup a job' => [['backup', '--job', 'j1'], ['backup', '--job', 'j1']];
        yield 'backup a job with a long id' => [['backup', '--job', 'jweb-backup-2'], ['backup', '--job', 'jweb-backup-2']];
        yield 'backup a job without forget' => [['backup', '--no-forget', '--job', 'j1'], ['backup', '--job', 'j1', '--no-forget']];
        yield 'backup the due jobs' => [['backup', '--due'], ['backup', '--due']];
        yield 'forget a job' => [['forget', '--job', 'j1'], ['forget', '--job', 'j1']];
        yield 'snapshots of a job' => [['snapshots', '--job', 'j1', '--subscription', 'example.test', '--unit', 'files'], ['snapshots', '--subscription', 'example.test', '--unit', 'files', '--job', 'j1']];
        yield 'snapshots of a job, every unit' => [['snapshots', '--subscription', 'example.test', '--job', 'j1'], ['snapshots', '--subscription', 'example.test', '--job', 'j1']];
        yield 'ls of a job' => [['ls', '--job', 'j1', '--subscription', 'example.test', '--snapshot', 'abcdef12'], ['ls', '--subscription', 'example.test', '--snapshot', 'abcdef12', '--job', 'j1']];
        yield 'restore files of a job' => [['restore', '--subscription', 'example.test', '--unit', 'files', '--job', 'j1', '--path', 'httpdocs'], ['restore', '--subscription', 'example.test', '--unit', 'files', '--path', 'httpdocs', '--job', 'j1']];
        yield 'restore db of a job' => [['restore', '--job', 'jweb-backup-2', '--subscription', 'example.test', '--unit', 'db', '--database', 'example_wp'], ['restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'example_wp', '--job', 'jweb-backup-2']];
        yield 'restore mail of a job' => [
            ['restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'example.test', '--mailbox', 'info', '--job', 'j1'],
            ['restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'example.test', '--mailbox', 'info', '--job', 'j1'],
        ];
        yield 'snapshots of a subscription\'s panel config of a job' => [['snapshots', '--subscription', 'example.test', '--unit', 'panel-config', '--job', 'j1'], ['snapshots', '--subscription', 'example.test', '--unit', 'panel-config', '--job', 'j1']];
        yield 'restore a subscription\'s panel config of a job' => [
            ['restore', '--subscription', 'example.test', '--unit', 'panel-config', '--job', 'j1', '--snapshot', 'latest'],
            ['restore', '--subscription', 'example.test', '--unit', 'panel-config', '--snapshot', 'latest', '--job', 'j1'],
        ];
        yield 'status of a job' => [['status', '--job', 'j1'], ['status', '--job', 'j1']];
        yield 'forget all' => [['forget', '--all'], ['forget', '--all']];
        yield 'forget one' => [['forget', '--subscription', 'example.test'], ['forget', '--subscription', 'example.test']];
        yield 'check one' => [['check', '--subscription', 'example.test'], ['check', '--subscription', 'example.test']];
        yield 'check subset' =>[['check', '--all', '--read-data-subset', '5%'], ['check', '--all', '--read-data-subset', '5%']];
        yield 'snapshots' => [['snapshots', '--subscription', 'example.test', '--unit', 'files'], ['snapshots', '--subscription', 'example.test', '--unit', 'files']];
        yield 'snapshots server' => [['snapshots', '--subscription', '_server'], ['snapshots', '--subscription', '_server']];
        yield 'ls' => [['ls', '--subscription', 'example.test', '--snapshot', 'abcdef12', '--path', 'httpdocs/wp-content'], ['ls', '--subscription', 'example.test', '--snapshot', 'abcdef12', '--path', 'httpdocs/wp-content']];
        yield 'ls of _server' => [['ls', '--subscription', '_server', '--snapshot', 'abcdef12'], ['ls', '--subscription', '_server', '--snapshot', 'abcdef12']];
        yield 'restore mail' => [
            ['restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'shop.example.test', '--mailbox', 'info', '--snapshot', 'latest', '--folder', 'Restored/Inbox'],
            ['restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'shop.example.test', '--mailbox', 'info', '--snapshot', 'latest', '--folder', 'Restored/Inbox'],
        ];
        yield 'restore files' => [['restore', '--subscription', 'example.test', '--unit', 'files', '--path', '/httpdocs/index.php'], ['restore', '--subscription', 'example.test', '--unit', 'files', '--path', '/httpdocs/index.php']];
        yield 'restore db' => [['restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'example_wp'], ['restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'example_wp']];
        yield 'restore panel config' => [['restore', '--subscription', '_server', '--unit', 'panel-config'], ['restore', '--subscription', '_server', '--unit', 'panel-config']];
        yield 'mailboxes' => [['mailboxes', '--subscription', 'example.test'], ['mailboxes', '--subscription', 'example.test']];
        yield 'adopt' => [['adopt', '--subscription', 'example.test'], ['adopt', '--subscription', 'example.test']];
        yield 'version' => [['version'], ['version']];
        yield 'status' => [['status'], ['status']];
        yield 'report' => [['report'], ['report']];
        yield 'inventory' => [['inventory'], ['inventory']];
        yield 'next runs and what a year keeps' => [
            ['next-runs', '--keep', self::NR_KEEP, '--runs', self::NR_RUNS],
            ['next-runs', '--runs', self::NR_RUNS, '--keep', self::NR_KEEP],
        ];
        yield 'next runs alone' => [['next-runs', '--runs', self::NR_RUNS], ['next-runs', '--runs', self::NR_RUNS]];
        yield 'flags in a canonical order' => [
            ['restore', '--database', 'example_wp', '--unit', 'db', '--subscription', 'example.test'],
            ['restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'example_wp'],
        ];
    }

    /**
     * @dataProvider allowed
     * @param list<string> $args
     * @param list<string> $expected
     */
    public function testAllowedCommandsBuildAPlainArgvArray(array $args, array $expected): void
    {
        self::assertSame(array_merge(self::PREFIX, $expected), self::argv($args));
    }

    /** @return iterable<string, array{0: list<string>}> */
    public static function refused(): iterable
    {
        yield 'mailboxes without a subscription' => [['mailboxes']];
        yield 'mailboxes of the server' => [['mailboxes', '--subscription', '_server']];
        yield 'mailboxes with a unit' => [['mailboxes', '--subscription', 'example.test', '--unit', 'mail']];
        yield 'mailboxes of every subscription' => [['mailboxes', '--all']];
        yield 'no command' => [[]];
        yield 'unknown command' => [['init']];
        yield 'version with a flag' => [['version', '--all']];
        yield 'adopt without a subscription' => [['adopt']];
        yield 'adopt everything' => [['adopt', '--all']];
        yield 'adopt the server' => [['adopt', '--subscription', '_server']];
        yield 'adopt one unit' => [['adopt', '--subscription', 'example.test', '--unit', 'mail']];
        yield 'shell in the command' => [['status;id']];
        yield 'neither target' => [['backup']];
        yield 'both targets' => [['backup', '--all', '--subscription', 'example.test']];
        yield 'unknown flag' => [['backup', '--all', '--config', '/tmp/x.json']];
        yield 'single-dash flag' => [['backup', '-all']];
        yield 'flag with =' => [['backup', '--subscription=example.test']];
        yield 'duplicate flag' => [['snapshots', '--subscription', 'example.test', '--subscription', 'other.example.test']];
        yield 'missing value' => [['snapshots', '--subscription']];
        yield 'flag as value' => [['snapshots', '--subscription', '--unit']];
        yield 'dash value for path' => [['ls', '--subscription', 'example.test', '--snapshot', 'abcdef12', '--path', '-osftp.command=id']];
        yield 'ls of latest' => [['ls', '--subscription', 'example.test', '--snapshot', 'latest']];
        yield 'ls of _server with a path' => [['ls', '--subscription', '_server', '--snapshot', 'abcdef12', '--path', 'httpdocs']];
        yield 'ls of a short id' => [['ls', '--subscription', 'example.test', '--snapshot', 'abcdef1']];
        yield 'ls of an upper-case id' => [['ls', '--subscription', 'example.test', '--snapshot', 'ABCDEF12']];
        yield 'dash value for folder' => [['restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'example.test', '--mailbox', 'info', '--folder', '-x']];
        yield 'dash value for subscription' => [['backup', '--subscription', '-x']];
        yield 'stray positional' => [['status', 'extra']];
        yield 'status takes no flags' => [['status', '--all']];
        yield 'unit on forget' => [['forget', '--all', '--unit', 'mail']];
        yield 'no-forget on one subscription' => [['backup', '--subscription', 'example.test', '--no-forget']];
        yield 'no-forget with a value' => [['backup', '--all', '--no-forget', 'true']];
        yield 'no-forget twice' => [['backup', '--all', '--no-forget', '--no-forget']];
        yield 'no-forget on forget' => [['forget', '--all', '--no-forget']];
        yield 'no-forget on check' => [['check', '--all', '--no-forget']];
        yield 'subset on backup' => [['backup', '--all', '--read-data-subset', '5%']];
        yield 'snapshots needs subscription' => [['snapshots', '--all']];
        yield 'ls needs snapshot' => [['ls', '--subscription', 'example.test']];
        yield 'restore needs unit' => [['restore', '--subscription', 'example.test']];
        yield 'restore mail needs mailbox' => [['restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'example.test']];
        yield 'restore mail needs domain' => [['restore', '--subscription', 'example.test', '--unit', 'mail', '--mailbox', 'info']];
        yield 'restore db needs database' => [['restore', '--subscription', 'example.test', '--unit', 'db']];
        yield 'restore files with database' => [['restore', '--subscription', 'example.test', '--unit', 'files', '--database', 'x']];
        yield 'restore db with path' => [['restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'x', '--path', 'a']];
        yield 'panel config on a subscription' => [['restore', '--subscription', 'example.test', '--unit', 'panel-config']];
        yield 'snapshots of a subscription\'s panel config without a job' => [['snapshots', '--subscription', 'example.test', '--unit', 'panel-config']];
        yield 'backup a subscription\'s panel config' => [['backup', '--subscription', 'example.test', '--unit', 'panel-config']];
        yield 'restore the server\'s panel config of a job' => [['restore', '--subscription', '_server', '--unit', 'panel-config', '--job', 'j1']];
        yield 'mail on _server' => [['restore', '--subscription', '_server', '--unit', 'mail', '--domain', 'example.test', '--mailbox', 'info']];
        yield 'backup files on _server' => [['backup', '--subscription', '_server', '--unit', 'files']];
        yield 'job with all' => [['backup', '--job', 'j1', '--all']];
        yield 'job with a subscription' => [['backup', '--job', 'j1', '--subscription', 'example.test']];
        yield 'job with a unit' => [['backup', '--job', 'j1', '--unit', 'files']];
        yield 'job without forget with all' => [['backup', '--job', 'j1', '--no-forget', '--all']];
        yield 'job without forget given a value' => [['backup', '--job', 'j1', '--no-forget', 'true']];
        yield 'job without a value' => [['backup', '--job']];
        yield 'job id upper case' => [['backup', '--job', 'J1']];
        yield 'job id without the j' => [['backup', '--job', 'x1']];
        yield 'job id of j alone' => [['backup', '--job', 'j']];
        yield 'job id too long' => [['backup', '--job', 'j' . str_repeat('a', 32)]];
        yield 'job id with a colon' => [['backup', '--job', 'j1:x']];
        yield 'job id of a panel task' => [['backup', '--job', 'j20261106T030500Z-3fa8c2']];
        yield 'due with all' => [['backup', '--due', '--all']];
        yield 'due with a subscription' => [['backup', '--due', '--subscription', 'example.test']];
        yield 'due with a unit' => [['backup', '--due', '--unit', 'files']];
        yield 'due with a job' => [['backup', '--due', '--job', 'j1']];
        yield 'due without forget' => [['backup', '--due', '--no-forget']];
        yield 'due given a value' => [['backup', '--due', 'true']];
        yield 'due on forget' => [['forget', '--due']];
        yield 'due on check' => [['check', '--due']];
        yield 'forget a job with all' => [['forget', '--job', 'j1', '--all']];
        yield 'forget a job with a subscription' => [['forget', '--job', 'j1', '--subscription', 'example.test']];
        yield 'forget a job without a value' => [['forget', '--job']];
        yield 'forget a job id upper case' => [['forget', '--job', 'J1']];
        yield 'forget a job id of a panel task' => [['forget', '--job', 'j20261106T030500Z-3fa8c2']];
        yield 'forget a job without forget' => [['forget', '--job', 'j1', '--no-forget']];
        yield 'job on report' => [['report', '--job', 'j1']];
        yield 'job on check' => [['check', '--all', '--job', 'j1']];
        yield 'job on snapshots, upper case' => [['snapshots', '--subscription', 'example.test', '--job', 'J1']];
        yield 'job on ls without a value' => [['ls', '--subscription', 'example.test', '--snapshot', 'abcdef12', '--job']];
        yield 'job on restore, a panel task' => [['restore', '--subscription', 'example.test', '--unit', 'files', '--job', 'j20261106T030500Z-3fa8c2']];
        yield 'job on status, an option' => [['status', '--job', '-j1']];
        yield 'job on status twice' => [['status', '--job', 'j1', '--job', 'j2']];
        yield 'next runs without runs' => [['next-runs']];
        yield 'next runs with keep only' => [['next-runs', '--keep', self::NR_KEEP]];
        yield 'next runs with runs twice' => [['next-runs', '--runs', self::NR_RUNS, '--runs', self::NR_RUNS]];
        yield 'next runs with keep twice' => [['next-runs', '--runs', self::NR_RUNS, '--keep', self::NR_KEEP, '--keep', self::NR_KEEP]];
        yield 'next runs with runs not an object' => [['next-runs', '--runs', '["daily"]']];
        yield 'next runs with runs without a value' => [['next-runs', '--runs']];
        yield 'next runs with another flag' => [['next-runs', '--runs', self::NR_RUNS, '--job', 'j1']];
        yield 'next runs with all' => [['next-runs', '--runs', self::NR_RUNS, '--all']];
        yield 'next runs with a bad keep' => [['next-runs', '--runs', self::NR_RUNS, '--keep', '{"daily": 7}']];
        yield 'runs on another command' => [['report', '--runs', self::NR_RUNS]];
        yield 'keep on another command' => [['backup', '--all', '--keep', self::NR_KEEP]];
    }

    /**
     * @dataProvider refused
     * @param list<string> $args
     */
    public function testRefusedCommands(array $args): void
    {
        $this->expectException(InvalidArgumentException::class);
        Command::parse($args);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: bool}> */
    public static function values(): iterable
    {
        // subscription
        yield ['subscription', 'example.test', true];
        yield ['subscription', 'xn--bcher-kva.example.test', true];
        yield ['subscription', '_server', true];
        yield ['subscription', 'Example.test', false];
        yield ['subscription', '-example.test', false];
        yield ['subscription', '../etc', false];
        yield ['subscription', 'a..b', false];
        yield ['subscription', 'example.test/x', false];
        yield ['subscription', 'example.test;id', false];
        yield ['subscription', '', false];
        yield ['subscription', str_repeat('a', 254), false];
        yield ['subscription', '_other', false];
        yield ['subscription', 'a.', false];
        yield ['subscription', 'a-', false];
        yield ['subscription', 'localhost', false];
        yield ['subscription', 'example-.test', false];
        yield ['subscription', 'Bücher.example.test', false];
        // domain
        yield ['domain', 'shop.example.test', true];
        yield ['domain', '_server', false];
        // snapshot
        yield ['snapshot', 'latest', true];
        yield ['snapshot', 'abcdef12', true];
        yield ['snapshot', str_repeat('a', 64), true];
        yield ['snapshot', 'abcdef1', false];
        yield ['snapshot', str_repeat('a', 65), false];
        yield ['snapshot', 'ABCDEF12', false];
        yield ['snapshot', 'abcdef12 ', false];
        yield ['snapshotId', 'abcdef12', true];
        yield ['snapshotId', str_repeat('a', 64), true];
        yield ['snapshotId', 'latest', false];
        yield ['snapshotId', 'abcdef1', false];
        yield ['snapshotId', 'ABCDEF12', false];
        yield ['snapshot', "abcdef12\n", false];
        // unit
        yield ['unit', 'mail', true];
        yield ['unit', 'panel-config', true];
        yield ['unit', 'all', false];
        // mailbox
        yield ['mailbox', 'info', true];
        yield ['mailbox', 'first.last+tag_1-x', true];
        yield ['mailbox', 'info@example.test', false];
        yield ['mailbox', 'Info', false];
        yield ['mailbox', '../info', false];
        yield ['mailbox', str_repeat('a', 65), false];
        yield ['mailbox', '-x', false];
        yield ['mailbox', '.', false];
        yield ['mailbox', '..', false];
        yield ['mailbox', '.hidden', false];
        // folder
        yield ['folder', 'Restored 2026-10-23', true];
        yield ['folder', 'Archief/Ontvangen', true];
        yield ['folder', 'Überweisungen', true];
        yield ['folder', "Inbox\r\nX", false];
        yield ['folder', "Inbox\0", false];
        yield ['folder', "tab\there", false];
        yield ['folder', "\xff\xfe", false];
        yield ['folder', '', false];
        yield ['folder', '-x', false];
        yield ['folder', '.', false];
        yield ['folder', '..', false];
        yield ['folder', 'a-b', true];
        // path
        yield ['path', 'httpdocs/wp-content', true];
        yield ['path', '/httpdocs/index.php', true];
        yield ['path', 'httpdocs/my file.txt', true];
        yield ['path', '../etc/shadow', false];
        yield ['path', 'httpdocs/../../etc', false];
        yield ['path', 'httpdocs/..', false];
        yield ['path', "httpdocs\n", false];
        yield ['path', '', false];
        yield ['path', '-osftp.command=id', false];
        yield ['path', '.', false];
        yield ['path', '..', false];
        yield ['path', 'httpdocs/./x', false];
        yield ['path', 'httpdocs/-x', true];
        // database
        yield ['database', 'example_wp', true];
        yield ['database', 'wp$db-1', true];
        yield ['database', 'x`; DROP', false];
        yield ['database', 'a.b', false];
        yield ['database', str_repeat('a', 65), false];
        yield ['database', '-x', false];
        yield ['database', '.', false];
        yield ['database', '..', false];
        yield ['database', 'a-b', true];
        // read-data-subset
        yield ['subset', '5%', true];
        yield ['subset', '100%', true];
        yield ['subset', '0%', false];
        yield ['subset', '101%', false];
        yield ['subset', '5', false];
        // next-runs --runs: a job's runs, one object of the six keys
        yield ['runsJson', self::NR_RUNS, true];
        yield ['runsJson', '{"every":"hours","hours":6,"minute":0,"at":"","weekday":"","month_day":""}', true];
        yield ['runsJson', '{"every": "weekly", "hours": 0, "minute": 0, "at": "01:00", "weekday": "sunday", "month_day": ""}', true];
        yield ['runsJson', '{"every": "monthly", "hours": 0, "minute": 0, "at": "01:00", "weekday": "", "month_day": "last"}', true];
        yield ['runsJson', '', false];
        yield ['runsJson', 'daily', false];
        yield ['runsJson', 'null', false];
        yield ['runsJson', '[]', false];
        yield ['runsJson', ' ' . self::NR_RUNS, false];
        yield ['runsJson', self::NR_RUNS . self::NR_RUNS, false];
        yield ['runsJson', '{"every": "daily", "hours": 0, "minute": 0, "at": "01:00", "weekday": ""}', false];
        yield ['runsJson', '{"every": "daily", "hours": 0, "minute": 0, "at": "01:00", "weekday": "", "month_day": "", "zone": "UTC"}', false];
        yield ['runsJson', '{"every": "yearly", "hours": 0, "minute": 0, "at": "01:00", "weekday": "", "month_day": ""}', false];
        yield ['runsJson', '{"every": "hours", "hours": 5, "minute": 0, "at": "", "weekday": "", "month_day": ""}', false];
        yield ['runsJson', '{"every": "hours", "hours": "6", "minute": 0, "at": "", "weekday": "", "month_day": ""}', false];
        yield ['runsJson', '{"every": "daily", "hours": 0, "minute": 0, "at": "01:00", "weekday": "monday", "month_day": ""}', false];
        yield ['runsJson', '{"every": "daily", "hours": 0, "minute": 0, "at": "24:00", "weekday": "", "month_day": ""}', false];
        yield ['runsJson', '{"every": "monthly", "hours": 0, "minute": 0, "at": "01:00", "weekday": "", "month_day": "29"}', false];
        yield ['runsJson', substr(self::NR_RUNS, 0, -1) . str_repeat(' ', 513 - strlen(self::NR_RUNS)) . '}', false];
        yield ['runsJson', substr(self::NR_RUNS, 0, -1) . str_repeat(' ', 512 - strlen(self::NR_RUNS)) . '}', true];
        yield ['runsJson', '{"every": "daily", "hours": 0, "minute": 0, "at": "01:00", "weekday": "", "month_day": "", "x": "\u00e9"}', false];
        yield ['runsJson', "{\"every\": \"daily\",\n\"hours\": 0, \"minute\": 0, \"at\": \"01:00\", \"weekday\": \"\", \"month_day\": \"\"}", false];
        yield ['runsJson', '{"every": "daily", "hours": 0, "minute": 0, "at": "01:00", "weekday": "", "month_day": "' . "\xc3\xa9" . '"}', false];
        // next-runs --keep: a job's keep, years included
        yield ['keepJson', self::NR_KEEP, true];
        yield ['keepJson', '{"hourly":24,"daily":7,"weekly":0,"monthly":0,"yearly":3,"last":0,"everything":false}', true];
        yield ['keepJson', '{"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "yearly": 0, "last": 0, "everything": true}', true];
        yield ['keepJson', '{"hourly": 0, "daily": 999, "weekly": 0, "monthly": 0, "yearly": 0, "last": 0, "everything": false}', true];
        yield ['keepJson', '{"hourly": 0, "daily": 1000, "weekly": 0, "monthly": 0, "yearly": 0, "last": 0, "everything": false}', false];
        yield ['keepJson', '{"hourly": 0, "daily": -1, "weekly": 0, "monthly": 0, "yearly": 0, "last": 0, "everything": false}', false];
        yield ['keepJson', '{"hourly": 0, "daily": 1.5, "weekly": 0, "monthly": 0, "yearly": 0, "last": 0, "everything": false}', false];
        yield ['keepJson', '{"hourly": 0, "daily": "7", "weekly": 0, "monthly": 0, "yearly": 0, "last": 0, "everything": false}', false];
        yield ['keepJson', '{"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "last": 0, "everything": false}', false];
        yield ['keepJson', '{"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "yearly": 0, "last": 0, "everything": false, "decades": 1}', false];
        yield ['keepJson', '{"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "yearly": 0, "last": 0, "everything": 0}', false];
        yield ['keepJson', '{"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "yearly": 0, "last": 0, "everything": "false"}', false];
        yield ['keepJson', 'null', false];
        yield ['keepJson', '[]', false];
        yield ['keepJson', substr(self::NR_KEEP, 0, -1) . str_repeat(' ', 513 - strlen(self::NR_KEEP)) . '}', false];
        yield ['keepJson', '{"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "yearly": 0, "last": 0, "everything": false}' . "\t", false];
    }

    // ----- the 0.3.0 commands -----

    private const AID = 'a3f9c2e17b4d5a608';
    private const AID2 = 'a1b2c3d4e5f607189';
    private const GUID = 'd588773410aced6ade0d0000d23dd890';
    private const RUN = 'r20261106T030500Z-3fa8c2';
    private const PLAN = 'p7c2e91a0b3d4f5e6';
    private const ALARM = 'al3f9c2e17b4d5';

    /** @return iterable<string, array{0: list<string>, 1: list<string>}> */
    public static function allowedArchive(): iterable
    {
        yield 'commands' => [['commands'], ['commands']];
        yield 'archive due' => [['archive', '--due'], ['archive', '--due']];
        yield 'archive due without removal' => [['archive', '--no-remove', '--due'], ['archive', '--due', '--no-remove']];
        yield 'archive one domain' => [['archive', '--domain', 'example.test'], ['archive', '--domain', 'example.test']];
        yield 'archive one archive without removal' => [['archive', '--archive', self::AID, '--no-remove'], ['archive', '--archive', self::AID, '--no-remove']];
        yield 'archive removal dry run' => [['archive', '--dry-run', '--domain', 'example.test'], ['archive', '--domain', 'example.test', '--dry-run']];
        yield 'archive-status of a domain' => [['archive-status', '--domain', 'example.test'], ['archive-status', '--domain', 'example.test']];
        yield 'archive-status of an archive' => [['archive-status', '--archive', self::AID], ['archive-status', '--archive', self::AID]];
        yield 'archive-list' => [['archive-list'], ['archive-list']];
        yield 'archive-list held' => [['archive-list', '--held'], ['archive-list', '--held']];
        yield 'archive-points' => [['archive-points', '--from', '4', '--domain', 'example.test'], ['archive-points', '--domain', 'example.test', '--from', '4']];
        yield 'archive-points of an archive' => [['archive-points', '--archive', self::AID, '--from', '123456789'], ['archive-points', '--archive', self::AID, '--from', '123456789']];
        yield 'archive-restore of a folder' => [
            ['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--folder-guid', self::GUID, '--request', self::RESTORE_ID],
            ['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--folder-guid', self::GUID, '--request', self::RESTORE_ID],
        ];
        yield 'archive-restore as at a run, by date, past the quota, into another account' => [
            ['archive-restore', '--other-account-ok', '--confirm-account', 'cust0', '--ignore-quota', '--before', '1730851200', '--since', '1262304000', '--as-at', self::RUN, '--into', 'first.last+x@shop.example.test', '--from', '1', '--archive', self::AID2],
            ['archive-restore', '--archive', self::AID2, '--from', '1', '--into', 'first.last+x@shop.example.test', '--as-at', self::RUN, '--since', '1262304000', '--before', '1730851200', '--ignore-quota', '--other-account-ok', '--confirm-account', 'cust0'],
        ];
        yield 'archive-cleanup dry run' => [
            ['archive-cleanup', '--domain', 'example.test', '--before', '1730851200', '--dry-run'],
            ['archive-cleanup', '--domain', 'example.test', '--before', '1730851200', '--dry-run'],
        ];
        yield 'archive-cleanup dry run of one mailbox' => [
            ['archive-cleanup', '--dry-run', '--mailbox', 'alice', '--before', '1730851200', '--domain', 'example.test'],
            ['archive-cleanup', '--domain', 'example.test', '--mailbox', 'alice', '--before', '1730851200', '--dry-run'],
        ];
        yield 'archive-cleanup run' => [
            ['archive-cleanup', '--domain', 'example.test', '--plan', self::PLAN, '--confirm', 'example.test'],
            ['archive-cleanup', '--domain', 'example.test', '--plan', self::PLAN, '--confirm', 'example.test'],
        ];
        yield 'archive-rebuild' => [['archive-rebuild', '--archive', self::AID], ['archive-rebuild', '--archive', self::AID]];
        yield 'archive-rebuild dry run of a domain' => [['archive-rebuild', '--domain', 'example.test', '--dry-run'], ['archive-rebuild', '--domain', 'example.test', '--dry-run']];
        yield 'archive-repair dry run' => [['archive-repair', '--archive', self::AID, '--dry-run'], ['archive-repair', '--archive', self::AID, '--dry-run']];
        yield 'archive-repair' => [['archive-repair', '--actor', 'admin', '--archive', self::AID], ['archive-repair', '--archive', self::AID, '--actor', 'admin']];
        yield 'archive-ack' => [
            ['archive-ack', '--alarm', self::ALARM, '--actor', 'admin', '--archive', self::AID],
            ['archive-ack', '--archive', self::AID, '--alarm', self::ALARM, '--actor', 'admin'],
        ];
        yield 'archive-adopt' => [
            ['archive-adopt', '--archive', self::AID2, '--domain', 'old.example.test', '--confirm', 'old.example.test', '--actor', 'admin'],
            ['archive-adopt', '--archive', self::AID2, '--domain', 'old.example.test', '--confirm', 'old.example.test', '--actor', 'admin'],
        ];
        yield 'archive-adopt into another account' => [
            ['archive-adopt', '--confirm-account', 'cust0', '--other-account-ok', '--archive', self::AID2, '--domain', 'old.example.test', '--confirm', 'old.example.test', '--actor', 'reseller.one@example.test'],
            ['archive-adopt', '--archive', self::AID2, '--domain', 'old.example.test', '--confirm', 'old.example.test', '--actor', 'reseller.one@example.test', '--other-account-ok', '--confirm-account', 'cust0'],
        ];
        yield 'archive-purge dry run' => [['archive-purge', '--dry-run', '--archive', self::AID2], ['archive-purge', '--archive', self::AID2, '--dry-run']];
        yield 'archive-purge' => [
            ['archive-purge', '--archive', self::AID2, '--confirm', 'old.example.test', '--actor', 'admin'],
            ['archive-purge', '--archive', self::AID2, '--confirm', 'old.example.test', '--actor', 'admin'],
        ];
        yield 'archive-purge with a live name' => [
            ['archive-purge', '--live-name-ok', '--archive', self::AID2, '--confirm', 'old.example.test', '--actor', 'admin'],
            ['archive-purge', '--archive', self::AID2, '--confirm', 'old.example.test', '--actor', 'admin', '--live-name-ok'],
        ];
        yield 'archive-purge due' => [['archive-purge', '--due'], ['archive-purge', '--due']];
        yield 'escrow' => [['escrow'], ['escrow']];
        yield 'escrow dry run' => [['escrow', '--dry-run'], ['escrow', '--dry-run']];
        yield 'usage' => [['usage'], ['usage']];
        yield 'usage write' => [['usage', '--write'], ['usage', '--write']];
    }

    /**
     * @dataProvider allowedArchive
     * @param list<string> $args
     * @param list<string> $expected
     */
    public function testArchiveCommandsBuildAPlainArgvArray(array $args, array $expected): void
    {
        self::assertSame(array_merge(self::PREFIX, $expected), self::argv($args));
    }

    /**
     * The core's own table, as `relical commands` prints it (the fixture
     * TestCommandsFixture regenerates from the binary).
     *
     * @return array<string, array{flags: list<string>, bool: list<string>}>
     */
    private static function coreCommands(): array
    {
        $doc = json_decode((string) file_get_contents(__DIR__ . '/fixtures/core-commands.json'), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($doc['commands'] ?? null);

        return $doc['commands'];
    }

    public function testTheAllowListIsTheCoreCommandTable(): void
    {
        $core = self::coreCommands();
        $table = Command::table();

        $allowed = array_keys($table);
        $refused = array_keys(Command::NOT_FROM_PANEL);
        self::assertSame([], array_intersect($allowed, $refused), 'a command is either allowed or refused on purpose');
        $all = array_merge($allowed, $refused);
        sort($all);
        $coreNames = array_keys($core);
        sort($coreNames);
        self::assertSame($coreNames, $all, 'every core command is allowed or refused on purpose, and no other');

        foreach ($table as $command => $entry) {
            self::assertSame($core[$command]['flags'], $entry['flags'], $command . ': flags');
            self::assertSame($core[$command]['bool'], $entry['bool'], $command . ': boolean flags');
        }
    }

    public function testEveryFlagHasOneTypeAsInTheCore(): void
    {
        // The core defines every flag on one FlagSet, so a flag is boolean
        // in every command or in none; the allow-list reads it the same way.
        $coreBool = [];
        $coreString = [];
        foreach (self::coreCommands() as $entry) {
            foreach ($entry['flags'] as $flag) {
                if (in_array($flag, $entry['bool'], true)) {
                    $coreBool[$flag] = true;
                } else {
                    $coreString[$flag] = true;
                }
            }
        }
        self::assertSame([], array_keys(array_intersect_key($coreBool, $coreString)));
        $bool = array_keys($coreBool);
        sort($bool);
        $php = Command::BOOL_FLAGS;
        sort($php);
        self::assertSame($bool, $php);
    }

    public function testEveryFlagOfTheTableIsAcceptedByParse(): void
    {
        // Not only listed: a real invocation of each command passes with
        // each of its flags (the argv provider cases).
        $used = [];
        foreach ([self::allowed(), self::allowedArchive()] as $cases) {
            foreach ($cases as [$args]) {
                $command = $args[0];
                $used[$command] ??= [];
                foreach ($args as $arg) {
                    if (str_starts_with($arg, '--')) {
                        $used[$command][substr($arg, 2)] = true;
                    }
                }
            }
        }
        foreach (Command::table() as $command => $entry) {
            self::assertArrayHasKey($command, $used, $command . ' has an allowed case');
            $flags = array_keys($used[$command]);
            sort($flags);
            self::assertSame($entry['flags'], $flags, $command . ': every flag has an allowed case');
        }
    }

    public function testTheKeyCommandsNeverRunFromThePanel(): void
    {
        // escrow-keygen prints a secret key and escrow-decrypt reads and
        // writes paths it is given: both run on the administrator's own
        // computer, never as root from the panel.
        self::assertSame(['escrow-decrypt', 'escrow-keygen'], array_keys(Command::NOT_FROM_PANEL));
        foreach ([['escrow-keygen'], ['escrow-decrypt', '--identity', 'key.txt', '--in', 'b.tar.age', '--out', 'keys']] as $args) {
            try {
                Command::parse($args);
                self::fail(implode(' ', $args) . ' accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('the panel never runs', $e->getMessage());
            }
            try {
                Command::rootArgv('cli.php', $args);
                self::fail('cli.php ' . implode(' ', $args) . ' accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('the panel never runs', $e->getMessage());
            }
        }
    }

    /** @return iterable<string, array{0: list<string>}> */
    public static function refusedArchive(): iterable
    {
        yield 'commands with a flag' => [['commands', '--all']];
        // archive
        yield 'archive without a target' => [['archive']];
        yield 'archive with two targets' => [['archive', '--due', '--domain', 'example.test']];
        yield 'archive with domain and archive' => [['archive', '--domain', 'example.test', '--archive', self::AID]];
        yield 'archive due dry run' => [['archive', '--due', '--dry-run']];
        yield 'archive due with a value' => [['archive', '--due', 'true']];
        yield 'archive of the server' => [['archive', '--domain', '_server']];
        yield 'archive with a subscription' => [['archive', '--subscription', 'example.test']];
        yield 'archive with an upper-case id' => [['archive', '--archive', 'A3F9C2E17B4D5A608']];
        yield 'archive with a short id' => [['archive', '--archive', 'a3f9c2e17b4d5a60']];
        yield 'archive with an option as its id' => [['archive', '--archive', '-a3f9c2e17b4d5a608']];
        yield 'archive with an encoded id' => [['archive', '--archive', RootArgs::encode(['ä'])[0]]];
        yield 'archive with a flag of another command' => [['archive', '--due', '--held']];
        // archive-status, archive-list, archive-points
        yield 'archive-status without a target' => [['archive-status']];
        yield 'archive-status with two targets' => [['archive-status', '--domain', 'example.test', '--archive', self::AID]];
        yield 'archive-status due' => [['archive-status', '--due']];
        yield 'archive-list with a value' => [['archive-list', '--held', 'yes']];
        yield 'archive-list of a domain' => [['archive-list', '--domain', 'example.test']];
        yield 'archive-points without a mailbox' => [['archive-points', '--domain', 'example.test']];
        yield 'archive-points without a target' => [['archive-points', '--from', '4']];
        yield 'archive-points mailbox 0' => [['archive-points', '--domain', 'example.test', '--from', '0']];
        yield 'archive-points mailbox with a leading 0' => [['archive-points', '--domain', 'example.test', '--from', '04']];
        yield 'archive-points mailbox too large' => [['archive-points', '--domain', 'example.test', '--from', '1234567890']];
        yield 'archive-points mailbox by login' => [['archive-points', '--domain', 'example.test', '--from', 'alice']];
        yield 'archive-points negative mailbox' => [['archive-points', '--domain', 'example.test', '--from', '-4']];
        // archive-restore
        yield 'archive-restore without a target mailbox' => [['archive-restore', '--domain', 'example.test', '--from', '4']];
        yield 'archive-restore without a source mailbox' => [['archive-restore', '--domain', 'example.test', '--into', 'bob@example.test']];
        yield 'archive-restore without an archive' => [['archive-restore', '--from', '4', '--into', 'bob@example.test']];
        yield 'archive-restore with two archives' => [['archive-restore', '--domain', 'example.test', '--archive', self::AID, '--from', '4', '--into', 'bob@example.test']];
        yield 'archive-restore of a folder as at a run' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--folder-guid', self::GUID, '--as-at', self::RUN]];
        yield 'archive-restore into a local part' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob']];
        yield 'archive-restore into two at signs' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@x@example.test']];
        yield 'archive-restore into an upper-case login' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'Bob@example.test']];
        yield 'archive-restore into the server' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@_server']];
        yield 'archive-restore into a non-ASCII login' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'jörg@example.test']];
        yield 'archive-restore with a folder name' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--folder', 'INBOX.Sent']];
        yield 'archive-restore with an upper-case GUID' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--folder-guid', strtoupper(self::GUID)]];
        yield 'archive-restore with a short GUID' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--folder-guid', substr(self::GUID, 1)]];
        yield 'archive-restore with a bad run' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--as-at', 'r20261106T030500Z-3FA8C2']];
        yield 'archive-restore with a date' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--since', '2026-11-06']];
        yield 'archive-restore with short seconds' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--before', '17308512']];
        yield 'archive-restore with negative seconds' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--before', '-1730851200']];
        yield 'archive-restore with a bad request' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--request', '../x']];
        yield 'archive-restore other account without the login' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--other-account-ok']];
        yield 'archive-restore the login without the switch' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--confirm-account', 'cust0']];
        yield 'archive-restore with an odd login' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--other-account-ok', '--confirm-account', 'cust 0']];
        yield 'archive-restore with an option as the login' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--other-account-ok', '--confirm-account', '-cust0']];
        yield 'archive-restore with the quota switch given a value' => [['archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--ignore-quota', 'yes']];
        // archive-cleanup
        yield 'archive-cleanup without a domain' => [['archive-cleanup', '--before', '1730851200', '--dry-run']];
        yield 'archive-cleanup of an archive' => [['archive-cleanup', '--archive', self::AID, '--before', '1730851200', '--dry-run']];
        yield 'archive-cleanup with neither form' => [['archive-cleanup', '--domain', 'example.test']];
        yield 'archive-cleanup cut-off without dry run' => [['archive-cleanup', '--domain', 'example.test', '--before', '1730851200']];
        yield 'archive-cleanup dry run without a cut-off' => [['archive-cleanup', '--domain', 'example.test', '--dry-run']];
        yield 'archive-cleanup plan without confirmation' => [['archive-cleanup', '--domain', 'example.test', '--plan', self::PLAN]];
        yield 'archive-cleanup confirmation without a plan' => [['archive-cleanup', '--domain', 'example.test', '--confirm', 'example.test']];
        yield 'archive-cleanup both forms' => [['archive-cleanup', '--domain', 'example.test', '--before', '1730851200', '--dry-run', '--plan', self::PLAN, '--confirm', 'example.test']];
        yield 'archive-cleanup plan with a dry run' => [['archive-cleanup', '--domain', 'example.test', '--plan', self::PLAN, '--confirm', 'example.test', '--dry-run']];
        yield 'archive-cleanup confirming another domain' => [['archive-cleanup', '--domain', 'example.test', '--plan', self::PLAN, '--confirm', 'shop.example.test']];
        yield 'archive-cleanup with a bad plan' => [['archive-cleanup', '--domain', 'example.test', '--plan', 'p7c2e91a0b3d4f5e', '--confirm', 'example.test']];
        yield 'archive-cleanup of a login' => [['archive-cleanup', '--domain', 'example.test', '--mailbox', 'alice@example.test', '--before', '1730851200', '--dry-run']];
        // archive-rebuild, archive-repair, archive-ack
        yield 'archive-rebuild without a target' => [['archive-rebuild', '--dry-run']];
        yield 'archive-rebuild with two targets' => [['archive-rebuild', '--domain', 'example.test', '--archive', self::AID]];
        yield 'archive-repair of a domain' => [['archive-repair', '--domain', 'example.test', '--dry-run']];
        yield 'archive-repair without an actor' => [['archive-repair', '--archive', self::AID]];
        yield 'archive-repair dry run with an actor' => [['archive-repair', '--archive', self::AID, '--dry-run', '--actor', 'admin']];
        yield 'archive-repair with an option as the actor' => [['archive-repair', '--archive', self::AID, '--actor', '-admin']];
        yield 'archive-repair with a non-ASCII actor' => [['archive-repair', '--archive', self::AID, '--actor', 'adminé']];
        yield 'archive-repair with a long actor' => [['archive-repair', '--archive', self::AID, '--actor', str_repeat('a', 101)]];
        yield 'archive-ack without an alarm' => [['archive-ack', '--archive', self::AID, '--actor', 'admin']];
        yield 'archive-ack without an actor' => [['archive-ack', '--archive', self::AID, '--alarm', self::ALARM]];
        yield 'archive-ack without an archive' => [['archive-ack', '--alarm', self::ALARM, '--actor', 'admin']];
        yield 'archive-ack with a bad alarm' => [['archive-ack', '--archive', self::AID, '--alarm', 'al3f9c2e17b4d', '--actor', 'admin']];
        // archive-adopt
        yield 'archive-adopt without a confirmation' => [['archive-adopt', '--archive', self::AID2, '--domain', 'old.example.test', '--actor', 'admin']];
        yield 'archive-adopt confirming another domain' => [['archive-adopt', '--archive', self::AID2, '--domain', 'old.example.test', '--confirm', 'example.test', '--actor', 'admin']];
        yield 'archive-adopt without an actor' => [['archive-adopt', '--archive', self::AID2, '--domain', 'old.example.test', '--confirm', 'old.example.test']];
        yield 'archive-adopt without a domain' => [['archive-adopt', '--archive', self::AID2, '--confirm', 'old.example.test', '--actor', 'admin']];
        yield 'archive-adopt other account without the login' => [['archive-adopt', '--archive', self::AID2, '--domain', 'old.example.test', '--confirm', 'old.example.test', '--actor', 'admin', '--other-account-ok']];
        yield 'archive-adopt the login without the switch' => [['archive-adopt', '--archive', self::AID2, '--domain', 'old.example.test', '--confirm', 'old.example.test', '--actor', 'admin', '--confirm-account', 'cust0']];
        // archive-purge
        yield 'archive-purge without anything' => [['archive-purge']];
        yield 'archive-purge without an archive' => [['archive-purge', '--dry-run']];
        yield 'archive-purge without a confirmation' => [['archive-purge', '--archive', self::AID2, '--actor', 'admin']];
        yield 'archive-purge without an actor' => [['archive-purge', '--archive', self::AID2, '--confirm', 'old.example.test']];
        yield 'archive-purge dry run with a confirmation' => [['archive-purge', '--archive', self::AID2, '--dry-run', '--confirm', 'old.example.test', '--actor', 'admin']];
        yield 'archive-purge dry run with a live name' => [['archive-purge', '--archive', self::AID2, '--dry-run', '--live-name-ok']];
        yield 'archive-purge live name alone' => [['archive-purge', '--archive', self::AID2, '--live-name-ok']];
        yield 'archive-purge due of one archive' => [['archive-purge', '--due', '--archive', self::AID2]];
        yield 'archive-purge due dry run' => [['archive-purge', '--due', '--dry-run']];
        yield 'archive-purge due with a live name' => [['archive-purge', '--due', '--live-name-ok']];
        yield 'archive-purge confirming the server' => [['archive-purge', '--archive', self::AID2, '--confirm', '_server', '--actor', 'admin']];
        // escrow, usage
        yield 'escrow of a subscription' => [['escrow', '--subscription', '_server']];
        yield 'escrow dry run with a value' => [['escrow', '--dry-run', '1']];
        yield 'usage of a subscription' => [['usage', '--subscription', 'example.test']];
        yield 'usage write to a path' => [['usage', '--write', '/tmp/usage.json']];
    }

    /**
     * @dataProvider refusedArchive
     * @param list<string> $args
     */
    public function testRefusedArchiveCommands(array $args): void
    {
        $this->expectException(InvalidArgumentException::class);
        Command::parse($args);
    }

    /** @return iterable<array{0: string, 1: string, 2: bool}> */
    public static function archiveValues(): iterable
    {
        yield ['archiveId', 'a3f9c2e17b4d5a608', true];
        yield ['archiveId', 'a0000000000000000', true];
        yield ['archiveId', 'a3f9c2e17b4d5a60', false];
        yield ['archiveId', 'a3f9c2e17b4d5a6080', false];
        yield ['archiveId', 'b3f9c2e17b4d5a608', false];
        yield ['archiveId', 'A3F9C2E17B4D5A608', false];
        yield ['archiveId', '-a3f9c2e17b4d5a60', false];
        yield ['archiveId', "a3f9c2e17b4d5a608\n", false];
        yield ['archiveId', 'a3f9c2e17b4d5a6０8', false];
        yield ['mailboxNumber', '1', true];
        yield ['mailboxNumber', '999999999', true];
        yield ['mailboxNumber', '0', false];
        yield ['mailboxNumber', '01', false];
        yield ['mailboxNumber', '1000000000', false];
        yield ['mailboxNumber', '-1', false];
        yield ['mailboxNumber', '+1', false];
        yield ['mailboxNumber', '١', false];
        yield ['mailboxNumber', '', false];
        yield ['mailboxNumber', "1\n", false];
        yield ['folderGuid', 'd588773410aced6ade0d0000d23dd890', true];
        yield ['folderGuid', 'd588773410aced6ade0d0000d23dd89', false];
        yield ['folderGuid', 'D588773410ACED6ADE0D0000D23DD890', false];
        yield ['folderGuid', 'd5887734-10ac-ed6a-de0d-0000d23dd890', false];
        yield ['folderGuid', '-588773410aced6ade0d0000d23dd890', false];
        yield ['folderGuid', 'INBOX.Sent', false];
        yield ['folderGuid', "d588773410aced6ade0d0000d23dd890\n", false];
        yield ['runId', 'r20261106T030500Z-3fa8c2', true];
        yield ['runId', 'r20261106T030500Z-3fa8c', false];
        yield ['runId', 'R20261106T030500Z-3fa8c2', false];
        yield ['runId', 'r20261106T030500-3fa8c2', false];
        yield ['runId', '-20261106T030500Z-3fa8c2', false];
        yield ['runId', 'j20261106T030500Z-3fa8c2', false];
        yield ['runId', "r20261106T030500Z-3fa8c2\n", false];
        yield ['runId', 'r20261106T030500Z-3fa8c2a', false];
        yield ['unixSeconds', '123456789', true];
        yield ['unixSeconds', '1730851200', true];
        yield ['unixSeconds', '17308512000', true];
        yield ['unixSeconds', '12345678', false];
        yield ['unixSeconds', '173085120000', false];
        yield ['unixSeconds', '-1730851200', false];
        yield ['unixSeconds', '1730851200.5', false];
        yield ['unixSeconds', '2026-11-06', false];
        yield ['unixSeconds', '１730851200', false];
        yield ['unixSeconds', "1730851200\n", false];
        yield ['planId', 'p7c2e91a0b3d4f5e6', true];
        yield ['planId', 'p7c2e91a0b3d4f5e', false];
        yield ['planId', 'a7c2e91a0b3d4f5e6', false];
        yield ['planId', 'P7C2E91A0B3D4F5E6', false];
        yield ['planId', '-7c2e91a0b3d4f5e6', false];
        yield ['planId', "p7c2e91a0b3d4f5e6\n", false];
        yield ['alarmId', 'al3f9c2e17b4d5', true];
        yield ['alarmId', 'al3f9c2e17b4d', false];
        yield ['alarmId', 'al3f9c2e17b4d5a', false];
        yield ['alarmId', 'AL3f9c2e17b4d5', false];
        yield ['alarmId', '-l3f9c2e17b4d5', false];
        yield ['alarmId', "al3f9c2e17b4d5\n", false];
        yield ['login', 'alice@example.test', true];
        yield ['login', 'first.last+tag_1-x@shop.example.test', true];
        yield ['login', '0@xn--bcher-kva.example.test', true];
        yield ['login', str_repeat('a', 64) . '@example.test', true];
        yield ['login', str_repeat('a', 65) . '@example.test', false];
        yield ['login', 'alice', false];
        yield ['login', '@example.test', false];
        yield ['login', 'alice@', false];
        yield ['login', 'alice@example.test@example.test', false];
        yield ['login', 'Alice@example.test', false];
        yield ['login', 'alice@Example.test', false];
        yield ['login', '.alice@example.test', false];
        yield ['login', '-alice@example.test', false];
        yield ['login', 'alice@_server', false];
        yield ['login', 'alice@localhost', false];
        yield ['login', 'jörg@example.test', false];
        yield ['login', 'alice@bücher.example.test', false];
        yield ['login', "alice@example.test\n", false];
        yield ['login', 'alice @example.test', false];
        yield ['actor', 'admin', true];
        yield ['actor', 'cust0', true];
        yield ['actor', 'Reseller_1.x+y@example.test', true];
        yield ['actor', str_repeat('A', 100), true];
        yield ['actor', str_repeat('A', 101), false];
        yield ['actor', '-admin', false];
        yield ['actor', '.admin', false];
        yield ['actor', '_admin', false];
        yield ['actor', 'ad min', false];
        yield ['actor', 'adminé', false];
        yield ['actor', "admin\n", false];
        yield ['actor', 'admin;id', false];
        yield ['actor', '', false];
        yield ['confirmAccount', 'cust0', true];
        yield ['confirmAccount', 'Customer.Two@example.test', true];
        yield ['confirmAccount', '-cust0', false];
        yield ['confirmAccount', 'cüst0', false];
        yield ['confirmAccount', 'cust 0', false];
        yield ['taskId', 'j20261106T030500Z-3fa8c2', true];
        yield ['taskId', 'r20261106T030500Z-3fa8c2', false];
        yield ['taskId', 'j20261106T030500Z-3FA8C2', false];
        yield ['taskId', 'j20261106T030500Z-3fa8c', false];
        yield ['taskId', '-20261106T030500Z-3fa8c2', false];
        yield ['taskId', '../j20261106T030500Z-3fa8c2', false];
        yield ['taskId', "j20261106T030500Z-3fa8c2\n", false];
        yield ['taskId', 'j20261106T030500Z-3fa8c2a', false];
        yield ['restoreId', self::RESTORE_ID, true];
        yield ['restoreId', '-0261029120000-0123456789abcdef01234567', false];
    }

    /** @dataProvider archiveValues */
    public function testArchiveValidators(string $validator, string $value, bool $ok): void
    {
        if (!$ok) {
            $this->expectException(InvalidArgumentException::class);
        }
        self::assertSame($value, Command::$validator($value));
    }

    public function testArchiveValuesThatAreNotASCIIAreRefusedEvenEncoded(): void
    {
        // cli.php decodes RootArgs before parse(), so a non-ASCII value
        // reaches the validators decoded and is refused there; sent still
        // encoded it starts with "-" and is refused as an option.
        foreach (['--into' => 'jörg@example.test', '--actor' => 'adminé'] as $flag => $value) {
            $base = $flag === '--into'
                ? ['archive-restore', '--domain', 'example.test', '--from', '4', '--into']
                : ['archive-repair', '--archive', self::AID, '--actor'];
            foreach ([$value, RootArgs::encode([$value])[0]] as $sent) {
                try {
                    Command::rootArgv('cli.php', array_merge($base, [$sent]));
                    self::fail($flag . ' ' . $sent . ' accepted');
                } catch (InvalidArgumentException $e) {
                    self::assertDoesNotMatchRegularExpression('/[^\x20-\x7e]/', $e->getMessage());
                }
            }
        }
    }

    /** @dataProvider values */
    public function testValidators(string $validator, string $value, bool $ok): void
    {
        if (!$ok) {
            $this->expectException(InvalidArgumentException::class);
        }
        self::assertSame($value, Command::$validator($value));
    }

    public function testValuesStaySingleArgvElements(): void
    {
        $argv = self::argv(['restore', '--subscription', 'example.test', '--unit', 'files', '--path', 'httpdocs/$(id) `id` ; rm -rf x']);

        self::assertSame('httpdocs/$(id) `id` ; rm -rf x', end($argv));
        self::assertContainsOnly('string', $argv);
        self::assertSame(self::PREFIX, array_slice($argv, 0, 3), 'the binary and the config path are fixed');
    }

    public function testErrorsNeverEchoControlCharacters(): void
    {
        try {
            Command::parse(["bad\ncommand\e[31m"]);
            self::fail('accepted');
        } catch (InvalidArgumentException $e) {
            self::assertDoesNotMatchRegularExpression('/[\x00-\x1f]/', $e->getMessage());
        }
    }

    public function testProcessRunsWithoutAShell(): void
    {
        $out = tmpfile();
        $err = tmpfile();
        $code = Process::run(['/usr/bin/printf', '%s|', '$(echo injected)', 'a;b', '`id`'], $out, $err);

        rewind($out);
        self::assertSame(0, $code);
        self::assertSame('$(echo injected)|a;b|`id`|', stream_get_contents($out));
    }

    public function testProcessRunFeedsMemoryStreamsThroughPipes(): void
    {
        foreach (['php://memory', 'php://temp'] as $kind) {
            $out = fopen($kind, 'w+');
            $err = fopen($kind, 'w+');
            $code = Process::run(['/bin/sh', '-c', 'printf out; printf err >&2; exit 3'], $out, $err);

            rewind($out);
            rewind($err);
            self::assertSame(3, $code, $kind);
            self::assertSame('out', stream_get_contents($out), $kind);
            self::assertSame('err', stream_get_contents($err), $kind);
        }
    }

    public function testProcessReturnsTheChildExitCode(): void
    {
        $out = tmpfile();
        self::assertSame(1, Process::run(['/bin/false'], $out, $out));
    }

    public function testProcessRefusesARelativeBinary(): void
    {
        $this->expectException(RuntimeException::class);
        Process::run(['printf', 'x'], STDOUT, STDERR);
    }

    // ----- root scripts of the administrator screens -----

    private const FINGERPRINT = 'SHA256:mKqU+0K8OhKmA8bBQi9Rz0Q5l7/g160hIP+rJYSTNj4';
    private const RESTORE_ID = '20261029120000-0123456789abcdef01234567';

    /** @return iterable<string, array{string, list<string>}> */
    public static function allowedScripts(): iterable
    {
        yield 'write-config' => ['write-config.php', []];
        yield 'install-timers' => ['install-timers.php', []];
        yield 'overview' => ['overview.php', []];
        yield 'probe' => ['probe.php', []];
        yield 'log-tail' => ['log-tail.php', []];
        yield 'running' => ['running.php', []];
        yield 'hostkey scan' => ['hostkey.php', ['scan']];
        yield 'hostkey trust' => ['hostkey.php', ['trust', self::FINGERPRINT]];
        yield 'hostkey scan of a destination' => ['hostkey.php', ['scan', 'd1']];
        yield 'hostkey trust for a destination' => ['hostkey.php', ['trust', self::FINGERPRINT, 'd12']];
        yield 'probe of a destination' => ['probe.php', ['d3']];
        yield 'destinations list' => ['destinations.php', ['list']];
        yield 'destinations get' => ['destinations.php', ['get', 'd1']];
        yield 'destinations scan' => ['destinations.php', ['scan', '{"id":"","host":"backup.example.test","port":22}']];
        yield 'destinations test' => ['destinations.php', ['test', '{"id":"d1","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}']];
        yield 'destinations add' => ['destinations.php', ['add', 'admin', '{"name":"B\u00fcro","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":"' . self::FINGERPRINT . '"}']];
        yield 'destinations test-saved' => ['destinations.php', ['test-saved', 'd1', 'admin']];
        yield 'destinations set' => ['destinations.php', ['set', 'd1', 'admin', '{"rev":2,"name":"Box","host":"sftp2.example.test","port":23,"user":"backup2","path":"relical","fingerprint":""}']];
        // A page opened before the upgrade still sends the preset it had; the key is dropped.
        yield 'destinations set from a page with a preset' => ['destinations.php', ['set', 'd1', 'admin', '{"rev":2,"name":"Box","preset":"none","host":"sftp2.example.test","port":23,"user":"backup2","path":"relical","fingerprint":""}']];
        yield 'jobs list' => ['jobs.php', ['list']];
        yield 'jobs get' => ['jobs.php', ['get', 'j1']];
        yield 'jobs add' => ['jobs.php', ['add', 'admin', '{"name":"Website backup","whole_subscription":false,"sources":["files","db"],"leave_out_logs":true,"covers":{"kind":"server","items":[]},"except":[],"destination":"d1","runs":{"every":"daily","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":""},"keep":{"hourly":0,"daily":14,"weekly":8,"monthly":12,"last":0,"everything":false}}']];
        yield 'jobs add every 6 hours keeping everything' => ['jobs.php', ['add', 'admin', '{"name":"Site archive","whole_subscription":false,"sources":["files"],"leave_out_logs":true,"covers":{"kind":"server","items":[]},"except":[],"destination":"d1","runs":{"every":"hours","hours":6,"minute":30,"at":"","weekday":"","month_day":""},"keep":{"hourly":0,"daily":0,"weekly":0,"monthly":0,"last":0,"everything":true}}']];
        yield 'jobs add with a refusal for the form' => ['jobs.php', ['add', 'admin', '{"name":"","whole_subscription":false,"sources":[],"leave_out_logs":true,"covers":{"kind":"server","items":[]},"except":[],"destination":"","runs":{"every":"daily","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":""},"keep":{"hourly":0,"daily":0,"weekly":0,"monthly":0,"last":0,"everything":false}}']];
        yield 'jobs set' => ['jobs.php', ['set', 'j1', 'admin', '{"rev":3,"name":"Nightly sites","runs":{"every":"monthly","hours":0,"minute":0,"at":"04:00","weekday":"","month_day":"last"},"leave_out_logs":true}']];
        yield 'jobs set of a job without runs' => ['jobs.php', ['set', 'j1', 'admin', '{"rev":3,"name":"Nightly sites","runs":null,"leave_out_logs":false}']];
        // From slice 3 a job may be added to run only when Run now is pressed.
        yield 'jobs add without runs' => ['jobs.php', ['add', 'admin', '{"name":"M","whole_subscription":false,"sources":["files"],"leave_out_logs":true,"covers":{"kind":"server","items":[]},"except":[],"destination":"d1","keep":{"hourly":0,"daily":14,"weekly":8,"monthly":12,"last":0,"everything":false},"runs":null}']];
        // The years line is optional in the payload and stands between the months and the newest line.
        yield 'jobs add with a years line' => ['jobs.php', ['add', 'admin', '{"name":"M","whole_subscription":false,"sources":["files"],"leave_out_logs":true,"covers":{"kind":"server","items":[]},"except":[],"destination":"d1","runs":{"every":"daily","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":""},"keep":{"hourly":0,"daily":0,"weekly":0,"monthly":0,"yearly":2,"last":0,"everything":false}}']];
        yield 'jobs set to Run now only' => ['jobs.php', ['set', 'j1', 'admin', '{"rev":3,"name":"Nightly sites","runs":null,"leave_out_logs":true}']];
        yield 'jobs add with mail' => ['jobs.php', ['add', 'admin', '{"name":"M","whole_subscription":false,"sources":["mail"],"leave_out_logs":true,"covers":{"kind":"server","items":[]},"except":[],"destination":"d1","runs":{"every":"daily","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":""},"keep":{"hourly":0,"daily":14,"weekly":8,"monthly":12,"last":0,"everything":false}}']];
        yield 'jobs turn-off' => ['jobs.php', ['turn-off', 'j1', 'admin', '{"rev":3}']];
        yield 'jobs turn-on' => ['jobs.php', ['turn-on', 'j12', 'admin', '{"rev":4}']];
        yield 'cli status' => ['cli.php', ['status']];
        yield 'cli backup one' => ['cli.php', ['backup', '--subscription', 'example.test']];
        yield 'cli mailboxes' => ['cli.php', ['mailboxes', '--subscription', 'example.test']];
        yield 'restore-run mail' => ['restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'example.test', '--mailbox', 'info', '--snapshot', 'abcdef12']];
        yield 'restore-run files' => ['restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', 'abcdef12', '--path', 'httpdocs']];
        yield 'restore-run db' => ['restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'example_wp']];
        yield 'restore-run by an administrator' => ['restore-run.php', [self::RESTORE_ID, '--admin', 'restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', 'abcdef12']];
        yield 'restore-result' => ['restore-result.php', [self::RESTORE_ID]];
        yield 'restore-running' => ['restore-running.php', ['example.test']];
        yield 'run-all' => ['run-all.php', []];
        yield 'job-run' => ['job-run.php', ['j1']];
        yield 'escrow-run' => ['escrow-run.php', []];
        yield 'restore-read snapshots' => ['restore-read.php', ['snapshots', 'example.test']];
        yield 'restore-read mailboxes' => ['restore-read.php', ['mailboxes', 'example.test']];
        yield 'restore-read ls top' => ['restore-read.php', ['ls', 'example.test', 'abcdef12']];
        yield 'restore-read ls path' => ['restore-read.php', ['ls', 'example.test', 'abcdef12', 'httpdocs/fotos/ano']];
        yield 'restore-read the jobs of a subscription' => ['restore-read.php', ['jobs', 'example.test']];
        yield 'restore-read snapshots of a job' => ['restore-read.php', ['snapshots', 'example.test', '--job', 'j1']];
        yield 'restore-read ls top of a job' => ['restore-read.php', ['ls', 'example.test', 'abcdef12', '--job', 'j1']];
        yield 'restore-read ls path of a job' => ['restore-read.php', ['ls', 'example.test', 'abcdef12', 'httpdocs', '--job', 'j1']];
        yield 'restore-run files of a job' => ['restore-run.php', [self::RESTORE_ID, '--admin', 'restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', 'abcdef12', '--job', 'j1']];
        yield 'restore-run check of a database of a job' => ['restore-run.php', ['--check', self::RESTORE_ID, '--admin', 'restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'example_wp', '--snapshot', 'abcdef12', '--job', 'j1']];
        yield 'restore-run check' => ['restore-run.php', ['--check', self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', 'abcdef12']];
        yield 'restore-run check by an administrator' => ['restore-run.php', ['--check', self::RESTORE_ID, '--admin', 'restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', 'abcdef12']];
        // SCREENS-4 7: an administrator saves a subscription's Plesk configuration of a job as a file.
        yield 'restore-run Plesk configuration of a job by an administrator' => ['restore-run.php', [self::RESTORE_ID, '--admin', 'restore', '--subscription', 'example.test', '--unit', 'panel-config', '--snapshot', 'abcdef12', '--job', 'j1']];
        yield 'restore-run check of Plesk configuration of a job by an administrator' => ['restore-run.php', ['--check', self::RESTORE_ID, '--admin', 'restore', '--subscription', 'example.test', '--unit', 'panel-config', '--snapshot', 'abcdef12', '--job', 'j1']];
        yield 'cache-clear all' => ['cache-clear.php', []];
        yield 'cache-clear one' => ['cache-clear.php', ['example.test']];
        yield 'subscription-settings get' => ['subscription-settings.php', ['get', '17']];
        yield 'subscription-settings set-admin' => ['subscription-settings.php', ['set-admin', '17', 'admin', self::ADMIN_PAYLOAD]];
        yield 'subscription-settings set-client' => ['subscription-settings.php', ['set-client', '17', 'cust1', self::CLIENT_PAYLOAD]];
        yield 'subscription-settings get-domain' => ['subscription-settings.php', ['get-domain', self::DOMAIN_GUID]];
        yield 'subscription-settings set-admin-domain' => ['subscription-settings.php', ['set-admin-domain', self::DOMAIN_GUID, 'admin', '{"rev": 3, "admin": {"archive": "off"}}']];
        yield 'subscription-settings set-client-domain' => ['subscription-settings.php', ['set-client-domain', self::DOMAIN_GUID, 'cust1', '{"rev": 0, "client": {"off": true}}']];
        yield 'archive-job archive now' => ['archive-job.php', [self::JOB_ID, 'archive', 'example.test', 'admin', '--domain', 'example.test']];
        yield 'archive-job check' => ['archive-job.php', ['--check', self::JOB_ID, 'purge-dry-run', 'example.test', 'admin', '--archive', 'a3f9c2e17b4d5a608']];
        yield 'archive-job result' => ['archive-job.php', ['--result', self::JOB_ID]];
        yield 'archive-read status' => ['archive-read.php', ['status', 'example.test', 'example.test']];
        yield 'archive-read points' => ['archive-read.php', ['points', 'example.test', 'example.test', '4']];
        yield 'archive-read list' => ['archive-read.php', ['list']];
        yield 'control info' => ['control.php', ['info']];
        yield 'control archive-get' => ['control.php', ['archive-get', '--subscription-id', '17', '--domain-id', '23']];
        yield 'control archive-end with every field' => ['control.php', ['archive-end', '--subscription-id', '17', '--subscription-name', 'example.test', '--domain-id', '17', '--domain-name', 'example.test', '--request-id', 'billing-54-end-20261106']];
        yield 'control usage' => ['control.php', ['usage']];
        yield 'control from the hook' => ['control.php', ['--call', self::CALL]];
        yield 'usage all' => ['usage.php', []];
        yield 'usage of a subscription' => ['usage.php', ['17']];
        yield 'usage of a domain' => ['usage.php', ['17', '23']];
        yield 'archive-read domains' => ['archive-read.php', ['domains', '17', 'example.test']];
        yield 'restore-run archive' => ['restore-run.php', array_merge([self::RESTORE_ID], self::archiveRestore())];
        yield 'restore-run archive of a run with dates' => ['restore-run.php', [self::RESTORE_ID, 'archive-restore', '--subscription', 'example.test', '--domain', 'shop.example.test', '--from', '12', '--into', 'alice@example.test', '--as-at', 'r20261106T030500Z-3fa8c2', '--since', '1790812800', '--before', '1793404800', '--request', self::RESTORE_ID]];
        yield 'restore-run archive check' => ['restore-run.php', array_merge(['--check', self::RESTORE_ID], self::archiveRestore())];
        yield 'restore-run archive by an administrator over the quota' => ['restore-run.php', array_merge([self::RESTORE_ID, '--admin'], self::archiveRestore(['--ignore-quota']))];
        yield 'coverage count server' => ['coverage.php', ['count', 'server']];
        yield 'coverage count switched on with an Except' => ['coverage.php', ['count', 'switched_on', '--except', self::COVERAGE_G1]];
        yield 'coverage count plans with every list' => ['coverage.php', ['count', 'plans', '--plan', self::COVERAGE_G1, '--plan', self::COVERAGE_G2, '--client', self::COVERAGE_G2, '--subscription', self::COVERAGE_G1, '--except', self::COVERAGE_G2]];
        yield 'coverage list clients' => ['coverage.php', ['list', 'clients', '--client', self::COVERAGE_G1]];
        yield 'coverage list subscriptions' => ['coverage.php', ['list', 'subscriptions', '--subscription', self::COVERAGE_G1]];
        yield 'coverage choices plans' => ['coverage.php', ['choices', 'plans']];
        yield 'coverage choices clients' => ['coverage.php', ['choices', 'clients']];
        yield 'coverage choices subscriptions' => ['coverage.php', ['choices', 'subscriptions']];
        yield 'coverage choices except of plans' => ['coverage.php', ['choices', 'except', 'plans', '--plan', self::COVERAGE_G1, '--except', self::COVERAGE_G2]];
    }

    /** @return list<string> */
    private static function archiveRestore(array $extra = [], string $request = self::RESTORE_ID): array
    {
        return array_merge(['archive-restore', '--subscription', 'example.test', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test',
            '--folder-guid', 'd588773410aced6ade0d0000d23dd890', '--request', $request], $extra);
    }

    /** What the hook hands over for {"archive-get": {"subscription_id": "17"}} from admin at 192.0.2.10. */
    private const CALL = '{"op":"617263686976652d676574","ops":1,"fields":[["737562736372697074696f6e5f6964","3137"]],"more":false,"caller_admin":true,"caller_login":"61646d696e","source_address":"3139322e302e322e3130"}';

    private const JOB_ID = 'j20261106T091200Z-3fa8c2';

    /** Two GUIDs as Plesk prints them, for coverage.php's flags. */
    private const COVERAGE_G1 = 'c5c5c5c5-0000-4000-8000-000000000005';
    private const COVERAGE_G2 = '7d1eb050-d9e7-11f1-9a94-063fd813c4b4';

    /**
     * @dataProvider allowedScripts
     * @param list<string> $args
     */
    public function testRootScriptsRunThroughRelicalRootAsArgv(string $script, array $args): void
    {
        self::assertSame(
            array_merge(Paths::rootCommand(), [$script], $args),
            Command::rootArgv($script, $args)
        );
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function refusedScripts(): iterable
    {
        yield 'unknown script' => ['inventory.php', []];
        yield 'post-install from the screens' => ['post-install.php', []];
        yield 'path in the name' => ['../scripts/cli.php', ['status']];
        yield 'argument to a no-argument script' => ['write-config.php', ['--force']];
        yield 'overview with a path' => ['overview.php', ['/etc/relical/ssh/id_ed25519']];
        yield 'show-pubkey is gone' => ['show-pubkey.php', []];
        yield 'log-tail with a count' => ['log-tail.php', ['1000']];
        yield 'hostkey without an action' => ['hostkey.php', []];
        yield 'hostkey unknown action' => ['hostkey.php', ['remove']];
        yield 'hostkey trust without a fingerprint' => ['hostkey.php', ['trust']];
        yield 'hostkey trust a bad fingerprint' => ['hostkey.php', ['trust', 'SHA256:x']];
        yield 'hostkey trust an option' => ['hostkey.php', ['trust', '-oProxyCommand=id']];
        yield 'hostkey scan with a host' => ['hostkey.php', ['scan', 'other.example.test']];
        yield 'hostkey trust twice' => ['hostkey.php', ['trust', self::FINGERPRINT, self::FINGERPRINT]];
        yield 'hostkey scan of a bad destination id' => ['hostkey.php', ['scan', 'storagebox']];
        yield 'hostkey scan of two destinations' => ['hostkey.php', ['scan', 'd1', 'd2']];
        yield 'hostkey trust for two destinations' => ['hostkey.php', ['trust', self::FINGERPRINT, 'd1', 'd2']];
        yield 'probe of a host' => ['probe.php', ['backup.example.test']];
        yield 'probe of two destinations' => ['probe.php', ['d1', 'd2']];
        yield 'coverage without an operation' => ['coverage.php', []];
        yield 'coverage of an unknown operation' => ['coverage.php', ['sum', 'server']];
        yield 'coverage count without a kind' => ['coverage.php', ['count']];
        yield 'coverage count of an unknown kind' => ['coverage.php', ['count', 'plan_item']];
        yield 'coverage choices of an unknown picker' => ['coverage.php', ['choices', 'domains']];
        yield 'coverage choices except without a kind' => ['coverage.php', ['choices', 'except']];
        yield 'coverage a flag without its GUID' => ['coverage.php', ['count', 'plans', '--plan']];
        yield 'coverage a GUID with a capital' => ['coverage.php', ['count', 'plans', '--plan', 'C5C5C5C5-0000-4000-8000-000000000005']];
        yield 'coverage two GUIDs joined by a comma' => ['coverage.php', ['count', 'plans', '--plan', self::COVERAGE_G1 . ',' . self::COVERAGE_G2]];
        yield 'coverage another flag' => ['coverage.php', ['count', 'server', '--all']];
        yield 'coverage a flag as a GUID' => ['coverage.php', ['count', 'plans', '--plan', '--except']];
        yield 'coverage a word where a flag goes' => ['coverage.php', ['count', 'server', self::COVERAGE_G1]];
        yield 'jobs without an operation' => ['jobs.php', []];
        yield 'jobs delete' => ['jobs.php', ['delete', 'j1']];
        yield 'jobs run' => ['jobs.php', ['run', 'j1']];
        yield 'jobs get of a path' => ['jobs.php', ['get', '../j1']];
        yield 'jobs get of an id the extension never gives' => ['jobs.php', ['get', 'jx']];
        yield 'jobs add with a bad login' => ['jobs.php', ['add', '-x', '{"name":"Website backup","sources":["files","db"],"leave_out_logs":true,"destination":"d1","runs":{"every":"daily","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":""},"keep":{"hourly":0,"daily":14,"weekly":8,"monthly":12,"last":0,"everything":false}}']];
        yield 'jobs add with a years line and no keep everything' => ['jobs.php', ['add', 'admin', '{"name":"M","whole_subscription":false,"sources":["files"],"leave_out_logs":true,"covers":{"kind":"server","items":[]},"except":[],"destination":"d1","runs":{"every":"daily","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":""},"keep":{"hourly":0,"daily":0,"weekly":0,"monthly":0,"yearly":2,"last":0}}']];
        yield 'jobs add with a keep line no table has' => ['jobs.php', ['add', 'admin', '{"name":"M","whole_subscription":false,"sources":["files"],"leave_out_logs":true,"covers":{"kind":"server","items":[]},"except":[],"destination":"d1","runs":{"every":"daily","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":""},"keep":{"hourly":0,"daily":0,"weekly":0,"monthly":0,"quarterly":2,"last":0,"everything":false}}']];
        yield 'jobs add every 5 hours' => ['jobs.php', ['add', 'admin', '{"name":"M","sources":["files"],"leave_out_logs":true,"destination":"d1","runs":{"every":"hours","hours":5,"minute":0,"at":"","weekday":"","month_day":""},"keep":{"hourly":0,"daily":14,"weekly":8,"monthly":12,"last":0,"everything":false}}']];
        yield 'jobs add on day 31' => ['jobs.php', ['add', 'admin', '{"name":"M","sources":["files"],"leave_out_logs":true,"destination":"d1","runs":{"every":"monthly","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":"31"},"keep":{"hourly":0,"daily":14,"weekly":8,"monthly":12,"last":0,"everything":false}}']];
        yield 'jobs add with keep everything not a tick' => ['jobs.php', ['add', 'admin', '{"name":"M","sources":["files"],"leave_out_logs":true,"destination":"d1","runs":{"every":"daily","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":""},"keep":{"hourly":0,"daily":14,"weekly":8,"monthly":12,"last":0,"everything":"yes"}}']];
        yield 'jobs set of the destination' => ['jobs.php', ['set', 'j1', 'admin', '{"rev":1,"name":"N","runs":{"every":"daily","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":""},"destination":"d2"}']];
        yield 'jobs set without runs' => ['jobs.php', ['set', 'j1', 'admin', '{"rev":1,"name":"N"}']];
        yield 'jobs set at minute 60' => ['jobs.php', ['set', 'j1', 'admin', '{"rev":1,"name":"N","runs":{"every":"hours","hours":1,"minute":60,"at":"","weekday":"","month_day":""}}']];
        yield 'jobs set without an id' => ['jobs.php', ['set', 'admin', '{"rev":1,"name":"N","runs":{"every":"daily","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":""}}']];
        yield 'jobs turn-off without a payload' => ['jobs.php', ['turn-off', 'j1', 'admin']];
        yield 'jobs turn-off with a name' => ['jobs.php', ['turn-off', 'j1', 'admin', '{"rev":1,"name":"N"}']];
        yield 'jobs turn-on without an id' => ['jobs.php', ['turn-on', 'admin', '{"rev":1}']];
        yield 'jobs turn-on of rev 0' => ['jobs.php', ['turn-on', 'j1', 'admin', '{"rev":0}']];
        yield 'jobs turn-on with a bad login' => ['jobs.php', ['turn-on', 'j1', '-x', '{"rev":1}']];
        yield 'destinations without an operation' => ['destinations.php', []];
        yield 'destinations remove' => ['destinations.php', ['remove', 'd1']];
        yield 'destinations get without an id' => ['destinations.php', ['get']];
        yield 'destinations get of a path' => ['destinations.php', ['get', '../d1']];
        yield 'destinations test-saved without a login' => ['destinations.php', ['test-saved', 'd1']];
        yield 'destinations test-saved with a bad login' => ['destinations.php', ['test-saved', 'd1', '-x']];
        yield 'destinations add with a bad login' => ['destinations.php', ['add', '-x', '{"name":"B","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}']];
        yield 'destinations add with an option as host' => ['destinations.php', ['add', 'admin', '{"name":"B","host":"-oProxyCommand=id","port":22,"user":"relical","path":"relical","fingerprint":""}']];
        yield 'destinations add with an extra key' => ['destinations.php', ['add', 'admin', '{"name":"B","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":"","owner":"client"}']];
        yield 'destinations add with a rev' => ['destinations.php', ['add', 'admin', '{"rev":1,"name":"B","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}']];
        yield 'destinations set without a rev' => ['destinations.php', ['set', 'd1', 'admin', '{"name":"B","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}']];
        yield 'destinations add with raw UTF-8' => ['destinations.php', ['add', 'admin', "{\"name\":\"B\xc3\xbcro\",\"host\":\"backup.example.test\",\"port\":22,\"user\":\"relical\",\"path\":\"relical\",\"fingerprint\":\"\"}"]];
        yield 'destinations scan with a bad fingerprint field' => ['destinations.php', ['test', '{"id":"","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":"SHA256:x"}']];
        yield 'cli not allowed' => ['cli.php', ['init']];
        yield 'cli probe' => ['cli.php', ['probe']];
        yield 'cli bad value' => ['cli.php', ['backup', '--subscription', '-x']];
        yield 'restore-run without an id' => ['restore-run.php', ['restore', '--subscription', 'example.test', '--unit', 'files']];
        yield 'restore-run archive over the quota by a customer' => ['restore-run.php', array_merge([self::RESTORE_ID], self::archiveRestore(['--ignore-quota']))];
        yield 'restore-run archive by its archive id' => ['restore-run.php', array_merge([self::RESTORE_ID], self::archiveRestore(['--archive', 'a3f9c2e17b4d5a608']))];
        yield 'restore-run archive into another account' => ['restore-run.php', array_merge([self::RESTORE_ID, '--admin'], self::archiveRestore(['--other-account-ok', '--confirm-account', 'cust0']))];
        yield 'restore-run archive under another request' => ['restore-run.php', array_merge([self::RESTORE_ID], self::archiveRestore([], '20261029120000-0123456789abcdef01234568'))];
        yield 'restore-run archive without its request' => ['restore-run.php', [self::RESTORE_ID, 'archive-restore', '--subscription', 'example.test', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test']];
        yield 'restore-run archive without the subscription' => ['restore-run.php', [self::RESTORE_ID, 'archive-restore', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--request', self::RESTORE_ID]];
        yield 'restore-run archive of the server' => ['restore-run.php', [self::RESTORE_ID, 'archive-restore', '--subscription', '_server', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--request', self::RESTORE_ID]];
        yield 'restore-run archive of a folder by its name' => ['restore-run.php', [self::RESTORE_ID, 'archive-restore', '--subscription', 'example.test', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--folder', 'INBOX.Sent', '--request', self::RESTORE_ID]];
        yield 'restore-run archive of a folder and a run' => ['restore-run.php', array_merge([self::RESTORE_ID], self::archiveRestore(['--as-at', 'r20261106T030500Z-3fa8c2']))];
        yield 'restore-run archive into a mailbox without its domain' => ['restore-run.php', [self::RESTORE_ID, 'archive-restore', '--subscription', 'example.test', '--domain', 'example.test', '--from', '4', '--into', 'bob', '--request', self::RESTORE_ID]];
        yield 'restore-run archive from mailbox 0' => ['restore-run.php', [self::RESTORE_ID, 'archive-restore', '--subscription', 'example.test', '--domain', 'example.test', '--from', '0', '--into', 'bob@example.test', '--request', self::RESTORE_ID]];
        yield 'restore-run archive with the dates the wrong way round' => ['restore-run.php', array_merge([self::RESTORE_ID], self::archiveRestore(['--since', '1793404800', '--before', '1790812800']))];
        yield 'restore-run archive encoded' => ['restore-run.php', RootArgs::encode([self::RESTORE_ID, 'archive-restore', '--subscription', 'example.test', '--domain', 'bücher.example.test', '--from', '4', '--into', 'bob@example.test', '--request', self::RESTORE_ID])];
        yield 'archive-read domains of the server' => ['archive-read.php', ['domains', '17', '_server']];
        yield 'restore-run with a bad id' => ['restore-run.php', ['../x', 'restore', '--subscription', 'example.test', '--unit', 'files']];
        yield 'restore-run with an upper-case id' => ['restore-run.php', ['20261029120000-ABCDEF0123456789ABCDEF01', 'restore', '--subscription', 'example.test', '--unit', 'files']];
        yield 'restore-run without a command' => ['restore-run.php', [self::RESTORE_ID]];
        yield 'restore-run admin without a command' => ['restore-run.php', [self::RESTORE_ID, '--admin']];
        yield 'restore-run admin in the wrong place' => ['restore-run.php', [self::RESTORE_ID, 'restore', '--admin', '--subscription', 'example.test', '--unit', 'files']];
        yield 'restore-run admin twice' => ['restore-run.php', [self::RESTORE_ID, '--admin', '--admin', 'restore', '--subscription', 'example.test', '--unit', 'files']];
        yield 'restore-run a backup' => ['restore-run.php', [self::RESTORE_ID, 'backup', '--subscription', 'example.test']];
        yield 'restore-run the panel configuration' => ['restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', '_server', '--unit', 'panel-config']];
        yield 'restore-run in _server' => ['restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', '_server', '--unit', 'files']];
        yield 'restore-run Plesk configuration of a job by a customer' => ['restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'panel-config', '--snapshot', 'abcdef12', '--job', 'j1']];
        yield 'restore-run check of Plesk configuration of a job by a customer' => ['restore-run.php', ['--check', self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'panel-config', '--snapshot', 'abcdef12', '--job', 'j1']];
        yield 'restore-run Plesk configuration without a job by an administrator' => ['restore-run.php', [self::RESTORE_ID, '--admin', 'restore', '--subscription', 'example.test', '--unit', 'panel-config', '--snapshot', 'abcdef12']];
        yield 'restore-run the server\'s Plesk configuration of a job by an administrator' => ['restore-run.php', [self::RESTORE_ID, '--admin', 'restore', '--subscription', '_server', '--unit', 'panel-config', '--snapshot', 'abcdef12', '--job', 'j1']];
        yield 'restore-run the server\'s Plesk configuration by an administrator' => ['restore-run.php', [self::RESTORE_ID, '--admin', 'restore', '--subscription', '_server', '--unit', 'panel-config']];
        yield 'restore-run the server\'s Plesk configuration of a point by an administrator' => ['restore-run.php', [self::RESTORE_ID, '--admin', 'restore', '--subscription', '_server', '--unit', 'panel-config', '--snapshot', 'abcdef12']];
        yield 'restore-run in _server by an administrator' => ['restore-run.php', [self::RESTORE_ID, '--admin', 'restore', '--subscription', '_server', '--unit', 'files']];
        yield 'restore-run without a unit' => ['restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--domain', 'example.test', '--mailbox', 'info']];
        yield 'restore-run a refused flag' => ['restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'files', '--database', 'x']];
        yield 'restore-run an option as a value' => ['restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'files', '--path', '-x']];
        yield 'restore-run check alone' => ['restore-run.php', ['--check']];
        yield 'restore-run check without a command' => ['restore-run.php', ['--check', self::RESTORE_ID]];
        yield 'restore-run check twice' => ['restore-run.php', ['--check', '--check', self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'files']];
        yield 'restore-run check after the id' => ['restore-run.php', [self::RESTORE_ID, '--check', 'restore', '--subscription', 'example.test', '--unit', 'files']];
        yield 'restore-run check of a backup' => ['restore-run.php', ['--check', self::RESTORE_ID, 'backup', '--subscription', 'example.test']];
        yield 'restore-result without an id' => ['restore-result.php', []];
        yield 'restore-result with a path' => ['restore-result.php', ['../../etc/shadow']];
        yield 'restore-result twice' => ['restore-result.php', [self::RESTORE_ID, self::RESTORE_ID]];
        yield 'restore-running of the server' => ['restore-running.php', ['_server']];
        yield 'run-all with an argument' => ['run-all.php', ['--all']];
        yield 'job-run without a job' => ['job-run.php', []];
        yield 'job-run with two jobs' => ['job-run.php', ['j1', 'j2']];
        yield 'job-run with a flag' => ['job-run.php', ['--all']];
        yield 'job-run with a shell word' => ['job-run.php', ["j1' ; id '"]];
        yield 'escrow-run with a dry run' => ['escrow-run.php', ['--dry-run']];
        yield 'escrow-run with a recipient' => ['escrow-run.php', ['age1g7apd8qgl6d74hu449egryzhlexa042ru6pk3agas24kvz24epjq8tk7kj']];
        yield 'escrow-run with an empty argument' => ['escrow-run.php', ['']];
        yield 'restore-running without a subscription' => ['restore-running.php', []];
        yield 'restore-running with a path' => ['restore-running.php', ['../x']];
        yield 'restore-read nothing' => ['restore-read.php', []];
        yield 'restore-read status' => ['restore-read.php', ['status']];
        yield 'restore-read the server' => ['restore-read.php', ['snapshots', '_server']];
        yield 'restore-read snapshots with a unit' => ['restore-read.php', ['snapshots', 'example.test', 'mail']];
        yield 'restore-read ls latest' => ['restore-read.php', ['ls', 'example.test', 'latest']];
        yield 'restore-read ls without a snapshot' => ['restore-read.php', ['ls', 'example.test']];
        yield 'restore-read ls climbing' => ['restore-read.php', ['ls', 'example.test', 'abcdef12', 'httpdocs/../..']];
        yield 'restore-read ls absolute' => ['restore-read.php', ['ls', 'example.test', 'abcdef12', '/etc']];
        yield 'restore-read ls an option' => ['restore-read.php', ['ls', 'example.test', 'abcdef12', '-x']];
        yield 'restore-read ls too much' => ['restore-read.php', ['ls', 'example.test', 'abcdef12', 'a', 'b']];
        yield 'restore-read the jobs of the server' => ['restore-read.php', ['jobs', '_server']];
        yield 'restore-read the jobs of nothing' => ['restore-read.php', ['jobs']];
        yield 'restore-read the jobs and more' => ['restore-read.php', ['jobs', 'example.test', 'j1']];
        yield 'restore-read the jobs of a job' => ['restore-read.php', ['jobs', 'example.test', '--job', 'j1']];
        yield 'restore-read mailboxes of a job' => ['restore-read.php', ['mailboxes', 'example.test', '--job', 'j1']];
        yield 'restore-read snapshots of a bad job' => ['restore-read.php', ['snapshots', 'example.test', '--job', 'J1']];
        yield 'restore-read snapshots of a task' => ['restore-read.php', ['snapshots', 'example.test', '--job', self::JOB_ID]];
        yield 'restore-read snapshots, job without its id' => ['restore-read.php', ['snapshots', 'example.test', '--job']];
        yield 'restore-read snapshots, job twice' => ['restore-read.php', ['snapshots', 'example.test', '--job', 'j1', '--job', 'j1']];
        yield 'restore-read snapshots, job first' => ['restore-read.php', ['--job', 'j1', 'snapshots', 'example.test']];
        yield 'restore-read ls, job in the middle' => ['restore-read.php', ['ls', 'example.test', '--job', 'j1', 'abcdef12']];
        yield 'restore-run files of a bad job' => ['restore-run.php', [self::RESTORE_ID, '--admin', 'restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', 'abcdef12', '--job', 'j1/..']];
        yield 'cache-clear the server' => ['cache-clear.php', ['_server']];
        yield 'cache-clear two' => ['cache-clear.php', ['example.test', 'other.example.test']];
        yield 'control nothing' => ['control.php', []];
        yield 'control an unknown operation' => ['control.php', ['archive-purge', '--subscription-id', '17', '--domain-id', '17']];
        yield 'control a request id starting with "-"' => ['control.php', ['archive-get', '--subscription-id', '17', '--domain-id', '17', '--request-id', '-x']];
        yield 'control a request id with a space' => ['control.php', ['archive-get', '--subscription-id', '17', '--domain-id', '17', '--request-id', 'a b']];
        yield 'control a request id over 128' => ['control.php', ['archive-get', '--subscription-id', '17', '--domain-id', '17', '--request-id', str_repeat('a', 129)]];
        yield 'control a leading zero' => ['control.php', ['archive-get', '--subscription-id', '017', '--domain-id', '17']];
        yield 'control an upper-case name' => ['control.php', ['subscription-get', '--subscription-name', 'Example.test']];
        yield 'control a field twice' => ['control.php', ['archive-get', '--subscription-id', '17', '--subscription-id', '18', '--domain-id', '17']];
        yield 'control a field without its value' => ['control.php', ['archive-get', '--subscription-id']];
        yield 'control an unknown flag' => ['control.php', ['archive-get', '--subscription-id', '17', '--domain-id', '17', '--force', 'yes']];
        yield 'control a flag written with "_"' => ['control.php', ['archive-get', '--subscription_id', '17']];
        yield 'control the operation after a flag' => ['control.php', ['--subscription-id', '17', 'info']];
        yield 'control --call without its argument' => ['control.php', ['--call']];
        yield 'control --call with another' => ['control.php', ['--call', self::CALL, 'info']];
        yield 'control --call with raw text' => ['control.php', ['--call', '{"op":"archive-get"}']];
        yield 'usage three ids' => ['usage.php', ['17', '23', '1']];
        yield 'usage a name' => ['usage.php', ['example.test']];
        yield 'usage a leading zero' => ['usage.php', ['017']];
        yield 'usage an option' => ['usage.php', ['--all']];
        yield 'subscription-settings nothing' => ['subscription-settings.php', []];
        yield 'subscription-settings an unknown operation' => ['subscription-settings.php', ['delete', '17']];
        yield 'subscription-settings get by name' => ['subscription-settings.php', ['get', 'example.test']];
        yield 'subscription-settings get a path' => ['subscription-settings.php', ['get', '../17']];
        yield 'subscription-settings get with a leading zero' => ['subscription-settings.php', ['get', '017']];
        yield 'subscription-settings get twice' => ['subscription-settings.php', ['get', '17', '18']];
        yield 'subscription-settings get-domain an upper-case GUID' => ['subscription-settings.php', ['get-domain', strtoupper(self::DOMAIN_GUID)]];
        yield 'subscription-settings get-domain a path' => ['subscription-settings.php', ['get-domain', '../domains/x']];
        yield 'subscription-settings get-domain by id' => ['subscription-settings.php', ['get-domain', '23']];
        yield 'subscription-settings set-admin without an actor' => ['subscription-settings.php', ['set-admin', '17', self::ADMIN_PAYLOAD]];
        yield 'subscription-settings set-admin with a client payload' => ['subscription-settings.php', ['set-admin', '17', 'admin', self::CLIENT_PAYLOAD]];
        yield 'subscription-settings set-client with an administrator payload' => ['subscription-settings.php', ['set-client', '17', 'cust1', self::ADMIN_PAYLOAD]];
        yield 'subscription-settings set-client an actor that is an option' => ['subscription-settings.php', ['set-client', '17', '-x', self::CLIENT_PAYLOAD]];
        yield 'subscription-settings set-client a payload that is not JSON' => ['subscription-settings.php', ['set-client', '17', 'cust1', 'mode=copy']];
        yield 'subscription-settings set-client-domain with an administrator payload' => ['subscription-settings.php', ['set-client-domain', self::DOMAIN_GUID, 'cust1', '{"rev": 0, "admin": {"archive": "on"}}']];
        yield 'subscription-settings set-admin-domain by subscription id' => ['subscription-settings.php', ['set-admin-domain', '17', 'admin', '{"rev": 0, "admin": {"archive": "on"}}']];
        yield 'archive-job nothing' => ['archive-job.php', []];
        yield 'archive-job the hourly run' => ['archive-job.php', [self::JOB_ID, 'archive', 'example.test', 'admin', '--due']];
        yield 'archive-job an unknown kind' => ['archive-job.php', [self::JOB_ID, 'restore', 'example.test', 'admin', '--subscription', 'example.test']];
        yield 'archive-job a bad id' => ['archive-job.php', ['j1', 'archive', 'example.test', 'admin', '--domain', 'example.test']];
        yield 'archive-read nothing' => ['archive-read.php', []];
        yield 'archive-read the server' => ['archive-read.php', ['status', '_server', 'example.test']];
    }

    private const DOMAIN_GUID = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
    private const ADMIN_PAYLOAD = '{"rev": 7, "admin": {"mode": null, "age_days": null, "keep_flagged": null, "interval_hours": null, "backup_retention": null, "locks": ["mode"], "frozen": false}}';
    private const CLIENT_PAYLOAD = '{"rev": 7, "client": {"mode": "copy-delete", "age_days": 730, "interval_hours": 12, "backup_last": 40, "single_copy_ack": true}}';

    /** @return iterable<string, array{list<string>}> */
    public static function settingsArgumentsWithNonASCII(): iterable
    {
        yield 'the subscription id' => [['get', '1७']];
        yield 'the GUID' => [['get-domain', '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4ď']];
        yield 'the operation' => [['gét', '17']];
        yield 'the actor' => [['set-client', '17', 'cüst1', self::CLIENT_PAYLOAD]];
        yield 'the payload' => [['set-client', '17', 'cust1', str_replace('"copy-delete"', '"cöpy"', self::CLIENT_PAYLOAD)]];
    }

    /**
     * The ASCII rule of the new root script: every argument is an
     * identifier with an ASCII pattern or ASCII JSON, so a value that is not
     * ASCII is refused raw, and refused encoded too: the script takes no
     * free text and does not decode RootArgs, so the encoded value arrives
     * as a word starting with "-".
     *
     * @dataProvider settingsArgumentsWithNonASCII
     * @param list<string> $args
     */
    public function testTheSettingsScriptRefusesNonASCIIRawAndEncoded(array $args): void
    {
        foreach ([$args, RootArgs::encode($args)] as $sent) {
            try {
                Command::scriptArgs('subscription-settings.php', $sent);
                self::fail('accepted: ' . implode(' ', $sent));
            } catch (InvalidArgumentException $e) {
                self::assertDoesNotMatchRegularExpression('/[^\x20-\x7e]/', $e->getMessage());
            }
        }
        self::assertNotSame($args, RootArgs::encode($args), 'the encoded form differs');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function controlArgumentsWithNonASCII(): iterable
    {
        yield 'control the subscription id' => ['control.php', ['archive-get', '--subscription-id', '1७', '--domain-id', '17']];
        yield 'control the domain name' => ['control.php', ['archive-get', '--subscription-id', '17', '--domain-name', 'bücher.example.test']];
        yield 'control the request id' => ['control.php', ['archive-get', '--subscription-id', '17', '--domain-id', '17', '--request-id', 'billing-ü']];
        yield 'control the operation' => ['control.php', ['archive-gét', '--subscription-id', '17', '--domain-id', '17']];
        yield 'control the argument of --call' => ['control.php', ['--call', str_replace('"ops"', '"öps"', self::CALL)]];
        yield 'usage the id' => ['usage.php', ['1७']];
    }

    /**
     * control.php and usage.php take no free text (delta, E1): a value that
     * is not ASCII is refused raw, and refused encoded too, since neither
     * decodes RootArgs and the encoded value arrives starting with "-".
     *
     * @dataProvider controlArgumentsWithNonASCII
     * @param list<string> $args
     */
    public function testTheControlScriptsRefuseNonASCIIRawAndEncoded(string $script, array $args): void
    {
        foreach ([$args, RootArgs::encode($args)] as $sent) {
            try {
                Command::scriptArgs($script, $sent);
                self::fail('accepted: ' . implode(' ', $sent));
            } catch (InvalidArgumentException $e) {
                self::assertDoesNotMatchRegularExpression('/[^\x20-\x7e]/', $e->getMessage());
            }
        }
        self::assertNotSame($args, RootArgs::encode($args), 'the encoded form differs');
    }

    /** @return iterable<string, array{string}> */
    public static function payloadsOnlyTheTextRuleRefuses(): iterable
    {
        $ok = self::CLIENT_PAYLOAD;
        yield 'non-ASCII in an unknown key' => [substr($ok, 0, -1) . ', "' . "\u{e9}" . '": 1}'];
        yield 'non-ASCII in a known key' => [str_replace('"mode"', '"m' . "\u{f6}" . 'de"', $ok)];
        yield 'a no-break space between tokens' => [str_replace(', "client"', ",\u{a0}\"client\"", $ok)];
        yield 'a tab between tokens' => [str_replace(', "client"', ",\t\"client\"", $ok)];
        yield 'a newline at the end' => [$ok . "\n"];
        yield 'one byte over 4 KiB' => [substr($ok, 0, -1) . str_repeat(' ', 4097 - strlen($ok)) . '}'];
    }

    /**
     * The payload's own text rule (printable ASCII, at most 4096 bytes),
     * with payloads that every other check would let through or refuse
     * with another message.
     *
     * @dataProvider payloadsOnlyTheTextRuleRefuses
     */
    public function testTheSettingsPayloadIsPrintableASCIIOfAtMost4KiB(string $payload): void
    {
        try {
            Command::scriptArgs('subscription-settings.php', ['set-client', '17', 'cust1', $payload]);
            self::fail('accepted');
        } catch (InvalidArgumentException $e) {
            self::assertSame('the settings must be JSON of at most 4096 bytes of printable ASCII', $e->getMessage());
        }
    }

    public function testASettingsPayloadOfExactly4KiBIsAccepted(): void
    {
        $payload = substr(self::CLIENT_PAYLOAD, 0, -1) . str_repeat(' ', 4096 - strlen(self::CLIENT_PAYLOAD)) . '}';
        self::assertSame(4096, strlen($payload));
        self::assertSame(['set-client', '17', 'cust1', $payload], Command::scriptArgs('subscription-settings.php', ['set-client', '17', 'cust1', $payload]));
    }

    public function testTheSettingsScriptTakesNoFreeText(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/subscription-settings.php');
        self::assertStringNotContainsString('RootArgs::decode', $source);
        self::assertStringContainsString("Command::scriptArgs('subscription-settings.php', array_slice(\$argv, 1))", $source);
        self::assertStringContainsString("ScriptIO::requireRoot('subscription-settings.php')", $source);
    }

    /**
     * A subscription's Plesk configuration is read from a job only, the
     * server's never from a job, and a subscription's is the
     * administrator's: customers are refused it (task S4-C2).
     *
     * @return iterable<string, array{list<string>, string}>
     */
    public static function panelConfigRefusals(): iterable
    {
        $noJob = 'the panel-config unit of a subscription is read from a job only; give --job';
        yield 'restore without a job' => [['restore', '--subscription', 'example.test', '--unit', 'panel-config'], $noJob];
        yield 'snapshots without a job' => [['snapshots', '--subscription', 'example.test', '--unit', 'panel-config'], $noJob];
        yield 'backup of a subscription' => [['backup', '--subscription', 'example.test', '--unit', 'panel-config'], 'the panel-config unit belongs to the _server subscription only'];
        yield 'restore of the server from a job' => [['restore', '--subscription', '_server', '--unit', 'panel-config', '--job', 'j1'], 'the server\'s panel configuration is not a job\'s'];
        yield 'files of the server from a job' => [['restore', '--subscription', '_server', '--unit', 'files', '--job', 'j1'], 'the panel-config unit belongs to the _server subscription only'];
    }

    /**
     * @dataProvider panelConfigRefusals
     * @param list<string> $args
     */
    public function testPanelConfigRefusalsNameWhat(array $args, string $message): void
    {
        try {
            Command::parse($args);
            self::fail('accepted');
        } catch (InvalidArgumentException $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    public function testCustomersAreRefusedASubscriptionsPanelConfig(): void
    {
        try {
            Command::customerRestore(['restore', '--subscription', 'example.test', '--unit', 'panel-config', '--job', 'j1']);
            self::fail('accepted');
        } catch (InvalidArgumentException $e) {
            self::assertSame('unit must be one of mail, files, db', $e->getMessage());
        }
        // The same arguments are the administrator's through parse.
        self::assertSame(
            array_merge(self::PREFIX, ['restore', '--subscription', 'example.test', '--unit', 'panel-config', '--job', 'j1']),
            self::argv(['restore', '--subscription', 'example.test', '--unit', 'panel-config', '--job', 'j1'])
        );
    }

    /**
     * An administrator's restore (restore-run.php with --admin): what a
     * customer may restore, and a subscription's Plesk configuration from
     * a job (rule 26; SCREENS-4 7); never `_server`, never the Plesk
     * configuration without a job, and nothing that is not a restore.
     */
    public function testAnAdministratorsRestoreAddsAJobsPleskConfiguration(): void
    {
        $config = ['restore', '--subscription', 'example.test', '--unit', 'panel-config', '--snapshot', 'abcdef12', '--job', 'j1'];
        self::assertSame($config, Command::adminRestore($config));
        foreach ([
            ['restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', 'abcdef12', '--path', 'httpdocs'],
            ['restore', '--subscription', 'example.test', '--unit', 'db', '--database', 'example_wp', '--snapshot', 'abcdef12', '--job', 'j1'],
            ['restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'example.test', '--mailbox', 'info', '--snapshot', 'abcdef12'],
        ] as $args) {
            self::assertSame(Command::customerRestore($args), Command::adminRestore($args));
        }
        $refused = [
            'without a job' => [['restore', '--subscription', 'example.test', '--unit', 'panel-config', '--snapshot', 'abcdef12'], 'the panel-config unit of a subscription is read from a job only; give --job'],
            'of the server with a job' => [['restore', '--subscription', '_server', '--unit', 'panel-config', '--snapshot', 'abcdef12', '--job', 'j1'], null],
            'of the server' => [['restore', '--subscription', '_server', '--unit', 'panel-config'], null],
            'of the server with a point and no job' => [['restore', '--subscription', '_server', '--unit', 'panel-config', '--snapshot', 'abcdef12'], 'domain must be a lower-case domain name'],
            'files of the server' => [['restore', '--subscription', '_server', '--unit', 'files'], null],
            'a backup' => [['backup', '--subscription', 'example.test', '--unit', 'panel-config'], 'only a restore can be started here'],
            'a flag the restore does not take' => [['restore', '--subscription', 'example.test', '--unit', 'panel-config', '--job', 'j1', '--path', 'x'], null],
        ];
        foreach ($refused as $name => [$args, $message]) {
            try {
                Command::adminRestore($args);
                self::fail($name . ': accepted');
            } catch (InvalidArgumentException $e) {
                if ($message !== null) {
                    self::assertSame($message, $e->getMessage(), $name);
                }
            }
        }
        // Customers are refused as before.
        try {
            Command::customerRestore($config);
            self::fail('a customer\'s Plesk configuration restore was accepted');
        } catch (InvalidArgumentException $e) {
            self::assertSame('unit must be one of mail, files, db', $e->getMessage());
        }
    }

    /**
     * restore-read.php names a job with `--job <id>` last; the core gets it
     * last as well, and every 0.3.0 read keeps its 0.3.0 arguments.
     */
    public function testTheReadsOfAJobCarryTheJob(): void
    {
        self::assertSame(['snapshots', '--subscription', 'example.test', '--job', 'j1'], Command::readCliArgs(['snapshots', 'example.test', '--job', 'j1']));
        self::assertSame(['ls', '--subscription', 'example.test', '--snapshot', 'abcdef12', '--job', 'j1'], Command::readCliArgs(['ls', 'example.test', 'abcdef12', '--job', 'j1']));
        self::assertSame(['ls', '--subscription', 'example.test', '--snapshot', 'abcdef12', '--path', 'httpdocs/a', '--job', 'j1'], Command::readCliArgs(['ls', 'example.test', 'abcdef12', 'httpdocs/a', '--job', 'j1']));
        self::assertSame(['snapshots', '--subscription', 'example.test'], Command::readCliArgs(['snapshots', 'example.test']));
        self::assertSame(['ls', '--subscription', 'example.test', '--snapshot', 'abcdef12', '--path', 'httpdocs'], Command::readCliArgs(['ls', 'example.test', 'abcdef12', 'httpdocs']));

        self::assertSame([['snapshots', 'example.test'], 'j1'], Command::readJob(['snapshots', 'example.test', '--job', 'j1']));
        self::assertSame([['ls', 'example.test', 'abcdef12', 'httpdocs'], 'j1'], Command::readJob(['ls', 'example.test', 'abcdef12', 'httpdocs', '--job', 'j1']));
        self::assertSame([['ls', 'example.test', 'abcdef12'], ''], Command::readJob(['ls', 'example.test', 'abcdef12']));
        self::assertSame([['jobs', 'example.test'], ''], Command::readJob(['jobs', 'example.test']));

        // The job list is answered by restore-read.php itself, never by the core.
        try {
            Command::readCliArgs(['jobs', 'example.test']);
            self::fail('jobs reached the core');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('restore-read.php takes', $e->getMessage());
        }
    }

    /**
     * coverage.php's refusals each name what was refused (task S4-E4a),
     * and the script refuses them as the panel user, before it reads
     * anything or asks for root.
     *
     * @return iterable<string, array{list<string>, string}>
     */
    public static function coverageRefusals(): iterable
    {
        yield 'no operation' => [[], 'coverage.php takes count <kind>, list <kind> or choices <picker>'];
        yield 'an unknown operation' => [['sum'], 'coverage.php takes count <kind>, list <kind> or choices <picker>, not "sum"'];
        yield 'no kind' => [['count'], 'coverage.php count takes a kind: server, switched_on, plans, clients, subscriptions'];
        yield 'an unknown kind' => [['list', 'plan_item'], 'coverage.php list takes a kind: server, switched_on, plans, clients, subscriptions, not "plan_item"'];
        yield 'an unknown picker' => [['choices', 'domains'], 'coverage.php choices takes a picker: plans, clients, subscriptions, except, not "domains"'];
        yield 'except without its kind' => [['choices', 'except'], 'coverage.php choices except takes a kind: server, switched_on, plans, clients, subscriptions'];
        yield 'a flag without its GUID' => [['count', 'plans', '--plan'], '--plan takes a GUID'];
        yield 'a flag followed by a flag' => [['count', 'plans', '--client', '--plan'], '--client takes a GUID in lower case, not "--plan"'];
        yield 'a capital' => [['count', 'plans', '--plan', 'C5C5C5C5-0000-4000-8000-000000000005'], '--plan takes a GUID in lower case, not "C5C5C5C5-0000-4000-8000-000000000005"'];
        yield 'a comma' => [['count', 'plans', '--except', self::COVERAGE_G1 . ',' . self::COVERAGE_G2], '--except takes a GUID in lower case, not "' . self::COVERAGE_G1 . ',' . self::COVERAGE_G2 . '"'];
        yield 'another flag' => [['count', 'server', '--all'], 'coverage.php does not take "--all"; it takes --plan, --client, --subscription and --except'];
    }

    /**
     * @dataProvider coverageRefusals
     * @param list<string> $args
     */
    public function testCoverageArgumentsAreRefusedNamingWhat(array $args, string $message): void
    {
        try {
            Command::scriptArgs('coverage.php', $args);
            self::fail('accepted');
        } catch (InvalidArgumentException $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    public function testCoverageArgumentsReadAsTheirParts(): void
    {
        self::assertSame(
            ['op' => 'count', 'kind' => 'plans', 'picker' => '', 'plans' => [self::COVERAGE_G1, self::COVERAGE_G2], 'clients' => [], 'subscriptions' => [self::COVERAGE_G2], 'except' => [self::COVERAGE_G1]],
            Command::coverageArgs(['count', 'plans', '--plan', self::COVERAGE_G1, '--except', self::COVERAGE_G1, '--plan', self::COVERAGE_G2, '--subscription', self::COVERAGE_G2, '--plan', self::COVERAGE_G1])
        );
        self::assertSame(
            ['op' => 'choices', 'kind' => 'clients', 'picker' => 'except', 'plans' => [], 'clients' => [self::COVERAGE_G1], 'subscriptions' => [], 'except' => []],
            Command::coverageArgs(['choices', 'except', 'clients', '--client', self::COVERAGE_G1])
        );
        self::assertSame(
            ['op' => 'choices', 'kind' => '', 'picker' => 'plans', 'plans' => [], 'clients' => [], 'subscriptions' => [], 'except' => []],
            Command::coverageArgs(['choices', 'plans'])
        );
        // The kinds are the radios of Add a job.
        self::assertSame(array_keys(\Noiz\Relical\BackupJobsView::COVERS_MODES), Command::COVERAGE_KINDS);

        $script = (string) file_get_contents(__DIR__ . '/../plib/scripts/coverage.php');
        self::assertLessThan(
            strpos($script, "ScriptIO::requireRoot('coverage.php')"),
            strpos($script, "Command::scriptArgs('coverage.php', RootArgs::decode(array_slice(\$argv, 1)))")
        );
        $result = Process::capture([PHP_BINARY, __DIR__ . '/../plib/scripts/coverage.php', 'count', 'plans', '--plan', 'C5'], 10);
        self::assertSame(2, $result['code']);
        self::assertSame('{"error":"refused: --plan takes a GUID in lower case, not \"C5\""}' . "\n", $result['stdout']);
    }

    public function testEveryScriptOfTheScreensHasItsOwnArgumentRule(): void
    {
        // The three allow-lists: relical-root's case (above), SCRIPTS, and
        // scriptArgs(). A script missing from scriptArgs() would fall to
        // "takes no arguments", so the ones that take arguments are named.
        $source = (string) file_get_contents(__DIR__ . '/../plib/library/Relical/Command.php');
        $noArguments = ['write-config.php', 'install-timers.php', 'overview.php', 'log-tail.php', 'running.php', 'run-all.php', 'escrow-run.php'];
        foreach (Command::SCRIPTS as $script) {
            $hasCase = str_contains($source, "case '" . $script . "':");
            self::assertSame(!in_array($script, $noArguments, true), $hasCase, $script);
        }
        self::assertContains('subscription-settings.php', Command::SCRIPTS);
        self::assertContains('destinations.php', Command::SCRIPTS);
        self::assertContains('jobs.php', Command::SCRIPTS);
        self::assertContains('job-run.php', Command::SCRIPTS);
    }

    public function testTheJobsScriptChecksItsArgumentsBeforeRootAndWritesTheConfigurationAfterASave(): void
    {
        $jobs = (string) file_get_contents(__DIR__ . '/../plib/scripts/jobs.php');
        self::assertStringNotContainsString('RootArgs::decode', $jobs);
        self::assertLessThan(
            strpos($jobs, "ScriptIO::requireRoot('jobs.php')"),
            strpos($jobs, "Command::scriptArgs('jobs.php', array_slice(\$argv, 1))")
        );
        // What it answers after a save, and that only a stored record
        // writes the configuration: JobsScriptTest.

        $result = Process::capture([PHP_BINARY, __DIR__ . '/../plib/scripts/jobs.php', 'delete', 'j1'], 10);
        self::assertSame(2, $result['code']);
        self::assertStringContainsString('refused: jobs.php takes list, get, add, set, turn-off, turn-on', $result['stdout']);
    }

    /**
     * "job" means a backup job in Command.php: the long archive operations'
     * id is a task id (Command::taskId), and the old name is gone.
     */
    public function testTheArchiveOperationsIdIsATaskIdEverywhere(): void
    {
        $root = dirname(__DIR__);
        $hits = [];
        foreach (['plib', 'tests', 'htdocs'] as $dir) {
            if (!is_dir($root . '/' . $dir)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $source = (string) file_get_contents((string) $file);
                if (str_contains($source, 'Command::' . 'jobId(') || str_contains($source, 'function ' . 'jobId(')) {
                    $hits[] = (string) $file;
                }
            }
        }
        self::assertSame([], $hits);
        self::assertSame('j20261106T030500Z-3fa8c2', Command::taskId('j20261106T030500Z-3fa8c2'));
    }

    public function testTheDestinationScriptsKeepTheir030CallWithoutADestinationId(): void
    {
        // What they do with or without an id is DestinationCheck's (DestinationCheckTest).
        foreach (['hostkey.php', 'probe.php'] as $script) {
            $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/' . $script);
            self::assertStringContainsString('DestinationCheck::fromPlesk()', $source, $script);
            self::assertStringNotContainsString('RootArgs::decode', $source, $script);
            $args = strpos($source, "Command::scriptArgs('" . $script . "', array_slice(\$argv, 1))");
            $root = strpos($source, "ScriptIO::requireRoot('" . $script . "')");
            self::assertNotFalse($args, $script);
            self::assertNotFalse($root, $script);
            self::assertLessThan($root, $args, $script);
        }
        $destinations = (string) file_get_contents(__DIR__ . '/../plib/scripts/destinations.php');
        self::assertStringNotContainsString('RootArgs::decode', $destinations);
        self::assertLessThan(
            strpos($destinations, "ScriptIO::requireRoot('destinations.php')"),
            strpos($destinations, "Command::scriptArgs('destinations.php', array_slice(\$argv, 1))")
        );

        // Refused as the panel user, before anything runs.
        foreach ([['hostkey.php', ['scan', 'other.example.test']], ['probe.php', ['d1', 'd2']], ['destinations.php', ['remove', 'd1']]] as [$script, $args]) {
            $result = Process::capture(array_merge([PHP_BINARY, __DIR__ . '/../plib/scripts/' . $script], $args), 10);
            self::assertSame(2, $result['code'], $script);
            self::assertStringContainsString('refused', $result['stdout'] . $result['stderr'], $script);
        }
    }

    /**
     * @dataProvider refusedScripts
     * @param list<string> $args
     */
    public function testRootScriptArgumentsAreRefused(string $script, array $args): void
    {
        $this->expectException(InvalidArgumentException::class);
        Command::rootArgv($script, $args);
    }

    /**
     * jobs.php payloads of slice 3 (task S3-E5a): add takes the whole
     * subscription and Mail, a part not built is refused; set takes
     * exactly rev, name, runs and leave_out_logs.
     *
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function jobRecordPayloads(): iterable
    {
        $add = static fn (string $whole, string $sources): array => ['add', 'admin', '{"name":"M","whole_subscription":' . $whole . ',"sources":' . $sources . ',"leave_out_logs":true,"covers":{"kind":"server","items":[]},"except":[],"destination":"d1","runs":{"every":"daily","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":""},"keep":{"hourly":0,"daily":14,"weekly":8,"monthly":12,"last":0,"everything":false}}'];
        $runs = '{"every":"daily","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":""}';
        yield 'add the whole subscription' => [$add('true', '["files","db","mail"]'), true];
        yield 'add mail and files' => [$add('false', '["mail","files"]'), true];
        // Slice 4 (S4-E5a): Plesk configuration is a part a job may hold.
        yield 'add plesk configuration' => [$add('false', '["panel-config"]'), true];
        yield 'add the whole subscription with plesk configuration' => [$add('true', '["files","db","mail","panel-config"]'), true];
        yield 'add server settings' => [$add('false', '["files","server-settings"]'), false];
        yield 'add extra folders' => [$add('true', '["files","db","mail","extra-folders"]'), false];
        yield 'add whole subscription not a tick' => [$add('"yes"', '["files"]'), false];
        yield 'add without whole subscription' => [['add', 'admin', '{"name":"M","sources":["files"],"leave_out_logs":true,"destination":"d1","runs":' . $runs . ',"keep":{"hourly":0,"daily":14,"weekly":8,"monthly":12,"last":0,"everything":false}}'], false];
        yield 'set with leave out logs' => [['set', 'j1', 'admin', '{"rev":1,"name":"N","runs":' . $runs . ',"leave_out_logs":false}'], true];
        yield 'set without leave out logs' => [['set', 'j1', 'admin', '{"rev":1,"name":"N","runs":' . $runs . '}'], false];
        yield 'set with leave out logs not a tick' => [['set', 'j1', 'admin', '{"rev":1,"name":"N","runs":' . $runs . ',"leave_out_logs":1}'], false];
        yield 'add without covers' => [['add', 'admin', '{"name":"M","whole_subscription":false,"sources":["files"],"leave_out_logs":true,"except":[],"destination":"d1","runs":' . $runs . ',"keep":{"hourly":0,"daily":14,"weekly":8,"monthly":12,"last":0,"everything":false}}'], false];
        yield 'add service plans with except' => [['add', 'admin', '{"name":"M","whole_subscription":false,"sources":["files"],"leave_out_logs":true,"covers":{"kind":"plans","items":["7d1e0000-0000-4000-8000-000000000001"]},"except":["6f1c2d3e-0000-4000-8000-000000000003"],"destination":"d1","runs":' . $runs . ',"keep":{"hourly":0,"daily":14,"weekly":8,"monthly":12,"last":0,"everything":false}}'], true];
        yield 'set of the whole subscription' => [['set', 'j1', 'admin', '{"rev":1,"name":"N","runs":' . $runs . ',"leave_out_logs":true,"whole_subscription":true}'], false];
    }

    /**
     * @dataProvider jobRecordPayloads
     * @param list<string> $args
     */
    public function testJobsPhpTakesTheSlice3PayloadsAndRefusesPartsNotBuilt(array $args, bool $allowed): void
    {
        if (!$allowed) {
            $this->expectException(InvalidArgumentException::class);
        }
        self::assertSame(array_merge(Paths::rootCommand(), ['jobs.php'], $args), Command::rootArgv('jobs.php', $args));
    }

    /**
     * destinations.php payloads with a type (slice 3): without one, read
     * exactly as releases 1 to 3 sent them (allowedScripts); "sftp" adds
     * only the type; "folder" takes exactly its own keys.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function typedDestinationPayloads(): iterable
    {
        yield 'test of an SFTP server' => [['test', '{"type":"sftp","id":"","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}']];
        yield 'add of an SFTP server' => [['add', 'admin', '{"type":"sftp","name":"Box","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":"' . self::FINGERPRINT . '"}']];
        yield 'set of an SFTP server' => [['set', 'd1', 'admin', '{"type":"sftp","rev":2,"name":"Box","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}']];
        yield 'test of a folder' => [['test', '{"type":"folder","id":"","path":"/var/backups/relical"}']];
        yield 'test of a saved folder' => [['test', '{"type":"folder","id":"d2","path":"/var/backups/relical"}']];
        yield 'add of a folder' => [['add', 'admin', '{"type":"folder","name":"Local disk","path":"/var/backups/relical"}']];
        yield 'set of a folder' => [['set', 'd2', 'admin', '{"type":"folder","rev":1,"name":"Local disk","path":"/mnt/disk1/relical"}']];
    }

    /**
     * @dataProvider typedDestinationPayloads
     * @param list<string> $args
     */
    public function testDestinationPayloadsTakeTheirType(array $args): void
    {
        self::assertSame($args, Command::destinationsArgs($args));
        self::assertSame(array_merge(Paths::rootCommand(), ['destinations.php'], $args), Command::rootArgv('destinations.php', $args));
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refusedDestinationTypes(): iterable
    {
        $type = 'Choose SFTP server or A folder on this server';
        yield 'add of S3' => [['add', 'admin', '{"type":"s3","name":"B","path":"relical"}'], $type];
        yield 'test of S3' => [['test', '{"type":"s3","id":"","path":"relical"}'], $type];
        yield 'set of an empty type' => [['set', 'd1', 'admin', '{"type":"","rev":1,"name":"B","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}'], $type];
        yield 'a type that is not text' => [['add', 'admin', '{"type":1,"name":"B","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}'], $type];
        yield 'a folder with a host' => [['add', 'admin', '{"type":"folder","name":"B","path":"/var/backups/relical","host":"backup.example.test"}'], 'the destination has the unknown key "host"'];
        yield 'a folder with a fingerprint' => [['add', 'admin', '{"type":"folder","name":"B","path":"/var/backups/relical","fingerprint":""}'], 'the destination has the unknown key "fingerprint"'];
        yield 'a folder without its path' => [['add', 'admin', '{"type":"folder","name":"B"}'], 'the destination is missing "path"'];
        yield 'a folder change without a rev' => [['set', 'd2', 'admin', '{"type":"folder","name":"B","path":"/var/backups/relical"}'], 'the destination is missing "rev"'];
        yield 'a folder test with a user' => [['test', '{"type":"folder","id":"","path":"/var/backups/relical","user":"relical"}'], 'the test has the unknown key "user"'];
        yield 'a folder inside the websites' => [['add', 'admin', '{"type":"folder","name":"B","path":"/var/www/vhosts/example.test"}'], '/var/www/vhosts/example.test is inside /var/www/vhosts'];
        yield 'a relative folder path' => [['test', '{"type":"folder","id":"","path":"relical"}'], 'Use a full path that starts with /'];
        yield 'an SFTP payload without its fingerprint' => [['add', 'admin', '{"type":"sftp","name":"B","host":"backup.example.test","port":22,"user":"relical","path":"relical"}'], 'the destination is missing "fingerprint"'];
        yield 'an SFTP payload with a folder path' => [['add', 'admin', '{"type":"sftp","name":"B","path":"/var/backups/relical"}'], 'the destination is missing "host"'];
    }

    /**
     * @dataProvider refusedDestinationTypes
     * @param list<string> $args
     */
    public function testDestinationPayloadsOfAnotherTypeOrWithTheOtherTypesKeysAreRefused(array $args, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Command::destinationsArgs($args);
    }

    public function testBackgroundRunIsFullyEscapedAndDetached(): void
    {
        self::assertSame(
            self::utility() . " 'cli.php' 'backup' '--subscription' 'example.test' < /dev/null > /dev/null 2>&1 &",
            Command::detached(['backup', '--subscription', 'example.test'])
        );
        self::assertSame(
            self::utility() . " 'cli.php' 'backup' '--all' < /dev/null > /dev/null 2>&1 &",
            Command::detached(['backup', '--all'])
        );
    }

    public function testABackgroundJobKeepsItsStderrInItsStartLog(): void
    {
        $args = [self::JOB_ID, 'archive', 'example.test', 'admin', '--domain', 'example.test'];
        self::assertSame(
            "'/opt/psa/admin/bin/modules/relical/relical-root' 'archive-job.php' '" . self::JOB_ID . "' 'archive' 'example.test' 'admin' '--domain' 'example.test'"
                . " < /dev/null > /dev/null 2> '/var/x/job-starts/" . self::JOB_ID . ".start' &",
            str_replace(Paths::rootCommand()[0], '/opt/psa/admin/bin/modules/relical/relical-root', Command::detachedScriptLogged('archive-job.php', $args, '/var/x/job-starts/' . self::JOB_ID . '.start'))
        );
        self::assertSame("'/bin/true' < /dev/null > /dev/null 2> '/tmp/it'\''s.start' &", Command::backgroundLogged(['/bin/true'], "/tmp/it's.start"));
        $this->expectException(InvalidArgumentException::class);
        Command::backgroundLogged(['/bin/true'], 'relative.start');
    }

    public function testABackgroundJobRefusesWhatArchiveJobRefuses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Command::detachedScriptLogged('archive-job.php', [self::JOB_ID, 'archive', 'example.test', 'admin', '--due'], '/var/x/j.start');
    }

    public function testBackgroundRestoreIsFullyEscapedAndDetached(): void
    {
        self::assertSame(
            self::utility() . " 'restore-run.php' '" . self::RESTORE_ID . "' 'restore' '--subscription' 'example.test' '--unit' 'files' '--path' 'my '\\''file'\\''' < /dev/null > /dev/null 2>&1 &",
            Command::detachedScript('restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'files', '--path', "my 'file'"])
        );
    }

    public function testBackgroundQuotingKeepsEveryByteUnderTheCLocale(): void
    {
        $previous = setlocale(LC_CTYPE, '0');
        setlocale(LC_CTYPE, 'C');
        try {
            $files = [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', 'abcdef12', '--path', 'fotos/año'];
            $mail = [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'example.test', '--mailbox', 'info', '--snapshot', 'abcdef12', '--folder', "Envoyés d'été"];
            foreach ([$files, $mail] as $args) {
                $command = Command::detachedScript('restore-run.php', $args);
                $words = substr($command, 0, -strlen(' < /dev/null > /dev/null 2>&1 &'));
                // What sh hands the program, one NUL-terminated word each:
                // the root argv (free text encoded for mod_wrapper), which
                // decodes to the arguments byte for byte.
                $result = Process::capture(['/bin/sh', '-c', 'printf "%s\0" ' . $words], 5);
                $argv = Command::rootArgv('restore-run.php', $args);
                self::assertSame(implode("\0", $argv) . "\0", $result['stdout']);
                self::assertSame($args, RootArgs::decode(array_slice($argv, count(Paths::rootCommand()) + 1)));
            }
        } finally {
            setlocale(LC_CTYPE, (string) $previous);
        }
    }

    public function testReadArgumentsForCli(): void
    {
        self::assertSame(['snapshots', '--subscription', 'example.test'], Command::readCliArgs(['snapshots', 'example.test']));
        self::assertSame(['mailboxes', '--subscription', 'example.test'], Command::readCliArgs(['mailboxes', 'example.test']));
        self::assertSame(['ls', '--subscription', 'example.test', '--snapshot', 'abcdef12', '--path', 'httpdocs'], Command::readCliArgs(['ls', 'example.test', 'abcdef12', 'httpdocs']));
    }

    public function testBackgroundRestoreRefusesWhatRestoreRunRefuses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Command::detachedScript('restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', '_server', '--unit', 'panel-config']);
    }

    public function testBackgroundRunRefusesWhatCliRefuses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Command::detached(['backup', '--subscription', "example.test'; id; '"]);
    }

    public function testCaptureCollectsOutputWithoutAShell(): void
    {
        $result = Process::capture(['/usr/bin/printf', '%s|', '$(echo injected)', 'a;b'], 5);

        self::assertSame(['code' => 0, 'stdout' => '$(echo injected)|a;b|', 'stderr' => '', 'timed_out' => false], $result);
    }

    public function testCaptureFeedsStdinAndKeepsStderrAndTheExitCode(): void
    {
        self::assertSame("pwd\n", Process::capture(['/bin/cat'], 5, "pwd\n")['stdout']);

        $result = Process::capture(['/bin/sh', '-c', 'echo oops >&2; exit 3'], 5);
        self::assertSame(3, $result['code']);
        self::assertSame("oops\n", $result['stderr']);
    }

    public function testCaptureTellsTheCallerTheCommandsProcessId(): void
    {
        $pids = [];
        $result = Process::capture(['/bin/sh', '-c', 'echo $$'], 5, '', static function (int $pid) use (&$pids): void {
            $pids[] = $pid;
        });

        self::assertCount(1, $pids);
        self::assertSame((string) $pids[0], trim($result['stdout']), 'the pid of the command itself, not of a shell around it');
    }

    public function testCaptureKillsACommandThatRunsTooLong(): void
    {
        $start = microtime(true);
        $result = Process::capture(['/bin/sleep', '30'], 0.3);

        self::assertTrue($result['timed_out']);
        self::assertSame(-1, $result['code']);
        self::assertLessThan(5, microtime(true) - $start);
    }
}
